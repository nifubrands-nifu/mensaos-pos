// Guest list (customers and their discount cards) and list of companies.
(function () {
  const { esc, api, ask, toast } = UI;
  const main = document.getElementById('main');
  let tab = new URLSearchParams(location.search).get('tab') === 'companies' ? 'companies' : 'guests';
  let companies = [], q = '';

  document.querySelector('.page-head').insertAdjacentHTML('afterend', '<div class="tabs"><button class="tab" data-t="guests">Guest list</button><button class="tab" data-t="companies">Companies</button></div>');
  document.querySelector('.tabs').addEventListener('click', e => { const b = e.target.closest('[data-t]'); if (b) { tab = b.dataset.t; show(); } });

  async function guests() {
    const d = await api('GET', 'api/guests' + (q ? '?q=' + encodeURIComponent(q) : ''));
    if (!d.ok) { main.innerHTML = `<p style="color:#fff">${esc(d.error || 'Could not load.')}</p>`; return; }
    companies = d.companies; main._rows = d.guests;
    main.innerHTML = `<section class="pl-card wide"><div class="pl-row"><input id="q" placeholder="Search name, phone or card" value="${esc(q)}" style="flex:1"><button class="pl-btn" data-do="find">Search</button><button class="pl-btn primary" data-do="newGuest">New guest</button></div>
      <table class="tbl"><tr><th>Name</th><th>Phone</th><th>Card</th><th>Company</th><th class="n">Discount %</th><th></th></tr>${d.guests.map(g => `
      <tr><td>${esc(g.name)}${g.is_active ? '' : ' <small>(inactive)</small>'}</td><td>${esc(g.phone || '')}</td><td>${esc(g.card_number || '')}</td><td>${esc(g.company || '')}</td><td class="n">${g.discount_percent ?? ''}</td>
      <td><button class="pl-btn" data-do="editGuest" data-id="${g.id}">Edit</button></td></tr>`).join('') || '<tr><td colspan="6">No guests found.</td></tr>'}</table></section>`;
  }

  async function guestForm(g) {
    const v = await ask(g ? 'Edit guest' : 'New guest', '', [
      { name: 'name', label: 'Name', value: g && g.name }, { name: 'phone', label: 'Phone', value: g && g.phone }, { name: 'email', label: 'Email', value: g && g.email },
      { name: 'card_number', label: 'Card number', value: g && g.card_number }, { name: 'discount_percent', label: 'Discount % (needs guest-card permission)', type: 'number', value: g && g.discount_percent },
      { name: 'company_id', label: 'Company', type: 'select', value: g && g.company_id, options: [['', '— none —']].concat(companies.map(c => [c.id, c.name])) },
      { name: 'notes', label: 'Notes', type: 'textarea', value: g && g.notes }]);
    if (!v) return;
    if (!v.name) return toast('A name is required.');
    const body = Object.assign({}, v, { company_id: v.company_id ? Number(v.company_id) : null });
    if (v.discount_percent === '') delete body.discount_percent;
    const r = g ? await api('PUT', `api/guests/${g.id}`, body) : await api('POST', 'api/guests', body);
    toast(r.ok ? 'Saved.' : (r.error || 'Not saved.'));
    if (r.ok) guests();
  }

  async function companiesTab() {
    const d = await api('GET', 'api/companies');
    if (!d.ok) { main.innerHTML = `<p style="color:#fff">${esc(d.error || 'Could not load.')}</p>`; return; }
    main._rows = d.companies;
    main.innerHTML = `<section class="pl-card wide"><div class="pl-row"><button class="pl-btn primary" data-do="newCompany">New company</button></div>
      <table class="tbl"><tr><th>Company</th><th>Contact</th><th>Phone</th><th>Email</th><th>Tax PIN</th><th class="n">Guests</th><th></th></tr>${d.companies.map(c => `
      <tr><td>${esc(c.name)}${c.is_active ? '' : ' <small>(inactive)</small>'}</td><td>${esc(c.contact_name || '')}</td><td>${esc(c.phone || '')}</td><td>${esc(c.email || '')}</td><td>${esc(c.tax_pin || '')}</td><td class="n">${c.guests}</td>
      <td><button class="pl-btn" data-do="editCompany" data-id="${c.id}">Edit</button></td></tr>`).join('') || '<tr><td colspan="7">No companies yet.</td></tr>'}</table></section>`;
  }

  async function companyForm(c) {
    const v = await ask(c ? 'Edit company' : 'New company', '', [
      { name: 'name', label: 'Company name', value: c && c.name }, { name: 'contact_name', label: 'Contact person', value: c && c.contact_name }, { name: 'phone', label: 'Phone', value: c && c.phone },
      { name: 'email', label: 'Email', value: c && c.email }, { name: 'address', label: 'Address', value: c && c.address }, { name: 'tax_pin', label: 'Tax PIN', value: c && c.tax_pin },
      { name: 'is_active', label: 'Status', type: 'select', value: c ? (c.is_active ? '1' : '0') : '1', options: [['1', 'Active'], ['0', 'Inactive']] }]);
    if (!v) return;
    if (!v.name) return toast('A name is required.');
    const body = Object.assign({}, v, { is_active: v.is_active === '1' });
    const r = c ? await api('PUT', `api/companies/${c.id}`, body) : await api('POST', 'api/companies', body);
    toast(r.ok ? 'Saved.' : (r.error || 'Not saved.'));
    if (r.ok) companiesTab();
  }

  main.addEventListener('click', e => {
    const b = e.target.closest('[data-do]');
    if (!b) return;
    const row = (main._rows || []).find(x => x.id === Number(b.dataset.id));
    switch (b.dataset.do) {
      case 'find': q = document.getElementById('q').value.trim(); guests(); break;
      case 'newGuest': guestForm(null); break;
      case 'editGuest': guestForm(row); break;
      case 'newCompany': companyForm(null); break;
      case 'editCompany': companyForm(row); break;
    }
  });
  main.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.id === 'q') { q = e.target.value.trim(); guests(); } });

  function show() {
    document.querySelectorAll('.tab').forEach(t => t.classList.toggle('is-active', t.dataset.t === tab));
    (tab === 'companies' ? companiesTab : guests)();
  }
  show();
})();
