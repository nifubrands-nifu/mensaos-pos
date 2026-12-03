// MensaOS POS — manager's announcements (shown on the sign-in screen).
(function () {
  const { esc, api, toast, when } = window.UI;
  const list = document.getElementById('ntList');
  const LEVEL = { info: ['Information', 'info'], warning: ['Warning', 'warn'], critical: ['Important', 'err'] };
  const STATE = { showing: ['Showing', 'on'], scheduled: ['Scheduled', ''], ended: ['Ended', ''] };

  async function load() {
    const d = await api('GET', 'api/notices');
    if (!d.ok) { list.innerHTML = `<div class="pl-msg bad">${esc(d.error || 'Could not load.')}</div>`; return; }
    list.innerHTML = d.notices.length ? d.notices.map(n => {
      const [lvl, lc] = LEVEL[n.level] || LEVEL.info, [st, sc] = STATE[n.state] || ['', ''];
      return `<div class="nt-row"><div><b>${esc(n.title)}</b>${n.body ? `<small>${esc(n.body)}</small>` : ''}
        <small><span class="badge ${lc}">${lvl}</span> <span class="badge ${sc}">${st}</span>${n.show_on_login ? '' : ' <span class="badge">Not on sign-in</span>'}
        ${n.starts_at ? ' from ' + esc(when(n.starts_at)) : ''}${n.ends_at ? ' until ' + esc(when(n.ends_at)) : ''}</small></div>
        <button class="pl-btn" data-remove="${n.id}" data-title="${esc(n.title)}">Remove</button></div>`;
    }).join('') : '<small>Nothing posted.</small>';
    const l = document.getElementById('ntLicense');
    l.textContent = d.license ? d.license.text + (d.license.state === 'ok' ? '' : ' — renew it soon.') : '';
  }

  document.getElementById('ntForm').addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target, body = {
      title: f.title.value.trim(), body: f.body.value.trim(), level: f.level.value, show_on_login: f.show_on_login.checked,
      starts_at: f.starts_at.value || null, ends_at: f.ends_at.value || null,
    };
    const d = await api('POST', 'api/notices', body);
    if (!d.ok) return toast(d.error || 'Not posted.');
    f.reset(); f.show_on_login.checked = true;
    toast('Posted.'); load();
  });

  list.addEventListener('click', async e => {
    const b = e.target.closest('[data-remove]'); if (!b) return;
    if (!(await PosModal.confirm({ title: 'Remove this announcement?', message: b.dataset.title, okLabel: 'Remove', danger: true }))) return;
    const d = await api('DELETE', 'api/notices/' + b.dataset.remove);
    toast(d.ok ? 'Removed.' : (d.error || 'Not removed.')); load();
  });

  load();
})();
