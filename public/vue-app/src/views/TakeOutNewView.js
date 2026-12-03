// Mentor POS — New Take Out Order view (Vue)
// PHP note: on submit this should POST to api/tabs/create with
// { order_type: 'takeout', tab_name: customer, phone }, mirroring
// how tabs/dine-in already open real order rows, then route using
// the real order_id instead of the random demo number below.
import { store } from '../store.js';
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .app{
    background:var(--navy-950);display:flex; flex-direction:column; height:100vh;}

  .topbar{
    display:flex; align-items:center; justify-content:space-between;
    background:var(--navy-950); color:var(--cream-050);
    padding:8px 18px; font-family:var(--font-mono); font-size:12px; flex:0 0 auto;
  }
  .topbar__brand{font-family:var(--font-display); font-weight:600; letter-spacing:.12em; color:var(--sage-500); font-size:15px;}
  .icon-btn{background:none; border:none; color:var(--cream-050); cursor:pointer; display:flex; align-items:center;}
  .icon-btn:hover{color:var(--sage-500);}

  .stage{
    flex:1; display:flex; align-items:center; justify-content:center; padding:24px;
    background:
      radial-gradient(circle at 20% 20%, rgba(219,242,252,0.06), transparent 45%),
      var(--navy-800);
  }

  .form-card{
    width:100%; max-width:460px;
    background:var(--cream-050);
    border-radius:var(--radius-lg);
    box-shadow:0 24px 60px rgba(0,0,0,0.4);
    overflow:hidden;
  }
  .form-card__head{
    padding:26px 30px 6px;
    text-align:center;
  }
  .form-card__icon{
    width:56px; height:56px; border-radius:50%;
    background:var(--sage-500); color:var(--navy-950);
    display:flex; align-items:center; justify-content:center;
    margin:0 auto 14px;
  }
  .form-card__title{font-family:var(--font-display); font-weight:600; font-size:22px; color:var(--navy-950);}
  .form-card__sub{color:var(--ink-600); font-size:13.5px; margin-top:4px;}

  .form-card__body{padding:22px 30px 6px;}
  .field{margin-bottom:18px;}
  .field label{
    display:block; font-size:11.5px; font-weight:600; letter-spacing:.05em; text-transform:uppercase;
    color:var(--ink-600); margin-bottom:6px;
  }
  .field input{
    width:100%; padding:13px 14px; border-radius:10px;
    border:1.5px solid var(--line); background:#fff; color:var(--navy-950);
    font-size:16px; font-family:inherit;
  }
  .field input:focus{outline:none; border-color:var(--sage-500);}
  .field-error{color:#B0452E; font-size:12px; margin-top:5px; display:none;}
  .field.has-error input{border-color:#C1443A;}
  .field.has-error .field-error{display:block;}

  .form-card__footer{
    display:flex; flex-direction:column; gap:10px;
    padding:20px 30px 28px;
  }
  .btn-primary{
    background:var(--sage-600); color:#fff; border:none; border-radius:10px;
    padding:15px; font-size:15px; font-weight:700; letter-spacing:.02em; cursor:pointer;
  }
  .btn-primary:hover{background:var(--sage-700);}
  .btn-secondary{
    background:none; border:none; color:var(--ink-600); font-size:13.5px; cursor:pointer; padding:6px;
  }
  .btn-secondary:hover{color:var(--navy-950);}

`;
const scopedStyle = useScopedStyle('take-out-new', CSS);

export default {
  name: 'TakeOutNewView',
  data() {
    return {
      customerName: '',
      customerPhone: '',
      nameError: false,
      phoneError: false,
    };
  },
  methods: {
    go(path) { this.$router.push(path); },
    clearError(field) {
      if (field === 'name') this.nameError = false;
      else this.phoneError = false;
    },
    submit() {
      this.nameError = !this.customerName.trim();
      this.phoneError = !this.customerPhone.trim();
      if (this.nameError || this.phoneError) return;

      const orderNum = Math.floor(400 + Math.random() * 200);
      this.go(`/order-screen?type=takeout&customer=${encodeURIComponent(this.customerName.trim())}&phone=${encodeURIComponent(this.customerPhone.trim())}&order=${orderNum}`);
    },
  },
  mounted() {
    scopedStyle.mount();
    this.$nextTick(() => this.$refs.nameInput && this.$refs.nameInput.focus());
  },
  beforeUnmount() {
    scopedStyle.unmount();
  },
  template: `
  <div class="app">
    <header class="topbar">
      <span class="topbar__brand">mentor</span>
      <button class="icon-btn" title="Lock" aria-label="Lock" @click="go('/')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
      </button>
    </header>

    <main class="stage">
      <form class="form-card" @submit.prevent="submit">
        <div class="form-card__head">
          <div class="form-card__icon">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2 4 6v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6l-2-4"/><path d="M4 6h16"/><path d="M9 10a3 3 0 0 0 6 0"/></svg>
          </div>
          <div class="form-card__title">New Take Out Order</div>
          <div class="form-card__sub">This opens a named order — just like a bar tab — under the customer's name.</div>
        </div>

        <div class="form-card__body">
          <div class="field" :class="{ 'has-error': nameError }">
            <label for="customerName">Customer name</label>
            <input id="customerName" ref="nameInput" v-model="customerName" @input="clearError('name')" placeholder="e.g. Jamie Rivera" autocomplete="off">
            <div class="field-error">Customer name is required.</div>
          </div>
          <div class="field" :class="{ 'has-error': phoneError }">
            <label for="customerPhone">Phone number</label>
            <input id="customerPhone" v-model="customerPhone" @input="clearError('phone')" placeholder="e.g. +1 415 555 0100" autocomplete="off" inputmode="tel">
            <div class="field-error">Phone number is required.</div>
          </div>
        </div>

        <div class="form-card__footer">
          <button type="submit" class="btn-primary">Start Order</button>
          <button type="button" class="btn-secondary" @click="go('/orders')">Cancel</button>
        </div>
      </form>
    </main>
  </div>
  `,
};
