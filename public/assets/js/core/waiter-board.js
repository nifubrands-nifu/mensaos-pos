// MensaOS POS — the live "orders by waiter" board used by By Waiter, Tabs and Take-out.
// A sidebar of waiters and a 4x3 grid of that waiter's open orders, straight from the server, refreshed by itself.
// No demo data: if the server cannot be reached the screen says so and offers to try again.
//
//   WaiterBoard.start({ url, listKey, type, title(o), sub(o), noun, addLabel, onAdd, showSalesFigure })
//     url        API that lists orders by waiter, e.g. 'api/tabs/list'
//     listKey    the array each waiter holds: 'orders' or 'tabs'
//     type       'table' | 'tab' | 'take_out' (what OrderActions treats the order as)
//     title(o)   the big label on a card (table number, tab name, customer)
//     sub(o)     optional second line (HTML-safe string), e.g. the phone number
//     onAdd()    what the "+" card does (omit for no "+" card)
(function () {
  if (window.WaiterBoard) return;
  const PER_PAGE = 12, REFRESH_MS = 15000;
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const cur = () => (window.POS && window.POS.currency) || '';
  const money = v => `${cur()} ${Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`.trim();
  const mins = m => m >= 60 ? Math.floor(m / 60) + 'h ' + String(m % 60).padStart(2, '0') + 'm' : m + 'm';

  const style = document.createElement('style');
  style.textContent = `
  .order-card--held .order-card__head{background:#7C8194}
  .order-card--held .order-card__total{color:var(--ink-600)}
  .order-card.tone-gold .order-card__head{background:#FD6E88;color:#072D59}
  .order-card.tone-green .order-card__head{background:#1FA85A}
  .order-card .oc-tag{display:inline-block;margin-left:6px;padding:1px 7px;border-radius:99px;background:rgba(255,255,255,.28);font-size:10.5px;font-weight:700;letter-spacing:.03em;text-transform:uppercase}
  .order-card.tone-gold .oc-tag{background:rgba(7,45,89,.15)}
  .order-card__more{font-size:11.5px;opacity:.75;padding:2px 8px}
  .order-card__sub{padding:3px 10px;font-size:11.5px;opacity:.85}
  .order-card--blank{visibility:hidden}
  .board-banner{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 10px;padding:10px 14px;border-radius:8px;background:#FCE9C4;color:#5A3D00;font-size:13.5px;font-weight:600}
  .board-banner[hidden]{display:none}
  .board-banner button{border:0;border-radius:6px;padding:6px 12px;background:#072D59;color:#fff;font-weight:700;cursor:pointer}
  .board-note{grid-column:1/-1;padding:50px 20px;text-align:center;color:var(--ink-600,#4A5873);font-size:15px}`;
  document.head.appendChild(style);

  function start(cfg) {
    const sidebar = document.getElementById('sidebar'), grid = document.getElementById('orderGrid');
    const banner = document.createElement('div');
    banner.className = 'board-banner'; banner.hidden = true;
    grid.parentNode.insertBefore(banner, grid);
    let WAITERS = [], selId = null, page = 0, loaded = false, loading = false;

    const orderOf = o => Object.assign({}, o, { title: cfg.title(o) });
    const total = w => w.orders.reduce((s, o) => s + Number(o.total || 0), 0);
    const pages = w => Math.max(1, Math.ceil((w.orders.length + (cfg.onAdd ? 1 : 0)) / PER_PAGE));
    const current = () => WAITERS.find(w => w.id === selId) || null;

    async function load() {
      if (loading) return;
      loading = true;
      try {
        const res = await fetch(cfg.url, { headers: { Accept: 'application/json' } });
        if (res.status === 401) { window.location.href = '/'; return; }
        const d = await res.json().catch(() => null);
        if (!d || !d.ok) throw new Error((d && d.error) || 'The server could not list the orders.');
        WAITERS = d.waiters.map(w => ({ id: w.id, name: w.name, sales_figure: w.sales_figure, orders: (w[cfg.listKey] || []).map(orderOf) }));
        loaded = true; banner.hidden = true;
        if (!current()) {   // first time (or that waiter left the list): the first waiter with something open
          const first = WAITERS.find(w => w.orders.length) || WAITERS[0];
          selId = first ? first.id : null; page = 0;
        }
        // The picked order may have been paid, moved or voided since.
        const pick = window.OrderActions && OrderActions.current;
        if (pick && !WAITERS.some(w => w.orders.some(o => o.order_id === pick.order_id))) OrderActions.select(null);
        render();
      } catch (e) {
        if (loaded) { banner.hidden = false; banner.innerHTML = '<span>Could not refresh. What you see may be out of date.</span><button type="button" data-retry>Try again</button>'; }
        else { sidebar.innerHTML = ''; grid.innerHTML = `<div class="board-note">${esc(e.message === 'Failed to fetch' ? 'No connection to the server.' : e.message)}<br><br><button type="button" class="board-banner" style="display:inline-flex;border:0;cursor:pointer" data-retry>Try again</button></div>`; }
      } finally { loading = false; }
    }

    function renderSidebar() {
      let html = '';
      WAITERS.forEach(w => {
        const n = pages(w), fig = cfg.showSalesFigure ? w.sales_figure : total(w);
        html += `<div class="waiter-item ${w.id === selId && page === 0 ? 'is-selected' : ''}" data-waiter="${w.id}" data-page="0"><div class="count">${w.orders.length}</div>
          <div class="info"><div class="wname">${esc(w.name)}</div>${fig == null || (!cfg.showSalesFigure && !w.orders.length) ? '' : `<div class="wamount">${n > 1 ? '#1 · ' : ''}${cfg.showSalesFigure ? Number(fig).toLocaleString() : money(fig)}</div>`}</div></div>`;
        for (let p = 1; p < n; p++) {
          html += `<div class="tab-item ${w.id === selId && page === p ? 'is-selected' : ''}" data-waiter="${w.id}" data-page="${p}"><div class="count"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg></div><div class="info">#${p + 1}</div></div>`;
        }
      });
      sidebar.innerHTML = html || '<div class="board-note" style="padding:20px">No one is working.</div>';
    }

    function cardHTML(o) {
      const shown = o.items.filter(i => !i.is_modifier && !i.is_comment);
      const tag = o.status === 'held' ? 'On hold' : o.tone === 'gold' ? 'Bill' : o.tone === 'green' ? 'Served' : '';
      const sub = cfg.sub ? cfg.sub(o) : '';
      return `<div class="order-card order-card--${esc(o.status)}${o.tone ? ' tone-' + o.tone : ''}" data-order="${o.order_id}" data-waiter="${o.waiter_id || ''}" data-table="${esc(o.table_label || '')}" title="${esc((o.issues || []).join(' '))}">
        <div class="order-card__head"><span class="tno">${esc(o.title)}${tag ? `<span class="oc-tag">${tag}</span>` : ''}</span><span class="time">${new Date(o.opened_at.replace(' ', 'T')).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })} · ${mins(o.minutes_open)}</span></div>
        ${sub ? `<div class="order-card__sub">${sub}</div>` : ''}
        <div class="order-card__items">${shown.length ? shown.slice(0, 6).map(i => `<div class="order-card__item"><span class="qty">${i.qty}</span><span>${esc(i.name)}</span></div>`).join('') + (shown.length > 6 ? `<div class="order-card__more">+${shown.length - 6} more</div>` : '') : '<div class="order-card__more">Nothing ordered yet</div>'}</div>
        <div class="order-card__total">${money(o.total)}</div></div>`;
    }

    function renderGrid() {
      const w = current();
      if (!w) { grid.innerHTML = '<div class="board-note">No one is working right now.</div>'; return; }
      const start = page * PER_PAGE;
      const cells = w.orders.slice(start, start + PER_PAGE).map(cardHTML);
      if (cfg.onAdd && cells.length < PER_PAGE) {
        cells.push(`<button type="button" class="order-card order-card--empty" data-add aria-label="${esc(cfg.addLabel || 'New order')}" title="${esc(cfg.addLabel || 'New order')}"><span class="plus"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg></span></button>`);
      }
      if (!w.orders.length && !cfg.onAdd) { grid.innerHTML = `<div class="board-note">${esc(w.name)} has no open ${esc(cfg.noun || 'orders')}.</div>`; return; }
      while (cells.length < PER_PAGE) cells.push('<div class="order-card order-card--blank" aria-hidden="true"></div>');
      grid.innerHTML = cells.join('');
    }

    function render() {
      const w = current();
      if (w && page > pages(w) - 1) page = pages(w) - 1;
      renderSidebar(); renderGrid();
    }

    sidebar.addEventListener('click', e => { const el = e.target.closest('[data-waiter]'); if (!el) return; selId = Number(el.dataset.waiter) || el.dataset.waiter; page = Number(el.dataset.page); render(); });
    grid.addEventListener('click', e => { if (e.target.closest('[data-add]') && cfg.onAdd) cfg.onAdd(); });
    document.addEventListener('click', e => { if (e.target.closest('[data-retry]')) load(); });

    const tick = () => { if (!document.hidden && !document.querySelector('.pm-overlay')) load(); };
    setInterval(tick, REFRESH_MS);
    document.addEventListener('visibilitychange', tick);
    window.addEventListener('focus', tick);

    OrderActions.init({ reload: load });
    OrderActions.bindGrid(grid, { type: cfg.type, reload: load });
    load();
    return { reload: load };
  }

  window.WaiterBoard = { start };
})();
