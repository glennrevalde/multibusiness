<?php
declare(strict_types=1);

/**
 * Equipment Rentals: rent paddles, balls or the ball machine, on a court booking (the fee joins the booking's invoice)
 * or on their own (an invoice of its own); take them back, with damage or loss charged to the customer.
 */
MB::requireBiz('pb');
$pageKey = 'pb.rentals';
$tab = (string)g('tab', 'out');

ops_actions([
    'rent' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $resId = pint('reservation_id') ?: null;
        $cust = $resId ? (int)DB::value('SELECT customer_id FROM pb_reservations WHERE id = :id', ['id' => $resId]) : posted_customer();
        $n = 0;
        foreach ((array)($_POST['qty'] ?? []) as $eq => $q) {
            if ((int)$q > 0) {
                PB::rent($cust, (int)$eq, (int)$q, $resId);
                $n++;
            }
        }
        if (!$n) {
            fail('Enter how many of each item.');
        }
        return $resId ? 'Rented on the booking; the fee is on its invoice.' : 'Rented. Collect the fee at checkout.';
    },
    'return' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        PB::returnRental(pint('id'), pint('back'), pint('damaged'), pint('lost'), to_num(p('damage_fee')), (string)p('note'));
        return 'Returned.';
    },
]);

$equip = DB::all('SELECT *, qty_total - qty_out - qty_damaged AS free FROM pb_equipment WHERE is_active = 1 ORDER BY name');
$live = DB::all("SELECT r.id, CONCAT(r.ref_no, ' ', c.name, ', ', ct.code, ' ', DATE_FORMAT(r.starts_at, '%l:%i %p')) AS label FROM pb_reservations r
                   JOIN customers c ON c.id = r.customer_id JOIN pb_courts ct ON ct.id = r.court_id
                  WHERE r.status IN ('confirmed','checked_in','in_progress') AND DATE(r.starts_at) = :d ORDER BY r.starts_at", ['d' => today()]);
$preRes = gint('reservation');

layout_start('Equipment Rentals', ['actions' => page_btn('pb.equipment', [], 'Equipment', 'btn-outline-secondary', 'bag')]);
?>
<div class="row g-3">
  <?php if (Access::can($pageKey, 'create')): ?>
  <div class="col-lg-4"><div class="card"><div class="card-header"><i class="bi bi-bag-plus"></i> Rent out</div><div class="card-body">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="rent">
      <label class="form-label">Court booking today</label>
      <select class="form-select mb-2" name="reservation_id"><option value="">Not on a booking</option><?php foreach ($live as $l): ?><option value="<?= (int)$l['id'] ?>" <?= $preRes === (int)$l['id'] ? 'selected' : '' ?>><?= h($l['label']) ?></option><?php endforeach; ?></select>
      <div class="mb-3"><?= customer_picker('customer_id', null, true, 'Customer (when not on a booking)') ?></div>
      <?php foreach ($equip as $e): ?>
      <div class="d-flex align-items-center gap-2 py-1 border-bottom"><div class="flex-grow-1"><strong><?= h($e['name']) ?></strong><div class="small text-muted"><?= h(peso($e['rental_fee'])) ?> each, <?= (int)$e['free'] ?> free</div></div>
        <input class="form-control form-control-sm text-end" style="width:80px" type="number" min="0" max="<?= (int)$e['free'] ?>" name="qty[<?= (int)$e['id'] ?>]" placeholder="0" <?= (int)$e['free'] < 1 ? 'disabled' : '' ?>></div>
      <?php endforeach; ?>
      <button class="btn btn-primary mt-3"><i class="bi bi-box-arrow-up-right"></i> Rent out</button></form>
  </div></div></div>
  <?php endif; ?>
  <div class="col-lg-8">
    <?= ops_tabs(['out' => 'Out now', 'all' => 'History'], $tab) ?>
    <?php
    $rows = DB::all("SELECT r.*, e.name AS equipment, c.name AS customer, rs.ref_no FROM pb_equipment_rentals r JOIN pb_equipment e ON e.id = r.equipment_id
                       JOIN customers c ON c.id = r.customer_id LEFT JOIN pb_reservations rs ON rs.id = r.reservation_id
                      WHERE " . ($tab === 'out' ? "r.status = 'out'" : '1 = 1') . ' ORDER BY r.id DESC LIMIT 100');
    ?>
    <div class="card"><div class="table-responsive"><table class="table align-middle">
      <thead><tr><th>Rental</th><th>Customer</th><th>Item</th><th class="text-end">Qty</th><th>Out</th><th>Status</th><th class="text-end">Fee</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?><tr>
        <td><span class="ref"><?= h($r['rental_no']) ?></span><?= $r['ref_no'] ? '<div class="small">' . safe_link('pb.reservations', ['a' => 'view', 'id' => $r['reservation_id']], $r['ref_no']) . '</div>' : '' ?></td>
        <td><?= h($r['customer']) ?></td><td><?= h($r['equipment']) ?></td><td class="num"><?= (int)$r['qty'] ?></td>
        <td class="text-nowrap"><?= h(date('M j, g:i A', strtotime($r['out_at']))) ?><?= $r['status'] === 'out' ? '<div class="small text-muted">' . h(ago($r['out_at'])) . '</div>' : '' ?></td>
        <td><?= MB::status($r['status'], $r['status'] === 'out') ?><?= (float)$r['damage_fee'] > 0 ? '<div class="small text-danger">charged ' . h(money($r['damage_fee'])) . '</div>' : '' ?></td>
        <td class="num"><?= h(money($r['fee'])) ?></td>
        <td class="text-end"><?php if ($r['status'] === 'out' && Access::can($pageKey, 'edit')): ?>
          <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#ret<?= (int)$r['id'] ?>">Return</button><?php endif; ?></td></tr>
        <?php if ($r['status'] === 'out'): ?><tr class="collapse" id="ret<?= (int)$r['id'] ?>"><td colspan="8">
          <form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="act" value="return"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <div class="col-4 col-md-2"><label class="form-label small">Back fine</label><input class="form-control form-control-sm" type="number" min="0" name="back" value="<?= (int)$r['qty'] ?>"></div>
            <div class="col-4 col-md-2"><label class="form-label small">Damaged</label><input class="form-control form-control-sm" type="number" min="0" name="damaged" value="0"></div>
            <div class="col-4 col-md-2"><label class="form-label small">Lost</label><input class="form-control form-control-sm" type="number" min="0" name="lost" value="0"></div>
            <div class="col-6 col-md-2"><label class="form-label small">Damage fee</label><input class="form-control form-control-sm text-end" name="damage_fee" inputmode="decimal" placeholder="0.00"></div>
            <div class="col-6 col-md-3"><label class="form-label small">Note</label><input class="form-control form-control-sm" name="note"></div>
            <div class="col-12 col-md-1"><button class="btn btn-sm btn-primary w-100">Save</button></div>
            <div class="col-12 small text-muted">Lost units are charged at the replacement fee on top of any damage fee.</div></form></td></tr><?php endif; ?>
      <?php endforeach; ?></tbody></table></div><?php if (!$rows): ?><?= empty_state($tab === 'out' ? 'Nothing is out.' : 'No rentals yet.', 'bag') ?><?php endif; ?></div>
  </div>
</div>
<?php
layout_end();
