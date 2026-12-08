// Mentor POS — Dine-in Floor Plan view (Vue)
// Tries api/tables/floorplan first; falls back to the local demo
// layout if the API isn't reachable. Tapping an available table on a
// live backend opens a real order row via api/orders/open.
//
// Interaction model:
//   tap / short click  -> opens the table straight into Order Screen
//   press and hold     -> opens the Table Info modal (status + issues)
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

  /* ---------- TOP BAR (shared app chrome) ---------- */
  .topbar{
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:var(--navy-950);
    color:var(--cream-050);
    padding:8px 18px;
    font-family:var(--font-mono);
    font-size:12px;
    letter-spacing:.03em;
    flex:0 0 auto;
  }
  .topbar__brand{
    font-family:var(--font-display);
    font-weight:600;
    letter-spacing:.12em;
    color:var(--sage-500);
    font-size:15px;
  }
  .topbar__meta{display:flex; align-items:center; gap:16px;}
  .icon-btn{background:none; border:none; color:var(--cream-050); cursor:pointer; display:flex; align-items:center;}
  .icon-btn:hover{color:var(--sage-500);}

  /* ---------- BODY: sidebar + floor canvas ---------- */
  .floor-body{
    flex:1;
    display:flex;
    min-height:0;
  }

  /* SECTIONS SIDEBAR */
  .sections{
    flex:0 0 190px;
    background:var(--navy-900);
    display:flex;
    flex-direction:column;
    overflow-y:auto;
    border-right:1px solid var(--line-dark);
  }
  .section-btn{
    display:flex;
    flex-direction:column;
    align-items:flex-start;
    gap:2px;
    padding:16px 18px;
    background:none;
    border:none;
    border-bottom:1px solid rgba(219,242,252,0.06);
    color:var(--cream-050);
    cursor:pointer;
    text-align:left;
  }
  .section-btn__name{font-weight:600; font-size:14.5px; letter-spacing:.02em;}
  .section-btn__count{font-size:11.5px; color:rgba(219,242,252,0.55);}
  .section-btn:hover{background:var(--navy-700);}
  .section-btn.is-active{background:var(--sage-500);}
  .section-btn.is-active .section-btn__name{color:var(--navy-950);}
  .section-btn.is-active .section-btn__count{color:rgba(7,13,34,0.7);}

  /* FLOOR CANVAS */
  .floor-wrap{
    flex:1;
    position:relative;
    overflow:auto;
    background:
      radial-gradient(rgba(219,242,252,0.04) 1px, transparent 1px);
    background-size:26px 26px;
    background-color:var(--navy-800);
  }
  .floor-canvas{
    position:relative;
    width:100%;
    height:100%;
    min-height:560px;
  }

  /* TABLE TILE */
  .table{
    position:absolute;
    transform:translate(-50%, -50%);
    width:84px;
    height:84px;
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    gap:1px;
    background:#fff;
    border:2px solid var(--ink-400);
    color:var(--navy-950);
    cursor:pointer;
    border-radius:var(--radius-sm);
    box-shadow:0 3px 10px rgba(0,0,0,0.25);
    font-size:11px;
    line-height:1.25;
    text-align:center;
    padding:4px;
  }
  .table--circle{border-radius:50%;}
  .table__id{font-size:17px; font-weight:700;}
  .table__meta{font-size:10px; opacity:.85;}
  .table__tag{
    position:absolute;
    bottom:-9px;
    left:50%; transform:translateX(-50%);
    background:var(--sage-600);
    color:#fff;
    font-size:9.5px;
    font-weight:600;
    padding:2px 7px;
    border-radius:999px;
    white-space:nowrap;
  }
  .table__badge{
    position:absolute;
    top:-6px; right:-6px;
    width:18px; height:18px;
    border-radius:50%;
    background:#C1443A;
    color:#fff;
    display:flex; align-items:center; justify-content:center;
    font-size:11px; font-weight:700;
    border:2px solid var(--navy-800);
  }
  .table__br{
    position:absolute;
    bottom:-9px; right:-6px;
    display:flex; align-items:center; gap:3px;
    font-size:9.5px; font-weight:700;
    padding:2px 6px;
    border-radius:4px;
    color:#fff;
    white-space:nowrap;
    box-shadow:0 2px 4px rgba(0,0,0,0.35);
  }
  .table__br b{font-weight:700;}
  .table__br--green{background:var(--sage-600);}
  .table__br--yellow{background:var(--gold-500); color:var(--navy-950);}
  .table__br--red{background:#C1443A;}
  .table__name{
    position:absolute;
    top:-22px;
    left:50%; transform:translateX(-50%);
    background:var(--navy-950);
    color:var(--cream-050);
    font-size:10px;
    padding:2px 8px;
    border-radius:4px;
    white-space:nowrap;
  }

  /* status variants */
  .table--available{background:#fff; border-color:var(--ink-400); color:var(--navy-950);}
  .table--occupied{background:var(--sage-600); border-color:var(--sage-700); color:#fff;}
  .table--flagged{background:var(--navy-900); border-color:var(--navy-950); color:var(--cream-050);}
  .table--idle{background:var(--ink-400); border-color:var(--ink-600); color:#fff;}
  .table--urgent{background:#C1443A; border-color:#8f2f27; color:#fff;}

  .table:hover{filter:brightness(1.06); box-shadow:0 6px 16px rgba(0,0,0,0.32);}

  /* ---------- BOTTOM BAR ---------- */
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

  /* ---------- LEGEND ---------- */
  .legend{
    position:absolute;
    top:14px; right:14px;
    display:flex;
    gap:14px;
    background:rgba(7,13,34,0.7);
    padding:8px 14px;
    border-radius:999px;
    font-size:11px;
    color:var(--cream-050);
  }
  .legend span{display:flex; align-items:center; gap:6px;}
  .legend i{width:10px; height:10px; border-radius:3px; display:inline-block;}

  @media (max-width: 760px){
    .sections{flex:0 0 130px;}
    .section-btn{padding:12px;}
    .legend{display:none;}
    .table{width:66px; height:66px;}
    .table__id{font-size:14px;}
  }

  /* ---------- TABLE INFO MODAL ---------- */
  .modal-overlay{
    position:fixed; inset:0;
    background:rgba(7,13,34,0.6);
    display:none;
    align-items:center;
    justify-content:center;
    z-index:50;
    padding:24px;
  }
  .modal-overlay.is-open{display:flex;}

  .table-modal{
    width:100%;
    max-width:760px;
    max-height:90vh;
    background:var(--navy-800);
    border-radius:var(--radius-lg);
    overflow:hidden;
    display:flex;
    flex-direction:column;
    box-shadow:0 24px 60px rgba(0,0,0,0.5);
  }
  .table-modal__head{
    padding:20px 24px 12px;
  }
  .table-modal__chips{
    display:flex;
    gap:10px;
    margin-bottom:14px;
    flex-wrap:wrap;
  }
  .chip{
    position:relative;
    width:52px; height:52px;
    border-radius:var(--radius-sm);
    border:2px solid transparent;
    background:var(--navy-700);
    color:#fff;
    font-family:var(--font-mono);
    font-weight:600;
    font-size:14px;
    display:flex; align-items:center; justify-content:center;
    cursor:pointer;
  }
  .chip.is-selected{border-color:var(--gold-500);}
  .chip--occupied{background:var(--sage-600);}
  .chip--flagged{background:var(--navy-900);}
  .chip--idle{background:var(--ink-400);}
  .chip--urgent{background:#C1443A;}
  .chip__badge{
    position:absolute; top:-6px; right:-6px;
    width:16px; height:16px; border-radius:50%;
    background:#C1443A; color:#fff;
    font-size:10px; font-weight:700;
    display:flex; align-items:center; justify-content:center;
    border:2px solid var(--navy-800);
  }

  .table-modal__title{
    color:var(--cream-050);
    font-family:var(--font-display);
    font-weight:600;
    font-size:22px;
  }

  .table-modal__body{
    flex:1;
    overflow-y:auto;
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:0;
    padding:6px 24px 20px;
  }
  .detail-list{display:flex; flex-direction:column; gap:14px; padding-right:20px;}
  .detail-item .label{
    font-size:11px;
    letter-spacing:.06em;
    text-transform:uppercase;
    color:rgba(219,242,252,0.45);
    margin-bottom:3px;
  }
  .detail-item .value{
    font-size:15px;
    font-weight:600;
    color:var(--cream-050);
  }
  .detail-item .value.is-muted{
    font-weight:400;
    font-style:italic;
    color:rgba(219,242,252,0.35);
  }

  .issues-list{display:flex; flex-direction:column; gap:10px;}
  .issue-card{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
    background:var(--navy-700);
    border-radius:var(--radius-sm);
    padding:12px 16px;
    color:var(--cream-050);
    font-size:13.5px;
  }
  .issue-card svg{flex:0 0 auto; color:rgba(219,242,252,0.5);}
  .no-issues{
    color:rgba(219,242,252,0.45);
    font-size:13.5px;
    padding:12px 4px;
  }

  .table-modal__footer{
    flex:0 0 auto;
  }
  .table-modal__footer button{
    width:100%;
    padding:16px;
    background:var(--navy-950);
    color:var(--cream-050);
    border:none;
    font-weight:600;
    font-size:14px;
    letter-spacing:.03em;
    text-transform:uppercase;
    cursor:pointer;
  }
  .table-modal__footer button:hover{background:#000;}

  @media (max-width: 640px){
    .table-modal__body{grid-template-columns:1fr;}
    .detail-list{padding-right:0; margin-bottom:16px;}
  }

`;
const scopedStyle = useScopedStyle('dine-in', CSS);

const LONG_PRESS_MS = 500;

// Local fallback layout — shape kept identical to what the API
// returns (see normalizeApiSections) so the template/modal logic
// doesn't need two code paths.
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

function detailsFor(table) {
  const isAvailable = table.status === 'available';
  const issuesByStatus = {
    flagged: ['Order has been open for a long time.', "Server hasn't attended to this table in a while."],
    urgent: ['Maximum permissible amount per guest is exceeded.', 'Guest bill was printed a long time ago.'],
    idle: ['Cooking or serving appears delayed.'],
    occupied: [],
    available: []
  };
  return {
    courses: isAvailable ? 'Not in use' : 'Main course served',
    guest: isAvailable ? 'Not specified' : '1 guest',
    timeOpen: (!isAvailable && table.minutesOpen != null) ? `${table.minutesOpen} min` : null,
    amount: (!isAvailable && table.orderAmount != null) ? table.orderAmount : null,
    waiter: table.waiter || (isAvailable ? null : 'Unassigned'),
    reservation: 'No',
    issues: issuesByStatus[table.status] || []
  };
}

function chipsFor(table) {
  const count = table.itemCount && table.itemCount > 1 ? table.itemCount : 1;
  if (count <= 1) return [{ id: table.label, status: table.status, flagged: !!table.flag }];
  return Array.from({ length: count }, (_, i) => ({
    id: `${table.label}-${i + 1}`,
    status: i === 0 ? table.status : 'flagged',
    flagged: true,
  }));
}

export default {
  name: 'DineInView',
  data() {
    return {
      SECTIONS: LOCAL_SECTIONS,
      currentSection: 'Bar',
      usingLiveData: false,
      restricted: false,
      nothingAssigned: false,
      modalOpen: false,
      modalTable: null,
      pressTimer: null,
      longPressFired: false,
    };
  },
  computed: {
    sectionNames() {
      return Object.keys(this.SECTIONS);
    },
    currentTables() {
      return this.SECTIONS[this.currentSection] || [];
    },
    reservationCount() {
      return Object.values(this.SECTIONS).flat().filter(t => t.br).length;
    },
    modalChips() {
      return this.modalTable ? chipsFor(this.modalTable) : [];
    },
    modalDetailRows() {
      if (!this.modalTable) return [];
      const d = detailsFor(this.modalTable);
      return [
        ['Courses', d.courses, d.courses === 'Not in use'],
        ['Guest', d.guest, d.guest === 'Not specified'],
        ['Time since order taking', d.timeOpen || 'Not in use', !d.timeOpen],
        ['Order amount', d.amount != null ? `€ ${Number(d.amount).toFixed(2)}` : 'Not in use', d.amount == null],
        ['Waiter', d.waiter || 'Not assigned', !d.waiter],
        ['Reservation', d.reservation, d.reservation === 'No'],
      ];
    },
    modalIssues() {
      return this.modalTable ? detailsFor(this.modalTable).issues : [];
    },
  },
  methods: {
    go(path) { this.$router.push(path); },
    async lock() {
      await apiPost('/api/auth/logout', {});
      store.logout();
      this.go('/');
    },
    selectSection(name) {
      this.currentSection = name;
    },
    async loadFloorPlan() {
      const data = await apiGet('/api/tables/floorplan');
      if (data.unreachable || !data.ok) {
        this.SECTIONS = LOCAL_SECTIONS;
        this.usingLiveData = false;
        return;
      }
      if (data._httpStatus === 401) { this.go('/'); return; }

      const out = {};
      data.sections.forEach(section => {
        out[section.name] = section.tables.map(t => ({
          id: t.id,
          label: t.label,
          x: t.x, y: t.y, shape: t.shape,
          status: t.status,
          waiter: t.order ? t.order.waiter : null,
          minutesOpen: t.order ? t.order.minutes_open : null,
          itemCount: t.order ? t.order.item_count : null,
          orderAmount: t.order ? t.order.subtotal : null,
          orderId: t.order ? t.order.id : null,
          flag: t.order ? (t.order.item_count > 1) : false,
        }));
      });
      this.SECTIONS = out;
      if (!out[this.currentSection]) this.currentSection = Object.keys(out)[0] || this.currentSection;
      this.restricted = !!data.restricted;
      this.nothingAssigned = !!data.nothing_assigned;
      this.usingLiveData = true;
    },
    onPress(table) {
      this.longPressFired = false;
      this.pressTimer = setTimeout(() => {
        this.longPressFired = true;
        this.openTableModal(table);
      }, LONG_PRESS_MS);
    },
    onCancelPress() {
      clearTimeout(this.pressTimer);
    },
    onRelease(table) {
      clearTimeout(this.pressTimer);
      if (!this.longPressFired) this.openTable(table);
    },
    openTableModal(table) {
      this.modalTable = table;
      this.modalOpen = true;
    },
    closeModal() {
      this.modalOpen = false;
      this.modalTable = null;
    },
    async openTable(table) {
      if (!this.usingLiveData) {
        this.go(`/order-screen?table=${table.label}`);
        return;
      }
      if (table.orderId) {
        this.go(`/order-screen?table=${table.label}&order=${table.orderId}`);
        return;
      }
      const data = await apiPost('/api/orders/open', { table_id: table.id, guest_count: 1 });
      if (data.unreachable) {
        this.go(`/order-screen?table=${table.label}`);
      } else if (data.ok) {
        this.go(`/order-screen?table=${table.label}&order=${data.order_id}`);
      } else {
        alert(data.error || 'Could not open this table.');
      }
    },
  },
  mounted() {
    scopedStyle.mount();
    this.loadFloorPlan();
  },
  beforeUnmount() {
    scopedStyle.unmount();
    clearTimeout(this.pressTimer);
  },
  template: `
  <div class="app">

    <header class="topbar">
      <span class="topbar__brand">mentor</span>
      <div class="topbar__meta">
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

    <div class="floor-body">
      <nav class="sections">
        <button v-for="name in sectionNames" :key="name"
                class="section-btn" :class="{ 'is-active': name === currentSection }"
                @click="selectSection(name)">
          <span class="section-btn__name">{{ name }}</span>
          <span class="section-btn__count">{{ SECTIONS[name].length }} tables</span>
        </button>
      </nav>

      <div class="floor-wrap">
        <div class="legend">
          <span><i style="background:#fff; border:1px solid #99a"></i>Available</span>
          <span><i style="background:var(--sage-600)"></i>Occupied</span>
          <span><i style="background:var(--ink-400)"></i>Idle</span>
          <span><i style="background:var(--navy-900)"></i>Flagged</span>
          <span><i style="background:#C1443A"></i>Urgent</span>
          <span style="opacity:.7; font-style:italic;">Tap to open · hold for details</span>
        </div>
        <div v-if="restricted && nothingAssigned" class="legend" style="font-size:15px;padding:18px;"><b>No tables are assigned to you yet.</b>&nbsp;Ask your manager or supervisor. You can still take orders on a tab or take-out from the Orders screen.</div>
        <div v-else-if="restricted" class="legend" style="opacity:.8"><span>Showing only the tables and sections assigned to you. Tabs are open to everyone.</span></div>
        <div class="floor-canvas">
          <div v-for="t in currentTables" :key="t.id"
               class="table" :class="['table--' + t.shape, 'table--' + t.status]"
               :style="{ left: t.x + '%', top: t.y + '%' }"
               @pointerdown="onPress(t)" @pointerup="onRelease(t)"
               @pointerleave="onCancelPress" @pointercancel="onCancelPress"
               @contextmenu.prevent>
            <span v-if="t.waiter" class="table__name">{{ t.waiter }}</span>
            <span v-if="t.flag" class="table__badge">!</span>
            <span class="table__id">{{ t.label }}</span>
            <span v-if="t.itemCount" class="table__meta">{{ t.itemCount }} item{{ t.itemCount === 1 ? '' : 's' }}</span>
            <span v-if="t.minutesOpen != null" class="table__meta">{{ t.minutesOpen }} min</span>
            <span v-if="t.br" class="table__br" :class="'table__br--' + t.br.tier">{{ t.br.type }} <b>{{ t.br.time }}</b></span>
          </div>
        </div>
      </div>
    </div>

    <div class="modal-overlay" :class="{ 'is-open': modalOpen }" @click.self="closeModal">
      <div class="table-modal" v-if="modalTable">
        <div class="table-modal__head">
          <div class="table-modal__chips">
            <div v-for="(c, i) in modalChips" :key="c.id" class="chip" :class="['chip--' + c.status, i === 0 ? 'is-selected' : '']">
              <span v-if="c.flagged" class="chip__badge">!</span>
              {{ c.id }}
            </div>
          </div>
          <div class="table-modal__title">TABLE NO. <span>{{ modalTable.label }}</span></div>
        </div>
        <div class="table-modal__body">
          <div class="detail-list">
            <div v-for="row in modalDetailRows" :key="row[0]" class="detail-item">
              <div class="label">{{ row[0] }}</div>
              <div class="value" :class="{ 'is-muted': row[2] }">{{ row[1] }}</div>
            </div>
          </div>
          <div class="issues-list">
            <div v-if="modalIssues.length === 0" class="no-issues">No current issues with this table.</div>
            <div v-for="issue in modalIssues" :key="issue" class="issue-card">
              <span>{{ issue }}</span>
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/></svg>
            </div>
          </div>
        </div>
        <div class="table-modal__footer">
          <button @click="closeModal">Close</button>
        </div>
      </div>
    </div>

    <footer class="bottombar">
      <div class="bottombar__group">
        <button @click="go('/orders')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
          Back
        </button>
        <button>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
          Table Color
        </button>
      </div>
      <div class="bottombar__group">
        <button class="is-active">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
          Floor Plan
        </button>
        <button @click="go('/all-tables')">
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
          <span class="count-pill">{{ reservationCount }}</span>
        </button>
      </div>
    </footer>

  </div>
  `,
};
