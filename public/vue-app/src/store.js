// Mentor POS — global store (Vue app)
//
// The static build kept small bits of cross-page state in
// sessionStorage (e.g. the signed-in staff name) because each screen
// was its own HTML document with no shared JS runtime. In the SPA,
// everything lives in one page for the whole session, so a single
// reactive object is simpler and works with Vue's reactivity — any
// component reading `store.staff` re-renders automatically when it
// changes, with no manual DOM updates.
//
// This intentionally is NOT Pinia — Pinia has a CDN build too and
// would be a fine swap later, but a plain reactive() is enough for
// what this app currently needs and keeps the CDN dependency list at
// exactly two scripts (Vue, Vue Router).

const { reactive } = Vue;

export const store = reactive({
  staff: null, // { id, name, role } once logged in

  // The order currently open in Order Screen, if any — set when
  // navigating in from Dine-in / Tabs / Take Out / By Waiter so the
  // Order Screen route doesn't have to re-derive it from query
  // params alone the way the static build's URLSearchParams did.
  activeOrder: null,

  isLoggedIn() {
    return !!this.staff;
  },

  setStaff(staff) {
    this.staff = staff;
  },

  logout() {
    this.staff = null;
    this.activeOrder = null;
  },

  setActiveOrder(orderContext) {
    this.activeOrder = orderContext;
  },
});
