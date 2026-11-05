<?php
declare(strict_types=1);

/**
 * Employees: the staff of the three businesses (cashiers, court attendants, wash attendants, baristas, riders), the
 * businesses each one works in, the system user they sign in as, and their commission rate. Payroll itself stays in
 * the accounting books (Payroll checks, Other Names).
 */
$pageKey = 'hr.employees';
$userOpts = DB::pairs("SELECT id, CONCAT(full_name, ' (', username, ')') FROM users WHERE status = 'active' ORDER BY full_name");
$bizOpts = array_map(fn($b) => $b['name'], MB::businesses());
$assign = null;

$def = [
    'id' => 'employees', 'table' => 'mb_employees', 'title' => 'Employees', 'icon' => 'person-vcard', 'noun' => 'employee', 'page' => $pageKey, 'order' => "status = 'active' DESC, full_name", 'label_field' => 'full_name',
    'fields' => [
        'employee_no' => ['label' => 'Employee no.', 'short' => 'No.', 'required' => true, 'max' => 20, 'unique' => true, 'upper' => true, 'col' => 'col-sm-4', 'render' => fn($v) => '<span class="ref">' . h($v) . '</span>'],
        'full_name' => ['label' => 'Full name', 'short' => 'Name', 'required' => true, 'max' => 120, 'col' => 'col-sm-8'],
        'position' => ['label' => 'Position', 'max' => 60, 'placeholder' => 'Wash attendant'],
        'employment' => ['label' => 'Employment', 'type' => 'select', 'options' => ['regular' => 'Regular', 'probation' => 'Probationary', 'part_time' => 'Part-time', 'contract' => 'Contractual'], 'default' => 'regular', 'list' => false],
        'businesses' => ['label' => 'Works in', 'type' => 'multi', 'options' => $bizOpts, 'render' => fn($v, $r) => implode(' ', array_map(fn($b) => MB::bizLabel($b), DB::column('SELECT business FROM mb_employee_assignments WHERE employee_id = :e', ['e' => $r['id']])))],
        'phone' => ['label' => 'Mobile', 'max' => 40],
        'email' => ['label' => 'Email', 'max' => 120, 'list' => false],
        'hired_on' => ['label' => 'Hired on', 'type' => 'date', 'list' => false],
        'user_id' => ['label' => 'Signs in as', 'type' => 'select', 'options' => $userOpts, 'blank' => 'No system user', 'render' => fn($v) => $v ? h(DB::value('SELECT username FROM users WHERE id = :i', ['i' => $v])) : '<span class="muted">none</span>'],
        'is_rider' => ['label' => 'Delivery rider', 'short' => 'Rider', 'type' => 'check', 'list' => false],
        'commission_pct' => ['label' => 'Commission % (carwash jobs)', 'short' => 'Comm. %', 'type' => 'decimal', 'min' => 0, 'list' => false],
        'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'default' => 'active', 'options' => ['active' => 'Active', 'on_leave' => 'On leave', 'resigned' => 'Resigned'], 'render' => fn($v) => MB::status($v)],
        'notes' => ['label' => 'Notes', 'type' => 'textarea', 'list' => false],
    ],
    'validate' => function (array $d, ?int $id) use (&$assign) {
        $assign = array_filter(explode(',', (string)$d['businesses']), fn($b) => isset(MB::businesses()[$b]));
        unset($d['businesses']);
        if (!$assign) {
            fail('Choose at least one business the employee works in.');
        }
        if ($d['email'] && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            fail('Check the email address.');
        }
        if ($d['user_id'] && DB::value('SELECT id FROM mb_employees WHERE user_id = :u AND id <> :i', ['u' => $d['user_id'], 'i' => (int)$id])) {
            fail('That user already belongs to another employee.');
        }
        if ((float)$d['commission_pct'] > 50) {
            fail('Check the commission rate.');
        }
        return $d;
    },
    'after' => function (int $id) use (&$assign) {
        DB::run('DELETE FROM mb_employee_assignments WHERE employee_id = :e', ['e' => $id]);
        foreach ($assign as $b) {
            DB::insert('mb_employee_assignments', ['employee_id' => $id, 'business' => $b, 'branch_id' => MB::defaultBranch()]);
        }
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM mb_time_logs WHERE employee_id = :e', ['e' => $r['id']]) || DB::value('SELECT COUNT(*) FROM cw_job_staff WHERE employee_id = :e', ['e' => $r['id']]) ? 'it has work records; set it Resigned instead' : true,
];
crud_handle($def);
$rows = DB::all("SELECT e.*, (SELECT GROUP_CONCAT(business) FROM mb_employee_assignments WHERE employee_id = e.id) AS businesses FROM mb_employees e ORDER BY e.status = 'active' DESC, e.full_name");
$biz = MB::bizFilter();
if ($biz) {
    $rows = array_values(array_filter($rows, fn($r) => in_array($biz, explode(',', (string)$r['businesses']), true)));
}
$def['rows'] = $rows;
$onDuty = (int)DB::value('SELECT COUNT(DISTINCT employee_id) FROM mb_time_logs WHERE time_out IS NULL AND time_in >= :d', ['d' => today()]);
layout_start('Employees', ['subtitle' => count($rows) . ' people, ' . $onDuty . ' on duty now',
    'actions' => page_btn('hr.schedule', [], 'Schedule', 'btn-outline-secondary', 'calendar-week') . ' ' . page_btn('hr.attendance', [], 'Time logs', 'btn-outline-secondary', 'clock')]);
echo '<div class="toolbar">' . biz_seg($biz) . '</div>';
echo crud_render($def);
layout_end();
