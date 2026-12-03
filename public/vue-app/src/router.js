// Mentor POS — router (Vue app)
import LoginView from './views/LoginView.js';
import MenuView from './views/MenuView.js';
import OrdersHubView from './views/OrdersHubView.js';
import DineInView from './views/DineInView.js';
import OrderGridView from './views/OrderGridView.js';
import AllTablesView from './views/AllTablesView.js';
import TakeOutNewView from './views/TakeOutNewView.js';
import OutOfStockView from './views/OutOfStockView.js';
import BanquetsReservationsView from './views/BanquetsReservationsView.js';
import KitchenDisplayView from './views/KitchenDisplayView.js';
import CustomerDisplayView from './views/CustomerDisplayView.js';
import OrderScreenView from './views/OrderScreenView.js';
import { store } from './store.js';

const { createRouter, createWebHashHistory } = VueRouter;

// Every screen from the static build now has a real Vue component —
// no LegacyBridge entries left. If you ever add a screen that isn't
// ready yet, LegacyBridge.js is still there to bridge to a static
// page in the meantime.
const routes = [
  { path: '/', name: 'login', component: LoginView },
  { path: '/menu', name: 'menu', component: MenuView, meta: { requiresAuth: true } },
  { path: '/orders', name: 'orders', component: OrdersHubView, meta: { requiresAuth: true } },
  { path: '/dine-in', name: 'dine-in', component: DineInView, meta: { requiresAuth: true } },
  { path: '/all-tables', name: 'all-tables', component: AllTablesView, meta: { requiresAuth: true } },
  { path: '/tabs', name: 'tabs', component: OrderGridView, props: { mode: 'tabs' }, meta: { requiresAuth: true } },
  { path: '/by-waiter', name: 'by-waiter', component: OrderGridView, props: { mode: 'by-waiter' }, meta: { requiresAuth: true } },
  { path: '/take-out-orders', name: 'take-out-orders', component: OrderGridView, props: { mode: 'take-out' }, meta: { requiresAuth: true } },
  { path: '/take-out-new', name: 'take-out-new', component: TakeOutNewView, meta: { requiresAuth: true } },
  { path: '/out-of-stock', name: 'out-of-stock', component: OutOfStockView, meta: { requiresAuth: true } },
  { path: '/banquets-reservations', name: 'banquets-reservations', component: BanquetsReservationsView, meta: { requiresAuth: true } },
  { path: '/kitchen-display', name: 'kitchen-display', component: KitchenDisplayView, meta: { requiresAuth: true } },
  { path: '/customer-display', name: 'customer-display', component: CustomerDisplayView, meta: { requiresAuth: true } },
  { path: '/order-screen', name: 'order-screen', component: OrderScreenView, meta: { requiresAuth: true } },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({
  history: createWebHashHistory(),
  routes,
});

// Simple auth guard — mirrors what menu.js / order-view-permissions.js
// did per-page in the static build (redirect to login if not signed in).
router.beforeEach((to) => {
  if (to.meta && to.meta.requiresAuth && !store.isLoggedIn()) {
    return '/';
  }
  return true;
});
