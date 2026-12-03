// My page (hours, sales figure, wages) and messages. The sales figure and wages arrive only for F_VPSD holders.
(function () {
  const { esc, api, ask, toast, when } = UI;
  const main = document.getElementById('main');
  let tab = new URLSearchParams(location.search).get('tab') === 'messages' ? 'messages' : 'personal';
  let box = 'inbox';

  document.querySelector('.page-head').insertAdjacentHTML('afterend', '<div class="tabs"><button class="tab" data-t="personal">My page</button><button class="tab" data-t="messages">Messages <span id="unread"></span></button></div>');
  document.querySelector('.tabs').addEventListener('click', e => { const b = e.target.closest('[data-t]'); if (b) { tab = b.dataset.t; show(); } });

  async function personal() {
    const d = await api('GET', 'api/me/personal');
    if (!d.ok) { main.innerHTML = `<p style="color:#fff">${esc(d.error || 'Could not load.')}</p>`; return; }
    const cs = d.currency_symbol ? d.currency_symbol + ' ' : '';
    main.innerHTML = `<section class="pl-card"><h2>${esc(d.name)}</h2><small>${esc(d.role)}</small>
      <div class="kv"><span>Hours today</span><b>${d.hours_today}</b><span>Hours this month</span><b>${d.hours_month}</b><span>Unread messages</span><b>${d.unread_messages}</b></div></section>
      ${d.sales_figure !== null ? `<section class="pl-card"><h2>Sales today</h2><div style="font-size:30px;font-weight:700">${cs}${Number(d.sales_figure).toLocaleString()}</div><small>Rounded down to the nearest 100.</small></section>` : ''}
      ${d.wages ? `<section class="pl-card"><h2>Wages</h2><div class="kv"><span>Hourly rate</span><b>${d.wages.hourly_rate !== null ? cs + d.wages.hourly_rate : 'not set'}</b><span>Earned this month so far</span><b>${d.wages.earned_month !== null ? cs + d.wages.earned_month : '—'}</b></div><small>Before deductions. Rates are set by a manager.</small></section>` : ''}`;
    unread(d.unread_messages);
  }

  const unread = n => { document.getElementById('unread').textContent = n ? `(${n})` : ''; };

  async function messages() {
    const d = await api('GET', `api/messages?box=${box}`);
    if (!d.ok) { main.innerHTML = `<p style="color:#fff">${esc(d.error || 'Could not load.')}</p>`; return; }
    unread(d.unread);
    main.innerHTML = `<section class="pl-card wide"><div class="pl-row"><button class="pl-btn primary" data-do="new">New message</button>
      <button class="pl-btn ${box === 'inbox' ? 'primary' : ''}" data-do="inbox">Inbox</button><button class="pl-btn ${box === 'sent' ? 'primary' : ''}" data-do="sent">Sent</button></div>
      ${d.messages.length ? `<table class="tbl"><tr><th></th><th>${box === 'inbox' ? 'From' : 'To'}</th><th>Message</th><th>When</th></tr>${d.messages.map(m => `
        <tr data-id="${m.id}" data-read="${m.read}" style="${box === 'inbox' && !m.read ? 'font-weight:700' : ''}"><td>${box === 'inbox' && !m.read ? '●' : ''}</td><td>${esc(box === 'inbox' ? m.from : m.to)}</td>
        <td>${m.subject ? `<b>${esc(m.subject)}</b><br>` : ''}${esc(m.body)}</td><td>${esc(when(m.created_at))}</td></tr>`).join('')}</table>` : '<small>No messages.</small>'}</section>`;
    main._recipients = d.recipients;
  }

  main.addEventListener('click', async e => {
    const b = e.target.closest('[data-do]');
    if (b) {
      if (b.dataset.do === 'inbox' || b.dataset.do === 'sent') { box = b.dataset.do; messages(); return; }
      if (b.dataset.do === 'new') {
        const v = await ask('New message', '', [
          { name: 'to', label: 'To', type: 'select', options: (main._recipients || []).map(r => [r.id, r.name]) }, { name: 'subject', label: 'Subject (optional)' }, { name: 'body', label: 'Message', type: 'textarea' }], 'Send');
        if (!v || !v.body) return;
        const r = await api('POST', 'api/messages', { to: [Number(v.to)], subject: v.subject, body: v.body });
        toast(r.ok ? 'Sent.' : (r.error || 'Not sent.'));
        if (r.ok) messages();
      }
      return;
    }
    const row = e.target.closest('tr[data-id]');
    if (row && box === 'inbox' && row.dataset.read === 'false') { await api('POST', `api/messages/${row.dataset.id}/read`, {}); messages(); }
  });

  function show() {
    document.querySelectorAll('.tab').forEach(t => t.classList.toggle('is-active', t.dataset.t === tab));
    (tab === 'messages' ? messages : personal)();
  }
  show();
  if (tab === 'messages') personal().then(() => {}); // refreshes the unread badge only
  setInterval(() => { if (tab === 'messages') messages(); }, 20000);
})();
