<?php
declare(strict_types=1);

/**
 * Purchase Requests: a business asks for materials (from the low-stock list or by hand); a manager approves it and it
 * becomes an accounting Purchase Order to the vendor, delivered to the business's stock location. Receiving it is the
 * accounting Receive Items, which raises the stock and the payable.
 */
require_once APP_ROOT . '/modules/txn/_common.php';
$pageKey = 'ops.requests';
$a = (string)g('a', 'list');
$id = (int)(p('id') ?: g('id'));
$tab = (string)g('tab', 'open');

ops_actions([
    'save' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $b = (string)p('business');
        MB::requireBiz($b);
        $lines = [];
        foreach ((array)($_POST['l_item'] ?? []) as $k => $item) {
            $q = to_num($_POST['l_qty'][$k] ?? 0);
            if ((int)$item && $q > 0) {
                $lines[] = ['item_id' => (int)$item, 'qty' => $q, 'est_cost' => to_num($_POST['l_cost'][$k] ?? 0) ?: StockUse::unitCost((int)$item), 'note' => mb_substr(trim((string)($_POST['l_note'][$k] ?? '')), 0, 160) ?: null];
            }
        }
        if (!$lines) {
            fail('Add at least one material with its quantity.');
        }
        if (trim((string)p('purpose')) === '') {
            fail('Say what the materials are for.');
        }
        $rid = DB::tx(function () use ($b, $lines) {
            $rid = DB::insert('ops_purchase_requests', ['pr_no' => Seq::next('ops_pr'), 'business' => $b, 'branch_id' => MB::defaultBranch(), 'site_id' => MB::siteId($b),
                'vendor_id' => pint('vendor_id') ?: null, 'needed_by' => valid_date((string)p('needed_by')) ? p('needed_by') : null, 'purpose' => mb_substr(trim((string)p('purpose')), 0, 255),
                'status' => 'submitted', 'est_total' => r2(array_sum(array_map(fn($l) => $l['qty'] * $l['est_cost'], $lines))), 'requested_by' => Auth::id()]);
            foreach ($lines as $l) {
                DB::insert('ops_purchase_request_lines', $l + ['request_id' => $rid]);
            }
            return $rid;
        });
        $pr = DB::row('SELECT * FROM ops_purchase_requests WHERE id = :id', ['id' => $rid]);
        Notify::send($b, 'approval', 'Purchase request ' . $pr['pr_no'] . ' to approve', money($pr['est_total']) . ': ' . $pr['purpose'], $pageKey, ['a' => 'view', 'id' => $rid], null, $pageKey);
        Audit::log('create', 'ops', 'purchase_request', $rid, $pr['pr_no'], ['page_key' => $pageKey, 'amount' => $pr['est_total']]);
        return ['redirect' => url($pageKey, ['a' => 'view', 'id' => $rid]), 'message' => 'Purchase request ' . $pr['pr_no'] . ' sent for approval.'];
    },
    'decide' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'approve');
        $ok = p('ok') === '1';
        $msg = DB::tx(function () use ($id, $ok) {
            $pr = DB::row("SELECT * FROM ops_purchase_requests WHERE id = :id AND status = 'submitted' FOR UPDATE", ['id' => $id]);
            if (!$pr) {
                fail('This request is not waiting for approval.');
            }
            MB::requireBiz($pr['business']);
            if (!$ok) {
                if (trim((string)p('note')) === '') {
                    fail('Say why the request is rejected.');
                }
                DB::update('ops_purchase_requests', ['status' => 'rejected', 'approved_by' => Auth::id(), 'approved_at' => MB::now(), 'decision_note' => mb_substr((string)p('note'), 0, 255)], 'id = :id', ['id' => $id]);
                return 'Request rejected.';
            }
            $vendor = pint('vendor_id') ?: (int)$pr['vendor_id'];
            if (!$vendor) {
                fail('Choose the vendor the purchase order goes to.');
            }
            $vat = (int)DB::value("SELECT id FROM tax_codes WHERE code = 'VAT12'");
            $rows = [];
            foreach (DB::all('SELECT * FROM ops_purchase_request_lines WHERE request_id = :r', ['r' => $id]) as $l) {
                $rows[] = ['item_id' => (int)$l['item_id'], 'qty' => (float)$l['qty'], 'rate' => (float)$l['est_cost'], 'tax_code_id' => $vat ?: null, 'site_id' => (int)$pr['site_id'],
                    'class_id' => MB::classId($pr['business'])];
            }
            $po = Txn::save('purchase_order', ['txn_date' => today(), 'vendor_id' => $vendor, 'ref_no' => $pr['pr_no'], 'memo' => mb_substr($pr['pr_no'] . ': ' . $pr['purpose'], 0, 255),
                'due_date' => $pr['needed_by'], 'site_id' => (int)$pr['site_id'], 'class_id' => MB::classId($pr['business'])], parse_item_lines($rows, 'purchase'));
            DB::update('ops_purchase_requests', ['status' => 'ordered', 'vendor_id' => $vendor, 'po_txn_id' => $po, 'approved_by' => Auth::id(), 'approved_at' => MB::now(),
                'decision_note' => mb_substr((string)p('note'), 0, 255) ?: null], 'id = :id', ['id' => $id]);
            return 'Approved: purchase order ' . DB::value('SELECT txn_no FROM transactions WHERE id = :t', ['t' => $po]) . ' created.';
        });
        Audit::log($ok ? 'approve' : 'reject', 'ops', 'purchase_request', $id, (string)DB::value('SELECT pr_no FROM ops_purchase_requests WHERE id = :i', ['i' => $id]), ['page_key' => $pageKey, 'reason' => p('note') ?: null]);
        return $msg;
    },
    'cancel' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'edit');
        $n = DB::run("UPDATE ops_purchase_requests SET status = 'cancelled' WHERE id = :id AND status = 'submitted' AND (requested_by = :u OR :sup = 1)",
            ['id' => $id, 'u' => Auth::id(), 'sup' => Access::can($pageKey, 'approve') ? 1 : 0])->rowCount();
        if (!$n) {
            fail('Only a request still waiting can be withdrawn, by whoever made it or a manager.');
        }
        return 'Request withdrawn.';
    },
]);

$vendors = DB::pairs('SELECT id, name FROM vendors WHERE is_active = 1 ORDER BY name');

if ($a === 'new') {
    $b = MB::bizFilter() ?: (MB::allowed()[0] ?? 'cf');
    $prefill = [];
    if (g('low') === '1') {
        foreach (StockUse::lowStock($b) as $r) {
            $prefill[] = ['item_id' => $r['id'], 'qty' => max(1, ceil((float)$r['level'] * 2 - (float)$r['on_hand'])), 'est_cost' => StockUse::unitCost((int)$r['id'])];
        }
    }
    $items = StockUse::itemOptions($b);
    $costs = [];
    foreach (array_keys($items) as $iid) {
        $costs[$iid] = round(StockUse::unitCost((int)$iid), 4);
    }
    layout_start('New purchase request', ['actions' => btn_link(url($pageKey), 'Back', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="toolbar"><span class="small text-muted">For</span><?= biz_seg($b, 'biz', false) ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(current_url(['low' => '1'])) ?>"><i class="bi bi-lightning"></i> Fill from low stock</a></div>
    <div class="card"><div class="card-body"><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="business" value="<?= h($b) ?>">
      <div class="row g-3 mb-3">
        <div class="col-md-5"><label class="form-label">Purpose</label><input class="form-control" name="purpose" required placeholder="Weekend milk and cream"></div>
        <div class="col-md-4"><label class="form-label">Suggested vendor</label><select class="form-select" name="vendor_id"><?= options(['' => 'Purchasing decides'] + $vendors) ?></select></div>
        <div class="col-md-3"><label class="form-label">Needed by</label><input class="form-control" type="date" name="needed_by" value="<?= h(date('Y-m-d', strtotime(today() . ' +2 days'))) ?>"></div>
      </div>
      <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Material</th><th class="text-end">Qty (base unit)</th><th class="text-end">Est. unit cost</th><th>Note</th><th></th></tr></thead><tbody id="prRows">
        <?php foreach (array_merge($prefill, [[]]) as $l): ?><tr><td><select class="form-select form-select-sm" name="l_item[]" data-item><?= options(['' => 'Choose'] + $items, (string)($l['item_id'] ?? '')) ?></select></td>
          <td style="width:130px"><input class="form-control form-control-sm text-end" name="l_qty[]" inputmode="decimal" value="<?= isset($l['qty']) ? h(qty($l['qty'])) : '' ?>"></td>
          <td style="width:140px"><input class="form-control form-control-sm text-end" name="l_cost[]" inputmode="decimal" value="<?= isset($l['est_cost']) ? h(number_format((float)$l['est_cost'], 2, '.', '')) : '' ?>"></td>
          <td><input class="form-control form-control-sm" name="l_note[]"></td><td><button type="button" class="btn btn-sm btn-link text-danger" data-del aria-label="Remove line"><i class="bi bi-x-lg"></i></button></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" id="prAdd"><i class="bi bi-plus-lg"></i> Line</button><button class="btn btn-primary btn-sm">Send for approval</button></div></form></div></div>
    <script>
    mbReady(function () {
      const COST = <?= json_encode($costs) ?>;
      const body = document.getElementById('prRows');
      body.addEventListener('change', (e) => { if (e.target.matches('[data-item]')) { const c = e.target.closest('tr').querySelector('[name="l_cost[]"]'); if (!c.value && COST[e.target.value]) c.value = Number(COST[e.target.value]).toFixed(2); } });
      body.addEventListener('click', (e) => { const b = e.target.closest('[data-del]'); if (b && body.rows.length > 1) b.closest('tr').remove(); });
      document.getElementById('prAdd').addEventListener('click', () => mbCloneRow(body.rows[body.rows.length - 1]));
    });
    </script>
    <?php
    layout_end();
    exit;
}

if ($a === 'view') {
    $pr = DB::row('SELECT r.*, u.full_name AS requester, a.full_name AS approver, v.name AS vendor FROM ops_purchase_requests r LEFT JOIN users u ON u.id = r.requested_by
                    LEFT JOIN users a ON a.id = r.approved_by LEFT JOIN vendors v ON v.id = r.vendor_id WHERE r.id = :id', ['id' => $id]);
    if (!$pr || !MB::can($pr['business'])) {
        redirect(url($pageKey));
    }
    $lines = DB::all('SELECT l.*, i.name, i.unit, i.code FROM ops_purchase_request_lines l JOIN items i ON i.id = l.item_id WHERE l.request_id = :r', ['r' => $id]);
    $site = $pr['site_id'];
    layout_start('Purchase request ' . $pr['pr_no'], ['subtitle' => MB::name($pr['business']) . ', by ' . ($pr['requester'] ?? '') . ' on ' . fdatetime($pr['created_at']),
        'actions' => btn_link(url($pageKey), 'All requests', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="row g-3"><div class="col-lg-8"><div class="card"><div class="card-body">
      <div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><div><div class="small text-muted">Purpose</div><strong><?= h($pr['purpose']) ?></strong></div>
        <div><div class="small text-muted">Needed by</div><?= h($pr['needed_by'] ? fdate($pr['needed_by']) : '-') ?></div><div><div class="small text-muted">Status</div><?= MB::status($pr['status']) ?></div>
        <div class="text-end"><div class="small text-muted">Estimated</div><div class="big-num"><?= h(peso($pr['est_total'])) ?></div></div></div>
      <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Material</th><th class="text-end">Qty</th><th class="text-end">On hand at the business</th><th class="text-end">Est. cost</th><th class="text-end">Amount</th><th>Note</th></tr></thead><tbody>
      <?php foreach ($lines as $l): ?><tr><td><?= h($l['name']) ?> <span class="ref small"><?= h($l['code']) ?></span></td><td class="num"><?= h(qty($l['qty'])) ?> <?= h($l['unit']) ?></td>
        <td class="num"><?= h(qty(Stock::onHand((int)$l['item_id'], (int)$site))) ?></td><td class="num"><?= h(money($l['est_cost'])) ?></td><td class="num"><?= h(money((float)$l['qty'] * (float)$l['est_cost'])) ?></td><td class="small"><?= h($l['note'] ?? '') ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php if ($pr['po_txn_id']): ?><p class="mb-0">Purchase order: <?= Txn::link((int)$pr['po_txn_id']) ?> to <?= h($pr['vendor']) ?>. <?= page_btn('vend.receive_items', [], 'Receive the delivery', 'btn-sm btn-outline-primary') ?></p><?php endif; ?>
      <?php if ($pr['decision_note']): ?><p class="small text-muted mt-2 mb-0"><?= h(($pr['approver'] ?? '') . ': ' . $pr['decision_note']) ?></p><?php endif; ?>
    </div></div></div>
    <div class="col-lg-4">
      <?php if ($pr['status'] === 'submitted' && Access::can($pageKey, 'approve')): ?>
      <div class="card mb-3"><div class="card-header"><i class="bi bi-check2-square"></i> Decision</div><div class="card-body">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="decide"><input type="hidden" name="id" value="<?= $id ?>">
          <label class="form-label">Vendor</label><select class="form-select mb-2" name="vendor_id"><?= options(['' => 'Choose'] + $vendors, (string)($pr['vendor_id'] ?? '')) ?></select>
          <input class="form-control form-control-sm mb-3" name="note" placeholder="Note (required to reject)">
          <div class="d-flex gap-2"><button class="btn btn-primary" name="ok" value="1"><i class="bi bi-check2"></i> Approve, create PO</button><button class="btn btn-outline-danger" name="ok" value="0" formnovalidate>Reject</button></div></form></div></div>
      <?php endif; ?>
      <?php if ($pr['status'] === 'submitted'): ?><?= act_btn('cancel', 'Withdraw the request', ['id' => $id], 'btn-outline-secondary', '', 'Withdraw this purchase request?') ?><?php endif; ?>
    </div></div>
    <?php
    layout_end();
    exit;
}

$p = [];
$st = ['open' => "('submitted')", 'ordered' => "('ordered')", 'closed' => "('rejected','cancelled')"][$tab] ?? "('submitted')";
$rows = DB::all("SELECT r.*, u.full_name AS requester, v.name AS vendor FROM ops_purchase_requests r LEFT JOIN users u ON u.id = r.requested_by LEFT JOIN vendors v ON v.id = r.vendor_id
                  WHERE r.status IN $st AND " . MB::bizCond('r.business', $p) . ' ORDER BY r.id DESC LIMIT 200', $p);
$lowN = count(array_filter(StockUse::lowStock(), fn($r) => MB::can($r['business'])));
layout_start('Purchase Requests', ['subtitle' => $lowN ? $lowN . ' materials at or below reorder level' : 'Stock is above reorder levels',
    'actions' => Access::can($pageKey, 'create') ? btn_link(url($pageKey, ['a' => 'new']), 'New request', 'btn-primary', 'cart-plus') : '']);
echo ops_tabs(['open' => 'Waiting for approval', 'ordered' => 'Ordered', 'closed' => 'Rejected or withdrawn'], $tab);
?>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle">
  <thead><tr><th>Request</th><th>Business</th><th>Purpose</th><th>Needed by</th><th>Vendor</th><th>Status</th><th class="text-end">Estimated</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><a class="ref" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['pr_no']) ?></a><div class="small text-muted"><?= h($r['requester'] ?? '') ?>, <?= h(fdate($r['created_at'])) ?></div></td>
    <td><?= MB::bizLabel($r['business']) ?></td><td><?= h($r['purpose']) ?></td><td><?= $r['needed_by'] ? h(fdate($r['needed_by'])) : '' ?></td><td><?= h($r['vendor'] ?? '') ?></td>
    <td><?= MB::status($r['status']) ?><?= $r['po_txn_id'] ? '<div class="small">' . Txn::link((int)$r['po_txn_id']) . '</div>' : '' ?></td><td class="num"><?= h(money($r['est_total'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No requests here.', 'cart') ?><?php endif; ?></div>
<?php
layout_end();
