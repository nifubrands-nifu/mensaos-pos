// MensaOS POS — dashboard behaviour
// Checks the session on load (api/auth/me), fills in the real signed-in
// staff member, and renders server-computed button states and wires lock/power to log out. There is no
// Clock In/Out here: attendance owns that, this page only consumes it.
//
// If the API isn't reachable (static file:// preview, or you just
// haven't set up the database yet) this fails quietly and leaves the
// static demo content in place — it never blocks the page.

(function () {
  const clockEl = document.getElementById('clock');
  function tick() {
    const now = new Date();
    clockEl.textContent = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }
  tick();
  setInterval(tick, 1000 * 15);

  const nameEl = document.getElementById('staffName');
  const avatarEl = document.getElementById('staffAvatar');

  // Who opened the shift, and who the cashier is (whoever settled its first order).
  fetch('api/till').then(r => r.ok ? r.json() : null).then(d => {
    const b = d && d.banner;
    const o = document.getElementById('shiftOpenedBy'), c = document.getElementById('shiftCashier');
    if (!o || !c) return;
    o.textContent = 'Shift opened by: ' + (b && b.opened_by ? b.opened_by : 'no open shift');
    c.textContent = 'Cashier: ' + (b ? (b.cashier || 'none yet') : '—');
  }).catch(() => {});

  fetch('api/auth/me')
    .then(res => {
      const contentType = res.headers.get('content-type') || '';
      if (!contentType.includes('application/json')) return null; // no backend reachable
      if (res.status === 401) {
        // Session expired / never logged in via the API — send back
        // to the PIN screen rather than showing a dashboard for nobody.
        window.location.href = '/';
        return null;
      }
      return res.json();
    })
    .then(data => {
      if (data && data.ok && nameEl && avatarEl) {
        nameEl.textContent = data.staff.name;
        avatarEl.textContent = data.staff.name.charAt(0).toUpperCase();
      }
      // Display only: clocking happens on attendance, never here.
      const statusEl = document.getElementById('staffStatus');
      if (data && data.ok && statusEl && data.attendance && data.attendance.clocked_in_at) {
        const d = new Date(data.attendance.clocked_in_at);
        statusEl.textContent = 'Clocked in · ' + d.toLocaleDateString([], { day: 'numeric', month: 'short' }) +
          ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
      }
    })
    .catch(() => { /* backend not running yet — keep static demo content */ });

  // ---- Registry-driven buttons --------------------------------------
  // The server decides per employee whether each data-action button is
  // enabled, disabled (with a reason) or hidden. This is rendering only;
  // every endpoint still enforces permissions itself.
  function signOut() {
    fetch('api/auth/logout', { method: 'POST' })
      .catch(() => {})
      .finally(() => { window.location.href = '/'; });
  }

  function toast(msg) { if (window.Toast) window.Toast.show(msg); }

  function applyActions(actions) {
    document.querySelectorAll('[data-action]').forEach(btn => {
      const a = actions[btn.dataset.action];
      if (!a) return;
      const host = btn.closest('li, .cash-grid > div') || btn;
      if (a.state === 'hidden') { host.hidden = true; return; }
      host.hidden = false;
      if (a.state === 'disabled') {
        btn.classList.add('is-disabled');
        btn.setAttribute('aria-disabled', 'true');
        btn.title = a.reason || 'Not available.';
        btn.dataset.reason = btn.title;
      } else {
        btn.classList.remove('is-disabled');
        btn.removeAttribute('aria-disabled');
        if (btn.dataset.action.indexOf('session.') !== 0) btn.removeAttribute('title');
        delete btn.dataset.reason;
      }
      if (a.href && !btn.dataset.href) btn.dataset.href = a.href;
      let b = btn.querySelector('.health-badge');
      if (a.badge) {
        if (!b) { b = document.createElement('span'); b.className = 'health-badge'; btn.appendChild(b); }
        b.className = 'health-badge health-badge--' + a.badge.state;
        b.textContent = a.badge.text;
      } else if (b) b.remove();
    });
    // A section with no visible button (a limited designation) disappears altogether, so a waiter sees the personal page section and nothing else.
    document.querySelectorAll('.tile').forEach(t => {
      const items = t.querySelectorAll('li, .cash-grid > div');
      if (items.length) t.hidden = [...items].every(i => i.hidden);
    });
  }

  document.addEventListener('click', e => {
    const btn = e.target.closest('[data-action]');
    if (!btn) return;
    const id = btn.dataset.action;
    if (id === 'session.lock') { signOut(); return; }
    if (btn.getAttribute('aria-disabled') === 'true') {
      toast(btn.dataset.reason || 'Not available.');
      return;
    }
    if (btn.dataset.href) window.location.href = btn.dataset.href;
  });

  fetch('api/dashboard/actions')
    .then(res => {
      const ct = res.headers.get('content-type') || '';
      if (!ct.includes('application/json') || !res.ok) return null;
      return res.json();
    })
    .then(data => { if (data && data.ok) applyActions(data.actions); })
    .catch(() => { /* static preview: leave buttons as authored */ });
})();
