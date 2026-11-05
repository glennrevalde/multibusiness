<?php
declare(strict_types=1);

/**
 * The billing engine shared by the three businesses, built on the accounting books.
 *
 *   - Every booking, carwash job, coffee order, rental and membership that is billable has one invoice. The
 *     invoice IS an accounting invoice (Txn::save 'invoice'): its own number, the customer, the business's
 *     class on every line, VAT, dated on the day the service is given (that is when the sale is earned).
 *     sync() keeps it in step with its source: lines added, prices changed, cancelled (void), as many times
 *     as the source changes, without posting it again when nothing changed.
 *   - A collection (collect()) settles one or more invoices of a customer, of any business, with one or more
 *     tenders. Each tender is an accounting Customer Payment applied to the invoices it pays, deposited to the
 *     account of its method (cash to Undeposited Funds, e-wallets and cards to their clearing accounts, bank
 *     transfers to the bank). A P600 court booking and a P250 coffee order paid with one P850 payment stay
 *     two invoices, two businesses, two classes: one payment applied to both.
 *   - A tender that needs checking (e-wallet or bank reference sent by the customer) waits as
 *     'pending_review' and reaches the books only when a cashier verifies it (verify()).
 *   - Refunds are accounting refunds of a payment's unapplied credit, approved first.
 *
 * Sales (invoices by service date), collections (payments by date), receivables (open balances) and refunds
 * are four separate things in the books, and the reports read them separately.
 */
final class Billing
{
    public const SOURCES = [
        'pb_reservation' => ['pb', 'Court booking', 'pb.reservations'],
        'pb_rental'      => ['pb', 'Equipment rental', 'pb.rentals'],
        'pb_membership'  => ['pb', 'Membership', 'pb.memberships'],
        'cw_job'         => ['cw', 'Carwash job', 'cw.jobs'],
        'cf_order'       => ['cf', 'Coffee order', 'cf.orders'],
    ];

    // ================================================================== invoices

    /**
     * Brings the invoice of a source in line with it. Returns the bl_invoices id (or null: nothing billable yet).
     * $source = what the source bills: see the providers below.
     */
    public static function sync(string $type, int $id, string $reason = ''): ?int
    {
        return DB::tx(function () use ($type, $id, $reason) {
            $src = self::source($type, $id);
            if (!$src) {
                return null;
            }
            $inv = DB::row('SELECT * FROM bl_invoices WHERE source_type = :t AND source_id = :i FOR UPDATE', ['t' => $type, 'i' => $id]);
            $charges = $src['billable'] ? array_values(array_filter($src['charges'], fn($c) => abs((float)$c['qty'] * (float)$c['price']) >= 0.005)) : [];

            if (!$charges) {
                if ($inv && $inv['status'] !== 'void') {
                    self::voidInvoice($inv, $reason ?: ($src['ref'] . ' has nothing left to bill'));
                }
                return $inv ? (int)$inv['id'] : null;
            }

            $biz = MB::biz($src['business']);
            if (!$biz) {
                fail('The business ' . $src['business'] . ' is not set up.');
            }
            [$lines, $totals] = self::lines($src['business'], $charges);
            $date = $src['date'];
            $header = [
                'txn_date' => $date, 'due_date' => $src['due_date'] ?? $date, 'customer_id' => $src['customer_id'],
                'account_id' => Accts::get('ar'), 'class_id' => $biz['class_id'] ? (int)$biz['class_id'] : null,
                'ref_no' => mb_substr($src['ref'], 0, 60), 'memo' => mb_substr($src['memo'], 0, 255),
                'customer_message' => 'Thank you for choosing ' . Settings::get('company_name') . '.',
            ];
            $sig = sha1(json_encode([$header, $lines]));
            $live = $inv && $inv['status'] !== 'void' && $inv['txn_id'];
            if ($live && $inv['sig'] === $sig) {
                return (int)$inv['id'];
            }
            $txnId = Txn::save('invoice', $header, $lines, $live ? (int)$inv['txn_id'] : null, [
                'audit_action' => $live ? 'edit' : 'create',
                'reason' => $reason ?: null,
            ]);
            $t = Txn::load($txnId);
            $row = [
                'txn_id' => $txnId, 'invoice_no' => $t['txn_no'], 'business' => $src['business'], 'branch_id' => $src['branch_id'] ?? null,
                'customer_id' => $src['customer_id'], 'source_ref' => $src['ref'], 'visit_id' => $src['visit_id'] ?? null,
                'invoice_date' => $date, 'due_date' => $header['due_date'], 'gross' => $totals['gross'], 'discount' => $totals['discount'],
                'tax' => (float)$t['tax_total'], 'total' => (float)$t['total'], 'deposit_required' => (float)($src['deposit'] ?? 0),
                'is_refundable_deposit' => (int)($src['refundable'] ?? 1), 'sig' => $sig,
            ];
            if ($inv) {
                DB::update('bl_invoices', $row, 'id = :id', ['id' => $inv['id']]);
                $blId = (int)$inv['id'];
            } else {
                $blId = DB::insert('bl_invoices', $row + ['source_type' => $type, 'source_id' => $id, 'created_by' => Auth::id()]);
            }
            self::fitApplications($blId, $txnId);
            self::refresh($blId);
            return $blId;
        });
    }

    /** What a source bills. Each provider returns business, customer, date, ref, memo, billable and the charges. */
    private static function source(string $type, int $id): ?array
    {
        switch ($type) {
            case 'pb_reservation':
                return PB::billing($id);
            case 'pb_rental':
                return PB::rentalBilling($id);
            case 'pb_membership':
                return PB::membershipBilling($id);
            case 'cw_job':
                return CW::billing($id);
            case 'cf_order':
                return CF::billing($id);
        }
        return null;
    }

    /**
     * Accounting lines for a list of charges: [kind charge|discount|fee, desc, qty, price (as the customer sees it),
     * account (optional income account), tax (vat|exempt|zero, optional)]. Prices include VAT when the setting says so;
     * the line then carries the amount net of VAT and the VAT beside it, as the books need.
     */
    public static function lines(string $business, array $charges): array
    {
        $biz = MB::biz($business);
        $vatOn = MB::setting('vat_registered') === '1';
        $incl = MB::setting('prices_include_vat') === '1';
        $vat = self::taxCode('VAT12');
        $nt = self::taxCode('NT');
        $ex = self::taxCode('EX') ?: $nt;
        $zr = self::taxCode('ZR') ?: $nt;
        $rate = $vat ? (float)DB::value('SELECT rate FROM tax_codes WHERE id = :id', ['id' => $vat]) / 100 : 0.12;
        $lines = [];
        $gross = 0.0;
        $disc = 0.0;
        foreach ($charges as $c) {
            $qty = (float)$c['qty'];
            $price = (float)$c['price'];
            $amountGross = r2($qty * $price);
            $isDisc = ($c['kind'] ?? 'charge') === 'discount';
            if ($isDisc) {
                $disc += -$amountGross;
            } else {
                $gross += $amountGross;
            }
            $taxKind = $c['tax'] ?? 'vat';
            $taxId = $nt;
            $net = $amountGross;
            $tax = 0.0;
            if ($vatOn && $taxKind === 'vat' && $vat) {
                $taxId = $vat;
                if ($incl) {
                    $net = r2($amountGross / (1 + $rate));
                    $tax = r2($amountGross - $net);
                } else {
                    $tax = r2($amountGross * $rate);
                }
            } elseif ($vatOn && $taxKind === 'exempt') {
                $taxId = $ex;
            } elseif ($vatOn && $taxKind === 'zero') {
                $taxId = $zr;
            }
            $account = !empty($c['account']) ? (int)$c['account']
                : ($isDisc ? Accts::get('sales_discounts') : (int)($biz['income_account_id'] ?: Accts::get('sales_income')));
            $lines[] = [
                'line_kind' => 'item', 'item_id' => $biz['service_item_id'] ? (int)$biz['service_item_id'] : null, 'account_id' => $account,
                'description' => mb_substr((string)$c['desc'], 0, 255), 'qty' => $qty, 'rate' => $qty != 0.0 ? round($net / $qty, 4) : $net,
                'amount' => $net, 'tax_code_id' => $taxId, 'tax_amount' => $tax,
                'class_id' => $biz['class_id'] ? (int)$biz['class_id'] : null, 'unit' => $c['unit'] ?? null,
            ];
        }
        return [$lines, ['gross' => r2($gross), 'discount' => r2($disc)]];
    }

    private static function taxCode(string $code): ?int
    {
        static $cache = [];
        if (!array_key_exists($code, $cache)) {
            $id = DB::value('SELECT id FROM tax_codes WHERE code = :c', ['c' => $code]);
            $cache[$code] = $id ? (int)$id : null;
        }
        return $cache[$code];
    }

    /** Paid, balance and status of an invoice, read from the books */
    public static function refresh(int $blId): ?array
    {
        $inv = DB::row('SELECT * FROM bl_invoices WHERE id = :id', ['id' => $blId]);
        if (!$inv) {
            return null;
        }
        $t = $inv['txn_id'] ? Txn::load((int)$inv['txn_id']) : null;
        if (!$t || (int)$t['is_voided'] === 1) {
            DB::update('bl_invoices', ['paid' => 0, 'balance' => 0, 'status' => 'void'], 'id = :id', ['id' => $blId]);
            return array_merge($inv, ['paid' => 0, 'balance' => 0, 'status' => 'void']);
        }
        $paid = Balances::applied((int)$t['id']);
        $bal = r2((float)$t['total'] - $paid);
        $status = $bal <= 0.004 ? 'paid' : ($paid > 0.004 ? 'partial' : 'open');
        DB::update('bl_invoices', ['total' => (float)$t['total'], 'tax' => (float)$t['tax_total'], 'paid' => $paid, 'balance' => max(0, $bal), 'status' => $status],
            'id = :id', ['id' => $blId]);
        return array_merge($inv, ['paid' => $paid, 'balance' => max(0, $bal), 'status' => $status]);
    }

    public static function invoiceFor(string $type, int $id): ?array
    {
        return DB::row('SELECT * FROM bl_invoices WHERE source_type = :t AND source_id = :i', ['t' => $type, 'i' => $id]);
    }

    /** Totals paid on a source (0 when it has no invoice yet) */
    public static function paidOn(string $type, int $id): float
    {
        return (float)(DB::value("SELECT paid FROM bl_invoices WHERE source_type = :t AND source_id = :i AND status <> 'void'", ['t' => $type, 'i' => $id]) ?? 0);
    }

    /**
     * An invoice whose total went below what was applied to it gives back the difference to the payments, newest
     * first: that money becomes the customer's credit (to be applied elsewhere or refunded).
     */
    private static function fitApplications(int $blId, int $txnId): void
    {
        $t = Txn::load($txnId);
        $over = r2(Balances::applied($txnId) - (float)$t['total']);
        if ($over <= 0.004) {
            return;
        }
        $apps = DB::all('SELECT pa.* FROM payment_applications pa JOIN transactions p ON p.id = pa.payment_txn_id
                          WHERE pa.target_txn_id = :t AND p.is_voided = 0 ORDER BY p.txn_date DESC, p.id DESC', ['t' => $txnId]);
        foreach ($apps as $a) {
            if ($over <= 0.004) {
                break;
            }
            $cut = min($over, (float)$a['amount']);
            DB::run('UPDATE payment_applications SET amount = amount - :c WHERE id = :id', ['c' => $cut, 'id' => $a['id']]);
            DB::run('DELETE FROM payment_applications WHERE id = :id AND amount + discount + withholding <= 0.004', ['id' => $a['id']]);
            self::trimAllocations($blId, (int)$a['payment_txn_id'], $cut);
            Balances::refresh((int)$a['payment_txn_id']);
            $over = r2($over - $cut);
        }
        Balances::refresh($txnId);
    }

    private static function trimAllocations(int $blId, int $paymentTxnId, float $cut): void
    {
        foreach (DB::all('SELECT a.* FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id WHERE a.invoice_id = :i AND t.txn_id = :p ORDER BY a.id DESC',
            ['i' => $blId, 'p' => $paymentTxnId]) as $al) {
            if ($cut <= 0.004) {
                break;
            }
            $c = min($cut, (float)$al['amount']);
            DB::run('UPDATE bl_allocations SET amount = amount - :c WHERE id = :id', ['c' => $c, 'id' => $al['id']]);
            $cut = r2($cut - $c);
        }
        DB::run('DELETE FROM bl_allocations WHERE invoice_id = :i AND amount <= 0.004', ['i' => $blId]);
    }

    /** Voids an invoice; what had been paid on it stays with the customer as credit */
    public static function voidInvoice(array $inv, string $reason): void
    {
        if (!$inv['txn_id']) {
            DB::update('bl_invoices', ['status' => 'void', 'balance' => 0], 'id = :id', ['id' => $inv['id']]);
            return;
        }
        $txnId = (int)$inv['txn_id'];
        $payments = array_map('intval', DB::column('SELECT payment_txn_id FROM payment_applications WHERE target_txn_id = :t', ['t' => $txnId]));
        if ($payments) {
            DB::run('DELETE FROM payment_applications WHERE target_txn_id = :t', ['t' => $txnId]);
            DB::run('DELETE FROM bl_allocations WHERE invoice_id = :i', ['i' => $inv['id']]);
            foreach ($payments as $p) {
                Balances::refresh($p);
            }
            Audit::log('unapply', 'bill', 'invoice', (int)$inv['id'], (string)$inv['invoice_no'], ['page_key' => 'bill.invoices',
                'reason' => 'Payments released as customer credit before voiding: ' . $reason]);
        }
        $t = Txn::load($txnId);
        if ($t && (int)$t['is_voided'] === 0) {
            Txn::void($txnId, mb_substr($reason, 0, 250));
        }
        DB::update('bl_invoices', ['status' => 'void', 'paid' => 0, 'balance' => 0, 'sig' => null], 'id = :id', ['id' => $inv['id']]);
    }

    /** Open invoices of a customer (every business the user may work with), oldest first */
    public static function openInvoices(int $customerId): array
    {
        $p = ['c' => $customerId];
        $cond = MB::bizCond('i.business', $p);
        return DB::all("SELECT i.* FROM bl_invoices i WHERE i.customer_id = :c AND i.status IN ('open','partial') AND $cond
                         ORDER BY i.visit_id IS NULL, i.visit_id, i.invoice_date, i.id", $p);
    }

    // ================================================================== collections

    /** Where a payment method's money goes */
    public static function depositAccount(array $pm): int
    {
        if (in_array($pm['method_type'], ['cash', 'check'], true)) {
            return Accts::get('undeposited_funds');
        }
        if (!empty($pm['clearing_account_id'])) {
            return (int)$pm['clearing_account_id'];
        }
        if ($pm['method_type'] === 'bank_transfer') {
            $id = DB::value('SELECT id FROM accounts WHERE code = :c', ['c' => MB::setting('bank_account_code')]);
            return $id ? (int)$id : Accts::get('undeposited_funds');
        }
        return Accts::get($pm['method_type'] === 'ewallet' ? 'ewallet_clearing' : 'card_clearing');
    }

    public static function methods(): array
    {
        return DB::all("SELECT * FROM payment_methods WHERE is_active = 1 AND method_type IN ('cash','card','ewallet','bank_transfer','check','voucher') ORDER BY FIELD(method_type,'cash','ewallet','card','bank_transfer','check','voucher'), name");
    }

    /** The cashier's open drawer */
    public static function openSession(?int $userId = null): ?array
    {
        $userId ??= Auth::id();
        return $userId ? DB::row("SELECT * FROM bl_sessions WHERE cashier_id = :u AND status = 'open' ORDER BY id DESC LIMIT 1", ['u' => $userId]) : null;
    }

    /**
     * One collection. $p:
     *   customer_id, allocations [bl_invoice id => amount] (in the order they are to be paid),
     *   tenders [[method_id, amount, reference, review (bool: wait for verification)]],
     *   idem (one-time key), channel (counter|online|gateway|rider), note, session_id (cash needs an open drawer), date.
     * Returns the bl_receipts id. A repeated key returns the first collection and records nothing.
     */
    public static function collect(array $p): int
    {
        return DB::tx(function () use ($p) {
            $key = (string)($p['idem'] ?? '');
            if ($key !== '') {
                if (($done = MB::claim($key, 'collection')) !== null) {
                    $rid = DB::value('SELECT id FROM bl_receipts WHERE idem_key = :k', ['k' => $key]);
                    if ($rid) {
                        return (int)$rid;
                    }
                    fail('This payment was already submitted.');
                }
            }
            $customerId = (int)$p['customer_id'];
            $channel = (string)($p['channel'] ?? 'counter');
            $date = (string)($p['date'] ?? today());

            // the invoices, locked while the money is put on them
            $alloc = [];
            foreach ((array)($p['allocations'] ?? []) as $invId => $amt) {
                $amt = r2((float)$amt);
                if ($amt <= 0) {
                    continue;
                }
                $inv = DB::row('SELECT * FROM bl_invoices WHERE id = :id FOR UPDATE', ['id' => (int)$invId]);
                if (!$inv || $inv['status'] === 'void') {
                    fail('An invoice in this payment is no longer open.');
                }
                if ((int)$inv['customer_id'] !== $customerId) {
                    fail('Every invoice in one payment must belong to the same customer.');
                }
                if (Auth::id() && !MB::can($inv['business'])) {
                    fail('You may not take payments for ' . MB::name($inv['business']) . '.');
                }
                $inv = self::refresh((int)$inv['id']);
                if ($amt > (float)$inv['balance'] + 0.004) {
                    fail('The amount for invoice ' . $inv['invoice_no'] . ' (' . money($amt) . ') is more than its balance (' . money($inv['balance']) . ').');
                }
                $alloc[(int)$inv['id']] = ['inv' => $inv, 'amount' => $amt];
            }
            if (!$alloc) {
                fail('Choose at least one invoice and the amount to pay on it.');
            }
            $due = r2(array_sum(array_column($alloc, 'amount')));

            // the tenders: cash may be more than what is due (change is given back); the others may not
            $methods = [];
            foreach (DB::all('SELECT * FROM payment_methods') as $m) {
                $methods[(int)$m['id']] = $m;
            }
            $tenders = [];
            $nonCash = 0.0;
            $cash = 0.0;
            foreach ((array)$p['tenders'] as $tn) {
                $amt = r2((float)($tn['amount'] ?? 0));
                if ($amt <= 0) {
                    continue;
                }
                $m = $methods[(int)($tn['method_id'] ?? 0)] ?? null;
                if (!$m || !(int)$m['is_active']) {
                    fail('Choose a payment method for every amount.');
                }
                $ref = trim((string)($tn['reference'] ?? ''));
                if (in_array($m['method_type'], ['ewallet', 'bank_transfer', 'card'], true) && $ref === '' && $channel !== 'gateway') {
                    fail($m['name'] . ' needs its reference number (approval code or transaction no.).');
                }
                $review = !empty($tn['review']) && $m['method_type'] !== 'cash';
                $tenders[] = ['m' => $m, 'amount' => $amt, 'reference' => $ref, 'review' => $review];
                if ($m['method_type'] === 'cash') {
                    $cash += $amt;
                } else {
                    $nonCash += $amt;
                }
            }
            if (!$tenders) {
                fail('Enter the amount received.');
            }
            if ($nonCash > $due + 0.004) {
                fail('Card, e-wallet and bank payments cannot be more than the amount due (' . money($due) . '). Only cash gets change.');
            }
            $tendered = r2($cash + $nonCash);
            $change = r2(max(0, $tendered - $due));
            if ($change > $cash + 0.004) {
                fail('The change cannot be more than the cash received.');
            }
            $sessionId = $p['session_id'] ?? null;
            if ($cash > 0 && $channel === 'counter') {
                $s = $sessionId ? DB::row("SELECT * FROM bl_sessions WHERE id = :id AND status = 'open'", ['id' => (int)$sessionId]) : self::openSession();
                if (!$s) {
                    fail('Open your cashier session (Billing > Cashier Sessions) before taking cash.');
                }
                $sessionId = (int)$s['id'];
            }

            $receiptNo = Seq::next('bl_receipt');
            $receiptId = DB::insert('bl_receipts', [
                'receipt_no' => $receiptNo, 'customer_id' => $customerId, 'branch_id' => $p['branch_id'] ?? MB::defaultBranch(),
                'session_id' => $sessionId, 'channel' => $channel, 'amount' => r2(min($due, $tendered)), 'tendered' => $tendered,
                'change_given' => $change, 'status' => 'posted', 'idem_key' => $key !== '' ? $key : null,
                'note' => mb_substr((string)($p['note'] ?? ''), 0, 255) ?: null, 'created_by' => Auth::id(),
            ]);

            // money goes on the invoices in the order given; non-cash first, so the cash change is the last money
            usort($tenders, fn($a, $b) => ($a['m']['method_type'] === 'cash') <=> ($b['m']['method_type'] === 'cash'));
            $left = $alloc;
            $anyPending = false;
            foreach ($tenders as $tn) {
                $use = $tn['amount'];
                if ($tn['m']['method_type'] === 'cash') {
                    $use = r2(max(0, $use - $change));
                }
                if ($use <= 0) {
                    continue;
                }
                $apps = [];
                foreach ($left as $invId => &$a) {
                    if ($use <= 0.004) {
                        break;
                    }
                    if ($a['amount'] <= 0.004) {
                        continue;
                    }
                    $part = r2(min($use, $a['amount']));
                    $apps[$invId] = $part;
                    $a['amount'] = r2($a['amount'] - $part);
                    $use = r2($use - $part);
                }
                unset($a);
                $applied = r2(array_sum($apps));
                $tenderId = DB::insert('bl_tenders', [
                    'receipt_id' => $receiptId, 'payment_method_id' => (int)$tn['m']['id'], 'method_type' => $tn['m']['method_type'],
                    'amount' => $applied, 'reference' => $tn['reference'] !== '' ? mb_substr($tn['reference'], 0, 80) : null,
                    'status' => $tn['review'] ? 'pending_review' : 'posted', 'proof_file' => $p['proof_file'] ?? null,
                ]);
                foreach ($apps as $invId => $amt) {
                    DB::insert('bl_allocations', ['tender_id' => $tenderId, 'invoice_id' => $invId, 'amount' => $amt]);
                }
                if ($tn['review']) {
                    $anyPending = true;
                } else {
                    self::postTender($tenderId, $date);
                }
            }
            if ($anyPending) {
                DB::update('bl_receipts', ['status' => DB::value("SELECT COUNT(*) FROM bl_tenders WHERE receipt_id = :r AND status = 'posted'", ['r' => $receiptId]) ? 'posted' : 'pending'],
                    'id = :id', ['id' => $receiptId]);
                Notify::send('cf', 'payment_review', 'Payment to verify: ' . $receiptNo, MB::customerName($customerId) . ' sent a payment reference to check.', 'bill.payments', ['tab' => 'review'], null, 'bill.payments');
            }
            foreach (array_keys($alloc) as $invId) {
                $inv = self::refresh($invId);
                self::afterPayment($inv);
            }
            self::earnPoints($receiptId);
            if ($key !== '') {
                MB::claimed($key, 'R' . $receiptId);
            }
            Audit::log('create', 'bill', 'collection', $receiptId, $receiptNo, ['page_key' => 'bill.checkout', 'amount' => $due,
                'after' => ['customer' => MB::customerName($customerId), 'tendered' => $tendered, 'change' => $change, 'invoices' => implode(', ', array_map(fn($a) => $a['inv']['invoice_no'], $alloc))]]);
            return $receiptId;
        });
    }

    /** Posts a tender to the books: one accounting Customer Payment applied to the invoices it pays */
    private static function postTender(int $tenderId, ?string $date = null): void
    {
        $tn = DB::row('SELECT t.*, r.customer_id, r.receipt_no FROM bl_tenders t JOIN bl_receipts r ON r.id = t.receipt_id WHERE t.id = :id', ['id' => $tenderId]);
        $m = DB::row('SELECT * FROM payment_methods WHERE id = :id', ['id' => $tn['payment_method_id']]);
        $apps = [];
        $allocs = DB::all('SELECT a.*, i.txn_id, i.business FROM bl_allocations a JOIN bl_invoices i ON i.id = a.invoice_id WHERE a.tender_id = :t', ['t' => $tenderId]);
        $applied = 0.0;
        foreach ($allocs as $a) {
            $inv = self::refresh((int)$a['invoice_id']);
            $amt = r2(min((float)$a['amount'], max(0, (float)$inv['balance'])));
            if ($amt != (float)$a['amount']) {
                DB::update('bl_allocations', ['amount' => $amt], 'id = :id', ['id' => $a['id']]);
            }
            if ($amt > 0.004 && $inv['status'] !== 'void') {
                $apps[] = ['target_txn_id' => (int)$a['txn_id'], 'amount' => $amt];
                $applied += $amt;
            }
        }
        // what could not go on an invoice any more (paid meanwhile) stays as the customer's credit
        $total = (float)$tn['amount'];
        $biz = $allocs ? $allocs[0]['business'] : null;
        $txnId = Txn::save('payment', [
            'txn_date' => $date ?? today(), 'customer_id' => (int)$tn['customer_id'], 'account_id' => self::depositAccount($m),
            'account2_id' => Accts::get('ar'), 'payment_method_id' => (int)$m['id'], 'total' => $total,
            'ref_no' => $tn['reference'] ? mb_substr((string)$tn['reference'], 0, 60) : $tn['receipt_no'],
            'memo' => 'Collection ' . $tn['receipt_no'] . ' (' . $m['name'] . ')',
            'class_id' => $biz && count(array_unique(array_column($allocs, 'business'))) === 1 ? MB::classId($biz) : null,
        ], [], null, ['keep_totals' => true, 'applications' => $apps]);
        DB::update('bl_tenders', ['txn_id' => $txnId, 'status' => 'posted'], 'id = :id', ['id' => $tenderId]);
    }

    /** A cashier accepts or rejects a payment reference sent online */
    public static function verify(int $tenderId, bool $ok, string $note = ''): void
    {
        DB::tx(function () use ($tenderId, $ok, $note) {
            $tn = DB::row('SELECT * FROM bl_tenders WHERE id = :id FOR UPDATE', ['id' => $tenderId]);
            if (!$tn || $tn['status'] !== 'pending_review') {
                fail('This payment is not waiting for verification.');
            }
            $r = DB::row('SELECT * FROM bl_receipts WHERE id = :id', ['id' => $tn['receipt_id']]);
            if ($ok) {
                self::postTender($tenderId);
                DB::update('bl_tenders', ['verified_by' => Auth::id(), 'verified_at' => MB::now()], 'id = :id', ['id' => $tenderId]);
            } else {
                if (trim($note) === '') {
                    fail('Say why the payment is rejected.');
                }
                DB::update('bl_tenders', ['status' => 'rejected', 'reject_reason' => mb_substr($note, 0, 255), 'verified_by' => Auth::id(), 'verified_at' => MB::now()],
                    'id = :id', ['id' => $tenderId]);
            }
            $posted = (int)DB::value("SELECT COUNT(*) FROM bl_tenders WHERE receipt_id = :r AND status = 'posted'", ['r' => $r['id']]);
            $waiting = (int)DB::value("SELECT COUNT(*) FROM bl_tenders WHERE receipt_id = :r AND status = 'pending_review'", ['r' => $r['id']]);
            DB::update('bl_receipts', ['status' => $posted ? 'posted' : ($waiting ? 'pending' : 'void'),
                'amount' => (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM bl_tenders WHERE receipt_id = :r AND status IN ('posted','pending_review')", ['r' => $r['id']])],
                'id = :id', ['id' => $r['id']]);
            foreach (DB::column('SELECT DISTINCT invoice_id FROM bl_allocations WHERE tender_id = :t', ['t' => $tenderId]) as $invId) {
                self::afterPayment(self::refresh((int)$invId));
            }
            if ($ok) {
                self::earnPoints((int)$r['id']);
            }
            Audit::log($ok ? 'approve' : 'reject', 'bill', 'payment', $tenderId, $r['receipt_no'], ['page_key' => 'bill.payments', 'amount' => $tn['amount'], 'reason' => $note ?: null]);
        });
    }

    /** Voids a whole collection (wrong customer, wrong amount): its payments are voided in the books */
    public static function voidReceipt(int $receiptId, string $reason): void
    {
        DB::tx(function () use ($receiptId, $reason) {
            $r = DB::row('SELECT * FROM bl_receipts WHERE id = :id FOR UPDATE', ['id' => $receiptId]);
            if (!$r || $r['status'] === 'void') {
                fail('This collection is already void.');
            }
            if (trim($reason) === '') {
                fail('Enter the reason for voiding.');
            }
            if ($r['session_id'] && DB::value("SELECT status FROM bl_sessions WHERE id = :s", ['s' => $r['session_id']]) !== 'open') {
                fail('The cashier session of this collection is closed. Record a refund instead.');
            }
            $invIds = array_map('intval', DB::column('SELECT DISTINCT a.invoice_id FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id WHERE t.receipt_id = :r', ['r' => $receiptId]));
            foreach (DB::all('SELECT * FROM bl_tenders WHERE receipt_id = :r', ['r' => $receiptId]) as $tn) {
                if ($tn['txn_id']) {
                    Txn::void((int)$tn['txn_id'], 'Collection ' . $r['receipt_no'] . ' voided: ' . $reason);
                }
                DB::update('bl_tenders', ['status' => 'rejected', 'reject_reason' => 'Voided: ' . mb_substr($reason, 0, 240)], 'id = :id', ['id' => $tn['id']]);
            }
            DB::update('bl_receipts', ['status' => 'void', 'void_reason' => mb_substr($reason, 0, 255), 'voided_by' => Auth::id(), 'voided_at' => MB::now()],
                'id = :id', ['id' => $receiptId]);
            DB::run("DELETE FROM mb_loyalty_ledger WHERE source_type = 'bl_receipt' AND source_id = :r", ['r' => $receiptId]);
            self::syncPoints((int)$r['customer_id']);
            foreach ($invIds as $i) {
                self::refresh($i);
            }
            Audit::log('void', 'bill', 'collection', $receiptId, $r['receipt_no'], ['page_key' => 'bill.payments', 'reason' => $reason, 'amount' => $r['amount']]);
        });
    }

    /** A source reacts to money received: a booking is confirmed once its deposit is in, a counter order goes to the bar */
    private static function afterPayment(?array $inv): void
    {
        if (!$inv) {
            return;
        }
        switch ($inv['source_type']) {
            case 'pb_reservation':
                PB::afterPayment((int)$inv['source_id']);
                break;
            case 'cf_order':
                CF::afterPayment((int)$inv['source_id']);
                break;
        }
    }

    // ================================================================== refunds

    /** Unapplied credit of a customer (payments released by cancellations, overpayments) */
    public static function creditOf(int $customerId): float
    {
        return r2(array_sum(array_column(Balances::customerCredits($customerId), 'remaining')));
    }

    /**
     * Refund from the customer's credit. Requested by anyone who may open Refunds; paid out only with the approve
     * right (or at once when the user has it). Cash refunds come out of the cashier's open drawer.
     */
    public static function requestRefund(array $p): int
    {
        return DB::tx(function () use ($p) {
            $amt = r2((float)$p['amount']);
            $cust = (int)$p['customer_id'];
            if ($amt <= 0) {
                fail('Enter the amount to refund.');
            }
            if (trim((string)$p['reason']) === '') {
                fail('Enter the reason for the refund.');
            }
            $credit = self::creditOf($cust);
            if ($amt > $credit + 0.004) {
                fail('The customer has ' . money($credit) . ' of credit to refund. Cancel or reduce the booking, job or order first so that its payment becomes credit.');
            }
            $id = DB::insert('bl_refunds', [
                'refund_no' => Seq::next('bl_refund'), 'customer_id' => $cust, 'amount' => $amt, 'reason' => mb_substr((string)$p['reason'], 0, 255),
                'business' => $p['business'] ?? null, 'source_type' => $p['source_type'] ?? null, 'source_id' => $p['source_id'] ?? null,
                'payment_method_id' => $p['method_id'] ?? null, 'method_type' => (string)(DB::value('SELECT method_type FROM payment_methods WHERE id = :id', ['id' => (int)($p['method_id'] ?? 0)]) ?: 'cash'),
                'status' => 'requested', 'requested_by' => Auth::id(),
            ]);
            Notify::send($p['business'] ?? null, 'approval', 'Refund to approve: ' . money($amt), MB::customerName($cust) . ': ' . $p['reason'], 'bill.refunds', [], null, 'bill.refunds');
            return $id;
        });
    }

    /** A manager approves (or rejects) a refund; the cashier then pays it out of a drawer */
    public static function approveRefund(int $refundId, bool $approve, string $note = ''): void
    {
        DB::tx(function () use ($refundId, $approve, $note) {
            $r = DB::row('SELECT * FROM bl_refunds WHERE id = :id FOR UPDATE', ['id' => $refundId]);
            if (!$r || $r['status'] !== 'requested') {
                fail('This refund is not waiting for approval.');
            }
            DB::update('bl_refunds', ['status' => $approve ? 'approved' : 'rejected', 'approved_by' => Auth::id(), 'approved_at' => MB::now(),
                'reason' => $approve ? $r['reason'] : mb_substr($r['reason'] . ($note ? ' / Rejected: ' . $note : ''), 0, 255)], 'id = :id', ['id' => $refundId]);
            Audit::log($approve ? 'approve' : 'reject', 'bill', 'refund', $refundId, $r['refund_no'], ['page_key' => 'bill.refunds', 'amount' => $r['amount'], 'reason' => $note ?: null]);
        });
    }

    /**
     * Pays an approved refund (cash comes out of the payer's open drawer). With $approve, someone who holds the approve right
     * approves and pays a requested refund in one step; $approve = false rejects it.
     */
    public static function payRefund(int $refundId, bool $approve = true, string $note = ''): void
    {
        DB::tx(function () use ($refundId, $approve, $note) {
            $r = DB::row('SELECT * FROM bl_refunds WHERE id = :id FOR UPDATE', ['id' => $refundId]);
            if (!$r || !in_array($r['status'], ['requested', 'approved'], true)) {
                fail('This refund is not waiting.');
            }
            if (!$approve) {
                self::approveRefund($refundId, false, $note);
                return;
            }
            if ($r['status'] === 'requested') {
                if (Auth::id() && !Access::can('bill.refunds', 'approve')) {
                    fail('A manager has to approve this refund first.');
                }
                DB::update('bl_refunds', ['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => MB::now()], 'id = :id', ['id' => $refundId]);
            }
            $m = $r['payment_method_id'] ? DB::row('SELECT * FROM payment_methods WHERE id = :id', ['id' => $r['payment_method_id']])
                : DB::row("SELECT * FROM payment_methods WHERE method_type = 'cash' ORDER BY id LIMIT 1");
            $session = null;
            if ($m['method_type'] === 'cash') {
                $session = self::openSession();
                if (!$session) {
                    fail('Open your cashier session before paying a cash refund.');
                }
            }
            $left = (float)$r['amount'];
            $lastTxn = null;
            foreach (Balances::customerCredits((int)$r['customer_id']) as $cr) {
                if ($left <= 0.004) {
                    break;
                }
                if ($cr['txn_type'] !== 'payment') {
                    continue;
                }
                $use = r2(min($left, (float)$cr['remaining']));
                $lastTxn = Txn::save('refund', [
                    'txn_date' => today(), 'customer_id' => (int)$r['customer_id'], 'payee_name' => MB::customerName($r['customer_id']),
                    'account_id' => self::depositAccount($m), 'payment_method_id' => (int)$m['id'], 'total' => $use,
                    'source_txn_id' => (int)$cr['id'], 'memo' => 'Refund ' . $r['refund_no'] . ': ' . mb_substr($r['reason'], 0, 200),
                    'class_id' => $r['business'] ? MB::classId($r['business']) : null,
                ], [], null, ['keep_totals' => true, 'reason' => $r['reason'], 'approved_by' => Auth::user()['username'] ?? null]);
                $left = r2($left - $use);
            }
            if ($left > 0.004) {
                fail('The customer\'s credit is no longer enough for this refund (short by ' . money($left) . ').');
            }
            DB::update('bl_refunds', ['status' => 'paid', 'approved_by' => Auth::id(), 'approved_at' => MB::now(), 'paid_at' => MB::now(),
                'txn_id' => $lastTxn, 'session_id' => $session['id'] ?? null, 'method_type' => $m['method_type'], 'payment_method_id' => (int)$m['id']], 'id = :id', ['id' => $refundId]);
            Audit::log('refund', 'bill', 'refund', $refundId, $r['refund_no'], ['page_key' => 'bill.refunds', 'amount' => $r['amount'], 'reason' => $r['reason']]);
        });
    }

    // ================================================================== cashier sessions

    public static function sessionSummary(int $sessionId): array
    {
        $s = DB::row('SELECT * FROM bl_sessions WHERE id = :id', ['id' => $sessionId]);
        $by = DB::pairs("SELECT t.method_type, COALESCE(SUM(t.amount),0) FROM bl_tenders t JOIN bl_receipts r ON r.id = t.receipt_id
                          WHERE r.session_id = :s AND t.status = 'posted' AND r.status <> 'void' GROUP BY t.method_type", ['s' => $sessionId]);
        $byBiz = DB::pairs("SELECT i.business, COALESCE(SUM(a.amount),0) FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id
                             JOIN bl_receipts r ON r.id = t.receipt_id JOIN bl_invoices i ON i.id = a.invoice_id
                            WHERE r.session_id = :s AND t.status = 'posted' AND r.status <> 'void' GROUP BY i.business", ['s' => $sessionId]);
        $in = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM bl_cash_moves WHERE session_id = :s AND direction = 'in'", ['s' => $sessionId]);
        $out = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM bl_cash_moves WHERE session_id = :s AND direction = 'out'", ['s' => $sessionId]);
        $refunds = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM bl_refunds WHERE session_id = :s AND status = 'paid' AND method_type = 'cash'", ['s' => $sessionId]);
        $cash = (float)($by['cash'] ?? 0);
        $expected = r2((float)$s['opening_float'] + $cash + $in - $out - $refunds);
        $count = (int)DB::value("SELECT COUNT(*) FROM bl_receipts WHERE session_id = :s AND status <> 'void'", ['s' => $sessionId]);
        return ['session' => $s, 'by_method' => $by, 'by_business' => $byBiz, 'cash_in' => $in, 'cash_out' => $out, 'cash_refunds' => $refunds,
            'cash_sales' => $cash, 'expected_cash' => $expected, 'receipts' => $count, 'total' => r2(array_sum($by))];
    }

    /** Opens the cashier's drawer with its starting cash */
    public static function openNewSession(float $float, string $station = 'Front counter', ?int $branchId = null): int
    {
        return DB::tx(function () use ($float, $station, $branchId) {
            if (self::openSession()) {
                fail('You already have an open cashier session. Close it first.');
            }
            if ($float < 0) {
                fail('The opening cash cannot be negative.');
            }
            $id = DB::insert('bl_sessions', ['session_no' => Seq::next('bl_session'), 'branch_id' => $branchId ?? MB::defaultBranch(),
                'station' => mb_substr(trim($station) ?: 'Front counter', 0, 40), 'cashier_id' => Auth::id(), 'opened_at' => MB::now(), 'opening_float' => r2($float)]);
            Audit::log('open', 'bill', 'session', $id, (string)DB::value('SELECT session_no FROM bl_sessions WHERE id = :id', ['id' => $id]),
                ['page_key' => 'bill.sessions', 'amount' => $float]);
            return $id;
        });
    }

    public static function cashMove(int $sessionId, string $dir, float $amount, string $reason): void
    {
        $s = DB::row("SELECT * FROM bl_sessions WHERE id = :id AND status = 'open'", ['id' => $sessionId]);
        if (!$s) {
            fail('The session is not open.');
        }
        if (!in_array($dir, ['in', 'out'], true) || $amount <= 0 || trim($reason) === '') {
            fail('Enter the amount and the reason.');
        }
        if ($dir === 'out' && $amount > self::sessionSummary($sessionId)['expected_cash'] + 0.004) {
            fail('There is not that much cash in the drawer.');
        }
        $id = DB::insert('bl_cash_moves', ['session_id' => $sessionId, 'direction' => $dir, 'amount' => r2($amount), 'reason' => mb_substr($reason, 0, 160), 'created_by' => Auth::id()]);
        Audit::log('cash_' . $dir, 'bill', 'session', $sessionId, $s['session_no'], ['page_key' => 'bill.sessions', 'amount' => $amount, 'reason' => $reason]);
    }

    /** Closes a drawer with the cash counted; a shortage or overage is posted to Cash Over and Short */
    public static function closeSession(int $sessionId, float $counted, string $note, string $denoms = ''): void
    {
        DB::tx(function () use ($sessionId, $counted, $note, $denoms) {
            $s = DB::row('SELECT * FROM bl_sessions WHERE id = :id FOR UPDATE', ['id' => $sessionId]);
            if (!$s || $s['status'] !== 'open') {
                fail('This session is not open.');
            }
            if ((int)$s['cashier_id'] !== (int)Auth::id() && !Access::can('bill.sessions', 'approve')) {
                fail('Only the cashier of this session or a supervisor can close it.');
            }
            if (DB::value("SELECT COUNT(*) FROM bl_tenders t JOIN bl_receipts r ON r.id = t.receipt_id WHERE r.session_id = :s AND t.status = 'pending_review'", ['s' => $sessionId])) {
                fail('Verify or reject the payments still waiting in this session first.');
            }
            $sum = self::sessionSummary($sessionId);
            $diff = r2($counted - $sum['expected_cash']);
            $txnId = null;
            if (abs($diff) >= 0.01) {
                $cashAcct = Accts::get('undeposited_funds');
                $os = Accts::get('cash_over_short');
                $txnId = Txn::save('journal', ['txn_date' => today(), 'memo' => 'Cash ' . ($diff < 0 ? 'short' : 'over') . ', cashier session ' . $s['session_no']], [
                    ['line_kind' => 'journal', 'account_id' => $diff < 0 ? $os : $cashAcct, 'amount' => abs($diff), 'description' => 'Session ' . $s['session_no'] . ' counted ' . money($counted) . ', expected ' . money($sum['expected_cash'])],
                    ['line_kind' => 'journal', 'account_id' => $diff < 0 ? $cashAcct : $os, 'amount' => -abs($diff), 'description' => 'Cash over and short'],
                ]);
                DB::insert('mb_postings', ['source_type' => 'session', 'source_id' => $sessionId, 'purpose' => 'over_short', 'txn_id' => $txnId, 'amount' => $diff, 'created_by' => Auth::id()]);
            }
            DB::update('bl_sessions', ['status' => 'closed', 'closed_at' => MB::now(), 'expected_cash' => $sum['expected_cash'], 'counted_cash' => r2($counted),
                'over_short' => $diff, 'close_note' => mb_substr($note, 0, 255) ?: null, 'denominations' => mb_substr($denoms, 0, 255) ?: null, 'over_short_txn_id' => $txnId],
                'id = :id', ['id' => $sessionId]);
            Audit::log('close', 'bill', 'session', $sessionId, $s['session_no'], ['page_key' => 'bill.sessions', 'amount' => $counted,
                'after' => ['expected' => $sum['expected_cash'], 'counted' => $counted, 'over_short' => $diff]]);
            if (abs($diff) >= 0.01) {
                Notify::send(null, 'approval', 'Cashier session ' . $s['session_no'] . ' closed ' . ($diff < 0 ? 'short' : 'over') . ' by ' . money(abs($diff)), 'Review it in Cashier Sessions.', 'bill.sessions', ['id' => $sessionId], null, 'bill.sessions');
            }
        });
    }

    // ================================================================== loyalty

    /** Points for what was paid on a collection (not for the walk-in profile), once per collection */
    public static function earnPoints(int $receiptId): void
    {
        $r = DB::row('SELECT * FROM bl_receipts WHERE id = :id', ['id' => $receiptId]);
        if (!$r || DB::value('SELECT is_walk_in FROM mb_customer_profiles WHERE customer_id = :c', ['c' => $r['customer_id']])) {
            return;
        }
        $per = max(1.0, MB::settingNum('cf_loyalty_peso_per_point'));
        $paid = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM bl_tenders WHERE receipt_id = :r AND status = 'posted' AND method_type <> 'voucher'", ['r' => $receiptId]);
        $pts = floor($paid / $per);
        if ($pts < 1) {
            return;
        }
        DB::run("INSERT INTO mb_loyalty_ledger (customer_id, business, points, reason, source_type, source_id, created_by)
                 VALUES (:c, NULL, :p, 'earn', 'bl_receipt', :r, :u)
                 ON DUPLICATE KEY UPDATE points = VALUES(points)", ['c' => $r['customer_id'], 'p' => $pts, 'r' => $receiptId, 'u' => Auth::id()]);
        self::syncPoints((int)$r['customer_id']);
    }

    public static function syncPoints(int $customerId): void
    {
        $sum = (float)DB::value('SELECT COALESCE(SUM(points),0) FROM mb_loyalty_ledger WHERE customer_id = :c', ['c' => $customerId]);
        DB::run('INSERT INTO mb_customer_profiles (customer_id, loyalty_points) VALUES (:c, :p) ON DUPLICATE KEY UPDATE loyalty_points = VALUES(loyalty_points)',
            ['c' => $customerId, 'p' => $sum]);
    }

    public static function points(int $customerId): float
    {
        return (float)(DB::value('SELECT loyalty_points FROM mb_customer_profiles WHERE customer_id = :c', ['c' => $customerId]) ?? 0);
    }
}
