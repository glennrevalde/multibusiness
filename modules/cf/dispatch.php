<?php
declare(strict_types=1);

/** Delivery Dispatch: orders to confirm, to assign, on the road; riders and the cash on delivery they hold. */
MB::requireBiz('cf');
$pageKey = 'cf.dispatch';

ops_actions([
    'accept' => function () {
        Access::require('cf.orders', 'edit');
        CF::accept((int)p('order'));
        return 'Accepted and sent to the bar.';
    },
    'assign' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        CF::deliveryStep((int)p('order'), 'assigned', ['rider_id' => (int)p('rider'), 'third_party' => (string)p('third_party'), 'third_party_ref' => (string)p('third_party_ref')]);
        return 'Rider assigned.';
    },
    'step' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        CF::deliveryStep((int)p('order'), (string)p('to'), ['reason' => (string)p('reason'), 'proof_name' => (string)p('proof_name'), 'cod_collected' => pnum('cod')]);
        return 'Delivery updated.';
    },
    'remit' => function () {
        Access::require('bill.checkout', 'create');
        CF::remit((int)p('rider'), pnum('received'), (string)p('note'), (string)p('idem'));
        return 'Remittance received into your drawer.';
    },
]);

$stage = fn(array $st) => DB::all("SELECT d.*, o.order_no, o.total, o.status AS order_status, o.created_at AS ordered_at, o.payment_mode, z.name AS zone, e.full_name AS rider
                                   FROM cf_deliveries d JOIN cf_orders o ON o.id = d.order_id LEFT JOIN cf_delivery_zones z ON z.id = d.zone_id LEFT JOIN mb_employees e ON e.id = d.rider_id
                                  WHERE d.status IN ('" . implode("','", $st) . "') ORDER BY o.created_at");
$cols = [
    'Confirm' => $stage(['pending_confirmation']),
    'At the bar' => $stage(['accepted', 'preparing']),
    'Ready to dispatch' => $stage(['ready_for_dispatch']),
    'On the road' => $stage(['assigned', 'picked_up', 'out_for_delivery']),
];
$riders = CF::riders();
$cash = [];
foreach ($riders as $rid => $name) {
    $cash[$rid] = array_sum(array_column(CF::riderCash($rid), 'cod_collected'));
}
$edit = Access::can($pageKey, 'edit');
layout_start('Delivery Dispatch', ['subtitle' => 'From confirmation to the doorstep']);
?>
<div class="row g-3">
  <?php foreach ($cols as $title => $rows): ?>
  <div class="col-md-6 col-xxl-3">
    <div class="sec-title mt-0"><h2><?= h($title) ?></h2><span class="sec-note"><?= count($rows) ?></span></div>
    <div class="d-flex flex-column gap-2">
      <?php foreach ($rows as $d): ?>
      <div class="tile"><div class="tile-body pt-3">
        <div class="d-flex justify-content-between"><a class="ref" href="<?= h(url('cf.orders', ['a' => 'view', 'id' => $d['order_id']])) ?>"><?= h($d['order_no']) ?></a><span class="small text-muted"><?= h(ago($d['ordered_at'])) ?></span></div>
        <div class="who mt-1"><?= h($d['contact_name']) ?> <span class="small text-muted"><?= h($d['contact_phone']) ?></span></div>
        <div class="small"><?= h($d['address']) ?></div><div class="small text-muted"><?= h($d['zone'] ?? '') ?><?= $d['est_dispatch_at'] ? ', dispatch by ' . h(MB::time($d['est_dispatch_at'])) : '' ?></div>
        <div class="small mt-1"><?= h(peso($d['total'])) ?> <?= $d['payment_mode'] === 'cod' ? '<strong class="text-warning">COD</strong>' : '<span class="text-success">prepaid</span>' ?> <?= MB::status($d['status']) ?></div>
        <?php if ($d['rider']): ?><div class="small">Rider <strong><?= h($d['rider']) ?></strong></div><?php elseif ($d['third_party']): ?><div class="small">Courier <?= h($d['third_party'] . ' ' . $d['third_party_ref']) ?></div><?php endif; ?>
      </div>
      <?php if ($edit): ?><div class="tile-foot">
        <?php if ($d['status'] === 'pending_confirmation'): ?><?= act_btn('accept', 'Accept order', ['order' => $d['order_id']], 'btn-primary', 'check2') ?><?php endif; ?>
        <?php if (in_array($d['status'], ['accepted', 'preparing', 'ready_for_dispatch'], true)): ?>
          <form method="post" class="d-flex gap-1 w-100"><?= csrf_field() ?><input type="hidden" name="act" value="assign"><input type="hidden" name="order" value="<?= (int)$d['order_id'] ?>">
            <select class="form-select form-select-sm" name="rider"><?= options(['' => 'Rider'] + $riders) ?></select><button class="btn btn-sm btn-outline-primary">Assign</button></form>
          <details class="small w-100"><summary class="text-muted">Use an outside courier</summary><form method="post" class="d-flex gap-1 mt-1"><?= csrf_field() ?><input type="hidden" name="act" value="assign"><input type="hidden" name="order" value="<?= (int)$d['order_id'] ?>">
            <input class="form-control form-control-sm" name="third_party" placeholder="Courier"><input class="form-control form-control-sm" name="third_party_ref" placeholder="Booking ref."><button class="btn btn-sm btn-outline-secondary">Hand over</button></form></details>
        <?php endif; ?>
        <?php if ($d['status'] === 'assigned'): ?><?= act_btn('step', 'Picked up', ['order' => $d['order_id'], 'to' => 'picked_up'], 'btn-outline-primary') ?><?php endif; ?>
        <?php if ($d['status'] === 'picked_up'): ?><?= act_btn('step', 'Out for delivery', ['order' => $d['order_id'], 'to' => 'out_for_delivery'], 'btn-outline-primary') ?><?php endif; ?>
      </div><?php endif; ?></div>
      <?php endforeach; ?>
      <?php if (!$rows): ?><div class="card"><div class="empty py-3 small">None</div></div><?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<div class="sec-title"><h2>Riders and cash on delivery</h2><span class="sec-note">Cash the riders hold until they remit it at the counter</span></div>
<div class="card"><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Rider</th><th class="text-end">Deliveries today</th><th class="text-end">COD held</th><th>Receive remittance</th></tr></thead><tbody>
  <?php foreach ($riders as $rid => $name): ?>
    <tr><td class="fw-semibold"><?= h($name) ?></td><td class="num"><?= (int)DB::value("SELECT COUNT(*) FROM cf_deliveries WHERE rider_id = :r AND DATE(delivered_at) = :d", ['r' => $rid, 'd' => today()]) ?></td>
      <td class="num <?= $cash[$rid] > 0 ? 'fw-semibold' : 'text-muted' ?>"><?= h(money($cash[$rid])) ?></td>
      <td><?php if ($cash[$rid] > 0 && Access::can('bill.checkout', 'create')): ?><form method="post" class="d-flex gap-1"><?= csrf_field() ?><?= MB::keyField() ?><input type="hidden" name="act" value="remit"><input type="hidden" name="rider" value="<?= (int)$rid ?>">
        <input class="form-control form-control-sm" style="max-width:120px" type="number" step="0.01" name="received" value="<?= h((string)$cash[$rid]) ?>"><input class="form-control form-control-sm" name="note" placeholder="Note"><button class="btn btn-sm btn-primary">Receive</button></form><?php else: ?><span class="small text-muted">Nothing to remit</span><?php endif; ?></td></tr>
  <?php endforeach; ?>
</tbody></table></div></div>
<?php
layout_end();
