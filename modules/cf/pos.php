<?php
declare(strict_types=1);

/**
 * Coffee POS: tap a drink, pick the size, hot or iced and the extras, and build the order. Send it to be paid at
 * checkout (it reaches the bar once paid), send it to the bar to pay later (dine-in tabs, courtside, the carwash
 * lounge), or park it. Prices, promotions and stock are checked again on the server when the order is saved.
 */
MB::requireBiz('cf');
$pageKey = 'cf.pos';

if (is_post() && p('act') === 'place') {
    Access::require($pageKey, 'create');
    try {
        $cart = json_decode((string)p('cart'), true);
        if (!is_array($cart) || !$cart) {
            fail('The order is empty.');
        }
        $mode = (string)p('mode');
        $link = (string)p('link');
        [$lt, $lid] = $link !== '' && str_contains($link, ':') ? explode(':', $link, 2) : [null, null];
        $type = (string)p('order_type');
        $customer = posted_customer();
        $later = $mode === 'later';
        if ($later && $customer === MB::walkInId() && !$lt && $type !== 'dine_in') {
            fail('Pay later is for dine-in tables, a court booking or a carwash visit, or a customer with a profile.');
        }
        $oid = CF::create([
            'customer_id' => $customer, 'source' => $lt === 'pb_reservation' ? 'court' : ($lt === 'cw_job' ? 'carwash' : 'pos'), 'order_type' => $type,
            'table_id' => pint('table_id'), 'lines' => array_map(fn($l) => ['item_id' => (int)($l['item_id'] ?? 0), 'variant_id' => $l['variant_id'] ?? null, 'temp' => (string)($l['temp'] ?? ''),
                'options' => (array)($l['options'] ?? []), 'qty' => (int)($l['qty'] ?? 1), 'notes' => (string)($l['notes'] ?? '')], $cart),
            'promo_code' => trim((string)p('promo_code')) ?: null, 'redeem_points' => pnum('redeem_points'), 'payment_mode' => $mode === 'park' ? 'now' : ($later ? 'later' : 'now'),
            'park' => $mode === 'park', 'link_type' => $lt, 'link_id' => $lid ? (int)$lid : null, 'customer_name' => (string)p('customer_name'), 'notes' => (string)p('notes'),
        ]);
        $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $oid]);
        if ($mode === 'park') {
            flash('success', 'Order ' . $o['order_no'] . ' parked. Recall it from the list below.');
            redirect(url($pageKey));
        }
        if ($later) {
            flash('success', 'Order ' . $o['order_no'] . ' sent to the bar. Total ' . peso($o['total']) . ' to be paid later.');
            redirect(url($pageKey));
        }
        $inv = Billing::invoiceFor('cf_order', $oid);
        redirect(url('bill.checkout', ['customer' => $o['customer_id'], 'inv' => $inv['id'], 'only' => 1, 'back' => 'cf.pos']));
    } catch (UserError $e) {
        flash('danger', $e->getMessage());
        $_SESSION['pos_cart'] = (string)p('cart');
        redirect(url($pageKey));
    }
}
ops_actions([
    'recall' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        $id = (int)p('id');
        CF::unpark($id);
        $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $id]);
        $inv = Billing::invoiceFor('cf_order', $id);
        return ['redirect' => url('bill.checkout', ['customer' => $o['customer_id'], 'inv' => $inv['id'], 'only' => 1, 'back' => 'cf.pos']), 'message' => 'Order ' . $o['order_no'] . ' recalled.'];
    },
    'drop' => function () use ($pageKey) {
        Access::require($pageKey, 'create');
        CF::cancel((int)p('id'), 'Parked cart dropped');
        return 'Parked cart dropped.';
    },
]);

$menu = CF::menu();
$tables = DB::pairs("SELECT id, CONCAT(code, ' (', seats, ', ', COALESCE(area,''), ')', IF(status = 'occupied', ' - occupied', '')) FROM cf_tables WHERE is_active = 1 ORDER BY code");
$links = Visits::openLinks();
$parked = DB::all("SELECT o.*, c.name AS customer FROM cf_orders o JOIN customers c ON c.id = o.customer_id WHERE o.status = 'parked' ORDER BY o.id DESC LIMIT 12");
$restore = $_SESSION['pos_cart'] ?? '';
unset($_SESSION['pos_cart']);
layout_start('Coffee POS', ['subtitle' => 'Counter, tables, courtside and the carwash lounge',
    'actions' => page_btn('cf.kitchen', [], 'Kitchen display', 'btn-outline-secondary', 'display') . ' ' . page_btn('cf.orders', [], 'Orders', 'btn-outline-secondary', 'list-ul')]);
?>
<div class="pos">
  <div>
    <div class="d-flex gap-2 mb-2"><input class="form-control" type="search" id="posFind" placeholder="Find a drink or food" autocomplete="off"></div>
    <div class="pos-cats" id="posCats" role="tablist">
      <?php foreach ($menu as $i => $c): ?><button type="button" class="<?= $i === 0 ? 'on' : '' ?>" data-cat="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></button><?php endforeach; ?>
    </div>
    <div class="pos-items" id="posItems"></div>
    <?php if ($parked): ?>
    <div class="sec-title"><h2>Parked carts</h2><span class="sec-note">Saved without sending to the bar</span></div>
    <div class="card"><ul class="list-tight"><?php foreach ($parked as $o): ?>
      <li><span><span class="ref"><?= h($o['order_no']) ?></span> <?= h($o['customer_name'] ?: $o['customer']) ?><span class="sub"><?= h(ago($o['created_at'])) ?>, <?= h(peso($o['subtotal'])) ?></span></span>
        <span class="d-flex gap-1"><?= act_btn('recall', 'Recall and pay', ['id' => $o['id']], 'btn-outline-primary') ?><?= act_btn('drop', 'Drop', ['id' => $o['id']], 'btn-link text-danger', '', 'Drop this parked cart?') ?></span></li>
    <?php endforeach; ?></ul></div>
    <?php endif; ?>
  </div>

  <form method="post" class="card cart" id="cartForm"><?= csrf_field() ?><input type="hidden" name="act" value="place"><input type="hidden" name="cart" id="cartData"><input type="hidden" name="mode" id="cartMode" value="pay">
    <div class="card-header"><i class="bi bi-bag"></i> Order<span class="ms-auto small text-muted" id="cartCount">0 items</span></div>
    <div class="card-body pb-2">
      <div class="seg mb-2 w-100" id="typeSeg">
        <?php foreach (['walk_in' => 'Walk-in', 'dine_in' => 'Dine-in', 'takeout' => 'Takeout', 'pickup' => 'Pickup'] as $k => $l): ?>
          <input type="radio" name="order_type" id="ot_<?= $k ?>" value="<?= $k ?>" <?= $k === 'walk_in' ? 'checked' : '' ?>><label for="ot_<?= $k ?>"><?= $l ?></label>
        <?php endforeach; ?>
      </div>
      <div class="row g-2">
        <div class="col-12" id="tableBox" hidden><select class="form-select form-select-sm" name="table_id"><?= options(['' => 'Choose the table'] + $tables) ?></select></div>
        <div class="col-12"><select class="form-select form-select-sm" name="link"><?= options(['' => 'Not linked to a court or a wash'] + $links) ?></select></div>
        <div class="col-12"><?= customer_picker() ?></div>
        <div class="col-6"><input class="form-control form-control-sm" name="customer_name" placeholder="Name on the cup" maxlength="40"></div>
        <div class="col-6"><input class="form-control form-control-sm" name="promo_code" placeholder="Voucher code" maxlength="20" style="text-transform:uppercase"></div>
      </div>
    </div>
    <div class="cart-lines" id="cartLines"><div class="empty py-4"><i class="bi bi-cup"></i>Tap an item to start.</div></div>
    <div class="cart-tot">
      <span>Subtotal</span><span class="num" id="cartSub">0.00</span>
      <span class="small text-muted">Promotions, member discount and points are applied when the order is saved.</span><span></span>
      <span class="small">Points to use</span><span><input class="form-control form-control-sm text-end" style="width:90px" type="number" min="0" step="1" name="redeem_points" value="0"></span>
      <span class="fw-semibold">Total</span><span class="grand" id="cartTot">₱0.00</span>
    </div>
    <div class="card-footer d-grid gap-2">
      <button class="btn btn-primary btn-lg" data-mode="pay" disabled><i class="bi bi-cash-coin"></i> Save and pay</button>
      <div class="d-flex gap-2"><button class="btn btn-outline-secondary flex-fill" data-mode="later" disabled title="Dine-in tabs, courtside and carwash lounge"><i class="bi bi-send"></i> To the bar, pay later</button>
        <button class="btn btn-outline-secondary" data-mode="park" disabled title="Save without sending to the bar"><i class="bi bi-pause-circle"></i> Park</button></div>
      <input class="form-control form-control-sm" name="notes" placeholder="Order notes (allergies, timing)">
    </div>
  </form>
</div>

<div class="modal fade" id="itemModal" tabindex="-1" aria-labelledby="imTitle"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="imTitle">Item</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="imBody"></div>
  <div class="modal-footer justify-content-between"><div class="d-flex align-items-center gap-2"><button class="btn btn-outline-secondary btn-sm" type="button" data-q="-1" aria-label="One less">-</button>
    <span class="big-num" id="imQty" style="font-size:1.5rem;min-width:28px;text-align:center">1</span><button class="btn btn-outline-secondary btn-sm" type="button" data-q="1" aria-label="One more">+</button></div>
    <button class="btn btn-primary" type="button" id="imAdd">Add <span id="imPrice"></span></button></div>
</div></div></div>

<script>
mbReady(function () {
  const MENU = <?= json_encode($menu, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  const esc = window.mbEsc, peso = window.mbPeso;
  const items = {};
  MENU.forEach((c) => c.items.forEach((i) => { items[i.id] = i; }));
  let cart = [];
  try { cart = JSON.parse(<?= json_encode($restore) ?> || '[]') || []; } catch (e) { cart = []; }
  let cat = MENU.length ? MENU[0].id : null;
  const grid = document.getElementById('posItems');

  function render() {
    const q = document.getElementById('posFind').value.trim().toLowerCase();
    const list = [];
    MENU.forEach((c) => c.items.forEach((i) => { if (q ? i.name.toLowerCase().includes(q) : +c.id === +cat) list.push(i); }));
    grid.innerHTML = list.map((i, k) => {
      const from = i.variants.length ? Math.min(...i.variants.map((v) => +v.price)) : +i.price;
      return '<button type="button" class="pos-item' + (i.status === 'sold_out' ? ' sold-out' : '') + '" data-item="' + i.id + '" style="animation:rise .3s ' + (k * 20) + 'ms both">'
        + '<i class="bi bi-' + (i.temps.includes('iced') && !i.temps.includes('hot') ? 'cup-straw' : (i.temps ? 'cup-hot' : 'basket')) + ' cup"></i>'
        + '<span class="nm">' + esc(i.name) + '</span><span class="small text-muted">' + (i.variants.length ? i.variants.map((v) => esc(v.name[0])).join(' / ') : '') + '</span>'
        + '<span class="pr">' + (i.variants.length ? 'from ' : '') + peso(from) + '</span></button>';
    }).join('') || '<div class="empty"><i class="bi bi-search"></i>Nothing found.</div>';
  }
  document.getElementById('posCats').addEventListener('click', (e) => {
    const b = e.target.closest('[data-cat]'); if (!b) return;
    cat = b.dataset.cat; document.querySelectorAll('#posCats button').forEach((x) => x.classList.toggle('on', x === b)); render();
  });
  document.getElementById('posFind').addEventListener('input', render);

  // ---------------------------------------------------------------- item dialog
  const modalEl = document.getElementById('itemModal');
  let cur = null, qty = 1;
  function linePrice() {
    if (!cur) return 0;
    const f = modalEl;
    let p = +cur.price;
    const v = f.querySelector('[name="im_size"]:checked'); if (v) p = +v.dataset.price;
    f.querySelectorAll('[name^="im_opt"]:checked').forEach((o) => { p += +o.dataset.price; });
    return p;
  }
  function refreshPrice() {
    document.getElementById('imQty').textContent = qty;
    document.getElementById('imPrice').textContent = peso(linePrice() * qty);
    const t = (modalEl.querySelector('[name="im_temp"]:checked') || {}).value || '';
    modalEl.querySelectorAll('[data-temp-only]').forEach((g) => { const ok = !g.dataset.tempOnly || g.dataset.tempOnly === t; g.hidden = !ok; if (!ok) g.querySelectorAll('input').forEach((i) => { i.checked = false; }); });
  }
  function openItem(id) {
    cur = items[id]; qty = 1;
    document.getElementById('imTitle').textContent = cur.name;
    let h = cur.description ? '<p class="text-muted small">' + esc(cur.description) + '</p>' : '';
    if (cur.variants.length) {
      h += '<div class="opt-group"><div class="gname">Size</div><div class="opt-keys">' + cur.variants.map((v, k) => '<label><input type="radio" name="im_size" value="' + v.id + '" data-price="' + v.price + '"'
        + (v.name === 'Medium' || (k === 0 && !cur.variants.some((x) => x.name === 'Medium')) ? ' checked' : '') + '><span>' + esc(v.name) + ' <small>' + peso(v.price) + '</small></span></label>').join('') + '</div></div>';
    }
    const temps = cur.temps ? cur.temps.split(',') : [];
    if (temps.length) {
      h += '<div class="opt-group"><div class="gname">Temperature</div><div class="opt-keys">' + temps.map((t, k) => '<label><input type="radio" name="im_temp" value="' + t + '"' + (k === 0 ? ' checked' : '') + '><span>' + (t === 'hot' ? 'Hot' : 'Iced') + '</span></label>').join('') + '</div></div>';
    }
    cur.groups.forEach((g) => {
      const multi = +g.max_pick > 1;
      h += '<div class="opt-group" data-temp-only="' + esc(g.temp_only) + '"><div class="gname"><span>' + esc(g.name) + '</span><small class="text-muted">' + (+g.min_pick ? 'required' : 'optional') + (multi ? ', up to ' + g.max_pick : '') + '</small></div><div class="opt-keys">'
        + g.options.map((o) => '<label><input type="' + (multi ? 'checkbox' : 'radio') + '" name="im_opt_' + g.id + (multi ? '[]' : '') + '" value="' + o.id + '" data-price="' + o.price + '" data-max="' + g.max_pick + '"' + (+o.is_default ? ' checked' : '') + '><span>'
          + esc(o.name) + (+o.price ? ' <small>+' + peso(o.price) + '</small>' : '') + '</span></label>').join('') + '</div></div>';
    });
    h += '<label class="form-label mt-1">Notes for the bar</label><input class="form-control form-control-sm" id="imNotes" maxlength="150" placeholder="e.g. extra hot, no ice">';
    document.getElementById('imBody').innerHTML = h;
    modalEl.querySelectorAll('input').forEach((i) => i.addEventListener('change', () => {
      if (i.type === 'checkbox' && i.checked) {
        const box = i.closest('.opt-keys'); const max = +i.dataset.max;
        const on = box.querySelectorAll('input:checked'); if (on.length > max) { i.checked = false; window.mbToast('At most ' + max + ' here.', 'bad', 1800); }
      }
      refreshPrice();
    }));
    refreshPrice();
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }
  grid.addEventListener('click', (e) => { const b = e.target.closest('[data-item]'); if (b) openItem(b.dataset.item); });
  modalEl.querySelectorAll('[data-q]').forEach((b) => b.addEventListener('click', () => { qty = Math.max(1, Math.min(99, qty + +b.dataset.q)); refreshPrice(); }));
  document.getElementById('imAdd').addEventListener('click', () => {
    for (const g of cur.groups) {
      const box = modalEl.querySelector('[data-temp-only][data-temp-only="' + g.temp_only + '"] input[name^="im_opt_' + g.id + '"]');
      const grp = [...modalEl.querySelectorAll('input[name^="im_opt_' + g.id + '"]')];
      const hidden = grp.length && grp[0].closest('[data-temp-only]').hidden;
      if (!hidden && +g.min_pick && !grp.some((i) => i.checked)) { window.mbToast('Choose ' + g.name + '.', 'bad'); return; }
    }
    const size = modalEl.querySelector('[name="im_size"]:checked');
    const temp = modalEl.querySelector('[name="im_temp"]:checked');
    const opts = [...modalEl.querySelectorAll('[name^="im_opt"]:checked')];
    cart.push({ item_id: cur.id, name: cur.name, variant_id: size ? +size.value : null, size: size ? size.nextElementSibling.firstChild.textContent.trim() : '',
      temp: temp ? temp.value : '', options: opts.map((o) => +o.value), labels: opts.map((o) => o.nextElementSibling.firstChild.textContent.trim()),
      unit: linePrice(), qty: qty, notes: (document.getElementById('imNotes').value || '').trim() });
    bootstrap.Modal.getInstance(modalEl).hide();
    drawCart();
  });

  // ---------------------------------------------------------------- cart
  function drawCart() {
    const box = document.getElementById('cartLines');
    let sub = 0, n = 0;
    box.innerHTML = cart.map((l, k) => { sub += l.unit * l.qty; n += l.qty;
      return '<div class="cart-line"><div><strong>' + esc(l.name) + '</strong>' + (l.size ? ' ' + esc(l.size) : '') + (l.temp ? ' <span class="text-muted">' + (l.temp === 'hot' ? 'hot' : 'iced') + '</span>' : '') + '</div>'
        + '<div class="num">' + peso(l.unit * l.qty) + '</div>'
        + (l.labels.length || l.notes ? '<div class="opts">' + esc(l.labels.join(', ')) + (l.notes ? ' / ' + esc(l.notes) : '') + '</div>' : '')
        + '<div class="qty"><button type="button" data-l="' + k + '" data-d="-1" aria-label="One less">-</button><span>' + l.qty + '</span><button type="button" data-l="' + k + '" data-d="1" aria-label="One more">+</button></div>'
        + '<div class="text-end"><button type="button" class="btn btn-link btn-sm text-danger p-0" data-rm="' + k + '">Remove</button></div></div>';
    }).join('') || '<div class="empty py-4"><i class="bi bi-cup"></i>Tap an item to start.</div>';
    document.getElementById('cartSub').textContent = sub.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    document.getElementById('cartTot').textContent = peso(sub);
    document.getElementById('cartCount').textContent = n + ' item' + (n === 1 ? '' : 's');
    document.querySelectorAll('#cartForm [data-mode]').forEach((b) => { b.disabled = !cart.length; });
  }
  document.getElementById('cartLines').addEventListener('click', (e) => {
    const b = e.target.closest('button'); if (!b) return;
    if (b.dataset.rm !== undefined) cart.splice(+b.dataset.rm, 1);
    else if (b.dataset.l !== undefined) { const l = cart[+b.dataset.l]; l.qty = Math.max(1, Math.min(99, l.qty + +b.dataset.d)); }
    drawCart();
  });
  const form = document.getElementById('cartForm');
  form.querySelectorAll('[name="order_type"]').forEach((r) => r.addEventListener('change', () => { document.getElementById('tableBox').hidden = form.order_type.value !== 'dine_in'; }));
  form.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => { document.getElementById('cartMode').value = b.dataset.mode; }));
  form.addEventListener('submit', () => { document.getElementById('cartData').value = JSON.stringify(cart); form.querySelectorAll('[data-mode]').forEach((b) => { b.disabled = true; }); });
  render();
  drawCart();
});
</script>
<?php
layout_end();
