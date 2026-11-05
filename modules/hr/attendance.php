<?php
declare(strict_types=1);

/**
 * Time Logs: clock in and out (staff clock themselves when their user is linked to an employee; supervisors clock others
 * and correct entries with a note). Each log is compared with the shift: late arrivals and hours worked.
 */
$pageKey = 'hr.attendance';
$from = gdate('from', date('Y-m-d', strtotime(today() . ' -6 days')));
$to = gdate('to', today());
$biz = MB::bizFilter();
$me = DB::row("SELECT * FROM mb_employees WHERE user_id = :u AND status = 'active'", ['u' => Auth::id()]);
$sup = Access::can($pageKey, 'edit');

ops_actions([
    'in' => function () use ($pageKey, $me, $sup) {
        Access::require($pageKey, 'create');
        $emp = pint('employee_id') ?: (int)($me['id'] ?? 0);
        if (!$emp || (!$sup && $emp !== (int)($me['id'] ?? 0))) {
            fail('You can clock in only yourself.');
        }
        if (DB::value('SELECT id FROM mb_time_logs WHERE employee_id = :e AND time_out IS NULL', ['e' => $emp])) {
            fail('Already clocked in. Clock out first.');
        }
        $b = (string)p('business');
        $b = isset(MB::businesses()[$b]) ? $b : (DB::value("SELECT business FROM mb_shifts WHERE employee_id = :e AND shift_date = :d ORDER BY start_time LIMIT 1", ['e' => $emp, 'd' => today()]) ?: null);
        DB::insert('mb_time_logs', ['employee_id' => $emp, 'business' => $b, 'time_in' => MB::now(), 'source' => $emp === (int)($me['id'] ?? 0) ? 'self' : 'supervisor', 'created_by' => Auth::id()]);
        return 'Clocked in at ' . date('g:i A', MB::ts()) . '.';
    },
    'out' => function () use ($pageKey, $me, $sup) {
        Access::require($pageKey, 'create');
        $log = DB::row('SELECT * FROM mb_time_logs WHERE id = :id AND time_out IS NULL', ['id' => pint('log')]);
        if (!$log || (!$sup && (int)$log['employee_id'] !== (int)($me['id'] ?? 0))) {
            fail('That time log is not open.');
        }
        DB::update('mb_time_logs', ['time_out' => MB::now()], 'id = :id', ['id' => $log['id']]);
        return 'Clocked out at ' . date('g:i A', MB::ts()) . '.';
    },
    'fix' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        $log = DB::row('SELECT * FROM mb_time_logs WHERE id = :id', ['id' => pint('log')]);
        $in = strtotime(str_replace('T', ' ', (string)p('time_in')));
        $out = trim((string)p('time_out')) !== '' ? strtotime(str_replace('T', ' ', (string)p('time_out'))) : null;
        if (!$log || !$in || ($out && $out <= $in)) {
            fail('Check the times: the end must be after the start.');
        }
        if (trim((string)p('note')) === '') {
            fail('Say why the time log is corrected.');
        }
        DB::update('mb_time_logs', ['time_in' => date('Y-m-d H:i:s', $in), 'time_out' => $out ? date('Y-m-d H:i:s', $out) : null, 'note' => mb_substr(trim((string)p('note')), 0, 160), 'source' => 'corrected'], 'id = :id', ['id' => $log['id']]);
        Audit::log('update', 'hr', 'time_log', (int)$log['id'], (string)DB::value('SELECT full_name FROM mb_employees WHERE id = :e', ['e' => $log['employee_id']]),
            ['page_key' => $pageKey, 'before' => ['in' => $log['time_in'], 'out' => $log['time_out']], 'after' => ['in' => date('Y-m-d H:i:s', $in), 'out' => $out ? date('Y-m-d H:i:s', $out) : null], 'reason' => p('note')]);
        return 'Time log corrected.';
    },
]);

$p = ['a' => $from . ' 00:00:00', 'b' => $to . ' 23:59:59'];
$where = 't.time_in BETWEEN :a AND :b';
if (!$sup) {
    $where .= ' AND t.employee_id = :me';
    $p['me'] = (int)($me['id'] ?? 0);
}
if ($biz) {
    $where .= ' AND t.business = :bz';
    $p['bz'] = $biz;
}
$rows = DB::all("SELECT t.*, e.full_name, e.employee_no, s.start_time, s.end_time FROM mb_time_logs t JOIN mb_employees e ON e.id = t.employee_id
                  LEFT JOIN mb_shifts s ON s.employee_id = t.employee_id AND s.shift_date = DATE(t.time_in)
                 WHERE $where ORDER BY t.time_in DESC LIMIT 300", $p);
$onDuty = DB::all("SELECT t.*, e.full_name FROM mb_time_logs t JOIN mb_employees e ON e.id = t.employee_id WHERE t.time_out IS NULL ORDER BY t.time_in");
$myOpen = $me ? DB::row('SELECT * FROM mb_time_logs WHERE employee_id = :e AND time_out IS NULL', ['e' => $me['id']]) : null;
$late = 0;
$hours = 0.0;
foreach ($rows as &$r) {
    $r['late'] = $r['start_time'] ? max(0, (int)floor((strtotime($r['time_in']) - strtotime(substr($r['time_in'], 0, 10) . ' ' . $r['start_time'])) / 60)) : 0;
    $r['hours'] = $r['time_out'] ? (strtotime($r['time_out']) - strtotime($r['time_in'])) / 3600 : null;
    $late += $r['late'] > (int)MB::setting('hr_late_grace') ? 1 : 0;
    $hours += (float)$r['hours'];
}
unset($r);
layout_start('Time Logs', ['subtitle' => count($onDuty) . ' on duty now', 'actions' => page_btn('hr.schedule', [], 'Schedule', 'btn-outline-secondary', 'calendar-week')]);
?>
<div class="row g-3 mb-3">
  <div class="col-lg-5"><div class="card h-100"><div class="card-header"><i class="bi bi-clock"></i> Time clock <span class="ms-auto big-clock" data-clock><?= h(date('g:i A', MB::ts())) ?></span></div><div class="card-body">
    <?php if ($me): ?>
      <p class="mb-2"><strong><?= h($me['full_name']) ?></strong> <span class="small text-muted"><?= h($me['employee_no']) ?></span></p>
      <?php if ($myOpen): ?><p class="small text-muted">On duty since <?= h(date('g:i A', strtotime($myOpen['time_in']))) ?> (<span data-since="<?= ms($myOpen['time_in']) ?>"></span>)</p>
        <?= act_btn('out', 'Clock out', ['log' => $myOpen['id']], 'btn-primary btn-lg', 'box-arrow-right', 'Clock out now?') ?>
      <?php else: ?><?= act_btn('in', 'Clock in', ['employee_id' => $me['id']], 'btn-primary btn-lg', 'box-arrow-in-right') ?><?php endif; ?>
    <?php endif; ?>
    <?php if ($sup): ?>
      <form method="post" class="row g-2 mt-2"><?= csrf_field() ?><input type="hidden" name="act" value="in">
        <div class="col-7"><select class="form-select form-select-sm" name="employee_id" required><?= options(['' => 'Clock in someone'] + DB::pairs("SELECT id, full_name FROM mb_employees WHERE status = 'active' AND id NOT IN (SELECT employee_id FROM mb_time_logs WHERE time_out IS NULL) ORDER BY full_name")) ?></select></div>
        <div class="col-5"><select class="form-select form-select-sm" name="business"><?= options(['' => 'As scheduled'] + MB::bizOptions()) ?></select></div>
        <div class="col-12"><button class="btn btn-sm btn-outline-primary">Clock in</button></div></form>
    <?php elseif (!$me): ?><p class="small text-muted mb-0">Your user is not linked to an employee. Ask a manager to link it in Employees.</p><?php endif; ?>
  </div></div></div>
  <div class="col-lg-7"><div class="card h-100"><div class="card-header"><i class="bi bi-people"></i> On duty now</div><ul class="list-tight">
    <?php foreach ($onDuty as $o): ?><li><span><?= h($o['full_name']) ?> <?= $o['business'] ? MB::bizLabel($o['business']) : '' ?><span class="sub">since <?= h(date('M j g:i A', strtotime($o['time_in']))) ?></span></span>
      <span class="d-flex align-items-center gap-2"><span class="mono small" data-since="<?= ms($o['time_in']) ?>"></span><?php if ($sup): ?><?= act_btn('out', 'Out', ['log' => $o['id']], 'btn-outline-secondary', '', 'Clock out ' . $o['full_name'] . ' now?') ?><?php endif; ?></span></li><?php endforeach; ?>
  </ul><?php if (!$onDuty): ?><?= empty_state('Nobody is clocked in.', 'clock') ?><?php endif; ?></div></div>
</div>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <?php if (count(MB::bizOptions()) > 1): ?><select class="form-select form-select-sm" name="biz"><?= options(['' => 'All businesses'] + MB::bizOptions(), (string)$biz) ?></select><?php endif; ?>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>"><button class="btn btn-sm btn-outline-secondary">Show</button>
  <span class="grow"></span><span class="small text-muted"><?= number_format($hours, 1) ?> hours, <?= $late ?> late arrival<?= $late === 1 ? '' : 's' ?></span></form>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover align-middle">
  <thead><tr><th>Employee</th><th>Day</th><th>Shift</th><th>In</th><th>Out</th><th class="text-end">Hours</th><th>Late</th><th>Note</th><?php if ($sup): ?><th></th><?php endif; ?></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><?= h($r['full_name']) ?> <?= $r['business'] ? MB::bizLabel($r['business']) : '' ?></td><td class="text-nowrap"><?= h(date('D M j', strtotime($r['time_in']))) ?></td>
    <td class="small text-nowrap"><?= $r['start_time'] ? h(date('g:i', strtotime($r['start_time'])) . '-' . date('g:i A', strtotime($r['end_time']))) : '<span class="muted">not scheduled</span>' ?></td>
    <td class="text-nowrap"><?= h(date('g:i A', strtotime($r['time_in']))) ?></td><td class="text-nowrap"><?= $r['time_out'] ? h(date('g:i A', strtotime($r['time_out']))) : MB::status('active', true) ?></td>
    <td class="num"><?= $r['hours'] !== null ? number_format($r['hours'], 2) : '' ?></td>
    <td class="<?= $r['late'] > (int)MB::setting('hr_late_grace') ? 'text-danger' : 'muted' ?>"><?= $r['late'] > 0 ? (int)$r['late'] . ' min' : '' ?></td>
    <td class="small"><?= h($r['note'] ?? '') ?><?= $r['source'] === 'corrected' ? ' <span class="muted">(corrected)</span>' : '' ?></td>
    <?php if ($sup): ?><td class="text-end"><button class="btn btn-sm btn-link" type="button" data-bs-toggle="collapse" data-bs-target="#fx<?= (int)$r['id'] ?>">Correct</button></td><?php endif; ?></tr>
    <?php if ($sup): ?><tr class="collapse" id="fx<?= (int)$r['id'] ?>"><td colspan="9"><form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="act" value="fix"><input type="hidden" name="log" value="<?= (int)$r['id'] ?>">
      <div class="col-md-3"><label class="form-label small">In</label><input class="form-control form-control-sm" type="datetime-local" name="time_in" value="<?= h(str_replace(' ', 'T', substr($r['time_in'], 0, 16))) ?>"></div>
      <div class="col-md-3"><label class="form-label small">Out</label><input class="form-control form-control-sm" type="datetime-local" name="time_out" value="<?= $r['time_out'] ? h(str_replace(' ', 'T', substr($r['time_out'], 0, 16))) : '' ?>"></div>
      <div class="col-md-4"><label class="form-label small">Reason</label><input class="form-control form-control-sm" name="note" required placeholder="Forgot to clock out"></div>
      <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Save</button></div></form></td></tr><?php endif; ?>
  <?php endforeach; ?></tbody></table></div><?php if (!$rows): ?><?= empty_state('No time logs in these dates.', 'clock-history') ?><?php endif; ?></div>
<?php
layout_end();
