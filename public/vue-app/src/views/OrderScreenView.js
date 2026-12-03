// Mentor POS — Order Screen view (Vue)
// The largest and most complex screen in the migration: nested full
// menu (groups -> subgroups -> items), quick menu tabs, guest/course
// ticket grouping, item selection + toolbar, modifier picker, item
// detail modal, discount/price-list editing, and payment.
//
// PHP note: MENU_DATA/MENU_TREE should come from a menu/catalog
// endpoint; the live ticket (this.items) should be the same
// order_items rows the backend already models — this component
// currently manages that state entirely client-side as a demo, same
// as the static build did.
import { useScopedStyle } from '../useScopedStyle.js';

const CSS = `

  .app{
    background:var(--navy-950);
    display:flex;
    flex-direction:column;
    height:100vh;
  }

  /* ===================== ACTION TAB BAR ===================== */
  .action-bar{
    display:flex;
    align-items:stretch;
    background:var(--navy-950);
    flex:0 0 auto;
  }
  .action-tabs{display:flex; overflow-x:auto;}
  .action-tab{
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    gap:6px;
    min-width:88px;
    padding:10px 10px;
    background:var(--navy-900);
    color:var(--cream-050);
    border:none;
    border-right:1px solid rgba(219,242,252,0.08);
    cursor:pointer;
    font-family:var(--font-body);
    font-size:11px;
    font-weight:600;
    letter-spacing:.04em;
    text-transform:uppercase;
    white-space:nowrap;
    flex:0 0 auto;
  }
  .action-tab:hover{background:var(--navy-700);}
  .action-tab.is-active{background:var(--gold-500); color:var(--navy-950);}
  .action-tab svg{flex:0 0 auto;}
  .action-tab.guest-tab.is-active{background:var(--sage-500); color:var(--navy-950);}

  .action-bar__spacer{flex:1; background:var(--cream-050);}
  .action-bar__icons{
    display:flex;
    align-items:center;
    gap:22px;
    padding:0 22px;
    background:var(--cream-050);
    flex:0 0 auto;
  }
  .icon-btn{
    background:none; border:none; cursor:pointer;
    color:var(--navy-900);
    display:flex; align-items:center; justify-content:center;
  }
  .icon-btn:hover{color:var(--sage-700);}

  /* ===================== ORDER INFO BAR ===================== */
  .order-info{
    display:flex;
    align-items:center;
    gap:26px;
    background:var(--cream-050);
    border-bottom:1px solid var(--line);
    padding:10px 18px;
    flex:0 0 auto;
    font-size:13px;
    color:var(--ink-900);
  }
  .order-info__item{display:flex; align-items:center; gap:8px;}
  .order-info__item strong{font-weight:600;}
  .order-info__item .sub{color:var(--ink-600); font-size:11.5px; display:block;}
  .order-info__spacer{flex:1;}
  .badge-count{
    width:24px; height:24px; border-radius:50%;
    background:var(--navy-900); color:var(--cream-050);
    display:flex; align-items:center; justify-content:center;
    font-size:12px; font-weight:600;
  }
  .icon-btn.is-active{color:var(--sage-700);}
  .seat-pill{
    background:var(--navy-700); color:var(--cream-050);
    font-family:var(--font-mono);
    font-size:12px; font-weight:600;
    padding:4px 10px; border-radius:999px;
    border:none; cursor:pointer;
    letter-spacing:.04em;
  }
  .seat-pill:hover{background:var(--navy-900);}
  .seat-pill.is-active{background:var(--gold-500); color:var(--navy-950);}

  /* ===================== MAIN 3-COLUMN LAYOUT ===================== */
  .order-main{
    flex:1;
    display:grid;
    grid-template-columns:1.15fr 1fr 1.3fr;
    min-height:0;
  }

  /* ---------- COLUMN 1 : ORDER TICKET ---------- */
  .ticket{
    display:flex;
    flex-direction:column;
    background:var(--cream-050);
    border-right:1px solid var(--line);
    min-height:0;
  }
  .ticket__items{flex:1; overflow-y:auto;}
  .course-head{
    background:var(--navy-900);
    color:var(--cream-050);
    font-size:12px;
    font-weight:600;
    letter-spacing:.06em;
    text-transform:uppercase;
    padding:9px 16px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    cursor:default;
  }
  .course-head.is-accent{background:var(--sage-500); color:var(--navy-950);}
  .course-head.is-collapsible{cursor:pointer;}
  .course-head__actions{display:flex; align-items:center; gap:10px;}
  .course-head__chevron{transition:transform .15s ease; flex:0 0 auto;}
  .course-head.is-collapsed .course-head__chevron{transform:rotate(-90deg);}
  .course-group.is-collapsed .item-row{display:none;}

  .item-row{
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:11px 16px;
    border-bottom:1px solid var(--line);
    font-size:14px;
    cursor:pointer;
  }
  .item-row:hover{background:var(--cream-100);}
  .item-row.is-selected{background:#FBF3DE; box-shadow:inset 3px 0 0 var(--gold-500);}
  .item-row.is-served{opacity:.55;}
  .item-row.is-hidden-served{display:none;}
  .item-row.is-modifier{
    padding-left:30px;
    color:var(--ink-600);
    font-size:13px;
    cursor:default;
  }
  .item-row.is-modifier:hover{background:transparent;}
  .item-row.is-modifier .name::before{content:'+'; margin-right:6px; color:var(--sage-600); font-weight:700;}
  .item-row .guest-tag, .item-row .queued-tag{
    font-family:var(--font-mono);
    font-size:11.5px;
    color:var(--ink-600);
  }
  .item-row .timer-tag{
    font-family:var(--font-mono);
    font-size:12.5px;
    color:var(--gold-500);
    font-weight:600;
  }
  .item-row .qty-badge{
    flex:0 0 auto;
    min-width:18px; height:18px; padding:0 4px;
    border-radius:4px;
    background:var(--navy-900); color:#fff;
    font-size:10.5px; font-weight:700;
    display:flex; align-items:center; justify-content:center;
    margin-right:8px;
  }
  .item-row .name{display:flex; align-items:center; gap:8px; color:var(--sage-700); font-weight:500;}
  .item-row .price{font-family:var(--font-mono); color:var(--ink-900);}
  .warn{color:var(--gold-500); flex:0 0 auto;}
  .ticket__empty{padding:40px 20px; text-align:center; color:var(--ink-400); font-size:13.5px;}

  .ticket__totals{
    flex:0 0 auto;
    background:var(--navy-950);
    color:var(--cream-050);
    padding:14px 16px;
  }
  .totals-row{
    display:flex;
    justify-content:space-between;
    font-size:12px;
    color:rgba(219,242,252,0.65);
    margin-bottom:4px;
  }
  .totals-row.is-editable{cursor:pointer;}
  .totals-row.is-editable:hover{color:#fff;}
  .totals-grand{
    display:flex;
    justify-content:space-between;
    align-items:baseline;
    margin-top:8px;
    padding-top:10px;
    border-top:1px solid rgba(219,242,252,0.15);
    cursor:pointer;
  }
  .totals-grand .label{font-size:12px; color:rgba(219,242,252,0.65); text-transform:uppercase; letter-spacing:.05em;}
  .totals-grand .value{font-family:var(--font-mono); font-size:26px; font-weight:600; color:var(--sage-500);}

  .ticket__toolbar{
    flex:0 0 auto;
    display:flex;
    align-items:center;
    justify-content:space-around;
    background:#fff;
    border-top:1px solid var(--line);
    padding:10px 8px;
  }
  .ticket__toolbar button{
    background:none; border:none; cursor:pointer;
    color:var(--ink-900);
    display:flex; align-items:center; justify-content:center;
    width:40px; height:40px; border-radius:50%;
  }
  .ticket__toolbar button:hover{background:var(--cream-100);}
  .ticket__toolbar button.danger:hover{background:#F3DEDA; color:#B0452E;}
  .ticket__toolbar button:disabled{opacity:.3; cursor:not-allowed;}
  .ticket__toolbar button:disabled:hover{background:none;}

  /* ---------- COLUMN 2 : QUICK CATEGORIES ---------- */
  .categories-col{
    display:flex;
    flex-direction:column;
    min-height:0;
    border-right:1px solid var(--line-dark);
  }
  .categories{
    display:grid;
    grid-template-columns:1fr 1fr;
    grid-auto-rows:1fr;
    flex:1;
    overflow-y:auto;
  }
  .category-btn{
    border:none;
    border-right:1px solid rgba(219,242,252,0.08);
    border-bottom:1px solid rgba(219,242,252,0.08);
    background:var(--navy-800);
    color:var(--cream-050);
    font-weight:600;
    font-size:14px;
    letter-spacing:.02em;
    text-transform:uppercase;
    cursor:pointer;
    display:flex; align-items:center; justify-content:center;
    text-align:center;
    padding:8px;
  }
  .category-btn:hover{background:var(--navy-700);}
  .category-btn.is-active{background:var(--sage-500); color:var(--navy-950);}
  .category-btn--item{
    flex-direction:column;
    gap:2px;
    background:var(--navy-800);
  }
  .category-btn--item:hover{background:var(--navy-700);}
  .category-btn__price{
    font-family:var(--font-mono);
    font-size:11.5px;
    font-weight:400;
    color:var(--gold-500);
  }
  .category-btn--group::after{
    content:'';
    position:absolute;
    right:10px; top:50%; transform:translateY(-50%);
    width:8px; height:8px;
    border-right:2px solid rgba(219,242,252,0.5);
    border-bottom:2px solid rgba(219,242,252,0.5);
    rotate:-45deg;
  }
  .category-btn{position:relative;}

  .menu-nav{
    display:flex; align-items:center; gap:10px;
    background:var(--navy-900);
    padding:8px 12px;
    border-bottom:1px solid rgba(219,242,252,0.08);
  }
  .menu-nav button{
    background:none; border:none; color:var(--cream-050); cursor:pointer;
    display:flex; align-items:center; padding:4px; border-radius:6px; flex:0 0 auto;
  }
  .menu-nav button:hover{background:rgba(219,242,252,0.08);}
  .menu-nav button:disabled{opacity:.3; cursor:default;}
  .menu-nav button:disabled:hover{background:none;}
  .menu-nav__breadcrumb{
    flex:1; min-width:0;
    font-size:12.5px; color:rgba(219,242,252,0.75);
    white-space:nowrap; overflow:hidden; text-overflow:ellipsis;
  }

  /* ---------- COLUMN 3 : QUICK MENU ---------- */
  .quick-menu{
    display:flex;
    flex-direction:column;
    min-height:0;
    background:var(--navy-800);
  }
  .quick-menu__tabs{
    display:flex;
    flex:0 0 auto;
  }
  .quick-tab{
    flex:1;
    border:none;
    background:var(--navy-800);
    color:var(--cream-050);
    padding:12px 8px;
    font-weight:600;
    font-size:12.5px;
    letter-spacing:.04em;
    text-transform:uppercase;
    cursor:pointer;
    border-bottom:2px solid transparent;
  }
  .quick-tab:hover{background:var(--navy-700);}
  .quick-tab.is-active{background:var(--sage-500); color:var(--navy-950); border-bottom-color:var(--gold-500);}

  .quick-menu__grid{
    flex:1;
    overflow-y:auto;
    display:grid;
    grid-template-columns:repeat(3, 1fr);
    gap:10px;
    padding:12px;
    align-content:start;
  }
  .food-tile{
    position:relative;
    background:#fff;
    border:none;
    border-radius:var(--radius-sm);
    overflow:hidden;
    cursor:pointer;
    box-shadow:var(--shadow-tile);
    display:flex;
    flex-direction:column;
    align-items:center;
    text-align:center;
    transition:transform .1s ease;
  }
  .food-tile:hover{transform:translateY(-2px);}
  .food-tile:active{transform:translateY(0); background:var(--cream-100);}
  .food-tile__icon{
    width:100%;
    aspect-ratio:4/3;
    background:var(--navy-900);
    color:var(--gold-500);
    display:flex; align-items:center; justify-content:center;
  }
  .food-tile__label{
    padding:8px 6px 10px;
    font-size:12.5px;
    font-weight:600;
    color:var(--ink-900);
    line-height:1.3;
  }
  .food-tile__price{
    display:none;
    font-family:var(--font-mono);
    font-weight:400;
    font-size:11px;
    color:var(--ink-600);
    margin-top:2px;
  }
  .quick-menu.show-prices .food-tile__price{display:block;}
  .food-tile .allergen{
    position:absolute; top:6px; left:6px;
    color:var(--gold-500);
    background:rgba(7,13,34,0.55);
    border-radius:50%;
    width:20px; height:20px;
    display:flex; align-items:center; justify-content:center;
  }

  .payment-row{
    flex:0 0 auto;
    display:grid;
    grid-template-columns:repeat(3, 1fr);
    gap:8px;
    padding:0 12px 12px;
  }
  .pay-btn{
    border:none; border-radius:var(--radius-sm);
    background:#AFC8DE; color:var(--navy-950);
    font-weight:700; font-size:13px;
    padding:14px 8px; cursor:pointer;
    line-height:1.3;
  }
  .pay-btn:hover{filter:brightness(0.96);}
  .pay-btn--cash{background:#C1443A; color:#fff;}
  .pay-btn span{display:block; font-family:var(--font-mono); font-weight:600; font-size:12px; margin-top:2px;}

  /* ===================== BOTTOM BAR ===================== */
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
  }
  .bottombar button:hover{opacity:1;}
  .bottombar button.primary{color:var(--sage-500); opacity:1;}

  /* ===================== MODALS (shared base) ===================== */
  .modal-overlay{
    position:fixed; inset:0; background:rgba(0,0,0,0.55);
    display:none; align-items:center; justify-content:center; z-index:70; padding:18px;
  }
  .modal-overlay.is-open{display:flex;}
  .modal-card{
    background:var(--navy-800); color:var(--cream-050);
    width:100%; border-radius:var(--radius-md); overflow:hidden;
    box-shadow:0 24px 60px rgba(0,0,0,0.5);
    display:flex; flex-direction:column; max-height:90vh;
  }
  .modal-card__body{padding:20px 24px; overflow-y:auto;}
  .modal-card__footer{display:flex; border-top:1px solid rgba(219,242,252,0.1);}
  .modal-card__footer button{flex:1; background:none; border:none; color:var(--cream-050); font-weight:700; padding:14px; cursor:pointer; font-size:14px;}
  .modal-card__footer button:hover{color:var(--sage-500);}
  .modal-card__footer .cancel-btn:hover{color:#C1443A;}

  /* Item detail modal */
  #itemDetailOverlay .modal-card{max-width:560px;}
  .detail-title{text-align:center; font-size:17px; font-weight:700; text-transform:uppercase;}
  .detail-allergens{text-align:center; color:var(--gold-500); font-size:12.5px; margin-top:8px;}
  .detail-weight{text-align:center; color:rgba(219,242,252,0.6); font-size:12px; margin-top:2px;}
  .size-row{display:flex; gap:8px; margin-top:16px;}
  .size-btn{
    flex:1; border:1px solid rgba(219,242,252,0.2); background:none; color:var(--cream-050);
    padding:8px; border-radius:6px; cursor:pointer; font-size:12.5px; font-weight:600;
  }
  .size-btn.is-active{background:var(--sage-500); color:var(--navy-950); border-color:var(--sage-500);}
  .nutrition-table{width:100%; border-collapse:collapse; margin-top:14px; font-size:12.5px; background:#fff; color:#22242e; border-radius:6px; overflow:hidden;}
  .nutrition-table th{background:#e9e7dd; padding:6px 10px; text-align:right; font-size:11px;}
  .nutrition-table th:first-child, .nutrition-table td:first-child{text-align:left;}
  .nutrition-table td{padding:6px 10px; text-align:right; border-top:1px solid #eee;}
  .detail-description{margin-top:14px; font-size:13px; line-height:1.5; color:rgba(219,242,252,0.85);}

  /* Modifier picker modal */
  #modifierPickerOverlay .modal-card{max-width:480px;}
  .modifier-group{margin-bottom:16px;}
  .modifier-group__title{font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--gold-500); margin-bottom:8px;}
  .modifier-option{
    display:flex; align-items:center; justify-content:space-between;
    padding:9px 12px; border-radius:6px; cursor:pointer;
    background:rgba(219,242,252,0.04);
    margin-bottom:4px;
  }
  .modifier-option:hover{background:rgba(219,242,252,0.09);}
  .modifier-option.is-checked{background:rgba(219,242,252,0.22);}
  .modifier-option__check{
    width:16px; height:16px; border-radius:4px; border:2px solid rgba(219,242,252,0.3); flex:0 0 auto;
  }
  .modifier-option.is-checked .modifier-option__check{background:var(--sage-500); border-color:var(--sage-500);}
  .modifier-option__name{flex:1; margin-left:10px; font-size:13.5px;}
  .modifier-option__price{font-family:var(--font-mono); font-size:12.5px; color:rgba(219,242,252,0.7);}

  /* ===================== RESPONSIVE ===================== */
  @media (max-width: 1200px){
    .order-main{grid-template-columns:1.2fr 1fr;}
    .quick-menu{display:none;}
  }
  @media (max-width: 860px){
    html,body{overflow:auto;}
    .app{height:auto;}
    .order-main{grid-template-columns:1fr; min-height:auto;}
    .categories{grid-template-columns:1fr 1fr;}
    .action-tab{font-size:9.5px;}
    .action-bar__icons{padding:0 10px; gap:12px;}
    .order-info{flex-wrap:wrap; gap:12px;}
  }

`;
const scopedStyle = useScopedStyle('order-screen', CSS);

// ---------------------------------------------------------------
// Menu catalog
// ---------------------------------------------------------------
const ICONS = {
  pizza: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2 2 19h20L12 2Z"/><circle cx="12" cy="12" r="1"/><circle cx="9" cy="15" r="1"/><circle cx="15" cy="15" r="1"/></svg>',
  meat: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5 3 20"/><path d="M16 4c3 0 5 2 5 5 0 5-4 6-7 9-2.5 2.5-5 1-6.5-.5S6 13.5 8.5 11c3-3 4-7 7.5-7Z"/></svg>',
  cookie: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><circle cx="9" cy="10" r="1" fill="currentColor"/><circle cx="14" cy="9" r="1" fill="currentColor"/><circle cx="12" cy="14" r="1" fill="currentColor"/><circle cx="15.5" cy="13.5" r="1" fill="currentColor"/></svg>',
  cake: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21v-6a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4v6"/><path d="M3 21h18"/><path d="M12 11V6M9 6a1.5 1.5 0 0 1 0-3 1.5 1.5 0 0 1 0 3Zm6 0a1.5 1.5 0 0 1 0-3 1.5 1.5 0 0 1 0 3Z"/></svg>',
  drink: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h12l-1.5 15a2 2 0 0 1-2 2h-5a2 2 0 0 1-2-2L6 3Z"/><path d="M6.5 8h11"/></svg>',
  wine: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2h8l-1 8a3 3 0 0 1-6 0L8 2Z"/><path d="M12 14v8M8 22h8"/></svg>',
  milk: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M9 2h6v4l2 3v11a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V9l2-3Z"/></svg>',
  tea: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9h14v6a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4Z"/><path d="M17 10h2a2 2 0 0 1 0 4h-2"/><path d="M6 3s1 1 1 2-1 2-1 2M10 3s1 1 1 2-1 2-1 2"/></svg>',
  soup: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h18l-1.5 6a3 3 0 0 1-3 2.5h-9a3 3 0 0 1-3-2.5Z"/><path d="M7 12V8M12 12V6M17 12V8"/></svg>',
  salad: '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 13a9 9 0 0 1 18 0Z"/><path d="M3 13h18M12 13V5M8 13c0-3-2-5-4-6M16 13c0-3 2-5 4-6"/></svg>',
};
const WARN_SVG = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><path d="M12 9v4M12 17h.01"/></svg>';

const MENU_DATA = {
  "Chef's Picks": [
    { name:'Margherita Pizza', price:11, icon:'pizza', course:'Main',
      modifierGroups:[
        { title:'Preparation', options:[{ name:'No salt', price:0 },{ name:'Gluten-free dough', price:0 }] },
        { title:'Toppings', options:[{ name:'Cheddar', price:0.50 },{ name:'Parmesan', price:0.60 },{ name:'Basil', price:0.20 },{ name:'Tomatoes', price:0.15 }] }
      ] },
    { name:'Herb Roasted Ribs', price:16, icon:'meat', allergen:true, course:'Main' },
    { name:'Gingerbread Cookies', price:5, icon:'cookie', course:'Dessert' },
    { name:'Pepperoni Pizza', price:12, icon:'pizza', course:'Main' },
    { name:'Grilled Chops', price:15, icon:'meat', allergen:true, course:'Main' },
    { name:'Lemon Cake', price:6, icon:'cake', allergen:true, course:'Dessert' },
    { name:'BBQ Pizza', price:13, icon:'pizza', course:'Main' },
    { name:'Craft Ale', price:4, icon:'drink', course:'Beverages' },
    { name:'Berry Wine', price:7, icon:'wine', course:'Beverages' },
    { name:'Four-Cheese Pizza', price:13, icon:'pizza', allergen:true, course:'Main' },
    { name:"Goat's Milk", price:3, icon:'milk', allergen:true, course:'Beverages' },
    { name:'Rose Tea', price:4, icon:'tea', allergen:true, course:'Beverages' },
    { name:'Clam Chowder', price:12, icon:'soup', allergen:true, course:'Starters' },
    {
      name:'Barley Coffee', price:4, icon:'tea', allergen:true, course:'Beverages',
      allergens:['Milk'], weight:'0.31 kg', sizes:['Small','Medium','Large'], defaultSize:'Medium',
      nutrition:{ calories:[96.16,295.20], proteins:[4.41,13.54], fats:[3.94,12.08], carbs:[10.77,33.07] },
      description:"Beloved espresso-based hot coffee drink made with layering of espresso, steamed milk, and milk foam on top. The taste can be described as creamy, smooth, and balanced."
    },
    { name:'Coleslaw', price:2, icon:'salad', course:'Starters' }
  ],
  'Wood-Fired': [
    { name:'Smoked Brisket', price:18, icon:'meat', allergen:true, course:'Main' },
    { name:'Charred Flatbread', price:9, icon:'pizza', course:'Starters' },
    { name:'Roasted Vegetables', price:8, icon:'salad', course:'Starters' },
    { name:'Wood-Fired Chicken', price:15, icon:'meat', course:'Main' }
  ],
  Sweets: [
    { name:'Gingerbread Cookies', price:5, icon:'cookie', course:'Dessert' },
    { name:'Lemon Cake', price:6, icon:'cake', allergen:true, course:'Dessert' },
    { name:'Berry Tart', price:6, icon:'cake', course:'Dessert' },
    { name:'Honey Cookies', price:4, icon:'cookie', course:'Dessert' }
  ]
};

const MENU_TREE = [
  { name: 'Delivery Fee', price: 3.50, icon: 'drink', course: 'Fees' },
  { name: 'Modifiers', shortcut: true },
  { name: 'Desserts', children: MENU_DATA.Sweets },
  { name: 'Wood-Fired', children: MENU_DATA['Wood-Fired'] },
  { name: 'Drinks', children: [
      { name: 'Alcoholic', children: [
          { name: 'Craft Ale', price: 4, icon: 'drink', course: 'Beverages' },
          { name: 'Berry Wine', price: 7, icon: 'wine', course: 'Beverages' },
          { name: 'Blackberry Wine', price: 5.75, icon: 'wine', course: 'Beverages' },
        ] },
      { name: 'Non-Alcoholic', children: [
          { name: "Sour Goat's Milk", price: 3, icon: 'milk', allergen: true, course: 'Beverages' },
          {
            name: 'Barley Coffee', price: 4, icon: 'tea', allergen: true, course: 'Beverages',
            allergens: ['Milk'], weight: '0.31 kg', sizes: ['Small', 'Medium', 'Large'], defaultSize: 'Medium',
            nutrition: { calories: [96.16, 295.20], proteins: [4.41, 13.54], fats: [3.94, 12.08], carbs: [10.77, 33.07] },
            description: 'Beloved espresso-based hot coffee drink made with layering of espresso, steamed milk, and milk foam on top.'
          },
          { name: 'Dusk Rose Tea', price: 4, icon: 'tea', allergen: true, course: 'Beverages' },
        ] },
    ] },
  { name: 'Services', children: [
      { name: 'Set of Cutlery', price: 0, icon: 'salad', course: 'Services' },
      { name: 'Gift Wrap', price: 2, icon: 'cake', course: 'Services' },
      { name: 'Extra Napkins', price: 0, icon: 'salad', course: 'Services' },
    ] },
  { name: 'Gift Cards', children: [
      { name: '€10 Gift Card', price: 10, icon: 'drink', course: 'Gift Cards' },
      { name: '€25 Gift Card', price: 25, icon: 'drink', course: 'Gift Cards' },
      { name: '€50 Gift Card', price: 50, icon: 'drink', course: 'Gift Cards' },
    ] },
  { name: "Chef's Picks", children: MENU_DATA["Chef's Picks"] },
];

function findInTree(nodes, name) {
  for (const node of nodes) {
    if (node.children) {
      const found = findInTree(node.children, name);
      if (found) return found;
    } else if (node.name === name) {
      return node;
    }
  }
  return null;
}
function findMenuItem(name) {
  for (const cat of Object.values(MENU_DATA)) {
    const found = cat.find(i => i.name === name);
    if (found) return found;
  }
  return findInTree(MENU_TREE, name);
}

const COURSE_ORDER = ['Starters', 'Main', 'Dessert', 'Beverages'];
const DEMO_DINE_IN_ITEMS = [
  { id:1,  guest:1, course:'Starters', name:'Coleslaw',          state:'queued',  qty:1, price:2.00,  modifiers:['Honey Mustard','Olive Oil'] },
  { id:2,  guest:1, course:'Starters', name:'Clam Chowder',      state:'cooking', timer:'22min', qty:1, price:12.00, allergen:true },
  { id:3,  guest:1, course:'Main',     name:'Margherita Pizza',  state:'cooking', timer:'62min', qty:1, price:11.00 },
  { id:4,  guest:1, course:'Main',     name:'Grilled Chops',     state:'cooking', timer:'62min', qty:1, price:15.00, allergen:true },
  { id:5,  guest:1, course:'Main',     name:'Margherita Pizza',  state:'cooking', timer:'2min',  qty:1, price:11.00 },
  { id:6,  guest:1, course:'Main',     name:'Pepperoni Pizza',   state:'queued',  qty:1, price:12.00 },
  { id:7,  guest:1, course:'Main',     name:'BBQ Pizza',         state:'served',  qty:1, price:16.00 },
  { id:8,  guest:2, course:'Starters', name:'Coleslaw',          state:'queued',  qty:1, price:2.00,  modifiers:['Balsamic Vinegar','Ranch'] },
  { id:9,  guest:2, course:'Starters', name:'Clam Chowder',      state:'cooking', timer:'22min', qty:1, price:12.00, allergen:true },
  { id:10, guest:2, course:'Main',     name:'Pepperoni Pizza',   state:'cooking', timer:'62min', qty:1, price:12.00 },
  { id:11, guest:4, course:'Main',     name:'Four-Cheese Pizza', state:'queued',  qty:1, price:13.00, allergen:true, modifiers:['Ketchup'] }
];

let nextItemId = 100;

export default {
  name: 'OrderScreenView',
  data() {
    const query = this.$route ? this.$route.query : {};
    const orderContext = {
      type: query.type || 'dine_in',
      customer: query.customer || '',
      phone: query.phone || '',
      table: query.table || '',
      orderId: query.order || '',
    };
    const isFreshOrder = orderContext.type === 'takeout' || orderContext.type === 'quick_service';

    return {
      orderContext,
      isFreshOrder,
      menuPath: [],
      activeQuickTab: "Chef's Picks",
      orderTime: '--:--',

      guests: isFreshOrder ? [1] : [1, 2, 4],
      activeGuest: 1,
      nextGuestNumber: isFreshOrder ? 2 : 5,
      groupMode: 'guest',
      hideServed: false,
      showPrices: false,
      discountPct: isFreshOrder ? 0 : 5.00,
      surchargePct: 0.00,
      selectedIds: new Set(),
      items: isFreshOrder ? [] : DEMO_DINE_IN_ITEMS.slice(),
      collapsedCourses: new Set(),

      itemDetailOpen: false,
      detailItem: null,
      detailSelectedSize: null,

      modifierPickerOpen: false,
      modifierTarget: null,
      modifierSelections: new Set(),
      editingExistingItemId: null,

      tilePressTimer: null,
      tileLongPressFired: false,
    };
  },
  computed: {
    quickCategoryItems() {
      return MENU_DATA[this.activeQuickTab] || [];
    },
    currentMenuNodes() {
      return this.menuPath.length ? this.menuPath[this.menuPath.length - 1].children : MENU_TREE;
    },
    menuBreadcrumb() {
      return this.menuPath.length ? this.menuPath.map(n => n.name).join(' / ') : 'All categories';
    },
    ticketGroups() {
      if (this.groupMode === 'course') {
        const coursesPresent = COURSE_ORDER.filter(c => this.items.some(i => i.course === c));
        return coursesPresent.map((c, idx) => ({
          key: 'course-' + c,
          headerText: c,
          isCourse: true,
          isAccent: idx === 1,
          collapsed: this.collapsedCourses.has(c),
          rows: this.items.filter(i => i.course === c),
        }));
      }
      const guestsWithItems = [...new Set(this.items.map(i => i.guest))].sort((a, b) => a - b);
      return guestsWithItems.map(g => ({
        key: 'guest-' + g,
        headerText: 'Guest ' + g,
        isCourse: false,
        guestNum: g,
        rows: this.items.filter(i => i.guest === g),
      }));
    },
    subtotal() {
      return this.items.reduce((sum, i) => sum + (i.isComment ? 0 : i.price * i.qty), 0);
    },
    total() {
      return this.subtotal * (1 - this.discountPct / 100 + this.surchargePct / 100);
    },
    selectedItems() {
      return this.items.filter(i => this.selectedIds.has(i.id));
    },
    allSelected() {
      const ids = this.items.filter(i => !i.isComment).map(i => i.id);
      return ids.length > 0 && ids.every(id => this.selectedIds.has(id));
    },
  },
  methods: {
    go(path) { this.$router.push(path); },

    // ---- action tabs ----
    selectGuest(g) { this.activeGuest = g; },
    addGuest() {
      const g = this.nextGuestNumber++;
      this.guests.push(g);
      this.activeGuest = g;
    },
    addComment() {
      const text = window.prompt('Add a note for the kitchen (e.g. "Add sausage on the half pizza only"):');
      if (!text || !text.trim()) return;
      this.items.push({
        id: nextItemId++, guest: this.activeGuest, course: 'Starters',
        isComment: true, name: text.trim(), state: 'queued', qty: 1, price: 0,
      });
    },
    mixNotice() {
      alert('Mix: select two beverage items in the ticket, then Mix combines them into one drink. (Not wired up yet in this demo.)');
    },

    // ---- quick menu ----
    selectQuickTab(name) { this.activeQuickTab = name; },
    iconFor(name) { return ICONS[name] || ''; },
    onTileDown(name) {
      this.tileLongPressFired = false;
      this.tilePressTimer = setTimeout(() => {
        this.tileLongPressFired = true;
        this.openItemDetail(name);
      }, 500);
    },
    onTileUp(name) {
      clearTimeout(this.tilePressTimer);
      if (!this.tileLongPressFired) this.handleTileTap(name);
    },
    onTileCancel() {
      clearTimeout(this.tilePressTimer);
    },

    // ---- full menu navigation ----
    openMenuNode(node) {
      if (node.shortcut) { this.openModifiersForSelection(); return; }
      if (node.children) { this.menuPath.push(node); return; }
      this.handleTileTap(node.name);
    },
    menuBack() { this.menuPath.pop(); },
    menuHome() { this.menuPath = []; },

    // ---- tap / hold on a tile ----
    handleTileTap(name) {
      const menuItem = findMenuItem(name);
      if (!menuItem) return;
      if (menuItem.modifierGroups && menuItem.modifierGroups.length) {
        this.openModifierPicker(menuItem);
      } else {
        this.addItemToTicket(menuItem, []);
      }
    },
    addItemToTicket(menuItem, chosenModifiers) {
      this.items.push({
        id: nextItemId++, guest: this.activeGuest, course: menuItem.course || 'Main',
        name: menuItem.name, state: 'queued', qty: 1, price: menuItem.price,
        allergen: !!menuItem.allergen,
        modifiers: chosenModifiers.map(m => m.name),
      });
    },

    // ---- item detail modal ----
    openItemDetail(name) {
      const item = findMenuItem(name);
      if (!item) return;
      this.detailItem = item;
      this.detailSelectedSize = item.sizes ? item.defaultSize : null;
      this.itemDetailOpen = true;
    },
    selectDetailSize(s) { this.detailSelectedSize = s; },
    closeItemDetail() { this.itemDetailOpen = false; },
    detailAllergenText(item) {
      if (item.allergens) return `Allergens: ${item.allergens.join(', ')}`;
      return item.allergen ? 'Allergens: contains common allergens' : 'Allergens: none listed';
    },

    // ---- modifier picker ----
    openModifierPicker(menuItem, preset) {
      this.modifierTarget = menuItem;
      this.modifierSelections = new Set(preset || []);
      this.modifierPickerOpen = true;
    },
    toggleModifierOption(name) {
      if (this.modifierSelections.has(name)) this.modifierSelections.delete(name);
      else this.modifierSelections.add(name);
      // Set mutations aren't deeply tracked by key membership in templates,
      // so nudge reactivity by reassigning.
      this.modifierSelections = new Set(this.modifierSelections);
    },
    closeModifierPicker() {
      this.modifierPickerOpen = false;
      this.editingExistingItemId = null;
    },
    confirmModifiers() {
      if (!this.modifierTarget) return;
      const chosen = this.modifierTarget.modifierGroups
        .flatMap(g => g.options)
        .filter(o => this.modifierSelections.has(o.name));

      if (this.editingExistingItemId != null) {
        const target = this.items.find(i => i.id === this.editingExistingItemId);
        if (target) target.modifiers = chosen.map(c => c.name);
      } else {
        this.addItemToTicket(this.modifierTarget, chosen);
      }
      this.modifierPickerOpen = false;
      this.editingExistingItemId = null;
    },
    openModifiersForSelection() {
      const selected = this.items.filter(i => this.selectedIds.has(i.id) && !i.isComment);
      if (selected.length !== 1) {
        alert('Select exactly one item in the ticket that has modifiers, then tap Modifiers.');
        return;
      }
      const menuItem = findMenuItem(selected[0].name);
      if (!menuItem || !menuItem.modifierGroups) {
        alert('This item has no configurable modifiers.');
        return;
      }
      this.editingExistingItemId = selected[0].id;
      this.openModifierPicker(menuItem, selected[0].modifiers || []);
    },

    // ---- ticket selection ----
    toggleItemSelected(id) {
      if (this.selectedIds.has(id)) this.selectedIds.delete(id);
      else this.selectedIds.add(id);
      this.selectedIds = new Set(this.selectedIds);
    },
    toggleGuestHeader(g) {
      const ids = this.items.filter(i => i.guest === g).map(i => i.id);
      const allSel = ids.every(id => this.selectedIds.has(id));
      ids.forEach(id => allSel ? this.selectedIds.delete(id) : this.selectedIds.add(id));
      this.selectedIds = new Set(this.selectedIds);
    },
    toggleCourseCollapsed(c) {
      if (this.collapsedCourses.has(c)) this.collapsedCourses.delete(c);
      else this.collapsedCourses.add(c);
      this.collapsedCourses = new Set(this.collapsedCourses);
    },
    toggleSelectAll() {
      const ids = this.items.filter(i => !i.isComment).map(i => i.id);
      if (this.allSelected) this.selectedIds.clear();
      else ids.forEach(id => this.selectedIds.add(id));
      this.selectedIds = new Set(this.selectedIds);
    },
    toggleHideServed() { this.hideServed = !this.hideServed; },

    // ---- item right-side rendering ----
    itemRightSide(item) {
      if (item.isComment) return { type: 'none' };
      if (item.state === 'cooking') return { type: 'timer', text: item.timer };
      if (item.state === 'served') return { type: 'price', text: `€ ${(item.price * item.qty).toFixed(2)}` };
      return this.groupMode === 'course'
        ? { type: 'guestTag', text: `Guest ${item.guest}` }
        : { type: 'queuedTag', text: item.course };
    },

    // ---- toolbar ----
    toolAdd() {
      const sel = this.selectedItems;
      if (!sel.length) return;
      sel.forEach(i => { i.qty += 1; });
    },
    toolRemove() {
      const sel = this.selectedItems;
      if (!sel.length) return;
      sel.forEach(i => { i.qty = Math.max(0, i.qty - 1); });
      this.items = this.items.filter(i => i.isComment || i.qty > 0);
      this.selectedIds.forEach(id => { if (!this.items.some(i => i.id === id)) this.selectedIds.delete(id); });
    },
    toolQty() {
      const sel = this.selectedItems;
      if (!sel.length) { alert('Select an item first.'); return; }
      const val = window.prompt('Set quantity:', sel[0].qty);
      if (val === null) return;
      const num = parseFloat(val);
      if (!isNaN(num) && num >= 0) {
        sel.forEach(i => { i.qty = num; });
        this.items = this.items.filter(i => i.isComment || i.qty > 0);
      }
    },
    toolSplit() {
      const sel = this.selectedItems;
      if (!sel.length) { alert('Select one or more items to move to another guest.'); return; }
      const val = window.prompt('Move selected item(s) to guest #:', this.activeGuest);
      if (val === null) return;
      const guestNum = parseInt(val, 10);
      if (!isNaN(guestNum) && guestNum > 0) {
        if (!this.guests.includes(guestNum)) {
          this.guests.push(guestNum);
          this.nextGuestNumber = Math.max(this.nextGuestNumber, guestNum + 1);
        }
        sel.forEach(i => { i.guest = guestNum; });
      }
    },
    toolDelete() {
      const sel = this.selectedItems;
      if (!sel.length) { alert('Select an item first.'); return; }
      if (!window.confirm(`Delete ${sel.length} item(s) from the order?`)) return;
      const ids = new Set(sel.map(i => i.id));
      this.items = this.items.filter(i => !ids.has(i.id));
      this.selectedIds.clear();
    },
    toolMore() {
      const sel = this.selectedItems;
      const action = window.prompt(
        'More options:\n1) Add selected item to out-of-stock list\n2) Toggle "show item prices" on menu buttons\n\nEnter 1 or 2:'
      );
      if (action === '1') {
        if (!sel.length) alert('Select an item first.');
        else alert(`"${sel[0].name}" flagged for the out-of-stock list. (Open Out of Stock from the dashboard to manage it.)`);
      } else if (action === '2') {
        this.showPrices = !this.showPrices;
      }
    },

    // ---- totals editing ----
    editDiscount() {
      const val = window.prompt('Discount %:', this.discountPct);
      if (val === null) return;
      const num = parseFloat(val);
      if (!isNaN(num) && num >= 0) this.discountPct = num;
    },
    editSurcharge() {
      const val = window.prompt('Surcharge %:', this.surchargePct);
      if (val === null) return;
      const num = parseFloat(val);
      if (!isNaN(num) && num >= 0) this.surchargePct = num;
    },
    toggleShowPrices() { this.showPrices = !this.showPrices; },

    // ---- payment ----
    openCustomerDisplay() {
      const url = this.$router.resolve('/customer-display').href;
      window.open(url, 'mentorCustomerDisplay', 'width=900,height=650');
    },
    pay(method) {
      if (!this.items.length) { alert('Nothing to pay — this order is empty.'); return; }
      if (!window.confirm(`Take payment of € ${this.total.toFixed(2)} via ${method}?`)) return;
      alert(`Paid € ${this.total.toFixed(2)} via ${method}. Closing order.`);
      this.items = [];
      this.selectedIds.clear();
    },
  },
  mounted() {
    scopedStyle.mount();
    this.orderTime = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  },
  beforeUnmount() {
    scopedStyle.unmount();
    clearTimeout(this.tilePressTimer);
  },
  template: `
  <div class="app">

    <header class="action-bar">
      <div class="action-tabs">
        <button class="action-tab" @click="addGuest">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>
          Guest
        </button>
        <button v-for="g in guests" :key="g" class="action-tab guest-tab" :class="{ 'is-active': g === activeGuest }" @click="selectGuest(g)">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          Guest {{ g }}
        </button>
        <button class="action-tab" @click="addComment">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
          Comments
        </button>
        <button class="action-tab" @click="mixNotice">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/></svg>
          Mix
        </button>
        <button class="action-tab" @click="openModifiersForSelection">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/></svg>
          Modifiers
        </button>
      </div>
      <div class="action-bar__spacer"></div>
      <div class="action-bar__icons">
        <button class="icon-btn" title="Delco orders" aria-label="Delco orders" onclick="window.location.href='delco-orders'">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="5.5" cy="17.5" r="3"/><circle cx="18.5" cy="17.5" r="3"/><path d="M8.5 17.5H14l-2-6H8"/><path d="M15 6h2.5l1 5.5"/><path d="M11 11.5 14 17.5"/><rect x="2.5" y="5" width="6" height="5" rx="1"/></svg>
        </button>
        <button class="icon-btn" title="Open customer display" aria-label="Open customer display" @click="openCustomerDisplay">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
        </button>
        <button class="icon-btn" title="Menu" aria-label="Menu" @click="go('/menu')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <button class="icon-btn" title="Lock" aria-label="Lock" @click="go('/')">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        </button>
      </div>
    </header>

    <div class="order-info">
      <button class="icon-btn" title="Select all items" aria-label="Select all items" :class="{ 'is-active': allSelected }" @click="toggleSelectAll">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
      </button>
      <div class="order-info__item">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>
        <span><strong>{{ orderTime }}</strong><span class="sub">{{ orderContext.type === 'takeout' ? 'Take Out Order' : 'Dine-In Order' }}</span></span>
      </div>
      <div class="order-info__item">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 9h16M9 4v16"/></svg>
        <span><strong>{{ orderContext.orderId || '342' }}</strong><span class="sub">Order #</span></span>
      </div>
      <div class="order-info__item">
        <svg v-if="orderContext.type === 'takeout'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 12h20M4 12v6M20 12v6"/></svg>
        <span><strong>{{ orderContext.type === 'takeout' ? (orderContext.customer || 'Guest') : (orderContext.table || '1') }}</strong><span class="sub">{{ orderContext.type === 'takeout' ? 'Customer' : 'Table' }}</span></span>
      </div>
      <div class="order-info__item" v-if="orderContext.type === 'takeout' && orderContext.phone">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92Z"/></svg>
        <span><strong>{{ orderContext.phone }}</strong><span class="sub">Phone</span></span>
      </div>
      <div class="order-info__item">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        <span><strong>Kerry</strong><span class="sub">Server</span></span>
      </div>
      <button class="icon-btn" title="Hide served items" aria-label="Hide served items" :class="{ 'is-active': hideServed }" @click="toggleHideServed">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7Z"/><circle cx="12" cy="12" r="3"/></svg>
      </button>
      <div class="order-info__spacer"></div>
      <div class="badge-count" title="Guests">{{ guests.length }}</div>
      <button class="seat-pill" :class="{ 'is-active': groupMode === 'course' }" title="Toggle grouping by courses"
              @click="groupMode = groupMode === 'course' ? 'guest' : 'course'">123</button>
    </div>

    <main class="order-main">

      <section class="ticket">
        <div class="ticket__items">
          <div v-if="!items.length" class="ticket__empty">No items yet — tap something from the menu to start this order.</div>
          <div v-for="group in ticketGroups" :key="group.key" class="course-group" :class="{ 'is-collapsed': group.isCourse && group.collapsed }">
            <div v-if="!group.isCourse" class="course-head" @click="toggleGuestHeader(group.guestNum)">{{ group.headerText }}</div>
            <div v-else class="course-head is-collapsible" :class="{ 'is-accent': group.isAccent, 'is-collapsed': group.collapsed }" @click="toggleCourseCollapsed(group.headerText)">
              <span>{{ group.headerText }}</span>
              <span class="course-head__actions">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" title="Send course to kitchen"><path d="M4 19h16"/><path d="M6 19V9a6 6 0 0 1 12 0v10"/></svg>
                <svg class="course-head__chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
              </span>
            </div>

            <template v-for="item in group.rows" :key="item.id">
              <div v-if="item.isComment" class="item-row is-modifier" style="cursor:default;">
                <span class="name" style="color:var(--ink-600);">💬 {{ item.name }}</span>
              </div>
              <div v-else class="item-row" :class="{ 'is-served': item.state === 'served', 'is-hidden-served': hideServed && item.state === 'served', 'is-selected': selectedIds.has(item.id) }"
                   @click="toggleItemSelected(item.id)">
                <span class="name">
                  <svg v-if="item.allergen" class="warn" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><path d="M12 9v4M12 17h.01"/></svg>
                  <span v-if="item.qty > 1" class="qty-badge">{{ item.qty }}</span>
                  {{ item.name }}
                </span>
                <span v-if="itemRightSide(item).type === 'timer'" class="timer-tag">{{ itemRightSide(item).text }}</span>
                <span v-else-if="itemRightSide(item).type === 'price'" class="price">{{ itemRightSide(item).text }}</span>
                <span v-else-if="itemRightSide(item).type === 'guestTag'" class="guest-tag">{{ itemRightSide(item).text }}</span>
                <span v-else-if="itemRightSide(item).type === 'queuedTag'" class="queued-tag">{{ itemRightSide(item).text }}</span>
              </div>
              <div v-for="(m, mi) in (item.modifiers || [])" :key="item.id + '-mod-' + mi" class="item-row is-modifier">
                <span class="name">{{ m }}</span>
              </div>
            </template>
          </div>
        </div>

        <div class="ticket__totals">
          <div class="totals-row is-editable" @click="editDiscount"><span>Discount</span><span>{{ discountPct.toFixed(2) }}%</span></div>
          <div class="totals-row is-editable" @click="editSurcharge"><span>Surcharge</span><span>{{ surchargePct.toFixed(2) }}%</span></div>
          <div class="totals-row"><span>Subtotal</span><span>€ {{ subtotal.toFixed(2) }}</span></div>
          <div class="totals-row"><span>Advance payment</span><span>€ 0.00</span></div>
          <div class="totals-grand" @click="toggleShowPrices">
            <span class="label">Total</span>
            <span class="value">€ {{ total.toFixed(2) }}</span>
          </div>
        </div>

        <div class="ticket__toolbar">
          <button title="Add one" @click="toolAdd"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg></button>
          <button title="Remove one" @click="toolRemove"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M5 12h14"/></svg></button>
          <button title="Set quantity" @click="toolQty"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="7" width="18" height="10" rx="1"/><path d="M7 7v10M11 7v10M15 7v10"/></svg></button>
          <button title="Move to another guest" @click="toolSplit"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4 8.12 15.88M14.47 14.48 20 20M8.12 8.12 12 12"/></svg></button>
          <button title="More options" @click="toolMore"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/></svg></button>
          <button class="danger" title="Delete" @click="toolDelete"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg></button>
        </div>
      </section>

      <section class="categories-col">
        <div class="menu-nav">
          <button title="Back one level" aria-label="Back one level" :disabled="menuPath.length === 0" @click="menuBack">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
          </button>
          <span class="menu-nav__breadcrumb">{{ menuBreadcrumb }}</span>
          <button title="Search (not wired up in this demo)" aria-label="Search">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
          </button>
          <button title="Top level" aria-label="Top level" @click="menuHome">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9.5 12 3l9 6.5V21H3Z"/></svg>
          </button>
        </div>
        <div class="categories">
          <button v-for="(node, i) in currentMenuNodes" :key="i"
                  class="category-btn" :class="node.children ? 'category-btn--group' : 'category-btn--item'"
                  @click="openMenuNode(node)">
            {{ node.name }}
            <span v-if="!node.children && !node.shortcut" class="category-btn__price">€ {{ node.price.toFixed(2) }}</span>
          </button>
        </div>
      </section>

      <section class="quick-menu" :class="{ 'show-prices': showPrices }">
        <div class="quick-menu__tabs">
          <button v-for="tab in [\"Chef's Picks\", 'Wood-Fired', 'Sweets']" :key="tab"
                  class="quick-tab" :class="{ 'is-active': activeQuickTab === tab }" @click="selectQuickTab(tab)">{{ tab }}</button>
        </div>
        <div class="quick-menu__grid">
          <button v-for="item in quickCategoryItems" :key="item.name" class="food-tile"
                  @pointerdown="onTileDown(item.name)"
                  @pointerup="onTileUp(item.name)"
                  @pointerleave="onTileCancel"
                  @pointercancel="onTileCancel"
                  @contextmenu.prevent>
            <span v-if="item.allergen" class="allergen" title="Contains allergen">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><path d="M12 9v4M12 17h.01"/></svg>
            </span>
            <span class="food-tile__icon" v-html="iconFor(item.icon)"></span>
            <span class="food-tile__label">{{ item.name }}<span class="food-tile__price">€ {{ item.price.toFixed(2) }}</span></span>
          </button>
        </div>
        <div class="payment-row">
          <button class="pay-btn" @click="pay('Bank Card')">Bank Card</button>
          <button class="pay-btn pay-btn--cash" @click="pay('Cash')">Cash</button>
          <button class="pay-btn" @click="pay('Cash 50')">Cash<span>€ 50.00</span></button>
        </div>
      </section>

    </main>

    <footer class="bottombar">
      <div class="bottombar__group">
        <button @click="go('/orders')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg>
          Back
        </button>
        <button @click="go('/take-out-orders')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2 4 6v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6l-2-4"/><path d="M4 6h16"/><path d="M9 10a3 3 0 0 0 6 0"/></svg>
          Take Out Orders
        </button>
      </div>
      <div class="bottombar__group">
        <button @click="go('/banquets-reservations')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2h12l4 6-10 14L2 8Z"/></svg>
          Banquet
        </button>
        <button>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 8h10M7 12h4M7 16h4"/></svg>
          Payment
        </button>
        <button>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
          Guest Bill
        </button>
        <button class="primary">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
          Print
        </button>
      </div>
    </footer>

    <div class="modal-overlay" :class="{ 'is-open': itemDetailOpen }" @click.self="closeItemDetail">
      <div class="modal-card" v-if="detailItem">
        <div class="modal-card__body">
          <div class="detail-title">{{ detailItem.name }}</div>
          <div class="detail-allergens">{{ detailAllergenText(detailItem) }}</div>
          <div class="detail-weight">{{ detailItem.weight ? 'Weight: ' + detailItem.weight : '' }}</div>
          <div class="size-row" v-if="detailItem.sizes">
            <button v-for="s in detailItem.sizes" :key="s" class="size-btn" :class="{ 'is-active': s === detailSelectedSize }" @click="selectDetailSize(s)">{{ s }}</button>
          </div>
          <table class="nutrition-table" v-if="detailItem.nutrition" style="display:table;">
            <tr><th>Nutrition</th><th>Per 100g</th><th>Per serving</th></tr>
            <tr v-for="(v, k) in detailItem.nutrition" :key="k"><td style="text-transform:capitalize">{{ k }}</td><td>{{ v[0] }}</td><td>{{ v[1] }}</td></tr>
          </table>
          <div class="detail-description">{{ detailItem.description || 'No description on file for this item yet.' }}</div>
        </div>
        <div class="modal-card__footer">
          <button @click="closeItemDetail">Close</button>
        </div>
      </div>
    </div>

    <div class="modal-overlay" :class="{ 'is-open': modifierPickerOpen }" @click.self="closeModifierPicker">
      <div class="modal-card" v-if="modifierTarget">
        <div class="modal-card__body">
          <div class="detail-title">{{ modifierTarget.name }}</div>
          <div v-for="group in modifierTarget.modifierGroups" :key="group.title" class="modifier-group">
            <div class="modifier-group__title">{{ group.title }}</div>
            <div v-for="opt in group.options" :key="opt.name" class="modifier-option" :class="{ 'is-checked': modifierSelections.has(opt.name) }" @click="toggleModifierOption(opt.name)">
              <div style="display:flex; align-items:center;">
                <span class="modifier-option__check"></span>
                <span class="modifier-option__name">{{ opt.name }}</span>
              </div>
              <span class="modifier-option__price">{{ opt.price ? '€ ' + opt.price.toFixed(2) : 'Free' }}</span>
            </div>
          </div>
        </div>
        <div class="modal-card__footer">
          <button @click="confirmModifiers">Add to order</button>
          <button class="cancel-btn" @click="closeModifierPicker">Cancel</button>
        </div>
      </div>
    </div>

  </div>
  `,
};
