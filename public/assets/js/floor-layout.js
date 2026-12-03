// MensaOS POS — Floor layout editor. Positions are percentages of the floor, so every screen agrees. Changes are held here until "Save changes"
// and sent together; nothing about orders or bookings changes when a table moves.
(function () {
  const $ = id => document.getElementById(id);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  let S = null, edits = {}, sectionId = null, selected = null, busy = false;

  async function api(method, url, body) {
    const res = await fetch(url, { method, headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': key() }, body ? { 'Content-Type': 'application/json' } : {}), body: body ? JSON.stringify(body) : undefined });
    if (res.status === 401) { window.location.href = '/'; throw new Error('unauthenticated'); }
    const d = await res.json().catch(() => ({ ok: false, error: 'The server sent something unexpected.' }));
    d.http = res.status; return d;
  }
  const MAX_TABLES = 200;
  const tables = () => S.sections.flatMap(s => s.tables.map(t => Object.assign({ section_id: s.id }, t, edits[t.id] || {})));
  const find = id => tables().find(t => t.id === id);
  const dirtyCount = () => Object.keys(edits).length;

  async function load(keepEdits) {
    try {
      const d = await api('GET', 'api/floor/layout');
      if (!d.ok) { toast(d.error || 'The floor could not be loaded.'); return; }
      S = d; if (!keepEdits) edits = {};
      if (!S.sections.some(s => s.id === sectionId)) sectionId = S.sections.length ? S.sections[0].id : null;
      render();
    } catch (e) { if (e.message !== 'unauthenticated') toast('No connection to the server.'); }
  }

  async function act(method, url, body, ok) {
    if (busy) return false; busy = true;
    try {
      const d = await api(method, url, body);
      if (!d.ok) { toast(d.error || (d.errors && Object.values(d.errors)[0][0]) || 'That did not work.'); return false; }
      S = d; edits = {}; if (!S.sections.some(s => s.id === sectionId)) sectionId = S.sections.length ? S.sections[0].id : null; render(); if (ok) toast(ok); return d;
    } catch (e) { if (e.message !== 'unauthenticated') toast('No connection. Nothing was saved; try again.'); return false; }
    finally { busy = false; }
  }

  function render() {
    $('tabs').innerHTML = S.sections.map(s => `<button class="tab" role="tab" aria-selected="${s.id === sectionId}" data-sec="${s.id}">${esc(s.name)}</button>`).join('') || '<span class="muted" style="padding:8px">No sections yet. Set them up in the Back Office and they arrive on the next sync.</span>';
    renderCanvas(); renderSel(); renderSetups();
    const n = dirtyCount(); $('dirty').classList.toggle('on', n > 0); $('dn').textContent = n; $('save').disabled = !n; $('discard').disabled = !n;
  }

  function renderCanvas() {
    $('canvas').innerHTML = tables().filter(t => t.section_id === sectionId).map(t => `<div class="t ${t.shape === 'circle' ? 'circle' : ''} ${t.busy ? 'busy' : ''} ${edits[t.id] ? 'moved' : ''} ${selected === t.id ? 'sel' : ''}" tabindex="0" role="button" data-t="${t.id}"
      style="left:${t.x}%;top:${t.y}%" aria-label="Table ${esc(t.label)}, ${t.seats} seats">${esc(t.label)}<small>${t.seats}</small></div>`).join('');
  }

  function renderSel() {
    const t = selected ? find(selected) : null;
    if (!t) { $('sel').innerHTML = '<p class="muted">Select a table to see it, then drag it into place. Sections and tables are set up in the Back Office.</p>'; return; }
    $('sel').innerHTML = `<p><b>${esc(t.label)}</b> · ${t.seats} seats · ${t.shape === 'circle' ? 'round' : 'square'} · ${esc((S.sections.find(x => x.id === t.section_id) || {}).name || '')}</p><p class="muted">Sections and tables are set up in the Back Office. Here you can only move this table on the floor.</p>${t.busy ? '<p class="muted">This table has an order open.</p>' : ''}`;
  }

  function renderSetups() {
    $('setups').innerHTML = S.layouts.length ? S.layouts.map(l => `<div class="setup ${l.current ? 'cur' : ''}"><span class="nm">${esc(l.name)}</span><span><button class="b" data-apply="${l.id}">Use</button> <button class="b warn" data-delsetup="${l.id}" aria-label="Delete ${esc(l.name)}">✕</button></span></div>`).join('') : '<p class="muted">No setups saved yet.</p>';
  }

  // ----- drag (pointer events: mouse, touch and pen) -----
  let drag = null;
  $('canvas').addEventListener('pointerdown', e => {
    const el = e.target.closest('[data-t]'); if (!el) { selected = null; render(); return; }
    selected = +el.dataset.t; const r = $('canvas').getBoundingClientRect(), t = find(selected);
    drag = { id: selected, r, dx: e.clientX - (r.left + t.x / 100 * r.width), dy: e.clientY - (r.top + t.y / 100 * r.height), moved: false };
    el.setPointerCapture(e.pointerId); el.classList.add('drag'); renderSel();
  });
  $('canvas').addEventListener('pointermove', e => {
    if (!drag) return;
    const snap = $('snap').checked ? v => Math.round(v / 2.5) * 2.5 : v => v;
    const x = Math.max(0, Math.min(100, snap((e.clientX - drag.dx - drag.r.left) / drag.r.width * 100))), y = Math.max(0, Math.min(100, snap((e.clientY - drag.dy - drag.r.top) / drag.r.height * 100)));
    const el = $('canvas').querySelector(`[data-t="${drag.id}"]`); el.style.left = x + '%'; el.style.top = y + '%'; drag.x = +x.toFixed(2); drag.y = +y.toFixed(2); drag.moved = true;
  });
  const endDrag = () => {
    if (!drag) return; const d = drag; drag = null;
    if (d.moved) edits[d.id] = Object.assign({}, edits[d.id] || {}, { x: d.x, y: d.y });
    render();
  };
  $('canvas').addEventListener('pointerup', endDrag); $('canvas').addEventListener('pointercancel', endDrag);
  $('canvas').addEventListener('keydown', e => {
    const el = e.target.closest('[data-t]'); if (!el || !e.key.startsWith('Arrow')) return; e.preventDefault();
    const t = find(+el.dataset.t), step = e.shiftKey ? 5 : 1, c = v => Math.max(0, Math.min(100, +v.toFixed(2)));
    const patch = { ArrowLeft: { x: c(t.x - step) }, ArrowRight: { x: c(t.x + step) }, ArrowUp: { y: c(t.y - step) }, ArrowDown: { y: c(t.y + step) } }[e.key];
    selected = t.id; edits[t.id] = Object.assign({}, edits[t.id] || {}, patch); render(); $('canvas').querySelector(`[data-t="${t.id}"]`)?.focus();
  });

  $('tabs').addEventListener('click', e => { const b = e.target.closest('[data-sec]'); if (b) { sectionId = +b.dataset.sec; selected = null; render(); } });
  $('save').onclick = async () => {
    const changes = Object.entries(edits).map(([id, p]) => Object.assign({ id: +id }, p));
    await act('PUT', 'api/floor/layout/tables', { tables: changes }, 'Layout saved.');
  };
  $('discard').onclick = () => { edits = {}; render(); };
  $('saveSetup').onclick = async () => {
    if (dirtyCount() && !(await PosModal.confirm({ title: 'Unsaved changes', message: 'You have unsaved changes. Save them first, or they will not be part of the setup. Continue anyway?', okLabel: 'Continue' }))) return;
    const n = await PosModal.text({ title: 'Name this layout setup', message: 'For example Lunch, Evening, Wedding.', label: 'Name', required: true, okLabel: 'Save setup' }); if (n) await act('POST', 'api/floor/layout/setups', { name: n.trim() }, 'Setup saved.');
  };
  $('setups').addEventListener('click', async e => {
    const a = e.target.closest('[data-apply]'), d = e.target.closest('[data-delsetup]');
    if (a) { if (dirtyCount() && !(await PosModal.confirm({ title: 'Unsaved changes', message: 'Unsaved changes will be lost. Continue?', okLabel: 'Continue', danger: true }))) return; const r = await act('POST', `api/floor/layout/setups/${a.dataset.apply}/apply`, {}, ''); if (r) toast(`Layout applied (${r.moved} tables placed).`); }
    if (d && await PosModal.confirm({ title: 'Delete this setup?', message: 'The floor stays as it is.', okLabel: 'Delete', danger: true })) await act('DELETE', `api/floor/layout/setups/${d.dataset.delsetup}`, null, 'Setup deleted.');
  });
  window.addEventListener('beforeunload', e => { if (dirtyCount()) { e.preventDefault(); e.returnValue = ''; } });
  load();
})();
