<?php
declare(strict_types=1);

/**
 * Cashier Sessions: open a drawer with its starting cash, cash in and out during the shift, count and close at the end.
 * A difference between counted and expected cash is posted to Cash Over and Short in the books and goes to a supervisor
 * for review. Supervisors (approve right) see every drawer and can close one left open.
 */
$pageKey = 'bill.sessions';
$a = (string)g('a', 'list');
$id = (int)(p('id') ?: g('id'));
const DENOMS = ['1000', '500', '200', '100', '50', '20', '10', '5', '1', '0.25'];

ops_actions([
    'open' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $sid = Billing::openNewSession(to_num(p('float')), (string)p('station'), pint('branch_id') ?: null);
        return ['redirect' => url($pageKey), 'message' => 'Drawer opened. You can take cash payments now.'];
    },
    'move' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'create');
        $s = DB::row('SELECT * FROM bl_sessions WHERE id = :id', ['id' => $id]);
        if (!$s || ((int)$s['cashier_id'] !== (int)Auth::id() && !Access::can($pageKey, 'approve'))) {
            fail('This is not your drawer.');
        }
        Billing::cashMove($id, (string)p('dir'), to_num(p('amount')), (string)p('reason'));
        return p('dir') === 'in' ? 'Cash added to the drawer.' : 'Cash taken out of the drawer.';
    },
    'close' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'create');
        $parts = [];
        foreach (DENOMS as $d) {
            $n = (int)($_POST['d'][$d] ?? 0);
            if ($n > 0) {
                $parts[] = $d . 'x' . $n;
            }
        }
        Billing::closeSession($id, to_num(p('counted')), (string)p('note'), implode(' ', $parts));
        $s = DB::row('SELECT * FROM bl_sessions WHERE id = :id', ['id' => $id]);
        $d = (float)$s['over_short'];
        return ['redirect' => url($pageKey, ['a' => 'view', 'id' => $id]), 'message' => 'Drawer closed. ' . (abs($d) < 0.01 ? 'Cash matched.' : 'Cash ' . ($d < 0 ? 'short' : 'over') . ' by ' . peso(abs($d)) . ', posted to Cash Over and Short.')];
    },
    'review' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'approve');
        $s = DB::row("SELECT * FROM bl_sessions WHERE id = :id AND status = 'closed'", ['id' => $id]);
        if (!$s) {
            fail('Only a closed session can be reviewed.');
        }
        DB::update('bl_sessions', ['status' => 'reviewed', 'reviewed_by' => Auth::id(), 'reviewed_at' => MB::now(), 'review_note' => mb_substr((string)p('note'), 0, 255) ?: null], 'id = :id', ['id' => $id]);
        Audit::log('approve', 'bill', 'session', $id, $s['session_no'], ['page_key' => $pageKey, 'reason' => p('note') ?: null]);
        return 'Session marked as reviewed.';
    },
]);

/** Expected cash, by method and by business, of a drawer */
function session_box(array $sum): string
{
    $s = $sum['session'];
    $h = '<dl class="dl">' . dl_row('Opening cash', h(peso($s['opening_float']))) . dl_row('Cash payments', h(peso($sum['cash_sales'])))
        . dl_row('Cash added', h(peso($sum['cash_in']))) . dl_row('Cash taken out', h(peso($sum['cash_out']))) . dl_row('Cash refunds', h(peso($sum['cash_refunds'])))
        . dl_row('Expected in drawer', '<strong>' . h(peso($sum['expected_cash'])) . '</strong>') . '</dl>';
    if ($sum['by_method'] || $sum['by_business']) {
        $h .= '<hr><div class="row g-3"><div class="col-sm-6"><div class="small text-muted mb-1">By method</div><ul class="list-unstyled small mb-0">';
        foreach ($sum['by_method'] as $m => $v) {
            $h .= '<li class="d-flex justify-content-between"><span>' . h(ucwords(str_replace('_', ' ', $m))) . '</span><span class="num">' . h(money($v)) . '</span></li>';
        }
        $h .= '</ul></div><div class="col-sm-6"><div class="small text-muted mb-1">By business</div><ul class="list-unstyled small mb-0">';
        foreach ($sum['by_business'] as $b => $v) {
            $h .= '<li class="d-flex justify-content-between"><span>' . MB::bizLabel($b) . '</span><span class="num">' . h(money($v)) . '</span></li>';
        }
        $h .= '</ul></div></div>';
    }
    return $h;
}

$mine = Billing::openSession();
$sup = Access::can($pageKey, 'approve');

if ($a === 'view') {
    $sum = Billing::sessionSummary($id);
    $s = $sum['session'];
    if (!$s || ((int)$s['cashier_id'] !== (int)Auth::id() && !$sup && !Access::can('bill.payments', 'view'))) {
        flash('warning', 'Session not found.');
        redirect(url($pageKey));
    }
    $cashier = DB::value('SELECT full_name FROM users WHERE id = :id', ['id' => $s['cashier_id']]);
    $receipts = DB::all('SELECT r.*, c.name AS customer FROM bl_receipts r JOIN customers c ON c.id = r.customer_id WHERE r.session_id = :s ORDER BY r.id DESC', ['s' => $id]);
    $moves = DB::all('SELECT m.*, u.full_name FROM bl_cash_moves m LEFT JOIN users u ON u.id = m.created_by WHERE m.session_id = :s ORDER BY m.id', ['s' => $id]);
    $refunds = DB::all("SELECT f.*, c.name AS customer FROM bl_refunds f JOIN customers c ON c.id = f.customer_id WHERE f.session_id = :s AND f.status = 'paid'", ['s' => $id]);
    layout_start('Session ' . $s['session_no'], ['subtitle' => $cashier . ', ' . $s['station'] . ', opened ' . fdatetime($s['opened_at']),
        'actions' => btn_link(url($pageKey), 'All sessions', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="row g-3">
      <div class="col-lg-5">
        <div class="card mb-3"><div class="card-header"><i class="bi bi-safe"></i> Drawer <span class="ms-auto"><?= MB::status($s['status'], $s['status'] === 'open') ?></span></div><div class="card-body">
          <?= session_box($sum) ?>
          <?php if ($s['status'] !== 'open'): ?><hr><dl class="dl">
            <?= dl_row('Counted', h(peso($s['counted_cash']))) ?>
            <?= dl_row('Over / short', '<span class="' . ((float)$s['over_short'] < 0 ? 'text-danger' : ((float)$s['over_short'] > 0 ? 'text-warning' : 'text-success')) . '">' . h(money($s['over_short'])) . '</span>' . ($s['over_short_txn_id'] ? ' ' . Txn::link((int)$s['over_short_txn_id'], 'journal') : '')) ?>
            <?php if ($s['denominations']): ?><?= dl_row('Count', '<span class="mono small">' . h($s['denominations']) . '</span>') ?><?php endif; ?>
            <?= dl_row('Closed', h(fdatetime($s['closed_at']))) ?>
            <?php if ($s['close_note']): ?><?= dl_row('Cashier note', h($s['close_note'])) ?><?php endif; ?>
            <?php if ($s['reviewed_at']): ?><?= dl_row('Reviewed', h(fdatetime($s['reviewed_at']) . ' by ' . DB::value('SELECT full_name FROM users WHERE id = :i', ['i' => $s['reviewed_by']])) . ($s['review_note'] ? '<div class="small text-muted">' . h($s['review_note']) . '</div>' : '')) ?><?php endif; ?>
          </dl><?php endif; ?>
        </div></div>
        <?php if ($s['status'] === 'closed' && $sup): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-clipboard-check"></i> Supervisor review</div><div class="card-body">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="review"><input type="hidden" name="id" value="<?= $id ?>">
            <textarea class="form-control form-control-sm mb-2" name="note" rows="2" placeholder="Finding (for example: short explained by a wrong change given)"></textarea>
            <button class="btn btn-sm btn-primary"><i class="bi bi-check2"></i> Mark reviewed</button></form></div></div>
        <?php endif; ?>
      </div>
      <div class="col-lg-7">
        <div class="card mb-3"><div class="card-header"><i class="bi bi-receipt"></i> Collections in this drawer <span class="ms-auto small text-muted"><?= count($receipts) ?></span></div>
          <div class="table-responsive"><table class="table table-sm table-hover"><thead><tr><th>Receipt</th><th>Time</th><th>Customer</th><th>Status</th><th class="text-end">Amount</th></tr></thead><tbody>
          <?php foreach ($receipts as $r): ?><tr><td><a class="ref" href="<?= h(url('bill.payments', ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['receipt_no']) ?></a></td><td><?= h(MB::time($r['created_at'])) ?></td>
            <td><?= h($r['customer']) ?></td><td><?= MB::status($r['status']) ?></td><td class="num"><?= h(money($r['amount'])) ?></td></tr><?php endforeach; ?>
          </tbody></table></div><?php if (!$receipts): ?><?= empty_state('No collections yet.', 'receipt') ?><?php endif; ?></div>
        <?php if ($moves || $refunds): ?>
        <div class="card"><div class="card-header"><i class="bi bi-arrow-left-right"></i> Cash in, out and refunds</div><ul class="list-tight">
          <?php foreach ($moves as $m): ?><li><span><?= $m['direction'] === 'in' ? 'Cash in' : 'Cash out' ?>: <?= h($m['reason']) ?><span class="sub"><?= h(MB::time($m['created_at']) . ', ' . ($m['full_name'] ?? '')) ?></span></span><span class="num"><?= $m['direction'] === 'out' ? '-' : '' ?><?= h(money($m['amount'])) ?></span></li><?php endforeach; ?>
          <?php foreach ($refunds as $f): ?><li><span>Refund <?= h($f['refund_no']) ?> to <?= h($f['customer']) ?><span class="sub"><?= h($f['reason']) ?></span></span><span class="num">-<?= h(money($f['amount'])) ?></span></li><?php endforeach; ?>
        </ul></div>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ---------------------------------------------------------------- my drawer + list
$from = gdate('from', date('Y-m-d', strtotime(today() . ' -6 days')));
$to = gdate('to', today());
$status = (string)g('status');
$p = ['a' => $from . ' 00:00:00', 'b' => $to . ' 23:59:59'];
$where = '(s.opened_at BETWEEN :a AND :b OR s.status = \'open\')';
if (!$sup) {
    $where .= ' AND s.cashier_id = :me';
    $p['me'] = Auth::id();
}
if ($status !== '') {
    $where .= ' AND s.status = :st';
    $p['st'] = $status;
}
$rows = DB::all("SELECT s.*, u.full_name FROM bl_sessions s JOIN users u ON u.id = s.cashier_id WHERE $where ORDER BY s.status = 'open' DESC, s.id DESC LIMIT 200", $p);
$sum = $mine ? Billing::sessionSummary((int)$mine['id']) : null;
$toReview = $sup ? (int)DB::value("SELECT COUNT(*) FROM bl_sessions WHERE status = 'closed'") : 0;

layout_start('Cashier Sessions', ['subtitle' => $mine ? 'Your drawer ' . $mine['session_no'] . ' is open' : 'Open your drawer before taking cash',
    'actions' => page_btn('bill.checkout', [], 'Checkout', 'btn-primary', 'cash-coin')]);
?>
<div class="row g-3 mb-3">
  <?php if (!$mine && Access::can($pageKey, 'create')): ?>
  <div class="col-lg-5"><div class="card"><div class="card-header"><i class="bi bi-safe"></i> Open my drawer</div><div class="card-body">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="open">
      <div class="row g-2">
        <div class="col-6"><label class="form-label">Starting cash</label><input class="form-control text-end" name="float" inputmode="decimal" value="<?= h(MB::setting('default_float')) ?>" required></div>
        <div class="col-6"><label class="form-label">Station</label><input class="form-control" name="station" value="Front counter" maxlength="40"></div>
        <?php if (count(MB::branches()) > 1): ?><div class="col-12"><label class="form-label">Branch</label><select class="form-select" name="branch_id"><?= options(MB::branches(), MB::defaultBranch()) ?></select></div><?php endif; ?>
      </div>
      <button class="btn btn-primary mt-3"><i class="bi bi-unlock"></i> Open drawer</button></form>
  </div></div></div>
  <?php elseif ($mine): ?>
  <div class="col-lg-5"><div class="card h-100"><div class="card-header"><i class="bi bi-safe"></i> My drawer <?= h($mine['session_no']) ?> <span class="ms-auto"><?= MB::status('open', true) ?></span></div><div class="card-body">
    <?= session_box($sum) ?>
    <hr>
    <form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="act" value="move"><input type="hidden" name="id" value="<?= (int)$mine['id'] ?>">
      <div class="col-4"><select class="form-select form-select-sm" name="dir"><option value="out">Cash out</option><option value="in">Cash in</option></select></div>
      <div class="col-3"><input class="form-control form-control-sm text-end" name="amount" inputmode="decimal" placeholder="0.00" required></div>
      <div class="col-5"><input class="form-control form-control-sm" name="reason" placeholder="Reason (change fund, pick-up)" required></div>
      <div class="col-12"><button class="btn btn-sm btn-outline-secondary">Record cash movement</button></div></form>
  </div></div></div>
  <div class="col-lg-7"><div class="card h-100"><div class="card-header"><i class="bi bi-calculator"></i> Count and close</div><div class="card-body">
    <form method="post" id="closeForm"><?= csrf_field() ?><input type="hidden" name="act" value="close"><input type="hidden" name="id" value="<?= (int)$mine['id'] ?>">
      <div class="denoms">
        <?php foreach (DENOMS as $d): ?><label class="denom"><span><?= $d === '0.25' ? '25c' : h(number_format((float)$d)) ?></span><input class="form-control form-control-sm text-end" type="number" min="0" step="1" name="d[<?= h($d) ?>]" data-denom="<?= h($d) ?>" placeholder="0"></label><?php endforeach; ?>
      </div>
      <div class="row g-2 mt-2 align-items-end">
        <div class="col-sm-4"><label class="form-label">Counted cash</label><input class="form-control text-end fw-semibold" name="counted" id="counted" inputmode="decimal" required></div>
        <div class="col-sm-8"><div class="pay-sum"><span>Expected in drawer</span><span class="num fw-semibold"><?= h(peso($sum['expected_cash'])) ?></span><span>Difference</span><strong class="num" id="diff" data-expected="<?= h((string)$sum['expected_cash']) ?>">-</strong></div></div>
        <div class="col-12"><input class="form-control form-control-sm" name="note" placeholder="Note for the supervisor (required when over or short is large)"></div>
      </div>
      <button class="btn btn-primary mt-3" data-confirm="Close the drawer with this count? Cash payments need a new session afterwards."><i class="bi bi-lock"></i> Close drawer</button></form>
  </div></div></div>
  <?php endif; ?>
</div>

<div class="sec-title"><h2>Sessions</h2><?php if ($toReview): ?><span class="sec-note"><?= $toReview ?> closed session<?= $toReview === 1 ? '' : 's' ?> waiting for review</span><?php endif; ?></div>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <select class="form-select form-select-sm" name="status"><?= options(['' => 'All statuses', 'open' => 'Open', 'closed' => 'Closed, to review', 'reviewed' => 'Reviewed'], $status) ?></select>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>">
  <button class="btn btn-sm btn-outline-secondary">Show</button></form>
<div class="card"><div class="table-responsive"><table class="table table-hover">
  <thead><tr><th>Session</th><th>Cashier</th><th>Opened</th><th>Closed</th><th>Status</th><th class="text-end">Expected</th><th class="text-end">Counted</th><th class="text-end">Over / short</th></tr></thead><tbody>
  <?php foreach ($rows as $r): $d = (float)$r['over_short']; ?><tr>
    <td><a class="ref" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['session_no']) ?></a> <span class="small text-muted"><?= h($r['station']) ?></span></td><td><?= h($r['full_name']) ?></td>
    <td class="text-nowrap"><?= h(date('M j, g:i A', strtotime($r['opened_at']))) ?></td><td class="text-nowrap"><?= $r['closed_at'] ? h(date('M j, g:i A', strtotime($r['closed_at']))) : '' ?></td>
    <td><?= MB::status($r['status'], $r['status'] === 'open') ?></td>
    <td class="num"><?= $r['status'] === 'open' ? h(money(Billing::sessionSummary((int)$r['id'])['expected_cash'])) : h(money($r['expected_cash'])) ?></td><td class="num"><?= $r['status'] === 'open' ? '' : h(money($r['counted_cash'])) ?></td>
    <td class="num <?= $d < 0 ? 'text-danger' : ($d > 0 ? 'text-warning' : '') ?>"><?= $r['status'] === 'open' ? '' : h(money($d)) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No sessions in these dates.', 'safe') ?><?php endif; ?></div>
<script>
mbReady(function () {
  const f = document.getElementById('closeForm');
  if (!f) return;
  const counted = document.getElementById('counted'), diff = document.getElementById('diff');
  const exp = parseFloat(diff.dataset.expected) || 0;
  const show = () => {
    const v = parseFloat(counted.value);
    if (isNaN(v)) { diff.textContent = '-'; diff.className = ''; return; }
    const d = Math.round((v - exp) * 100) / 100;
    diff.textContent = (d > 0 ? '+' : '') + mbPeso(d).replace('₱-', '-₱');
    diff.className = d < 0 ? 'text-danger' : (d > 0 ? 'text-warning' : 'text-success');
  };
  f.querySelectorAll('[data-denom]').forEach((i) => i.addEventListener('input', () => {
    let t = 0;
    f.querySelectorAll('[data-denom]').forEach((x) => { t += (parseInt(x.value, 10) || 0) * parseFloat(x.dataset.denom); });
    counted.value = t.toFixed(2);
    show();
  }));
  counted.addEventListener('input', show);
});
</script>
<?php
layout_end();
