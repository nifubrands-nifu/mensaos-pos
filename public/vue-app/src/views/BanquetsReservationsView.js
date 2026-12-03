// Mentor POS — Banquets & Reservations view (Vue)
// PHP note: BR_DATA should come from a banquets_reservations table
// keyed by date; the "overdue" (is-late) styling should be computed
// server-side per the spec, not simulated client-side like the demo
// data below.
import { store } from '../store.js';
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `
  .app{
    background:var(--navy-800);display:flex; flex-direction:column; height:100vh;}

  /* ---------- FILTER BAR ---------- */
  .filterbar{
    display:flex; align-items:center; justify-content:space-between;
    background:#fff; border-bottom:1px solid var(--line);
    padding:8px 16px; flex:0 0 auto;
  }
  .filter-toggles{display:flex; gap:8px;}
  .filter-btn{
    border:none; background:var(--cream-100); color:var(--ink-600);
    font-weight:600; font-size:13px; padding:8px 16px; border-radius:6px; cursor:pointer;
  }
  .filter-btn.is-active{background:var(--gold-500); color:var(--navy-950);}
  .filter-btn:hover{filter:brightness(0.97);}
  .filterbar__icons{display:flex; align-items:center; gap:16px;}
  .icon-btn{background:none; border:none; color:var(--navy-900); cursor:pointer; display:flex; align-items:center;}
  .icon-btn:hover{color:var(--sage-700);}

  /* ---------- DATE NAV BAR ---------- */
  .datebar{
    background:var(--steel-700); color:#fff;
    display:flex; flex-direction:column;
    flex:0 0 auto;
  }
  .datebar__tabs{display:flex; gap:22px; padding:10px 20px 0;}
  .datebar__tab{
    background:none; border:none; color:rgba(219,242,252,0.6);
    font-weight:600; font-size:13px; padding-bottom:8px; cursor:pointer;
    border-bottom:2px solid transparent;
  }
  .datebar__tab.is-active{color:#fff; border-bottom-color:#fff;}
  .datebar__nav{
    display:flex; align-items:center; justify-content:center; gap:18px;
    padding:6px 0 10px;
  }
  .datebar__nav button{background:none; border:none; color:#fff; cursor:pointer; display:flex;}
  .datebar__nav button:hover{color:var(--gold-500);}
  .datebar__label{text-align:center; font-weight:600; font-size:14.5px;}
  .datebar__label small{display:block; font-weight:400; font-size:11.5px; color:rgba(219,242,252,0.6);}

  .columns{
    display:grid; grid-template-columns:1.1fr 1.4fr 0.9fr 1.3fr 0.7fr 1.4fr 1.6fr;
    background:var(--steel-700); color:rgba(219,242,252,0.85);
    font-size:11.5px; font-weight:600; letter-spacing:.03em; text-transform:uppercase;
    padding:8px 20px; cursor:default;
  }
  .columns span{cursor:pointer; display:flex; align-items:center; gap:4px;}
  .columns span:hover{color:#fff;}
  .sort-arrow{font-size:10px;}

  /* ---------- LIST ---------- */
  .br-list{flex:1; overflow-y:auto; background:#fff;}
  .br-row{
    display:grid; grid-template-columns:1.1fr 1.4fr 0.9fr 1.3fr 0.7fr 1.4fr 1.6fr;
    padding:12px 20px; border-bottom:1px solid var(--line);
    align-items:center; font-size:13.5px; color:var(--ink-900);
  }
  .br-row:nth-child(even){background:var(--cream-100);}
  .br-row.is-late{background:#C1443A; color:#fff;}
  .br-row.is-late:nth-child(even){background:#B23D31;}
  .br-row .type{font-weight:600;}
  .br-row .status{font-weight:500;}
  .br-row .time{font-family:var(--font-mono); font-weight:600;}
  .br-row .time small{display:block; font-family:var(--font-body); font-weight:400; font-size:11px; color:var(--ink-600);}
  .br-row.is-late .time small{color:rgba(219,242,252,0.75);}
  .br-row .customer b{display:block;}
  .br-row .customer small{color:var(--ink-600); font-size:11.5px;}
  .br-row.is-late .customer small{color:rgba(219,242,252,0.75);}
  .br-empty{padding:60px; text-align:center; color:var(--ink-400);}

  /* ---------- BOTTOM BAR ---------- */
  .bottombar{
    display:flex; align-items:center; gap:10px;
    background:var(--navy-950); color:var(--cream-050);
    padding:10px 16px; flex:0 0 auto;
  }
  .bottombar button{
    background:none; border:none; color:var(--cream-050);
    display:flex; flex-direction:column; align-items:center; gap:3px;
    font-size:10.5px; font-weight:600; letter-spacing:.04em; text-transform:uppercase;
    cursor:pointer; opacity:.85; padding:4px 10px; border-radius:8px;
  }
  .bottombar button:hover{opacity:1;}
  .bottombar button.is-active{background:var(--gold-500); color:var(--navy-950); opacity:1;}
  .search-wrap{display:flex; align-items:center; gap:8px; flex:1;}
  .search-input{
    flex:1; max-width:420px; background:#fff; border:none; border-radius:6px;
    padding:9px 12px; font-size:13.5px; color:var(--navy-950);
  }
  .search-clear{background:none; border:none; color:var(--cream-050); cursor:pointer; opacity:.6;}
  .search-clear:hover{opacity:1;}
  .bottombar__spacer{flex:1;}

  /* ---------- NEW B&R MODAL ---------- */
  .brm-overlay{position:fixed; inset:0; background:rgba(0,0,0,0.55); display:none; align-items:center; justify-content:center; z-index:50; padding:16px;}
  .brm-overlay.is-open{display:flex;}
  .brm-card{background:var(--navy-800); color:var(--cream-050); width:100%; max-width:480px; border-radius:var(--radius-md); overflow:hidden; box-shadow:0 24px 60px rgba(0,0,0,0.5);}
  .brm-card__body{padding:22px 26px;}
  .brm-title{font-size:16px; font-weight:700; margin-bottom:16px;}
  .brm-field{margin-bottom:12px;}
  .brm-field label{display:block; font-size:11.5px; text-transform:uppercase; letter-spacing:.04em; color:rgba(219,242,252,0.6); margin-bottom:4px;}
  .brm-field input{width:100%; padding:9px 10px; border-radius:6px; border:1px solid rgba(219,242,252,0.2); background:rgba(219,242,252,0.06); color:#fff; font-size:14px;}
  .brm-row2{display:grid; grid-template-columns:1fr 1fr; gap:12px;}
  .brm-footer{display:flex; border-top:1px solid rgba(219,242,252,0.1);}
  .brm-footer button{flex:1; background:none; border:none; color:var(--cream-050); font-weight:700; padding:14px; cursor:pointer; font-size:14px;}
  .brm-footer button:hover{color:var(--sage-500);}
  .brm-footer .cancel:hover{color:#C1443A;}

  @media (max-width: 900px){
    .columns, .br-row{grid-template-columns:1fr 1fr 0.8fr; }
    .columns span:nth-child(4), .columns span:nth-child(5), .columns span:nth-child(6),
    .br-row > div:nth-child(4), .br-row > div:nth-child(5), .br-row > div:nth-child(6){display:none;}
  }

`;
const scopedStyle = useScopedStyle('banquets-reservations', CSS);

export default {
  name: 'BanquetsReservationsView',
  data() {
    return {
      nextId: 100,
      BR_DATA: [
        { id: 1, type: 'Reservation', status: 'Late for 1 min!', late: true,  time: '1:48 PM', when: 'Today', rooms: 'Dining Room 108', guests: 2,  customer: 'Araya Tom', phone: '+1 415 666 6666', comments: '' },
        { id: 2, type: 'Reservation', status: 'Time to set the table!', late: false, time: '2:46 PM', when: 'Today', rooms: 'Dining Room 116', guests: 2,  customer: 'Nicholas', phone: '+7 268 954 3245', comments: 'Nice romantic setting' },
        { id: 3, type: 'Reservation', status: 'Active', late: false, time: '7:00 PM', when: 'Today', rooms: 'Dining Room 117', guests: 2,  customer: 'Anthony', phone: '+7 111 222 3322', comments: '' },
        { id: 4, type: 'Reservation', status: 'Time to set the table!', late: false, time: '2:30 PM', when: 'Today', rooms: 'Dining Room 107', guests: 2,  customer: 'Khloe', phone: '+7 987 456 4785', comments: '' },
        { id: 5, type: 'Banquet',     status: 'Time is running out.', late: false, time: '5:00 PM', when: 'Today', rooms: 'Dining Room 100, 101, 102, 104', guests: 15, customer: 'Kirk', phone: '+44 111 111 1111', comments: 'Flowers and 99 red balloons' },
        { id: 6, type: 'Banquet',     status: 'Time is running out.', late: false, time: '7:00 PM', when: 'Today', rooms: 'Dining Room 118, 119', guests: 6,  customer: 'Morgan', phone: '+7 582 456 9845', comments: '' },
      ],
      showBanquet: true,
      showReservation: true,
      activeOnly: true,
      search: '',
      sortKey: 'time',
      sortDir: 1,
      dateMode: 'date',
      dateLabel: '2 December 2019',
      dateSub: 'Today',
      modalOpen: false,
      modalType: 'Reservation',
      form: { customer: '', phone: '', guests: 2, room: '', time: '', comments: '' },
    };
  },
  computed: {
    rows() {
      let rows = this.BR_DATA.filter(r => {
        if (r.type === 'Banquet' && !this.showBanquet) return false;
        if (r.type === 'Reservation' && !this.showReservation) return false;
        if (this.activeOnly && r.status === 'Canceled') return false;
        if (this.search) {
          const q = this.search.toLowerCase();
          if (!r.customer.toLowerCase().includes(q) && !r.phone.includes(q)) return false;
        }
        return true;
      });
      rows.sort((a, b) => {
        const av = a[this.sortKey], bv = b[this.sortKey];
        if (typeof av === 'number') return (av - bv) * this.sortDir;
        return String(av).localeCompare(String(bv)) * this.sortDir;
      });
      return rows;
    },
  },
  methods: {
    go(path) { this.$router.push(path); },
    arrowFor(key) {
      return this.sortKey === key ? (this.sortDir === 1 ? '▲' : '▼') : '';
    },
    sortBy(key) {
      if (this.sortKey === key) this.sortDir *= -1;
      else { this.sortKey = key; this.sortDir = 1; }
    },
    setMode(mode) {
      this.dateMode = mode;
      if (mode === 'period') { this.dateLabel = '2 – 31 December 2019'; this.dateSub = 'Period (31 days)'; }
      else { this.dateLabel = '2 December 2019'; this.dateSub = 'Today'; }
    },
    datePrev() { this.dateLabel = '1 December 2019'; this.dateSub = 'Yesterday'; },
    dateNext() { this.dateLabel = '3 December 2019'; this.dateSub = 'Tomorrow'; },
    openBrModal(type) {
      this.modalType = type;
      this.form = { customer: '', phone: '', guests: 2, room: '', time: '', comments: '' };
      this.modalOpen = true;
    },
    closeBrModal() { this.modalOpen = false; },
    saveBr() {
      if (!this.form.customer.trim()) { alert('Customer name is required.'); return; }
      this.BR_DATA.unshift({
        id: this.nextId++,
        type: this.modalType,
        status: 'Active',
        late: false,
        time: this.form.time.trim() || 'TBD',
        when: 'Today',
        rooms: this.form.room.trim() || 'Unassigned',
        guests: parseInt(this.form.guests, 10) || 1,
        customer: this.form.customer.trim(),
        phone: this.form.phone.trim(),
        comments: this.form.comments.trim(),
      });
      this.modalOpen = false;
    },
  },
  mounted() {
    scopedStyle.mount();
  },
  beforeUnmount() {
    scopedStyle.unmount();
  },
  template: `
  <div class="app">

    <header class="filterbar">
      <div class="filter-toggles">
        <button class="filter-btn" :class="{ 'is-active': showBanquet }" @click="showBanquet = !showBanquet">Banquet</button>
        <button class="filter-btn" :class="{ 'is-active': showReservation }" @click="showReservation = !showReservation">Reservation</button>
        <button class="filter-btn" :class="{ 'is-active': activeOnly }" @click="activeOnly = !activeOnly">Active only</button>
      </div>
      <div class="filterbar__icons">
        <button class="icon-btn" title="Menu" @click="go('/menu')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <button class="icon-btn" title="Lock" @click="go('/')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        </button>
      </div>
    </header>

    <div class="datebar">
      <div class="datebar__tabs">
        <button class="datebar__tab" :class="{ 'is-active': dateMode === 'date' }" @click="setMode('date')">Date</button>
        <button class="datebar__tab" :class="{ 'is-active': dateMode === 'period' }" @click="setMode('period')">Period</button>
      </div>
      <div class="datebar__nav">
        <button @click="datePrev"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg></button>
        <div class="datebar__label">{{ dateLabel }}<small>{{ dateSub }}</small></div>
        <button @click="dateNext"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 18l6-6-6-6"/></svg></button>
      </div>
      <div class="columns">
        <span @click="sortBy('type')">Type <span class="sort-arrow">{{ arrowFor('type') }}</span></span>
        <span @click="sortBy('status')">Status <span class="sort-arrow">{{ arrowFor('status') }}</span></span>
        <span @click="sortBy('time')">Time <span class="sort-arrow">{{ arrowFor('time') }}</span></span>
        <span>Rooms, tables</span>
        <span @click="sortBy('guests')">Guests <span class="sort-arrow">{{ arrowFor('guests') }}</span></span>
        <span>Customer</span>
        <span>Comments</span>
      </div>
    </div>

    <main class="br-list">
      <div v-if="!rows.length" class="br-empty">No banquets or reservations match these filters.</div>
      <div v-for="r in rows" :key="r.id" class="br-row" :class="{ 'is-late': r.late }">
        <div class="type">{{ r.type }}</div>
        <div class="status">{{ r.status }}</div>
        <div class="time">{{ r.time }}<small>{{ r.when }}</small></div>
        <div>{{ r.rooms }}</div>
        <div>{{ r.guests }}</div>
        <div class="customer"><b>{{ r.customer }}</b><small>{{ r.phone }}</small></div>
        <div>{{ r.comments }}</div>
      </div>
    </main>

    <footer class="bottombar">
      <button @click="go('/menu')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
        Back
      </button>
      <div class="search-wrap">
        <button class="is-active" title="Search">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="16" height="12" rx="1"/><path d="M6 20h8"/><path d="M10 16v4"/></svg>
        </button>
        <input class="search-input" v-model="search" placeholder="Search by customer name or phone…">
        <button class="search-clear" title="Clear" @click="search = ''">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18M6 6l12 12"/></svg>
        </button>
      </div>
      <div class="bottombar__spacer"></div>
      <button @click="openBrModal('Reservation')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18"/><path d="M12 13v4M10 15h4"/></svg>
        New Reservation
      </button>
      <button @click="openBrModal('Banquet')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 21v-7a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4v7"/><path d="M9 21v-4h6v4"/></svg>
        New Banquet
      </button>
      <button @click="go('/dine-in')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
        Floor Plan
      </button>
    </footer>

    <div class="brm-overlay" :class="{ 'is-open': modalOpen }" @click.self="closeBrModal">
      <div class="brm-card">
        <div class="brm-card__body">
          <div class="brm-title">New {{ modalType }}</div>
          <div class="brm-field"><label>Customer name</label><input v-model="form.customer" placeholder="e.g. Araya Tom"></div>
          <div class="brm-row2">
            <div class="brm-field"><label>Phone</label><input v-model="form.phone" placeholder="+1 415 000 0000"></div>
            <div class="brm-field"><label>Guests</label><input v-model="form.guests" type="number" min="1"></div>
          </div>
          <div class="brm-row2">
            <div class="brm-field"><label>Room / table</label><input v-model="form.room" placeholder="Dining Room 108"></div>
            <div class="brm-field"><label>Start time</label><input v-model="form.time" placeholder="e.g. 7:00 PM"></div>
          </div>
          <div class="brm-field"><label>Comments</label><input v-model="form.comments" placeholder="e.g. Flowers on table"></div>
        </div>
        <div class="brm-footer">
          <button @click="saveBr">Save</button>
          <button class="cancel" @click="closeBrModal">Cancel</button>
        </div>
      </div>
    </div>

  </div>
  `,
};
