// MensaOS POS — Payment screen: my shift, cash movements, closing, handover, refunds and the payments report.
// The server decides who may do what; a "needs permission" answer asks for a confirming PIN and retries.

(function () {
  const main = document.getElementById('tillMain');
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  const params = new URLSearchParams(location.search);
  let SHIFT = null, CASHIERS = [], CARRIED = [], TYPES = [];

  async function call(method, url, body) {
    const k = key();
    for (let attempt = 0; attempt < 3; attempt++) {
      let res;
      try {
        res = await fetch(url, {
          method,
          headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': k }, body ? { 'Content-Type': 'application/json' } : {}),
          body: body ? JSON.stringify(body) : undefined,
        });
      } catch (e) { await new Promise(r => setTimeout(r, 500 * (attempt + 1))); continue; }
      if (res.status === 401) { window.location.href = '/'; return { ok: false }; }
      const data = await res.json().catch(() => ({}));
      data.http = res.status;
      return data;
    }
    return { ok: false, error: 'The connection was lost. Check before trying again.' };
  }

  // A call that asks for a confirming PIN when the signed-in person lacks the permission.
  async function confirmed(method, url, body) {
    let r = await call(method, url, body);
    if (r.authorization_required) {
      const pin = await ask('Confirmation needed', `<p>${esc(r.error || 'Someone with permission must confirm.')}</p>`, [{ name: 'authorizer_pin', label: 'PIN', type: 'password' }]);
      if (!pin) return null;
      r = await call(method, url, Object.assign({}, body, { authorizer_pin: pin.authorizer_pin }));
    }
    return r;
  }

  function ask(title, intro, fields, okLabel) {
    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'modal-overlay';
      ov.innerHTML = `<form class="modal-card"><h3>${esc(title)}</h3>${intro || ''}
        ${fields.map(f => f.type === 'select'
          ? `<label>${esc(f.label)}<select name="${f.name}">${f.options.map(o => `<option value="${esc(o[0])}">${esc(o[1])}</option>`).join('')}</select></label>`
          : `<label>${esc(f.label)}<input name="${f.name}" type="${f.type || 'text'}" ${f.type === 'number' ? 'step="0.01" min="0"' : ''} autocomplete="off" ${f.value != null ? `value="${esc(f.value)}"` : ''}></label>`).join('')}
        <div class="pl-row"><button class="pl-btn primary" type="submit">${esc(okLabel || 'Confirm')}</button><button class="pl-btn" type="button" data-x>Cancel</button></div></form>`;
      document.body.appendChild(ov);
      const done = v => { ov.remove(); resolve(v); };
      ov.querySelector('[data-x]').addEventListener('click', () => done(null));
      ov.querySelector('form').addEventListener('submit', e => {
        e.preventDefault();
        const out = {};
        new FormData(e.target).forEach((v, k) => { out[k] = String(v).trim(); });
        done(out);
      });
      const first = ov.querySelector('input,select'); if (first) first.focus();
    });
  }

  const money = v => Number(v).toFixed(2);
  const when = iso => iso ? new Date(iso).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' }) : '';

  function carriedHTML() {
    return CARRIED.length ? `<small><b>Carried over from an earlier shift (${CARRIED.length}):</b> ${CARRIED.map(o => esc(o.label) + (o.waiter ? ' (' + esc(o.waiter) + ')' : '')).join(', ')}</small>` : '';
  }

  // Lists the open orders that block closing, with the server for each, and lets the cashier carry them over or settle them to staff accounts.
  // Resolves true when nothing is left pending, false if the cashier gave up.
  async function clearPending(pending) {
    while (pending.length) {
      const choice = await new Promise(resolve => {
        const ov = document.createElement('div');
        ov.className = 'modal-overlay';
        ov.innerHTML = `<div class="modal-card wide"><h3>${pending.length} open order${pending.length === 1 ? '' : 's'} to deal with</h3>
          <p>No order can be left open when the till closes. Carry each to the next shift (needs the right, or a PIN), or settle it to the server's <b>Staff to pay</b> account as employee debt.</p>
          <div class="pend"><table class="tbl"><tr><th>Where</th><th>Server</th><th>Status</th><th class="n">Balance</th><th></th></tr>${pending.map(o => `<tr><td>#${o.order_id} ${esc(o.label)}${o.unsent ? '<br><small>has unsent items</small>' : ''}</td><td>${esc(o.waiter || '')}</td><td>${esc(o.status.replace('_', ' '))}</td><td class="n">${money(o.balance)}</td>
            <td><button class="pl-btn sm" data-a="carry" data-id="${o.order_id}">Carry over</button> <button class="pl-btn sm" data-a="staff" data-id="${o.order_id}" ${o.has_staff_account ? '' : 'title="No staff account yet"'}>Staff to pay</button></td></tr>`).join('')}</table></div>
          <div class="pl-row"><button class="pl-btn primary" data-all="carry">Carry all over</button><button class="pl-btn primary" data-all="staff">All to staff accounts</button><button class="pl-btn" data-x>Cancel</button></div></div>`;
        document.body.appendChild(ov);
        const done = v => { ov.remove(); resolve(v); };
        ov.addEventListener('click', e => {
          const b = e.target.closest('button');
          if (!b) return;
          if (b.hasAttribute('data-x')) done(null);
          else if (b.dataset.all) done(pending.map(o => ({ order_id: o.order_id, action: b.dataset.all })));
          else if (b.dataset.a) done([{ order_id: Number(b.dataset.id), action: b.dataset.a }]);
        });
      });
      if (!choice) return false;
      const r = await confirmed('POST', 'api/till/resolve-orders', { orders: choice });
      if (!r) return false;
      if (!r.ok) { toast(r.error || 'Not done.'); return false; }
      const failed = (r.results || []).filter(x => !x.ok);
      if (failed.length) await ask('Some orders were not dealt with', `<p>${failed.map(f => `#${f.order_id} ${esc(f.label)}${f.waiter ? ' (' + esc(f.waiter) + ')' : ''}: ${esc(f.error || 'failed')}`).join('<br>')}</p>`, [], 'OK');
      pending = r.pending || [];
    }
    return true;
  }

  /** Asks for the count again and again until the till closes: a miss gets a warning (never the amount it was out by) and up to two more tries. */
  async function countLoop(url, extra, title, okLabel) {
    let intro = '<p>Count the cash in the drawer and enter the total.</p>';
    for (let i = 0; i < 3; i++) {
      const v = await ask(title, intro, [{ name: 'counted_cash', label: 'Cash counted', type: 'number' }, { name: 'note', label: 'Note (optional)' }], okLabel);
      if (!v) return null;
      const r = await confirmed('POST', url, Object.assign({}, extra, v));
      if (!r) return null;
      if (!r.ok) return { error: r.code === 'OPEN_ORDERS' ? 'OPEN_ORDERS' : (r.error || 'The till was not closed.'), pending: r.pending };
      if (!r.recount) return r;
      intro = `<div class="pl-msg bad"><b>That does not match.</b> ${esc(r.message || 'Count again.')}</div>`;
    }
    return { error: 'Could not finish the count.' };
  }

  function closedHTML(s) {
    const rows = (s.counts || []).map(c => `<tr><td>Entry ${c.attempt}</td><td class="n">${money(c.amount)}</td></tr>`).join('');
    const v = Number(s.variance);
    const verdict = s.count_result === 'exact' ? 'Exact. No difference.' : (s.count_result === 'short' ? `Shortage of ${money(Math.abs(v))}. It has been put on your staff account.` : `Surplus of ${money(v)}. It is held as money to be accounted for.`);
    return `<table class="tbl"><tr><th>Count</th><th class="n">Entered</th></tr>${rows}</table><p><b>${verdict}</b></p><p><small>The Z report shows every entry.</small></p>`;
  }

  function shiftCard() {
    const s = SHIFT;
    if (!s) {
      return `<section class="pl-card"><h2>My till</h2><small>No shift is open. You can still take orders and send them to the kitchen, but payments need an open shift. Open one with your opening amount, if any.</small>
        <div class="pl-row"><button class="pl-btn primary" data-do="open">Open shift</button></div>${carriedHTML()}</section>`;
    }
    return `<section class="pl-card"><div class="pl-head"><div><h2>My till</h2><small>${esc(s.cashier)} · since ${esc(when(s.opened_at))}</small></div><span class="badge on">Open</span></div>
      <div class="kv">
        <span>Opening amount${s.open_note ? '<br><small>' + esc(s.open_note) + '</small>' : ''}</span><b>${money(s.opening_float)}</b>
        <span>Cash sales</span><b>${money(s.cash_sales)}</b>
        <span>Deposits</span><b>+ ${money(s.deposits)}</b>
        <span>Withdrawals</span><b>− ${money(s.withdrawals)}</b>
        <span>Cash refunds</span><b>− ${money(s.cash_refunds)}</b>
        ${s.expected_cash === null || s.expected_cash === undefined ? '' : `<span class="sep"></span>
        <span><b style="font-family:inherit">Cash that should be in the till</b></span><b>${money(s.expected_cash)}</b>`}
        <span class="sep"></span>
        <span>All sales (${s.sales_count})</span><b>${money(s.sales_total)}</b>
        ${s.by_method.map(m => `<span>&nbsp;&nbsp;${esc(m.label)} (${m.count})</span><b>${money(m.amount)}</b>`).join('')}
        <span>Refunds</span><b>${money(s.refunds_total)}</b>
        <span>No-sale openings</span><b>${s.no_sales}</b>
      </div>
      <div class="pl-row">
        <button class="pl-btn" data-do="deposit">Deposit</button><button class="pl-btn" data-do="withdrawal">Withdraw</button><button class="pl-btn" data-do="no_sale">No sale</button>
        <button class="pl-btn primary" data-do="close">Close till</button><button class="pl-btn" data-do="handover">Change cashier</button>
      </div>
      ${carriedHTML()}
      ${s.movements.length ? `<table class="tbl"><tr><th>Time</th><th>Type</th><th class="n">Amount</th><th>Reason</th></tr>${s.movements.map(m => `<tr><td>${esc(when(m.at))}</td><td>${esc(m.type_name || m.type.replace('_', ' '))}${m.reference ? '<br><small>' + esc(m.reference) + '</small>' : ''}</td><td class="n">${m.type === 'no_sale' ? '' : money(m.amount)}</td><td>${esc(m.reason || '')}</td></tr>`).join('')}</table>` : ''}
    </section>`;
  }

  function refundCard() {
    return `<section class="pl-card" id="refundCard"><h2>Refund a closed sale</h2><small>Enter the order number. Cash is handed back from the till. Other methods are recorded as refunded manually unless their plugin can refund by itself.</small>
      <div class="pl-row"><input id="refundOrder" type="number" min="1" placeholder="Order number" style="flex:1"><button class="pl-btn primary" data-do="lookup">Find</button></div>
      <div id="refundOut"></div></section>`;
  }

  function reportCard() {
    const today = new Date().toISOString().slice(0, 10);
    return `<section class="pl-card" id="reportCard"><h2>Payments report</h2>
      <div class="pl-row"><input id="repFrom" type="date" value="${today}"><input id="repTo" type="date" value="${today}"><button class="pl-btn primary" data-do="report">Show</button></div>
      <div id="reportOut"><small>Choose a period and press Show.</small></div></section>`;
  }

  function render() {
    main.innerHTML = shiftCard() + refundCard() + reportCard();
  }

  async function load() {
    const d = await call('GET', 'api/till');
    if (!d.ok) { main.innerHTML = `<p style="color:#fff">${esc(d.error || 'The till could not be loaded.')}</p>`; return; }
    SHIFT = d.shift; CASHIERS = d.cashiers || []; CARRIED = d.carried || []; TYPES = d.movement_types || [];
    render();
    const want = params.get('do');
    if (want) { params.delete('do'); history.replaceState(null, '', location.pathname); act(want); }
    const ord = params.get('order');
    if (ord && /^\d+$/.test(ord)) {   // arrived from Closed orders: look the order up straight away
      params.delete('order'); history.replaceState(null, '', location.pathname);
      const box = document.getElementById('refundOrder');
      if (box) { box.value = ord; act('lookup'); document.getElementById('refundCard')?.scrollIntoView(); }
    }
  }

  function reportHTML(r) {
    const rows = (list, name) => `<table class="tbl"><tr><th>${name}</th><th class="n">Count</th><th class="n">Sales</th><th class="n">Refunds</th><th class="n">Net</th></tr>${list.map(x => `<tr><td>${esc(x.label || x.name)}</td><td class="n">${x.count}</td><td class="n">${money(x.sales)}</td><td class="n">${money(x.refunds)}</td><td class="n">${money(x.net)}</td></tr>`).join('') || '<tr><td colspan="5">Nothing in this period.</td></tr>'}</table>`;
    return `<div class="kv"><span>Sales (${r.payment_count})</span><b>${r.currency} ${money(r.sales)}</b><span>Refunds (${r.refund_count})</span><b>${money(r.refunds)}</b><span><b style="font-family:inherit">Net</b></span><b>${money(r.net)}</b>
      <span>Failed payments</span><b>${r.failed_count}</b><span>Manual refunds to check</span><b>${r.manual_refunds}</b><span>Till variance (${r.shifts_closed} closed)</span><b>${money(r.till_variance)}</b></div>
      ${rows(r.by_method, 'Method')}${rows(r.by_cashier, 'Cashier')}`;
  }

  async function act(what) {
    switch (what) {
      case 'deposit':
      case 'withdrawal': {
        const dir = what === 'deposit' ? 'in' : 'out';
        const kinds = (TYPES || []).filter(t => t.direction === dir);
        const fields = [];
        if (kinds.length) fields.push({ name: 'movement_type', label: 'What is it for?', type: 'select', options: kinds.map(t => [t.code, t.name + (t.requires_approval ? ' (manager approves)' : '')]) });
        fields.push({ name: 'amount', label: 'Amount', type: 'number' }, { name: 'reason', label: what === 'deposit' && !kinds.length ? 'Note (optional)' : 'Reason' });
        if (kinds.some(t => t.requires_reference)) fields.push({ name: 'reference', label: 'Reference (needed for some types)' });
        const v = await ask(what === 'deposit' ? 'Deposit cash' : 'Withdraw cash', '', fields, 'Save');
        if (!v) return;
        const r = await confirmed('POST', `api/till/${what}`, v);
        if (!r) return;
        if (!r.ok) return toast(r.error || 'Not saved.');
        SHIFT = r.shift; render(); toast('Saved.'); break;
      }
      case 'no_sale': {
        const v = await ask('Open the drawer without a sale', '', [{ name: 'reason', label: 'Reason' }], 'Log it');
        if (!v) return;
        const r = await confirmed('POST', 'api/till/no_sale', v);
        if (!r) return;
        if (!r.ok) return toast(r.error || 'Not saved.');
        SHIFT = r.shift; render(); toast('Logged. Open the drawer now.'); break;
      }
      case 'open': {
        const s = await ShiftOpen.open();
        if (s) { if (!s.already) toast('Shift open.'); load(); }
        break;
      }
      case 'close': {
        const chk = await call('GET', 'api/till/close-check');
        if (chk.ok && chk.pending && chk.pending.length) { if (!(await clearPending(chk.pending))) return; }
        // A blind count: the till never says what it should hold. A count that does not match is refused (up to three entries in all).
        const res = await countLoop('api/till/close', {}, 'Close till', 'Close till');
        if (!res) return;
        if (res.error === 'OPEN_ORDERS') { if (await clearPending(res.pending || [])) return act('close'); return; }
        if (res.error) return toast(res.error);
        await ask('Till closed', closedHTML(res.shift), [], 'Done');
        load(); break;
      }
      case 'handover': {
        if (!CASHIERS.length) return toast('No other clocked-in cashier to hand the till to.');
        const v = await ask('Change cashier', '<p>Count the drawer. The new cashier starts with that amount.</p>', [
          { name: 'to_staff_id', label: 'New cashier', type: 'select', options: CASHIERS.map(c => [c.id, c.name]) }], 'Next');
        if (!v) return;
        const res = await countLoop('api/till/handover', { to_staff_id: Number(v.to_staff_id) }, 'Change cashier', 'Hand over');
        if (!res) return;
        if (res.error === 'OPEN_ORDERS') { if (await clearPending(res.pending || [])) return act('handover'); return; }
        if (res.error) return toast(res.error);
        await ask('Till handed over', closedHTML(res.shift), [], 'Done');
        load(); break;
      }
      case 'lookup': {
        const id = document.getElementById('refundOrder').value;
        const out = document.getElementById('refundOut');
        if (!id) return;
        const d = await call('GET', `api/refunds/order/${encodeURIComponent(id)}`);
        if (!d.ok) { out.innerHTML = `<div class="pl-msg bad">${esc(d.error || 'Order not found.')}</div>`; return; }
        if (d.order.status !== 'closed') { out.innerHTML = '<div class="pl-msg bad">That order is not closed. Refunds are for closed sales.</div>'; return; }
        out.innerHTML = d.payments.length ? `<table class="tbl"><tr><th>Method</th><th class="n">Paid</th><th class="n">Refunded</th><th></th></tr>${d.payments.map(p => `<tr><td>${esc(p.label)}${p.payer ? '<br><small>' + esc(p.payer) + '</small>' : ''}</td><td class="n">${money(p.amount)}</td><td class="n">${money(p.refunded)}</td>
          <td>${Number(p.refundable) > 0 ? `<button class="pl-btn" data-do="refund" data-id="${p.id}" data-max="${p.refundable}" data-label="${esc(p.label)}">Refund</button>` : ''}</td></tr>`).join('')}</table>` : '<small>No payments were recorded on that order.</small>';
        break;
      }
      case 'report': {
        const out = document.getElementById('reportOut');
        const d = await call('GET', `api/reports/payments?from=${document.getElementById('repFrom').value}&to=${document.getElementById('repTo').value}`);
        out.innerHTML = d.ok ? reportHTML(d.report) : `<div class="pl-msg bad">${esc(d.error || 'The report could not be loaded.')}</div>`;
        break;
      }
    }
  }

  async function refund(btn) {
    const v = await ask(`Refund ${btn.dataset.label}`, `<p>At most ${money(btn.dataset.max)} can be refunded on this payment.</p>`, [
      { name: 'amount', label: 'Amount', type: 'number', value: btn.dataset.max }, { name: 'reason', label: 'Reason' },
      { name: 'manual', label: 'Already paid back outside the POS?', type: 'select', options: [['0', 'No — let the POS do it (cash, or a plugin that can)'], ['1', 'Yes — record it as refunded manually']] }], 'Refund');
    if (!v) return;
    const r = await confirmed('POST', 'api/refunds', { payment_id: Number(btn.dataset.id), amount: v.amount, reason: v.reason, manual: v.manual === '1' });
    if (!r) return;
    if (!r.ok) return toast(r.error || 'The refund did not go through.');
    toast(r.refund.manual ? 'Recorded as refunded manually.' : 'Refunded.');
    const find = document.querySelector('[data-do="lookup"]'); find && find.click();
    const d = await call('GET', 'api/till'); if (d.ok) { SHIFT = d.shift; document.querySelector('.pl-card').outerHTML = shiftCard(); }
  }

  main.addEventListener('click', e => {
    const b = e.target.closest('button[data-do]');
    if (!b) return;
    if (b.dataset.do === 'refund') refund(b); else act(b.dataset.do);
  });

  load();
})();
