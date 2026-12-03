// MensaOS POS — pick tables for a booking on the real floor plan.
//   TablePicker.open({ startsAt, minutes, guests, selected: [ids], ignore: reservationId }) -> Promise<[{id, label, section, seats}] | null>
// Sections are tabs (Main hall, Terrace…); tap tables to pick them, switch section and keep picking, then OK.
// Tables already booked for that time are shown as taken and cannot be picked.
(function () {
  if (window.TablePicker) return;
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const style = document.createElement('style');
  style.textContent = `
  .tp-overlay{position:fixed;inset:0;z-index:10040;display:flex;align-items:center;justify-content:center;padding:12px;background:rgba(7,13,34,.66)}
  .tp-card{width:min(980px,100%);max-height:calc(100vh - 24px);display:flex;flex-direction:column;background:var(--cream-050,#F3F9FC);border-radius:14px;overflow:hidden;box-shadow:0 24px 60px rgba(7,13,34,.5);font-family:var(--font-body,Inter,system-ui,sans-serif);color:var(--ink-900,#0B1633)}
  .tp-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 20px;background:var(--navy-900,#072D59);color:#F3F9FC}
  .tp-head h2{margin:0;font-size:18px;font-family:var(--font-display,Georgia,serif)}
  .tp-head small{opacity:.75;font-size:12.5px}
  .tp-tabs{display:flex;gap:6px;padding:10px 14px 0;overflow-x:auto;background:#E8E6DC}
  .tp-tab{border:0;background:#D8D5C7;color:#3a3d4f;font-weight:700;font-size:14px;padding:10px 18px;border-radius:10px 10px 0 0;cursor:pointer;white-space:nowrap;touch-action:manipulation}
  .tp-tab.on{background:#fff;color:#072D59}
  .tp-tab b{display:inline-block;min-width:20px;margin-left:8px;padding:1px 6px;border-radius:99px;background:#FD6E88;color:#072D59;font-size:12px;text-align:center}
  .tp-plan{position:relative;margin:0;background:#fff;min-height:340px;flex:1 1 auto;aspect-ratio:16/8;max-height:52vh;border-top:1px solid #d9d6c8;background-image:radial-gradient(#e4e1d4 1px,transparent 1px);background-size:22px 22px}
  .tp-t{position:absolute;transform:translate(-50%,-50%);width:68px;height:68px;display:grid;place-items:center;align-content:center;border:3px solid #7C8194;background:#F4F3EC;color:#0B1633;font-weight:800;font-size:15px;cursor:pointer;touch-action:manipulation;padding:0;line-height:1.1;font-family:inherit}
  .tp-t.circle{border-radius:50%}
  .tp-t:not(.circle){border-radius:10px}
  .tp-t small{display:block;font-weight:600;font-size:10.5px;color:#4A5873}
  .tp-t.on{background:#FD6E88;border-color:#8a6f1d;color:#072D59;box-shadow:0 0 0 4px rgba(253,110,136,.35)}
  .tp-t.on small{color:#3b2f06}
  .tp-t.off{background:repeating-linear-gradient(45deg,#f1d9d5,#f1d9d5 6px,#e9c4be 6px,#e9c4be 12px);border-color:#C1443A;color:#7a2a22;cursor:not-allowed}
  .tp-t.now{background:#e5e6ea;border-color:#9aa0b3;border-style:dashed}
  .tp-empty{position:absolute;inset:0;display:grid;place-items:center;color:#7A879E;font-size:15px}
  .tp-sel{display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:12px 16px;border-top:1px solid #d9d6c8;min-height:58px;background:#fff}
  .tp-chip{display:inline-flex;align-items:center;gap:8px;padding:7px 8px 7px 12px;background:#072D59;color:#F3F9FC;border-radius:99px;font-size:13.5px;font-weight:700}
  .tp-chip button{border:0;width:22px;height:22px;border-radius:50%;background:rgba(255,255,255,.2);color:#fff;cursor:pointer;font-size:13px;line-height:1}
  .tp-none{color:#7A879E;font-size:14px}
  .tp-foot{display:flex;align-items:center;gap:10px;padding:12px 16px;background:#E8E6DC}
  .tp-foot .info{flex:1;font-size:13.5px;color:#3a3d4f}
  .tp-foot .info.warn{color:#9a5a00;font-weight:600}
  .tp-btn{border:0;border-radius:10px;padding:13px 24px;font-weight:800;font-size:15px;cursor:pointer;touch-action:manipulation;font-family:inherit}
  .tp-btn.ok{background:#072D59;color:#F3F9FC}
  .tp-btn.ok[disabled]{opacity:.4;cursor:not-allowed}
  .tp-btn.ghost{background:#fff;color:#072D59;border:1px solid #c9c6b6}
  .tp-legend{display:flex;gap:14px;font-size:12px;color:#F3F9FC;opacity:.8;align-items:center}
  .tp-legend i{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:5px;vertical-align:-1px}
  @media (max-width:640px){.tp-t{width:54px;height:54px;font-size:13px}.tp-legend{display:none}}`;
  document.head.appendChild(style);

  async function open(opts) {
    opts = opts || {};
    const picked = new Map();   // id -> table
    const q = new URLSearchParams({ starts_at: opts.startsAt });
    if (opts.minutes) q.set('duration_minutes', opts.minutes);
    if (opts.ignore) q.set('ignore', opts.ignore);
    let data;
    try {
      const res = await fetch('api/reservations/floor?' + q, { headers: { Accept: 'application/json' } });
      if (res.status === 401) { window.location.href = '/'; return null; }
      data = await res.json();
    } catch (e) { data = { ok: false }; }
    if (!data || !data.ok) { if (window.Toast) window.Toast.show((data && data.error) || 'The floor plan could not be loaded.'); return null; }
    const sections = data.sections || [];
    const byId = new Map();
    sections.forEach(s => s.tables.forEach(t => byId.set(t.id, Object.assign({ section: s.name }, t))));
    (opts.selected || []).forEach(id => { const t = byId.get(Number(id)); if (t && !t.booked) picked.set(t.id, t); });
    let active = 0;
    // Open on the first section that already holds a pick.
    const firstWithPick = sections.findIndex(s => s.tables.some(t => picked.has(t.id)));
    if (firstWithPick > 0) active = firstWithPick;

    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'tp-overlay';
      ov.innerHTML = `<div class="tp-card" role="dialog" aria-modal="true" aria-label="Choose tables">
        <div class="tp-head"><div><h2>Choose tables</h2><small>Tap tables on any section. Tap again to remove one.</small></div>
          <div class="tp-legend"><span><i style="background:#FD6E88"></i>Picked</span><span><i style="background:#e9c4be"></i>Booked</span><span><i style="background:#e5e6ea"></i>Busy now</span></div></div>
        <div class="tp-tabs" id="tpTabs"></div><div class="tp-plan" id="tpPlan"></div>
        <div class="tp-sel" id="tpSel"></div>
        <div class="tp-foot"><div class="info" id="tpInfo"></div><button type="button" class="tp-btn ghost" id="tpClear">Clear</button><button type="button" class="tp-btn ghost" id="tpCancel">Cancel</button><button type="button" class="tp-btn ok" id="tpOk">OK</button></div></div>`;
      document.body.appendChild(ov);
      const $ = id => ov.querySelector('#' + id);

      function done(v) { document.removeEventListener('keydown', onKey, true); ov.remove(); resolve(v); }
      function onKey(e) { if (e.key === 'Escape') { e.stopPropagation(); done(null); } }
      document.addEventListener('keydown', onKey, true);

      function draw() {
        $('tpTabs').innerHTML = sections.map((s, i) => {
          const n = s.tables.filter(t => picked.has(t.id)).length;
          return `<button type="button" class="tp-tab${i === active ? ' on' : ''}" data-i="${i}">${esc(s.name)}${n ? `<b>${n}</b>` : ''}</button>`;
        }).join('');
        const s = sections[active];
        $('tpPlan').innerHTML = s && s.tables.length ? s.tables.map(t => {
          const cls = ['tp-t', t.shape === 'circle' ? 'circle' : '', picked.has(t.id) ? 'on' : '', t.booked ? 'off' : '', !t.booked && t.occupied ? 'now' : ''].join(' ');
          const tip = t.booked ? `Booked: ${t.booked}` : t.occupied ? 'Has an order open right now' : `${t.seats} seats`;
          return `<button type="button" class="${cls}" style="left:${t.x}%;top:${t.y}%" data-id="${t.id}" title="${esc(tip)}" ${t.booked ? 'aria-disabled="true"' : ''} aria-pressed="${picked.has(t.id)}">${esc(t.label)}<small>${t.seats} seats</small></button>`;
        }).join('') : '<div class="tp-empty">No tables in this section.</div>';
        const list = [...picked.values()];
        $('tpSel').innerHTML = list.length ? list.map(t => `<span class="tp-chip">${esc(t.section)} ${esc(t.label)}<button type="button" data-rm="${t.id}" aria-label="Remove ${esc(t.label)}">&#x2715;</button></span>`).join('') : '<span class="tp-none">No table picked yet.</span>';
        const seats = list.reduce((n, t) => n + t.seats, 0);
        const short = opts.guests && list.length && seats < opts.guests;
        $('tpInfo').className = 'info' + (short ? ' warn' : '');
        $('tpInfo').textContent = list.length ? `${list.length} ${list.length === 1 ? 'table' : 'tables'} · ${seats} seats${opts.guests ? ` for ${opts.guests} guests` : ''}${short ? ' (not enough seats)' : ''}` : 'Pick one or more tables, or press OK to book without a table.';
        $('tpOk').textContent = list.length ? `OK (${list.length})` : 'OK';
      }
      ov.addEventListener('click', e => {
        const tab = e.target.closest('.tp-tab'); if (tab) { active = Number(tab.dataset.i); draw(); return; }
        const rm = e.target.closest('[data-rm]'); if (rm) { picked.delete(Number(rm.dataset.rm)); draw(); return; }
        const t = e.target.closest('.tp-t[data-id]');
        if (t) {
          const tb = byId.get(Number(t.dataset.id));
          if (tb.booked) { if (window.Toast) window.Toast.show(`Table ${tb.label} is already booked then (${tb.booked}).`); return; }
          if (picked.has(tb.id)) picked.delete(tb.id); else picked.set(tb.id, tb);
          draw();
        }
      });
      $('tpClear').addEventListener('click', () => { picked.clear(); draw(); });
      $('tpCancel').addEventListener('click', () => done(null));
      $('tpOk').addEventListener('click', () => done([...picked.values()].map(t => ({ id: t.id, label: t.label, section: t.section, seats: t.seats }))));
      draw();
    });
  }

  window.TablePicker = { open };
})();
