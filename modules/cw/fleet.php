<?php
declare(strict_types=1);

/**
 * Fleet Accounts: companies whose cars are washed on account. A fleet job can be released before payment while the
 * account's open balance stays within its credit limit; the invoices are collected at the end of the billing cycle.
 */
MB::requireBiz('cw');
$pageKey = 'cw.fleet';

ops_actions([
    'save' => function () use ($pageKey) {
        $cust = posted_customer();
        $old = DB::row('SELECT * FROM cw_fleet_accounts WHERE customer_id = :c', ['c' => $cust]);
        Access::require($pageKey, $old ? 'edit' : 'create');
        if ($cust === MB::walkInId()) {
            fail('Choose the company (not the walk-in profile).');
        }
        $limit = to_num(p('credit_limit'));
        if ($limit < 0) {
            fail('The credit limit cannot be negative.');
        }
        $status = in_array(p('status'), ['active', 'on_hold', 'inactive'], true) ? (string)p('status') : 'active';
        $row = ['credit_limit' => $limit, 'billing_cycle' => in_array(p('billing_cycle'), ['weekly', 'semi_monthly', 'monthly'], true) ? p('billing_cycle') : 'monthly',
            'contact_person' => mb_substr(trim((string)p('contact_person')), 0, 80) ?: null, 'status' => $status];
        if ($old) {
            DB::update('cw_fleet_accounts', $row, 'customer_id = :c', ['c' => $cust]);
        } else {
            Access::require($pageKey, 'approve');
            DB::insert('cw_fleet_accounts', $row + ['customer_id' => $cust, 'approved_by' => Auth::id(), 'approved_at' => MB::now()]);
        }
        DB::run("UPDATE mb_customer_profiles SET classification = 'fleet' WHERE customer_id = :c", ['c' => $cust]);
        DB::update('customers', ['credit_limit' => $limit], 'id = :id', ['id' => $cust]);
        Audit::log($old ? 'update' : 'create', 'cw', 'fleet_account', $cust, MB::customerName($cust), ['page_key' => $pageKey, 'before' => $old, 'after' => $row]);
        return 'Fleet account saved.';
    },
]);

$rows = DB::all("SELECT f.*, c.name, c.mobile, c.email,
                        (SELECT COALESCE(SUM(balance),0) FROM bl_invoices WHERE customer_id = f.customer_id AND status IN ('open','partial')) AS owed,
                        (SELECT COUNT(*) FROM cw_vehicles WHERE customer_id = f.customer_id AND is_active = 1) AS cars,
                        (SELECT COUNT(*) FROM cw_jobs WHERE customer_id = f.customer_id AND arrived_at >= :m) AS jobs_month
                   FROM cw_fleet_accounts f JOIN customers c ON c.id = f.customer_id ORDER BY c.name", ['m' => date('Y-m-01', MB::ts())]);
$edit = gint('edit');
$e = $edit ? DB::row('SELECT * FROM cw_fleet_accounts WHERE customer_id = :c', ['c' => $edit]) : null;
layout_start('Fleet Accounts', ['subtitle' => 'Companies washed on account']);
?>
<div class="row g-3">
  <div class="col-lg-8">
    <?php foreach ($rows as $f): $use = (float)$f['credit_limit'] > 0 ? min(100, (float)$f['owed'] / (float)$f['credit_limit'] * 100) : 0; ?>
    <div class="card mb-3"><div class="card-body">
      <div class="d-flex flex-wrap justify-content-between gap-2">
        <div><h3 class="h5 mb-0"><?= safe_link('crm.customers', ['a' => 'view', 'id' => $f['customer_id']], $f['name']) ?></h3><div class="small text-muted"><?= h($f['contact_person'] ?? '') ?><?= $f['mobile'] ? ', ' . h($f['mobile']) : '' ?></div></div>
        <div class="text-end"><?= MB::status($f['status']) ?><div class="small text-muted">Billed <?= h(str_replace('_', '-', $f['billing_cycle'])) ?></div></div>
      </div>
      <div class="row g-3 mt-1">
        <div class="col-sm-6"><div class="small text-muted mb-1">Open balance <?= h(peso($f['owed'])) ?> of <?= h(peso($f['credit_limit'])) ?></div><div class="meter"><span style="width:<?= round($use) ?>%;<?= $use > 85 ? 'background:var(--bad)' : '' ?>"></span></div></div>
        <div class="col-6 col-sm-3"><div class="small text-muted">Cars</div><strong><?= (int)$f['cars'] ?></strong></div>
        <div class="col-6 col-sm-3"><div class="small text-muted">Jobs this month</div><strong><?= (int)$f['jobs_month'] ?></strong></div>
      </div>
      <div class="d-flex flex-wrap gap-2 mt-3"><?= checkout_link((int)$f['customer_id'], 'Collect', 'btn-outline-primary') ?>
        <?= page_btn('bill.print', ['doc' => 'statement', 'id' => $f['customer_id'], 'back' => $pageKey], 'Statement', 'btn-outline-secondary', 'printer') ?>
        <?= page_btn('cw.vehicles', ['q' => $f['name']], 'Cars', 'btn-outline-secondary', 'car-front') ?>
        <?php if (Access::can($pageKey, 'edit')): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['edit' => $f['customer_id']])) ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?></div>
    </div></div>
    <?php endforeach; ?>
    <?php if (!$rows): ?><div class="card"><?= empty_state('No fleet accounts yet.', 'truck') ?></div><?php endif; ?>
  </div>
  <?php if (Access::can($pageKey, $e ? 'edit' : 'create')): ?>
  <div class="col-lg-4"><div class="card"><div class="card-header"><i class="bi bi-truck"></i> <?= $e ? 'Edit ' . h(MB::customerName($edit)) : 'New fleet account' ?></div><div class="card-body">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="save">
      <?php if ($e): ?><input type="hidden" name="customer_id" value="<?= (int)$edit ?>"><?php else: ?><div class="mb-3"><?= customer_picker('customer_id', null, true, 'Company') ?></div><?php endif; ?>
      <div class="row g-2">
        <div class="col-6"><label class="form-label">Credit limit</label><input class="form-control text-end" name="credit_limit" inputmode="decimal" value="<?= h(number_format((float)($e['credit_limit'] ?? 20000), 2, '.', '')) ?>"></div>
        <div class="col-6"><label class="form-label">Billing</label><select class="form-select" name="billing_cycle"><?= options(['weekly' => 'Weekly', 'semi_monthly' => 'Twice a month', 'monthly' => 'Monthly'], $e['billing_cycle'] ?? 'monthly') ?></select></div>
        <div class="col-12"><label class="form-label">Contact person</label><input class="form-control" name="contact_person" maxlength="80" value="<?= h($e['contact_person'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label">Status</label><select class="form-select" name="status"><?= options(['active' => 'Active', 'on_hold' => 'On hold (pay before release)', 'inactive' => 'Closed'], $e['status'] ?? 'active') ?></select></div>
      </div>
      <button class="btn btn-primary mt-3">Save</button><?php if ($e): ?> <a class="btn btn-outline-secondary mt-3" href="<?= h(url($pageKey)) ?>">Cancel</a><?php endif; ?></form>
    <?php if (!$e): ?><p class="small text-muted mt-3 mb-0">Opening a fleet account needs the approve right on this page.</p><?php endif; ?>
  </div></div></div>
  <?php endif; ?>
</div>
<?php
layout_end();
