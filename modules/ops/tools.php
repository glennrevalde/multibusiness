<?php
declare(strict_types=1);

/** Reusable Tools: towels, polishers, pitchers and squeegees each business keeps: how many, in use, damaged, where. */
$pageKey = 'ops.tools';
$biz = MB::bizFilter();
$def = [
    'id' => 'tools', 'table' => 'ops_tools', 'title' => 'Reusable tools', 'icon' => 'tools', 'noun' => 'tool', 'page' => $pageKey, 'order' => 'business, name',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 20, 'unique' => true, 'upper' => true, 'col' => 'col-sm-4'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 80, 'col' => 'col-sm-8'],
        'business' => ['label' => 'Business', 'type' => 'select', 'options' => MB::bizOptions(), 'required' => true, 'render' => fn($v) => MB::bizLabel($v)],
        'location' => ['label' => 'Kept at', 'max' => 60],
        'qty' => ['label' => 'Owned', 'type' => 'int', 'min' => 0, 'default' => 0],
        'qty_in_use' => ['label' => 'In use', 'type' => 'int', 'min' => 0, 'default' => 0],
        'qty_damaged' => ['label' => 'Damaged', 'type' => 'int', 'min' => 0, 'default' => 0],
        'unit_value' => ['label' => 'Value each', 'type' => 'money', 'min' => 0, 'list' => Access::viewCosts()],
        'condition_note' => ['label' => 'Condition', 'max' => 160, 'col' => 'col-12', 'list' => false],
        'is_active' => ['label' => 'Active', 'type' => 'check', 'default' => 1, 'list' => false],
    ],
    'validate' => function (array $d) {
        MB::requireBiz((string)$d['business']);
        if ((int)$d['qty_in_use'] + (int)$d['qty_damaged'] > (int)$d['qty']) {
            fail('In use and damaged cannot be more than owned.');
        }
        $d['updated_at'] = MB::now();
        return $d;
    },
];
$p = [];
$def['where'] = MB::bizCond('business', $p) . ($biz ? ' AND business = :bz' : '');
$def['params'] = $p + ($biz ? ['bz' => $biz] : []);
crud_handle($def);
layout_start('Reusable Tools', ['subtitle' => 'Kept and counted, not used up']);
echo '<div class="toolbar">' . biz_seg($biz) . '</div>' . crud_render($def);
layout_end();
