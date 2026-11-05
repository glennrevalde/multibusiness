<?php
/** The booking form (a dialog on the calendar and the reservations list). Posted to Reservations, priced live. */
$__courts = PB::courts();
$__equip = DB::all('SELECT * FROM pb_equipment WHERE is_active = 1 ORDER BY name');
$__slot = PB::slot();
$__mins = [];
for ($m = max($__slot, (int)MB::setting('pb_min_minutes')); $m <= max(240, (int)MB::setting('pb_max_minutes')); $m += $__slot) {
    $__mins[$m] = MB::minutes($m);
}
?>
<div class="modal fade" id="bookModal" tabindex="-1" aria-labelledby="bookTitle"><div class="modal-dialog modal-lg modal-dialog-scrollable">
  <form class="modal-content" method="post" action="<?= h(url('pb.reservations', ['a' => 'new'])) ?>" id="bookForm">
    <?= csrf_field() ?><?= MB::keyField() ?>
    <div class="modal-header"><h5 class="modal-title" id="bookTitle">New court booking</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <div class="row g-3">
        <div class="col-md-4"><label class="form-label">Court</label><select class="form-select" name="court_id" required>
          <?php foreach ($__courts as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name'] . ' (' . $c['setting'] . ')') ?></option><?php endforeach; ?></select></div>
        <div class="col-md-5"><label class="form-label">Start</label><input class="form-control" type="datetime-local" name="start" step="<?= $__slot * 60 ?>" required
          value="<?= h(date('Y-m-d\TH:', MB::ts() + 3600) . '00') ?>"></div>
        <div class="col-md-3"><label class="form-label">Duration</label><select class="form-select" name="minutes"><?= options($__mins, 60) ?></select></div>
        <div class="col-md-8"><?= customer_picker() ?></div>
        <div class="col-md-4"><label class="form-label">Players</label><input class="form-control" type="number" name="players" min="1" max="12" value="4"></div>
        <div class="col-md-4"><label class="form-label">Taken by</label><select class="form-select" name="channel"><?= options(['walk_in' => 'Walk-in', 'phone' => 'Phone / message', 'staff' => 'Staff-assisted'], 'walk_in') ?></select></div>
        <div class="col-md-4"><label class="form-label">Kind</label><select class="form-select" name="kind"><?= options(['regular' => 'Regular play', 'coaching' => 'Coaching session', 'tournament' => 'Tournament', 'private_event' => 'Private event'], 'regular') ?></select></div>
        <div class="col-md-4"><label class="form-label">Coaching (hours)</label><input class="form-control" type="number" name="coaching_hours" min="0" step="0.5" value="0"></div>
        <?php if ($__equip): ?>
        <div class="col-12"><label class="form-label">Equipment to rent</label><div class="row g-2">
          <?php foreach ($__equip as $e): $free = (int)$e['qty_total'] - (int)$e['qty_out'] - (int)$e['qty_damaged']; ?>
            <div class="col-6 col-md-4"><div class="input-group input-group-sm"><span class="input-group-text" style="min-width:60%"><?= h($e['name']) ?></span>
              <input class="form-control" type="number" min="0" max="<?= $free ?>" name="equipment[<?= (int)$e['id'] ?>]" value="0" title="<?= $free ?> available, <?= h(peso($e['rental_fee'])) ?> each"></div></div>
          <?php endforeach; ?></div></div>
        <?php endif; ?>
        <div class="col-md-4"><label class="form-label">Repeat weekly</label><select class="form-select" name="recurring_weeks"><?= options([1 => 'Once', 4 => 'For 4 weeks', 8 => 'For 8 weeks', 12 => 'For 12 weeks'], 1) ?></select></div>
        <?php if (Access::special('max_discount_pct') !== '0' || Access::isAdmin()): ?>
        <div class="col-md-4"><label class="form-label">Discount (₱)</label><input class="form-control" type="number" name="discount" min="0" step="0.01" value="0"></div>
        <div class="col-md-4"><label class="form-label">Discount reason</label><input class="form-control" name="discount_note" maxlength="60"></div>
        <?php endif; ?>
        <div class="col-12"><label class="form-label">Notes</label><input class="form-control" name="notes" maxlength="250"></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="bkConfirm" checked><label class="form-check-label" for="bkConfirm">Confirm now (to be paid at the counter). Untick to hold it for <?= (int)MB::setting('pb_hold_minutes') ?> minutes until the deposit is paid.</label></div></div>
      </div>
      <div class="well mt-3" id="bkQuote"><span class="text-muted">Choose the court and time to see the price.</span></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-check2"></i> Book</button></div>
  </form>
</div></div>
<script>
mbReady(function () {
  const f = document.getElementById('bookForm');
  if (!f) return;
  const out = document.getElementById('bkQuote');
  let tm = null;
  const quote = () => {
    clearTimeout(tm);
    tm = setTimeout(() => {
      const q = new URLSearchParams({ court_id: f.court_id.value, start: f.start.value, minutes: f.minutes.value, customer_id: f.customer_id ? f.customer_id.value : '', players: f.players.value });
      out.innerHTML = '<div class="skeleton" style="height:22px"></div>';
      fetch(<?= json_encode(url('pb.reservations', ['a' => 'quote'])) ?> + '&' + q.toString(), { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
        if (d.problem) { out.innerHTML = '<span class="text-danger fw-semibold"><i class="bi bi-x-octagon"></i> ' + window.mbEsc(d.problem) + '</span>'; return; }
        out.innerHTML = '<div class="d-flex flex-wrap justify-content-between gap-2"><span><strong>' + window.mbEsc(d.rate_name) + '</strong> rate, ' + window.mbEsc(d.hours) + ' h'
          + (d.discount > 0 ? '<br><span class="text-success">Member saving ' + window.mbPeso(d.discount) + '</span>' : '') + (d.extra ? '<br>' + window.mbEsc(d.extra) : '') + '</span>'
          + '<span class="text-end"><span class="big-num">' + window.mbPeso(d.net) + '</span><br><span class="small text-muted">court time; deposit ' + window.mbPeso(d.deposit) + '</span></span></div>';
      }).catch(() => { out.textContent = 'The price could not be worked out.'; });
    }, 250);
  };
  f.querySelectorAll('select, input').forEach((el) => el.addEventListener('change', quote));
  document.getElementById('bookModal').addEventListener('shown.bs.modal', quote);
});
</script>
