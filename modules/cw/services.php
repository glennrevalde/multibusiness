<?php
declare(strict_types=1);

/**
 * Services & Prices: washes, add-ons, detailing and packages; the price and time by vehicle class; and the standard
 * materials each service uses (per class, or one list for every class). The standard list is what a job starts with;
 * attendants record the actual use, and only the actual use leaves the stock.
 */
MB::requireBiz('cw');
$pageKey = 'cw.services';
$a = (string)g('a', 'list');
$id = (int)(p('id') ?: g('id'));
$classOpts = CW::classes();
$classes = [];
foreach ($classOpts as $cid => $cname) {
    $classes[] = ['id' => $cid, 'name' => $cname];
}
$svcOpts = DB::pairs('SELECT id, name FROM cw_services WHERE is_package = 0 ORDER BY sort_order, name');

$def = [
    'id' => 'services', 'table' => 'cw_services', 'title' => 'Services', 'icon' => 'droplet-half', 'noun' => 'service', 'page' => $pageKey, 'order' => 'is_addon, sort_order, name',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 20, 'unique' => true, 'upper' => true, 'col' => 'col-sm-4'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 80, 'col' => 'col-sm-8'],
        'category' => ['label' => 'Category', 'type' => 'select', 'required' => true, 'options' => ['wash' => 'Wash', 'add_on' => 'Add-on', 'detailing' => 'Detailing', 'package' => 'Package']],
        'est_minutes' => ['label' => 'Usual minutes', 'short' => 'Minutes', 'type' => 'int', 'min' => 0, 'default' => 30],
        'attendants' => ['label' => 'Attendants needed', 'short' => 'Staff', 'type' => 'int', 'min' => 1, 'default' => 1],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'list' => false, 'default' => 0],
        'is_addon' => ['label' => 'Add-on (sold with a wash)', 'short' => 'Add-on', 'type' => 'check'],
        'is_package' => ['label' => 'Package of other services', 'short' => 'Package', 'type' => 'check'],
        'package_items' => ['label' => 'Services in the package', 'type' => 'multi', 'options' => $svcOpts, 'list' => false, 'help' => 'Their materials are used when the package is done'],
        'description' => ['label' => 'Description', 'type' => 'textarea', 'list' => false],
        'is_active' => ['label' => 'Offered', 'short' => 'Active', 'type' => 'check', 'default' => 1],
        'prices' => ['label' => 'Prices', 'form_hidden' => true, 'readonly' => true, 'render' => function ($v, $r) {
            $p = DB::row('SELECT MIN(price) AS lo, MAX(price) AS hi, COUNT(*) AS n FROM cw_service_prices WHERE service_id = :s', ['s' => $r['id']]);
            return !(int)$p['n'] ? '<span class="text-danger small">No prices yet</span>' : '<span class="num">' . h(money($p['lo'])) . ((float)$p['hi'] > (float)$p['lo'] ? ' to ' . h(money($p['hi'])) : '') . '</span> <span class="small text-muted">' . (int)$p['n'] . ' classes</span>';
        }],
    ],
    'validate' => function (array $d) {
        if ($d['is_package'] && $d['package_items'] === '') {
            fail('Choose the services in the package.');
        }
        if (!$d['is_package']) {
            $d['package_items'] = null;
        }
        return $d;
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cw_job_services WHERE service_id = :s', ['s' => $r['id']]) ? 'jobs used it' : true,
    'actions' => fn($r) => '<a class="btn btn-sm btn-outline-primary" href="' . h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) . '"><i class="bi bi-sliders"></i> Prices and materials</a>',
];

ops_actions([
    'prices' => function () use ($id, $pageKey, $classes) {
        Access::require($pageKey, 'edit');
        DB::tx(function () use ($id, $classes) {
            foreach ($classes as $c) {
                $price = trim((string)($_POST['price'][$c['id']] ?? ''));
                $mins = trim((string)($_POST['mins'][$c['id']] ?? ''));
                if ($price === '') {
                    DB::run('DELETE FROM cw_service_prices WHERE service_id = :s AND vehicle_class_id = :c', ['s' => $id, 'c' => $c['id']]);
                    continue;
                }
                if (to_num($price) < 0) {
                    fail('A price cannot be negative.');
                }
                DB::run('INSERT INTO cw_service_prices (service_id, vehicle_class_id, price, est_minutes) VALUES (:s, :c, :p, :m)
                         ON DUPLICATE KEY UPDATE price = VALUES(price), est_minutes = VALUES(est_minutes)',
                    ['s' => $id, 'c' => $c['id'], 'p' => to_num($price), 'm' => $mins === '' ? null : (int)$mins]);
            }
        });
        Audit::log('update', 'cw', 'cw_service_prices', $id, (string)DB::value('SELECT name FROM cw_services WHERE id = :i', ['i' => $id]), ['page_key' => $pageKey, 'after' => $_POST['price'] ?? []]);
        return 'Prices saved. New jobs use them; jobs already open keep their price.';
    },
    'materials' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        $rows = [];
        foreach ((array)($_POST['m_item'] ?? []) as $k => $item) {
            $item = (int)$item;
            $qty = to_num($_POST['m_qty'][$k] ?? 0);
            if (!$item || $qty <= 0) {
                continue;
            }
            $uom = (int)($_POST['m_uom'][$k] ?? 0) ?: null;
            $cls = (int)($_POST['m_class'][$k] ?? 0) ?: null;
            $rows[] = ['service_id' => $id, 'vehicle_class_id' => $cls, 'item_id' => $item, 'qty' => $qty, 'uom_id' => $uom, 'qty_base' => StockUse::toBase($item, $qty, $uom)];
        }
        DB::tx(function () use ($id, $rows) {
            DB::run('DELETE FROM cw_service_materials WHERE service_id = :s', ['s' => $id]);
            foreach ($rows as $r) {
                DB::insert('cw_service_materials', $r);
            }
        });
        Audit::log('update', 'cw', 'cw_service_materials', $id, (string)DB::value('SELECT name FROM cw_services WHERE id = :i', ['i' => $id]), ['page_key' => $pageKey, 'after' => $rows]);
        return count($rows) . ' material line' . (count($rows) === 1 ? '' : 's') . ' saved.';
    },
]);
crud_handle($def);

if ($a === 'view') {
    $s = DB::row('SELECT * FROM cw_services WHERE id = :id', ['id' => $id]);
    if (!$s) {
        redirect(url($pageKey));
    }
    $prices = DB::all('SELECT * FROM cw_service_prices WHERE service_id = :s', ['s' => $id]);
    $pBy = array_column($prices, null, 'vehicle_class_id');
    $mats = DB::all('SELECT * FROM cw_service_materials WHERE service_id = :s ORDER BY vehicle_class_id IS NULL DESC, vehicle_class_id, id', ['s' => $id]);
    $items = StockUse::itemOptions('cw');
    $units = [];
    foreach (array_keys($items) as $iid) {
        $units[$iid] = StockUse::units((int)$iid);
    }
    $costs = [];
    foreach ($mats as $m) {
        $costs[$m['vehicle_class_id'] ?? 0] = ($costs[$m['vehicle_class_id'] ?? 0] ?? 0) + (float)$m['qty_base'] * StockUse::unitCost((int)$m['item_id']);
    }
    $edit = Access::can($pageKey, 'edit');
    layout_start($s['name'], ['subtitle' => 'Prices, time and standard materials by vehicle class', 'actions' => btn_link(url($pageKey), 'All services', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="row g-3">
      <div class="col-lg-5"><div class="card"><div class="card-header"><i class="bi bi-tags"></i> Price by vehicle class</div><div class="card-body">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="prices"><input type="hidden" name="id" value="<?= $id ?>">
          <table class="table table-sm align-middle mb-2"><thead><tr><th>Class</th><th class="text-end">Price</th><th class="text-end">Minutes</th><?php if (Access::viewCosts()): ?><th class="text-end">Material cost</th><?php endif; ?></tr></thead><tbody>
          <?php foreach ($classes as $c): $pr = $pBy[$c['id']] ?? null; ?><tr><td><?= h($c['name']) ?></td>
            <td><input class="form-control form-control-sm text-end" name="price[<?= (int)$c['id'] ?>]" inputmode="decimal" value="<?= $pr ? h(number_format((float)$pr['price'], 2, '.', '')) : '' ?>" placeholder="not offered" <?= $edit ? '' : 'disabled' ?>></td>
            <td><input class="form-control form-control-sm text-end" name="mins[<?= (int)$c['id'] ?>]" type="number" min="0" value="<?= h((string)($pr['est_minutes'] ?? '')) ?>" placeholder="<?= (int)$s['est_minutes'] ?>" <?= $edit ? '' : 'disabled' ?>></td>
            <?php if (Access::viewCosts()): ?><td class="num small"><?= isset($costs[$c['id']]) || isset($costs[0]) ? h(money($costs[$c['id']] ?? $costs[0])) : '' ?></td><?php endif; ?></tr><?php endforeach; ?>
          </tbody></table>
          <div class="small text-muted mb-2">Leave the price empty where the service is not offered for that class.</div>
          <?php if ($edit): ?><button class="btn btn-primary btn-sm">Save prices</button><?php endif; ?></form></div></div></div>
      <div class="col-lg-7"><div class="card"><div class="card-header"><i class="bi bi-eyedropper"></i> Standard materials per service</div><div class="card-body">
        <p class="small text-muted">Lines for a class replace the "every class" lines for that class. Quantities are per car, in the unit chosen.</p>
        <form method="post" id="matForm"><?= csrf_field() ?><input type="hidden" name="act" value="materials"><input type="hidden" name="id" value="<?= $id ?>">
          <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Class</th><th>Material</th><th class="text-end">Qty</th><th>Unit</th><th></th></tr></thead><tbody id="matRows">
          <?php foreach (array_merge($mats, [[]]) as $m): ?><tr>
            <td><select class="form-select form-select-sm" name="m_class[]"><?= options(['' => 'Every class'] + $classOpts, (string)($m['vehicle_class_id'] ?? '')) ?></select></td>
            <td><select class="form-select form-select-sm" name="m_item[]" data-item><?= options(['' => 'Choose'] + $items, (string)($m['item_id'] ?? '')) ?></select></td>
            <td style="width:110px"><input class="form-control form-control-sm text-end" name="m_qty[]" inputmode="decimal" value="<?= isset($m['qty']) ? h(rtrim(rtrim((string)$m['qty'], '0'), '.')) : '' ?>"></td>
            <td style="width:100px"><select class="form-select form-select-sm" name="m_uom[]" data-uom data-val="<?= h((string)($m['uom_id'] ?? '')) ?>"></select></td>
            <td><button type="button" class="btn btn-sm btn-link text-danger" data-del aria-label="Remove line"><i class="bi bi-x-lg"></i></button></td></tr><?php endforeach; ?>
          </tbody></table></div>
          <?php if ($edit): ?><div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" id="matAdd"><i class="bi bi-plus-lg"></i> Line</button><button class="btn btn-sm btn-primary">Save materials</button></div><?php endif; ?></form>
      </div></div></div>
    </div>
    <script>
    mbReady(function () {
      const UNITS = <?= json_encode($units, JSON_HEX_TAG) ?>;
      const body = document.getElementById('matRows');
      const fill = (tr) => {
        const item = tr.querySelector('[data-item]').value, sel = tr.querySelector('[data-uom]');
        const u = UNITS[item] || {};
        const keep = sel.value || sel.dataset.val;
        sel.innerHTML = Object.keys(u).length ? Object.entries(u).map(([id, code]) => '<option value="' + id + '">' + mbEsc(code) + '</option>').join('') : '<option value="">each</option>';
        if (keep && u[keep]) sel.value = keep;
      };
      body.querySelectorAll('tr').forEach(fill);
      body.addEventListener('change', (e) => { if (e.target.matches('[data-item]')) fill(e.target.closest('tr')); });
      body.addEventListener('click', (e) => { const b = e.target.closest('[data-del]'); if (b && body.rows.length > 1) b.closest('tr').remove(); });
      const add = document.getElementById('matAdd');
      if (add) add.addEventListener('click', () => fill(mbCloneRow(body.rows[body.rows.length - 1])));
    });
    </script>
    <?php
    layout_end();
    exit;
}

layout_start('Services & Prices', ['actions' => page_btn('cw.bays', [], 'Bays and classes', 'btn-outline-secondary', 'columns-gap')]);
echo crud_render($def);
layout_end();
