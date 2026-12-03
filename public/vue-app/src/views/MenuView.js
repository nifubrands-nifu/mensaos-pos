// Mentor POS — Menu / Dashboard view (Vue)
import { store } from '../store.js';
import { apiGet, apiPost } from '../api.js';
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .app{
    background:var(--cream-100);
    display:flex;
    flex-direction:column;
    min-height:100vh;
  }

  /* ---------- TOP BAR ---------- */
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
  }
  .topbar__brand{
    font-family:var(--font-display);
    font-weight:600;
    letter-spacing:.12em;
    color:var(--sage-500);
    font-size:15px;
  }
  .topbar__meta{display:flex; align-items:center; gap:16px; color:rgba(219,242,252,0.65);}
  .lock-btn{
    background:none; border:none; color:var(--cream-050);
    display:flex; align-items:center; cursor:pointer; padding:4px;
  }

  /* ---------- DASHBOARD GRID ---------- */
  .dashboard{
    flex:1;
    display:grid;
    grid-template-columns:1fr 1fr 1fr 1.15fr;
    grid-template-rows:auto auto;
    gap:14px;
    padding:16px;
  }
  .tile{
    background:#fff;
    border-radius:var(--radius-md);
    overflow:hidden;
    display:flex;
    flex-direction:column;
    box-shadow:var(--shadow-tile);
    border:1px solid var(--line);
  }
  /* Header system: every tile is dark navy with a gold icon —
     the ONE exception is Cash Register, styled sage-on-navy the
     same way the logo sets navy type on a sage shape. That single
     accent is what should draw the eye, not four unrelated hues. */
  .tile__head{
    display:flex;
    align-items:center;
    gap:10px;
    padding:14px 16px;
    color:var(--cream-050);
    font-weight:600;
    font-size:13.5px;
    letter-spacing:.04em;
    text-transform:uppercase;
    background:var(--navy-900);
  }
  .tile__head svg{flex:0 0 auto; color:var(--gold-500);}
  .tile__head .tile__head-text small{
    display:block;
    font-weight:400;
    text-transform:none;
    letter-spacing:0;
    font-size:12px;
    opacity:.75;
    margin-top:2px;
  }
  .tile--cash .tile__head{
    background:var(--sage-500);
    color:var(--navy-950);
  }
  .tile--cash .tile__head svg{color:var(--navy-950);}

  .tile__list{list-style:none; margin:0; padding:0; flex:1;}
  .tile__list li{border-top:1px solid var(--line);}
  .tile__list li:first-child{border-top:none;}
  .tile__list button{
    width:100%;
    text-align:left;
    background:none;
    border:none;
    padding:13px 16px;
    font-size:14px;
    color:var(--ink-900);
    cursor:pointer;
    display:flex;
    align-items:center;
    justify-content:space-between;
  }
  .tile__list button:hover{background:var(--cream-100);}

  .tile--team{grid-column:1; grid-row:1;}
  .tile--guests{grid-column:2; grid-row:1;}
  .tile--service{grid-column:3; grid-row:1;}
  .tile--cash{grid-column:4; grid-row:1 / span 2;}
  .tile--documents{grid-column:1; grid-row:2;}
  .tile--employees{grid-column:2; grid-row:2;}

  /* cash register receipt strip */
  .receipt{
    margin:14px 16px 4px;
    padding:12px 14px;
    background:var(--cream-050);
    border:1px dashed var(--line);
    border-radius:var(--radius-sm);
    font-family:var(--font-mono);
    font-size:11.5px;
    color:var(--ink-600);
    line-height:1.6;
  }
  .receipt strong{color:var(--ink-900);}

  .cash-grid{
    display:grid;
    grid-template-columns:1fr 1fr;
    flex:1;
  }
  .cash-grid > div{border-top:1px solid var(--line);}
  .cash-grid > div:nth-child(-n+2){border-top:none;}
  .cash-grid button{
    width:100%; height:100%;
    text-align:left;
    background:none; border:none;
    border-right:1px solid var(--line);
    padding:13px 16px;
    font-size:14px;
    color:var(--ink-900);
    cursor:pointer;
  }
  .cash-grid > div:nth-child(2n) button{border-right:none;}
  .cash-grid button:hover{background:var(--cream-100);}

  /* team clocked-in row */
  .clocked-row{
    display:flex;
    align-items:center;
    gap:10px;
    padding:13px 16px;
    border-top:1px solid var(--line);
    font-size:14px;
  }
  .avatar{
    width:30px; height:30px; border-radius:50%;
    background:var(--gold-500);
    color:#fff; font-weight:600; font-size:13px;
    display:flex; align-items:center; justify-content:center;
    flex:0 0 auto;
  }
  .clocked-row .name{font-weight:600;}
  .clocked-row .status{display:block; font-size:12px; color:var(--ink-600); font-weight:400;}

  /* ---------- BOTTOM BAR ---------- */
  .bottombar{
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:var(--navy-950);
    color:var(--cream-050);
    padding:10px 16px;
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
  }
  .bottombar button:hover{opacity:1;}
  .bottombar .power-icon{color:var(--gold-500);}

  /* ---------- RESPONSIVE ---------- */
  @media (max-width: 1080px){
    .dashboard{grid-template-columns:1fr 1fr;}
    .tile--team{grid-column:1; grid-row:1;}
    .tile--guests{grid-column:2; grid-row:1;}
    .tile--service{grid-column:1; grid-row:2;}
    .tile--cash{grid-column:2; grid-row:2 / span 2;}
    .tile--documents{grid-column:1; grid-row:3;}
    .tile--employees{grid-column:1; grid-row:4;}
  }
  @media (max-width: 640px){
    .dashboard{grid-template-columns:1fr; padding:10px; gap:10px;}
    .tile--team,.tile--guests,.tile--service,.tile--cash,.tile--documents,.tile--employees{
      grid-column:1; grid-row:auto;
    }
    .bottombar__group{gap:12px;}
    .bottombar span.label-full{display:none;}
  }

`;
const scopedStyle = useScopedStyle('menu', CSS);

export default {
  name: 'MenuView',
  data() {
    return {
      clock: '--:--',
      clockTimer: null,
      staffName: store.staff ? store.staff.name : 'Kerry',
    };
  },
  methods: {
    tick() {
      this.clock = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    },
    async lock() {
      await apiPost('/api/auth/logout', {});
      store.logout();
      this.$router.push('/');
    },
    station(path) { window.location.href = path; },
    go(path) {
      this.$router.push(path);
    },
  },
  async mounted() {
    scopedStyle.mount();
    this.tick();
    this.clockTimer = setInterval(this.tick, 15000);

    // Confirm the session server-side and pick up the real staff
    // name, same guard the static build's menu.js performed.
    const data = await apiGet('/api/auth/me');
    if (data.unreachable) return; // keep local/demo state, no backend to check against
    if (data._httpStatus === 401) {
      store.logout();
      this.$router.push('/');
      return;
    }
    if (data.ok) {
      store.setStaff(data.staff);
      this.staffName = data.staff.name;
    }
  },
  beforeUnmount() {
    scopedStyle.unmount();
    clearInterval(this.clockTimer);
  },
  template: `
  <div class="app">

    <header class="topbar">
      <span class="topbar__brand">mentor</span>
      <div class="topbar__meta">
        <span>{{ clock }}</span>
        <button class="lock-btn" title="Lock screen" aria-label="Lock screen" @click="lock">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        </button>
      </div>
    </header>

    <main class="dashboard">

      <section class="tile tile--team">
        <div class="tile__head">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          <span class="tile__head-text">Team<small>Team 1</small></span>
        </div>
        <div class="clocked-row">
          <span class="avatar">{{ staffName.charAt(0).toUpperCase() }}</span>
          <span>
            <span class="name">{{ staffName }}</span>
            <span class="status">Clocked in · 1/03/2026 1:00 PM</span>
          </span>
        </div>
        <ul class="tile__list">
          <li><button>Clock out</button></li>
          <li><button>Personal page</button></li>
          <li><button>Messages</button></li>
        </ul>
      </section>

      <section class="tile tile--guests">
        <div class="tile__head">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-3-3.87"/><path d="M7 21v-2a4 4 0 0 1 3-3.87"/><circle cx="10" cy="7" r="4"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
          <span class="tile__head-text">Guests</span>
        </div>
        <ul class="tile__list">
          <li><button @click="go('/banquets-reservations')">Banquets &amp; reservations</button></li>
          <li><button>Delco orders</button></li>
          <li><button>Guest list</button></li>
          <li><button>List of companies</button></li>
        </ul>
      </section>

      <section class="tile tile--service">
        <div class="tile__head">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          <span class="tile__head-text">Service</span>
        </div>
        <ul class="tile__list">
          <li><button>Reports</button></li>
          <li><button @click="go('/out-of-stock')">Out-of-stock list</button></li>
          <li><button>Setting and printing barcodes</button></li>
          <li><button @click="station('/kds/')">Kitchen screen</button></li>
          <li><button @click="station('/dispatch/')">Dispatch screen</button></li>
          <li><button @click="station('/status/')">Order status board</button></li>
        </ul>
      </section>

      <section class="tile tile--cash">
        <div class="tile__head">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="20" height="13" rx="2"/><circle cx="12" cy="12.5" r="3"/><path d="M6 6V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v2"/></svg>
          <span class="tile__head-text">Payment</span>
        </div>
        <div class="receipt">
          <div><strong>Main Receipt Printer</strong></div>
          <div>3/03/2026 1:00 PM</div>
          <div>Manager: {{ staffName }}</div>
          <div>Cashier: Current cashier</div>
        </div>
        <div class="cash-grid">
          <div><button>Close till shift</button></div>
          <div><button>Deposit</button></div>
          <div><button>Withdraw</button></div>
          <div><button>Closed orders</button></div>
          <div><button>Open orders</button></div>
          <div><button @click="go('/tabs')">Tabs</button></div>
          <div><button>Print X report</button></div>
          <div><button>No sale</button></div>
          <div><button>Change cashier</button></div>
          <div><button>Product return</button></div>
        </div>
      </section>

      <section class="tile tile--documents">
        <div class="tile__head">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
          <span class="tile__head-text">Documents</span>
        </div>
        <ul class="tile__list">
          <li><button>New document</button></li>
          <li><button>Documents</button></li>
        </ul>
      </section>

      <section class="tile tile--employees">
        <div class="tile__head">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="3" width="16" height="18" rx="2"/><circle cx="12" cy="10" r="3"/><path d="M8 17c.5-2 2-3 4-3s3.5 1 4 3"/></svg>
          <span class="tile__head-text">Employees</span>
        </div>
        <ul class="tile__list">
          <li><button>Edit attendance</button></li>
          <li><button>Substitute card</button></li>
        </ul>
      </section>

    </main>

    <footer class="bottombar">
      <div class="bottombar__group">
        <button @click="go('/')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
          Back
        </button>
        <button @click="go('/orders')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/></svg>
          Orders
        </button>
      </div>
      <div class="bottombar__group">
        <button>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2a4 4 0 0 0-4 4v1H7a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-1V6a4 4 0 0 0-4-4z"/></svg>
          Plugins
        </button>
        <button>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 1.4 0l1.6-1.6a1 1 0 0 1 1.4 1.4l-1.6 1.6a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 1-1.4 1.4l-1.6-1.6a1 1 0 0 0-1.4 0"/><path d="m3 21 6.4-6.4"/></svg>
          Tools
        </button>
        <button>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
          <span class="label-full">Exit to Windows</span>
        </button>
        <button class="power-icon">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v9"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/></svg>
        </button>
      </div>
    </footer>

  </div>
  `,
};
