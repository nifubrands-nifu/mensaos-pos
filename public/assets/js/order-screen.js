// MensaOS POS — Order Screen behaviour
// The menu, prices and out-of-stock flags come from api/catalog/menu. The
// live ticket (STATE.items) should be the same order_items rows the
// backend already models (see api/orders/_helpers) — this file
// currently manages that state entirely client-side as a demo.

(function () {

  // ---------------------------------------------------------------
  // Menu catalog — enriched with what order-taking actually needs:
  // price, course, allergens, and (for a couple of items, matching
  // the reference docs) modifier groups / sizes / nutrition detail.
  // ---------------------------------------------------------------
  const ICONS = {
    pizza: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2 2 19h20L12 2Z"/><circle cx="12" cy="12" r="1"/><circle cx="9" cy="15" r="1"/><circle cx="15" cy="15" r="1"/></svg>',
    meat: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5 3 20"/><path d="M16 4c3 0 5 2 5 5 0 5-4 6-7 9-2.5 2.5-5 1-6.5-.5S6 13.5 8.5 11c3-3 4-7 7.5-7Z"/></svg>',
    cookie: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><circle cx="9" cy="10" r="1" fill="currentColor"/><circle cx="14" cy="9" r="1" fill="currentColor"/><circle cx="12" cy="14" r="1" fill="currentColor"/><circle cx="15.5" cy="13.5" r="1" fill="currentColor"/></svg>',
    cake: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21v-6a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4v6"/><path d="M3 21h18"/><path d="M12 11V6M9 6a1.5 1.5 0 0 1 0-3 1.5 1.5 0 0 1 0 3Zm6 0a1.5 1.5 0 0 1 0-3 1.5 1.5 0 0 1 0 3Z"/></svg>',
    drink: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h12l-1.5 15a2 2 0 0 1-2 2h-5a2 2 0 0 1-2-2L6 3Z"/><path d="M6.5 8h11"/></svg>',
    wine: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2h8l-1 8a3 3 0 0 1-6 0L8 2Z"/><path d="M12 14v8M8 22h8"/></svg>',
    milk: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M9 2h6v4l2 3v11a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V9l2-3Z"/></svg>',
    tea: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9h14v6a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4Z"/><path d="M17 10h2a2 2 0 0 1 0 4h-2"/><path d="M6 3s1 1 1 2-1 2-1 2M10 3s1 1 1 2-1 2-1 2"/></svg>',
    soup: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h18l-1.5 6a3 3 0 0 1-3 2.5h-9a3 3 0 0 1-3-2.5Z"/><path d="M7 12V8M12 12V6M17 12V8"/></svg>',
    salad: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 13a9 9 0 0 1 18 0Z"/><path d="M3 13h18M12 13V5M8 13c0-3-2-5-4-6M16 13c0-3 2-5 4-6"/></svg>'
  };

  const WARN_ICON = '<svg class="warn" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><path d="M12 9v4M12 17h.01"/></svg>';

  // ---------------------------------------------------------------
  // Catalog — loaded from api/catalog/menu (Phase 3). Nothing about the
  // menu, prices or stock is hard-coded here any more. The server sends
  // a category tree plus the quick menus; this file only adapts them to
  // the shapes the rest of the screen already renders.
  // ---------------------------------------------------------------
  let MENU_DATA = {};   // quick menu name -> [item]
  let CONTAINERS = [];  // plates and bowls with their tare weights
  let MENU_TREE = [];   // full menu: categories with children, items as leaves
  let QUICK_ORDER = []; // quick menu names, in tab order
  const ITEM_BY_NAME = new Map();
  const ITEM_BY_ID = new Map();

  function notify(msg) {
    if (window.Toast) window.Toast.show(msg); else alert(msg);
  }

  // Portions left of a dish cooked ahead (storage control), when the Back Office shows them to cashiers.
  // A counted item ("2 left"): the balance minus what is already on this order and not yet sent (the balance only runs down when a line is sent).
  function oosLeft(it) {
    if (it.balance == null) return null;
    let used = 0;
    if (ORDER && ORDER.items) ORDER.items.forEach(l => { if (l.item_id === it.id && !l.sent_at && !l.is_modifier && !l.is_comment) used += Number(l.qty) || 0; });
    return Math.max(0, Number(it.balance) - used);
  }
  function isOut(it) { if (it.outOfStock) return true; const l = oosLeft(it); return l !== null && l <= 0; }
  function leftTag(it) {
    if (it.outOfStock) return '';
    const l = oosLeft(it);
    if (l === null) return '';
    return `<span class="oos-left${l <= 0 ? ' oos-left--none' : ''}">${l <= 0 ? 'None left' : (Math.round(l * 100) / 100) + ' left'}</span>`;
  }
  function shelfTag(it) {
    if (it.shelf == null) return '';
    return `<span class="category-btn__price" style="${it.shelf <= 0 ? 'color:#FD6E88;' : ''}font-size:.72em">${it.shelf <= 0 ? 'none left' : (Math.round(it.shelf * 100) / 100) + ' left'}</span>`;
  }

  function adaptItem(it) {
    if (ITEM_BY_ID.has(it.id)) {
      const known = ITEM_BY_ID.get(it.id);
      known.outOfStock = !!it.out_of_stock;
      known.balance = it.balance == null ? null : Number(it.balance);
      known.shelf = it.shelf_portions == null ? null : Number(it.shelf_portions);
      return known;
    }
    const sizes = (it.sizes || []);
    const out = {
      id: it.id, name: it.name, price: Number(it.price), icon: it.icon, course: it.course || 'Main',
      color: it.color || null, light: !!it.light, image: it.image || null,
      allergen: !!it.allergen, outOfStock: !!it.out_of_stock, balance: it.balance == null ? null : Number(it.balance), priceListId: it.price_list_id, shelf: it.shelf_portions == null ? null : Number(it.shelf_portions),
    };
    if (it.allergens && it.allergens.length) out.allergens = it.allergens;
    if (it.weight) out.weight = it.weight;
    if (it.description) out.description = it.description;
    if (it.nutrition) out.nutrition = it.nutrition;
    out.weighed = !!it.weighed;
    out.portions_g = it.portions_g || [];
    out.adjustAfterCook = !!it.adjust_weight_after_cook;
    out.scheme = it.scheme || null;
    out.splittable = !!it.splittable;
    out.blockedOptions = it.blocked_options || {};
    if (sizes.length) {
      out.sizeList = sizes.map(z => ({ id: z.id, name: z.name }));
      out.sizes = sizes.map(z => z.name);
      const def = sizes.find(z => z.default);
      if (def) out.defaultSize = def.name;
    }
    if (it.modifier_groups && it.modifier_groups.length) {
      out.modifierGroups = it.modifier_groups.map(g => ({
        id: g.id, title: g.title, min: g.min || 0, max: g.max,
        options: g.options.map(o => ({ id: o.id, name: o.name, price: Number(o.price), defaultQty: o.default_qty || 0, maxQty: o.max_qty || 1 })),
      }));
    }
    ITEM_BY_ID.set(out.id, out);
    ITEM_BY_NAME.set(out.name, out);
    return out;
  }

  function adaptTree(nodes) {
    return nodes.map(n => n.type === 'category'
      ? { name: n.name, color: n.color || null, light: !!n.light, image: n.image || null, children: adaptTree(n.children) }
      : adaptItem(n));
  }

  let QUICK_PAY = [];
  // Quick payment buttons (set in the back office, at most 6): one tap opens Payment on that method, with the cash handed over filled in.
  function renderQuickPay() {
    const box = document.getElementById('quickPay'); if (!box) return;
    box.innerHTML = '';
    box.hidden = !QUICK_PAY.length || READ_ONLY;
    QUICK_PAY.slice(0, 6).forEach(q => {
      const b = document.createElement('button'); b.type = 'button';
      if (q.background) b.style.background = q.background; if (q.foreground) b.style.color = q.foreground;
      b.innerHTML = esc(q.name) + (q.amount ? `<small>${esc(money(q.amount))}</small>` : '');
      b.addEventListener('click', () => { if (ORDER) payFlow(q.method, q.amount || null); });
      box.appendChild(b);
    });
  }

  function applyCatalog(data) {
    ITEM_BY_ID.clear();
    ITEM_BY_NAME.clear();
    CONTAINERS = data.containers || [];
    MENU_TREE = adaptTree(data.tree);
    // "Modifiers" is a shortcut, not catalog data: it sits after any root-level items.
    const lead = MENU_TREE.findIndex(n => n.children);
    MENU_TREE.splice(lead === -1 ? MENU_TREE.length : lead, 0, { name: 'Modifiers', shortcut: true });
    MENU_DATA = {};
    QUICK_PAY = data.quick_payments || [];
    QUICK_ORDER = data.quick_menus.map(m => m.name);
    data.quick_menus.forEach(m => { MENU_DATA[m.name] = m.items.map(adaptItem); });
  }

  function findMenuItem(name) {
    return ITEM_BY_NAME.get(name) || null;
  }

  let menuPath = []; // stack of nodes drilled into; [] = top level

  const categoriesGrid = document.getElementById('categoriesGrid');
  const menuBreadcrumb = document.getElementById('menuBreadcrumb');
  const menuBackBtn = document.getElementById('menuBackBtn');
  const menuHomeBtn = document.getElementById('menuHomeBtn');

  function currentMenuNodes() {
    return menuPath.length ? menuPath[menuPath.length - 1].children : MENU_TREE;
  }

  // Colours and pictures set in the back office. Only #rrggbb colours and this POS's own /media/menu/<hash> pictures are ever used.
  const HEX = /^#[0-9a-fA-F]{6}$/;
  const PIC = /^\/media\/menu\/[a-f0-9]{40}$/;
  function paintVars(color, light, prefix) {
    if (!color || !HEX.test(color)) return '';
    return `--${prefix}-bg:${color};--${prefix}-fg:${light ? '#070D22' : '#ffffff'};`;
  }
  function picUrl(u) {
    if (window.PosTheme && window.PosTheme.item_style === 'plain') return null;
    return u && PIC.test(u) ? u : null;
  }

  function renderFullMenu() {
    const nodes = currentMenuNodes();
    categoriesGrid.innerHTML = nodes.map((node, i) => {
      const isGroup = !!node.children;
      const priceTag = (!isGroup && !node.shortcut)
        ? `<span class="category-btn__price">${cur()} ${node.price.toFixed(2)}</span>${shelfTag(node)}` : '';
      const oos = (!isGroup && isOut(node)) ? ' is-oos' : '';
      const pic = node.shortcut ? null : (isGroup ? (PIC.test(node.image || '') ? node.image : null) : picUrl(node.image));
      const style = paintVars(node.color, node.light, 'btn');
      const cls = `category-btn ${isGroup ? 'category-btn--group' : 'category-btn--item'}${oos}${pic ? ' category-btn--pic' : ''}`;
      const inner = pic
        ? `<span class="cb-pic" style="background-image:url('${pic}')"></span><span class="cb-text"><span class="cb-name">${esc(node.name)}</span>${priceTag}</span>`
        : `${esc(node.name)}${priceTag}`;
      const left = isGroup ? '' : leftTag(node);
      return `<button class="${cls}" data-idx="${i}" title="${esc(node.name)}"${style ? ` style="${style}"` : ''}>${left}${inner}</button>`;
    }).join('');

    menuBreadcrumb.textContent = menuPath.length ? menuPath.map(n => n.name).join(' / ') : 'All categories';
    menuBackBtn.disabled = menuPath.length === 0;
    saveUi();

    categoriesGrid.querySelectorAll('.category-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const node = nodes[Number(btn.dataset.idx)];
        if (node.shortcut) { openModifiersForSelection(); return; }
        if (node.children) { menuPath.push(node); renderFullMenu(); return; }
        handleTileTap(node.name);
      });
    });
  }

  menuBackBtn.addEventListener('click', () => { menuPath.pop(); renderFullMenu(); });
  menuHomeBtn.addEventListener('click', () => { menuPath = []; renderFullMenu(); });

  // ---------------------------------------------------------------
  // Order state — everything the ticket, guest tabs, and totals
  // read from. Seeded with the same demo ticket as before so the
  // screen still looks populated on load.
  // ---------------------------------------------------------------
  const COURSE_ORDER = ['Starters', 'Main', 'Dessert', 'Beverages'];

  // ---------------------------------------------------------------
  // Order context. The order lives on the server: this screen opens
  // ?order=<id>, renders what api/orders/<id> returns, and sends every
  // change back as a command. Totals shown here are the server's.
  // ---------------------------------------------------------------
  const params = new URLSearchParams(window.location.search);
  const ORDER_ID = Number(params.get('order')) || 0;
  let ORDER = null;        // last order the server sent (id, revision, totals, can_edit ...)
  let READ_ONLY = true;

  const STATE = {
    guests: [1],
    activeGuest: 1,
    groupMode: 'guest',
    hideServed: false,
    showPrices: false,
    discountPct: 0.00,
    surchargePct: 0.00,
    selectedIds: new Set(),
    items: []
  };

  const TYPE_LABELS = { table: 'Dine-In Order', tab: 'Tab', take_out: 'Take Out Order', quick_service: 'Quick Service' };

  function applyOrderHeader(o) {
    const label = TYPE_LABELS[o.type] || 'Order';
    const flags = [];
    if (o.status === 'held') flags.push('On hold');
    if (o.top_priority) flags.push('Top priority');
    if (!o.can_edit && o.status !== 'held') flags.push('View only');
    document.getElementById('orderTypeLabel').textContent = [label].concat(flags).join(' · ');
    document.getElementById('orderNumValue').textContent = o.id;
    const serverEl = document.getElementById('serverName');
    if (serverEl && o.waiter) serverEl.textContent = o.waiter.name;

    const tableItem = document.getElementById('tableItem');
    if (o.type === 'table') {
      document.getElementById('tableLabel').textContent = 'Table';
      document.getElementById('tableValue').textContent = o.table ? o.table.label : '';
    } else if (o.type === 'quick_service') {
      tableItem.style.display = 'none';
    } else {
      document.getElementById('tableLabel').textContent = o.type === 'take_out' ? 'Customer' : 'Tab';
      document.getElementById('tableValue').textContent = o.tab_name || 'Guest';
      tableItem.querySelector('svg').outerHTML =
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';
    }
    if (o.customer_phone) {
      document.getElementById('phoneValue').textContent = o.customer_phone;
      document.getElementById('phoneItem').style.display = '';
    }
    const opened = new Date(o.opened_at);
    const timeEl = document.getElementById('orderTime');
    if (timeEl) timeEl.textContent = opened.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }

  // ---------------------------------------------------------------
  // Elements
  // ---------------------------------------------------------------
  const actionTabs = document.getElementById('actionTabs');
  const ticketItemsEl = document.getElementById('ticketItems');
  const ticketTotalsEl = document.getElementById('ticketTotals');
  const viewToggleBtn = document.getElementById('viewToggleBtn');
  const guestCountBadge = document.getElementById('guestCountBadge');
  const selectAllBtn = document.getElementById('selectAllBtn');
  const hideServedBtn = document.getElementById('hideServedBtn');
  const quickMenu = document.getElementById('quickMenu');
  const grid = document.getElementById('quickGrid');
  const quickTabsEl = document.querySelector('.quick-menu__tabs');
  let activeQuick = '';

  // =================================================================
  // SERVER SYNC — load the order, and send every change as a command
  // =================================================================
  function adaptLine(l) {
    const cat = l.item_id ? ITEM_BY_ID.get(l.item_id) : null;
    return {
      id: l.id, guest: l.guest, course: (l.course_name || l.course || 'Main'), name: l.name, state: l.state,
      timer: (l.state !== 'new' && l.state !== 'served' && l.minutes_since_sent != null) ? l.minutes_since_sent + 'min' : undefined,
      qtyLabel: l.weighed ? l.qty + ' kg' : null,
      qty: l.qty, price: l.qty ? Number(l.line_total) / l.qty : 0, lineTotal: Number(l.line_total),
      allergen: !!(cat && cat.allergen), isComment: l.is_comment, parentId: l.parent_id || null, course_no: l.course_no || null,
      discounted: !!l.discounted, flyer: !!l.flyer,
      weighed: !!l.weighed,
      modifiers: (l.modifiers || []).map(m => m.label || m.name)
        .concat((l.containers || []).map(c => `${c.count} × ${c.name}`))
        .concat(l.weighed && l.gross_qty ? [`Gross ${l.gross_qty} kg (${l.entry_source})`] : [])
        .concat(l.mix ? [`MIX ${Math.round(l.mix.ratio * 100)}%`] : []),
    };
  }

  function applyOrder(o) {
    ORDER = o;
    READ_ONLY = !o.can_edit;
    { const qp = document.getElementById('quickPay'); if (qp) qp.hidden = READ_ONLY || !QUICK_PAY.length; }
    const adapted = o.items.map(adaptLine);
    // A note belongs to its item: it is drawn under the item and goes when the item goes.
    STATE.notes = {};
    adapted.filter(i => i.isComment && i.parentId).forEach(n => { (STATE.notes[n.parentId] = STATE.notes[n.parentId] || []).push(n); });
    STATE.items = adapted.filter(i => !(i.isComment && i.parentId));
    STATE.guests = o.guests.map(g => g.n);
    if (!STATE.guests.includes(STATE.activeGuest)) STATE.activeGuest = STATE.guests[0] || 1;
    STATE.discountPct = Number(o.discount_pct) || 0;
    STATE.surchargePct = Number(o.surcharge_pct) || 0;
    const live = new Set(STATE.items.map(i => i.id));
    STATE.selectedIds.forEach(id => { if (!live.has(id)) STATE.selectedIds.delete(id); });
    applyOrderHeader(o);
    if (!o.courses && STATE.groupMode === 'course') STATE.groupMode = 'guest';
    viewToggleBtn.hidden = !o.courses;   // the by-course view only exists where courses do
    renderCourseStrip();
    renderBillBanner();
    renderActionTabs();
    renderTicket();
    if (ITEM_BY_ID.size) { try { renderQuickTabs(); renderCategory(activeQuick); renderFullMenu(); } catch (e) { /* menu not drawn yet */ } }   // the "N left" tags follow the order
  }

  async function loadOrder() {
    const res = await fetch(`api/orders/${ORDER_ID}`, { headers: { Accept: 'application/json' } });
    if (res.status === 401) { window.location.href = '/'; return; }
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
    applyOrder(data.order);
  }

  function newKey() {
    return (window.crypto && crypto.randomUUID) ? crypto.randomUUID()
      : 'k-' + Date.now() + '-' + Math.random().toString(16).slice(2);
  }

  function guardEdit() {
    if (!ORDER) return false;
    if (READ_ONLY) { notify('This order is view-only.'); return false; }
    return true;
  }

  // Commands run one at a time so each carries the revision the previous one produced.
  // A retry after a dropped connection reuses the same Idempotency-Key, so it can never add a line twice.
  let commandChain = Promise.resolve();

  function command(method, path, body) {
    const run = async () => {
      if (!ORDER) return null;
      let key = newKey();
      const payload = Object.assign({}, body, { revision: ORDER.revision });
      for (let attempt = 0; attempt < 3; attempt++) {
        let res;
        try {
          res = await fetch(`api/orders/${ORDER.id}${path}`, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Idempotency-Key': key },
            body: JSON.stringify(payload),
          });
        } catch (e) {
          await new Promise(r => setTimeout(r, 400 * (attempt + 1)));
          continue;
        }
        if (res.status === 401) { window.location.href = '/'; return null; }
        const data = await res.json().catch(() => ({}));
        if (res.ok && data.ok) {
          if (data.order) applyOrder(data.order);
          return data;
        }
        if (data.authorization_required && !payload.authorizer_pin) {
          // Someone holding the permission can confirm with their PIN (the guide's "card swipe").
          const pin = await askPin(data.error || 'Authorisation needed.');
          if (pin) { payload.authorizer_pin = pin; key = newKey(); attempt--; continue; }
          return null;
        }
        if (data.code === 'REVISION_CONFLICT' && data.order) {
          applyOrder(data.order);
          notify(data.error);
          return null;
        }
        if (res.status >= 500) { await loadOrder().catch(() => {}); }
        notify(data.error || 'That change was not saved.');
        return null;
      }
      notify('Not saved: the connection was lost. Check the order and try again.');
      await loadOrder().catch(() => {});
      return null;
    };
    setBusy(1);
    const p = commandChain.then(run, run);
    commandChain = p.catch(() => {});
    p.then(() => setBusy(-1), () => setBusy(-1));
    return p;
  }

  // Menu tiles are disabled while a change is in flight so a double tap cannot add a line twice (the guide's "disable buttons in flight").
  let busyCount = 0;
  function setBusy(d) {
    busyCount = Math.max(0, busyCount + d);
    [categoriesGrid, grid].forEach(el => { if (el) el.classList.toggle('is-busy', busyCount > 0); });
  }

  // Menu path and ticket selection survive a page reload (per order, this tab only).
  const UI_KEY = 'pos.orderui.' + ORDER_ID;
  function saveUi() {
    try { sessionStorage.setItem(UI_KEY, JSON.stringify({ path: menuPath.map(n => n.name), sel: Array.from(STATE.selectedIds) })); } catch (e) { /* storage unavailable */ }
  }
  function loadUi() {
    try { return JSON.parse(sessionStorage.getItem(UI_KEY) || 'null') || {}; } catch (e) { return {}; }
  }
  function restoreMenuPath(names) {
    let nodes = MENU_TREE; const path = [];
    for (const n of names || []) {
      const hit = (nodes || []).find(x => x.children && x.name === n);
      if (!hit) break;
      path.push(hit); nodes = hit.children;
    }
    menuPath = path;
  }

  // =================================================================
  // ACTION TABS: +Guest / Guest 1 / Guest 2... / Comments / Mix / Modifiers
  // =================================================================
  function guestName(g) {
    const m = ORDER && ORDER.guests ? ORDER.guests.find(x => x.n === g) : null;
    return m && m.name ? m.name : '';
  }

  function guestItemCount(g) { return STATE.items.filter(i => i.guest === g && !i.isComment).length; }

  function renderActionTabs() {
    const guestButtons = STATE.guests.map(g => `
      <button class="action-tab guest-tab ${g === STATE.activeGuest ? 'is-active' : ''}" data-guest="${g}">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        Guest ${g}${guestName(g) ? `<small class="guest-from" title="${esc(guestName(g))}"> ↘</small>` : ''}
        ${guestItemCount(g) ? `<span class="guest-badge" title="Items under this guest">${guestItemCount(g)}</span>` : ''}
      </button>
    `).join('');

    actionTabs.innerHTML = `
      <button class="action-tab" id="addGuestBtn" title="Add another guest to this table">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>
        Guest
      </button>
      ${guestButtons}
      <button class="action-tab" id="commentsTab">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        Comments
      </button>
      <button class="action-tab" id="mixTab">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/></svg>
        Mix
      </button>
      <button class="action-tab" id="modifiersTab">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/></svg>
        Modifiers
      </button>
    `;

    actionTabs.querySelectorAll('[data-guest]').forEach(btn => {
      btn.addEventListener('click', () => {
        STATE.activeGuest = Number(btn.dataset.guest);
        renderActionTabs();
      });
    });
    const caps = (ORDER && ORDER.capabilities) || {};
    if (caps.guests === false) { document.getElementById('addGuestBtn').hidden = true; }
    if (caps.comments === false) { document.getElementById('commentsTab').hidden = true; }
    document.getElementById('addGuestBtn').addEventListener('click', addGuest);
    document.getElementById('commentsTab').addEventListener('click', addComment);
    document.getElementById('mixTab').addEventListener('click', () => {
      mixAction();
    });
    document.getElementById('modifiersTab').addEventListener('click', openModifiersForSelection);
  }

  async function addGuest() {
    if (!guardEdit()) return;
    const r = await command('POST', '/guests', {});
    if (r) { STATE.activeGuest = Math.max(...STATE.guests); renderActionTabs(); }
  }

  function updateGuestCountBadge() {
    guestCountBadge.textContent = STATE.guests.length;
  }

  async function addComment() {
    if (!guardEdit()) return;
    const items = STATE.items.filter(i => STATE.selectedIds.has(i.id) && !i.isComment);
    if (!items.length) { notify('Select the item (or items) the note is for, then tap Comments.'); return; }
    if (items.some(i => i.state !== 'new')) { notify('Notes go on items before they are sent. Pick items that are not sent yet.'); return; }
    const text = await PosModal.text({
      title: 'Add a note', label: 'Note for ' + (items.length === 1 ? items[0].name : items.length + ' items'),
      placeholder: 'e.g. no onions', multiline: true, required: true, okLabel: 'Add note', maxLength: 200,
      presets: ['No onions', 'No salt', 'Well done', 'Medium', 'Rare', 'Spicy', 'Not spicy', 'Allergy', 'Extra sauce', 'On the side'], presetsReplace: false,
    });
    if (!text || !text.trim()) return;
    await eachSelected(items, i => command('POST', '/comments', { text: text.trim(), item_id: i.id }));
  }

  // =================================================================
  // QUICK MENU rendering + tap-to-add / hold-for-detail
  // =================================================================
  function renderCategory(name) {
    const items = MENU_DATA[name] || [];
    // Same tile as the main menu: name and price on the colour (or picture) set in the back office.
    grid.innerHTML = items.map(item => {
      const pic = picUrl(item.image);
      const style = paintVars(item.color, item.light, 'btn');
      const priceTag = `<span class="category-btn__price">${cur()} ${item.price.toFixed(2)}</span>${shelfTag(item)}`;
      const inner = pic
        ? `<span class="cb-pic" style="background-image:url('${pic}')"></span><span class="cb-text"><span class="cb-name">${esc(item.name)}</span>${priceTag}</span>`
        : `${esc(item.name)}${priceTag}`;
      return `<button class="category-btn category-btn--item${isOut(item) ? ' is-oos' : ''}${pic ? ' category-btn--pic' : ''}" data-name="${esc(item.name)}" title="${esc(item.name)}${isOut(item) ? ' (out of stock)' : ''}"${style ? ` style="${style}"` : ''}>${leftTag(item)}${inner}</button>`;
    }).join('');
    if (!items.length) grid.innerHTML = '<p style="grid-column:1/-1;padding:18px;color:#DBF2FC;opacity:.8">No items in this quick menu. Add them in the back office.</p>';
    attachTileHandlers();
  }

  // The theme arrives after the first paint on a cold start: repaint the menu when it changes.
  window.addEventListener('pos-theme', () => {
    try { renderFullMenu(); if (activeQuick) renderCategory(activeQuick); } catch (e) { /* menu not loaded yet */ }
  });

  function attachTileHandlers() {
    grid.querySelectorAll('.category-btn').forEach(tile => {
      let pressTimer = null;
      let longPressFired = false;

      tile.addEventListener('pointerdown', () => {
        longPressFired = false;
        pressTimer = setTimeout(() => {
          longPressFired = true;
          openItemDetail(tile.dataset.name);
        }, 500);
      });
      const cancel = () => clearTimeout(pressTimer);
      tile.addEventListener('pointerup', () => {
        clearTimeout(pressTimer);
        if (!longPressFired) handleTileTap(tile.dataset.name);
      });
      tile.addEventListener('pointerleave', cancel);
      tile.addEventListener('pointercancel', cancel);
      tile.addEventListener('contextmenu', (e) => e.preventDefault());
    });
  }

  function handleTileTap(name) { addFromMenu(findMenuItem(name)); }

  function needsPicker(it) { return !!(it && ((it.sizeList && it.sizeList.length) || (it.modifierGroups && it.modifierGroups.length) || it.scheme)); }

  function addFromMenu(menuItem) {
    if (!menuItem) return;
    if (!guardEdit()) return;
    if (isOut(menuItem)) {
      notify(`${menuItem.name} is out of stock.`);
      return;
    }
    if (menuItem.weighed) { openWeigh(menuItem); return; }
    // Sizes, modifiers and mix schemes are forced: tapping such an item opens its picker straight away.
    if (needsPicker(menuItem)) openEditor(menuItem);
    else addItemToTicket(menuItem, {});
  }

  // Search button above the menu: every sellable item, found by name, added the same way as a tile tap.
  function searchableItems() {
    const out = [];
    (function walk(nodes, trail) {
      nodes.forEach(n => {
        if (n.children) walk(n.children, trail.concat(n.name));
        else if (n.id && !out.some(o => o.id === n.id)) out.push({ id: n.id, name: n.name, price: n.price, outOfStock: n.outOfStock, category: trail.join(' \u203A ') });
      });
    })(MENU_TREE, []);
    ITEM_BY_ID.forEach(it => { if (!out.some(o => o.id === it.id)) out.push({ id: it.id, name: it.name, price: it.price, outOfStock: it.outOfStock, category: '' }); });
    return out;
  }
  const searchBtn = document.getElementById('menuSearchBtn');
  if (searchBtn) searchBtn.addEventListener('click', () => {
    if (!ITEM_BY_ID.size) { notify('The menu is still loading.'); return; }
    ProductSearch.open({ items: searchableItems(), onPick: it => addFromMenu(ITEM_BY_ID.get(it.id)) });
  });

  // The Scan button opens the camera for a QR code or barcode; a hit goes the same way as a hand scanner (scanner.js).
  const scanBtn = document.getElementById('menuScanBtn');
  if (scanBtn) scanBtn.addEventListener('click', () => {
    if (!ITEM_BY_ID.size) { notify('The menu is still loading.'); return; }
    if (window.PosCameraScan) PosCameraScan.open();
  });

  // A barcode scanner adds the item exactly as tapping its tile would (see scanner.js).
  if (window.PosScanner) PosScanner.onScan(function (r) {
    if (!r.ok) { notify(r.error); return; }
    const it = ITEM_BY_ID.get(r.item.id);
    if (!it) { notify(r.item.name + ' is not on this menu.'); return; }
    addFromMenu(it);
  });

  function addItemToTicket(menuItem, extra) {
    if (!guardEdit()) return;
    command('POST', '/items', Object.assign({ item_id: menuItem.id, guest: STATE.activeGuest }, extra || {}));
  }

  function renderQuickTabs() {
    quickTabsEl.innerHTML = QUICK_ORDER.map(n =>
      `<button class="quick-tab ${n === activeQuick ? 'is-active' : ''}" data-quick="${n}">${n}</button>`).join('');
  }
  quickTabsEl.addEventListener('click', (e) => {
    const tab = e.target.closest('.quick-tab');
    if (!tab) return;
    activeQuick = tab.dataset.quick;
    renderQuickTabs();
    renderCategory(activeQuick);
  });
  // (Full menu click handling now lives in renderFullMenu(), since the
  // grid content changes as you drill through groups.)

  // =================================================================
  // ITEM DETAIL MODAL (tap-and-hold on a menu tile)
  // =================================================================
  const itemDetailOverlay = document.getElementById('itemDetailOverlay');
  function openItemDetail(name) {
    const item = findMenuItem(name);
    if (!item) return;

    document.getElementById('detailTitle').textContent = item.name;
    document.getElementById('detailAllergens').textContent = item.allergens
      ? `Allergens: ${item.allergens.join(', ')}`
      : (item.allergen ? 'Allergens: contains common allergens' : 'Allergens: none listed');
    document.getElementById('detailWeight').textContent = item.weight ? `Weight: ${item.weight}` : '';

    const sizeRow = document.getElementById('detailSizeRow');
    if (item.sizes) {
      sizeRow.style.display = 'flex';
      sizeRow.innerHTML = item.sizes.map(s => `<button class="size-btn ${s === item.defaultSize ? 'is-active' : ''}" data-size="${s}">${s}</button>`).join('');
      sizeRow.querySelectorAll('.size-btn').forEach(b => {
        b.addEventListener('click', () => {
          sizeRow.querySelectorAll('.size-btn').forEach(x => x.classList.remove('is-active'));
          b.classList.add('is-active');
        });
      });
    } else {
      sizeRow.style.display = 'none';
      sizeRow.innerHTML = '';
    }

    const nutritionEl = document.getElementById('detailNutrition');
    if (item.nutrition) {
      const rows = Object.entries(item.nutrition);
      nutritionEl.innerHTML = `
        <tr><th>Nutrition</th><th>Per 100g</th><th>Per serving</th></tr>
        ${rows.map(([k, v]) => `<tr><td style="text-transform:capitalize">${k}</td><td>${v[0]}</td><td>${v[1]}</td></tr>`).join('')}
      `;
      nutritionEl.style.display = 'table';
    } else {
      nutritionEl.style.display = 'none';
    }

    document.getElementById('detailDescription').textContent = item.description || 'No description on file for this item yet.';
    itemDetailOverlay.classList.add('is-open');
  }
  document.getElementById('detailCloseBtn').addEventListener('click', () => itemDetailOverlay.classList.remove('is-open'));
  itemDetailOverlay.addEventListener('click', (e) => { if (e.target === itemDetailOverlay) itemDetailOverlay.classList.remove('is-open'); });

  // =================================================================
  // MODIFIER PICKER MODAL
  // =================================================================
  // =================================================================
  // ITEM ENTRY: modifier wizard / editor, weighed items, mixes, courses
  // The server validates every rule again; this only guides the cashier.
  // =================================================================
  const modifierPickerOverlay = document.getElementById('modifierPickerOverlay');
  const modifierGroupsEl = document.getElementById('modifierGroups');
  const modAddBtn = document.getElementById('modifierAddBtn');
  let ED = null; // editor state: { item, lineId, mode, step, whole:Map, halves:Map, sizeName, second }

  function esc(s) { return String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c])); }
  function rawLine(id) { return ORDER ? ORDER.items.find(l => l.id === id) : null; }
  function sizeId(item, name) { const z = (item.sizeList || []).find(s => s.name === name); return z ? z.id : null; }

  function edGroups() {
    const all = new Map();
    [ED.item, ED.second].filter(Boolean).forEach(it => (it.modifierGroups || []).forEach(g => all.set(g.id, g)));
    return [...all.values()];
  }
  function edShown() {
    const gs = edGroups();
    return ED.mode === 'wizard' ? gs.filter(g => g.min > 0) : gs;
  }
  function edQty(o) { return ED.whole.has(o.id) ? ED.whole.get(o.id) : (o.defaultQty || 0); }
  function edHalf(o, h) { return ED.halves.get(o.id + ':' + h) || 0; }
  function groupCount(g) {
    return g.options.reduce((n, o) => n + edQty(o) + 0.5 * (edHalf(o, 1) + edHalf(o, 2)), 0);
  }
  function blockedHere(o) {
    const z = sizeId(ED.item, ED.sizeName);
    return !!(z && ED.item.blockedOptions && (ED.item.blockedOptions[z] || []).includes(o.id));
  }
  function groupError(g) {
    const n = groupCount(g);
    if (n + 1e-9 < g.min) return `Choose at least ${g.min} for ${g.title}.`;
    if (g.max !== null && g.max !== undefined && n - 1e-9 > g.max) return `Choose at most ${g.max} for ${g.title}.`;
    return null;
  }

  function stepper(kind, o, label, value, max) {
    return `<span class="mod-step" data-opt="${o.id}" data-kind="${kind}">
      ${label ? `<small>${label}</small>` : ''}
      <button type="button" data-d="-1" ${value <= 0 ? 'disabled' : ''}>−</button>
      <b>${value}</b>
      <button type="button" data-d="1" ${value >= max ? 'disabled' : ''}>+</button></span>`;
  }

  function renderEditor() {
    const item = ED.item;
    const shown = edShown();
    const wizard = ED.mode === 'wizard';
    const groups = wizard ? [shown[ED.step]] : shown;
    document.getElementById('modifierItemTitle').textContent = item.name;

    let head = '';
    if (!wizard) {
      if (item.sizeList && item.sizeList.length) {
        head += `<div class="size-row">${item.sizeList.map(z => `<button type="button" class="size-btn ${z.name === ED.sizeName ? 'is-active' : ''}" data-size="${esc(z.name)}">${esc(z.name)}</button>`).join('')}</div>`;
      }
      if (item.scheme) {
        const same = [...ITEM_BY_ID.values()].filter(i => i.scheme === item.scheme);
        head += `<div class="builder-row">
          <label>Base <select id="bBase">${same.map(i => `<option value="${i.id}" ${i.id === item.id ? 'selected' : ''}>${esc(i.name)}</option>`).join('')}</select></label>
          ${item.splittable ? `<label>Other half <select id="bSecond"><option value="">— whole —</option>${same.filter(i => i.id !== item.id && i.splittable).map(i => `<option value="${i.id}" ${ED.second && ED.second.id === i.id ? 'selected' : ''}>${esc(i.name)}</option>`).join('')}</select></label>` : ''}
          ${ED.lineId ? '<button type="button" id="bReset">Reset</button>' : ''}</div>`;
      }
    } else {
      head += `<div class="mod-wizard-step">Step ${ED.step + 1} of ${shown.length}</div>`;
    }

    modifierGroupsEl.innerHTML = head + groups.map(g => {
      const n = groupCount(g);
      const rule = g.min > 0 || g.max != null ? ` <small>(${g.min > 0 ? 'min ' + g.min : ''}${g.min > 0 && g.max != null ? ', ' : ''}${g.max != null ? 'max ' + g.max : ''}) · chosen ${n}</small>` : '';
      return `<div class="modifier-group"><div class="modifier-group__title">${esc(g.title)}${rule}</div>
        ${g.options.map(o => {
          const blocked = blockedHere(o);
          const price = o.price ? cur() + ' ' + o.price.toFixed(2) : 'Free';
          return `<div class="modifier-option ${blocked ? 'is-disabled' : ''}">
            <span class="modifier-option__name">${esc(o.name)}${(o.defaultQty || 0) > 0 ? ` <small>(recipe: ${o.defaultQty})</small>` : ''}${blocked ? ' <small>not at this size</small>' : ''}</span>
            <span class="modifier-option__price">${price}</span>
            ${blocked ? '' : stepper('whole', o, '', edQty(o), o.maxQty || 1)}
            ${!wizard && item.scheme && !blocked ? stepper('h1', o, 'L', edHalf(o, 1), o.maxQty || 1) + stepper('h2', o, 'R', edHalf(o, 2), o.maxQty || 1) : ''}
          </div>`;
        }).join('')}</div>`;
    }).join('');

    modAddBtn.textContent = wizard && ED.step < shown.length - 1 ? 'Next' : (ED.lineId ? 'Save changes' : 'Add to order');
    modifierGroupsEl.querySelectorAll('.mod-step').forEach(box => {
      box.querySelectorAll('button').forEach(b => b.addEventListener('click', () => {
        const o = edGroups().flatMap(g => g.options).find(x => x.id === Number(box.dataset.opt));
        const d = Number(b.dataset.d);
        if (box.dataset.kind === 'whole') ED.whole.set(o.id, Math.max(0, Math.min(o.maxQty || 1, edQty(o) + d)));
        else {
          const key = o.id + ':' + box.dataset.kind.slice(1);
          ED.halves.set(key, Math.max(0, Math.min(o.maxQty || 1, (ED.halves.get(key) || 0) + d)));
        }
        renderEditor();
      }));
    });
    modifierGroupsEl.querySelectorAll('[data-size]').forEach(b => b.addEventListener('click', () => { ED.sizeName = b.dataset.size; renderEditor(); }));
    const base = document.getElementById('bBase');
    if (base) base.addEventListener('change', () => { ED.item = ITEM_BY_ID.get(Number(base.value)); renderEditor(); });
    const second = document.getElementById('bSecond');
    if (second) second.addEventListener('change', () => { ED.second = second.value ? ITEM_BY_ID.get(Number(second.value)) : null; renderEditor(); });
    const reset = document.getElementById('bReset');
    if (reset) reset.addEventListener('click', async () => {
      const id = ED.lineId; closeEditor();
      await command('PATCH', `/items/${id}`, { reset: true });
    });
    modifierPickerOverlay.classList.add('is-open');
  }

  function closeEditor() { ED = null; modifierPickerOverlay.classList.remove('is-open'); }

  function openEditor(item, lineId) {
    ED = { item, lineId: lineId || null, mode: 'full', step: 0, whole: new Map(), halves: new Map(), sizeName: item.defaultSize || null, second: null };
    if (lineId) {
      const l = rawLine(lineId);
      ED.sizeName = l.size || ED.sizeName;
      ED.second = l.split_item_id ? ITEM_BY_ID.get(l.split_item_id) : null;
      (l.modifiers || []).forEach(m => {
        if (m.half) ED.halves.set(m.option_id + ':' + m.half, m.qty); else ED.whole.set(m.option_id, m.qty);
      });
    }
    if (!edShown().length && !(item.sizeList && item.sizeList.length) && !item.scheme) { closeEditor(); notify('This item has nothing to configure.'); return; }
    renderEditor();
  }

  modAddBtn.addEventListener('click', async () => {
    if (!ED) return;
    const shown = edShown();
    if (ED.mode === 'wizard') {
      const err = groupError(shown[ED.step]);
      if (err) { notify(err); return; }
      if (ED.step < shown.length - 1) { ED.step++; renderEditor(); return; }
    } else {
      if (ED.item.sizeList && ED.item.sizeList.length && !ED.sizeName) { notify('Choose a size.'); return; }
      const err = shown.map(groupError).find(Boolean);
      if (err) { notify(err); return; }
    }
    const mods = [];
    edGroups().forEach(g => g.options.forEach(o => {
      if (ED.whole.has(o.id)) mods.push({ option_id: o.id, qty: ED.whole.get(o.id), half: 0 });
      [1, 2].forEach(h => { if (edHalf(o, h) > 0) mods.push({ option_id: o.id, qty: edHalf(o, h), half: h }); });
    }));
    const body = { modifiers: mods };
    if (ED.item.sizeList && ED.item.sizeList.length) body.size_id = sizeId(ED.item, ED.sizeName);
    const st = ED;
    closeEditor();
    if (st.lineId) {
      if (!guardEdit()) return;
      Object.assign(body, { item_id: st.item.id, split_item_id: st.second ? st.second.id : null });
      await command('PATCH', `/items/${st.lineId}`, body);
    } else {
      if (st.second) body.split_item_id = st.second.id;
      addItemToTicket(st.item, body);
    }
  });
  document.getElementById('modifierCancelBtn').addEventListener('click', closeEditor);
  modifierPickerOverlay.addEventListener('click', (e) => { if (e.target === modifierPickerOverlay) closeEditor(); });

  function openModifiersForSelection() {
    const selected = STATE.items.filter(i => STATE.selectedIds.has(i.id) && !i.isComment);
    if (selected.length !== 1) { PosModal.alert({ title: 'Modifiers', message: 'Select exactly one item in the ticket, then tap Modifiers.' }); return; }
    const line = rawLine(selected[0].id);
    const menuItem = line && line.item_id ? ITEM_BY_ID.get(line.item_id) : null;
    if (!menuItem || !(menuItem.modifierGroups || []).length) { PosModal.alert({ title: 'Modifiers', message: 'This item has no configurable modifiers.' }); return; }
    if (line.state !== 'new') { notify('Already sent to the kitchen: its modifiers can no longer be changed.'); return; }
    if (line.weighed && false) return;
    if (!guardEdit()) return;
    openEditor(menuItem, line.id);
  }

  // ---- weighed items ------------------------------------------------
  let weighOverlay = null;
  function openWeigh(item, lineId) {
    if (!weighOverlay) {
      weighOverlay = document.createElement('div');
      weighOverlay.className = 'modal-overlay';
      weighOverlay.innerHTML = `<div class="modal-card"><div class="modal-card__body">
        <div class="detail-title" id="wTitle"></div>
        <div class="builder-row"><label>Weight (kg) <input id="wGross" type="number" step="0.001" min="0"></label>
        <label>Source <select id="wSource"><option value="scale">Scale</option><option value="barcode">Barcode label</option><option value="manual">Key in</option></select></label></div>
        <div id="wContainers"></div><div id="wNet" class="mod-wizard-step"></div></div>
        <div class="modal-card__footer"><button id="wOk">Add to order</button><button class="cancel-btn" id="wCancel">Cancel</button></div></div>`;
      document.body.appendChild(weighOverlay);
    }
    const q = id => weighOverlay.querySelector(id);
    q('#wTitle').textContent = item.name + ' — price per kg ' + cur() + ' ' + item.price.toFixed(2);
    q('#wGross').value = '';
    // Preset portions (set in the Back Office): one tap sells that exact weight, no scale or keyed weight.
    let pq = weighOverlay.querySelector('#wPortions');
    if (!pq) { pq = document.createElement('div'); pq.id = 'wPortions'; q('#wTitle').after(pq); }
    pq.innerHTML = (item.portions_g || []).length ? '<div class="modifier-group__title">Portions</div><div class="builder-row">' + item.portions_g.map(g => `<button type="button" class="chip" data-portion="${g}">${g >= 1000 ? (g / 1000) + ' kg' : g + ' g'} · ${cur()} ${(g / 1000 * item.price).toFixed(2)}</button>`).join('') + '</div>' : '';
    pq.onclick = async (e) => {
      const b = e.target.closest('[data-portion]'); if (!b) return;
      weighOverlay.classList.remove('is-open');
      if (!guardEdit()) return;
      const weight = { gross_kg: Number(b.dataset.portion) / 1000, source: 'portion' };
      if (lineId) await command('PATCH', `/items/${lineId}`, { weight });
      else await command('POST', '/items', { item_id: item.id, guest: STATE.activeGuest, weight });
    };
    q('#wContainers').innerHTML = CONTAINERS.length
      ? '<div class="modifier-group__title">Containers</div>' + CONTAINERS.map(c => `<div class="modifier-option"><span class="modifier-option__name">${esc(c.name)} <small>(${c.tare_kg} kg)</small></span><input type="number" min="0" max="20" value="0" data-c="${esc(c.code)}" data-tare="${c.tare_kg}" style="width:60px"></div>`).join('')
      : '';
    const net = () => {
      const g = parseFloat(q('#wGross').value) || 0;
      const tare = [...weighOverlay.querySelectorAll('[data-c]')].reduce((s, i) => s + (parseInt(i.value, 10) || 0) * Number(i.dataset.tare), 0);
      q('#wNet').textContent = g ? `Net ${(g - tare).toFixed(3)} kg · ${cur()} ${Math.max(0, (g - tare) * item.price).toFixed(2)}` : '';
    };
    weighOverlay.oninput = net;
    q('#wOk').textContent = lineId ? 'Save weight' : 'Add to order';
    q('#wOk').onclick = async () => {
      const source = q('#wSource').value;
      const weight = {
        gross_kg: parseFloat(q('#wGross').value) || 0, source,
        containers: [...weighOverlay.querySelectorAll('[data-c]')].filter(i => parseInt(i.value, 10) > 0).map(i => ({ ingredient: i.dataset.c, count: parseInt(i.value, 10) })),
      };
      if (source === 'scale') {
        // No scale driver ships with this build. A bridge can provide window.PosScale.read(); without one the
        // terminal reports the scale as not connected and the server says so, rather than guessing a weight.
        if (window.PosScale && window.PosScale.read) {
          try { const r = await window.PosScale.read(); weight.gross_kg = r.kg; weight.scale_status = r.status || 'ok'; }
          catch (e) { weight.scale_status = 'connection_failure'; }
        } else weight.scale_status = 'connection_failure';
      }
      weighOverlay.classList.remove('is-open');
      if (!guardEdit()) return;
      if (lineId) await command('PATCH', `/items/${lineId}`, { weight });
      else await command('POST', '/items', { item_id: item.id, guest: STATE.activeGuest, weight });
    };
    q('#wCancel').onclick = () => weighOverlay.classList.remove('is-open');
    net();
    weighOverlay.classList.add('is-open');
  }

  async function adjustAfterCook(line, item) {
    const kgText = await PosModal.number({ title: 'New net weight', label: item.name, value: line.qty, unit: 'kg', decimals: 3, min: 0.001, okLabel: 'Next' });
    if (kgText === null) return;
    const kg = parseFloat(kgText);
    const reason = await PosModal.text({ title: 'Reason for the adjustment', required: true, requiredMessage: 'A reason is needed.', presets: ['Weighed after cooking', 'Scale error', 'Guest request'], okLabel: 'Adjust' });
    if (!reason || reason.trim().length < 3) { if (reason !== null) notify('A reason is needed.'); return; }
    await command('POST', `/items/${line.id}/weight`, { net_kg: kg, reason: reason.trim() });
  }

  // ---- mixed drinks ---------------------------------------------------
  async function mixAction() {
    if (!guardEdit()) return;
    const sel = STATE.items.filter(i => STATE.selectedIds.has(i.id) && !i.isComment).map(i => rawLine(i.id));
    if (!sel.length) { notify('Select two or more drinks to mix, or a mixed drink to set its ratio.'); return; }
    const mixed = sel.find(l => l.mix);
    if (mixed) {
      const members = ORDER.items.filter(l => l.mix && l.mix.group === mixed.mix.group);
      const cur = members.map(l => Math.round(l.mix.ratio * 100)).join('/');
      const val = await PosModal.text({
        title: 'Mix ratio', message: `${members.map(l => l.name).join(' / ')}\nPercentages that add to 100, e.g. 50/50. Leave it empty and press OK to unlink them.`,
        value: cur, okLabel: 'Set ratio', cancelLabel: 'Cancel',
        presets: members.length === 2 ? ['50/50', '60/40', '70/30', '75/25'] : [],
      });
      if (val === null) return;
      if (!val.trim()) { await command('DELETE', `/mix/${mixed.mix.group}`, {}); return; }
      const parts = val.split(/[\/,: ]+/).filter(Boolean).map(Number);
      if (parts.length !== members.length || parts.some(isNaN)) { notify(`Give ${members.length} numbers.`); return; }
      const sum = parts.reduce((a, b) => a + b, 0);
      const ratios = {};
      members.forEach((l, i) => { ratios[l.id] = parts[i] / sum; });
      await command('POST', `/mix/${mixed.mix.group}/ratios`, { ratios });
      return;
    }
    if (sel.length < 2) { notify('Select at least two drinks to link them as a mix.'); return; }
    await command('POST', '/mix', { line_ids: sel.map(l => l.id) });
  }

  // ---- courses ---------------------------------------------------------
  function courseNames() {
    if (!ORDER || !ORDER.courses) return null;
    const n = ORDER.courses.names;
    return Object.keys(n).map(Number).sort((a, b) => a - b).filter(k => k <= ORDER.courses.max).map(k => ({ no: k, name: n[k] }));
  }
  function renderCourseStrip() {
    let strip = document.getElementById('courseStrip');
    const list = courseNames();
    if (!list) { if (strip) strip.remove(); return; }   // courses are gated off entirely for this order type
    if (!strip) {
      strip = document.createElement('div');
      strip.id = 'courseStrip';
      strip.className = 'course-strip';
      ticketItemsEl.parentNode.insertBefore(strip, ticketItemsEl);
    }
    const held = heldCourses();
    const many = STATE.guests.length > 1;
    // Each guest's courses are fired on their own: one guest can start with a drink while another waits for dessert.
    const fireBtns = held.map(h => `<button type="button" class="course-strip__fire" data-fire-no="${h.no}" data-fire-guest="${h.guest}" title="Sends ${many ? 'Guest ' + h.guest + "'s " : ''}${esc(h.name)}, and any earlier course still waiting${many ? ' for this guest' : ''}">Fire ${esc(h.name)}${many ? ' · Guest ' + h.guest : ''} (${h.count})</button>`).join('');
    const tableWide = many ? [...new Set(held.map(h => h.no))].filter(no => held.filter(h => h.no === no).length > 1)
      .map(no => `<button type="button" class="course-strip__fire is-all" data-fire-no="${no}" title="Sends this course for every guest">Fire ${esc((ORDER.courses.names || {})[no] || 'Course ' + no)} · all guests</button>`).join('') : '';
    strip.innerHTML = '<span>Course:</span>' + list.map(c => `<button type="button" data-course-no="${c.no}">${esc(c.name)}</button>`).join('') + fireBtns + tableWide;
    strip.querySelectorAll('[data-course-no]').forEach(b => b.addEventListener('click', async () => {
      const items = STATE.items.filter(i => STATE.selectedIds.has(i.id) && !i.isComment && i.state === 'new');
      if (!items.length) { notify('Select unsent items, then choose their course.'); return; }
      if (!guardEdit()) return;
      await eachSelected(items, i => command('PATCH', `/items/${i.id}`, { course_no: Number(b.dataset.courseNo) }));
    }));
    strip.querySelectorAll('[data-fire-no]').forEach(b => b.addEventListener('click', () => fireCourseNo(Number(b.dataset.fireNo), b.dataset.fireGuest ? Number(b.dataset.fireGuest) : null)));
  }

  // Courses with unsent items that come after the course already fired: these wait for the waiter (or the kitchen) to fire them.
  function heldCourses() {
    if (!ORDER || !ORDER.courses) return [];
    const byGuest = ORDER.courses.fired_by_guest || {};
    const base = Number(ORDER.courses.fired) || 0;
    const counts = {};
    STATE.items.filter(i => i.state === 'new' && !i.isComment && i.course_no).forEach(i => {
      const fired = Math.max(base, Number(byGuest[i.guest]) || 0);
      if (i.course_no > fired) { const k = i.guest + ':' + i.course_no; counts[k] = (counts[k] || 0) + 1; }
    });
    const names = ORDER.courses.names || {};
    return Object.keys(counts).map(k => { const [g, no] = k.split(':').map(Number); return { guest: g, no, name: names[no] || ('Course ' + no), count: counts[k] }; })
      .sort((a, b) => a.guest - b.guest || a.no - b.no);
  }
  function heldCourseNo(courseName) {
    const h = heldCourses().find(x => x.name === courseName);
    return h ? h.no : 0;
  }
  async function fireCourseNo(no, guest) {
    if (!guardEdit()) return;
    const r = await command('POST', '/fire-course', guest ? { course_no: no, guest } : { course_no: no });
    if (r && r.print_job) leaveAfterSend(r.print_job, 'Course sent to the kitchen.');
  }

  // =================================================================
  // TICKET rendering (guest view / course view) — now state-driven
  // =================================================================
  function itemRightSideHTML(item, mode) {
    if (item.isComment) return '';
    if (item.timer && item.state !== 'new') return `<span class="timer-tag">${item.timer}</span>`;
    if (item.state === 'served') return `<span class="price">${cur()} ${item.lineTotal.toFixed(2)}</span>`;
    if (item.state === 'new') return `<span class="queued-tag">New · ${mode === 'course' ? 'Guest ' + item.guest : item.course}</span>`;
    return mode === 'course'
      ? `<span class="guest-tag">Guest ${item.guest}</span>`
      : `<span class="queued-tag">${item.course}</span>`;
  }

  function itemRowHTML(item, mode) {
    if (item.isComment) {
      return `<div class="item-row is-modifier" style="cursor:default;"><span class="name" style="color:var(--ink-600);">💬 ${item.name}</span></div>`;
    }
    const nameHTML = `${item.discounted || item.flyer ? `<span class="pct-glyph" title="Discounted">${item.flyer ? esc((ORDER && ORDER.adjustments.find(a => a.kind === 'flyer') || {}).code || 'FL') : '%'}</span>` : ''}${item.allergen ? WARN_ICON : ''}${item.qtyLabel ? `<span class="qty-badge">${item.qtyLabel}</span>` : (item.qty > 1 ? `<span class="qty-badge">${item.qty}</span>` : '')}${item.name}`;
    const modifiersHTML = (item.modifiers || []).map(m => `
      <div class="item-row is-modifier"><span class="name">${m}</span></div>
    `).join('');
    const notesHTML = ((STATE.notes || {})[item.id] || []).map(n => `
      <div class="item-row is-modifier" style="cursor:default;"><span class="name" style="color:var(--ink-600);">💬 ${esc(n.name)}</span></div>
    `).join('');
    const servedClass = item.state === 'served' ? 'is-served' : '';
    const hiddenClass = (STATE.hideServed && item.state === 'served') ? 'is-hidden-served' : '';
    const selectedClass = STATE.selectedIds.has(item.id) ? 'is-selected' : '';
    return `
      <div class="item-row ${servedClass} ${hiddenClass} ${selectedClass}" data-item-id="${item.id}">
        <span class="name">${nameHTML}</span>
        ${itemRightSideHTML(item, mode)}
      </div>
      ${modifiersHTML}${notesHTML}
    `;
  }

  function renderByGuest() {
    const guests = [...new Set(STATE.items.map(i => i.guest))].sort((a, b) => a - b);
    if (!guests.length) return '';
    return guests.map(g => `
      <div class="course-group">
        <div class="course-head" data-guest-header="${g}">Guest ${g}</div>
        ${STATE.items.filter(i => i.guest === g).map(i => itemRowHTML(i, 'guest')).join('')}
      </div>
    `).join('');
  }

  function renderByCourse() {
    const order = courseNames() ? courseNames().map(c => c.name) : COURSE_ORDER;
    const coursesPresent = order.filter(c => STATE.items.some(i => i.course === c));
    return coursesPresent.map((c, idx) => `
      <div class="course-group">
        <div class="course-head is-collapsible ${idx === 1 ? 'is-accent' : ''}" data-course="${c}">
          <span>${c}</span>
          <span class="course-head__actions">
            ${heldCourseNo(c) ? `<svg data-fire-course-head="${heldCourseNo(c)}" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><title>Fire this course to the kitchen</title><path d="M4 19h16"/><path d="M6 19V9a6 6 0 0 1 12 0v10"/></svg>` : ''}
            <svg class="course-head__chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
          </span>
        </div>
        ${STATE.items.filter(i => i.course === c).map(i => itemRowHTML(i, 'course')).join('')}
      </div>
    `).join('');
  }

  function calcSubtotal() {
    return ORDER ? Number(ORDER.totals.subtotal) : 0;
  }

  function renderTotals() {
    const subtotal = calcSubtotal();
    const prepayment = ORDER && ORDER.payment ? Number(ORDER.payment.paid) : 0;   // paid so far (part payments); "Advance payment" belongs to Reservations and Banqueting only
    const total = ORDER ? Number(ORDER.totals.total) : 0;   // computed by the server (TotalsService)

    const adj = (ORDER && ORDER.adjustments) || [];
    const canRemove = ORDER && ORDER.permissions && (ORDER.permissions.discount || ORDER.permissions.guest_card) && !READ_ONLY;
    const adjHTML = adj.filter(a => !(a.system && Number(a.amount) === 0)).map(a => `
      <div class="adj-row ${a.system ? 'is-system' : ''}">
        <span>${a.line ? '↳ ' : ''}${esc(a.label || a.kind)}${a.math === 'percent' ? ' ' + a.value + '%' : ''}</span>
        <span>${a.math === 'price_category' ? 'prices' : (a.sign > 0 ? '+' : '−') + cur() + ' ' + Number(a.amount).toFixed(2)}
          ${a.removable && canRemove ? `<button class="adj-x" data-adj="${a.id}" title="Remove">✕</button>` : ''}</span>
      </div>`).join('');
    const who = ((ORDER && ORDER.bindings) || []).map(b => `<div class="adj-row"><span>👤 ${esc(b.name)}</span><span>${b.card ? esc(b.card) : ''}
      ${canRemove ? `<button class="adj-x" data-bind="${b.id}" title="Remove guest">✕</button>` : ''}</span></div>`).join('');

    ticketTotalsEl.innerHTML = `
      ${who}${adjHTML}
      <div class="totals-row is-editable" id="adjRow"><span>Discount / Surcharge…</span><span></span></div>
      <div class="totals-row"><span>Subtotal</span><span>${cur()} ${subtotal.toFixed(2)}</span></div>
      <div class="totals-grand" id="totalRow">
        <span class="label">Total</span>
        <span class="value">${cur()} ${total.toFixed(2)}</span>
      </div>
      ${prepayment > 0 ? `<div class="totals-row"><span>Paid so far</span><span>${cur()} ${prepayment.toFixed(2)}</span></div><div class="totals-row"><span>Balance due</span><span>${cur()} ${Math.max(0, total - prepayment).toFixed(2)}</span></div>` : ''}
    `;

    document.getElementById('adjRow').addEventListener('click', () => discountMenu());
    ticketTotalsEl.querySelectorAll('[data-adj]').forEach(el => el.addEventListener('click', () => removeAdjustment(Number(el.dataset.adj))));
    ticketTotalsEl.querySelectorAll('[data-bind]').forEach(el => el.addEventListener('click', () => unbindGuest(Number(el.dataset.bind))));
    document.getElementById('totalRow').addEventListener('click', () => {
      STATE.showPrices = !STATE.showPrices;
      quickMenu.classList.toggle('show-prices', STATE.showPrices);
    });

    return total;
  }

  function renderTicket() {
    saveUi();
    if (!STATE.items.length) {
      ticketItemsEl.innerHTML = `<div class="ticket__empty">No items yet — tap something from the menu to start this order.</div>`;
    } else {
      ticketItemsEl.innerHTML = STATE.groupMode === 'course' ? renderByCourse() : renderByGuest();
    }
    renderTotals();
    updateGuestCountBadge();

    if (STATE.groupMode === 'course') {
      ticketItemsEl.querySelectorAll('.course-head.is-collapsible').forEach(head => {
        head.addEventListener('click', (ev) => {
          const fireIcon = ev.target.closest('[data-fire-course-head]');
          if (fireIcon) { ev.stopPropagation(); fireCourseNo(Number(fireIcon.dataset.fireCourseHead)); return; }
          head.classList.toggle('is-collapsed');
          head.closest('.course-group').classList.toggle('is-collapsed');
        });
      });
    }

    ticketItemsEl.querySelectorAll('.item-row[data-item-id]').forEach(row => {
      row.addEventListener('click', () => {
        const id = Number(row.dataset.itemId);
        if (STATE.selectedIds.has(id)) STATE.selectedIds.delete(id);
        else STATE.selectedIds.add(id);
        row.classList.toggle('is-selected');
      });
    });

    ticketItemsEl.querySelectorAll('[data-guest-header]').forEach(header => {
      header.addEventListener('click', () => {
        const g = Number(header.dataset.guestHeader);
        const idsForGuest = STATE.items.filter(i => i.guest === g).map(i => i.id);
        const allSelected = idsForGuest.every(id => STATE.selectedIds.has(id));
        idsForGuest.forEach(id => allSelected ? STATE.selectedIds.delete(id) : STATE.selectedIds.add(id));
        renderTicket();
      });
    });
  }

  viewToggleBtn.addEventListener('click', () => {
    STATE.groupMode = STATE.groupMode === 'course' ? 'guest' : 'course';
    viewToggleBtn.classList.toggle('is-active', STATE.groupMode === 'course');
    viewToggleBtn.title = STATE.groupMode === 'course'
      ? 'Showing items by course — click to group by guest'
      : 'Showing items by guest — click to group by course';
    renderTicket();
  });

  // =================================================================
  // ORDER-INFO BAR: select all / hide served
  // =================================================================
  selectAllBtn.addEventListener('click', () => {
    const allIds = STATE.items.filter(i => !i.isComment).map(i => i.id);
    const allSelected = allIds.every(id => STATE.selectedIds.has(id));
    if (allSelected) STATE.selectedIds.clear();
    else allIds.forEach(id => STATE.selectedIds.add(id));
    selectAllBtn.classList.toggle('is-active', !allSelected);
    renderTicket();
  });

  hideServedBtn.addEventListener('click', () => {
    STATE.hideServed = !STATE.hideServed;
    hideServedBtn.classList.toggle('is-active', STATE.hideServed);
    renderTicket();
  });

  // =================================================================
  // TICKET TOOLBAR: +, -, 123, split, more, delete
  // =================================================================
  function selectedItems() {
    return STATE.items.filter(i => STATE.selectedIds.has(i.id));
  }

  const lines = () => selectedItems().filter(i => !i.isComment);

  // Run one command per selected line, in order (each response replaces the ticket).
  async function eachSelected(list, fn) {
    for (const item of list) { await fn(item); }
  }

  // Repeat an item already sent to the kitchen: same size, modifiers, course and guest, as a new line that has not been sent. The waiter can then
  // change the copy (select it and use Modifiers). Weighed items are repeated on the scale, so they are skipped.
  async function repeatSelectedFlow() {
    if (!guardEdit()) return;
    const list = lines().filter(l => !l.weighed);
    if (!list.length) { PosModal.alert({ title: 'Repeat item', message: 'Select the item to repeat first. Weighed items are weighed again instead.' }); return; }
    await eachSelected(list, async (l) => {
      const raw = rawLine(l.id); if (!raw || !raw.item_id) return;
      const cat = ITEM_BY_ID.get(raw.item_id);
      const body = { item_id: raw.item_id, guest: raw.guest || STATE.activeGuest, qty: raw.qty, modifiers: (raw.modifiers || []).filter(m => m.option_id).map(m => ({ option_id: m.option_id, qty: m.qty || 1, half: m.half || 0 })) };
      const sz = cat ? sizeId(cat, raw.size) : null; if (sz) body.size_id = sz;
      if (raw.split_item_id) body.split_item_id = raw.split_item_id;
      if (raw.course_no) body.course_no = raw.course_no;
      await command('POST', '/items', body);
    });
  }

  document.getElementById('toolAdd').addEventListener('click', async () => {
    const items = lines();
    if (!items.length || !guardEdit()) return;
    if (items.some(i => i.weighed)) { notify('Weighed items take a weight: use the 123 button.'); return; }
    await eachSelected(items, i => command('PATCH', `/items/${i.id}`, { qty: i.qty + 1 }));
  });

  async function deleteLines(items, extra) {
    await eachSelected(items, i => command('DELETE', `/items/${i.id}`, extra || {}));
  }

  document.getElementById('toolRemove').addEventListener('click', async () => {
    const items = lines();
    if (!items.length || !guardEdit()) return;
    const dropping = items.filter(i => i.qty - 1 < 0.001);
    const keeping = items.filter(i => i.qty - 1 >= 0.001);
    const reason = await askReasonIfSent(dropping, 'removing them');
    if (reason === null) { notify('A reason is needed to remove an item that was already sent.'); return; }
    await eachSelected(keeping, i => command('PATCH', `/items/${i.id}`, { qty: i.qty - 1 }));
    await deleteLines(dropping, reason);
  });

  document.getElementById('toolQty').addEventListener('click', async () => {
    const items = lines();
    if (!items.length) { PosModal.alert({ title: 'Quantity', message: 'Select an item first.' }); return; }
    if (!guardEdit()) return;
    const w = items.find(i => i.weighed);
    if (w) {
      const raw = rawLine(w.id), cat = ITEM_BY_ID.get(raw.item_id);
      if (w.state === 'new') openWeigh(cat, w.id);
      else if (cat.adjustAfterCook) adjustAfterCook(raw, cat);
      else notify('This weighed item was already sent and cannot be re-weighed.');
      return;
    }
    const val = await PosModal.number({
      title: 'Set quantity', label: items.length === 1 ? items[0].name : items.length + ' items', value: items[0].qty, decimals: 2, min: 0,
      presets: ['1', '2', '3', '4', '5', '6', '10'], okLabel: 'Set', message: 'Enter 0 to remove the item.',
    });
    if (val === null) return;
    const num = parseFloat(val);
    if (isNaN(num) || num < 0) return;
    if (num === 0) {
      const reason = await askReasonIfSent(items, 'removing them');
      if (reason === null) { notify('A reason is needed to remove an item that was already sent.'); return; }
      await deleteLines(items, reason);
    } else {
      await eachSelected(items, i => command('PATCH', `/items/${i.id}`, { qty: num }));
    }
  });

  document.getElementById('toolSplit').addEventListener('click', async () => {
    const items = lines();
    if (!items.length) { PosModal.alert({ title: 'Move to guest', message: 'Select one or more items to move to another guest.' }); return; }
    if (!guardEdit()) return;
    const val = await PosModal.number({
      title: 'Move to guest', label: items.length === 1 ? items[0].name : items.length + ' items', value: STATE.activeGuest, decimals: 0, min: 1,
      presets: STATE.guests.map(String).concat([String(Math.max(...STATE.guests) + 1) + ' (new)']).map(x => x.replace(' (new)', '')), okLabel: 'Move',
      message: 'Guest number to move the selected item(s) to.',
    });
    if (val === null) return;
    const guestNum = parseInt(val, 10);
    if (isNaN(guestNum) || guestNum < 1) return;
    if (!STATE.guests.includes(guestNum)) {
      if (guestNum !== Math.max(...STATE.guests) + 1) { notify(`There is no guest ${guestNum} on this order.`); return; }
      if (!(await command('POST', '/guests', {}))) return;
    }
    await eachSelected(items, i => command('PATCH', `/items/${i.id}`, { guest: guestNum }));
  });

  document.getElementById('toolDelete').addEventListener('click', async () => {
    const items = selectedItems();
    if (!items.length) { PosModal.alert({ title: 'Delete', message: 'Select an item first.' }); return; }
    if (!guardEdit()) return;
    const names = items.slice(0, 4).map(i => '• ' + (i.qty !== 1 ? i.qty + ' × ' : '') + i.name).join('\n') + (items.length > 4 ? `\n… and ${items.length - 4} more` : '');
    if (!(await PosModal.confirm({ title: items.length === 1 ? 'Delete this item?' : `Delete ${items.length} items?`, message: names, okLabel: 'Delete', danger: true }))) return;
    const reason = await askReasonIfSent(items, 'deleting them');
    if (reason === null) { notify('A reason is needed to delete an item that was already sent.'); return; }
    STATE.selectedIds.clear();
    await deleteLines(items, reason);
  });

  document.getElementById('btnSend').addEventListener('click', async () => {
    if (!guardEdit()) return;
    if (ORDER && ORDER.type === 'quick_service') { cashRegister(); return; }   // quick service is paid first; payment sends it to the kitchen
    const r = await command('POST', '/fire', {});
    if (r && r.print_job) leaveAfterSend(r.print_job);
  });

  // Where a finished order leaves to: the layout it was taken from (floor plan for a table, tabs, take-out list), never the main menu.
  // Quick service has no layout, so it returns to the menu where the next order starts.
  function layoutFor(type) { return { table: 'dine-in', tab: 'tabs', take_out: 'take-out-orders' }[type] || 'menu'; }

  // Sending is the end of taking an order: go straight back to where the waiter came from (the floor plan for a table).
  function leaveAfterSend(job, what, pending) {
    what = what || 'Sent to the kitchen.';
    const note = job.status === 'printed' ? what : what + ' ' + (pending || 'The kitchen screen has it; the printer has not confirmed yet.');
    try { sessionStorage.setItem('posFlash', note); } catch (e) { /* private mode: the redirect still happens */ }
    const back = ORDER && ORDER.type === 'quick_service' ? null : layoutFor(ORDER && ORDER.type);
    const go = () => { if (back) window.location.href = back; else notify(note); };
    // A kitchen order (KOT) never opens on screen. A bill opens only when the on-screen preview is switched on (Templates screen).
    const isBill = /^Bill /.test(what);
    if (isBill && window.DocViewer && ORDER && job && job.id) {
      DocViewer.openIf('bill', ORDER.id, { jobId: job.id, title: 'Bill', onClose: go }).then(opened => { if (!opened) go(); });
      return;
    }
    go();
  }

  async function closeOrder() {
    if (!ORDER) return;
    const hasItems = STATE.items.some(i => !i.isComment);
    let reason = '';
    if (hasItems) {
      reason = (await PosModal.text({ title: 'Close without payment', message: 'Manager only. This order has items and no payment will be recorded.', required: true, requiredMessage: 'A reason is required.', presets: ['Walked out', 'Comp by manager', 'Staff meal', 'Entered by mistake'], okLabel: 'Close order' })) || '';
      if (reason.trim().length < 3) { notify('A reason is required to close an order that has items.'); return; }
    }
    try {
      const res = await fetch('api/orders/close', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Idempotency-Key': newKey() },
        body: JSON.stringify({ order_id: ORDER.id, revision: ORDER.revision, reason: reason.trim() }),
      });
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.ok) { window.location.href = layoutFor(ORDER && ORDER.type); return; }
      if (data.code === 'REVISION_CONFLICT' && data.order) applyOrder(data.order);
      notify(data.error || 'The order was not closed.');
    } catch (e) {
      notify('Not closed: the connection was lost. Check the order and try again.');
    }
  }

  // =================================================================
  // PHASE 6: guests, splitting, dividing, guest bills, transfers, merges
  // The server enforces every rule and permission; these dialogs only collect choices.
  // =================================================================
  function dialog(title, bodyHTML, buttons) {
    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'modal-overlay is-open';
      ov.innerHTML = `<div class="modal-card"><div class="modal-card__body"><div class="detail-title">${esc(title)}</div><div class="dlg-body">${bodyHTML}</div></div>
        <div class="modal-card__footer">${buttons.map((b, i) => `<button data-i="${i}" class="${b.cancel ? 'cancel-btn' : ''}">${esc(b.label)}</button>`).join('')}</div></div>`;
      document.body.appendChild(ov);
      const done = (b) => {
        const data = {};
        ov.querySelectorAll('[data-name]').forEach(el => { data[el.dataset.name] = el.type === 'checkbox' ? el.checked : el.value; });
        ov.querySelectorAll('[data-multi]').forEach(el => { (data[el.dataset.multi] = data[el.dataset.multi] || []); if (el.checked) data[el.dataset.multi].push(Number(el.value)); });
        ov.remove();
        resolve({ value: b ? b.value : null, data });
      };
      ov.querySelectorAll('.modal-card__footer button').forEach(el => el.addEventListener('click', () => done(buttons[Number(el.dataset.i)])));
      ov.addEventListener('click', e => { if (e.target === ov) done(null); });
    });
  }
  const OK = (label) => ({ label: label || 'OK', value: 'ok' });
  const CANCEL = { label: 'Cancel', value: null, cancel: true };
  const opts = (list, sel) => list.map(([v, l]) => `<option value="${esc(v)}" ${String(v) === String(sel) ? 'selected' : ''}>${esc(l)}</option>`).join('');
  const field = (label, html) => `<label class="dlg-field"><span>${esc(label)}</span>${html}</label>`;

  async function askPin(message) {
    const pin = await PosModal.pin({ message });
    return pin ? pin.trim() : null;
  }

  let REASONS = null;
  async function loadReasons() {
    if (REASONS) return REASONS;
    const res = await fetch('api/deletion-reasons', { headers: { Accept: 'application/json' } });
    const d = await res.json().catch(() => ({}));
    REASONS = d.reasons || [];
    return REASONS;
  }

  // Unsent items go quietly. Sent ones need a configured reason, a comment where required and who bears the cost.
  async function askReasonIfSent(items, verb) {
    if (!items.some(i => i.state !== 'new')) return {};
    const reasons = await loadReasons();
    const staff = (await getTargets()).waiters || [];
    const r = await dialog(`Reason for ${verb}`, `
      <p>Some of these items were already sent to the kitchen.</p>
      ${field('Reason', `<select data-name="reason_code" id="rsn">${opts(reasons.map(x => [x.code, x.name]))}</select>`)}
      ${field('Comment', '<textarea data-name="comment" rows="2"></textarea>')}
      <div id="woBox">${field('Who bears the cost', `<select data-name="wo_type">${opts([['house', 'The house'], ['waiter', 'The waiter who opened the order'], ['employee', 'Another employee']])}</select>`)}
      ${field('Employee', `<select data-name="wo_staff">${opts(staff.map(s => [s.id, s.name]))}</select>`)}</div>
      <small>Only reasons that write stock off ask who pays.</small>`, [OK('Delete'), CANCEL]);
    if (!r.value) return null;
    const reason = reasons.find(x => x.code === r.data.reason_code);
    const out = { reason_code: r.data.reason_code, comment: r.data.comment || '' };
    if (reason && reason.writes_off_stock) out.write_off = { type: r.data.wo_type, staff_id: Number(r.data.wo_staff) || undefined };
    return out;
  }

  let TARGETS = null;
  async function getTargets(force) {
    if (!ORDER) return {};
    if (TARGETS && !force && TARGETS.orderId === ORDER.id) return TARGETS;
    const res = await fetch(`api/orders/${ORDER.id}/transfer-targets`, { headers: { Accept: 'application/json' } });
    const d = await res.json().catch(() => ({}));
    TARGETS = Object.assign({ orderId: ORDER.id }, d.ok ? d : {});
    return TARGETS;
  }

  function goToOrder(id) { window.location.href = 'order-screen?order=' + id; }

  // ---- guests ---------------------------------------------------------
  async function changeGuestCount() {
    if (!guardEdit()) return;
    const v = await PosModal.number({ title: 'Number of guests', value: STATE.guests.length, decimals: 0, min: 1, max: 99, presets: ['1', '2', '3', '4', '5', '6', '8', '10'], okLabel: 'Set' });
    const n = parseInt(v, 10);
    if (v === null || isNaN(n)) return;
    const r = await command('POST', '/guest-count', { count: n });
    if (r && r.notices) r.notices.forEach(notify);
  }

  async function deleteGuestFlow() {
    if (!guardEdit()) return;
    if (STATE.guests.length < 2) { notify('An order needs at least one guest.'); return; }
    const r = await dialog('Delete guest', field('Guest', `<select data-name="g">${opts(STATE.guests.map(g => [g, 'Guest ' + g]), STATE.activeGuest)}</select>`)
      + '<p>Delete discards the guest\'s items. Transfer moves them to another guest.</p>',
      [{ label: 'Delete items', value: 'delete' }, { label: 'Transfer items', value: 'transfer' }, CANCEL]);
    if (!r.value) return;
    const g = Number(r.data.g);
    let body = { mode: r.value };
    if (r.value === 'delete') {
      const sent = STATE.items.filter(i => i.guest === g && i.state !== 'new');
      const extra = await askReasonIfSent(sent, 'deleting this guest\'s items');
      if (extra === null) return;
      Object.assign(body, extra);
    }
    await command('DELETE', `/guests/${g}`, body);
  }

  // ---- split one serving ----------------------------------------------
  async function splitItemFlow() {
    if (!guardEdit()) return;
    const sel = lines();
    if (sel.length !== 1) { notify('Select one item to split.'); return; }
    const l = sel[0];
    const guests = STATE.guests.map(g => `<label class="dlg-check"><input type="checkbox" data-multi="guests" value="${g}" checked> Guest ${g}</label>`).join('');
    const r = await dialog(`Split ${l.name}`, `
      ${field('Method', `<select data-name="mode" id="spMode">${opts([['guests', 'Equally among guests'], ['parts', 'Into several equal parts (under this guest)'], ['unequal', 'Into two unequal parts']])}</select>`)}
      <div><div>Guests sharing:</div>${guests}</div>
      ${field('Divisor (2 to 9)', '<input type="number" data-name="divisor" min="2" max="9" value="3">')}
      ${field('First part (quantity)', `<input type="number" step="0.001" data-name="first" value="${(l.qty / 2).toFixed(3)}">`)}
      <small>Quantity ${l.qty}. The smallest portion is 0.001. Modifiers are shared across the parts.</small>`, [OK('Split'), CANCEL]);
    if (!r.value) return;
    const body = { mode: r.data.mode };
    if (r.data.mode === 'guests') body.guests = r.data.guests;
    if (r.data.mode === 'parts') body.divisor = Number(r.data.divisor);
    if (r.data.mode === 'unequal') body.first_part = Number(r.data.first);
    const res = await command('POST', `/items/${l.id}/split`, body);
    if (res && res.notices) res.notices.forEach(notify);
    if (res && res.split && res.split.warnings) res.split.warnings.forEach(notify);
  }

  // ---- divide an order among guests -------------------------------------
  let divideState = { from: 1, to: 2 };
  async function divideFlow() {
    if (!guardEdit()) return;
    if (STATE.guests.length < 2) { notify('Add a guest first.'); return; }
    divideState.from = STATE.activeGuest;
    divideState.to = STATE.guests.find(g => g !== divideState.from);
    const ov = document.createElement('div');
    ov.className = 'modal-overlay is-open';
    document.body.appendChild(ov);
    const close = () => ov.remove();

    const render = () => {
      const lns = STATE.items.filter(i => !i.isComment && i.guest === divideState.from);
      ov.innerHTML = `<div class="modal-card" style="max-width:560px"><div class="modal-card__body">
        <div class="detail-title">Divide order among guests</div>
        <div class="builder-row">
          ${field('From', `<select id="dvFrom">${opts(STATE.guests.map(g => [g, 'Guest ' + g]), divideState.from)}</select>`)}
          ${field('To', `<select id="dvTo">${opts(STATE.guests.filter(g => g !== divideState.from).map(g => [g, 'Guest ' + g]), divideState.to)}</select>`)}
          <button type="button" id="dvAddGuest">+ Guest</button>
        </div>
        ${lns.length ? lns.map(l => `<div class="modifier-option dv-row">
            <label class="dlg-check"><input type="checkbox" data-dv="${l.id}"> ${esc(l.name)} <small>× ${l.qty}${l.weighed ? ' kg' : ''}</small></label>
            <span><input type="number" step="0.001" min="0.001" max="${l.qty}" value="1" data-qty="${l.id}" style="width:70px" ${l.weighed ? 'disabled' : ''}>
            <button type="button" data-move="${l.id}">Move</button></span></div>`).join('') : '<p>No items under this guest.</p>'}
        <div class="builder-row">
          ${field('Move this many of each ticked item', '<input type="number" step="0.001" min="0.001" value="1" id="dvEach" style="width:80px">')}
          <button type="button" id="dvEachBtn">Move one each</button>
          <span id="dvCap" class="mod-wizard-step"></span>
        </div>
        ${STATE.items.some(i => i.guest === divideState.from && !i.isComment) ? '' : ''}
        <small>Half-and-half, weighed and mixed items move whole.</small></div>
        <div class="modal-card__footer"><button id="dvClose" class="cancel-btn">Done</button></div></div>`;
      const q = s => ov.querySelector(s);
      const checked = () => [...ov.querySelectorAll('[data-dv]:checked')].map(c => Number(c.dataset.dv));
      const cap = () => {
        const ids = checked(); const sel = lns.filter(l => ids.includes(l.id));
        const c = sel.length ? Math.min(...sel.map(l => l.qty)) : null;
        const want = parseFloat(q('#dvEach').value) || 1;
        q('#dvCap').textContent = c === null ? '' : (want > c ? `Capped at ${c}: the smallest quantity among the ticked items.` : `Up to ${c} each.`);
      };
      ov.addEventListener('input', cap); ov.addEventListener('change', cap); cap();
      q('#dvFrom').addEventListener('change', e => { divideState.from = Number(e.target.value); divideState.to = STATE.guests.find(g => g !== divideState.from); render(); });
      q('#dvTo').addEventListener('change', e => { divideState.to = Number(e.target.value); });
      q('#dvClose').addEventListener('click', close);
      q('#dvAddGuest').addEventListener('click', async () => { if (await command('POST', '/guests', {})) { divideState.to = Math.max(...STATE.guests); render(); } });
      ov.querySelectorAll('[data-move]').forEach(b => b.addEventListener('click', async () => {
        const id = Number(b.dataset.move);
        const qty = parseFloat(q(`[data-qty="${id}"]`).value);
        const r = await command('POST', '/divide', { to_guest: Number(q('#dvTo').value), moves: [{ line_id: id, qty }] });
        if (r && r.notices) r.notices.forEach(notify);
        render();
      }));
      q('#dvEachBtn').addEventListener('click', async () => {
        const ids = checked();
        if (!ids.length) { notify('Tick the items to move.'); return; }
        const r = await command('POST', '/divide', { to_guest: Number(q('#dvTo').value), line_ids: ids, each: parseFloat(q('#dvEach').value) || 1 });
        if (r && r.divide && r.divide.capped) notify(`Moved ${r.divide.moved_each} of each: capped by the smallest quantity (${r.divide.cap}).`);
        if (r && r.notices) r.notices.forEach(notify);
        render();
      });
    };
    render();
  }

  // ---- guest bills --------------------------------------------------------
  async function guestBillFlow() {
    if (!ORDER) return;
    const billed = new Set((ORDER.guest_bills || []).flatMap(b => b.guests));
    const withItems = STATE.guests.filter(g => STATE.items.some(i => i.guest === g && !i.isComment) && !billed.has(g));
    if (!withItems.length) { notify(billed.size ? 'Every guest already has a bill. Void it (More > Void guest bill) to change the order.' : 'There is nothing to bill yet.'); return; }
    const r = await dialog('Guest bill', `<div>${withItems.map(g => `<label class="dlg-check"><input type="checkbox" data-multi="guests" value="${g}" checked> Guest ${g}</label>`).join('')}</div>
      <label class="dlg-check"><input type="checkbox" data-name="isolate"> Move the ticked guests to their own order</label>
      <small>Printing a bill also sends anything new to the kitchen. Once printed, discounts and deletions are blocked until the bill is voided.</small>`, [OK('Print bill'), CANCEL]);
    if (!r.value) return;
    const res = await command('POST', '/guest-bill', { guests: r.data.guests, isolate: !!r.data.isolate });
    afterBill(res);
  }

  function afterBill(res) {
    if (!res || !res.bill) return;
    if (res.order_id) { goToOrder(res.order_id); return; }   // one guest was moved to their own order: that is the one to pay
    leaveAfterSend(res.print_job, 'Bill ' + res.bill.total + ' printed. The table is gold until it is paid or voided.', 'The printer has not confirmed it yet; see Tools.');
  }

  // The Guest Bill button: one tap prints the bill for everyone still unbilled; "Choose guests" opens the guest picker.
  async function guestBillButton() {
    if (!ORDER) return;
    const billed = new Set((ORDER.guest_bills || []).flatMap(b => b.guests));
    const open = STATE.guests.filter(g => STATE.items.some(i => i.guest === g && !i.isComment) && !billed.has(g));
    if (!open.length) { notify(billed.size ? 'The bill is already printed. Void it (More > Void guest bill) to change the order.' : 'There is nothing to bill yet.'); return; }
    if (ORDER.type === 'quick_service') { cashRegister(); return; }   // pay first: the kitchen gets the order when it is paid
    const r = await dialog('Guest bill', `<p>Print the bill for ${open.length === 1 ? 'guest ' + open[0] : 'all ' + open.length + ' guests'}?</p>
      <small>Anything not yet sent goes to the kitchen first. After printing, the table turns gold and new items, discounts and deletions are blocked until the bill is voided.</small>`,
      [{ label: 'Print bill', value: 'all' }].concat(open.length > 1 ? [{ label: 'Choose guests…', value: 'choose' }] : []).concat(!billed.size ? [{ label: 'Split evenly…', value: 'even' }] : []).concat([CANCEL]));
    if (r.value === 'choose') { guestBillFlow(); return; }
    if (r.value === 'even') { splitEvenFlow(); return; }
    if (r.value !== 'all') return;
    afterBill(await command('POST', '/guest-bill', {}));
  }
  async function splitEvenFlow() {
    const n0 = Math.max(2, (STATE.guests || []).length);
    const r = await dialog('Split the bill evenly', `<p>Every item is shared equally and a separate bill is printed for each share. The bills add up to the total to the cent.</p>`
      + field('Number of bills', `<input data-name="n" type="number" min="2" max="20" value="${n0}" inputmode="numeric">`) + '<small>Needs the split right; a manager can confirm with a PIN.</small>', [OK('Split and print'), CANCEL]);
    if (!r.value) return;
    const n = Math.round(Number(r.data.n));
    if (!(n >= 2 && n <= 20)) { notify('Choose between 2 and 20 bills.'); return; }
    const res = await command('POST', '/guest-bill/split', { parts: n });
    if (res && res.bills) notify(res.bills.length + ' bills printed: ' + res.bills.map(b => b.total).join(', ') + '. Pay each guest from the checkout screen.');
  }
  document.getElementById('btnGuestBill').addEventListener('click', guestBillButton);

  async function voidBillFlow() {
    if (!ORDER || !(ORDER.guest_bills || []).length) { notify('No guest bill is printed for this order.'); return; }
    const reason = await PosModal.text({ title: 'Void guest bill', message: 'The table goes back to normal and the bill can be printed again.', required: true, requiredMessage: 'A reason is required.', presets: ['Printed for the wrong guest', 'Guest added items', 'Guest changed payment method', 'Wrong total'], okLabel: 'Void bill', maxLength: 200 });
    if (!reason || reason.trim().length < 3) { if (reason !== null) notify('A reason is required.'); return; }
    await command('POST', '/guest-bill/void', { reason: reason.trim() });
  }

  // ---- transfers --------------------------------------------------------------
  const tableOpts = (t, onlyFree) => (t.tables || []).filter(x => !onlyFree || x.free || x.in_group).map(x => [x.id, `${x.label}${x.free ? '' : ' (taken)'}`]);

  async function changeWaiterFlow() {
    if (!guardEdit()) return;
    const t = await getTargets(true);
    const list = (t.waiters || []).filter(w => w.id !== ORDER.waiter.id);
    if (!list.length) { notify('No other clocked-in employee can take orders.'); return; }
    const r = await dialog('Change waiter', field('New waiter', `<select data-name="w">${opts(list.map(w => [w.id, w.name]))}</select>`), [OK('Transfer'), CANCEL]);
    if (r.value) await command('POST', '/transfer/waiter', { waiter_id: Number(r.data.w) });
  }

  async function changeTableFlow() {
    if (!guardEdit()) return;
    const t = await getTargets(true);
    const free = (t.tables || []).filter(x => x.free);
    const r = await dialog('Change table', field('Table', `<select data-name="t">${opts(free.map(x => [x.id, x.label]))}</select>`)
      + field('Also change waiter (optional)', `<select data-name="w">${opts([['', 'Keep ' + (ORDER.waiter.name || 'current')]].concat((t.waiters || []).filter(w => w.id !== ORDER.waiter.id).map(w => [w.id, w.name])))}</select>`),
      [OK('Move'), CANCEL]);
    if (!r.value) return;
    const body = { table_id: Number(r.data.t) };
    if (r.data.w) body.waiter_id = Number(r.data.w);
    await command('POST', '/transfer/table', body);
  }

  async function groupTablesFlow() {
    if (!guardEdit()) return;
    const t = await getTargets(true);
    const boxes = (t.tables || []).filter(x => x.free || x.in_group).map(x => `<label class="dlg-check"><input type="checkbox" data-multi="tables" value="${x.id}" ${x.in_group ? 'checked' : ''}> ${esc(x.label)}</label>`).join('');
    const r = await dialog('Tables for this order', `<div style="max-height:260px;overflow:auto">${boxes}</div><small>The first ticked table is the main one. Picking a single table moves the order there alone.</small>`, [OK('Save'), CANCEL]);
    if (r.value && r.data.tables.length) await command('POST', '/tables', { table_ids: r.data.tables });
  }

  async function moveItemsFlow() {
    if (!guardEdit()) return;
    const sel = lines();
    if (!sel.length) { notify('Select the items to move first.'); return; }
    const t = await getTargets(true);
    const orders = (t.orders || []).map(o => [o.id, `#${o.id} ${o.table_label ? 'table ' + o.table_label : (o.tab_name || o.type)} · ${o.waiter || ''}`]);
    const r = await dialog(`Move ${sel.length} item(s)`, `
      ${field('Destination', `<select data-name="dest" id="mvDest">${opts([['new', 'A new order']].concat(orders))}</select>`)}
      ${field('New order: waiter', `<select data-name="w">${opts([['', 'Same waiter']].concat((t.waiters || []).filter(w => w.id !== ORDER.waiter.id).map(w => [w.id, w.name])))}</select>`)}
      ${field('New order: table', `<select data-name="t">${opts([['', 'Same table / none']].concat((t.tables || []).filter(x => x.free).map(x => [x.id, x.label])))}</select>`)}
      <small>Moving items needs F_OMO; another waiter's order also needs F_COW and F_AOT.</small>`, [OK('Move'), CANCEL]);
    if (!r.value) return;
    const body = { line_ids: sel.map(l => l.id) };
    if (r.data.dest !== 'new') body.to_order_id = Number(r.data.dest);
    else { if (r.data.w) body.to_waiter_id = Number(r.data.w); if (r.data.t) body.to_table_id = Number(r.data.t); }
    const res = await command('POST', '/transfer/items', body);
    if (res && res.target_order_id) {
      const go = await PosModal.confirm({ title: 'Items moved', message: `The items are now on order #${res.target_order_id}. Open it now?`, okLabel: 'Open it', cancelLabel: 'Stay here' });
      if (go) goToOrder(res.target_order_id);
    }
  }

  async function mergeFlow() {
    if (!guardEdit()) return;
    const t = await getTargets(true);
    const orders = (t.orders || []).map(o => [o.id, `#${o.id} ${o.table_label ? 'table ' + o.table_label : (o.tab_name || o.type)} · ${o.waiter || ''}`]);
    if (!orders.length) { notify('There is no other open order to combine with.'); return; }
    const r = await dialog('Combine orders', field('Combine into', `<select data-name="d">${opts(orders)}</select>`)
      + '<small>This order\'s guests move over, labelled with where they came from. Discounts are cleared on both sides. Blocked while a guest bill is printed; a manager must confirm if either order was already sent.</small>', [OK('Combine'), CANCEL]);
    if (!r.value) return;
    const res = await command('POST', '/merge', { dest_order_id: Number(r.data.d) });
    if (res && res.target_order_id) goToOrder(res.target_order_id);
  }

  async function convertFlow() {
    if (!guardEdit()) return;
    if (ORDER.type === 'tab') {
      const t = await getTargets(true);
      const r = await dialog('Move tab to a table', field('Table', `<select data-name="t">${opts((t.tables || []).filter(x => x.free).map(x => [x.id, x.label]))}</select>`), [OK('Convert'), CANCEL]);
      if (r.value) await command('POST', '/convert', { to: 'table', table_id: Number(r.data.t) });
    } else if (ORDER.type === 'table') {
      const name = await PosModal.text({ title: 'Convert to a tab', label: 'Name for the tab', placeholder: 'e.g. the guest\u2019s name', required: true, okLabel: 'Convert', maxLength: 60 });
      if (name && name.trim()) await command('POST', '/convert', { to: 'tab', tab_name: name.trim() });
    } else notify('Only a tab or a table order can be converted.');
  }

  // ---- More menu -----------------------------------------------------------------
  let moreMenuOpen = false;
  document.getElementById('toolMore').addEventListener('click', async () => {
    if (moreMenuOpen || !ORDER) return;
    moreMenuOpen = true;
    const cap = ORDER.capabilities || {};
    const canHold = ORDER.type !== 'table';
    const entries = [
      ['Out of stock (selected item)', () => { const it = selectedItems(); if (!it.length) PosModal.alert({ title: 'Out of stock', message: 'Select an item first.' }); else markOutOfStock(it[0].name); }],
      ['Show / hide prices on menu buttons', () => { STATE.showPrices = !STATE.showPrices; quickMenu.classList.toggle('show-prices', STATE.showPrices); }],
      [`${ORDER.top_priority ? 'Clear' : 'Set'} Top Priority`, () => guardEdit() && command('POST', '/priority', { top_priority: !ORDER.top_priority })],
    ];
    if (canHold) entries.push([ORDER.status === 'held' ? 'Resume' : 'Put on hold', () => ORDER.status === 'held' ? command('POST', '/resume', {}) : (guardEdit() && command('POST', '/hold', {}))]);
    if (cap.guests) entries.push(['Number of guests…', changeGuestCount], ['Delete guest…', deleteGuestFlow]);
    entries.push(['Repeat selected item', repeatSelectedFlow]);
    if (cap.split_items) entries.push(['Split selected item…', splitItemFlow]);
    if (cap.guests) entries.push(['Divide order among guests…', divideFlow]);
    entries.push(['Guest bill…', guestBillFlow], ['Void guest bill…', voidBillFlow]);
    if (cap.transfer) {
      entries.push(['Change waiter…', changeWaiterFlow]);
      if (ORDER.type === 'table') entries.push(['Change table…', changeTableFlow], ['Tables for this order…', groupTablesFlow]);
      if (ORDER.type === 'tab' || ORDER.type === 'table') entries.push([ORDER.type === 'tab' ? 'Move tab to a table…' : 'Convert to tab…', convertFlow]);
      entries.push(['Move selected items to another order…', moveItemsFlow], ['Combine orders…', mergeFlow]);
    }
    entries.push(['Close order', closeOrder]);

    window.__moreEntries = entries.map(e => e[1]);
    const r = await dialog('More options', `<div class="more-grid">${entries.map(([l], i) => `<button type="button" class="more-btn" data-e="${i}">${esc(l)}</button>`).join('')}</div>`, [CANCEL]);
    moreMenuOpen = false;
    void r;
  });
  // The grid buttons live inside the dialog; route their clicks (the dialog closes on any button).
  document.addEventListener('click', (e) => {
    const b = e.target.closest('.more-btn');
    if (!b) return;
    const ov = b.closest('.modal-overlay');
    const idx = Number(b.dataset.e);
    ov.querySelector('.modal-card__footer button').click();
    setTimeout(() => (window.__moreEntries || [])[idx] && window.__moreEntries[idx](), 0);
  });

  function renderBillBanner() {
    let el = document.getElementById('billBanner');
    const bills = (ORDER && ORDER.guest_bills) || [];
    if (!bills.length) { if (el) el.remove(); return; }
    if (!el) {
      el = document.createElement('div');
      el.id = 'billBanner';
      el.className = 'course-strip';
      ticketItemsEl.parentNode.insertBefore(el, ticketItemsEl);
    }
    el.textContent = 'Guest bill printed for ' + bills.map(b => 'guest ' + b.guests.join(', ')).join(' · ') + '. Discounts, deletions and new items are blocked until it is voided.';
  }

  // =================================================================
  // PHASE 7: discounts, surcharges, guests' cards, price categories, price lists
  // Every amount comes back from the server; these dialogs only collect choices.
  // =================================================================
  let DISCOUNT_OPTS = null;
  async function discountOptions() {
    if (DISCOUNT_OPTS) return DISCOUNT_OPTS;
    const res = await fetch('api/discount-options', { headers: { Accept: 'application/json' } });
    const d = await res.json().catch(() => ({}));
    DISCOUNT_OPTS = d.ok ? d : { presets: [], categories: [], service: { enabled: false, rates: [] } };
    return DISCOUNT_OPTS;
  }

  // The last amount keyed for a discount is remembered as the default (still editable per use).
  const lastValue = {
    get(code) { try { return sessionStorage.getItem('pos.disc.' + code) || ''; } catch (e) { return ''; } },
    set(code, v) { try { sessionStorage.setItem('pos.disc.' + code, v); } catch (e) { /* storage unavailable */ } },
  };

  async function menuDialog(title, entries) {
    window.__moreEntries = entries.map(e => e[1]);
    await dialog(title, `<div class="more-grid">${entries.map(([l], i) => `<button type="button" class="more-btn" data-e="${i}">${esc(l)}</button>`).join('')}</div>`, [CANCEL]);
  }

  /** opts.checkout: opened from the checkout screen, where a guest cannot be newly checked in. */
  async function discountMenu(opts2) {
    if (!guardEdit()) return;
    const o = await discountOptions();
    const p = ORDER.permissions || {};
    const entries = [];
    if (p.discount) {
      entries.push(['Pick a discount…', presetFlow], ['Coupon…', couponFlow], ['Flyer…', flyerFlow]);
      if (o.loyalty) entries.push(['Loyalty…', loyaltyFlow]);
      if ((o.categories || []).length) entries.push(['Price category…', categoryFlow]);
      if (o.service && o.service.enabled) entries.push(['Service charge…', serviceFlow]);
    }
    if (p.guest_card && !(opts2 && opts2.checkout)) entries.push(['Guest card…', cardFlow], ['Find guest…', findGuestFlow], ['New guest…', newGuestFlow]);
    if (ORDER.pricing && ORDER.pricing.visible) {
      entries.push(['Sell off schedule…', offScheduleFlow]);
      if (lines().length === 1) entries.push(['Price list for selected item…', linePriceListFlow]);
    }
    if (!entries.length) { notify('You do not have permission to change discounts.'); return; }
    await menuDialog('Discount / Surcharge', entries);
  }

  async function presetFlow() {
    const o = await discountOptions();
    const list = (o.presets || []).filter(x => x.discretionary ? o.item_discretion : true);
    if (!list.length) { notify('No discounts are set up.'); return; }
    const sel = lines();
    const label = x => `${x.sign > 0 ? '+ ' : ''}${x.name}${x.value != null ? (x.type === 'percent' ? ` (${x.value}%)` : ` (${cur()} ${Number(x.value).toFixed(2)})`) : ''}`;
    const r = await dialog('Pick a discount', `
      ${field('Discount', `<select data-name="preset" id="prSel">${opts(list.map(x => [x.id, label(x)]))}</select>`)}
      ${field('Amount (% or money, for open discounts)', `<input type="number" step="0.01" min="0" data-name="value" value="${esc(lastValue.get(list[0].code))}">`)}
      ${sel.length ? `<label class="dlg-check"><input type="checkbox" data-name="onlySel" checked> Selected item${sel.length > 1 ? 's' : ''} only (waiter's discretion discounts)</label>` : ''}
      <small>Without a selection, or for other discounts, it applies to the whole order.</small>`, [OK('Apply'), CANCEL]);
    if (!r.value) return;
    const pr = list.find(x => String(x.id) === String(r.data.preset));
    const body = { preset_id: pr.id };
    if (pr.value == null) { body.value = Number(r.data.value); lastValue.set(pr.code, r.data.value); }
    if (pr.discretionary && sel.length && r.data.onlySel) body.line_ids = sel.map(i => i.id);
    await command('POST', '/discounts', body);
  }

  // Loyalty: the guest shows a one-time QR in their app; a scanner types it here. The Back Office answers with who they are and what they earn.
  function loyaltyBanner(l) {
    if (!l) return '';
    const offers = (l.offers || []).map(o => esc(o.name) + (o.discount_cents ? ' (-' + cur() + ' ' + (o.discount_cents / 100).toFixed(2) + ')' : '') + (o.bonus_points ? ' (+' + o.bonus_points + ' pts)' : '')).join('<br>');
    const extra = (l.gifts || []).map(g => '<br>Gift: ' + esc(g)).join('') + (l.messages || []).map(m => '<br>' + esc(m)).join('');
    const combos = (l.combos || []).map(c => esc(c.name || 'Combo') + ' x' + (c.times || 1) + ' (-' + cur() + ' ' + ((c.saving_cents || 0) / 100).toFixed(2) + ')').join('<br>');
    const who = l.guest ? `<p><b>${esc(l.guest)}</b>${l.tier ? ' · ' + esc(l.tier) : ''} · ${l.points} points</p>` : '';
    return `${who}<p>${combos ? 'Combos:<br>' + combos + '<br>' : ''}${offers || (combos ? '' : 'No offers apply to this order right now.')}${extra}</p>${l.surcharge_cents ? '<p>Surcharge: +' + cur() + ' ' + (l.surcharge_cents / 100).toFixed(2) + '</p>' : ''}${l.gift_card_series ? '<p>Gift card ' + (l.gift_card_last4 ? '…' + esc(l.gift_card_last4) + ' ' : '') + '(series ' + esc(l.gift_card_series) + ')</p>' : ''}${l.custom_allowance ? '<p>You may take off up to ' + l.custom_allowance + '% with Custom discount.</p>' : ''}${l.receipt_phone ? '<small>E-receipt will go to ' + esc(l.receipt_phone) + '</small>' : ''}`;
  }

  async function loyaltyFlow() {
        const pr = dialog('Loyalty', field('Scan the QR in the guest\'s app', '<input data-name="t" autocomplete="off" autofocus placeholder="Scan now">')
      + '<small>The code changes every minute and works once. If the order changed after the offers were applied, scan again, or press Re-apply.</small>',
      [OK('Identify'), { label: 'Check combos', value: 'combos' }, { label: 'Re-apply offers', value: 'again' }, { label: 'E-receipt…', value: 'receipt' }, { label: 'Wallet top-up…', value: 'topup' }, { label: 'Gift card…', value: 'giftcard' }, { label: 'Custom discount…', value: 'custom' }, { label: 'Remove loyalty', value: 'remove' }, CANCEL]);
    const inp = document.querySelector('.modal-overlay input[data-name="t"]');   // a scanner ends with Enter
    if (inp) { inp.focus(); inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); inp.closest('.modal-overlay').querySelector('.modal-card__footer button').click(); } }); }
    const r = await pr;
    if (!r.value) return;
    if (r.value === 'remove') { await command('DELETE', '/loyalty', {}); return; }
    let d;
    if (r.value === 'combos') d = await command('POST', '/loyalty/combos', {});
    else if (r.value === 'receipt') {
      const rr = await dialog('E-receipt', field('Guest phone (with country code)', '<input data-name="p" inputmode="tel" autocomplete="off" placeholder="+2547…">') + field('Send by', '<select data-name="c"><option value="whatsapp">WhatsApp</option><option value="sms">SMS</option></select>') + '<small>Only with the guest\'s agreement. The receipt is sent when the order is paid.</small>', [OK('Save'), CANCEL]);
      if (!rr.value) return;
      d = await command('POST', '/loyalty/receipt', { phone: (rr.data.p || '').trim(), channel: rr.data.c || 'whatsapp' });
    } else if (r.value === 'topup') {
      const tr = await dialog('Wallet top-up', field('Wallet program code', '<input data-name="g" autocomplete="off">') + field('Amount received', '<input data-name="a" inputmode="decimal" autocomplete="off">') + '<small>Take the money first, then press Top up. The guest must be identified.</small>', [OK('Top up'), CANCEL]);
      if (!tr.value) return;
      d = await command('POST', '/loyalty/topup', { program: (tr.data.g || '').trim(), amount: parseFloat(tr.data.a) });
      if (d && d.topup) { await dialog('Wallet top-up', '<p>Done. New balance ' + cur() + ' ' + ((d.topup.balance_cents || 0) / 100).toFixed(2) + (d.topup.bonus_cents ? ' (includes a bonus of ' + ((d.topup.bonus_cents) / 100).toFixed(2) + ')' : '') + '.</p>', [OK('Done')]); return; }
    } else if (r.value === 'giftcard') {
      const gr = await dialog('Gift card', field('Gift card number', '<input data-name="n" autocomplete="off" inputmode="numeric">') + field('PIN (if the card has one)', '<input data-name="p" autocomplete="off" inputmode="numeric" maxlength="8">') + '<small>The guest must already be identified. This only checks the card\'s series so a gift-card campaign can apply; take the payment as usual.</small>', [OK('Check card'), CANCEL]);
      if (!gr.value) return;
      d = await command('POST', '/loyalty/gift-card', { number: (gr.data.n || '').trim(), pin: (gr.data.p || '').trim() || null });
    } else if (r.value === 'custom') {
      const cr = await dialog('Custom discount', field('Percent to take off', '<input data-name="p" inputmode="decimal" autocomplete="off">') + field('Reason', '<input data-name="r" autocomplete="off" maxlength="100">') + '<small>Only when a campaign allows it, up to its limit. It is recorded with your name and the reason.</small>', [OK('Apply'), CANCEL]);
      if (!cr.value) return;
      d = await command('POST', '/loyalty/custom-discount', { percent: parseFloat(cr.data.p), reason: (cr.data.r || '').trim() });
    } else if (r.value === 'again') d = await command('POST', '/loyalty/apply', {});
    else {
      const t = (r.data.t || '').trim().toUpperCase();
      if (!t) return;
      d = await command('POST', '/loyalty/identify', { token: t });
    }
    if (d && d.loyalty) await dialog('Loyalty', loyaltyBanner(d.loyalty) + (d.auto === false ? '<small>Press Loyalty then Re-apply offers to put the discount on the bill.</small>' : ''), [OK('Done')]);
  }

  async function couponFlow() {
    const r = await dialog('Coupon', field('Coupon number', '<input data-name="n" autocomplete="off">'), [OK('Apply'), CANCEL]);
    if (r.value && (r.data.n || '').trim()) await command('POST', '/discounts/coupon', { number: r.data.n.trim() });
  }

  async function flyerFlow() {
    const cur = ((ORDER.adjustments || []).find(a => a.kind === 'flyer') || {}).value || 0;
    const r = await dialog('Flyer', `${field('Number of flyers', `<input type="number" min="1" max="50" data-name="n" value="${cur + 1}">`)}
      <small>Each flyer needs two qualifying items; the cheapest items are free. A higher number replaces the current one; to lower it, remove it first.</small>`, [OK('Apply'), CANCEL]);
    if (r.value) await command('POST', '/discounts/flyer', { count: parseInt(r.data.n, 10) || 0 });
  }

  async function categoryFlow() {
    const o = await discountOptions();
    const r = await dialog('Price category', field('Category', `<select data-name="c">${opts((o.categories || []).map(c => [c.id, c.name]))}</select>`)
      + '<small>Prices are recalculated against the category\'s price list.</small>', [OK('Apply'), CANCEL]);
    if (r.value) await command('POST', '/discounts/category', { category_id: Number(r.data.c) });
  }

  async function serviceFlow() {
    const o = await discountOptions();
    const r = await dialog('Service charge', field('Rate', `<select data-name="rate">${opts((o.service.rates || []).map(x => [x, x + '%']).concat([['0', 'No service charge']]))}</select>`), [OK('Apply'), CANCEL]);
    if (r.value) await command('POST', '/service-charge', { rate: Number(r.data.rate) || null });
  }

  async function cardFlow() {
    const r = await dialog('Guest card', `${field('Card number', '<input data-name="card" autocomplete="off" autofocus>')}
      ${field('How was it read?', `<select data-name="entry">${opts([['swipe', 'Swiped'], ['typed', 'Typed in']])}</select>`)}
      <small>Typing a number needs permission (or a PIN from someone who has it), and some cards must always be swiped.</small>`, [OK('Link guest'), CANCEL]);
    if (r.value && (r.data.card || '').trim()) await command('POST', '/customer', { card_number: r.data.card.trim(), entry: r.data.entry });
  }

  async function findGuestFlow() {
    const q = await dialog('Find guest', field('Name or phone', '<input data-name="q" autocomplete="off">'), [OK('Search'), CANCEL]);
    if (!q.value) return;
    const res = await fetch('api/customers?q=' + encodeURIComponent(q.data.q || ''), { headers: { Accept: 'application/json' } });
    const d = await res.json().catch(() => ({}));
    const list = d.customers || [];
    if (!list.length) { notify('No guest matches that.'); return; }
    const r = await dialog('Choose guest', field('Guest', `<select data-name="c" size="${Math.min(8, list.length + 1)}">${opts(list.map(c => [c.id, `${c.name}${c.phone ? ' · ' + c.phone : ''}${c.discount_percent ? ' · ' + c.discount_percent + '%' : ''}${c.has_category ? ' · price category' : ''}`]))}</select>`), [OK('Link guest'), CANCEL]);
    if (r.value && r.data.c) await command('POST', '/customer', { customer_id: Number(r.data.c), entry: 'lookup' });
  }

  async function newGuestFlow() {
    const r = await dialog('New guest', `${field('Name', '<input data-name="name">')}${field('Phone', '<input data-name="phone">')}${field('Card number (optional)', '<input data-name="card">')}
      <small>Discounts and price categories for a guest are set up in the back office.</small>`, [OK('Create and link'), CANCEL]);
    if (!r.value || !(r.data.name || '').trim()) return;
    const res = await fetch('api/customers', {
      method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Idempotency-Key': newKey() },
      body: JSON.stringify({ name: r.data.name.trim(), phone: r.data.phone || null, card_number: (r.data.card || '').trim() || null }),
    });
    const d = await res.json().catch(() => ({}));
    if (!res.ok || !d.ok) { notify(d.error || (d.errors && Object.values(d.errors)[0][0]) || d.message || 'The guest was not created.'); return; }
    await command('POST', '/customer', { customer_id: d.customer.id, entry: 'lookup' });
  }

  async function removeAdjustment(id) {
    if (!guardEdit()) return;
    await command('DELETE', `/discounts/${id}`, {});
  }

  async function unbindGuest(id) {
    if (!guardEdit()) return;
    if (!(await PosModal.confirm({ title: 'Remove guest?', message: 'This removes the guest and every discount tied to them.', okLabel: 'Remove', danger: true }))) return;
    await command('DELETE', `/customer/${id}`, {});
  }

  async function offScheduleFlow() {
    const pr = ORDER.pricing;
    const r = await dialog('Sell off schedule', field('Price list', `<select data-name="l">${opts([['', 'Price lists by schedule']].concat(pr.lists.map(l => [l.id, l.name + (l.on_schedule_now ? ' (active now)' : '')])), pr.offschedule || '')}</select>`)
      + '<small>Every change is written to the audit log.</small>', [OK('Apply'), CANCEL]);
    if (r.value) await command('POST', '/price-list', { price_list_id: r.data.l ? Number(r.data.l) : null });
  }

  async function linePriceListFlow() {
    const l = lines()[0];
    const pr = ORDER.pricing;
    const r = await dialog(`Price list for ${l.name}`, field('Price list', `<select data-name="l">${opts([['', 'As the order is priced']].concat(pr.lists.map(x => [x.id, x.name])))}</select>`), [OK('Apply'), CANCEL]);
    if (r.value) await command('POST', `/items/${l.id}/price-list`, { price_list_id: r.data.l ? Number(r.data.l) : null });
  }
  window.openDiscounts = discountMenu;   // the checkout screen (Phase 8) calls discountMenu({ checkout: true })

  // =================================================================
  // PAYMENTS (Phase 8)
  // Payment methods are plugins; this screen only shows what the server offers (api/orders/{id}/payments)
  // and never decides that something is paid. The server confirms, and closes the order when it is settled.
  // =================================================================
  function cur() { return (ORDER && ORDER.settings && ORDER.settings.currency_symbol) || 'KSh'; }
  const money = v => cur() + ' ' + Number(v).toFixed(2);

  async function apiJson(method, url, body, key) {
    for (let attempt = 0; attempt < 3; attempt++) {
      let res;
      try {
        res = await fetch(url, {
          method,
          headers: Object.assign({ Accept: 'application/json' }, body ? { 'Content-Type': 'application/json' } : {}, key ? { 'Idempotency-Key': key } : {}),
          body: body ? JSON.stringify(body) : undefined,
        });
      } catch (e) { await new Promise(r => setTimeout(r, 500 * (attempt + 1))); continue; }
      if (res.status === 401) { window.location.href = '/'; return { ok: false, redirected: true }; }
      const data = await res.json().catch(() => ({}));
      data.http = res.status;
      return data;
    }
    return { ok: false, error: 'The connection was lost. Nothing was assumed: check the order before trying again.', offline: true };
  }

  async function payFlow(preselect, received) {
    if (!ORDER) return;   // paying stays possible after the guest bill is printed; the server decides what can still be paid
    await commandChain.catch(() => {});
    if (window.ShiftOpen && !(await ShiftOpen.ensure())) return;   // no payment before the till shift is open (ordering is unaffected)
    // One pass per payment: after a part payment the screen opens again on what is left.
    for (let round = 0; round < 12; round++) {
      const info = await apiJson('GET', `api/orders/${ORDER.id}/payments`);
      if (info.redirected) return;
      if (!info.ok) { notify(info.error || 'Payments could not be loaded.'); return; }
      applyOrder(info.order);
      const pending = (info.payment.payments || []).find(p => p.status === 'pending');
      if (pending) { await payWait(pending); return; }
      const tenders = (info.tenders || []).filter(t => !t.unavailable);
      if (Number(info.payment.balance) <= 0) { if (round === 0) notify('There is nothing left to pay on this order.'); return; }
      // Besides the till methods: a booking's advance deposit, and approved company accounts.
      const more = await apiJson('GET', `api/orders/${ORDER.id}/settle-options`);
      const held = more.ok ? Number(more.deposit.available) : 0, accounts = more.ok ? (more.accounts || []) : [];
      if (held > 0) tenders.unshift({ plugin_id: '__deposit', label: `Advance deposit (${money(held)})`, method: 'deposit', fields: [], async: false });
      if (accounts.length) tenders.push({ plugin_id: '__account', label: 'On company account', method: 'account', fields: [], async: false });
      const houseAccts = more.ok ? (more.house || []) : [];
      if (houseAccts.length) tenders.push({ plugin_id: '__house', label: 'Staff to pay / house account', method: 'house', fields: [], async: false });
      if (!tenders.length) { notify('No payment method is switched on. A manager can set them up under Plugins.'); return; }

      // A split table: pick whose share is being paid, so each bill shows as settled.
      let billPick = null;
      const owing = (ORDER.guest_bills || []).filter(b => Number(b.balance) > 0);
      if (owing.length > 1) {
        const pick = await dialog('Whose bill?', '<p>Choose the bill the guest is paying.</p>', owing.map(b => ({ label: 'Guest ' + b.guests.join(', ') + ' \u00b7 ' + money(b.balance), value: b.id })).concat([{ label: 'Whole balance', value: 'all' }, CANCEL]));
        if (!pick.value) return;
        if (pick.value !== 'all') billPick = owing.find(b => b.id === pick.value);
      } else if (owing.length === 1 && (ORDER.guest_bills || []).length > 1) {
        billPick = owing[0];
      }
      const where = ORDER.table ? 'Table ' + ORDER.table.label : ORDER.tab_name ? 'Tab ' + ORDER.tab_name : '';
      const choice = await PayScreen.open({
        title: 'Take payment', subtitle: `Order #${ORDER.id}${where ? ' \u00b7 ' + where : ''}`,
        balance: billPick ? billPick.balance : info.payment.balance, total: info.payment.total != null ? info.payment.total : (ORDER.totals && ORDER.totals.total) || info.payment.balance,
        payments: (info.payment.payments || []).filter(p => p.status === 'succeeded').map(p => ({ label: p.label, amount: p.amount })),
        tenders, preselect: round === 0 ? preselect : null, received: round === 0 ? received : null, money,
      });
      if (!choice) return;
      if (choice.plugin_id === '__deposit') {
        const r = await apiJson('POST', `api/orders/${ORDER.id}/payments/deposit`, {}, newKey());
        if ((await afterPayment(r)) !== 'again') return;
        continue;
      }
      if (choice.plugin_id === '__account') {
        const r = await chargeToAccount(accounts, more.default_company_id, choice.amount);
        if (!r) return;
        if ((await afterPayment(r)) !== 'again') return;
        continue;
      }
      if (choice.plugin_id === '__house') {
        const r = await chargeToHouse(houseAccts, more.default_house_id, choice.amount);
        if (!r) return;
        if ((await afterPayment(r)) !== 'again') return;
        continue;
      }
      const res = await apiJson('POST', `api/orders/${ORDER.id}/payments`, Object.assign({ plugin_id: choice.plugin_id, amount: choice.amount, fields: choice.fields, revision: ORDER.revision }, billPick ? { guest_bill_id: billPick.id } : {}), newKey());
      if ((await afterPayment(res)) !== 'again') return;
    }
  }

  // Puts (part of) the bill on a company's credit account. Returns the API answer, or null if the cashier backed out.
  async function chargeToAccount(accounts, defaultCompany, amount) {
    const ordered = accounts.slice().sort((a, b) => (b.company_id === defaultCompany) - (a.company_id === defaultCompany));
    const pick = await PosModal.choose({ title: 'Put it on which account?', message: `Amount: ${money(amount)}`, empty: 'No company has an approved credit account.',
      options: ordered.map(a => ({ value: a.company_id, label: a.company, sub: `Available ${money(a.available)} of ${money(a.credit_limit)}` })) });
    if (pick == null) return null;
    const body = { company_id: pick, amount };
    let res = await apiJson('POST', `api/orders/${ORDER.id}/payments/credit`, body, newKey());
    if (res.authorization_required) {
      const pin = await askPin(res.error || 'Someone with permission must confirm putting a bill on account. Enter their PIN.');
      if (!pin) return null;
      res = await apiJson('POST', `api/orders/${ORDER.id}/payments/credit`, Object.assign({}, body, { authorizer_pin: pin }), newKey());
    }
    return res;
  }

  // Settles (part of) the bill to a house account: the server's staff account (employee debt), complimentary, or other.
  async function chargeToHouse(accounts, defaultId, amount) {
    const ordered = accounts.slice().sort((a, b) => (b.id === defaultId) - (a.id === defaultId));
    const pick = await PosModal.choose({ title: 'Settle to which account?', message: `Amount: ${money(amount)}`,
      options: ordered.map(a => ({ value: a.id, label: a.name, sub: `${a.kind_label}${a.kind === 'complimentary' ? ' · given ' : ' · owes '}${money(a.balance)}` })) });
    if (pick == null) return null;
    const body = { account_id: pick, amount };
    let res = await apiJson('POST', `api/orders/${ORDER.id}/payments/house`, body, newKey());
    if (res.authorization_required) {
      const pin = await askPin(res.error || 'Someone with permission must confirm settling a bill to a house account. Enter their PIN.');
      if (!pin) return null;
      res = await apiJson('POST', `api/orders/${ORDER.id}/payments/house`, Object.assign({}, body, { authorizer_pin: pin }), newKey());
    }
    return res;
  }

  async function afterPayment(res) {
    if (res.redirected) return;
    if (res.code === 'NO_OPEN_SHIFT' && window.ShiftOpen) { if (await ShiftOpen.open()) return 'again'; return; }
    if (res.order && !res.closed) applyOrder(res.order);
    if (!res.ok) { notify(res.error || 'The payment was not started.'); if (res.offline) await loadOrder().catch(() => {}); return; }
    const p = res.payment;
    if (p.status === 'pending') { await payWait(p); return; }
    if (p.status === 'succeeded') {
      if (p.change && Number(p.change) > 0) await PosModal.alert({ title: 'Payment received', message: `Change to give: ${money(p.change)}`, okLabel: 'Done' });
      else if (!res.closed) notify(`${p.label || 'Payment'} ${money(p.amount)} taken. Choose how the rest is paid.`);
      else notify(p.message || 'Paid.');
      if (res.closed) {
        const go = () => { window.location.href = layoutFor(ORDER && ORDER.type); };
        if (window.DocViewer) { DocViewer.openIf('receipt', ORDER.id, { kind: 'receipt', title: 'Receipt', onClose: go }).then(opened => { if (!opened) go(); }); return; }   // read on screen only when the preview is switched on
        go(); return;
      }
      return 'again';   // part payment: the screen opens again on the balance that is left
    }
    notify(p.message || 'The payment did not go through.');
  }

  async function payWait(payment) {
    let current = payment;
    let stopped = false;
    const ov = document.createElement('div');
    ov.className = 'modal-overlay is-open';
    ov.innerHTML = `<div class="modal-card"><div class="modal-card__body"><div class="detail-title">${esc(payment.label)} &middot; ${money(payment.amount)}</div>
      <div class="dlg-body"><p id="pwMsg" style="font-weight:600"></p><p id="pwQr" style="text-align:center"></p><p id="pwLink"></p><small>Keep this open until the guest has paid. The order cannot be changed while a payment is waiting.</small></div></div>
      <div class="modal-card__footer"><button id="pwCancel" class="cancel-btn">Cancel payment</button>${['mpesa-c2b', 'mpesa-qr'].includes(payment.plugin_id) ? '<button id="pwCode">Enter M-Pesa code</button>' : ''}<button id="pwHide">Hide</button></div></div>`;
    document.body.appendChild(ov);
    const paint = () => {
      ov.querySelector('#pwMsg').textContent = current.message || 'Waiting for the guest…';
      ov.querySelector('#pwQr').innerHTML = current.qr ? `<img src="${esc(current.qr)}" alt="M-Pesa QR code" style="width:min(300px,70vw);height:auto;background:#fff;padding:8px;border-radius:8px">` : '';
      const a = current.action;
      ov.querySelector('#pwLink').innerHTML = a && a.url ? `<a href="${esc(a.url)}" target="_blank" rel="noopener">${esc(a.text || 'Open payment page')}</a>` : '';
    };
    paint();
    const finish = async (res) => { stopped = true; ov.remove(); await afterPayment(res); };
    const done = () => { stopped = true; ov.remove(); };
    const codeBtn = ov.querySelector('#pwCode');
    if (codeBtn) codeBtn.addEventListener('click', async () => {
      const code = await PosModal.text({ title: 'M-Pesa code', value: '', placeholder: 'e.g. QK12ABC345', required: true, okLabel: 'Check' });
      if (code === null || !code.trim()) return;
      const res = await apiJson('POST', `api/payments/${current.id}/code`, { code: code.trim() }, newKey());
      if (res.redirected) return;
      if (!res.ok) { notify(res.error || 'Could not check that code.'); return; }
      current = res.payment;
      if (current.status !== 'pending') { await finish(res); return; }
      paint();
    });
    ov.querySelector('#pwHide').addEventListener('click', () => { done(); loadOrder().catch(() => {}); });
    ov.querySelector('#pwCancel').addEventListener('click', async () => {
      let body = {};
      let res = await apiJson('POST', `api/payments/${current.id}/cancel`, body, newKey());
      if (res.authorization_required) {
        const pin = await askPin(res.error || 'A manager must confirm cancelling this payment.');
        if (!pin) return;
        res = await apiJson('POST', `api/payments/${current.id}/cancel`, { authorizer_pin: pin }, newKey());
      }
      if (!res.ok) { notify(res.error || 'Could not cancel the payment.'); return; }
      await finish(res);
    });
    while (!stopped) {
      await new Promise(r => setTimeout(r, 3000));
      if (stopped) break;
      const res = await apiJson('GET', `api/payments/${current.id}`);
      if (stopped || res.redirected) return;
      if (!res.ok) { current = Object.assign({}, current, { message: res.error || 'Checking again…' }); paint(); continue; }
      current = res.payment;
      if (current.status !== 'pending') { await finish(res); return; }
      paint();
    }
  }

  window.openPayment = payFlow;

  // Cash Register: straight to payment. A quick receipt is paid on the spot first; full payment sends it to the kitchen
  // and it then shows on the customer display with its kitchen stages.
  async function cashRegister() {
    if (!ORDER) return;
    await commandChain.catch(() => {});
    if (ORDER.type === 'quick_service' && !STATE.items.some(i => !i.isComment)) { notify('Add items before taking payment.'); return; }
    payFlow();
  }
  const cashRegBtn = document.getElementById('btnCashRegister');
  if (cashRegBtn) cashRegBtn.addEventListener('click', cashRegister);

  // ---------------------------------------------------------------
  // Init
  // ---------------------------------------------------------------
  function renderMenus() {
    renderQuickTabs();
    renderCategory(activeQuick);
    renderFullMenu();
  }

  function menuUnavailable(msg) {
    const html = `<p style="padding:16px;color:#b42318;font-weight:600">${msg}</p>`;
    grid.innerHTML = html;
    categoriesGrid.innerHTML = html;
  }

  async function getJson(url) {
    const res = await fetch(url, { headers: { Accept: 'application/json' } });
    if (res.status === 401) { window.location.href = '/'; return null; }
    if (!res.ok) throw new Error('HTTP ' + res.status);
    return res.json();
  }

  async function loadMenu() {
    try {
      const data = await getJson('api/catalog/menu');
      if (!data) return;
      applyCatalog(data);
      activeQuick = QUICK_ORDER[0] || '';
      restoreMenuPath(loadUi().path);
      renderMenus();
      renderQuickPay();
    } catch (e) {
      menuUnavailable('The menu could not be loaded. Check the connection and reload the page.');
    }
  }

  // Stock changes elsewhere (kitchen, another terminal): refresh just the flags when we come back to the tab.
  async function refreshOos() {
    try {
      const data = await getJson('api/out-of-stock');
      if (!data || !ITEM_BY_ID.size) return;
      const rows = new Map(data.entries.map(e => [e.item_id, e]));
      ITEM_BY_ID.forEach(it => { const e = rows.get(it.id); it.balance = e && e.balance != null ? Number(e.balance) : null; it.outOfStock = !!e && (e.balance == null || Number(e.balance) <= 0); });
      renderQuickTabs();
      renderCategory(activeQuick);
      renderFullMenu();
    } catch (e) { /* keep what we have */ }
  }
  // Coming back to the tab: pick up what other devices did (stock and the order itself).
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) return;
    refreshOos();
    if (ORDER) commandChain = commandChain.then(() => loadOrder().catch(() => {}));
  });

  async function markOutOfStock(name) {
    const item = findMenuItem(name);
    if (!item) { PosModal.alert({ title: 'Out of stock', kind: 'warn', message: `"${name}" is not in the catalog, so it can't be marked out of stock.` }); return; }
    try {
      const res = await fetch(`api/out-of-stock/${item.id}`, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ balance: null }),
      });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      item.outOfStock = true;
      renderCategory(activeQuick);
      renderFullMenu();
      notify(`${item.name} marked out of stock.`);
    } catch (e) {
      PosModal.alert({ title: 'Out of stock', kind: 'warn', message: 'Could not update the out-of-stock list. Try again.' });
    }
  }

  (loadUi().sel || []).forEach(id => STATE.selectedIds.add(id));
  if (!ORDER_ID) {
    const html = '<p style="padding:16px;font-weight:600">No order is open. Pick a table, tab or quick receipt first.</p>';
    ticketItemsEl.innerHTML = html;
    grid.innerHTML = '';
    categoriesGrid.innerHTML = '';
  } else {
    loadMenu().then(() => { if (ORDER) renderTicket(); });
    loadOrder().then(() => {
      // "Pay order" on the floor screens lands here with ?pay=1: go straight to the payment screen.
      if (new URLSearchParams(location.search).get('pay') === '1' && ORDER) {
        history.replaceState(null, '', location.pathname + location.search.replace(/[?&]pay=1/, '').replace(/^&/, '?'));
        payFlow();
      }
    }).catch(e => {
      ticketItemsEl.innerHTML = '<p style="padding:16px;color:#b42318;font-weight:600">This order could not be loaded.</p>';
    });
  }
})();
