<?php
declare(strict_types=1);

/** Tables & Delivery Zones: dine-in tables and the areas delivered to, with their fee, minimum order, hours and time. */
MB::requireBiz('cf');
$pageKey = 'cf.tables';
$tab = (string)g('tab', 'tables');

$tables = [
    'id' => 'tables', 'table' => 'cf_tables', 'title' => 'Tables', 'icon' => 'grid', 'noun' => 'table', 'page' => $pageKey, 'order' => 'area, code', 'label_field' => 'code',
    'fields' => [
        'code' => ['label' => 'Table', 'required' => true, 'max' => 10, 'unique' => true, 'upper' => true],
        'area' => ['label' => 'Area', 'max' => 30, 'placeholder' => 'Lounge, courtside'],
        'seats' => ['label' => 'Seats', 'type' => 'int', 'min' => 1, 'default' => 4],
        'status' => ['label' => 'Now', 'type' => 'select', 'options' => ['open' => 'Free', 'occupied' => 'Occupied', 'clearing' => 'To clear'], 'default' => 'open', 'required' => true,
            'render' => fn($v) => MB::status($v === 'open' ? 'available' : ($v === 'occupied' ? 'occupied' : 'cleaning'))],
        'is_active' => ['label' => 'In use', 'type' => 'check', 'default' => 1],
    ],
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cf_orders WHERE table_id = :t', ['t' => $r['id']]) ? 'orders were served there' : true,
];
$zones = [
    'id' => 'zones', 'table' => 'cf_delivery_zones', 'title' => 'Delivery zones', 'icon' => 'geo-alt', 'noun' => 'zone', 'page' => $pageKey, 'order' => 'fee, name',
    'intro' => 'Online and phone delivery orders choose a zone: its fee is added to the order, and orders below the minimum or outside the hours are refused.',
    'fields' => [
        'name' => ['label' => 'Zone', 'required' => true, 'max' => 60, 'unique' => true],
        'areas' => ['label' => 'Areas covered', 'type' => 'textarea', 'help' => 'Barangays, villages or streets, separated by commas'],
        'fee' => ['label' => 'Delivery fee', 'type' => 'money', 'min' => 0, 'required' => true],
        'min_order' => ['label' => 'Minimum order', 'type' => 'money', 'min' => 0],
        'est_minutes' => ['label' => 'Usual minutes', 'short' => 'Minutes', 'type' => 'int', 'min' => 0, 'default' => 30],
        'open_time' => ['label' => 'Delivers from', 'short' => 'From', 'type' => 'time'],
        'close_time' => ['label' => 'Until', 'type' => 'time'],
        'is_active' => ['label' => 'Delivering', 'short' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM cf_deliveries WHERE zone_id = :z', ['z' => $r['id']]) ? 'deliveries went there' : true,
];
crud_handle($tables, $zones);
layout_start('Tables & Delivery Zones');
echo ops_tabs(['tables' => 'Tables', 'zones' => 'Delivery zones'], $tab);
echo crud_render($tab === 'zones' ? $zones : $tables);
layout_end();
