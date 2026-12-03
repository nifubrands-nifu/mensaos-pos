// Mentor POS — Legacy bridge view (Vue)
//
// Screens not yet converted to Vue in this pass still exist and
// fully work as the original static HTML/JS pages. Rather than a
// dead link, this shows a brief note and sends you to the real page.
// As each screen gets its Vue conversion, remove its entry from
// LEGACY_PAGES in router.js and it'll route to a real component
// instead of landing here.

export default {
  name: 'LegacyBridge',
  props: { page: { type: String, required: true }, label: { type: String, default: '' } },
  mounted() {
    // Auto-continue after a beat so this never feels like a dead end.
    this._t = setTimeout(() => { window.location.href = `../${this.page}`; }, 900);
  },
  beforeUnmount() {
    clearTimeout(this._t);
  },
  template: `
  <div class="route-loading" style="flex-direction:column; gap:14px;">
    <div>Opening {{ label || page }}…</div>
    <a :href="'../' + page" style="color:var(--sage-500); font-size:13px; text-decoration:underline;">
      Click here if it doesn't open automatically
    </a>
  </div>
  `,
};
