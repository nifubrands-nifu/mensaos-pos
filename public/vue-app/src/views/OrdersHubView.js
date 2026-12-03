// Mentor POS — Orders hub view (Vue)
import { apiPost } from '../api.js';
import { store } from '../store.js';
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .app{
    background:var(--cream-100);
    display:flex;
    flex-direction:column;
    min-height:100vh;
  }

  /* ---------- TOP BAR (identical to menu) ---------- */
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

  /* ---------- ORDER TYPE PICKER ---------- */
  .order-select{
    flex:1;
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    gap:28px;
    padding:32px;
  }
  .order-select__title{
    font-family:var(--font-display);
    font-weight:600;
    font-size:22px;
    color:var(--navy-900);
    margin:0;
    text-align:center;
  }
  .order-select__sub{
    margin:-18px 0 6px;
    color:var(--ink-600);
    font-size:14px;
    text-align:center;
  }
  .order-types{
    display:flex;
    gap:24px;
    flex-wrap:wrap;
    justify-content:center;
  }
  .order-tile{
    width:260px;
    min-height:260px;
    background:#fff;
    border:1px solid var(--line);
    border-radius:var(--radius-lg);
    box-shadow:var(--shadow-tile);
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    gap:20px;
    padding:32px 24px;
    cursor:pointer;
    transition:transform .12s ease, box-shadow .12s ease, border-color .12s ease;
  }
  .order-tile:hover{
    transform:translateY(-4px);
    box-shadow:0 14px 30px rgba(7,13,34,0.14);
    border-color:var(--sage-500);
  }
  .order-tile:active{transform:translateY(-1px);}
  .order-tile__icon{
    width:96px; height:96px;
    border-radius:50%;
    background:var(--navy-900);
    color:var(--gold-500);
    display:flex; align-items:center; justify-content:center;
  }
  .order-tile--accent .order-tile__icon{
    background:var(--sage-500);
    color:var(--navy-950);
  }
  .order-tile__label{
    font-weight:600;
    font-size:16px;
    letter-spacing:.03em;
    text-transform:uppercase;
    color:var(--navy-900);
    text-align:center;
  }
  .order-tile__hint{
    margin-top:-12px;
    font-size:12.5px;
    color:var(--ink-600);
    text-align:center;
  }

  /* ---------- BOTTOM BAR (identical to menu) ---------- */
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
  @media (max-width: 900px){
    .order-tile{width:220px; min-height:220px;}
    .order-tile__icon{width:80px; height:80px;}
  }
  @media (max-width: 640px){
    .order-types{flex-direction:column; align-items:center; gap:16px;}
    .order-tile{width:100%; max-width:320px; min-height:190px;}
    .bottombar__group{gap:12px;}
    .bottombar span.label-full{display:none;}
  }

`;
const scopedStyle = useScopedStyle('orders-hub', CSS);

export default {
  name: 'OrdersHubView',
  data() {
    return { clock: '--:--', clockTimer: null };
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
    go(path) { this.$router.push(path); },
  },
  mounted() {
    scopedStyle.mount();
    this.tick();
    this.clockTimer = setInterval(this.tick, 15000);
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

    <main class="order-select">
      <h1 class="order-select__title">Start an order</h1>
      <p class="order-select__sub">Choose how this order will be served</p>

      <div class="order-types">
        <button class="order-tile" @click="go('/order-screen')">
          <span class="order-tile__icon">
            <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2 3 14h7l-1 8 10-12h-7l1-8Z"/></svg>
          </span>
          <span class="order-tile__label">Quick Service</span>
          <span class="order-tile__hint">Fast counter order, no table</span>
        </button>

        <button class="order-tile order-tile--accent" @click="go('/dine-in')">
          <span class="order-tile__icon">
            <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 2v7a4 4 0 0 0 4 4v9"/><path d="M7 2v7"/><path d="M11 2v7"/><path d="M21 2c-1.5 1-3 3-3 7 0 2 1 3 2 3.5V22"/></svg>
          </span>
          <span class="order-tile__label">Dine-in</span>
          <span class="order-tile__hint">Seat guests at a table</span>
        </button>

        <button class="order-tile" @click="go('/take-out-new')">
          <span class="order-tile__icon">
            <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2 4 6v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6l-2-4"/><path d="M4 6h16"/><path d="M9 10a3 3 0 0 0 6 0"/></svg>
          </span>
          <span class="order-tile__label">Take Out</span>
          <span class="order-tile__hint">Guest picks up the order</span>
        </button>
      </div>
    </main>

    <footer class="bottombar">
      <div class="bottombar__group">
        <button @click="go('/menu')">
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
