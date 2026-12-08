// MensaOS POS — Dine-in floor plan behaviour
// Tries api/tables/floorplan first; falls back to the local demo
// layout below if the API isn't reachable (no server running yet, or
// you're previewing over file://). Tapping an available table when
// the API IS live actually opens a real order row via
// api/orders/open — this is no longer just a UI simulation.
//
// Interaction model:
//   tap / short click  -> opens the table straight into Order Screen
//   press and hold     -> opens the Table Info modal (status + issues)

(function () {
  const CUR = (window.POS && window.POS.currency) || 'KSh';

  const LONG_PRESS_MS = 500;
  let usingLiveData = false;

  // ---------------- Local fallback layout ----------------
  // Used only when the API can't be reached. Shape kept intentionally
  // identical to what the API returns (see normalizeApiSections below)
  // so renderFloor/openTableModal don't need two code paths.
  const LOCAL_SECTIONS = {
    Bar: [
      { id:1,  label:'1',  x:12, y:16, shape:'square', status:'flagged', minutesOpen:21, itemCount:1, waiter:null, flag:true, br:{ type:'R', tier:'red', time:'1:48 PM' } },
      { id:2,  label:'2',  x:24, y:16, shape:'square', status:'available' },
      { id:3,  label:'3',  x:36, y:16, shape:'square', status:'occupied', minutesOpen:5, itemCount:2, waiter:'Lily', orderAmount:18 },
      { id:4,  label:'4',  x:48, y:16, shape:'square', status:'occupied', minutesOpen:3, itemCount:1, waiter:'Lily', orderAmount:14, br:{ type:'B', tier:'green', time:'5:00 PM' } },
      { id:5,  label:'5',  x:60, y:16, shape:'square', status:'idle', flag:true },
      { id:7,  label:'7',  x:72, y:16, shape:'square', status:'urgent', minutesOpen:42, itemCount:2, waiter:'Lily', orderAmount:21, flag:true },
      { id:14, label:'14', x:84, y:16, shape:'square', status:'occupied', minutesOpen:2, itemCount:1, waiter:'Lily', orderAmount:9 },
      { id:11, label:'11', x:28, y:52, shape:'circle', status:'flagged', name:'Barbara', minutesOpen:15, itemCount:2, waiter:'Barbara' },
      { id:12, label:'12', x:52, y:52, shape:'circle', status:'flagged', name:'Barbara', minutesOpen:10, itemCount:1, waiter:'Barbara' },
      { id:13, label:'13', x:76, y:50, shape:'circle', status:'occupied', name:'John Smith', itemCount:2, waiter:'Barbara' },
      { id:10, label:'10', x:27, y:82, shape:'square', status:'flagged', flag:true },
      { id:9,  label:'9',  x:36, y:82, shape:'square', status:'occupied', minutesOpen:28, itemCount:1, waiter:'Lily', orderAmount:11, flag:true },
      { id:8,  label:'8',  x:45, y:82, shape:'square', status:'idle', br:{ type:'R', tier:'yellow', time:'2:46 PM' } },
      { id:6,  label:'6',  x:54, y:82, shape:'square', status:'available' }
    ],
    Terrace: [
      { id:21, label:'21', x:20, y:25, shape:'square', status:'available' },
      { id:22, label:'22', x:40, y:25, shape:'square', status:'occupied', minutesOpen:10, itemCount:2, waiter:'Eugene', orderAmount:17 },
      { id:23, label:'23', x:60, y:25, shape:'square', status:'available' },
      { id:24, label:'24', x:80, y:25, shape:'square', status:'idle' },
      { id:25, label:'25', x:30, y:65, shape:'circle', status:'occupied', name:'Diego', waiter:'Diego' },
      { id:26, label:'26', x:60, y:65, shape:'circle', status:'available' }
    ],
    'Main Restaurant': [
      { id:31, label:'31', x:14, y:20, shape:'square', status:'occupied', itemCount:1, waiter:'James' },
      { id:32, label:'32', x:30, y:20, shape:'square', status:'available' },
      { id:33, label:'33', x:46, y:20, shape:'square', status:'flagged', flag:true },
      { id:34, label:'34', x:62, y:20, shape:'square', status:'idle' },
      { id:35, label:'35', x:78, y:20, shape:'square', status:'available' },
      { id:36, label:'36', x:22, y:55, shape:'circle', status:'occupied', name:'Wren', waiter:'Wren' },
      { id:37, label:'37', x:48, y:55, shape:'circle', status:'available' },
      { id:38, label:'38', x:74, y:55, shape:'circle', status:'idle' },
      { id:39, label:'39', x:35, y:85, shape:'square', status:'available' },
      { id:40, label:'40', x:55, y:85, shape:'square', status:'urgent', flag:true }
    ]
  };

  let SECTIONS = LOCAL_SECTIONS;
  let currentSection = 'Bar';

  const sectionsNav = document.getElementById('sections');
  const canvas = document.getElementById('floorCanvas');

  // ---------------- Load real data, fall back on failure ----------------
  function normalizeApiSections(apiSections) {
    const out = {};
    apiSections.forEach(section => {
      out[section.name] = section.tables.map(t => ({
        id: t.id,           // real DB id — used for API calls
        label: t.label,     // display number
        x: t.x, y: t.y, shape: t.shape,
        status: t.status,
        tone: t.tone || null,
        waiter: t.order ? t.order.waiter : null,
        minutesOpen: t.order ? t.order.minutes_open : null,
        itemCount: t.order ? t.order.item_count : null,
        orderAmount: t.order ? t.order.subtotal : null,
        orderId: t.order ? t.order.id : null,
        flag: t.order ? (t.order.issues.length > 0) : false,
        issues: t.order ? t.order.issues : null,        // real reasons, computed by the server
        guestCount: t.order ? t.order.guest_count : null,
        courses: t.order ? t.order.courses : null,
      }));
    });
    return out;
  }

  let SERVICE = { ask_guests: true, use_courses: false };

  // Picking a free table asks how many guests sit down (unless the site switched that off); each guest becomes a tab on the order.
  async function guestsFor(tables) {
    if (!SERVICE.ask_guests || !window.GuestPrompt) return 1;
    const first = tables[0];
    return GuestPrompt.ask({ label: first.label, seats: first.seats || first.capacity || null, tables: tables.map(t => t.label) });
  }

  function loadFloorPlan() {
    return fetch('api/tables/floorplan')
      .then(res => {
        const contentType = res.headers.get('content-type') || '';
        if (!contentType.includes('application/json')) throw new Error('no api');
        if (res.status === 401) { window.location.href = '/'; throw new Error('unauthenticated'); }
        return res.json();
      })
      .then(data => {
        if (!data.ok) throw new Error(data.error || 'floorplan failed');
        SECTIONS = normalizeApiSections(data.sections);
        SERVICE = data.service || SERVICE;
        usingLiveData = true;
        if (data.nothing_assigned) setTimeout(() => { const c = document.getElementById('floorCanvas'); if (c) c.innerHTML = '<p style="padding:24px;font-size:16px"><b>No tables are assigned to you yet.</b> Ask your manager or supervisor. You can still take orders on a tab.</p>'; }, 0);
      })
      .catch(() => {
        SECTIONS = LOCAL_SECTIONS; // keep the static demo experience
        usingLiveData = false;
      });
  }

  // ---------------- Table Info modal ----------------
  const overlay = document.getElementById('tableModalOverlay');
  const modalChips = document.getElementById('modalChips');
  const modalTableId = document.getElementById('modalTableId');
  const modalDetails = document.getElementById('modalDetails');
  const modalIssues = document.getElementById('modalIssues');
  const modalCloseBtn = document.getElementById('modalCloseBtn');

  function detailsFor(table) {
    const isAvailable = table.status === 'available';
    const issuesByStatus = {
      flagged: ['Order has been open for a long time.', "Server hasn't attended to this table in a while."],
      urgent: ['Maximum permissible amount per guest is exceeded.', 'Guest bill was printed a long time ago.'],
      idle: ['Cooking or serving appears delayed.'],
      occupied: [],
      available: []
    };
    const live = Array.isArray(table.issues);
    return {
      courses: isAvailable ? 'Not in use' : (live ? (table.courses && table.courses.length ? table.courses.join(', ') : 'No items yet') : 'Main course served'),
      guest: isAvailable ? 'Not specified' : (live && table.guestCount ? `${table.guestCount} guest${table.guestCount === 1 ? '' : 's'}` : '1 guest'),
      timeOpen: (!isAvailable && table.minutesOpen != null) ? `${table.minutesOpen} min` : null,
      amount: (!isAvailable && table.orderAmount != null) ? table.orderAmount : null,
      waiter: table.waiter || (isAvailable ? null : 'Unassigned'),
      reservation: 'No',
      issues: live ? table.issues : (issuesByStatus[table.status] || [])
    };
  }

  function chipsFor(table) {
    const count = table.itemCount && table.itemCount > 1 ? table.itemCount : 1;
    if (count <= 1) return [{ id: table.label, status: table.status, flagged: !!table.flag }];
    return Array.from({ length: count }, (_, i) => ({
      id: `${table.label}-${i + 1}`,
      status: i === 0 ? table.status : 'flagged',
      flagged: true
    }));
  }

  function openTableModal(table) {
    const details = detailsFor(table);
    const chips = chipsFor(table);

    modalTableId.textContent = table.label;

    modalChips.innerHTML = chips.map((c, i) => `
      <div class="chip chip--${c.status} ${i === 0 ? 'is-selected' : ''}">
        ${c.flagged ? '<span class="chip__badge">!</span>' : ''}
        ${c.id}
      </div>
    `).join('');

    const rows = [
      ['Courses', details.courses, details.courses === 'Not in use'],
      ['Guest', details.guest, details.guest === 'Not specified'],
      ['Time since order taking', details.timeOpen || 'Not in use', !details.timeOpen],
      ['Order amount', details.amount != null ? `${CUR} ${Number(details.amount).toFixed(2)}` : 'Not in use', details.amount == null],
      ['Waiter', details.waiter || 'Not assigned', !details.waiter],
      ['Reservation', details.reservation, details.reservation === 'No']
    ];
    modalDetails.innerHTML = rows.map(([label, value, muted]) => `
      <div class="detail-item">
        <div class="label">${label}</div>
        <div class="value ${muted ? 'is-muted' : ''}">${value}</div>
      </div>
    `).join('');

    modalIssues.innerHTML = details.issues.length === 0
      ? `<div class="no-issues">No current issues with this table.</div>`
      : details.issues.map(issue => `
        <div class="issue-card">
          <span>${issue}</span>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/></svg>
        </div>
      `).join('');

    overlay.classList.add('is-open');
  }

  function closeTableModal() { overlay.classList.remove('is-open'); }
  modalCloseBtn.addEventListener('click', closeTableModal);
  overlay.addEventListener('click', (e) => { if (e.target === overlay) closeTableModal(); });

  // ---------------- Sections + floor rendering ----------------
  function renderSectionsNav(activeName) {
    sectionsNav.innerHTML = Object.keys(SECTIONS).map(name => `
      <button class="section-btn ${name === activeName ? 'is-active' : ''}" data-section="${name}">
        <span class="section-btn__name">${name}</span>
        <span class="section-btn__count">${SECTIONS[name].length} tables</span>
      </button>
    `).join('');
    sectionsNav.querySelectorAll('.section-btn').forEach(btn => {
      btn.addEventListener('click', () => renderFloor(btn.dataset.section));
    });
  }

  function renderFloor(sectionName) {
    currentSection = sectionName;
    const tables = SECTIONS[sectionName] || [];
    canvas.innerHTML = tables.map(t => `
      <div class="table table--${t.shape} table--${t.status}${t.tone ? ' table--' + t.tone : ''}" data-id="${t.id}" style="left:${t.x}%; top:${t.y}%;">
        ${t.tone === 'gold' ? '<span class="table__tone">Bill</span>' : t.tone === 'green' ? '<span class="table__tone">Served</span>' : ''}
        ${t.waiter ? `<span class="table__name">${t.waiter}</span>` : ''}
        ${t.flag ? `<span class="table__badge">!</span>` : ''}
        <span class="table__id">${t.label}</span>
        ${t.itemCount ? `<span class="table__meta">${t.itemCount} item${t.itemCount === 1 ? '' : 's'}</span>` : ''}
        ${t.minutesOpen != null ? `<span class="table__meta">${t.minutesOpen} min</span>` : ''}
        ${t.br ? `<span class="table__br table__br--${t.br.tier}">${t.br.type} <b>${t.br.time}</b></span>` : ''}
      </div>
    `).join('');

    renderSectionsNav(sectionName);
    attachPressHandlers();
  }

  function attachPressHandlers() {
    canvas.querySelectorAll('.table').forEach(el => {
      let pressTimer = null;
      let longPressFired = false;

      const start = () => {
        longPressFired = false;
        pressTimer = setTimeout(() => {
          longPressFired = true;
          const table = (SECTIONS[currentSection] || []).find(t => String(t.id) === el.dataset.id);
          if (table) openTableModal(table);
        }, LONG_PRESS_MS);
      };
      const cancel = () => clearTimeout(pressTimer);
      const release = () => {
        clearTimeout(pressTimer);
        if (!longPressFired) openTable(el.dataset.id);
      };

      el.addEventListener('pointerdown', start);
      el.addEventListener('pointerup', release);
      el.addEventListener('pointerleave', cancel);
      el.addEventListener('pointercancel', cancel);
      el.addEventListener('contextmenu', (e) => e.preventDefault());
    });
  }

  // "Choose several": tap free tables to outline them, then OK opens one order spanning all of them.
  const picked = new Set();
  let picking = false;
  function updatePickUi() {
    const btn = document.getElementById('chooseSeveralBtn');
    const ok = document.getElementById('chooseSeveralOk');
    if (btn) btn.classList.toggle('is-active', picking);
    if (ok) { ok.hidden = !picking; ok.textContent = `OK (${picked.size})`; }
    canvas.querySelectorAll('.table').forEach(el => { el.style.outline = picked.has(el.dataset.id) ? '3px solid #f2c200' : ''; });
  }
  function openPicked() {
    const ids = [...picked];
    if (!ids.length) { picking = false; updatePickUi(); return; }
    const all = Object.values(SECTIONS).flat();
    const first = all.find(t => String(t.id) === ids[0]);
    guestsFor(ids.map(i => all.find(t => String(t.id) === i)).filter(Boolean)).then(guests => {
      if (guests === null) return;   // cancelled
      return fetch('api/orders/open', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ table_id: Number(ids[0]), table_ids: ids.slice(1).map(Number), guest_count: guests }),
      }).then(r => r.json()).then(data => {
        if (data.ok) window.location.href = `order-screen?table=${first ? first.label : ''}&order=${data.order_id}`;
        else alert(data.error || 'Could not open these tables.');
      });
    });
  }
  document.addEventListener('click', (e) => {
    if (e.target.closest('#chooseSeveralBtn')) { picking = !picking; picked.clear(); updatePickUi(); }
    if (e.target.closest('#chooseSeveralOk')) openPicked();
  });

  function openTable(id) {
    const table = (SECTIONS[currentSection] || []).find(t => String(t.id) === id);
    if (!table) return;

    if (picking && usingLiveData && !table.orderId) {
      if (picked.has(id)) picked.delete(id); else picked.add(id);
      updatePickUi();
      return;
    }

    // No live backend — behave exactly like before this integration.
    if (!usingLiveData) {
      window.location.href = `order-screen?table=${table.label}`;
      return;
    }

    // Already has an open order — just go straight to it.
    if (table.orderId) {
      window.location.href = `order-screen?table=${table.label}&order=${table.orderId}`;
      return;
    }

    // Free table on a live backend — ask how many guests, then actually open a real order row with that many guest tabs.
    guestsFor([table]).then(guests => {
      if (guests === null) return null;   // cancelled: the table stays free
      return fetch('api/orders/open', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ table_id: table.id, guest_count: guests }),
    });
    })
      .then(res => res && res.json())
      .then(data => {
        if (!data) return;
        if (data.ok) {
          window.location.href = `order-screen?table=${table.label}&order=${data.order_id}`;
        } else {
          alert(data.error || 'Could not open this table.');
        }
      })
      .catch(() => { window.location.href = `order-screen?table=${table.label}`; });
  }

  loadFloorPlan().then(() => renderFloor('Bar'));

  // ---------------- Table status (colour key) modal ----------------
  const STATUS_KEY = [
    ['available', 'Available', 'Free. Tap to start an order.', 'var(--surface,#fff)', '#99a'],
    ['occupied', 'Occupied', 'An order is open and being served.', 'var(--sage-600)', 'var(--sage-700)'],
    ['idle', 'Idle', 'Open for a while with nothing new ordered.', 'var(--ink-400)', 'var(--ink-600)'],
    ['flagged', 'Flagged', 'Something needs a look, such as a bill not yet printed.', 'var(--navy-900)', 'var(--navy-950)'],
    ['urgent', 'Urgent', 'Waiting too long. Needs attention now.', '#C1443A', '#8f2f27'],
    ['held', 'On hold', 'The order is held and not yet sent.', '#5b6b8c', '#fff'],
    ['gold', 'Bill printed', 'The guest bill was printed. Waiting for payment.', '#D9A520', '#A67C00'],
    ['green', 'Served', 'The kitchen finished everything that was sent.', '#1FA85A', '#0F7A3A'],
  ];
  const statusOverlay = document.getElementById('statusOverlay');
  function effective(t) { return t.tone || t.status; }
  function openStatusModal() {
    const here = {}, all = {};
    Object.entries(SECTIONS).forEach(([name, list]) => list.forEach(t => {
      const k = effective(t);
      all[k] = (all[k] || 0) + 1;
      if (name === currentSection) here[k] = (here[k] || 0) + 1;
    }));
    document.getElementById('stColSection').textContent = currentSection || 'Here';
    document.getElementById('stList').innerHTML = STATUS_KEY.map(([k, name, desc, bg, bd]) => `
      <div class="st-row"><span class="st-sw" style="background:${bg};border-color:${bd}"></span>
        <div><div class="st-name">${name}</div><div class="st-desc">${desc}</div></div>
        <div class="st-n ${here[k] ? '' : 'zero'}">${here[k] || 0}</div><div class="st-n ${all[k] ? '' : 'zero'}">${all[k] || 0}</div></div>`).join('');
    statusOverlay.classList.add('is-open');
  }
  const closeStatusModal = () => statusOverlay.classList.remove('is-open');
  document.getElementById('tableColorBtn').addEventListener('click', openStatusModal);
  document.getElementById('stClose').addEventListener('click', closeStatusModal);
  statusOverlay.addEventListener('click', e => { if (e.target === statusOverlay) closeStatusModal(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') closeStatusModal(); });
})();
