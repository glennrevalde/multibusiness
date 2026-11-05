/* G-SMaRT Multi-Business System - interface behaviour shared by every page (no build step).
   Toasts, the themed confirm dialog, counting figures, the live clock, the top bar shadow,
   password reveal, notification polling and small helpers used by the operations screens. */
(function () {
  'use strict';

  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // ------------------------------------------------------------------ toasts
  function toast(msg, kind, ms) {
    let stack = document.getElementById('toastStack');
    if (!stack) { stack = document.createElement('div'); stack.id = 'toastStack'; stack.className = 'toast-stack'; document.body.appendChild(stack); }
    const t = document.createElement('div');
    t.className = 'mb-toast' + (kind ? ' is-' + kind : '');
    t.setAttribute('role', 'status');
    t.innerHTML = esc(msg);
    stack.appendChild(t);
    setTimeout(() => { t.classList.add('out'); setTimeout(() => t.remove(), 320); }, ms || 3600);
    return t;
  }
  window.mbToast = toast;

  // ------------------------------------------------------------------ confirm dialog (returns a promise)
  let cModal = null, cEl = null, cResolve = null;
  function mbConfirm(text, okLabel) {
    if (!window.bootstrap || !bootstrap.Modal) return Promise.resolve(window.confirm(text));
    if (!cEl) {
      cEl = document.createElement('div');
      cEl.className = 'modal fade';
      cEl.tabIndex = -1;
      cEl.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">'
        + '<div class="modal-header"><h5 class="modal-title">Please confirm</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
        + '<div class="modal-body"><p class="mb-0" data-text></p></div>'
        + '<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>'
        + '<button type="button" class="btn btn-primary" data-ok>Continue</button></div></div></div>';
      document.body.appendChild(cEl);
      cModal = new bootstrap.Modal(cEl);
      cEl.querySelector('[data-ok]').addEventListener('click', () => { const r = cResolve; cResolve = null; cModal.hide(); if (r) r(true); });
      cEl.addEventListener('hidden.bs.modal', () => { const r = cResolve; cResolve = null; if (r) r(false); });
      cEl.addEventListener('shown.bs.modal', () => cEl.querySelector('[data-ok]').focus());
    }
    cEl.querySelector('[data-text]').textContent = text;
    const ok = cEl.querySelector('[data-ok]');
    ok.textContent = okLabel || 'Continue';
    ok.className = 'btn ' + (/void|cancel|delete|remove|reject|refund|no.show|close/i.test(text + ' ' + (okLabel || '')) ? 'btn-danger' : 'btn-primary');
    return new Promise((resolve) => { cResolve = resolve; cModal.show(); });
  }
  window.mbConfirm = mbConfirm;

  // ------------------------------------------------------------------ figures that count up when they appear
  function countUp(el) {
    const target = parseFloat(el.dataset.count);
    if (isNaN(target)) return;
    const dec = parseInt(el.dataset.dec || (Math.abs(target % 1) > 0 ? '2' : '0'), 10);
    const prefix = el.dataset.prefix || '';
    const suffix = el.dataset.suffix || '';
    const out = (v) => prefix + v.toLocaleString('en-PH', { minimumFractionDigits: dec, maximumFractionDigits: dec }) + suffix;
    if (reduced || target === 0) { el.textContent = out(target); return; }
    const dur = 700, t0 = performance.now();
    const step = (now) => {
      const k = Math.min(1, (now - t0) / dur);
      const e = 1 - Math.pow(1 - k, 3);
      el.textContent = out(target * e);
      if (k < 1) requestAnimationFrame(step); else el.textContent = out(target);
    };
    requestAnimationFrame(step);
  }
  window.mbCountUp = countUp;
  const io = 'IntersectionObserver' in window ? new IntersectionObserver((entries) => {
    entries.forEach((en) => { if (en.isIntersecting) { countUp(en.target); io.unobserve(en.target); } });
  }, { threshold: .2 }) : null;
  document.querySelectorAll('[data-count]').forEach((el) => io ? io.observe(el) : countUp(el));

  // ------------------------------------------------------------------ the bar over the page casts a shadow once the page scrolls
  const bar = document.querySelector('[data-topbar]');
  if (bar) {
    const upd = () => bar.classList.toggle('is-scrolled', window.scrollY > 4);
    window.addEventListener('scroll', upd, { passive: true });
    upd();
  }

  // ------------------------------------------------------------------ clock on the side rail
  const clock = document.querySelector('[data-clock]');
  if (clock) {
    const tick = () => { clock.textContent = new Date().toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' }); };
    setInterval(tick, 15000);
  }

  // ------------------------------------------------------------------ show / hide a password
  document.querySelectorAll('.pw-wrap').forEach((w) => {
    const input = w.querySelector('input');
    const btn = w.querySelector('.pw-toggle');
    if (!input || !btn) return;
    btn.addEventListener('click', () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = '<i class="bi bi-' + (show ? 'eye-slash' : 'eye') + '"></i>';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  });

  // ------------------------------------------------------------------ notifications: the bell keeps its count without reloading
  const bell = document.querySelector('[data-notify-bell]');
  if (bell && bell.dataset.notifyUrl) {
    let last = parseInt((bell.querySelector('.count') || {}).textContent || '0', 10) || 0;
    const poll = () => {
      if (document.hidden) return;
      fetch(bell.dataset.notifyUrl, { headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
        .then((r) => r.ok ? r.json() : null).then((d) => {
          if (!d) return;
          let c = bell.querySelector('.count');
          if (d.count > 0) {
            if (!c) { c = document.createElement('span'); c.className = 'count'; bell.appendChild(c); }
            c.textContent = d.count > 99 ? '99+' : d.count;
          } else if (c) { c.remove(); }
          if (d.count > last && d.latest) toast(d.latest, '', 5200);
          last = d.count;
        }).catch(() => {});
    };
    setInterval(poll, 40000);
  }

  // ------------------------------------------------------------------ helpers for the live screens
  /** POST form data to a URL and get JSON back (the CSRF token is taken from the page) */
  window.mbPost = function (url, data) {
    const fd = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData) && data) Object.keys(data).forEach((k) => fd.append(k, data[k]));
    const tok = document.querySelector('meta[name="csrf-token"]') || document.querySelector('input[name="_csrf"]');
    if (tok && !fd.has('_csrf')) fd.append('_csrf', tok.content || tok.value);
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then((r) => r.json().catch(() => ({ ok: false, error: 'The server sent an unexpected answer (' + r.status + ').' })));
  };
  window.mbEsc = esc;
  window.mbPeso = (v) => '₱' + (Number(v) || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  /** minutes and seconds since a time: "12:05" or "1:02:05" */
  window.mbElapsed = function (fromMs, toMs) {
    let s = Math.max(0, Math.floor(((toMs || Date.now()) - fromMs) / 1000));
    const hh = Math.floor(s / 3600); s -= hh * 3600;
    const mm = Math.floor(s / 60); const ss = s - mm * 60;
    const p = (n) => String(n).padStart(2, '0');
    return (hh ? hh + ':' + p(mm) : String(mm)) + ':' + p(ss);
  };

  // live timers: <span data-since="epoch ms" data-until="epoch ms (optional)">
  function tickTimers() {
    const now = Date.now();
    document.querySelectorAll('[data-since]').forEach((el) => {
      const since = parseInt(el.dataset.since, 10);
      if (!since) return;
      el.textContent = window.mbElapsed(since, now);
      const until = parseInt(el.dataset.until || '0', 10);
      if (until) el.classList.toggle('is-over', now > until);
    });
    document.querySelectorAll('[data-left]').forEach((el) => {
      const end = parseInt(el.dataset.left, 10);
      if (!end) return;
      const left = end - now;
      el.textContent = (left < 0 ? '-' : '') + window.mbElapsed(now - Math.abs(left), now);
      el.classList.toggle('is-over', left < 0);
    });
    document.querySelectorAll('[data-progress-from]').forEach((el) => {
      const a = parseInt(el.dataset.progressFrom, 10), b = parseInt(el.dataset.progressTo, 10);
      if (!a || !b || b <= a) return;
      const k = Math.max(0, Math.min(1, (now - a) / (b - a)));
      el.style.width = (k * 100).toFixed(1) + '%';
      el.classList.toggle('is-over', now > b);
    });
  }
  tickTimers();
  setInterval(tickTimers, 1000);
  window.mbTickTimers = tickTimers;


  // ------------------------------------------------------------------ setup tables: the add / edit dialog is filled from the row
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-crud-open]');
    if (!b || !window.bootstrap) return;
    const m = document.getElementById(b.dataset.crudOpen);
    if (!m) return;
    const f = m.querySelector('form');
    f.reset();
    let row = {};
    try { row = JSON.parse(b.dataset.row || '{}'); } catch (err) { row = {}; }
    f.querySelector('[name="crud_pk"]').value = b.dataset.pk || '';
    const t = m.querySelector('.modal-title');
    t.textContent = b.dataset.pk ? t.dataset.titleEdit : t.dataset.titleAdd;
    f.querySelectorAll('[data-f]').forEach((el) => {
      const k = el.dataset.f;
      const v = row[k];
      if (el.hasAttribute('data-multi')) {
        const set = String(v == null ? '' : v).split(',');
        el.querySelectorAll('input').forEach((c) => { c.checked = set.includes(c.value); });
      } else if (el.type === 'checkbox') {
        el.checked = v !== undefined ? String(v) === '1' : el.defaultChecked;
      } else if (el.type === 'time') {
        el.value = v ? String(v).slice(0, 5) : '';
      } else if (el.type === 'datetime-local') {
        el.value = v ? String(v).replace(' ', 'T').slice(0, 16) : '';
      } else {
        el.value = v == null ? '' : v;
      }
    });
    // search boxes built over selects show the value just set
    f.querySelectorAll('select').forEach((s) => { if (s.comboSync) s.comboSync(); });
    bootstrap.Modal.getOrCreateInstance(m).show();
    setTimeout(() => { const first = f.querySelector('.modal-body input:not([type=hidden]):not([type=checkbox]), .modal-body select'); if (first) first.focus(); }, 250);
  });


  /** Copy the last row of a line editor as a new empty row (search boxes are rebuilt, not copied) */
  window.mbCloneRow = function (src) {
    const tr = src.cloneNode(true);
    tr.querySelectorAll('.combo').forEach((c) => {
      const s = c.querySelector('select');
      if (!s) { c.remove(); return; }
      c.replaceWith(s);
      s.classList.remove('combo-src'); delete s.dataset.comboReady; s.removeAttribute('tabindex'); s.style.display = '';
    });
    tr.querySelectorAll('input').forEach((i) => { if (i.type === 'checkbox') i.checked = false; else i.value = ''; });
    tr.querySelectorAll('select').forEach((s) => { s.selectedIndex = 0; s.dataset.val = ''; });
    src.parentNode.appendChild(tr);
    if (window.AppCombo) window.AppCombo.init(tr);
    return tr;
  };

  // copy buttons
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-copy]');
    if (!b) return;
    navigator.clipboard && navigator.clipboard.writeText(b.dataset.copy).then(() => toast('Copied: ' + b.dataset.copy, 'ok', 1800));
  });

  // flash messages fade away after a while (errors stay)
  document.querySelectorAll('.main-area > .alert-success.alert-dismissible, .main-area > .alert-info.alert-dismissible').forEach((a) => {
    setTimeout(() => { if (window.bootstrap && bootstrap.Alert) bootstrap.Alert.getOrCreateInstance(a).close(); }, 7000);
  });
})();
