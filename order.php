<?php
declare(strict_types=1);

/**
 * Online coffee ordering: the menu with sizes, hot or iced and options; pickup or delivery to a zone; pay by e-wallet or
 * bank (the reference is verified by the cashier) or cash on delivery; a voucher code. The order goes to the coffee
 * team as Pending; the customer follows it on the Track page with its private link.
 */
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/views/layout.php';
require __DIR__ . '/views/ops.php';
require __DIR__ . '/views/public_layout.php';
verify_csrf();
PublicSite::boot();

if (!MB::enabled('cf') || MB::setting('online_ordering') !== '1' || !(int)(MB::biz('cf')['online_enabled'] ?? 0)) {
    pub_start('Order coffee');
    echo '<div class="card"><div class="card-body">' . empty_state('Online ordering is closed at the moment.', 'cup') . '</div></div>';
    pub_end();
    exit;
}
$cust = PublicSite::customer();
$zones = DB::all('SELECT * FROM cf_delivery_zones WHERE is_active = 1 ORDER BY fee, name');
$methods = PublicSite::onlineMethods();

if (is_post() && p('act') === 'place') {
    try {
        PublicSite::throttle('order', 5);
        $cart = json_decode((string)p('cart'), true);
        if (!is_array($cart) || !$cart) {
            fail('Your order is empty.');
        }
        $lines = [];
        foreach (array_slice($cart, 0, 30) as $l) {
            $lines[] = ['item_id' => (int)($l['item_id'] ?? 0), 'variant_id' => (int)($l['variant_id'] ?? 0) ?: null, 'temp' => (string)($l['temp'] ?? ''),
                'options' => array_map('intval', (array)($l['options'] ?? [])), 'qty' => max(1, min(20, (int)($l['qty'] ?? 1))), 'notes' => mb_substr((string)($l['notes'] ?? ''), 0, 120)];
        }
        if (!$cust && MB::setting('cf_guest_checkout') !== '1') {
            fail('Please sign in to order online.');
        }
        $cid = PublicSite::formCustomer();
        $type = p('order_type') === 'delivery' ? 'delivery' : 'pickup';
        $pay = (string)p('pay');
        if (!in_array($pay, $type === 'delivery' ? ['online', 'cod'] : ['online', 'counter'], true)) {
            fail('Choose how you will pay.');
        }
        $pickup = null;
        if ($type === 'pickup') {
            $pickup = strtotime(date('Y-m-d', MB::ts()) . ' ' . (string)p('pickup_time'));
            if (!$pickup || $pickup < MB::ts() + (int)MB::setting('cf_pickup_lead_minutes') * 60 - 60) {
                fail('Choose a pickup time at least ' . (int)MB::setting('cf_pickup_lead_minutes') . ' minutes from now.');
            }
        }
        if ($pay === 'online') {
            if (!isset($methods[pint('method_id')]) || trim((string)p('reference')) === '') {
                fail('Choose how you paid and enter the reference number.');
            }
        }
        $id = CF::create(['customer_id' => $cid, 'source' => 'online', 'order_type' => $type, 'lines' => $lines, 'promo_code' => trim((string)p('promo')) ?: null,
            'payment_mode' => $pay === 'counter' ? 'later' : $pay, 'pickup_at' => $pickup ? date('Y-m-d H:i', $pickup) : null,
            'customer_name' => mb_substr(trim((string)p('name') ?: ($cust['name'] ?? '')), 0, 40), 'notes' => mb_substr(trim((string)p('notes')), 0, 200),
            'delivery' => $type === 'delivery' ? ['zone_id' => pint('zone_id'), 'address' => p('address'), 'landmark' => p('landmark'), 'contact_name' => p('name') ?: ($cust['name'] ?? ''),
                'contact_phone' => p('mobile') ?: ($cust['mobile'] ?? ''), 'instructions' => p('instructions')] : []]);
        $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $id]);
        if ($pay === 'online') {
            $inv = Billing::invoiceFor('cf_order', $id);
            if ($inv && (float)$inv['balance'] > 0) {
                Billing::collect(['customer_id' => $cid, 'allocations' => [(int)$inv['id'] => (float)$inv['balance']], 'channel' => 'online', 'idem' => (string)p('idem'),
                    'proof_file' => MB::saveUpload('proof', 'payments'),
                    'tenders' => [['method_id' => pint('method_id'), 'amount' => (float)$inv['balance'], 'reference' => mb_substr(trim((string)p('reference')), 0, 60), 'review' => true]]]);
            }
        }
        $_SESSION['pub_orders'][] = $id;
        redirect(PublicSite::url('track.php', ['t' => $o['track_token']]));
    } catch (UserError $e) {
        $GLOBALS['FORM_ERROR'] = $e->getMessage();
    }
}

$menu = CF::menu(true);
$times = [];
$t0 = (int)(ceil((MB::ts() + (int)MB::setting('cf_pickup_lead_minutes') * 60) / 900) * 900);
$close = strtotime(date('Y-m-d', MB::ts()) . ' ' . (DB::value('SELECT close_time FROM mb_branches ORDER BY id LIMIT 1') ?: '22:00:00'));
for ($t = $t0; $t <= $close - 900 && count($times) < 40; $t += 900) {
    $times[date('H:i', $t)] = date('g:i A', $t);
}
pub_start('Order coffee', 'order');
?>
<h1 class="pub-h">Order coffee</h1>
<p class="pub-sub">For pickup at the counter or delivery nearby. Prices include VAT.</p>
<div class="row g-4">
  <div class="col-lg-8">
    <div class="d-flex flex-wrap gap-2 mb-3" id="cats"><?php foreach ($menu as $i => $c): ?><a class="btn btn-sm btn-outline-secondary" href="#cat<?= (int)$c['id'] ?>"><?= h($c['name']) ?></a><?php endforeach; ?></div>
    <?php foreach ($menu as $c): ?>
      <h2 class="h5 mt-3 mb-2" id="cat<?= (int)$c['id'] ?>" style="scroll-margin-top:80px"><?= h($c['name']) ?></h2>
      <div class="menu-grid"><?php foreach ($c['items'] as $it): $from = $it['variants'] ? min(array_map(fn($v) => (float)$v['price'], $it['variants'])) : (float)$it['price']; ?>
        <button type="button" class="menu-card" data-item="<?= (int)$it['id'] ?>" <?= $it['status'] === 'sold_out' ? 'disabled' : '' ?>>
          <span class="nm"><?= h($it['name']) ?></span><span class="small text-muted"><?= h($it['description'] ?? '') ?></span>
          <span class="pr"><?= $it['status'] === 'sold_out' ? 'Sold out' : ($it['variants'] ? 'from ' : '') . h(peso($from)) ?></span></button>
      <?php endforeach; ?></div>
    <?php endforeach; ?>
  </div>
  <div class="col-lg-4">
    <div class="card" style="position:sticky;top:80px" id="cartCard"><div class="card-header"><i class="bi bi-bag"></i> Your order <span class="ms-auto small text-muted" id="cartCount">0 items</span></div>
      <div class="card-body">
        <div id="cartList"><p class="text-muted small mb-0">Tap a drink or food to add it.</p></div>
        <form method="post" enctype="multipart/form-data" id="orderForm" class="mt-3" hidden><?= csrf_field() ?><input type="hidden" name="act" value="place"><input type="hidden" name="cart" id="cartJson"><?= MB::keyField() ?>
          <div class="seg w-100 mb-3" role="tablist"><label class="flex-fill text-center"><input type="radio" name="order_type" value="pickup" checked hidden><span>Pickup</span></label><?php if ($zones): ?><label class="flex-fill text-center"><input type="radio" name="order_type" value="delivery" hidden><span>Delivery</span></label><?php endif; ?></div>
          <?php if (!$cust): ?>
            <div class="row g-2 mb-2"><div class="col-7"><input class="form-control form-control-sm" name="name" placeholder="Your name" required autocomplete="name" value="<?= h(p('name')) ?>"></div>
              <div class="col-5"><input class="form-control form-control-sm" name="mobile" placeholder="Mobile" required inputmode="tel" value="<?= h(p('mobile')) ?>"></div></div>
          <?php else: ?><p class="small mb-2">Ordering as <strong><?= h($cust['name']) ?></strong></p><?php endif; ?>
          <div data-for="pickup"><label class="form-label small">Pickup time</label><select class="form-select form-select-sm mb-2" name="pickup_time" data-no-combo><?= options($times) ?></select></div>
          <div data-for="delivery" hidden>
            <select class="form-select form-select-sm mb-2" name="zone_id" id="zone" data-no-combo><?php foreach ($zones as $z): ?><option value="<?= (int)$z['id'] ?>" data-fee="<?= h((string)$z['fee']) ?>" data-min="<?= h((string)$z['min_order']) ?>"><?= h($z['name'] . ' (fee ' . peso($z['fee']) . ', about ' . (int)$z['est_minutes'] . ' min)') ?></option><?php endforeach; ?></select>
            <input class="form-control form-control-sm mb-2" name="address" placeholder="House no., street, barangay">
            <input class="form-control form-control-sm mb-2" name="landmark" placeholder="Landmark (optional)">
            <input class="form-control form-control-sm mb-2" name="instructions" placeholder="Note for the rider (optional)">
          </div>
          <input class="form-control form-control-sm mb-2 text-uppercase" name="promo" placeholder="Voucher code (optional)" value="<?= h(p('promo')) ?>">
          <div class="pay-sum mb-2"><span>Items</span><span class="num" id="sSub">₱0.00</span><span data-for="delivery" hidden>Delivery fee</span><span class="num" data-for="delivery" hidden id="sFee">₱0.00</span><span><strong>Total</strong></span><span class="grand" id="sTot">₱0.00</span></div>
          <p class="small text-muted mb-2">Vouchers, member discounts and points are applied when the order is placed.</p>
          <label class="form-label small mb-1">Payment</label>
          <div class="d-grid gap-1 mb-2">
            <label class="form-check"><input class="form-check-input" type="radio" name="pay" value="online" checked> <span class="form-check-label">GCash, Maya or bank transfer now</span></label>
            <label class="form-check" data-for="pickup"><input class="form-check-input" type="radio" name="pay" value="counter"> <span class="form-check-label">Pay at the counter on pickup</span></label>
            <label class="form-check" data-for="delivery" hidden><input class="form-check-input" type="radio" name="pay" value="cod"> <span class="form-check-label">Cash on delivery</span></label>
          </div>
          <div id="payOnline"><div class="pay-box small mb-2"><?= h(MB::setting('pay_instructions')) ?></div>
            <div class="row g-2 mb-2"><div class="col-5"><select class="form-select form-select-sm" name="method_id" data-no-combo><?= options(array_map(fn($m) => $m['name'], $methods)) ?></select></div>
              <div class="col-7"><input class="form-control form-control-sm mono" name="reference" placeholder="Reference no." autocomplete="off"></div></div>
            <input class="form-control form-control-sm mb-2" type="file" name="proof" accept="image/*" aria-label="Payment screenshot (optional)"></div>
          <input class="form-control form-control-sm mb-3" name="notes" placeholder="Note for the barista (optional)">
          <button class="btn btn-primary btn-lg w-100">Place order</button>
        </form>
      </div></div>
  </div>
</div>

<div class="modal fade" id="itemModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="imName"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="imBody"></div>
  <div class="modal-footer"><div class="me-auto d-flex align-items-center gap-2"><button class="btn btn-outline-secondary btn-sm" type="button" id="imMinus" aria-label="One less">-</button><strong id="imQty">1</strong><button class="btn btn-outline-secondary btn-sm" type="button" id="imPlus" aria-label="One more">+</button></div>
    <button class="btn btn-primary" type="button" id="imAdd">Add</button></div></div></div></div>
<script>
mbReady(function () {
  const MENU = <?= json_encode($menu, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
  const items = {}; MENU.forEach((c) => c.items.forEach((i) => { items[i.id] = i; }));
  const esc = mbEsc, peso = mbPeso;
  let cart = [];
  try { cart = JSON.parse(sessionStorage.getItem('cfcart') || '[]'); } catch (e) { cart = []; }
  const modal = new bootstrap.Modal(document.getElementById('itemModal'));
  let cur = null, qty = 1;
  const save = () => { try { sessionStorage.setItem('cfcart', JSON.stringify(cart)); } catch (e) {} };
  const linePrice = (l) => {
    const it = items[l.item_id]; if (!it) return 0;
    let p = it.variants.length ? Number((it.variants.find((v) => +v.id === +l.variant_id) || it.variants[0]).price) : Number(it.price);
    it.groups.forEach((g) => g.options.forEach((o) => { if (l.options.includes(+o.id)) p += Number(o.price); }));
    return p * l.qty;
  };
  const type = () => (document.querySelector('[name=order_type]:checked') || {}).value || 'pickup';
  const render = () => {
    const list = document.getElementById('cartList');
    const n = cart.reduce((a, l) => a + l.qty, 0);
    document.getElementById('cartCount').textContent = n + (n === 1 ? ' item' : ' items');
    document.getElementById('orderForm').hidden = !cart.length;
    if (!cart.length) { list.innerHTML = '<p class="text-muted small mb-0">Tap a drink or food to add it.</p>'; return; }
    list.innerHTML = cart.map((l, k) => '<div class="d-flex justify-content-between gap-2 py-1 border-bottom"><div><strong>' + l.qty + ' x ' + esc(l.label) + '</strong>'
      + (l.desc ? '<div class="small text-muted">' + esc(l.desc) + '</div>' : '') + '</div><div class="text-end text-nowrap"><span class="num">' + peso(linePrice(l)) + '</span>'
      + '<button type="button" class="btn btn-sm btn-link text-danger p-0 ms-2" data-del="' + k + '" aria-label="Remove">&times;</button></div></div>').join('');
    const sub = cart.reduce((a, l) => a + linePrice(l), 0);
    const z = document.getElementById('zone');
    const fee = type() === 'delivery' && z ? Number(z.selectedOptions[0].dataset.fee) : 0;
    document.getElementById('sSub').textContent = peso(sub);
    document.getElementById('sFee').textContent = peso(fee);
    document.getElementById('sTot').textContent = peso(sub + fee);
    document.getElementById('cartJson').value = JSON.stringify(cart.map((l) => ({ item_id: l.item_id, variant_id: l.variant_id, temp: l.temp, options: l.options, qty: l.qty, notes: l.notes || '' })));
  };
  const open = (id) => {
    const it = items[id]; if (!it) return;
    cur = it; qty = 1;
    document.getElementById('imName').textContent = it.name;
    document.getElementById('imQty').textContent = qty;
    let h = '';
    if (it.variants.length) h += '<div class="mb-3"><div class="form-label">Size</div><div class="opt-keys">' + it.variants.map((v, k) => '<label><input type="radio" name="imv" value="' + v.id + '"' + (k === 0 ? ' checked' : '') + '><span>' + esc(v.name) + ' ' + peso(v.price) + '</span></label>').join('') + '</div></div>';
    const temps = (it.temps || '').split(',').filter(Boolean);
    if (temps.length) h += '<div class="mb-3"><div class="form-label">Served</div><div class="opt-keys">' + temps.map((t, k) => '<label><input type="radio" name="imt" value="' + t + '"' + (k === 0 ? ' checked' : '') + '><span>' + (t === 'hot' ? 'Hot' : 'Iced') + '</span></label>').join('') + '</div></div>';
    it.groups.forEach((g) => {
      const multi = +g.max_pick > 1;
      h += '<div class="mb-3" data-group="' + g.id + '" data-temp="' + esc(g.temp_only || '') + '"><div class="form-label">' + esc(g.name) + (+g.min_pick > 0 ? '' : ' <span class="text-muted small">(optional' + (multi ? ', up to ' + g.max_pick : '') + ')</span>') + '</div><div class="opt-keys">'
        + g.options.map((o) => '<label><input type="' + (multi ? 'checkbox' : 'radio') + '" name="img' + g.id + '" value="' + o.id + '"' + (+o.is_default ? ' checked' : '') + '><span>' + esc(o.name) + (Number(o.price) > 0 ? ' +' + peso(o.price) : '') + '</span></label>').join('') + '</div></div>';
    });
    h += '<input class="form-control form-control-sm" id="imNote" placeholder="Note (less ice, no straw)" maxlength="120">';
    document.getElementById('imBody').innerHTML = h;
    const syncTemp = () => { const t = (document.querySelector('[name=imt]:checked') || {}).value || ''; document.querySelectorAll('#imBody [data-group]').forEach((d) => { d.hidden = !!d.dataset.temp && d.dataset.temp !== t; }); };
    document.getElementById('imBody').addEventListener('change', syncTemp); syncTemp();
    modal.show();
  };
  document.querySelectorAll('.menu-card').forEach((b) => b.addEventListener('click', () => open(b.dataset.item)));
  document.getElementById('imMinus').addEventListener('click', () => { qty = Math.max(1, qty - 1); document.getElementById('imQty').textContent = qty; });
  document.getElementById('imPlus').addEventListener('click', () => { qty = Math.min(20, qty + 1); document.getElementById('imQty').textContent = qty; });
  document.getElementById('imAdd').addEventListener('click', () => {
    const v = document.querySelector('[name=imv]:checked'), t = document.querySelector('[name=imt]:checked');
    const opts = []; const names = [];
    document.querySelectorAll('#imBody [data-group]').forEach((d) => { if (d.hidden) return; d.querySelectorAll('input:checked').forEach((i) => { opts.push(+i.value); names.push(i.nextElementSibling.textContent.replace(/ \+₱.*/, '')); }); });
    for (const g of cur.groups) {
      const box = document.querySelector('#imBody [data-group="' + g.id + '"]');
      if (box && !box.hidden && box.querySelectorAll('input:checked').length < +g.min_pick) { mbToast('Choose ' + g.name.toLowerCase() + '.', 'warn'); return; }
    }
    const label = cur.name + (v ? ' ' + cur.variants.find((x) => +x.id === +v.value).name : '');
    cart.push({ item_id: cur.id, variant_id: v ? +v.value : null, temp: t ? t.value : '', options: opts, qty, label, notes: document.getElementById('imNote').value,
      desc: [t ? (t.value === 'hot' ? 'Hot' : 'Iced') : ''].concat(names).filter(Boolean).join(', ') });
    save(); render(); modal.hide(); mbToast('Added ' + label + '.', 'ok', 1600);
  });
  document.getElementById('cartList').addEventListener('click', (e) => { const b = e.target.closest('[data-del]'); if (b) { cart.splice(+b.dataset.del, 1); save(); render(); } });
  const form = document.getElementById('orderForm');
  const syncType = () => {
    const t = type();
    form.querySelectorAll('[data-for]').forEach((el) => { el.hidden = el.dataset.for !== t; });
    document.querySelectorAll('.pay-sum [data-for]').forEach((el) => { el.hidden = el.dataset.for !== t; });
    form.querySelectorAll('.seg label').forEach((l) => l.classList.toggle('on', l.querySelector('input').checked));
    const pay = form.querySelector('[name=pay]:checked');
    if (pay && pay.closest('[data-for]') && pay.closest('[data-for]').hidden) form.querySelector('[name=pay][value=online]').checked = true;
    document.getElementById('payOnline').hidden = form.querySelector('[name=pay]:checked').value !== 'online';
    form.querySelector('[name=address]').required = t === 'delivery';
    render();
  };
  form.addEventListener('change', syncType);
  form.addEventListener('submit', () => { try { sessionStorage.removeItem('cfcart'); } catch (e) {} });
  syncType();
});
</script>
<?php
pub_end();
