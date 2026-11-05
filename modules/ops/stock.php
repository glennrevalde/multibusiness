<?php
declare(strict_types=1);

/**
 * Stock Overview: the materials of each business (carwash chemicals, coffee ingredients and packaging, court supplies)
 * at the storeroom and at the business's own location, with reorder levels. Stock itself lives in the accounting
 * inventory (sites, transfers, adjustments, average cost): receiving is Receive Items, moving it is Transfer Inventory.
 */
$pageKey = 'ops.stock';
$biz = MB::bizFilter();
$q = trim((string)g('q'));
$low = g('low') === '1';

ops_actions([
    'profile' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        $item = pint('item');
        $b = (string)p('business');
        if (!$item || !isset(MB::businesses()[$b])) {
            fail('Choose the item and the business.');
        }
        MB::requireBiz($b);
        DB::run('INSERT INTO mb_item_profiles (item_id, business, kind, min_stock, allow_negative) VALUES (:i, :b, :k, :m, :n)
                 ON DUPLICATE KEY UPDATE business = VALUES(business), kind = VALUES(kind), min_stock = VALUES(min_stock), allow_negative = VALUES(allow_negative)',
            ['i' => $item, 'b' => $b, 'k' => in_array(p('kind'), ['consumable', 'ingredient', 'packaging', 'retail', 'supply'], true) ? p('kind') : 'consumable',
                'm' => max(0, to_num(p('min_stock'))), 'n' => p('allow_negative') && Access::can($pageKey, 'approve') ? 1 : 0]);
        Audit::log('update', 'ops', 'item_profile', $item, (string)DB::value('SELECT name FROM items WHERE id = :i', ['i' => $item]), ['page_key' => $pageKey]);
        return 'Stock settings saved.';
    },
]);

$store = (int)DB::value("SELECT site_id FROM mb_stock_locations WHERE purpose = 'storeroom' ORDER BY site_id LIMIT 1");
$p = [];
$where = "i.is_active = 1 AND i.item_type = 'inventory' AND p.business IS NOT NULL AND " . MB::bizCond('p.business', $p);
if ($biz) {
    $where .= ' AND p.business = :bz';
    $p['bz'] = $biz;
}
if ($q !== '') {
    $where .= ' AND (i.name LIKE :q OR i.code LIKE :q2)';
    $p += ['q' => "%$q%", 'q2' => "%$q%"];
}
$rows = DB::all("SELECT i.id, i.code, i.name, i.unit, i.reorder_point, i.avg_cost, i.cost, p.business, p.kind, p.min_stock, p.allow_negative, b.site_id,
                        COALESCE(s.qty_on_hand, 0) AS at_biz, COALESCE(st.qty_on_hand, 0) AS at_store
                   FROM items i JOIN mb_item_profiles p ON p.item_id = i.id JOIN mb_businesses b ON b.code = p.business
                   LEFT JOIN item_site_stock s ON s.item_id = i.id AND s.site_id = b.site_id
                   LEFT JOIN item_site_stock st ON st.item_id = i.id AND st.site_id = :store
                  WHERE $where ORDER BY p.business, i.name", $p + ['store' => $store]);
$value = 0.0;
$lowN = 0;
foreach ($rows as &$r) {
    $r['level'] = max((float)$r['reorder_point'], (float)$r['min_stock']);
    $r['is_low'] = $r['level'] > 0 && (float)$r['at_biz'] <= $r['level'];
    $r['unit_cost'] = (float)$r['avg_cost'] > 0 ? (float)$r['avg_cost'] : (float)$r['cost'];
    $value += ((float)$r['at_biz'] + (float)$r['at_store']) * $r['unit_cost'];
    $lowN += $r['is_low'] ? 1 : 0;
}
unset($r);
if ($low) {
    $rows = array_values(array_filter($rows, fn($r) => $r['is_low']));
}
$used = DB::pairs("SELECT LEFT(m.source_type, 2) AS b, COALESCE(SUM(m.amount),0) FROM mb_postings m
                    WHERE m.created_at >= :m AND m.purpose <> 'over_short' AND LEFT(m.source_type, 3) IN ('pb_','cw_','cf_') GROUP BY LEFT(m.source_type, 2)", ['m' => date('Y-m-01', MB::ts())]);
$viewCost = Access::viewCosts();
layout_start('Stock Overview', ['subtitle' => count($rows) . ' materials' . ($lowN ? ', ' . $lowN . ' at or below reorder level' : ''),
    'actions' => page_btn('ops.requests', ['a' => 'new'], 'Purchase request', 'btn-primary', 'cart-plus') . ' ' . page_btn('inv.transfers', [], 'Transfer stock', 'btn-outline-secondary', 'arrow-left-right') . ' ' . page_btn('vend.receive_items', [], 'Receive items', 'btn-outline-secondary', 'box-seam')]);
?>
<div class="figures">
  <?php if ($viewCost): ?><div class="stat" data-accent="ok"><div class="label">Value on hand (business stock)</div><div class="value"><?= h(peso($value)) ?></div><div class="note">At average cost</div></div><?php endif; ?>
  <div class="stat" data-accent="<?= $lowN ? 'bad' : 'ok' ?>"><div class="label">Low stock</div><div class="value"><?= $lowN ?></div><div class="note"><a href="<?= h(current_url(['low' => $low ? null : '1'])) ?>"><?= $low ? 'Show all' : 'Show only these' ?></a></div></div>
  <?php if ($viewCost): foreach (MB::bizOptions() as $c => $n): if ($c === 'pb' && empty($used['pb'])) continue; ?><div class="stat" data-accent="<?= h($c) ?>"><div class="label"><?= h($n) ?> materials used this month</div><div class="value"><?= h(peso($used[$c] ?? 0)) ?></div></div><?php endforeach; endif; ?>
</div>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>"><?php if ($low): ?><input type="hidden" name="low" value="1"><?php endif; ?>
  <input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Material or code"><button class="btn btn-sm btn-outline-secondary">Find</button><span class="grow"></span><?= biz_seg($biz) ?></form>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle">
  <thead><tr><th>Material</th><th>Business</th><th class="text-end">At the business</th><th class="text-end">In the storeroom</th><th class="text-end">Reorder at</th><?php if ($viewCost): ?><th class="text-end">Unit cost</th><?php endif; ?><th style="width:140px">Level</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $r): $pct = $r['level'] > 0 ? min(100, (float)$r['at_biz'] / ($r['level'] * 3) * 100) : 100; ?><tr>
    <td><strong><?= h($r['name']) ?></strong><div class="small text-muted"><span class="ref"><?= h($r['code']) ?></span> <?= h($r['kind']) ?><?= (int)$r['allow_negative'] ? ', may go below zero' : '' ?></div></td>
    <td><?= MB::bizLabel($r['business']) ?></td>
    <td class="num <?= $r['is_low'] ? 'text-danger fw-semibold' : '' ?>"><?= h(qty($r['at_biz'])) ?> <span class="small text-muted"><?= h($r['unit']) ?></span></td>
    <td class="num"><?= h(qty($r['at_store'])) ?></td><td class="num"><?= $r['level'] > 0 ? h(qty($r['level'])) : '' ?></td>
    <?php if ($viewCost): ?><td class="num"><?= h(money($r['unit_cost'])) ?></td><?php endif; ?>
    <td><div class="meter"><span style="width:<?= round($pct) ?>%;<?= $r['is_low'] ? 'background:var(--bad)' : 'background:var(--ok)' ?>"></span></div></td>
    <td class="text-end text-nowrap"><?= page_btn('ops.ledger', ['item' => $r['id']], 'Ledger', 'btn-link') ?>
      <?php if (Access::can($pageKey, 'edit')): ?><button class="btn btn-sm btn-link" type="button" data-bs-toggle="collapse" data-bs-target="#pf<?= (int)$r['id'] ?>">Settings</button><?php endif; ?></td></tr>
    <?php if (Access::can($pageKey, 'edit')): ?><tr class="collapse" id="pf<?= (int)$r['id'] ?>"><td colspan="8"><form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="act" value="profile"><input type="hidden" name="item" value="<?= (int)$r['id'] ?>">
      <div class="col-md-3"><label class="form-label small">Business</label><select class="form-select form-select-sm" name="business"><?= options(MB::bizOptions(), $r['business']) ?></select></div>
      <div class="col-md-3"><label class="form-label small">Kind</label><select class="form-select form-select-sm" name="kind"><?= options(['consumable' => 'Consumable', 'ingredient' => 'Ingredient', 'packaging' => 'Packaging', 'supply' => 'Supply', 'retail' => 'Retail'], $r['kind']) ?></select></div>
      <div class="col-md-2"><label class="form-label small">Reorder at (<?= h($r['unit']) ?>)</label><input class="form-control form-control-sm text-end" name="min_stock" value="<?= h(rtrim(rtrim((string)$r['min_stock'], '0'), '.')) ?>"></div>
      <div class="col-md-2"><?php if (Access::can($pageKey, 'approve')): ?><label class="form-check small"><input class="form-check-input" type="checkbox" name="allow_negative" value="1" <?= (int)$r['allow_negative'] ? 'checked' : '' ?>> May go below zero</label><?php endif; ?></div>
      <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Save</button></div></form></td></tr><?php endif; ?>
  <?php endforeach; ?></tbody></table></div><?php if (!$rows): ?><?= empty_state('No materials here.', 'box-seam') ?><?php endif; ?></div>
<p class="small text-muted mt-2">Materials are items of the accounting inventory. Add one in Inventory > Item List, then give it a business and reorder level here.</p>
<?php
layout_end();
