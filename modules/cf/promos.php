<?php
declare(strict_types=1);

/**
 * Promotions & Vouchers: percentage or fixed discounts, buy one take one, bundles and happy hours, on an item, a category
 * or the whole order; with a voucher code or applied by themselves; limited by days, hours, dates, uses and per customer.
 */
MB::requireBiz('cf');
$pageKey = 'cf.promos';
$items = DB::pairs('SELECT id, name FROM cf_items ORDER BY name');
$cats = DB::pairs('SELECT id, name FROM cf_categories ORDER BY sort_order, name');

$def = [
    'id' => 'promos', 'table' => 'cf_promotions', 'title' => 'Promotions', 'icon' => 'percent', 'noun' => 'promotion', 'page' => $pageKey, 'order' => 'is_active DESC, name',
    'intro' => 'A promotion without a code applies by itself when its conditions are met. Only one non-stackable promotion applies to an order: the one worth more to the customer.',
    'fields' => [
        'name' => ['label' => 'Name', 'required' => true, 'max' => 80, 'col' => 'col-sm-8'],
        'code' => ['label' => 'Voucher code', 'max' => 20, 'upper' => true, 'unique' => true, 'col' => 'col-sm-4', 'render' => fn($v) => $v ? '<span class="ref">' . h($v) . '</span>' : '<span class="muted">automatic</span>'],
        'kind' => ['label' => 'Kind', 'type' => 'select', 'required' => true, 'options' => ['percent' => 'Percent off', 'fixed' => 'Amount off', 'bogo' => 'Buy one take one', 'bundle' => 'Bundle price']],
        'value' => ['label' => 'Value', 'type' => 'decimal', 'min' => 0, 'help' => 'Percent, amount off, or the bundle price', 'render' => fn($v, $r) => $r['kind'] === 'percent' ? h(rtrim(rtrim((string)$v, '0'), '.') . '%') : ($r['kind'] === 'bogo' ? '1 + 1' : h(money($v)))],
        'applies_to' => ['label' => 'Applies to', 'type' => 'select', 'required' => true, 'options' => ['order' => 'Whole order', 'category' => 'A category', 'item' => 'One item'],
            'render' => fn($v, $r) => $v === 'order' ? 'Whole order' : h(($v === 'item' ? ($items[$r['target_id']] ?? '') : ($cats[$r['target_id']] ?? '')))],
        'target_item' => ['label' => 'Item', 'type' => 'select', 'options' => $items, 'blank' => 'Choose for "one item"', 'list' => false, 'readonly' => false],
        'target_cat' => ['label' => 'Category', 'type' => 'select', 'options' => $cats, 'blank' => 'Choose for "a category"', 'list' => false],
        'min_order' => ['label' => 'Minimum order', 'type' => 'money', 'min' => 0, 'list' => false],
        'days' => ['label' => 'Days', 'type' => 'days', 'default' => '1,2,3,4,5,6,7'],
        'happy_from' => ['label' => 'From (time)', 'type' => 'time', 'list' => false],
        'happy_to' => ['label' => 'Until (time)', 'type' => 'time', 'list' => false],
        'starts_on' => ['label' => 'Starts', 'type' => 'date', 'list' => false],
        'ends_on' => ['label' => 'Ends', 'type' => 'date', 'list' => false],
        'max_uses' => ['label' => 'Total uses allowed', 'type' => 'int', 'min' => 0, 'default' => 0, 'list' => false, 'help' => '0 = no limit'],
        'per_customer' => ['label' => 'Uses per customer', 'type' => 'int', 'min' => 0, 'default' => 0, 'list' => false, 'help' => '0 = no limit'],
        'uses' => ['label' => 'Used', 'type' => 'int', 'readonly' => true, 'form_hidden' => true],
        'stackable' => ['label' => 'Can stack with others', 'short' => 'Stacks', 'type' => 'check', 'list' => false],
        'online_only' => ['label' => 'Online orders only', 'short' => 'Online', 'type' => 'check', 'list' => false],
        'is_active' => ['label' => 'Running', 'short' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'validate' => function (array $d) {
        $t = $d['applies_to'] === 'item' ? $d['target_item'] : ($d['applies_to'] === 'category' ? $d['target_cat'] : null);
        if ($d['applies_to'] !== 'order' && !$t) {
            fail('Choose the ' . ($d['applies_to'] === 'item' ? 'item' : 'category') . ' the promotion is for.');
        }
        if ($d['kind'] === 'percent' && ((float)$d['value'] <= 0 || (float)$d['value'] > 100)) {
            fail('A percentage is between 1 and 100.');
        }
        if (in_array($d['kind'], ['fixed', 'bundle'], true) && (float)$d['value'] <= 0) {
            fail('Enter the amount.');
        }
        if ($d['kind'] === 'bogo' && $d['applies_to'] === 'order') {
            fail('Buy one take one is for an item or a category.');
        }
        if ($d['starts_on'] && $d['ends_on'] && $d['ends_on'] < $d['starts_on']) {
            fail('The promotion ends before it starts.');
        }
        if (($d['happy_from'] === null) !== ($d['happy_to'] === null)) {
            fail('Enter both times of the happy hour, or neither.');
        }
        $d['target_id'] = $t;
        unset($d['target_item'], $d['target_cat']);
        return $d;
    },
    'deletable' => fn($r) => (int)$r['uses'] > 0 ? 'it was used on orders' : true,
];
crud_handle($def);
// the dialog fills "Item" or "Category" from target_id
$def['rows'] = array_map(fn($r) => $r + ['target_item' => $r['applies_to'] === 'item' ? $r['target_id'] : null, 'target_cat' => $r['applies_to'] === 'category' ? $r['target_id'] : null],
    DB::all('SELECT * FROM cf_promotions ORDER BY is_active DESC, name'));
layout_start('Promotions & Vouchers');
echo crud_render($def);
layout_end();
