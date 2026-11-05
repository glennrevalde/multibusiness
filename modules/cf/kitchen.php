<?php
declare(strict_types=1);

/**
 * Kitchen Display: one paper ticket per order, newest last, refreshed every few seconds without reloading. Each item
 * moves on its own (waiting -> preparing -> ready -> served); the recipe leaves stock when the item is started.
 */
MB::requireBiz('cf');
$pageKey = 'cf.kitchen';

if (g('a') === 'feed') {
    $out = [];
    foreach (CF::kitchen() as $o) {
        $out[] = [
            'id' => (int)$o['id'], 'no' => $o['order_no'], 'type' => CF::ORDER_TYPES[$o['order_type']] ?? $o['order_type'], 'source' => $o['source'], 'status' => $o['status'],
            'who' => $o['customer_name'] ?: $o['customer'], 'table' => $o['table_code'], 'since' => ms($o['accepted_at'] ?: $o['created_at']), 'eta' => (int)$o['eta'],
            'pay' => MB::statusText($o['pay_status']), 'paid' => $o['pay_status'] === 'paid', 'notes' => $o['notes'],
            'items' => array_map(fn($i) => ['id' => (int)$i['id'], 'qty' => (int)$i['qty'], 'name' => $i['name'] . ($i['variant_name'] ? ' ' . $i['variant_name'] : ''), 'temp' => $i['temp'],
                'mods' => $i['mods'], 'notes' => $i['notes'], 'status' => $i['status']], $o['items']),
        ];
    }
    json_out(['orders' => $out, 'now' => MB::ts() * 1000]);
}
if (is_post() && in_array(p('act'), ['item', 'order'], true)) {
    Access::require($pageKey, 'edit');
    try {
        if (p('act') === 'item') {
            CF::itemStatus((int)p('id'), (string)p('to'));
        } else {
            CF::orderStep((int)p('id'), (string)p('to'));
            if (p('to') === 'served') {
                CF::complete((int)p('id'));
            }
        }
        json_out(['ok' => true]);
    } catch (UserError $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

layout_start('Kitchen Display', ['subtitle' => 'Orders for the bar. Updates by itself.', 'body_class' => 'kds-page',
    'actions' => '<div class="seg" id="kdsFilter"><a class="on" data-f="all">All</a><a data-f="waiting">To start</a><a data-f="ready">Ready</a></div> '
        . page_btn('cf.pos', [], 'POS', 'btn-outline-secondary', 'cup-hot')]);
?>
<div class="d-flex flex-wrap gap-3 mb-3 small text-muted"><span id="kdsCount">Loading...</span><span>Late after 10 minutes</span><span id="kdsSync"></span></div>
<div class="kds" id="kds"><div class="skeleton" style="height:180px"></div><div class="skeleton" style="height:180px"></div><div class="skeleton" style="height:180px"></div></div>
<script>
mbReady(function () {
  const box = document.getElementById('kds');
  const esc = window.mbEsc;
  const seen = new Set();
  let first = true, filter = 'all', data = [];
  const canEdit = <?= Access::can($pageKey, 'edit') ? 'true' : 'false' ?>;
  const nextOf = { waiting: ['preparing', 'Start'], preparing: ['ready', 'Ready'], ready: ['served', 'Served'] };
  function draw() {
    const list = data.filter((o) => filter === 'all' || (filter === 'ready' ? o.status === 'ready' : o.items.some((i) => i.status === 'waiting')));
    document.getElementById('kdsCount').textContent = data.length + ' open order' + (data.length === 1 ? '' : 's');
    box.innerHTML = list.map((o) => {
      const late = (Date.now() - o.since) / 60000 > 10 && o.status !== 'ready';
      return '<div class="ticket' + (late ? ' late' : '') + (!first && !seen.has(o.id) ? ' is-new' : '') + '" data-id="' + o.id + '">'
        + '<div class="t-head"><span class="t-no">' + esc(o.no) + '</span><span class="t-age" data-since="' + o.since + '"></span></div>'
        + '<div class="t-meta">' + esc(o.type) + (o.table ? ', table ' + esc(o.table) : '') + (o.source !== 'pos' ? ', ' + esc(o.source) : '') + '<br><strong>' + esc(o.who) + '</strong>'
        + ' <span class="' + (o.paid ? 'text-success' : 'text-warning') + '">' + esc(o.pay) + '</span>' + (o.notes ? '<br><span class="text-warning fw-semibold">' + esc(o.notes) + '</span>' : '') + '</div>'
        + o.items.map((i) => '<div class="t-item st-' + i.status + '"><span class="q">' + i.qty + '</span><div><div class="n">' + esc(i.name) + (i.temp ? ' <span class="text-muted fw-normal">' + (i.temp === 'hot' ? 'hot' : 'iced') + '</span>' : '') + '</div>'
          + (i.mods.length ? '<div class="m">' + esc(i.mods.join(', ')) + '</div>' : '') + (i.notes ? '<div class="note">' + esc(i.notes) + '</div>' : '') + '</div>'
          + (canEdit && nextOf[i.status] ? '<button class="btn btn-sm ' + (i.status === 'waiting' ? 'btn-outline-primary' : 'btn-primary') + '" data-item="' + i.id + '" data-to="' + nextOf[i.status][0] + '">' + nextOf[i.status][1] + '</button>' : '<span class="small text-muted">' + esc(i.status) + '</span>')
          + '</div>').join('')
        + (canEdit ? '<div class="d-flex gap-2 mt-2">' + (o.status !== 'ready' ? '<button class="btn btn-sm btn-outline-secondary flex-fill" data-order="' + o.id + '" data-to="ready">All ready</button>' : '')
          + (o.status === 'ready' ? '<button class="btn btn-sm btn-primary flex-fill" data-order="' + o.id + '" data-to="served">Handed over</button>' : '') + '</div>' : '')
        + '</div>';
    }).join('') || '<div class="card"><div class="empty"><i class="bi bi-cup-hot"></i>No orders at the bar.</div></div>';
    data.forEach((o) => seen.add(o.id));
    first = false;
    window.mbTickTimers && window.mbTickTimers();
  }
  function load() {
    fetch(<?= json_encode(url($pageKey, ['a' => 'feed'])) ?>, { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
      data = d.orders; draw(); document.getElementById('kdsSync').textContent = 'Updated ' + new Date().toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', second: '2-digit' });
    }).catch(() => { document.getElementById('kdsSync').textContent = 'Connection lost, retrying'; });
  }
  box.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-to]'); if (!b) return;
    b.disabled = true;
    const isItem = !!b.dataset.item;
    window.mbPost(<?= json_encode(url($pageKey)) ?>, { act: isItem ? 'item' : 'order', id: isItem ? b.dataset.item : b.dataset.order, to: b.dataset.to }).then((r) => {
      if (!r.ok) window.mbToast(r.error || 'Not saved.', 'bad');
      load();
    });
  });
  document.getElementById('kdsFilter').addEventListener('click', (e) => {
    const a = e.target.closest('[data-f]'); if (!a) return;
    filter = a.dataset.f; document.querySelectorAll('#kdsFilter a').forEach((x) => x.classList.toggle('on', x === a)); draw();
  });
  load();
  setInterval(() => { if (!document.hidden) load(); }, 5000);
});
</script>
<?php
layout_end();
