<?php
declare(strict_types=1);

/** Bays & Vehicle Classes: the wash and detailing bays (which classes each takes, its equipment, maintenance) and the classes prices follow. */
MB::requireBiz('cw');
$pageKey = 'cw.bays';
$tab = (string)g('tab', 'bays');
$classOpts = DB::pairs('SELECT id, name FROM cw_vehicle_classes ORDER BY sort_order, id');

$bays = [
    'id' => 'bays', 'table' => 'cw_bays', 'title' => 'Bays', 'icon' => 'columns-gap', 'noun' => 'bay', 'page' => $pageKey, 'order' => 'sort_order, code',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 12, 'unique' => true, 'upper' => true, 'col' => 'col-sm-3'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 60, 'col' => 'col-sm-6'],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'list' => false, 'col' => 'col-sm-3', 'default' => 0],
        'bay_type' => ['label' => 'Kind', 'type' => 'select', 'required' => true, 'options' => ['wash' => 'Wash bay', 'detailing' => 'Detailing bay']],
        'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'default' => 'available',
            'options' => ['available' => 'Available', 'cleaning' => 'Cleaning', 'maintenance' => 'Under maintenance', 'inactive' => 'Not in use', 'occupied' => 'Occupied (by a job)'],
            'render' => fn($v, $r) => MB::status($v, $v === 'occupied') . ($r['current_job_id'] ? ' <span class="small">' . safe_link('cw.jobs', ['a' => 'view', 'id' => $r['current_job_id']], (string)DB::value('SELECT job_no FROM cw_jobs WHERE id = :i', ['i' => $r['current_job_id']])) . '</span>' : '')],
        'vehicle_classes' => ['label' => 'Vehicle classes it takes', 'short' => 'Classes', 'type' => 'multi', 'options' => $classOpts],
        'equipment' => ['label' => 'Equipment', 'max' => 255, 'col' => 'col-12', 'list' => false],
    ],
    'validate' => function (array $d, ?int $id) {
        $b = $id ? DB::row('SELECT * FROM cw_bays WHERE id = :id', ['id' => $id]) : null;
        if ($b && $b['current_job_id'] && $d['status'] !== $b['status']) {
            fail($b['name'] . ' has a job in it. Release or move the job first.');
        }
        if ((!$b || !$b['current_job_id']) && $d['status'] === 'occupied') {
            fail('A bay becomes occupied only when a job is assigned to it.');
        }
        if ($d['vehicle_classes'] === '') {
            fail('Choose the vehicle classes this bay takes.');
        }
        $d['status_at'] = MB::now();
        return $d;
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cw_jobs WHERE bay_id = :b', ['b' => $r['id']]) ? 'jobs used it; set it to Not in use instead' : true,
    'actions' => fn($r) => $r['status'] === 'cleaning' && Access::can($pageKey, 'edit') ? act_btn('ready', 'Ready', ['bay' => $r['id']], 'btn-outline-primary', 'check2') : '',
];
$classes = [
    'id' => 'classes', 'table' => 'cw_vehicle_classes', 'title' => 'Vehicle classes', 'icon' => 'car-front', 'noun' => 'vehicle class', 'page' => $pageKey, 'order' => 'sort_order, id',
    'intro' => 'Each service has a price per class. Add the prices of a new class in Services & Prices.',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 12, 'unique' => true, 'upper' => true],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 40],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'default' => 0],
        'is_active' => ['label' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cw_vehicles WHERE vehicle_class_id = :c', ['c' => $r['id']]) ? 'vehicles are in this class' : true,
];
ops_actions(['ready' => function () use ($pageKey) {
    Access::require($pageKey, 'edit');
    CW::bayState(pint('bay'), 'available', 'Cleaned');
    return 'Bay is ready for the next car.';
}]);
crud_handle($bays, $classes);
layout_start('Bays & Vehicle Classes', ['actions' => page_btn('cw.board', [], 'Bay board', 'btn-outline-secondary', 'kanban')]);
echo ops_tabs(['bays' => 'Bays', 'classes' => 'Vehicle classes'], $tab);
echo crud_render($tab === 'classes' ? $classes : $bays);
layout_end();
