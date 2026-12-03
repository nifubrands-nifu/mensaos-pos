// MensaOS POS — Open orders / Closed orders. Read only; opening an order or starting a refund hands over to the screens that own those.
(function () {
  const $ = id => document.getElementById(id);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const money = v => Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const TYPE = { table: 'Dine-in', tab: 'Tab', take_out: 'Take out', quick_service: 'Quick service' };
  const STATUS = { open: 'Open', held: 'On hold', printed: 'Open', guest_bill_printed: 'Bill printed', closed: 'Closed', voided: 'Voided' };
  const time = iso => iso ? new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
  const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);

  let VIEW = new URLSearchParams(location.search).get('view') === 'closed' ? 'closed' : 'open';
  let DATA = null, SELECTED = null, timer = null, seq = 0;

  async function get(url) {
    try {
      const res = await fetch(url, { headers: { Accept: 'application/json' } });
      if (res.status === 401) { window.location.href = '/'; return { ok: false }; }
      return await res.json().catch(() => ({ ok: false, error: 'Unexpected answer from the server.' }));
    } catch (e) { return { ok: false, error: 'Could not reach the server.' }; }
  }

  async function send(url, body) {
    try {
      const res = await fetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'Idempotency-Key': 't' + Date.now() + Math.random().toString(36).slice(2) }, body: JSON.stringify(body) });
      return await res.json().catch(() => ({ ok: false, error: 'Unexpected answer from the server.' }));
    } catch (e) { return { ok: false, error: 'Could not reach the server.' }; }
  }

  // Return or delete a closed order (guide: Order Return / Order Removal). Reason and comment are asked; the server asks for a PIN
  // when the signed-in employee lacks "Delete closed orders" and one of the confirming rights has to be entered.
  async function removeClosed(o, mode) {
    const ret = mode === 'return';
    const sure = await PosModal.confirm({ title: ret ? 'Return this order?' : 'Delete this order?', message: ret
      ? `Order #${o.id} is voided, every payment is paid back and a new order opens with the same items so you can change it and take payment again.`
      : `Order #${o.id} is deleted and every payment is paid back. This cannot be undone.`, okLabel: ret ? 'Return' : 'Delete order', cancelLabel: 'Keep it' });
    if (!sure) return;
    const rs = await get('api/deletion-reasons');
    const presets = rs.ok && rs.reasons.length ? rs.reasons.map(r => r.name) : ['Guest returned the order', 'Wrong order', 'Cashier error', 'Price error'];
    const reason = await PosModal.text({ title: 'Reason', label: 'Why is it being ' + (ret ? 'returned' : 'deleted') + '?', required: true, presets, okLabel: 'Next', maxLength: 80 });
    if (!reason) return;
    const comment = await PosModal.text({ title: 'Comment', label: 'Add a detailed comment', required: true, multiline: true, okLabel: ret ? 'Return' : 'Delete order', maxLength: 200 });
    if (!comment) return;
    const url = `api/orders/${o.id}/closed/${mode}`;
    let r = await send(url, { reason, comment });
    if (r.authorization_required) {
      const pin = await PosModal.pin({ message: r.error || 'A manager must confirm. Enter their PIN.' });
      if (!pin) return;
      r = await send(url, { reason, comment, authorizer_pin: pin });
    }
    if (!r.ok) { await PosModal.alert({ title: 'Not done', message: r.error || r.message || 'The order could not be changed.' }); return; }
    if (ret && r.order_id) { window.location.href = 'order-screen?order=' + r.order_id; return; }
    await load(); $('detail').classList.remove('on');
  }

  async function addTip(o, payments) {
    const ok = payments.filter(x => x.status === 'succeeded');
    if (!ok.length) return;
    const kind = await PosModal.choose({ title: 'Tip or contribution', options: [{ value: 'tip', label: 'Tip' }, { value: 'charity', label: 'Charitable contribution' }] });
    if (!kind) return;
    let pid = ok[0].id;
    if (ok.length > 1) { pid = await PosModal.choose({ title: 'Paid with', message: 'Which payment was it given with?', options: ok.map(x => ({ value: String(x.id), label: x.label, sub: money(x.amount) })) }); if (!pid) return; }
    const amount = await PosModal.number({ title: kind === 'tip' ? 'Tip amount' : 'Contribution amount', label: 'Amount', min: 0.01, decimals: 2 });
    if (amount === null || amount === undefined) return;
    const r = await send('api/orders/' + o.id + '/tips', { payment_id: Number(pid), kind, amount: Number(amount).toFixed(2) });
    if (!r.ok) { await PosModal.alert({ title: 'Not saved', message: r.error || r.message || 'The tip could not be saved.' }); return; }
    openDetail(o.id);
  }

  function setView(v) {
    VIEW = v; SELECTED = null; $('detail').classList.remove('on');
    $('segOpen').classList.toggle('on', v === 'open');
    $('segClosed').classList.toggle('on', v === 'closed');
    $('title').textContent = v === 'open' ? 'Open orders' : 'Closed orders';
    $('sub').textContent = v === 'open' ? 'Every order that is still being served. Tap one to open it.' : 'Orders closed in the chosen period. Tap one to see what was sold and how it was paid.';
    $('dates').hidden = v !== 'closed';
    $('closedFilters').hidden = v !== 'closed';
    history.replaceState(null, '', 'order-lists?view=' + v);
    load();
  }

  async function load() {
    const my = ++seq;
    const p = new URLSearchParams({ state: VIEW });
    if ($('fQ').value.trim()) p.set('q', $('fQ').value.trim());
    if ($('fType').value) p.set('type', $('fType').value);
    if ($('fWaiter').value) p.set('waiter_id', $('fWaiter').value);
    if (VIEW === 'closed') {
      if ($('fCashier').value) p.set('cashier_id', $('fCashier').value);
      if ($('fPay').value) p.set('pay', $('fPay').value);
      if ($('fMethod').value) p.set('method', $('fMethod').value);
    }
    $('fClear').hidden = !(['fQ', 'fType', 'fWaiter', 'fCashier', 'fPay', 'fMethod'].some(id => $(id).value));
    if (VIEW === 'closed') { p.set('from', $('fFrom').value || today); p.set('to', $('fTo').value || $('fFrom').value || today); }
    const d = await get('api/order-lists?' + p);
    if (my !== seq) return;            // a newer request has replaced this one
    if (!d.ok) { $('list').innerHTML = `<p class="empty">${esc(d.error || d.message || 'The list could not be loaded.')}</p>`; return; }
    DATA = d;
    const sel = $('fWaiter');
    if (d.waiters.length && sel.options.length === 1) d.waiters.forEach(w => sel.add(new Option(w.name, w.id)));
    sel.hidden = !d.waiters.length;
    const cs = $('fCashier');
    if (d.waiters.length && cs.options.length === 1) d.waiters.forEach(w => cs.add(new Option(w.name, w.id)));
    cs.hidden = !d.waiters.length;
    const ms = $('fMethod');
    (d.methods || []).forEach(m => { if (![...ms.options].some(o => o.value === m)) ms.add(new Option(m, m)); });
    ms.hidden = ms.options.length === 1;
    render();
  }

  function render() {
    const d = DATA, closed = VIEW === 'closed';
    $('sum').textContent = `${d.count} ${d.count === 1 ? 'order' : 'orders'} · ${d.currency} ${money(d.sum)}` + (d.truncated ? ' (showing the first ' + d.orders.length + ')' : '');
    if (!d.orders.length) { $('list').innerHTML = `<p class="empty">${closed ? 'No closed orders in that period.' : 'No open orders right now.'}</p>`; return; }
    $('list').innerHTML = `<table class="tbl"><tr><th>No.</th><th>Where</th><th>Type</th><th>Employee</th><th>${closed ? 'Closed' : 'Opened'}</th>
      <th class="n">Total</th><th class="n">${closed ? 'Paid' : 'Balance'}</th><th>${closed ? 'Paid by' : 'Status'}</th></tr>${d.orders.map(o => `
      <tr class="row${o.id === SELECTED ? ' sel' : ''}" data-id="${o.id}"><td>#${o.id}</td><td>${esc(o.where)}</td><td>${TYPE[o.type] || o.type}</td><td>${esc(o.waiter)}</td>
      <td>${time(closed ? o.closed_at : o.opened_at)}</td><td class="n">${money(o.total)}</td><td class="n">${money(closed ? o.paid : o.balance)}</td>
      <td>${closed ? closedBadge(o) : `<span class="badge${o.status === 'held' ? ' warn' : ''}">${STATUS[o.status] || o.status}</span>`}</td></tr>`).join('')}</table>`;
  }

  function closedBadge(o) {
    if (o.status === 'voided') return `<span class="badge err" title="${esc(o.close_reason || '')}">Voided</span>`;
    if (o.unpaid_close) return `<span class="badge warn" title="${esc(o.close_reason || '')}">Closed unpaid</span>`;
    const refunded = Number(o.refunded) > 0 ? ` <span class="badge err">Refunded ${money(o.refunded)}</span>` : '';
    return (o.methods.length ? esc(o.methods.join(', ')) : '<small>No payment</small>') + refunded;
  }

  async function openDetail(id) {
    SELECTED = id; render();
    const box = $('detail');
    box.classList.add('on'); box.innerHTML = '<small>Loading…</small>';
    const d = await get('api/order-lists/' + id);
    const tp = await get('api/orders/' + id + '/tips');
    if (!d.ok) { box.innerHTML = `<div style="color:#B42318;font-weight:600">${esc(d.message || d.error || 'Not available.')}</div>`; return; }
    const o = d.order, t = o.totals, p = o.payment, closed = o.status === 'closed';
    const where = o.table ? 'Table ' + o.table.label : o.tab_name ? 'Tab ' + o.tab_name : TYPE[o.type];
    box.innerHTML = `<h2>#${o.id} · ${esc(where)}</h2><small>${esc(o.waiter.name || '')} · ${o.guest_count} guest${o.guest_count === 1 ? '' : 's'} · opened ${time(o.opened_at)}${closed ? ' · closed ' + time(o.closed_at) : ''}</small>
      <ul>${o.items.map(i => `<li><span>${i.qty} × ${esc(i.name)}${i.size ? ' (' + esc(i.size) + ')' : ''}${i.modifiers.length ? '<small>' + esc(i.modifiers.join(', ')) + '</small>' : ''}</span><b>${money(i.line_total)}</b></li>`).join('') || '<li><small>No items.</small></li>'}</ul>
      <div class="kv"><div class="sep"></div><span><b style="font-family:inherit">Total</b></span><b>${p.currency} ${money(t.total)}</b>
        <span>Paid</span><b>${money(p.paid)}</b>${closed ? '' : `<span>Balance</span><b>${money(p.balance)}</b>`}</div>
      ${p.payments.length ? `<ul>${p.payments.map(x => `<li><span>${esc(x.label)}${x.payer ? '<small>' + esc(x.payer) + '</small>' : ''}${x.status !== 'succeeded' ? '<small>' + esc(x.status) + '</small>' : ''}</span><b>${money(x.amount)}${Number(x.refunded) > 0 ? '<small>refunded ' + money(x.refunded) + '</small>' : ''}</b></li>`).join('')}</ul>` : ''}
      ${tp.ok && tp.tips.length ? `<ul>${tp.tips.map(x => `<li><span>${esc(x.kind_label)} · ${esc(x.method)}${x.cancelled ? '<small>cancelled: ' + esc(x.reason || '') + '</small>' : ''}</span><b${x.cancelled ? ' style="text-decoration:line-through"' : ''}>${money(x.amount)}</b></li>`).join('')}</ul>` : ''}
      ${o.close_reason ? `<small>Closed because: ${esc(o.close_reason)}</small>` : ''}
      ${o.external_number ? `<small>External number: ${esc(o.external_number)}</small>` : ''}
      ${o.customer && o.customer.hidden ? '<small>Customer details are hidden (needs the closed-order customer right).</small>' : ''}
      ${o.customer && o.customer.guest ? `<small>Guest: ${esc(o.customer.guest.name)}${o.customer.guest.phone ? ' · ' + esc(o.customer.guest.phone) : ''}${o.customer.guest.card_number ? ' · card ' + esc(o.customer.guest.card_number) : ''}</small>` : ''}
      ${o.customer && o.customer.banquet ? `<small>Banquet customer: ${esc(o.customer.banquet.customer)}${o.customer.banquet.phone ? ' · ' + esc(o.customer.banquet.phone) : ''} · ${o.customer.banquet.guests} guests</small>` : ''}
      <div style="display:flex; gap:8px; margin-top:12px; flex-wrap:wrap">
        ${closed ? (DATA.can_refund && p.payments.some(x => Number(x.refundable) > 0) ? `<button class="pl-btn primary" id="btnRefund">Refund…</button>` : '')
          : `<button class="pl-btn primary" id="btnOpen">Open order</button>`}
        ${closed && tp.ok && tp.enabled && p.payments.some(x => x.status === 'succeeded') ? '<button class="pl-btn" id="btnTip">Add tip…</button>' : ''}
        <button class="pl-btn" id="btnDocs">View bill &amp; receipt</button>
        ${closed ? '<button class="pl-btn" id="btnReturn">Return order…</button><button class="pl-btn" id="btnDelOrder">Delete order…</button>' : ''}
        ${closed ? `<button class="pl-btn" id="btnReprint">Print receipt</button><button class="pl-btn" id="btnTax">Tax receipt</button>${p.payments.some(x => Number(x.refunded) > 0) ? '<button class="pl-btn" id="btnRetReceipt">Print return receipt</button>' : ''}<button class="pl-btn" id="btnEmail">Email receipt…</button>` : ''}
        ${o.fulfilment === 'delivery' ? '<button class="pl-btn" id="btnDelivery">Delivery ticket</button>' : ''}
        <button class="pl-btn" id="btnClose">Close panel</button></div>`;
    const on = (b, fn) => { const el = $(b); if (el) el.onclick = fn; };
    on('btnOpen', () => { window.location.href = 'order-screen?order=' + o.id; });
    on('btnTip', () => addTip(o, p.payments));
    on('btnRefund', () => { window.location.href = 'till?order=' + o.id; });
    const doc = async (kind, extra) => {
      try {
        const res = await fetch(`api/orders/${o.id}/print/${kind}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'Idempotency-Key': (crypto.randomUUID ? crypto.randomUUID() : String(Date.now() + Math.random())) }, body: JSON.stringify(extra || {}) });
        const d = await res.json().catch(() => ({}));
        const which = kind === 'guest_bill' ? 'bill' : (kind === 'kitchen' || kind === 'kitchen_cancel' || kind === 'return_receipt' ? null : 'receipt');
        if (d.ok && window.DocViewer && which && await DocViewer.openIf(which, o.id, { jobId: d.job_id })) { /* shown on screen */ } else if (d.ok) { PosModal.alert(d.message || 'Sent to the printer.'); } else { PosModal.alert(d.ok ? d.message : (d.error || 'Not printed.')); }
      } catch (e) { PosModal.alert('No connection. Try again.'); }
    };
    on('btnDocs', () => DocViewer.open(o.id, closed ? { kind: 'receipt' } : {}));
    on('btnReturn', () => removeClosed(o, 'return'));
    on('btnDelOrder', () => removeClosed(o, 'delete'));
    on('btnReprint', () => doc('receipt'));
    on('btnRetReceipt', () => doc('return_receipt'));
    on('btnDelivery', () => doc('delivery'));
    on('btnTax', async () => {
      const name = await PosModal.text({ title: 'Tax receipt', message: 'Customer name (optional)', label: 'Name' }); if (name === null) return;
      const pin = await PosModal.text({ title: 'Tax receipt', message: "Customer's tax PIN (optional)", label: 'PIN' }); if (pin === null) return;
      doc('tax_receipt', { customer_name: name, customer_pin: pin });
    });
    on('btnEmail', async () => {
      const email = await PosModal.text({ title: 'Email receipt', message: "Customer's email address", label: 'Email', required: true }); if (!email) return;
      try {
        const res = await fetch(`api/orders/${o.id}/email-receipt`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'Idempotency-Key': (crypto.randomUUID ? crypto.randomUUID() : String(Date.now() + Math.random())) }, body: JSON.stringify({ email }) });
        const d = await res.json().catch(() => ({}));
        PosModal.alert(d.ok ? d.message : (d.error || 'Not sent.'));
      } catch (e) { PosModal.alert('No connection. Try again.'); }
    });
    on('btnClose', () => { SELECTED = null; box.classList.remove('on'); render(); });
  }

  $('list').addEventListener('click', e => { const r = e.target.closest('tr.row'); if (r) openDetail(Number(r.dataset.id)); });
  document.querySelectorAll('.seg button').forEach(b => b.addEventListener('click', () => setView(b.dataset.view)));
  ['fType', 'fWaiter', 'fFrom', 'fTo', 'fCashier', 'fPay', 'fMethod'].forEach(id => $(id).addEventListener('change', load));
  $('fClear').addEventListener('click', () => { ['fQ', 'fType', 'fWaiter', 'fCashier', 'fPay', 'fMethod'].forEach(id => { $(id).value = ''; }); load(); });
  $('fQ').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 300); });
  $('fFrom').value = today; $('fTo').value = today;
  setView(VIEW);
  setInterval(() => { if (VIEW === 'open' && !document.hidden) load(); }, 20000);   // the open list stays current
})();
