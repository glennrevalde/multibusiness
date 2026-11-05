<?php
declare(strict_types=1);

/**
 * Refunds: money given back from a customer's credit (a cancelled booking's deposit, a cancelled order, an overpayment).
 * Anyone who may open this page requests one; a manager (approve right) approves it; the cashier pays it, cash out of
 * the open drawer, other methods from their account. Each paid refund is a Refund in the books against the payment.
 */
$pageKey = 'bill.refunds';
$tab = (string)g('tab', 'open');
$customerId = (int)(p('customer_id') ?: g('customer'));

ops_actions([
    'request' => function () use ($pageKey, $customerId) {
        Access::require($pageKey, 'create');
        $rid = Billing::requestRefund(['customer_id' => $customerId, 'amount' => to_num(p('amount')), 'reason' => (string)p('reason'),
            'method_id' => pint('method_id') ?: null, 'business' => MB::can((string)p('business')) ? (string)p('business') : null]);
        if (p('pay_now') === '1' && Access::can($pageKey, 'approve')) {
            Billing::payRefund($rid);
            return ['redirect' => url('bill.refunds', ['tab' => 'paid']), 'message' => 'Refund approved and paid.'];
        }
        return ['redirect' => url('bill.refunds'), 'message' => 'Refund requested. A manager approves it before it is paid.'];
    },
    'approve' => function () use ($pageKey) {
        Access::require($pageKey, 'approve');
        Billing::approveRefund(pint('id'), p('ok') === '1', (string)p('note'));
        return p('ok') === '1' ? 'Refund approved. The cashier can pay it now.' : 'Refund rejected.';
    },
    'pay' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        Billing::payRefund(pint('id'));
        return 'Refund paid and recorded in the books.';
    },
]);

$cust = $customerId ? DB::row('SELECT id, name, mobile FROM customers WHERE id = :id', ['id' => $customerId]) : null;
$credit = $cust ? Billing::creditOf($customerId) : 0.0;
$withCredit = [];
foreach (DB::all("SELECT DISTINCT t.customer_id AS id, c.name FROM transactions t JOIN bl_tenders bt ON bt.txn_id = t.id JOIN customers c ON c.id = t.customer_id
                   WHERE t.txn_type = 'payment' AND t.is_voided = 0 AND t.status = 'open' ORDER BY t.id DESC LIMIT 60") as $c) {
    $c['credit'] = Billing::creditOf((int)$c['id']);
    if ($c['credit'] > 0.004 && count($withCredit) < 15) {
        $withCredit[] = $c;
    }
}
layout_start('Refunds', ['subtitle' => 'Money given back from a customer\'s credit', 'actions' => page_btn('bill.sessions', [], 'Cashier sessions', 'btn-outline-secondary', 'safe')]);
?>
<div class="row g-3">
  <?php if (Access::can($pageKey, 'create')): ?>
  <div class="col-lg-4">
    <div class="card"><div class="card-header"><i class="bi bi-arrow-counterclockwise"></i> New refund</div><div class="card-body">
      <form method="get" class="mb-3"><input type="hidden" name="p" value="<?= h($pageKey) ?>"><input type="hidden" name="tab" value="<?= h($tab) ?>">
        <label class="form-label">Customer</label><select class="form-select" name="customer" data-combo onchange="this.form.submit()"><?= options(['' => 'Choose the customer'] + MB::customerOptions(), $customerId ?: '') ?></select></form>
      <?php if ($cust): ?>
        <div class="pay-sum mb-3"><span>Credit to refund</span><span class="grand"><?= h(peso($credit)) ?></span></div>
        <?php if ($credit > 0.004): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="request"><input type="hidden" name="customer_id" value="<?= (int)$customerId ?>">
          <div class="row g-2">
            <div class="col-6"><label class="form-label">Amount</label><input class="form-control text-end" name="amount" inputmode="decimal" value="<?= h(number_format($credit, 2, '.', '')) ?>" required></div>
            <div class="col-6"><label class="form-label">Pay by</label><select class="form-select" name="method_id"><?= options(DB::pairs("SELECT id, name FROM payment_methods WHERE is_active = 1 AND method_type IN ('cash','ewallet','bank') ORDER BY id")) ?></select></div>
            <div class="col-12"><label class="form-label">Business</label><select class="form-select" name="business"><?= options(['' => 'Not for one business'] + MB::bizOptions()) ?></select></div>
            <div class="col-12"><label class="form-label">Reason</label><input class="form-control" name="reason" placeholder="Booking cancelled within policy" required></div>
            <?php if (Access::can($pageKey, 'approve')): ?><div class="col-12"><label class="form-check"><input class="form-check-input" type="checkbox" name="pay_now" value="1"> <span class="form-check-label">Approve and pay now</span></label></div><?php endif; ?>
          </div>
          <button class="btn btn-primary mt-3" data-confirm="Refund this amount to <?= h($cust['name']) ?>?">Request refund</button></form>
        <?php else: ?>
        <p class="small text-muted mb-0">Nothing to refund. Credit appears when a paid booking, job or order is cancelled or reduced, or a payment is more than the invoice.</p>
        <?php endif; ?>
      <?php elseif ($withCredit): ?>
        <div class="small text-muted mb-1">Customers with credit</div>
        <ul class="list-unstyled mb-0"><?php foreach ($withCredit as $c): ?><li class="d-flex justify-content-between py-1"><a href="<?= h(url($pageKey, ['customer' => $c['id'], 'tab' => $tab])) ?>"><?= h($c['name']) ?></a><span class="num"><?= h(money($c['credit'])) ?></span></li><?php endforeach; ?></ul>
      <?php endif; ?>
    </div></div>
  </div>
  <?php endif; ?>
  <div class="col-lg-8">
    <?= ops_tabs(['open' => 'Waiting', 'paid' => 'Paid', 'rejected' => 'Rejected'], $tab) ?>
    <?php
    $st = ['open' => "('requested','approved')", 'paid' => "('paid')", 'rejected' => "('rejected')"][$tab] ?? "('requested','approved')";
    $rows = DB::all("SELECT f.*, c.name AS customer, u.full_name AS requester, a.full_name AS approver, pm.name AS method FROM bl_refunds f JOIN customers c ON c.id = f.customer_id
                       LEFT JOIN users u ON u.id = f.requested_by LEFT JOIN users a ON a.id = f.approved_by LEFT JOIN payment_methods pm ON pm.id = f.payment_method_id
                      WHERE f.status IN $st ORDER BY f.id DESC LIMIT 200");
    $canApprove = Access::can($pageKey, 'approve');
    $canPay = Access::can($pageKey, 'create');
    ?>
    <div class="card"><div class="table-responsive"><table class="table align-middle">
      <thead><tr><th>Refund</th><th>Customer</th><th>Reason</th><th>Method</th><th>Status</th><th class="text-end">Amount</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $f): ?><tr>
        <td><span class="ref"><?= h($f['refund_no']) ?></span><div class="small text-muted"><?= h(fdatetime($f['created_at'])) ?></div></td>
        <td><?= h($f['customer']) ?><?= $f['business'] ? '<div>' . MB::bizLabel($f['business']) . '</div>' : '' ?></td>
        <td class="small"><?= h($f['reason']) ?><div class="text-muted">by <?= h($f['requester'] ?? '') ?><?= $f['approver'] ? ', approved by ' . h($f['approver']) : '' ?></div></td>
        <td><?= h($f['method'] ?? 'Cash') ?></td><td><?= MB::status($f['status']) ?><?= $f['txn_id'] ? '<div>' . Txn::link((int)$f['txn_id'], 'Refund') . '</div>' : '' ?></td>
        <td class="num fw-semibold"><?= h(money($f['amount'])) ?></td>
        <td class="text-end text-nowrap">
          <?php if ($f['status'] === 'requested' && $canApprove): ?>
            <?= act_btn('approve', 'Approve', ['id' => $f['id'], 'ok' => 1], 'btn-outline-primary') ?>
            <?= act_btn('approve', 'Reject', ['id' => $f['id'], 'ok' => 0], 'btn-link text-danger', '', 'Reject refund ' . $f['refund_no'] . '?') ?>
          <?php endif; ?>
          <?php if ($f['status'] === 'approved' && $canPay): ?><?= act_btn('pay', 'Pay out', ['id' => $f['id']], 'btn-primary', 'cash', 'Pay ' . money($f['amount']) . ' to ' . $f['customer'] . ' now?' . ($f['method_type'] === 'cash' ? ' The cash comes out of your drawer.' : '')) ?><?php endif; ?>
        </td></tr><?php endforeach; ?>
      </tbody></table></div><?php if (!$rows): ?><?= empty_state($tab === 'open' ? 'No refunds waiting.' : 'Nothing here yet.', 'arrow-counterclockwise') ?><?php endif; ?></div>
  </div>
</div>
<?php
layout_end();
