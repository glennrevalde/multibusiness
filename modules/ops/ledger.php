<?php
declare(strict_types=1);

/**
 * Materials Ledger: every movement of a material at a business location, from the accounting inventory: bills and
 * receipts in, transfers, job and recipe usage, wastage, counts. Each line links to its document.
 */
$pageKey = 'ops.ledger';
$item = gint('item');
$biz = MB::bizFilter();
$from = gdate('from', date('Y-m-d', strtotime(today() . ' -29 days')));
$to = gdate('to', today());
$p = [];
$items = DB::pairs("SELECT i.id, CONCAT(i.name, ' (', i.unit, ')') FROM items i JOIN mb_item_profiles p ON p.item_id = i.id WHERE i.is_active = 1 AND " . MB::bizCond('p.business', $p) . ' ORDER BY i.name', $p);
$sites = DB::pairs('SELECT s.id, s.name FROM sites s JOIN mb_stock_locations l ON l.site_id = s.id ORDER BY s.name');
$site = gint('site') ?: ($biz ? MB::siteId($biz) : 0);
$rows = [];
$open = 0.0;
if ($item) {
    $all = Stock::history($item, $site ?: null);
    foreach ($all as $h) {
        $d = $h['txn_date'] ?? $h['date'] ?? '';
        if ($d < $from) {
            $open = (float)($h['balance'] ?? $open);
            continue;
        }
        if ($d <= $to) {
            $rows[] = $h;
        }
    }
}
$it = $item ? DB::row('SELECT * FROM items WHERE id = :id', ['id' => $item]) : null;
layout_start('Materials Ledger', ['subtitle' => $it ? $it['name'] . ($site ? ' at ' . ($sites[$site] ?? '') : ', all locations') : 'Choose a material']);
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <select class="form-select form-select-sm" name="item" data-combo style="min-width:260px"><?= options(['' => 'Choose a material'] + $items, $item ?: '') ?></select>
  <select class="form-select form-select-sm" name="site"><?= options(['' => 'All locations'] + $sites, $site ?: '') ?></select>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>"><button class="btn btn-sm btn-outline-secondary">Show</button></form>
<?php if ($it): ?>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover align-middle">
  <thead><tr><th>Date</th><th>Document</th><th>Location</th><th>Kind</th><th class="text-end">In</th><th class="text-end">Out</th><th class="text-end">Balance</th><?php if (Access::viewCosts()): ?><th class="text-end">Value change</th><?php endif; ?></tr></thead><tbody>
  <tr class="text-muted"><td><?= h(fdate($from)) ?></td><td colspan="5">Balance before</td><td class="num"><?= h(qty($open)) ?></td><?php if (Access::viewCosts()): ?><td></td><?php endif; ?></tr>
  <?php foreach ($rows as $h): $q = (float)($h['qty'] ?? 0); ?><tr><td class="text-nowrap"><?= h(fdate($h['txn_date'] ?? '')) ?></td><td><?= isset($h['txn_id']) ? Txn::link((int)$h['txn_id']) : '' ?></td>
    <td class="small"><?= h($h['site'] ?? '') ?></td><td class="small"><?= h(Txn::TYPES[$h['txn_type']][0] ?? $h['txn_type']) ?></td>
    <td class="num"><?= $q > 0 ? h(qty($q)) : '' ?></td><td class="num"><?= $q < 0 ? h(qty(-$q)) : '' ?></td><td class="num"><?= h(qty($h['balance'] ?? 0)) ?></td>
    <?php if (Access::viewCosts()): ?><td class="num"><?= h(money($h['total_cost'] ?? 0)) ?></td><?php endif; ?></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No movements in these dates.', 'journal') ?><?php endif; ?></div>
<?php else: ?><div class="card"><?= empty_state('Choose a material to see its movements.', 'journal-text') ?></div><?php endif; ?>
<?php
layout_end();
