# Mentor POS — Vue Migration

## 🔧 Fixed: routing / Order Screen not updating between navigations

If you tested a prior version of this and saw stale screens or Order
Screen showing the wrong table/order — that was a real bug, now
fixed in `src/App.js`.

**What was wrong:** `/tabs`, `/by-waiter`, and `/take-out-orders` all
render the same component (`OrderGridView`, distinguished only by a
`mode` prop), and Order Screen gets revisited with a different query
string every time you open a different table or order
(`?table=`, `?order=`, `?type=takeout&customer=...`). Vue Router's
default behavior is to **reuse** a component instance when navigating
between routes that resolve to the same component — it treats it as
"same component, just update its props," not a fresh page. That
means `mounted()` never re-fires and `data()` never re-evaluates the
new route, so the screen kept showing whatever the *previous*
table/order/mode had loaded. That's exactly the "routing not working,
Order Screen not working" behavior.

**The fix:** `App.js` now keys the rendered component to
`route.fullPath` (path + query together):

```html
<component :is="Component" :key="route.fullPath" />
```

This forces a full unmount + remount on every navigation, even
between routes sharing a component, so each visit starts clean with
its own fresh `data()` and `mounted()` call. This is the standard,
documented fix for this exact class of bug in Vue Router.

If you still see stale data after pulling this update, it's worth
telling me exactly which screen → screen transition reproduces it —
there may be a second spot I haven't caught.

---

This is a full Vue 3 rewrite of the static HTML/JS build, running as
a single-page app in the browser. **No build step, no Electron, no
npm install** — Vue 3 and Vue Router 4 load from a CDN via plain
`<script>` tags in `index.html`, exactly the way the static build
already loads Google Fonts. Drop this folder on any static or PHP
host and it works.

## Running it

Same PHP backend as the rest of the project — nothing there changes.

```bash
# from the mentor-pos project root (not inside vue-app/)
php -S localhost:8000
```

Then open **http://localhost:8000/vue-app/index.html**. Routing is
hash-based (`#/menu`, `#/orders`, …) specifically so a plain PHP
server needs zero rewrite rules — there's no front controller to set
up. API calls use absolute paths (`/api/auth/login.php`, etc.), which
is why the server has to be started from the project root: it makes
`/api/...` resolve correctly no matter how deeply nested the Vue page
that called it is.

## ⚠️ Important caveat

I could not execute or render this in my own sandbox to test it the
way I've tested every other screen in this project — my sandbox's
network access is blocked, including to the CDN Vue and Vue Router
ship from (confirmed directly: a request to unpkg.com came back
blocked). Everything below has been syntax-checked (`node --check`
on every one of the 18 modules) and carefully reviewed against
documented Vue 3 / Vue Router 4 APIs — including a couple of bugs I
caught and fixed on review (a direct `store.staff` reference inside
a template, which Options API templates can't see since they only
render against the component's own exposed state; and a fragile
ad-hoc timestamp property for long-press detection, replaced with the
same timer-based pattern used elsewhere) — but it has **not been
visually verified**. Please open it in your own browser and let me
know what breaks. I'd rather tell you this plainly than imply it's
tested when it isn't.

## Status: every screen converted

All 14 screens from the static build are now real Vue components,
sharing one router, one reactive `store.js` (replacing the old
scattered `sessionStorage` calls), and one `api.js` fetch helper:

| Route | Component | Notes |
|---|---|---|
| `/` | LoginView | PIN pad, real auth POST, demo fallback |
| `/menu` | MenuView | Dashboard tiles, session check, logout |
| `/orders` | OrdersHubView | Quick Service / Dine-in / Take Out |
| `/dine-in` | DineInView | Floor plan, tap vs. long-press, table info modal |
| `/all-tables` | AllTablesView | Row-wrap/merge grid, same math as before |
| `/tabs` | OrderGridView (`mode="tabs"`) | Shared component — see below |
| `/by-waiter` | OrderGridView (`mode="by-waiter"`) | Shared component |
| `/take-out-orders` | OrderGridView (`mode="take-out"`) | Shared component |
| `/take-out-new` | TakeOutNewView | Name + phone intake form |
| `/out-of-stock` | OutOfStockView | Classifier drill-down + balance modal |
| `/banquets-reservations` | BanquetsReservationsView | Filters, sort, search, new B&R modal |
| `/kitchen-display` | KitchenDisplayView | Live per-second timers, courses/orders toggle, recipe modal |
| `/customer-display` | CustomerDisplayView | Self-playing take-out journey |
| `/order-screen` | OrderScreenView | The big one — see below |

**One architectural improvement over the static build**: Tabs, By
Waiter, and Take Out Orders were three near-duplicate files (same
sidebar + paginated grid, differing only in what identifies a card
and where data comes from). They're now one `OrderGridView.js`
parameterized by a `mode` prop — less code to maintain, same
behavior. `LegacyBridge.js` is still in the project in case a future
screen needs a temporary stopgap, but nothing currently uses it.

**Order Screen** (`OrderScreenView.js`) is the largest single file —
nested full-menu tree (groups → subgroups → items), quick-menu tabs,
guest/course ticket grouping with collapsible course headers, item
selection (single / per-guest / select-all) feeding a working
toolbar (qty ±, set quantity, split to another guest, delete),
modifier picker, tap-and-hold item detail with allergens/nutrition,
discount/surcharge editing, a price-visibility toggle, and payment
that clears the ticket. It reads `type`/`customer`/`phone`/`table`/
`order` from the route's query string (via `this.$route.query`,
Vue Router's reactive equivalent of the static build's
`URLSearchParams`) to support the take-out flow's named-order header.

## How the CSS scoping works

There's no SFC compiler here, so `<style scoped>` isn't available.
Several original pages reused the same class names (every screen had
its own unrelated `.app` wrapper, for instance) which would collide
if they all just landed in one global stylesheet. Instead, each
view's CSS is a plain string, injected as a real `<style>` tag on
mount and removed on unmount via `useScopedStyle.js` — so only one
view's rules exist in the document at a time, mirroring how each was
genuinely a separate, isolated HTML page before.

## What's next

- Wire `OrderScreenView` to a real `order_items` endpoint so payment
  and item changes persist instead of living only in component state.
- `OrderGridView`'s by-waiter and take-out modes still don't have
  dedicated create endpoints (`by-waiter` "new order" and take-out's
  card list are demo-only) — Tabs already round-trips through
  `api/tabs/create.php` for reference on the pattern to follow.
- Consider swapping the plain `reactive()` store for Pinia (also
  CDN-available) if state needs grow past what a single object
  comfortably holds.
