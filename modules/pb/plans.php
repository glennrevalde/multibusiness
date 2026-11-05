<?php
declare(strict_types=1);

/** Membership Plans: price, period, included court hours, court and coffee discounts and how far ahead members may book. */
MB::requireBiz('pb');
$pageKey = 'pb.plans';
$def = [
    'id' => 'plans', 'table' => 'pb_membership_plans', 'title' => 'Membership plans', 'icon' => 'person-badge', 'noun' => 'plan', 'page' => $pageKey, 'order' => 'price',
    'intro' => 'Included hours are used first; after that the member rate (or the plan discount) applies. The coffee discount applies at the coffee POS when the order is linked to a member.',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 20, 'unique' => true, 'upper' => true, 'col' => 'col-sm-4'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 80, 'col' => 'col-sm-8'],
        'period' => ['label' => 'Period', 'type' => 'select', 'options' => ['monthly' => 'Monthly', 'annual' => 'Annual'], 'required' => true],
        'price' => ['label' => 'Price', 'type' => 'money', 'required' => true, 'min' => 0],
        'included_hours' => ['label' => 'Court hours included', 'short' => 'Hours', 'type' => 'decimal', 'min' => 0],
        'discount_pct' => ['label' => 'Court discount %', 'short' => 'Court %', 'type' => 'decimal', 'min' => 0],
        'coffee_discount_pct' => ['label' => 'Coffee discount %', 'short' => 'Coffee %', 'type' => 'decimal', 'min' => 0],
        'advance_days' => ['label' => 'Book ahead (days)', 'short' => 'Ahead', 'type' => 'int', 'min' => 0, 'default' => 14],
        'is_active' => ['label' => 'On sale', 'short' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'validate' => function (array $d) {
        if ((float)$d['discount_pct'] > 100 || (float)$d['coffee_discount_pct'] > 100) {
            fail('A discount cannot be more than 100%.');
        }
        return $d;
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM pb_memberships WHERE plan_id = :p', ['p' => $r['id']]) ? 'members hold this plan' : true,
];
crud_handle($def);
layout_start('Membership Plans', ['actions' => page_btn('pb.memberships', [], 'Members', 'btn-outline-secondary', 'people')]);
echo crud_render($def);
layout_end();
