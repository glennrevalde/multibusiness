<?php
declare(strict_types=1);

/** Operations Settings: the rules the three businesses run by (booking policy, deposits, loyalty, receipts, online channels). */
$pageKey = 'mbs.settings';
$groups = [
    'Tax and receipts' => [
        'vat_registered' => ['VAT registered', 'check', 'Invoices show VAT and the VAT lines on receipts'],
        'prices_include_vat' => ['Prices include VAT', 'check', 'Rates and menu prices are VAT-inclusive'],
        'receipt_width' => ['Receipt paper', ['58' => '58 mm roll', '80' => '80 mm roll', 'a4' => 'A4 sheet']],
        'receipt_permit' => ['BIR permit / accreditation line', 'text', 'Printed only when filled in'],
        'receipt_footer' => ['Receipt footer', 'textarea'],
    ],
    'Pickleball' => [
        'pb_slot_minutes' => ['Booking step (minutes)', [15 => '15', 30 => '30', 60 => '60']],
        'pb_min_minutes' => ['Shortest booking (minutes)', 'int'], 'pb_max_minutes' => ['Longest booking (minutes)', 'int'],
        'pb_advance_days' => ['Book up to (days ahead)', 'int', 'Members may book further ahead (Membership Plans)'],
        'pb_hold_minutes' => ['Online hold for payment (minutes)', 'int'],
        'pb_deposit_pct' => ['Deposit to confirm (%)', 'int'], 'pb_deposit_refundable' => ['Deposit refundable within the free cancellation time', 'check'],
        'pb_cancel_free_hours' => ['Free cancellation until (hours before)', 'int'], 'pb_cancel_fee_pct' => ['Late cancellation fee (% of court time)', 'int'],
        'pb_no_show_fee_pct' => ['No-show fee (% of court time)', 'int'], 'pb_overtime_grace' => ['Overtime grace (minutes)', 'int'],
        'pb_turnover_minutes' => ['Turnover between games (minutes)', 'int'], 'pb_extra_player_fee' => ['Fee per extra player', 'money'], 'pb_coach_rate' => ['Coach per hour', 'money'],
    ],
    'Carwash' => ['cw_open_bays_first' => ['Suggest free bays before queueing', 'check']],
    'Coffee shop and loyalty' => [
        'cf_guest_checkout' => ['Online orders without an account', 'check'], 'cf_pickup_lead_minutes' => ['Earliest pickup (minutes after ordering)', 'int'],
        'cf_loyalty_peso_per_point' => ['Pesos spent for one point', 'money'], 'cf_loyalty_point_value' => ['Pesos a point is worth', 'money'],
        'cf_birthday_points' => ['Birthday points', 'int'], 'cf_max_redeem_pct' => ['Most of an order paid with points (%)', 'int'],
    ],
    'Cashier, staff and stock' => [
        'default_float' => ['Starting cash of a drawer', 'money'], 'hr_late_grace' => ['Late after (minutes past the shift start)', 'int'],
        'usage_approval_amount' => ['Wastage needing approval above', 'money'], 'wastage_account_code' => ['Wastage account code', 'text'],
        'bank_account_code' => ['Bank account code for transfers', 'text'],
    ],
    'Online channels' => [
        'online_booking' => ['Online court booking', 'check'], 'online_ordering' => ['Online coffee ordering', 'check'],
        'public_company_code' => ['Company code in public links', 'text', 'Used as ?c= on the booking and ordering pages when there are several companies'],
        'pay_instructions' => ['How to pay online (shown on the booking and ordering pages)', 'textarea'],
        'gateway_enabled' => ['Payment gateway callbacks', 'check'], 'gateway_secret' => ['Gateway shared secret', 'secret', 'Signs the gateway callback (HMAC SHA-256)'],
        'notify_email' => ['Email notifications', 'check'], 'notify_sms' => ['SMS notifications', 'check'],
    ],
];
ops_actions(['save' => function () use ($pageKey, $groups) {
    Access::require($pageKey, 'edit');
    $changes = [];
    foreach ($groups as $fields) {
        foreach ($fields as $k => $f) {
            $type = is_array($f[1]) ? 'select' : $f[1];
            $raw = $_POST['s'][$k] ?? null;
            if ($type === 'secret' && trim((string)$raw) === '') {
                continue;
            }
            $v = match ($type) {
                'check' => $raw ? '1' : '0',
                'int' => (string)max(0, (int)$raw),
                'money' => (string)max(0, to_num($raw)),
                'select' => array_key_exists((string)$raw, $f[1]) ? (string)$raw : MB::setting($k),
                default => mb_substr(trim((string)$raw), 0, 500),
            };
            if ($v !== MB::setting($k)) {
                $changes[] = ['field' => $k, 'old' => $type === 'secret' ? '***' : MB::setting($k), 'new' => $type === 'secret' ? '***' : $v];
                Settings::set('mb_' . $k, $v);
            }
        }
    }
    if ((int)($_POST['s']['pb_min_minutes'] ?? 60) > (int)($_POST['s']['pb_max_minutes'] ?? 240)) {
        fail('The shortest booking cannot be longer than the longest.');
    }
    Audit::log('update', 'mbs', 'settings', null, 'Operations settings', ['page_key' => $pageKey, 'changes' => $changes]);
    return $changes ? count($changes) . ' setting' . (count($changes) === 1 ? '' : 's') . ' saved.' : 'Nothing changed.';
}]);
$edit = Access::can($pageKey, 'edit');
layout_start('Operations Settings', ['subtitle' => 'Rules shared by the courts, the carwash and the coffee shop']);
?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="save">
<div class="row g-3">
<?php foreach ($groups as $gname => $fields): ?>
  <div class="col-lg-6"><div class="card h-100"><div class="card-header"><?= h($gname) ?></div><div class="card-body"><div class="row g-3">
  <?php foreach ($fields as $k => $f): $type = is_array($f[1]) ? 'select' : $f[1]; $v = MB::setting($k); ?>
    <?php if ($type === 'check'): ?>
      <div class="col-12"><label class="form-check"><input class="form-check-input" type="checkbox" name="s[<?= h($k) ?>]" value="1" <?= $v === '1' ? 'checked' : '' ?> <?= $edit ? '' : 'disabled' ?>> <span class="form-check-label"><?= h($f[0]) ?></span></label><?= isset($f[2]) ? '<div class="form-text">' . h($f[2]) . '</div>' : '' ?></div>
    <?php else: ?>
      <div class="<?= $type === 'textarea' || $type === 'text' || $type === 'secret' ? 'col-12' : 'col-sm-6' ?>"><label class="form-label" for="s_<?= h($k) ?>"><?= h($f[0]) ?></label>
        <?php if ($type === 'select'): ?><select class="form-select" id="s_<?= h($k) ?>" name="s[<?= h($k) ?>]" <?= $edit ? '' : 'disabled' ?>><?= options($f[1], $v) ?></select>
        <?php elseif ($type === 'textarea'): ?><textarea class="form-control" id="s_<?= h($k) ?>" name="s[<?= h($k) ?>]" rows="2" <?= $edit ? '' : 'disabled' ?>><?= h($v) ?></textarea>
        <?php elseif ($type === 'secret'): ?><input class="form-control" type="password" id="s_<?= h($k) ?>" name="s[<?= h($k) ?>]" autocomplete="new-password" placeholder="<?= $v !== '' ? 'Set (leave empty to keep)' : 'Not set' ?>" <?= $edit ? '' : 'disabled' ?>>
        <?php else: ?><input class="form-control<?= in_array($type, ['int', 'money'], true) ? ' text-end' : '' ?>" id="s_<?= h($k) ?>" name="s[<?= h($k) ?>]" value="<?= h($v) ?>" <?= in_array($type, ['int', 'money'], true) ? 'inputmode="decimal"' : '' ?> <?= $edit ? '' : 'disabled' ?>><?php endif; ?>
        <?= isset($f[2]) ? '<div class="form-text">' . h($f[2]) . '</div>' : '' ?></div>
    <?php endif; ?>
  <?php endforeach; ?></div></div></div></div>
<?php endforeach; ?>
</div>
<?php if ($edit): ?><div class="sticky-save"><button class="btn btn-primary"><i class="bi bi-check2"></i> Save settings</button></div><?php endif; ?></form>
<?php
layout_end();
