<?php
declare(strict_types=1);

/** Notifications: every logged-in user sees theirs (their own, and those of the pages and businesses they work with) */

if (g('a') === 'count') {
    $unread = Notify::visible(100, true);
    json_out(['count' => count($unread), 'latest' => $unread[0]['title'] ?? null]);
}
ops_actions([
    'read_all' => function () {
        Notify::markRead(array_column(Notify::visible(300, true), 'id'));
        return 'Everything is marked as read.';
    },
    'open' => function () {
        $id = (int)p('id');
        $n = array_values(array_filter(Notify::visible(300), fn($x) => (int)$x['id'] === $id))[0] ?? null;
        if (!$n) {
            fail('Notification not found.');
        }
        Notify::markRead([$id]);
        return ['redirect' => Notify::link($n) ?: url('ops.notifications')];
    },
]);

$tab = g('tab', 'unread') === 'all' ? 'all' : 'unread';
$rows = Notify::visible(150, $tab === 'unread');
$icons = ['booking_new' => 'calendar-plus', 'booking_confirmed' => 'calendar-check', 'booking_cancelled' => 'calendar-x', 'court_soon' => 'alarm', 'overtime' => 'hourglass-split',
    'job_assigned' => 'droplet', 'job_ready' => 'car-front', 'order_new' => 'cup-hot', 'order_ready' => 'check2-square', 'rider_assigned' => 'bicycle',
    'delivery_delivered' => 'box2-heart', 'delivery_failed' => 'exclamation-triangle', 'low_stock' => 'boxes', 'approval' => 'shield-check', 'payment_review' => 'phone',
    'rental_open' => 'bag'];
layout_start('Notifications', ['actions' => $rows && $tab === 'unread' ? act_btn('read_all', 'Mark all as read', [], 'btn-outline-secondary', 'check2-all') : '']);
echo ops_tabs(['unread' => 'Unread', 'all' => 'Last 14 days'], $tab);
?>
<div class="card">
  <?php if (!$rows): ?><?= empty_state($tab === 'unread' ? 'You are all caught up.' : 'No notifications in the last 14 days.', 'bell') ?><?php endif; ?>
  <?php foreach ($rows as $n): ?>
    <div class="note-item <?= $n['read_at'] ? '' : 'unread' ?>">
      <span class="ico"><i class="bi bi-<?= h($icons[$n['event']] ?? 'bell') ?>"></i></span>
      <div><div class="fw-semibold"><?= h($n['title']) ?></div><div class="small text-muted"><?= h($n['body'] ?? '') ?></div>
        <div class="small mt-1"><?= $n['business'] ? MB::bizLabel($n['business']) . ' <span class="text-muted ms-2">' : '<span class="text-muted">' ?><?= h(fdatetime($n['created_at'])) ?></span></div></div>
      <div class="text-end"><?= Notify::link($n) ? act_btn('open', 'Open', ['id' => $n['id']], 'btn-outline-primary', 'box-arrow-up-right') : '' ?></div>
    </div>
  <?php endforeach; ?>
</div>
<?php
layout_end();
