<?php
declare(strict_types=1);

/**
 * Checkout: one customer, any of their open invoices across the three businesses, one or more tenders.
 * A P600 court booking and a P250 coffee order paid with one P850 payment stay two invoices of two businesses; the
 * payment is applied to both. Retrying the same form (double click, refresh) records nothing twice.
 */
$pageKey = 'bill.checkout';
$customerId = (int)(p('customer_id') ?: g('customer'));
$back = (string)g('back');

if (is_post() && p('act') === 'pay') {
    Access::require($pageKey, 'create');
    try {
        $alloc = [];
        foreach ((array)($_POST['pay'] ?? []) as $invId => $on) {
            if ($on === '1') {
                $alloc[(int)$invId] = to_num($_POST['amt'][$invId] ?? 0);
            }
        }
        $tenders = [];
        foreach ((array)($_POST['t_method'] ?? []) as $k => $m) {
            $tenders[] = ['method_id' => (int)$m, 'amount' => to_num($_POST['t_amount'][$k] ?? 0), 'reference' => (string)($_POST['t_ref'][$k] ?? '')];
        }
        $rid = Billing::collect(['customer_id' => $customerId, 'allocations' => $alloc, 'tenders' => $tenders, 'idem' => (string)p('idem'), 'note' => (string)p('note')]);
        $r = DB::row('SELECT * FROM bl_receipts WHERE id = :id', ['id' => $rid]);
        flash('success', 'Payment ' . $r['receipt_no'] . ' recorded.' . ((float)$r['change_given'] > 0 ? ' Change: ' . peso($r['change_given']) . '.' : ''));
        redirect(url('bill.print', ['doc' => 'receipt', 'id' => $rid, 'back' => $back]));
    } catch (UserError $e) {
        $GLOBALS['FORM_ERROR'] = $e->getMessage();
    }
}

$session = Billing::openSession();
$cust = $customerId ? DB::row('SELECT c.*, p.loyalty_points, p.is_walk_in FROM customers c LEFT JOIN mb_customer_profiles p ON p.customer_id = c.id WHERE c.id = :id', ['id' => $customerId]) : null;
$invoices = $cust ? Billing::openInvoices($customerId) : [];
foreach ($invoices as &$i) {
    $i = Billing::refresh((int)$i['id']) + $i;
}
unset($i);
$invoices = array_values(array_filter($invoices, fn($i) => (float)$i['balance'] > 0.004));
$only = g('only') === '1';
$pre = gint('inv');
$methods = Billing::methods();
$credit = $cust ? Billing::creditOf($customerId) : 0.0;
$recent = DB::all("SELECT DISTINCT i.customer_id, c.name FROM bl_invoices i JOIN customers c ON c.id = i.customer_id WHERE i.status IN ('open','partial') ORDER BY i.updated_at DESC, i.id DESC LIMIT 12");

layout_start('Checkout', ['subtitle' => $session ? 'Drawer ' . $session['session_no'] . ' open since ' . MB::time($session['opened_at']) : 'No drawer open: cash needs an open cashier session',
    'actions' => ($session ? '' : page_btn('bill.sessions', [], 'Open drawer', 'btn-warning', 'safe')) . ' ' . page_btn('bill.payments', [], 'Collections', 'btn-outline-secondary', 'list-ul')]);
?>
<div class="row g-3">
  <div class="col-lg-7">
    <div class="card mb-3"><div class="card-body">
      <form method="get" class="row g-2 align-items-end"><input type="hidden" name="p" value="<?= h($pageKey) ?>"><?php if ($back): ?><input type="hidden" name="back" value="<?= h($back) ?>"><?php endif; ?>
        <div class="col"><label class="form-label">Customer</label><select class="form-select" name="customer" data-combo onchange="this.form.submit()"><?= options(['' => 'Choose the customer'] + MB::customerOptions(), $customerId ?: '') ?></select></div>
        <div class="col-auto"><button class="btn btn-outline-secondary">Show invoices</button></div></form>
      <?php if (!$cust && $recent): ?><div class="small text-muted mt-3 mb-1">Customers with open invoices</div><div class="d-flex flex-wrap gap-1">
        <?php foreach ($recent as $r): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['customer' => $r['customer_id']])) ?>"><?= h($r['name']) ?></a><?php endforeach; ?></div><?php endif; ?>
    </div></div>
    <?php if ($cust): ?>
    <form method="post" id="payForm"><?= csrf_field() ?><?= MB::keyField() ?><input type="hidden" name="act" value="pay"><input type="hidden" name="customer_id" value="<?= (int)$customerId ?>">
    <div class="sec-title mt-0"><h2><?= h($cust['name']) ?></h2><span class="sec-note"><?= $cust['mobile'] ? h($cust['mobile']) . ', ' : '' ?><?= (int)$cust['is_walk_in'] ? 'shared walk-in profile' : qty($cust['loyalty_points'] ?? 0) . ' points' ?><?= $credit > 0 ? ', credit ' . h(peso($credit)) : '' ?></span></div>
    <div class="inv-pick mb-3">
      <?php $lastVisit = null; foreach ($invoices as $i): $on = $only ? (int)$i['id'] === $pre : (!$pre || (int)$i['id'] === $pre || ($i['visit_id'] && (int)$i['visit_id'] === (int)(DB::value('SELECT visit_id FROM bl_invoices WHERE id = :p', ['p' => $pre]) ?? -1))); ?>
        <?php if ($i['visit_id'] && $i['visit_id'] !== $lastVisit): $lastVisit = $i['visit_id']; ?><div class="small text-muted mt-1">Visit <?= h((string)DB::value('SELECT visit_no FROM bl_visits WHERE id = :v', ['v' => $i['visit_id']])) ?>: settle together</div><?php endif; ?>
        <label class="inv-row <?= $on ? 'on' : '' ?>">
          <input class="form-check-input" type="checkbox" name="pay[<?= (int)$i['id'] ?>]" value="1" <?= $on ? 'checked' : '' ?> data-inv>
          <span><?= MB::bizLabel($i['business']) ?> <span class="ref"><?= h($i['invoice_no']) ?></span><span class="d-block small text-muted"><?= h(Billing::SOURCES[$i['source_type']][1] ?? '') ?> <?= h($i['source_ref']) ?>, <?= h(fdate($i['invoice_date'])) ?><?= (float)$i['paid'] > 0 ? ', paid ' . h(peso($i['paid'])) : '' ?><?= (float)$i['deposit_required'] > 0 && (float)$i['paid'] < (float)$i['deposit_required'] ? ', deposit ' . h(peso($i['deposit_required'])) : '' ?></span></span>
          <span class="num"><span class="small text-muted d-block">balance</span><?= h(money($i['balance'])) ?></span>
          <span class="alloc"><input class="form-control form-control-sm" type="number" step="0.01" min="0" max="<?= h((string)$i['balance']) ?>" name="amt[<?= (int)$i['id'] ?>]" value="<?= h(number_format((float)$i['balance'], 2, '.', '')) ?>" data-amt aria-label="Amount to pay"></span>
        </label>
      <?php endforeach; ?>
      <?php if (!$invoices): ?><div class="card"><?= empty_state('No open invoice for this customer.', 'check2-circle') ?></div><?php endif; ?>
    </div>
    <?php if ($invoices): ?>
    <div class="card"><div class="card-header"><i class="bi bi-wallet2"></i> Tenders</div><div class="card-body">
      <div id="tenders"></div>
      <div class="d-flex flex-wrap gap-1 mt-1"><button type="button" class="btn btn-sm btn-outline-secondary" id="addTender"><i class="bi bi-plus"></i> Split payment</button>
        <span class="ms-auto d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-secondary" data-cash="exact">Exact</button><?php foreach ([100, 500, 1000] as $b): ?><button type="button" class="btn btn-sm btn-outline-secondary" data-cash="<?= $b ?>">+<?= $b ?></button><?php endforeach; ?></span></div>
      <input class="form-control form-control-sm mt-3" name="note" placeholder="Note on the receipt (optional)">
    </div></div>
    <?php endif; ?>
    </form>
    <?php endif; ?>
  </div>
  <div class="col-lg-5">
    <?php if ($cust && $invoices): ?>
    <div class="card cart"><div class="card-body">
      <div class="pay-sum"><span>Invoices chosen</span><span class="num" id="sCount">0</span><span>Amount due</span><span class="grand" id="sDue">₱0.00</span>
        <span>Tendered</span><span class="num fs-5" id="sTen">₱0.00</span><span>Change</span><span class="chg" id="sChg">₱0.00</span></div>
      <div class="small text-danger mt-2" id="sMsg"></div>
      <button class="btn btn-primary btn-lg w-100 mt-3" form="payForm" id="payBtn"><i class="bi bi-check2-circle"></i> Record payment</button>
      <p class="small text-muted mt-2 mb-0">Each tender becomes a payment in the books, applied to the invoices of each business. E-wallet, card and bank payments need their reference number; only cash gives change.</p>
    </div></div>
    <?php endif; ?>
  </div>
</div>
<?php if ($cust && $invoices): ?>
<template id="tenderTpl"><div class="tender-row">
  <div><label class="form-label">Method</label><select class="form-select form-select-sm" name="t_method[]"><?php foreach ($methods as $m): ?><option value="<?= (int)$m['id'] ?>" data-type="<?= h($m['method_type']) ?>"><?= h($m['name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label">Amount</label><input class="form-control form-control-sm text-end" type="number" step="0.01" min="0" name="t_amount[]" data-tamt></div>
  <div><label class="form-label">Reference</label><input class="form-control form-control-sm" name="t_ref[]" placeholder="Ref. / approval no."></div>
  <div><button type="button" class="btn btn-sm btn-link text-danger" data-rm aria-label="Remove tender"><i class="bi bi-x-lg"></i></button></div></div></template>
<script>
mbReady(function () {
  const f = document.getElementById('payForm');
  const box = document.getElementById('tenders');
  const tpl = document.getElementById('tenderTpl');
  const peso = window.mbPeso;
  const due = () => { let d = 0, n = 0; f.querySelectorAll('[data-inv]').forEach((c) => { const row = c.closest('.inv-row'); row.classList.toggle('on', c.checked); if (c.checked) { n++; d += +row.querySelector('[data-amt]').value || 0; } }); return [Math.round(d * 100) / 100, n]; };
  function calc() {
    const [d, n] = due();
    let t = 0, cash = 0, other = 0;
    box.querySelectorAll('.tender-row').forEach((r) => { const v = +r.querySelector('[data-tamt]').value || 0; t += v; (r.querySelector('select').selectedOptions[0].dataset.type === 'cash') ? cash += v : other += v;
      r.querySelector('[name="t_ref[]"]').closest('div').style.visibility = r.querySelector('select').selectedOptions[0].dataset.type === 'cash' ? 'hidden' : 'visible'; });
    const chg = Math.max(0, t - d);
    document.getElementById('sCount').textContent = n;
    document.getElementById('sDue').textContent = peso(d);
    document.getElementById('sTen').textContent = peso(t);
    document.getElementById('sChg').textContent = peso(chg);
    let msg = '';
    if (other > d + 0.004) msg = 'Card, e-wallet and bank tenders cannot be more than the amount due.';
    else if (chg > cash + 0.004) msg = 'Change can only come from cash.';
    else if (t + 0.004 < d && t > 0) msg = 'Partial payment: ' + peso(d - t) + ' stays open (deposits are fine).';
    document.getElementById('sMsg').textContent = msg;
    document.getElementById('payBtn').disabled = !n || t <= 0 || (msg && !msg.startsWith('Partial'));
  }
  function addTender(amount) { const n = tpl.content.cloneNode(true); box.appendChild(n); const r = box.lastElementChild; if (amount) r.querySelector('[data-tamt]').value = amount.toFixed(2); r.querySelectorAll('input,select').forEach((el) => el.addEventListener('input', calc)); r.querySelector('select').addEventListener('change', calc); r.querySelector('[data-rm]').addEventListener('click', () => { if (box.children.length > 1) { r.remove(); calc(); } }); }
  document.getElementById('addTender').addEventListener('click', () => { const [d] = due(); let t = 0; box.querySelectorAll('[data-tamt]').forEach((i) => { t += +i.value || 0; }); addTender(Math.max(0, d - t)); calc(); });
  document.querySelectorAll('[data-cash]').forEach((b) => b.addEventListener('click', () => {
    const first = box.querySelector('.tender-row'); const sel = first.querySelector('select'); const cash = [...sel.options].find((o) => o.dataset.type === 'cash'); if (cash) sel.value = cash.value;
    const inp = first.querySelector('[data-tamt]'); inp.value = b.dataset.cash === 'exact' ? due()[0].toFixed(2) : ((+inp.value || 0) + +b.dataset.cash).toFixed(2); calc();
  }));
  f.querySelectorAll('[data-inv], [data-amt]').forEach((el) => el.addEventListener('input', calc));
  f.querySelectorAll('[data-inv]').forEach((el) => el.addEventListener('change', calc));
  addTender(due()[0]);
  calc();
  f.addEventListener('submit', () => { document.getElementById('payBtn').disabled = true; });
});
</script>
<?php endif; ?>
<?php
layout_end();
