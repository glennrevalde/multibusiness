<?php
declare(strict_types=1);

/** Carwash Job Orders: the list, a new job (arrival, vehicle, services, quote) and one job from start to release. */
MB::requireBiz('cw');
$pageKey = 'cw.jobs';
$a = (string)g('a', 'list');
$id = (int)(p('id') ?: g('id'));

// ---------------------------------------------------------------- quote for the form, and the vehicle by plate
if ($a === 'quote') {
    $class = (int)g('class');
    $out = [];
    foreach (CW::services($class) as $s) {
        $out[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'price' => (float)$s['price'], 'minutes' => (int)$s['minutes'], 'addon' => (int)$s['is_addon'], 'category' => $s['category']];
    }
    json_out(['services' => $out]);
}
if ($a === 'plate') {
    $v = DB::row('SELECT v.*, c.name AS customer FROM cw_vehicles v LEFT JOIN customers c ON c.id = v.customer_id WHERE v.plate_no = :p', ['p' => strtoupper(trim((string)g('plate')))]);
    json_out($v ? ['found' => true, 'class' => (int)$v['vehicle_class_id'], 'customer_id' => (int)$v['customer_id'], 'customer' => $v['customer'],
        'desc' => trim($v['brand'] . ' ' . $v['model'] . ' ' . $v['color']), 'jobs' => (int)DB::value('SELECT COUNT(*) FROM cw_jobs WHERE vehicle_id = :v', ['v' => $v['id']])] : ['found' => false]);
}

if ($a === 'new' && is_post()) {
    Access::require($pageKey, 'create');
    try {
        $plate = (string)p('plate_no');
        $class = (int)p('vehicle_class_id');
        $existing = DB::row('SELECT * FROM cw_vehicles WHERE plate_no = :p', ['p' => strtoupper(trim($plate))]);
        $customer = posted_customer();
        if ($existing && $existing['customer_id'] && !trim((string)p('new_name')) && (int)p('customer_id') === MB::walkInId()) {
            $customer = (int)$existing['customer_id'];
        }
        $vehicle = CW::vehicle($plate, $class, $customer === MB::walkInId() ? null : $customer, ['brand' => p('brand'), 'model' => p('model'), 'color' => p('color'), 'year' => p('year')]);
        $disc = max(0, pnum('discount'));
        $comp = p('complimentary') === '1';
        if (($disc > 0 || $comp) && !Access::can($pageKey, 'approve')) {
            fail('Discounts and complimentary washes need a manager (approve right on Job Orders).');
        }
        $jid = CW::create(['customer_id' => $customer, 'vehicle_id' => $vehicle, 'services' => (array)($_POST['services'] ?? []), 'discount' => $disc,
            'discount_note' => (string)p('discount_note'), 'complimentary' => $comp, 'charge_to_account' => p('charge_to_account') === '1',
            'appointment_at' => (string)p('appointment_at'), 'priority' => p('priority') === '1' ? 1 : 0, 'notes' => (string)p('notes')]);
        if (pint('bay') && Access::can($pageKey, 'edit')) {
            try {
                CW::assign($jid, (int)p('bay'), (array)($_POST['staff'] ?? []));
            } catch (UserError $e) {
                flash('warning', 'Saved in the queue: ' . $e->getMessage());
            }
        }
        flash('success', 'Job ' . DB::value('SELECT job_no FROM cw_jobs WHERE id = :id', ['id' => $jid]) . ' created, queue number ' . DB::value('SELECT queue_no FROM cw_jobs WHERE id = :id', ['id' => $jid]) . '.');
        redirect(url($pageKey, ['a' => 'view', 'id' => $jid]));
    } catch (UserError $e) {
        $GLOBALS['FORM_ERROR'] = $e->getMessage();
    }
}

ops_actions([
    'assign' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CW::assign($id, (int)p('bay'), (array)($_POST['staff'] ?? []));
        return 'Put in the bay.';
    },
    'reassign' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CW::reassign($id, (array)($_POST['staff'] ?? []));
        return 'Attendants changed.';
    },
    'step' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CW::step($id, (string)p('step'), (string)p('note'));
        return 'Updated.';
    },
    'add_service' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CW::addService($id, (int)p('service_id'));
        return 'Service added; the invoice follows.';
    },
    'void_service' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'approve');
        CW::voidService($id, (int)p('js'), (string)p('reason') ?: 'Removed at the customer\'s request');
        return 'Service removed.';
    },
    'materials' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        $rows = [];
        foreach ((array)($_POST['mat'] ?? []) as $itemId => $q) {
            $units = (float)DB::value('SELECT factor FROM uom_units WHERE id = :u', ['u' => (int)($_POST['mat_uom'][$itemId] ?? 0)]) ?: 1.0;
            $rows[(int)$itemId] = [to_num($q) * $units, (string)($_POST['mat_note'][$itemId] ?? '')];
        }
        if (($new = pint('new_item')) && pnum('new_qty') > 0) {
            $units = (float)DB::value('SELECT factor FROM uom_units WHERE id = :u', ['u' => (int)p('new_uom')]) ?: 1.0;
            $rows[$new] = [pnum('new_qty') * $units, (string)p('new_note')];
        }
        CW::saveMaterials($id, $rows, Access::can($pageKey, 'approve'));
        if (p('finalize') === '1') {
            CW::finalizeMaterials($id, Access::can('ops.usage', 'approve'));
            return 'Materials taken from stock.';
        }
        return 'Actual materials saved.';
    },
    'qc' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CW::qualityCheck($id, (array)($_POST['tick'] ?? []), p('result') === 'pass', (string)p('notes'));
        return p('result') === 'pass' ? 'Passed: the vehicle is ready for release.' : 'Sent back for rework.';
    },
    'photo' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        $file = MB::saveUpload('photo', 'carwash');
        if (!$file) {
            fail('Choose a picture.');
        }
        DB::insert('cw_job_photos', ['job_id' => $id, 'stage' => p('stage') === 'after' ? 'after' : 'before', 'file_name' => $file, 'uploaded_by' => Auth::id()]);
        return 'Photo saved.';
    },
    'release' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CW::release($id, Access::can('ops.usage', 'approve'));
        return 'Vehicle released.';
    },
    'cancel' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CW::cancel($id, (string)p('reason'), p('no_show') === '1');
        return 'Job cancelled.';
    },
    'feedback' => function () use ($id) {
        $j = CW::job($id);
        DB::insert('mb_feedback', ['customer_id' => $j['customer_id'], 'business' => 'cw', 'kind' => p('kind') === 'complaint' ? 'complaint' : 'feedback',
            'subject' => mb_substr((string)p('subject'), 0, 160) ?: 'Carwash ' . $j['job_no'], 'details' => (string)p('details'), 'source_type' => 'cw_job', 'source_id' => $id, 'created_by' => Auth::id()]);
        return 'Recorded in Feedback & Complaints.';
    },
]);

// ---------------------------------------------------------------- new job
if ($a === 'new') {
    Access::require($pageKey, 'create');
    $classes = CW::classes();
    $free = DB::pairs("SELECT id, name FROM cw_bays WHERE status = 'available' AND current_job_id IS NULL ORDER BY sort_order");
    layout_start('New Job Order', ['subtitle' => 'Arrival, vehicle, services and quote']);
    ?>
    <form method="post" class="row g-3" id="jobForm"><?= csrf_field() ?>
      <div class="col-lg-7">
        <div class="card mb-3"><div class="card-header"><i class="bi bi-car-front"></i> Vehicle and customer</div><div class="card-body"><div class="row g-3">
          <div class="col-md-5"><label class="form-label">Plate number</label><input class="form-control plate-input" name="plate_no" value="<?= h(p('plate_no', g('plate'))) ?>" required autocomplete="off" style="text-transform:uppercase;font-family:'IBM Plex Mono',monospace">
            <div class="form-text" id="plateInfo">A returning vehicle fills in its class and owner.</div></div>
          <div class="col-md-7"><label class="form-label">Vehicle class</label><div class="seg" id="classSeg">
            <?php foreach ($classes as $cid => $cn): ?><input type="radio" name="vehicle_class_id" id="vc<?= $cid ?>" value="<?= $cid ?>" <?= (int)p('vehicle_class_id', (string)array_key_first(array_slice($classes, 1, 1, true))) === $cid ? 'checked' : '' ?>><label for="vc<?= $cid ?>"><?= h($cn) ?></label><?php endforeach; ?></div></div>
          <div class="col-md-4"><label class="form-label">Brand</label><input class="form-control" name="brand" value="<?= h(p('brand')) ?>"></div>
          <div class="col-md-4"><label class="form-label">Model</label><input class="form-control" name="model" value="<?= h(p('model')) ?>"></div>
          <div class="col-md-2"><label class="form-label">Color</label><input class="form-control" name="color" value="<?= h(p('color')) ?>"></div>
          <div class="col-md-2"><label class="form-label">Year</label><input class="form-control" name="year" type="number" min="1970" max="2030" value="<?= h(p('year')) ?>"></div>
          <div class="col-12"><?= customer_picker('customer_id', p('customer_id')) ?><div class="form-text">Walk-ins need no profile; the owner of a known plate is used automatically.</div></div>
        </div></div></div>
        <div class="card"><div class="card-header"><i class="bi bi-list-check"></i> Services</div><div class="card-body"><div id="svcList" class="row g-2"><div class="skeleton" style="height:60px"></div></div></div></div>
      </div>
      <div class="col-lg-5">
        <div class="card mb-3 cart"><div class="card-header"><i class="bi bi-receipt"></i> Quote</div><div class="card-body">
          <div class="pay-sum"><span>Services</span><span class="num" id="qSub">0.00</span><span>Estimated time</span><span class="num" id="qMin">0 min</span></div>
          <hr><div class="pay-sum"><span>Total</span><span class="grand" id="qTot">₱0.00</span></div>
          <?php if (Access::can($pageKey, 'approve')): ?>
          <div class="row g-2 mt-2"><div class="col-5"><label class="form-label">Discount ₱</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="discount" value="<?= h(p('discount', '0')) ?>"></div>
            <div class="col-7"><label class="form-label">Reason</label><input class="form-control form-control-sm" name="discount_note" value="<?= h(p('discount_note')) ?>"></div>
            <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="complimentary" value="1" id="cmp"><label class="form-check-label" for="cmp">Complimentary wash (authorized)</label></div></div></div>
          <?php endif; ?>
          <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="charge_to_account" value="1" id="fl"><label class="form-check-label" for="fl">Charge to the fleet account (approved accounts only)</label></div>
          <div class="form-check"><input class="form-check-input" type="checkbox" name="priority" value="1" id="pr"><label class="form-check-label" for="pr">Priority in the queue</label></div>
        </div></div>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-signpost-split"></i> Bay</div><div class="card-body"><div class="row g-2">
          <div class="col-6"><label class="form-label">Put in bay now</label><select class="form-select" name="bay"><?= options(['' => 'Queue it'] + $free, p('bay')) ?></select></div>
          <div class="col-6"><label class="form-label">Attendants</label><select class="form-select" name="staff[]" multiple size="3"><?= options(CW::attendants()) ?></select></div>
          <div class="col-12"><label class="form-label">Appointment (instead of now)</label><input class="form-control" type="datetime-local" name="appointment_at" value="<?= h(p('appointment_at')) ?>"></div>
          <div class="col-12"><label class="form-label">Notes</label><input class="form-control" name="notes" value="<?= h(p('notes')) ?>" placeholder="Customer requests, valuables, existing scratches"></div>
        </div></div></div>
        <button class="btn btn-primary btn-lg w-100"><i class="bi bi-check2"></i> Create job order</button>
      </div>
    </form>
    <script>
    mbReady(function () {
      const f = document.getElementById('jobForm');
      const list = document.getElementById('svcList');
      const picked = new Set(<?= json_encode(array_map('intval', (array)($_POST['services'] ?? []))) ?>);
      let data = [];
      const total = () => {
        let s = 0, m = 0;
        data.forEach((x) => { if (picked.has(x.id)) { s += x.price; m += x.minutes; } });
        document.getElementById('qSub').textContent = s.toLocaleString('en-PH', { minimumFractionDigits: 2 });
        document.getElementById('qMin').textContent = m + ' min';
        document.getElementById('qTot').textContent = window.mbPeso(s);
      };
      const load = () => {
        const c = (f.querySelector('[name="vehicle_class_id"]:checked') || {}).value;
        if (!c) return;
        fetch(<?= json_encode(url($pageKey, ['a' => 'quote'])) ?> + '&class=' + c, { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
          data = d.services;
          list.innerHTML = data.map((x) => '<div class="col-md-6"><label class="pick-card"><input type="checkbox" name="services[]" value="' + x.id + '"' + (picked.has(x.id) ? ' checked' : '')
            + '><span class="tick"></span><span class="flex-grow-1">' + window.mbEsc(x.name) + '<br><small>' + x.minutes + ' min' + (x.addon ? ', add-on' : '') + '</small></span><strong>' + window.mbPeso(x.price) + '</strong></label></div>').join('')
            || '<p class="text-muted">No service is priced for this class yet.</p>';
          list.querySelectorAll('input').forEach((i) => i.addEventListener('change', () => { i.checked ? picked.add(+i.value) : picked.delete(+i.value); total(); }));
          total();
        });
      };
      f.querySelectorAll('[name="vehicle_class_id"]').forEach((r) => r.addEventListener('change', load));
      const plate = f.plate_no;
      plate.addEventListener('change', () => {
        fetch(<?= json_encode(url($pageKey, ['a' => 'plate'])) ?> + '&plate=' + encodeURIComponent(plate.value), { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
          const info = document.getElementById('plateInfo');
          if (!d.found) { info.textContent = 'New vehicle: choose its class.'; return; }
          info.innerHTML = '<strong>Returning vehicle</strong>: ' + window.mbEsc(d.desc || '') + (d.customer ? ', owner ' + window.mbEsc(d.customer) : '') + ', ' + d.jobs + ' earlier job(s).';
          const r = f.querySelector('[name="vehicle_class_id"][value="' + d.class + '"]'); if (r) { r.checked = true; load(); }
          if (d.customer_id && f.customer_id) { f.customer_id.value = d.customer_id; f.customer_id.dispatchEvent(new Event('change')); }
        });
      });
      load();
    });
    </script>
    <?php
    layout_end();
    exit;
}

// ---------------------------------------------------------------- one job
if ($a === 'view') {
    $j = CW::job($id);
    if (!$j) {
        flash('warning', 'Job not found.');
        redirect(url($pageKey));
    }
    $svc = DB::all('SELECT * FROM cw_job_services WHERE job_id = :j ORDER BY id', ['j' => $id]);
    $staff = DB::all('SELECT s.*, e.full_name FROM cw_job_staff s JOIN mb_employees e ON e.id = s.employee_id WHERE s.job_id = :j ORDER BY s.id', ['j' => $id]);
    $mats = DB::all('SELECT m.*, i.name, i.unit, i.uom_set_id FROM cw_job_materials m JOIN items i ON i.id = m.item_id WHERE m.job_id = :j ORDER BY i.name', ['j' => $id]);
    $events = DB::all('SELECT e.*, u.full_name, b.name AS bay FROM cw_job_events e LEFT JOIN users u ON u.id = e.user_id LEFT JOIN cw_bays b ON b.id = e.bay_id WHERE e.job_id = :j ORDER BY e.id', ['j' => $id]);
    $qcs = DB::all('SELECT q.*, u.full_name FROM cw_quality_checks q LEFT JOIN users u ON u.id = q.checked_by WHERE q.job_id = :j ORDER BY q.id', ['j' => $id]);
    $photos = DB::all('SELECT * FROM cw_job_photos WHERE job_id = :j ORDER BY id', ['j' => $id]);
    $inv = Billing::invoiceFor('cw_job', $id);
    $edit = Access::can($pageKey, 'edit');
    $open = in_array($j['status'], CW::OPEN, true);
    $actions = '';
    if ($inv && in_array($inv['status'], ['open', 'partial'], true) && !(int)$j['charge_to_account']) {
        $actions .= checkout_link((int)$j['customer_id'], 'Collect ' . peso($inv['balance']), 'btn-outline-primary', ['inv' => $inv['id']]);
    }
    if ($edit && $j['status'] === 'completed') {
        $actions .= ' ' . act_btn('release', 'Release vehicle', ['id' => $id], 'btn-primary', 'car-front');
    }
    $actions .= ' ' . page_btn('bill.print', ['doc' => 'job', 'id' => $id], 'Job order', 'btn-outline-secondary', 'printer');
    layout_start('Job ' . $j['job_no'], ['actions' => $actions, 'subtitle' => $j['plate_no'] . ', ' . $j['class_name'] . ', queue ' . $j['queue_no']]);
    ?>
    <div class="row g-3">
      <div class="col-lg-7">
        <div class="card mb-3"><div class="card-body">
          <div class="d-flex justify-content-between align-items-start mb-3">
            <div><span class="plate fs-6"><?= h($j['plate_no']) ?></span><div class="mt-2 fs-5"><?= MB::status($j['status'], in_array($j['status'], ['washing', 'detailing'], true)) ?></div></div>
            <div class="text-end"><div class="small text-muted">Total</div><div class="big-num"><?= h(peso($j['total'])) ?></div><div class="small"><?= pay_state('cw_job', $id) ?></div></div></div>
          <dl class="dl">
            <?= dl_row('Customer', safe_link('crm.customers', ['a' => 'view', 'id' => $j['customer_id']], $j['customer_name']) . ($j['customer_mobile'] ? ' <span class="muted">' . h($j['customer_mobile']) . '</span>' : '')) ?>
            <?= dl_row('Vehicle', h(trim($j['brand'] . ' ' . $j['model'] . ' ' . $j['color']) ?: '-') . ', ' . h($j['class_name'])) ?>
            <?= dl_row('Bay', h($j['bay_name'] ?? 'Not yet') . ($j['active_bay_id'] ? '' : ($j['bay_name'] ? ' (left)' : ''))) ?>
            <?= dl_row('Arrived', h(fdatetime($j['arrived_at'])) . ($j['appointment_at'] ? ', appointment ' . h(fdatetime($j['appointment_at'])) : '')) ?>
            <?php if ($j['started_at']): ?><?= dl_row('Washing', h(MB::time($j['started_at'])) . ($j['wash_done_at'] ? ' to ' . h(MB::time($j['wash_done_at'])) : ' <span class="timer" data-since="' . ms($j['started_at']) . '"></span>')
                . ' (estimate ' . (int)$j['est_minutes'] . ' min)') ?><?php endif; ?>
            <?php if ($j['released_at']): ?><?= dl_row('Released', h(fdatetime($j['released_at']))) ?><?php endif; ?>
            <?php if ((int)$j['charge_to_account']): ?><?= dl_row('Billing', 'Fleet account (on credit)') ?><?php endif; ?>
            <?php if ((int)$j['is_complimentary']): ?><?= dl_row('Complimentary', h($j['discount_note'] ?? '')) ?><?php endif; ?>
            <?php if ((int)$j['rework_count']): ?><?= dl_row('Reworks', (int)$j['rework_count']) ?><?php endif; ?>
            <?= dl_row('Invoice', $inv ? Txn::link((int)$inv['txn_id'], $inv['invoice_no']) : '-') ?>
            <?php if ((int)$j['materials_posted']): ?><?= dl_row('Materials cost', h(peso($j['material_cost'])) . (Access::viewCosts() ? ' <span class="muted">gross profit ' . h(peso((float)$j['total'] / (MB::setting('vat_registered') === '1' ? 1.12 : 1) - (float)$j['material_cost'])) . ' (net of VAT)</span>' : '')) ?><?php endif; ?>
            <?php if ($j['notes']): ?><?= dl_row('Notes', h($j['notes'])) ?><?php endif; ?>
          </dl>
        </div></div>

        <div class="card mb-3"><div class="card-header"><i class="bi bi-list-check"></i> Services</div>
          <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Service</th><th class="text-end">Minutes</th><th class="text-end">Price</th><th></th></tr></thead><tbody>
            <?php foreach ($svc as $s): ?><tr class="<?= $s['is_void'] ? 'text-muted text-decoration-line-through' : '' ?>"><td><?= h($s['name']) ?><?= $s['is_extra'] ? ' <span class="small text-warning fw-semibold">added</span>' : '' ?></td>
              <td class="num"><?= (int)$s['est_minutes'] ?></td><td class="num"><?= h(money($s['price'])) ?></td>
              <td class="text-end"><?php if (!$s['is_void'] && $open && !(int)$j['materials_posted'] && Access::can($pageKey, 'approve')): ?><?= act_btn('void_service', 'Remove', ['id' => $id, 'js' => $s['id']], 'btn-link text-danger', '', 'Remove this service from the job?') ?><?php endif; ?></td></tr><?php endforeach; ?>
          </tbody><tfoot><tr><td colspan="2">Subtotal<?= (float)$j['discount'] > 0 ? ', less ' . h(peso($j['discount'])) : '' ?></td><td class="num"><?= h(money($j['total'])) ?></td><td></td></tr></tfoot></table></div>
          <?php if ($edit && $open && $j['status'] !== 'completed' && !(int)$j['materials_posted']): ?>
          <div class="card-body border-top"><form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="act" value="add_service"><input type="hidden" name="id" value="<?= $id ?>">
            <select class="form-select form-select-sm" name="service_id"><?php foreach (CW::services((int)$j['vehicle_class_id']) as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h($s['name'] . ' (' . peso($s['price']) . ')') ?></option><?php endforeach; ?></select>
            <button class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-plus-lg"></i> Add service</button></form></div>
          <?php endif; ?>
        </div>

        <div class="card mb-3"><div class="card-header"><i class="bi bi-droplet"></i> Materials<?= (int)$j['materials_posted'] ? ' <span class="ms-auto small text-success fw-semibold">taken from stock</span>' : '' ?></div>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="materials"><input type="hidden" name="id" value="<?= $id ?>">
          <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Material</th><th class="text-end">Standard</th><th style="width:150px">Actual</th><th>Explanation (if off by more than 10%)</th><?php if (Access::viewCosts()): ?><th class="text-end">Cost</th><?php endif; ?></tr></thead><tbody>
            <?php foreach ($mats as $m): $units = StockUse::units((int)$m['item_id']); ?>
            <?php $smallId = null; $f = 1.0; foreach ($units as $uid => $code) { $fac = (float)DB::value('SELECT factor FROM uom_units WHERE id = :u', ['u' => $uid]); if ($fac < $f) { $f = $fac; $smallId = $uid; } } $show = fn($q) => $smallId ? qty($q / $f) . ' ' . $units[$smallId] : qty($q) . ' ' . $m['unit']; ?>
            <tr><td><?= h($m['name']) ?></td><td class="num"><?= h($show((float)$m['std_qty'])) ?></td>
              <td><?php if ((int)$j['materials_posted']): ?><span class="num d-block"><?= h($show((float)$m['actual_qty'])) ?></span><?php else: ?>
                <div class="input-group input-group-sm"><input class="form-control" type="number" step="any" min="0" name="mat[<?= (int)$m['item_id'] ?>]" value="<?= h(rtrim(rtrim(number_format((float)$m['actual_qty'] / $f, 4, '.', ''), '0'), '.')) ?>">
                  <input type="hidden" name="mat_uom[<?= (int)$m['item_id'] ?>]" value="<?= (int)$smallId ?>"><span class="input-group-text"><?= h($smallId ? $units[$smallId] : $m['unit']) ?></span></div><?php endif; ?></td>
              <td><?= (int)$j['materials_posted'] ? h($m['variance_note'] ?? '') : '<input class="form-control form-control-sm" name="mat_note[' . (int)$m['item_id'] . ']" value="' . h($m['variance_note'] ?? '') . '">' ?></td>
              <?php if (Access::viewCosts()): ?><td class="num"><?= (int)$j['materials_posted'] ? h(money($m['cost'])) : '' ?></td><?php endif; ?></tr>
            <?php endforeach; ?>
            <?php if (!$mats): ?><tr><td colspan="5" class="text-muted">No standard materials for these services.</td></tr><?php endif; ?>
          </tbody></table></div>
          <?php if ($edit && !(int)$j['materials_posted'] && !in_array($j['status'], ['cancelled', 'no_show'], true)): ?>
          <div class="card-body border-top"><div class="row g-2 align-items-end">
            <div class="col-md-5"><label class="form-label">Extra material</label><select class="form-select form-select-sm" name="new_item"><?= options(['' => ''] + StockUse::itemOptions('cw')) ?></select></div>
            <div class="col-md-2"><label class="form-label">Qty</label><input class="form-control form-control-sm" type="number" step="any" name="new_qty"></div>
            <div class="col-md-2"><label class="form-label">Unit</label><select class="form-select form-select-sm" name="new_uom"><?= options(['' => 'base'] + DB::pairs("SELECT id, code FROM uom_units WHERE code IN ('mL','g','pc','L','kg')")) ?></select></div>
            <div class="col-md-3"><label class="form-label">Why</label><input class="form-control form-control-sm" name="new_note"></div>
            <div class="col-12 d-flex gap-2"><button class="btn btn-sm btn-outline-primary">Save actual usage</button>
              <button class="btn btn-sm btn-primary" name="finalize" value="1" data-confirm="Take these materials from the carwash stock now? This is done once.">Finalize and take from stock</button></div>
          </div><p class="small text-muted mb-0 mt-2">More than 25% off the standard needs a manager. Stock is taken once, at the latest when the vehicle is released.</p></div>
          <?php endif; ?>
          </form>
        </div>

        <?php if ($j['status'] === 'quality_check' && $edit): ?>
        <div class="card mb-3" id="qc"><div class="card-header"><i class="bi bi-clipboard-check"></i> Quality check</div><div class="card-body">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="qc"><input type="hidden" name="id" value="<?= $id ?>">
            <?php foreach (CW::CHECKLIST as $i => $pt): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="tick[<?= $i ?>]" value="1" id="t<?= $i ?>" checked><label class="form-check-label" for="t<?= $i ?>"><?= h($pt) ?></label></div><?php endforeach; ?>
            <label class="form-label mt-2">Notes</label><input class="form-control form-control-sm mb-2" name="notes">
            <button class="btn btn-primary btn-sm" name="result" value="pass"><i class="bi bi-check2-circle"></i> Passed</button>
            <button class="btn btn-outline-danger btn-sm" name="result" value="fail"><i class="bi bi-arrow-repeat"></i> Rework</button></form>
        </div></div>
        <?php endif; ?>
        <?php if ($qcs): ?><div class="card mb-3"><div class="card-header"><i class="bi bi-clipboard-check"></i> Quality checks</div><ul class="list-tight">
          <?php foreach ($qcs as $q): ?><li><span><?= $q['passed'] ? '<span class="st st-ok">Passed</span>' : '<span class="st st-bad">Rework</span>' ?><span class="sub"><?= h($q['notes'] ?? '') ?></span></span><span class="small text-muted"><?= h(fdatetime($q['created_at'])) ?>, <?= h($q['full_name'] ?? '') ?></span></li><?php endforeach; ?></ul></div><?php endif; ?>
      </div>

      <div class="col-lg-5">
        <?php if ($edit && $open): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-sliders"></i> Next step</div><div class="card-body d-flex flex-wrap gap-2">
          <?php if (in_array($j['status'], ['queued', 'appointment'], true)): $free = DB::pairs("SELECT id, name FROM cw_bays WHERE status = 'available' AND current_job_id IS NULL ORDER BY sort_order"); ?>
            <form method="post" class="w-100"><?= csrf_field() ?><input type="hidden" name="act" value="assign"><input type="hidden" name="id" value="<?= $id ?>"><div class="row g-2">
              <div class="col-6"><label class="form-label">Bay</label><select class="form-select form-select-sm" name="bay"><?= options($free) ?></select></div>
              <div class="col-6"><label class="form-label">Attendants</label><select class="form-select form-select-sm" name="staff[]" multiple size="3"><?= options(CW::attendants()) ?></select></div>
              <div class="col-12"><button class="btn btn-sm btn-primary" <?= $free ? '' : 'disabled' ?>>Put in bay</button> <?= $free ? '' : '<span class="small text-muted">No bay is free.</span>' ?></div></div></form>
          <?php endif; ?>
          <?php if (in_array($j['status'], ['assigned', 'rework'], true)): ?><?= act_btn('step', 'Start washing', ['id' => $id, 'step' => 'start'], 'btn-primary', 'play-fill') ?><?php endif; ?>
          <?php if ($j['status'] === 'washing'): ?><?= act_btn('step', 'To detailing', ['id' => $id, 'step' => 'detailing'], 'btn-outline-primary') ?><?php endif; ?>
          <?php if (in_array($j['status'], ['washing', 'detailing'], true)): ?><?= act_btn('step', 'Done, to quality check', ['id' => $id, 'step' => 'qc'], 'btn-primary', 'check2') ?><?= act_btn('step', 'Pause', ['id' => $id, 'step' => 'pause'], 'btn-outline-secondary', 'pause') ?><?php endif; ?>
          <?php if ($j['status'] === 'paused'): ?><?= act_btn('step', 'Resume', ['id' => $id, 'step' => 'resume'], 'btn-primary', 'play') ?><?php endif; ?>
          <?php if (in_array($j['status'], CW::ACTIVE, true) && $j['status'] !== 'completed'): ?>
            <form method="post" class="w-100 mt-2"><?= csrf_field() ?><input type="hidden" name="act" value="reassign"><input type="hidden" name="id" value="<?= $id ?>"><label class="form-label">Change attendants</label>
              <div class="d-flex gap-2"><select class="form-select form-select-sm" name="staff[]" multiple size="2"><?= options(CW::attendants(), array_column(array_filter($staff, fn($s) => !$s['released_at']), 'employee_id')) ?></select><button class="btn btn-sm btn-outline-secondary">Save</button></div></form>
          <?php endif; ?>
          <?php if (in_array($j['status'], ['appointment', 'queued', 'assigned'], true)): ?>
            <form method="post" class="w-100 mt-2"><?= csrf_field() ?><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= $id ?>"><label class="form-label">Cancel the job</label>
              <div class="d-flex gap-2"><input class="form-control form-control-sm" name="reason" placeholder="Reason" required><button class="btn btn-sm btn-outline-danger" data-confirm="Cancel this job?">Cancel</button></div>
              <?php if ($j['status'] === 'appointment'): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="no_show" value="1" id="ns"><label class="form-check-label small" for="ns">Customer did not come (no-show)</label></div><?php endif; ?></form>
          <?php endif; ?>
        </div></div>
        <?php endif; ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-people"></i> Attendants</div><ul class="list-tight">
          <?php foreach ($staff as $s): ?><li><span><?= h($s['full_name']) ?></span><span class="small text-muted"><?= h(MB::time($s['assigned_at'])) ?><?= $s['released_at'] ? ' to ' . h(MB::time($s['released_at'])) : ', on the job' ?></span></li><?php endforeach; ?>
          <?php if (!$staff): ?><li class="text-muted">None yet.</li><?php endif; ?></ul></div>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-camera"></i> Photos</div><div class="card-body">
          <div class="d-flex flex-wrap gap-2 mb-2"><?php foreach ($photos as $ph): ?><a href="<?= h(url('file.upload', ['f' => $ph['file_name']])) ?>" target="_blank"><img src="<?= h(url('file.upload', ['f' => $ph['file_name']])) ?>" alt="<?= h($ph['stage']) ?>" style="width:92px;height:70px;object-fit:cover;border-radius:8px;border:1px solid var(--line)"></a><?php endforeach; ?>
            <?php if (!$photos): ?><span class="small text-muted">No photos.</span><?php endif; ?></div>
          <?php if ($edit): ?><form method="post" enctype="multipart/form-data" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="act" value="photo"><input type="hidden" name="id" value="<?= $id ?>">
            <select class="form-select form-select-sm" name="stage" style="max-width:100px"><option value="before">Before</option><option value="after">After</option></select>
            <input class="form-control form-control-sm" type="file" name="photo" accept="image/jpeg,image/png,image/webp" capture="environment"><button class="btn btn-sm btn-outline-secondary">Upload</button></form><?php endif; ?>
        </div></div>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-clock-history"></i> Timeline</div><ul class="list-tight">
          <?php foreach ($events as $e): ?><li><span><strong><?= h(ucfirst(str_replace('_', ' ', $e['event']))) ?></strong><?= $e['bay'] ? ' <span class="muted">' . h($e['bay']) . '</span>' : '' ?><span class="sub"><?= h($e['note'] ?? '') ?></span></span><span class="small text-muted text-end"><?= h(MB::time($e['created_at'])) ?><br><?= h($e['full_name'] ?? '') ?></span></li><?php endforeach; ?></ul></div>
        <div class="card"><div class="card-header"><i class="bi bi-chat-left-text"></i> Complaint or rewash request</div><div class="card-body">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="feedback"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="d-flex gap-2 mb-2"><select class="form-select form-select-sm" name="kind" style="max-width:140px"><option value="complaint">Complaint</option><option value="feedback">Feedback</option></select><input class="form-control form-control-sm" name="subject" placeholder="What happened"></div>
            <textarea class="form-control form-control-sm mb-2" name="details" rows="2"></textarea><button class="btn btn-sm btn-outline-secondary">Record</button></form></div></div>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ---------------------------------------------------------------- list
$status = (string)g('status');
$from = gdate('from', date('Y-m-d', strtotime('-6 days', MB::ts())));
$to = gdate('to', today());
$q = trim((string)g('q'));
$p = ['a' => $from . ' 00:00:00', 'b' => $to . ' 23:59:59'];
$where = 'j.arrived_at BETWEEN :a AND :b';
if ($status === 'open') {
    $where .= " AND j.status IN ('" . implode("','", CW::OPEN) . "')";
} elseif ($status !== '') {
    $where .= ' AND j.status = :s';
    $p['s'] = $status;
}
if ($q !== '') {
    $where .= ' AND (j.job_no LIKE :q OR j.plate_no LIKE :q2 OR cu.name LIKE :q3)';
    $p += ['q' => "%$q%", 'q2' => "%$q%", 'q3' => "%$q%"];
}
$total = (int)DB::value("SELECT COUNT(*) FROM cw_jobs j JOIN customers cu ON cu.id = j.customer_id WHERE $where", $p);
$pg = page_no();
$rows = DB::all("SELECT j.*, cu.name AS customer, vc.name AS class_name, b.name AS bay, i.status AS pay FROM cw_jobs j JOIN customers cu ON cu.id = j.customer_id
                  JOIN cw_vehicle_classes vc ON vc.id = j.vehicle_class_id LEFT JOIN cw_bays b ON b.id = j.bay_id
                  LEFT JOIN bl_invoices i ON i.source_type = 'cw_job' AND i.source_id = j.id WHERE $where ORDER BY j.arrived_at DESC LIMIT 40 OFFSET " . (($pg - 1) * 40), $p);
layout_start('Job Orders', ['actions' => (Access::can($pageKey, 'create') ? btn_link(url($pageKey, ['a' => 'new']), 'New job order', 'btn-primary', 'plus-lg') : '') . ' ' . page_btn('cw.board', [], 'Bay board', 'btn-outline-secondary', 'columns-gap')]);
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Job no., plate or customer">
  <select class="form-select form-select-sm" name="status"><?= options(['' => 'All statuses', 'open' => 'Open (not released)', 'queued' => 'Queued', 'washing' => 'Washing', 'completed' => 'Ready for release',
      'released' => 'Released', 'cancelled' => 'Cancelled'], $status) ?></select>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>">
  <button class="btn btn-sm btn-outline-secondary">Show</button></form>
<div class="card"><div class="table-responsive"><table class="table table-hover">
  <thead><tr><th>Job</th><th>Arrived</th><th>Plate</th><th>Customer</th><th>Bay</th><th>Status</th><th class="text-end">Total</th><th>Payment</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr>
    <td><a class="ref" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['job_no']) ?></a> <span class="small text-muted"><?= h($r['queue_no']) ?></span></td>
    <td class="text-nowrap"><?= h(date('M j, g:i A', strtotime($r['arrived_at']))) ?></td><td><span class="plate"><?= h($r['plate_no']) ?></span> <span class="small text-muted"><?= h($r['class_name']) ?></span></td>
    <td><?= h($r['customer']) ?></td><td><?= h($r['bay'] ?? '') ?></td><td><?= MB::status($r['status']) ?></td><td class="num"><?= h(money($r['total'])) ?></td>
    <td><?= $r['pay'] ? MB::status($r['pay']) . ((int)$r['charge_to_account'] ? ' <span class="small text-muted">fleet</span>' : '') : '' ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No jobs match.', 'droplet') ?><?php endif; ?></div>
<?= pager($total, 40, $pg) ?>
<?php
layout_end();
