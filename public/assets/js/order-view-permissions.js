// MensaOS POS — Orders-section view permissions
// Fetches api/permissions/me and hides whichever of the four
// bottom-bar view buttons (Tabs / Floor Plan / All Tables / By Waiter)
// the signed-in staff member's role isn't allowed to switch to.
//
// If the API isn't reachable, every button stays visible — same
// "fail open to the static demo" fallback used elsewhere, since this
// is a view screen, not something the app should lock up on.

(function () {
  const BUTTON_SELECTORS = {
    tabs: '[data-view-permission="tabs"]',
    floor_plan: '[data-view-permission="floor_plan"]',
    all_tables: '[data-view-permission="all_tables"]',
    by_waiter: '[data-view-permission="by_waiter"]',
  };

  fetch('api/permissions/me')
    .then(res => {
      const contentType = res.headers.get('content-type') || '';
      if (!contentType.includes('application/json')) return null;
      if (res.status === 401) {
        window.location.href = '/';
        return null;
      }
      return res.json();
    })
    .then(data => {
      if (!data || !data.ok) return;
      Object.entries(BUTTON_SELECTORS).forEach(([view, selector]) => {
        const el = document.querySelector(selector);
        if (el && !data.views.includes(view)) {
          el.style.display = 'none';
        }
      });
    })
    .catch(() => { /* backend not running yet — leave all views visible */ });
})();
