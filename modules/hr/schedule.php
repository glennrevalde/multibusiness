<?php
declare(strict_types=1);

/** Shift Schedule: the week's shifts by employee and business; copy a week forward; time logs are compared with it. */
$pageKey = 'hr.schedule';
$biz = MB::bizFilter();
$week = gdate('week', today());
$mon = date('Y-m-d', strtotime($week . ' -' . ((int)date('N', strtotime($week)) - 1) . ' days'));
$days = [];
for ($i = 0; $i < 7; $i++) {
    $days[] = date('Y-m-d', strtotime($mon . " +$i days"));
}

ops_actions([
    'add' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $b = (string)p('business');
        MB::requireBiz($b);
        $emp = pint('employee_id');
        $d = (string)p('shift_date');
        $s = (string)p('start_time');
        $e = (string)p('end_time');
        if (!$emp || !valid_date($d) || !$s || !$e) {
            fail('Choose the employee, the day and the times.');
        }
        if (strtotime("2000-01-01 $e") <= strtotime("2000-01-01 $s")) {
            fail('The shift must end after it starts (split an overnight shift in two).');
        }
        $clash = DB::value('SELECT COUNT(*) FROM mb_shifts WHERE employee_id = :e AND shift_date = :d AND start_time < :b AND end_time > :a', ['e' => $emp, 'd' => $d, 'a' => $s, 'b' => $e]);
        if ($clash) {
            fail('That employee already has a shift at that time.');
        }
        $repeat = max(1, min(7, pint('repeat') ?: 1));
        for ($i = 0; $i < $repeat; $i++) {
            $day = date('Y-m-d', strtotime($d . " +$i days"));
            if (!DB::value('SELECT COUNT(*) FROM mb_shifts WHERE employee_id = :e AND shift_date = :d AND start_time < :b AND end_time > :a', ['e' => $emp, 'd' => $day, 'a' => $s, 'b' => $e])) {
                DB::insert('mb_shifts', ['employee_id' => $emp, 'business' => $b, 'branch_id' => MB::defaultBranch(), 'shift_date' => $day, 'start_time' => $s, 'end_time' => $e,
                    'role_note' => mb_substr(trim((string)p('role_note')), 0, 60) ?: null, 'created_by' => Auth::id()]);
            }
        }
        return 'Shift added.';
    },
    'del' => function () use ($pageKey) {
        Access::require($pageKey, 'delete');
        DB::run('DELETE FROM mb_shifts WHERE id = :id', ['id' => pint('shift')]);
        return 'Shift removed.';
    },
    'copy' => function () use ($pageKey, $mon) {
        Access::require($pageKey, 'create');
        $prev = date('Y-m-d', strtotime($mon . ' -7 days'));
        $n = 0;
        foreach (DB::all('SELECT * FROM mb_shifts WHERE shift_date BETWEEN :a AND :b', ['a' => $prev, 'b' => date('Y-m-d', strtotime($prev . ' +6 days'))]) as $s) {
            $d = date('Y-m-d', strtotime($s['shift_date'] . ' +7 days'));
            if (!MB::can($s['business'])) {
                continue;
            }
            if (!DB::value('SELECT COUNT(*) FROM mb_shifts WHERE employee_id = :e AND shift_date = :d AND start_time < :b AND end_time > :a', ['e' => $s['employee_id'], 'd' => $d, 'a' => $s['start_time'], 'b' => $s['end_time']])) {
                DB::insert('mb_shifts', ['employee_id' => $s['employee_id'], 'business' => $s['business'], 'branch_id' => $s['branch_id'], 'shift_date' => $d, 'start_time' => $s['start_time'],
                    'end_time' => $s['end_time'], 'role_note' => $s['role_note'], 'created_by' => Auth::id()]);
                $n++;
            }
        }
        return $n ? "$n shifts copied from last week." : 'Nothing to copy (last week is empty or already copied).';
    },
]);

$p = [];
$cond = MB::bizCond('a.business', $p);
$emps = DB::all("SELECT DISTINCT e.id, e.full_name, e.position FROM mb_employees e JOIN mb_employee_assignments a ON a.employee_id = e.id WHERE e.status = 'active' AND $cond" . ($biz ? ' AND a.business = :bz' : '') . ' ORDER BY e.full_name', $p + ($biz ? ['bz' => $biz] : []));
$shifts = [];
$p2 = ['a' => $days[0], 'b' => $days[6]];
foreach (DB::all('SELECT * FROM mb_shifts s WHERE shift_date BETWEEN :a AND :b AND ' . MB::bizCond('s.business', $p2) . ' ORDER BY start_time', $p2) as $s) {
    $shifts[$s['employee_id']][$s['shift_date']][] = $s;
}
$hours = [];
foreach ($shifts as $eid => $byDay) {
    foreach ($byDay as $list) {
        foreach ($list as $s) {
            $hours[$eid] = ($hours[$eid] ?? 0) + (strtotime('2000-01-01 ' . $s['end_time']) - strtotime('2000-01-01 ' . $s['start_time'])) / 3600;
        }
    }
}
$canAdd = Access::can($pageKey, 'create');
layout_start('Shift Schedule', ['subtitle' => 'Week of ' . date('M j', strtotime($mon)) . ' to ' . date('M j, Y', strtotime($days[6])),
    'actions' => ($canAdd ? act_btn('copy', 'Copy last week', [], 'btn-outline-secondary', 'files', 'Copy last week\'s shifts into this week?') : '') . ' ' . page_btn('hr.attendance', [], 'Time logs', 'btn-outline-secondary', 'clock')]);
?>
<div class="toolbar">
  <div class="seg"><a href="<?= h(current_url(['week' => date('Y-m-d', strtotime($mon . ' -7 days'))])) ?>" aria-label="Previous week"><i class="bi bi-chevron-left"></i></a><a href="<?= h(current_url(['week' => today()])) ?>">This week</a><a href="<?= h(current_url(['week' => date('Y-m-d', strtotime($mon . ' +7 days'))])) ?>" aria-label="Next week"><i class="bi bi-chevron-right"></i></a></div>
  <?= biz_seg($biz) ?>
</div>
<div class="card"><div class="table-responsive"><table class="table sched align-middle mb-0">
  <thead><tr><th>Employee</th><?php foreach ($days as $d): ?><th class="<?= $d === today() ? 'is-today' : '' ?>"><?= h(date('D', strtotime($d))) ?><span><?= h(date('M j', strtotime($d))) ?></span></th><?php endforeach; ?><th class="text-end">Hours</th></tr></thead><tbody>
  <?php foreach ($emps as $e): ?><tr><td><strong><?= h($e['full_name']) ?></strong><div class="small text-muted"><?= h($e['position'] ?? '') ?></div></td>
    <?php foreach ($days as $d): ?><td class="<?= $d === today() ? 'is-today' : '' ?>">
      <?php foreach ($shifts[$e['id']][$d] ?? [] as $s): ?><div class="shift s-<?= h($s['business']) ?>" title="<?= h(MB::name($s['business']) . ($s['role_note'] ? ': ' . $s['role_note'] : '')) ?>"><?= h(date('g:ia', strtotime($s['start_time'])) . '-' . date('g:ia', strtotime($s['end_time']))) ?>
        <?php if (Access::can($pageKey, 'delete')): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="act" value="del"><input type="hidden" name="shift" value="<?= (int)$s['id'] ?>"><button class="x" aria-label="Remove shift" data-confirm="Remove this shift?">&times;</button></form><?php endif; ?></div><?php endforeach; ?>
      <?php if ($canAdd): ?><button type="button" class="add-shift" data-bs-toggle="modal" data-bs-target="#shiftModal" data-emp="<?= (int)$e['id'] ?>" data-day="<?= h($d) ?>" aria-label="Add shift"><i class="bi bi-plus"></i></button><?php endif; ?></td><?php endforeach; ?>
    <td class="num"><?= isset($hours[$e['id']]) ? number_format($hours[$e['id']], 1) : '' ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$emps): ?><?= empty_state('No active employees in these businesses.', 'people') ?><?php endif; ?></div>
<div class="legend mt-2"><?php foreach (MB::bizOptions() as $c => $n): ?><span><i style="background:var(--<?= h($c) ?>)"></i><?= h($n) ?></span><?php endforeach; ?></div>
<?php if ($canAdd): ?>
<div class="modal fade" id="shiftModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="add">
  <div class="modal-header"><h5 class="modal-title">Add shift</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><label class="form-label">Employee</label><select class="form-select" name="employee_id" id="shEmp" data-no-combo><?= options(array_column($emps, 'full_name', 'id')) ?></select></div>
    <div class="col-6"><label class="form-label">Day</label><input class="form-control" type="date" name="shift_date" id="shDay" required></div>
    <div class="col-6"><label class="form-label">Business</label><select class="form-select" name="business"><?= options(MB::bizOptions(), $biz ?? '') ?></select></div>
    <div class="col-6"><label class="form-label">From</label><input class="form-control" type="time" name="start_time" value="07:00" required></div>
    <div class="col-6"><label class="form-label">To</label><input class="form-control" type="time" name="end_time" value="15:00" required></div>
    <div class="col-6"><label class="form-label">Repeat for</label><select class="form-select" name="repeat"><?= options([1 => 'This day only', 5 => '5 days', 6 => '6 days', 7 => '7 days']) ?></select></div>
    <div class="col-6"><label class="form-label">Role</label><input class="form-control" name="role_note" placeholder="Bar, front desk" maxlength="60"></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Add shift</button></div></form></div></div></div>
<script>
mbReady(function () {
  const m = document.getElementById('shiftModal');
  m.addEventListener('show.bs.modal', (e) => {
    const b = e.relatedTarget; if (!b) return;
    document.getElementById('shEmp').value = b.dataset.emp; document.getElementById('shDay').value = b.dataset.day;
  });
});
</script>
<?php endif; ?>
<?php
layout_end();
