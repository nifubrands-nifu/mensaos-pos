// MensaOS POS — house accounts: staff to pay, complimentary, other. Set-up, repayments, statements.
// The server decides who may do what; when someone lacks the right it asks for a manager's PIN.
(function () {
  const $ = id => document.getElementById(id);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  const cur = () => (window.POS && window.POS.currency) || '';
  const money = v => `${cur()} ${Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`.trim();
  const errText = d => d.error || (d.errors ? Object.values(d.errors)[0][0] : 'That did not work.');
  let ACCOUNTS = [], KINDS = {}, STAFF = [], MANAGED = false;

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

  async function load() {
    const d = await api('GET', 'api/house-accounts');
    if (!d.ok) { $('cards').innerHTML = `<p style="color:#fff">${esc(errText(d))}</p>`; return; }
    ACCOUNTS = d.accounts; KINDS = d.kinds || {}; STAFF = d.staff || []; MANAGED = !!d.managed;
    ['newAcct', 'allStaff'].forEach(id => { if ($(id)) $(id).style.display = MANAGED ? 'none' : ''; });
    draw();
  }

  function draw() {
    $('cards').innerHTML = ACCOUNTS.length ? ACCOUNTS.map(a => `<section class="pl-card"><div class="pl-head"><div><h2>${esc(a.name)}</h2><small>${esc(a.kind_label)}${a.staff ? ' · ' + esc(a.staff) : ''}</small></div>
        <span class="badge ${a.is_active ? 'on' : ''}">${a.is_active ? 'Active' : 'Switched off'}</span></div>
      <div class="kv"><span>${a.kind === 'complimentary' ? 'Given away' : 'Charged'}</span><b>${money(a.charged)}</b>${a.kind === 'complimentary' ? '' : `<span>Repaid</span><b>${money(a.repaid)}</b><span>Owes</span><b>${money(a.balance)}</b>`}${a.debt_limit ? `<span>Limit</span><b>${money(a.debt_limit)}</b>` : ''}</div>
      ${a.notes ? `<small>${esc(a.notes)}</small>` : ''}
      <div class="pl-row">${a.kind !== 'complimentary' && Number(a.balance) > 0 ? `<button class="pl-btn primary" data-do="repay" data-id="${a.id}">Record repayment</button>` : ''}
        <button class="pl-btn" data-do="statement" data-id="${a.id}">Statement</button>${a.external ? '<small>Set up in Back Office</small>' : `<button class="pl-btn" data-do="limit" data-id="${a.id}">Limit</button>
        <button class="pl-btn" data-do="toggle" data-id="${a.id}">${a.is_active ? 'Switch off' : 'Switch on'}</button>`}</div></section>`).join('')
      : '<p style="padding:20px;color:#fff">No house accounts yet. Create one, or create staff accounts for everyone.</p>';
  }

  const find = id => ACCOUNTS.find(a => a.id === Number(id));

  async function create() {
    const kind = await PosModal.choose({ title: 'What kind of account?', options: Object.entries(KINDS).map(([v, l]) => ({ value: v, label: l, sub: v === 'staff' ? 'Employee debt' : v === 'complimentary' ? 'Bills given away' : 'Anything else' })) });
    if (!kind) return;
    const body = { kind };
    if (kind === 'staff') {
      const have = new Set(ACCOUNTS.filter(a => a.staff_id).map(a => a.staff_id));
      const sid = await PosModal.choose({ title: 'Which employee?', empty: 'Every employee already has an account.', options: STAFF.filter(s => !have.has(s.id)).map(s => ({ value: s.id, label: s.name })) });
      if (!sid) return;
      body.staff_id = sid;
    } else {
      const name = await PosModal.text({ title: 'Account name', message: kind === 'complimentary' ? 'For example: Management, Guest of the owner, Promotion.' : 'What is this account for?', label: 'Name', maxLength: 100 });
      if (!name) return;
      body.name = name;
    }
    const d = await withPin('POST', 'api/house-accounts', body);
    if (d.ok) toast('Account created.'); else if (!d.cancelled) toast(errText(d));
    load();
  }

  async function act(what, id) {
    const a = find(id);
    if (what === 'repay') {
      const method = await PosModal.choose({ title: `Repayment from ${a.name}`, message: `Owes ${money(a.balance)}`, options: [{ value: 'payroll', label: 'Taken from wages', sub: 'No cash moves' }, { value: 'cash', label: 'Cash into the till', sub: 'Needs your open shift' }] });
      if (!method) return;
      const amount = await PosModal.number({ title: 'Amount repaid', label: 'Amount', unit: cur(), value: a.balance });
      if (amount == null || Number(amount) <= 0) return;
      const note = await PosModal.text({ title: 'Note (optional)', label: 'Note', maxLength: 250 });
      if (note == null) return;
      const d = await withPin('POST', `api/house-accounts/${a.id}/repayments`, { amount: Number(amount), method, note });
      if (d.ok) toast('Repayment recorded.'); else if (!d.cancelled) toast(errText(d));
      load();
    } else if (what === 'statement') {
      const d = await api('GET', `api/house-accounts/${a.id}`);
      if (!d.ok) return toast(errText(d));
      const rows = d.entries.map(e => `${new Date(e.at).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' })}  ${e.type === 'charge' ? '+' : '−'}${e.amount}  ${e.note || ''}${e.method ? ' (' + e.method + ')' : ''}  → ${e.balance}`);
      PosModal.alert({ title: `${a.name} — statement`, message: rows.length ? rows.slice(0, 40).join('\n') : 'No entries yet.' });
    } else if (what === 'limit') {
      const v = await PosModal.number({ title: `Limit for ${a.name}`, message: 'The most this account may owe. 0 removes the limit.', label: 'Limit', unit: cur(), value: a.debt_limit || '' });
      if (v == null) return;
      const d = await withPin('PUT', `api/house-accounts/${a.id}`, { debt_limit: Number(v) > 0 ? Number(v) : null });
      if (d.ok) toast('Saved.'); else if (!d.cancelled) toast(errText(d));
      load();
    } else if (what === 'toggle') {
      const d = await withPin('PUT', `api/house-accounts/${a.id}`, { is_active: !a.is_active });
      if (!d.ok && !d.cancelled) toast(errText(d));
      load();
    }
  }

  $('cards').addEventListener('click', e => { const b = e.target.closest('button[data-do]'); if (b) act(b.dataset.do, b.dataset.id); });
  $('newAcct').addEventListener('click', create);
  $('allStaff').addEventListener('click', async () => {
    const d = await withPin('POST', 'api/house-accounts/staff', {});
    if (d.ok) toast(d.created ? `${d.created} staff account${d.created === 1 ? '' : 's'} created.` : 'Everyone already has one.'); else if (!d.cancelled) toast(errText(d));
    load();
  });
  load();
})();
