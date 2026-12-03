// Delivery and pickup board. The items, discounts and payment happen on the order screen; this page runs the delivery:
// take it, make it, pack it, dispatch it with a driver, deliver, driver returns, close. Every rule is enforced by the server.
(function () {
  const { esc, api, ask, toast, when, confirmed } = UI;
  const main = document.getElementById('main');
  let opt = null, orders = [], counts = {}, view = 'active', filter = 'all', q = '', sel = null, detail = null, busy = false;
  const money = v => (opt && opt.currency ? opt.currency + ' ' : '') + Number(v || 0).toFixed(2);
  const can = c => !!(opt && opt.can && opt.can[c]);
  const hm = iso => iso ? new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }) : '';
  const STATE_CLASS = { draft: '', scheduled: 'warn', preparing: 'warn', ready: 'on', packed: 'on', awaiting_dispatch: 'on', out: 'on', delivered: 'on', closed: '', cancelled: 'err' };
  const FILTERS = [['all', 'All', () => true], ['preparing', 'In preparation', o => o.state === 'preparing' || o.state === 'draft' || o.state === 'scheduled'], ['ready', 'Ready', o => o.state === 'ready' || o.state === 'packed'],
    ['awaiting', 'Awaiting dispatch', o => o.state === 'awaiting_dispatch'], ['out', 'Out', o => o.state === 'out'], ['overdue', 'Driver overdue', o => o.return_overdue], ['problem', 'Problem', o => o.problem],
    ['late', 'Late', o => o.late], ['pickup', 'Pickup', o => o.mode === 'pickup']];

  function chip(o) {
    const f = [];
    if (o.late) f.push('<span class="badge err">Late</span>');
    if (o.return_overdue) f.push('<span class="badge err">Driver overdue</span>');
    if (o.problem) f.push('<span class="badge err" title="' + esc(o.problem_comment || '') + '">Problem</span>');
    if (o.out_of_zone) f.push('<span class="badge warn">Outside zones</span>');
    return `<span class="badge ${STATE_CLASS[o.state] || ''}">${esc(o.state_label)}</span> ${f.join(' ')}`;
  }
  function eta(o) {
    if (!o.promised_at) return '';
    if (['closed', 'cancelled', 'delivered'].includes(o.state)) return hm(o.promised_at);
    const m = o.minutes_to_promise;
    return `${hm(o.promised_at)}<br><small style="color:${m < 0 ? '#B42318' : 'inherit'}">${m < 0 ? 'late ' + Math.abs(m) + ' min' : 'in ' + m + ' min'}</small>`;
  }
  const payText = o => o.paid ? '<span class="badge on">Paid</span>' : Number(o.paid_amount) > 0 ? `Part paid<br><small>owes ${money(o.balance)}</small>` : (Number(o.total) > 0 ? `<small>owes ${money(o.balance)}</small>` : '');

  async function load(keep) {
    if (busy) return; busy = true;
    try {
      if (!opt) { opt = await api('GET', 'api/delivery/options'); if (!opt.ok) { main.innerHTML = `<p class="pl-msg bad">${esc(opt.error || 'Could not load.')}</p>`; return; } }
      const d = await api('GET', 'api/delivery?view=' + view);
      if (!d.ok) { main.innerHTML = `<p class="pl-msg bad">${esc(d.error || 'Could not load.')}</p>`; return; }
      orders = d.orders; counts = d.counts;
      if (sel && !orders.find(o => o.order_id === sel)) { sel = null; detail = null; }
      if (sel && keep !== false) { const s = await api('GET', 'api/delivery/' + sel); if (s.ok) detail = s; }
      draw();
    } finally { busy = false; }
  }

  function draw() {
    const f = FILTERS.find(x => x[0] === filter) || FILTERS[0];
    const term = q.trim().toLowerCase();
    const rows = orders.filter(f[2]).filter(o => !term || [o.order_id, o.customer, o.phone, o.address, o.courier].join(' ').toLowerCase().includes(term));
    const cnt = k => k === 'all' ? orders.length : orders.filter(FILTERS.find(x => x[0] === k)[2]).length;
    main.innerHTML = `
      <div class="dv-bar">
        <div class="pl-row">${can('DELIVERY_ORDER_CREATE') ? '<button class="pl-btn primary" data-do="new" data-mode="delivery">New delivery</button><button class="pl-btn" data-do="new" data-mode="pickup">New pickup</button>' : ''}
          <button class="pl-btn" data-do="workload">Kitchen workload</button>
          <button class="pl-btn ${view === 'closed' ? 'primary' : ''}" data-do="view" data-v="${view === 'closed' ? 'active' : 'closed'}">${view === 'closed' ? 'Back to active' : 'Closed orders'}</button></div>
        <input class="dv-search" id="dvq" placeholder="Search order, customer, phone, address, driver" value="${esc(q)}"></div>
      <div class="dv-chips">${FILTERS.map(x => `<button class="dv-chip ${filter === x[0] ? 'is-on' : ''}" data-do="filter" data-f="${x[0]}">${x[1]} <b>${cnt(x[0])}</b></button>`).join('')}</div>
      <div class="dv-split"><div class="dv-list"><table class="tbl"><tr><th>#</th><th>Status</th><th>Promised</th><th>Customer</th><th>Address</th><th>Driver</th><th>Kitchen</th><th>Payment</th></tr>
        ${rows.map(o => `<tr class="dv-row ${sel === o.order_id ? 'is-sel' : ''}" data-do="select" data-id="${o.order_id}"><td><b>${o.order_id}</b><br><small>${o.mode === 'pickup' ? 'pickup' : 'delivery'}</small></td><td>${chip(o)}</td><td>${eta(o)}</td>
          <td>${esc(o.customer || '')}<br><small>${esc(o.phone || '')}</small></td><td>${o.mode === 'delivery' ? esc(o.address || '') + (o.zone ? `<br><small>${esc(o.zone)}</small>` : '') : '<small>Customer collects</small>'}</td>
          <td>${esc(o.courier || '')}</td><td>${o.items ? o.items_ready + '/' + o.items : '<small>nothing sent</small>'}</td><td>${payText(o)}</td></tr>`).join('') || '<tr><td colspan="8" style="padding:18px;color:var(--ink-600)">No orders here.</td></tr>'}</table></div>
        <aside class="dv-panel">${panel()}</aside></div>`;
    const qi = document.getElementById('dvq');
    qi.addEventListener('input', () => { q = qi.value; const p = qi.selectionStart; draw(); const n = document.getElementById('dvq'); n.focus(); n.setSelectionRange(p, p); });
  }

  function panel() {
    if (!detail || !sel) return '<p class="dv-empty">Select an order to see its items, address, timeline and actions.</p>';
    const o = detail.order, tl = detail.timeline || [];
    const hidden = o.financials_hidden;
    const acts = actions(o);
    return `<div class="dv-ph"><h2>#${o.order_id} · ${esc(o.customer || '')}</h2>${chip(o)}</div>
      <div class="kv"><span>Type</span><b>${o.mode === 'delivery' ? 'Delivery' : 'Pickup'}</b>
        <span>Promised</span><b>${esc(when(o.promised_at))}</b>
        ${o.mode === 'delivery' ? `<span>Address</span><b style="text-align:right;font-family:inherit">${esc(o.address || '')}</b>${o.address_notes ? `<span>Access notes</span><b style="text-align:right;font-family:inherit">${esc(o.address_notes)}</b>` : ''}<span>Zone</span><b>${esc(o.zone || (o.out_of_zone ? 'outside zones' : 'none'))}</b>` : ''}
        <span>Phone</span><b>${esc(hidden ? '—' : (o.phone || ''))}</b>${o.courier ? `<span>Driver</span><b style="font-family:inherit">${esc(o.courier)}</b>` : ''}
        ${o.fee_cents != null ? `<span>Delivery fee</span><b>${money(o.fee_cents / 100)}</b>` : ''}${hidden ? '' : `<span class="sep"></span><span>Total</span><b>${money(o.total)}</b><span>Paid</span><b>${money(o.paid_amount)}</b><span>Balance</span><b>${money(o.balance)}</b>`}</div>
      ${o.problem ? `<div class="pl-problems" style="display:block;margin:0"><b>Problem:</b> ${esc(o.problem_comment || '')}</div>` : ''}
      ${o.customer_record && o.customer_record.high_risk ? `<div class="pl-problems" style="display:block;margin:0"><b>High-risk customer:</b> ${esc(o.customer_record.risk_note || '')}</div>` : ''}
      ${(detail.checks || []).length && !['closed', 'cancelled', 'out', 'delivered'].includes(o.state) ? `<div class="dv-checks"><b>Before it can leave</b>${detail.checks.map(c => `<div>• ${esc(c.message)}</div>`).join('')}</div>` : ''}
      <div class="dv-acts">${acts}</div>
      <details open><summary><b>Items</b> (${(o.items_list || []).length})</summary>${(o.items_list || []).map(l => `<div class="dv-it"><span>${l.qty} × ${esc(l.name)}</span><small>${esc(l.status)}</small></div>`).join('') || '<small>No items yet.</small>'}</details>
      <details><summary><b>Timeline</b></summary>${tl.map(e => `<div class="dv-it"><span>${esc(label(e.type))}${e.payload && e.payload.driver ? ' · ' + esc(e.payload.driver) : ''}${e.reason ? ' · “' + esc(e.reason) + '”' : ''}</span><small>${esc(when(e.at))}${e.actor_name ? ' · ' + esc(e.actor_name) : ''}</small></div>`).join('') || '<small>Nothing yet.</small>'}</details>`;
  }
  const LABELS = { order_created: 'Order taken', customer_attached: 'Customer attached', address_changed: 'Address set', preparation_started: 'Sent to kitchen', fee_recalculated: 'Delivery fee worked out', promised_time_changed: 'Promised time changed', kitchen_cancelled: 'Kitchen work cancelled',
    packed: 'Packed', packing_reopened: 'Packing reopened', driver_assigned: 'Driver assigned', assign_later: 'Driver to be assigned', dispatched: 'Dispatched', driver_handover: 'Handed to another driver', delivered: 'Delivered', driver_returned: 'Driver returned', closed: 'Closed',
    reopened: 'Reopened', cancelled: 'Cancelled', problem_flagged: 'Problem flagged', problem_cleared: 'Problem cleared', order_type_changed: 'Order type changed', zone_override: 'Outside-zone dispatch approved', high_risk_override: 'High-risk customer accepted', handed_over: 'Handed to customer' };
  const label = t => LABELS[t] || t;

  function actions(o) {
    const b = (k, t, cls) => `<button class="pl-btn ${cls || ''}" data-do="${k}" data-id="${o.order_id}">${t}</button>`;
    const s = o.state, out = [];
    if (s === 'closed' || s === 'cancelled') { if (s === 'closed' && o.mode === 'delivery' && can('DELIVERY_EXCEPTION_APPROVE')) out.push(b('reopen', 'Reopen')); return out.join('') || '<small>Read only.</small>'; }
    if (['draft', 'scheduled', 'preparing'].includes(s)) out.push(b('open', 'Open order / add items'));
    if (['draft', 'scheduled'].includes(s) && o.items && can('DELIVERY_ORDER_CREATE')) out.push(b('prepare', 'Send to kitchen', 'primary'));
    if (s === 'ready' && opt.settings.packing_enabled && can('DELIVERY_PACK')) out.push(b('pack', 'Pack', 'primary'));
    if (['packed', 'awaiting_dispatch'].includes(s) && can('DELIVERY_PACK')) out.push(b('unpack', 'Reopen packing'));
    if (['ready', 'packed', 'awaiting_dispatch', 'preparing'].includes(s)) {
      if (o.mode === 'delivery') { if (can('DELIVERY_DRIVER_ASSIGN') || can('DELIVERY_DRIVER_SELF_ASSIGN')) { out.push(b('dispatch', 'Dispatch', ['ready', 'packed', 'awaiting_dispatch'].includes(s) ? 'primary' : '')); if (s !== 'preparing') out.push(b('assign', 'Assign driver')); } }
      else out.push(b('dispatch', 'Hand to customer', s === 'ready' ? 'primary' : ''));
    }
    if (s === 'out') { out.push(b('delivered', 'Delivered', 'primary')); if (can('DELIVERY_DRIVER_ASSIGN')) out.push(b('handover', 'Change driver')); }
    if (s === 'delivered') {
      if (!o.returned_at && can('DELIVERY_CLOSE')) out.push(b('return', 'Driver returned', 'primary'));
      if (Number(o.balance) > 0 && Number(o.total) > 0) out.push(b('pay', 'Take payment', 'primary'));
      if (can('DELIVERY_CLOSE')) out.push(b('close', 'Close', o.returned_at && Number(o.balance) <= 0 ? 'primary' : ''));
    }
    if (!['out', 'delivered'].includes(s) && can('DELIVERY_ORDER_EDIT')) { out.push(b('reschedule', 'Change time')); out.push(b('mode', o.mode === 'delivery' ? 'Make it pickup' : 'Make it delivery')); if (o.mode === 'delivery') out.push(b('reprice', 'Recalculate fee')); }
    if (can('DELIVERY_PROBLEM_MANAGE')) out.push(b('problem', o.problem ? 'Edit / clear problem' : 'Flag a problem'));
    if (can('DELIVERY_ORDER_CANCEL')) out.push(b('cancel', 'Cancel order'));
    out.push(b('open', 'Open order'));
    return [...new Set(out)].join('');
  }

  // Run one lifecycle command; the helper handles stale versions, a missing PIN and the two "are you sure" cases.
  async function cmd(id, name, body) {
    const o = orders.find(x => x.order_id === id) || (detail && detail.order);
    body = Object.assign({ expected_version: o ? o.version : undefined }, body || {});
    let r = await confirmed('POST', `api/delivery/${id}/${name}`, body);
    if (!r) return null;
    if (!r.ok && r.code === 'ITEMS_NOT_READY' && r.can_force && await ask('Kitchen not finished', '<p>The kitchen has not finished every item. Hand it over anyway?</p>', [], 'Hand over anyway')) r = await confirmed('POST', `api/delivery/${id}/${name}`, Object.assign(body, { force: true }));
    else if (!r.ok && r.code === 'OUT_OF_AREA') {
      const v = await ask('Outside the delivery zones', '<p>This address is outside every zone. A manager must approve sending it.</p>', [{ name: 'reason', label: 'Reason' }], 'Approve and dispatch');
      if (v) r = await confirmed('POST', `api/delivery/${id}/${name}`, Object.assign(body, { reason: v.reason }));
    } else if (!r.ok && r.code === 'VERSION_CONFLICT') { toast(r.error); await load(); return null; }
    if (!r.ok) { toast(r.error || 'Not done.'); return null; }
    return r;
  }
  const driverOpts = (all) => (opt.drivers || []).filter(d => all || d.available).map(d => [d.id, `${d.name} · ${d.open_jobs} open${d.available ? '' : ' · ' + d.reason}`]);

  async function act(k, id) {
    const o = orders.find(x => x.order_id === id); if (!o && k !== 'workload') return;
    if (k === 'open') { location.href = 'order-screen?order=' + id; return; }
    if (k === 'pay') { location.href = 'order-screen?order=' + id + '&pay=1'; return; }
    let r = null;
    if (k === 'prepare') r = await cmd(id, 'prepare');
    else if (k === 'reprice') { r = await cmd(id, 'reprice'); if (r) toast('Delivery fee recalculated.'); }
    else if (k === 'pack') { const v = await ask('Pack order', '', [{ name: 'bags', label: 'Number of bags', type: 'number', value: 1 }, { name: 'note', label: 'Note (sauces, cutlery, seal number)' }], 'Packed'); if (v) r = await cmd(id, 'pack', { bags: Math.round(Number(v.bags) || 0) || null, note: v.note }); }
    else if (k === 'unpack') { const v = await ask('Reopen packing', '', [{ name: 'reason', label: 'Reason' }], 'Reopen'); if (v) r = await cmd(id, 'unpack', v); }
    else if (k === 'assign') { const v = await ask('Assign driver', '<p>Pick a driver, or choose “Assign later” to leave the order waiting.</p>', [{ name: 'driver_id', label: 'Driver', type: 'select', options: [['', 'Assign later']].concat(driverOpts(false)) }], 'Assign'); if (v) r = await cmd(id, 'assign', { driver_id: v.driver_id || null }); }
    else if (k === 'dispatch') {
      if (o.mode === 'pickup') { r = await cmd(id, 'dispatch'); }
      else {
        const opts = driverOpts(false); if (!opts.length) { toast('No driver is available: nobody with the delivery-driver permission is on shift.'); return; }
        const v = await ask('Dispatch', `<p>Order #${id} · ${esc(o.address || '')}</p>`, [{ name: 'driver_id', label: 'Driver', type: 'select', options: opts, value: o.courier_id || (can('DELIVERY_DRIVER_SELF_ASSIGN') && opts.find(x => x[0] === opt.me) ? opt.me : '') }], 'Dispatch');
        if (v) r = await cmd(id, 'dispatch', { driver_id: Number(v.driver_id) });
      }
    } else if (k === 'handover') { const v = await ask('Change driver', '', [{ name: 'driver_id', label: 'New driver', type: 'select', options: driverOpts(false) }, { name: 'reason', label: 'Reason' }], 'Hand over'); if (v) r = await cmd(id, 'handover', { driver_id: Number(v.driver_id), reason: v.reason }); }
    else if (k === 'delivered') {
      const fields = can('DELIVERY_ACTUAL_TIME_EDIT') ? [{ name: 'actual_at', label: 'Actual delivery time (leave blank for now)', type: 'datetime-local' }] : [];
      fields.push({ name: 'pod_type', label: 'Proof of delivery', type: 'select', options: [['', 'None'], ['signature', 'Signature'], ['otp', 'One-time code'], ['photo', 'Photo'], ['cash', 'Cash received']] }, { name: 'note', label: 'Note' });
      const v = await ask('Mark delivered', Number(o.balance) > 0 && Number(o.total) > 0 ? `<p>The customer still owes ${money(o.balance)}. Take the payment when the driver is back, or now.</p>` : '', fields, 'Delivered');
      if (v) { if (!v.actual_at) delete v.actual_at; r = await cmd(id, 'delivered', v); }
    } else if (k === 'return') { const v = await ask('Driver returned', '', [{ name: 'cash', label: 'Cash handed in', type: 'number' }, { name: 'note', label: 'Note' }], 'Record return'); if (v) r = await cmd(id, 'return', v.cash === '' ? { note: v.note } : v); }
    else if (k === 'close') { r = await cmd(id, 'close', opt.settings.require_proof && !o.pod_type ? await ask('Proof of delivery', '', [{ name: 'pod_type', label: 'Proof', type: 'select', options: [['signature', 'Signature'], ['otp', 'One-time code'], ['photo', 'Photo'], ['cash', 'Cash received']] }], 'Close') : {}); }
    else if (k === 'reopen') { const v = await ask('Reopen delivery', '<p>The original close stays in the history.</p>', [{ name: 'reason', label: 'Reason' }], 'Reopen'); if (v) r = await cmd(id, 'reopen', v); }
    else if (k === 'cancel') {
      const v = await ask('Cancel order', Number(o.paid_amount) > 0 ? '<p>This order has payments. Refund them first (Refunds screen); a paid order cannot be cancelled here.</p>' : '', [
        { name: 'reason_code', label: 'Why', type: 'select', options: opt.cancel_reasons.map(x => [x.code, x.name]) }, { name: 'comment', label: 'Comment' },
        { name: 'writeoff_code', label: 'Prepared food', type: 'select', options: [['', 'Not applicable']].concat(opt.writeoff_reasons.map(x => [x.code, x.name])) }], 'Cancel order');
      if (v) r = await cmd(id, 'cancel', v);
    } else if (k === 'problem') {
      const v = await ask('Problem', '', [{ name: 'comment', label: 'What is wrong (blank and Clear to remove)', type: 'textarea', value: o.problem_comment || '' }], 'Save');
      if (v) r = v.comment ? await cmd(id, 'problem', { comment: v.comment }) : await cmd(id, 'problem', { clear: true });
    } else if (k === 'reschedule') {
      const v = await ask('Change promised time', '<p>If the kitchen has started you will be asked whether to keep cooking or delay it.</p>', [{ name: 'promised_at', label: 'New time', type: 'datetime-local', value: toLocal(o.promised_at) }, { name: 'mode', label: 'If cooking has started', type: 'select', options: [['continue', 'Keep cooking, change only the time'], ['delay', 'Delay the cooking (kitchen work is cancelled)']] }, { name: 'reason', label: 'Reason' }], 'Change');
      if (v) r = await cmd(id, 'reschedule', v);
    } else if (k === 'mode') {
      if (o.mode === 'delivery') r = await cmd(id, 'mode', { mode: 'pickup' });
      else { const v = await ask('Make it a delivery', '', addrFields(), 'Change'); if (v) r = await cmd(id, 'mode', { mode: 'delivery', address: v }); }
    }
    if (r) { toast('Done.'); }
    await load();
  }
  const toLocal = iso => { if (!iso) return ''; const d = new Date(iso); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); };
  const addrFields = () => [{ name: 'street', label: 'Street' }, { name: 'house', label: 'House / plot' }, { name: 'building', label: 'Building' }, { name: 'unit', label: 'Flat / unit' }, { name: 'district', label: 'District / area' }, { name: 'city', label: 'City' }, { name: 'landmark', label: 'Landmark' }, { name: 'notes', label: 'Access notes (gate code, directions)' }];

  // ---- new order
  async function newOrder(mode) {
    const zoneAreas = (opt.zones || []).flatMap(z => String(z.areas).split(',').map(s => s.trim()).filter(Boolean));
    const ov = document.createElement('div'); ov.className = 'modal-overlay';
    ov.innerHTML = `<form class="modal-card" style="width:min(620px,95vw);max-height:92vh;overflow:auto"><h3>New ${mode === 'pickup' ? 'pickup' : 'delivery'} order</h3>
      <label>Find a customer (phone, name or card)<input id="nq" autocomplete="off" placeholder="Start typing…"></label><div id="nres"></div>
      <div class="pl-row"><label style="flex:1">Name<input name="customer_name"></label><label style="flex:1">Phone<input name="customer_phone" inputmode="tel"></label></div>
      ${mode === 'delivery' ? `<div id="saved"></div><div class="pl-row">${[['street', 'Street'], ['house', 'House / plot'], ['building', 'Building'], ['unit', 'Flat / unit']].map(f => `<label style="flex:1;min-width:140px">${f[1]}<input name="a_${f[0]}"></label>`).join('')}</div>
        <div class="pl-row"><label style="flex:1;min-width:160px">District / area<input name="a_district" list="areas"></label><label style="flex:1;min-width:140px">City<input name="a_city"></label><label style="flex:1;min-width:160px">Landmark<input name="a_landmark"></label></div>
        <datalist id="areas">${zoneAreas.map(a => `<option value="${esc(a)}">`).join('')}</datalist><label>Access notes (gate code, directions)<input name="a_notes"></label><div id="zinfo" class="pl-msg"></div>` : ''}
      <div class="pl-row"><label style="flex:1">Promise in (minutes)<input name="promise_minutes" type="number" min="5" value="${opt.settings.default_promise_minutes}"></label><label style="flex:2">Comment<input name="comment"></label></div>
      <div id="wl"></div><div class="pl-row"><button class="pl-btn primary" type="submit">Create and add items</button><button class="pl-btn" type="button" data-x>Cancel</button></div></form>`;
    document.body.appendChild(ov);
    const form = ov.querySelector('form'), cid = { v: null, addr: null };
    ov.querySelector('[data-x]').onclick = () => ov.remove();
    const fill = (n, v) => { const e = form.elements[n]; if (e) e.value = v || ''; };
    let t = null;
    ov.querySelector('#nq').addEventListener('input', e => {
      clearTimeout(t); t = setTimeout(async () => {
        const v = e.target.value.trim(); if (v.length < 2) { ov.querySelector('#nres').innerHTML = ''; return; }
        const r = await api('GET', 'api/delivery/customers?q=' + encodeURIComponent(v));
        ov.querySelector('#nres').innerHTML = (r.customers || []).map((c, i) => `<button type="button" class="pl-btn" style="display:block;width:100%;text-align:left;margin-bottom:4px" data-i="${i}">${esc(c.name)} · ${esc(c.phone || '')}${c.high_risk ? ' <span class="badge err">High risk</span>' : ''}</button>`).join('') || '<small>No match: fill in the details below to add a new customer.</small>';
        ov.querySelectorAll('#nres [data-i]').forEach(b => b.onclick = () => {
          const c = r.customers[b.dataset.i]; cid.v = c.id; fill('customer_name', c.name); fill('customer_phone', c.phone); ov.querySelector('#nres').innerHTML = `<small>Using ${esc(c.name)}</small>`;
          const sv = ov.querySelector('#saved'); if (sv) sv.innerHTML = c.addresses.length ? '<small>Saved addresses</small>' + c.addresses.map(a => `<button type="button" class="pl-btn" style="display:block;width:100%;text-align:left;margin:3px 0" data-a="${a.id}">${esc(a.line)}${a.default ? ' · default' : ''}</button>`).join('') : '';
          if (sv) sv.querySelectorAll('[data-a]').forEach(x => x.onclick = () => { const a = c.addresses.find(y => String(y.id) === x.dataset.a); cid.addr = a.id; ['street', 'house', 'building', 'unit', 'district', 'city', 'landmark', 'notes'].forEach(k => fill('a_' + k, a[k])); zone(); });
        });
      }, 250);
    });
    const zone = async () => {
      const el = ov.querySelector('#zinfo'); if (!el) return; const d = form.elements.a_district.value;
      if (!d || !opt.zones.length) { el.textContent = ''; return; }
      const r = await api('GET', 'api/delivery/zone?district=' + encodeURIComponent(d));
      el.className = 'pl-msg ' + (r.zone ? 'good' : 'bad');
      el.textContent = r.zone ? `Zone: ${r.zone.name} · fee ${money(r.quote.fee_cents / 100)}${r.quote.min_order_cents ? ' · minimum order ' + money(r.quote.min_order_cents / 100) : ''}` : 'Outside every delivery zone: it can be taken but needs a manager to dispatch.';
    };
    if (form.elements.a_district) form.elements.a_district.addEventListener('change', zone);
    if (opt.settings.show_workload) { const w = await api('GET', 'api/delivery/workload'); const next = (w.slots || []).slice(0, 6); ov.querySelector('#wl').innerHTML = `<small>Kitchen load, next slots: ${next.map(s => s.time + ' (' + s.orders + ')').join(' · ')}</small>`; }
    form.addEventListener('submit', async e => {
      e.preventDefault(); const f = new FormData(form), body = { mode, customer_id: cid.v, customer_name: f.get('customer_name'), customer_phone: f.get('customer_phone'), promise_minutes: Number(f.get('promise_minutes')) || undefined, comment: f.get('comment') };
      if (mode === 'delivery') { if (cid.addr && !f.get('a_street')) body.address_id = cid.addr; body.address = {}; ['street', 'house', 'building', 'unit', 'district', 'city', 'landmark', 'notes'].forEach(k => body.address[k] = f.get('a_' + k)); if (cid.addr) body.address_id = cid.addr; }
      let r = await api('POST', 'api/delivery', body);
      if (!r.ok && r.code === 'HIGH_RISK') { if (await ask('High-risk customer', `<p><b>${esc(r.customer || '')}</b> is marked high-risk for delivery.</p><p>${esc(r.risk_note || '')}</p>`, [], 'Take the order anyway')) r = await api('POST', 'api/delivery', Object.assign(body, { risk_ack: true })); else return; }
      if (!r.ok) { toast(r.error || 'Not created.'); return; }
      if ((r.warnings || []).length) toast(r.warnings[0]);
      location.href = 'order-screen?order=' + r.order_id;
    });
  }

  async function workload() {
    const w = await api('GET', 'api/delivery/workload'); if (!w.ok) { toast(w.error || 'Could not load.'); return; }
    const ov = document.createElement('div'); ov.className = 'modal-overlay';
    ov.innerHTML = `<div class="modal-card" style="width:min(720px,95vw);max-height:90vh;overflow:auto"><h3>Kitchen workload · ${w.interval}-minute slots</h3><table class="tbl"><tr><th>Slot</th><th class="n">Orders</th><th class="n">Delivery</th><th class="n">Pickup</th>${w.stations.map(s => `<th class="n">${esc(s.name)}</th>`).join('')}</tr>
      ${w.slots.map(s => `<tr><td>${s.time}</td><td class="n">${s.orders}</td><td class="n">${s.delivery}</td><td class="n">${s.pickup}</td>${w.stations.map(st => `<td class="n">${s.stations[String(st.id)] || ''}</td>`).join('')}</tr>`).join('')}</table><div class="pl-row"><button class="pl-btn" data-x>Close</button></div></div>`;
    document.body.appendChild(ov); ov.querySelector('[data-x]').onclick = () => ov.remove();
  }

  main.addEventListener('click', async e => {
    const b = e.target.closest('[data-do]'); if (!b) return;
    const k = b.dataset.do, id = Number(b.dataset.id);
    if (k === 'select') { sel = id; const s = await api('GET', 'api/delivery/' + id); detail = s.ok ? s : null; draw(); return; }
    if (k === 'filter') { filter = b.dataset.f; draw(); return; }
    if (k === 'view') { view = b.dataset.v; sel = null; detail = null; await load(false); return; }
    if (k === 'new') { newOrder(b.dataset.mode); return; }
    if (k === 'workload') { workload(); return; }
    await act(k, id);
  });
  load(false);
  setInterval(() => { if (!document.querySelector('.modal-overlay')) load(); }, 20000);
})();
