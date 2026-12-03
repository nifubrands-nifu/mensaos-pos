// Mentor POS — root App component (Vue)
//
// :key="route.fullPath" is load-bearing, not decoration. Three routes
// (/tabs, /by-waiter, /take-out-orders) share one component
// (OrderGridView) differing only by a `mode` prop, and Order Screen
// gets revisited with different query strings (?table=, ?order=,
// ?type=takeout&customer=...) every time you open a different table
// or order. Without this key, Vue Router treats those as "the same
// component, just re-render it" and REUSES the existing instance —
// so data() never re-evaluates the new query string and mounted()
// never re-fires to reload data. That reuse is what was breaking
// navigation and making Order Screen look broken: it was silently
// showing whatever the *previous* table/order/mode had loaded.
// Keying on the full path (path + query) forces a real unmount +
// remount on every navigation, so each visit starts clean.
export default {
  name: 'App',
  template: `
    <router-view v-slot="{ Component, route }">
      <transition name="route-fade" mode="out-in">
        <component :is="Component" :key="route.fullPath" />
      </transition>
    </router-view>
  `,
};
