// MensaOS POS — Tools. Devices, roles, print queue, fiscal queue, reader enrolments, plugin health.
// Every result shown here comes from the server: a test or a print is only "ok" when the device really answered.
(function () {
  const { esc, toast, api, ask, when } = window.UI;
  const main = document.getElementById('tlMain');
  let D = null, staff = null;

  const badge = (state, text) => `<span class="badge ${state === 'online' || state === 'ok' ? 'on' : state === 'unknown' || state === 'disabled' ? '' : state === 'warn' ? 'warn' : 'err'}">${esc(text || state)}</span>`;

  async function load() {
    const d = await api('GET', 'api/tools');
    try { const sy = await api('GET', 'api/tools/sync'); if (sy.ok) d.syncInfo = sy; } catch (e) { /* the card then says it could not be read */ }
    if (!d.ok) { main.innerHTML = `<p style="color:#fff">${esc(d.error || 'Tools could not be loaded.')}</p>`; return; }
    D = d; render();
  }

  function render() {
    main.innerHTML = [syncCard(), devicesCard(), rolesCard(), routingCard(), printCard(), fiscalCard(), readersCard(), pluginsCard()].join('');
  }

  // ---------------------------------------------------------------- sync (status + force sync)
  function syncCard() {
    const x = D.syncInfo;
    if (!x) return `<section class="pl-card"><h2>Sync</h2><p class="tl-note">The sync status could not be read.</p></section>`;
    const i = x.install, s = x.sync;
    const age = s.last_pull_at ? (Date.now() - new Date(s.last_pull_at).getTime()) / 60000 : null;
    const state = !s.configured ? ['', 'Not connected']
      : s.last_error ? ['error', 'Problem']
      : !s.last_attempt_at ? ['warn', 'Not tried yet']
      : age === null ? ['warn', 'No answer from the Back Office yet']
      : s.nothing_published ? ['warn', 'Connected, nothing published yet']
      : age < 5 ? ['on', 'Connected'] : ['warn', 'No contact for ' + Math.round(age) + ' min'];
    const why = !s.configured ? ''
      : s.last_error ? ''
      : !s.last_attempt_at ? 'This till has not tried to sync yet. Any open page syncs once a minute; press Force sync to try now.'
      : age === null ? 'The last try at ' + when(s.last_attempt_at) + ' got no answer' + (s.last_result && s.last_result.pull ? ': ' + s.last_result.pull : '.') + ' Press "Why is it not syncing?" for a check.'
      : s.nothing_published ? 'The Back Office answered, but no settings package is published for this site yet. Publish one in the Back Office (Packages) and this till fetches it within a minute.'
      : '';
    const line = (k, v) => `<div class="tl-row"><span>${k}</span><b>${v}</b></div>`;
    return `<section class="pl-card"><div class="pl-head"><h2>Sync</h2>${badge(state[0], state[1])}</div>
      ${line('Terminal', esc(i.terminal || '—'))}${line('Site', esc(i.site ? i.site.name + ' (' + i.site.code + ')' : '—'))}${line('Server', esc(i.cloud_url || '—'))}
      ${line('Settings version', s.applied_version ? 'v' + esc(s.applied_version) : '—')}${line('Last download', esc(when(s.last_pull_at) || 'never'))}${line('Last upload', esc(when(s.last_push_at) || 'never'))}${line('Waiting to send', esc(String(s.queued || 0)))}
      ${s.last_error ? `<small style="color:#B42318">${esc(s.last_error)}</small>` : ''}${why ? `<small>${esc(why)}</small>` : ''}${s.heartbeat_error ? `<small style="color:#B42318">${esc(s.heartbeat_error)}</small>` : ''}
      <div class="pl-row"><button class="pl-btn primary" data-a="force-sync" ${s.configured ? '' : 'disabled'}>Force sync</button><button class="pl-btn" data-a="sync-test">Why is it not syncing?</button><button class="pl-btn" data-a="sync-code">Connect with a sync code</button></div>
      <p class="tl-note">The till syncs by itself every minute. Force sync sends and fetches everything right now.</p></section>`;
  }

  // ---------------------------------------------------------------- devices
  function devicesCard() {
    const rows = D.devices.map(d => `<div class="tl-row"><div><b>${esc(d.name)}</b> ${badge(d.status)}
        <small>${esc(d.type_label)}${d.queue ? ' · installed printer ' + esc(d.queue) : ''}${d.host ? ' · ' + esc(d.host) + (d.port ? ':' + d.port : '') : ''}${d.serial ? ' · SN ' + esc(d.serial) : ''}${d.roles.length ? ' · ' + esc(d.roles.join(', ')) : ''}</small>
        ${d.status_message ? `<small style="color:#B42318">${esc(d.status_message)}</small>` : ''}${d.last_seen_at ? `<small>Last seen ${esc(when(d.last_seen_at))}</small>` : ''}</div>
      <div class="pl-row">${d.can_test ? `<button class="pl-btn" data-a="test" data-id="${d.id}">Test</button>` : ''}${d.can_identify ? `<button class="pl-btn" data-a="identify" data-id="${d.id}">Print test slip</button>` : ''}
        <button class="pl-btn" data-a="edit" data-id="${d.id}">Edit</button><button class="pl-btn" data-a="remove" data-id="${d.id}">Remove</button></div></div>`).join('');
    return `<section class="pl-card wide"><div class="pl-head"><h2>Devices</h2><div class="pl-row"><button class="pl-btn primary" data-a="add-printer">Add printer</button><button class="pl-btn" data-a="add">Add other device</button></div></div>
      ${rows || '<p class="tl-note">No devices yet. Add a printer by its network address, or use Find printers to scan for one.</p>'}
      <p class="tl-note">${D.system_printers.available ? 'Printers installed on the POS machine appear in the Add printer list.' : 'No printing system (CUPS) was found on the POS machine, so only network printers can be added.'} Network printers are reached over the local network, so the POS server must be on the same network as the printers.</p></section>`;
  }

  function rolesCard() {
    const rows = D.roles.map(r => {
      const opts = D.devices.filter(d => r.types.includes(d.type));
      const sys = r.types.includes('printer') ? D.system_printers.queues : [];
      return `<div class="tl-row"><div><b>${esc(r.label)}</b></div><select data-role="${r.role}"><option value="">— none —</option>
        ${opts.length ? `<optgroup label="Added printers and devices">${opts.map(d => `<option value="d:${d.id}" ${String(r.device_id) === String(d.id) ? 'selected' : ''}>${esc(d.name)}</option>`).join('')}</optgroup>` : ''}
        ${sys.length ? `<optgroup label="Installed on this machine (not added yet)">${sys.map(q => `<option value="q:${esc(q)}">${esc(q)}</option>`).join('')}</optgroup>` : ''}</select></div>`;
    }).join('');
    return `<section class="pl-card"><h2>Who does what</h2>${rows}<div class="pl-row"><button class="pl-btn" data-a="drawer">Open cash drawer</button></div><p class="tl-note">With no printer assigned, kitchen tickets stay on the kitchen screen and nothing is printed.</p></section>`;
  }


  // ---------------------------------------------------------------- production places and their printers
  function routingCard() {
    const R = D.routing;
    if (!R) return '';
    const printers = D.devices.filter(d => d.type === 'printer');
    const opt = (v, blank) => `<option value="">${esc(blank)}</option>` + printers.map(d => `<option value="${d.id}" ${String(v) === String(d.id) ? 'selected' : ''}>${esc(d.name)}</option>`).join('');
    const row = r => `<div class="tl-row" data-route="${esc(r.target)}" style="flex-wrap:wrap;gap:10px;align-items:flex-start">
        <div style="min-width:190px"><b>${esc(r.label)}</b>${r.kds_station ? '<small>Has a kitchen display station</small>' : ''}</div>
        ${r.main_is_role ? '<div><small>Main printer</small><div class="tl-note" style="margin:0">Set under “Who does what”</div></div>'
          : `<label><small>Prints on</small><select data-f="primary">${opt(r.primary, '— default kitchen printer —')}</select></label>`}
        <label><small>Backup (used only if the main one fails)</small><select data-f="backup">${opt(r.backup, '— none —')}</select></label>
        <div><small>Also print a copy on</small><div style="display:flex;gap:10px;flex-wrap:wrap">${printers.map(d => `<label style="font-weight:500"><input type="checkbox" data-f="dup" value="${d.id}" ${(r.duplicates || []).includes(d.id) ? 'checked' : ''}> ${esc(d.name)}</label>`).join('') || '<small>No printers added yet.</small>'}</div></div>
      </div>`;
    return `<section class="pl-card"><h2>Production places and printers</h2>
      <p class="tl-note">Production places (Kitchen, Bar, Barista, Bakery…) are created in the Back Office and linked to menu items there. Each item's kitchen ticket prints at its place. Choose the printer for each place, an optional backup that prints if the main printer is off, and any printers that should print a copy.</p>
      ${R.places.length ? R.places.map(row).join('') : '<p class="tl-note">No production places yet. Create them in the Back Office (Catalog &gt; Production places) and they appear here after the next sync.</p>'}
      ${row(R.kitchen)}${row(R.receipt)}</section>`;
  }

  main.addEventListener('change', async e => {
    const box = e.target.closest && e.target.closest('[data-route]');
    if (!box || !e.target.dataset.f) return;
    const g = f => box.querySelector(`[data-f="${f}"]`);
    const body = { target: box.dataset.route, primary: g('primary') ? Number(g('primary').value) || null : null, backup: Number(g('backup').value) || null,
      duplicates: [...box.querySelectorAll('[data-f="dup"]:checked')].map(c => Number(c.value)) };
    const r = await api('PUT', 'api/tools/printer-routes', body);
    toast(r.ok ? 'Saved.' : (r.error || 'Not saved.'));
    load();
  });

  // ---------------------------------------------------------------- printing
  function printCard() {
    const p = D.print, c = p.last_24h;
    const rows = p.jobs.map(j => `<div class="tl-row"><div><b>${esc(j.kind.replace('_', ' '))}</b> · order #${j.order_id} ${badge(j.status === 'failed' ? 'error' : 'warn', j.status === 'failed' ? 'failed' : 'waiting')}
        <small>${esc(when(j.created_at))} · tries ${j.attempts}</small>${j.last_error ? `<small style="color:#B42318">${esc(j.last_error)}</small>` : ''}</div>
      <button class="pl-btn" data-a="retry-print" data-id="${j.id}">Retry</button></div>`).join('');
    return `<section class="pl-card"><div class="pl-head"><h2>Printing</h2><div class="tl-sum">${badge('on', c.printed + ' printed')}${badge(c.waiting ? 'warn' : '', c.waiting + ' waiting')}${badge(c.failed ? 'error' : '', c.failed + ' failed')}</div></div>
      ${rows || '<p class="tl-note">Nothing is waiting to print.</p>'}<p class="tl-note">Counts are for the last 24 hours. A job counts as printed only after the printer accepted it.</p></section>`;
  }

  function fiscalCard() {
    const f = D.fiscal, s = f.summary || {};
    if (!f.plugin && !Object.keys(s).length) return `<section class="pl-card"><h2>Tax reporting</h2><p class="tl-note">No fiscal plugin is switched on, so sales are not being reported to a tax authority.</p></section>`;
    const rows = f.items.map(i => `<div class="tl-row"><div>${i.kind === 'credit_note' ? 'Credit note for order' : 'Order'} #${i.order_id} ${badge(i.status === 'pending' ? 'warn' : 'error', i.status === 'rejected' ? 'needs attention' : i.status)}
        <small>tries ${i.attempts}</small>${i.last_error ? `<small style="color:#B42318">${esc(i.last_error)}</small>` : ''}</div><button class="pl-btn" data-a="retry-fiscal" data-id="${i.id}">Retry</button></div>`).join('');
    return `<section class="pl-card"><div class="pl-head"><h2>Tax reporting</h2><div class="tl-sum">${badge('on', (s.submitted || 0) + ' reported')}${badge((s.pending || 0) + (s.failed || 0) ? 'warn' : '', ((s.pending || 0) + (s.failed || 0)) + ' waiting')}${badge(s.rejected ? 'error' : '', (s.rejected || 0) + ' need attention')}</div></div>
      <p class="tl-note">Plugin: ${esc(f.plugin || 'none enabled')}</p>${rows || '<p class="tl-note">Everything has been reported.</p>'}</section>`;
  }

  function readersCard() {
    return `<section class="pl-card"><div class="pl-head"><h2>Reader enrolments</h2><button class="pl-btn" data-a="staffids">Link staff to a reader</button></div>
      <p class="tl-note">A fingerprint or card reader knows people by an enrolment number. Link each person to theirs so the reader's clock-ins reach attendance. PIN attendance keeps working whether or not a reader is connected.</p></section>`;
  }

  function pluginsCard() {
    const rows = D.plugins.map(p => `<div class="tl-row"><div><b>${esc(p.name)}</b> <small>${esc(p.type)}</small>${p.health_message ? `<small style="color:#B42318">${esc(p.health_message)}</small>` : ''}</div>
      ${badge(!p.enabled ? 'disabled' : p.health === 'ok' ? 'ok' : p.health === 'unknown' ? 'unknown' : 'error', !p.enabled ? 'off' : p.health)}</div>`).join('');
    return `<section class="pl-card"><div class="pl-head"><h2>Plugins</h2><button class="pl-btn" onclick="window.location.href='plugins'">Manage</button></div>${rows || '<p class="tl-note">No plugins installed.</p>'}</section>`;
  }

  // ---------------------------------------------------------------- actions
  const dev = id => D.devices.find(d => d.id === Number(id));
  const typeOptions = () => D.types.map(t => [t.type, t.label]);

  async function deviceForm(d, forceType) {
    const v = await ask(d ? 'Edit device' : 'Add device', '', [
      { name: 'name', label: 'Name (for example Kitchen printer)', value: d && d.name },
      { name: 'type', label: 'Type', type: 'select', options: typeOptions(), value: d ? d.type : (forceType || 'printer') },
      { name: 'host', label: 'Network address (IP or name)', value: d && d.host },
      { name: 'port', label: 'Port (printers use 9100)', type: 'number', value: d ? d.port : 9100 },
      { name: 'serial', label: 'Serial number (readers are recognised by it)', value: d && d.serial },
      { name: 'paper_chars', label: 'Printer width in characters (42 for 80 mm, 32 for 58 mm)', type: 'number', value: d && d.settings.paper_chars || 42 },
      { name: 'drawer_pin', label: 'Cash drawer: connector (only if this device opens the drawer)', type: 'select', options: [['0', 'Pin 2 (most drawers)'], ['1', 'Pin 5']], value: String(d && d.settings.drawer_pin || 0) },
      { name: 'drawer_command', label: 'Cash drawer: command (try the next one if the drawer stays shut)', type: 'select', options: [['escp', 'Standard (ESC p)'], ['dle', 'Real-time (DLE DC4)'], ['escp_both', 'Both connectors']], value: d && d.settings.drawer_command || 'escp' },
      { name: 'drawer_pulse', label: 'Cash drawer: pulse length in milliseconds (120 is usual)', type: 'number', value: d && d.settings.drawer_pulse || 120 },
      { name: 'drawer_open_on', label: 'Cash drawer: open for', type: 'select', options: [['sale,refund,movement,no_sale', 'Cash sales, cash refunds, cash in/out and no-sale (recommended)'], ['sale', 'Cash sales only'], ['sale,refund', 'Cash sales and cash refunds'], ['no_sale', 'Only when someone presses Open drawer / no-sale']], value: (d && Array.isArray(d.settings.drawer_open_on)) ? d.settings.drawer_open_on.join(',') : 'sale,refund,movement,no_sale' },
      { name: 'profile', label: 'Printer profile (use "simple" if letters print as garbage)', type: 'select', options: [['default', 'Epson-compatible (default)'], ['simple', 'Simple (plain text only)'], ['SP2000', 'Star SP2000']], value: d && d.settings.profile || 'default' },
    ], 'Save');
    if (!v) return;
    const body = { name: v.name, type: v.type, host: v.host, port: v.port ? Number(v.port) : null, serial: v.serial || null, settings: { paper_chars: Number(v.paper_chars) || 42, drawer_pin: Number(v.drawer_pin) || 0, drawer_command: v.drawer_command || 'escp', drawer_pulse: Number(v.drawer_pulse) || 120, drawer_open_on: String(v.drawer_open_on || '').split(',').filter(Boolean), profile: v.profile || 'default' } };
    const r = d ? await api('PUT', 'api/tools/devices/' + d.id, body) : await api('POST', 'api/tools/devices', body);
    toast(r.ok ? 'Saved.' : (r.error || 'Not saved.'));
    load();
  }

  // One dropdown with every printer the POS can use: those installed on this machine, plus network options.
  async function addPrinter() {
    const r = await api('GET', 'api/tools/printers');
    const sp = r.ok ? r.system_printers : { queues: [], available: false, windows: false };
    const win = !!sp.windows;
    const choices = sp.queues.map(q => [q, q + (win ? ' (Windows printer on this computer)' : ' (installed on this machine)')])
      .concat(win ? [['__win', 'Windows printer: type its name…']] : [])
      .concat([['__net', 'Network printer: enter its address…'], ['__scan', 'Find network printers…']]);
    const note = !sp.available ? `<p>${win ? 'Windows printing (PowerShell) could not be reached on this computer, so installed printers are not listed. You can still type a Windows printer name.' : 'No printing system (CUPS) was found on the POS machine, so only network printers are listed.'}</p>`
      : (win && !sp.queues.length ? '<p>No more Windows printers were found. If yours is installed, choose "Windows printer: type its name".</p>' : (win ? '<p>Printers installed in Windows on this computer are listed first.</p>' : ''));
    const v = await ask('Add printer', note, [{ name: 'which', label: 'Printer', type: 'select', options: choices }], 'Next');
    if (!v) return;
    if (v.which === '__scan') { await discover(); return; }
    if (v.which === '__net') { await deviceForm(null, 'printer'); return; }
    if (v.which === '__win') {
      const w = await ask('Windows printer', '<p>Type the printer name exactly as it appears in Windows under Settings, Printers &amp; scanners (for example <b>EPSON TM-T20III Receipt</b>), or a shared printer as <b>\\\\COMPUTER\\PrinterName</b>.</p>', [{ name: 'queue', label: 'Printer name', value: '' }], 'Next');
      if (!w || !String(w.queue || '').trim()) return;
      v.which = String(w.queue).trim();
    }
    const f = await ask('Add printer', `<p>${esc(v.which)}</p>`, [
      { name: 'name', label: 'Name (for example Kitchen printer)', value: v.which },
      { name: 'paper_chars', label: 'Printer width in characters (42 for 80 mm, 32 for 58 mm)', type: 'number', value: 42 },
      { name: 'profile', label: 'Printer profile', type: 'select', options: [['default', 'Epson-compatible (default)'], ['simple', 'Simple (plain text only)'], ['SP2000', 'Star SP2000']], value: 'default' },
    ], 'Add');
    if (!f) return;
    const a = await api('POST', 'api/tools/devices', { name: f.name || v.which, type: 'printer', driver: 'cups', settings: { queue: v.which, paper_chars: Number(f.paper_chars) || 42, profile: f.profile } });
    if (a.ok) {
      const t = await api('POST', `api/tools/devices/${a.device.id}/test`);
      toast(t.ok && t.test.ok ? 'Added and ready. Print a test slip to check it, then give it a job under "Who does what".' : 'Added, but: ' + (t.ok ? t.test.message : 'it could not be checked.'));
    } else toast(a.error || 'Not added.');
    load();
  }

  async function discover() {
    const v = await ask('Find printers', '<p>Scans one local range for printers listening on port 9100. It can take up to a minute.</p>', [{ name: 'range', label: 'Range', value: '192.168.1.0/24' }], 'Scan');
    if (!v) return;
    toast('Scanning…');
    const r = await api('POST', 'api/tools/discover', { range: v.range });
    if (!r.ok) { toast(r.error || 'Scan failed.'); return; }
    if (!r.found.length) { toast('Nothing answered in that range.'); return; }
    const pick = await ask('Found', '<p>Choose one to add. Then use Print test slip to confirm which printer it is.</p>',
      [{ name: 'idx', label: 'Printer', type: 'select', options: r.found.map((f, i) => [i, `${f.host}:${f.port}${f.registered ? ' (already added)' : ''}`]) }, { name: 'name', label: 'Name', value: 'New printer' }], 'Add');
    if (!pick) return;
    const f = r.found[Number(pick.idx)];
    const a = await api('POST', 'api/tools/devices', { name: pick.name || 'New printer', type: 'printer', host: f.host, port: f.port });
    toast(a.ok ? 'Added. Now print a test slip.' : (a.error || 'Not added.'));
    load();
  }

  async function staffIds() {
    const r = await api('GET', 'api/tools/staff-ids');
    if (!r.ok) { toast(r.error || 'Could not load staff.'); return; }
    const who = await ask('Link staff to a reader', '', [{ name: 'id', label: 'Person', type: 'select', options: r.staff.map(s => [s.id, s.name + (s.device_pin ? ` (reader no. ${s.device_pin})` : '')]) },
      { name: 'pin', label: 'Reader enrolment number (leave empty to unlink)', value: '' }], 'Save');
    if (!who) return;
    const s = await api('PUT', 'api/tools/staff-ids/' + who.id, { device_pin: who.pin });
    toast(s.ok ? 'Saved.' : (s.error || 'Not saved.'));
  }

  main.addEventListener('change', async e => {
    const role = e.target.dataset && e.target.dataset.role;
    if (!role) return;
    const v = e.target.value;
    let deviceId = null;
    if (v.startsWith('d:')) deviceId = Number(v.slice(2));
    else if (v.startsWith('q:')) {
      // A printer that is installed on the POS machine but not added yet: add it, then give it the job.
      const queue = v.slice(2);
      const a = await api('POST', 'api/tools/devices', { name: queue, type: 'printer', driver: 'cups', settings: { queue, paper_chars: 42, profile: 'default' } });
      if (!a.ok) { toast(a.error || 'That printer could not be added.'); load(); return; }
      deviceId = a.device.id;
    }
    const r = await api('PUT', 'api/tools/roles/' + role, { device_id: deviceId });
    toast(r.ok ? 'Saved.' : (r.error || 'Not saved.'));
    load();
  });

  main.addEventListener('click', async e => {
    const b = e.target.closest('button[data-a]');
    if (!b) return;
    const a = b.dataset.a, id = b.dataset.id;
    b.disabled = true;
    try {
      if (a === 'add') await deviceForm(null);
      else if (a === 'add-printer') await addPrinter();
      else if (a === 'edit') await deviceForm(dev(id));
      else if (a === 'discover') await discover();
      else if (a === 'staffids') await staffIds();
      else if (a === 'test') { const r = await api('POST', `api/tools/devices/${id}/test`); toast(r.ok ? r.test.message : (r.error || 'Test failed.')); load(); }
      else if (a === 'identify') { const r = await api('POST', `api/tools/devices/${id}/identify`); toast(r.ok ? r.identify.message : (r.error || 'Failed.')); load(); }
      else if (a === 'drawer') { const r = await api('POST', 'api/tools/drawer/open'); toast(r.ok ? r.drawer.message : (r.error || 'Failed.')); }
      else if (a === 'remove') {
        if (!(await PosModal.confirm({ title: 'Remove this device?', message: 'Anything assigned to it stops using it.', okLabel: 'Remove', danger: true }))) return;
        const r = await api('DELETE', 'api/tools/devices/' + id); toast(r.ok ? 'Removed.' : (r.error || 'Not removed.')); load();
      }
      else if (a === 'force-sync') { toast('Syncing…'); const r = await api('POST', 'api/tools/sync/force'); toast(r.ok ? 'Sync finished.' : ((r.result && (r.result.pull.ok ? r.result.push.message : r.result.pull.message)) || r.error || 'Sync did not finish.')); load(); }
      else if (a === 'sync-test') { toast('Checking…'); const r = await api('POST', 'api/tools/sync/test'); await PosModal.confirm({ title: r.test && r.test.ok ? 'Sync is working' : 'Why it is not syncing', message: (r.test ? r.test.message + (r.test.detail ? ' (' + r.test.detail + ')' : '') : (r.error || 'The check could not run.')), okLabel: 'OK' }); }
      else if (a === 'sync-code') {
        const code = await PosModal.text({ title: 'Sync code', message: 'Paste the sync code from Back Office, Sites, Sync code.', label: 'Sync code', required: true, okLabel: 'Connect' });
        if (code && code.trim()) { toast('Connecting…'); const r = await api('POST', 'api/install/activate', { code: code.trim(), replace: true }); toast(r.ok ? 'Connected.' : (r.error || 'Could not connect.')); load(); }
      }
      else if (a === 'retry-print') { const r = await api('POST', `api/tools/print-jobs/${id}/retry`); toast(r.ok ? r.result.message : (r.error || 'Failed.')); load(); }
      else if (a === 'retry-fiscal') { const r = await api('POST', `api/tools/fiscal/${id}/retry`); toast(r.ok ? r.result.message : (r.error || 'Failed.')); load(); }
    } finally { b.disabled = false; }
  });

  load();
  setInterval(() => { if (!document.querySelector('.modal-overlay')) load(); }, 20000);
})();
