<?php
declare(strict_types=1);

/**
 * Courts & Rates: the courts, their hourly rates by day and time (peak, off-peak, weekend, holiday, member), closures for
 * maintenance or events, and the holiday calendar the holiday rate follows.
 */
MB::requireBiz('pb');
$pageKey = 'pb.courts';
$tab = (string)g('tab', 'courts');
$courtOpts = DB::pairs("SELECT id, CONCAT(code, ' ', name) FROM pb_courts ORDER BY sort_order, code");

$courts = [
    'id' => 'courts', 'table' => 'pb_courts', 'title' => 'Courts', 'icon' => 'grid-3x3', 'noun' => 'court', 'page' => $pageKey, 'order' => 'sort_order, code',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 12, 'unique' => true, 'upper' => true, 'col' => 'col-sm-3'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 60, 'col' => 'col-sm-5'],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'list' => false, 'col' => 'col-sm-4', 'default' => 0],
        'setting' => ['label' => 'Setting', 'type' => 'select', 'options' => ['indoor' => 'Indoor', 'outdoor' => 'Outdoor'], 'required' => true],
        'location' => ['label' => 'Location', 'max' => 80],
        'surface' => ['label' => 'Surface', 'max' => 40],
        'capacity' => ['label' => 'Players', 'type' => 'int', 'default' => 4, 'min' => 2],
        'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['active' => 'Open for booking', 'maintenance' => 'Under maintenance', 'inactive' => 'Not in use'], 'required' => true, 'default' => 'active',
            'render' => fn($v) => MB::status($v === 'active' ? 'available' : $v)],
        'facilities' => ['label' => 'Facilities', 'max' => 255, 'list' => false, 'placeholder' => 'Lights, benches, ball machine'],
        'description' => ['label' => 'Description', 'type' => 'textarea', 'list' => false],
        'photo' => ['label' => 'Photo', 'type' => 'image', 'folder' => 'courts'],
    ],
    'validate' => function (array $d, ?int $id) {
        if ($id && $d['status'] !== 'active') {
            $n = (int)DB::value("SELECT COUNT(*) FROM pb_reservations WHERE court_id = :c AND status IN ('confirmed','held','pending_payment') AND starts_at > :n", ['c' => $id, 'n' => MB::now()]);
            if ($n && $d['status'] === 'inactive') {
                fail("This court has $n upcoming booking" . ($n === 1 ? '' : 's') . '. Move them to another court first.');
            }
        }
        return $d;
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM pb_reservations WHERE court_id = :c', ['c' => $r['id']]) ? 'it has bookings; set it to Not in use instead' : true,
];
$rates = [
    'id' => 'rates', 'table' => 'pb_court_rates', 'title' => 'Hourly rates', 'icon' => 'tags', 'noun' => 'rate', 'page' => $pageKey,
    'order' => 'court_id, is_holiday, priority DESC, start_time',
    'intro' => 'The rate that covers each 30-minute slot is used: holiday rates on holidays, otherwise the highest priority rate whose days and times match. A booking that crosses peak hours is priced slot by slot.',
    'fields' => [
        'court_id' => ['label' => 'Court', 'type' => 'select', 'options' => $courtOpts, 'blank' => 'All courts', 'render' => fn($v) => h($v ? ($courtOpts[$v] ?? '') : 'All courts')],
        'name' => ['label' => 'Rate name', 'required' => true, 'max' => 40, 'placeholder' => 'Peak'],
        'days' => ['label' => 'Days', 'type' => 'days', 'default' => '1,2,3,4,5,6,7'],
        'start_time' => ['label' => 'From', 'type' => 'time', 'required' => true, 'col' => 'col-sm-3'],
        'end_time' => ['label' => 'To', 'type' => 'time', 'required' => true, 'col' => 'col-sm-3'],
        'hourly_rate' => ['label' => 'Per hour', 'type' => 'money', 'required' => true, 'min' => 0, 'col' => 'col-sm-3'],
        'member_rate' => ['label' => 'Member per hour', 'short' => 'Member', 'type' => 'money', 'nullable' => true, 'col' => 'col-sm-3', 'help' => 'Empty: the plan discount applies'],
        'is_holiday' => ['label' => 'Holiday rate', 'type' => 'check'],
        'priority' => ['label' => 'Priority', 'type' => 'int', 'default' => 0, 'list' => false, 'help' => 'Higher wins when two rates overlap'],
        'effective_from' => ['label' => 'Effective from', 'type' => 'date', 'list' => false],
        'effective_to' => ['label' => 'Until', 'type' => 'date', 'list' => false],
        'is_active' => ['label' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'validate' => function (array $d) {
        if ($d['end_time'] <= $d['start_time']) {
            fail('The rate must end after it starts.');
        }
        if ($d['days'] === '' && !$d['is_holiday']) {
            fail('Choose the days the rate applies to.');
        }
        return $d;
    },
];
$closures = [
    'id' => 'closures', 'table' => 'pb_court_closures', 'title' => 'Closures and blocked times', 'icon' => 'cone-striped', 'noun' => 'closure', 'page' => $pageKey,
    'where' => 'ends_at > :since', 'params' => ['since' => date('Y-m-d H:i:s', MB::ts() - 7 * 86400)], 'order' => 'starts_at',
    'fields' => [
        'court_id' => ['label' => 'Court', 'type' => 'select', 'options' => $courtOpts, 'blank' => 'All courts', 'render' => fn($v) => h($v ? ($courtOpts[$v] ?? '') : 'All courts')],
        'kind' => ['label' => 'Kind', 'type' => 'select', 'required' => true, 'options' => ['maintenance' => 'Maintenance', 'tournament' => 'Tournament', 'event' => 'Private event', 'weather' => 'Weather', 'other' => 'Other']],
        'starts_at' => ['label' => 'From', 'type' => 'datetime', 'required' => true],
        'ends_at' => ['label' => 'Until', 'type' => 'datetime', 'required' => true],
        'reason' => ['label' => 'Reason', 'max' => 160, 'col' => 'col-12'],
    ],
    'validate' => function (array $d, ?int $id) {
        if ($d['ends_at'] <= $d['starts_at']) {
            fail('The closure must end after it starts.');
        }
        $p = ['a' => $d['starts_at'], 'b' => $d['ends_at']];
        $w = '';
        if ($d['court_id']) {
            $w = ' AND court_id = :c';
            $p['c'] = $d['court_id'];
        }
        $refs = DB::column("SELECT ref_no FROM pb_reservations WHERE status IN ('confirmed','held','pending_payment','checked_in','in_progress') AND starts_at < :b AND ends_at > :a$w ORDER BY starts_at LIMIT 8", $p);
        if ($refs) {
            fail('These bookings fall in that time: ' . implode(', ', $refs) . '. Reschedule or cancel them first.');
        }
        $d['created_by'] = Auth::id();
        return $d;
    },
];

if (is_post() && p('act') === 'holiday_add') {
    ops_actions(['holiday_add' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $d = (string)p('holiday_date');
        if (!strtotime($d) || trim((string)p('name')) === '') {
            fail('Enter the date and the name of the holiday.');
        }
        DB::run('INSERT INTO pb_holidays (holiday_date, name) VALUES (:d, :n) ON DUPLICATE KEY UPDATE name = VALUES(name)', ['d' => date('Y-m-d', strtotime($d)), 'n' => mb_substr(trim((string)p('name')), 0, 80)]);
        Audit::log('create', 'pb', 'pb_holidays', 0, $d . ' ' . p('name'), ['page_key' => $pageKey]);
        return 'Holiday saved. The holiday rate applies on that day.';
    }]);
}
if (is_post() && p('act') === 'holiday_del') {
    ops_actions(['holiday_del' => function () use ($pageKey) {
        Access::require($pageKey, 'delete');
        DB::run('DELETE FROM pb_holidays WHERE holiday_date = :d', ['d' => (string)p('holiday_date')]);
        Audit::log('delete', 'pb', 'pb_holidays', 0, (string)p('holiday_date'), ['page_key' => $pageKey]);
        return 'Holiday removed.';
    }]);
}
crud_handle($courts, $rates, $closures);

layout_start('Courts & Rates', ['subtitle' => count($courtOpts) . ' courts', 'actions' => page_btn('pb.calendar', [], 'Calendar', 'btn-outline-secondary', 'calendar3')]);
echo ops_tabs(['courts' => 'Courts', 'rates' => 'Rates', 'closures' => 'Closures', 'holidays' => 'Holidays'], $tab);
if ($tab === 'rates') {
    echo crud_render($rates);
} elseif ($tab === 'closures') {
    echo crud_render($closures);
} elseif ($tab === 'holidays') {
    $hol = DB::all('SELECT * FROM pb_holidays WHERE holiday_date >= :d ORDER BY holiday_date', ['d' => date('Y-01-01', MB::ts())]);
    ?>
    <div class="row g-3"><div class="col-lg-7"><div class="card"><div class="card-header"><i class="bi bi-calendar-heart"></i> Holidays this year and later</div>
      <ul class="list-tight"><?php foreach ($hol as $x): ?><li><span><strong><?= h(date('D, M j, Y', strtotime($x['holiday_date']))) ?></strong><span class="sub"><?= h($x['name']) ?></span></span>
        <?php if (Access::can($pageKey, 'delete')): ?><?= act_btn('holiday_del', 'Remove', ['holiday_date' => $x['holiday_date']], 'btn-link text-danger', '', 'Remove this holiday?') ?><?php endif; ?></li><?php endforeach; ?></ul>
      <?php if (!$hol): ?><?= empty_state('No holidays entered.', 'calendar') ?><?php endif; ?></div></div>
    <?php if (Access::can($pageKey, 'create')): ?><div class="col-lg-5"><div class="card"><div class="card-header"><i class="bi bi-plus-lg"></i> Add a holiday</div><div class="card-body">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="holiday_add">
        <label class="form-label">Date</label><input class="form-control mb-2" type="date" name="holiday_date" required>
        <label class="form-label">Name</label><input class="form-control mb-3" name="name" maxlength="80" placeholder="Rizal Day" required>
        <button class="btn btn-primary">Save holiday</button></form></div></div></div><?php endif; ?></div>
    <?php
} else {
    echo crud_render($courts);
}
layout_end();
