// Mentor KDS — Kitchen Display view (Vue)
// PHP note: TICKETS should stream from the same order records the
// front-of-house screens write to. Recipe data belongs in its own
// menu-item table alongside ingredients/cook times.
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .app{
    background:var(--navy-800);display:flex; flex-direction:column; height:100vh;}

  /* ---------- THIN TOP STRIP ---------- */
  .topstrip{
    display:flex; align-items:center; justify-content:space-between;
    background:var(--navy-950);
    color:rgba(219,242,252,0.6);
    padding:4px 14px;
    font-family:var(--font-mono);
    font-size:11px;
    flex:0 0 auto;
  }
  .topstrip__brand{color:var(--sage-500); font-weight:600; letter-spacing:.08em;}
  .topstrip__right{display:flex; align-items:center; gap:10px; color:var(--cream-050);}
  .status-dot{width:7px; height:7px; border-radius:50%; background:var(--sage-500); display:inline-block;}

  /* ---------- TICKET GRID ---------- */
  .board{
    flex:1;
    overflow-y:auto;
    padding:16px;
    display:grid;
    grid-template-columns:repeat(auto-fill, minmax(260px, 1fr));
    gap:14px;
    align-content:start;
  }

  .ticket{
    background:#E4F1F8;
    border-radius:var(--radius-sm);
    overflow:hidden;
    box-shadow:0 4px 14px rgba(0,0,0,0.28);
    display:flex;
    flex-direction:column;
  }
  .ticket__head{
    padding:8px 12px 6px;
    color:#fff;
  }
  .ticket__head-row{display:flex; align-items:flex-start; justify-content:space-between;}
  .ticket__meta{display:flex; align-items:center; gap:10px; font-size:12.5px; font-weight:600;}
  .ticket__meta span{display:flex; align-items:center; gap:3px;}
  .ticket__timer{font-family:var(--font-mono); font-size:26px; font-weight:700; line-height:1;}
  .ticket__waiter{display:flex; align-items:center; gap:5px; font-size:12px; margin-top:2px; opacity:.92;}

  .ticket--fresh   .ticket__head{background:#3B6FA8;}
  .ticket--normal  .ticket__head{background:#2F8FB0;}
  .ticket--warning .ticket__head{background:var(--gold-500); color:var(--navy-950);}
  .ticket--overdue .ticket__head{background:#C1443A;}
  .ticket--ready   .ticket__head{background:var(--sage-600);}

  .ticket__vip{
    background:#DAD8CC;
    color:#B0452E;
    text-align:center;
    font-weight:700;
    font-size:12.5px;
    letter-spacing:.06em;
    padding:5px;
  }

  .course-bar{
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:#DCE9F2;
    color:#2F5C82;
    font-weight:700;
    font-size:12.5px;
    letter-spacing:.04em;
    padding:6px 12px;
  }

  .kitem{
    display:flex;
    align-items:center;
    gap:10px;
    padding:7px 12px;
    border-bottom:1px solid rgba(0,0,0,0.06);
    cursor:pointer;
    background:#fff;
  }
  .kitem:hover{background:#F7F6F0;}
  .kitem.is-modifier{
    padding-left:26px;
    font-style:italic;
    color:#6b6f7a;
    font-size:12.5px;
    cursor:default;
    background:#fafaf7;
  }
  .kitem.is-modifier:hover{background:#fafaf7;}
  .kitem__qty{
    flex:0 0 auto;
    width:20px; height:20px;
    border-radius:4px;
    background:#e2e4ea;
    color:#2b2f45;
    font-size:11.5px;
    font-weight:700;
    display:flex; align-items:center; justify-content:center;
  }
  .kitem__name{flex:1; font-size:14px; color:#22242e; font-weight:500;}
  .kitem.is-done .kitem__name{color:#9aa0ab; text-decoration:line-through;}
  .kitem__check{
    flex:0 0 auto;
    width:18px; height:18px;
    border-radius:4px;
    border:2px solid #b7bcc4;
    background:transparent;
  }
  .kitem.is-done .kitem__check{
    background:var(--check-color, var(--sage-600));
    border-color:var(--check-color, var(--sage-600));
  }
  .kitem__recipe-btn{
    flex:0 0 auto;
    background:none; border:none; color:#9aa0ab; cursor:pointer;
    display:flex; align-items:center;
  }
  .kitem__recipe-btn:hover{color:var(--sage-700);}

  .ticket__footer{
    margin-top:auto;
    display:flex;
  }
  .ticket__bump{
    flex:1;
    border:none;
    background:#2b2f45;
    color:#fff;
    font-weight:600;
    font-size:12.5px;
    letter-spacing:.05em;
    text-transform:uppercase;
    padding:9px;
    cursor:pointer;
  }
  .ticket__bump:hover{background:#1c1f30;}

  /* ---------- ITEMS TAB (aggregate prep list) ---------- */
  .items-view{flex:1; overflow-y:auto; padding:20px;}
  .items-table{width:100%; max-width:720px; margin:0 auto; border-collapse:collapse; background:#E4F1F8; border-radius:var(--radius-sm); overflow:hidden;}
  .items-table th{
    text-align:left; padding:12px 16px; background:var(--navy-900); color:var(--cream-050);
    font-size:12px; letter-spacing:.05em; text-transform:uppercase;
  }
  .items-table th:last-child, .items-table td:last-child{text-align:right;}
  .items-table td{padding:11px 16px; border-bottom:1px solid rgba(0,0,0,0.08); font-size:14.5px; color:#22242e;}
  .items-table tr:last-child td{border-bottom:none;}

  /* ---------- PLAN TAB ---------- */
  .plan-view{flex:1; overflow:auto; padding:24px;}
  .plan-title{text-align:center; color:var(--cream-050); font-size:15px; letter-spacing:.08em; margin-bottom:18px; text-transform:uppercase;}
  .plan-table{width:100%; border-collapse:collapse; background:transparent; color:var(--cream-050); font-size:13px;}
  .plan-table th, .plan-table td{padding:10px 12px; text-align:center; border-bottom:1px solid rgba(219,242,252,0.08);}
  .plan-table th.name-col, .plan-table td.name-col{text-align:left;}
  .plan-table thead .ampm-row th{background:rgba(219,242,252,0.06); font-size:11px; letter-spacing:.08em; text-transform:uppercase;}
  .plan-table thead .hours-row th{font-family:var(--font-mono); font-size:11px; color:rgba(219,242,252,0.6); font-weight:400;}
  .plan-table td.total-col, .plan-table th.total-col{font-weight:700; color:var(--sage-500);}

  /* ---------- RECALL TAB ---------- */
  .recall-view{flex:1; overflow-y:auto; padding:20px; display:flex; flex-direction:column; gap:10px; max-width:640px; margin:0 auto; width:100%;}
  .recall-empty{color:rgba(219,242,252,0.4); text-align:center; margin-top:60px; font-size:13.5px;}
  .recall-card{
    background:#E4F1F8; border-radius:var(--radius-sm); padding:12px 16px;
    display:flex; align-items:center; justify-content:space-between;
  }
  .recall-card__info{font-size:13.5px; color:#22242e;}
  .recall-card__info b{display:block; font-size:14.5px;}
  .recall-btn{
    border:none; background:var(--sage-600); color:#fff; font-weight:600;
    padding:8px 14px; border-radius:999px; cursor:pointer; font-size:12.5px;
  }
  .recall-btn:hover{background:var(--sage-700);}

  /* ---------- RECIPE MODAL ---------- */
  .recipe-overlay{
    position:fixed; inset:0; background:rgba(0,0,0,0.55);
    display:none; align-items:center; justify-content:center; z-index:50; padding:20px;
  }
  .recipe-overlay.is-open{display:flex;}
  .recipe-card{
    background:var(--navy-800); color:var(--cream-050);
    width:100%; max-width:760px; max-height:88vh;
    border-radius:var(--radius-md); overflow:hidden;
    display:flex; flex-direction:column;
    box-shadow:0 24px 60px rgba(0,0,0,0.5);
  }
  .recipe-card__body{padding:22px 26px; overflow-y:auto;}
  .recipe-card__title{text-align:center; font-size:18px; font-weight:700; letter-spacing:.04em;}
  .recipe-card__weight{text-align:center; color:var(--gold-500); font-size:12.5px; margin-top:6px;}
  .recipe-table-wrap{margin-top:18px; background:#fff; border-radius:var(--radius-sm); overflow:hidden;}
  .recipe-table{width:100%; border-collapse:collapse; font-size:13px; color:#22242e;}
  .recipe-table th{background:#e9e7dd; padding:8px 10px; text-align:left; font-size:11.5px; text-transform:uppercase; letter-spacing:.03em;}
  .recipe-table td{padding:7px 10px; border-top:1px solid #eee;}
  .recipe-table td:not(:first-child), .recipe-table th:not(:first-child):not(:nth-child(2)){text-align:right;}
  .recipe-notes{margin-top:16px; background:var(--cream-100); color:#22242e; border-radius:var(--radius-sm); padding:14px 18px; font-size:13px;}
  .recipe-notes b{display:block; margin-bottom:4px;}
  .recipe-card__footer{
    border-top:1px solid rgba(219,242,252,0.1);
    padding:14px; text-align:center;
  }
  .recipe-card__footer button{
    background:none; border:none; color:var(--cream-050); font-weight:700; cursor:pointer; font-size:14px;
  }
  .recipe-card__footer button:hover{color:var(--sage-500);}

  /* ---------- BOTTOM BAR ---------- */
  .bottombar{
    display:flex; align-items:center; justify-content:space-between;
    background:var(--navy-950); color:var(--cream-050);
    padding:8px 16px; flex:0 0 auto;
  }
  .bottombar__group{display:flex; align-items:center; gap:6px;}
  .overall-timer{
    font-family:var(--font-mono); font-weight:700; font-size:20px; color:#C1443A;
    padding:0 14px;
  }
  .nav-tab{
    background:none; border:none; color:var(--cream-050);
    display:flex; flex-direction:column; align-items:center; gap:3px;
    font-size:10.5px; font-weight:600; letter-spacing:.03em; text-transform:uppercase;
    cursor:pointer; padding:6px 12px; border-radius:8px; opacity:.8;
  }
  .nav-tab:hover{opacity:1;}
  .nav-tab.is-active{background:var(--gold-500); color:var(--navy-950); opacity:1;}
  .ticket-count{font-family:var(--font-mono); font-size:18px; color:var(--gold-500); padding:0 12px;}
  .icon-btn{background:none; border:none; color:var(--cream-050); cursor:pointer; padding:6px;}

  @media (max-width: 700px){
    .board{grid-template-columns:1fr; padding:10px; gap:10px;}
    .nav-tab{font-size:9px; padding:5px 7px;}
    .overall-timer{font-size:15px; padding:0 6px;}
  }

`;
const scopedStyle = useScopedStyle('kitchen-display', CSS);

const RECIPES = {
  'Cheeseburger': {
    weight: '1.000 serv: 0.200 kg.',
    rows: [
      ['Salt', 'kg', 0.001, 0.001], ['Patty', 'kg', 0.000, 0.000], ['Salad Oil', 'kg', 0.020, 0.020],
      ['Mayonnaise', 'kg', 0.016, 0.016], ['Ketchup', 'kg', 0.016, 0.016], ['Tomato', 'kg', 0.000, 0.000],
      ['Cheddar', 'kg', 0.015, 0.014],
    ],
    cook: 'Peak 10 min 00 sec · Standard 5 min 00 sec',
    prep: 'Grill patty, toast bun, assemble in order: sauce, cheese, patty, tomato, top bun.',
  },
};
function recipeFor(name) {
  return RECIPES[name] || {
    weight: '1.000 serv: 0.150 kg.',
    rows: [['(no recipe on file)', '—', 0, 0]],
    cook: 'Not specified',
    prep: 'No preparation notes recorded for this item yet.',
  };
}

const PLAN_HOURS = ['9:00','10:00','11:00','12:00','1:00','2:00','3:00','4:00','5:00','6:00','7:00','8:00'];
const PLAN_DATA = [
  { name: 'Margherita', counts: [1,0,0,2,0,0,0,0,0,0,0,0] },
  { name: 'Caesar Salad', counts: [1,0,0,0,0,1,0,0,0,0,0,0] },
  { name: 'Grilled Potatoes', counts: [1,0,0,0,0,0,0,0,0,0,0,0] },
];

export default {
  name: 'KitchenDisplayView',
  data() {
    return {
      viewMode: 'courses', // 'courses' | 'orders' — which board layout
      activeTab: 'courses',
      clock: '--:--:--',
      tickOffsetMinutes: 0,
      clockTimer: null,
      tickTimer: null,
      PLAN_HOURS,
      PLAN_DATA,
      recipeOpen: false,
      recipeItem: null,
      TICKETS: [
        { id: 1, guests: 2, ticketNo: '63-2', tableNo: 7, waiter: 'Lily', firedMinutesAgo: 0, targetMinutes: 8.4, vip: true,
          items: [{ qty: 1, name: 'Philadelphia roll', course: 'VIP', done: false }] },
        { id: 2, guests: 1, ticketNo: '62-1', tableNo: 2, waiter: 'Lily', firedMinutesAgo: 0, targetMinutes: 9.4, vip: true,
          items: [{ qty: 3, name: 'Pancakes', course: 'VIP', done: false }] },
        { id: 3, guests: 1, ticketNo: '53-1', tableNo: 2, waiter: 'Jack', firedMinutesAgo: 22.3, targetMinutes: 0, vip: false,
          items: [{ qty: 1, name: 'Crab salad', course: null, done: false }] },
        { id: 4, guests: 2, ticketNo: '57-1', tableNo: 6, waiter: 'Lily', firedMinutesAgo: 5.3, targetMinutes: 0, vip: false,
          items: [{ qty: 1, name: 'Pepperoni', course: null, done: false }, { qty: 1, name: 'service', course: null, done: false }, { qty: 1, name: 'set of Cutlery', course: null, done: false }] },
        { id: 5, guests: 3, ticketNo: '59-1', tableNo: 1, waiter: 'Steve', firedMinutesAgo: 4.55, targetMinutes: 0, vip: false,
          items: [{ qty: 1, name: 'Philadelphia roll', course: null, done: false }, { qty: 1, name: 'Sauce for rolls', course: null, done: false }, { qty: 1, name: 'Philadelphia roll', course: null, done: false }, { qty: 1, name: 'Pancakes', course: null, done: false }] },
        { id: 6, guests: 1, ticketNo: '60-1', tableNo: 9, waiter: 'Steve', firedMinutesAgo: 4.32, targetMinutes: 0, vip: false,
          items: [{ qty: 1, name: 'Grilled BBQ Rancher', course: null, done: false }] },
        { id: 7, guests: 1, ticketNo: '61-1', tableNo: 9, waiter: 'Steve', firedMinutesAgo: 4.18, targetMinutes: 0, vip: false,
          items: [{ qty: 2, name: 'Big Daddy', course: null, done: false }] },
        { id: 8, guests: 2, ticketNo: '63-1', tableNo: 7, waiter: 'Lily', firedMinutesAgo: 0, targetMinutes: 8.4, vip: false,
          items: [{ qty: 1, name: 'Sauce for rolls', course: null, done: false }, { qty: 1, name: 'Philadelphia roll', course: null, done: false }, { qty: 1, name: 'Philadelphia roll', course: null, done: false }, { qty: 2, name: 'Cheese', course: null, done: false }, { qty: 1, name: 'Pepperoni', course: null, done: false }] },
        { id: 9, guests: 1, ticketNo: '62-3', tableNo: 2, waiter: 'Lily', firedMinutesAgo: 0, targetMinutes: 9.4, vip: false,
          items: [{ qty: 1, name: 'Philadelphia roll', course: null, done: false }, { qty: 1, name: 'Exquisite Pizza Sauce', course: null, done: false, isModifier: true }, { qty: 2, name: 'Sauce for rolls', course: null, done: false }, { qty: 2, name: 'Philadelphia roll', course: null, done: false }] },
        { id: 10, guests: 2, ticketNo: '64-1', tableNo: 4, waiter: 'Lily', firedMinutesAgo: 0, targetMinutes: 9.6, vip: false,
          items: [{ qty: 2, name: 'Cheese', course: null, done: false }, { qty: 2, name: 'Pepperoni', course: null, done: false }, { qty: 1, name: 'service', course: null, done: false }, { qty: 1, name: 'set of Cutlery', course: null, done: false }, { qty: 1, name: 'Veggie Pizza', course: null, done: false }] },
        { id: 11, guests: 2, ticketNo: '63-3', tableNo: 7, waiter: 'Lily', firedMinutesAgo: -21, targetMinutes: 7, vip: false,
          items: [{ qty: 1, name: 'Big Daddy', course: 'Course 2', done: false }] },
        { id: 12, guests: 1, ticketNo: '62-2', tableNo: 2, waiter: 'Lily', firedMinutesAgo: -22, targetMinutes: 7, vip: false,
          items: [{ qty: 1, name: 'Sauce for rolls', course: 'Course 2', done: false }] },
      ],
      RECALLED: [],
    };
  },
  computed: {
    ticketCount() { return this.TICKETS.length; },
    overallTimerText() {
      if (!this.TICKETS.length) return '0:00';
      const worst = Math.min(...this.TICKETS.map(t => this.remainingSeconds(t)));
      return this.formatCountdown(worst);
    },
    itemTotals() {
      const totals = {};
      this.TICKETS.forEach(t => t.items.forEach(i => {
        if (i.isModifier) return;
        totals[i.name] = (totals[i.name] || 0) + i.qty;
      }));
      return Object.entries(totals).sort((a, b) => b[1] - a[1]);
    },
    recipeData() {
      return this.recipeItem ? recipeFor(this.recipeItem) : null;
    },
  },
  methods: {
    go(path) { this.$router.push(path); },
    remainingSeconds(ticket) {
      const elapsedMin = ticket.firedMinutesAgo + this.tickOffsetMinutes;
      return Math.round((ticket.targetMinutes - elapsedMin) * 60);
    },
    formatCountdown(sec) {
      const sign = sec < 0 ? '-' : '';
      const abs = Math.abs(sec);
      const m = Math.floor(abs / 60);
      const s = abs % 60;
      return `${sign}${m}:${String(s).padStart(2, '0')}`;
    },
    statusFor(sec) {
      if (sec < 0) return 'overdue';
      if (sec <= 90) return 'warning';
      if (sec <= 240) return 'normal';
      return 'fresh';
    },
    ticketStatus(ticket) { return this.statusFor(this.remainingSeconds(ticket)); },
    ticketTimerText(ticket) { return this.formatCountdown(this.remainingSeconds(ticket)); },
    // Builds the render blocks for one ticket's item list, inserting a
    // VIP/course bar whenever the course changes (Courses view only).
    courseBlocksFor(ticket) {
      if (this.viewMode === 'orders') {
        return ticket.items.map((item, idx) => ({ kind: 'item', item, idx }));
      }
      const blocks = [];
      let lastCourse;
      ticket.items.forEach((item, idx) => {
        const course = item.course || null;
        if (course !== lastCourse) {
          if (course === 'VIP') blocks.push({ kind: 'vip' });
          else if (course) blocks.push({ kind: 'course', label: course });
          lastCourse = course;
        }
        blocks.push({ kind: 'item', item, idx });
      });
      return blocks;
    },
    toggleDone(ticket, idx) {
      ticket.items[idx].done = !ticket.items[idx].done;
    },
    openRecipe(name) {
      this.recipeItem = name;
      this.recipeOpen = true;
    },
    closeRecipe() { this.recipeOpen = false; },
    bumpTicket(id) {
      const idx = this.TICKETS.findIndex(t => t.id === id);
      if (idx === -1) return;
      const [ticket] = this.TICKETS.splice(idx, 1);
      this.RECALLED.unshift(ticket);
    },
    restoreTicket(id) {
      const idx = this.RECALLED.findIndex(t => t.id === id);
      if (idx === -1) return;
      const [ticket] = this.RECALLED.splice(idx, 1);
      ticket.firedMinutesAgo = 0;
      this.TICKETS.push(ticket);
    },
    itemsOf(ticket) {
      return ticket.items.filter(i => !i.isModifier).map(i => `${i.qty}× ${i.name}`).join(', ');
    },
    selectTab(tab) {
      if (tab === 'settings') return; // inert placeholder, consistent with rest of app
      this.activeTab = tab;
      if (tab === 'courses' || tab === 'orders') this.viewMode = tab;
    },
  },
  mounted() {
    scopedStyle.mount();
    const tickClock = () => {
      this.clock = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    };
    tickClock();
    this.clockTimer = setInterval(tickClock, 1000);

    const start = Date.now();
    this.tickTimer = setInterval(() => {
      this.tickOffsetMinutes = (Date.now() - start) / 60000;
    }, 1000);
  },
  beforeUnmount() {
    scopedStyle.unmount();
    clearInterval(this.clockTimer);
    clearInterval(this.tickTimer);
  },
  template: `
  <div class="app">
    <div class="topstrip">
      <span class="topstrip__brand">mentor kitchen</span>
      <div class="topstrip__right">
        <span>{{ clock }}</span>
        <span class="status-dot"></span>
        <span>Kerry</span>
      </div>
    </div>

    <main class="board" v-show="activeTab === 'courses' || activeTab === 'orders'">
      <section v-for="ticket in TICKETS" :key="ticket.id" class="ticket" :class="'ticket--' + ticketStatus(ticket)">
        <div class="ticket__head">
          <div class="ticket__head-row">
            <div class="ticket__meta">
              <span title="Guests"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>{{ ticket.guests }}</span>
              <span title="Ticket"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 9h16M9 4v16"/></svg>{{ ticket.ticketNo }}</span>
              <span title="Table"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 12h20M4 12v6M20 12v6"/></svg>{{ ticket.tableNo }}</span>
            </div>
            <span class="ticket__timer">{{ ticketTimerText(ticket) }}</span>
          </div>
          <div class="ticket__waiter">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v12H8l-4 4Z"/></svg>
            {{ ticket.waiter }}
          </div>
        </div>
        <div class="ticket__body">
          <template v-for="block in courseBlocksFor(ticket)" :key="block.kind + '-' + (block.idx ?? block.label ?? '')">
            <div v-if="block.kind === 'vip'" class="ticket__vip">VIP</div>
            <div v-else-if="block.kind === 'course'" class="course-bar"><span>{{ block.label }}</span></div>
            <div v-else-if="block.item.isModifier" class="kitem is-modifier"><span class="kitem__name">{{ block.item.name }}</span></div>
            <div v-else class="kitem" :class="{ 'is-done': block.item.done }" @click="toggleDone(ticket, block.idx)">
              <span class="kitem__qty">{{ block.item.qty }}</span>
              <span class="kitem__name">{{ block.item.name }}</span>
              <button class="kitem__recipe-btn" title="View recipe" @click.stop="openRecipe(block.item.name)">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2Z"/><path d="M12 3v5h5"/></svg>
              </button>
              <span class="kitem__check"></span>
            </div>
          </template>
        </div>
        <div class="ticket__footer">
          <button class="ticket__bump" @click="bumpTicket(ticket.id)">Bump ticket</button>
        </div>
      </section>
    </main>

    <main class="items-view" v-show="activeTab === 'items'">
      <table class="items-table">
        <thead><tr><th>Item</th><th>Open qty</th></tr></thead>
        <tbody>
          <tr v-if="!itemTotals.length"><td colspan="2" style="text-align:center; color:#888;">No open items</td></tr>
          <tr v-for="[name, qty] in itemTotals" :key="name"><td>{{ name }}</td><td>{{ qty }}</td></tr>
        </tbody>
      </table>
    </main>

    <main class="plan-view" v-show="activeTab === 'plan'">
      <div class="plan-title">Hourly Item Prep Plan</div>
      <table class="plan-table">
        <thead>
          <tr class="hours-row">
            <th class="name-col">Item name</th>
            <th v-for="(h, i) in PLAN_HOURS" :key="h">{{ h }}<br><span style="opacity:.5">{{ PLAN_HOURS[i+1] || '9:00' }}</span></th>
            <th class="total-col">Total ▲</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in PLAN_DATA" :key="row.name">
            <td class="name-col">{{ row.name }}</td>
            <td v-for="(c, i) in row.counts" :key="i">{{ c || '-' }}</td>
            <td class="total-col">{{ row.counts.reduce((a,b) => a+b, 0) }}</td>
          </tr>
        </tbody>
      </table>
    </main>

    <main class="recall-view" v-show="activeTab === 'recall'">
      <div v-if="!RECALLED.length" class="recall-empty">No bumped tickets yet — completed tickets show up here.</div>
      <div v-for="t in RECALLED" :key="t.id" class="recall-card">
        <div class="recall-card__info">
          <b>Ticket {{ t.ticketNo }} · Table {{ t.tableNo }}</b>
          {{ itemsOf(t) }}
        </div>
        <button class="recall-btn" @click="restoreTicket(t.id)">Recall</button>
      </div>
    </main>

    <footer class="bottombar">
      <div class="bottombar__group">
        <span class="overall-timer">{{ overallTimerText }}</span>
      </div>
      <div class="bottombar__group">
        <button class="nav-tab" :class="{ 'is-active': activeTab === 'courses' }" @click="selectTab('courses')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          Courses
        </button>
        <button class="nav-tab" :class="{ 'is-active': activeTab === 'orders' }" @click="selectTab('orders')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
          Orders
        </button>
        <button class="nav-tab" :class="{ 'is-active': activeTab === 'items' }" @click="selectTab('items')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/></svg>
          Items
        </button>
        <button class="nav-tab" :class="{ 'is-active': activeTab === 'plan' }" @click="selectTab('plan')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 4v-1M16 4v-1"/></svg>
          Plan
        </button>
        <button class="nav-tab" :class="{ 'is-active': activeTab === 'recall' }" @click="selectTab('recall')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
          Recall
        </button>
        <button class="nav-tab" @click="openRecipe('Cheeseburger')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2Z"/><path d="M12 3v5h5"/></svg>
          Recipe
        </button>
        <button class="nav-tab" @click="selectTab('settings')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
          Settings
        </button>
      </div>
      <div class="bottombar__group">
        <span class="ticket-count">{{ ticketCount }}</span>
        <button class="icon-btn" title="Menu" @click="go('/menu')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
      </div>
    </footer>

    <div class="recipe-overlay" :class="{ 'is-open': recipeOpen }" @click.self="closeRecipe">
      <div class="recipe-card" v-if="recipeData">
        <div class="recipe-card__body">
          <div class="recipe-card__title">{{ recipeItem.toUpperCase() }}</div>
          <div class="recipe-card__weight">Weight of the cooked item in proportion of {{ recipeData.weight }}</div>
          <div class="recipe-table-wrap">
            <table class="recipe-table">
              <thead><tr><th>#</th><th>Product name</th><th>U/M</th><th>Gross (kg)</th><th>Net (kg)</th></tr></thead>
              <tbody>
                <tr v-for="(row, i) in recipeData.rows" :key="i">
                  <td>{{ i + 1 }}</td><td>{{ row[0] }}</td><td>{{ row[1] }}</td><td>{{ row[2].toFixed(3) }}</td><td>{{ row[3].toFixed(3) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="recipe-notes"><b>Normal cooking time</b><span>{{ recipeData.cook }}</span></div>
          <div class="recipe-notes" style="margin-top:10px;"><b>Preparation process</b><span>{{ recipeData.prep }}</span></div>
        </div>
        <div class="recipe-card__footer">
          <button @click="closeRecipe">Close</button>
        </div>
      </div>
    </div>
  </div>
  `,
};
