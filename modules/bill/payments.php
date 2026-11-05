<?php
declare(strict_types=1);

/**
 * Collections & Verification: every payment received across the three businesses (counter, online, rider remittance),
 * the e-wallet and bank references waiting to be checked, and voiding a collection taken by mistake while its drawer is
 * still open. Each tender is a Customer Payment in the books; the link opens it there.
 */
$pageKey = 'bill.payments';
$a = (string)g('a', 'list');
$tab = (string)g('tab', 'all');
$id = (int)(p('id') ?: g('id'));

ops_actions([
    'verify' => function () use ($pageKey) {
        Access::require($pageKey, 'approve');
        Billing::verify(pint('tender'), p('ok') === '1', (string)p('note'));
        return p('ok') === '1' ? 'Payment verified and posted to the books.' : 'Payment rejected. The invoice stays open.';
    },
    'void' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'delete');
        Billing::voidReceipt($id, (string)p('reason'));
        return 'Collection voided. Its payments were voided in the books and the invoices are open again.';
    },
]);

if ($a === 'view') {
    $r = DB::row('SELECT r.*, c.name AS customer, u.full_name AS cashier, s.session_no, s.status AS session_status FROM bl_receipts r JOIN customers c ON c.id = r.customer_id
                  LEFT JOIN users u ON u.id = r.created_by LEFT JOIN bl_sessions s ON s.id = r.session_id WHERE r.id = :id', ['id' => $id]);
    if (!$r) {
        flash('warning', 'Collection not found.');
        redirect(url($pageKey));
    }
    $tenders = DB::all('SELECT t.*, pm.name, u.full_name AS verifier FROM bl_tenders t JOIN payment_methods pm ON pm.id = t.payment_method_id LEFT JOIN users u ON u.id = t.verified_by WHERE t.receipt_id = :r ORDER BY t.id', ['r' => $id]);
    $allocs = DB::all('SELECT a.amount, a.tender_id, i.* FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id JOIN bl_invoices i ON i.id = a.invoice_id WHERE t.receipt_id = :r ORDER BY i.id', ['r' => $id]);
    $canVoid = Access::can($pageKey, 'delete') && $r['status'] !== 'void' && (!$r['session_id'] || $r['session_status'] === 'open');
    layout_start('Collection ' . $r['receipt_no'], ['subtitle' => $r['customer'] . ', ' . fdatetime($r['created_at']) . ', ' . ucfirst($r['channel']),
        'actions' => page_btn('bill.print', ['doc' => 'receipt', 'id' => $id, 'back' => $pageKey], 'Print receipt', 'btn-outline-secondary', 'printer') . ' ' . btn_link(url($pageKey), 'All collections', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="row g-3">
      <div class="col-lg-7">
        <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between gap-3">
          <div><div class="small text-muted">Status</div><div class="fs-5"><?= MB::status($r['status']) ?></div></div>
          <div><div class="small text-muted">Customer</div><div><?= safe_link('crm.customers', ['a' => 'view', 'id' => $r['customer_id']], $r['customer']) ?></div></div>
          <div><div class="small text-muted">Received by</div><div><?= h($r['cashier'] ?? 'Online') ?><?= $r['session_no'] ? ' <a class="small" href="' . h(url('bill.sessions', ['a' => 'view', 'id' => $r['session_id']])) . '">' . h($r['session_no']) . '</a>' : '' ?></div></div>
          <div class="text-end"><div class="small text-muted">Amount</div><div class="big-num"><?= h(peso($r['amount'])) ?></div><?= (float)$r['change_given'] > 0 ? '<div class="small text-muted">Tendered ' . h(peso($r['tendered'])) . ', change ' . h(peso($r['change_given'])) . '</div>' : '' ?></div>
        </div></div>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-wallet2"></i> Tenders</div><div class="table-responsive"><table class="table table-sm align-middle">
          <thead><tr><th>Method</th><th>Reference</th><th>Status</th><th>In the books</th><th class="text-end">Amount</th></tr></thead><tbody>
          <?php foreach ($tenders as $t): ?><tr><td><?= h($t['name']) ?></td><td class="mono small"><?= h($t['reference'] ?? '') ?><?= $t['proof_file'] ? ' <a href="' . h(url('file.upload', ['f' => $t['proof_file']])) . '" target="_blank">proof</a>' : '' ?></td>
            <td><?= MB::status($t['status']) ?><?= $t['verifier'] ? '<div class="small text-muted">' . h($t['verifier'] . ', ' . MB::time($t['verified_at'])) . '</div>' : '' ?><?= $t['reject_reason'] ? '<div class="small text-danger">' . h($t['reject_reason']) . '</div>' : '' ?></td>
            <td><?= $t['txn_id'] ? Txn::link((int)$t['txn_id'], 'Payment') : '<span class="muted">not posted</span>' ?></td><td class="num"><?= h(money($t['amount'])) ?></td></tr>
            <?php if ($t['status'] === 'pending_review' && Access::can($pageKey, 'approve')): ?><tr><td colspan="5"><div class="d-flex flex-wrap gap-2">
              <?= act_btn('verify', 'Verified, post it', ['tender' => $t['id'], 'ok' => 1], 'btn-primary', 'check2') ?>
              <form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="act" value="verify"><input type="hidden" name="tender" value="<?= (int)$t['id'] ?>"><input type="hidden" name="ok" value="0">
                <input class="form-control form-control-sm" name="note" placeholder="Why it is rejected" required><button class="btn btn-sm btn-outline-danger">Reject</button></form></div></td></tr><?php endif; ?>
          <?php endforeach; ?></tbody></table></div></div>
        <div class="card"><div class="card-header"><i class="bi bi-file-earmark-text"></i> Applied to</div><div class="table-responsive"><table class="table table-sm">
          <thead><tr><th>Business</th><th>Invoice</th><th>For</th><th class="text-end">Applied</th><th class="text-end">Invoice balance</th></tr></thead><tbody>
          <?php foreach ($allocs as $i): $src = Billing::SOURCES[$i['source_type']] ?? null; ?><tr><td><?= MB::bizLabel($i['business']) ?></td><td><?= Txn::link((int)$i['txn_id'], $i['invoice_no']) ?></td>
            <td><?= $src ? safe_link($src[2], ['a' => 'view', 'id' => $i['source_id']], $src[1] . ' ' . $i['source_ref']) : h($i['source_ref']) ?></td><td class="num"><?= h(money($i['amount'])) ?></td><td class="num"><?= h(money($i['balance'])) ?></td></tr><?php endforeach; ?>
          </tbody></table></div></div>
      </div>
      <div class="col-lg-5">
        <?php if ($r['note']): ?><div class="card mb-3"><div class="card-body"><div class="small text-muted">Note</div><?= h($r['note']) ?></div></div><?php endif; ?>
        <?php if ($r['status'] === 'void'): ?><div class="alert alert-secondary">Voided <?= h(fdatetime($r['voided_at'])) ?>: <?= h($r['void_reason']) ?></div><?php endif; ?>
        <?php if ($canVoid): ?>
        <div class="card"><div class="card-header"><i class="bi bi-x-octagon"></i> Void this collection</div><div class="card-body">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="void"><input type="hidden" name="id" value="<?= $id ?>">
            <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (wrong customer, wrong amount)" required>
            <p class="small text-muted">Use this only for a mistake while the drawer is still open: the payments are voided in the books, the invoices open again and points earned are taken back. Money given back to a customer is a refund instead.</p>
            <button class="btn btn-sm btn-outline-danger" data-confirm="Void collection <?= h($r['receipt_no']) ?>?">Void collection</button></form></div></div>
        <?php elseif ($r['status'] !== 'void' && $r['session_status'] && $r['session_status'] !== 'open'): ?>
        <p class="small text-muted">The drawer of this collection is closed. To give money back, record a refund.</p>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ---------------------------------------------------------------- list
$from = gdate('from', today());
$to = gdate('to', today());
$biz = MB::bizFilter();
$q = trim((string)g('q'));
$method = gint('method');
$pending = (int)DB::value("SELECT COUNT(*) FROM bl_tenders WHERE status = 'pending_review'");

layout_start('Collections & Verification', ['actions' => page_btn('bill.checkout', [], 'Checkout', 'btn-primary', 'cash-coin')]);
echo ops_tabs(['all' => 'Collections', 'review' => 'For verification' . ($pending ? ' (' . $pending . ')' : '')], $tab);

if ($tab === 'review') {
    $rows = DB::all("SELECT t.*, pm.name AS method, r.receipt_no, r.channel, r.created_at AS received_at, r.customer_id, c.name AS customer,
                            (SELECT GROUP_CONCAT(DISTINCT CONCAT(i.business, ':', i.source_ref) SEPARATOR ', ') FROM bl_allocations a JOIN bl_invoices i ON i.id = a.invoice_id WHERE a.tender_id = t.id) AS what
                       FROM bl_tenders t JOIN bl_receipts r ON r.id = t.receipt_id JOIN payment_methods pm ON pm.id = t.payment_method_id JOIN customers c ON c.id = r.customer_id
                      WHERE t.status = 'pending_review' ORDER BY t.id");
    $canApprove = Access::can($pageKey, 'approve');
    ?>
    <p class="small text-muted">References sent with online bookings and orders, and bank transfers taken at the counter. Check each one against the e-wallet or bank statement before posting it. A booking held for payment is confirmed once its deposit is verified.</p>
    <div class="card"><div class="table-responsive"><table class="table align-middle">
      <thead><tr><th>Received</th><th>Customer</th><th>For</th><th>Method</th><th>Reference</th><th class="text-end">Amount</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $t): ?><tr>
        <td class="text-nowrap"><a class="ref" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $t['receipt_id']])) ?>"><?= h($t['receipt_no']) ?></a><div class="small text-muted"><?= h(ago($t['received_at'])) ?>, <?= h($t['channel']) ?></div></td>
        <td><?= h($t['customer']) ?></td><td class="small"><?php foreach (explode(', ', (string)$t['what']) as $w): if ($w === '') continue; [$b, $ref] = explode(':', $w, 2); ?><div><?= MB::bizLabel($b) ?> <?= h($ref) ?></div><?php endforeach; ?></td>
        <td><?= h($t['method']) ?></td><td class="mono"><?= h($t['reference'] ?? '') ?><?= $t['proof_file'] ? ' <a class="small" href="' . h(url('file.upload', ['f' => $t['proof_file']])) . '" target="_blank">proof</a>' : '' ?></td>
        <td class="num fw-semibold"><?= h(money($t['amount'])) ?></td>
        <td class="text-end text-nowrap"><?php if ($canApprove): ?><?= act_btn('verify', 'Verified', ['tender' => $t['id'], 'ok' => 1], 'btn-primary', 'check2', 'Post ' . money($t['amount']) . ' from ' . $t['customer'] . ' as received?') ?>
          <a class="btn btn-sm btn-outline-danger" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $t['receipt_id']])) ?>">Reject</a><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php if (!$rows): ?><?= empty_state('Nothing waiting for verification.', 'patch-check') ?><?php endif; ?></div>
    <?php
    layout_end();
    exit;
}

$p = ['a' => $from . ' 00:00:00', 'b' => $to . ' 23:59:59'];
$where = 'r.created_at BETWEEN :a AND :b';
if ($q !== '') {
    $where .= ' AND (r.receipt_no LIKE :q OR c.name LIKE :q2 OR EXISTS (SELECT 1 FROM bl_tenders x WHERE x.receipt_id = r.id AND x.reference LIKE :q3))';
    $p += ['q' => "%$q%", 'q2' => "%$q%", 'q3' => "%$q%"];
}
if ($method) {
    $where .= ' AND EXISTS (SELECT 1 FROM bl_tenders x WHERE x.receipt_id = r.id AND x.payment_method_id = :m)';
    $p['m'] = $method;
}
if ($biz) {
    $where .= ' AND EXISTS (SELECT 1 FROM bl_tenders x JOIN bl_allocations a ON a.tender_id = x.id JOIN bl_invoices i ON i.id = a.invoice_id WHERE x.receipt_id = r.id AND i.business = :bz)';
    $p['bz'] = $biz;
}
$bc = MB::bizCond('i.business', $p);
if ($bc !== '1 = 1') {
    $where .= " AND EXISTS (SELECT 1 FROM bl_tenders x JOIN bl_allocations a ON a.tender_id = x.id JOIN bl_invoices i ON i.id = a.invoice_id WHERE x.receipt_id = r.id AND $bc)";
}
$total = (int)DB::value("SELECT COUNT(*) FROM bl_receipts r JOIN customers c ON c.id = r.customer_id WHERE $where", $p);
$byMethod = DB::all("SELECT pm.name, SUM(t.amount) AS amt, COUNT(*) AS n FROM bl_tenders t JOIN bl_receipts r ON r.id = t.receipt_id JOIN customers c ON c.id = r.customer_id
                      JOIN payment_methods pm ON pm.id = t.payment_method_id WHERE $where AND t.status = 'posted' GROUP BY pm.id, pm.name ORDER BY amt DESC", $p);
$pg = page_no();
$rows = DB::all("SELECT r.*, c.name AS customer, u.full_name AS cashier,
                        (SELECT GROUP_CONCAT(DISTINCT pm.name SEPARATOR ', ') FROM bl_tenders t JOIN payment_methods pm ON pm.id = t.payment_method_id WHERE t.receipt_id = r.id) AS methods,
                        (SELECT GROUP_CONCAT(DISTINCT i.business) FROM bl_tenders t JOIN bl_allocations a ON a.tender_id = t.id JOIN bl_invoices i ON i.id = a.invoice_id WHERE t.receipt_id = r.id) AS bizs
                   FROM bl_receipts r JOIN customers c ON c.id = r.customer_id LEFT JOIN users u ON u.id = r.created_by WHERE $where ORDER BY r.id DESC LIMIT 50 OFFSET " . (($pg - 1) * 50), $p);
$sumAll = array_sum(array_column($byMethod, 'amt'));
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Receipt, customer or reference">
  <select class="form-select form-select-sm" name="method"><?= options(['' => 'All methods'] + DB::pairs('SELECT id, name FROM payment_methods WHERE is_active = 1 ORDER BY name'), $method ?: '') ?></select>
  <?php if (count(MB::bizOptions()) > 1): ?><select class="form-select form-select-sm" name="biz"><?= options(['' => 'All businesses'] + MB::bizOptions(), (string)$biz) ?></select><?php endif; ?>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>">
  <button class="btn btn-sm btn-outline-secondary">Show</button></form>
<?php if ($byMethod): ?>
<div class="figures">
  <div class="stat" data-accent="ok"><div class="label">Posted collections</div><div class="value" data-count="<?= h((string)$sumAll) ?>" data-prefix="₱" data-dec="2"><?= h(peso($sumAll)) ?></div><div class="note"><?= h(fdate($from)) ?><?= $to !== $from ? ' to ' . h(fdate($to)) : '' ?></div></div>
  <?php foreach (array_slice($byMethod, 0, 4) as $m): ?><div class="stat"><div class="label"><?= h($m['name']) ?></div><div class="value"><?= h(peso($m['amt'])) ?></div><div class="note"><?= (int)$m['n'] ?> payment<?= (int)$m['n'] === 1 ? '' : 's' ?></div></div><?php endforeach; ?>
</div>
<?php endif; ?>
<div class="card"><div class="table-responsive"><table class="table table-hover">
  <thead><tr><th>Receipt</th><th>Time</th><th>Customer</th><th>For</th><th>Method</th><th>By</th><th>Status</th><th class="text-end">Amount</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr class="<?= $r['status'] === 'void' ? 'text-muted' : '' ?>">
    <td><a class="ref" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['receipt_no']) ?></a></td><td class="text-nowrap"><?= h(date('M j, g:i A', strtotime($r['created_at']))) ?></td>
    <td><?= h($r['customer']) ?></td><td class="text-nowrap"><?php foreach (array_filter(explode(',', (string)$r['bizs'])) as $b): ?><?= MB::bizLabel($b) ?> <?php endforeach; ?></td>
    <td class="small"><?= h($r['methods'] ?? '') ?></td><td class="small"><?= h($r['cashier'] ?? ucfirst($r['channel'])) ?></td><td><?= MB::status($r['status']) ?></td><td class="num"><?= h(money($r['amount'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No collections for these filters.', 'receipt') ?><?php endif; ?></div>
<?= pager($total, 50, $pg) ?>
<?php
layout_end();
