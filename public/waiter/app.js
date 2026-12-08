'use strict';
// MensaOS Waiter: talks to the main till's API v1 with a bearer token. Adding items and sending to the kitchen keep working
// through a Wi-Fi drop (queued on the phone, replayed in order); taking money never does.
(function () {
  const API = '/api/v1';
  const $ = (s, r) => (r || document).querySelector(s);
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ls = { get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* full or blocked */ } }, del(k) { try { localStorage.removeItem(k); } catch (e) { /* ignore */ } } };

  const S = { token: ls.get('w.token', ''), staff: ls.get('w.staff', null), perms: ls.get('w.perms', []), unread: 0, lastNote: ls.get('w.lastNote', 0), timer: null, menu: ls.get('w.menu', null), revs: {}, queued: 0 };
  const money = (v) => (Number(v) || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const uid = () => (self.crypto && crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2));

  // ---------------------------------------------------------------- api
  class Net extends Error {}
  async function api(method, path, body, key) {
    const h = { Accept: 'application/json' };
    if (S.token) h.Authorization = 'Bearer ' + S.token;
    const dev = ls.get('posDeviceToken', '') || (function () { try { return localStorage.getItem('posDeviceToken') || ''; } catch (e) { return ''; } })();
    if (dev) h['X-Device-Token'] = dev;
    if (body !== undefined) h['Content-Type'] = 'application/json';
    if (key) h['Idempotency-Key'] = key;
    let res;
    try { res = await fetch(API + path, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body) }); } catch (e) { throw new Net('offline'); }
    let j = null; try { j = await res.json(); } catch (e) { /* not json */ }
    if (res.status === 401 && j && ['TOKEN_INVALID', 'ATTENDANCE_REQUIRED'].includes(j.code) && S.token) { signedOut(j.code === 'ATTENDANCE_REQUIRED' ? 'You were clocked out.' : 'Please sign in again.'); }
    if (res.status === 401 && j && j.code === 'DEVICE_NOT_PAIRED') { j.error = 'This phone is not connected to the till. Scan the code on the main till.'; }
    return { status: res.status, ok: !!(j && j.ok), j: j || { ok: false, error: 'The till answered with something unexpected.' } };
  }

  // ---------------------------------------------------------------- offline queue (IndexedDB)
  const idb = () => new Promise((res, rej) => { const r = indexedDB.open('waiter', 1); r.onupgradeneeded = () => r.result.createObjectStore('q', { keyPath: 'id', autoIncrement: true }); r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
  const qdo = async (mode, fn) => { const db = await idb(); return new Promise((res, rej) => { const t = db.transaction('q', mode); const out = fn(t.objectStore('q')); t.oncomplete = () => res(out.result); t.onerror = () => rej(t.error); }); };
  const qAdd = (op) => qdo('readwrite', (s) => s.add(op));
  const qAll = () => qdo('readonly', (s) => s.getAll());
  const qDel = (id) => qdo('readwrite', (s) => s.delete(id));
  async function refreshQueued() { try { S.queued = (await qAll()).length; } catch (e) { S.queued = 0; } paintQueue(); }
  function paintQueue() { const q = $('#queue'); if (q) q.innerHTML = S.queued ? `<div class="queue">${S.queued} change${S.queued > 1 ? 's' : ''} waiting to reach the till. They will be sent when the connection is back.</div>` : ''; }

  let draining = false;
  async function drain() {
    if (draining || !S.token) return; draining = true;
    try {
      for (const op of await qAll()) {
        let tries = 0;
        for (;;) {
          if (S.revs[op.orderId]) op.body.revision = S.revs[op.orderId];
          let r;
          try { r = await api(op.method, op.path, op.body, op.key); } catch (e) { return; }                // still offline: stop, keep order
          if (r.ok) { if (r.j.order) S.revs[op.orderId] = r.j.order.revision; await qDel(op.id); break; }
          if (r.status === 409 && r.j.code === 'REVISION_CONFLICT' && r.j.order && tries++ < 3) { S.revs[op.orderId] = r.j.order.revision; continue; }
          if (r.status === 401) return;
          await qDel(op.id); toast((op.label || 'A change') + ' could not be applied: ' + (r.j.error || 'refused'));      // refused for good (e.g. item out of stock): tell, do not retry forever
          break;
        }
      }
    } finally { draining = false; await refreshQueued(); if (location.hash.startsWith('#/order/')) route(); }
  }
  /** Sends an order change now; if the phone is offline, queues it with the same idempotency key and carries on. */
  async function change(orderId, method, path, body, label) {
    const key = uid(); body = Object.assign({ revision: S.revs[orderId] }, body);
    try {
      for (let i = 0; i < 3; i++) {
        const r = await api(method, path, body, key);
        if (r.status === 409 && r.j.code === 'REVISION_CONFLICT' && r.j.order) { S.revs[orderId] = r.j.order.revision; body.revision = r.j.order.revision; continue; }
        if (r.ok && r.j.order) S.revs[orderId] = r.j.order.revision;
        return r;
      }
    } catch (e) {
      if (!(e instanceof Net)) throw e;
      await qAdd({ orderId, method, path, body, key, label, at: Date.now() }); await refreshQueued();
      return { queued: true, ok: true, j: {} };
    }
  }

  // ---------------------------------------------------------------- ui helpers
  let toastT;
  function toast(m) { const t = $('#toast'); t.textContent = m; t.classList.add('on'); clearTimeout(toastT); toastT = setTimeout(() => t.classList.remove('on'), 3200); }
  function sheet(html) { const s = $('#sheet'); if (html === null) { s.hidden = true; s.innerHTML = ''; return; } s.innerHTML = '<div>' + html + '</div>'; s.hidden = false; s.onclick = (e) => { if (e.target === s) sheet(null); }; return s; }
  function bar(title, back) {
    $('#bar').innerHTML = (back ? `<button data-go="${back}" aria-label="Back">‹</button>` : '') + `<h1>${esc(title)}</h1>` +
      (S.token ? `<button data-go="#/notifications" aria-label="Notifications">🔔${S.unread ? `<span class="badge">${S.unread}</span>` : ''}</button><button id="out" aria-label="Sign out">⎋</button>` : '');
  }
  document.addEventListener('click', (e) => {
    const g = e.target.closest('[data-go]'); if (g) { location.hash = g.dataset.go; return; }
    if (e.target.closest('#out')) { signOut(); }
  });

  // ---------------------------------------------------------------- sign in
  function signedOut(msg) { ['w.token', 'w.staff', 'w.perms'].forEach(ls.del); S.token = ''; S.staff = null; clearInterval(S.timer); location.hash = '#/login'; msg && toast(msg); }
  async function signOut() { try { await api('POST', '/auth/logout', {}); } catch (e) { /* offline: the token expires on its own */ } signedOut(); }
  function loginView() {
    bar('');
    let pin = '';
    $('#view').innerHTML = `<div class="center"><h2 style="margin-top:36px">Sign in</h2><div class="dots" id="dots">&nbsp;</div><div id="lerr" class="err"></div>
      <div class="pin">${[1, 2, 3, 4, 5, 6, 7, 8, 9, '⌫', 0, '✓'].map((k) => `<button data-k="${k}">${k}</button>`).join('')}</div></div>`;
    const dots = () => { $('#dots').textContent = pin ? '•'.repeat(pin.length) : ' '; };
    $('#view').onclick = async (e) => {
      const b = e.target.closest('[data-k]'); if (!b) return; const k = b.dataset.k;
      if (k === '⌫') pin = pin.slice(0, -1); else if (k !== '✓') { if (pin.length < 12) pin += k; }
      dots(); if (k !== '✓') return;
      if (!pin) return; $('#lerr').textContent = '';
      let r; try { r = await api('POST', '/auth/login', { pin, device_name: ls.get('w.device', 'Phone') }); } catch (er) { $('#lerr').textContent = 'The till cannot be reached. Check the Wi-Fi.'; return; }
      pin = ''; dots();
      if (!r.ok) { $('#lerr').textContent = r.j.error || 'Could not sign in.'; return; }
      S.token = r.j.token; S.staff = r.j.staff; S.perms = r.j.permissions || []; ls.set('w.token', S.token); ls.set('w.staff', S.staff); ls.set('w.perms', S.perms);
      startLive(); location.hash = '#/tables';
    };
  }

  // ---------------------------------------------------------------- tables
  async function tablesView() {
    bar('Tables'); const v = $('#view'); v.innerHTML = '<div id="queue"></div><div id="tl" class="mut center">Loading…</div>'; paintQueue();
    const load = async () => {
      let r; try { r = await api('GET', '/tables/floorplan'); } catch (e) { $('#tl') && ($('#tl').textContent = 'No connection to the till.'); return; }
      if (!$('#tl')) return;
      if (!r.ok) { $('#tl').textContent = r.j.error || 'Could not load the tables.'; return; }
      $('#tl').className = '';
      $('#tl').innerHTML = r.j.sections.map((s) => `<h2>${esc(s.name)}</h2><div class="grid">${s.tables.map((t) => {
        const o = t.order, mine = o && S.staff && o.waiter === S.staff.name;
        return `<button class="tile ${o ? 'busy' : ''} ${mine ? 'mine' : ''} ${o && o.issues && o.issues.length ? 'issue' : ''}" data-t="${t.id}" data-o="${o ? o.id : ''}" data-l="${esc(t.label)}"><b>${esc(t.label)}</b>` +
          (o ? `<small>${esc(o.waiter || '')} · ${o.item_count} item${o.item_count === 1 ? '' : 's'}</small><small>${money(o.subtotal)} · ${o.minutes_open}m</small>` : `<small>${t.seats || ''} seats · free</small>`) + '</button>';
      }).join('')}</div>`).join('') || (r.j.restricted ? '<p class="mut">No tables are assigned to you yet. Ask your manager or supervisor.</p>' : '<p class="mut">No tables are set up.</p>');
    };
    v.onclick = (e) => {
      const t = e.target.closest('[data-t]'); if (!t) return;
      if (t.dataset.o) { location.hash = '#/order/' + t.dataset.o; return; }
      const s = sheet(`<h2 style="margin-top:0">Open table ${esc(t.dataset.l)}</h2><label>How many guests?</label><div class="stepper" style="justify-content:center;gap:20px"><button id="gm">−</button><b id="gn" style="font-size:28px">2</b><button id="gp">+</button></div><button class="btn" id="go">Open table</button>`);
      let n = 2; s.onclick = async (ev) => {
        if (ev.target === s) return sheet(null);
        if (ev.target.id === 'gm') n = Math.max(1, n - 1); if (ev.target.id === 'gp') n = Math.min(30, n + 1); $('#gn').textContent = n;
        if (ev.target.id !== 'go') return;
        let r; try { r = await api('POST', '/orders/open', { table_id: +t.dataset.t, guest_count: n }, uid()); } catch (er) { toast('The till cannot be reached.'); return; }
        sheet(null); if (!r.ok) { toast(r.j.error || 'Could not open the table.'); return; } S.revs[r.j.order_id] = r.j.revision; location.hash = '#/order/' + r.j.order_id;
      };
    };
    await load(); clearInterval(S.poll); S.poll = setInterval(() => { if (location.hash === '#/tables') load(); }, 10000);
  }

  // ---------------------------------------------------------------- order
  const STATE = { new: ['not sent', 'n'], queued: ['sent', 'q'], cooking: ['cooking', 'c'], ready: ['ready', 'r'], served: ['served', 's'] };
  async function orderView(id) {
    bar('Order', '#/tables'); const v = $('#view'); v.innerHTML = '<div id="queue"></div><div id="od" class="mut center">Loading…</div>'; paintQueue();
    let r; try { r = await api('GET', '/orders/' + id); } catch (e) { $('#od').textContent = 'No connection to the till.'; return; }
    if (!r.ok) { $('#od').textContent = r.j.error || 'Could not load the order.'; return; }
    const o = r.j.order; S.revs[id] = o.revision;
    bar((o.table ? 'Table ' + o.table.label : o.tab_name || 'Order') + ' · ' + o.guest_count + ' guest' + (o.guest_count === 1 ? '' : 's'), '#/tables');
    const lines = o.items.filter((i) => !i.is_comment); const unsent = lines.filter((i) => i.state === 'new').length; const editable = o.can_edit;
    $('#od').className = ''; $('#od').innerHTML =
      `<div>${lines.map((i) => `<div class="row" data-l="${i.id}"><div class="n"><b>${esc(i.name)}</b>${i.size ? ' <small class="mut">' + esc(i.size) + '</small>' : ''}<div><span class="pill ${(STATE[i.state] || ['', ''])[1]}">${esc((STATE[i.state] || [i.state])[0])}</span>${i.modifiers.length ? ' <small class="mut">' + i.modifiers.map((m) => esc(m.label)).join(', ') + '</small>' : ''}</div></div>` +
        (editable && i.state === 'new' ? `<div class="stepper"><button data-q="-1">−</button><b>${i.qty}</b><button data-q="1">+</button></div>` : `<b>×${i.qty}</b>`) + `<div class="p">${money(i.line_total)}</div></div>`).join('') || '<p class="mut center">Nothing ordered yet.</p>'}</div>
      <div class="tot big"><span>Total</span><span>${money(o.totals.total)}</span></div>
      ${editable ? '<button class="btn sec" data-go="#/menu/' + id + '">+ Add items</button>' : ''}
      ${editable && unsent ? `<button class="btn" id="fire">Send ${unsent} to kitchen</button>` : ''}
      <button class="btn sec" data-go="#/bill/${id}">Bill${o.payment && Number(o.payment.paid) > 0 ? ' · paid ' + money(o.payment.paid) : ''}</button>`;
    v.onclick = async (e) => {
      const st = e.target.closest('[data-q]'); const row = e.target.closest('[data-l]');
      if (st && row) { const it = lines.find((x) => x.id === +row.dataset.l); const q = it.qty + +st.dataset.q;
        const x = q < 1 ? await change(id, 'DELETE', `/orders/${id}/items/${it.id}`, {}, it.name) : await change(id, 'PATCH', `/orders/${id}/items/${it.id}`, { qty: q }, it.name);
        if (x && !x.ok) toast(x.j.error || 'Not changed.'); return orderView(id); }
      if (e.target.id === 'fire') { e.target.disabled = true; const x = await change(id, 'POST', `/orders/${id}/fire`, {}, 'Send to kitchen'); if (x && x.queued) toast('Saved. It will be sent when the till is reachable.'); else if (x && !x.ok) toast(x.j.error || 'Not sent.'); else toast('Sent to the kitchen'); orderView(id); }
    };
  }

  // ---------------------------------------------------------------- menu
  async function loadMenu() {
    try { const r = await api('GET', '/catalog/menu'); if (r.ok) { S.menu = { tree: r.j.tree }; ls.set('w.menu', S.menu); } } catch (e) { /* use the copy on this phone */ }
    return S.menu;
  }
  function menuView(id, path) {
    bar('Add items', path ? '#/menu/' + id + '/' + path.split('.').slice(0, -1).join('.') : '#/order/' + id); const v = $('#view');
    v.innerHTML = '<div id="queue"></div><input id="q" type="search" placeholder="Search the menu" autocomplete="off"><div id="mn" class="mut center" style="margin-top:12px">Loading…</div>'; paintQueue();
    loadMenu().then((m) => {
      if (!m) { $('#mn').textContent = 'The menu is not on this phone yet. Connect to the till once.'; return; }
      let nodes = m.tree; const ids = path ? path.split('.').filter(Boolean).map(Number) : [];
      for (const cid of ids) { const c = nodes.find((n) => n.type === 'category' && n.id === cid); if (!c) break; nodes = c.children; }
      const flat = []; (function w(ns) { ns.forEach((n) => { n.type === 'item' ? flat.push(n) : w(n.children || []); }); })(m.tree);
      const show = (list) => {
        $('#mn').className = ''; $('#mn').style.marginTop = '12px';
        $('#mn').innerHTML = `<div class="grid">${list.map((n) => n.type === 'category'
          ? `<button class="tile" data-c="${n.id}" style="${n.color ? 'background:' + esc(n.color) + ';color:' + (n.light ? '#111' : '#fff') : ''}"><b>${esc(n.name)}</b><small>›</small></button>`
          : `<button class="tile item ${n.sizes && n.sizes.length ? '' : ''}" data-i="${n.id}" ${n.out_of_stock ? 'disabled' : ''}>${n.image ? `<div class="pic" style="background-image:url('${esc(n.image)}')"></div>` : ''}<div class="t"><b>${esc(n.name)}</b><br><small>${money(n.price)}</small></div></button>`).join('')}</div>`;
      };
      show(nodes);
      $('#q').oninput = (e) => { const s = e.target.value.trim().toLowerCase(); show(s ? flat.filter((i) => i.name.toLowerCase().includes(s)).slice(0, 60) : nodes); };
      v.onclick = (e) => {
        const c = e.target.closest('[data-c]'); if (c) { location.hash = '#/menu/' + id + '/' + (path ? path + '.' : '') + c.dataset.c; return; }
        const t = e.target.closest('[data-i]'); if (!t) return; const item = flat.find((i) => i.id === +t.dataset.i); item && pickItem(id, item);
      };
    });
  }
  function pickItem(orderId, item) {
    const needs = (item.sizes && item.sizes.length > 1) || (item.modifier_groups || []).some((g) => g.min > 0);
    if (!needs) { addNow(orderId, item, {}); return; }
    const sizes = item.sizes || [];
    const s = sheet(`<h2 style="margin-top:0">${esc(item.name)}</h2>` +
      (sizes.length > 1 ? `<label>Size</label>${sizes.map((z) => `<label class="opt"><input type="radio" name="sz" value="${z.id}" ${z.default ? 'checked' : ''}> ${esc(z.name)} <span class="mut">${money(z.price)}</span></label>`).join('')}` : '') +
      (item.modifier_groups || []).map((g) => `<label>${esc(g.title)}${g.min > 0 ? ' *' : ''} <small class="mut">${g.max > 1 ? 'up to ' + g.max : 'choose 1'}</small></label>${g.options.map((o) => `<label class="opt"><input type="${g.max > 1 ? 'checkbox' : 'radio'}" name="g${g.id}" value="${o.id}" ${o.default ? 'checked' : ''}> ${esc(o.name)} ${+o.price ? '<span class="mut">+' + money(o.price) + '</span>' : ''}</label>`).join('')}`).join('') +
      '<button class="btn" id="ok">Add</button><div id="se" class="err"></div>');
    s.onclick = (e) => {
      if (e.target === s) return sheet(null); if (e.target.id !== 'ok') return;
      const extra = {}; const sz = s.querySelector('input[name=sz]:checked'); if (sz) extra.size_id = +sz.value;
      const mods = []; let bad = '';
      (item.modifier_groups || []).forEach((g) => { const ch = [...s.querySelectorAll(`input[name=g${g.id}]:checked`)].map((i) => +i.value); if (ch.length < g.min) bad = 'Choose ' + g.title; if (g.max && ch.length > g.max) bad = g.title + ': choose at most ' + g.max; mods.push(...ch); });
      if (bad) { $('#se').textContent = bad; return; } if (mods.length) extra.modifier_option_ids = mods; sheet(null); addNow(orderId, item, extra);
    };
  }
  async function addNow(orderId, item, extra) {
    const r = await change(orderId, 'POST', `/orders/${orderId}/items`, Object.assign({ item_id: item.id, qty: 1 }, extra), item.name);
    if (r.queued) { toast(item.name + ' saved — waiting for the till'); return; }
    toast(r.ok ? item.name + ' added' : (r.j.error || 'Not added'));
  }

  // ---------------------------------------------------------------- bill and payment
  async function billView(id) {
    bar('Bill', '#/order/' + id); const v = $('#view'); v.innerHTML = '<div id="bd" class="mut center">Loading…</div>';
    let o, p; try { [o, p] = await Promise.all([api('GET', '/orders/' + id), api('GET', `/orders/${id}/payments`)]); } catch (e) { $('#bd').textContent = 'The bill needs a connection to the till.'; return; }
    if (!o.ok || !p.ok) { $('#bd').textContent = (o.ok ? p : o).j.error || 'Could not load the bill.'; return; }
    const ord = o.j.order, pay = ord.payment, tenders = (p.j.tenders || []).filter((t) => !t.unavailable); S.revs[id] = ord.revision;
    const can = ord.permissions && ord.permissions.take_payment;
    $('#bd').className = ''; $('#bd').innerHTML = ord.items.filter((i) => !i.is_comment).map((i) => `<div class="row"><div class="n">${esc(i.name)} <span class="mut">×${i.qty}</span></div><div class="p">${money(i.line_total)}</div></div>`).join('') +
      `<div class="tot"><span>Subtotal</span><span>${money(ord.totals.subtotal)}</span></div>` + (+ord.totals.discount ? `<div class="tot"><span>Discount</span><span>−${money(ord.totals.discount)}</span></div>` : '') + (+ord.totals.tax ? `<div class="tot"><span>Tax</span><span>${money(ord.totals.tax)}</span></div>` : '') +
      `<div class="tot big"><span>Total</span><span>${money(pay.total)}</span></div>` +
      (+pay.paid ? `<div class="tot"><span>Paid</span><span class="ok">${money(pay.paid)}</span></div><div class="tot"><span>Balance</span><b>${money(pay.balance)}</b></div>` : '') +
      (pay.payments.map((x) => `<div class="tot"><span class="mut">${esc(x.label || x.method)} · ${esc(x.status)}</span><span>${money(x.amount)}</span></div>`).join('')) +
      (+pay.balance > 0 && can ? `<h2>Take payment</h2><div class="grid">${tenders.map((t) => `<button class="tile" data-p="${esc(t.plugin_id)}"><b>${esc(t.label)}</b></button>`).join('')}</div>` : '') +
      (+pay.balance > 0 && !can ? '<p class="mut">You cannot take payments. Ask a cashier.</p>' : '') + (+pay.balance <= 0 && +pay.total > 0 ? '<p class="ok center"><b>Fully paid</b></p>' : '');
    v.onclick = (e) => {
      const t = e.target.closest('[data-p]'); if (!t) return; const td = tenders.find((x) => x.plugin_id === t.dataset.p);
      const fields = (td.fields || []).filter((f) => f.type !== 'hidden');
      const s = sheet(`<h2 style="margin-top:0">${esc(td.label)}</h2><label>Amount</label><input id="am" inputmode="decimal" value="${esc(pay.balance)}">` +
        fields.map((f) => `<label>${esc(f.label || f.key)}${f.required ? ' *' : ''}</label><input data-f="${esc(f.key)}" placeholder="${esc(f.placeholder || '')}" ${f.type === 'number' ? 'inputmode="decimal"' : ''}>`).join('') + '<button class="btn" id="pay">Take payment</button><div id="pe" class="err"></div>');
      const key = uid();                                                                        // one tap = one payment, however many times it is retried
      s.onclick = async (ev) => {
        if (ev.target === s) return sheet(null); if (ev.target.id !== 'pay') return; ev.target.disabled = true;
        const fv = {}; s.querySelectorAll('[data-f]').forEach((i) => { if (i.value) fv[i.dataset.f] = i.value; });
        let r; try { r = await api('POST', `/orders/${id}/payments`, { plugin_id: td.plugin_id, amount: String($('#am').value).replace(',', '.'), fields: fv, revision: S.revs[id] }, key); }
        catch (er) { $('#pe').textContent = 'No connection. Check whether the payment went through before trying again.'; ev.target.disabled = false; return; }
        if (!r.ok) { $('#pe').textContent = r.j.error || 'The payment was refused.'; ev.target.disabled = false; if (r.j.code === 'REVISION_CONFLICT' && r.j.order) S.revs[id] = r.j.order.revision; return; }
        sheet(null); toast(r.j.payment && r.j.payment.status === 'pending' ? 'Waiting for the customer to confirm…' : 'Payment taken'); billView(id);
        if (r.j.payment && r.j.payment.status === 'pending') pollPayment(id);
      };
    };
  }
  function pollPayment(id) { let n = 0; const t = setInterval(() => { if (++n > 40 || !location.hash.startsWith('#/bill/' + id)) return clearInterval(t); billView(id); }, 3000); }

  // ---------------------------------------------------------------- notifications and push
  async function notesView() {
    bar('Notifications', '#/tables'); const v = $('#view'); v.innerHTML = '<div id="nl" class="mut center">Loading…</div>';
    let r; try { r = await api('GET', '/notifications'); } catch (e) { $('#nl').textContent = 'No connection.'; return; }
    const pushOk = 'serviceWorker' in navigator && 'PushManager' in window; const perm = pushOk ? Notification.permission : 'unsupported';
    $('#nl').className = ''; $('#nl').innerHTML = (perm === 'default' ? '<button class="btn sec" id="pushon">Get alerts when food is ready, even when the app is closed</button>' : perm === 'denied' ? '<p class="mut">Alerts are blocked in this phone\'s settings.</p>' : perm === 'unsupported' ? '<p class="mut">On iPhone, add this app to the Home Screen first to get alerts.</p>' : '<p class="ok">Alerts are on.</p>') +
      (r.j.notifications || []).map((n) => `<div class="row" data-go="${n.data && n.data.order_id ? '#/order/' + n.data.order_id : '#/tables'}"><div class="n"><b>${esc(n.title)}</b><div class="mut">${esc(n.body || '')}</div></div><small class="mut">${new Date(n.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</small></div>`).join('') || '<p class="mut center">Nothing yet.</p>';
    api('POST', '/notifications/read', {}).then(() => { S.unread = 0; bar('Notifications', '#/tables'); }).catch(() => {});
    const on = $('#pushon'); if (on) on.onclick = enablePush;
  }
  async function enablePush() {
    try {
      if ((await Notification.requestPermission()) !== 'granted') return notesView();
      const reg = await navigator.serviceWorker.ready; const k = await api('GET', '/push/key'); if (!k.ok) throw new Error(k.j.error);
      const raw = atob(k.j.public_key.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - k.j.public_key.length % 4) % 4)); const key = Uint8Array.from(raw, (c) => c.charCodeAt(0));
      const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
      const j = sub.toJSON(); const r = await api('POST', '/push/subscribe', { endpoint: j.endpoint, keys: j.keys }); if (!r.ok) throw new Error(r.j.error);
      toast('Alerts are on'); notesView();
    } catch (e) { toast('Could not turn alerts on: ' + (e.message || e)); }
  }
  async function pollNotes() {
    if (!S.token) return;
    try {
      const r = await api('GET', '/notifications?after=' + S.lastNote); if (!r.ok) return;
      S.unread = r.j.unread; const fresh = (r.j.notifications || []).filter((n) => n.id > S.lastNote);
      if (fresh.length) { S.lastNote = Math.max(...fresh.map((n) => n.id)); ls.set('w.lastNote', S.lastNote); toast(fresh[0].title + (fresh[0].body ? ' · ' + fresh[0].body : '')); }
      const b = $('#bar .badge'); if (!b && S.unread) route(true); else if (b) b.textContent = S.unread;
    } catch (e) { /* offline */ }
  }
  function startLive() { clearInterval(S.timer); S.timer = setInterval(() => { pollNotes(); drain(); }, 8000); pollNotes(); drain(); }

  // ---------------------------------------------------------------- router
  function route(soft) {
    const h = location.hash || '#/tables'; sheet(null);
    if (!S.token && h !== '#/login') { location.hash = '#/login'; return; }
    if (soft) { const b = $('#bar'); const lead = b.querySelector('[data-go]'); /* refresh the bell only */ bar($('#bar h1') ? $('#bar h1').textContent : '', lead && lead.dataset.go !== '#/notifications' ? lead.dataset.go : ''); return; }
    const m = h.match(/^#\/([a-z]+)(?:\/(\d+))?(?:\/([\d.]+))?$/) || [];
    switch (m[1]) {
      case 'login': return loginView();
      case 'order': return orderView(+m[2]);
      case 'menu': return menuView(+m[2], m[3] || '');
      case 'bill': return billView(+m[2]);
      case 'notifications': return notesView();
      default: return tablesView();
    }
  }
  window.addEventListener('hashchange', () => route());
  window.addEventListener('online', () => { drain(); toast('Back online'); });
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/waiter/sw.js', { scope: '/waiter/' }).catch(() => {});
  refreshQueued(); if (S.token) startLive(); route();
})();
