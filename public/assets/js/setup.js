// MensaOS POS — first-run server connection setup. Two ways in: the Back Office sign-in (default Admin) or a one-time connection code.
(function () {
  const $ = id => document.getElementById(id);
  const tabs = { login: [$('tabLogin'), $('fLogin')], code: [$('tabCode'), $('fCode')] };
  function show(k) { for (const [n, [b, f]] of Object.entries(tabs)) { b.classList.toggle('on', n === k); f.hidden = n !== k; } }
  tabs.login[0].addEventListener('click', () => show('login'));
  tabs.code[0].addEventListener('click', () => show('code'));

  show('code');
  let defaultUrl = '';
  fetch('api/install/status', { headers: { Accept: 'application/json' } }).then(r => r.json()).then(s => {
    if (s && s.ok && s.activated) { window.location.replace('/'); return; }
    defaultUrl = s.default_cloud_url || '';
    if (!$('url').value) $('url').value = defaultUrl;
    
    if (s.cloud_locked) { ['url'].forEach(id => { $(id).readOnly = true; $(id).title = 'Your MensaOS address, set for this till'; }); }
  }).catch(() => {});

  // After connecting, wait here while the floor, menu, users and devices arrive, so the sign-in screen is never shown empty.
  function watch(msg) {
    const names = { users: 'Users', items: 'Menu items', tables: 'Tables', places: 'Production places', devices: 'Devices' };
    const box = document.createElement('div'); box.className = 'msg'; box.style.marginTop = '10px'; msg.after(box);
    let tries = 0;
    const tick = async () => {
      tries++;
      let p = null;
      try { p = await (await fetch('api/install/progress', { headers: { Accept: 'application/json' } })).json(); } catch (e) { /* retry */ }
      if (p && p.counts) {
        box.textContent = 'Receiving from the Back Office: ' + Object.keys(names).map(k => names[k] + ' ' + p.counts[k]).join(' · ') + (p.nothing_published ? '. The Back Office has not published anything yet.' : '');
        if (p.ready) { box.textContent += '. Ready.'; setTimeout(() => { window.location.href = '/'; }, 1000); return; }
      }
      if (tries >= 45) { box.textContent += ' It is taking longer than expected. Continue and it will finish in the background, or check the Back Office has users, a floor and a menu.'; const b = document.createElement('button'); b.type = 'button'; b.textContent = 'Continue'; b.onclick = () => { window.location.href = '/'; }; box.after(b); return; }
      setTimeout(tick, 2000);
    };
    tick();
  }

  async function send(path, body, msg, btn) {
    msg.className = 'msg'; msg.textContent = 'Connecting…'; btn.disabled = true;
    try {
      const res = await fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) });
      const d = await res.json().catch(() => ({}));
      if (d.ok) {
        const first = d.first_download && (d.first_download.pull || d.first_download);
        msg.className = 'msg good';
        msg.textContent = 'Connected to ' + (d.status && d.status.site ? d.status.site.name : 'the server') + '. ' + (first && first.ok === false ? 'The first download will finish in the background.' : 'Settings downloaded.');
        watch(msg);
        return;
      }
      msg.className = 'msg bad';
      msg.textContent = d.error || (d.errors ? Object.values(d.errors)[0][0] : d.message) || 'Could not connect.';
    } catch (e) { msg.className = 'msg bad'; msg.textContent = 'The till could not be reached.'; }
    btn.disabled = false;
  }

  $('fLogin').addEventListener('submit', e => { e.preventDefault(); send('api/install/connect', { cloud_url: $('url').value.trim(), username: $('user').value.trim(), password: $('pass').value, terminal: $('term').value.trim() || 'POS-1', site_code: $('site').value.trim() || undefined }, $('msg1'), $('go1')); });
  $('fCode').addEventListener('submit', e => { e.preventDefault(); send('api/install/activate', { cloud_url: $('url2').value.trim() || undefined, code: $('code').value.trim(), terminal: $('term2').value.trim() || 'POS-1' }, $('msg2'), $('go2')); });
})();
