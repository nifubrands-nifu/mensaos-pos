// Mentor POS — Customer Display view (Vue)
// PHP note: this should subscribe to the live order the register is
// building (same order_items rows Order Screen writes) rather than
// the self-playing demo sequence below.
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `
  /* Same architecture as the Kitchen Display: thin top strip, light
     cards floating on a dark navy canvas, IBM Plex Mono for numbers,
     the same sage/gold/red status language — just recomposed for a
     customer-facing take-out journey instead of a ticket board. */

  .app{
    background:var(--navy-800);display:flex; flex-direction:column; height:100vh;}

  .topstrip{
    display:flex; align-items:center; justify-content:space-between;
    background:var(--navy-950); color:rgba(219,242,252,0.6);
    padding:5px 16px; font-family:var(--font-mono); font-size:11px;
    flex:0 0 auto;
  }
  .topstrip__brand{color:var(--sage-500); font-weight:600; letter-spacing:.08em;}
  .topstrip__right{display:flex; align-items:center; gap:10px; color:var(--cream-050);}

  .stage{
    flex:1;
    display:flex; align-items:center; justify-content:center;
    padding:32px;
    position:relative;
    overflow:hidden;
  }
  .screen{
    width:100%; max-width:720px;
    display:none;
    flex-direction:column; align-items:center;
    animation:fadein .5s ease;
  }
  .screen.is-active{display:flex;}
  @keyframes fadein{from{opacity:0; transform:translateY(8px);} to{opacity:1; transform:translateY(0);}}

  /* ---------- WELCOME ---------- */
  .welcome-brand{
    font-family:var(--font-display); font-weight:700; font-size:64px;
    letter-spacing:.1em; color:var(--sage-500);
  }
  .welcome-tag{color:rgba(219,242,252,0.65); font-size:16px; margin-top:6px; letter-spacing:.02em;}
  .welcome-prompt{
    margin-top:48px; padding:14px 28px; border-radius:999px;
    background:rgba(219,242,252,0.12); border:1px solid rgba(219,242,252,0.3);
    color:var(--sage-500); font-weight:600; letter-spacing:.03em; font-size:14px;
  }

  /* ---------- ORDER BUILDING ---------- */
  .order-badge{
    display:flex; align-items:center; gap:10px;
    background:var(--gold-500); color:var(--navy-950);
    font-weight:700; letter-spacing:.06em; font-size:13px; text-transform:uppercase;
    padding:8px 18px; border-radius:999px; margin-bottom:18px;
  }
  .order-card{
    width:100%; background:#E4F1F8; border-radius:var(--radius-md);
    overflow:hidden; box-shadow:0 20px 50px rgba(0,0,0,0.35);
  }
  .order-card__head{
    background:var(--navy-900); color:#fff; padding:16px 24px;
    display:flex; align-items:center; justify-content:space-between;
  }
  .order-card__head .num{font-family:var(--font-mono); font-size:22px; font-weight:700;}
  .order-card__head .label{font-size:12px; color:rgba(219,242,252,0.6); text-transform:uppercase; letter-spacing:.05em;}
  .order-items{min-height:220px; max-height:320px; overflow-y:auto;}
  .order-item{
    display:flex; align-items:center; gap:14px; padding:12px 24px;
    border-bottom:1px solid rgba(0,0,0,0.06);
    animation:itemin .35s ease;
  }
  @keyframes itemin{from{opacity:0; transform:translateX(12px);} to{opacity:1; transform:translateX(0);}}
  .order-item__qty{
    width:26px; height:26px; border-radius:6px; background:var(--sage-600); color:#fff;
    display:flex; align-items:center; justify-content:center; font-weight:700; font-size:13px; flex:0 0 auto;
  }
  .order-item__name{flex:1; font-size:16px; color:#22242e; font-weight:500;}
  .order-item__price{font-family:var(--font-mono); font-size:15px; color:#22242e; font-weight:600;}
  .order-empty{padding:60px 24px; text-align:center; color:#9aa0ab; font-size:14px;}

  .order-card__totals{background:var(--navy-950); color:#fff; padding:16px 24px;}
  .totals-line{display:flex; justify-content:space-between; font-size:13px; color:rgba(219,242,252,0.65); margin-bottom:4px;}
  .totals-grand{display:flex; justify-content:space-between; align-items:baseline; margin-top:8px; padding-top:10px; border-top:1px solid rgba(219,242,252,0.15);}
  .totals-grand .label{font-size:13px; text-transform:uppercase; letter-spacing:.05em; color:rgba(219,242,252,0.65);}
  .totals-grand .value{font-family:var(--font-mono); font-size:32px; font-weight:700; color:var(--sage-500);}

  /* ---------- THANK YOU + PROGRESS ---------- */
  .thankyou-title{font-family:var(--font-display); font-weight:700; font-size:34px; color:#fff;}
  .thankyou-sub{color:rgba(219,242,252,0.65); font-size:15px; margin-top:6px;}
  .pickup-number{
    margin-top:22px; background:#E4F1F8; border-radius:var(--radius-md);
    padding:18px 40px; text-align:center; box-shadow:0 16px 40px rgba(0,0,0,0.3);
  }
  .pickup-number .label{font-size:11.5px; letter-spacing:.08em; text-transform:uppercase; color:#6b6f7a;}
  .pickup-number .num{font-family:var(--font-mono); font-size:48px; font-weight:700; color:#22242e;}

  .stepper{display:flex; align-items:center; gap:0; margin-top:40px; width:100%; max-width:520px;}
  .step{flex:1; display:flex; flex-direction:column; align-items:center; position:relative;}
  .step__dot{
    width:34px; height:34px; border-radius:50%; background:var(--navy-900);
    border:2px solid rgba(219,242,252,0.2); color:rgba(219,242,252,0.4);
    display:flex; align-items:center; justify-content:center; font-weight:700; z-index:1;
  }
  .step__label{margin-top:10px; font-size:12px; color:rgba(219,242,252,0.5); text-align:center; letter-spacing:.02em;}
  .step__line{position:absolute; top:17px; left:50%; width:100%; height:2px; background:rgba(219,242,252,0.15); z-index:0;}
  .step:last-child .step__line{display:none;}
  .step.is-done .step__dot{background:var(--sage-600); border-color:var(--sage-600); color:#fff;}
  .step.is-done .step__label{color:var(--sage-500);}
  .step.is-done .step__line{background:var(--sage-600);}
  .step.is-active .step__dot{background:var(--gold-500); border-color:var(--gold-500); color:var(--navy-950);}
  .step.is-active .step__label{color:var(--gold-500); font-weight:600;}

  .footer-tag{
    position:absolute; bottom:14px; left:0; right:0; text-align:center;
    color:rgba(219,242,252,0.25); font-size:11px; letter-spacing:.04em;
  }

  /* Discreet staff-only preview control — not meant to be prominent
     on an actual customer-facing monitor. */
  .staff-dots{position:absolute; top:10px; right:14px; display:flex; gap:6px;}
  .staff-dots button{
    width:8px; height:8px; border-radius:50%; border:none; background:rgba(219,242,252,0.15); cursor:pointer;
  }
  .staff-dots button.is-active{background:var(--sage-500);}

  @media (max-width: 640px){
    .welcome-brand{font-size:44px;}
    .stepper{max-width:100%;}
    .step__label{font-size:10.5px;}
  }

`;
const scopedStyle = useScopedStyle('customer-display', CSS);

const DEMO_ITEMS = [
  { qty: 1, name: 'Margherita Pizza', price: 11.00 },
  { qty: 2, name: 'Craft Ale', price: 4.00 },
  { qty: 1, name: 'Coleslaw', price: 2.00 },
  { qty: 1, name: 'Lemon Cake', price: 6.00 },
];
const TAX_RATE = 0.08;
const ORDER_NUM = '#482';
const PICKUP_NUM = '482';

export default {
  name: 'CustomerDisplayView',
  data() {
    return {
      clock: '--:--',
      clockTimer: null,
      sequenceTimers: [],
      activeScreen: 'welcome', // 'welcome' | 'building' | 'progress'
      visibleItems: [],
      stepIndex: 0, // for the progress stepper: 0=received,1=preparing,2=ready
      ORDER_NUM,
      PICKUP_NUM,
    };
  },
  computed: {
    subtotal() {
      return this.visibleItems.reduce((s, i) => s + i.qty * i.price, 0);
    },
    tax() { return this.subtotal * TAX_RATE; },
    total() { return this.subtotal + this.tax; },
    fullTotal() {
      const sub = DEMO_ITEMS.reduce((s, i) => s + i.qty * i.price, 0);
      return sub * (1 + TAX_RATE);
    },
  },
  methods: {
    money(n) { return `€ ${n.toFixed(2)}`; },
    clearTimers() {
      this.sequenceTimers.forEach(t => clearTimeout(t));
      this.sequenceTimers = [];
    },
    after(ms, fn) { this.sequenceTimers.push(setTimeout(fn, ms)); },
    runBuildingScreen() {
      this.visibleItems = [];
      DEMO_ITEMS.forEach((item, i) => {
        this.after(700 * (i + 1), () => {
          this.visibleItems.push(item);
        });
      });
    },
    runProgressScreen() {
      this.stepIndex = 0;
      this.after(1800, () => { this.stepIndex = 1; });
      this.after(5200, () => { this.stepIndex = 2; });
    },
    playSequence() {
      this.clearTimers();
      this.activeScreen = 'welcome';
      this.after(4000, () => {
        this.activeScreen = 'building';
        this.runBuildingScreen();
      });
      this.after(4000 + 700 * DEMO_ITEMS.length + 2200, () => {
        this.activeScreen = 'progress';
        this.runProgressScreen();
      });
      this.after(4000 + 700 * DEMO_ITEMS.length + 2200 + 9000, this.playSequence);
    },
    previewScreen(name) {
      this.clearTimers();
      this.activeScreen = name;
      if (name === 'building') this.runBuildingScreen();
      if (name === 'progress') this.runProgressScreen();
    },
  },
  mounted() {
    scopedStyle.mount();
    const tick = () => { this.clock = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); };
    tick();
    this.clockTimer = setInterval(tick, 15000);
    this.playSequence();
  },
  beforeUnmount() {
    scopedStyle.unmount();
    clearInterval(this.clockTimer);
    this.clearTimers();
  },
  template: `
  <div class="app">
    <div class="topstrip">
      <span class="topstrip__brand">mentor</span>
      <div class="topstrip__right"><span>{{ clock }}</span></div>
    </div>

    <main class="stage">
      <div class="staff-dots">
        <button v-for="s in ['welcome','building','progress']" :key="s"
                :class="{ 'is-active': activeScreen === s }" :title="'Preview: ' + s"
                @click="previewScreen(s)"></button>
      </div>

      <section class="screen" :class="{ 'is-active': activeScreen === 'welcome' }">
        <div class="welcome-brand">mentor</div>
        <div class="welcome-tag">Fresh. Fast. Made to order.</div>
        <div class="welcome-prompt">Place your take-out order at the counter</div>
      </section>

      <section class="screen" :class="{ 'is-active': activeScreen === 'building' }">
        <div class="order-badge">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2 4 6v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6l-2-4"/><path d="M4 6h16"/></svg>
          Take Out Order
        </div>
        <div class="order-card">
          <div class="order-card__head">
            <span class="num">{{ ORDER_NUM }}</span>
            <span class="label">Ringing up your order…</span>
          </div>
          <div class="order-items">
            <div v-if="!visibleItems.length" class="order-empty">Your items will appear here as they're rung up.</div>
            <div v-for="(item, i) in visibleItems" :key="i" class="order-item">
              <span class="order-item__qty">{{ item.qty }}</span>
              <span class="order-item__name">{{ item.name }}</span>
              <span class="order-item__price">{{ money(item.qty * item.price) }}</span>
            </div>
          </div>
          <div class="order-card__totals">
            <div class="totals-line"><span>Subtotal</span><span>{{ money(subtotal) }}</span></div>
            <div class="totals-line"><span>Tax (8%)</span><span>{{ money(tax) }}</span></div>
            <div class="totals-grand">
              <span class="label">Total Due</span>
              <span class="value">{{ money(total) }}</span>
            </div>
          </div>
        </div>
      </section>

      <section class="screen" :class="{ 'is-active': activeScreen === 'progress' }">
        <div class="thankyou-title">Thank you!</div>
        <div class="thankyou-sub">Paid {{ money(fullTotal) }} — we'll call your number when it's ready.</div>
        <div class="pickup-number">
          <div class="label">Your Pickup Number</div>
          <div class="num">{{ PICKUP_NUM }}</div>
        </div>
        <div class="stepper">
          <div class="step" :class="{ 'is-done': stepIndex > 0, 'is-active': stepIndex === 0 }">
            <div class="step__line"></div><div class="step__dot">1</div><div class="step__label">Order<br>Received</div>
          </div>
          <div class="step" :class="{ 'is-done': stepIndex > 1, 'is-active': stepIndex === 1 }">
            <div class="step__line"></div><div class="step__dot">2</div><div class="step__label">Preparing</div>
          </div>
          <div class="step" :class="{ 'is-done': stepIndex > 2, 'is-active': stepIndex === 2 }">
            <div class="step__line"></div><div class="step__dot">3</div><div class="step__label">Ready for<br>Pickup</div>
          </div>
        </div>
      </section>
    </main>

    <div class="footer-tag">Mentor POS · Customer Display</div>
  </div>
  `,
};
