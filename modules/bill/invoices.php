<?php
declare(strict_types=1);

/**
 * Invoices of the three businesses: one per booking, carwash job, coffee order, rental or membership, each the same
 * invoice as in Customers & A/R. Filter by business, status and date; open balances by customer; print a statement.
 */
$pageKey = 'bill.invoices';
$tab = (string)g('tab', 'list');
$biz = MB::bizFilter();
$status = (string)g('status', 'unpaid');
$from = gdate('from', date('Y-m-01', strtotime(today())));
$to = gdate('to', today());
$q = trim((string)g('q'));

layout_start('Invoices', ['subtitle' => 'Bookings, jobs and orders billed in the books',
    'actions' => page_btn('bill.checkout', [], 'Checkout', 'btn-primary', 'cash-coin') . ' ' . page_btn('cust.center', [], 'Customer Center', 'btn-outline-secondary', 'journal-text')]);
echo ops_tabs(['list' => 'Invoices', 'customers' => 'Open balances by customer'], $tab);

if ($tab === 'customers') {
    $p = [];
    $where = "i.status IN ('open','partial') AND " . MB::bizCond('i.business', $p);
    if ($biz) {
        $where .= ' AND i.business = :bz';
        $p['bz'] = $biz;
    }
    $rows = DB::all("SELECT c.id, c.name, c.mobile, COUNT(*) AS n, SUM(i.balance) AS bal, MIN(i.invoice_date) AS oldest,
                            SUM(CASE WHEN i.due_date < :t THEN i.balance ELSE 0 END) AS overdue,
                            GROUP_CONCAT(DISTINCT i.business) AS bizs
                       FROM bl_invoices i JOIN customers c ON c.id = i.customer_id WHERE $where GROUP BY c.id, c.name, c.mobile ORDER BY bal DESC", $p + ['t' => today()]);
    $tot = array_sum(array_column($rows, 'bal'));
    ?>
    <div class="toolbar"><?= biz_seg($biz) ?><span class="grow"></span><span class="small text-muted">Open <strong><?= h(peso($tot)) ?></strong> from <?= count($rows) ?> customer<?= count($rows) === 1 ? '' : 's' ?></span></div>
    <div class="card"><div class="table-responsive"><table class="table table-hover align-middle">
      <thead><tr><th>Customer</th><th>Businesses</th><th class="text-end">Invoices</th><th>Oldest</th><th class="text-end">Past due</th><th class="text-end">Balance</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?><tr><td><?= safe_link('crm.customers', ['a' => 'view', 'id' => $r['id']], $r['name']) ?><div class="small text-muted"><?= h($r['mobile'] ?? '') ?></div></td>
        <td class="text-nowrap"><?php foreach (array_filter(explode(',', (string)$r['bizs'])) as $b): ?><?= MB::bizLabel($b) ?> <?php endforeach; ?></td><td class="num"><?= (int)$r['n'] ?></td><td><?= h(fdate($r['oldest'])) ?></td>
        <td class="num <?= (float)$r['overdue'] > 0 ? 'text-danger' : '' ?>"><?= (float)$r['overdue'] > 0 ? h(money($r['overdue'])) : '' ?></td><td class="num fw-semibold"><?= h(money($r['bal'])) ?></td>
        <td class="text-end text-nowrap"><?= checkout_link((int)$r['id'], 'Collect', 'btn-outline-primary') ?> <a class="btn btn-sm btn-outline-secondary" href="<?= h(url('bill.print', ['doc' => 'statement', 'id' => $r['id'], 'back' => $pageKey])) ?>"><i class="bi bi-printer"></i> Statement</a></td></tr><?php endforeach; ?>
      </tbody></table></div><?php if (!$rows): ?><?= empty_state('Nobody owes anything.', 'check2-circle') ?><?php endif; ?></div>
    <?php
    layout_end();
    exit;
}

$p = [];
$where = MB::bizCond('i.business', $p);
if ($biz) {
    $where .= ' AND i.business = :bz';
    $p['bz'] = $biz;
}
if ($status === 'unpaid') {
    $where .= " AND i.status IN ('open','partial')";
} elseif ($status !== '') {
    $where .= ' AND i.status = :st';
    $p['st'] = $status;
}
if ($status !== 'unpaid') {
    $where .= ' AND i.invoice_date BETWEEN :a AND :b';
    $p += ['a' => $from, 'b' => $to];
}
if ($q !== '') {
    $where .= ' AND (i.invoice_no LIKE :q OR i.source_ref LIKE :q2 OR c.name LIKE :q3)';
    $p += ['q' => "%$q%", 'q2' => "%$q%", 'q3' => "%$q%"];
}
$agg = DB::row("SELECT COUNT(*) AS n, COALESCE(SUM(i.total),0) AS total, COALESCE(SUM(i.paid),0) AS paid, COALESCE(SUM(i.balance),0) AS bal
                  FROM bl_invoices i JOIN customers c ON c.id = i.customer_id WHERE $where AND i.status <> 'void'", $p);
$total = (int)DB::value("SELECT COUNT(*) FROM bl_invoices i JOIN customers c ON c.id = i.customer_id WHERE $where", $p);
$pg = page_no();
$rows = DB::all("SELECT i.*, c.name AS customer FROM bl_invoices i JOIN customers c ON c.id = i.customer_id WHERE $where ORDER BY i.invoice_date DESC, i.id DESC LIMIT 50 OFFSET " . (($pg - 1) * 50), $p);
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>"><input type="hidden" name="tab" value="list">
  <?php if ($biz): ?><input type="hidden" name="biz" value="<?= h($biz) ?>"><?php endif; ?>
  <input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Invoice, reference or customer">
  <select class="form-select form-select-sm" name="status"><?= options(['unpaid' => 'Unpaid (any date)', '' => 'All statuses', 'open' => 'Open', 'partial' => 'Partly paid', 'paid' => 'Paid', 'void' => 'Void'], $status) ?></select>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>">
  <button class="btn btn-sm btn-outline-secondary">Show</button><span class="grow"></span><?= biz_seg($biz) ?></form>
<div class="figures">
  <div class="stat"><div class="label">Invoices</div><div class="value"><?= (int)$agg['n'] ?></div><div class="note">not counting void</div></div>
  <div class="stat" data-accent="ok"><div class="label">Billed</div><div class="value"><?= h(peso($agg['total'])) ?></div><div class="note">VAT included</div></div>
  <div class="stat" data-accent="pb"><div class="label">Paid</div><div class="value"><?= h(peso($agg['paid'])) ?></div></div>
  <div class="stat" data-accent="warn"><div class="label">Balance</div><div class="value"><?= h(peso($agg['bal'])) ?></div></div>
</div>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle">
  <thead><tr><th>Invoice</th><th>Date</th><th>Business</th><th>For</th><th>Customer</th><th>Status</th><th class="text-end">Total</th><th class="text-end">Balance</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $i): $src = Billing::SOURCES[$i['source_type']] ?? null; ?><tr class="<?= $i['status'] === 'void' ? 'text-muted' : '' ?>">
    <td><?= Txn::link((int)$i['txn_id'], $i['invoice_no']) ?></td><td class="text-nowrap"><?= h(fdate($i['invoice_date'])) ?></td><td><?= MB::bizLabel($i['business']) ?></td>
    <td><?= $src ? safe_link($src[2], ['a' => 'view', 'id' => $i['source_id']], $i['source_ref']) . '<div class="small text-muted">' . h($src[1]) . '</div>' : h($i['source_ref']) ?></td>
    <td><?= h($i['customer']) ?></td><td><?= MB::status($i['status']) ?><?= (float)$i['deposit_required'] > 0 && (float)$i['paid'] < (float)$i['deposit_required'] && $i['status'] !== 'void' ? '<div class="small text-muted">deposit ' . h(money($i['deposit_required'])) . '</div>' : '' ?></td>
    <td class="num"><?= h(money($i['total'])) ?></td><td class="num fw-semibold"><?= (float)$i['balance'] > 0 ? h(money($i['balance'])) : '' ?></td>
    <td class="text-end"><?php if (in_array($i['status'], ['open', 'partial'], true)): ?><?= checkout_link((int)$i['customer_id'], 'Collect', 'btn-outline-primary', ['inv' => $i['id']]) ?><?php endif; ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No invoices for these filters.', 'file-earmark-text') ?><?php endif; ?></div>
<?= pager($total, 50, $pg) ?>
<?php
layout_end();
