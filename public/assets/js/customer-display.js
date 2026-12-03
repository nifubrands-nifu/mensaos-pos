// MensaOS POS — Customer Display
// For collection, delivery and quick service orders (dine-in and tabs are never shown here).
// Default: follows the collection/delivery/quick service order the register touched last (api/display/current): welcome when there is none, the items
// and total as they are added, then the real status on the steps the Back Office set (e.g. Received, Preparing, Packaging, Ready).
// ?view=board: a wall screen listing every collection, delivery and quick service order by step (api/display/board).
// Nothing here is simulated. Open this page on the second screen in the same browser profile as the register.

(function () {
  const screens = Object.fromEntries(Array.from(document.querySelectorAll('.screen')).map(el => [el.dataset.screen, el]));
  const orderItemsEl = document.getElementById('orderItems');
  const lineSubtotal = document.getElementById('lineSubtotal');
  const lineTax = document.getElementById('lineTax');
  const lineTotal = document.getElementById('lineTotal');
  const taxRow = document.getElementById('taxRow');
  const thankYouSub = document.getElementById('thankYouSub');
  const stepper = document.getElementById('stepper');
  const staffDots = document.getElementById('staffDots');
  if (staffDots) staffDots.style.display = 'none';

  let shown = null;
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const qs = new URLSearchParams(location.search);

  function showScreen(name) {
    if (shown === name) return;
    shown = name;
    Object.values(screens).forEach(s => s.classList.remove('is-active'));
    screens[name].classList.add('is-active');
  }

  function renderOrder(o) {
    const m = v => `${o.currency_symbol} ${Number(v).toFixed(2)}`;
    document.getElementById('orderNum').textContent = '#' + o.number;
    orderItemsEl.innerHTML = o.lines.length ? o.lines.map(l => `
      <div class="order-item">
        <span class="order-item__qty">${esc(l.qty)}</span>
        <span class="order-item__name">${esc(l.name)}${l.size ? ' · ' + esc(l.size) : ''}${l.modifiers.length ? `<small style="display:block;opacity:.7">${esc(l.modifiers.join(', '))}</small>` : ''}</span>
        <span class="order-item__price">${m(l.line_total)}</span>
      </div>`).join('') + (o.adjustments || []).map(a => `
      <div class="order-item"><span class="order-item__qty"></span><span class="order-item__name">${esc(a.label)}</span><span class="order-item__price">${a.sign > 0 ? '+' : '−'}${m(a.amount)}</span></div>`).join('')
      : '<div class="order-empty">Your items will appear here as they\'re rung up.</div>';
    lineSubtotal.textContent = m(o.subtotal);
    const hasTax = o.tax != null && Number(o.tax) > 0;
    // Every tax and levy on its own line (exempt items are left out of them by the till).
    const list = document.getElementById('taxList');
    const taxes = (o.taxes || []).filter(x => Number(x.amount) > 0);
    if (list) list.innerHTML = taxes.map(x => `<div class="totals-line"><span>${esc(x.label)}</span><span>${m(x.amount)}</span></div>`).join('');
    taxRow.style.display = hasTax && !taxes.length ? '' : 'none';
    lineTax.textContent = hasTax && !taxes.length ? m(o.tax) : '';
    lineTotal.textContent = Number(o.paid) > 0 ? `${m(o.balance)} due` : m(o.total);
  }

  function renderProgress(o, p) {
    document.getElementById('pickupNum').textContent = o.number;
    const last = p.steps && p.steps.length ? p.steps[p.steps.length - 1] : null;
    const atEnd = p.finished || (last && last.state === 'current');
    thankYouSub.textContent = `Paid ${o.currency_symbol} ${Number(o.paid > 0 ? o.paid : o.total).toFixed(2)}${atEnd ? ' — your order is ready!' : (p.current_name ? ' — ' + p.current_name + '.' : ' — we will call your number when it is ready.')}`;
    stepper.innerHTML = (p.steps || []).map((s, i) => `<div class="step ${s.state === 'done' || (p.finished) ? 'is-done' : ''} ${s.state === 'current' && !p.finished && i < p.steps.length - 1 ? 'is-active' : ''} ${s.state === 'current' && i === p.steps.length - 1 ? 'is-done' : ''}"><div class="step__line"></div><div class="step__dot">${i + 1}</div><div class="step__label">${esc(s.name)}</div></div>`).join('');
  }

  function renderBoard(d) {
    const grid = document.getElementById('boardGrid');
    const kinds = [['quick', 'Quick service'], ['collection', 'Collection'], ['delivery', 'Delivery']].filter(([k]) => d.orders.some(o => o.kind === k));
    if (!kinds.length) { showScreen('welcome'); return; }
    showScreen('board');
    grid.innerHTML = kinds.map(([kind, label]) => {
      const steps = d.steps[kind] || d.steps.collection;
      const cols = steps.map((s, i) => {
        const here = d.orders.filter(o => o.kind === kind && (o.finished ? i === steps.length - 1 : o.current === s.code || (o.current == null && i === 0)));
        return `<div class="board-col ${i === steps.length - 1 ? 'is-last' : ''}"><div class="board-col__head">${esc(s.name)}</div>${here.map(o => `<span class="board-chip ${o.finished ? 'is-done' : ''}">${esc(o.number)}${o.first_name ? `<small>${esc(o.first_name)}</small>` : ''}</span>`).join('')}</div>`;
      }).join('');
      return `<div><div class="board-kind">${label}</div><div class="board-cols" style="grid-template-columns:repeat(${steps.length},1fr)">${cols}</div></div>`;
    }).join('');
  }

  async function poll() {
    try {
      if (qs.get('view') === 'board') {
        const r = await fetch('api/display/board', { headers: { Accept: 'application/json' } });
        if (r.status === 401) { window.location.href = '/'; return; }
        const b = await r.json();
        if (b.ok) renderBoard(b);
        return;
      }
      const res = await fetch('api/display/current' + (qs.get('order') ? '?order=' + encodeURIComponent(qs.get('order')) : ''), { headers: { Accept: 'application/json' } });
      if (res.status === 401) { window.location.href = '/'; return; }
      const d = await res.json();
      if (!d.ok) return;
      if (d.state === 'building') { showScreen('building'); renderOrder(d.order); }
      else if (d.state === 'progress') { showScreen('progress'); renderProgress(d.order, d.progress); }
      else showScreen('welcome');
    } catch (e) { /* keep what is on screen; the next poll retries */ }
  }

  function tickClock() {
    document.getElementById('clock').textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }
  tickClock();
  setInterval(tickClock, 15000);
  showScreen('welcome');
  poll();
  setInterval(poll, 2000);
})();
