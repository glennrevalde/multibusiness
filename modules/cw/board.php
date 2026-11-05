<?php
declare(strict_types=1);

/** Bay Board: every bay with its car, attendants and timer; the queue with the wait; cars ready for release. Live. */
MB::requireBiz('cw');
$pageKey = 'cw.board';

ops_actions([
    'assign' => function () {
        Access::require('cw.jobs', 'edit');
        CW::assign((int)p('job'), (int)p('bay'), (array)($_POST['staff'] ?? []));
        return 'Job put in the bay.';
    },
    'step' => function () {
        Access::require('cw.jobs', 'edit');
        CW::step((int)p('job'), (string)p('step'));
        return 'Updated.';
    },
    'bay' => function () {
        Access::require('cw.board', 'edit');
        CW::bayState((int)p('bay'), (string)p('state'), (string)p('note'));
        return 'Bay updated.';
    },
    'release' => function () {
        Access::require('cw.jobs', 'edit');
        CW::release((int)p('job'), Access::can('ops.usage', 'approve'));
        return 'Vehicle released. The bay is being cleaned.';
    },
]);

$data = CW::board();
$attendants = CW::attendants();
$freeBays = array_values(array_filter($data['bays'], fn($b) => !$b['job'] && $b['bay']['status'] === 'available'));
$edit = Access::can('cw.jobs', 'edit');
if (g('a') === 'feed') {
    ob_start();
} else {
    layout_start('Bay Board', ['subtitle' => 'Bays, queue and cars ready to go. Updates every 20 seconds.',
        'actions' => (Access::can('cw.jobs', 'create') ? page_btn('cw.jobs', ['a' => 'new'], 'New job order', 'btn-primary', 'plus-lg') : '') . ' ' . page_btn('cw.jobs', [], 'All jobs', 'btn-outline-secondary', 'list-ul')]);
    echo '<div id="boardFeed" data-feed="' . h(url($pageKey, ['a' => 'feed'])) . '">';
}
?>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="board">
      <?php foreach ($data['bays'] as $i => $x): $b = $x['bay']; $j = $x['job']; $cls = $j ? 'busy' : ($b['status'] === 'available' ? 'empty' : $b['status']); ?>
      <div class="tile" style="animation-delay:<?= $i * 50 ?>ms">
        <div class="tile-head"><h3><?= h($b['name']) ?></h3><?= $j ? MB::status($j['status'], in_array($j['status'], ['washing', 'detailing'], true)) : MB::status($b['status']) ?></div>
        <div class="bay-pic <?= h($cls) ?>"><span class="lane"></span>
          <?php if ($j && in_array($j['status'], ['washing', 'detailing'], true)): ?><span class="drops"><?php for ($k = 0; $k < 9; $k++): ?><i style="left:<?= 10 + $k * 10 ?>%;animation-delay:<?= ($k * 137) % 1000 ?>ms"></i><?php endfor; ?></span><?php endif; ?>
          <i class="bi bi-<?= $j ? ((int)$j['vehicle_class_id'] === (int)DB::value("SELECT id FROM cw_vehicle_classes WHERE code = 'MC'") ? 'bicycle' : 'car-front-fill') : ($b['status'] === 'maintenance' ? 'cone-striped' : 'p-square') ?> car"></i></div>
        <div class="tile-body">
          <?php if ($j): $run = in_array($j['status'], ['washing', 'detailing', 'paused', 'quality_check', 'rework'], true) && $j['started_at']; ?>
            <div class="d-flex justify-content-between align-items-center"><span class="plate"><?= h($j['plate_no']) ?></span><span class="ref small"><?= h($j['job_no']) ?></span></div>
            <div class="who mt-1"><?= h($j['customer_name']) ?></div>
            <div class="small text-muted"><?= h(implode(', ', $j['services'])) ?></div>
            <div class="small text-muted">Staff: <?= h(implode(', ', $j['staff']) ?: 'none') ?></div>
            <?php if ($run): $eta = strtotime($j['started_at']) + ((int)$j['est_minutes'] * 60) + (int)$j['paused_seconds']; ?>
              <div class="prog"><span data-progress-from="<?= ms($j['started_at']) ?>" data-progress-to="<?= $eta * 1000 ?>"></span></div>
              <div class="d-flex justify-content-between small"><span>Elapsed <span class="timer" data-since="<?= ms($j['started_at']) ?>"></span></span><span>ETA <?= h(date('g:i A', $eta)) ?></span></div>
            <?php else: ?><div class="small mt-1">Arrived <?= h(MB::time($j['arrived_at'])) ?></div><?php endif; ?>
            <div class="small mt-1"><?= h(peso($j['total'])) ?> <?= MB::status($j['pay_status']) ?></div>
          <?php else: ?>
            <div class="who text-muted"><?= $b['status'] === 'available' ? 'Free' : MB::statusText($b['status']) ?></div>
            <div class="small text-muted"><?= h(ucfirst($b['bay_type'])) ?> bay<?= $b['equipment'] ? ', ' . h($b['equipment']) : '' ?></div>
          <?php endif; ?>
        </div>
        <?php if ($edit): ?><div class="tile-foot">
          <?php if ($j): ?>
            <?php if (in_array($j['status'], ['assigned', 'rework'], true)): ?><?= act_btn('step', 'Start', ['job' => $j['id'], 'step' => 'start'], 'btn-primary', 'play-fill') ?><?php endif; ?>
            <?php if (in_array($j['status'], ['washing', 'detailing'], true)): ?><?= act_btn('step', 'Done, to QC', ['job' => $j['id'], 'step' => 'qc'], 'btn-primary', 'check2') ?><?= act_btn('step', 'Pause', ['job' => $j['id'], 'step' => 'pause'], 'btn-outline-secondary', 'pause') ?><?php endif; ?>
            <?php if ($j['status'] === 'paused'): ?><?= act_btn('step', 'Resume', ['job' => $j['id'], 'step' => 'resume'], 'btn-primary', 'play') ?><?php endif; ?>
            <?php if ($j['status'] === 'quality_check'): ?><a class="btn btn-sm btn-primary" href="<?= h(url('cw.jobs', ['a' => 'view', 'id' => $j['id']])) ?>#qc"><i class="bi bi-clipboard-check"></i> Quality check</a><?php endif; ?>
            <?php if ($j['status'] === 'completed'): ?>
              <?= $j['balance'] > 0 && !(int)$j['charge_to_account'] ? checkout_link((int)$j['customer_id'], 'Collect ' . peso($j['balance']), 'btn-primary', ['inv' => (int)(Billing::invoiceFor('cw_job', (int)$j['id'])['id'] ?? 0)]) : act_btn('release', 'Release vehicle', ['job' => $j['id']], 'btn-primary', 'car-front') ?>
            <?php endif; ?>
            <a class="btn btn-sm btn-link ms-auto" href="<?= h(url('cw.jobs', ['a' => 'view', 'id' => $j['id']])) ?>">Job</a>
          <?php elseif ($b['status'] === 'cleaning'): ?>
            <?= act_btn('bay', 'Bay is clean', ['bay' => $b['id'], 'state' => 'available'], 'btn-outline-primary', 'check2') ?>
          <?php elseif ($b['status'] === 'maintenance'): ?>
            <?= act_btn('bay', 'Back in service', ['bay' => $b['id'], 'state' => 'available'], 'btn-outline-primary', 'wrench') ?>
          <?php else: ?>
            <?= act_btn('bay', 'Maintenance', ['bay' => $b['id'], 'state' => 'maintenance', 'note' => 'Set from the board'], 'btn-outline-secondary', 'cone-striped', 'Take this bay out of service?') ?>
          <?php endif; ?>
        </div><?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="col-xl-4">
    <div class="card mb-3"><div class="card-header"><i class="bi bi-list-ol"></i> Queue <span class="ms-auto small text-muted"><?= count($data['queue']) ?> waiting</span></div>
      <div class="card-body">
        <div class="queue-list">
          <?php foreach ($data['queue'] as $k => $q): ?>
            <div class="queue-item" style="animation-delay:<?= $k * 40 ?>ms">
              <span class="queue-no"><?= h($q['queue_no']) ?></span>
              <div><div><span class="plate"><?= h($q['plate_no']) ?></span> <span class="small text-muted"><?= h($q['class_name']) ?></span></div>
                <div class="small"><?= h($q['customer_name']) ?><?= (int)$q['priority'] ? ' <strong class="text-danger">priority</strong>' : '' ?></div>
                <div class="small text-muted"><?= $q['status'] === 'appointment' ? 'Appointment ' . h(MB::time($q['appointment_at'])) : 'Waiting ' . h(ago($q['arrived_at'])) . ', about ' . MB::minutes((int)$q['eta_minutes']) ?></div></div>
              <a class="btn btn-sm btn-link" href="<?= h(url('cw.jobs', ['a' => 'view', 'id' => $q['id']])) ?>">Open</a>
              <?php $fits = array_filter($freeBays, fn($b) => in_array((int)$q['vehicle_class_id'], array_map('intval', explode(',', (string)$b['bay']['vehicle_classes'])), true)); ?>
              <?php if ($edit && $fits && $q['status'] === 'queued'): ?>
              <form method="post" class="d-flex flex-wrap gap-1" style="grid-column:1/-1"><?= csrf_field() ?><input type="hidden" name="act" value="assign"><input type="hidden" name="job" value="<?= (int)$q['id'] ?>">
                <select class="form-select form-select-sm" name="bay" style="max-width:140px"><?= options(array_column(array_map(fn($b) => $b['bay'], $fits), 'name', 'id')) ?></select>
                <select class="form-select form-select-sm" name="staff[]" multiple size="1" style="max-width:170px" title="Attendants (Ctrl/Cmd for more)"><?= options($attendants) ?></select>
                <button class="btn btn-sm btn-primary">Assign</button></form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <?php if (!$data['queue']): ?><?= empty_state('No car is waiting.', 'emoji-smile') ?><?php endif; ?>
        </div>
      </div></div>
    <div class="card"><div class="card-header"><i class="bi bi-car-front"></i> Ready for release</div>
      <ul class="list-tight">
        <?php foreach ($data['ready'] as $r): ?><li><span><span class="plate"><?= h($r['plate_no']) ?></span> <span class="sub">Finished <?= h(ago($r['completed_at'])) ?></span></span><a class="btn btn-sm btn-outline-primary" href="<?= h(url('cw.jobs', ['a' => 'view', 'id' => $r['id']])) ?>">Open</a></li><?php endforeach; ?>
        <?php if (!$data['ready']): ?><li class="text-muted">None right now.</li><?php endif; ?>
      </ul></div>
  </div>
</div>
<?php
if (g('a') === 'feed') {
    json_out(['html' => ob_get_clean()]);
}
echo '</div>';
?>
<script>
mbReady(function () {
  const box = document.getElementById('boardFeed');
  if (!box) return;
  setInterval(() => {
    if (document.hidden || box.querySelector('select:focus')) return;
    fetch(box.dataset.feed, { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
      if (!d.html) return;
      box.innerHTML = d.html;
      box.querySelectorAll('.tile, .queue-item').forEach((t) => { t.style.animation = 'none'; });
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
