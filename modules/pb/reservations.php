<?php
declare(strict_types=1);

/** Reservations: the list, a new booking, and one booking with everything that can happen to it. */
MB::requireBiz('pb');
$pageKey = 'pb.reservations';
$a = (string)g('a', 'list');

// ---------------------------------------------------------------- live price (booking form)
if ($a === 'quote') {
    try {
        $start = date('Y-m-d H:i:s', strtotime((string)g('start')));
        $mins = (int)g('minutes');
        $end = date('Y-m-d H:i:s', strtotime($start) + $mins * 60);
        $court = (int)g('court_id');
        $cust = gint('customer_id');
        $problem = PB::problem($court, $start, $end, null, true, $cust);
        if ($problem) {
            json_out(['problem' => $problem]);
        }
        $q = PB::price($court, $start, $end, $cust);
        $c = PB::court($court);
        $extra = max(0, (int)g('players') - (int)$c['capacity']);
        json_out(['rate_name' => $q['rate_name'], 'hours' => round($q['hours'], 2), 'gross' => $q['gross'], 'discount' => $q['discount'], 'net' => $q['net'],
            'deposit' => r2($q['net'] * (float)MB::setting('pb_deposit_pct') / 100),
            'extra' => $extra ? $extra . ' extra player(s) at ' . peso(MB::setting('pb_extra_player_fee')) . ' each' : '']);
    } catch (UserError $e) {
        json_out(['problem' => $e->getMessage()]);
    }
}

// ---------------------------------------------------------------- new booking
if ($a === 'new' && is_post()) {
    Access::require($pageKey, 'create');
    try {
        $disc = max(0, pnum('discount'));
        if ($disc > 0 && !Access::isAdmin()) {
            $max = Access::limit('max_discount_pct');
            if ($max !== null && $max <= 0) {
                fail('You may not give discounts.');
            }
        }
        $ids = PB::book([
            'court_id' => (int)p('court_id'), 'customer_id' => posted_customer(), 'start' => (string)p('start'), 'minutes' => (int)p('minutes'),
            'players' => (int)p('players'), 'channel' => in_array(p('channel'), ['walk_in', 'phone', 'staff'], true) ? p('channel') : 'walk_in',
            'kind' => (string)p('kind'), 'notes' => (string)p('notes'), 'confirm' => p('confirm') === '1', 'coaching_hours' => pnum('coaching_hours'),
            'equipment' => array_map('intval', (array)($_POST['equipment'] ?? [])), 'discount' => $disc, 'discount_note' => (string)p('discount_note'),
            'recurring_weeks' => (int)p('recurring_weeks'),
        ]);
        flash('success', count($ids) > 1 ? count($ids) . ' weekly bookings saved.' : 'Booking ' . DB::value('SELECT ref_no FROM pb_reservations WHERE id = :id', ['id' => $ids[0]]) . ' saved.');
        redirect(url($pageKey, ['a' => 'view', 'id' => $ids[0]]));
    } catch (UserError $e) {
        flash('danger', $e->getMessage());
        redirect($_SERVER['HTTP_REFERER'] ?? url('pb.calendar'));
    }
}

// ---------------------------------------------------------------- actions on one booking
$id = (int)(p('id') ?: g('id'));
ops_actions([
    'confirm' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        PB::confirm($id);
        return 'Booking confirmed.';
    },
    'check_in' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        PB::checkIn($id);
        return 'Checked in.';
    },
    'extend' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        PB::extend($id, (int)p('minutes'));
        return 'Extended.';
    },
    'check_out' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        PB::checkOut($id, p('waive') === '1' && Access::can($pageKey, 'approve'));
        return 'Checked out.';
    },
    'cancel' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        $waive = p('waive') === '1';
        if ($waive && !Access::can($pageKey, 'approve')) {
            fail('Only a manager can waive the cancellation fee.');
        }
        PB::cancel($id, (string)p('reason'), $waive);
        return 'Booking cancelled.' . (Billing::creditOf((int)DB::value('SELECT customer_id FROM pb_reservations WHERE id = :id', ['id' => $id])) > 0 ? ' What was paid beyond the fee is now the customer\'s credit: refund it or apply it.' : '');
    },
    'no_show' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        $waive = p('waive') === '1';
        if ($waive && !Access::can($pageKey, 'approve')) {
            fail('Only a manager can waive the no-show fee.');
        }
        PB::noShow($id, $waive);
        return 'Marked as a no-show.';
    },
    'reschedule' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        PB::reschedule($id, (int)p('court_id'), date('Y-m-d H:i:s', strtotime((string)p('start'))), (int)p('minutes'), (string)p('reason') ?: 'Moved at the customer\'s request');
        return 'Booking moved.';
    },
    'charge' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        $kind = in_array(p('kind'), ['coaching', 'extra_player', 'other'], true) ? p('kind') : 'other';
        $r = DB::row('SELECT status FROM pb_reservations WHERE id = :id', ['id' => $id]);
        if (!$r || !in_array($r['status'], ['pending_payment', 'held', 'confirmed', 'checked_in', 'in_progress', 'completed'], true)) {
            fail('Charges can be added to a live or completed booking.');
        }
        if (trim((string)p('description')) === '' || pnum('unit_price') <= 0) {
            fail('Enter what the charge is for and its price.');
        }
        DB::tx(function () use ($id, $kind) {
            PB::addCharge($id, $kind, (string)p('description'), max(0.5, pnum('qty', 1)), pnum('unit_price'));
            PB::recalc($id);
            Billing::sync('pb_reservation', $id, 'Charge added');
        });
        return 'Charge added to the invoice.';
    },
    'rent' => function () use ($id) {
        Access::require('pb.rentals', 'create');
        $r = DB::row('SELECT * FROM pb_reservations WHERE id = :id', ['id' => $id]);
        PB::rent((int)$r['customer_id'], (int)p('equipment_id'), (int)p('qty'), $id);
        return 'Equipment rented.';
    },
]);

// ---------------------------------------------------------------- one booking
if ($a === 'view') {
    $r = PB::get($id);
    if (!$r) {
        flash('warning', 'Booking not found.');
        redirect(url($pageKey));
    }
    if ($r['status'] === 'checked_in' && strtotime($r['starts_at']) <= MB::ts()) {
        PB::tick();
        $r = PB::get($id);
    }
    $inv = Billing::invoiceFor('pb_reservation', $id);
    $charges = DB::all('SELECT * FROM pb_reservation_charges WHERE reservation_id = :r ORDER BY id', ['r' => $id]);
    $rentals = DB::all('SELECT x.*, e.name FROM pb_equipment_rentals x JOIN pb_equipment e ON e.id = x.equipment_id WHERE x.reservation_id = :r ORDER BY x.id', ['r' => $id]);
    $log = DB::all('SELECT l.*, u.full_name FROM pb_status_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.reservation_id = :r ORDER BY l.id', ['r' => $id]);
    $orders = DB::all("SELECT * FROM cf_orders WHERE link_type = 'pb_reservation' AND link_id = :r ORDER BY id", ['r' => $id]);
    $visitInv = $r['visit_id'] ? DB::all('SELECT * FROM bl_invoices WHERE visit_id = :v AND id <> :i', ['v' => $r['visit_id'], 'i' => $inv['id'] ?? 0]) : [];
    $live = in_array($r['status'], ['pending_payment', 'held', 'confirmed'], true);
    $on = in_array($r['status'], ['checked_in', 'in_progress'], true);
    $edit = Access::can($pageKey, 'edit');
    $slot = PB::slot();
    $actions = '';
    if ($edit && in_array($r['status'], ['pending_payment', 'held'], true)) {
        $actions .= act_btn('confirm', 'Confirm', ['id' => $id], 'btn-outline-primary', 'check2-circle');
    }
    if ($edit && in_array($r['status'], ['confirmed', 'pending_payment'], true)) {
        $actions .= ' ' . act_btn('check_in', 'Check in', ['id' => $id], 'btn-primary', 'box-arrow-in-right');
    }
    if ($edit && $on) {
        $actions .= ' ' . act_btn('check_out', 'Check out', ['id' => $id], 'btn-primary', 'box-arrow-right');
    }
    if ($inv && in_array($inv['status'], ['open', 'partial'], true)) {
        $actions .= ' ' . checkout_link((int)$r['customer_id'], 'Collect ' . peso($inv['balance']), 'btn-outline-primary', ['inv' => $inv['id']]);
    }
    if (Access::can('bill.print', 'print') && $inv) {
        $actions .= ' ' . page_btn('bill.print', ['doc' => 'booking', 'id' => $id], 'Confirmation', 'btn-outline-secondary', 'printer');
    }
    layout_start('Booking ' . $r['ref_no'], ['actions' => $actions, 'subtitle' => $r['court_name'] . ', ' . date('D M j, g:i A', strtotime($r['starts_at'])) . ' to ' . MB::time($r['ends_at'])]);
    ?>
    <div class="row g-3">
      <div class="col-lg-7">
        <div class="card mb-3"><div class="card-body">
          <div class="d-flex justify-content-between align-items-start mb-3"><div><div class="small text-muted">Status</div><div class="fs-5"><?= MB::status($r['status'], $on) ?></div></div>
            <div class="text-end"><div class="small text-muted">Total</div><div class="big-num"><?= h(peso($r['total'])) ?></div></div></div>
          <dl class="dl">
            <?= dl_row('Customer', safe_link('crm.customers', ['a' => 'view', 'id' => $r['customer_id']], $r['customer_name']) . ($r['customer_mobile'] ? ' <span class="muted">' . h($r['customer_mobile']) . '</span>' : '')) ?>
            <?= dl_row('Court and time', h($r['court_name'] . ', ' . date('D M j, Y g:i A', strtotime($r['starts_at'])) . ' to ' . MB::time($r['ends_at']) . ' (' . MB::minutes((int)((strtotime($r['ends_at']) - strtotime($r['starts_at'])) / 60)) . ')')) ?>
            <?= dl_row('Players', (int)$r['players'] . ' (court takes ' . (int)$r['capacity'] . ')') ?>
            <?= dl_row('Kind, channel', h(ucwords(str_replace('_', ' ', $r['kind'] . ', ' . $r['channel'])))) ?>
            <?= dl_row('Rate as booked', h(($r['rate_name'] ?: '-') . ', court time ' . peso($r['court_amount']))) ?>
            <?php if ((float)$r['discount'] > 0): ?><?= dl_row('Discount', h(peso($r['discount']) . ($r['discount_note'] ? ' (' . $r['discount_note'] . ')' : ''))) ?><?php endif; ?>
            <?= dl_row('Deposit to confirm', h(peso($r['deposit_required']))) ?>
            <?php if ($r['hold_expires_at']): ?><?= dl_row('Held until', '<span class="text-warning fw-semibold">' . h(MB::time($r['hold_expires_at'])) . '</span> <span class="timer small" data-left="' . ms($r['hold_expires_at']) . '"></span>') ?><?php endif; ?>
            <?php if ($r['checked_in_at']): ?><?= dl_row('Checked in / out', h(MB::time($r['checked_in_at']) . ($r['checked_out_at'] ? ' / ' . MB::time($r['checked_out_at']) : ''))) ?><?php endif; ?>
            <?php if ((int)$r['overtime_minutes'] > 0): ?><?= dl_row('Overtime', (int)$r['overtime_minutes'] . ' min') ?><?php endif; ?>
            <?php if ($r['recurring_group']): ?><?= dl_row('Series', '<span class="ref">' . h($r['recurring_group']) . '</span> (weekly)') ?><?php endif; ?>
            <?php if ($r['cancel_reason']): ?><?= dl_row('Cancelled', h($r['cancel_reason'] . ', ' . fdatetime($r['cancelled_at']))) ?><?php endif; ?>
            <?php if ($r['notes']): ?><?= dl_row('Notes', h($r['notes'])) ?><?php endif; ?>
            <?= dl_row('Invoice', $inv ? Txn::link((int)$inv['txn_id'], $inv['invoice_no']) . ' ' . pay_state('pb_reservation', $id) : '<span class="muted">Not billed yet</span>') ?>
          </dl>
        </div></div>

        <div class="card mb-3"><div class="card-header"><i class="bi bi-receipt"></i> Charges on the booking</div>
          <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Charge</th><th class="text-end">Qty</th><th class="text-end">Price</th><th class="text-end">Amount</th></tr></thead><tbody>
            <tr><td>Court time (<?= h($r['rate_name']) ?>)</td><td class="num"><?= h(qty((strtotime($r['ends_at']) - strtotime($r['starts_at'])) / 3600)) ?> h</td><td></td><td class="num"><?= h(money($r['court_amount'])) ?></td></tr>
            <?php if ((float)$r['discount'] > 0): ?><tr><td>Discount</td><td></td><td></td><td class="num text-success">-<?= h(money($r['discount'])) ?></td></tr><?php endif; ?>
            <?php foreach ($charges as $c): ?><tr class="<?= $c['is_void'] ? 'text-muted text-decoration-line-through' : '' ?>"><td><?= h($c['description']) ?></td><td class="num"><?= h(qty($c['qty'])) ?></td><td class="num"><?= h(money($c['unit_price'])) ?></td><td class="num"><?= h(money($c['amount'])) ?></td></tr><?php endforeach; ?>
          </tbody><tfoot><tr><td colspan="3">Total<?= in_array($r['status'], ['cancelled', 'no_show'], true) ? ' (fees only)' : '' ?></td><td class="num"><?= h(money($r['total'])) ?></td></tr></tfoot></table></div>
          <?php if ($edit && ($live || $on || $r['status'] === 'completed')): ?>
          <div class="card-body border-top"><form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="act" value="charge"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-md-3"><label class="form-label">Add charge</label><select class="form-select form-select-sm" name="kind"><?= options(['coaching' => 'Coaching', 'extra_player' => 'Extra player', 'other' => 'Other'], 'coaching') ?></select></div>
            <div class="col-md-4"><label class="form-label">Description</label><input class="form-control form-control-sm" name="description" value="Coaching with Coach Tina"></div>
            <div class="col-md-2"><label class="form-label">Qty</label><input class="form-control form-control-sm" type="number" step="0.5" min="0.5" name="qty" value="1"></div>
            <div class="col-md-2"><label class="form-label">Price</label><input class="form-control form-control-sm" type="number" step="0.01" name="unit_price" value="<?= h(MB::setting('pb_coach_rate')) ?>"></div>
            <div class="col-md-1"><button class="btn btn-sm btn-outline-primary w-100" aria-label="Add charge"><i class="bi bi-plus-lg"></i></button></div></form></div>
          <?php endif; ?>
        </div>

        <?php if ($rentals || ($edit && ($live || $on))): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-bag"></i> Equipment</div>
          <?php if ($rentals): ?><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Rental</th><th>Item</th><th class="text-end">Qty</th><th>Status</th><th class="text-end">Fee</th></tr></thead><tbody>
            <?php foreach ($rentals as $x): ?><tr><td class="ref"><?= h($x['rental_no']) ?></td><td><?= h($x['name']) ?></td><td class="num"><?= (int)$x['qty'] ?></td><td><?= MB::status($x['status']) ?></td><td class="num"><?= h(money($x['fee'] + $x['damage_fee'])) ?></td></tr><?php endforeach; ?>
          </tbody></table></div><?php endif; ?>
          <?php if ($edit && ($live || $on) && Access::can('pb.rentals', 'create')): ?>
          <div class="card-body border-top"><form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="act" value="rent"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-md-7"><label class="form-label">Rent equipment</label><select class="form-select form-select-sm" name="equipment_id">
              <?php foreach (DB::all('SELECT * FROM pb_equipment WHERE is_active = 1 ORDER BY name') as $e): $free = (int)$e['qty_total'] - (int)$e['qty_out'] - (int)$e['qty_damaged']; ?>
                <option value="<?= (int)$e['id'] ?>" <?= $free < 1 ? 'disabled' : '' ?>><?= h($e['name'] . ' (' . $free . ' free, ' . peso($e['rental_fee']) . ')') ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><label class="form-label">Qty</label><input class="form-control form-control-sm" type="number" min="1" name="qty" value="1"></div>
            <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100">Rent</button></div></form></div>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($orders || $visitInv): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-cup-hot"></i> Coffee during this booking</div>
          <ul class="list-tight"><?php foreach ($orders as $o): ?><li><span><a href="<?= h(url('cf.orders', ['a' => 'view', 'id' => $o['id']])) ?>" class="ref"><?= h($o['order_no']) ?></a> <?= MB::status($o['status']) ?></span><span class="num"><?= h(peso($o['total'])) ?> <?= pay_state('cf_order', (int)$o['id']) ?></span></li><?php endforeach; ?></ul>
          <div class="card-body pt-0 small text-muted">The court and the coffee keep separate invoices (separate businesses); the cashier can settle them in one payment.</div>
        </div>
        <?php endif; ?>
      </div>

      <div class="col-lg-5">
        <?php if ($edit && $on): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-hourglass-split"></i> On the court</div><div class="card-body">
          <div class="d-flex justify-content-between mb-2"><span>Time left</span><span class="timer fs-5" data-left="<?= ms($r['ends_at']) ?>"></span></div>
          <div class="prog"><span data-progress-from="<?= ms($r['starts_at']) ?>" data-progress-to="<?= ms($r['ends_at']) ?>"></span></div>
          <div class="d-flex flex-wrap gap-2 mt-3">
            <?php foreach ([$slot, $slot * 2] as $m): ?><?= act_btn('extend', 'Extend ' . MB::minutes($m), ['id' => $id, 'minutes' => $m], 'btn-outline-primary', 'plus') ?><?php endforeach; ?>
            <?php if (Access::can($pageKey, 'approve')): ?><?= act_btn('check_out', 'Check out, waive overtime', ['id' => $id, 'waive' => 1], 'btn-outline-secondary', '', 'Check out without charging overtime?') ?><?php endif; ?>
          </div>
          <p class="small text-muted mt-2 mb-0">Extensions need the next slot to be free. Overtime past <?= (int)MB::setting('pb_overtime_grace') ?> minutes is charged at check-out.</p>
        </div></div>
        <?php endif; ?>
        <?php if ($edit && $live): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-arrow-left-right"></i> Move the booking</div><div class="card-body">
          <form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="act" value="reschedule"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-6"><label class="form-label">Court</label><select class="form-select form-select-sm" name="court_id"><?= options(DB::pairs("SELECT id, name FROM pb_courts WHERE status <> 'inactive' ORDER BY sort_order"), $r['court_id']) ?></select></div>
            <div class="col-6"><label class="form-label">Minutes</label><input class="form-control form-control-sm" type="number" step="<?= $slot ?>" name="minutes" value="<?= (int)((strtotime($r['ends_at']) - strtotime($r['starts_at'])) / 60) ?>"></div>
            <div class="col-12"><label class="form-label">New start</label><input class="form-control form-control-sm" type="datetime-local" step="<?= $slot * 60 ?>" name="start" value="<?= h(date('Y-m-d\TH:i', strtotime($r['starts_at']))) ?>"></div>
            <div class="col-12"><label class="form-label">Reason</label><input class="form-control form-control-sm" name="reason" required></div>
            <div class="col-12"><button class="btn btn-sm btn-outline-primary">Move</button> <span class="small text-muted">Priced again at the rates of the new time.</span></div></form>
        </div></div>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-x-octagon"></i> Cancel or no-show</div><div class="card-body">
          <?php $fee = PB::cancelFee($r); ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= $id ?>">
            <label class="form-label">Reason</label><input class="form-control form-control-sm mb-2" name="reason" required>
            <p class="small mb-2"><?= $fee > 0 ? 'Cancellation fee under the policy: <strong>' . h(peso($fee)) . '</strong> (within ' . (int)MB::setting('pb_cancel_free_hours') . ' hours of the start).' : 'No cancellation fee: more than ' . (int)MB::setting('pb_cancel_free_hours') . ' hours before the start.' ?></p>
            <?php if ($fee > 0 && Access::can($pageKey, 'approve')): ?><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="waive" value="1" id="wv"><label class="form-check-label" for="wv">Waive the fee (manager)</label></div><?php endif; ?>
            <button class="btn btn-sm btn-outline-danger" data-confirm="Cancel this booking? Its court time is released.">Cancel booking</button></form>
          <?php if (strtotime($r['starts_at']) + (int)MB::setting('pb_overtime_grace') * 60 < MB::ts()): ?>
            <hr><?= act_btn('no_show', 'Record no-show', ['id' => $id], 'btn-outline-danger', 'person-x', 'Mark as a no-show? The no-show fee is charged.') ?>
          <?php endif; ?>
        </div></div>
        <?php endif; ?>
        <div class="card"><div class="card-header"><i class="bi bi-clock-history"></i> History</div>
          <ul class="list-tight"><?php foreach ($log as $l): ?><li><span><?= MB::status($l['new_status']) ?><span class="sub"><?= h($l['note'] ?? '') ?></span></span><span class="small text-muted text-end"><?= h(fdatetime($l['created_at'])) ?><br><?= h($l['full_name'] ?? 'System') ?></span></li><?php endforeach; ?></ul>
        </div>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ---------------------------------------------------------------- the list
$status = (string)g('status');
$from = gdate('from', date('Y-m-d', strtotime('-7 days', MB::ts())));
$to = gdate('to', date('Y-m-d', strtotime('+14 days', MB::ts())));
$q = trim((string)g('q'));
$p = ['a' => $from . ' 00:00:00', 'b' => $to . ' 23:59:59'];
$where = 'r.starts_at BETWEEN :a AND :b';
if ($status === 'held') {
    $where .= " AND r.status IN ('held','pending_payment')";
} elseif ($status !== '') {
    $where .= ' AND r.status = :s';
    $p['s'] = $status;
}
if ($q !== '') {
    $where .= ' AND (r.ref_no LIKE :q OR cu.name LIKE :q2 OR cu.mobile LIKE :q3)';
    $p += ['q' => "%$q%", 'q2' => "%$q%", 'q3' => "%$q%"];
}
if ($court = gint('court')) {
    $where .= ' AND r.court_id = :c';
    $p['c'] = $court;
}
$total = (int)DB::value("SELECT COUNT(*) FROM pb_reservations r JOIN customers cu ON cu.id = r.customer_id WHERE $where", $p);
$pg = page_no();
$rows = DB::all("SELECT r.*, c.name AS court, cu.name AS customer, i.status AS pay, i.balance FROM pb_reservations r JOIN pb_courts c ON c.id = r.court_id
                  JOIN customers cu ON cu.id = r.customer_id LEFT JOIN bl_invoices i ON i.source_type = 'pb_reservation' AND i.source_id = r.id
                 WHERE $where ORDER BY r.starts_at DESC LIMIT 40 OFFSET " . (($pg - 1) * 40), $p);
layout_start('Reservations', ['actions' => Access::can($pageKey, 'create') ? '<button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#bookModal"><i class="bi bi-calendar-plus"></i> New booking</button>' : '']);
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Reference, name or mobile">
  <select class="form-select form-select-sm" name="status"><?= options(['' => 'All statuses', 'held' => 'Waiting for payment', 'confirmed' => 'Confirmed', 'checked_in' => 'Checked in', 'in_progress' => 'In progress',
      'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'No show', 'expired' => 'Expired'], $status) ?></select>
  <select class="form-select form-select-sm" name="court"><?= options(['' => 'All courts'] + DB::pairs('SELECT id, name FROM pb_courts ORDER BY sort_order'), (string)$court) ?></select>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>">
  <button class="btn btn-sm btn-outline-secondary">Show</button>
</form>
<div class="card"><div class="table-responsive"><table class="table table-hover">
  <thead><tr><th>Reference</th><th>When</th><th>Court</th><th>Customer</th><th>Status</th><th class="text-end">Total</th><th>Payment</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><a class="ref" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['ref_no']) ?></a></td>
      <td class="text-nowrap"><?= h(date('D M j', strtotime($r['starts_at']))) ?>, <?= h(MB::time($r['starts_at'])) ?>-<?= h(MB::time($r['ends_at'])) ?></td>
      <td><?= h($r['court']) ?></td><td><?= h($r['customer']) ?></td><td><?= MB::status($r['status']) ?></td><td class="num"><?= h(money($r['total'])) ?></td>
      <td><?= $r['pay'] ? MB::status($r['pay']) . ($r['pay'] !== 'paid' && $r['pay'] !== 'void' ? ' <span class="muted small">' . h(money($r['balance'])) . '</span>' : '') : '<span class="muted">Not billed</span>' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No bookings match.', 'calendar') ?><?php endif; ?></div>
<?= pager($total, 40, $pg) ?>
<?php if (Access::can($pageKey, 'create')): include __DIR__ . '/_book_modal.php'; endif; ?>
<?php
layout_end();
