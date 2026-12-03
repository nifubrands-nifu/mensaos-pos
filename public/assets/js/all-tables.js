// MensaOS POS — All Tables: every waiter's open tables on one live board.
// Tap a table to select it; the top bar (and the panel below) then offers Open, Pay order, Guest bill, Delete (void) and Transfer.
// Everything comes from api/tables/all_tables and refreshes by itself. The server enforces every rule and permission.

(function () {
  const CELLS_PER_ROW = 12;
  const REFRESH_MS = 15000;
  const $ = id => document.getElementById(id);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);

  let WAITERS = [], SUMMARY = null, SYMBOL = '', SELECTED = null, busy = false, loadedOnce = false, failures = 0;
  const grid = $('gridWrap'), sel = $('sel'), banner = $('banner'), summaryEl = $('summary');
  const money = v => (SYMBOL ? SYMBOL + ' ' : '') + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const mins = m => m >= 60 ? Math.floor(m / 60) + 'h ' + String(m % 60).padStart(2, '0') + 'm' : m + 'm';

  async function api(method, url, body) {
    for (let attempt = 0; attempt < 3; attempt++) {
      let res;
      try {
        res = await fetch(url, {
          method,
          headers: Object.assign({ Accept: 'application/json' }, body ? { 'Content-Type': 'application/json' } : {}, method !== 'GET' ? { 'Idempotency-Key': key() } : {}),
          body: body ? JSON.stringify(body) : undefined,
        });
      } catch (e) { await new Promise(r => setTimeout(r, 400 * (attempt + 1))); continue; }
      if (res.status === 401) { window.location.href = '/'; return { ok: false, redirected: true }; }
      const data = await res.json().catch(() => ({}));
      data.http = res.status;
      return data;
    }
    return { ok: false, error: 'The connection was lost. Nothing was changed: check the table before trying again.', offline: true };
  }

  // ------------------------------------------------------------------ loading
  async function load() {
    const d = await api('GET', 'api/tables/all_tables');
    if (d.redirected) return;
    if (!d.ok) {
      failures++;
      banner.hidden = false;
      banner.innerHTML = `<span>${loadedOnce ? 'Could not refresh. The board may be out of date.' : esc(d.error || 'The tables could not be loaded.')}</span><button type="button" id="retry">Try again</button>`;
      if (!loadedOnce) grid.innerHTML = '<div class="empty-state">No data to show yet.</div>';
      return;
    }
    failures = 0; banner.hidden = true; loadedOnce = true;
    WAITERS = d.waiters; SUMMARY = d.summary; SYMBOL = d.currency_symbol || '';
    if (SELECTED && !findOrder(SELECTED)) SELECTED = null;   // it was paid or moved since
    render();
  }

  function findOrder(id) {
    for (const w of WAITERS) for (const o of w.orders) if (o.order_id === id) return Object.assign({ waiter: w }, o);
    return null;
  }

  // ------------------------------------------------------------------ drawing
  function cellHTML(o) {
    if (!o) return '<div class="table-cell table-cell--filler" aria-hidden="true"></div>';
    const tone = o.tone ? ' tone-' + o.tone : '';
    const hint = [o.tone === 'gold' ? 'bill printed' : o.tone === 'green' ? 'all served' : o.status, mins(o.minutes_open), money(o.total)].join(' · ');
    return `<button type="button" class="table-cell table-cell--${esc(o.status)}${tone}${o.order_id === SELECTED ? ' is-selected' : ''}" data-order="${o.order_id}" aria-pressed="${o.order_id === SELECTED}" title="${esc(hint)}">
      <span class="tc-label">${esc(o.table_label)}</span><span class="tc-meta">${mins(o.minutes_open)}</span></button>`;
  }

  function summaryHTML() {
    const s = SUMMARY;
    if (!s) return '';
    const chip = (color, n, label) => n ? `<span class="chip"><i style="background:${color}"></i>${n} ${label}</span>` : '';
    return `<span class="chip"><b>${s.tables}</b> open ${s.tables === 1 ? 'table' : 'tables'}</span>
      ${chip('#C1443A', s.urgent, 'urgent')}${chip('#C98A1B', s.flagged, 'waiting long')}${chip('#D9A520', s.billed, 'bill printed')}${chip('#1FA85A', s.served, 'all served')}${chip('#7C8194', s.idle, 'nothing ordered')}
      <span class="grow">${money(s.total)} open</span>`;
  }

  function render() {
    summaryEl.innerHTML = summaryHTML();
    const rows = [];
    WAITERS.forEach((w, wi) => {
      const n = w.orders.length;
      const rowCount = Math.max(1, Math.ceil(n / CELLS_PER_ROW));
      for (let r = 0; r < rowCount; r++) {
        const slice = w.orders.slice(r * CELLS_PER_ROW, (r + 1) * CELLS_PER_ROW);
        while (slice.length < CELLS_PER_ROW) slice.push(null);
        const label = r === 0
          ? `<div class="cell-count">${n}</div><div class="cell-name"><span class="wname">${esc(w.name)}</span>${w.sales_figure == null ? '' : `<span class="wamount">${Number(w.sales_figure).toLocaleString()}</span>`}</div>`
          : `<div class="cell-count"></div><div class="cell-continue" title="Continued from ${esc(w.name)}"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg></div>`;
        rows.push(`<div class="waiter-row" data-waiter="${wi}">${label}${slice.map(cellHTML).join('')}</div>`);
      }
    });
    const any = WAITERS.some(w => w.orders.length);
    grid.innerHTML = (any ? rows.join('') : '') || '<div class="empty-state">No tables are open right now.</div>';
    if (!any) grid.innerHTML = '<div class="empty-state">No tables are open right now.</div>';
    renderSelection();
  }

  function renderSelection() {
    const o = SELECTED ? findOrder(SELECTED) : null;
    syncPick();
    if (!o) { sel.hidden = true; sel.innerHTML = ''; return; }
    const badge = o.tone === 'gold' ? '<span class="badge gold">Bill printed</span>' : o.tone === 'green' ? '<span class="badge green">All served</span>'
      : o.status === 'urgent' ? '<span class="badge red">Urgent</span>' : o.status === 'flagged' ? '<span class="badge amber">Waiting long</span>' : '';
    sel.hidden = false;
    sel.innerHTML = `<div><h2>Table ${esc(o.table_label)}${badge}</h2>
      <div class="facts"><b>${esc(o.waiter.name)}</b> · ${o.guest_count} ${o.guest_count === 1 ? 'guest' : 'guests'} · ${o.item_count} ${o.item_count === 1 ? 'item' : 'items'} · open ${mins(o.minutes_open)} · <b>${money(o.total)}</b></div></div>
      <div class="btns"><button type="button" class="primary" data-act="open">Open order</button><button type="button" class="primary" data-act="pay">Pay order</button><button type="button" class="bill" data-act="bill">Guest bill</button>
        <button type="button" data-act="transfer">Transfer</button><button type="button" data-act="void">Delete</button><button type="button" data-act="clear">Close</button></div>
      ${o.issues && o.issues.length ? `<ul class="issues">${o.issues.slice(0, 3).map(i => `<li>${esc(i)}</li>`).join('')}</ul>` : ''}`;
  }

  // ------------------------------------------------------------------ actions
  function select(id) { SELECTED = SELECTED === id ? null : id; render(); }

  // Open, Pay order, Guest bill, Delete (void) and Transfer are shared with By Waiter, Tabs and Take-out: core/order-actions.js.
  function syncPick() {
    const o = SELECTED ? findOrder(SELECTED) : null;
    OrderActions.select(o ? { order_id: o.order_id, type: 'table', label: o.table_label, total: money(o.total), waiter_id: o.waiter.id } : null);
  }

  // ------------------------------------------------------------------ wiring
  grid.addEventListener('click', e => { const c = e.target.closest('[data-order]'); if (c) select(Number(c.dataset.order)); });
  sel.addEventListener('click', e => {
    const b = e.target.closest('[data-act]'); if (!b) return;
    if (b.dataset.act === 'clear') { SELECTED = null; render(); return; }
    OrderActions.run(b.dataset.act);
  });
  OrderActions.init({ reload: load });
  banner.addEventListener('click', e => { if (e.target.id === 'retry') load(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && SELECTED && !document.querySelector('.pm-overlay')) { SELECTED = null; render(); } });

  // Keep the board current: every 15 s, and the moment the tab or window comes back.
  const tick = () => { if (!document.hidden && !busy && !document.querySelector('.pm-overlay')) load(); };
  setInterval(tick, REFRESH_MS);
  document.addEventListener('visibilitychange', tick);
  window.addEventListener('focus', tick);
  load();
})();
