<?php
declare(strict_types=1);

/**
 * Online court booking: pick a day, a length and a free time on a court; give a name and mobile (or sign in); the
 * booking is held while the deposit is paid by e-wallet or bank and its reference sent; a cashier verifies it and the
 * booking is confirmed. Two people choosing the same slot at once: the slot table lets only the first one through.
 */
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/views/layout.php';
require __DIR__ . '/views/ops.php';
require __DIR__ . '/views/public_layout.php';
verify_csrf();
PublicSite::boot();

if (!MB::enabled('pb') || MB::setting('online_booking') !== '1' || !(int)(MB::biz('pb')['online_enabled'] ?? 0)) {
    pub_start('Book a court');
    echo '<div class="card"><div class="card-body">' . empty_state('Online booking is closed at the moment. Please call or visit the front desk.', 'calendar-x') . '</div></div>';
    pub_end();
    exit;
}

$cust = PublicSite::customer();
$slotMin = PB::slot();
$advance = (int)MB::setting('pb_advance_days');
if ($cust && ($m = PB::membership((int)$cust['id'], date('Y-m-d', MB::ts())))) {
    $advance = max($advance, (int)$m['advance_days']);
}
$date = (string)g('date', date('Y-m-d', MB::ts()));
if (!valid_date($date) || $date < date('Y-m-d', MB::ts()) || $date > date('Y-m-d', MB::ts() + $advance * 86400)) {
    $date = date('Y-m-d', MB::ts());
}
$mins = in_array((int)g('mins', '60'), [60, 90, 120, 180], true) ? (int)g('mins', '60') : 60;
$mine = (array)($_SESSION['pub_bookings'] ?? []);

/** A booking this browser made (or the signed-in customer's) */
$own = function (int $id) use ($mine, $cust): ?array {
    $r = PB::get($id);
    if (!$r) {
        return null;
    }
    return in_array($id, $mine, true) || ($cust && (int)$r['customer_id'] === (int)$cust['id']) ? $r : null;
};

if (is_post()) {
    try {
        if (p('act') === 'book') {
            PublicSite::throttle('book', 4);
            $court = pint('court_id');
            $start = (string)p('start');
            $m = in_array(pint('mins'), [60, 90, 120, 180], true) ? pint('mins') : 60;
            if (!$court || !strtotime($start)) {
                fail('Choose a court and a time.');
            }
            if (!p('agree')) {
                fail('Please accept the booking and cancellation policy.');
            }
            $cid = PublicSite::formCustomer();
            [$id] = PB::book(['court_id' => $court, 'customer_id' => $cid, 'start' => date('Y-m-d H:i', strtotime($start)), 'minutes' => $m,
                'players' => max(2, min(8, pint('players') ?: 4)), 'channel' => 'online', 'notes' => mb_substr(trim((string)p('notes')), 0, 200)]);
            $_SESSION['pub_bookings'][] = $id;
            redirect(PublicSite::url('book.php', ['pay' => $id]));
        }
        if (p('act') === 'pay') {
            PublicSite::throttle('pay', 6);
            $r = $own(pint('id'));
            if (!$r || !in_array($r['status'], ['held', 'pending_payment'], true)) {
                fail('This booking is no longer waiting for payment.');
            }
            $inv = Billing::invoiceFor('pb_reservation', (int)$r['id']);
            $methods = PublicSite::onlineMethods();
            $mid = pint('method_id');
            if (!isset($methods[$mid])) {
                fail('Choose how you paid.');
            }
            $amt = to_num(p('amount'));
            $need = min((float)$r['deposit_required'], (float)$inv['balance']);
            if ($amt + 0.004 < $need || $amt > (float)$inv['balance'] + 0.004) {
                fail('Send at least the deposit of ' . money($need) . ' and at most the balance of ' . money($inv['balance']) . '.');
            }
            $proof = MB::saveUpload('proof', 'payments');
            Billing::collect(['customer_id' => (int)$r['customer_id'], 'allocations' => [(int)$inv['id'] => $amt], 'channel' => 'online', 'idem' => (string)p('idem'), 'proof_file' => $proof,
                'tenders' => [['method_id' => $mid, 'amount' => $amt, 'reference' => mb_substr(trim((string)p('reference')), 0, 60), 'review' => true]]]);
            redirect(PublicSite::url('book.php', ['done' => $r['id']]));
        }
    } catch (UserError $e) {
        $GLOBALS['FORM_ERROR'] = $e->getMessage();
    }
}

// ---------------------------------------------------------------- pay the deposit
if (($pid = gint('pay') ?: (p('act') === 'pay' ? pint('id') : 0)) && ($r = $own($pid))) {
    $inv = Billing::invoiceFor('pb_reservation', $pid);
    pub_start('Pay the deposit', 'book');
    ?>
    <div class="steps"><span class="done">Time</span><span class="done">Details</span><span class="on">Deposit</span><span>Confirmed</span></div>
    <?php if (in_array($r['status'], ['held', 'pending_payment'], true) && $inv): ?>
    <div class="row g-4">
      <div class="col-lg-5"><div class="card"><div class="card-body">
        <h1 class="pub-h">Booking <?= h($r['ref_no']) ?></h1>
        <p class="pub-sub mb-2"><?= h($r['court_name']) ?>, <?= h(date('l, F j', strtotime($r['starts_at']))) ?>, <?= h(MB::time($r['starts_at']) . ' - ' . MB::time($r['ends_at'])) ?></p>
        <?php if ($r['hold_expires_at']): ?><p class="mb-3">The court is held for you for <strong class="mono" data-left="<?= ms($r['hold_expires_at']) ?>"></strong>. Send the deposit before then.</p><?php endif; ?>
        <div class="pay-sum mb-3"><span>Total</span><span class="num"><?= h(peso($r['total'])) ?></span><span>Deposit to confirm</span><span class="grand"><?= h(peso($r['deposit_required'])) ?></span></div>
        <div class="small text-muted mb-1">Pay to</div><div class="pay-box"><?= h(MB::setting('pay_instructions')) ?></div>
      </div></div></div>
      <div class="col-lg-7"><div class="card"><div class="card-body">
        <h2 class="h5">Send the payment reference</h2>
        <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="act" value="pay"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><?= MB::keyField() ?>
          <div class="row g-3">
            <div class="col-sm-6"><label class="form-label">Paid with</label><select class="form-select" name="method_id" required><?= options(array_map(fn($m) => $m['name'], PublicSite::onlineMethods())) ?></select></div>
            <div class="col-sm-6"><label class="form-label">Amount sent</label><input class="form-control text-end" name="amount" inputmode="decimal" value="<?= h(number_format((float)$r['deposit_required'], 2, '.', '')) ?>" required></div>
            <div class="col-12"><label class="form-label">Reference number</label><input class="form-control mono" name="reference" required maxlength="60" placeholder="From your GCash, Maya or bank receipt" autocomplete="off"></div>
            <div class="col-12"><label class="form-label">Screenshot of the payment (optional)</label><input class="form-control" type="file" name="proof" accept="image/*"></div>
          </div>
          <button class="btn btn-primary btn-lg mt-3">Send for verification</button>
          <p class="small text-muted mt-2 mb-0">Our cashier checks the reference against the account and confirms your booking, usually within minutes during opening hours.</p></form>
      </div></div></div>
    </div>
    <?php else: ?>
    <div class="card"><div class="card-body"><?= empty_state('Booking ' . $r['ref_no'] . ' is ' . strtolower(MB::statusText($r['status'])) . '.', 'calendar-check') ?>
      <div class="text-center"><a class="btn btn-outline-secondary" href="<?= h(PublicSite::url('book.php')) ?>">Book another time</a></div></div></div>
    <?php endif; ?>
    <?php
    pub_end();
    exit;
}

// ---------------------------------------------------------------- confirmation
if (($did = gint('done')) && ($r = $own($did))) {
    $waiting = (int)DB::value("SELECT COUNT(*) FROM bl_tenders t JOIN bl_allocations a ON a.tender_id = t.id JOIN bl_invoices i ON i.id = a.invoice_id WHERE i.source_type = 'pb_reservation' AND i.source_id = :r AND t.status = 'pending_review'", ['r' => $did]);
    pub_start('Booking ' . $r['ref_no'], 'book');
    ?>
    <div class="steps"><span class="done">Time</span><span class="done">Details</span><span class="done">Deposit</span><span class="<?= $r['status'] === 'confirmed' ? 'done' : 'on' ?>">Confirmed</span></div>
    <div class="card" style="max-width:640px"><div class="card-body p-4">
      <h1 class="pub-h"><?= $r['status'] === 'confirmed' ? 'You are booked' : 'Payment sent' ?></h1>
      <p class="pub-sub"><?= $r['status'] === 'confirmed' ? 'See you on the court.' : ($waiting ? 'We are checking your payment. This page updates by itself.' : 'Your booking is ' . strtolower(MB::statusText($r['status'])) . '.') ?></p>
      <dl class="dl mb-3"><?= dl_row('Reference', '<span class="ref fs-5">' . h($r['ref_no']) . '</span>') ?><?= dl_row('Court', h($r['court_name'])) ?>
        <?= dl_row('When', h(date('l, F j, Y', strtotime($r['starts_at'])) . ', ' . MB::time($r['starts_at']) . ' - ' . MB::time($r['ends_at']))) ?><?= dl_row('Status', $waiting && $r['status'] !== 'confirmed' ? MB::status('pending_review', true) . ' <span class="small text-muted">deposit being checked</span>' : MB::status($r['status'], $r['status'] !== 'confirmed')) ?>
        <?= dl_row('Total', h(peso($r['total']))) ?></dl>
      <p class="small text-muted">Free cancellation up to <?= (int)MB::setting('pb_cancel_free_hours') ?> hours before the start. Keep the reference: you can follow the booking on the Track page with it and your mobile number.</p>
      <a class="btn btn-outline-secondary" href="<?= h(PublicSite::url('track.php', ['ref' => $r['ref_no']])) ?>">Track this booking</a>
      <a class="btn btn-link" href="<?= h(PublicSite::url('book.php')) ?>">Book another time</a>
    </div></div>
    <?php if ($r['status'] !== 'confirmed'): ?><script>setTimeout(() => location.reload(), 20000);</script><?php endif; ?>
    <?php
    pub_end();
    exit;
}

// ---------------------------------------------------------------- choose a time
$courts = PB::courts();
$grid = [];
foreach ($courts as $c) {
    $grid[(int)$c['id']] = PB::daySlots((int)$c['id'], $date);
}
$times = $grid ? array_keys(reset($grid)) : [];
$need = (int)($mins / $slotMin);
$pick = (string)p('start');
$pickCourt = pint('court_id');
$quote = null;
if ($pick && $pickCourt) {
    $s = date('Y-m-d H:i:s', strtotime($pick));
    $e = date('Y-m-d H:i:s', strtotime($pick) + $mins * 60);
    $why = PB::problem($pickCourt, $s, $e, null, false, $cust ? (int)$cust['id'] : null);
    $quote = $why ? ['error' => $why] : PB::price($pickCourt, $s, $e, $cust ? (int)$cust['id'] : 0);
}
pub_start('Book a court', 'book');
?>
<h1 class="pub-h">Book a court</h1>
<p class="pub-sub">Pick a day, how long you will play, then a free time. A <?= (int)MB::setting('pb_deposit_pct') ?>% deposit confirms the booking.</p>
<div class="steps"><span class="on">Time</span><span>Details</span><span>Deposit</span><span>Confirmed</span></div>
<div class="row g-4">
  <div class="col-lg-8">
    <div class="card"><div class="card-body">
      <div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
        <div class="seg"><?php for ($i = 0; $i < min(7, $advance + 1); $i++): $d = date('Y-m-d', MB::ts() + $i * 86400); ?><a class="<?= $d === $date ? 'on' : '' ?>" href="<?= h(PublicSite::url('book.php', ['date' => $d, 'mins' => $mins])) ?>"><?= $i === 0 ? 'Today' : h(date('D j', strtotime($d))) ?></a><?php endfor; ?></div>
        <form method="get" class="d-flex gap-2"><?php if (!empty($_GET['c'])): ?><input type="hidden" name="c" value="<?= (int)$_GET['c'] ?>"><?php endif; ?><input type="hidden" name="mins" value="<?= $mins ?>">
          <input class="form-control form-control-sm" type="date" name="date" value="<?= h($date) ?>" min="<?= h(date('Y-m-d', MB::ts())) ?>" max="<?= h(date('Y-m-d', MB::ts() + $advance * 86400)) ?>" onchange="this.form.submit()"></form>
        <span class="grow"></span>
        <div class="seg" aria-label="Length"><?php foreach ([60 => '1 h', 90 => '1.5 h', 120 => '2 h', 180 => '3 h'] as $m => $l): ?><a class="<?= $m === $mins ? 'on' : '' ?>" href="<?= h(PublicSite::url('book.php', ['date' => $date, 'mins' => $m])) ?>"><?= $l ?></a><?php endforeach; ?></div>
      </div>
      <form method="post" id="slotForm"><?= csrf_field() ?><input type="hidden" name="act" value="pick"><input type="hidden" name="start" id="fStart" value="<?= h($pick) ?>"><input type="hidden" name="court_id" id="fCourt" value="<?= $pickCourt ?: '' ?>">
      <div class="slot-grid" style="--courts:<?= count($courts) ?>">
        <div class="h"></div><?php foreach ($courts as $c): ?><div class="h"><?= h($c['name']) ?><div class="fw-normal"><?= h(ucfirst($c['setting'])) ?></div></div><?php endforeach; ?>
        <?php foreach ($times as $k => $t): ?>
          <div class="t"><?= h(date('g:i A', strtotime($date . ' ' . $t))) ?></div>
          <?php foreach ($courts as $c):
            // free when this slot and the ones after it for the chosen length are free
            $ok = true;
            for ($j = 0; $j < $need; $j++) {
                $tt = date('H:i', strtotime($date . ' ' . $t) + $j * $slotMin * 60);
                if (($grid[(int)$c['id']][$tt]['state'] ?? 'none') !== 'free') {
                    $ok = false;
                    break;
                }
            }
            $val = $date . ' ' . $t;
            $is = $pick === $val && $pickCourt === (int)$c['id']; ?>
            <button type="button" class="slot<?= $is ? ' is-pick' : '' ?>" data-start="<?= h($val) ?>" data-court="<?= (int)$c['id'] ?>" <?= $ok ? '' : 'disabled' ?> aria-label="<?= h($c['name'] . ' at ' . date('g:i A', strtotime($val))) ?>"><?= $ok ? 'Free' : '' ?></button>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </div></form>
    </div></div>
  </div>
  <div class="col-lg-4">
    <div class="card" id="quote" style="position:sticky;top:80px"><div class="card-body">
      <?php if ($quote && empty($quote['error'])): $court = PB::court($pickCourt); $total = (float)$quote['net']; ?>
        <h2 class="h5 mb-1"><?= h($court['name']) ?></h2>
        <p class="text-muted mb-3"><?= h(date('D, M j', strtotime($pick))) ?>, <?= h(date('g:i A', strtotime($pick)) . ' - ' . date('g:i A', strtotime($pick) + $mins * 60)) ?></p>
        <div class="pay-sum mb-3"><span>Court (<?= h($quote['rate_name']) ?>)</span><span class="num"><?= h(peso($quote['gross'])) ?></span>
          <?php if ($quote['discount'] > 0): ?><span>Member discount</span><span class="num">-<?= h(peso($quote['discount'])) ?></span><?php endif; ?>
          <span>Total</span><span class="grand"><?= h(peso($total)) ?></span><span>Deposit now</span><span class="num fw-semibold"><?= h(peso($total * MB::settingNum('pb_deposit_pct') / 100)) ?></span></div>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="book"><input type="hidden" name="court_id" value="<?= $pickCourt ?>"><input type="hidden" name="start" value="<?= h($pick) ?>"><input type="hidden" name="mins" value="<?= $mins ?>">
          <?php if ($cust): ?><p class="small mb-2">Booking as <strong><?= h($cust['name']) ?></strong> (<?= h($cust['mobile'] ?? $cust['login_email']) ?>)</p>
          <?php else: ?>
            <div class="mb-2"><label class="form-label">Name</label><input class="form-control" name="name" required autocomplete="name" value="<?= h(p('name')) ?>"></div>
            <div class="mb-2"><label class="form-label">Mobile number</label><input class="form-control" name="mobile" required inputmode="tel" autocomplete="tel" placeholder="09171234567" value="<?= h(p('mobile')) ?>"></div>
            <div class="mb-2"><label class="form-label">Email (optional)</label><input class="form-control" type="email" name="email" autocomplete="email" value="<?= h(p('email')) ?>"></div>
          <?php endif; ?>
          <div class="mb-2"><label class="form-label">Players</label><select class="form-select" name="players"><?= options([2 => '2', 3 => '3', 4 => '4', 5 => '5', 6 => '6'], '4') ?></select></div>
          <label class="form-check small mb-3"><input class="form-check-input" type="checkbox" name="agree" value="1" required> <span class="form-check-label">I accept the policy: free cancellation up to <?= (int)MB::setting('pb_cancel_free_hours') ?> hours before; later, <?= (int)MB::setting('pb_cancel_fee_pct') ?>% of the court fee.</span></label>
          <button class="btn btn-primary btn-lg w-100">Hold this court</button></form>
      <?php elseif ($quote): ?><div class="alert alert-warning mb-0"><?= h($quote['error']) ?></div>
      <?php else: ?><p class="text-muted mb-0">Choose a free time on the left.</p><?php endif; ?>
      <?php if (!$cust): ?><p class="small text-muted mt-3 mb-0">Have an account? <a href="<?= h(PublicSite::url('portal.php')) ?>">Sign in</a> to see your bookings and use your membership hours.</p><?php endif; ?>
    </div></div>
  </div>
</div>
<script>
mbReady(function () {
  const f = document.getElementById('slotForm');
  f.addEventListener('click', (e) => {
    const b = e.target.closest('.slot');
    if (!b || b.disabled) return;
    document.getElementById('fStart').value = b.dataset.start;
    document.getElementById('fCourt').value = b.dataset.court;
    if (window.innerWidth < 992) f.action = location.pathname + location.search + '#quote';
    f.submit();
  });
});
</script>
<?php
pub_end();
