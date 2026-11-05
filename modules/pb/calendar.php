<?php
declare(strict_types=1);

/**
 * Reservation Calendar: a day (courts across, the time down the hours), a week (bookings per court and day) and a
 * month (how full each day is). A free slot opens the booking form already filled in.
 */
MB::requireBiz('pb');
$view = in_array(g('view'), ['day', 'week', 'month'], true) ? g('view') : 'day';
$date = gdate('date', today());
$courts = PB::courts();
$slot = PB::slot();
$branch = DB::row('SELECT * FROM mb_branches WHERE is_active = 1 ORDER BY id LIMIT 1');
$open = substr((string)($branch['open_time'] ?? '06:00:00'), 0, 5);
$close = substr((string)($branch['close_time'] ?? '22:00:00'), 0, 5);
$canBook = Access::can('pb.reservations', 'create');

$nav = function (string $step) use ($date, $view) {
    $unit = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$view];
    return url('pb.calendar', ['view' => $view, 'date' => date('Y-m-d', strtotime($date . ' ' . $step . '1 ' . $unit))]);
};
$title = $view === 'day' ? date('l, F j', strtotime($date)) : ($view === 'week' ? 'Week of ' . date('M j', strtotime('monday this week', strtotime($date))) : date('F Y', strtotime($date)));
layout_start('Reservation Calendar', ['subtitle' => $title, 'actions' => ($canBook ? '<button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#bookModal"><i class="bi bi-calendar-plus"></i> New booking</button>' : '')
    . ' ' . page_btn('pb.board', [], 'Court board', 'btn-outline-secondary', 'grid-3x2-gap')]);
?>
<div class="toolbar">
  <div class="seg"><?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $k => $l): ?><a class="<?= $view === $k ? 'on' : '' ?>" href="<?= h(url('pb.calendar', ['view' => $k, 'date' => $date])) ?>"><?= $l ?></a><?php endforeach; ?></div>
  <div class="seg"><a href="<?= h($nav('-')) ?>" aria-label="Previous"><i class="bi bi-chevron-left"></i></a><a href="<?= h(url('pb.calendar', ['view' => $view, 'date' => today()])) ?>">Today</a><a href="<?= h($nav('+')) ?>" aria-label="Next"><i class="bi bi-chevron-right"></i></a></div>
  <form method="get"><input type="hidden" name="p" value="pb.calendar"><input type="hidden" name="view" value="<?= h($view) ?>"><input class="form-control form-control-sm" type="date" name="date" value="<?= h($date) ?>" onchange="this.form.submit()"></form>
  <div class="grow"></div>
  <div class="legend"><span><i style="background:#2f6d96"></i>Confirmed</span><span><i style="background:#b07a1e"></i>Waiting for payment</span><span><i style="background:#b5622b"></i>On court</span><span><i style="background:#6f8f82"></i>Completed</span></div>
</div>

<?php if ($view === 'day'):
    $hours = [];
    for ($t = strtotime($date . ' ' . $open); $t < strtotime($date . ' ' . $close); $t += $slot * 60) {
        $hours[] = $t;
    }
    $cols = count($hours);
    $bookings = DB::all("SELECT r.*, cu.name AS customer FROM pb_reservations r JOIN customers cu ON cu.id = r.customer_id
                          WHERE DATE(r.starts_at) = :d AND r.status NOT IN ('cancelled','expired') ORDER BY r.starts_at", ['d' => $date]);
    $by = [];
    foreach ($bookings as $b) {
        $by[(int)$b['court_id']][] = $b;
    }
?>
<div class="tl-wrap">
  <div class="tl" style="grid-template-columns: 140px repeat(<?= $cols ?>, minmax(46px, 1fr));">
    <div class="tl-cell tl-hour tl-court" style="background:var(--surface-2)">Court</div>
    <?php foreach ($hours as $t): ?><div class="tl-cell tl-hour"><?= (int)date('i', $t) === 0 ? h(date('g A', $t)) : '' ?></div><?php endforeach; ?>
    <?php foreach ($courts as $c): $slots = PB::daySlots((int)$c['id'], $date); ?>
      <div class="tl-cell tl-court"><?= h($c['name']) ?><small><?= h(ucfirst($c['setting'])) ?><?= $c['status'] === 'maintenance' ? ', maintenance' : '' ?></small></div>
      <?php foreach ($hours as $t): $k = date('H:i', $t); $s = $slots[$k] ?? ['state' => 'past']; ?>
        <div class="tl-cell tl-slot <?= h($s['state']) ?>" <?= $s['state'] === 'free' && $canBook ? 'data-book data-court="' . (int)$c['id'] . '" data-start="' . h(date('Y-m-d\TH:i', $t)) . '"' : '' ?>>
          <?php foreach ($by[(int)$c['id']] ?? [] as $b): if (date('H:i', strtotime($b['starts_at'])) !== $k) continue;
              $span = max(1, (int)round((strtotime($b['ends_at']) - strtotime($b['starts_at'])) / ($slot * 60))); ?>
            <a class="tl-block s-<?= h($b['status']) ?>" style="width:calc(<?= $span * 100 ?>% + <?= $span - 1 ?>px - 6px)" href="<?= h(url('pb.reservations', ['a' => 'view', 'id' => $b['id']])) ?>"
               title="<?= h($b['ref_no'] . ' ' . $b['customer'] . ' ' . MB::time($b['starts_at']) . '-' . MB::time($b['ends_at'])) ?>"><b><?= h($b['customer']) ?></b><?= h(MB::time($b['starts_at'])) ?>, <?= h(MB::statusText($b['status'])) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <?php if ($date === today() && MB::ts() > strtotime($date . ' ' . $open) && MB::ts() < strtotime($date . ' ' . $close)):
        $frac = (MB::ts() - strtotime($date . ' ' . $open)) / (strtotime($date . ' ' . $close) - strtotime($date . ' ' . $open)); ?>
      <div class="tl-now" style="left:calc(140px + (100% - 140px) * <?= round($frac, 4) ?>)"></div>
    <?php endif; ?>
  </div>
</div>
<p class="small text-muted mt-2">Click a free slot to book it. Striped slots have passed or are closed.</p>

<?php elseif ($view === 'week'):
    $mon = date('Y-m-d', strtotime('monday this week', strtotime($date)));
    $days = array_map(fn($i) => date('Y-m-d', strtotime("$mon +$i days")), range(0, 6));
    $rows = DB::all("SELECT r.*, cu.name AS customer FROM pb_reservations r JOIN customers cu ON cu.id = r.customer_id
                      WHERE DATE(r.starts_at) BETWEEN :a AND :b AND r.status NOT IN ('cancelled','expired') ORDER BY r.starts_at", ['a' => $days[0], 'b' => $days[6]]);
    $grid = [];
    foreach ($rows as $r) {
        $grid[(int)$r['court_id']][substr($r['starts_at'], 0, 10)][] = $r;
    }
?>
<div class="card"><div class="table-responsive"><table class="table table-sm align-top">
  <thead><tr><th style="width:120px">Court</th><?php foreach ($days as $d): ?><th class="<?= $d === today() ? 'text-primary' : '' ?>"><a href="<?= h(url('pb.calendar', ['view' => 'day', 'date' => $d])) ?>"><?= h(date('D j', strtotime($d))) ?></a></th><?php endforeach; ?></tr></thead>
  <tbody><?php foreach ($courts as $c): ?><tr><td class="fw-semibold"><?= h($c['name']) ?></td>
    <?php foreach ($days as $d): ?><td>
      <?php foreach ($grid[(int)$c['id']][$d] ?? [] as $r): ?>
        <a class="d-block small mb-1" href="<?= h(url('pb.reservations', ['a' => 'view', 'id' => $r['id']])) ?>"><strong><?= h(MB::time($r['starts_at'])) ?></strong> <?= h($r['customer']) ?></a>
      <?php endforeach; ?>
    </td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
</table></div></div>

<?php else:
    $first = date('Y-m-01', strtotime($date));
    $start = date('Y-m-d', strtotime('monday this week', strtotime($first)));
    $capacity = max(1, count($courts)) * ((strtotime($date . ' ' . $close) - strtotime($date . ' ' . $open)) / 3600);
    $hrs = DB::pairs("SELECT DATE(starts_at), SUM(TIMESTAMPDIFF(MINUTE, starts_at, ends_at)) / 60 FROM pb_reservations WHERE status NOT IN ('cancelled','expired')
                       AND starts_at >= :a AND starts_at < :b GROUP BY DATE(starts_at)", ['a' => $start, 'b' => date('Y-m-d', strtotime("$start +42 days"))]);
    $cnt = DB::pairs("SELECT DATE(starts_at), COUNT(*) FROM pb_reservations WHERE status NOT IN ('cancelled','expired') AND starts_at >= :a AND starts_at < :b GROUP BY DATE(starts_at)",
        ['a' => $start, 'b' => date('Y-m-d', strtotime("$start +42 days"))]);
?>
<div class="cal-month">
  <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $d): ?><div class="dow"><?= $d ?></div><?php endforeach; ?>
  <?php for ($i = 0; $i < 42; $i++): $d = date('Y-m-d', strtotime("$start +$i days")); $h = (float)($hrs[$d] ?? 0); ?>
    <a class="cal-day <?= substr($d, 0, 7) !== substr($first, 0, 7) ? 'other' : '' ?> <?= $d === today() ? 'today' : '' ?>" href="<?= h(url('pb.calendar', ['view' => 'day', 'date' => $d])) ?>">
      <div class="d"><?= (int)date('j', strtotime($d)) ?></div>
      <div class="small text-muted"><?= (int)($cnt[$d] ?? 0) ?> booking<?= (int)($cnt[$d] ?? 0) === 1 ? '' : 's' ?></div>
      <div class="load"><span style="width:<?= min(100, round($h / $capacity * 100)) ?>%"></span></div>
      <div class="small text-muted mt-1"><?= round($h / $capacity * 100) ?>% booked</div>
    </a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<?php if ($canBook): include __DIR__ . '/_book_modal.php'; endif; ?>
<script>
mbReady(function () {
document.querySelectorAll('[data-book]').forEach((cell) => cell.addEventListener('click', (e) => {
  if (e.target.closest('a')) return;
  const m = document.getElementById('bookModal');
  if (!m) return;
  m.querySelector('[name="court_id"]').value = cell.dataset.court;
  m.querySelector('[name="start"]').value = cell.dataset.start;
  m.querySelector('[name="start"]').dispatchEvent(new Event('change'));
  bootstrap.Modal.getOrCreateInstance(m).show();
}));
});
</script>
<?php
layout_end();
