// MensaOS POS — Banquets & Reservations
// Bookings live in api/reservations. The status line ("Late for 3 min!", "Time to set the table!", ...) is computed by the
// server from the clock, so every terminal agrees. Seating a party opens an order on the tables set aside for it.

(function () {
  let DATA = [], TABLES = [], COMPANIES = [], METHODS = {};
  let day = new Date(); day.setHours(0, 0, 0, 0);
  const state = { showBanquet: true, showReservation: true, activeOnly: true, search: '', sortKey: 'starts_at', sortDir: 1, period: false };
  let editing = null, brmKind = 'reservation';

  const brList = document.getElementById('brList');
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  const ymd = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

  async function api(method, url, body) {
    const res = await fetch(url, {
      method,
      headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': key() }, body ? { 'Content-Type': 'application/json' } : {}),
      body: body ? JSON.stringify(body) : undefined,
    });
    if (res.status === 401) { window.location.href = '/'; throw new Error('unauthenticated'); }
    const data = await res.json().catch(() => ({}));
    data.http = res.status;
    return data;
  }

  async function load() {
    try {
      const d = await api('GET', `api/reservations?date=${ymd(day)}&days=${state.period ? 7 : 1}&all=${state.activeOnly ? 0 : 1}`);
      if (!d.ok) { brList.innerHTML = `<div class="br-empty">${esc(d.error || 'Bookings could not be loaded.')}</div>`; return; }
      DATA = d.reservations; TABLES = d.tables; COMPANIES = d.companies || []; METHODS = d.methods || {};
      render();
    } catch (e) { if (e.message !== 'unauthenticated') brList.innerHTML = '<div class="br-empty">No connection to the server.</div>'; }
  }

  function dateLabel() {
    const fmt = d => d.toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const diff = Math.round((day - today) / 86400000);
    const rel = diff === 0 ? 'Today' : diff === 1 ? 'Tomorrow' : diff === -1 ? 'Yesterday' : '';
    if (state.period) { const end = new Date(day); end.setDate(end.getDate() + 6); return `${fmt(day)} – ${fmt(end)}<small>Period (7 days)</small>`; }
    return `${fmt(day)}<small>${rel}</small>`;
  }

  function rows() {
    const q = state.search.toLowerCase();
    return DATA.filter(r => (r.kind === 'banquet' ? state.showBanquet : state.showReservation)
      && (!q || r.customer.toLowerCase().includes(q) || (r.phone || '').includes(q)))
      .sort((a, b) => {
        const av = a[state.sortKey], bv = b[state.sortKey];
        return (typeof av === 'number' ? av - bv : String(av).localeCompare(String(bv))) * state.sortDir;
      });
  }

  function render() {
    document.getElementById('dateLabel').innerHTML = dateLabel();
    const list = rows();
    brList.innerHTML = list.length ? list.map(r => {
      const t = new Date(r.starts_at);
      return `<div class="br-row ${r.late ? 'is-late' : ''}" data-id="${r.id}" style="cursor:pointer">
        <div class="type">${esc(r.type)}</div><div class="status">${esc(r.status)}</div>
        <div class="time">${t.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}<small>${t.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}</small></div>
        <div>${esc(r.rooms || '—')}</div><div>${r.guests}</div>
        <div class="customer"><b>${esc(r.customer)}</b><small>${esc(r.phone || '')}</small></div>
        <div>${esc(r.comments || '')}${r.company ? ` <b>[${esc(r.company)}]</b>` : ''}${Number(r.prepaid) > 0 ? ` <b>(deposit ${esc(r.prepaid)})</b>` : ''}</div></div>`;
    }).join('') : '<div class="br-empty">No banquets or reservations match these filters.</div>';
    ['type', 'status', 'starts_at', 'guests'].forEach(k => {
      const el = document.getElementById('arrow-' + (k === 'starts_at' ? 'time' : k));
      if (el) el.textContent = state.sortKey === k ? (state.sortDir === 1 ? '▲' : '▼') : '';
    });
  }

  // ---- filters, dates, sorting, search
  document.querySelectorAll('.filter-btn[data-filter]').forEach(btn => btn.addEventListener('click', () => {
    const k = btn.dataset.filter === 'Banquet' ? 'showBanquet' : 'showReservation';
    state[k] = !state[k]; btn.classList.toggle('is-active', state[k]); render();
  }));
  document.getElementById('activeOnlyBtn').addEventListener('click', e => { state.activeOnly = !state.activeOnly; e.currentTarget.classList.toggle('is-active', state.activeOnly); load(); });
  document.querySelectorAll('.datebar__tab').forEach(tab => tab.addEventListener('click', () => {
    document.querySelectorAll('.datebar__tab').forEach(t => t.classList.remove('is-active'));
    tab.classList.add('is-active'); state.period = tab.dataset.mode === 'period'; load();
  }));
  const step = n => { day.setDate(day.getDate() + n * (state.period ? 7 : 1)); load(); };
  document.getElementById('datePrev').addEventListener('click', () => step(-1));
  document.getElementById('dateNext').addEventListener('click', () => step(1));
  document.querySelectorAll('.columns span[data-sort]').forEach(col => col.addEventListener('click', () => {
    const k = col.dataset.sort === 'time' ? 'starts_at' : col.dataset.sort;
    if (state.sortKey === k) state.sortDir *= -1; else { state.sortKey = k; state.sortDir = 1; }
    render();
  }));
  const searchInput = document.getElementById('searchInput');
  searchInput.addEventListener('input', () => { state.search = searchInput.value.trim(); render(); });
  document.getElementById('searchClear').addEventListener('click', () => { searchInput.value = ''; state.search = ''; render(); });

  // ---- money helpers
  const cur = () => (window.POS && window.POS.currency) || '';
  const money = v => `${cur()} ${Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`.trim();
  const methodChoices = () => Object.entries(METHODS).map(([value, label]) => ({ value, label }));
  const errText = d => d.error || (d.errors ? Object.values(d.errors)[0][0] : 'That did not work.');

  // Runs a call that may need someone with more rights: asks for their PIN once and retries.
  async function withPin(method, url, body) {
    let d = await api(method, url, body);
    if (d.authorization_required) {
      const pin = await PosModal.pin({ message: d.error || 'Someone with permission must confirm. Enter their PIN.' });
      if (!pin) return { ok: false, cancelled: true };
      d = await api(method, url, Object.assign({}, body, { authorizer_pin: pin }));
    }
    return d;
  }

  // ---- row actions: the booking card
  brList.addEventListener('click', e => {
    const row = e.target.closest('.br-row[data-id]');
    if (row) card(Number(row.dataset.id));
  });

  async function card(id) {
    const d = await api('GET', `api/reservations/${id}`);
    if (!d.ok) { toast(errText(d)); return; }
    const r = d.reservation, dep = r.deposit, live = r.stored_status === 'booked';
    const bal = Number(dep.balance), banquet = r.kind === 'banquet';
    const ov = document.createElement('div');
    ov.className = 'brm-overlay is-open';
    const ledger = dep.entries.length ? `<div class="ledger">${dep.entries.map(x => `<div class="${x.type === 'refund' ? 'out' : ''}"><span>${x.type === 'deposit' ? 'Deposit' : x.type === 'applied' ? 'Spent on bill' : 'Refund'} · ${esc(x.method_label || '')}${x.reference ? ' · ' + esc(x.reference) : ''}${x.reason ? ' · ' + esc(x.reason) : ''}</span><b>${x.type === 'deposit' ? '+' : '−'}${esc(x.amount)}</b></div>`).join('')}</div>` : '';
    const menu = banquet && r.items.length ? `<p style="margin:10px 0 0;font-size:13px">Menu: ${r.items.map(i => `${i.qty}× ${esc(i.name)}`).join(', ')}</p>` : '';
    const credit = r.company ? `<p style="margin:6px 0 0;font-size:13px">Company: <b>${esc(r.company)}</b>${r.credit ? ` · account ${esc(r.credit.status)} · available ${money(r.credit.available)}` : ' · no credit account yet'}</p>` : '';
    const canRefund = bal > 0 && (['canceled', 'completed'].includes(r.stored_status) || r.order_id);
    ov.innerHTML = `<div class="brm-card brm-card--wide"><div class="brm-card__body"><div class="brm-title">${esc(r.type)} · ${esc(r.customer)}</div>
      <p style="margin:0">${esc(r.status)} · ${r.guests} guests · ${esc(r.rooms || 'no table set aside')}</p>${r.order_id ? `<p style="margin:4px 0 0">Order #${r.order_id}</p>` : ''}${credit}${menu}
      <div class="dep"><div>Deposit received<b>${money(dep.received)}</b></div><div>Spent on bill<b>${money(dep.applied)}</b></div><div>Refunded<b>${money(dep.refunded)}</b></div><div>Held now<b>${money(dep.balance)}</b></div></div>${ledger}</div>
      <div class="brm-footer">
      ${['booked', 'seated'].includes(r.stored_status) ? '<button data-a="deposit">Take deposit</button>' : ''}${canRefund ? '<button data-a="refund">Refund deposit</button>' : ''}
      ${live && banquet ? '<button data-a="menu">Menu</button>' : ''}${live ? '<button data-a="seat">Seat now</button><button data-a="edit">Edit</button><button class="cancel" data-a="cancel">Cancel booking</button>' : ''}
      ${r.order_id ? '<button data-a="order">Open order</button>' : ''}<button class="cancel" data-a="close">Close</button></div></div>`;
    document.body.appendChild(ov);
    ov.addEventListener('click', async ev => {
      if (ev.target === ov) { ov.remove(); return; }
      const a = ev.target.dataset && ev.target.dataset.a;
      if (!a) return;
      ov.remove();
      if (a === 'edit') openModal(r.kind, r);
      if (a === 'order') window.location.href = 'order-screen?order=' + r.order_id;
      if (a === 'deposit') { if (await takeDeposit(r)) { toast('Deposit recorded.'); await load(); } card(id); }
      if (a === 'refund') { if (await refundDeposit(r, bal)) { toast('Deposit refunded.'); await load(); } card(id); }
      if (a === 'menu') { const lines = await menuEditor(r.items.map(i => ({ item_id: i.item_id, name: i.name, qty: i.qty, price: Number(i.price || 0) })), r.guests); if (lines) { const s = await api('PUT', `api/reservations/${r.id}/items`, { lines: lines.map(l => ({ item_id: l.item_id, qty: l.qty })) }); toast(s.ok ? 'Menu saved.' : errText(s)); load(); } card(id); }
      if (a === 'seat') {
        const s = await api('POST', `api/reservations/${r.id}/seat`, {});
        if (s.ok) window.location.href = 'order-screen?order=' + s.order_id; else toast(errText(s));
      }
      if (a === 'cancel') {
        const reason = await PosModal.text({ title: 'Cancel this booking', message: bal > 0 ? `A deposit of ${money(bal)} is held. A reason is required; you can refund the deposit afterwards.` : 'You can leave the reason empty.', label: 'Reason', required: bal > 0, presets: ['Guest cancelled', 'No show', 'Double booking', 'Venue unavailable'], okLabel: 'Cancel booking', cancelLabel: 'Keep booking' });
        if (reason === null) return;
        const s = await api('POST', `api/reservations/${r.id}/cancel`, { reason });
        toast(s.ok ? (bal > 0 ? 'Booking canceled. Open it again to refund the deposit.' : 'Booking canceled.') : errText(s));
        load();
      }
    });
  }

  // Takes an advance payment: how it was paid, the amount, and the slip or reference for anything but cash.
  async function takeDeposit(r) {
    const amount = await PosModal.number({ title: `Deposit from ${r.customer}`, label: 'Amount received', unit: cur(), okLabel: 'Next' });
    if (amount == null || Number(amount) <= 0) return false;
    const method = await PosModal.choose({ title: 'How was it paid?', options: methodChoices().map(m => ({ value: m.value, label: m.label })) });
    if (method == null) return false;
    let reference = '';
    if (method !== 'cash') {
      reference = await PosModal.text({ title: 'Payment reference', label: method === 'card' ? 'Card slip number' : 'Transaction reference', required: true, okLabel: 'Record deposit', maxLength: 100 });
      if (!reference) return false;
    }
    const d = await api('POST', `api/reservations/${r.id}/deposits`, { amount: Number(amount), method, reference });
    if (!d.ok) { toast(errText(d)); return false; }
    return true;
  }

  async function refundDeposit(r, balance) {
    const amount = await PosModal.number({ title: 'Refund deposit', message: `${money(balance)} is held for ${r.customer}.`, label: 'Amount to refund', unit: cur(), value: balance.toFixed(2), okLabel: 'Next' });
    if (amount == null || Number(amount) <= 0) return false;
    const method = await PosModal.choose({ title: 'Give the money back by', message: 'Cash is taken out of your till. Choose "outside the POS" if you already paid it back another way.', options: [{ value: 'cash', label: 'Cash from the till' }, { value: 'manual', label: 'Outside the POS (card, mobile, bank)' }] });
    if (method == null) return false;
    const reason = await PosModal.text({ title: 'Why is it being refunded?', label: 'Reason', required: true, presets: ['Bill was smaller than the deposit', 'Guest cancelled', 'Event did not happen'], okLabel: 'Refund', maxLength: 200 });
    if (!reason) return false;
    const d = await withPin('POST', `api/reservations/${r.id}/deposits/refund`, { amount: Number(amount), method, reason });
    if (!d.ok) { if (!d.cancelled) toast(errText(d)); return false; }
    return true;
  }

  // ---- banquet menu editor: pick items from the menu or start from a prepared special menu
  let CATALOG = null;
  async function catalog() {
    if (CATALOG) return CATALOG;
    const d = await api('GET', 'api/catalog/menu');
    const out = [];
    (function walk(nodes, trail) { (nodes || []).forEach(n => { if (n.type === 'category') walk(n.children, trail.concat(n.name)); else if (!out.some(o => o.id === n.id)) out.push({ id: n.id, name: n.name, price: Number(n.price || 0), outOfStock: !!n.out_of_stock, category: trail.join(' › ') }); }); })(d.tree || [], []);
    return (CATALOG = out);
  }

  // Returns the new list of {item_id, name, qty, price} or null if cancelled.
  async function menuEditor(start, guests) {
    const items = await catalog();
    let lines = start.map(l => Object.assign({}, l));
    let menus = (await api('GET', 'api/banquet-menus')).menus || [];
    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'brm-overlay is-open';
      document.body.appendChild(ov);
      const draw = () => {
        const total = lines.reduce((s, l) => s + l.qty * l.price, 0);
        ov.innerHTML = `<div class="brm-card brm-card--wide"><div class="brm-card__body"><div class="brm-title">Banquet menu · ${guests} guests</div>
          <div class="brm-tables" style="margin-bottom:10px"><button type="button" class="brm-pick" data-m="add">+ Add item</button>
            <select id="mnTpl" style="flex:1;min-width:150px"><option value="">Start from a special menu…</option>${menus.map(m => `<option value="${m.id}">${esc(m.name)}</option>`).join('')}</select></div>
          <div class="ledger" style="max-height:300px">${lines.length ? lines.map((l, i) => `<div><span style="flex:1">${esc(l.name)}<small style="display:block;opacity:.6">${money(l.price)} each</small></span>
            <span style="display:flex;gap:6px;align-items:center"><button type="button" class="brm-pick" data-m="dec" data-i="${i}" style="padding:4px 12px">−</button><b style="min-width:34px;text-align:center">${l.qty}</b><button type="button" class="brm-pick" data-m="inc" data-i="${i}" style="padding:4px 12px">+</button>
            <button type="button" class="brm-pick" data-m="rm" data-i="${i}" style="background:#C1443A;color:#fff;padding:4px 10px">✕</button></span></div>`).join('') : '<div style="opacity:.6">No dishes yet. Add items from the menu, or start from a special menu.</div>'}</div>
          <p style="margin:12px 0 0;font-size:14px">Estimate at today's menu prices: <b>${money(total)}</b>${guests ? ` · ${money(total / guests)} per guest` : ''}</p></div>
          <div class="brm-footer"><button data-m="save">Done</button><button data-m="tpl">Save as special menu</button><button class="cancel" data-m="cancel">Cancel</button></div></div>`;
        const sel = ov.querySelector('#mnTpl');
        sel.addEventListener('change', () => {
          const m = menus.find(x => String(x.id) === sel.value); if (!m) return;
          m.lines.forEach(l => { const q = l.qty * (l.per_guest ? guests : 1); const ex = lines.find(x => x.item_id === l.item_id); if (ex) ex.qty += q; else { const it = items.find(i => i.id === l.item_id); lines.push({ item_id: l.item_id, name: l.name, qty: q, price: it ? it.price : 0 }); } });
          draw();
        });
      };
      draw();
      ov.addEventListener('click', async e => {
        const b = e.target.closest('[data-m]'); if (!b) return;
        const m = b.dataset.m, i = Number(b.dataset.i);
        if (m === 'inc') lines[i].qty++; else if (m === 'dec') lines[i].qty = Math.max(1, lines[i].qty - 1); else if (m === 'rm') lines.splice(i, 1);
        else if (m === 'add') {
          ProductSearch.open({ items, onPick: it => { const ex = lines.find(x => x.item_id === it.id); if (ex) ex.qty++; else lines.push({ item_id: it.id, name: it.name, qty: Math.max(1, guests || 1), price: it.price }); draw(); } });
          return;
        } else if (m === 'save') { ov.remove(); return resolve(lines); }
        else if (m === 'cancel') { ov.remove(); return resolve(null); }
        else if (m === 'tpl') {
          if (!lines.length) return toast('Add some dishes first.');
          const name = await PosModal.text({ title: 'Save as special menu', label: 'Menu name', required: true, okLabel: 'Save', maxLength: 100, placeholder: 'e.g. Wedding set menu' });
          if (!name) return;
          const per = await PosModal.choose({ title: 'How should the quantities be saved?', options: [{ value: true, label: 'Per guest', sub: 'Scales with the party size next time' }, { value: false, label: 'As shown', sub: 'The same numbers every time' }] });
          if (per == null) return;
          const s = await api('POST', 'api/banquet-menus', { name, lines: lines.map(l => ({ item_id: l.item_id, qty: per ? Math.max(1, Math.round(l.qty / Math.max(1, guests))) : l.qty, per_guest: !!per })) });
          if (!s.ok) return toast(errText(s));
          toast('Special menu saved.'); menus = (await api('GET', 'api/banquet-menus')).menus || [];
        }
        draw();
      });
    });
  }

  // ---- new / edit modal
  const brmOverlay = document.getElementById('brmOverlay');
  const el = id => document.getElementById(id);
  let pickedTables = [], menuLines = [], startMenu = [];   // [{id,label,section}] ; [{item_id,name,qty,price}]
  function drawTables() {
    el('brmTableChips').innerHTML = pickedTables.length ? pickedTables.map(t => `<span class="brm-chip">${esc(t.section ? t.section + ' ' : '')}${esc(t.label)}</span>`).join('') : '<span class="none">No table set aside</span>';
    el('brmPickTables').textContent = pickedTables.length ? 'Change tables' : 'Choose on floor plan';
  }
  function drawMenu() {
    const n = menuLines.reduce((s, l) => s + l.qty, 0);
    el('brmMenuSummary').innerHTML = menuLines.length ? `<span class="brm-chip">${menuLines.length} dishes · ${n} portions</span>` : '<span class="none">No menu chosen yet</span>';
    el('brmMenuBtn').textContent = menuLines.length ? 'Edit menu' : 'Choose menu';
  }
  function openModal(kind, r) {
    editing = r || null; brmKind = kind;
    el('brmTitle').textContent = r ? `Edit ${r.type.toLowerCase()}` : `New ${kind}`;
    const f = (id, v) => { el(id).value = v == null ? '' : v; };
    f('brmCustomer', r && r.customer); f('brmPhone', r && r.phone); f('brmGuests', r ? r.guests : 2); f('brmComments', r && r.comments);
    f('brmLength', r ? r.duration_minutes : (kind === 'banquet' ? 240 : 120));
    if (![...el('brmLength').options].some(o => o.value === el('brmLength').value)) el('brmLength').insertAdjacentHTML('beforeend', `<option value="${el('brmLength').value}">${el('brmLength').value} min</option>`);
    const d = r ? new Date(r.starts_at) : new Date(day.getTime() + 19 * 3600000);
    f('brmTime', `${ymd(d)}T${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`);
    pickedTables = r ? (r.table_ids || []).map(id => { const t = TABLES.find(x => x.id === id); return { id, label: t ? t.label : id, section: '' }; }) : [];
    if (r && r.rooms) { const names = r.rooms.split(', '); pickedTables.forEach((t, i) => { if (names[i]) { t.label = names[i]; t.section = ''; } }); }
    menuLines = []; startMenu = [];
    const banquet = kind === 'banquet';
    el('brmCompanyWrap').hidden = !banquet; el('brmMenuWrap').hidden = !banquet; el('brmDepositWrap').hidden = !!r;
    el('brmCompany').innerHTML = '<option value="">No company</option>' + COMPANIES.map(c => `<option value="${c.id}" ${r && r.company_id === c.id ? 'selected' : ''}>${esc(c.name)}</option>`).join('');
    el('brmDepMethod').innerHTML = methodChoices().map(m => `<option value="${m.value}">${esc(m.label)}</option>`).join('');
    f('brmDepAmount', ''); f('brmDepRef', '');
    if (r && banquet) api('GET', `api/reservations/${r.id}`).then(x => { if (x.ok) { menuLines = x.reservation.items.map(i => ({ item_id: i.item_id, name: i.name, qty: i.qty, price: Number(i.price || 0) })); drawMenu(); } });
    drawTables(); drawMenu();
    el('brmError').textContent = '';
    brmOverlay.classList.add('is-open');
  }
  el('brmPickTables').addEventListener('click', async () => {
    const when = el('brmTime').value;
    if (!when) { el('brmError').textContent = 'Choose the start time first, so booked tables can be shown.'; return; }
    el('brmError').textContent = '';
    const chosen = await TablePicker.open({ startsAt: when, minutes: Number(el('brmLength').value) || 120, guests: Number(el('brmGuests').value) || 0, selected: pickedTables.map(t => t.id), ignore: editing && editing.id });
    if (chosen) { pickedTables = chosen; drawTables(); }
  });
  el('brmMenuBtn').addEventListener('click', async () => {
    const lines = await menuEditor(menuLines, Number(el('brmGuests').value) || 1);
    if (lines) { menuLines = lines; drawMenu(); }
  });
  el('newReservationBtn').addEventListener('click', () => openModal('reservation'));
  el('newBanquetBtn').addEventListener('click', () => openModal('banquet'));
  el('brmCancelBtn').addEventListener('click', () => brmOverlay.classList.remove('is-open'));
  brmOverlay.addEventListener('click', e => { if (e.target === brmOverlay) brmOverlay.classList.remove('is-open'); });

  el('brmSaveBtn').addEventListener('click', async () => {
    const v = id => el(id).value.trim();
    const body = {
      kind: brmKind, customer_name: v('brmCustomer'), phone: v('brmPhone'), guests: Number(v('brmGuests')) || 1, starts_at: v('brmTime'),
      duration_minutes: Number(v('brmLength')) || 120, table_ids: pickedTables.map(t => t.id), comments: v('brmComments'),
      company_id: brmKind === 'banquet' && v('brmCompany') ? Number(v('brmCompany')) : null,
    };
    if (!body.customer_name) { el('brmError').textContent = 'Customer name is required.'; return; }
    if (!body.starts_at) { el('brmError').textContent = 'Choose the start time.'; return; }
    const depAmount = Number(v('brmDepAmount')) || 0;
    if (!editing && depAmount > 0 && v('brmDepMethod') !== 'cash' && v('brmDepRef').length < 3) { el('brmError').textContent = 'Enter the slip or reference for the advance payment.'; return; }
    const d = editing ? await api('PUT', `api/reservations/${editing.id}`, body) : await api('POST', 'api/reservations', body);
    if (!d.ok) { el('brmError').textContent = errText(d); return; }
    const id = d.reservation.id, notes = [];
    if (brmKind === 'banquet') {
      const s = await api('PUT', `api/reservations/${id}/items`, { lines: menuLines.map(l => ({ item_id: l.item_id, qty: l.qty })) });
      if (!s.ok) notes.push('The menu was not saved: ' + errText(s));
    }
    if (!editing && depAmount > 0) {
      const p = await api('POST', `api/reservations/${id}/deposits`, { amount: depAmount, method: v('brmDepMethod'), reference: v('brmDepRef') });
      if (!p.ok) notes.push('The booking was saved but the advance payment was not: ' + errText(p)); else toast('Booking saved with an advance payment of ' + money(depAmount) + '.');
    }
    brmOverlay.classList.remove('is-open');
    if (notes.length) toast(notes.join(' '));
    load();
  });

  load();
  setInterval(load, 30000);   // the status line is clock-driven
})();
