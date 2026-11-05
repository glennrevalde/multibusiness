<?php
declare(strict_types=1);

/** Feedback & Complaints: ratings, complaints and suggestions for each business, followed until resolved. */
$pageKey = 'crm.feedback';
$a = (string)g('a', 'list');
$status = (string)g('status', 'open');
$biz = MB::bizFilter();
const FB_KINDS = ['compliment' => 'Compliment', 'complaint' => 'Complaint', 'suggestion' => 'Suggestion', 'rating' => 'Rating'];

ops_actions([
    'save' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $b = (string)p('business');
        MB::requireBiz($b);
        if (trim((string)p('subject')) === '') {
            fail('Enter what the feedback is about.');
        }
        $kind = array_key_exists(p('kind'), FB_KINDS) ? (string)p('kind') : 'complaint';
        $id = DB::insert('mb_feedback', ['customer_id' => posted_customer(), 'business' => $b, 'kind' => $kind, 'rating' => min(5, max(0, pint('rating'))) ?: null,
            'subject' => mb_substr(trim((string)p('subject')), 0, 160), 'details' => trim((string)p('details')) ?: null,
            'status' => in_array($kind, ['complaint', 'suggestion'], true) ? 'open' : 'resolved', 'created_by' => Auth::id()]);
        if ($kind === 'complaint') {
            Notify::send($b, 'complaint', 'Complaint: ' . mb_substr((string)p('subject'), 0, 80), MB::customerName(posted_customer()), 'crm.feedback', [], null, 'crm.feedback');
        }
        Audit::log('create', 'crm', 'feedback', $id, (string)p('subject'), ['page_key' => $pageKey]);
        return ['redirect' => url($pageKey), 'message' => 'Feedback recorded.'];
    },
    'resolve' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        $f = DB::row('SELECT * FROM mb_feedback WHERE id = :id', ['id' => pint('id')]);
        if (!$f || !MB::can($f['business'] ?? '')) {
            fail('Feedback not found.');
        }
        if (trim((string)p('resolution')) === '') {
            fail('Say what was done.');
        }
        DB::update('mb_feedback', ['status' => 'resolved', 'resolution' => mb_substr(trim((string)p('resolution')), 0, 255), 'resolved_by' => Auth::id(), 'resolved_at' => MB::now()], 'id = :id', ['id' => $f['id']]);
        Audit::log('resolve', 'crm', 'feedback', (int)$f['id'], $f['subject'], ['page_key' => $pageKey, 'reason' => p('resolution')]);
        return 'Marked resolved.';
    },
]);

if ($a === 'new') {
    layout_start('Record feedback', ['actions' => btn_link(url($pageKey), 'Back', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="card" style="max-width:720px"><div class="card-body"><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="save">
      <div class="row g-3">
        <div class="col-12"><?= customer_picker('customer_id', gint('customer') ?: null) ?></div>
        <div class="col-sm-6"><label class="form-label">Business</label><select class="form-select" name="business" required><?= options(MB::bizOptions()) ?></select></div>
        <div class="col-sm-6"><label class="form-label">Kind</label><select class="form-select" name="kind"><?= options(FB_KINDS, 'complaint') ?></select></div>
        <div class="col-12"><label class="form-label">Rating</label><div class="opt-keys rating-keys"><?php for ($i = 5; $i >= 1; $i--): ?><label><input type="radio" name="rating" value="<?= $i ?>"><span><?= str_repeat('&#9733;', $i) ?></span></label><?php endfor; ?><label><input type="radio" name="rating" value="0" checked><span>None</span></label></div></div>
        <div class="col-12"><label class="form-label">About</label><input class="form-control" name="subject" maxlength="160" required placeholder="Water spots left on the windshield"></div>
        <div class="col-12"><label class="form-label">Details</label><textarea class="form-control" name="details" rows="3"></textarea></div>
      </div><button class="btn btn-primary mt-3">Save</button></form></div></div>
    <?php
    layout_end();
    exit;
}

$p = [];
$where = MB::bizCond('f.business', $p);
if ($biz) {
    $where .= ' AND f.business = :bz';
    $p['bz'] = $biz;
}
if ($status !== '') {
    $where .= ' AND f.status = :st';
    $p['st'] = $status;
}
$rows = DB::all("SELECT f.*, c.name AS customer, u.full_name AS resolver FROM mb_feedback f JOIN customers c ON c.id = f.customer_id LEFT JOIN users u ON u.id = f.resolved_by WHERE $where ORDER BY f.id DESC LIMIT 200", $p);
$p2 = [];
$avg = DB::all("SELECT business, AVG(rating) AS r, COUNT(rating) AS n FROM mb_feedback f WHERE rating > 0 AND created_at >= :d AND " . MB::bizCond('f.business', $p2) . " GROUP BY business", $p2 + ['d' => date('Y-m-d', MB::ts() - 90 * 86400)]);
layout_start('Feedback & Complaints', ['actions' => Access::can($pageKey, 'create') ? btn_link(url($pageKey, ['a' => 'new']), 'Record feedback', 'btn-primary', 'plus-lg') : '']);
?>
<?php if ($avg): ?><div class="figures"><?php foreach ($avg as $x): ?><div class="stat" data-accent="<?= h($x['business']) ?>"><div class="label"><?= h(MB::name($x['business'])) ?> rating, last 90 days</div><div class="value"><?= number_format((float)$x['r'], 1) ?> <small>of 5</small></div><div class="note"><?= (int)$x['n'] ?> rating<?= (int)$x['n'] === 1 ? '' : 's' ?></div></div><?php endforeach; ?></div><?php endif; ?>
<div class="toolbar"><?= biz_seg($biz) ?><div class="seg"><?php foreach (['open' => 'Open', 'resolved' => 'Resolved', '' => 'All'] as $k => $l): ?><a class="<?= $status === $k ? 'on' : '' ?>" href="<?= h(current_url(['status' => $k])) ?>"><?= $l ?></a><?php endforeach; ?></div></div>
<div class="card"><ul class="list-tight fb-list">
  <?php foreach ($rows as $f): ?><li class="d-block">
    <div class="d-flex flex-wrap justify-content-between gap-2"><span><?= MB::bizLabel($f['business']) ?> <strong><?= h($f['subject']) ?></strong> <?= $f['rating'] ? '<span class="stars">' . str_repeat('&#9733;', (int)$f['rating']) . '</span>' : '' ?>
      <span class="sub"><?= safe_link('crm.customers', ['a' => 'view', 'id' => $f['customer_id']], $f['customer']) ?>, <?= h(FB_KINDS[$f['kind']] ?? $f['kind']) ?>, <?= h(fdatetime($f['created_at'])) ?></span></span><?= MB::status($f['status']) ?></div>
    <?php if ($f['details']): ?><p class="small mb-1 mt-1"><?= nl2br(h($f['details'])) ?></p><?php endif; ?>
    <?php if ($f['resolution']): ?><div class="small text-success">Resolved by <?= h($f['resolver'] ?? '') ?>: <?= h($f['resolution']) ?></div><?php endif; ?>
    <?php if ($f['status'] === 'open' && Access::can($pageKey, 'edit')): ?><form method="post" class="d-flex gap-2 mt-2"><?= csrf_field() ?><input type="hidden" name="act" value="resolve"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
      <input class="form-control form-control-sm" name="resolution" placeholder="What was done (rewash, refund, apology call)" required><button class="btn btn-sm btn-outline-primary text-nowrap">Resolve</button></form><?php endif; ?>
  </li><?php endforeach; ?></ul>
  <?php if (!$rows): ?><?= empty_state('Nothing here.', 'chat-square-text') ?><?php endif; ?></div>
<?php
layout_end();
