// MensaOS POS — login screen behaviour
// Talks to api/auth/login. If the API can't be reached at all
// (e.g. you're opening these files directly with file:// rather than
// through a PHP server) it falls back to the old static-demo redirect
// so the front-end is still browsable on its own.

(function () {
  const dots = Array.from(document.querySelectorAll('#pinDots i'));
  const keypad = document.getElementById('keypad');
  const prompt = document.getElementById('pinPrompt');
  const loginBtn = document.getElementById('loginBtn');
  let pin = '';
  let submitting = false;
  const MAX_LEN = dots.length;

  function render() {
    dots.forEach((dot, i) => dot.classList.toggle('filled', i < pin.length));
    const ready = pin.length === MAX_LEN && !submitting;
    loginBtn.disabled = !ready;
    loginBtn.classList.toggle('is-ready', ready);
  }

  function showMessage(text, isError) {
    prompt.textContent = text;
    prompt.style.color = isError ? '#B0452E' : '';
  }

  function resetPrompt() {
    showMessage('To sign in, enter your PIN or swipe your card', false);
  }

  function showError(text) {
    showMessage(text || 'Incorrect PIN — try again', true);
    pin = '';
    render();
    setTimeout(resetPrompt, 1600);
  }

  // Valid PIN, but the employee has not clocked in yet: offer to clock in and sign in with one tap.
  let pendingPin = '';
  function showClockInFirst(text) {
    showMessage((text || 'Please clock in first.') + ' ', true);
    const go = document.createElement('button');
    go.type = 'button';
    go.id = 'clockInAndSignIn';
    go.textContent = 'Clock in and sign in';
    go.style.cssText = 'margin-left:6px;padding:6px 12px;border:0;border-radius:8px;background:#DE3163;color:#fff;font-weight:600;cursor:pointer';
    go.addEventListener('click', () => {
      if (submitting || !pendingPin) return;
      pin = pendingPin;
      submitPin(true);
    });
    prompt.appendChild(go);
    const link = document.createElement('a');
    link.href = 'attendance';
    link.textContent = 'Attendance page';
    link.style.cssText = 'margin-left:10px;color:inherit;font-weight:600';
    prompt.appendChild(link);
    setTimeout(() => { pendingPin = ''; resetPrompt(); }, 15000);
  }

  async function submitPin(clockIn) {
    submitting = true;
    render();
    showMessage('Checking PIN…', false);

    try {
      const res = await fetch('api/auth/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(clockIn === true ? { pin, clock_in: true } : { pin }),
      });

      // Non-JSON / unreachable API (e.g. static file:// preview) —
      // fall back to the demo flow instead of dead-ending the UI.
      const contentType = res.headers.get('content-type') || '';
      if (!contentType.includes('application/json')) {
        window.location.href = 'menu';
        return;
      }

      const data = await res.json();

      if (data.ok) {
        sessionStorage.setItem('staffName', data.staff.name);
        sessionStorage.setItem('staffRole', data.staff.role);
        window.location.href = data.staff.home || 'menu';
      } else if (data.code === 'ATTENDANCE_REQUIRED') {
        submitting = false;
        pendingPin = pin;
        pin = '';
        render();
        showClockInFirst(data.error);
      } else {
        submitting = false;
        showError(data.error);
      }
    } catch (err) {
      // Backend not running / not reachable at all — same fallback.
      window.location.href = 'menu';
    }
  }

  keypad.addEventListener('click', (e) => {
    const btn = e.target.closest('.key');
    if (!btn || submitting) return;
    const key = btn.dataset.key;

    if (key === 'clear') {
      pin = '';
    } else if (key === 'back') {
      pin = pin.slice(0, -1);
    } else if (pin.length < MAX_LEN) {
      pin += key;
    }
    render();
  });

  loginBtn.addEventListener('click', () => {
    if (pin.length === MAX_LEN && !submitting) submitPin();
  });

  // Keyboard support for desktop testing
  window.addEventListener('keydown', (e) => {
    if (submitting || (e.target && /^(INPUT|TEXTAREA)$/.test(e.target.tagName))) return;
    if (/^[0-9]$/.test(e.key) && pin.length < MAX_LEN) {
      pin += e.key;
      render();
    } else if (e.key === 'Backspace') {
      pin = pin.slice(0, -1);
      render();
    } else if (e.key === 'Enter' && pin.length === MAX_LEN) {
      submitPin();
    }
  });

  // ---- Notices: announcements, bookings, late arrivals and the licence all come from the server -----------------
  // (api/notices/login is public and carries no names or amounts). Refreshed every minute; if it cannot be
  // reached the area simply stays as it was, and never blocks signing in.
  const stack = document.getElementById('noticeStack');
  const licenseNote = document.getElementById('licenseNote');
  const clock = iso => new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  const CLASS = { booking: { info: 'reserve', critical: 'warning' }, announcement: { info: 'note', warning: 'caution', critical: 'warning' }, license: { warning: 'caution', critical: 'warning' }, version: { info: 'note', warning: 'caution', critical: 'warning' } };

  function noticeCard(n) {
    const kind = (CLASS[n.source] && CLASS[n.source][n.level]) || (n.level === 'critical' ? 'warning' : 'note');
    const variant = n.source === 'booking' && n.kind === 'banquet' && n.level === 'info' ? 'banquet' : kind;
    const el = document.createElement('div');
    el.className = 'schedule-card schedule-card--' + variant;
    const bar = document.createElement('div'); bar.className = 'schedule-card__bar';
    const body = document.createElement('div'); body.className = 'schedule-card__body';
    const add = (cls, text) => { if (!text) return; const d = document.createElement('div'); d.className = cls; d.textContent = text; body.appendChild(d); };
    if (n.at) {
      add('schedule-card__time', clock(n.at));
      add('schedule-card__meta', n.title + (n.body ? ' \u00b7 ' + n.body : ''));
      if (n.late_minutes) add('schedule-card__warning-msg', 'Late ' + n.late_minutes + ' min');
    } else {
      add('schedule-card__title', n.title);
      add('schedule-card__meta', n.body);
      if (n.level === 'critical') add('schedule-card__warning-msg', 'Important');
    }
    el.append(bar, body);
    return el;
  }

  async function loadNotices() {
    try {
      const res = await fetch('api/notices/login', { headers: { Accept: 'application/json' }, cache: 'no-store' });
      if (!res.ok) return;
      const d = await res.json();
      if (!d || !d.ok) return;
      stack.replaceChildren(...d.notices.map(noticeCard));
      const logo = document.getElementById('brandLogo'), text = document.getElementById('brandText');
      if (logo && text) {   // the venue's logo from the back office; without one the word mark stays
        if (typeof d.logo === 'string' && d.logo.startsWith('data:image/')) { logo.src = d.logo; logo.hidden = false; text.hidden = true; }
        else { logo.hidden = true; text.hidden = false; }
      }
      const hero = document.querySelector('.login-hero');   // the venue's own picture from the back office, full panel
      if (hero) {
        if (typeof d.hero === 'string' && d.hero.startsWith('/api/login-image')) {
          hero.style.backgroundImage = 'linear-gradient(rgba(7,13,34,.15), rgba(7,13,34,.35)), url("' + d.hero + '")'; hero.style.backgroundSize = 'cover'; hero.style.backgroundPosition = 'center';
          const art = hero.querySelector('.login-hero__art'), cap = hero.querySelector('.login-hero__caption'); if (art) art.style.display = 'none'; if (cap) cap.style.display = 'none';
        } else { hero.style.backgroundImage = ''; const art = hero.querySelector('.login-hero__art'), cap = hero.querySelector('.login-hero__caption'); if (art) art.style.display = ''; if (cap) cap.style.display = ''; }
      }
      if (d.license) {
        licenseNote.textContent = d.license.text;
        licenseNote.classList.toggle('is-warn', d.license.state !== 'ok');
        licenseNote.hidden = false;
      } else licenseNote.hidden = true;
    } catch (e) { /* offline: keep whatever is showing */ }
  }
  loadNotices();
  setInterval(() => { if (!document.hidden) loadNotices(); }, 60000);

  render();

  // The System Admin (made in the Back Office, synced here) signs in with the Back Office username and password; everyone else uses the PIN pad.
  (function () {
    const foot = document.querySelector('.login-footer'); if (!foot) return;
    const link = document.createElement('button'); link.type = 'button'; link.textContent = 'System administrator sign in'; link.className = 'sysadmin-link';
    link.style.cssText = 'background:none;border:0;color:inherit;opacity:.75;text-decoration:underline;cursor:pointer;font:inherit;margin-top:8px';
    foot.appendChild(link);
    link.onclick = function () {
      const ov = document.createElement('div'); ov.style.cssText = 'position:fixed;inset:0;background:rgba(7,13,34,.7);display:grid;place-items:center;z-index:9999';
      ov.innerHTML = '<form style="background:#fff;color:#072D59;padding:22px;border-radius:14px;width:min(360px,92vw);display:grid;gap:10px"><b style="font-size:18px">System administrator</b>' +
        '<input name="u" value="Admin" autocomplete="username" style="padding:10px;border:1px solid #ccd;border-radius:8px"><input name="p" type="password" placeholder="Password" autocomplete="current-password" style="padding:10px;border:1px solid #ccd;border-radius:8px">' +
        '<div class="m" style="color:#c0392b;min-height:18px;font-size:13px"></div><div style="display:flex;gap:8px;justify-content:flex-end"><button type="button" class="c" style="padding:9px 14px">Cancel</button><button class="g" style="padding:9px 16px;background:#FD6E88;border:0;border-radius:8px;color:#fff;font-weight:700">Sign in</button></div></form>';
      document.body.appendChild(ov);
      const f = ov.querySelector('form'), m = ov.querySelector('.m'); f.p.focus();
      ov.querySelector('.c').onclick = () => ov.remove();
      f.onsubmit = async e => {
        e.preventDefault(); m.textContent = '';
        try {
          const r = await fetch('api/auth/login-password', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ username: f.u.value.trim(), password: f.p.value }) });
          const d = await r.json();
          if (d.ok) { sessionStorage.setItem('staffName', d.staff.name); sessionStorage.setItem('staffRole', d.staff.role); window.location.href = d.staff.home || 'menu'; return; }
          m.textContent = d.error || 'Could not sign in.';
        } catch (x) { m.textContent = 'The till could not be reached.'; }
      };
    };
  })();
})();
