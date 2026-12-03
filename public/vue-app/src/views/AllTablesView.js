// Mentor POS — All Tables view (Vue)
// Tries api/tables/all_tables first; falls back to local demo
// data. The row-wrap/merge math (12 cells per row, a spare row when
// a waiter's orders exactly fill a row, collapsing again once no
// longer needed) is recomputed from scratch on every render via the
// `rows` computed property below — same approach as the static build,
// just Vue reactivity doing the re-render instead of manual innerHTML.
import { apiGet, apiPost } from '../api.js';
import { store } from '../store.js';
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .app{
    background:var(--navy-800);
    display:flex;
    flex-direction:column;
    height:100vh;
  }

  /* ---------- TOP INFO BAR ---------- */
  .topbar{
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:#fff;
    border-bottom:1px solid var(--line);
    padding:10px 20px;
    flex:0 0 auto;
    gap:20px;
  }
  .topbar__cashier{line-height:1.4;}
  .topbar__cashier .name{font-weight:700; font-size:15px; color:var(--navy-950);}
  .topbar__cashier .sub{font-size:11.5px; color:var(--ink-600); display:block;}
  .topbar__cashier .sub b{color:var(--sage-700);}

  .topbar__actions{display:flex; align-items:center; gap:26px;}
  .action-icon{
    display:flex; flex-direction:column; align-items:center; gap:5px;
    background:none; border:none; cursor:pointer;
    color:var(--navy-900);
    font-size:10.5px; font-weight:600; letter-spacing:.03em; text-transform:uppercase;
  }
  .action-icon:hover{color:var(--sage-700);}
  .action-icon.danger:hover{color:#B0452E;}

  .topbar__system{display:flex; align-items:center; gap:18px; padding-left:16px; border-left:1px solid var(--line);}
  .icon-btn{background:none; border:none; color:var(--navy-900); cursor:pointer; display:flex; align-items:center;}
  .icon-btn:hover{color:var(--sage-700);}

  /* ---------- GRID BODY ---------- */
  .grid-wrap{
    flex:1;
    overflow-y:auto;
    background:var(--navy-800);
  }
  .waiter-row{
    display:grid;
    grid-template-columns:56px 176px repeat(12, 1fr);
    min-height:64px;
    border-bottom:1px solid rgba(219,242,252,0.06);
  }
  .waiter-row.is-active-waiter{background:rgba(219,242,252,0.10);}

  .cell-count{
    display:flex; align-items:flex-start; justify-content:center;
    padding-top:10px;
    background:#E4F1F8;
    color:var(--ink-900);
    font-size:14px;
    font-weight:600;
    border-right:1px solid var(--line);
  }
  .cell-name{
    display:flex; flex-direction:column; justify-content:center;
    padding:8px 14px;
    background:#E4F1F8;
    border-right:1px solid var(--line-dark);
  }
  .cell-name .wname{font-weight:600; color:var(--navy-950); font-size:14.5px;}
  .cell-name .wamount{font-size:12.5px; color:var(--ink-600); margin-top:2px;}
  .cell-continue{
    display:flex; align-items:center; justify-content:center;
    background:#E4F1F8;
    border-right:1px solid var(--line-dark);
    color:var(--ink-400);
  }

  .table-cell{
    display:flex; align-items:center; justify-content:center;
    margin:5px;
    border-radius:var(--radius-sm);
    font-family:var(--font-mono);
    font-size:16px;
    font-weight:600;
    cursor:pointer;
    color:#fff;
    background:var(--navy-700);
    transition:transform .08s ease, filter .1s ease;
  }
  .table-cell:hover{filter:brightness(1.12); transform:translateY(-1px);}
  .table-cell:active{transform:translateY(0); filter:brightness(0.95);}

  .table-cell--empty{
    background:var(--navy-800);
    border:1.5px dashed rgba(219,242,252,0.18);
    color:rgba(219,242,252,0.35);
  }
  .table-cell--occupied{background:var(--sage-600);}
  .table-cell--flagged{background:var(--navy-900); border:1px solid rgba(219,242,252,0.15);}
  .table-cell--idle{background:var(--ink-400); color:#fff;}
  .table-cell--urgent{background:#C1443A;}

  .empty-state{
    padding:40px;
    text-align:center;
    color:rgba(219,242,252,0.4);
    font-size:13px;
  }

  /* ---------- BOTTOM BAR (shared) ---------- */
  .bottombar{
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:var(--navy-950);
    color:var(--cream-050);
    padding:10px 16px;
    flex:0 0 auto;
  }
  .bottombar__group{display:flex; align-items:center; gap:22px;}
  .bottombar button{
    background:none; border:none;
    color:var(--cream-050);
    display:flex; flex-direction:column; align-items:center; gap:3px;
    font-family:var(--font-body);
    font-size:10.5px;
    letter-spacing:.04em;
    text-transform:uppercase;
    cursor:pointer;
    opacity:.85;
    position:relative;
    padding:4px 8px;
    border-radius:8px;
  }
  .bottombar button:hover{opacity:1;}
  .bottombar button.is-active{background:var(--sage-500); color:var(--navy-950); opacity:1;}
  .bottombar .count-pill{
    position:absolute; top:-4px; right:-2px;
    background:var(--gold-500); color:var(--navy-950);
    font-size:9px; font-weight:700;
    border-radius:999px; padding:1px 5px;
  }

  @media (max-width: 900px){
    .waiter-row{grid-template-columns:44px 120px repeat(12, minmax(34px,1fr));}
    .table-cell{font-size:12px; margin:3px;}
    .topbar__actions{gap:14px;}
    .action-icon{font-size:9px;}
  }

`;
const scopedStyle = useScopedStyle('all-tables', CSS);

const CELLS_PER_ROW = 12;

const LOCAL_WAITERS = [
  { id: 'demo-eugene', name: 'Eugene', orders: [{ table: 108, status: 'occupied' }] },
  {
    id: 'demo-james', name: 'James',
    orders: [
      { table: 2, status: 'occupied' }, { table: 107, status: 'occupied' }, { table: 3, status: 'flagged' },
      { table: 9, status: 'occupied' }, { table: 1, status: 'idle' }, { table: 10, status: 'occupied' },
      { table: 103, status: 'flagged' }, { table: 7, status: 'urgent' }, { table: 4, status: 'flagged' },
      { table: 6, status: 'flagged' }, { table: 12, status: 'occupied' }, { table: 14, status: 'flagged' },
      { table: 21, status: 'occupied' }, { table: 22, status: 'idle' },
    ],
  },
  {
    id: 'demo-marcus', name: 'Marcus',
    orders: Array.from({ length: 13 }, (_, i) => ({ table: 50 + i, status: ['occupied', 'flagged', 'idle'][i % 3] })),
  },
  { id: 'demo-lily', name: 'Lily', orders: [] },
];

export default {
  name: 'AllTablesView',
  data() {
    return {
      WAITERS: LOCAL_WAITERS,
      usingLiveData: false,
      nextTableNumber: 200,
    };
  },
  computed: {
    rows() {
      const out = [];
      this.WAITERS.forEach((waiter, wIndex) => {
        const orderCount = waiter.orders.length;
        let rowCount = Math.max(1, Math.ceil(orderCount / CELLS_PER_ROW));
        if (orderCount > 0 && orderCount % CELLS_PER_ROW === 0) rowCount += 1;

        for (let r = 0; r < rowCount; r++) {
          const slice = waiter.orders.slice(r * CELLS_PER_ROW, r * CELLS_PER_ROW + CELLS_PER_ROW);
          while (slice.length < CELLS_PER_ROW) slice.push(null);
          out.push({ waiterIndex: wIndex, rowIndex: r, isFirst: r === 0, waiter, slots: slice });
        }
      });
      return out;
    },
    staffName() {
      return store.staff ? store.staff.name : 'James';
    },
  },
  methods: {
    go(path) { this.$router.push(path); },
    async lock() {
      await apiPost('/api/auth/logout', {});
      store.logout();
      this.go('/');
    },
    amountFor(waiter) {
      return (waiter.orders.length * 27.50).toFixed(2); // demo figure; real total comes from order subtotal
    },
    async loadAllTables() {
      const data = await apiGet('/api/tables/all_tables');
      if (data.unreachable || !data.ok) {
        this.WAITERS = LOCAL_WAITERS;
        this.usingLiveData = false;
        return;
      }
      if (data._httpStatus === 401) { this.go('/'); return; }
      this.WAITERS = data.waiters.map(w => ({
        id: w.id, name: w.name,
        orders: w.orders.map(o => ({ table: o.table_label, status: o.status, orderId: o.order_id })),
      }));
      this.usingLiveData = true;
    },
    onCellClick(waiterIndex, order) {
      if (!order) {
        this.WAITERS[waiterIndex].orders.push({ table: this.nextTableNumber++, status: 'occupied' });
        return;
      }
      if (this.usingLiveData && order.orderId) {
        this.go(`/order-screen?order=${order.orderId}`);
        return;
      }
      this.WAITERS[waiterIndex].orders = this.WAITERS[waiterIndex].orders.filter(o => o.table !== order.table);
    },
  },
  mounted() {
    scopedStyle.mount();
    this.loadAllTables();
  },
  beforeUnmount() {
    scopedStyle.unmount();
  },
  template: `
  <div class="app">

    <header class="topbar">
      <div class="topbar__cashier">
        <span class="name">{{ staffName }}</span>
        <span class="sub">Shift open: <b>05.03.2026 15:06</b></span>
        <span class="sub">Amount: <b>€ 300.00</b></span>
      </div>
      <div class="topbar__actions">
        <button class="action-icon" title="Pay to waiter">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="13" rx="2"/><path d="M2 10h20"/><path d="M12 3 8 7h8l-4-4Z"/></svg>
          Pay to Waiter
        </button>
        <button class="action-icon" title="Guest bill">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
          Guest Bill
        </button>
        <button class="action-icon danger" title="Deletion">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg>
          Deletion
        </button>
        <button class="action-icon" title="Transfer">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/></svg>
          Transfer
        </button>
      </div>
      <div class="topbar__system">
        <button class="icon-btn" title="Delco orders" aria-label="Delco orders" onclick="window.location.href='delco-orders'">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="5.5" cy="17.5" r="3"/><circle cx="18.5" cy="17.5" r="3"/><path d="M8.5 17.5H14l-2-6H8"/><path d="M15 6h2.5l1 5.5"/><path d="M11 11.5 14 17.5"/><rect x="2.5" y="5" width="6" height="5" rx="1"/></svg>
        </button>
        <button class="icon-btn" title="Menu" aria-label="Menu" @click="go('/menu')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <button class="icon-btn" title="Lock" aria-label="Lock" @click="lock">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        </button>
      </div>
    </header>

    <div class="grid-wrap">
      <div v-if="rows.length === 0" class="empty-state">No open orders right now.</div>
      <div v-for="row in rows" :key="row.waiterIndex + '-' + row.rowIndex" class="waiter-row">
        <template v-if="row.isFirst">
          <div class="cell-count">{{ row.waiter.orders.length }}</div>
          <div class="cell-name">
            <span class="wname">{{ row.waiter.name }}</span>
            <span class="wamount">€ {{ amountFor(row.waiter) }}</span>
          </div>
        </template>
        <template v-else>
          <div class="cell-count"></div>
          <div class="cell-continue" :title="'Continued from ' + row.waiter.name">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg>
          </div>
        </template>

        <button v-for="(order, i) in row.slots" :key="i"
                class="table-cell" :class="order ? 'table-cell--' + order.status : 'table-cell--empty'"
                @click="onCellClick(row.waiterIndex, order)">
          {{ order ? order.table : '+' }}
        </button>
      </div>
    </div>

    <footer class="bottombar">
      <div class="bottombar__group">
        <button @click="go('/orders')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
          Back
        </button>
      </div>
      <div class="bottombar__group">
        <button @click="go('/dine-in')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
          Floor Plan
        </button>
        <button class="is-active">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 21v-7a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4v7"/><path d="M9 21v-4h6v4"/></svg>
          All Tables
        </button>
        <button @click="go('/by-waiter')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          By Waiter
        </button>
        <button @click="go('/tabs')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 5h16v4H4z"/><path d="M4 13h10v6H4z"/><path d="M17 13h3v6h-3z"/></svg>
          Tabs
        </button>
        <button @click="go('/banquets-reservations')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          Reservations
        </button>
      </div>
    </footer>

  </div>
  `,
};
