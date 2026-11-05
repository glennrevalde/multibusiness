<?php
declare(strict_types=1);

/**
 * Court Board: what every court is doing right now (available, reserved, occupied, cleaning, maintenance, closed),
 * kept apart from the state of the bookings. Refreshes itself without reloading the page.
 */
MB::requireBiz('pb');
$pageKey = 'pb.board';

ops_actions([
    'check_in' => function () {
        Access::require('pb.reservations', 'edit');
        PB::checkIn((int)p('id'));
        return 'Checked in.';
    },
    'check_out' => function () {
        Access::require('pb.reservations', 'edit');
        PB::checkOut((int)p('id'), p('waive') === '1' && Access::can('pb.reservations', 'approve'));
        return 'Checked out. The court is being cleaned.';
    },
    'extend' => function () {
        Access::require('pb.reservations', 'edit');
        PB::extend((int)p('id'), (int)p('minutes'));
        return 'Extended.';
    },
    'court_ready' => function () {
        Access::require('pb.board', 'edit');
        DB::update('pb_courts', ['floor_state' => 'ready', 'floor_state_at' => MB::now()], 'id = :id', ['id' => (int)p('court')]);
        PB::log((int)p('court'), null, 'cleaning', 'ready', 'Court cleaned');
        return 'Court ready for the next game.';
    },
]);

$board = PB::board(MB::bizFilter('branch') ? null : null);
if (g('a') === 'feed') {
    ob_start();
}
$slot = PB::slot();
$counts = array_count_values(array_column($board, 'state'));
if (g('a') !== 'feed') {
    layout_start('Court Board', ['actions' => (Access::can('pb.reservations', 'create') ? page_btn('pb.calendar', [], 'New booking', 'btn-primary', 'calendar-plus') : '')
        . ' ' . page_btn('pb.calendar', [], 'Calendar', 'btn-outline-secondary', 'calendar3'),
        'subtitle' => 'Live occupancy. Updates every 20 seconds.']);
    ?>
    <div class="toolbar"><div class="legend"><?php foreach (['available', 'reserved', 'occupied', 'cleaning', 'maintenance', 'closed'] as $s): ?>
      <span><i class="lg-<?= $s ?>"></i><?= ucfirst($s) ?> <strong><?= (int)($counts[$s] ?? 0) ?></strong></span><?php endforeach; ?></div></div>
    <div id="boardFeed" data-feed="<?= h(url($pageKey, ['a' => 'feed'])) ?>">
    <?php
}
?>
<div class="board">
  <?php foreach ($board as $i => $b): $c = $b['court']; $r = $b['current']; $n = $b['next']; ?>
  <div class="tile st-<?= h($b['state']) ?>" style="animation-delay:<?= $i * 50 ?>ms">
    <div class="tile-head"><h3><?= h($c['name']) ?></h3><span class="small text-muted"><?= h(ucfirst($c['setting'])) ?></span></div>
    <div class="court-pic">
      <svg viewBox="0 0 200 100" preserveAspectRatio="none"><rect class="kz" x="78" y="10" width="44" height="80"/><rect class="ln" x="10" y="10" width="180" height="80"/>
        <path class="ln" d="M100 10v80M78 10v80M122 10v80M10 50h68M122 50h68"/></svg>
      <span class="state-word"><?= h(ucfirst($b['state'])) ?></span>
      <?php if ($r): ?><span class="players"><?php for ($k = 0; $k < min(4, (int)$r['players']); $k++): ?><i></i><?php endfor; ?></span><?php endif; ?>
    </div>
    <div class="tile-body">
      <?php if ($r): $over = strtotime($r['ends_at']) < MB::ts(); ?>
        <div class="who"><?= h($r['customer_name']) ?></div>
        <div class="small text-muted"><span class="ref"><?= h($r['ref_no']) ?></span> <?= h(MB::time($r['starts_at'])) ?> to <?= h(MB::time($r['ends_at'])) ?>, <?= (int)$r['players'] ?> players</div>
        <div class="prog"><span data-progress-from="<?= ms($r['checked_in_at'] && strtotime($r['checked_in_at']) > strtotime($r['starts_at']) ? $r['checked_in_at'] : $r['starts_at']) ?>" data-progress-to="<?= ms($r['ends_at']) ?>"></span></div>
        <div class="d-flex justify-content-between small"><span>In <span class="timer" data-since="<?= ms($r['checked_in_at'] ?: $r['starts_at']) ?>">0:00</span></span>
          <span><?= $over ? '<strong class="text-danger">Overtime</strong>' : 'Left' ?> <span class="timer" data-left="<?= ms($r['ends_at']) ?>">0:00</span></span></div>
        <?php if ($b['balance'] > 0): ?><div class="small mt-1 text-warning fw-semibold"><?= h(peso($b['balance'])) ?> to collect</div><?php endif; ?>
      <?php elseif ($b['closure']): ?>
        <div class="who"><?= h($b['closure']['reason']) ?></div><div class="small text-muted">Until <?= h(fdatetime($b['closure']['ends_at'])) ?></div>
      <?php elseif ($b['state'] === 'cleaning'): ?>
        <div class="who">Turnover</div><div class="small text-muted">Since <?= h(MB::time($c['floor_state_at'])) ?></div>
      <?php else: ?>
        <div class="who text-muted"><?= $b['state'] === 'maintenance' ? 'Out of service' : 'Free now' ?></div>
      <?php endif; ?>
      <?php if ($n && (!$r || $n['id'] !== $r['id'])): ?>
        <div class="small mt-2 pt-2 border-top"><span class="text-muted">Next</span> <strong><?= h(MB::time($n['starts_at'])) ?></strong> <?= h($n['customer_name']) ?> <?= MB::status($n['status']) ?></div>
      <?php endif; ?>
    </div>
    <?php if (Access::can('pb.reservations', 'edit')): ?>
    <div class="tile-foot">
      <?php if ($r): ?>
        <?= act_btn('check_out', 'Check out', ['id' => $r['id']], 'btn-primary', 'box-arrow-right') ?>
        <?= act_btn('extend', '+' . $slot . ' min', ['id' => $r['id'], 'minutes' => $slot], 'btn-outline-secondary', 'plus') ?>
        <?= checkout_link((int)$r['customer_id'], 'Pay', 'btn-outline-secondary') ?>
      <?php elseif ($n && strtotime($n['starts_at']) <= MB::ts() + 45 * 60 && in_array($n['status'], ['confirmed', 'pending_payment'], true)): ?>
        <?= act_btn('check_in', 'Check in ' . $n['ref_no'], ['id' => $n['id']], 'btn-primary', 'box-arrow-in-right') ?>
      <?php elseif ($b['state'] === 'cleaning'): ?>
        <?= act_btn('court_ready', 'Court is clean', ['court' => $c['id']], 'btn-outline-primary', 'check2') ?>
      <?php else: ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(url('pb.calendar', ['court' => $c['id'], 'date' => today()])) ?>"><i class="bi bi-calendar-plus"></i> Book</a>
      <?php endif; ?>
      <?php if ($r || $n): ?><a class="btn btn-sm btn-link ms-auto" href="<?= h(url('pb.reservations', ['a' => 'view', 'id' => ($r ?: $n)['id']])) ?>">Details</a><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <?php if (!$board): ?><div class="card"><?= empty_state('No courts yet. Add them in Courts, Rates & Closures.', 'grid-3x2-gap') ?></div><?php endif; ?>
</div>
<?php
if (g('a') === 'feed') {
    json_out(['html' => ob_get_clean()]);
}
?>
</div>
<script>
mbReady(function () {
  const box = document.getElementById('boardFeed');
  if (!box) return;
  setInterval(() => {
    if (document.hidden) return;
    fetch(box.dataset.feed, { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
      if (!d.html) return;
      box.innerHTML = d.html;
      box.querySelectorAll('.tile').forEach((t) => { t.style.animation = 'none'; });
      box.querySelectorAll('[data-confirm]').forEach((el) => el.addEventListener('click', (e) => {
        if (el.dataset.confirmed === '1') { delete el.dataset.confirmed; return; }
        e.preventDefault(); window.mbConfirm(el.dataset.confirm).then((ok) => { if (ok) { el.dataset.confirmed = '1'; el.click(); } });
      }));
      window.mbTickTimers && window.mbTickTimers();
    }).catch(() => {});
  }, 20000);
});
</script>
<?php
layout_end();
