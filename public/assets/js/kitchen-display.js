// MensaOS KDS — Kitchen Display
// Tickets, item statuses, bump / recall, cancel tickets and recipes all come from api/kitchen/*, which reads the same
// order records the order screen writes. Tapping an item moves it queued -> preparing (a chef is put on it) -> ready (bump);
// the order screen and the floor plan show the same status. Nothing on this screen is demo data.
//
// Two stations use this page (the Back Office decides which are needed):
//   kitchen-display            the cooks: assign a chef, prepare, bump (-> ready)
//   kitchen-display?station=dispatch   the pass / despatch area: ready lines are served here (and collection / delivery steps confirmed),
//                              unless the Back Office chose automatic serving, in which case ready lines serve themselves after a delay.

(function () {

  const MODE = { view: 'courses' };       // 'courses' | 'orders'
  let activeTab = 'courses';
  const STATION = new URLSearchParams(location.search).get('station') === 'dispatch' ? 'dispatch' : 'kitchen';
  // A kitchen display can be set up for one production place (Hot kitchen, Bar, Pizza…): kitchen-display?place=<code>. Without it the screen shows every place's tickets.
  const PLACE = new URLSearchParams(location.search).get('place') || '';
  let CHEF = null;                         // the chef the screen is working for (kitchen station)
  try { CHEF = Number(localStorage.getItem('kds.chef')) || null; } catch (e) { /* private mode */ }
  let BOARD = { dispatch: [], chefs: [], settings: {}, tickets: [], recalled: [], cancels: [], items: [], hourly: { hours: [], rows: [] }, target_minutes: 12 };
  let fetchedAt = Date.now();
  let busy = false;

  const board = document.getElementById('board');
  const itemsView = document.getElementById('itemsView');
  const planView = document.getElementById('planView');
  const recallView = document.getElementById('recallView');
  const ticketCountEl = document.getElementById('ticketCount');
  const overallTimerEl = document.getElementById('overallTimer');
  const clockEl = document.getElementById('clock');

  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);

  const style = document.createElement('style');
  style.textContent = `.kitem.is-cooking{background:#FFF1B8;} .kitem.is-cooking .kitem__qty::after{content:' 🔥';}
    .kitem__w{border:none;background:none;cursor:pointer;font-size:12px;font-weight:700;color:#7A4B00;}
    .ticket__note{font-size:12px;font-style:italic;padding:2px 10px;opacity:.85;} .ticket__next{font-size:11.5px;padding:6px 10px;opacity:.75;border-top:1px dashed rgba(0,0,0,.2);}
    .cancel-strip{grid-column:1/-1;background:#B42318;color:#fff;border-radius:8px;padding:10px 14px;display:flex;justify-content:space-between;gap:12px;align-items:center;font-weight:600;}
    .cancel-strip button{background:#fff;color:#B42318;border:none;border-radius:6px;padding:6px 12px;font-weight:700;cursor:pointer;}
    .kitem.is-ready{background:#DDEFD3;} .kitem.is-ready .kitem__qty::after{content:' ✓';}
    .kitem__chef{font-size:11px;font-weight:700;background:#1f2a44;color:#fff;border-radius:99px;padding:2px 8px;margin-left:6px;white-space:nowrap;}
    .chef-bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:8px 16px;background:#16213a;color:#fff;font-size:13px;}
    .chef-bar button{border:1px solid rgba(255,255,255,.35);background:transparent;color:#fff;border-radius:99px;padding:6px 14px;font-weight:600;cursor:pointer;}
    .chef-bar button.is-on{background:var(--sage-600,#5d7a4f);border-color:var(--sage-600,#5d7a4f);}
    .chef-pick{position:fixed;inset:0;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;z-index:120;}
    .chef-pick__card{background:#fff;color:#22242e;border-radius:12px;padding:20px;min-width:300px;max-width:90vw;}
    .chef-pick__card button{display:block;width:100%;margin-top:8px;padding:12px;border-radius:8px;border:1px solid #ccc;background:#F3F9FC;font-weight:700;font-size:15px;cursor:pointer;}
    .ticket__serve{background:#2f6f3e !important;color:#fff !important;}
    .place-bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:8px 16px;background:#0f1a30;color:#fff;font-size:13px;}
    .place-bar a{border:1px solid rgba(255,255,255,.35);color:#fff;border-radius:99px;padding:6px 14px;font-weight:600;text-decoration:none;} .place-bar a.is-on{background:var(--sage-600,#5d7a4f);border-color:var(--sage-600,#5d7a4f);}
    .tag-place{display:inline-block;font-size:11px;font-weight:700;background:#1f2a44;color:#fff;border-radius:99px;padding:2px 8px;margin-left:6px;}
    .ticket__adj{display:flex;gap:6px;flex-wrap:wrap;align-items:center;font-size:11.5px;padding:5px 10px;border-bottom:1px dashed rgba(0,0,0,.2);} .adj{border-radius:99px;padding:2px 8px;font-weight:700;background:#E9ECF3;color:#22242e;} .adj--preparing{background:#FFF1B8;} .adj--ready{background:#DDEFD3;}
    .tag-delco{display:inline-block;font-size:11px;font-weight:700;background:#E0A800;color:#222;border-radius:99px;padding:2px 8px;margin-left:6px;}
    body.station-dispatch .nav-tab[data-tab]:not([data-tab="courses"]), body.station-dispatch #recipeTab{display:none;}
    #kdsLink{position:fixed;left:50%;top:8px;transform:translateX(-50%);background:#B42318;color:#fff;padding:6px 14px;border-radius:99px;font-size:13px;font-weight:700;z-index:99;display:none;}`;
  document.head.appendChild(style);
  const linkBanner = document.createElement('div');
  linkBanner.id = 'kdsLink';
  linkBanner.textContent = 'No connection to the server. Showing the last update.';
  document.body.appendChild(linkBanner);

  async function api(method, url, body) {
    url = url.replace('api/kitchen/', 'api/station/');
    const res = await fetch(url, {
      method,
      headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': key() }, body ? { 'Content-Type': 'application/json' } : {}),
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await res.json().catch(() => ({}));
    data.http = res.status;
    return data;
  }

  // ---------------- Countdown helpers ----------------
  function remainingSeconds(t) {
    const elapsed = t.elapsed_seconds + Math.floor((Date.now() - fetchedAt) / 1000);
    return t.target_seconds - elapsed;
  }
  function formatCountdown(sec) {
    const sign = sec < 0 ? '-' : '';
    const abs = Math.abs(sec);
    return `${sign}${Math.floor(abs / 60)}:${String(abs % 60).padStart(2, '0')}`;
  }
  function statusFor(sec) {
    if (sec < 0) return 'overdue';
    if (sec <= 90) return 'warning';
    if (sec <= 240) return 'normal';
    return 'fresh';
  }

  // ---------------- Selection (bump several items at once) ----------------
  const SELECTED = new Set();
  const selBar = document.createElement('div');
  selBar.className = 'sel-bar';
  selBar.hidden = true;
  document.body.appendChild(selBar);

  function renderSelBar() {
    const live = new Set((BOARD.tickets || []).flatMap(t => t.items.filter(i => !['ready', 'served'].includes(i.status)).map(i => i.id)));
    [...SELECTED].forEach(id => { if (!live.has(id)) SELECTED.delete(id); });
    selBar.hidden = SELECTED.size === 0;
    selBar.innerHTML = SELECTED.size
      ? `<span>${SELECTED.size} item${SELECTED.size === 1 ? '' : 's'} selected</span><button data-sel-bump>Ready: bump selected</button><button data-sel-clear class="sel-bar__clear">Clear</button>`
      : '';
    document.querySelectorAll('.kitem__sel').forEach(cb => { cb.checked = SELECTED.has(Number(cb.dataset.select)); });
  }
  selBar.addEventListener('click', async e => {
    if (e.target.closest('[data-sel-clear]')) { SELECTED.clear(); renderSelBar(); return; }
    if (e.target.closest('[data-sel-bump]')) {
      const ids = [...SELECTED]; SELECTED.clear();
      await act('POST', 'api/kitchen/items/bump', { item_ids: ids });
    }
  });

  // ---------------- Rendering ----------------
  function itemRowHTML(ticket, item) {
    const mods = item.modifiers.map(m => `<div class="kitem is-modifier"><span class="kitem__name">${esc(m)}</span></div>`).join('');
    const state = item.status === 'served' ? 'is-done' : item.status === 'ready' ? 'is-ready' : item.status === 'cooking' ? 'is-cooking' : '';
    const done = item.status === 'served' || item.status === 'ready';
    return `
      <div class="kitem ${state}" data-line="${item.id}" data-status="${item.status}">
        ${done ? '' : `<input type="checkbox" class="kitem__sel" data-select="${item.id}" title="Select to bump with others" ${SELECTED.has(item.id) ? 'checked' : ''}>`}
        <span class="kitem__qty">${esc(item.qty)}</span>
        <span class="kitem__name">${esc(item.name)}${item.size ? ' · ' + esc(item.size) : ''}${item.chef ? `<span class="kitem__chef" title="Chef">${esc(item.chef)}</span>` : ''}</span>
        ${item.can_adjust_weight ? `<button class="kitem__w" data-weight="${item.id}" data-name="${esc(item.name)}" data-qty="${item.qty}" title="Correct the cooked weight">kg</button>` : ''}
        <button class="kitem__recipe-btn" data-recipe="${item.item_id}" data-qty="${item.qty}" title="View recipe">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2Z"/><path d="M12 3v5h5"/></svg>
        </button>
        <span class="kitem__check" data-check="${item.id}" data-status="${item.status}" title="${done ? 'Bring this item back' : 'Ready: bump this item'}"></span>
      </div>${mods}${(item.notes || []).map(n => `<div class="kitem is-modifier kitem--note"><span class="kitem__name">💬 ${esc(n)}</span></div>`).join('')}`;
  }

  function ticketItemsHTML(ticket) {
    if (MODE.view === 'orders') return ticket.items.map(i => itemRowHTML(ticket, i)).join('');
    let html = '', last;
    ticket.items.forEach(item => {
      const course = item.course_name || null;
      if (course !== last) {
        if (ticket.vip && item.course_no === 0) html += '<div class="ticket__vip">VIP</div>';
        else if (course) html += `<div class="course-bar"><span>${esc(course)}</span></div>`;
        last = course;
      }
      html += itemRowHTML(ticket, item);
    });
    return html;
  }

  function renderDispatch() {
    const ago = t => { const r = t.items.filter(i => i.status === 'ready' && i.ready_at).map(i => Date.parse(i.ready_at)); return r.length ? Math.max(0, Math.floor((Date.now() - Math.min(...r)) / 60000)) : 0; };
    const auto = BOARD.settings && BOARD.settings.serve_mode === 'auto';
    board.innerHTML = (auto ? `<div class="held-strip" style="grid-column:1/-1">Auto-serve is on: ready items serve themselves after ${esc(BOARD.settings.auto_serve_seconds)} s. You can still serve them here sooner.</div>` : '') +
      (!BOARD.dispatch.length ? '<div class="recall-empty" style="grid-column:1/-1">Nothing is ready to go out.</div>' : '') +
      BOARD.dispatch.map(t => {
        const ready = t.items.filter(i => i.status === 'ready');
        const step = t.delco_step;
        return `<section class="ticket ticket--fresh" data-ticket-id="${t.id}">
          <div class="ticket__head"><div class="ticket__head-row"><div class="ticket__meta"><span>${esc(t.ticket_no)}</span><span>${esc(t.table || t.label)}</span>${t.delco ? `<span class="tag-delco">${t.delco === 'delivery' ? 'Delivery' : 'Collection'}</span>` : ''}</div>
            <span class="ticket__timer">${ago(t)} min</span></div><div class="ticket__waiter">${esc(t.waiter || '')}</div></div>
          <div class="ticket__body">${ready.map(i => `<div class="kitem is-ready" data-line="${i.id}"><span class="kitem__qty">${esc(i.qty)}</span><span class="kitem__name">${esc(i.name)}${i.size ? ' · ' + esc(i.size) : ''}${i.chef ? `<span class="kitem__chef">${esc(i.chef)}</span>` : ''}</span></div>`).join('')}</div>
          <div class="ticket__footer">${step ? `<button class="ticket__bump" data-step-order="${t.order_id}" data-step="${esc(step.code)}">${esc(step.name)} done</button>` : ''}<button class="ticket__bump ticket__serve" data-serve="${t.id}">Serve</button></div>
        </section>`;
      }).join('');
    ticketCountEl.textContent = BOARD.dispatch.length;
    overallTimerEl.textContent = '';
  }

  function renderPlaceBar() {
    let bar = document.getElementById('placeBar');
    const places = BOARD.places || [];
    if (!places.length || STATION === 'dispatch') { if (bar) bar.remove(); return; }
    if (!bar) { bar = document.createElement('div'); bar.id = 'placeBar'; bar.className = 'place-bar'; board.parentNode.insertBefore(bar, board); }
    const href = code => `?${code ? 'place=' + encodeURIComponent(code) : ''}`;
    bar.innerHTML = '<b>Station:</b>' + `<a href="${href('')}" class="${PLACE ? '' : 'is-on'}">All</a>` +
      places.map(p => `<a href="${href(p.code)}" class="${PLACE === p.code ? 'is-on' : ''}">${esc(p.name)}${p.open ? ` (${p.open})` : ''}</a>`).join('');
  }

  function adjacentHTML(t) {
    if (!(t.adjacent || []).length) return '';
    const word = { waiting: 'waiting', preparing: 'preparing', ready: 'ready' };
    return `<div class="ticket__adj" title="The same order at other production places. Each place bumps its own part.">Also: ${t.adjacent.map(a => `<span class="adj adj--${a.state}">${esc(a.place)} · ${a.item_count} item${a.item_count === 1 ? '' : 's'} · ${word[a.state]}</span>`).join('')}</div>`;
  }

  function renderChefBar() {
    let bar = document.getElementById('chefBar');
    if (true) { if (bar) bar.remove(); return; }
    if (!bar) { bar = document.createElement('div'); bar.id = 'chefBar'; bar.className = 'chef-bar'; board.parentNode.insertBefore(bar, board); }
    bar.innerHTML = '<b>Chef:</b>' + BOARD.chefs.map(c => `<button data-chef="${c.id}" class="${CHEF === c.id ? 'is-on' : ''}">${esc(c.name)}</button>`).join('') +
      (CHEF ? '<button data-chef="0">Clear</button>' : '') + (BOARD.settings && BOARD.settings.require_chef ? '<span style="opacity:.7">A chef is needed before an item starts.</span>' : '');
  }
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-chef]');
    if (!b) return;
    CHEF = Number(b.dataset.chef) || null;
    try { CHEF ? localStorage.setItem('kds.chef', String(CHEF)) : localStorage.removeItem('kds.chef'); } catch (x) { /* ignore */ }
    renderChefBar();
  });

  function pickChef() {
    return new Promise(resolve => {
      const wrap = document.createElement('div');
      wrap.className = 'chef-pick';
      wrap.innerHTML = `<div class="chef-pick__card"><b>Which chef is preparing this?</b>${(BOARD.chefs || []).map(c => `<button data-pick="${c.id}">${esc(c.name)}</button>`).join('') || '<p>No chefs are set up. Give a person the "Prepare meals" permission.</p>'}<button data-pick="0">Cancel</button></div>`;
      wrap.addEventListener('click', e => { const b = e.target.closest('[data-pick]'); if (!b) return; wrap.remove(); resolve(Number(b.dataset.pick) || null); });
      document.body.appendChild(wrap);
    });
  }

  function renderBoard() {
    if (STATION === 'dispatch') { renderDispatch(); return; }
    renderChefBar();
    renderPlaceBar();
    const cancels = BOARD.cancels.map(c => `
      <div class="cancel-strip" data-cancel-row="${c.id}"><span>CANCELLED · ${esc(c.label)} · ${c.lines.map(l => `${esc(l.qty)}× ${esc(l.name)}`).join(', ')}</span><button data-cancel="${c.id}">Seen</button></div>`).join('');
    const empty = !BOARD.tickets.length ? '<div class="recall-empty" style="grid-column:1/-1">No open tickets. New orders show up here as soon as they are sent.</div>' : '';
    const held = (BOARD.held || []).length
      ? `<div class="held-strip"><b>Waiting courses</b>${BOARD.held.map(h => `<button data-fire-course="${h.order_id}" data-course="${h.course_no}" title="Send ${esc(h.course_name || 'this course')} to the kitchen">Fire ${esc(h.course_name || 'course ' + h.course_no)} · ${esc(h.label)} (${h.count})</button>`).join('')}</div>`
      : '';
    board.innerHTML = held + cancels + empty + BOARD.tickets.map(t => {
      const sec = remainingSeconds(t);
      return `
        <section class="ticket ticket--${statusFor(sec)}" data-ticket-id="${t.id}">
          <div class="ticket__head">
            <div class="ticket__head-row">
              <div class="ticket__meta">
                <span title="Guests"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>${t.guests}</span>
                <span title="Ticket"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 9h16M9 4v16"/></svg>${esc(t.ticket_no)}</span>
                <span title="Table"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 12h20M4 12v6M20 12v6"/></svg>${esc(t.table || t.label)}</span>
              </div>
              <span class="ticket__timer" data-timer="${t.id}">${formatCountdown(sec)}</span>
            </div>
            <div class="ticket__waiter">${t.vip ? '★ TOP PRIORITY · ' : ''}${esc(t.waiter || '')}${t.place ? `<span class="tag-place">${esc(t.place)}</span>` : ''}</div>
          </div>
          ${adjacentHTML(t)}
          <div class="ticket__body">${ticketItemsHTML(t)}${t.notes.map(n => `<div class="ticket__note">“${esc(n)}”</div>`).join('')}</div>
          ${t.upcoming.length ? `<div class="ticket__next">Coming: ${t.upcoming.map(u => `${esc(u.course_name)} (${u.count})`).join(', ')}</div>` : ''}
          <div class="ticket__footer"><button class="ticket__bump" data-bump="${t.id}">Ready: bump ticket</button>${BOARD.tickets.filter(x => x.order_id === t.order_id).length > 1 ? `<button class="ticket__bump ticket__bump--all" data-bump-order="${t.order_id}">Bump whole order</button>` : ''}</div>
        </section>`;
    }).join('');
    ticketCountEl.textContent = BOARD.tickets.length;
    tickTimers();
    renderSelBar();
  }

  // One delegated handler: no per-row listeners to lose on every refresh.
  board.addEventListener('click', async e => {
    const recipeBtn = e.target.closest('[data-recipe]');
    if (recipeBtn) { openRecipe(recipeBtn.dataset.recipe, recipeBtn.dataset.qty); return; }
    const w = e.target.closest('[data-weight]');
    if (w) { adjustWeight(w.dataset.weight, w.dataset.name, w.dataset.qty); return; }
    const sel = e.target.closest('[data-select]');
    if (sel) {
      const id = Number(sel.dataset.select);
      if (SELECTED.has(id)) SELECTED.delete(id); else SELECTED.add(id);
      renderSelBar();
      return;
    }
    const fire = e.target.closest('[data-fire-course]');
    if (fire) { await act('POST', `api/kitchen/orders/${fire.dataset.fireCourse}/fire-course`, { course_no: Number(fire.dataset.course) }); return; }
    const all = e.target.closest('[data-bump-order]');
    if (all) {
      if (!(await PosModal.confirm({ title: 'Bump whole order?', message: 'Every open ticket of this order will be marked ready.', okLabel: 'Bump order' }))) return;
      await act('POST', `api/kitchen/orders/${all.dataset.bumpOrder}/bump`, PLACE ? { place: PLACE } : undefined);
      return;
    }
    const sv = e.target.closest('[data-serve]');
    if (sv) { await act('POST', `api/kitchen/tickets/${sv.dataset.serve}/serve`); return; }
    const stp = e.target.closest('[data-step-order]');
    if (stp) { await act('POST', `api/kitchen/orders/${stp.dataset.stepOrder}/step`, { step: stp.dataset.step }); return; }
    const chk = e.target.closest('[data-check]');
    if (chk) {
      if (chk.dataset.status === 'served' || chk.dataset.status === 'ready') await act('POST', `api/kitchen/items/${chk.dataset.check}/status`, { status: 'queued' });
      else await act('POST', 'api/kitchen/items/bump', { item_ids: [Number(chk.dataset.check)] });
      return;
    }
    const bump = e.target.closest('[data-bump]');
    if (bump) { await act('POST', `api/kitchen/tickets/${bump.dataset.bump}/bump`); return; }
    const c = e.target.closest('[data-cancel]');
    if (c) { await act('POST', `api/kitchen/cancels/${c.dataset.cancel}/ack`); return; }
    const row = e.target.closest('.kitem[data-line]');
    if (row) {
      if (STATION === 'dispatch') return;
      const next = { queued: 'cooking', cooking: 'ready', ready: 'queued', served: 'queued' }[row.dataset.status];
      await act('POST', `api/kitchen/items/${row.dataset.line}/status`, { status: next });
    }
  });

  let lastSig = null, POINTER_DOWN = false;
  document.addEventListener('pointerdown', () => { POINTER_DOWN = true; }, true);
  ['pointerup', 'pointercancel'].forEach(ev => document.addEventListener(ev, () => { setTimeout(() => { POINTER_DOWN = false; }, 50); }, true));

  // Watching needs no sign-in. Every change asks for the person's own code, at every stage.
  async function act(method, url, body) {
    try {
      const code = await PosModal.pin({ title: STATION === 'dispatch' ? 'Dispatch' : 'Your code', message: STATION === 'dispatch' ? 'Enter your code to dispatch.' : 'Enter your code to move this order on.' });
      if (!code) return;
      const d = await api(method, url, Object.assign({}, body || {}, { code }));
      if (!d.ok) toast(d.error || 'That did not go through.');
      else if (d.by) toast(d.by + ' — done.');
    } catch (e) { toast('No connection. Try again.'); }
    await refresh();
  }

  // ---------------- Live timers ----------------
  function tickTimers() {
    document.querySelectorAll('[data-timer]').forEach(el => {
      const t = BOARD.tickets.find(x => x.id === Number(el.dataset.timer));
      if (!t) return;
      const sec = remainingSeconds(t);
      el.textContent = formatCountdown(sec);
      const card = el.closest('.ticket');
      card.className = card.className.replace(/ticket--\w+/, `ticket--${statusFor(sec)}`);
    });
    overallTimerEl.textContent = BOARD.tickets.length ? formatCountdown(Math.min(...BOARD.tickets.map(remainingSeconds))) : '0:00';
  }
  setInterval(tickTimers, 1000);

  // ---------------- Other views ----------------
  function renderItems() {
    itemsView.innerHTML = `<table class="items-table"><thead><tr><th>Item</th><th>Open qty</th></tr></thead><tbody>
      ${BOARD.items.map(r => `<tr><td>${esc(r.name)}</td><td>${esc(r.qty)}</td></tr>`).join('') || '<tr><td colspan="2" style="text-align:center; color:#888;">No open items</td></tr>'}</tbody></table>`;
  }

  function renderPlan() {
    const h = BOARD.hourly;
    planView.innerHTML = `<div class="plan-title">Items sent today, by hour</div>` + (h.rows.length ? `<table class="plan-table"><thead><tr class="hours-row"><th class="name-col">Item name</th>
      ${h.hours.map(x => `<th>${x}:00</th>`).join('')}<th class="total-col">Total ▲</th></tr></thead><tbody>
      ${h.rows.map(r => `<tr><td class="name-col">${esc(r.name)}</td>${r.counts.map(c => `<td>${c || '-'}</td>`).join('')}<td class="total-col">${r.total}</td></tr>`).join('')}</tbody></table>`
      : '<div class="recall-empty">Nothing has been sent to the kitchen today.</div>');
  }

  function renderRecall() {
    recallView.innerHTML = BOARD.recalled.length ? BOARD.recalled.map(t => `
      <div class="recall-card"><div class="recall-card__info"><b>Ticket ${esc(t.ticket_no)} · ${esc(t.label)}</b>
        ${t.items.map(i => `${esc(i.qty)}× ${esc(i.name)}`).join(', ')}</div>
        <button class="recall-btn" data-restore="${t.id}">Recall</button></div>`).join('')
      : '<div class="recall-empty">No bumped tickets in the last hour.</div>';
  }
  recallView.addEventListener('click', e => {
    const b = e.target.closest('[data-restore]');
    if (b) act('POST', `api/kitchen/tickets/${b.dataset.restore}/recall`);
  });

  // ---------------- Recipe modal ----------------
  const recipeOverlay = document.getElementById('recipeOverlay');
  async function openRecipe(itemId, qty) {
    try {
      const d = await api('GET', `api/kitchen/recipe/${itemId}?qty=${encodeURIComponent(qty || 1)}`);
      if (!d.ok) { toast(d.error || 'No recipe.'); return; }
      const r = d.recipe;
      document.getElementById('recipeTitle').textContent = r.name.toUpperCase();
      document.getElementById('recipeWeight').textContent = r.weighed ? 'Quantities are per kg of the cooked item.' : 'Quantities are per portion.';
      document.getElementById('recipeQtyHead').textContent = `For ${qty}`;
      document.getElementById('recipeRows').innerHTML = r.rows.length ? r.rows.map((x, i) =>
        `<tr><td>${i + 1}</td><td>${esc(x.name)}</td><td>${esc(x.unit)}</td><td>${Number(x.per_unit).toFixed(3)}</td><td>${Number(x.for_qty).toFixed(3)}</td></tr>`).join('')
        : '<tr><td colspan="5">No recipe on file for this item.</td></tr>';
      document.getElementById('recipeCookTime').textContent = 'Not recorded';
      document.getElementById('recipePrep').textContent = 'No preparation notes recorded for this item.';
      recipeOverlay.classList.add('is-open');
    } catch (e) { toast('Could not load the recipe.'); }
  }
  document.getElementById('recipeCloseBtn').addEventListener('click', () => recipeOverlay.classList.remove('is-open'));
  recipeOverlay.addEventListener('click', e => { if (e.target === recipeOverlay) recipeOverlay.classList.remove('is-open'); });
  document.getElementById('recipeTab').addEventListener('click', () => toast('Tap the page icon on an item to see its recipe.'));

  // ---------------- Chef weight correction ----------------
  async function adjustWeight(line, name, qty) {
    const kg = await PosModal.number({ title: 'Cooked weight', label: `${name} (now ${qty} kg)`, value: qty, unit: 'kg', decimals: 3, min: 0.001, okLabel: 'Next' });
    if (kg === null) return;
    const reason = (await PosModal.text({ title: 'Reason for the change', required: true, requiredMessage: 'A reason is required.', presets: ['Weighed after cooking', 'Scale error', 'Trimmed'], okLabel: 'Change weight' })) || '';
    if (reason.trim().length < 3) return;
    let body = { net_kg: Number(kg), reason: reason.trim() };
    const code = await PosModal.pin({ title: 'Your code', message: 'Enter your code to change the weight.' });
    if (!code) return;
    body.code = code;
    let d = await api('POST', `api/kitchen/items/${line}/weight`, body);
    if (d.authorization_required) {
      const pin = await PosModal.pin({ message: d.error || 'Someone with permission must confirm. Enter their PIN.' });
      if (!pin) return;
      d = await api('POST', `api/kitchen/items/${line}/weight`, Object.assign(body, { authorizer_pin: pin }));
    }
    toast(d.ok ? 'Weight updated.' : (d.error || 'Not changed.'));
    refresh();
  }

  // ---------------- Tabs ----------------
  const views = { board, itemsView, planView, recallView };
  function showView(name) {
    Object.values(views).forEach(v => { v.style.display = 'none'; });
    if (name === 'items') { itemsView.style.display = 'block'; renderItems(); }
    else if (name === 'plan') { planView.style.display = 'block'; renderPlan(); }
    else if (name === 'recall') { recallView.style.display = 'flex'; renderRecall(); }
    else { board.style.display = 'grid'; }
  }
  document.querySelectorAll('.nav-tab[data-tab]').forEach(btn => {
    btn.addEventListener('click', () => {
      const tab = btn.dataset.tab;
      if (tab === 'settings') return;
      document.querySelectorAll('.nav-tab[data-tab]').forEach(b => b.classList.remove('is-active'));
      btn.classList.add('is-active');
      activeTab = tab; lastSig = null;
      if (tab === 'courses' || tab === 'orders') { MODE.view = tab; showView('board'); renderBoard(); } else showView(tab);
    });
  });

  // ---------------- Data ----------------
  async function refresh() {
    if (busy) return;
    busy = true;
    try {
      const d = await api('GET', 'api/kitchen/board' + (PLACE ? '?place=' + encodeURIComponent(PLACE) : ''));
      if (d.http === 403) { linkBanner.textContent = 'This account may not use the kitchen display.'; linkBanner.style.display = 'block'; return; }
      if (d.ok) {
        linkBanner.style.display = 'none';
        // Rebuilding the board while nothing changed (every 3 s) or while a finger is down swallows taps and ticks: selecting an order never registered.
        const sig = JSON.stringify(d, (k, v) => (k === 'server_time' || k === 'elapsed_seconds' || k === 'http') ? undefined : v);
        if (sig === lastSig || POINTER_DOWN) return;
        lastSig = sig;
        BOARD = d; fetchedAt = Date.now();
        if (STATION === 'dispatch' || activeTab === 'courses' || activeTab === 'orders') renderBoard();
        else showView(activeTab);
      }
    } catch (e) { if (e.message !== 'unauthenticated') { linkBanner.textContent = 'No connection to the server. Showing the last update.'; linkBanner.style.display = 'block'; } }
    finally { busy = false; }
  }

  function tickClock() { clockEl.textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }); }
  tickClock();
  setInterval(tickClock, 1000);
  if (STATION === 'dispatch') { document.body.classList.add('station-dispatch'); const br = document.querySelector('.topstrip__brand'); if (br) br.textContent = 'MensaOS Dispatch'; document.title = 'MensaOS — Dispatch'; }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  refresh();
  setInterval(refresh, 3000);
})();
