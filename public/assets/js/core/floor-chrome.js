// MensaOS POS — the top bar and bottom bar shared by the Orders screens (All Tables, By Waiter, Tabs, Take-out, Floor Plan).
// Fills in who is signed in, the open till shift and the reservation count from the server. Nothing here is typed in.
//   #cashierName  the signed-in employee      #shiftTime / #shiftAmount  their open till shift and the cash expected in it
//   #reservationCount  bookings still to come today (red when one is late)
(function () {
  const $ = id => document.getElementById(id);
  const get = async url => {
    try {
      const r = await fetch(url, { headers: { Accept: 'application/json' } });
      if (r.status === 401) { window.location.href = '/'; return null; }
      if (!(r.headers.get('content-type') || '').includes('application/json')) return null;
      return await r.json();
    } catch (e) { return null; }
  };
  const when = iso => {
    const d = new Date(iso), p = n => String(n).padStart(2, '0');
    return `${p(d.getDate())}.${p(d.getMonth() + 1)}.${d.getFullYear()} ${p(d.getHours())}:${p(d.getMinutes())}`;
  };
  const money = (sym, v) => (sym ? sym + ' ' : '') + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  async function who() {
    const me = await get('api/auth/me');
    if (me && me.ok && $('cashierName')) $('cashierName').textContent = me.staff.name;
  }

  async function shift() {
    const t = $('shiftTime'), a = $('shiftAmount');
    if (!t && !a) return;
    const d = await get('api/till');
    const sub = el => el && el.closest('.sub');
    if (!d || !d.ok) { if (sub(t)) sub(t).hidden = true; if (sub(a)) sub(a).hidden = true; return; }
    if (!d.shift) {
      if (t) t.textContent = 'none yet (opens with the first payment)';
      if (sub(a)) sub(a).hidden = true;
      return;
    }
    if (t) t.textContent = when(d.shift.opened_at);
    if (a) { a.textContent = money(d.currency_symbol || '', d.shift.expected_cash); if (sub(a)) sub(a).hidden = false; }
  }

  async function reservations() {
    const pill = $('reservationCount'), btn = $('reservationsBtn');
    if (!pill) return;
    const p = await get('api/permissions/me');
    if (!p || !p.ok || !(p.permissions || []).includes('RESERVATION_MANAGE')) { if (btn) btn.hidden = true; return; }
    if (btn && !btn.getAttribute('onclick')) btn.addEventListener('click', () => { window.location.href = 'banquets-reservations'; });
    const d = await get('api/reservations');
    if (!d || !d.ok) return;
    const todo = d.reservations.filter(r => r.stored_status === 'booked');
    pill.textContent = todo.length;
    pill.hidden = todo.length === 0;
    pill.style.background = todo.some(r => r.late) ? '#C1443A' : '';
    pill.style.color = todo.some(r => r.late) ? '#fff' : '';
    if (btn) btn.title = todo.some(r => r.late) ? 'A booking is late' : 'Bookings still to come today';
  }

  who(); shift(); reservations();
  setInterval(() => { if (!document.hidden) { shift(); reservations(); } }, 60000);
  window.FloorChrome = { refresh: () => { shift(); reservations(); } };
})();
