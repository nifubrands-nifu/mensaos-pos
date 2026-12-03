// MensaOS POS — company credit accounts: request, approve, suspend, record payments, statement.
// The server decides who may do what; when someone lacks the right it asks for a manager's PIN.
(function () {
  const $ = id => document.getElementById(id);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  const cur = () => (window.POS && window.POS.currency) || '';
  const money = v => `${cur()} ${Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`.trim();
  const errText = d => d.error || (d.errors ? Object.values(d.errors)[0][0] : 'That did not work.');
  let COMPANIES = [], METHODS = {};

  async function api(method, url, body) {
    const res = await fetch(url, { method, headers: Object.assign({ Accept: 'application/json' }, body ? { 'Content-Type': 'application/json' } : {}, method !== 'GET' ? { 'Idempotency-Key': key() } : {}), body: body ? JSON.stringify(body) : undefined });
    if (res.status === 401) { window.location.href = '/'; return { ok: false }; }
    const d = await res.json().catch(() => ({})); d.http = res.status; return d;
  }
  async function withPin(method, url, body) {
    let d = await api(method, url, body);
    if (d.authorization_required) {
      const pin = await PosModal.pin({ message: d.error || 'Someone with permission must confirm. Enter their PIN.' });
      if (!pin) return { ok: false, cancelled: true };
      d = await api(method, url, Object.assign({}, body, { authorizer_pin: pin }));
    }
    return d;
  }

  const BADGE = { pending: ['warn', 'Waiting for approval'], approved: ['on', 'Approved'], suspended: ['err', 'Suspended'] };

  async function load() {
    const d = await api('GET', 'api/credit/accounts');
    if (!d.ok) { $('cards').innerHTML = `<p>${esc(errText(d))}</p>`; return; }
    COMPANIES = d.companies; METHODS = d.methods || {};
    draw();
  }

  function draw() {
    $('cards').innerHTML = COMPANIES.length ? COMPANIES.map(c => {
      const a = c.account, b = a ? BADGE[a.status] : null;
      return `<section class="pl-card"><div class="pl-head"><div><h2>${esc(c.name)}</h2><small>${esc([c.contact, c.phone].filter(Boolean).join(' · ') || 'No contact on file')}</small></div>
        ${b ? `<span class="badge ${b[0]}">${b[1]}</span>` : '<span class="badge">No account</span>'}</div>
        ${a ? `<div class="kv"><span>Owes</span><b>${money(a.balance)}</b><span>Limit</span><b>${money(a.credit_limit)}</b><span>Available</span><b>${money(a.available)}</b><span>Terms</span><b>${a.terms_days} days</b></div>` : '<small>This company cannot be billed on account yet.</small>'}
        <div class="pl-row">${!a ? `<button class="pl-btn primary" data-do="request" data-c="${c.company_id}">Request account</button>` : ''}
        ${a && a.status !== 'approved' ? `<button class="pl-btn primary" data-do="approve" data-c="${c.company_id}">${a.status === 'pending' ? 'Approve…' : 'Reinstate…'}</button>` : ''}
        ${a && a.status === 'approved' ? `<button class="pl-btn" data-do="limit" data-c="${c.company_id}">Change limit</button><button class="pl-btn" data-do="suspend" data-c="${c.company_id}">Suspend</button>` : ''}
        ${a && Number(a.balance) > 0 ? `<button class="pl-btn primary" data-do="pay" data-c="${c.company_id}">Receive payment</button>` : ''}
        ${a ? `<button class="pl-btn" data-do="statement" data-c="${c.company_id}">Statement</button>` : ''}</div></section>`;
    }).join('') : '<p style="padding:20px">There are no companies yet. Add them under Guests → List of companies.</p>';
  }

  async function approve(c, reinstate) {
    const a = c.account;
    const limit = await PosModal.number({ title: `Credit limit for ${c.name}`, message: 'The most this company may owe at one time.', label: 'Limit', unit: cur(), value: Number(a.credit_limit) > 0 ? a.credit_limit : '', okLabel: 'Next' });
    if (limit == null || Number(limit) <= 0) return;
    const terms = await PosModal.number({ title: 'Payment terms', message: 'Days the company has to pay.', label: 'Days', decimals: 0, value: a.terms_days, okLabel: 'Approve' });
    if (terms == null) return;
    const d = await withPin('POST', `api/credit/accounts/${a.id}/approve`, { credit_limit: Number(limit), terms_days: Number(terms) || 30 });
    if (d.ok) toast(`${c.name} account approved.`); else if (!d.cancelled) toast(errText(d));
    load();
  }

  $('cards').addEventListener('click', async e => {
    const b = e.target.closest('[data-do]'); if (!b) return;
    const c = COMPANIES.find(x => x.company_id === Number(b.dataset.c)), a = c.account, what = b.dataset.do;
    if (what === 'request') {
      const limit = await PosModal.number({ title: `Credit account for ${c.name}`, message: 'How much credit are they asking for? A manager sets the final limit.', label: 'Requested limit', unit: cur(), okLabel: 'Request' });
      if (limit == null) return;
      const notes = await PosModal.text({ title: 'Why is it needed?', label: 'Notes (optional)', okLabel: 'Send request', maxLength: 250, placeholder: 'e.g. Monthly events, contract signed' });
      if (notes === null) return;
      const d = await api('POST', 'api/credit/accounts', { company_id: c.company_id, requested_limit: Number(limit) || 0, notes });
      toast(d.ok ? 'Requested. A manager must approve it before it can be used.' : errText(d)); load();
    } else if (what === 'approve' || what === 'limit') approve(c);
    else if (what === 'suspend') {
      if (!(await PosModal.confirm({ title: `Suspend ${c.name}?`, message: 'No more bills can be put on this account until it is reinstated.', okLabel: 'Suspend' }))) return;
      const d = await withPin('POST', `api/credit/accounts/${a.id}/suspend`, { reason: 'Suspended from the credit accounts page' });
      if (d.ok) toast('Account suspended.'); else if (!d.cancelled) toast(errText(d)); load();
    } else if (what === 'pay') {
      const amount = await PosModal.number({ title: `Payment from ${c.name}`, message: `They owe ${money(a.balance)}.`, label: 'Amount received', unit: cur(), value: a.balance, okLabel: 'Next' });
      if (amount == null || Number(amount) <= 0) return;
      const method = await PosModal.choose({ title: 'How did they pay?', options: Object.entries(METHODS).map(([value, label]) => ({ value, label })) });
      if (method == null) return;
      let reference = '';
      if (method !== 'cash') { reference = await PosModal.text({ title: 'Payment reference', label: 'Transaction or cheque number', required: true, okLabel: 'Record payment', maxLength: 100 }); if (!reference) return; }
      const d = await withPin('POST', `api/credit/accounts/${a.id}/payments`, { amount: Number(amount), method, reference });
      if (d.ok) toast('Payment recorded.'); else if (!d.cancelled) toast(errText(d)); load();
    } else if (what === 'statement') {
      const d = await api('GET', `api/credit/accounts/${a.id}`);
      if (!d.ok) return toast(errText(d));
      const rows = d.entries.map(x => `${new Date(x.at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}  ${x.type === 'charge' ? 'Bill' + (x.order_id ? ' #' + x.order_id : '') : 'Paid' + (x.method ? ' (' + (METHODS[x.method] || x.method) + ')' : '')}  ${x.type === 'charge' ? '+' : '−'}${x.amount}  → ${x.balance}`);
      await PosModal.alert({ title: `${c.name}: statement`, message: rows.length ? rows.slice(0, 30).join('\n') : 'Nothing has been put on this account yet.', okLabel: 'Close' });
    }
  });

  load();
})();
