// Mentor POS — Login view (Vue)
import { apiPost } from '../api.js';
import { store } from '../store.js';
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .login-screen{
    background:var(--navy-950);
    display:flex;
    min-height:100vh;
    width:100%;
    overflow:hidden;
  }

  /* ---------- LEFT: replaceable hero image + schedule ---------- */
  .login-hero{
    position:relative;
    flex:1 1 58%;
    min-width:0;
    background:
      radial-gradient(circle at 20% 30%, rgba(219,242,252,0.35), transparent 45%),
      radial-gradient(circle at 75% 70%, rgba(253,110,136,0.20), transparent 40%),
      var(--navy-900);
    /* REPLACE-ME: swap this element's background-image for a real photo,
       e.g. background-image:url('assets/img/hero.jpg'); background-size:cover; background-position:center; */
    display:flex;
    align-items:flex-start;
    justify-content:flex-start;
  }
  .login-hero__art{
    position:absolute; inset:0;
    opacity:0.9;
  }
  .login-hero__caption{
    position:absolute;
    bottom:28px; left:32px;
    color:var(--line-dark);
    font-family:var(--font-mono);
    font-size:11px;
    letter-spacing:.08em;
    text-transform:uppercase;
    color:rgba(219,242,252,0.55);
  }

  .schedule-stack{
    position:relative;
    z-index:2;
    display:flex;
    flex-direction:column;
    gap:10px;
    padding:28px;
    max-width:340px;
  }
  .schedule-card{
    display:flex;
    background:rgba(7,45,89,0.72);
    backdrop-filter:blur(6px);
    border-radius:var(--radius-sm);
    overflow:hidden;
    box-shadow:var(--shadow-soft);
    border:1px solid var(--line-dark);
  }
  .schedule-card__bar{width:6px; flex:0 0 6px;}
  .schedule-card--reserve .schedule-card__bar{background:var(--gold-500);}
  .schedule-card--banquet .schedule-card__bar{background:var(--sage-500);}
  .schedule-card--warning{background:rgba(176,69,42,0.85);}
  .schedule-card--warning .schedule-card__bar{background:#fff;}
  .schedule-card__warning-msg{
    font-size:11px; font-weight:700; letter-spacing:.03em;
    text-transform:uppercase; color:#fff; margin-top:2px;
  }
  .schedule-card__body{padding:10px 14px; color:var(--cream-050);}
  .schedule-card__time{
    font-family:var(--font-mono);
    font-size:15px;
    font-weight:500;
    letter-spacing:.02em;
  }
  .schedule-card__meta{
    margin-top:2px;
    font-size:12.5px;
    color:rgba(219,242,252,0.72);
  }

  .power-btn{
    position:absolute;
    left:24px; bottom:24px;
    z-index:2;
    width:40px; height:40px;
    border-radius:50%;
    border:1px solid var(--line-dark);
    background:rgba(7,45,89,0.55);
    color:var(--cream-050);
    display:flex; align-items:center; justify-content:center;
    cursor:pointer;
  }
  .power-btn:hover{background:rgba(7,45,89,0.85);}

  /* ---------- RIGHT: sign-in panel ---------- */
  .login-panel{
    flex:1 1 42%;
    max-width:460px;
    min-width:320px;
    background:var(--cream-050);
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    padding:40px 32px;
    position:relative;
  }
  .brand{
    font-family:var(--font-display);
    font-weight:600;
    font-size:52px;
    letter-spacing:.14em;
    color:var(--sage-700);
    margin:0 0 6px 0;
  }
  .brand span{color:var(--gold-500);}
  .login-sub{
    color:var(--ink-600);
    font-size:14.5px;
    margin:0 0 28px 0;
    text-align:center;
  }

  .keypad-wrap{
    display:flex;
    align-items:flex-end;
    gap:18px;
  }
  .keypad{
    display:grid;
    grid-template-columns:repeat(3, 64px);
    gap:14px;
  }
  .key{
    width:64px; height:64px;
    border-radius:50%;
    border:1px solid var(--line);
    background:#fff;
    font-family:var(--font-mono);
    font-size:20px;
    color:var(--ink-900);
    cursor:pointer;
    transition:background .12s ease, transform .08s ease;
  }
  .key:hover{background:var(--cream-100);}
  .key:active{transform:scale(0.94); background:var(--sage-500); color:#fff;}
  .key--ghost{border:none; background:transparent; color:var(--ink-400);}
  .key--ghost:hover{background:var(--cream-100); color:var(--ink-900);}
  .key--clear{color:var(--ink-600);}

  .cart-btn{
    width:64px; height:64px;
    border-radius:50%;
    border:1px dashed var(--line);
    background:transparent;
    color:var(--ink-400);
    display:flex; align-items:center; justify-content:center;
    cursor:pointer;
    align-self:flex-start;
  }
  .cart-btn:hover{color:var(--sage-700); border-color:var(--sage-600);}

  .pin-dots{
    display:flex; gap:10px;
    height:14px;
    margin-bottom:22px;
  }
  .pin-dots i{
    width:10px; height:10px; border-radius:50%;
    border:1.5px solid var(--ink-400);
    display:block;
  }
  .pin-dots i.filled{background:var(--sage-600); border-color:var(--sage-600);}

  .login-btn{
    width:100%;
    max-width:230px;
    margin-top:22px;
    padding:14px 20px;
    border-radius:999px;
    border:none;
    background:var(--ink-400);
    color:var(--cream-050);
    font-family:var(--font-body);
    font-weight:600;
    font-size:14px;
    letter-spacing:.04em;
    text-transform:uppercase;
    cursor:not-allowed;
    opacity:.55;
    transition:background .15s ease, opacity .15s ease, transform .08s ease;
  }
  .login-btn.is-ready{
    background:var(--sage-600);
    cursor:pointer;
    opacity:1;
  }
  .login-btn.is-ready:hover{background:var(--sage-700);}
  .login-btn.is-ready:active{transform:scale(0.97);}

  .login-footer{
    position:absolute;
    bottom:22px; left:0; right:0;
    display:flex;
    justify-content:space-between;
    padding:0 32px;
    font-size:11.5px;
    color:var(--ink-400);
  }
  .lang-select{
    background:none; border:none;
    color:var(--ink-400);
    font-size:11.5px;
    font-family:inherit;
    cursor:pointer;
  }

  @media (max-width: 860px){
    .login-hero{display:none;}
    .login-panel{max-width:none; flex:1 1 100%;}
  }
  @media (max-width: 380px){
    .keypad{grid-template-columns:repeat(3, 56px);}
    .key,.cart-btn{width:56px; height:56px;}
    .brand{font-size:42px;}
  }

`;
const scopedStyle = useScopedStyle('login', CSS);

export default {
  name: 'LoginView',
  data() {
    return {
      pin: '',
      maxLen: 4,
      submitting: false,
      promptText: 'To sign in, enter your PIN or swipe your card',
      promptIsError: false,
    };
  },
  computed: {
    dots() {
      return Array.from({ length: this.maxLen }, (_, i) => i < this.pin.length);
    },
    isReady() {
      return this.pin.length === this.maxLen && !this.submitting;
    },
  },
  methods: {
    pressKey(key) {
      if (this.submitting) return;
      if (key === 'clear') this.pin = '';
      else if (key === 'back') this.pin = this.pin.slice(0, -1);
      else if (this.pin.length < this.maxLen) this.pin += key;
    },
    onKeydown(e) {
      if (this.submitting) return;
      if (/^[0-9]$/.test(e.key) && this.pin.length < this.maxLen) this.pin += e.key;
      else if (e.key === 'Backspace') this.pin = this.pin.slice(0, -1);
      else if (e.key === 'Enter' && this.isReady) this.submit();
    },
    showError(text) {
      this.promptText = text || 'Incorrect PIN — try again';
      this.promptIsError = true;
      this.pin = '';
      setTimeout(() => {
        this.promptText = 'To sign in, enter your PIN or swipe your card';
        this.promptIsError = false;
      }, 1600);
    },
    async submit() {
      if (!this.isReady) return;
      this.submitting = true;
      this.promptText = 'Checking PIN…';
      this.promptIsError = false;

      const data = await apiPost('/api/auth/login', { pin: this.pin });

      if (data.unreachable) {
        // No backend reachable — same fallback the static build used:
        // don't dead-end the demo, just continue as a generic staff member.
        store.setStaff({ id: 0, name: 'Kerry', role: 'manager' });
        this.$router.push('/menu');
        return;
      }

      if (data.ok) {
        store.setStaff(data.staff);
        this.$router.push('/menu');
      } else {
        this.submitting = false;
        this.showError(data.error);
      }
    },
  },
  mounted() {
    scopedStyle.mount();
    window.addEventListener('keydown', this.onKeydown);
  },
  beforeUnmount() {
    scopedStyle.unmount();
    window.removeEventListener('keydown', this.onKeydown);
  },
  template: `
  <div class="login-screen">
    <section class="login-hero" aria-hidden="true">
      <svg class="login-hero__art" viewBox="0 0 900 1000" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <defs>
          <linearGradient id="g1" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0" stop-color="#0A3A70"/>
            <stop offset="1" stop-color="#070D22"/>
          </linearGradient>
        </defs>
        <rect width="900" height="1000" fill="url(#g1)"/>
        <g opacity="0.9">
          <polygon points="120,860 460,860 380,940 40,940" fill="#DBF2FC"/>
          <polygon points="500,120 720,120 660,190 440,190" fill="#FD6E88" opacity="0.85"/>
        </g>
        <g fill="none" stroke="#DBF2FC" stroke-opacity="0.35" stroke-width="1.5">
          <circle cx="720" cy="300" r="120"/>
          <circle cx="720" cy="300" r="170"/>
          <circle cx="150" cy="520" r="60"/>
        </g>
      </svg>
      <div class="schedule-stack">
        <div class="schedule-card schedule-card--reserve">
          <div class="schedule-card__bar"></div>
          <div class="schedule-card__body">
            <div class="schedule-card__time">11:02 AM</div>
            <div class="schedule-card__meta">Reservation (2) · Dining Room 2</div>
          </div>
        </div>
        <div class="schedule-card schedule-card--banquet">
          <div class="schedule-card__bar"></div>
          <div class="schedule-card__body">
            <div class="schedule-card__time">4:00 PM</div>
            <div class="schedule-card__meta">Banquet (6) · Dining Room 4</div>
          </div>
        </div>
      </div>
      <button class="power-btn" title="Power" aria-label="Power options">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2v9"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/></svg>
      </button>
    </section>

    <section class="login-panel">
      <h1 class="brand">mentor</h1>
      <p class="login-sub" :style="{ color: promptIsError ? '#B0452E' : '' }">{{ promptText }}</p>

      <div class="pin-dots" aria-hidden="true">
        <i v-for="(filled, i) in dots" :key="i" :class="{ filled }"></i>
      </div>

      <div class="keypad-wrap">
        <button class="cart-btn" title="Card / cash drawer" aria-label="Use card reader">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="20" height="13" rx="2"/><path d="M2 10h20"/></svg>
        </button>

        <div class="keypad">
          <button class="key" v-for="n in [1,2,3,4,5,6,7,8,9]" :key="n" @click="pressKey(String(n))">{{ n }}</button>
          <button class="key key--ghost" @click="pressKey('back')" aria-label="Backspace">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 4H8l-7 8 7 8h13a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2Z"/><path d="M18 9l-6 6M12 9l6 6"/></svg>
          </button>
          <button class="key" @click="pressKey('0')">0</button>
          <button class="key key--ghost key--clear" @click="pressKey('clear')" aria-label="Clear">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>
      </div>

      <button class="login-btn" :class="{ 'is-ready': isReady }" :disabled="!isReady" @click="submit">Login</button>

      <footer class="login-footer">
        <select class="lang-select" aria-label="Language">
          <option>English</option>
          <option>Deutsch</option>
          <option>Español</option>
        </select>
        <span>License expires: 1/12/2026</span>
      </footer>
    </section>
  </div>
  `,
};
