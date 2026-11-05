<?php
declare(strict_types=1);

/** Vehicles: plate, class, owner, make and preferences; the wash history of each car. */
MB::requireBiz('cw');
$pageKey = 'cw.vehicles';
$id = gint('id');
$q = trim((string)g('q'));
$classOpts = DB::pairs('SELECT id, name FROM cw_vehicle_classes ORDER BY sort_order, id');

$def = [
    'id' => 'vehicles', 'table' => 'cw_vehicles', 'title' => 'Vehicles', 'icon' => 'car-front', 'noun' => 'vehicle', 'page' => $pageKey, 'order' => 'plate_no', 'label_field' => 'plate_no', 'limit' => 300,
    'fields' => [
        'plate_no' => ['label' => 'Plate no.', 'required' => true, 'max' => 16, 'unique' => true, 'upper' => true, 'render' => fn($v, $r) => '<a class="plate" href="' . h(url($pageKey, ['id' => $r['id']])) . '">' . h($v) . '</a>'],
        'vehicle_class_id' => ['label' => 'Class', 'type' => 'select', 'options' => $classOpts, 'required' => true],
        'customer_id' => ['label' => 'Owner', 'type' => 'select', 'options' => MB::customerOptions(), 'blank' => 'Not known', 'col' => 'col-12'],
        'brand' => ['label' => 'Make', 'max' => 40, 'col' => 'col-sm-4'],
        'model' => ['label' => 'Model', 'max' => 40, 'col' => 'col-sm-4'],
        'color' => ['label' => 'Color', 'max' => 30, 'col' => 'col-sm-4'],
        'year' => ['label' => 'Year', 'type' => 'int', 'list' => false, 'nullable' => true],
        'preferences' => ['label' => 'Preferences', 'max' => 160, 'list' => false, 'placeholder' => 'No tire black, unscented'],
        'photo' => ['label' => 'Photo', 'type' => 'image', 'folder' => 'vehicles', 'list' => false],
        'is_active' => ['label' => 'Active', 'type' => 'check', 'default' => 1, 'list' => false],
    ],
    'validate' => function (array $d) {
        $d['plate_no'] = strtoupper(preg_replace('/\s+/', ' ', (string)$d['plate_no']));
        if (!preg_match('/^[A-Z0-9 \-]{2,16}$/', $d['plate_no'])) {
            fail('The plate number takes letters, numbers, spaces and dashes.');
        }
        if ($d['year'] && ((int)$d['year'] < 1950 || (int)$d['year'] > (int)date('Y') + 1)) {
            fail('Check the year.');
        }
        return $d;
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cw_jobs WHERE vehicle_id = :v', ['v' => $r['id']]) ? 'it has wash history' : true,
];
if ($q !== '') {
    $def['where'] = '(plate_no LIKE :q OR brand LIKE :q2 OR model LIKE :q3 OR customer_id IN (SELECT id FROM customers WHERE name LIKE :q4))';
    $def['params'] = ['q' => "%$q%", 'q2' => "%$q%", 'q3' => "%$q%", 'q4' => "%$q%"];
}
$def['fields']['customer_id']['render'] = fn($v) => $v ? h(MB::customerName((int)$v)) : '<span class="muted">Not known</span>';
$def['fields']['visits'] = ['label' => 'Washes', 'type' => 'int', 'readonly' => true, 'form_hidden' => true,
    'render' => fn($v, $r) => (string)(int)DB::value("SELECT COUNT(*) FROM cw_jobs WHERE vehicle_id = :v AND status = 'released'", ['v' => $r['id']])];
crud_handle($def);

if ($id) {
    $v = DB::row('SELECT v.*, c.name AS class_name, cu.name AS owner FROM cw_vehicles v JOIN cw_vehicle_classes c ON c.id = v.vehicle_class_id LEFT JOIN customers cu ON cu.id = v.customer_id WHERE v.id = :id', ['id' => $id]);
    if (!$v) {
        redirect(url($pageKey));
    }
    $jobs = DB::all("SELECT j.*, (SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM cw_job_services WHERE job_id = j.id AND is_void = 0) AS services FROM cw_jobs j WHERE j.vehicle_id = :v ORDER BY j.id DESC LIMIT 50", ['v' => $id]);
    layout_start($v['plate_no'], ['subtitle' => trim($v['brand'] . ' ' . $v['model'] . ' ' . $v['color']) . ', ' . $v['class_name'],
        'actions' => page_btn('cw.jobs', ['a' => 'new', 'plate' => $v['plate_no']], 'New job', 'btn-primary', 'plus-lg') . ' ' . btn_link(url($pageKey), 'All vehicles', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="row g-3"><div class="col-lg-4"><div class="card"><div class="card-body">
      <div class="plate plate-lg mb-3"><?= h($v['plate_no']) ?></div>
      <?php if ($v['photo']): ?><img class="img-fluid rounded mb-3" src="<?= h(url('file.upload', ['f' => $v['photo']])) ?>" alt="Vehicle photo"><?php endif; ?>
      <dl class="dl"><?= dl_row('Owner', $v['customer_id'] ? safe_link('crm.customers', ['a' => 'view', 'id' => $v['customer_id']], $v['owner']) : 'Not known') ?><?= dl_row('Class', h($v['class_name'])) ?>
        <?= dl_row('Make / model', h(trim($v['brand'] . ' ' . $v['model']) ?: '-')) ?><?= dl_row('Color', h($v['color'] ?? '-')) ?><?= dl_row('Year', h((string)($v['year'] ?? '-'))) ?>
        <?php if ($v['preferences']): ?><?= dl_row('Preferences', '<span class="text-warning">' . h($v['preferences']) . '</span>') ?><?php endif; ?></dl></div></div></div>
      <div class="col-lg-8"><div class="card"><div class="card-header"><i class="bi bi-clock-history"></i> Wash history</div><div class="table-responsive"><table class="table table-sm table-hover">
        <thead><tr><th>Job</th><th>Date</th><th>Services</th><th>Status</th><th class="text-end">Total</th></tr></thead><tbody>
        <?php foreach ($jobs as $j): ?><tr><td><a class="ref" href="<?= h(url('cw.jobs', ['a' => 'view', 'id' => $j['id']])) ?>"><?= h($j['job_no']) ?></a></td><td class="text-nowrap"><?= h(fdate($j['arrived_at'])) ?></td>
          <td class="small"><?= h($j['services'] ?? '') ?></td><td><?= MB::status($j['status']) ?></td><td class="num"><?= h(money($j['total'])) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php if (!$jobs): ?><?= empty_state('No washes yet.', 'droplet') ?><?php endif; ?></div></div></div>
    <?php
    layout_end();
    exit;
}

layout_start('Vehicles', ['actions' => page_btn('cw.jobs', ['a' => 'new'], 'New job', 'btn-primary', 'plus-lg')]);
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>"><input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Plate, make or owner"><button class="btn btn-sm btn-outline-secondary">Find</button></form>
<?php
echo crud_render($def);
layout_end();
