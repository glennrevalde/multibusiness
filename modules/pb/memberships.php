<?php
declare(strict_types=1);

/** Memberships: sell and renew plans, see hours used and what is left, and who expires soon. */
MB::requireBiz('pb');
$pageKey = 'pb.memberships';
$tab = (string)g('tab', 'active');
PB::expireMemberships();

ops_actions([
    'sell' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $cust = posted_customer();
        $id = PB::sellMembership($cust, pint('plan_id'), (string)p('starts_on'), pint('renew_from') ?: null);
        $inv = Billing::invoiceFor('pb_membership', $id);
        return ['redirect' => $inv && Access::can('bill.checkout', 'create') ? url('bill.checkout', ['customer' => $cust, 'inv' => $inv['id'], 'only' => 1, 'back' => 'pb.memberships']) : url('pb.memberships'),
            'message' => 'Membership ' . DB::value('SELECT member_no FROM pb_memberships WHERE id = :id', ['id' => $id]) . ' created.'];
    },
    'cancel' => function () use ($pageKey) {
        Access::require($pageKey, 'delete');
        $m = DB::row("SELECT * FROM pb_memberships WHERE id = :id AND status = 'active'", ['id' => pint('id')]);
        if (!$m) {
            fail('This membership is not active.');
        }
        if ((float)$m['hours_used'] > 0) {
            fail('Hours were already used on this membership. It stays until it ends.');
        }
        DB::update('pb_memberships', ['status' => 'cancelled'], 'id = :id', ['id' => $m['id']]);
        Billing::sync('pb_membership', (int)$m['id'], 'cancelled');
        Audit::log('cancel', 'pb', 'membership', (int)$m['id'], $m['member_no'], ['page_key' => $pageKey, 'reason' => p('reason') ?: null]);
        return 'Membership cancelled. Anything paid is now the customer\'s credit (Billing > Refunds).';
    },
]);

$plans = DB::all('SELECT * FROM pb_membership_plans WHERE is_active = 1 ORDER BY price');
$renew = gint('renew');
$rm = $renew ? DB::row('SELECT * FROM pb_memberships WHERE id = :id', ['id' => $renew]) : null;
$soon = date('Y-m-d', strtotime(today() . ' +14 days'));
$cond = ['active' => "m.status = 'active'", 'expiring' => "m.status = 'active' AND m.ends_on <= :soon", 'ended' => "m.status IN ('expired','cancelled')"][$tab] ?? "m.status = 'active'";
$p = $tab === 'expiring' ? ['soon' => $soon] : [];
$rows = DB::all("SELECT m.*, p.name AS plan, c.name AS customer, c.mobile FROM pb_memberships m JOIN pb_membership_plans p ON p.id = m.plan_id JOIN customers c ON c.id = m.customer_id WHERE $cond ORDER BY m.ends_on" . ($tab === 'ended' ? ' DESC' : '') . ' LIMIT 200', $p);
$nExp = (int)DB::value("SELECT COUNT(*) FROM pb_memberships WHERE status = 'active' AND ends_on <= :s", ['s' => $soon]);

layout_start('Memberships', ['actions' => page_btn('pb.plans', [], 'Plans', 'btn-outline-secondary', 'person-badge')]);
?>
<div class="row g-3">
  <?php if (Access::can($pageKey, 'create')): ?>
  <div class="col-lg-4"><div class="card"><div class="card-header"><i class="bi bi-person-plus"></i> <?= $rm ? 'Renew ' . h($rm['member_no']) : 'Sell a membership' ?></div><div class="card-body">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="sell"><?php if ($rm): ?><input type="hidden" name="renew_from" value="<?= (int)$rm['id'] ?>"><?php endif; ?>
      <div class="mb-3"><?= customer_picker('customer_id', $rm['customer_id'] ?? null, !$rm) ?></div>
      <div class="form-label">Plan</div>
      <div class="d-grid gap-2 mb-3"><?php foreach ($plans as $i => $pl): ?>
        <label class="pick-card"><input type="radio" name="plan_id" value="<?= (int)$pl['id'] ?>" <?= ($rm ? (int)$rm['plan_id'] === (int)$pl['id'] : $i === 0) ? 'checked' : '' ?>>
          <span><strong><?= h($pl['name']) ?></strong> <span class="float-end num"><?= h(peso($pl['price'])) ?></span>
          <span class="d-block small text-muted"><?= h(ucfirst($pl['period'])) ?>, <?= rtrim(rtrim((string)$pl['included_hours'], '0'), '.') ?> court hours, <?= (float)$pl['discount_pct'] ?>% off courts, <?= (float)$pl['coffee_discount_pct'] ?>% off coffee</span></span></label>
      <?php endforeach; ?></div>
      <label class="form-label">Starts on</label><input class="form-control mb-3" type="date" name="starts_on" value="<?= h($rm ? date('Y-m-d', max(strtotime($rm['ends_on'] . ' +1 day'), strtotime(today()))) : today()) ?>" required>
      <button class="btn btn-primary"><i class="bi bi-check2"></i> Create and collect</button></form>
  </div></div></div>
  <?php endif; ?>
  <div class="col-lg-8">
    <?= ops_tabs(['active' => 'Active', 'expiring' => 'Ending in 14 days' . ($nExp ? ' (' . $nExp . ')' : ''), 'ended' => 'Ended'], $tab) ?>
    <div class="card"><div class="table-responsive"><table class="table align-middle">
      <thead><tr><th>Member</th><th>Plan</th><th>Period</th><th>Hours used</th><th>Status</th><th>Payment</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $m): $used = (float)$m['hours_used']; $inc = (float)$m['hours_included']; ?><tr>
        <td><span class="ref"><?= h($m['member_no']) ?></span><div><?= safe_link('crm.customers', ['a' => 'view', 'id' => $m['customer_id']], $m['customer']) ?></div></td>
        <td><?= h($m['plan']) ?></td><td class="text-nowrap small"><?= h(fdate($m['starts_on'])) ?><br>to <?= h(fdate($m['ends_on'])) ?></td>
        <td style="min-width:120px"><div class="small"><?= rtrim(rtrim(number_format($used, 2), '0'), '.') ?> of <?= rtrim(rtrim(number_format($inc, 2), '0'), '.') ?> h</div>
          <div class="meter"><span style="width:<?= $inc > 0 ? min(100, round($used / $inc * 100)) : 0 ?>%"></span></div></td>
        <td><?= MB::status($m['status']) ?></td><td><?= pay_state('pb_membership', (int)$m['id']) ?></td>
        <td class="text-end text-nowrap"><?php if (Access::can($pageKey, 'create') && $m['status'] !== 'cancelled'): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['renew' => $m['id'], 'tab' => $tab])) ?>">Renew</a><?php endif; ?>
          <?php if ($m['status'] === 'active' && $used <= 0 && Access::can($pageKey, 'delete')): ?><?= act_btn('cancel', 'Cancel', ['id' => $m['id']], 'btn-link text-danger', '', 'Cancel membership ' . $m['member_no'] . '?') ?><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php if (!$rows): ?><?= empty_state('No memberships here.', 'person-badge') ?><?php endif; ?></div>
  </div>
</div>
<?php
layout_end();
