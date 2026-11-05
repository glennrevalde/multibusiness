<?php
declare(strict_types=1);

/**
 * Operations Dashboard: the day across the three businesses. Every panel shows only what the user may open, and only
 * the businesses they work with. Figures are labelled for what they are: sales (invoices of the day), collections
 * (money received), receivables (still open) and expenses (from the books).
 */

$allowed = MB::allowed();
$p = [];
$bizCond = MB::bizCond('i.business', $p);
$today = today();
$monthStart = date('Y-m-01', MB::ts());

$sales = DB::pairs("SELECT i.business, COALESCE(SUM(i.total),0) FROM bl_invoices i WHERE i.invoice_date = :d AND i.status <> 'void' AND $bizCond GROUP BY i.business", ['d' => $today] + $p);
$salesMonth = DB::pairs("SELECT i.business, COALESCE(SUM(i.total),0) FROM bl_invoices i WHERE i.invoice_date BETWEEN :a AND :b AND i.status <> 'void' AND $bizCond GROUP BY i.business",
    ['a' => $monthStart, 'b' => $today] + $p);
$collected = (float)DB::value("SELECT COALESCE(SUM(a.amount),0) FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id JOIN bl_invoices i ON i.id = a.invoice_id
                                WHERE t.status = 'posted' AND DATE(COALESCE(t.verified_at, t.created_at)) = :d AND $bizCond", ['d' => $today] + $p);
$receivable = (float)DB::value("SELECT COALESCE(SUM(i.balance),0) FROM bl_invoices i WHERE i.status IN ('open','partial') AND $bizCond", $p);
$overdue = (float)DB::value("SELECT COALESCE(SUM(i.balance),0) FROM bl_invoices i WHERE i.status IN ('open','partial') AND i.due_date < :d AND $bizCond", ['d' => $today] + $p);
$expenses = (float)DB::value("SELECT COALESCE(SUM(j.debit - j.credit),0) FROM journal_lines j JOIN accounts a ON a.id = j.account_id
                               WHERE a.account_type IN ('Expense','Cost of Goods Sold','Other Expense') AND j.txn_date BETWEEN :a AND :b", ['a' => $monthStart, 'b' => $today]);
$week = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days", strtotime($today)));
    $week[$d] = (float)DB::value("SELECT COALESCE(SUM(i.total),0) FROM bl_invoices i WHERE i.invoice_date = :d AND i.status <> 'void' AND $bizCond", ['d' => $d] + $p);
}
$maxWeek = max(1, max($week));
$todayTotal = array_sum($sales);
$monthTotal = array_sum($salesMonth);

$actions = '';
if (MB::can('pb') && Access::can('pb.reservations', 'create')) {
    $actions .= page_btn('pb.calendar', [], 'Book a court', 'btn-outline-secondary', 'calendar-plus');
}
if (MB::can('cw') && Access::can('cw.jobs', 'create')) {
    $actions .= ' ' . page_btn('cw.jobs', ['a' => 'new'], 'New wash', 'btn-outline-secondary', 'droplet');
}
if (MB::can('cf') && Access::can('cf.pos', 'create')) {
    $actions .= ' ' . page_btn('cf.pos', [], 'Coffee POS', 'btn-outline-secondary', 'cup-hot');
}
if (Access::can('bill.checkout', 'create')) {
    $actions .= ' ' . page_btn('bill.checkout', [], 'Checkout', 'btn-primary', 'cash-coin');
}
layout_start('Operations Dashboard', ['actions' => $actions, 'subtitle' => date('l, F j, Y', MB::ts()) . ' at ' . (MB::branchName(MB::defaultBranch()) ?: 'all branches')]);
$canMoney = Access::page('bill.invoices') || Access::page('rpt.bl_consolidated') || Access::isAdmin();
?>
<?php if ($canMoney): ?>
<div class="figures stagger">
  <div class="stat" data-accent="ok"><div class="label">Sales today (invoiced)</div><div class="value" data-count="<?= h((string)$todayTotal) ?>" data-prefix="₱" data-dec="2"><?= h(peso($todayTotal)) ?></div><div class="note">Month to date <?= h(peso($monthTotal)) ?></div></div>
  <div class="stat" data-accent="pb"><div class="label">Collections today</div><div class="value" data-count="<?= h((string)$collected) ?>" data-prefix="₱" data-dec="2"><?= h(peso($collected)) ?></div><div class="note">Money received and verified</div></div>
  <div class="stat" data-accent="warn"><div class="label">Receivables open</div><div class="value" data-count="<?= h((string)$receivable) ?>" data-prefix="₱" data-dec="2"><?= h(peso($receivable)) ?></div><div class="note"><?= $overdue > 0 ? '<span class="text-danger">' . h(peso($overdue)) . ' past due</span>' : 'Nothing past due' ?></div></div>
  <div class="stat" data-accent="bad"><div class="label">Expenses this month (books)</div><div class="value" data-count="<?= h((string)$expenses) ?>" data-prefix="₱" data-dec="2"><?= h(peso($expenses)) ?></div><div class="note">Costs of sales and operating expenses</div></div>
</div>
<?php endif; ?>

<div class="panel-grid">
  <?php if ($canMoney): ?>
  <div class="card span-8">
    <div class="card-header"><i class="bi bi-bar-chart"></i> Sales by business<span class="ms-auto small text-muted">invoiced, VAT included</span></div>
    <div class="card-body">
      <?php foreach ([['Today', $sales, $todayTotal], ['Month to date', $salesMonth, $monthTotal]] as [$label, $set, $tot]): ?>
        <div class="d-flex justify-content-between small mb-1"><strong><?= h($label) ?></strong><span class="num"><?= h(peso($tot)) ?></span></div>
        <div class="stack-bar mb-2"><?php foreach ($allowed as $b): $v = (float)($set[$b] ?? 0); ?><span class="s-<?= h($b) ?>" style="width:<?= $tot > 0 ? round($v / $tot * 100, 2) : 0 ?>%" title="<?= h(MB::name($b) . ': ' . peso($v)) ?>"></span><?php endforeach; ?></div>
        <div class="legend mb-3"><?php foreach ($allowed as $b): ?><span><i style="background:var(--<?= h($b) ?>)"></i><?= h(MB::name($b)) ?> <?= h(peso($set[$b] ?? 0)) ?></span><?php endforeach; ?></div>
      <?php endforeach; ?>
      <div class="small text-muted mb-1">Last 7 days</div>
      <div class="spark"><?php $n = 0; foreach ($week as $d => $v): ?><span class="<?= $d === $today ? 'today' : '' ?>" style="height:<?= max(3, round($v / $maxWeek * 100)) ?>%;animation-delay:<?= ($n++) * 40 ?>ms" title="<?= h(fdate($d) . ': ' . peso($v)) ?>"></span><?php endforeach; ?></div>
      <div class="d-flex justify-content-between small text-muted mt-1"><span><?= h(date('D j', strtotime(array_key_first($week)))) ?></span><span>Today</span></div>
    </div>
  </div>
  <?php endif; ?>

  <div class="card <?= $canMoney ? 'span-4' : 'span-12' ?>">
    <div class="card-header"><i class="bi bi-bell"></i> Waiting for someone</div>
    <ul class="list-tight">
      <?php
        $waits = [];
        if (Access::page('bill.payments')) {
            $waits[] = [DB::value("SELECT COUNT(*) FROM bl_tenders WHERE status = 'pending_review'"), 'Payments to verify', url('bill.payments', ['tab' => 'review'])];
        }
        if (Access::page('bill.refunds')) {
            $waits[] = [DB::value("SELECT COUNT(*) FROM bl_refunds WHERE status IN ('requested','approved')"), 'Refunds to approve or pay', url('bill.refunds')];
        }
        if (Access::page('ops.requests')) {
            $waits[] = [DB::value("SELECT COUNT(*) FROM ops_purchase_requests WHERE status = 'submitted'"), 'Purchase requests to approve', url('ops.requests')];
        }
        if (MB::can('cf') && Access::page('cf.orders')) {
            $waits[] = [DB::value("SELECT COUNT(*) FROM cf_orders WHERE status = 'pending' AND source = 'online'"), 'Online orders to accept', url('cf.orders', ['status' => 'pending'])];
        }
        if (MB::can('cw') && Access::page('cw.jobs')) {
            $waits[] = [DB::value("SELECT COUNT(*) FROM cw_jobs WHERE status = 'completed'"), 'Vehicles ready for release', url('cw.board')];
        }
        if (MB::can('pb') && Access::page('pb.reservations')) {
            $waits[] = [DB::value("SELECT COUNT(*) FROM pb_reservations WHERE status IN ('held','pending_payment')"), 'Bookings waiting for payment', url('pb.reservations', ['status' => 'held'])];
        }
        if (Access::page('crm.feedback')) {
            $waits[] = [DB::value("SELECT COUNT(*) FROM mb_feedback WHERE status = 'open' AND kind = 'complaint'"), 'Open complaints', url('crm.feedback')];
        }
      ?>
      <?php foreach ($waits as [$n, $label, $href]): ?>
        <li><a href="<?= h($href) ?>"><?= h($label) ?></a><span class="big-num" style="font-size:1.35rem;<?= (int)$n ? '' : 'color:var(--edge)' ?>"><?= (int)$n ?></span></li>
      <?php endforeach; ?>
      <?php if (!$waits): ?><li class="text-muted">Nothing for your role.</li><?php endif; ?>
    </ul>
  </div>

  <?php if (MB::can('pb') && Access::page('pb.board')): $courts = PB::board(); ?>
  <div class="card span-4">
    <div class="card-header"><i class="bi bi-grid-3x2-gap"></i> Courts now<a class="ms-auto small" href="<?= h(url('pb.board')) ?>">Court board</a></div>
    <div class="card-body">
      <div class="mini-courts">
        <?php foreach ($courts as $c): ?>
          <a class="mini-court lg-<?= h($c['state']) ?>" href="<?= h(url('pb.board')) ?>" style="color:#fff;text-decoration:none">
            <b><?= h($c['court']['name']) ?></b><?= h(ucfirst($c['state'])) ?>
            <?php if ($c['current']): ?><div class="small" style="opacity:.85">until <?= h(MB::time($c['current']['ends_at'])) ?></div><?php elseif ($c['next']): ?><div class="small" style="opacity:.85">next <?= h(MB::time($c['next']['starts_at'])) ?></div><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
      <?php $up = DB::all("SELECT r.*, c.name AS court, cu.name AS customer FROM pb_reservations r JOIN pb_courts c ON c.id = r.court_id JOIN customers cu ON cu.id = r.customer_id
                            WHERE r.status IN ('confirmed','held','pending_payment') AND r.starts_at >= :n ORDER BY r.starts_at LIMIT 4", ['n' => MB::now()]); ?>
      <div class="small text-muted mt-3 mb-1">Coming up</div>
      <?php foreach ($up as $r): ?>
        <div class="d-flex justify-content-between small py-1 border-bottom"><span><strong><?= h(MB::time($r['starts_at'])) ?></strong> <?= h($r['court']) ?>, <?= h($r['customer']) ?></span><?= MB::status($r['status']) ?></div>
      <?php endforeach; ?>
      <?php if (!$up): ?><div class="small text-muted">No more bookings today.</div><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if (MB::can('cw') && Access::page('cw.board')): $cw = CW::board(); ?>
  <div class="card span-4">
    <div class="card-header"><i class="bi bi-droplet-half"></i> Carwash now<a class="ms-auto small" href="<?= h(url('cw.board')) ?>">Bay board</a></div>
    <div class="card-body">
      <div class="d-flex gap-4 mb-2">
        <div><div class="big-num"><?= count($cw['queue']) ?></div><div class="small text-muted">in the queue</div></div>
        <div><div class="big-num"><?= count(array_filter($cw['bays'], fn($b) => $b['job'])) ?>/<?= count($cw['bays']) ?></div><div class="small text-muted">bays busy</div></div>
        <div><div class="big-num"><?= count($cw['ready']) ?></div><div class="small text-muted">ready to release</div></div>
      </div>
      <?php foreach ($cw['bays'] as $b): ?>
        <div class="d-flex justify-content-between align-items-center small py-1 border-bottom">
          <span><strong><?= h($b['bay']['name']) ?></strong> <?= $b['job'] ? '<span class="plate ms-1">' . h($b['job']['plate_no']) . '</span>' : '' ?></span>
          <?= $b['job'] ? MB::status($b['job']['status'], true) : MB::status($b['bay']['status']) ?></div>
      <?php endforeach; ?>
      <?php $done = (int)DB::value("SELECT COUNT(*) FROM cw_jobs WHERE status = 'released' AND DATE(released_at) = :d", ['d' => $today]); ?>
      <div class="small text-muted mt-2"><?= $done ?> vehicle<?= $done === 1 ? '' : 's' ?> released today</div>
    </div>
  </div>
  <?php endif; ?>

  <?php if (MB::can('cf') && (Access::page('cf.kitchen') || Access::page('cf.orders'))): ?>
  <div class="card span-4">
    <div class="card-header"><i class="bi bi-cup-hot"></i> Coffee shop now<a class="ms-auto small" href="<?= h(url(Access::page('cf.kitchen') ? 'cf.kitchen' : 'cf.orders')) ?>">Kitchen display</a></div>
    <div class="card-body">
      <?php
        $atBar = (int)DB::value("SELECT COUNT(*) FROM cf_orders WHERE status IN ('accepted','preparing')");
        $readyN = (int)DB::value("SELECT COUNT(*) FROM cf_orders WHERE status = 'ready'");
        $road = (int)DB::value("SELECT COUNT(*) FROM cf_deliveries WHERE status IN ('assigned','picked_up','out_for_delivery')");
        $top = DB::all("SELECT oi.name, SUM(oi.qty) q FROM cf_order_items oi JOIN cf_orders o ON o.id = oi.order_id WHERE DATE(o.created_at) = :d AND oi.status <> 'cancelled'
                         GROUP BY oi.name ORDER BY q DESC LIMIT 4", ['d' => $today]);
      ?>
      <div class="d-flex gap-4 mb-2">
        <div><div class="big-num"><?= $atBar ?></div><div class="small text-muted">at the bar</div></div>
        <div><div class="big-num"><?= $readyN ?></div><div class="small text-muted">ready</div></div>
        <div><div class="big-num"><?= $road ?></div><div class="small text-muted">on the road</div></div>
      </div>
      <div class="small text-muted mb-1">Popular today</div>
      <?php foreach ($top as $t): ?><div class="d-flex justify-content-between small py-1 border-bottom"><span><?= h($t['name']) ?></span><strong><?= (int)$t['q'] ?></strong></div><?php endforeach; ?>
      <?php if (!$top): ?><div class="small text-muted">No orders yet today.</div><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if (Access::page('ops.stock')): $low = array_values(array_filter(StockUse::lowStock(), fn($l) => MB::can((string)$l['business']))); ?>
  <div class="card span-6">
    <div class="card-header"><i class="bi bi-boxes"></i> Low stock<a class="ms-auto small" href="<?= h(url('ops.stock')) ?>">Stock overview</a></div>
    <?php if ($low): ?>
    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item</th><th>Business</th><th class="text-end">On hand</th><th class="text-end">Reorder at</th></tr></thead><tbody>
      <?php foreach (array_slice($low, 0, 8) as $l): ?>
        <tr><td><?= h($l['name']) ?></td><td><?= MB::bizLabel($l['business']) ?></td><td class="num text-danger"><?= h(qty($l['on_hand'])) ?> <?= h($l['unit']) ?></td><td class="num"><?= h(qty($l['level'])) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php else: ?><?= empty_state('Every material is above its reorder level.', 'check2-circle') ?><?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="card span-6">
    <div class="card-header"><i class="bi bi-activity"></i> Latest notifications<a class="ms-auto small" href="<?= h(url('ops.notifications')) ?>">All</a></div>
    <?php $notes = Notify::visible(6); ?>
    <?php if ($notes): ?>
    <ul class="list-tight">
      <?php foreach ($notes as $n): $lnk = Notify::link($n); ?>
        <li><span><?= $lnk ? '<a href="' . h($lnk) . '">' . h($n['title']) . '</a>' : h($n['title']) ?><span class="sub"><?= h($n['body'] ?? '') ?></span></span><span class="small text-muted text-nowrap"><?= h(ago($n['created_at'])) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?><?= empty_state('Nothing new.', 'bell') ?><?php endif; ?>
  </div>
</div>
<?php
layout_end();
