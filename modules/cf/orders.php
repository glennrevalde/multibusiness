<?php
declare(strict_types=1);

/** Coffee Orders: every order from the counter, the courts, the lounge and online; accept, follow, hand over, cancel. */
MB::requireBiz('cf');
$pageKey = 'cf.orders';
$a = (string)g('a', 'list');
$id = (int)(p('id') ?: g('id'));

ops_actions([
    'accept' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CF::accept($id);
        return 'Accepted and sent to the bar.';
    },
    'cancel' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CF::cancel($id, (string)p('reason'));
        $o = DB::row('SELECT customer_id FROM cf_orders WHERE id = :id', ['id' => $id]);
        return 'Order cancelled.' . (Billing::creditOf((int)$o['customer_id']) > 0 ? ' What was paid is now the customer\'s credit: refund it in Billing > Refunds.' : '');
    },
    'item' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        CF::itemStatus((int)p('item'), (string)p('to'));
        return 'Item updated.';
    },
    'step' => function () use ($id, $pageKey) {
        Access::require($pageKey, 'edit');
        CF::orderStep($id, (string)p('to'));
        if (p('to') === 'served') {
            CF::complete($id);
        }
        return 'Updated.';
    },
    'table_clear' => function () use ($pageKey) {
        Access::require($pageKey, 'edit');
        DB::update('cf_tables', ['status' => 'open', 'status_at' => MB::now()], 'id = :id', ['id' => (int)p('table')]);
        return 'Table is free.';
    },
]);

if ($a === 'view') {
    $o = DB::row('SELECT o.*, c.name AS customer, c.mobile, t.code AS table_code FROM cf_orders o JOIN customers c ON c.id = o.customer_id LEFT JOIN cf_tables t ON t.id = o.table_id WHERE o.id = :id', ['id' => $id]);
    if (!$o) {
        flash('warning', 'Order not found.');
        redirect(url($pageKey));
    }
    $items = DB::all('SELECT * FROM cf_order_items WHERE order_id = :o ORDER BY id', ['o' => $id]);
    $del = DB::row('SELECT d.*, z.name AS zone, e.full_name AS rider FROM cf_deliveries d LEFT JOIN cf_delivery_zones z ON z.id = d.zone_id LEFT JOIN mb_employees e ON e.id = d.rider_id WHERE d.order_id = :o', ['o' => $id]);
    $events = DB::all('SELECT e.*, u.full_name FROM cf_order_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.order_id = :o ORDER BY e.id', ['o' => $id]);
    $inv = Billing::invoiceFor('cf_order', $id);
    $edit = Access::can($pageKey, 'edit');
    $actions = '';
    if ($edit && $o['status'] === 'pending') {
        $actions .= act_btn('accept', 'Accept, send to the bar', ['id' => $id], 'btn-primary', 'check2-circle');
    }
    if ($inv && in_array($inv['status'], ['open', 'partial'], true)) {
        $actions .= ' ' . checkout_link((int)$o['customer_id'], 'Collect ' . peso($inv['balance']), 'btn-outline-primary', ['inv' => $inv['id']]);
    }
    if ($inv) {
        $actions .= ' ' . page_btn('bill.print', ['doc' => 'order', 'id' => $id], 'Print', 'btn-outline-secondary', 'printer');
    }
    layout_start('Order ' . $o['order_no'], ['actions' => $actions, 'subtitle' => (CF::ORDER_TYPES[$o['order_type']] ?? '') . ', ' . $o['source'] . ', ' . fdatetime($o['created_at'])]);
    ?>
    <div class="row g-3">
      <div class="col-lg-7">
        <div class="card mb-3"><div class="card-body">
          <div class="d-flex justify-content-between mb-3"><div><div class="small text-muted">Status</div><div class="fs-5"><?= MB::status($o['status'], in_array($o['status'], CF::KITCHEN, true)) ?></div></div>
            <div class="text-end"><div class="small text-muted">Total</div><div class="big-num"><?= h(peso($o['total'])) ?></div><div class="small"><?= pay_state('cf_order', $id) ?></div></div></div>
          <dl class="dl">
            <?= dl_row('Customer', safe_link('crm.customers', ['a' => 'view', 'id' => $o['customer_id']], $o['customer']) . ($o['customer_name'] ? ' <span class="muted">cup: ' . h($o['customer_name']) . '</span>' : '')) ?>
            <?php if ($o['table_code']): ?><?= dl_row('Table', h($o['table_code'])) ?><?php endif; ?>
            <?php if ($o['link_type']): ?><?= dl_row('Ordered during', $o['link_type'] === 'pb_reservation' ? safe_link('pb.reservations', ['a' => 'view', 'id' => $o['link_id']], 'Court booking ' . DB::value('SELECT ref_no FROM pb_reservations WHERE id = :i', ['i' => $o['link_id']]))
                : safe_link('cw.jobs', ['a' => 'view', 'id' => $o['link_id']], 'Carwash job ' . DB::value('SELECT job_no FROM cw_jobs WHERE id = :i', ['i' => $o['link_id']]))) ?><?php endif; ?>
            <?php if ($o['pickup_at']): ?><?= dl_row('Pickup at', h(fdatetime($o['pickup_at']))) ?><?php endif; ?>
            <?php if ((float)$o['discount'] > 0): ?><?= dl_row('Discount', h(peso($o['discount']) . ' (' . $o['promo_note'] . ')')) ?><?php endif; ?>
            <?= dl_row('Payment', h(['now' => 'Pay now', 'later' => 'Pay later', 'cod' => 'Cash on delivery', 'online' => 'Paid online', 'account' => 'On account'][$o['payment_mode']] ?? $o['payment_mode'])) ?>
            <?= dl_row('Invoice', $inv ? Txn::link((int)$inv['txn_id'], $inv['invoice_no']) : '-') ?>
            <?php if ($o['notes']): ?><?= dl_row('Notes', h($o['notes'])) ?><?php endif; ?>
            <?php if ($o['cancel_reason']): ?><?= dl_row('Cancelled', h($o['cancel_reason'])) ?><?php endif; ?>
          </dl></div></div>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-cup"></i> Items</div>
          <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Item</th><th class="text-end">Qty</th><th class="text-end">Price</th><th class="text-end">Amount</th><th>Bar</th><?php if (Access::viewCosts()): ?><th class="text-end">Recipe cost</th><?php endif; ?><th></th></tr></thead><tbody>
          <?php foreach ($items as $it): $mods = DB::column('SELECT name FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $it['id']]); ?>
            <tr class="<?= $it['status'] === 'cancelled' ? 'text-muted' : '' ?>"><td><strong><?= h($it['name']) ?></strong> <?= h(trim($it['variant_name'] . ' ' . $it['temp'])) ?><?= $mods ? '<div class="small text-muted">' . h(implode(', ', $mods)) . '</div>' : '' ?><?= $it['notes'] ? '<div class="small text-warning">' . h($it['notes']) . '</div>' : '' ?></td>
              <td class="num"><?= (int)$it['qty'] ?></td><td class="num"><?= h(money($it['unit_price'])) ?></td><td class="num"><?= h(money($it['amount'])) ?></td><td><?= MB::status($it['status']) ?></td>
              <?php if (Access::viewCosts()): ?><td class="num"><?= (int)$it['consumed'] ? h(money($it['recipe_cost'])) : '<span class="muted">not used yet</span>' ?></td><?php endif; ?>
              <td class="text-end"><?php if ($edit && in_array($o['status'], ['accepted', 'preparing', 'ready'], true) && in_array($it['status'], ['waiting', 'preparing'], true)): ?>
                <?= act_btn('item', $it['status'] === 'waiting' ? 'Start' : 'Ready', ['id' => $id, 'item' => $it['id'], 'to' => $it['status'] === 'waiting' ? 'preparing' : 'ready'], 'btn-outline-primary') ?>
                <?= act_btn('item', 'Cancel', ['id' => $id, 'item' => $it['id'], 'to' => 'cancelled'], 'btn-link text-danger', '', $it['status'] === 'preparing' ? 'Cancel this item? Its ingredients were already used and stay used.' : 'Cancel this item?') ?><?php endif; ?></td></tr>
          <?php endforeach; ?>
          </tbody><tfoot><tr><td colspan="3">Subtotal<?= (float)$o['discount'] > 0 ? ', less ' . h(peso($o['discount'])) : '' ?><?= (float)$o['delivery_fee'] > 0 ? ', delivery ' . h(peso($o['delivery_fee'])) : '' ?></td><td class="num"><?= h(money($o['total'])) ?></td><td colspan="3"></td></tr></tfoot></table></div>
          <?php if ($edit && in_array($o['status'], ['accepted', 'preparing'], true)): ?><div class="card-body border-top d-flex gap-2"><?= act_btn('step', 'All ready', ['id' => $id, 'to' => 'ready'], 'btn-outline-primary') ?></div><?php endif; ?>
          <?php if ($edit && $o['status'] === 'ready' && $o['order_type'] !== 'delivery'): ?><div class="card-body border-top"><?= act_btn('step', 'Handed over / served', ['id' => $id, 'to' => 'served'], 'btn-primary', 'check2-all') ?></div><?php endif; ?>
        </div>
        <?php if ($del): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-bicycle"></i> Delivery</div><div class="card-body"><dl class="dl">
          <?= dl_row('Status', MB::status($del['status'])) ?><?= dl_row('Address', h($del['address'] . ($del['landmark'] ? ' (' . $del['landmark'] . ')' : '')) . '<div class="small text-muted">' . h($del['zone'] ?? '') . '</div>') ?>
          <?= dl_row('Contact', h($del['contact_name'] . ', ' . $del['contact_phone'])) ?><?php if ($del['instructions']): ?><?= dl_row('Instructions', h($del['instructions'])) ?><?php endif; ?>
          <?= dl_row('Rider', h($del['rider'] ?? ($del['third_party'] ? $del['third_party'] . ' ' . $del['third_party_ref'] : 'Not assigned'))) ?>
          <?php if ((float)$del['cod_amount'] > 0): ?><?= dl_row('Cash on delivery', h(peso($del['cod_amount'])) . ((float)$del['cod_collected'] > 0 ? ', collected ' . h(peso($del['cod_collected'])) . ($del['remittance_id'] ? ', remitted' : ', with the rider') : '')) ?><?php endif; ?>
          <?php if ($del['proof_name'] || $del['proof_file']): ?><?= dl_row('Proof', h($del['proof_name'] ?? '') . ($del['proof_file'] ? ' <a href="' . h(url('file.upload', ['f' => $del['proof_file']])) . '" target="_blank">photo</a>' : '')) ?><?php endif; ?>
          <?php if ($del['failed_reason']): ?><?= dl_row('Failed', h($del['failed_reason'])) ?><?php endif; ?>
        </dl><a class="btn btn-sm btn-outline-secondary" href="<?= h(url('cf.dispatch')) ?>">Open dispatch</a></div></div>
        <?php endif; ?>
      </div>
      <div class="col-lg-5">
        <?php if ($edit && !in_array($o['status'], ['completed', 'cancelled'], true)): ?>
        <div class="card mb-3"><div class="card-header"><i class="bi bi-x-octagon"></i> Cancel the order</div><div class="card-body">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= $id ?>">
            <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason" required>
            <p class="small text-muted">Items not started are dropped. Items already prepared keep their ingredients used (never put back in stock). What was paid becomes the customer's credit to refund.</p>
            <button class="btn btn-sm btn-outline-danger" data-confirm="Cancel this order?">Cancel order</button></form></div></div>
        <?php endif; ?>
        <div class="card"><div class="card-header"><i class="bi bi-clock-history"></i> History</div><ul class="list-tight">
          <?php foreach ($events as $e): ?><li><span><?= MB::status($e['new_status']) ?><span class="sub"><?= h($e['note'] ?? '') ?></span></span><span class="small text-muted text-end"><?= h(MB::time($e['created_at'])) ?><br><?= h($e['full_name'] ?? 'Online') ?></span></li><?php endforeach; ?></ul></div>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ---------------------------------------------------------------- list
$status = (string)g('status');
$src = (string)g('source');
$from = gdate('from', today());
$to = gdate('to', today());
$q = trim((string)g('q'));
$p = ['a' => $from . ' 00:00:00', 'b' => $to . ' 23:59:59'];
$where = 'o.created_at BETWEEN :a AND :b';
if ($status === 'open') {
    $where .= " AND o.status IN ('pending','accepted','preparing','ready','served')";
} elseif ($status !== '') {
    $where .= ' AND o.status = :s';
    $p['s'] = $status;
}
if ($src !== '') {
    $where .= ' AND o.source = :src';
    $p['src'] = $src;
}
if ($q !== '') {
    $where .= ' AND (o.order_no LIKE :q OR c.name LIKE :q2 OR o.customer_name LIKE :q3)';
    $p += ['q' => "%$q%", 'q2' => "%$q%", 'q3' => "%$q%"];
}
$total = (int)DB::value("SELECT COUNT(*) FROM cf_orders o JOIN customers c ON c.id = o.customer_id WHERE $where", $p);
$sum = (float)DB::value("SELECT COALESCE(SUM(o.total),0) FROM cf_orders o JOIN customers c ON c.id = o.customer_id WHERE $where AND o.status NOT IN ('cancelled','parked')", $p);
$pg = page_no();
$rows = DB::all("SELECT o.*, c.name AS customer, i.status AS pay FROM cf_orders o JOIN customers c ON c.id = o.customer_id LEFT JOIN bl_invoices i ON i.source_type = 'cf_order' AND i.source_id = o.id
                 WHERE $where ORDER BY o.id DESC LIMIT 50 OFFSET " . (($pg - 1) * 50), $p);
$tables = DB::all("SELECT * FROM cf_tables WHERE status <> 'open' AND is_active = 1 ORDER BY code");
layout_start('Coffee Orders', ['actions' => page_btn('cf.pos', [], 'POS', 'btn-primary', 'cup-hot') . ' ' . page_btn('cf.kitchen', [], 'Kitchen display', 'btn-outline-secondary', 'display')]);
?>
<form class="toolbar" method="get"><input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <input class="form-control form-control-sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Order no. or name">
  <select class="form-select form-select-sm" name="status"><?= options(['' => 'All statuses', 'open' => 'Open', 'pending' => 'Pending', 'accepted' => 'Accepted', 'preparing' => 'Preparing', 'ready' => 'Ready',
      'completed' => 'Completed', 'cancelled' => 'Cancelled', 'parked' => 'Parked'], $status) ?></select>
  <select class="form-select form-select-sm" name="source"><?= options(['' => 'All sources', 'pos' => 'Counter', 'online' => 'Online', 'court' => 'Courtside', 'carwash' => 'Carwash lounge'], $src) ?></select>
  <input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>">
  <button class="btn btn-sm btn-outline-secondary">Show</button><span class="grow"></span><span class="small text-muted">Orders total <strong><?= h(peso($sum)) ?></strong></span></form>
<?php if ($tables): ?><div class="toolbar"><span class="small text-muted">Tables to clear:</span><?php foreach ($tables as $t): ?><?= act_btn('table_clear', $t['code'] . ' ' . ($t['status'] === 'clearing' ? 'clear' : 'occupied'), ['table' => $t['id']], 'btn-outline-secondary') ?><?php endforeach; ?></div><?php endif; ?>
<div class="card"><div class="table-responsive"><table class="table table-hover">
  <thead><tr><th>Order</th><th>Time</th><th>Type</th><th>Customer</th><th>Status</th><th class="text-end">Total</th><th>Payment</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><a class="ref" href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['order_no']) ?></a></td><td class="text-nowrap"><?= h(date('M j, g:i A', strtotime($r['created_at']))) ?></td>
    <td><?= h(CF::ORDER_TYPES[$r['order_type']] ?? '') ?> <span class="small text-muted"><?= h($r['source']) ?></span></td><td><?= h($r['customer_name'] ?: $r['customer']) ?></td>
    <td><?= MB::status($r['status']) ?><?= $r['delivery_status'] ? ' <span class="small text-muted">' . h(MB::statusText($r['delivery_status'])) . '</span>' : '' ?></td><td class="num"><?= h(money($r['total'])) ?></td><td><?= $r['pay'] ? MB::status($r['pay']) : '' ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php if (!$rows): ?><?= empty_state('No orders for these filters.', 'cup') ?><?php endif; ?></div>
<?= pager($total, 50, $pg) ?>
<?php
layout_end();
