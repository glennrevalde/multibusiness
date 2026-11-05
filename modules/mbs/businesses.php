<?php
declare(strict_types=1);

/**
 * Businesses & Branches: how each business is wired to the books (its class, stock location, service item, income and
 * cost accounts), whether it is open and takes online bookings or orders, its receipt header; and the branches.
 */
$pageKey = 'mbs.businesses';
$tab = (string)g('tab', 'businesses');
$accts = fn(array $types) => DB::pairs('SELECT id, CONCAT(code, \' \', name) FROM accounts WHERE is_active = 1 AND account_type IN (' . implode(',', array_map(fn($t) => DB::pdo()->quote($t), $types)) . ') ORDER BY code');
$bizDef = [
    'id' => 'biz', 'table' => 'mb_businesses', 'title' => 'Businesses', 'icon' => 'shop', 'noun' => 'business', 'page' => $pageKey, 'order' => 'sort_order', 'can_add' => false, 'can_delete' => false,
    'intro' => 'Each business is a class in the books: its invoices, payments, stock use and reports carry that class, so the income statement by class is the profit and loss of each business.',
    'fields' => [
        'code' => ['label' => 'Code', 'readonly' => true, 'col' => 'col-sm-3'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 60, 'col' => 'col-sm-9'],
        'class_id' => ['label' => 'Class', 'type' => 'select', 'required' => true, 'options' => DB::pairs('SELECT id, name FROM classes WHERE is_active = 1 ORDER BY name')],
        'site_id' => ['label' => 'Stock location', 'type' => 'select', 'required' => true, 'options' => DB::pairs('SELECT id, name FROM sites WHERE is_active = 1 ORDER BY name')],
        'service_item_id' => ['label' => 'Service item', 'type' => 'select', 'required' => true, 'options' => DB::pairs("SELECT id, name FROM items WHERE item_type IN ('service','other_charge') AND is_active = 1 ORDER BY name"), 'list' => false],
        'income_account_id' => ['label' => 'Income account', 'type' => 'select', 'required' => true, 'options' => $accts(['Income', 'Other Income'])],
        'cost_account_id' => ['label' => 'Cost of materials account', 'short' => 'Cost account', 'type' => 'select', 'required' => true, 'options' => $accts(['Cost of Goods Sold', 'Expense'])],
        'is_enabled' => ['label' => 'Open for business', 'short' => 'Open', 'type' => 'check'],
        'online_enabled' => ['label' => 'Takes online bookings / orders', 'short' => 'Online', 'type' => 'check'],
        'receipt_header' => ['label' => 'Receipt header', 'max' => 120, 'col' => 'col-12', 'list' => false],
        'sort_order' => ['label' => 'Order', 'type' => 'int', 'list' => false],
    ],
    'validate' => function (array $d, ?int $id) {
        unset($d['code']);
        $d['updated_at'] = MB::now();
        return $d;
    },
    'after' => fn() => MB::reset(),
];
$branchDef = [
    'id' => 'branches', 'table' => 'mb_branches', 'title' => 'Branches', 'icon' => 'geo', 'noun' => 'branch', 'page' => $pageKey, 'order' => 'id',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 12, 'unique' => true, 'upper' => true, 'col' => 'col-sm-3'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 80, 'col' => 'col-sm-9'],
        'address' => ['label' => 'Address', 'max' => 255, 'col' => 'col-12'],
        'phone' => ['label' => 'Phone', 'max' => 40],
        'tin' => ['label' => 'TIN', 'max' => 30, 'list' => false],
        'open_time' => ['label' => 'Opens', 'type' => 'time'],
        'close_time' => ['label' => 'Closes', 'type' => 'time'],
        'businesses' => ['label' => 'Businesses here', 'type' => 'multi', 'options' => array_map(fn($b) => $b['name'], MB::businesses())],
        'is_active' => ['label' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM bl_invoices WHERE branch_id = :b', ['b' => $r['id']]) ? 'it has invoices' : true,
];
crud_handle($bizDef, $branchDef);
layout_start('Businesses & Branches', ['actions' => page_btn('mbs.settings', [], 'Operations settings', 'btn-outline-secondary', 'sliders')]);
echo ops_tabs(['businesses' => 'Businesses', 'branches' => 'Branches'], $tab);
echo crud_render($tab === 'branches' ? $branchDef : $bizDef);
layout_end();
