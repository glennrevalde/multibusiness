<?php
declare(strict_types=1);

/**
 * Track: an online coffee order by its private link (?t=), or a court booking by its reference and the mobile number
 * it was made with. Updates by itself while the order is moving.
 */
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/views/layout.php';
require __DIR__ . '/views/ops.php';
require __DIR__ . '/views/public_layout.php';
verify_csrf();
PublicSite::boot();

$token = preg_replace('/[^a-f0-9]/', '', (string)g('t'));
$ref = strtoupper(trim((string)(g('ref') ?: p('ref'))));
$mobile = preg_replace('/[^0-9+]/', '', (string)p('mobile'));
$cust = PublicSite::customer();
$order = $token !== '' ? DB::row('SELECT o.*, d.status AS dstatus, d.rider_id, d.delivered_at, d.failed_reason, e.full_name AS rider FROM cf_orders o LEFT JOIN cf_deliveries d ON d.order_id = o.id LEFT JOIN mb_employees e ON e.id = d.rider_id WHERE o.track_token = :t', ['t' => $token]) : null;
$booking = null;
if ($ref !== '' && str_starts_with($ref, 'PB')) {
    $r = DB::row('SELECT r.*, c.mobile, ct.name AS court FROM pb_reservations r JOIN customers c ON c.id = r.customer_id JOIN pb_courts ct ON ct.id = r.court_id WHERE r.ref_no = :r', ['r' => $ref]);
    $mine = $r && (in_array((int)$r['id'], (array)($_SESSION['pub_bookings'] ?? []), true) || ($cust && (int)$cust['id'] === (int)$r['customer_id'])
        || ($mobile !== '' && substr(preg_replace('/\D/', '', (string)$r['mobile']), -10) === substr(preg_replace('/\D/', '', $mobile), -10)));
    if ($r && $mine) {
        $booking = $r;
    } elseif (is_post()) {
        $GLOBALS['FORM_ERROR'] = 'No booking matches that reference and mobile number.';
    }
}

pub_start('Track', 'track');
if ($order):
    $steps = $order['order_type'] === 'delivery'
        ? ['pending' => 'Received', 'accepted' => 'Accepted', 'preparing' => 'Being prepared', 'ready' => 'Ready', 'out_for_delivery' => 'On the way', 'delivered' => 'Delivered']
        : ['pending' => 'Received', 'accepted' => 'Accepted', 'preparing' => 'Being prepared', 'ready' => 'Ready for pickup', 'completed' => 'Picked up'];
    $now = $order['status'];
    if ($order['order_type'] === 'delivery' && in_array($order['dstatus'], ['picked_up', 'out_for_delivery'], true)) {
        $now = 'out_for_delivery';
    }
    if ($order['order_type'] === 'delivery' && ($order['dstatus'] === 'delivered' || $order['status'] === 'completed')) {
        $now = 'delivered';
    }
    if ($now === 'served') {
        $now = $order['order_type'] === 'delivery' ? 'ready' : 'completed';
    }
    $keys = array_keys($steps);
    $pos = array_search($now, $keys, true);
    $items = DB::all("SELECT * FROM cf_order_items WHERE order_id = :o AND status <> 'cancelled'", ['o' => $order['id']]);
    $pay = DB::value("SELECT t.status FROM bl_tenders t JOIN bl_allocations a ON a.tender_id = t.id JOIN bl_invoices i ON i.id = a.invoice_id WHERE i.source_type = 'cf_order' AND i.source_id = :o ORDER BY t.id DESC LIMIT 1", ['o' => $order['id']]);
    $live = !in_array($order['status'], ['completed', 'cancelled'], true) && $now !== 'delivered';
    ?>
    <h1 class="pub-h">Order <?= h($order['order_no']) ?></h1>
    <p class="pub-sub"><?= h(CF::ORDER_TYPES[$order['order_type']] ?? '') ?>, placed <?= h(date('g:i A', strtotime($order['created_at']))) ?><?= $order['pickup_at'] ? ', pickup at ' . h(date('g:i A', strtotime($order['pickup_at']))) : '' ?></p>
    <div class="row g-4">
      <div class="col-md-6"><div class="card"><div class="card-body">
        <?php if ($order['status'] === 'cancelled'): ?><div class="alert alert-secondary mb-0">This order was cancelled<?= $order['cancel_reason'] ? ': ' . h($order['cancel_reason']) : '' ?>. Anything paid is refunded by our cashier.</div>
        <?php else: ?><ul class="track-line"><?php foreach ($keys as $i => $k): ?><li class="<?= $pos !== false && $i < $pos ? 'done' : ($i === $pos ? ($live ? 'now' : 'done') : '') ?>"><?= h($steps[$k]) ?><?= $k === 'out_for_delivery' && $order['rider'] ? '<div class="small text-muted">Rider: ' . h($order['rider']) . '</div>' : '' ?></li><?php endforeach; ?></ul>
          <?php if ($order['failed_reason']): ?><div class="alert alert-warning mt-2 mb-0">Delivery problem: <?= h($order['failed_reason']) ?>. We will call you.</div><?php endif; ?>
        <?php endif; ?>
        <?php if ($pay === 'pending_review'): ?><p class="small text-muted mt-3 mb-0"><i class="bi bi-hourglass-split"></i> Your payment reference is being checked.</p><?php elseif ($pay === 'rejected'): ?><p class="small text-danger mt-3 mb-0">We could not match your payment reference. Please call us.</p><?php endif; ?>
      </div></div></div>
      <div class="col-md-6"><div class="card"><div class="card-body">
        <?php foreach ($items as $it): ?><div class="d-flex justify-content-between py-1 border-bottom"><span><?= (int)$it['qty'] ?> x <?= h(trim($it['name'] . ' ' . $it['variant_name'] . ' ' . $it['temp'])) ?></span><span class="num"><?= h(money($it['amount'])) ?></span></div><?php endforeach; ?>
        <?php if ((float)$order['discount'] > 0): ?><div class="d-flex justify-content-between py-1"><span>Discount <span class="small text-muted"><?= h($order['promo_note'] ?? '') ?></span></span><span class="num">-<?= h(money($order['discount'])) ?></span></div><?php endif; ?>
        <?php if ((float)$order['delivery_fee'] > 0): ?><div class="d-flex justify-content-between py-1"><span>Delivery</span><span class="num"><?= h(money($order['delivery_fee'])) ?></span></div><?php endif; ?>
        <div class="d-flex justify-content-between pt-2"><strong>Total</strong><strong class="num"><?= h(peso($order['total'])) ?></strong></div>
      </div></div></div>
    </div>
    <?php if ($live): ?><script>setTimeout(() => location.reload(), 15000);</script><?php endif; ?>
<?php elseif ($booking): ?>
    <h1 class="pub-h">Booking <?= h($booking['ref_no']) ?></h1>
    <p class="pub-sub"><?= h($booking['court']) ?>, <?= h(date('l, F j, Y', strtotime($booking['starts_at']))) ?>, <?= h(MB::time($booking['starts_at']) . ' - ' . MB::time($booking['ends_at'])) ?></p>
    <div class="card" style="max-width:640px"><div class="card-body">
      <dl class="dl"><?= dl_row('Status', MB::status($booking['status'], in_array($booking['status'], ['held', 'pending_payment', 'in_progress'], true))) ?><?= dl_row('Total', h(peso($booking['total']))) ?>
        <?php $inv = Billing::invoiceFor('pb_reservation', (int)$booking['id']); ?><?php if ($inv): ?><?= dl_row('Paid', h(peso($inv['paid']))) ?><?= dl_row('Balance', h(peso($inv['balance']))) ?><?php endif; ?></dl>
      <?php if (in_array($booking['status'], ['held', 'pending_payment'], true)): ?><a class="btn btn-primary mt-3" href="<?= h(PublicSite::url('book.php', ['pay' => $booking['id']])) ?>">Pay the deposit</a><?php endif; ?>
      <?php if ($cust): ?><a class="btn btn-outline-secondary mt-3" href="<?= h(PublicSite::url('portal.php')) ?>">My bookings</a><?php endif; ?>
    </div></div>
<?php else: ?>
    <h1 class="pub-h">Track</h1>
    <p class="pub-sub">Coffee orders open from the link you got when ordering. For a court booking, enter its reference and your mobile number.</p>
    <div class="card" style="max-width:520px"><div class="card-body">
      <form method="post"><?= csrf_field() ?>
        <label class="form-label">Booking reference</label><input class="form-control mono mb-2" name="ref" placeholder="PB-000123" value="<?= h($ref) ?>" required>
        <label class="form-label">Mobile number</label><input class="form-control mb-3" name="mobile" inputmode="tel" required>
        <button class="btn btn-primary">Find my booking</button></form></div></div>
<?php endif;
pub_end();
