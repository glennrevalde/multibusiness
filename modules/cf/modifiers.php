<?php
declare(strict_types=1);

/**
 * Modifiers: option groups offered with menu items (sweetness, milk, extra shots, syrups, ice level) and their options:
 * price, the ingredient an option uses or replaces (oat milk replaces fresh milk), how many may be picked, groups only
 * for iced or hot drinks, and groups that cannot be combined.
 */
MB::requireBiz('cf');
$pageKey = 'cf.modifiers';
$gid = gint('group');
$groupOpts = DB::pairs('SELECT id, name FROM cf_modifier_groups ORDER BY sort_order, name');
$ingr = StockUse::itemOptions('cf');

$groups = [
    'id' => 'groups', 'table' => 'cf_modifier_groups', 'title' => 'Option groups', 'icon' => 'ui-checks', 'noun' => 'option group', 'page' => $pageKey, 'order' => 'sort_order, name',
    'fields' => [
        'name' => ['label' => 'Name', 'required' => true, 'max' => 40, 'unique' => true, 'render' => fn($v, $r) => '<a href="' . h(url($pageKey, ['group' => $r['id']])) . '">' . h($v) . '</a>'],
        'min_pick' => ['label' => 'Must pick at least', 'short' => 'Min', 'type' => 'int', 'min' => 0, 'default' => 0],
        'max_pick' => ['label' => 'May pick up to', 'short' => 'Max', 'type' => 'int', 'min' => 1, 'default' => 1],
        'temp_only' => ['label' => 'Only for', 'type' => 'select', 'options' => ['hot' => 'Hot drinks', 'iced' => 'Iced drinks'], 'blank' => 'Any drink', 'render' => fn($v) => $v ? h(ucfirst($v) . ' only') : '<span class="muted">Any</span>'],
        'excludes_group_id' => ['label' => 'Cannot be combined with', 'short' => 'Not with', 'type' => 'select', 'options' => $groupOpts, 'blank' => 'Nothing'],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'default' => 0, 'list' => false],
        'is_active' => ['label' => 'Active', 'type' => 'check', 'default' => 1],
        'opts' => ['label' => 'Options', 'readonly' => true, 'form_hidden' => true,
            'render' => fn($v, $r) => h(implode(', ', DB::column('SELECT name FROM cf_modifier_options WHERE group_id = :g AND is_active = 1 ORDER BY sort_order, id', ['g' => $r['id']])))],
    ],
    'validate' => function (array $d, ?int $id) {
        if ((int)$d['min_pick'] > (int)$d['max_pick']) {
            fail('The minimum cannot be more than the maximum.');
        }
        if ($id && (int)$d['excludes_group_id'] === $id) {
            fail('A group cannot exclude itself.');
        }
        return $d;
    },
    'actions' => fn($r) => '<a class="btn btn-sm btn-outline-primary" href="' . h(url($pageKey, ['group' => $r['id']])) . '">Options</a>',
];
$options = $gid ? [
    'id' => 'options', 'table' => 'cf_modifier_options', 'title' => 'Options of ' . ($groupOpts[$gid] ?? ''), 'icon' => 'list-check', 'noun' => 'option', 'page' => $pageKey,
    'order' => 'sort_order, id', 'fixed' => ['group_id' => $gid],
    'fields' => [
        'name' => ['label' => 'Option', 'required' => true, 'max' => 40],
        'price' => ['label' => 'Added price', 'type' => 'money', 'min' => 0, 'default' => 0],
        'item_id' => ['label' => 'Uses ingredient', 'type' => 'select', 'options' => $ingr, 'blank' => 'None', 'render' => fn($v) => $v ? h($ingr[$v] ?? '') : ''],
        'qty_base' => ['label' => 'Quantity (base unit)', 'short' => 'Qty', 'type' => 'decimal', 'min' => 0, 'help' => 'In the ingredient\'s base unit: 0.009 kg is 9 g. With "Replaces", 0 means the same quantity as the ingredient replaced.',
            'render' => fn($v, $r) => (float)$v == 0 && $r['replaces_item_id'] ? '<span class="muted">same</span>' : ((float)$v == 0 ? '' : h(rtrim(rtrim(number_format((float)$v, 4), '0'), '.')))],
        'replaces_item_id' => ['label' => 'Replaces ingredient', 'short' => 'Replaces', 'type' => 'select', 'options' => $ingr, 'blank' => 'Nothing', 'render' => fn($v) => $v ? h($ingr[$v] ?? '') : ''],
        'is_default' => ['label' => 'Chosen by default', 'short' => 'Default', 'type' => 'check'],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'default' => 0, 'list' => false],
        'is_active' => ['label' => 'Offered', 'short' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'validate' => function (array $d) {
        if ($d['qty_base'] > 0 && !$d['item_id']) {
            fail('Choose the ingredient the quantity is of.');
        }
        return $d;
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cf_order_item_mods WHERE option_id = :o', ['o' => $r['id']]) ? 'it was ordered' : true,
] : null;
$groups['deletable'] = fn($r) => DB::value('SELECT COUNT(*) FROM cf_modifier_options o JOIN cf_order_item_mods m ON m.option_id = o.id WHERE o.group_id = :g', ['g' => $r['id']]) ? 'its options were ordered' : true;
crud_handle(...array_filter([$groups, $options]));

layout_start('Modifiers', ['subtitle' => 'Options asked when an item is added to an order', 'actions' => page_btn('cf.menu', [], 'Menu', 'btn-outline-secondary', 'cup-hot')]);
echo crud_render($groups);
if ($options) {
    echo crud_render($options);
}
layout_end();
