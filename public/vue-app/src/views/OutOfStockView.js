// Mentor POS — Out of Stock List view (Vue)
import { store } from '../store.js';
import { apiPost } from '../api.js';
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .app{
    background:var(--navy-800);display:flex; flex-direction:column; height:100vh;}

  /* ---------- APP TOPBAR (shared) ---------- */
  .topbar{
    display:flex; align-items:center; justify-content:space-between;
    background:var(--navy-950); color:var(--cream-050);
    padding:8px 18px; font-family:var(--font-mono); font-size:12px;
    letter-spacing:.03em; flex:0 0 auto;
  }
  .topbar__brand{font-family:var(--font-display); font-weight:600; letter-spacing:.12em; color:var(--sage-500); font-size:15px;}
  .topbar__meta{display:flex; align-items:center; gap:16px;}
  .icon-btn{background:none; border:none; color:var(--cream-050); cursor:pointer; display:flex; align-items:center;}
  .icon-btn:hover{color:var(--sage-500);}

  /* ---------- PAGE HEADER ---------- */
  .page-head{
    background:#fff; border-bottom:1px solid var(--line);
    padding:14px 20px; flex:0 0 auto;
  }
  .page-head h1{margin:0; font-size:19px; color:var(--navy-950); font-weight:700;}
  .page-head p{margin:4px 0 0; font-size:13px; color:var(--ink-600);}

  /* ---------- MAIN 2-COLUMN LAYOUT ---------- */
  .oos-main{flex:1; display:grid; grid-template-columns:1.6fr 1fr; min-height:0;}

  /* LEFT: out-of-stock table */
  .oos-table-wrap{background:#fff; overflow-y:auto; border-right:1px solid var(--line);}
  .oos-table{width:100%; border-collapse:collapse;}
  .oos-table thead th{
    position:sticky; top:0;
    background:var(--steel-700); color:#fff;
    font-weight:600; font-size:13px; text-align:left;
    padding:12px 16px; border-right:1px solid rgba(219,242,252,0.12);
  }
  .oos-table thead th.clear-col{background:var(--navy-900); text-align:center; cursor:pointer;}
  .oos-table tbody td{padding:11px 16px; border-bottom:1px solid var(--line); font-size:14px; color:var(--ink-900);}
  .oos-table tbody tr:hover{background:var(--cream-100);}
  .oos-table td.balance-cell{color:var(--ink-600);}
  .oos-table td.delete-cell{text-align:center;}
  .delete-btn{
    border:1px solid var(--line); background:#fff; color:var(--ink-900);
    font-size:12.5px; padding:5px 14px; border-radius:6px; cursor:pointer;
  }
  .delete-btn:hover{background:#F3DEDA; border-color:#e0b6ac; color:#B0452E;}
  .empty-row td{text-align:center; color:var(--ink-400); padding:40px 16px;}

  /* RIGHT: classifier */
  .classifier{background:var(--navy-800); overflow-y:auto; display:flex; flex-direction:column;}
  .classifier__toolbar{
    display:flex; align-items:center; gap:14px;
    padding:10px 16px; background:var(--navy-900);
    color:var(--cream-050);
  }
  .classifier__toolbar button{background:none; border:none; color:var(--cream-050); cursor:pointer; display:flex; align-items:center;}
  .classifier__toolbar button:hover{color:var(--sage-500);}
  .classifier__toolbar .spacer{flex:1;}

  .cat-row{
    padding:18px 20px; color:#fff; font-weight:700; font-size:15px;
    cursor:pointer; border-bottom:1px solid rgba(0,0,0,0.15);
  }
  .cat-row:hover{filter:brightness(1.08);}
  .cat-row.is-light{color:var(--navy-950);}

  .item-grid{
    display:grid; grid-template-columns:repeat(2, 1fr); gap:10px; padding:14px;
  }
  .item-tile{
    background:#fff; border:1px solid var(--line); border-radius:var(--radius-sm);
    padding:14px 12px; font-size:14px; font-weight:500; color:var(--navy-950);
    cursor:pointer; text-align:center;
  }
  .item-tile:hover{background:var(--cream-100); border-color:var(--sage-500);}
  .item-tile.is-listed{border-color:var(--gold-500); background:#FBF3DE;}
  .back-to-cats{
    margin:12px 14px 0; display:flex; align-items:center; gap:6px;
    background:none; border:none; color:var(--cream-050); cursor:pointer; font-size:13px;
  }
  .back-to-cats:hover{color:var(--sage-500);}

  /* ---------- BOTTOM BAR ---------- */
  .bottombar{
    display:flex; align-items:center; justify-content:space-between;
    background:var(--navy-950); color:var(--cream-050); padding:10px 16px; flex:0 0 auto;
  }
  .bottombar button{
    background:none; border:none; color:var(--cream-050);
    display:flex; flex-direction:column; align-items:center; gap:3px;
    font-size:10.5px; font-weight:600; letter-spacing:.04em; text-transform:uppercase; cursor:pointer; opacity:.85;
  }
  .bottombar button:hover{opacity:1;}
  .bottombar button.primary{color:var(--sage-500); opacity:1;}

  /* ---------- BALANCE MODAL ---------- */
  .oos-overlay{
    position:fixed; inset:0; background:rgba(0,0,0,0.55);
    display:none; align-items:center; justify-content:center; z-index:60; padding:16px;
  }
  .oos-overlay.is-open{display:flex;}
  .oos-modal{
    background:var(--navy-800); color:var(--cream-050);
    width:100%; max-width:640px; border-radius:var(--radius-md); overflow:hidden;
    box-shadow:0 24px 60px rgba(0,0,0,0.5);
  }
  .oos-modal__body{padding:22px 26px;}
  .oos-modal__title{text-align:center; font-size:17px; font-weight:600;}
  .oos-modal__item{text-align:center; color:var(--gold-500); font-weight:700; margin-top:10px; font-size:15px;}
  .oos-modal__hint{text-align:center; color:rgba(219,242,252,0.75); font-size:13px; margin-top:8px; max-width:440px; margin-left:auto; margin-right:auto;}

  .oos-modal__controls{display:flex; gap:14px; margin-top:20px;}
  .oos-keypad-col{flex:1;}
  .oos-display{
    background:rgba(219,242,252,0.08); color:#fff; text-align:right;
    padding:14px 16px; font-family:var(--font-mono); font-size:24px; font-weight:700;
    border-radius:8px 8px 0 0;
  }
  .oos-keypad{display:grid; grid-template-columns:repeat(3, 1fr); gap:1px; background:rgba(219,242,252,0.1);}
  .oos-key{
    background:#fff; border:none; padding:16px 0; font-size:19px; color:var(--navy-950); cursor:pointer;
  }
  .oos-key:hover{background:var(--cream-100);}
  .oos-key:active{background:var(--sage-500); color:#fff;}

  .oos-action-col{flex:0 0 200px; display:flex; flex-direction:column; gap:1px;}
  .oos-action{
    flex:1; border:none; cursor:pointer; padding:16px 12px; font-size:13.5px; font-weight:600; text-align:center;
  }
  .oos-action--stock{background:#fff; color:var(--navy-950);}
  .oos-action--stock:hover{background:var(--cream-100);}
  .oos-action--clear{background:var(--ink-400); color:#fff;}
  .oos-action--clear:hover{background:var(--ink-600);}

  .oos-modal__footer{
    display:flex; border-top:1px solid rgba(219,242,252,0.1);
  }
  .oos-modal__footer button{
    flex:1; background:none; border:none; color:var(--cream-050); font-weight:700; padding:14px; cursor:pointer; font-size:14px;
  }
  .oos-modal__footer button:hover{color:var(--sage-500);}
  .oos-modal__footer .cancel-btn:hover{color:#C1443A;}

  @media (max-width: 900px){
    .oos-main{grid-template-columns:1fr;}
    .classifier{max-height:50vh;}
    .oos-modal__controls{flex-direction:column;}
    .oos-action-col{flex-direction:row;}
  }

`;
const scopedStyle = useScopedStyle('out-of-stock', CSS);

// Category color tags are functional classification aids, not brand
// color — kept vivid on purpose so items are easy to spot at a
// glance in a busy kitchen.
const CLASSIFIER = [
  { name: 'Box Meals', color: '#E03C3C', light: false, items: ['Big Daddy', 'Family Box', 'Lunch Box'] },
  { name: 'Desserts',  color: '#5B2A86', light: false, items: ['Lemon Cake', 'Tiramisu', 'Gingerbread', 'with chocolate', 'with honey', 'with strawberry jam'] },
  { name: 'Drinks',    color: '#1FBE8C', light: false, items: ['Craft Ale', 'Berry Wine', 'Barley Coffee'] },
  { name: 'Pizza',     color: '#1E2FBE', light: false, items: ['Margherita', 'Pepperoni', 'BBQ Pizza', 'Four-Cheese Pizza'] },
  { name: 'Roll',      color: '#00E5FF', light: false, items: ['Philadelphia Roll', 'California Roll'] },
  { name: 'Salads',    color: '#00D14A', light: false, items: ['Coleslaw', 'Greek Salad', 'Caesar Salad'] },
  { name: 'Buffet',    color: '#F2F1EA', light: true,  items: ['Grilled Potatoes', 'Set Meal', 'Cheese', 'Pancakes'] },
];

export default {
  name: 'OutOfStockView',
  data() {
    return {
      OOS_LIST: [
        { name: 'Big Daddy',           paid: 'Lily', time: '12/1/2016 1:33 PM', balance: null },
        { name: 'Cheese',              paid: 'Lily', time: '12/1/2016 1:47 PM', balance: null },
        { name: 'Pancakes',            paid: 'Lily', time: '12/1/2016 1:47 PM', balance: null },
        { name: 'with chocolate',      paid: 'Lily', time: '12/1/2016 1:47 PM', balance: null },
        { name: 'with honey',          paid: 'Lily', time: '12/1/2016 1:47 PM', balance: null },
        { name: 'with strawberry jam', paid: 'Lily', time: '12/1/2016 1:47 PM', balance: null },
      ],
      activeCatIdx: null, // null = showing top-level categories
      modalOpen: false,
      activeItem: null,
      entryValue: '',
      CLASSIFIER,
    };
  },
  computed: {
    currentStaff() {
      return store.staff ? store.staff.name : 'Lily';
    },
    displayValue() {
      return this.entryValue === '' ? '0' : this.entryValue;
    },
  },
  methods: {
    go(path) { this.$router.push(path); },
    findEntry(name) {
      return this.OOS_LIST.find(o => o.name === name);
    },
    nowStamp() {
      const d = new Date();
      return d.toLocaleDateString('en-US') + ' ' + d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    },
    removeRow(name) {
      this.OOS_LIST = this.OOS_LIST.filter(o => o.name !== name);
    },
    clearAll() {
      if (!this.OOS_LIST.length) return;
      if (window.confirm('Clear the entire out of stock list?')) this.OOS_LIST = [];
    },
    openCategory(idx) { this.activeCatIdx = idx; },
    backToCategories() { this.activeCatIdx = null; },
    openBalanceModal(name) {
      this.activeItem = name;
      const existing = this.findEntry(name);
      this.entryValue = existing && existing.balance != null ? String(existing.balance) : '';
      this.modalOpen = true;
    },
    closeModal() {
      this.modalOpen = false;
      this.activeItem = null;
    },
    pressKey(key) {
      if (key === 'back') this.entryValue = this.entryValue.slice(0, -1);
      else if (key === '.' && this.entryValue.includes('.')) { /* ignore duplicate */ }
      else if (this.entryValue.length < 7) this.entryValue += key;
    },
    confirmOk() {
      if (!this.activeItem) return this.closeModal();
      const num = parseFloat(this.entryValue);
      if (!isNaN(num)) this.upsertEntry(this.activeItem, num);
      this.closeModal();
    },
    markOut() {
      if (!this.activeItem) return;
      this.upsertEntry(this.activeItem, null); // null balance = fully out of stock
      this.closeModal();
    },
    clearItem() {
      if (!this.activeItem) return;
      this.removeRow(this.activeItem);
      this.closeModal();
    },
    printPage() { window.print(); },
    upsertEntry(name, balance) {
      const existing = this.findEntry(name);
      if (existing) {
        existing.balance = balance;
        existing.paid = this.currentStaff;
        existing.time = this.nowStamp();
      } else {
        this.OOS_LIST.push({ name, paid: this.currentStaff, time: this.nowStamp(), balance });
      }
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

    <header class="topbar">
      <span class="topbar__brand">mentor</span>
      <div class="topbar__meta">
        <button class="icon-btn" title="Menu" aria-label="Menu" @click="go('/menu')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <button class="icon-btn" title="Lock" aria-label="Lock" @click="go('/')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        </button>
      </div>
    </header>

    <div class="page-head">
      <h1>Edit out of stock list</h1>
      <p>Select an item in the classifier to add it to the out of stock list.</p>
    </div>

    <main class="oos-main">
      <div class="oos-table-wrap">
        <table class="oos-table">
          <thead>
            <tr>
              <th>Name</th><th>Paid</th><th>Deposit time</th><th>Balance</th>
              <th class="clear-col" @click="clearAll">Clear out of stock list</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!OOS_LIST.length" class="empty-row"><td colspan="5">No items currently out of stock.</td></tr>
            <tr v-for="entry in OOS_LIST" :key="entry.name">
              <td>{{ entry.name }}</td>
              <td>{{ entry.paid }}</td>
              <td>{{ entry.time }}</td>
              <td class="balance-cell">{{ entry.balance != null ? entry.balance : 'Out of stock list' }}</td>
              <td class="delete-cell"><button class="delete-btn" @click="removeRow(entry.name)">Delete</button></td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="classifier">
        <div class="classifier__toolbar">
          <button title="Back" @click="backToCategories" :style="{ visibility: activeCatIdx === null ? 'hidden' : 'visible' }">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
          </button>
          <div class="spacer"></div>
          <button title="Search"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg></button>
          <button title="Home"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9.5 12 3l9 6.5V21H3Z"/></svg></button>
        </div>

        <div v-if="activeCatIdx === null">
          <div v-for="(cat, idx) in CLASSIFIER" :key="cat.name"
               class="cat-row" :class="{ 'is-light': cat.light }" :style="{ background: cat.color }"
               @click="openCategory(idx)">
            {{ cat.name }}
          </div>
        </div>
        <div v-else class="item-grid">
          <button v-for="name in CLASSIFIER[activeCatIdx].items" :key="name"
                  class="item-tile" :class="{ 'is-listed': !!findEntry(name) }"
                  @click="openBalanceModal(name)">
            {{ name }}
          </button>
        </div>
      </div>
    </main>

    <footer class="bottombar">
      <button @click="go('/menu')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
        Back
      </button>
      <button class="primary" @click="printPage">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
        Print
      </button>
    </footer>

    <div class="oos-overlay" :class="{ 'is-open': modalOpen }" @click.self="closeModal">
      <div class="oos-modal" v-if="activeItem">
        <div class="oos-modal__body">
          <div class="oos-modal__title">Out of stock list / Balance</div>
          <div class="oos-modal__item">Item: {{ activeItem }}</div>
          <div class="oos-modal__hint">Please specify remaining item quantity, or add it to the out of stock list.</div>

          <div class="oos-modal__controls">
            <div class="oos-keypad-col">
              <div class="oos-display">{{ displayValue }}</div>
              <div class="oos-keypad">
                <button class="oos-key" v-for="n in [1,2,3,4,5,6,7,8,9]" :key="n" @click="pressKey(String(n))">{{ n }}</button>
                <button class="oos-key" @click="pressKey('.')">.</button>
                <button class="oos-key" @click="pressKey('0')">0</button>
                <button class="oos-key" @click="pressKey('back')">×</button>
              </div>
            </div>
            <div class="oos-action-col">
              <button class="oos-action oos-action--stock" @click="markOut">Out of stock list</button>
              <button class="oos-action oos-action--clear" @click="clearItem">Delete from out of stock list / clear leftovers</button>
            </div>
          </div>
        </div>
        <div class="oos-modal__footer">
          <button @click="confirmOk">OK</button>
          <button class="cancel-btn" @click="closeModal">Cancel</button>
        </div>
      </div>
    </div>

  </div>
  `,
};
