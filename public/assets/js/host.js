// MensaOS POS — Host stand. The server decides every state (late, due, free, reserved); this page shows it and sends small explicit actions.
// Works from the board last loaded when the connection drops, and says so.
(function () {
  const $ = id => document.getElementById(id);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  let B = null, seating = null, busy = false, lastOk = null;

  async function api(method, url, body) {
    const res = await fetch(url, { method, headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': key() }, body ? { 'Content-Type': 'application/json' } : {}), body: body ? JSON.stringify(body) : undefined });
    if (res.status === 401) { window.location.href = '/'; throw new Error('unauthenticated'); }
    const d = await res.json().catch(() => ({ ok: false, error: 'The server sent something unexpected.' }));
    d.http = res.status; return d;
  }

  async function load() {
    if (busy) return;
    try {
      const d = await api('GET', 'api/host/board');
      if (!d.ok) { toast(d.error || 'The board could not be loaded.'); return; }
      B = d; lastOk = new Date(); $('offline').classList.remove('on'); render();
    } catch (e) {
      if (e.message === 'unauthenticated') return;
      $('stamp').textContent = lastOk ? lastOk.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : 'never'; $('offline').classList.add('on');
    }
  }

  async function act(method, url, body, ok) {
    if (busy) return; busy = true;
    try {
      const d = await api(method, url, body);
      if (!d.ok) { toast(d.error || 'That did not work.'); return false; }
      B = d; render(); if (ok) toast(ok); return d;
    } catch (e) { if (e.message !== 'unauthenticated') toast('No connection. Nothing was changed; try again.'); return false; }
    finally { busy = false; }
  }

  function render() {
    const s = B.summary;
    $('chips').innerHTML = [`<span class="chip">Expected <b>${s.expected_parties}</b> parties · <b>${s.expected_covers}</b> covers</span>`, `<span class="chip">Arrived <b>${s.arrived}</b></span>`,
      s.late ? `<span class="chip">Late <b>${s.late}</b></span>` : '', `<span class="chip">Waiting <b>${s.waiting_parties}</b> (${s.waiting_covers})</span>`, `<span class="chip">Free tables <b>${s.free_tables}</b> · ${s.free_seats} seats</span>`,
      `<span class="chip">Seated <b>${s.seated_parties}</b></span>`].join('');
    $('cArr').textContent = B.expected.length ? '(' + B.expected.length + ')' : ''; $('cWait').textContent = B.waitlist.length ? '(' + B.waitlist.length + ')' : '';
    renderArrivals(); renderWait(); renderTables(); renderSeatBar();
  }

  const tag = r => [r.source === 'online' ? '<span class="tag online">Online</span>' : '', r.state === 'late' ? `<span class="tag late">Late ${-r.minutes_to} min</span>` : '', r.state === 'arrived' ? `<span class="tag arr">Arrived ${esc(r.arrived_at)}</span>` : '',
    r.state === 'pending' ? '<span class="tag pend">Awaiting confirmation</span>' : '', r.deposit_status === 'due' ? '<span class="tag pend">Deposit due' + (r.deposit_due_at ? ' by ' + esc(r.deposit_due_at) : '') + '</span>' : (r.prepaid > 0 ? '<span class="tag">Deposit paid</span>' : ''), r.deposit_status === 'refund_due' ? '<span class="tag pend">Deposit to refund</span>' : ''].join('');

  function renderArrivals() {
    const list = B.expected.map(r => `<div class="card ${r.state}${seating && seating.kind === 'res' && seating.id === r.id ? ' pick' : ''}" data-res="${r.id}">
      <div class="row"><div><span class="name">${esc(r.name)}</span>${tag(r)}<div class="meta">${r.guests} guests${r.phone ? ' · ' + esc(r.phone) : ''}${r.tables.length ? ' · table ' + r.tables.map(t => esc(t.label)).join(', ') : ''}</div>${r.comments ? `<div class="meta">${esc(r.comments)}</div>` : ''}</div><div class="time">${esc(r.at)}</div></div>
      <div class="acts">${r.state === 'pending' ? '<span class="meta">Confirm it in the Back Office first.</span>' : `
        ${r.arrived ? '' : `<button class="b" data-do="arrive" data-id="${r.id}">Arrived</button>`}<button class="b go" data-do="seatres" data-id="${r.id}">Seat…</button>
        ${r.minutes_to <= 0 ? `<button class="b warn" data-do="noshow" data-id="${r.id}">No-show</button>` : ''}`}</div></div>`).join('');
    const seated = B.seated.length ? `<div class="sectionname">Seated today (${B.seated.length})</div>` + B.seated.map(r => `<div class="card"><div class="row"><div><span class="name">${esc(r.name)}</span><div class="meta">${r.guests} guests · ${r.tables.map(t => esc(t.label)).join(', ') || 'tab'}</div></div><div class="time">${esc(r.at)}</div></div>${r.can_move ? `<div class="acts"><button class="b" data-do="move" data-id="${r.order_id}">Move…</button></div>` : ''}</div>`).join('') : '';
    const walked = (B.seated_walkins || []).length ? `<div class="sectionname">Walk-ins seated today (${B.seated_walkins.length})</div>` + B.seated_walkins.map(r => `<div class="card"><div class="row"><div><span class="name">${esc(r.name)}</span><div class="meta">${r.guests} guests · ${r.tables.map(t => esc(t.label)).join(', ') || 'tab'}</div></div><div class="time">${esc(r.at)}</div></div>${r.can_move ? `<div class="acts"><button class="b" data-do="move" data-id="${r.order_id}">Move…</button></div>` : ''}</div>`).join('') : '';
    $('arrivals').innerHTML = (list || '<div class="empty">No more bookings expected today.</div>') + seated + walked;
  }

  function renderWait() {
    $('waitlist').innerHTML = B.waitlist.length ? B.waitlist.map(w => `<div class="card${seating && seating.kind === 'wait' && seating.id === w.id ? ' pick' : ''}"><div class="row"><div><span class="name">${esc(w.name)}</span>${w.over_quote ? '<span class="tag late">Over quote</span>' : ''}
      <div class="meta">${w.party_size} guests · waiting ${w.waited_minutes} min${w.quoted_minutes != null ? ' of ' + w.quoted_minutes : ''}${w.phone ? ' · ' + esc(w.phone) : ''}</div>${w.notes ? `<div class="meta">${esc(w.notes)}</div>` : ''}</div></div>
      <div class="acts"><button class="b go" data-do="seatwait" data-id="${w.id}">Seat…</button><button class="b" data-do="dropwait" data-id="${w.id}">Left</button></div></div>`).join('')
      : `<div class="empty">Nobody waiting.<br><small>Next walk-in wait: about ${B.quote_minutes} min.</small></div>`;
  }

  function renderTables() {
    $('tables').innerHTML = B.sections.map(sec => `<div class="sectionname">${esc(sec.name)}</div><div class="floor">${sec.tables.map(t => {
      const fits = seating && t.state === 'free' && (t.seats >= seating.guests || seating.picked.size > 0);
      const sel = seating && seating.picked.has(t.id);
      const cls = ['tb', t.shape === 'circle' ? 'circle' : '', t.state, fits ? 'fits' : '', sel ? 'sel' : '', seating && t.state !== 'free' ? 'dim' : ''].join(' ');
      const sub = t.state === 'occupied' ? t.minutes + ' min' : t.state === 'reserved' && t.reserved_for ? esc(t.reserved_for.at) : t.seats + ' seats';
      return `<button type="button" class="${cls}" style="left:${t.x}%;top:${t.y}%" data-table="${t.id}" ${t.state === 'free' && seating ? '' : 'tabindex="-1"'} aria-label="Table ${esc(t.label)}, ${t.seats} seats, ${t.state}" ${seating && t.state !== 'free' ? 'disabled' : ''}>${esc(t.label)}<small>${sub}</small></button>`;
    }).join('')}</div>`).join('') || '<div class="empty">No tables yet. Set up the floor in Floor layout.</div>';
  }

  function renderSeatBar() {
    const bar = $('seatbar');
    if (!seating) { bar.classList.remove('on'); return; }
    const labels = [...seating.picked].map(id => { for (const s of B.sections) for (const t of s.tables) if (t.id === id) return t.label; return '?'; });
    const seats = [...seating.picked].reduce((n, id) => { for (const s of B.sections) for (const t of s.tables) if (t.id === id) return n + t.seats; return n; }, 0);
    $('seatText').innerHTML = `${seating.kind === 'move' ? 'Move' : 'Seat'} <b>${esc(seating.name)}</b> (${seating.guests}) — ${labels.length ? 'table ' + esc(labels.join(' + ')) + (seats < seating.guests ? ` · only ${seats} seats` : '') : 'tap a free table; tap more to join tables'}`;
    $('seatGo').disabled = !seating.picked.size; bar.classList.add('on');
  }

  function startSeat(kind, id) {
    const o = kind === 'res' ? B.expected.find(r => r.id === id) : B.waitlist.find(w => w.id === id);
    if (!o) return;
    seating = { kind, id, name: o.name, guests: o.guests || o.party_size, picked: new Set(kind === 'res' ? (o.tables || []).map(t => t.id).filter(tid => B.sections.some(s => s.tables.some(t => t.id === tid && t.state !== 'occupied'))) : []) };
    render();
  }

  function startMove(orderId) {
    const o = [...B.seated, ...(B.seated_walkins || [])].find(r => r.order_id === orderId);
    if (!o) return;
    seating = { kind: 'move', id: orderId, name: o.name, guests: o.guests, picked: new Set() };
    render();
  }

  document.addEventListener('click', async e => {
    const t = e.target.closest('[data-table]');
    if (t && seating) { const id = +t.dataset.table; seating.picked.has(id) ? seating.picked.delete(id) : seating.picked.add(id); render(); return; }
    const b = e.target.closest('[data-do]'); if (!b) return;
    const id = +b.dataset.id, d = b.dataset.do;
    if (d === 'arrive') await act('POST', `api/host/reservations/${id}/arrive`, {}, 'Marked as arrived.');
    else if (d === 'seatres') startSeat('res', id);
    else if (d === 'seatwait') startSeat('wait', id);
    else if (d === 'move') startMove(id);
    else if (d === 'dropwait') { if (await PosModal.confirm({ title: 'Remove this party?', message: 'They come off the waiting list.', okLabel: 'Remove', danger: true })) await act('POST', `api/host/waitlist/${id}/drop`, {}, 'Removed.'); }
    else if (d === 'noshow') { noId = id; $('nr').value = ''; $('dNo').showModal(); }
  });

  let noId = null;
  $('dNo').addEventListener('close', async () => { if ($('dNo').returnValue === 'ok' && noId) await act('POST', `api/host/reservations/${noId}/no-show`, { reason: $('nr').value }, 'Marked as no-show.'); noId = null; });
  $('seatCancel').onclick = () => { seating = null; render(); };
  $('seatGo').onclick = async () => {
    if (!seating) return; const s = seating, ids = [...s.picked];
    if (s.kind === 'move') { const m = await act('POST', `api/host/orders/${s.id}/move`, { table_ids: ids }, 'Moved. The order follows them to the new table.'); if (m) { seating = null; render(); } return; }
    const d = await act('POST', s.kind === 'res' ? `api/host/reservations/${s.id}/seat` : `api/host/waitlist/${s.id}/seat`, { table_ids: ids }, 'Seated. The order is open on the table.');
    if (d) { seating = null; render(); if (d.order_id && await PosModal.confirm({ title: 'Seated', message: 'Open the order now?', okLabel: 'Open order', cancelLabel: 'Later' })) window.location.href = 'order-screen?order=' + d.order_id; }
  };

  $('newBook').onclick = () => { const n = new Date(Date.now() + 3600000); n.setMinutes(Math.ceil(n.getMinutes() / 15) * 15, 0, 0); $('bt').value = new Date(n - n.getTimezoneOffset() * 60000).toISOString().slice(0, 16); $('dBook').showModal(); };
  $('dBook').addEventListener('close', async () => {
    if ($('dBook').returnValue !== 'ok') return;
    await act('POST', 'api/host/reservations', { customer_name: $('bn').value, phone: $('bp').value, guests: +$('bg').value, starts_at: new Date($('bt').value).toISOString(), comments: $('bc').value }, 'Booked.');
    $('fBook').reset();
  });
  $('newWalk').onclick = () => { $('wq').value = B ? B.quote_minutes : ''; $('dWalk').showModal(); };
  $('dWalk').addEventListener('close', async () => {
    if ($('dWalk').returnValue !== 'ok') return;
    await act('POST', 'api/host/waitlist', { name: $('wn').value, phone: $('wp').value, party_size: +$('wg').value, quoted_minutes: $('wq').value === '' ? null : +$('wq').value, notes: $('wnote').value }, 'Added to the list.');
    $('fWalk').reset();
  });

  load(); setInterval(() => { if (!document.hidden && !seating) load(); }, 20000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });
})();
