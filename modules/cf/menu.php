<?php
declare(strict_types=1);

/**
 * Menu, Sizes & Recipes: categories, menu items (price, hot / iced, sold out, online), their sizes, the modifier groups
 * offered with each item and the recipe: the ingredients one cup or one piece uses, by size and temperature. Recipe
 * use is posted to stock when the bar starts the item; recipe cost is the food cost in the reports.
 */
MB::requireBiz('cf');
$pageKey = 'cf.menu';
$tab = (string)g('tab', 'items');
$a = (string)g('a', 'list');
$id = (int)(p('id') ?: g('id'));
$catOpts = DB::pairs('SELECT id, name FROM cf_categories ORDER BY sort_order, name');
$incomeOpts = DB::pairs("SELECT id, CONCAT(code, ' ', name) FROM accounts WHERE account_type IN ('Income','Other Income') AND is_active = 1 ORDER BY code");

$cats = [
    'id' => 'cats', 'table' => 'cf_categories', 'title' => 'Categories', 'icon' => 'folder2', 'noun' => 'category', 'page' => $pageKey, 'order' => 'sort_order, name',
    'fields' => [
        'name' => ['label' => 'Name', 'required' => true, 'max' => 60, 'unique' => true],
        'income_account_id' => ['label' => 'Income account', 'type' => 'select', 'options' => $incomeOpts, 'blank' => 'Coffee Shop default', 'help' => 'Where sales of this category go in the books'],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'default' => 0],
        'is_active' => ['label' => 'Shown', 'type' => 'check', 'default' => 1],
    ],
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cf_items WHERE category_id = :c', ['c' => $r['id']]) ? 'menu items are in it' : true,
];
$items = [
    'id' => 'items', 'table' => 'cf_items', 'title' => 'Menu items', 'icon' => 'cup-hot', 'noun' => 'menu item', 'page' => $pageKey, 'order' => 'category_id, sort_order, name',
    'fields' => [
        'photo' => ['label' => 'Photo', 'type' => 'image', 'folder' => 'menu', 'list' => false],
        'sku' => ['label' => 'Code', 'required' => true, 'max' => 20, 'unique' => true, 'upper' => true, 'col' => 'col-sm-4'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 80, 'col' => 'col-sm-8',
            'render' => fn($v, $r) => ($r['photo'] ? '<img class="crud-thumb me-2" src="' . h(url('file.upload', ['f' => $r['photo']])) . '" alt="">' : '') . h($v)],
        'category_id' => ['label' => 'Category', 'type' => 'select', 'options' => $catOpts, 'required' => true],
        'price' => ['label' => 'Base price', 'type' => 'money', 'required' => true, 'min' => 0, 'help' => 'Sizes have their own prices'],
        'temps' => ['label' => 'Served', 'type' => 'select', 'options' => ['hot,iced' => 'Hot or iced', 'hot' => 'Hot only', 'iced' => 'Iced only'], 'blank' => 'Not a drink'],
        'prep_minutes' => ['label' => 'Prep minutes', 'short' => 'Prep', 'type' => 'int', 'min' => 0, 'default' => 3, 'list' => false],
        'tax_class' => ['label' => 'Tax', 'type' => 'select', 'required' => true, 'default' => 'vat', 'options' => ['vat' => 'VAT 12%', 'exempt' => 'VAT exempt', 'zero' => 'Zero rated'], 'list' => false],
        'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'default' => 'available', 'options' => ['available' => 'Available', 'sold_out' => 'Sold out', 'hidden' => 'Off the menu'],
            'render' => fn($v) => MB::status($v === 'available' ? 'available' : ($v === 'sold_out' ? 'out' : 'inactive'))],
        'online' => ['label' => 'Sold online', 'short' => 'Online', 'type' => 'check', 'default' => 1],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'default' => 0, 'list' => false],
        'cost_estimate' => ['label' => 'Recipe cost', 'short' => 'Cost', 'readonly' => true, 'form_hidden' => true, 'type' => 'money',
            'render' => fn($v, $r) => Access::viewCosts() ? '<span class="num">' . h(money(menu_cost((int)$r['id']))) . '</span>' : ''],
        'description' => ['label' => 'Description', 'type' => 'textarea', 'list' => false],
    ],
    'actions' => fn($r) => '<a class="btn btn-sm btn-outline-primary" href="' . h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) . '"><i class="bi bi-sliders"></i> Sizes and recipe</a>'
        . (Access::can($pageKey, 'edit') && $r['status'] !== 'hidden' ? ' ' . act_btn('soldout', $r['status'] === 'sold_out' ? 'Back on' : 'Sold out', ['id' => $r['id']], 'btn-outline-secondary') : ''),
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cf_order_items WHERE menu_item_id = :m', ['m' => $r['id']]) ? 'it was ordered; set it Off the menu instead' : true,
];
if (!Access::viewCosts()) {
    unset($items['fields']['cost_estimate']);
}

/** Recipe cost of the first size, any temperature, at today's average cost */
function menu_cost(int $menuId): float
{
    $v = DB::value('SELECT id FROM cf_variants WHERE item_id = :i AND is_active = 1 ORDER BY sort_order, id LIMIT 1', ['i' => $menuId]);
    $temps = array_filter(explode(',', (string)DB::value('SELECT temps FROM cf_items WHERE id = :i', ['i' => $menuId])));
    $c = 0.0;
    foreach (CF::recipe($menuId, $v ? (int)$v : null, $temps[0] ?? '', []) as $itemId => $qty) {
        $c += (float)$qty * StockUse::unitCost((int)$itemId);
    }
    return r2($c);
}

ops_actions([
    'soldout' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'edit');
        $it = DB::row('SELECT * FROM cf_items WHERE id = :id', ['id' => $id]);
        $to = $it['status'] === 'sold_out' ? 'available' : 'sold_out';
        DB::update('cf_items', ['status' => $to], 'id = :id', ['id' => $id]);
        Audit::log('status', 'cf', 'cf_items', $id, $it['name'], ['page_key' => $pageKey, 'changes' => [['field' => 'status', 'old' => $it['status'], 'new' => $to]]]);
        return $it['name'] . ($to === 'sold_out' ? ' marked sold out. The POS and online menu show it as unavailable.' : ' is available again.');
    },
    'groups' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'edit');
        DB::tx(function () use ($id) {
            DB::run('DELETE FROM cf_item_modifier_groups WHERE item_id = :i', ['i' => $id]);
            foreach (array_unique(array_map('intval', (array)($_POST['groups'] ?? []))) as $g) {
                DB::insert('cf_item_modifier_groups', ['item_id' => $id, 'group_id' => $g]);
            }
        });
        return 'Options saved.';
    },
    'recipe' => function () use ($pageKey, $id) {
        Access::require($pageKey, 'edit');
        $rows = [];
        foreach ((array)($_POST['r_item'] ?? []) as $k => $item) {
            $item = (int)$item;
            $qty = to_num($_POST['r_qty'][$k] ?? 0);
            if (!$item || $qty <= 0) {
                continue;
            }
            $uom = (int)($_POST['r_uom'][$k] ?? 0) ?: null;
            $temp = in_array($_POST['r_temp'][$k] ?? '', ['hot', 'iced'], true) ? $_POST['r_temp'][$k] : '';
            $var = (int)($_POST['r_var'][$k] ?? 0) ?: null;
            if ($var && !DB::value('SELECT 1 FROM cf_variants WHERE id = :v AND item_id = :i', ['v' => $var, 'i' => $id])) {
                fail('A recipe line names a size of another item.');
            }
            $rows[] = ['menu_item_id' => $id, 'variant_id' => $var, 'temp' => $temp, 'item_id' => $item, 'qty' => $qty, 'uom_id' => $uom, 'qty_base' => StockUse::toBase($item, $qty, $uom)];
        }
        DB::tx(function () use ($id, $rows) {
            DB::run('DELETE FROM cf_recipe_lines WHERE menu_item_id = :i', ['i' => $id]);
            foreach ($rows as $r) {
                DB::insert('cf_recipe_lines', $r);
            }
            DB::update('cf_items', ['cost_estimate' => menu_cost($id)], 'id = :id', ['id' => $id]);
        });
        Audit::log('update', 'cf', 'cf_recipe_lines', $id, (string)DB::value('SELECT name FROM cf_items WHERE id = :i', ['i' => $id]), ['page_key' => $pageKey, 'after' => $rows]);
        return count($rows) . ' recipe line' . (count($rows) === 1 ? '' : 's') . ' saved. Orders from now on use the new recipe.';
    },
]);

if ($a === 'view') {
    $it = DB::row('SELECT i.*, c.name AS category FROM cf_items i LEFT JOIN cf_categories c ON c.id = i.category_id WHERE i.id = :id', ['id' => $id]);
    if (!$it) {
        redirect(url($pageKey));
    }
    $variants = [
        'id' => 'variants', 'table' => 'cf_variants', 'title' => 'Sizes', 'icon' => 'arrows-angle-expand', 'noun' => 'size', 'page' => $pageKey, 'order' => 'sort_order, id',
        'fixed' => ['item_id' => $id],
        'fields' => [
            'name' => ['label' => 'Size', 'required' => true, 'max' => 30, 'placeholder' => 'Medium (16 oz)'],
            'price' => ['label' => 'Price', 'type' => 'money', 'required' => true, 'min' => 0],
            'sort_order' => ['label' => 'Order', 'type' => 'int', 'default' => 0],
            'is_active' => ['label' => 'Sold', 'type' => 'check', 'default' => 1],
        ],
        'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cf_order_items WHERE variant_id = :v', ['v' => $r['id']]) ? 'it was ordered' : true,
        'empty' => 'One size only: the base price is used.',
    ];
    crud_handle($variants);
    $vOpts = DB::pairs('SELECT id, name FROM cf_variants WHERE item_id = :i ORDER BY sort_order, id', ['i' => $id]);
    $lines = DB::all('SELECT * FROM cf_recipe_lines WHERE menu_item_id = :i ORDER BY variant_id IS NULL DESC, variant_id, temp, id', ['i' => $id]);
    $ingr = StockUse::itemOptions('cf');
    $units = [];
    foreach (array_keys($ingr) as $iid) {
        $units[$iid] = StockUse::units((int)$iid);
    }
    $groups = DB::all('SELECT g.*, (SELECT COUNT(*) FROM cf_modifier_options o WHERE o.group_id = g.id AND o.is_active = 1) AS n FROM cf_modifier_groups g WHERE g.is_active = 1 ORDER BY g.sort_order, g.name');
    $mine = array_map('intval', DB::column('SELECT group_id FROM cf_item_modifier_groups WHERE item_id = :i', ['i' => $id]));
    $temps = array_filter(explode(',', (string)$it['temps']));
    $edit = Access::can($pageKey, 'edit');
    $costRows = [];
    foreach (($vOpts ?: [0 => 'Regular']) as $vid => $vn) {
        foreach (($temps ?: ['']) as $t) {
            $c = 0.0;
            foreach (CF::recipe($id, $vid ?: null, $t, []) as $iid => $q) {
                $c += (float)$q * StockUse::unitCost((int)$iid);
            }
            $price = $vid ? (float)DB::value('SELECT price FROM cf_variants WHERE id = :v', ['v' => $vid]) : (float)$it['price'];
            $costRows[] = [$vn . ($t ? ', ' . $t : ''), $c, $price];
        }
    }
    layout_start($it['name'], ['subtitle' => $it['category'] . ', from ' . peso($it['price']), 'actions' => btn_link(url($pageKey), 'Menu', 'btn-outline-secondary', 'arrow-left')]);
    ?>
    <div class="row g-3">
      <div class="col-lg-5">
        <?= crud_render($variants) ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-ui-checks"></i> Options offered</div><div class="card-body">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="groups"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="check-keys mb-3"><?php foreach ($groups as $g): ?><label><input type="checkbox" name="groups[]" value="<?= (int)$g['id'] ?>" <?= in_array((int)$g['id'], $mine, true) ? 'checked' : '' ?> <?= $edit ? '' : 'disabled' ?>><span><?= h($g['name']) ?><?= $g['temp_only'] ? ' (' . h($g['temp_only']) . ')' : '' ?></span></label><?php endforeach; ?></div>
            <?php if ($edit): ?><button class="btn btn-sm btn-primary">Save options</button> <?php endif; ?><?= page_btn('cf.modifiers', [], 'Edit option groups', 'btn-sm btn-link') ?></form></div></div>
        <?php if (Access::viewCosts()): ?>
        <div class="card"><div class="card-header"><i class="bi bi-calculator"></i> Food cost</div><table class="table table-sm mb-0"><thead><tr><th>Size</th><th class="text-end">Recipe cost</th><th class="text-end">Price</th><th class="text-end">Cost %</th></tr></thead><tbody>
          <?php foreach ($costRows as [$n, $c, $pr]): $pct = $pr > 0 ? $c / ($pr / 1.12) * 100 : 0; ?><tr><td><?= h($n) ?></td><td class="num"><?= h(money($c)) ?></td><td class="num"><?= h(money($pr)) ?></td>
            <td class="num <?= $pct > 35 ? 'text-danger' : '' ?>"><?= number_format($pct, 1) ?>%</td></tr><?php endforeach; ?></tbody></table>
          <div class="card-body small text-muted py-2">At today's average ingredient cost, against the price before VAT.</div></div>
        <?php endif; ?>
      </div>
      <div class="col-lg-7"><div class="card"><div class="card-header"><i class="bi bi-journal-text"></i> Recipe</div><div class="card-body">
        <p class="small text-muted">A line for one size or temperature replaces the general line of the same ingredient. Options that add an ingredient (an extra shot, oat milk) carry their own quantity in Modifiers.</p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="recipe"><input type="hidden" name="id" value="<?= $id ?>">
          <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Size</th><th>Temp</th><th>Ingredient</th><th class="text-end">Qty</th><th>Unit</th><th></th></tr></thead><tbody id="recRows">
          <?php foreach (array_merge($lines, [[]]) as $l): ?><tr>
            <td><select class="form-select form-select-sm" style="min-width:110px" name="r_var[]" data-no-combo><?= options(['' => 'All sizes'] + $vOpts, (string)($l['variant_id'] ?? '')) ?></select></td>
            <td><select class="form-select form-select-sm" style="min-width:86px" name="r_temp[]"><?= options(['' => 'Any', 'hot' => 'Hot', 'iced' => 'Iced'], (string)($l['temp'] ?? '')) ?></select></td>
            <td><select class="form-select form-select-sm" name="r_item[]" data-item><?= options(['' => 'Choose'] + $ingr, (string)($l['item_id'] ?? '')) ?></select></td>
            <td style="width:100px"><input class="form-control form-control-sm text-end" name="r_qty[]" inputmode="decimal" value="<?= isset($l['qty']) ? h(rtrim(rtrim((string)$l['qty'], '0'), '.')) : '' ?>"></td>
            <td style="width:90px"><select class="form-select form-select-sm" name="r_uom[]" data-uom data-val="<?= h((string)($l['uom_id'] ?? '')) ?>"></select></td>
            <td><button type="button" class="btn btn-sm btn-link text-danger" data-del aria-label="Remove line"><i class="bi bi-x-lg"></i></button></td></tr><?php endforeach; ?>
          </tbody></table></div>
          <?php if ($edit): ?><div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" id="recAdd"><i class="bi bi-plus-lg"></i> Line</button><button class="btn btn-sm btn-primary">Save recipe</button></div><?php endif; ?></form>
      </div></div></div>
    </div>
    <script>
    mbReady(function () {
      const UNITS = <?= json_encode($units, JSON_HEX_TAG) ?>;
      const body = document.getElementById('recRows');
      const fill = (tr) => {
        const item = tr.querySelector('[data-item]').value, sel = tr.querySelector('[data-uom]');
        const u = UNITS[item] || {};
        const keep = sel.value || sel.dataset.val;
        sel.innerHTML = Object.keys(u).length ? Object.entries(u).map(([k, code]) => '<option value="' + k + '">' + mbEsc(code) + '</option>').join('') : '<option value="">each</option>';
        if (keep && u[keep]) sel.value = keep;
      };
      body.querySelectorAll('tr').forEach(fill);
      body.addEventListener('change', (e) => { if (e.target.matches('[data-item]')) fill(e.target.closest('tr')); });
      body.addEventListener('click', (e) => { const b = e.target.closest('[data-del]'); if (b && body.rows.length > 1) b.closest('tr').remove(); });
      const add = document.getElementById('recAdd');
      if (add) add.addEventListener('click', () => fill(mbCloneRow(body.rows[body.rows.length - 1])));
    });
    </script>
    <?php
    layout_end();
    exit;
}

crud_handle($cats, $items);
$sold = (int)DB::value("SELECT COUNT(*) FROM cf_items WHERE status = 'sold_out'");
layout_start('Menu, Sizes & Recipes', ['subtitle' => $sold ? $sold . ' item' . ($sold === 1 ? '' : 's') . ' sold out' : 'Everything on the menu is available',
    'actions' => page_btn('cf.pos', [], 'POS', 'btn-outline-secondary', 'cup-hot')]);
echo ops_tabs(['items' => 'Menu items', 'cats' => 'Categories'], $tab);
if ($tab === 'cats') {
    echo crud_render($cats);
} else {
    $cat = gint('cat');
    if ($cat) {
        $items['where'] = 'category_id = :cat';
        $items['params'] = ['cat' => $cat];
    }
    echo '<div class="toolbar"><span class="small text-muted">Category</span><div class="seg"><a class="' . ($cat ? '' : 'on') . '" href="' . h(current_url(['cat' => null])) . '">All</a>';
    foreach ($catOpts as $k => $n) {
        echo '<a class="' . ($cat === (int)$k ? 'on' : '') . '" href="' . h(current_url(['cat' => $k])) . '">' . h($n) . '</a>';
    }
    echo '</div></div>';
    echo crud_render($items);
}
layout_end();
