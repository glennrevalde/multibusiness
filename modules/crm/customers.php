<?php
declare(strict_types=1);

/**
 * Customer Profiles: one customer across the courts, the carwash and the coffee shop (the same customer as in
 * Customers & A/R). The profile shows every booking, wash and order, invoices and payments, points, vehicles,
 * memberships, delivery addresses and feedback; duplicates are merged into one.
 */
$pageKey = 'crm.customers';
$a = (string)g('a', 'list');
$id = (int)(p('id') ?: g('id'));
const CRM_CLASSES = ['regular' => 'Regular', 'member' => 'Member', 'vip' => 'VIP', 'fleet' => 'Fleet / corporate', 'staff' => 'Staff'];

ops_actions([
    'save' => function () use ($pageKey, $id) {
        Access::require($pageKey, $id ? 'edit' : 'create');
        $name = trim((string)p('name'));
        $mobile = preg_replace('/[^0-9+]/', '', (string)p('mobile'));
        $email = trim((string)p('email'));
        if ($name === '') {
            fail('Enter the customer\'s name.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fail('Check the email address.');
        }
        if ($mobile !== '' && DB::value('SELECT id FROM customers WHERE mobile = :m AND id <> :id', ['m' => $mobile, 'id' => (int)$id])) {
            fail('Another customer already has mobile ' . $mobile . '. Open that profile, or merge the two.');
        }
        $cid = $id;
        DB::tx(function () use (&$cid, $name, $mobile, $email) {
            $row = ['name' => mb_substr($name, 0, 120), 'mobile' => $mobile ?: null, 'email' => $email ?: null, 'billing_address' => mb_substr(trim((string)p('address')), 0, 255) ?: null,
                'company_name' => mb_substr(trim((string)p('company_name')), 0, 120) ?: null];
            if ($cid) {
                DB::update('customers', $row, 'id = :id', ['id' => $cid]);
            } else {
                $cid = MB::findOrCreateCustomer($name, $mobile, $email);
                DB::update('customers', $row, 'id = :id', ['id' => $cid]);
            }
            DB::run('INSERT INTO mb_customer_profiles (customer_id, classification, birthday, preferences, consent_marketing) VALUES (:c, :k, :b, :p, :m)
                     ON DUPLICATE KEY UPDATE classification = VALUES(classification), birthday = VALUES(birthday), preferences = VALUES(preferences), consent_marketing = VALUES(consent_marketing)',
                ['c' => $cid, 'k' => array_key_exists(p('classification'), CRM_CLASSES) ? p('classification') : 'regular', 'b' => valid_date((string)p('birthday')) ? p('birthday') : null,
                    'p' => mb_substr(trim((string)p('preferences')), 0, 255) ?: null, 'm' => p('consent_marketing') ? 1 : 0]);
        });
        Audit::log($id ? 'update' : 'create', 'crm', 'customer', (int)$cid, $name, ['page_key' => $pageKey]);
        return ['redirect' => url($pageKey, ['a' => 'view', 'id' => $cid]), 'message' => 'Customer saved.'];
    },
    'address' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'edit');
        if (trim((string)p('address')) === '') {
            fail('Enter the address.');
        }
        if (p('is_default')) {
            DB::run('UPDATE mb_customer_addresses SET is_default = 0 WHERE customer_id = :c', ['c' => $id]);
        }
        DB::insert('mb_customer_addresses', ['customer_id' => $id, 'label' => mb_substr(trim((string)p('label')), 0, 40) ?: 'Home', 'address' => mb_substr(trim((string)p('address')), 0, 255),
            'landmark' => mb_substr(trim((string)p('landmark')), 0, 160) ?: null, 'zone_id' => pint('zone_id') ?: null, 'is_default' => p('is_default') ? 1 : 0]);
        return 'Address added.';
    },
    'address_del' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'edit');
        DB::run('DELETE FROM mb_customer_addresses WHERE id = :a AND customer_id = :c', ['a' => pint('address_id'), 'c' => $id]);
        return 'Address removed.';
    },
    'points' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'approve');
        $pts = to_num(p('points'));
        if ($pts == 0 || trim((string)p('reason')) === '') {
            fail('Enter the points (negative to take away) and the reason.');
        }
        if (Billing::points($id) + $pts < 0) {
            fail('The customer has only ' . qty(Billing::points($id)) . ' points.');
        }
        DB::insert('mb_loyalty_ledger', ['customer_id' => $id, 'points' => $pts, 'reason' => 'adjust', 'source_type' => 'manual', 'source_id' => null, 'created_by' => Auth::id()]);
        Billing::syncPoints($id);
        Audit::log('adjust', 'crm', 'loyalty', $id, MB::customerName($id), ['page_key' => $pageKey, 'amount' => $pts, 'reason' => p('reason')]);
        return 'Points adjusted.';
    },
    'merge' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'delete');
        $from = pint('merge_from');
        if (!$from || $from === $id) {
            fail('Choose the duplicate profile to merge into this one.');
        }
        if (DB::value('SELECT is_walk_in FROM mb_customer_profiles WHERE customer_id IN (:a, :b) AND is_walk_in = 1', ['a' => $id, 'b' => $from])) {
            fail('The walk-in profile cannot be merged.');
        }
        crm_merge($from, $id);
        return 'Profiles merged. ' . MB::customerName($from) . ' now points to this profile.';
    },
]);

/**
 * Moves everything of a duplicate operations profile to the kept one. Accounting documents stay with the customer they
 * were issued to (posted documents are not rewritten); the duplicate is closed and marked as merged.
 */
function crm_merge(int $from, int $into): void
{
    DB::tx(function () use ($from, $into) {
        foreach (['pb_reservations', 'pb_memberships', 'pb_equipment_rentals', 'cw_jobs', 'cw_vehicles', 'cf_orders', 'mb_customer_addresses', 'mb_feedback', 'mb_loyalty_ledger', 'bl_visits'] as $t) {
            DB::run("UPDATE $t SET customer_id = :i WHERE customer_id = :f", ['i' => $into, 'f' => $from]);
        }
        DB::run("UPDATE mb_customer_accounts SET customer_id = :i WHERE customer_id = :f AND NOT EXISTS (SELECT 1 FROM (SELECT customer_id FROM mb_customer_accounts WHERE customer_id = :i2) x)", ['i' => $into, 'f' => $from, 'i2' => $into]);
        DB::run("INSERT INTO mb_customer_profiles (customer_id, merged_into_id) VALUES (:f, :i) ON DUPLICATE KEY UPDATE merged_into_id = VALUES(merged_into_id)", ['f' => $from, 'i' => $into]);
        DB::update('customers', ['is_active' => 0, 'notes' => 'Merged into customer #' . $into . ' on ' . today()], 'id = :id', ['id' => $from]);
        Billing::syncPoints($into);
        Billing::syncPoints($from);
        Audit::log('merge', 'crm', 'customer', $into, MB::customerName($into), ['page_key' => 'crm.customers', 'before' => ['merged_from' => $from]]);
    });
}

if ($a === 'edit' || $a === 'new') {
    $c = $id ? DB::row('SELECT c.*, p.* FROM customers c LEFT JOIN mb_customer_profiles p ON p.customer_id = c.id WHERE c.id = :id', ['id' => $id]) : [];
    layout_start($id ? 'Edit ' . $c['name'] : 'New customer', ['actions' => btn_link($id ? url($pageKey, ['a' => 'view', 'id' => $id]) : url($pageKey), 'Back', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="card" style="max-width:760px"><div class="card-body">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?= $id ?>">
        <div class="row g-3">
          <div class="col-sm-7"><label class="form-label">Name</label><input class="form-control" name="name" value="<?= h($c['name'] ?? '') ?>" required maxlength="120"></div>
          <div class="col-sm-5"><label class="form-label">Kind</label><select class="form-select" name="classification"><?= options(CRM_CLASSES, $c['classification'] ?? 'regular') ?></select></div>
          <div class="col-sm-6"><label class="form-label">Mobile</label><input class="form-control" name="mobile" value="<?= h($c['mobile'] ?? '') ?>" inputmode="tel" placeholder="09171234567"></div>
          <div class="col-sm-6"><label class="form-label">Email</label><input class="form-control" type="email" name="email" value="<?= h($c['email'] ?? '') ?>"></div>
          <div class="col-sm-6"><label class="form-label">Company (fleet, corporate)</label><input class="form-control" name="company_name" value="<?= h($c['company_name'] ?? '') ?>"></div>
          <div class="col-sm-6"><label class="form-label">Birthday</label><input class="form-control" type="date" name="birthday" value="<?= h($c['birthday'] ?? '') ?>"></div>
          <div class="col-12"><label class="form-label">Billing address</label><input class="form-control" name="address" value="<?= h($c['billing_address'] ?? '') ?>"></div>
          <div class="col-12"><label class="form-label">Preferences</label><input class="form-control" name="preferences" value="<?= h($c['preferences'] ?? '') ?>" placeholder="Oat milk, less sweet; court 4 in the evening"></div>
          <div class="col-12"><label class="form-check"><input class="form-check-input" type="checkbox" name="consent_marketing" value="1" <?= !empty($c['consent_marketing']) ? 'checked' : '' ?>> <span class="form-check-label">Agrees to receive promotions (Data Privacy Act consent)</span></label></div>
        </div>
        <button class="btn btn-primary mt-3">Save customer</button></form></div></div>
    <?php
    layout_end();
    exit;
}

if ($a === 'view') {
    $c = DB::row('SELECT c.*, p.classification, p.birthday, p.preferences, p.is_walk_in, p.loyalty_points, p.merged_into_id, p.consent_marketing, p.created_at AS since
                    FROM customers c LEFT JOIN mb_customer_profiles p ON p.customer_id = c.id WHERE c.id = :id', ['id' => $id]);
    if (!$c) {
        flash('warning', 'Customer not found.');
        redirect(url($pageKey));
    }
    $tab = (string)g('tab', 'activity');
    $allowed = MB::allowed();
    $p = [];
    $billed = DB::row("SELECT COALESCE(SUM(total),0) AS total, COALESCE(SUM(balance),0) AS bal FROM bl_invoices WHERE customer_id = :c AND status <> 'void' AND " . MB::bizCond('business', $p), $p + ['c' => $id]);
    $byBiz = DB::pairs("SELECT business, SUM(total) FROM bl_invoices WHERE customer_id = :c AND status <> 'void' GROUP BY business", ['c' => $id]);
    $credit = Billing::creditOf($id);
    $mem = PB::membership($id, today());
    $acct = DB::row('SELECT * FROM mb_customer_accounts WHERE customer_id = :c', ['c' => $id]);
    $fleet = DB::row('SELECT * FROM cw_fleet_accounts WHERE customer_id = :c', ['c' => $id]);
    $actions = checkout_link($id, 'Collect', 'btn-primary') . ' ';
    if (Access::can($pageKey, 'edit')) {
        $actions .= btn_link(url($pageKey, ['a' => 'edit', 'id' => $id]), 'Edit', 'btn-outline-secondary', 'pencil') . ' ';
    }
    $actions .= page_btn('bill.print', ['doc' => 'statement', 'id' => $id, 'back' => $pageKey], 'Statement', 'btn-outline-secondary', 'printer');
    layout_start($c['name'], ['subtitle' => trim(($c['mobile'] ?? '') . ($c['email'] ? ', ' . $c['email'] : ''), ', ') ?: 'No contact details', 'actions' => $actions]);
    if ($c['merged_into_id']) {
        echo '<div class="alert alert-warning">This profile was merged into ' . safe_link($pageKey, ['a' => 'view', 'id' => $c['merged_into_id']], MB::customerName((int)$c['merged_into_id'])) . '.</div>';
    }
    ?>
    <div class="figures">
      <div class="stat"><div class="label">Kind</div><div class="value" style="font-size:1.4rem"><?= h(CRM_CLASSES[$c['classification'] ?? 'regular'] ?? 'Regular') ?></div><div class="note"><?= $mem ? h($mem['plan_name']) . ' until ' . h(fdate($mem['ends_on'])) : ($fleet ? 'Fleet account, limit ' . h(peso($fleet['credit_limit'])) : 'Customer since ' . h(fdate($c['since'] ?? $c['created_at']))) ?></div></div>
      <div class="stat" data-accent="ok"><div class="label">Total spent</div><div class="value"><?= h(peso($billed['total'])) ?></div><div class="note"><?php foreach (['pb', 'cw', 'cf'] as $b): if (!in_array($b, $allowed, true)) continue; ?><?= h(MB::name($b)) ?> <?= h(money($byBiz[$b] ?? 0)) ?>&nbsp; <?php endforeach; ?></div></div>
      <div class="stat" data-accent="warn"><div class="label">Balance due</div><div class="value"><?= h(peso($billed['bal'])) ?></div><div class="note"><?= $credit > 0 ? 'Credit to refund ' . h(peso($credit)) : 'No credit' ?></div></div>
      <div class="stat" data-accent="cf"><div class="label">Loyalty points</div><div class="value"><?= h(qty($c['loyalty_points'] ?? 0)) ?></div><div class="note">Worth <?= h(peso((float)($c['loyalty_points'] ?? 0) * MB::settingNum('cf_loyalty_point_value'))) ?> at the coffee shop</div></div>
    </div>
    <?= ops_tabs(['activity' => 'Activity', 'billing' => 'Invoices and payments', 'vehicles' => 'Vehicles and memberships', 'details' => 'Details', 'feedback' => 'Feedback'], $tab) ?>
    <?php if ($tab === 'activity'):
        $rows = [];
        if (in_array('pb', $allowed, true)) {
            foreach (DB::all("SELECT r.id, r.ref_no, r.starts_at AS at, r.status, r.total, ct.name AS what FROM pb_reservations r JOIN pb_courts ct ON ct.id = r.court_id WHERE r.customer_id = :c ORDER BY r.starts_at DESC LIMIT 40", ['c' => $id]) as $r) {
                $rows[] = ['pb', $r['at'], safe_link('pb.reservations', ['a' => 'view', 'id' => $r['id']], $r['ref_no']), 'Court booking, ' . $r['what'] . ', ' . MB::time($r['at']), $r['status'], $r['total']];
            }
        }
        if (in_array('cw', $allowed, true)) {
            foreach (DB::all("SELECT j.id, j.job_no, j.arrived_at AS at, j.status, j.total, v.plate_no, (SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM cw_job_services WHERE job_id = j.id AND is_void = 0) AS what FROM cw_jobs j JOIN cw_vehicles v ON v.id = j.vehicle_id WHERE j.customer_id = :c ORDER BY j.arrived_at DESC LIMIT 40", ['c' => $id]) as $r) {
                $rows[] = ['cw', $r['at'], safe_link('cw.jobs', ['a' => 'view', 'id' => $r['id']], $r['job_no']), $r['plate_no'] . ': ' . $r['what'], $r['status'], $r['total']];
            }
        }
        if (in_array('cf', $allowed, true)) {
            foreach (DB::all("SELECT o.id, o.order_no, o.created_at AS at, o.status, o.total, o.order_type, (SELECT GROUP_CONCAT(CONCAT(qty, ' ', name) SEPARATOR ', ') FROM cf_order_items WHERE order_id = o.id AND status <> 'cancelled') AS what FROM cf_orders o WHERE o.customer_id = :c AND o.status <> 'parked' ORDER BY o.created_at DESC LIMIT 40", ['c' => $id]) as $r) {
                $rows[] = ['cf', $r['at'], safe_link('cf.orders', ['a' => 'view', 'id' => $r['id']], $r['order_no']), (CF::ORDER_TYPES[$r['order_type']] ?? '') . ': ' . $r['what'], $r['status'], $r['total']];
            }
        }
        usort($rows, fn($x, $y) => strcmp($y[1], $x[1]));
        ?>
        <div class="card"><div class="table-responsive"><table class="table table-hover align-middle">
          <thead><tr><th>When</th><th>Business</th><th>Reference</th><th>What</th><th>Status</th><th class="text-end">Amount</th></tr></thead><tbody>
          <?php foreach (array_slice($rows, 0, 80) as [$b, $at, $ref, $what, $st, $amt]): ?><tr><td class="text-nowrap"><?= h(date('M j, Y g:i A', strtotime($at))) ?></td><td><?= MB::bizLabel($b) ?></td><td><?= $ref ?></td>
            <td class="small"><?= h($what) ?></td><td><?= MB::status($st) ?></td><td class="num"><?= h(money($amt)) ?></td></tr><?php endforeach; ?>
          </tbody></table></div><?php if (!$rows): ?><?= empty_state('No visits yet.', 'clock-history') ?><?php endif; ?></div>
    <?php elseif ($tab === 'billing'):
        $p = ['c' => $id];
        $invs = DB::all("SELECT * FROM bl_invoices WHERE customer_id = :c AND " . MB::bizCond('business', $p) . " ORDER BY invoice_date DESC, id DESC LIMIT 60", $p);
        $rcp = DB::all("SELECT r.*, (SELECT GROUP_CONCAT(DISTINCT pm.name SEPARATOR ', ') FROM bl_tenders t JOIN payment_methods pm ON pm.id = t.payment_method_id WHERE t.receipt_id = r.id) AS methods FROM bl_receipts r WHERE r.customer_id = :c ORDER BY r.id DESC LIMIT 40", ['c' => $id]);
        ?>
        <div class="row g-3"><div class="col-lg-7"><div class="card"><div class="card-header"><i class="bi bi-file-earmark-text"></i> Invoices</div><div class="table-responsive"><table class="table table-sm table-hover">
          <thead><tr><th>Invoice</th><th>Date</th><th>For</th><th>Status</th><th class="text-end">Total</th><th class="text-end">Balance</th></tr></thead><tbody>
          <?php foreach ($invs as $i): ?><tr><td><?= Txn::link((int)$i['txn_id'], $i['invoice_no']) ?></td><td><?= h(fdate($i['invoice_date'])) ?></td><td><?= MB::bizLabel($i['business']) ?> <span class="small"><?= h($i['source_ref']) ?></span></td>
            <td><?= MB::status($i['status']) ?></td><td class="num"><?= h(money($i['total'])) ?></td><td class="num"><?= (float)$i['balance'] > 0 ? h(money($i['balance'])) : '' ?></td></tr><?php endforeach; ?>
          </tbody></table></div><?php if (!$invs): ?><?= empty_state('No invoices.', 'file-earmark') ?><?php endif; ?></div></div>
          <div class="col-lg-5"><div class="card"><div class="card-header"><i class="bi bi-receipt"></i> Payments</div><ul class="list-tight">
          <?php foreach ($rcp as $r): ?><li><span><?= safe_link('bill.payments', ['a' => 'view', 'id' => $r['id']], $r['receipt_no']) ?><span class="sub"><?= h(fdatetime($r['created_at']) . ', ' . ($r['methods'] ?? '')) ?></span></span><span class="text-end"><span class="num"><?= h(money($r['amount'])) ?></span><br><?= MB::status($r['status']) ?></span></li><?php endforeach; ?>
          </ul><?php if (!$rcp): ?><?= empty_state('No payments.', 'receipt') ?><?php endif; ?></div></div></div>
    <?php elseif ($tab === 'vehicles'):
        $veh = DB::all('SELECT v.*, k.name AS class_name FROM cw_vehicles v JOIN cw_vehicle_classes k ON k.id = v.vehicle_class_id WHERE v.customer_id = :c ORDER BY v.plate_no', ['c' => $id]);
        $mems = DB::all('SELECT m.*, p.name AS plan FROM pb_memberships m JOIN pb_membership_plans p ON p.id = m.plan_id WHERE m.customer_id = :c ORDER BY m.starts_on DESC', ['c' => $id]);
        ?>
        <div class="row g-3"><div class="col-lg-6"><div class="card"><div class="card-header"><i class="bi bi-car-front"></i> Vehicles</div><ul class="list-tight">
          <?php foreach ($veh as $v): ?><li><span><?= safe_link('cw.vehicles', ['id' => $v['id']], $v['plate_no']) ?><span class="sub"><?= h(trim($v['brand'] . ' ' . $v['model'] . ' ' . $v['color']) . ', ' . $v['class_name']) ?></span></span><?= page_btn('cw.jobs', ['a' => 'new', 'plate' => $v['plate_no']], 'New job', 'btn-outline-secondary') ?></li><?php endforeach; ?>
          </ul><?php if (!$veh): ?><?= empty_state('No vehicles.', 'car-front') ?><?php endif; ?></div></div>
          <div class="col-lg-6"><div class="card"><div class="card-header"><i class="bi bi-person-badge"></i> Memberships</div><ul class="list-tight">
          <?php foreach ($mems as $m): ?><li><span><span class="ref"><?= h($m['member_no']) ?></span> <?= h($m['plan']) ?><span class="sub"><?= h(fdate($m['starts_on']) . ' to ' . fdate($m['ends_on'])) ?>, <?= h(qty($m['hours_used'])) ?> of <?= h(qty($m['hours_included'])) ?> hours used</span></span><?= MB::status($m['status']) ?></li><?php endforeach; ?>
          </ul><?php if (!$mems): ?><?= empty_state('No memberships.', 'person-badge') ?><?php endif; ?></div></div></div>
    <?php elseif ($tab === 'details'):
        $addrs = DB::all('SELECT a.*, z.name AS zone FROM mb_customer_addresses a LEFT JOIN cf_delivery_zones z ON z.id = a.zone_id WHERE a.customer_id = :c ORDER BY a.is_default DESC, a.id', ['c' => $id]);
        $pts = DB::all('SELECT * FROM mb_loyalty_ledger WHERE customer_id = :c ORDER BY id DESC LIMIT 20', ['c' => $id]);
        ?>
        <div class="row g-3">
          <div class="col-lg-6"><div class="card mb-3"><div class="card-body"><dl class="dl">
            <?= dl_row('Mobile', h($c['mobile'] ?? '-')) ?><?= dl_row('Email', h($c['email'] ?? '-')) ?><?= dl_row('Company', h($c['company_name'] ?? '-')) ?><?= dl_row('Address', h($c['billing_address'] ?? '-')) ?>
            <?= dl_row('Birthday', $c['birthday'] ? h(date('F j', strtotime($c['birthday']))) : '-') ?><?= dl_row('Preferences', h($c['preferences'] ?? '-')) ?>
            <?= dl_row('Promotions', $c['consent_marketing'] ? 'Agreed to receive' : 'Not agreed') ?><?= dl_row('Online account', $acct ? h($acct['email']) . ' ' . MB::status($acct['status'] === 'active' ? 'active' : 'inactive') . ($acct['last_login_at'] ? '<div class="small text-muted">last sign-in ' . h(fdatetime($acct['last_login_at'])) . '</div>' : '') : 'None') ?>
          </dl></div></div>
          <div class="card"><div class="card-header"><i class="bi bi-geo-alt"></i> Delivery addresses</div><ul class="list-tight">
            <?php foreach ($addrs as $ad): ?><li><span><strong><?= h($ad['label']) ?></strong><?= $ad['is_default'] ? ' <span class="small text-muted">(default)</span>' : '' ?><span class="sub"><?= h($ad['address'] . ($ad['landmark'] ? ', near ' . $ad['landmark'] : '') . ($ad['zone'] ? ' / ' . $ad['zone'] : '')) ?></span></span>
              <?php if (Access::can($pageKey, 'edit')): ?><?= act_btn('address_del', 'Remove', ['id' => $id, 'address_id' => $ad['id']], 'btn-link text-danger', '', 'Remove this address?') ?><?php endif; ?></li><?php endforeach; ?></ul>
            <?php if (Access::can($pageKey, 'edit')): ?><div class="card-body border-top"><form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="act" value="address"><input type="hidden" name="id" value="<?= $id ?>">
              <div class="col-4"><input class="form-control form-control-sm" name="label" placeholder="Home"></div><div class="col-8"><input class="form-control form-control-sm" name="address" placeholder="Street, barangay, city" required></div>
              <div class="col-6"><input class="form-control form-control-sm" name="landmark" placeholder="Landmark"></div><div class="col-6"><select class="form-select form-select-sm" name="zone_id"><?= options(['' => 'Zone'] + DB::pairs('SELECT id, name FROM cf_delivery_zones WHERE is_active = 1 ORDER BY name')) ?></select></div>
              <div class="col-12 d-flex justify-content-between align-items-center"><label class="form-check small mb-0"><input class="form-check-input" type="checkbox" name="is_default" value="1"> Default</label><button class="btn btn-sm btn-outline-primary">Add address</button></div></form></div><?php endif; ?></div></div>
          <div class="col-lg-6"><div class="card mb-3"><div class="card-header"><i class="bi bi-stars"></i> Points history</div><ul class="list-tight">
            <?php foreach ($pts as $pt): ?><li><span><?= h(ucfirst($pt['reason'])) ?><span class="sub"><?= h(fdatetime($pt['created_at'])) ?></span></span><span class="num <?= (float)$pt['points'] < 0 ? 'text-danger' : '' ?>"><?= (float)$pt['points'] > 0 ? '+' : '' ?><?= h(qty($pt['points'])) ?></span></li><?php endforeach; ?></ul>
            <?php if (Access::can($pageKey, 'approve')): ?><div class="card-body border-top"><form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="act" value="points"><input type="hidden" name="id" value="<?= $id ?>">
              <div class="col-4"><input class="form-control form-control-sm text-end" name="points" placeholder="+50 / -20" required></div><div class="col-8"><input class="form-control form-control-sm" name="reason" placeholder="Reason" required></div>
              <div class="col-12"><button class="btn btn-sm btn-outline-secondary">Adjust points</button></div></form></div><?php endif; ?></div>
            <?php if (Access::can($pageKey, 'delete') && !$c['is_walk_in']): ?>
            <div class="card"><div class="card-header"><i class="bi bi-intersect"></i> Merge a duplicate into this profile</div><div class="card-body">
              <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="merge"><input type="hidden" name="id" value="<?= $id ?>">
                <select class="form-select mb-2" name="merge_from" data-combo><?= options(['' => 'Choose the duplicate'] + array_diff_key(MB::customerOptions(), [$id => 1, MB::walkInId() => 1])) ?></select>
                <p class="small text-muted">Bookings, washes, orders, vehicles, addresses, points and feedback move here. Invoices already issued stay under their customer in the books; the duplicate is closed.</p>
                <button class="btn btn-sm btn-outline-danger" data-confirm="Merge the chosen profile into <?= h($c['name']) ?>? This cannot be undone.">Merge</button></form></div></div>
            <?php endif; ?></div>
        </div>
    <?php else:
        $fb = DB::all('SELECT * FROM mb_feedback WHERE customer_id = :c ORDER BY id DESC', ['c' => $id]);
        ?>
        <div class="card"><ul class="list-tight"><?php foreach ($fb as $f): ?><li><span><?= MB::bizLabel($f['business']) ?> <strong><?= h($f['subject']) ?></strong> <?= $f['rating'] ? '<span class="stars">' . str_repeat('&#9733;', (int)$f['rating']) . '</span>' : '' ?><span class="sub"><?= h(fdatetime($f['created_at'])) ?>, <?= h($f['kind']) ?></span></span><?= MB::status($f['status']) ?></li><?php endforeach; ?></ul>
          <?php if (!$fb): ?><?= empty_state('No feedback from this customer.', 'chat-square-text') ?><?php endif; ?>
          <?php if (Access::page('crm.feedback')): ?><div class="card-body border-top"><?= page_btn('crm.feedback', ['a' => 'new', 'customer' => $id], 'Record feedback', 'btn-outline-primary', 'plus-lg') ?></div><?php endif; ?></div>
    <?php endif; ?>
    <?php
    layout_end();
    exit;
}

// ---------------------------------------------------------------- list
$q = trim((string)g('q'));
$kind = (string)g('kind');
$p = [];
$where = 'c.is_active = 1 AND (pr.merged_into_id IS NULL)';
if ($q !== '') {
    $where .= ' AND (c.name LIKE :q OR c.mobile LIKE :q2 OR c.email LIKE :q3 OR c.id IN (SELECT customer_id FROM cw_vehicles WHERE plate_no LIKE :q4))';
    $p += ['q' => "%$q%", 'q2' => "%$q%", 'q3' => "%$q%", 'q4' => "%$q%"];
}
if ($kind !== '') {
    $where .= ' AND pr.classification = :k';
    $p['k'] = $kind;
}
$total = (int)DB::value("SELECT COUNT(*) FROM customers c LEFT JOIN mb_customer_profiles pr ON pr.customer_id = c.id WHERE $where", $p);
$pg = page_no();
$rows = DB::all("SELECT c.id, c.name, c.mobile, c.email, pr.classification, pr.loyalty_points, pr.is_walk_in,
                        (SELECT MAX(invoice_date) FROM bl_invoices WHERE customer_id = c.id) AS last_visit,
                        (SELECT COALESCE(SUM(total),0) FROM bl_invoices WHERE customer_id = c.id AND status <> 'void') AS spent,
                        (SELECT COALESCE(SUM(balance),0) FROM bl_invoices WHERE customer_id = c.id AND status IN ('open','partial')) AS owed,
                        (SELECT GROUP_CONCAT(DISTINCT business) FROM bl_invoices WHERE customer_id = c.id) AS bizs
                   FROM customers c LEFT JOIN mb_customer_profiles pr ON pr.customer_id = c.id WHERE $where ORDER BY last_visit IS NULL, last_visit DESC, c.name LIMIT 50 OFFSET " . (($pg - 1) * 50), $p);
layout_start('Customer Profiles', ['subtitle' => 'One profile across the courts, the carwash and the coffee shop',
    'actions' => Access::can($pageKey, 'create') ? btn_link(url($pageKey, ['a' => 'new']), 'New customer', 'btn-primary', 'person-plus') : '']);
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Name, mobile, email or plate">
  <select class="form-select form-select-sm" name="kind"><?= options(['' => 'All kinds'] + CRM_CLASSES, $kind) ?></select><button class="btn btn-sm btn-outline-secondary">Find</button></form>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle">
  <thead><tr><th>Customer</th><th>Kind</th><th>Uses</th><th>Last visit</th><th class="text-end">Spent</th><th class="text-end">Owes</th><th class="text-end">Points</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><a href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><strong><?= h($r['name']) ?></strong></a><div class="small text-muted"><?= h(trim(($r['mobile'] ?? '') . ' ' . ($r['email'] ?? ''))) ?></div></td>
    <td><?= $r['is_walk_in'] ? '<span class="muted">Walk-in profile</span>' : h(CRM_CLASSES[$r['classification'] ?? 'regular'] ?? '') ?></td>
    <td class="text-nowrap"><?php foreach (array_filter(explode(',', (string)$r['bizs'])) as $b): ?><span class="biz-dot" style="background:var(--<?= h($b) ?>)" title="<?= h(MB::name($b)) ?>"></span><?php endforeach; ?></td>
    <td><?= $r['last_visit'] ? h(fdate($r['last_visit'])) : '' ?></td><td class="num"><?= h(money($r['spent'])) ?></td><td class="num <?= (float)$r['owed'] > 0 ? 'text-danger' : '' ?>"><?= (float)$r['owed'] > 0 ? h(money($r['owed'])) : '' ?></td><td class="num"><?= h(qty($r['loyalty_points'] ?? 0)) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No customers match.', 'people') ?><?php endif; ?></div>
<?= pager($total, 50, $pg) ?>
<?php
layout_end();
