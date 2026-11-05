<?php
declare(strict_types=1);

/** My Deliveries: a rider sees only their own deliveries, marks pick-up and delivery with proof, and sees the cash they hold. */
$rider = CF::riderOfUser();
$pageKey = 'cf.rider';
if (!$rider && !Access::isAdmin()) {
    layout_start('My Deliveries');
    echo '<div class="card">' . empty_state('Your log-in is not linked to a rider in Employees. Ask your manager to link it.', 'bicycle') . '</div>';
    layout_end();
    exit;
}
$riderId = $rider ? (int)$rider['id'] : (int)g('rider', (string)array_key_first(CF::riders()));
$own = function (int $orderId) use ($riderId) {
    if (!DB::value('SELECT id FROM cf_deliveries WHERE order_id = :o AND rider_id = :r', ['o' => $orderId, 'r' => $riderId])) {
        fail('This delivery is not assigned to you.');
    }
};
ops_actions([
    'step' => function () use ($own, $pageKey) {
        Access::require($pageKey, 'edit');
        $own((int)p('order'));
        $to = (string)p('to');
        $proof = $to === 'delivered' ? MB::saveUpload('proof', 'proofs') : null;
        CF::deliveryStep((int)p('order'), $to, ['reason' => (string)p('reason'), 'proof_name' => (string)p('proof_name'), 'proof_file' => $proof, 'cod_collected' => pnum('cod')]);
        return ['picked_up' => 'Picked up. Ride safe.', 'out_for_delivery' => 'On the way.', 'delivered' => 'Delivered. Thank you!', 'failed' => 'Recorded as failed; bring the order back.'][$to] ?? 'Updated.';
    },
]);
$active = DB::all("SELECT d.*, o.order_no, o.total, o.payment_mode, o.status AS order_status, z.name AS zone FROM cf_deliveries d JOIN cf_orders o ON o.id = d.order_id
                    LEFT JOIN cf_delivery_zones z ON z.id = d.zone_id WHERE d.rider_id = :r AND d.status IN ('assigned','picked_up','out_for_delivery') ORDER BY d.assigned_at", ['r' => $riderId]);
$done = DB::all("SELECT d.*, o.order_no FROM cf_deliveries d JOIN cf_orders o ON o.id = d.order_id WHERE d.rider_id = :r AND d.status IN ('delivered','failed') AND DATE(COALESCE(d.delivered_at, d.assigned_at)) = :d ORDER BY d.id DESC",
    ['r' => $riderId, 'd' => today()]);
$held = array_sum(array_column(CF::riderCash($riderId), 'cod_collected'));
layout_start('My Deliveries', ['subtitle' => ($rider['full_name'] ?? 'Rider') . ', ' . date('l, F j', MB::ts())]);
?>
<div class="figures"><div class="stat" data-accent="cf"><div class="label">On my list</div><div class="value"><?= count($active) ?></div></div>
  <div class="stat" data-accent="ok"><div class="label">Delivered today</div><div class="value"><?= count(array_filter($done, fn($d) => $d['status'] === 'delivered')) ?></div></div>
  <div class="stat" data-accent="warn"><div class="label">Cash on delivery I hold</div><div class="value"><?= h(peso($held)) ?></div><div class="note">Remit it at the counter</div></div></div>
<div class="d-flex flex-column gap-3">
<?php foreach ($active as $d): $cod = (float)$d['cod_amount']; ?>
  <div class="card"><div class="card-body">
    <div class="d-flex justify-content-between align-items-start"><div><span class="ref fs-6"><?= h($d['order_no']) ?></span> <?= MB::status($d['status'], true) ?></div><span class="fw-semibold"><?= $cod > 0 ? 'Collect ' . h(peso($cod)) : '<span class="text-success">Prepaid</span>' ?></span></div>
    <div class="fs-5 fw-semibold mt-2"><?= h($d['contact_name']) ?></div>
    <div><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', $d['contact_phone'])) ?>"><i class="bi bi-telephone"></i> <?= h($d['contact_phone']) ?></a></div>
    <div class="mt-1"><i class="bi bi-geo-alt"></i> <?= h($d['address']) ?><?= $d['landmark'] ? ' <span class="text-muted">(' . h($d['landmark']) . ')</span>' : '' ?></div>
    <?php if ($d['instructions']): ?><div class="small text-warning fw-semibold mt-1"><?= h($d['instructions']) ?></div><?php endif; ?>
    <div class="mt-3 d-flex flex-wrap gap-2">
      <?php if ($d['status'] === 'assigned'): ?><?= in_array($d['order_status'], ['ready', 'served'], true) ? act_btn('step', 'Picked up at the shop', ['order' => $d['order_id'], 'to' => 'picked_up'], 'btn-primary btn-lg', 'bag-check') : '<span class="text-muted">Waiting for the bar to finish the order.</span>' ?><?php endif; ?>
      <?php if ($d['status'] === 'picked_up'): ?><?= act_btn('step', 'Out for delivery', ['order' => $d['order_id'], 'to' => 'out_for_delivery'], 'btn-primary btn-lg', 'bicycle') ?><?php endif; ?>
    </div>
    <?php if (in_array($d['status'], ['picked_up', 'out_for_delivery'], true)): ?>
      <form method="post" enctype="multipart/form-data" class="row g-2 mt-2"><?= csrf_field() ?><input type="hidden" name="act" value="step"><input type="hidden" name="to" value="delivered"><input type="hidden" name="order" value="<?= (int)$d['order_id'] ?>">
        <div class="col-sm-6"><label class="form-label">Received by</label><input class="form-control" name="proof_name" placeholder="Name of the person"></div>
        <div class="col-sm-6"><label class="form-label">Photo (optional)</label><input class="form-control" type="file" name="proof" accept="image/*" capture="environment"></div>
        <?php if ($cod > 0): ?><div class="col-sm-6"><label class="form-label">Cash collected</label><input class="form-control" type="number" step="0.01" name="cod" value="<?= h((string)$cod) ?>"></div><?php endif; ?>
        <div class="col-12"><button class="btn btn-primary btn-lg w-100"><i class="bi bi-check2-circle"></i> Delivered</button></div></form>
      <details class="mt-2"><summary class="text-muted small">Could not deliver</summary><form method="post" class="d-flex gap-2 mt-2"><?= csrf_field() ?><input type="hidden" name="act" value="step"><input type="hidden" name="to" value="failed"><input type="hidden" name="order" value="<?= (int)$d['order_id'] ?>">
        <input class="form-control" name="reason" placeholder="What happened" required><button class="btn btn-outline-danger" data-confirm="Record this delivery as failed?">Failed</button></form></details>
    <?php endif; ?>
  </div></div>
<?php endforeach; ?>
<?php if (!$active): ?><div class="card"><?= empty_state('No deliveries assigned to you right now.', 'bicycle') ?></div><?php endif; ?>
</div>
<?php if ($done): ?><div class="sec-title"><h2>Done today</h2></div><div class="card"><ul class="list-tight"><?php foreach ($done as $d): ?><li><span class="ref"><?= h($d['order_no']) ?></span><span><?= MB::status($d['status']) ?> <span class="small text-muted"><?= h(MB::time($d['delivered_at'] ?? $d['assigned_at'])) ?></span></span></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php
layout_end();
