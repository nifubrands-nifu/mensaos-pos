// MensaOS POS — Templates screen. Edit a print template, see the preview (rendered by the server with the same code that
// prints), then Save. {logo} and {qr:link} on a line of their own print a logo or a QR code at that spot; the font is set per template.
(function () {
  const tabs = document.getElementById('tabs'), main = document.getElementById('main');
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  let DATA = null, current = null, saved = null, timer = null, seq = 0;

  async function api(method, url, body) {
    const res = await fetch(url, { method, headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': key() }, body ? { 'Content-Type': 'application/json' } : {}), body: body ? JSON.stringify(body) : undefined });
    if (res.status === 401) { window.location.href = '/'; throw new Error('unauthenticated'); }
    const d = await res.json().catch(() => ({}));
    if (res.status === 403) { main.innerHTML = '<p>Only a manager can edit print templates.</p>'; throw new Error('forbidden'); }
    if (!res.ok || d.ok === false) throw new Error(d.error || ('HTTP ' + res.status));
    return d;
  }

  const tpl = () => DATA.templates.find(t => t.kind === current);
  const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

  function read() {   // the form as it is on screen
    const s = tpl().settings;
    const lines = id => document.getElementById(id).value.split('\n').map(x => x.trim()).filter(Boolean);
    const show = {};
    document.querySelectorAll('[data-sw]').forEach(c => { show[c.dataset.sw] = c.checked; });
    const qr = [...document.querySelectorAll('[data-qr]')].map(r => ({ label: r.querySelector('[data-ql]').value.trim(), url: r.querySelector('[data-qu]').value.trim() })).filter(q => q.url);
    return { preview: document.getElementById('f-preview') ? document.getElementById('f-preview').checked : undefined, qr, font: { family: document.getElementById('f-font').value, size: Number(document.getElementById('f-fsize').value) || 12, printer_font: document.getElementById('f-pfont').value }, logo: { mode: document.getElementById('f-logo').value }, title: document.getElementById('f-title').value, big_title: document.getElementById('f-big').checked, header: lines('f-header'), footer: lines('f-footer'), show: Object.assign({}, s.show, show) };
  }

  function qrHTML(qr) {
    const rows = [0, 1, 2].map(i => { const q = qr[i] || { label: '', url: '' }; return `<div data-qr class="qr-row"><input type="text" data-ql placeholder="Caption, e.g. Review us on Google" value="${esc(q.label)}" maxlength="40"><input type="text" data-qu placeholder="Link, e.g. https://g.page/r/your-restaurant/review" value="${esc(q.url)}" maxlength="200"></div>`; }).join('');
    return `<div><div class="hint" style="margin-bottom:6px;font-weight:700">QR codes (optional, up to 3)</div><div class="hint" style="margin-bottom:6px">Leave the link empty to print no QR code. The printer draws the code under the footer.</div>${rows}</div>`;
  }

  function draw() {
    tabs.innerHTML = DATA.templates.map(t => `<button class="tab ${t.kind === current ? 'on' : ''}" data-kind="${t.kind}">${esc(t.label)}</button>`).join('');
    const t = tpl(), s = t.settings;
    main.innerHTML = `<div class="form">
      <div class="logo-note">${esc(DATA.note)}</div>
      <label>Heading<input type="text" id="f-title" value="${esc(s.title)}" maxlength="60"></label>
      <label style="display:flex;flex-direction:row;align-items:center;gap:8px"><input type="checkbox" id="f-big" ${s.big_title ? 'checked' : ''} style="width:20px;height:20px"> Print the heading in large letters</label>
      <label>Lines under the heading (one per line)<textarea id="f-header">${esc(s.header.join('\n'))}</textarea></label>
      <label>Lines at the bottom (one per line)<textarea id="f-footer">${esc(s.footer.join('\n'))}</textarea></label>
      <div class="hint">You can use <code>${DATA.tokens.map(x => '{' + x + '}').join('</code> <code>')}</code> in these lines.</div>
      <div class="cmds"><div class="hint" style="font-weight:700;margin-bottom:6px">Print a picture on a line of its own</div>
        <div class="row" style="gap:8px;flex-wrap:wrap"><button type="button" class="btn" data-ins="header" data-cmd="{logo}">+ Logo under the heading</button><button type="button" class="btn" data-ins="footer" data-cmd="{qr:https://}">+ QR code at the bottom</button></div>
        <div class="hint" style="margin-top:6px"><code>{logo}</code> prints the logo. <code>{qr:https://your-link}</code> or <code>{qr:https://your-link|Scan to review}</code> prints a QR code (with a caption). A bare <code>{qr}</code> uses the first code in the list below.</div></div>
      <label>Logo source<select id="f-logo">${Object.entries(DATA.logo_modes || { stored: 'The logo stored in the printer' }).map(([k, v]) => `<option value="${k}" ${((s.logo || {}).mode || 'stored') === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
      <div class="fontbox"><div class="hint" style="font-weight:700;margin-bottom:6px">Font</div>
        <div class="row" style="gap:10px;flex-wrap:wrap">
          <label style="flex:2;min-width:150px">Font family<select id="f-font">${(DATA.fonts || ['MS Gothic']).map(f => `<option ${((s.font || {}).family || 'MS Gothic') === f ? 'selected' : ''}>${esc(f)}</option>`).join('')}</select></label>
          <label style="flex:1;min-width:90px">Size (pt)<input type="number" id="f-fsize" min="8" max="24" value="${esc((s.font || {}).size || 12)}"></label>
          <label style="flex:1;min-width:130px">Printer's own font<select id="f-pfont"><option value="A" ${((s.font || {}).printer_font || 'A') === 'A' ? 'selected' : ''}>Font A (normal)</option><option value="B" ${((s.font || {}).printer_font) === 'B' ? 'selected' : ''}>Font B (smaller)</option></select></label></div>
        <div class="hint" style="margin-top:6px">The family and size draw the on-screen copy and PDF or driver printing (default MS Gothic). A thermal printer prints with its own built-in font, A or B.</div></div>
      ${t.supports_qr ? qrHTML(s.qr || []) : ''}
      ${'preview' in s ? `<label style="display:flex;flex-direction:row;align-items:center;gap:8px"><input type="checkbox" id="f-preview" ${s.preview ? 'checked' : ''} style="width:20px;height:20px"> Also show it on the screen after it is printed (optional)</label>` : ''}
      <div><div class="hint" style="margin-bottom:6px;font-weight:700">Show on the printout</div><div class="sw">${Object.entries(t.switches).map(([k, label]) => `<label><input type="checkbox" data-sw="${k}" ${s.show[k] ? 'checked' : ''}> ${esc(label)}</label>`).join('')}</div></div>
      <div class="row"><button class="btn primary" id="save">Save template</button><button class="btn" id="reset" ${t.customised ? '' : 'disabled'}>Back to the programmed default</button><span class="msg" id="msg"></span></div>
    </div>
    <div><div class="pv-head"><span>Preview</span><span class="dirty" id="dirty" hidden>Not saved yet</span></div><div class="paper" id="paper" aria-live="polite">…</div></div>`;
    main.querySelectorAll('input,textarea').forEach(i => i.addEventListener('input', changed));
    main.querySelectorAll('select').forEach(i => i.addEventListener('change', changed));
    main.querySelectorAll('[data-ins]').forEach(b => b.addEventListener('click', () => {
      const ta = document.getElementById('f-' + b.dataset.ins); const cur = ta.value.replace(/\s+$/, '');
      ta.value = (cur ? cur + '\n' : '') + b.dataset.cmd; changed();
    }));
    main.querySelectorAll('input[type=checkbox]').forEach(i => i.addEventListener('change', changed));
    document.getElementById('save').addEventListener('click', save);
    document.getElementById('reset').addEventListener('click', reset);
    saved = JSON.stringify(read());
    preview();
  }

  function changed() {
    document.getElementById('dirty').hidden = JSON.stringify(read()) === saved;
    clearTimeout(timer);
    timer = setTimeout(preview, 250);
  }

  async function preview() {
    const mine = ++seq, paper = document.getElementById('paper'), msg = document.getElementById('msg');
    try {
      const d = await api('POST', `api/print-templates/${current}/preview`, { settings: read() });
      if (mine !== seq) return;
      paper.textContent = d.text; msg.textContent = ''; msg.className = 'msg';
      if (d.font) { paper.style.fontFamily = `'${d.font.family}', 'MS Gothic', monospace`; paper.style.fontSize = d.font.size + 'px'; }
    } catch (e) { if (mine === seq) { msg.textContent = e.message; msg.className = 'msg bad'; } }
  }

  async function save() {
    const msg = document.getElementById('msg');
    try {
      const d = await api('PUT', `api/print-templates/${current}`, { settings: read() });
      const t = tpl(); t.settings = d.settings; t.customised = true;
      if (window.DocViewer) DocViewer.resetPrefs();
      saved = JSON.stringify(read());
      document.getElementById('dirty').hidden = true; document.getElementById('reset').disabled = false;
      msg.textContent = 'Saved. New printouts use it now.'; msg.className = 'msg good';
    } catch (e) { msg.textContent = e.message; msg.className = 'msg bad'; }
  }

  async function reset() {
    if (!(await PosModal.confirm({ title: 'Back to default', message: 'Replace your changes to this template with the programmed layout?' }))) return;
    try { const d = await api('DELETE', `api/print-templates/${current}`); const t = tpl(); t.settings = d.settings; t.customised = false; draw(); toast('Back to the programmed template.'); } catch (e) { toast(e.message); }
  }

  tabs.addEventListener('click', async e => {
    const b = e.target.closest('[data-kind]'); if (!b || b.dataset.kind === current) return;
    if (JSON.stringify(read()) !== saved && !(await PosModal.confirm({ title: 'Not saved', message: 'Leave this template without saving your changes?' }))) return;
    current = b.dataset.kind; draw();
  });

  (async () => {
    try { DATA = await api('GET', 'api/print-templates'); current = DATA.templates[0].kind; draw(); } catch (e) { /* shown by api() */ }
  })();
})();
