<?php
declare(strict_types=1);

/**
 * Equipment for rent (paddles, balls, ball machine): how many there are, out, damaged and free; rental and replacement
 * fees; repairs and write-offs. Each change is kept in the equipment movement log.
 */
MB::requireBiz('pb');
$pageKey = 'pb.equipment';

$def = [
    'id' => 'equipment', 'table' => 'pb_equipment', 'title' => 'Rental equipment', 'icon' => 'bag', 'noun' => 'equipment', 'page' => $pageKey, 'order' => 'name', 'label_field' => 'name',
    'fields' => [
        'code' => ['label' => 'Code', 'required' => true, 'max' => 20, 'unique' => true, 'upper' => true, 'col' => 'col-sm-4'],
        'name' => ['label' => 'Name', 'required' => true, 'max' => 80, 'col' => 'col-sm-8'],
        'qty_total' => ['label' => 'Owned', 'type' => 'int', 'min' => 0, 'default' => 0, 'help' => 'All units, including those out and damaged'],
        'qty_out' => ['label' => 'Out now', 'type' => 'int', 'readonly' => true],
        'qty_damaged' => ['label' => 'Damaged', 'type' => 'int', 'readonly' => true],
        'free' => ['label' => 'Free', 'type' => 'int', 'readonly' => true, 'form_hidden' => true, 'render' => fn($v, $r) => '<strong>' . ((int)$r['qty_total'] - (int)$r['qty_out'] - (int)$r['qty_damaged']) . '</strong>'],
        'rental_fee' => ['label' => 'Rental fee', 'type' => 'money', 'min' => 0, 'required' => true],
        'replacement_fee' => ['label' => 'Charged if lost', 'type' => 'money', 'min' => 0],
        'is_active' => ['label' => 'Available for rent', 'short' => 'Active', 'type' => 'check', 'default' => 1],
    ],
    'validate' => function (array $d, ?int $id) {
        if ($id) {
            $e = DB::row('SELECT * FROM pb_equipment WHERE id = :id', ['id' => $id]);
            if ((int)$d['qty_total'] < (int)$e['qty_out'] + (int)$e['qty_damaged']) {
                fail('Owned cannot be less than the units out and damaged (' . ((int)$e['qty_out'] + (int)$e['qty_damaged']) . ').');
            }
            if ((int)$d['qty_total'] !== (int)$e['qty_total']) {
                DB::insert('pb_equipment_moves', ['equipment_id' => $id, 'move' => 'count', 'qty' => (int)$d['qty_total'] - (int)$e['qty_total'], 'note' => 'Owned changed from ' . $e['qty_total'] . ' to ' . $d['qty_total'], 'user_id' => Auth::id()]);
            }
        }
        return $d;
    },
    'deletable' => fn($r) => DB::value('SELECT COUNT(*) FROM pb_equipment_rentals WHERE equipment_id = :e', ['e' => $r['id']]) ? 'it has rentals' : true,
    'actions' => fn($r) => (int)$r['qty_damaged'] > 0 && Access::can($pageKey, 'edit')
        ? act_btn('repair', 'Repaired', ['id' => $r['id'], 'qty' => 1], 'btn-outline-secondary', 'wrench', 'Mark one damaged unit as repaired and back in use?')
          . ' ' . act_btn('writeoff', 'Write off', ['id' => $r['id'], 'qty' => 1], 'btn-outline-secondary', '', 'Write off one damaged unit? It is removed from the units owned.') : '',
];
foreach (['qty_out', 'qty_damaged'] as $k) {
    $def['fields'][$k]['form_hidden'] = true;
}

ops_actions([
    'repair' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        $id = pint('id');
        $n = DB::run('UPDATE pb_equipment SET qty_damaged = qty_damaged - 1 WHERE id = :id AND qty_damaged > 0', ['id' => $id])->rowCount();
        if (!$n) {
            fail('Nothing damaged to repair.');
        }
        DB::insert('pb_equipment_moves', ['equipment_id' => $id, 'move' => 'repair', 'qty' => 1, 'note' => 'Repaired', 'user_id' => Auth::id()]);
        return 'One unit is back in use.';
    },
    'writeoff' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        $id = pint('id');
        $n = DB::run('UPDATE pb_equipment SET qty_damaged = qty_damaged - 1, qty_total = qty_total - 1 WHERE id = :id AND qty_damaged > 0', ['id' => $id])->rowCount();
        if (!$n) {
            fail('Nothing damaged to write off.');
        }
        DB::insert('pb_equipment_moves', ['equipment_id' => $id, 'move' => 'write_off', 'qty' => -1, 'note' => 'Written off', 'user_id' => Auth::id()]);
        return 'One unit written off.';
    },
]);
crud_handle($def);

$moves = DB::all('SELECT m.*, e.name, u.full_name FROM pb_equipment_moves m JOIN pb_equipment e ON e.id = m.equipment_id LEFT JOIN users u ON u.id = m.user_id ORDER BY m.id DESC LIMIT 25');
layout_start('Equipment', ['subtitle' => 'Paddles, balls and machines for rent', 'actions' => page_btn('pb.rentals', [], 'Rentals', 'btn-outline-secondary', 'bag-check')]);
echo crud_render($def);
?>
<div class="card"><div class="card-header"><i class="bi bi-clock-history"></i> Latest movements</div><ul class="list-tight">
  <?php foreach ($moves as $m): ?><li><span><?= h($m['name']) ?>: <?= h(ucwords(str_replace('_', ' ', $m['move']))) ?><span class="sub"><?= h($m['note'] ?? '') ?></span></span><span class="small text-muted text-end"><?= h(fdatetime($m['created_at'])) ?><br><?= h($m['full_name'] ?? '') ?></span></li><?php endforeach; ?>
</ul><?php if (!$moves): ?><?= empty_state('No movements yet.', 'clock-history') ?><?php endif; ?></div>
<?php
layout_end();
