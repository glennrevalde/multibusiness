<?php
declare(strict_types=1);

/** Customer portal: sign in or create an account; upcoming and past bookings, orders, car washes, invoices and points. */
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/views/layout.php';
require __DIR__ . '/views/ops.php';
require __DIR__ . '/views/public_layout.php';
verify_csrf();
PublicSite::boot();

if (is_post()) {
    try {
        switch (p('act')) {
            case 'login':
                PublicSite::throttle('login', 8);
                PublicSite::login((string)p('email'), (string)p('password'));
                redirect(PublicSite::url('portal.php'));
            case 'register':
                PublicSite::throttle('register', 3);
                if ((string)p('password') !== (string)p('password2')) {
                    fail('The two passwords are not the same.');
                }
                PublicSite::register((string)p('name'), (string)p('mobile'), (string)p('email'), (string)p('password'));
                flash('success', 'Welcome! Your account is ready.');
                redirect(PublicSite::url('portal.php'));
            case 'logout':
                PublicSite::logout();
                redirect(PublicSite::url('portal.php'));
            case 'cancel':
                $c = PublicSite::customer();
                $r = $c ? DB::row('SELECT * FROM pb_reservations WHERE id = :id AND customer_id = :c', ['id' => pint('id'), 'c' => $c['id']]) : null;
                if (!$r) {
                    fail('Booking not found.');
                }
                $fee = PB::cancelFee($r);
                PB::cancel((int)$r['id'], 'Cancelled by the customer online');
                flash('success', 'Booking ' . $r['ref_no'] . ' cancelled.' . ($fee > 0 ? ' A late cancellation fee of ' . money($fee) . ' applies.' : '') . ' Any refund is handled by our cashier.');
                redirect(PublicSite::url('portal.php'));
        }
    } catch (UserError $e) {
        $GLOBALS['FORM_ERROR'] = $e->getMessage();
    }
}

$c = PublicSite::customer();
if (!$c) {
    pub_start('Sign in', 'portal');
    ?>
    <h1 class="pub-h">Your account</h1>
    <p class="pub-sub">See your bookings, orders, washes and points in one place.</p>
    <div class="row g-4">
      <div class="col-md-5"><div class="card"><div class="card-body">
        <h2 class="h5">Sign in</h2>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="login">
          <label class="form-label">Email</label><input class="form-control mb-2" type="email" name="email" required autocomplete="username" value="<?= h(p('act') === 'login' ? p('email') : '') ?>">
          <label class="form-label">Password</label><div class="pw-wrap mb-3"><input class="form-control" type="password" name="password" required autocomplete="current-password"><button type="button" class="pw-toggle" aria-label="Show password"><i class="bi bi-eye"></i></button></div>
          <button class="btn btn-primary">Sign in</button></form></div></div></div>
      <div class="col-md-7"><div class="card"><div class="card-body">
        <h2 class="h5">Create an account</h2>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="register">
          <div class="row g-2">
            <div class="col-sm-6"><label class="form-label">Name</label><input class="form-control" name="name" required autocomplete="name" value="<?= h(p('act') === 'register' ? p('name') : '') ?>"></div>
            <div class="col-sm-6"><label class="form-label">Mobile</label><input class="form-control" name="mobile" required inputmode="tel" value="<?= h(p('act') === 'register' ? p('mobile') : '') ?>"></div>
            <div class="col-12"><label class="form-label">Email</label><input class="form-control" type="email" name="email" required autocomplete="email" value="<?= h(p('act') === 'register' ? p('email') : '') ?>"></div>
            <div class="col-sm-6"><label class="form-label">Password</label><input class="form-control" type="password" name="password" required minlength="8" autocomplete="new-password"></div>
            <div class="col-sm-6"><label class="form-label">Password again</label><input class="form-control" type="password" name="password2" required minlength="8" autocomplete="new-password"></div>
            <div class="col-12"><label class="form-check small"><input class="form-check-input" type="checkbox" name="consent" value="1"> <span class="form-check-label">Send me promotions and member news</span></label></div>
          </div>
          <button class="btn btn-outline-primary mt-2">Create account</button>
          <p class="small text-muted mt-2 mb-0">If you already visited us, use the mobile number you gave at the counter: your bookings, washes and points are linked to your account.</p></form></div></div></div>
    </div>
    <?php
    pub_end();
    exit;
}

$cid = (int)$c['id'];
$up = DB::all("SELECT r.*, ct.name AS court FROM pb_reservations r JOIN pb_courts ct ON ct.id = r.court_id WHERE r.customer_id = :c AND r.ends_at >= :n AND r.status IN ('held','pending_payment','confirmed','checked_in','in_progress') ORDER BY r.starts_at", ['c' => $cid, 'n' => MB::now()]);
$past = DB::all("SELECT r.*, ct.name AS court FROM pb_reservations r JOIN pb_courts ct ON ct.id = r.court_id WHERE r.customer_id = :c AND (r.ends_at < :n OR r.status IN ('completed','cancelled','no_show','expired')) ORDER BY r.starts_at DESC LIMIT 10", ['c' => $cid, 'n' => MB::now()]);
$orders = DB::all("SELECT * FROM cf_orders WHERE customer_id = :c AND status <> 'parked' ORDER BY id DESC LIMIT 10", ['c' => $cid]);
$jobs = DB::all("SELECT j.*, (SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM cw_job_services WHERE job_id = j.id AND is_void = 0) AS services FROM cw_jobs j WHERE j.customer_id = :c ORDER BY j.id DESC LIMIT 10", ['c' => $cid]);
$owed = (float)DB::value("SELECT COALESCE(SUM(balance),0) FROM bl_invoices WHERE customer_id = :c AND status IN ('open','partial')", ['c' => $cid]);
$mem = PB::membership($cid, date('Y-m-d', MB::ts()));
pub_start('My account', 'portal');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2"><div><h1 class="pub-h">Hi, <?= h(explode(' ', $c['name'])[0]) ?></h1><p class="pub-sub"><?= h($c['login_email']) ?></p></div>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="logout"><button class="btn btn-sm btn-outline-secondary">Sign out</button></form></div>
<div class="figures">
  <div class="stat" data-accent="cf"><div class="label">Points</div><div class="value"><?= h(qty(Billing::points($cid))) ?></div><div class="note">Worth <?= h(peso(Billing::points($cid) * MB::settingNum('cf_loyalty_point_value'))) ?> at the coffee shop</div></div>
  <div class="stat" data-accent="pb"><div class="label">Membership</div><div class="value" style="font-size:1.3rem"><?= $mem ? h($mem['plan_name']) : 'None' ?></div><div class="note"><?= $mem ? 'Until ' . h(fdate($mem['ends_on'])) . ', ' . h(qty(max(0, (float)$mem['hours_included'] - (float)$mem['hours_used']))) . ' court hours left' : 'Ask at the front desk' ?></div></div>
  <div class="stat" data-accent="warn"><div class="label">Balance</div><div class="value"><?= h(peso($owed)) ?></div><div class="note"><?= $owed > 0 ? 'Pay at the counter or online' : 'Nothing due' ?></div></div>
</div>
<div class="row g-4">
  <div class="col-lg-6">
    <div class="card mb-3"><div class="card-header"><i class="bi bi-grid-3x3"></i> Upcoming courts <a class="ms-auto btn btn-sm btn-primary" href="<?= h(PublicSite::url('book.php')) ?>">Book</a></div><ul class="list-tight">
      <?php foreach ($up as $r): ?><li><span><span class="ref"><?= h($r['ref_no']) ?></span> <?= h($r['court']) ?><span class="sub"><?= h(date('D M j, g:i A', strtotime($r['starts_at']))) ?> - <?= h(MB::time($r['ends_at'])) ?></span></span>
        <span class="d-flex align-items-center gap-2"><?= MB::status($r['status']) ?><?php if (in_array($r['status'], ['held', 'pending_payment'], true)): ?><a class="btn btn-sm btn-outline-primary" href="<?= h(PublicSite::url('book.php', ['pay' => $r['id']])) ?>">Pay</a><?php endif; ?>
          <?php if (in_array($r['status'], ['held', 'pending_payment', 'confirmed'], true)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-link text-danger" data-confirm="Cancel booking <?= h($r['ref_no']) ?>?<?= PB::cancelFee($r) > 0 ? ' A late cancellation fee of ' . h(money(PB::cancelFee($r))) . ' applies.' : '' ?>">Cancel</button></form><?php endif; ?></span></li><?php endforeach; ?>
    </ul><?php if (!$up): ?><?= empty_state('No upcoming bookings.', 'calendar') ?><?php endif; ?></div>
    <div class="card"><div class="card-header"><i class="bi bi-clock-history"></i> Past courts</div><ul class="list-tight">
      <?php foreach ($past as $r): ?><li><span><?= h($r['court']) ?><span class="sub"><?= h(date('D M j, g:i A', strtotime($r['starts_at']))) ?></span></span><?= MB::status($r['status']) ?></li><?php endforeach; ?>
    </ul><?php if (!$past): ?><?= empty_state('Nothing yet.', 'clock') ?><?php endif; ?></div>
  </div>
  <div class="col-lg-6">
    <div class="card mb-3"><div class="card-header"><i class="bi bi-cup-hot"></i> Coffee orders <a class="ms-auto btn btn-sm btn-outline-primary" href="<?= h(PublicSite::url('order.php')) ?>">Order</a></div><ul class="list-tight">
      <?php foreach ($orders as $o): ?><li><span><a class="ref" href="<?= h(PublicSite::url('track.php', ['t' => $o['track_token']])) ?>"><?= h($o['order_no']) ?></a><span class="sub"><?= h(date('M j, g:i A', strtotime($o['created_at'])) . ', ' . (CF::ORDER_TYPES[$o['order_type']] ?? '')) ?></span></span><span class="text-end"><span class="num"><?= h(money($o['total'])) ?></span><br><?= MB::status($o['status']) ?></span></li><?php endforeach; ?>
    </ul><?php if (!$orders): ?><?= empty_state('No orders yet.', 'cup') ?><?php endif; ?></div>
    <div class="card"><div class="card-header"><i class="bi bi-droplet"></i> Car washes</div><ul class="list-tight">
      <?php foreach ($jobs as $j): ?><li><span><span class="plate"><?= h($j['plate_no']) ?></span> <?= h($j['services'] ?? '') ?><span class="sub"><?= h(date('M j, g:i A', strtotime($j['arrived_at']))) ?></span></span><?= MB::status($j['status'], !in_array($j['status'], ['released', 'cancelled'], true)) ?></li><?php endforeach; ?>
    </ul><?php if (!$jobs): ?><?= empty_state('No washes yet.', 'droplet') ?><?php endif; ?></div>
  </div>
</div>
<?php
pub_end();
