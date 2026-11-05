<?php
declare(strict_types=1);

/**
 * Printed documents: payment receipt, booking confirmation, carwash job order, coffee order receipt and the customer's
 * billing statement, on a 58 mm or 80 mm roll or A4. The business header and the registration lines come from Business
 * Settings; nothing claims BIR accreditation unless the permit line there is filled in.
 */
$doc = (string)g('doc', 'receipt');
$id = (int)g('id');
$w = in_array(g('w'), ['58', '80', 'a4'], true) ? g('w') : MB::setting('receipt_width');
$back = (string)g('back');
$company = Settings::get('company_name');
$branch = DB::row('SELECT * FROM mb_branches WHERE is_active = 1 ORDER BY id LIMIT 1');
$line = fn(string $l, string $r, string $cls = '') => '<tr class="' . $cls . '"><td>' . $l . '</td><td class="r">' . $r . '</td></tr>';

$head = function (?string $biz, string $title) use ($company, $branch) {
    $b = $biz ? MB::biz($biz) : null;
    $h = '<div class="c"><div class="big">' . h($company) . '</div>';
    if ($b && $b['receipt_header']) {
        $h .= '<div>' . h($b['receipt_header']) . '</div>';
    } elseif ($b) {
        $h .= '<div>' . h($b['name']) . '</div>';
    }
    $h .= '<div>' . h($branch['address'] ?? Settings::get('company_address')) . '</div><div>TIN ' . h(Settings::get('company_tin')) . (MB::setting('vat_registered') === '1' ? ' VAT Reg.' : ' Non-VAT') . '</div>';
    if (MB::setting('receipt_permit') !== '') {
        $h .= '<div>' . h(MB::setting('receipt_permit')) . '</div>';
    }
    return $h . '<hr><div class="big">' . h($title) . '</div></div>';
};
$foot = function () {
    $vat = MB::setting('vat_registered') === '1' ? '' : '';
    return '<hr><div class="c">' . nl2br(h(MB::setting('receipt_footer'))) . '</div><div class="c" style="margin-top:6px">Printed ' . h(date('M j, Y g:i A', MB::ts())) . '</div>';
};
$vatLines = function (float $total, float $tax) use ($line) {
    if (MB::setting('vat_registered') !== '1') {
        return '';
    }
    return $line('VATable sales', money($total - $tax)) . $line('VAT 12%', money($tax));
};

$body = '';
$title = 'Document';
switch ($doc) {
    case 'receipt':
        Access::require('bill.print', 'print');
        $r = DB::row('SELECT r.*, c.name AS customer, u.full_name AS cashier FROM bl_receipts r JOIN customers c ON c.id = r.customer_id LEFT JOIN users u ON u.id = r.created_by WHERE r.id = :id', ['id' => $id]);
        if (!$r) {
            fail('Receipt not found.');
        }
        $title = 'Receipt ' . $r['receipt_no'];
        $allocs = DB::all('SELECT a.amount, i.invoice_no, i.business, i.source_ref, i.total, i.tax, i.balance, i.source_type FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id
                            JOIN bl_invoices i ON i.id = a.invoice_id WHERE t.receipt_id = :r', ['r' => $id]);
        $tenders = DB::all('SELECT t.*, pm.name FROM bl_tenders t JOIN payment_methods pm ON pm.id = t.payment_method_id WHERE t.receipt_id = :r', ['r' => $id]);
        $bizs = array_unique(array_column($allocs, 'business'));
        $body = $head(count($bizs) === 1 ? $bizs[0] : null, Settings::get('pos_receipt_title_payment') ?: 'ACKNOWLEDGEMENT RECEIPT')
            . '<table>' . $line('No.', h($r['receipt_no'])) . $line('Date', h(date('M j, Y g:i A', strtotime($r['created_at'])))) . $line('Customer', h($r['customer'])) . $line('Cashier', h($r['cashier'] ?? 'Online')) . '</table><hr>'
            . '<table>';
        $byInv = [];
        foreach ($allocs as $a) {
            $byInv[$a['invoice_no']] = ($byInv[$a['invoice_no']] ?? $a + ['paid' => 0]);
            $byInv[$a['invoice_no']]['paid'] += (float)$a['amount'];
        }
        foreach ($byInv as $no => $a) {
            $body .= $line(h(MB::name($a['business'])) . ' ' . h($no) . '<br><small>' . h($a['source_ref']) . '</small>', money($a['paid']));
        }
        $body .= $line('<b>Total paid</b>', '<b>' . money($r['amount']) . '</b>') . '</table><hr><table>';
        foreach ($tenders as $t) {
            $body .= $line(h($t['name']) . ($t['reference'] ? '<br><small>Ref ' . h($t['reference']) . '</small>' : '') . ($t['status'] !== 'posted' ? '<br><small>' . h(MB::statusText($t['status'])) . '</small>' : ''), money($t['amount'] + ($t['method_type'] === 'cash' ? (float)$r['change_given'] : 0)));
        }
        if ((float)$r['change_given'] > 0) {
            $body .= $line('Change', money($r['change_given']));
        }
        $body .= '</table>';
        foreach ($byInv as $no => $a) {
            if ((float)$a['balance'] > 0.004) {
                $body .= '<div>' . h($no) . ' balance: ' . money($a['balance']) . '</div>';
            }
        }
        if ($r['note']) {
            $body .= '<div>' . h($r['note']) . '</div>';
        }
        if ($r['status'] === 'void') {
            $body .= '<div class="c big">VOID</div>';
        }
        $body .= $foot();
        break;

    case 'booking':
        Access::require('pb.reservations', 'print');
        $r = PB::get($id);
        $title = 'Booking ' . $r['ref_no'];
        $inv = Billing::invoiceFor('pb_reservation', $id);
        $body = $head('pb', 'BOOKING CONFIRMATION') . '<table>' . $line('Reference', h($r['ref_no'])) . $line('Customer', h($r['customer_name'])) . $line('Court', h($r['court_name']))
            . $line('Date', h(date('D M j, Y', strtotime($r['starts_at'])))) . $line('Time', h(MB::time($r['starts_at']) . ' - ' . MB::time($r['ends_at']))) . $line('Players', (string)(int)$r['players'])
            . $line('Status', h(MB::statusText($r['status']))) . '</table><hr><table>' . $line('Court time (' . h($r['rate_name']) . ')', money($r['court_amount']));
        if ((float)$r['discount'] > 0) {
            $body .= $line('Discount', '-' . money($r['discount']));
        }
        foreach (DB::all('SELECT * FROM pb_reservation_charges WHERE reservation_id = :r AND is_void = 0', ['r' => $id]) as $c) {
            $body .= $line(h($c['description']), money($c['amount']));
        }
        $body .= $line('<b>Total</b>', '<b>' . money($r['total']) . '</b>') . ($inv ? $line('Paid', money($inv['paid'])) . $line('Balance', money($inv['balance'])) : '') . '</table>'
            . '<hr><div>Please arrive 10 minutes early. Free cancellation up to ' . (int)MB::setting('pb_cancel_free_hours') . ' hours before the start; later, ' . (int)MB::setting('pb_cancel_fee_pct') . '% of the court fee is charged.</div>' . $foot();
        break;

    case 'job':
        Access::require('cw.jobs', 'view');
        $j = CW::job($id);
        $title = 'Job ' . $j['job_no'];
        $inv = Billing::invoiceFor('cw_job', $id);
        $body = $head('cw', 'CARWASH JOB ORDER') . '<div class="c big">' . h($j['queue_no']) . '</div><table>' . $line('Job no.', h($j['job_no'])) . $line('Plate', h($j['plate_no']))
            . $line('Vehicle', h(trim($j['brand'] . ' ' . $j['model'] . ' ' . $j['color']) . ' ' . $j['class_name'])) . $line('Customer', h($j['customer_name'])) . $line('Arrived', h(date('M j g:i A', strtotime($j['arrived_at'])))) . '</table><hr><table>';
        foreach (DB::all('SELECT * FROM cw_job_services WHERE job_id = :j AND is_void = 0', ['j' => $id]) as $s) {
            $body .= $line(h($s['name']), money($s['price']));
        }
        if ((float)$j['discount'] > 0) {
            $body .= $line((int)$j['is_complimentary'] ? 'Complimentary' : 'Discount', '-' . money($j['discount']));
        }
        $body .= $line('<b>Total</b>', '<b>' . money($j['total']) . '</b>') . ($inv ? $vatLines((float)$inv['total'], (float)$inv['tax']) . $line('Paid', money($inv['paid'])) . $line('Balance', money($inv['balance'])) : '') . '</table>'
            . '<hr><div>Remove valuables. We are not liable for items left in the vehicle.</div>' . $foot();
        break;

    case 'order':
        Access::require('cf.orders', 'view');
        $o = DB::row('SELECT o.*, c.name AS customer FROM cf_orders o JOIN customers c ON c.id = o.customer_id WHERE o.id = :id', ['id' => $id]);
        $title = 'Order ' . $o['order_no'];
        $inv = Billing::invoiceFor('cf_order', $id);
        $body = $head('cf', 'ORDER ' . strtoupper(CF::ORDER_TYPES[$o['order_type']] ?? '')) . '<div class="c big">' . h($o['order_no']) . '</div><table>' . $line('Date', h(date('M j, Y g:i A', strtotime($o['created_at']))))
            . $line('Customer', h($o['customer_name'] ?: $o['customer'])) . '</table><hr><table>';
        foreach (DB::all("SELECT * FROM cf_order_items WHERE order_id = :o AND status <> 'cancelled'", ['o' => $id]) as $it) {
            $mods = DB::column('SELECT name FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $it['id']]);
            $body .= $line((int)$it['qty'] . ' x ' . h($it['name'] . ' ' . $it['variant_name']) . ($it['temp'] ? ' (' . h($it['temp']) . ')' : '') . ($mods ? '<br><small>' . h(implode(', ', $mods)) . '</small>' : ''), money($it['amount']));
        }
        if ((float)$o['discount'] > 0) {
            $body .= $line('Discount<br><small>' . h($o['promo_note']) . '</small>', '-' . money($o['discount']));
        }
        if ((float)$o['delivery_fee'] > 0) {
            $body .= $line('Delivery fee', money($o['delivery_fee']));
        }
        $body .= $line('<b>Total</b>', '<b>' . money($o['total']) . '</b>') . ($inv ? $vatLines((float)$inv['total'], (float)$inv['tax']) . $line('Paid', money($inv['paid'])) : '') . '</table>' . $foot();
        break;

    case 'statement':
        Access::require('bill.invoices', 'view');
        $c = DB::row('SELECT * FROM customers WHERE id = :id', ['id' => $id]);
        $title = 'Statement ' . $c['name'];
        $rows = DB::all("SELECT * FROM bl_invoices WHERE customer_id = :c AND status IN ('open','partial') ORDER BY invoice_date", ['c' => $id]);
        $w = 'a4';
        $body = $head(null, 'BILLING STATEMENT') . '<table>' . $line('Customer', h($c['name'])) . $line('Address', h($c['billing_address'] ?? '')) . $line('As of', h(fdate(today()))) . '</table><hr>'
            . '<table><tr><td><b>Date</b></td><td><b>Invoice</b></td><td><b>For</b></td><td class="r"><b>Total</b></td><td class="r"><b>Paid</b></td><td class="r"><b>Balance</b></td></tr>';
        $tot = 0.0;
        foreach ($rows as $i) {
            $tot += (float)$i['balance'];
            $body .= '<tr><td>' . h(fdate($i['invoice_date'])) . '</td><td>' . h($i['invoice_no']) . '</td><td>' . h(MB::name($i['business']) . ' ' . $i['source_ref']) . '</td><td class="r">' . money($i['total'])
                . '</td><td class="r">' . money($i['paid']) . '</td><td class="r">' . money($i['balance']) . '</td></tr>';
        }
        $body .= '<tr><td colspan="5"><b>Amount due</b></td><td class="r"><b>' . money($tot) . '</b></td></tr></table>' . $foot();
        break;
    default:
        fail('Unknown document.');
}

layout_start($title, ['bare' => true, 'no_title' => true, 'body_class' => 'print-receipt']);
?>
<div class="d-flex flex-wrap gap-2 justify-content-center align-items-center mb-3 no-print">
  <button class="btn btn-primary btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
  <div class="seg"><?php foreach (['58' => '58 mm', '80' => '80 mm', 'a4' => 'A4'] as $k => $l): ?><a class="<?= $w === (string)$k ? 'on' : '' ?>" href="<?= h(current_url(['w' => $k])) ?>"><?= $l ?></a><?php endforeach; ?></div>
  <?php if ($back !== '' && Access::pageDef($back)): ?><a class="btn btn-outline-secondary btn-sm" href="<?= h(url($back)) ?>">Back</a><?php endif; ?>
  <a class="btn btn-outline-secondary btn-sm" href="<?= h(url('home.dashboard')) ?>">Dashboard</a>
</div>
<div class="receipt w<?= h($w) ?>"><?= $body ?></div>
<?php
layout_end();
