<?php
declare(strict_types=1);

/**
 * Wastage & Other Usage: materials used outside a job or an order (expired milk, spilled syrup, a remade drink, cleaning
 * the premises). Each record is an inventory adjustment at average cost; large ones wait for a manager.
 */
$pageKey = 'ops.usage';
$tab = (string)g('tab', 'list');
$biz = MB::bizFilter() ?: (count(MB::allowed()) === 1 ? MB::allowed()[0] : null);

ops_actions([
    'save' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $lines = [];
        foreach ((array)($_POST['u_item'] ?? []) as $k => $item) {
            $lines[] = [(int)$item, to_num($_POST['u_qty'][$k] ?? 0), (int)($_POST['u_uom'][$k] ?? 0) ?: null];
        }
        $id = StockUse::recordUsage((string)p('business'), $lines, (string)p('reason'), (string)p('note'));
        $u = DB::row('SELECT * FROM ops_stock_usage WHERE id = :id', ['id' => $id]);
        return $u['status'] === 'posted' ? 'Recorded ' . $u['usage_no'] . ': ' . peso($u['total_cost']) . ' taken out of stock.' : $u['usage_no'] . ' is worth more than the limit and waits for a manager.';
    },
    'decide' => function () use ($pageKey) {
        Access::require($pageKey, 'approve');
        $u = DB::row('SELECT business FROM ops_stock_usage WHERE id = :id', ['id' => pint('id')]);
        MB::requireBiz($u['business'] ?? '');
        StockUse::approveUsage(pint('id'), p('ok') === '1', (string)p('note'));
        return p('ok') === '1' ? 'Approved and posted.' : 'Rejected.';
    },
]);

$items = $biz ? StockUse::itemOptions($biz) : [];
$units = [];
foreach (array_keys($items) as $iid) {
    $units[$iid] = StockUse::units((int)$iid);
}
$p = [];
$rows = DB::all("SELECT u.*, us.full_name AS by_name, (SELECT GROUP_CONCAT(CONCAT(i.name, ' ', TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM l.qty)), ' ', i.unit) SEPARATOR ', ') FROM ops_stock_usage_lines l JOIN items i ON i.id = l.item_id WHERE l.usage_id = u.id) AS what
                   FROM ops_stock_usage u LEFT JOIN users us ON us.id = u.created_by WHERE " . MB::bizCond('u.business', $p) . ($biz ? ' AND u.business = :bz' : '') . ' ORDER BY u.id DESC LIMIT 150', $p + ($biz ? ['bz' => $biz] : []));
$month = 0.0;
foreach ($rows as $r) {
    if ($r['status'] === 'posted' && substr($r['created_at'], 0, 7) === date('Y-m', MB::ts())) {
        $month += (float)$r['total_cost'];
    }
}
layout_start('Wastage & Other Usage', ['subtitle' => 'This month ' . peso($month) . ($biz ? ' at ' . MB::name($biz) : ''), 'actions' => page_btn('ops.stock', [], 'Stock overview', 'btn-outline-secondary', 'box-seam')]);
?>
<div class="toolbar"><?= biz_seg($biz) ?></div>
<div class="row g-3">
  <?php if (Access::can($pageKey, 'create')): ?>
  <div class="col-lg-5"><div class="card"><div class="card-header"><i class="bi bi-trash3"></i> Record usage</div><div class="card-body">
    <?php if (!$biz): ?><p class="small text-muted mb-0">Choose the business above first.</p><?php else: ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="business" value="<?= h($biz) ?>">
      <div class="row g-2 mb-2"><div class="col-6"><label class="form-label">Reason</label><select class="form-select" name="reason" data-no-combo><?= options(StockUse::USAGE_REASONS) ?></select></div>
        <div class="col-6"><label class="form-label">Note</label><input class="form-control" name="note" placeholder="Milk past date"></div></div>
      <table class="table table-sm align-middle mb-2"><tbody id="uRows"><tr><td><select class="form-select form-select-sm" name="u_item[]" data-item><?= options(['' => 'Material'] + $items) ?></select></td>
        <td style="width:90px"><input class="form-control form-control-sm text-end" name="u_qty[]" inputmode="decimal" placeholder="Qty"></td><td style="width:86px"><select class="form-select form-select-sm" name="u_uom[]" data-uom></select></td>
        <td style="width:32px"><button type="button" class="btn btn-sm btn-link text-danger" data-del aria-label="Remove line"><i class="bi bi-x-lg"></i></button></td></tr></tbody></table>
      <div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" id="uAdd"><i class="bi bi-plus-lg"></i> Line</button><button class="btn btn-sm btn-primary" data-confirm="Take these materials out of stock?">Record</button></div>
      <p class="small text-muted mt-2 mb-0">Over <?= h(peso(MB::setting('usage_approval_amount'))) ?> a manager approves it first. Expired, spilled and damaged stock goes to Wastage; cleaning, samples and staff meals to the business's cost of materials.</p></form>
    <script>
    mbReady(function () {
      const UNITS = <?= json_encode($units, JSON_HEX_TAG) ?>;
      const body = document.getElementById('uRows');
      const fill = (tr) => { const u = UNITS[tr.querySelector('[data-item]').value] || {}; const s = tr.querySelector('[data-uom]');
        s.innerHTML = Object.keys(u).length ? Object.entries(u).map(([k, c]) => '<option value="' + k + '">' + mbEsc(c) + '</option>').join('') : '<option value="">each</option>'; };
      body.querySelectorAll('tr').forEach(fill);
      body.addEventListener('change', (e) => { if (e.target.matches('[data-item]')) fill(e.target.closest('tr')); });
      body.addEventListener('click', (e) => { const b = e.target.closest('[data-del]'); if (b && body.rows.length > 1) b.closest('tr').remove(); });
      document.getElementById('uAdd').addEventListener('click', () => fill(mbCloneRow(body.rows[body.rows.length - 1])));
    });
    </script>
    <?php endif; ?>
  </div></div></div>
  <?php endif; ?>
  <div class="col-lg-7"><div class="card"><div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Record</th><th>Reason</th><th>Materials</th><th>Status</th><th class="text-end">Cost</th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><span class="ref"><?= h($r['usage_no']) ?></span> <?= MB::bizLabel($r['business']) ?><div class="small text-muted"><?= h(fdatetime($r['created_at']) . ', ' . ($r['by_name'] ?? '')) ?></div></td>
      <td><?= h(StockUse::USAGE_REASONS[$r['reason']] ?? $r['reason']) ?><?= $r['note'] ? '<div class="small text-muted">' . h($r['note']) . '</div>' : '' ?></td><td class="small"><?= h($r['what'] ?? '') ?></td>
      <td><?= MB::status($r['status'] === 'submitted' ? 'pending' : $r['status']) ?><?= $r['txn_id'] ? '<div class="small">' . Txn::link((int)$r['txn_id']) . '</div>' : '' ?>
        <?php if ($r['status'] === 'submitted' && Access::can($pageKey, 'approve')): ?><div class="mt-1 d-flex gap-1"><?= act_btn('decide', 'Approve', ['id' => $r['id'], 'ok' => 1], 'btn-outline-primary') ?><?= act_btn('decide', 'Reject', ['id' => $r['id'], 'ok' => 0, 'note' => 'Not approved'], 'btn-link text-danger', '', 'Reject this usage?') ?></div><?php endif; ?></td>
      <td class="num"><?= h(money($r['total_cost'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php if (!$rows): ?><?= empty_state('Nothing recorded.', 'trash3') ?><?php endif; ?></div></div>
</div>
<?php
layout_end();
