// Mentor POS — Order Grid view (Vue)
// Serves three screens that share one UI architecture per the brief
// ("similar UI as the Tabs"): Tabs, By Waiter, and Take Out Orders —
// a staff sidebar + a paginated 4x3 grid of order cards. They only
// differ in what identifies a card (tab name / table number /
// customer+phone), where the data comes from, and what the "+" empty
// slot does. One component with a `mode` prop replaces what would
// otherwise be three near-duplicate files.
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

  /* ---------- TOP INFO BAR (shared with All Tables) ---------- */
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

  /* ---------- BODY: sidebar + order grid ---------- */
  .body{
    flex:1;
    display:flex;
    min-height:0;
  }

  /* WAITER SIDEBAR */
  .sidebar{
    flex:0 0 220px;
    background:var(--navy-900);
    overflow-y:auto;
    border-right:1px solid var(--line-dark);
  }
  .waiter-item{
    display:grid;
    grid-template-columns:44px 1fr;
    cursor:pointer;
    border-bottom:1px solid rgba(219,242,252,0.06);
  }
  .waiter-item .count{
    display:flex; align-items:flex-start; justify-content:center;
    padding-top:14px;
    background:#E4F1F8;
    color:var(--ink-900);
    font-weight:600;
    font-size:14px;
  }
  .waiter-item .info{
    padding:12px 14px;
    background:#E4F1F8;
  }
  .waiter-item .wname{font-weight:600; color:var(--navy-950); font-size:14.5px;}
  .waiter-item .wamount{font-size:12.5px; color:var(--ink-600); margin-top:2px;}
  .waiter-item:hover .count, .waiter-item:hover .info{background:#e4e1d4;}
  .waiter-item.is-selected .count, .waiter-item.is-selected .info{background:var(--sage-500);}
  .waiter-item.is-selected .wname{color:var(--navy-950);}
  .waiter-item.is-selected .wamount{color:rgba(7,13,34,0.7);}

  .tab-item{
    display:grid;
    grid-template-columns:44px 1fr;
    cursor:pointer;
    border-bottom:1px solid rgba(219,242,252,0.06);
  }
  .tab-item .count{
    display:flex; align-items:center; justify-content:center;
    background:var(--navy-700);
    color:rgba(219,242,252,0.5);
  }
  .tab-item .info{
    padding:12px 14px;
    background:var(--navy-700);
    color:var(--cream-050);
    font-weight:600;
    font-size:13.5px;
    display:flex;
    align-items:center;
  }
  .tab-item:hover .count, .tab-item:hover .info{background:var(--navy-800);}
  .tab-item.is-selected .count, .tab-item.is-selected .info{background:var(--sage-500); color:var(--navy-950);}

  /* ORDER GRID */
  .order-grid{
    flex:1;
    display:grid;
    grid-template-columns:repeat(4, 1fr);
    grid-template-rows:repeat(3, 1fr);
    gap:1px;
    background:var(--line-dark);
    overflow:hidden;
  }
  .order-card{
    background:var(--navy-800);
    display:flex;
    flex-direction:column;
    min-height:0;
  }
  .order-card__head{
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:8px 12px;
    color:#fff;
    font-weight:600;
  }
  .order-card__head .tno{font-size:15px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:70%;}
  .order-card__head .time{font-size:12px; font-weight:400; opacity:.85;}
  .order-card--occupied .order-card__head{background:var(--sage-600);}
  .order-card--flagged .order-card__head{background:var(--navy-950);}
  .order-card--idle .order-card__head{background:var(--ink-400);}
  .order-card--urgent .order-card__head{background:#C1443A;}

  .order-card__items{
    flex:1;
    padding:8px 12px;
    overflow-y:auto;
  }
  .order-card__item{
    display:flex;
    align-items:baseline;
    gap:8px;
    font-size:12.5px;
    color:var(--cream-050);
    padding:2px 0;
  }
  .order-card__item .qty{
    flex:0 0 auto;
    width:16px; height:16px;
    border-radius:3px;
    background:rgba(219,242,252,0.15);
    color:#fff;
    font-size:10px;
    font-weight:700;
    display:flex; align-items:center; justify-content:center;
  }
  .order-card--idle .order-card__item .qty{background:rgba(7,13,34,0.2); color:var(--navy-950);}
  .order-card--idle .order-card__item{color:var(--ink-900);}
  .order-card--idle .order-card__items{background:#c9cdd3;}

  .order-card__total{
    padding:9px 12px;
    text-align:right;
    font-family:var(--font-mono);
    font-weight:700;
    font-size:14px;
    background:#E4F1F8;
    color:var(--navy-950);
  }
  .order-card--occupied .order-card__total{color:var(--sage-700);}
  .order-card--flagged .order-card__total{color:var(--navy-900);}
  .order-card--idle .order-card__total{color:var(--ink-600); background:#dfe1e6;}
  .order-card--urgent .order-card__total{color:#B0452E;}

  .order-card--empty{
    background:var(--navy-800);
    display:flex;
    align-items:center;
    justify-content:center;
    cursor:pointer;
  }
  .order-card--empty:hover{background:var(--navy-700);}
  .order-card--empty .plus{
    width:52px; height:52px;
    border-radius:50%;
    background:rgba(219,242,252,0.08);
    color:rgba(219,242,252,0.5);
    display:flex; align-items:center; justify-content:center;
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

  @media (max-width: 1000px){
    .order-grid{grid-template-columns:repeat(2, 1fr); grid-template-rows:repeat(6, minmax(120px,1fr)); overflow-y:auto;}
    .sidebar{flex:0 0 160px;}
  }

`;
const scopedStyle = useScopedStyle('order-grid', CSS);

const CELLS_PER_PAGE = 12;

const MODE_CONFIG = {
  tabs: {
    listApi: '/api/tabs/list',
    createApi: '/api/tabs/create',
    bottomActive: 'tabs',
    topbarActions: ['delete', 'transfer'],
    emptyLabel: 'Create tab',
    localWaiters: [
      { id: 'demo-james', name: 'James', orders: [
        { key: 'kevin',   time: '05/07 09:55', status: 'occupied', items: [{ qty:1,name:'Kidney Pie' },{ qty:2,name:'Ale' },{ qty:4,name:'Blackberry Wine' }], total: 16.00 },
        { key: 'michael', time: '05/07 09:55', status: 'flagged', items: [{ qty:1,name:'4-Cheese Pizza' },{ qty:1,name:'Ale' },{ qty:1,name:'Margherita' },{ qty:1,name:'Clam Chowder' },{ qty:1,name:'Coleslaw' },{ qty:2,name:'BBQ Pizza' },{ qty:2,name:'Ale' },{ qty:1,name:'4-Cheese Pizza' }], total: 93.00 },
      ]},
      { id: 'demo-tom', name: 'Tom', orders: [] },
    ],
  },
  'by-waiter': {
    listApi: '/api/tables/by_waiter',
    createApi: null,
    bottomActive: 'by-waiter',
    topbarActions: ['pay', 'guestbill', 'delete', 'transfer'],
    emptyLabel: 'New order',
    localWaiters: [
      { id: 'demo-eugene', name: 'Eugene', orders: [
        { key: 15, time: '1:20 PM', status: 'occupied', items: [{ qty: 1, name: 'Espresso' }], total: 3.00 },
      ]},
      { id: 'demo-james', name: 'James', orders: [
        { key: 2,   time: '1:36 PM', status: 'occupied', items: [{ qty:1,name:'Cheeseburger' },{ qty:1,name:'Pepsi' },{ qty:1,name:'Coca Cola' },{ qty:1,name:'Pepperoni Large (60cm)' }], total: 17.60 },
        { key: 107, time: '1:40 PM', status: 'occupied', items: [{ qty:1,name:'Tiramisu' },{ qty:1,name:'Black Tea' }], total: 4.80 },
        { key: 3,   time: '1:41 PM', status: 'flagged', items: [{ qty:1,name:'Mandarin Shot' },{ qty:1,name:'Ice Mix' }], total: 9.20 },
        { key: 9,   time: '1:42 PM', status: 'occupied', items: [{ qty:1,name:'Americano' },{ qty:1,name:'Pancakes' }], total: 6.40 },
        { key: 1,   time: '1:42 PM', status: 'idle', items: [{ qty:1,name:'California Pizza Large (60cm)' }], total: 8.00 },
        { key: 10,  time: '1:44 PM', status: 'occupied', items: [{ qty:1,name:'Cappuccino' },{ qty:1,name:'Panna Cotta' }], total: 8.80 },
        { key: 103, time: '1:44 PM', status: 'flagged', items: [{ qty:1,name:'Greek Salad' },{ qty:1,name:'Set Meal' }], total: 12.40 },
        { key: 7,   time: '1:47 PM', status: 'urgent', items: [{ qty:1,name:'Americano' },{ qty:1,name:'Ice Cream' },{ qty:1,name:'Pancakes' }], total: 9.04 },
        { key: '1b', time: '1:48 PM', status: 'flagged', items: [{ qty:1,name:'Cappuccino' },{ qty:1,name:'Panna Cotta' },{ qty:1,name:'Tiramisu' }], total: 12.80 },
        { key: 4,   time: '1:49 PM', status: 'flagged', items: [{ qty:1,name:'California Pizza Large (60cm)' },{ qty:1,name:'Russian Salad' }], total: 12.00 },
        { key: 12,  time: '1:51 PM', status: 'occupied', items: [{ qty:2,name:'Craft Ale' }], total: 8.00 },
        { key: 14,  time: '1:53 PM', status: 'flagged', items: [{ qty:1,name:'Lemon Cake' }], total: 6.00 },
        { key: 21,  time: '1:55 PM', status: 'occupied', items: [{ qty:1,name:'Clam Chowder' }], total: 12.00 },
        { key: 22,  time: '1:58 PM', status: 'idle', items: [{ qty:1,name:'Coleslaw' }], total: 2.00 },
      ]},
      { id: 'demo-lily', name: 'Lily', orders: [] },
    ],
  },
  'take-out': {
    listApi: null, // no dedicated endpoint yet — always local demo
    createApi: null,
    bottomActive: 'take-out',
    topbarActions: ['delete', 'transfer'],
    emptyLabel: 'New take out order',
    localWaiters: [
      { id: 'demo-kerry', name: 'Kerry', orders: [
        { key: 'Jamie Rivera', phone: '+1 415 555 0100', time: '6:05 PM', status: 'occupied', items: [{ qty:1,name:'Margherita Pizza' },{ qty:2,name:'Craft Ale' }], total: 19.00 },
        { key: 'Priya Anand',  phone: '+1 415 555 0182', time: '6:11 PM', status: 'flagged', items: [{ qty:1,name:'Four-Cheese Pizza' },{ qty:1,name:'Coleslaw' },{ qty:1,name:'Lemon Cake' }], total: 21.00 },
      ]},
      { id: 'demo-james', name: 'James', orders: [
        { key: 'Diego Fox', phone: '+1 415 555 0143', time: '6:20 PM', status: 'occupied', items: [{ qty:1,name:'BBQ Pizza' }], total: 13.00 },
      ]},
      { id: 'demo-lily', name: 'Lily', orders: [] },
    ],
  },
};

export default {
  name: 'OrderGridView',
  props: {
    mode: { type: String, required: true }, // 'tabs' | 'by-waiter' | 'take-out'
  },
  data() {
    return {
      WAITERS: [],
      selectedWaiter: 0,
      selectedPage: 0,
      usingLiveData: false,
      nextKey: 900,
    };
  },
  computed: {
    config() { return MODE_CONFIG[this.mode]; },
    currentWaiter() { return this.WAITERS[this.selectedWaiter] || { orders: [] }; },
    pageSlots() {
      const start = this.selectedPage * CELLS_PER_PAGE;
      const slice = this.currentWaiter.orders.slice(start, start + CELLS_PER_PAGE);
      while (slice.length < CELLS_PER_PAGE) slice.push(null);
      return slice;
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
    amountFor(waiter) { return waiter.orders.reduce((s, o) => s + o.total, 0).toFixed(2); },
    pageCount(waiter) { return Math.max(1, Math.ceil(waiter.orders.length / CELLS_PER_PAGE)); },
    selectWaiter(wIndex, pIndex) {
      this.selectedWaiter = wIndex;
      this.selectedPage = pIndex;
    },
    async loadData() {
      const cfg = this.config;
      if (!cfg.listApi) {
        this.WAITERS = cfg.localWaiters;
        this.usingLiveData = false;
        return;
      }
      const data = await apiGet(cfg.listApi);
      if (data.unreachable || !data.ok) {
        this.WAITERS = cfg.localWaiters;
        this.usingLiveData = false;
        return;
      }
      if (data._httpStatus === 401) { this.go('/'); return; }

      if (this.mode === 'tabs') {
        this.WAITERS = data.waiters.map(w => ({
          id: w.id, name: w.name,
          orders: w.tabs.map(t => ({
            key: t.tab_name, orderId: t.order_id,
            time: new Date(t.opened_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
            status: t.status,
            items: t.items.filter(i => !i.is_modifier).map(i => ({ qty: i.qty, name: i.name })),
            total: t.total,
          })),
        }));
      } else if (this.mode === 'by-waiter') {
        this.WAITERS = data.waiters.map(w => ({
          id: w.id, name: w.name,
          orders: w.orders.map(o => ({
            key: o.table_label, orderId: o.order_id,
            time: new Date(o.opened_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
            status: o.status,
            items: o.items.filter(i => !i.is_modifier).map(i => ({ qty: i.qty, name: i.name })),
            total: o.total,
          })),
        }));
      }
      this.usingLiveData = true;
      this.selectedWaiter = 0;
      this.selectedPage = 0;
    },
    async onEmptySlotClick() {
      if (this.mode === 'take-out') { this.go('/take-out-new'); return; }

      if (this.mode === 'tabs') {
        const name = window.prompt("Name this tab (e.g. the guest's name):");
        if (!name || !name.trim()) return;

        if (!this.usingLiveData) {
          this.currentWaiter.orders.push({ key: name.trim(), time: new Date().toLocaleTimeString([], { hour:'2-digit', minute:'2-digit' }), status: 'occupied', items: [], total: 0 });
          return;
        }
        const data = await apiPost(this.config.createApi, { tab_name: name.trim(), guest_count: 1 });
        if (data.unreachable) {
          this.currentWaiter.orders.push({ key: name.trim(), time: new Date().toLocaleTimeString([], { hour:'2-digit', minute:'2-digit' }), status: 'occupied', items: [], total: 0 });
        } else if (data.ok) {
          this.go(`/order-screen?order=${data.order_id}`);
        } else {
          alert(data.error || 'Could not create this tab.');
        }
        return;
      }

      // by-waiter: demo-only "new order" placeholder (no create endpoint yet)
      this.currentWaiter.orders.push({ key: this.nextKey++, time: new Date().toLocaleTimeString([], { hour:'2-digit', minute:'2-digit' }), status: 'occupied', items: [{ qty: 1, name: 'New item' }], total: 0 });
    },
    onCardClick(order) {
      this.go(order.orderId ? `/order-screen?order=${order.orderId}` : '/order-screen');
    },
  },
  mounted() {
    scopedStyle.mount();
    this.loadData();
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
        <button v-if="config.topbarActions.includes('pay')" class="action-icon" title="Pay to waiter">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="13" rx="2"/><path d="M2 10h20"/><path d="M12 3 8 7h8l-4-4Z"/></svg>
          Pay to Waiter
        </button>
        <button v-if="config.topbarActions.includes('guestbill')" class="action-icon" title="Guest bill">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
          Guest Bill
        </button>
        <button v-if="config.topbarActions.includes('delete')" class="action-icon danger" title="Delete">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg>
          Delete
        </button>
        <button v-if="config.topbarActions.includes('transfer')" class="action-icon" title="Transfer">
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

    <div class="body">
      <nav class="sidebar">
        <template v-for="(waiter, wIndex) in WAITERS" :key="waiter.id">
          <div class="waiter-item" :class="{ 'is-selected': wIndex === selectedWaiter && selectedPage === 0 }"
               @click="selectWaiter(wIndex, 0)">
            <div class="count">{{ waiter.orders.length }}</div>
            <div class="info">
              <div class="wname">{{ waiter.name }}</div>
              <div class="wamount">{{ pageCount(waiter) > 1 ? '#1 · ' : '' }}€ {{ amountFor(waiter) }}</div>
            </div>
          </div>
          <div v-for="p in pageCount(waiter) - 1" :key="waiter.id + '-p' + p"
               class="tab-item" :class="{ 'is-selected': wIndex === selectedWaiter && selectedPage === p }"
               @click="selectWaiter(wIndex, p)">
            <div class="count"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg></div>
            <div class="info">#{{ p + 1 }}</div>
          </div>
        </template>
      </nav>

      <main class="order-grid">
        <template v-for="(order, i) in pageSlots" :key="i">
          <button v-if="!order" class="order-card order-card--empty" :aria-label="config.emptyLabel" @click="onEmptySlotClick">
            <span class="plus"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg></span>
          </button>
          <div v-else class="order-card" :class="'order-card--' + order.status" @click="onCardClick(order)">
            <div class="order-card__head"><span class="tno">{{ order.key }}</span><span class="time">{{ order.time }}</span></div>
            <div v-if="order.phone" class="order-card__phone">
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92Z"/></svg>
              {{ order.phone }}
            </div>
            <div class="order-card__items">
              <div v-for="(it, ii) in order.items" :key="ii" class="order-card__item"><span class="qty">{{ it.qty }}</span><span>{{ it.name }}</span></div>
            </div>
            <div class="order-card__total">€ {{ order.total.toFixed(2) }}</div>
          </div>
        </template>
      </main>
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
        <button @click="go('/all-tables')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 21v-7a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4v7"/><path d="M9 21v-4h6v4"/></svg>
          All Tables
        </button>
        <button :class="{ 'is-active': config.bottomActive === 'by-waiter' }" @click="go('/by-waiter')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          By Waiter
        </button>
        <button :class="{ 'is-active': config.bottomActive === 'tabs' }" @click="go('/tabs')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 5h16v4H4z"/><path d="M4 13h10v6H4z"/><path d="M17 13h3v6h-3z"/></svg>
          Tabs
        </button>
        <button v-if="mode !== 'take-out'" @click="go('/banquets-reservations')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          Reservations
        </button>
        <button v-else :class="{ 'is-active': true }" @click="go('/take-out-orders')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2 4 6v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6l-2-4"/><path d="M4 6h16"/><path d="M9 10a3 3 0 0 0 6 0"/></svg>
          Take Out Orders
        </button>
      </div>
    </footer>

  </div>
  `,
};
