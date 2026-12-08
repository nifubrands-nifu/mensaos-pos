# MensaOS POS (Laravel 12)

The MensaOS POS project — PIN sign-in, Orders section (Floor Plan, All Tables,
By Waiter, Tabs, Take-out), order open/close, action-level permissions and an
audit log — now running on **Laravel 12** (PHP 8.2+).

## Quick start

```bash
composer install
cp .env.example .env          # then edit DB_* (MySQL/MariaDB), or see the SQLite note below
php artisan key:generate
php artisan migrate --seed    # schema + permission catalogue + plugin registry ONLY. Floor, tables, menu and users come from the Back Office by sync.
php artisan db:seed --class=DemoWorldSeeder   # optional, local development/tests only: demo staff, floor, menu and 30 days of history
php artisan serve
```

Open **http://localhost:8000** and sign in with a demo PIN:

| Name   | Role    | PIN  |
|--------|---------|------|
| Kerry  | manager | 1234 |
| James  | server  | 2345 |
| Eugene | server  | 3456 |
| Lily   | server  | 4567 |

Local development only — change or delete these before using it for real.

**SQLite instead of MySQL:** in `.env` set `DB_CONNECTION=sqlite`, comment out the
other `DB_*` lines, and run `touch database/database.sqlite` before migrating.

The Vue single-page build is at **/vue-app/index.html**.

Tests: `php artisan test` (uses in-memory SQLite).

## Attendance and the POS gate

Employees clock in and out on **/attendance** (PIN, shared device). POS sign-in
then checks for an active attendance session; a correct PIN without one is refused
with "Please clock in first." The check also runs on every protected request, and
clocking out ends the employee's POS session straight away.

- Tables: `attendance_events` (immutable), `attendance_sessions`, `attendance_adjustments`.
- `App\Services\Attendance\AttendanceService::record()` is the single entry point, so a
  biometric Tool or the ZKTeco plugin can later feed it the same normalised event.
- **Clock in and sign in:** if a valid PIN is entered while not clocked in, the sign-in screen offers one button that clocks in (same service, same event, same sync) and signs in. Nothing else on the POS opens before a clock-in.
- **Offline:** a clock event is saved on this POS first and queued for the Back Office; the attendance page says how many are still waiting. Delivery repeats until accepted and the Back Office ignores repeats.
- `menu` no longer has Clock In/Out, Edit Attendance or Documents.
- Demo staff are clocked in by the seeder. Clock one out on attendance to see the gate.
- Clocking out with open orders: `POS_CLOCK_OUT_OPEN_ORDERS=warn|allow|block` (default `warn`).
- `attendance` identifies by PIN only and is rate-limited per IP. Restricting it to
  a registered station comes with Back Office stations (a later phase).

## Dashboard, permissions and audit (Phase 2)

- Every button in `menu` carries `data-action="<id>"`. The ids live in `config/pos.php`
  (`dashboard_actions`); `GET /api/dashboard/actions` returns each one as `enabled`, `disabled`
  (with a reason, shown as a tooltip and toast) or `hidden` for the signed-in employee. The browser
  only renders this; endpoints still enforce permissions themselves. A test keeps the registry and
  `menu` in sync.
- Lock signs out (open orders are untouched). There is no power or "Exit to Windows" button on the till screens.
- Every `/api` error is JSON `{ok:false, error, code, request_id}`, with an `X-Request-Id` header.
  Stack traces never reach the client.
- `permission_denied` is audited with request id and IP. Managers can read the trail at
  `GET /api/audit/events` (filters: `event_type`, `order_id`, `actor_staff_id`, `entity_type`,
  `entity_id`, `from`, `to`, `per_page` up to 100).
- **Upgrading from Phase 1:** run `php artisan migrate`, then
  `php artisan db:seed --class=PermissionSeeder` and `--class=StaffPermissionSeeder`
  (or `php artisan migrate:fresh --seed`) to pick up the new permission codes.

## Catalog and menu (Phase 3)

- The menu is data now: categories (a tree), items, size scales with per-size prices, modifier groups and
  options, quick menus, price lists and the out-of-stock list. `order-screen.js` no longer contains a menu,
  and `out-of-stock.js` no longer contains a demo list.
- Read-only API (any signed-in, clocked-in employee): `GET /api/catalog/menu` (tree plus quick menus, one round
  trip), `/api/catalog/categories`, `/api/catalog/quick-menus`, `/api/catalog/items/{id}`.
- There are no create or edit screens in the POS. Until Back Office exists, load a catalog with
  `php artisan catalog:import [file] [--check] [--prune]`. The default file is `database/catalog/menu.json`
  (built from the old hard-coded menu, and loaded by `db:seed`). The file is the whole menu: it is validated
  first, written in one transaction, and safe to re-run. `--prune` deactivates items and removes categories and
  quick menus the file no longer lists. Item names must be unique for now, because the Order Screen still looks
  items up by name.
- Prices: every item needs a price on the default list. A scheduled list (days and a time window, overnight
  windows allowed, higher `priority` wins) overrides it only while active and only for items it prices. The API
  returns the price and the `price_list_id` used, ready for Phase 4 to snapshot onto order lines.
- Out of stock: `GET /api/out-of-stock`, `PUT /api/out-of-stock/{item}` (`{"balance": null}` = fully out),
  `DELETE /api/out-of-stock/{item}`, `DELETE /api/out-of-stock`. Every change is audited (`oos_set`,
  `oos_cleared`). The Order Screen greys out listed items, refuses to add them, and refreshes the flags when you
  return to the tab. The server will enforce it on order lines in Phase 4.
- **Upgrading from Phase 2:** `php artisan migrate`, then `php artisan db:seed --class=CatalogSeeder`
  (or `php artisan catalog:import`).

## Order core (Phase 4)

Orders now live on the server. The Order Screen opens `order-screen?order=<id>`, renders what
`GET /api/orders/{id}` returns, and sends every change back as a command. Refresh, and you get the same ticket.
There is no demo ticket any more; the page with no order shows "No order is open".

**Rules the server enforces (never the browser):**
- Price, tax and totals: `TotalsService` is the only place money is computed (integer cents, half-up rounding:
  discount, then surcharge on the discounted amount, then tax; `POS_TAX_RATE` / `POS_TAX_INCLUSIVE` in `.env`).
  A line stores a snapshot of name, price, size and price list, so later catalog edits never change it.
- Stock, modifier min/max, sizes and fractional quantities (`F_EFA`) are validated per line.
- Only the owner, or someone with `F_AOT`, can edit an order.
- **Conflicts:** every change must carry the order's `revision`. A stale one gets `409 REVISION_CONFLICT` with the
  current order in the body, so two devices can never silently overwrite each other.
- **Retries:** send `Idempotency-Key: <uuid>` on any write. A retry replays the first result instead of creating a
  second line, order or print job. Keys are kept 24h (`php artisan idempotency:prune`, scheduled daily).
- One live order per table is a database rule (unique `active_table_id`).

**Endpoints** (all need a signed-in, clocked-in employee): `GET /api/orders/{id}`, `GET /api/orders/{id}/totals`,
`POST /api/orders/{id}/items`, `PATCH|DELETE /api/orders/{id}/items/{line}`, `POST .../comments`, `.../guests`,
`.../fire` (send to kitchen), `.../priority`, `.../adjustments` (discount/surcharge, `F_ID`), `.../hold`, `.../resume`,
plus `POST /api/orders/open`, `POST /api/orders/quick` (Quick Receipt, `ORDER_QUICK`) and `POST /api/orders/close`.

**Kitchen:** "Send" turns every new line into a sent one, starts its cook timer and queues a `print_jobs` row. The job
stays `pending` because no printer driver exists yet; nothing ever reports a print that did not happen. Sent lines
are locked; deleting one needs `F_DP` and a reason and is audited as `item_deleted_post_print`.

**Closing:** payments arrive in Phase 8. Until then an order with items can only be closed by someone holding
`ORDER_CLOSE_UNPAID` (managers), with a reason that is audited. An empty order closes freely. The payment buttons on the
Order Screen say so instead of pretending.

**Floor plan:** sections can set their own `flag_minutes` / `urgent_minutes`. The long-press table panel now shows real
reasons (open too long, items sent but not served after `pos.cook_flag_minutes`, unsent items, Top Priority).
Tabs and take-out show held orders; Quick receipt is on the dashboard under Service.

**Not in this phase:** printer hardware, payments, split/merge/transfer, the `printed` and `guest_bill_printed` order
states (the columns accept them; Phase 8 sets them), `cancelled` (reserved).

**Upgrading from Phase 3:** `php artisan migrate`, then
`php artisan db:seed --class=PermissionSeeder` and `--class=StaffPermissionSeeder` for the two new permission codes
(`ORDER_QUICK`, `ORDER_CLOSE_UNPAID`). The migration backfills guest rows and table links for existing orders.

## Advanced item entry (Phase 5)

Upgrading from Phase 4: `php artisan migrate`, then `php artisan catalog:import` (the demo menu gains ingredients, a pizza size scale, a burger, and two weighed items).

- **Modifiers** carry an absolute quantity per option (`modifiers: [{option_id, qty, half}]`; the old `modifier_option_ids` still works and means qty 1). Rows are stored as differences from the recipe: "no onion" is a row with qty 0, a double patty qty 2. Only units above the recipe quantity are charged. Groups have min/max; groups flagged `optional_for_all` appear on every item that has a recipe or modifiers. Tapping an item only interrupts for *required* groups (one step per group); optional choices are on the line's Modifiers button.
- **Display**: `POS_RELATIVE_MODIFIER_QTY` (default true) shows "No Onion / Extra Beef patty"; false shows "2× Beef patty".
- **Sizes** can be changed on unsent lines; options blocked at a size (`blocked_sizes` in the catalog) are refused (`BLOCKED_AT_SIZE`).
- **Build-your-own** (items sharing a `scheme`): per-half toppings (half price), two different items as halves (price = average of the two), base swap, reset. A half-and-half line reports `can_split_among_guests: false`.
- **Fractions**: `POS_FRACTIONAL_QTY` = `in_use` (needs F_EFA) | `not_in_use` | `weighed_only`. Weighed items always take a weight instead.
- **Weighed items**: gross weight minus container tare = net. Sources: scale, barcode, manual (manual needs F_EFA). No scale driver exists; a terminal bridge may provide `window.PosScale.read()`. Without one the Scale source reports `SCALE_CONNECTION_FAILURE`; `SCALE_HARDWARE_FAILURE`, `SCALE_UNSTABLE` and `SCALE_EMPTY` are distinct errors. Items flagged `adjust_weight` can be corrected after cooking (`POST orders/{id}/items/{line}/weight`, needs F_DP and a reason, audited); modifier edits are rejected on that path.
- **Mixes**: `POST /mix`, `/mix/{group}/ratios`, `DELETE /mix/{group}`. Members stay separate priced rows sharing `mix_group_id`; ratios are fractions of 1.
- **Courses**: only for table orders (`pos.courses.order_types`). 0 = VIP, 1..max; a number above the max folds into course 1 with a notice. Send releases VIP and course 1; later courses wait for **Fire next course**. The course strip and the by-course view are absent on other order types.
- **Stock**: at Send each line is written off from its recipe, adjusted by the modifiers actually served; containers are written off exactly as used (`stock_movements`). Deleting a still-queued line returns stock; a line already cooking stays written off. A counted out-of-stock balance runs down when sent.

Assumptions to confirm: half-and-half base price is the average of the halves; a half-topping costs 50%; a half topping counts as one choice toward a group's min/max.

## Guests, transfers and merges (Phase 6)

Upgrading from Phase 5: `php artisan migrate` (adds `guest_bills`, `deletion_reasons`, delete metadata on `order_items`, `merged_into_order_id` / `split_from_order_id` on `orders`, and the unique `order_tables.active_key` that enforces one live order per table). Then `php artisan test`.

New settings: `POS_SHOW_GUESTS` (default true) and `POS_GUEST_COUNT_LOCKED` (default true: changing the guest count needs F_CGC; a server without it asks a colleague for a PIN).

- **Split item** (`POST orders/{id}/items/{line}/split`): `mode` = `guests` (equal shares), `parts` (divisor 2-9, one portion per guest) or `unequal` (explicit quantities). Fragments carry copies of the modifiers; the last fragment takes the remainder so totals never drift. Smallest portion 0.001. Half-and-half, weighed, mixed and comment lines can only move whole.
- **Divide** (`POST /divide`): move chosen quantities, or "one of each" for selected lines, to a guest. The cap is returned as `divide.{requested, moved_each, cap, capped}`.
- **Guests**: set the count, delete a guest (delete their items or transfer them). Guest numbers are not renumbered.
- **Guest bills**: print for chosen guests; the order freezes (status `guest_bill_printed`). Bills are reconciled so they add up to the order total to the cent (the completing bill takes the remainder). Void needs F_CCB and a reason. Option `isolate` splits the billed guests into their own order.
- **Deleting sent items** needs F_DP (PIN accepted), a reason from `deletion_reasons`; reasons that write off stock require a type (house / waiter / employee). A kitchen-cancel print job is created if the item was not served.
- **Transfers**: waiter (F_COW, target must be clocked in with F_CHO), table (F_CMP when items were sent; with a waiter change also F_COW + F_AOT), grouped tables, tab to table and back, items to a new order (F_OMO) or to an existing one (guests are labelled with their origin).
- **Merge** (`POST /merge`): blocked while a guest bill is printed on either side; a manager confirms if either side has sent items; discounts and surcharges are cleared on both; the source is cancelled with `merged_into_order_id`.
- Quick receipts cannot take comments, splits or transfers.

Assumptions to confirm: the PIN stands in for the card swipe; customer binding and price categories arrive in Phase 7, so only discount fields are cleared on merge; the time-based service rule for grouped tables is not implemented; print jobs for guest bills and kitchen cancels stay `pending` (no printer driver).

## Discounts and pricing (Phase 7)

Upgrading from Phase 6: `php artisan migrate` (adds customers, coupons, price categories, discount presets, order/customer links, and columns on `discounts`, `orders`, `order_items`; the old order-level percentages are converted into ordinary rows), then `php artisan db:seed --class=DiscountSeeder` for the demo presets, coupon `100200`, a Student price category and three guests (cards 1000000001 Rita 10%, 2000000002 Sam student prices, 3000000003 Carl 5%, swipe only). Then `php artisan test`.

The footer button that used to say Print is now **Send**: it is the one button that sends new items to the kitchen (the duplicate arrow in the ticket toolbar is gone).

- **One engine.** Every discount, surcharge, coupon, flyer, price category, service charge and rounding is a row in `discounts`; a surcharge is a row with sign +1. `TotalsService` works the amounts out each time, in this order: lines, item-level rows, flyers, percentage discounts (stacked percentages add, capped at 100), cash discounts, surcharges (on the discounted amount), tax, rounding.
- **Stacking.** Percentage discounts combine only when both are marked stackable (`DISCOUNT_NOT_STACKABLE` otherwise). Cash discounts always stack and never take an order below zero.
- **Sources and permissions.** Pick a discount, coupon, flyer, price category, service charge: F_ID. Guest card (swipe): F_IDGC. Typed card number: F_IDGC + F_IDCN, or a confirming PIN from someone holding both; a card flagged "swipe only" always refuses typing. Find by name/phone behaves like the card path. Creating a guest in the POS (name, phone, optional card number) is the only master-data write; it needs F_IDGC. Off-schedule selling and per-line price lists: F_IPS.
- **Waiter's discretion** targets the selected items (marked with a `%` glyph) or falls back to the whole order; switch the kind off with `POS_ITEM_DISCRETION=false`.
- **Flyers**: N flyers need at least 2N qualifying units and make the N cheapest units free (`FL` code, `POS_FLYER_CODE`). A higher count replaces; a lower one must be removed first.
- **Service charge** (`POS_SERVICE_CHARGE=true`, rates in `config/pos.php`, table orders by default): added with the first item, switchable to the alternate rate, removable (and then it stays removed).
- **Rounding in the guest's favour** (`POS_ROUND_IN_GUESTS_FAVOUR=true`): a system row with no delete button. Tax is worked out before rounding.
- **Customers** bind one per order unless `POS_MULTI_BINDING=true`. Removing a guest removes every discount and price category tied to them.
- **Price categories** re-price all lines against the category's list and restore them when removed. Category lists should be inactive so the schedule never picks them (the seeder does this).
- **Off-schedule selling** forces a list for the whole order (unsent lines and new lines; sent lines keep their price) or for one line. The controls show only when you hold F_IPS and a list changed within `price_list_change_window_hours` (24), or the order already uses one. Every change is audited (`price_list_changed_off_schedule`).
- Discounts are blocked while a guest bill is printed (`DISCOUNTS_BLOCKED`). Merging clears discounts, guests and category prices; moving items takes their item-level discounts along; splitting a serving copies a percentage to each part, while a cash amount stays with the original portion.
- The Discount/Surcharge dialog is `window.openDiscounts()`; the Phase 8 checkout screen will call it with `{checkout: true}` which hides guest check-in.

Assumptions to confirm: stacked percentages add (not compound); flyer = N cheapest units free; discounts on a line cover its modifiers; the typed-card PIN stands in for the swipe; price-list "changed in a day" uses the list's `updated_at` (price edits by the back office must touch it); fiscal/sold-items exclusion of flyer items waits for reports.

## Payments and plugins (Phase 8)

Every payment method is a **plugin**: a folder under `plugins/<id>/` with a `plugin.json` manifest and a provider class. The core knows nothing about M-Pesa, Pesapal or Airtel; it asks the plugin to charge, asks again for the status, and passes callbacks through. Bundled: `cash`, `mpesa-daraja`, `pesapal`, `airtel-money`.

**Upgrade an existing install:** `php artisan migrate`, then `php artisan db:seed --class=PermissionSeeder`, `--class=StaffPermissionSeeder`, `--class=PluginSeeder`. The plugin seeder registers every folder (switched off) and switches Cash on the first time only. Optional `.env`: `POS_CURRENCY=KES`, `POS_CURRENCY_SYMBOL=KSh`.

**Using it:** managers open *Plugins* on the dashboard, enter a plugin's settings, press *Test connection*, then *Switch on*. On the order screen the *Pay* button lists the switched-on methods. Part payments are fine. The order closes by itself when payments cover the total. A mobile or card payment stays *pending* (the order is frozen) until the provider confirms by callback or by status check; the screen polls every 3 seconds and `payments:reconcile` (run by the scheduler every minute) settles anything left behind. Add `* * * * * php artisan schedule:run` to cron.

**Adding a plugin:** drop a folder in `plugins/` (or `php artisan plugin:install /path/to/folder-or-zip`), then install it on the Plugins page. Manifest keys: `id` (same as folder), `name`, `version`, `type` (`payment`), `class`, `namespace` (ends with `\`), `autoload` (default `src`), `config[]` (types `text|secret|select|number|boolean|url`), `actions[]`. The class extends `App\Plugins\AbstractPaymentProvider` and implements `tender()`, `charge()`, `status()`, `test()` (and `webhook()` / `action()` if needed). Plugin calls are guarded: a crash marks the plugin unhealthy and fails that one payment, never the POS.

**Callbacks:** providers call `https://<your-host>/api/webhooks/payments/<plugin>/<secret-token>` (shown on each plugin card; the token is per plugin). Daraja, Pesapal and Airtel need the POS reachable on a public HTTPS address; set it in the plugin's "Public address" setting. Callbacks are unsigned, so a success is only trusted after the plugin re-checks with the provider.

**Assumptions and limits:** the provider plugins were written from the providers' public docs and have not been run against live or sandbox accounts; Airtel's collection path and version are a setting for that reason. A manager PIN stands in for a manager card when cancelling a payment inside the first 60 seconds of someone else's attempt. A payment that succeeds after being cancelled is recorded as a late success and audited for review. Not yet built: refunds, till/shift reconciliation, payment reports, stock deduction, receipts. Several screens still show a hard-coded currency symbol (the order screen uses the setting).

## Till, refunds and payment reports (Phase 8b)

**Upgrade:** `php artisan migrate` (adds `till_shifts`, `cash_movements`, `refunds` and `payments.shift_id`). No new permissions: it uses `CASH_MOVEMENT`, `CASH_NO_SALE`, `CASH_CLOSE_TILL`, `CASH_CHANGE_CASHIER`, `REFUND` and `REPORTS_VIEW`, which managers already hold. Servers are asked for a manager's PIN when they try one of these.

**Cash register page** (`till`, reached from the dashboard's cash buttons):
- *Shift.* A cashier has one open shift. It opens by itself with their first payment, refund or cash movement; every payment and refund is stamped with it. Cash that should be in the till = opening float + cash sales + deposits - withdrawals - cash refunds. A deposit made before any sale acts as the starting float.
- *Deposit / Withdraw / No sale.* A withdrawal needs a reason and cannot exceed the cash in the till. No-sale needs a reason. All are audited.
- *Close till.* Enter the counted cash; the server stores expected, counted and variance. A count that is off needs a note. Closing is refused while one of the shift's payments is still waiting for the guest.
- *Change cashier.* Closes your shift with a count and opens the other (clocked-in) cashier's shift with that count as float.
- *X report* is the shift summary shown on the page (sales by method, movements, refunds, expected cash).

**Refunds** (`POST api/refunds`): only against a successful payment on a **closed** sale, never above what is left on that payment, with a reason, and with `REFUND` (or a PIN from someone who has it). Cash refunds are recorded and leave the till. A plugin may implement `App\Plugins\Contracts\SupportsRefunds` to send money back itself (only Cash does today). For every other method the POS refuses to pretend: the manager pays the guest back outside the POS and records it as *refunded manually*, which is flagged in the ledger, the audit log and the report. Refunds never reopen an order.

**Payments report** (`GET api/reports/payments?from=&to=`, `REPORTS_VIEW`): sales, refunds and net by method and by cashier, failed payments, manual refunds to check, and the till variance of shifts closed in the period. Built from the payment and refund ledgers only; periods are whole days in the app timezone, up to 93 days.

**Not built:** refunds through Daraja/Pesapal/Airtel (their reversal APIs are not wired), printing the X report on a receipt printer, a Z report across all cashiers, tips, stock return on refund, and reports beyond payments.

## Kitchen and customer displays (Phase 9a)

**Upgrade:** `php artisan migrate` (adds `order_items.ticket_id/cooking_at/served_at`, `print_jobs.bumped_at/bumped_by_staff_id`), then `php artisan db:seed --class=PermissionSeeder` and `--class=StaffPermissionSeeder` for the new `KITCHEN_VIEW` permission (managers and servers get it; assign it to kitchen staff by hand until the Phase 11 permission screen exists). Optional `.env`: `POS_KITCHEN_TARGET_MINUTES=12`.

**Kitchen display** (`kitchen-display`, `api/kitchen/*`): a ticket is the kitchen print job created when the order screen presses *Send*; its lines are the ones just sent. Tap an item to move it queued -> cooking -> served (tap again to step back); *Bump* serves the whole ticket, and *Recall* (last hour) puts it back to queued. A ticket whose items are all served leaves the board by itself. The order screen and the floor plan read the same item statuses, so cooking and served show there without a second source of truth. The timer counts down from the target (half for Top Priority orders) and turns warning/overdue colours. Courses view groups lines by course and shows "Coming: Main (2)" for courses the waiter has not fired yet; Orders view is the flat fire order. Deleting a sent item raises a red *cancelled* strip until the kitchen presses *Seen*. The recipe button shows the item's stock recipe scaled to the ticket quantity (cook time and prep notes are not stored anywhere yet, so they say "Not recorded"). The kg button on a flagged weighed item lets the chef correct the cooked weight with the same rules as the order screen (reason, `F_DP` or a PIN from someone holding it); the price follows. The "plan" tab shows items sent today by hour, not a forward plan.

**Customer display** (`customer-display.html`, `api/display/current`): shows the order the signed-in register touched last (or `?order=ID`): welcome, then items and total as they are added, then after payment the real kitchen status as Received / Preparing / Ready. Open it on the second screen in the same browser profile as the register. It only ever shows the signed-in employee's own orders.

**Assumptions and limits:** one kitchen station (no routing of items to bar/grill/pastry); items sent before this phase get a ticket of their own per order the first time the board loads; waiters have no "mark served" button, the kitchen does it; the timer target is global, not per item; kitchen sound alerts and printing are not built.

## Service modules (Phase 9b)

**Upgrade:** `php artisan migrate` (adds `reservations`, `companies`, `messages`, `barcode_jobs`, `customers.company_id/email/notes`, `staff.hourly_rate`, `items.barcode`, and delivery columns on `orders`), then `db:seed --class=PermissionSeeder` and `--class=StaffPermissionSeeder` for the new permissions `RESERVATION_MANAGE`, `GUEST_MANAGE`, `BARCODE_MANAGE`, `DELIVERY_MANAGE` (managers get all four; servers get reservations and delivery). `F_VPSD` stays out of every default bundle: grant it by hand to whoever may see wages and sales figures.

- **Banquets and reservations** (`banquets-reservations.html`, `api/reservations`): book a party for a date and time against one or more tables/rooms; two live bookings cannot hold the same table at overlapping times. The status line is derived by the server from the clock: *Late for N min!* (start passed, nobody seated), *Time to set the table!* (within 90 minutes), *Time is running out.* (seated party near the end of its slot), *Active*. *Seat now* opens an order on the booked tables (or a tab for a table-less banquet). Cancelling a prepaid booking needs a reason; the prepaid amount is only a note, it is not a payment and the POS does not refund it.
- **Delco orders** (`delco-orders.html`, `api/delivery`): a delivery order is a take-out order with `fulfilment = delivery`, an address and its own status (new, dispatched, delivered), so items, discounts, kitchen and payments all work as for any order. Dispatch needs a courier and items already sent to the kitchen. No delivery fee, zones or driver tracking.
- **Guest list and companies** (`guests.html`, `api/guests`, `api/companies`): customers with phone, card number, discount percent and company; changing discount terms also needs F_IDGC (or manager). Everyone can read; `GUEST_MANAGE` edits.
- **My page and messages** (`team.html`, `api/me/personal`, `api/messages`): hours today and this month from attendance; with F_VPSD also today's sales figure and wages (hourly rate x hours this month, before deductions; the rate is set directly in `staff.hourly_rate` until the Phase 11 staff screen). Messages go to one or more colleagues, each with their own read state; you can only read your own.
- **Personal sales figure:** shown on All Tables and By Waiter only to F_VPSD holders, rounded down to 100 (`pos.sales_figure`), by order totals (default) or by item lines (`POS_SALES_FIGURE_BASIS=item`). Everyone else sees no amount.
- **Barcodes** (`barcodes.html`, `api/barcodes`, `GET api/catalog/barcode/{code}`): set a code per item (4-40 characters, unique, EAN-13 check digit verified), then print labels. The quantity must be typed twice. Labels are drawn in the browser as Code 128 and sent to the browser's printer; the job stays *pending* until a person presses "They came out" or "Failed". Test one printed label with your scanner before a big run. The lookup endpoint returns the item for a scanned code; the order screen does not yet listen for scanner input.

**Not built:** reservation reminders/SMS, deposits taken through the payment plugins, banquet menus, delivery fees and zones, group messages with threads, attachments, wage periods and payslips, label layouts other than 50 x 30 mm.

## Tools and devices (Phase 10)

**Tools page** (`tools.html`, permission `DEVICE_MANAGE`, in the manager bundle): add devices, test them, print a test slip, give each a job
(kitchen printer, receipt printer, label printer, cash drawer, display, scanner, scale, payment terminal, biometric reader), see what is
waiting to print, see what is waiting to be reported to the tax authority, link staff to reader enrolment numbers, and see plugin health.
The Plugins and Tools buttons on the menu show a small health badge.

**Printing is real.** Receipts are built with [mike42/escpos-php](https://github.com/mike42/escpos-php) (run `composer update`; it needs the intl, zlib and json PHP extensions) and sent over TCP (port 9100) by our own transport, so timeouts and retries stay under the POS's control. Each device has a profile setting (default, simple, SP2000) for printers whose code pages misbehave. A `print_jobs` row is `printed` only after the bytes were written
to the printer. Otherwise it stays `pending`, retries with growing delays (5 s, 15 s, 1 min, 3 min, 10 min, 30 min), and after six tries becomes
`failed` with its last error, visible on Tools with a Retry button. `php artisan print:work` (scheduled every minute) does the retrying, so the
scheduler must run (`* * * * * php artisan schedule:run`). Kitchen tickets older than 30 minutes are not printed late automatically. Kinds
printed today: `kitchen`, `kitchen_cancel`, `guest_bill`, `receipt` (queued when a sale closes and a receipt printer is assigned). With no
printer assigned the job just waits, and the kitchen screen still works.
A cash sale and a "No sale" kick the drawer through the assigned device; the No-sale response carries `drawer.ok` so the screen can say whether it opened.

**Reachability.** The POS server must be on the same network as the printers (or have a route to them). A cloud-hosted server cannot reach a
LAN printer; run the POS on site or put an agent on site that reports in with `POST api/devices/heartbeat` (token shown per device in the database).
Scanners, scales, displays, payment terminals and biometric readers are registry-only for now: they can be registered, assigned and monitored by heartbeat,
but the server does not drive them.

**Plugin types.** `plugin.json` `type` may now be `payment`, `fiscal` or `attendance` (`App\Plugins\Contracts\{PaymentProvider,FiscalProvider,AttendanceSource}`,
with `AbstractFiscalProvider` and `AbstractAttendanceSource` as bases). Every call into plugin code is guarded: a plugin that throws becomes an unhealthy plugin, never a broken sale.

**Fiscal (eTIMS).** With a fiscal plugin enabled, every sale that closes by payment gets a `fiscal_receipts` row and is submitted after the sale is committed.
Failures retry (30 s up to 12 h, eight tries); a rejection waits for a person (Tools, Retry). `submitted` is set only when the plugin returned ok.
**The bundled `etims-vscu` plugin is a skeleton:** the KRA message format and signing are not implemented, so it refuses every receipt and says so.
Build it from KRA's published specification and test it against their sandbox before enabling it for real. Refunds do not create credit notes yet.
Confirm with your compliance contact whether fiscal receipts are legally required at go-live.

**ZKTeco attendance.** The `zkteco-adms` plugin answers the reader's ADMS push protocol on `/iclock/cdata` and `/iclock/getrequest`.
Point the reader's server address at this POS, register it under Tools as a *Biometric reader* with its **serial number**, and link each person to the
number they are enrolled under on the reader. Records become normalised events through `AttendanceService::record(..., 'ZKTECO')`; every record is kept
once in `attendance_device_events` (a re-sent record is ignored; an unknown enrolment number is logged, never guessed). Time is read in the plugin's
time zone setting. PIN attendance never depends on this plugin. Readers are recognised by serial number only, so expose `/iclock/*` to the local network only.
This protocol handling is written from the public ADMS description and has not been tried against real hardware. A reader clock-out is recorded even if the
person still has open orders, because a reader cannot ask for confirmation.

## Troubleshooting migrations

If `php artisan migrate` stopped part-way (MySQL can't roll back DDL), the migrations now
skip tables that already exist, so running `php artisan migrate` again finishes the job.
On a development database you can start clean with:

```bash
php artisan migrate:fresh --seed   # drops EVERY table in the configured database
```

`db:seed` before `migrate` finishes now stops with a clear message instead of a SQL error.

## How the old project maps onto Laravel

| Original                                   | Now                                                         |
|--------------------------------------------|-------------------------------------------------------------|
| `database/schema.sql`, `migration_001_*.sql` | `database/migrations/*` (one migration per slice)           |
| `database/seed.php`, `seed_v2_permissions.php` | `database/seeders/*` (`php artisan db:seed`, idempotent)   |
| `api/*.php` endpoints                      | `routes/web.php` → `app/Http/Controllers/Api/*`             |
| `api/bootstrap.php` helpers                | middleware `auth`, `view.access:<view>`, `permission:<CODE>` |
| `api/orders/_helpers.php`                  | `app/Services/OpenOrders.php`                               |
| `api/audit.php` `log_event()`              | `app/Services/AuditLogger.php`                              |
| `api/permissions.php` role→views map       | `config/pos.php` (`role_views`)                             |
| `api/config.php` DB settings               | `.env` (`DB_*`)                                             |
| PHP `$_SESSION` login + PIN throttle       | Laravel session auth (`Staff` model, `pin_hash` as password) |
| `index.html`, `*.html`, `assets/`, `vue-app/` | `public/` (unchanged, served as static files)              |

API paths are the same as before **without the `.php` suffix**, e.g.
`POST /api/auth/login`, `GET /api/tables/floorplan`, `POST /api/orders/open`.
All responses keep the `{ "ok": true|false, "error": "..." }` shape.

### Things that changed on purpose

- **CSRF protection.** API routes run in Laravel's `web` stack, so POSTs need a CSRF
  token. `public/assets/js/csrf.js` (loaded first on every page) wraps `fetch()` and
  sends `X-XSRF-TOKEN` automatically. Any new page that calls the API must include it.
- **Permissions fail closed.** The old `has_permission()` allowed everything if the
  permissions table was missing. Migrations always create it now, so a staff member
  without `F_CHO` really gets a 403 on opening orders/tabs.
- **Time maths in PHP, not SQL.** `minutes_open` is computed with Carbon instead of
  MySQL's `TIMESTAMPDIFF`, so it works on SQLite/PostgreSQL too, and `opened_at` is
  set by the app (not the DB clock) so both sides use the same timezone (`APP_TIMEZONE`).
- The `orders` "table-or-tab" CHECK constraint is applied on MySQL/MariaDB/PostgreSQL
  (SQLite can't add it after creation).
- Existing PIN hashes made by PHP's `password_hash()` (bcrypt) still verify.

### Not ported

`schema_v2.sql` was always a separate target schema for review, not the live one, so
it isn't a migration. It and the other original files are kept for reference in
`docs/legacy/` (original PHP API, SQL, migration notes, Vue README) — including the
roadmap for the next phases (order guests, discounts, price lists, order-item endpoints).

## Layout

```
app/Http/Controllers/Api/   Auth, Table (floorplan/all tables/by waiter), Tab, Takeout, Order
app/Http/Middleware/        EnsureViewAccess, EnsurePermission
app/Models/                 Staff, Section, RestaurantTable, Order, OrderItem, OrderGuest, Discount, Permission, AuditLog
app/Services/               OpenOrders, AuditLogger
config/pos.php              status thresholds, role→views, permission catalogue + role bundles, login throttle
database/migrations|seeders
public/                     static POS screens, assets/, vue-app/
tests/Feature/              auth, order views, order lifecycle
```

## Phase 10b: printers, Send flow, kitchen and courses

- **Printer dropdown.** Tools → Add printer lists every printer installed on the POS machine
  (via CUPS: `lpstat`/`lp`), plus "Network printer" and "Find network printers". Role dropdowns
  also list installed-but-not-yet-added printers. CUPS only *spools* the job, so "sent" means
  queued, not confirmed printed. On Windows servers, use a network or shared printer.
  Receipts are built with `mike42/escpos-php` (run `composer update`).
- **Send** returns to the floor plan (tab list / take-out list) straight away.
- **Guest Bill → Print bill** bills all unbilled guests (or choose guests). The table turns
  **gold**; once every sent item is bumped it turns **green**. The latest event wins; a new
  bill or an unserved item flips it back.
- **Kitchen bump:** whole order, selected items, or one item (tick to bump, tick again to undo).
- **Course firing:** waiters and the kitchen can fire a course. Firing course N also releases
  earlier waiting courses. Table orders only.
- **Comments belong to items.** A comment is a child row of the item: it prints and shows
  with the item, and is deleted with it. Notes can only be added to unsent items.

### Open orders and Closed orders

Cash register → **Open orders** / **Closed orders** open one screen (`order-lists.html`, switch with the
Open/Closed toggle). Open shows every live order, refreshing every 20 s; tap one to open it. Closed shows
today's closed orders by default (pick a period), with how each was paid, unpaid closes and refunds, and a
panel with the items and payments. **Refund…** jumps to the till with that order already looked up.
Search by order number, table, tab or phone, and filter by type or employee. Employees see only their own
orders unless they hold F_AOT, REPORTS_VIEW or REFUND (or are managers). The screen is read only.

### Clean addresses (no `.html`)

The screens live in `resources/pages/` and are served by `routes/web.php` at `/menu`, `/till`,
`/order-screen` and so on; `/` is the PIN sign-in. `name.html` addresses redirect (301, query string
kept). To add a screen, drop `name.html` into `resources/pages/` and link to `name`. Page files are
no longer in `public/`, so they cannot be opened by their file name. After deploying, run
`php artisan route:clear` (and `route:cache` if you cache routes).

### POS pop-ups

`public/assets/js/core/pos-modal.js` replaces the browser's alert / confirm / prompt with touch-sized
modals (`PosModal.confirm`, `.alert`, `.number` with an on-screen keypad, `.text` with quick-pick chips and an
optional on-screen keyboard, `.pin` with a masked keypad). Deletions use a red confirm whose safe button has
focus, so a stray Enter never deletes. Any remaining `alert()` is redirected to the same modal. Load it after
`csrf.js` on every page.

### Sign-in screen notices

The cards on the sign-in screen come from `GET api/notices/login` (public, throttled, no names, phone numbers
or amounts). It combines: manager **announcements** (Service → Announcements, permission `NOTICE_MANAGE`; optional
start and end, importance, and a "show on sign-in" switch), **today's bookings** from Banquets & reservations
(late ones are flagged and listed first), and a **licence** notice. Set `POS_LICENSE_EXPIRES=YYYY-MM-DD` to show
the licence line in the footer (it turns into a warning 30 days before and when expired); leave it empty to show
none. The screen refreshes every minute and never blocks signing in if the feed cannot be reached. Existing
installs: `php artisan migrate` adds the table and gives `NOTICE_MANAGE` to everyone who holds `PLUGIN_MANAGE`.

When the till is connected to a Back Office that requires a licence, the licence state comes from the Back Office heartbeat and replaces that setting. The end date is stored, so the footer keeps counting down (valid, then grace, then expired) while the till is offline. A warning shows 7 days before the end; a licence in grace or expired shows a notice. The till only warns: sales are never blocked. Email and WhatsApp reminders are sent from the Admin portal, not from the till.

### Coloured menu and the touch payment screen

**Menu.** Each section has its own hue (Team teal, Guests purple, Service blue, Cash green, Employees amber) and
every button is a tinted touch tile with a coloured edge. The cash buttons are coloured by meaning: red closes
the till, green deposits, amber withdraws, and so on. Recolour a button with one line:
`[data-action="x.y"]{--hue:#…; --tint:#…; --ink:#…}` in `resources/pages/menu.html`.

**Payment screen** (`public/assets/js/core/pay-screen.js`, opened by Pay and Cash on the order screen). Full screen.
Left: total, what is already paid, balance due, live change or "short by". Right: one big tile per payment method
the server offers (plugins), the amount for this payment (full balance, 1/2, 1/3, 1/4, or typed), the fields the
method needs, and a calculator (digits, 00, ., +, backspace, clear; `500+200` adds notes together). Cash shows quick
amounts (exact, round-ups and notes). Phone numbers use the keypad, other text such as email opens the
on-screen keyboard. A physical keyboard works too (Enter pays, Esc closes). After a part payment the screen
opens again on the balance that is left. The screen only collects the choice: the server still decides whether
anything is paid and closes the order.

### All Tables is live

The board has no demo data and no placeholder cells any more. It reads `api/tables/all_tables` and refreshes every
15 s (and when the tab regains focus). Each table shows its label and how long it has been open; colour is the
state: sage = being served, amber = waiting long, red = urgent, grey = nothing ordered, **gold = bill printed,
green = everything served**. A strip under the top bar counts them and totals what is open. Tap a table to select it:
the bar at the bottom (and the top bar) offer **Open order**, **Print bill**, **New waiter** (only clocked-in waiters)
and **New table** (only free tables). Changes use the order's current revision, ask for a manager's PIN when the
server requires one, and reload the board afterwards. If the server cannot be reached the board says so and keeps the
last data instead of inventing any.

The top bar is shared by All Tables, By Waiter, Tabs, Take-out and the Floor Plan (`core/floor-chrome.js`): the signed-in
employee, their open till shift and the cash expected in it, and the number of bookings still to come today (red when
one is late; hidden for staff without `RESERVATION_MANAGE`). Pages are served with the venue currency
(`POS_CURRENCY_SYMBOL`) written in as `window.POS.currency`, so no screen hard-codes a currency sign.
The old "Pay to waiter" and "Deletion" buttons were removed because nothing stood behind them.

## Phase 10i — Order buttons on All Tables, By Waiter, Tabs and Take-out

Pick an order (tap a card or table; double-tap opens it), then use the top bar:

- **Open** – the order screen.
- **Pay Order** – opens the order screen straight on the touch payment screen (`?pay=1`). Works after the guest bill is printed.
- **Guest Bill** – prints the bill for that order and locks it (table turns gold).
- **Delete** – *voids* the whole order: `POST api/orders/{id}/void` with a reason (min 3 characters). Needs the `ORDER_VOID` permission (managers; migration grants it to anyone who could already close unpaid). Without it a manager can type their PIN. Paid orders are refused (refund first). Kitchen tickets are cancelled and stock restored. Voided orders keep their record, leave sales figures, and show as "Voided" in Closed orders.
- **Transfer** – table → another table or a tab; tab → a table; any order → combine with another order, or give to another waiter.

All five are one shared module, `public/assets/js/core/order-actions.js`. Note: By Waiter, Tabs and Take-out still fall back to demo cards when the API is unreachable (demo cards cannot be selected).

### Product search (order screen)
The magnifier above the menu opens a dark search modal: live results as you type, an on-screen keyboard (Shift, Erase all, Enter), Search and Cancel. A physical keyboard also works. Tap a result to add it exactly like a menu tile (out-of-stock, weighed items and required choices behave the same). Search runs on the menu already loaded, so it is instant. Code: `public/assets/js/core/product-search.js`.

## Phase 10k — Reservations: floor-plan tables, deposits, banquet menus, credit accounts

**Tables.** In the booking window, "Choose on floor plan" opens the real floor plan with a tab per section (Main hall, Terrace…). Tap tables in any section, then OK; the booking shows "Main hall T2, Terrace T8". Tables already booked for that time are hatched and cannot be picked; tables busy right now are dashed. Seat count is checked against the party (a warning, not a block).

**Advance payment (deposit).** Take it when booking or later from the booking card. Cash goes into the till (a cash-in movement); card, mobile and bank need the slip or reference (the POS records it; it does not charge the card itself). Ledger: deposit / spent on bill / refund; the list shows what is still held.
- At payment time the order screen offers **Advance deposit** as a payment method: it spends the held deposit up to the bill. If the bill is bigger the guest tops up by any normal method; the order closes when covered.
- If the bill is smaller, the leftover is refunded from the booking card. Refunds need the `REFUND` right (or a manager PIN) and a reason, and are only possible once the booking is cancelled or its bill is settled. Cash refunds come out of the till.
- A payment made from a deposit cannot be refunded as a sale (refund the booking deposit instead).

**Banquets.** Pick the menu on the booking (items from the menu, or start from a saved **special menu**; per-guest quantities scale to the party size) and save your own special menus. When the party is seated the menu lines go onto the order, unsent, for the host to send. Deposits and full settlement work exactly as above. Banquets can also carry a company.

**Company credit accounts** (menu → Guests → Credit accounts). Anyone who manages bookings can request an account; it is unusable until someone with `CREDIT_APPROVE` (or their PIN) approves it and sets the limit and terms. Putting a bill on account (payment screen → "On company account") needs `CREDIT_CHARGE` (or a PIN) and an approved account; going over the limit needs `CREDIT_APPROVE`. Record the company's payments on the page (cash enters the till). Statement shows bills and payments with a running balance.

New: permissions `CREDIT_APPROVE`, `CREDIT_CHARGE` (migration grants them to anyone who can already close unpaid), tables `reservation_payments`, `reservation_items`, `banquet_menus`, `banquet_menu_items`, `credit_accounts`, `credit_entries`, column `reservations.company_id`. The old free-typed "Prepaid" box is gone: `prepaid` is now derived from the deposit ledger.
Reports note: deposit and on-account payments appear as their own payment methods; the cash for a deposit is counted in the till on the day it is taken.

## Phase 10l — By Waiter, Tabs and Take-out are live

All three now run on one module, `core/waiter-board.js`, and read only from the server (`api/tables/by_waiter`, `api/tabs/list`, `api/takeout/list`). Removed: the demo waiters and orders, the fake "+" that added a pretend order, and the silent fall-back to demo data when the server was unreachable.
- Refreshes every 15 s and when the window regains focus (paused while a dialog is open). The waiter and page you are on, and the order you picked, stay put.
- If the server cannot be reached the screen says so with "Try again"; after a first load it keeps the last data and shows a banner.
- Cards show the table / tab name / customer (with phone), opened time and how long it has been open, items, total, "On hold", and the gold (bill printed) / green (all served) colours. The three list APIs now return `tone`, `guest_count`, `item_count`, `issues` and `waiter_id` (tone logic moved to `App\Services\OrderTones`, shared with All Tables).
- "+" appears once, after the last order: By Waiter → floor plan; Tabs → name it and the tab is opened on the server; Take-out → the new take-out form.
- The sidebar amount is the open total for Tabs and Take-out, and the personal sales figure (F_VPSD holders only) for By Waiter.

## Phase 10m — Till shifts: open with a float, payments wait for it, closing clears open orders, Staff to pay

**Opening.** A shift no longer opens by itself. Till → *Open shift* asks for the **opening amount** (0 if none) and, when it is above 0, a **comment** saying what it is (Float, Change fund, Carried over…). Needs `CASH_OPEN_TILL` (servers and managers have it; otherwise a PIN). The comment shows on the till card and in the audit log (`till_opened`). A cashier who is handed the till gets "Handed over from <name>".

**Before a shift is open.** Servers can still take orders and send them to the kitchen. Anything that touches money is refused with `NO_OPEN_SHIFT` (HTTP 409): payments of every kind (till methods, advance deposit, company account, house account), refunds, cash movements, deposits taken on bookings. The order screen's Pay button offers to open the shift first.

**Closing.** `GET api/till/close-check` lists the open orders that stop the close (where, server, status, balance). A server sees their own; a manager (or anyone with `F_AOT`) sees the whole venue's. Empty orders don't count. Each order is dealt with by:
- **Carry over** (`SHIFT_CARRY_ORDERS`, or a PIN): the order stays open for the next shift (`orders.carried_from_shift_id`), shown on the till card, and is listed again when that shift closes.
- **Staff to pay** (`HOUSE_ACCOUNT_CHARGE`, or a PIN): the balance is settled to the responsible server's staff account as employee debt (a `house` payment, so the order closes and prints/reports like any other). A server with no staff account is reported per order; the rest carry on.
`POST api/till/resolve-orders {orders:[{order_id, action: carry|staff}], authorizer_pin?}` returns a result per order. `close` and `handover` both refuse with `OPEN_ORDERS` (and the `pending` list) until nothing is left.

**House accounts** (page `/house-accounts`, menu → Cash → House accounts, `HOUSE_ACCOUNT_MANAGE`; Back Office in Phase 11 will host it). Kinds: *Staff to pay* (one per employee, "Create staff accounts for everyone"), *Complimentary* (bills given away, never repaid), *Other*. Optional debt limit (going over needs `HOUSE_ACCOUNT_MANAGE`). Repayments: taken from wages (no cash) or cash into the till. Statement with running balance. On the pay screen: **Staff to pay / house account** (defaults to the order's server). A house payment cannot be refunded as a sale.

Tables: `house_accounts`, `house_account_entries`; columns `till_shifts.open_note/opened_by_id`, `orders.carried_from_shift_id/carried_at`. Upgrading: existing installs have no open shifts afterwards, so each cashier opens one before the first payment. Tests: `PosApiTestCase` opens a float-0 shift for everyone unless `$openTills = false`.

## Phase 11a — Stand-alone POS that syncs with Back Office
The POS stays a complete stand-alone application. With `POS_SYNC_URL` / `POS_SYNC_TOKEN` / `POS_TERMINAL_CODE` set (`.env.example`), it syncs with the separate Back Office app (`mentor-backoffice-laravel`, contract in `docs/SYNC_CONTRACT.md`). Leave them empty and nothing is queued or sent.

- **Journal (POS → back office).** Closed and voided orders, successful payments and refunds, till shifts (open/close) and cash movements are written to the local `sync_outbox` in the same database as they happen, with stable ids (`payment.succeeded:17`). `sync:run` sends them in batches; accepted and duplicate events are marked sent, malformed ones are marked rejected and never block the queue, and a failed send simply leaves them queued. Journal writes can never break a till operation.
- **Configuration (back office → POS).** `sync:run` pulls the latest published package, verifies its checksum, applies it, and acknowledges it. A damaged package or a lower version is refused and reported. When the back office is unreachable the last good package stays in force.
- **What the POS applies now:** void/deletion reasons (retired ones disappear from the picker), complimentary/other house accounts (linked by `external_code`), the base currency and symbol, taxes (rate, inclusive/exclusive), a percentage service fee with alternates, and payment types (once the back office defines any, only the listed, active, in-window plugins are offered as tenders). Effective-from/until are judged by the POS clock. Order types, cash movement types and exchange rates are received and stored; fixed-amount service fees are not supported and are reported as warnings.
- **Commands.** `php artisan sync:run [--pull|--push]` (scheduled every minute) and `php artisan sync:status` (version in use, last contact, queued/rejected events, warnings, last error).
- **Staff-to-pay house accounts** stay local (they follow POS employees); the House accounts page remains the place to manage them until HR moves to the back office.
- Not run here: syntax-checked only. Tests: `BackOfficeSyncTest`.

## Phase 11d: price lists from the Back Office

Price lists the Back Office publishes are applied when the package arrives: lists (priority, days, time window, default, effective dates) and their item prices, matched by item **SKU** and size **name**. Lists made on the POS are left alone; a Back Office default list replaces a POS-made default as the default. Prices on a Back Office list are replaced on every package. Items or sizes the POS does not have are skipped with a warning (`php artisan sync:status`). Effective dates are judged at sale time. Run `php artisan migrate` (adds `price_lists.external_code`, `effective_from`, `effective_to`).

Phase 11c: fixes the payment window error caused by the missing `SyncConfig::manualTenders()`.

## Phase 11e: order-type price categories

Back Office **price categories** (a name that puts an order on one price list) are applied as POS price categories, and each Back Office order type can name the category its orders start on. A new table, tab, take-out or quick order of that POS type starts on the category automatically, as a system adjustment: the waiter cannot remove it, a bound guest's own category or a manager choosing another category replaces it. Categories the Back Office no longer sends are switched off. Where several Back Office order types share one POS type, the first by code wins. Run `php artisan migrate`.

## Phase 11f: house accounts owned by the Back Office, and richer sales lines

Once the POS has received a Back Office package, **house accounts are set up in the Back Office** (all three kinds, including Staff to pay, which names the employee exactly as on this POS). An account already kept here for the same employee, or with the same name and kind, is adopted rather than duplicated, so its history and balance carry on. The POS house accounts page then only charges, repays and shows statements; creating or changing accounts here is refused ("managed in Back Office"). Accounts for an employee the POS does not know are skipped with a warning.

Every charge and repayment is journalled (`house.charge`, `house.repayment`) with the account's Back Office code, and each line of a closed sale now carries its item **SKU, category and size**, which the Back Office item and category reports use. Run no new migration for this phase.

## Phase 11g: the menu comes from the Back Office

Categories (nested to any depth) and items are created in the Back Office and arrive with each published package; the sync runs every minute, so a published change reaches the POS within about a minute. Matching is by code: a POS category with the same code, or item with the same SKU, is **adopted** (same record, so orders and history are untouched). Categories the Back Office stops sending are removed from the menu; items it stops sending (or retires) are switched off, never deleted. Items made on the POS and never brought across keep selling, and are counted in `sync:status` warnings until you add them in the Back Office or switch them off.

To move an existing menu across, run `php artisan sync:export-catalog --file=menu.json` and import that file in the Back Office (Catalog > Import from POS). Sizes, modifier groups, recipes and quick menus are still managed on the POS; an item names its size scale and modifier groups by POS code. Run `php artisan migrate`.

## Phase 11o: payment reference for settlement matching

`payment.succeeded` journal events now also carry `reference`, the merchant reference the POS sent to the payment provider. The Back Office stores it and uses it to match provider settlement statements to payments. Nothing changes on screen; older Back Offices ignore the extra field.

## Phase 11i: size scales and modifier groups from the Back Office (its dashboard was removed in 11n)

**Size scales and modifier groups** are now made in the Back Office (Catalog > Size scales / Modifier groups, auto codes SCL-0001 / MOD-0001) and items pick them from dropdowns, so nobody needs POS codes. A scale is one size per line (`*` marks the default); a group has min/max choices and one option per line as `Name | extra price | default`. On the POS they are matched by code (a POS scale or group with the same code is **adopted**), sizes and options are matched by name so prices, stock links and quantity limits survive, and scales or groups the Back Office stops sending are removed unless an item here still uses them (a warning says so). Renaming a size drops its old prices; re-enter them on the price list. Items that still carry a POS code from 11g keep working until they are edited. `sync:export-catalog` now also exports scales and groups for the Back Office import. Run `php artisan migrate` (adds `external_code` to `size_scales` and `modifier_groups`).

**Main Menu dashboard removed (11n).** The dashboard added here has been taken out: the Main Menu is back to its plain button layout, and `/api/dashboard/summary`, Bootstrap/Chart.js and `public/vendor/` are gone. Reporting will be a separate module.

## Phase 11j: per-site menu availability and price overrides

In the Back Office, **Catalog > Site menu** shows one site's items with a "Sold" tick and a "Price here" box. Items unticked for this site are switched off on its POS (never deleted; ticking them again brings them back with the next package). A price in the box replaces the item's price on every **Back Office** price list at this site: `5` for all sizes or `Large=5, Small=3` per size. Removing the price restores the list price. Because a POS is sent only its own site's rows, other sites are unaffected. Lists made on the POS itself are never changed, and overrides for an item or size this POS lacks are skipped with a warning (`sync:status`). Availability and overrides take effect when a package arrives, not at a scheduled time. No migration.

## Phase 11k: Back Office cash movement types and order type rules reach the POS

Per the Back Office specification (Sale Manager 1.2 and 1.3), these settings are now enforced, not just stored.

**Cash movement types.** Once the Back Office defines types for a direction (cash in / cash out), a deposit or withdrawal must name one. Its rules apply: needs a reason, needs a reference, needs a manager (a signed-in manager approves themselves, anyone else needs a manager's PIN). The type's code and name, the reference and the approver are stored on the movement (the name as it was at the time) and journalled to the Back Office. With no types defined the POS behaves as before. No-sale is unchanged. Closing the shift still rejects movements.

**Order types.** A new order starts as the Back Office order type matching its POS type (first by code; delivery orders use a Delivery type), recorded as `orders.order_type_code`. It drives the starting price category, the **service fee switch** (a type with "Service fee applies" off gets no service charge, whatever the fee's own order types say; this is a change for anyone who defined order types but left the box unticked), and "Needs a customer name or phone" (refused with `CUSTOMER_REQUIRED` when missing). "Needs a table" is not enforced and is reported as a warning. Fixed: the Back Office's "takeout" now matches the POS's `take_out` (service fees and price categories on take-out orders never matched before).

Run `php artisan migrate` (adds `cash_movements.type_code/type_name/reference` and `orders.order_type_code`). Tests: `BackOfficeSyncTest`.


## Staff from the Back Office (13a)

When sync is configured, `sync:run` also pulls the staff list (people, hashed PINs and permission codes) for this site. People who come from the Back Office carry its employee number in `staff.external_code`; those made on this POS are never changed. Leavers, suspended people and anyone no longer assigned here are switched off, lose their permissions and have their sessions ended at the next pull. Set `POS_STAFF_MAX_AGE_HOURS` (default 0 = no limit) to lock synced staff out after that long without contact with the Back Office. Run `php artisan migrate` first. See docs/SYNC_CONTRACT.md section 4.


## Attendance to the Back Office (13b)

Clock-in and clock-out events are now queued in the sync journal as `attendance.clock_in` and `attendance.clock_out` with the employee's Back Office number, so the Back Office can build attendance, timesheets and labour reports. People made on this POS have no number and are kept but not projected. See docs/SYNC_CONTRACT.md.

## Reports (17a)

**Where:** Menu → Service → Reports (`/reports`), and Menu → Cash register → X report (opens the shift total for your till shift). Both need the `REPORTS_VIEW` permission (managers have it; servers do not).

**How it works:** pick a report on the left (or type in "Find a report"), pick the period on top, and read it as cards, Chart.js charts and tables. Click a column heading to sort, type in the filter box above a long table, press **Download CSV** for the numbers or **Print** for a clean printout. The address keeps your choices, so a report can be bookmarked or refreshed. Periods: *My till shift*, *Today*, *Yesterday*, *Last 7 days*, *Choose dates* (up to 92 days). When the shift view has no open shift the screen says so and offers *Today*.

**Reports** (the MensaOS numbers are shown on each report: shift version / whole-day version):

| Group | Report | MensaOS no. |
|---|---|---|
| Overview | Overview (consolidated) | 031 |
| Revenue | Revenue by payment type, tax included | 041 / 011 |
| | Revenue per hour | 042 / 012 |
| | Revenue by waiter (by payment group or each payment type) | 013 |
| | Orders by payment type | 047 / 016 |
| Items | Item sales (by item, category, waiter, order type; modifiers separately) | 043 / 023 |
| | Written-off items (by reason) | 034 / 024 |
| | Item consumption (sales + write-offs) | 044 / 021 |
| Cash register | X report · shift total (drawer, payments, write-offs, open orders; for a period, every shift with its variance) | 048 |
| | Full shift report (payments, refunds, voids, write-offs, cash in and out) | 045 |
| | Account registry (one line per receipt) | 046 / 051 |
| | Cash register roll (fiscal receipts) | 049 |
| Staff | Payments to employees (deposits, withdrawals, staff accounts) | 038 / 052 |
| | Staff meals | 032 |
| | Employee attendance | 035 |
| Control | Discounts and surcharges | 036 |
| | Sensitive operations | 037 |

**Rules the numbers follow**
- *Revenue* comes from succeeded payments less succeeded refunds. Orders paid entirely with a complimentary house account are **without revenue**: listed separately, left out of revenue and item sales, and shown as write-offs.
- *Shift view* = payments and refunds stamped with the shift, the orders those payments settled, and orders the cashier closed unpaid in the shift's hours. *Period view* = payments by completion time and orders by closing time, for all cashiers.
- *Item revenue* is after item-level discounts. Order-level discounts, surcharges, tax and rounding are not spread over items; the report states the difference to the bills.
- *Write-offs* are deleted items that wrote stock off (value at menu price, with the reason and who carries the cost), plus items on without-revenue orders.
- *Net sales per hour* is the bill without tax, counted in the hour the order closed. Hours and days follow the reports time zone and the start of the trading day.

**Settings** (`config/pos.php` → `reports`, or `.env`): `POS_REPORTS_SELECT_PERIOD=false` limits everyone to their own current shift (the MensaOS `CanSelectPeriodInServerReports` switch); `POS_REPORTS_TZ` (e.g. `Africa/Nairobi`; empty = the app time zone); `POS_BUSINESS_DAY_START` (e.g. `05:00` for a trading day that runs past midnight); `POS_REPORTS_DISABLED=staff_meals,attendance` hides reports.

**API:** `GET api/reports/catalog`, `GET api/reports/run/{key}?scope=&from=&to=&shift_id=&by=&format=csv`. Every report returns the same shape (kpis, charts, tables, notes). `api/reports/payments` and the payments card on the cash register page are unchanged.

**Charts** are drawn by `public/assets/js/pos-charts.js` (small SVG charts, no library), so the screen works with no internet. (An earlier build referenced a Chart.js file that was never in the package; the script failed after the top cards and the charts and tables never appeared. Fixed: a chart problem can no longer stop the tables.)

**Not built, and why:** *054 Tips* (the POS does not record tips or donations yet); grouping by *production place* (items have no production place on the POS; use category or order type); editing report layouts and report templates in MensaOS Office (reports are fixed here; use the settings above to switch them off); *051* and *052* are covered by the account registry and the cash movement tables rather than separate printouts; a separate *Without revenue* payment type (complimentary house-account payments are used for that). The X report tile now needs `REPORTS_VIEW`; servers keep their shift summary on the Cash register page.

Untested: run `php artisan test` (new: `tests/Feature/ReportsTest.php`).


## Tips, production places and order filters (17b)

- **Tips and charitable contributions.** `POST api/orders/{order}/tips {payment_id, kind: tip|charity, amount}` (PAYMENT_TAKE, Idempotency-Key). A tip hangs on one succeeded payment of the order and copies its payment type and till shift, so reports group by how the guest paid. It is never part of the bill, sales, tax or the drawer's expected cash. It can be cancelled with a reason (`POST .../tips/{tip}/cancel`), never edited or deleted; both are audited (`tip_recorded`, `tip_cancelled`, the latter also in Sensitive operations). Limit: `POS_TIPS_MAX_PERCENT` of what was paid (default 100, 0 = none); switch off with `POS_TIPS_ENABLED=false`. Closed-order panel has "Add tip…". Report **054 Tips and contributions** (tips, charity, TOTAL row) and a tips table in the X report.
- **Production places.** `production_places` table and `items.production_place_id`. The catalog import accepts an optional `production_place` name per item (found by name, created if new). Item sales and Item consumption can be grouped by *Production place*; items without one show as "No production place".
- **Closed orders filters.** Besides date, order number, table, tab, phone, type and waiter: cashier, payment status (paid / closed unpaid / refunded), payment type, and a Clear filters button.

## Hardening (Phase 8)

- Security headers on every response (`SecurityHeaders`); caching is left alone so the terminal stays offline-first.
- `SecurityTest` fails if an `/api` route appears without `auth` that is not on its short public list (login, attendance by PIN, webhooks with secret token, heartbeat, login notices, csrf).
- Untested here: run `php artisan test`.

## Table numbering and sign-in logo (from the Back Office)

- `floor_section` rows in a package create/update sections (matched on the Back Office code, or adopted by name) and add any missing tables (`App\Services\Sync\FloorNumbering`). Existing tables are never moved, renamed or deleted. New migration adds `sections.external_code`.
- `branding` row `POS_LOGIN` is shown on the sign-in screen via `api/notices/login` (png/jpeg/webp data URI only, ≤300 KB; otherwise the word mark stays).
- Untested here: run `php artisan migrate` and `php artisan test` (new: `FloorNumberingTest`).

## Host stand, reservations sync and floor layout (Phase 9)

- **Host stand** (`/host`, needs RESERVATION_MANAGE): today's expected parties (expected / due / late / arrived / awaiting confirmation), a walk-in waiting list with quoted waits, and a live table board (free, reserved soon, occupied). Mark arrival, seat a party on one or several free tables (opens a normal order; the booking follows it to completed), mark no-show (only after the time), add a booking or a walk-in. The board keeps showing the last data with a banner when the server cannot be reached.
- **Reservations sync**: online and Back Office bookings are pulled every sync into the same `reservations` table the Banquets screen uses; what happens here is journalled as `reservation.synced`. The Back Office wins for bookings it holds, except a party already seated here. See `docs/SYNC_CONTRACT.md` in the Back Office project.
- **Floor layout** (`/floor-layout`, needs FLOOR_LAYOUT, given to managers by the migration): drag tables (mouse, touch or arrow keys), rename, change seats/shape/section, add tables and sections, delete tables that were never used. Changes are saved together or not at all. **Layout setups** save the floor under a name and restore it later (only positions and shapes).
- Limits: the POS does not delete tables that have history; time/party edits made here to a booking the Back Office holds are overwritten by the Back Office; combined tables are chosen at seating, not stored as a unit.
- Untested here: run `php artisan migrate` and `php artisan test` (new: `HostStandTest`, `FloorLayoutTest`).

## Deposits from the Back Office (Phase 9b)
Deposits on online reservations are set up and recorded in the Back Office; the till mirrors them. Each Back Office deposit entry (received, refund, forfeit) is copied once into this till's deposit ledger (key `bo:<number>:<id>`, so repeated pulls never double count) with no till employee and no cash-drawer movement. The host board tags a booking "Deposit due by ..." or "Deposit paid", and a held deposit can be applied to the bill as before. Run `php artisan migrate` first (adds `reservations.deposit_*` and makes `reservation_payments.staff_id` optional). Limit: the Back Office does not yet learn that a deposit was applied to a bill or refunded from this till; settle those in the Back Office too.

## Kitchen: chefs, ready and served, dispatch screen, customer display (Phase 10)
- **Item flow**: queued -> Preparing (a chef is put on it) -> Ready (the kitchen bumps it) -> Served. Chefs are staff with the permission `KITCHEN_COOK` (managers get it on migrate; give it to cooks in the staff screen or from the Back Office role). On the kitchen screen tap a chef's name, or the screen asks when one is needed. Who prepared what is reported under Reports > Chef production.
- **Back Office settings** (Kitchen display rules): *dispatch* mode keeps bumped items as Ready until a second kitchen display opened as **Dispatch screen** (`kitchen-display?station=dispatch`) serves them; *auto* mode serves them by themselves after N seconds (0 = at once, the old behaviour). Optionally a chef must be on an item before it starts or is bumped. Auto-serve is applied whenever a screen refreshes and by `php artisan kitchen:autoserve` (scheduled every minute: run `schedule:work` or a cron for `schedule:run`).
- **Customer display** is for collection (take-out) and delivery orders only. Default page follows the register's collection/delivery order; `customer-display?view=board` is a wall board listing every such order by step. Steps (e.g. Received, Preparing, Packaging, Ready) come from the Back Office (Customer display steps); a "by hand" step such as Packaging is confirmed on the dispatch screen, and later steps wait for it. Only first names show.
- Run `php artisan migrate` (chef columns, `orders.delco_steps_done`, the `KITCHEN_COOK` permission). Limits: auto-serve to the second needs a screen open (the scheduled command works to the minute); the Back Office does not receive chef figures yet; the order screen shows "ready" as an unstyled state.

## Demo history for the reports (Phase 11)
`php artisan demo:history --days=14` loads back-dated trading so the Reports screen has something to show: paid tabs through the real order, payment, tip and till services (the clock is set to when each sale "happened"), a few voids and discounts, tips and charitable contributions, cash taken out, and one closed shift per day with an occasional count difference. A sale that a service refuses is skipped and counted, never forced. It stops if the till already has closed sales unless you add `--force`, and leaves today's shift open. There is no undo: use it on a demo database (`php artisan migrate:fresh --seed` first).

`php artisan demo:extras` (run automatically after `demo:history`; skip with `--no-extras`) adds demo data for the newer modules: guests with data consent and a high-risk delivery customer, delivery and pickup orders taken through the real delivery service (closed, one cancelled; a step the rules refuse is counted as skipped), storage-control batches with sold, expired and written-off events, a week of staff schedules with attendance accepted by schedule or time and a few added by hand, and external numbers (GLOVO, JUMIA, UBER) on closed orders. It does nothing a second time for guests, storage or attendance. Back Office delivery and storage settings arrive through the config package, so publish the Back Office demo configuration to see the dishes on the Storage tab.
Write-offs (some put on an employee, so staff meals), chef production and fiscal receipts are generated too; complimentary (without revenue) orders are not.

## First-class pass: split bill, portions, bill-linked payments, delco staging (Phase 12)
- **Split a table evenly.** Order screen → Guest bill → *Split evenly…*: every item is shared equally among N guests and a bill is printed for each. The last bill takes the remainder so the bills add up to the cent. Needs the new `ORDER_SPLIT` right (managers have it; a server can ask a manager to confirm with a PIN). Refused if a bill is already printed (void it with F_CCB first).
- **Pay each share.** When a table has several unpaid bills, Take payment asks whose bill is being paid; the amount defaults to what that bill still owes and cannot exceed it. Bills show `paid` and `balance`; the table closes when the last share is paid.
- **Portion weights.** A weighed item can list portion weights in grams (Back Office → item → "Portion weights", e.g. `100,300,500`). The weigh screen shows one button per portion; a tap sells that exact weight at the item's per-kg price without a scale or the key-in right (`source: portion`). Any other weight still needs the scale, a barcode label or F_EFA.
- **Delco staging.** The board runs Being taken → Received → Preparing → Ready → Out for delivery → Delivered/collected, from the kitchen's item states. Dispatch and collection hand-over need every item ready; a manager (F_AOT) can force it. Collection orders get a *Handed over* step. Each order has a promised time (`pos.delivery.promise_minutes`, default 45) and shows late/minutes left.
- Run `php artisan migrate`. Untested here: run `php artisan test`.

## Audit pass (areas 1, 4, 6, 8, 9)

Static review only; nothing here has been run. Run `php artisan migrate` and `php artisan test`.

- **Area 1 (split/move/transfer)** – fixed: merging or moving items away from an order that already has payments is refused (`PAYMENTS_TAKEN`); a destination with a pending payment is refused (`PAYMENT_PENDING`). Test: `Audit1TransfersTest`.
- **Area 4 (modifiers/sizes)** – fixed: an option included by default but blocked at the chosen size is now removed instead of staying on the line. Test: `Audit4SchemesTest`.
- **Area 6 (tables/tabs)** – fixed: two live tabs cannot share a name (`TAB_NAME_TAKEN`); split tabs get unique names ("(split)", "(split 2)"…). Held orders occupy tables on the boards. Test: `Audit6TablesTabsTest`.
- **Area 8 (reservations/banquets)** – fixed: seating re-checks status under a lock (a cancelled booking is no longer modified), bad dates give a validation error, durations are clamped to 15–1440 minutes so zero-length bookings cannot bypass the clash check, cancel runs under a lock. Test: `Audit8ReservationsTest`.
- **Area 9 (reports)** – fixed: the shift report excludes merged-away orders, as the period report already did. Test: `Audit9ReportsTest`.

## POS look and feel (Phase 13)

Set in the Back Office, applied here from the last verified package (works offline).

- Category and item buttons take the Back Office colour (text colour chosen for contrast) and picture. Pictures are saved as files named by their hash (`storage/app/menu_images`), checked (real jpeg/png/webp, hash must match, size limit) and served by this POS at `/media/menu/<sha1>`; pictures nothing uses are removed after each package. A picture button is a picture on top with the name (2 lines) and price in their own strip below it, so they are never covered.
- The quick-menu tabs come from the Back Office `quick_menu` entity; when it defines any, the till's own tabs are replaced.
- Theme: `GET /api/theme` (public, so the sign-in page is themed). `public/assets/js/theme.js` is loaded in every page's head; it sets CSS variables only, keeps the last theme on the device, and falls back to the classic look if there is none. Styles: classic, night, high contrast, warm, forest, plus custom colours, button corners, text size, tile size, picture or colour-only buttons, lettering.
- Limits: pages with hard-coded colours (a few text colours, reports charts) are best in the light styles; Night recolours the shared tokens and panels but was not checked page by page. Untested: run `php artisan migrate` and `php artisan test` (new: `tests/Feature/MenuLookTest.php`).


## Phase 1 — restaurant hub and desktop (slice 1)
- **Activation**: `POST /api/install/activate {cloud_url, code, terminal}` (this machine only) swaps the Back Office one-time code for the site token, stored in `sync_kv` and laid over `config('pos.sync')` at boot (`.env` still wins). `GET /api/install/status` never shows the token.
- **Pairing**: managers get a 10-minute code (`POST /api/hub/pair-code`, or `php artisan hub:pair waiter` on the till); a phone redeems it at `/pair` (`POST /api/hub/pair`) for a long device token (hash stored). `GET /api/hub/devices`, `DELETE /api/hub/devices/{id}` list and switch devices off.
- **LAN guard** (`LanGuard`, global): any `/api` call from another machine needs `X-Device-Token`, except pairing, status, theme and csrf. `X-Hub-Client-Ip` is believed only from loopback (the desktop gateway). Turn off with `POS_LAN_REQUIRES_PAIRING=false`. `public/assets/js/csrf.js` adds the token from localStorage.
- **SQLite**: WAL, `busy_timeout` 5000, `synchronous` NORMAL (env-overridable). `pos:backup [--keep=N] [--list]` (VACUUM INTO + integrity check, nightly 03:30 through the scheduler) and `pos:restore <file> [--force]` (keeps `pre-restore-*.sqlite`; stop the till first).
- **Desktop app**: see `electron/README.md`.
- Tests: `RestaurantHubTest`, `DbBackupTest` (new, never run); `electron`: `npm test`.

## Phase 1 — hardware and backup till (slice 2)
- **Windows printing**: `CupsSpooler` is OS-aware (`POS_SPOOLER=windows|cups`, set by the desktop app). On Windows it lists queues with `Get-Printer`, checks status, and sends raw ESC/POS through `resources/windows/raw-print.ps1` (winspool RAW). Queue names are one argument or an environment value, never shell text (`validName`). Existing `cups` devices keep working; the Tools screen shows the PC's printers for both.
- **Hardware readiness**: `GET /api/tools/hardware`, `POST /api/tools/hardware/check {slips}` (DEVICE_MANAGE). Roles report ok / unverified / fail / missing; ready = receipt printer works. Scanner and customer display count as proven once a scan (`POST /api/scanner/seen`) or a display poll is seen.
- **Scanner**: `public/assets/js/scanner.js` (keyboard-wedge burst detector) → order screen adds the item through `/api/catalog/barcode/{code}`.
- **Backup till**: pairing kind `backup`; `GET /api/hub/replica/{manifest,snapshot,pki}` and `POST /api/hub/replica/register` are for backup devices only; `Replica` (consistent snapshot via VACUUM INTO, one kept); `ping` now returns role, epoch, backup_url. **Epoch**: every cloud request carries `X-Primary-Epoch`; `php artisan hub:promote` raises it; a `STALE_PRIMARY` answer sets `fenced` (sync stops, `/api/install/status` reports it).
- Tests (never run): `HardwareLayerTest`, `BackupTillTest`, `ReplicaSnapshotTest`; electron `npm test` (7 pass on plain Node).

## Phase 3 — API v1, push and the waiter app (slice 1)
- **API v1 (`/api/v1`)**: `POST /auth/login {pin, device_name}` → bearer token `pt_…` (hash stored in `staff_tokens`, 16 h or until the person clocks out, wrong-PIN lockout per device address). Every signed-in endpoint of the till (`routes/pos_authenticated.php`) is registered under both `/api` (cookie session) and `/api/v1` (bearer, no CSRF, no cookie session), so the apps get exactly the till's rules and permissions. Phones on the network still need `X-Device-Token`. `TokenAuth` runs first in the `api` group; `EnsureActiveAttendance` has a token branch that revokes the token on clock-out.
- **Notifications and Web Push**: `staff_notifications` (polled: `GET /api/v1/notifications?after=`, `POST …/read`), `push_subscriptions` (`GET /push/key`, `POST /push/subscribe|unsubscribe`). `Push\WebPush` is a library-free RFC 8291 + VAPID implementation (checked against the RFC's test vector, `tests/Unit/WebPushTest`); `Push\Notifier::toStaff()` stores and pushes, drops dead subscriptions, never throws into the caller. First use: the kitchen marking an item **ready** tells that order's waiter. The push service needs the main till to have internet; without it the app still gets the notification by polling every 8 s.
- **Waiter app** (`public/waiter/`, open `https://<till>:8443/waiter/`, install to the Home Screen): PIN sign-in, tables, open a table, add items (categories, search, sizes and required options), change quantity, send to kitchen, bill, take payment (tenders from the till's plugins), notifications, enable alerts. Adding items, quantities and send-to-kitchen are queued on the phone when Wi-Fi drops and replayed in order with their idempotency keys (a changed order is reloaded and retried); **payments are never queued**. The pair page sends waiter phones to `/waiter/`.
- Tests: `ApiV1Test`, `WebPushTest` (never run under PHPUnit; WebPushTest was run with a stand-in runner: 7 assertions pass); browser test `NODE_PATH=$(npm root -g) node tests/browser/waiter.test.cjs` drives the real app in Chromium against a mock till (11 checks pass: sign-in, order, offline queue and conflict retry, payment, notifications, installable + offline shell).

## M-Pesa (STK push and guest-pays paybill/till)

- Safaricom can only call a public HTTPS address, so when the till is linked to the Back Office the Back Office receives every M-Pesa callback and the till asks it for the result (Back Office → M-Pesa to set shortcode/keys and register C2B URLs).
- `M-Pesa Paybill / Till (guest pays)` plugin: the guest pays the shortcode with the account number shown on the till; the till finds the money and claims it once. If the guest already paid, use "Enter M-Pesa code" on the waiting screen. Under/over payments are recorded and flagged.
- Report: Reports → Revenue → M-Pesa transactions.

## Kitchen and dispatch screens (open, code per step)

- `/kitchen-display` and `/kitchen-display?station=dispatch` open with no sign-in and always show the live board (`POS_KDS_OPEN=false` switches this off).
- Every change (cooking started, ready, bump, recall, serve, delivery steps) asks for the person's own code (their PIN), at every stage. The code decides who is recorded as the chef or dispatcher.
- Kitchen stages need `KITCHEN_COOK` (chefs). Serving and dispatch steps need `KITCHEN_DISPATCH` or `KITCHEN_COOK`: chefs dispatch automatically; give a waiter or cashier the "Dispatch ready orders" right in Employees → permissions.
- Stage flow: queued → cooking → ready → served. Whether "served" happens by itself or from the dispatch screen is the Back Office kitchen setting (`serve_mode`: auto / dispatch).
- Five wrong codes lock the screen briefly. Staff must be clocked in.

## On-screen keyboard (touch first)

`public/assets/js/touch-keyboard.js` is added to every screen. Tapping any text, number, search, password or phone box brings up the keyboard (a number pad for number and phone boxes), keeps the tablet's own keyboard from opening, and makes room so the box is not covered. A physical keyboard still works. The pop-up text dialog opens with its own keyboard already showing; the product search keeps its own. To switch it off on a till with a real keyboard open any screen with `?osk=off` (`?osk=on` turns it back on); an input can opt out with `data-no-osk`. Browser test: `NODE_PATH=$(npm root -g) node tests/browser/touch-keyboard.test.cjs`.

## Print templates, virtual printer and emailed receipts

- **Templates** (menu → bottom bar → Templates, permission `TEMPLATE_MANAGE`): four programmed layouts — Receipt, Kitchen ticket, Delivery ticket, Tax receipt. Change the heading, the lines under it and at the bottom (`{business} {address} {phone} {email} {tax_pin} {order} {date}`) and which details print. The preview is drawn by the server with the same code that prints; nothing changes until Save. "Back to the programmed default" removes your changes. Business details come from `POS_BUSINESS_ADDRESS`, `POS_BUSINESS_PHONE`, `POS_BUSINESS_EMAIL`, `POS_BUSINESS_TAX_PIN`.
- **Guest bill extras (all optional):** a thank-you note in the footer (default "Thank you for dining with us!"), up to three QR codes (for example a Google-review link or the menu; an empty link prints nothing; also available on the receipt and tax receipt) and a Guest name / Signature block (switch "Guest name and signature lines", off by default). The printer draws the QR codes.
- **Logos** are stored in the printer itself and printed by the printer; they are deliberately not part of any template.
- **Documents:** a closed sale prints the receipt automatically; from Orders → Closed orders you can reprint it, print a Tax receipt (customer name and PIN) or email it. Dispatching a delivery order prints the Delivery ticket. Receipt, tax receipt and delivery ticket use the receipt printer; kitchen tickets the kitchen printer.
- **Virtual printer:** in Tools add a printer with driver "file" (a virtual printer) and an optional full folder path (default `storage/app/virtual-printer`). Every printout assigned to it is saved there as a text file (`date-time-kind-order.txt`). Assign it to the receipt and/or kitchen printer role to capture them.
- **Email:** receipts are sent with the POS's Laravel mail settings (`MAIL_*` in `.env`); with the default `log` mailer they are written to the log instead.
- Tests: `tests/Feature/PrintTemplatesTest.php`; screen: `NODE_PATH=$(npm root -g) node tests/browser/templates.test.cjs`.

## Scan button on the sell screen

The sell screen has a Scan button (next to Search). It opens the camera and reads a QR code or barcode; each hit adds the item exactly like a hand scanner or tapping the tile. A QR holding a link uses its last part (or `?code=`/`?sku=`); items are found by barcode or SKU. Keep scanning, then press Done; a typed-code box is always there. Camera reading needs https (or localhost) and a browser with `BarcodeDetector` (Chrome/Edge on Android, ChromeOS, macOS); on other screens the window says so and a handheld scanner or typing still works. Test: `NODE_PATH=$(npm root -g) node tests/browser/camera-scan.test.cjs`.

## M-Pesa QR (guest scans)

Plugin "M-Pesa QR (guest scans)": the till asks the Back Office for a Safaricom dynamic QR with the amount filled in and shows it on the waiting-for-payment screen. The guest scans it in the M-PESA app and pays. The money arrives as a C2B payment at the Back Office and is matched by the reference, or — because a till (buy goods) QR often comes back without one — by its exact amount and the time. If two payments of that amount arrived, nothing is guessed: use "Enter M-Pesa code". Needs the Back Office connection and, there, M-Pesa → "Show an M-Pesa QR on the till" with the merchant name and till/paybill type. The M-Pesa transactions report includes QR payments.

## First-run setup, default Admin and sync
- After install the sign-in page sends an unconnected till to **/setup**: server address (starts as `http://localhost:8000`, the Back Office on this machine for testing; set `POS_SETUP_URL` for the real cloud address) plus the Back Office username and password, or a connection code. The address links this till to the cloud database it syncs with.
- A default **Admin** (password `Mentoruser@47`, same as the Back Office) exists on every till. It signs in on the sign-in page with "Sign in with username and password", is not tied to attendance clock-in, and is adopted by the Back Office user of the same username when staff sync. The password is public: change it in the Back Office.
- Back Office users with POS access arrive with their PIN; users created for both apps have both.
- Sync runs by itself every minute. **Tools → Sync** shows terminal, site, server, version, last download/upload and queue, with **Force sync**. A Force sync pressed in the Back Office is picked up on the next heartbeat.
- `php artisan pos:ensure-admin` recreates the Admin if missing.

## Closing a till: blind count, three entries
- The cashier is never shown the expected cash (managers still see it). Closing asks for the counted cash; a count that does not match is refused with a warning (never saying by how much) and the cashier counts again. At most three entries are taken, and the third is final. Open orders still block closing and do not use up an entry.
- The final entry closes the shift as **exact**, **short** or **over**. A shortage is charged at once to the cashier's own staff account (made if missing); a surplus is held in the account **Money to be accounted for**. The Z report (shift total) has a "Cash count at closing" section listing every entry, the number of entries and the verdict.
- A Back Office manager can later write the shortage off or put it on someone else; the till clears it from the cashier's account on its next heartbeat.


**PIN-only sign-in.** Once the till is set up, the sign-in screen has no username/password option and `/api/login/password` answers `PIN_ONLY`. The Admin chooses a PIN on the setup screen (`admin_pin`, 4-8 digits, not shared with another active user). The Admin signs in by PIN without clocking in (attendance-exempt).

**Demo data (history only).** `php artisan migrate --seed` now loads `DemoHistorySeeder`: 30 days of closed, fully paid orders on closed till shifts (cash, card, M-Pesa; some shift variances). There are no open orders, tabs or open shifts. The old open-orders seeder (`DemoOrderSeeder`) is no longer called. To add the history later: `php artisan db:seed --class=DemoHistorySeeder`.

## MensaOS rebrand
The product is now **MensaOS** (POS, KDS, Waiter). Palette: Navy `#072D59` (surfaces), Seal Blue `#DBF2FC` (text, structure, secondary), Crimson Pink `#FD6E88` (the single primary action per screen), Ground `#070D22`. Type: Space Grotesk for headlines, Inter for the rest (loaded from Google Fonts; offline tills fall back to the system sans-serif, so bundle the two font files in `public/assets/fonts` if tills run without internet).
- Tokens live in `public/assets/css/style.css`; the old token names are kept (`--sage-*` is now Seal Blue / brand blue, `--gold-500` is Crimson Pink) so every page follows.
- Logos and icons are in `public/assets/brand/` (horizontal/stacked for light and dark, icon, favicons), taken from the brand kit. Desktop icons: `electron/build/icon.ico|png`. Waiter PWA icons replaced.
- Kept on purpose so nothing breaks: the Electron `appId` (`com.mentor.pos`, auto-update and uninstall), the data folder (existing tills keep reading `%APPDATA%\Mentor POS`), database/file/table names, API paths, and the default Admin password.

## Sync from the environment, and reading documents on screen
- `.env`: `POS_SYNC_URL` / `POS_SETUP_URL` (the customer's own address from the Admin portal) fill in the setup screen and lock the address field; `POS_SYNC_AUTO=true` (default) runs the sync every minute once the till is activated. A freshly activated till pulls its master data (menu, prices, tax, staff, floor from the Back Office) at once. The token is never typed into `.env`; activation gets it. The desktop app also reads a `mensaos-till.env` dropped in its data folder or beside the installer (the file the Admin portal's "Till settings (.env)" button gives).
- Bills, receipts, KOTs and tickets can be read on screen, printer or not: the bill opens after it is made, a receipt opens after payment, a KOT opens when no printer confirmed it, and every order panel has "View bill & receipt". Printing without a receipt printer is no longer an error.

## KDS and kitchen management (guide upgrade)
The KDS stays **inside the POS** and is a station: after the POS is installed, any screen on the restaurant network opens it at the till's address, the same way the waiter phone app is reached.

- **Address:** `https://<till-ip>:8443/kds/` (for example `https://192.168.1.45:8443/kds/`). `http://<till-ip>:8080` redirects there. On the till itself it is `/kds/`.
- **Connecting a screen** (once per screen): on the till menu choose **Connect a kitchen screen...**, install the certificate on the screen the first time (same step as for waiter phones), open `<till-ip>:8443/pair` and type the code or scan it. The screen then opens `/kds/` and remembers its pairing. Add `?screen=Grill` to the address once to name the screen (Grill, Cold kitchen, Pastry); it is remembered on that device.
- **No sign-in on the screen.** Anyone can watch. Every change carries the person's own code; the POS checks the code, the clock-in and the right. A screen that is not paired is refused by the till's LAN guard, like any other device.
- It is a static app in `public/kds/` (installable full-screen, opens with no network, data never cached), reading `/api/station/kds/data/*` and changing things through the same `/api/station/kds/*` rules the in-POS kitchen screen uses.

### Tabs
| Tab | What | Needs |
|---|---|---|
| Live | Tickets with two clocks (new: wait counting up; preparing: countdown against the load-adjusted standard), six urgency states with colour, icon and label, voice alerts (tap **Start shift** once), load badge, heat map (15/30/60 min), station load, bookings in the next hour | **Take it** and **Ready** need the chef's code (`KITCHEN_COOK`) |
| Orders | Last 24 hours: stage, wait, prep, total, standard, class, who took it, reason | open |
| Inventory | Information board: fresh / expiring / expired, a shelf-life bar per batch, movements feed, made and written off per day, waste by reason, storage temperatures against their limits | open to read. **Make a batch** (the one transaction) needs a chef's code. Use / write off and **Log temperature** need `KDS_INVENTORY` |
| Reports | Visual only: wait by hour (peaks shaded), prep vs standard by station, class mix, efficiency by load level, load timeline, wastage, chef view with load context (minimum 10 tickets, not a speed ranking), dishes with no standard | a code with `KDS_REPORTS` opens them for 10 minutes |
| Settings | Standards, bands, reason rule, expiring %, dish-group standards, set your own KDS code | read open; saving needs `KDS_MANAGE` |

Detailed and exportable reports stay in the Back Office and the POS reports.

### What was added
- Migration `2027_12_26_000001_kds_standards_batches`: settings, dish groups and SDPT (item override, group, kitchen SKT; versioned), station capacity, personal KDS codes, ticket stamps on `print_jobs`, `kds_events` (append-only), load log, storages, temperatures, prep items, batches and their movements.
- `App\Services\Kds`: `KdsSettings` (defaults from the guide), `Standards` (SOPT is the critical path across stations, not the sum), `Load` (KLI, levels, 10-minute hold), `KdsTickets` (bump 1 "preparing", bump 2 "ready" with strict and load-adjusted classification, reason code from Late, bulk-bump flag, first classification never edited), `KdsCodes`, `Batches` (produce, use / write off, temperature, `sweep` for expiring and expired, wastage logged once), and `Board\{Live,InfoBoard,Reports}` for what the screen reads.
- API (code in the body): `POST kds/verify`, `kds/tickets/{id}/prepare|ready`, `kds/batches`, `kds/batches/{id}/take`, `kds/storages/{id}/temperature`, `kds/settings`, `kds/standards`, `kds/groups`, `kds/prep-items`, `kds/codes/own`, `kds/codes/{staff}/reset`; reads `GET kds/data/live|inventory|orders|settings|reports`, `POST kds/data/unlock`.
- Codes: each person can set a personal 4 to 6 digit KDS code (Settings > My KDS code, proven once with the POS PIN). Five wrong tries on a named person lock that code until a manager resets it; a code typed with no name is rate-limited per screen. While `accept_pin` is on, a person with no KDS code can still use their POS PIN as before.
- Rights (new): `KDS_MANAGE`, `KDS_INVENTORY`, `KDS_REPORTS` (managers get them).
- Scheduler: `php artisan kds:tick` every minute (load level and batch expiry). The Windows installer's scheduler must run it, as it does for the other scheduled jobs.
- Sync: a produced batch is journalled as `kitchen.batch_produced`; the Back Office ingestion of this event is a follow-up (until then it waits in the outbox).
- Demo data: `KdsDemoSeeder`. Tests: `tests/Feature/KdsTest.php`, `tests/Feature/KdsBoardTest.php`.

### Not in this release
A sale using up the oldest valid batch (needs the item-to-prep-item link), the recipe/SKOP walk-through screens beyond the stored steps, the kitchen assistant, food-cost trend (the POS holds no costs), thermal/Bluetooth probes.


## Connecting with a sync code
- In the Back Office open **Sites** and press **Sync code**. It gives one code starting `MOS1-` that holds the server address and a one-time key (works once, 60 minutes).
- On the till's setup screen (or **Tools, Sync, Connect with a sync code**) paste it and choose the Admin PIN. Nothing goes in `.env`; what is entered at setup now wins over any `POS_SYNC_*` value.
- If a till says it is waiting or has no contact, **Tools, Sync, Why is it not syncing?** tests the address, the key and the Back Office and says what is wrong in plain words. A rejected key means: issue a new sync code and connect again.
- If the answer to a sync code is lost on the way, the code is spent; just issue another.


## Clock-in station (attendance on the network)
- Open `https://<till address>:8443/clock/` on a tablet or phone by the staff door (the same address the KDS uses). Pair it once: in the desktop app menu choose **Connect a clock-in screen…** and scan or type the code. Add the page to the home screen if you like.
- No sign-in: each person types their own PIN. They can **clock in**, **clock out** (the open-orders policy `POS_CLOCK_OUT_OPEN_ORDERS` still applies), start or end a **meal or rest break**, and see **My week** (shifts, breaks, worked time). The right side lists who is here now and who is on a break.
- Clock events are saved on the main till first and reach the Back Office when it is reachable; the screen says how many are still waiting. Clocking out ends a break that is still running.
- The rule is unchanged: signing in to the POS (PIN or password) without being clocked in answers "Please clock in first." Admin, marked exempt, does not need to clock in.
- Not in this release: break syncing to the Back Office, shift schedules and swaps, leave requests, geofence/photo checks, biometric devices on this screen (ZKTeco still feeds the same pipeline).
- New migration `attendance_breaks`; run `php artisan migrate`.


## Kitchen team, codes and shifts (KDS)
- **Who can have a KDS code:** only people the Back Office put in a kitchen department (HR department named Kitchen; more names can be added in KDS Settings). In the Back Office, **Users** now has a **Department** list (from HR) and HR employees already have one; the department travels to the till with the staff list, so the till must be synced first.
- **Giving codes:** KDS, Settings, **Kitchen team**. A manager (KDS manage right) presses *Give code*, types the person's code, picks **Chef** or **Head chef**, then confirms with their own KDS code or, the first time, their POS PIN. *My KDS code* lets a kitchen person change their own code with their POS PIN.
- **Head chef:** sees the reports, and uses or writes off batches and logs temperatures. **Anyone with a KDS code** can start the shift, take tickets, mark ready and make batches.
- **Kitchen shift:** orders can be posted before the shift starts and they show on the KDS marked *Waiting for shift*, but nothing can be taken until someone starts the shift with their code (Live tab, *Start shift*). A ticket's wait is counted from the shift start. The starter, the head chef or a manager ends the shift.
- **My KDS code typing:** fixed, the settings page no longer refreshes while you type.

## Sync keeps running by itself
Every open POS, KDS or clock page pings the till once a minute (`POST /api/sync/tick`) and the till runs one sync when due, so sync works even when the scheduler is not running (for example `php artisan serve` while developing). The installed app still runs the scheduler too. For a developer machine you can also run `php artisan schedule:work`. Run `php artisan migrate` for the new tables and columns.


## Dispatch and Order Status Board (stations on the network)
- **Dispatch:** `https://<till address>:8443/dispatch/`. Pair a tablet with the desktop menu **Connect a dispatch screen…**. It shows everything the kitchen marked ready (waiting time turns amber at 3 min and red at 6, a short chime for each new ticket). A person types their own POS code to **Serve all**, **Serve picked** (tick lines) or confirm a collection or delivery step (for example Packaging done). Needs the dispatch right (chefs have it); clock-in is required, as before. The second tab shows collection and delivery orders by step.
- **Order Status Board:** `https://<till address>:8443/status/`. Pair a wall screen with **Connect an order status board…**. It shows collection and delivery orders by step (Received, Preparing, Packaging, Ready, as set in the Back Office display steps). Guests see only the order number and a first name. It has no buttons and no sign-in; a newly ready order flashes green. Double-click for full screen.
- **Main menu:** Kitchen screen, Dispatch screen and Order status board now open `/kds/`, `/dispatch/` and `/status/`. On the till itself no pairing is needed. The old pages (`kitchen-display`, `customer-display`) are still there for the customer-facing screen at the till, which is unchanged.

## Delivery and pickup management
The Delivery screen follows the Delivery Management guide. Each order moves through draft, scheduled, preparing, ready, packed, awaiting dispatch, out, delivered, closed or cancelled. The kitchen decides draft/preparing/ready from item status; the other steps are stored in `orders.delivery_state`. Every command (`POST /api/delivery/{order}/{prepare|reprice|reschedule|pack|unpack|assign|dispatch|handover|delivered|return|close|reopen|cancel|problem|mode}`) checks the permission and state, checks `expected_version` (409 `VERSION_CONFLICT`), and appends to `delivery_events` and the audit log.
- **Back Office defines:** delivery zones and fees, delivery settings (prep mode, payment at dispatch or on return, guest and out-of-area rules, driver limits, proof, fee item SKU), cancel and write-off reasons, and the 17 `DELIVERY_*` / payment permissions. Order policy is snapshotted when the order is created.
- **Approvals:** out-of-zone dispatch, recalling or cancelling an order that has left, and reopening a closed delivery need `DELIVERY_EXCEPTION_APPROVE`, or a manager PIN.
- **Till:** closing or handing over a till is refused (`DELIVERY_OPEN`) while the cashier has deliveries out, unpaid or with the driver not back.
- **Scheduler:** `delivery:release` runs every minute and starts preparation for scheduled orders in auto mode. Run `php artisan migrate`, then `php artisan view:clear`.
- **Not in this release:** OTP or photo proof capture (only the type is recorded), fiscal reversal on reopen, opening-hours checks, a driver mobile app, delivery sales reports, late-return notifications.

## Attendance control, storage control, closed orders, reservations
- **Attendance control (clock station, /clock):** a person with `ATTENDANCE_VIEW` sees a Manage attendance button after entering their PIN. The day view shows actual, accepted and credited hours, schedule and notes (late clock-in, early clock-out, overtime, no-show, out of schedule), with filters. `ATTENDANCE_EDIT` accepts hours (on schedule, by time, do not accept), edits (original kept in `attendance_adjustments`) or deletes (voids) an attendance; `ATTENDANCE_FORCE` closes an open attendance and adds one by hand (or a PIN of someone holding it confirms); `ATTENDANCE_REPORT` prints the attendance report. A day cannot exceed `POS_MAX_SHIFT_HOURS` (16). Schedules are read from `attendance_schedules`; nothing fills that table yet, so "On schedule" credits nothing until the Back Office rota is wired in.
- **Storage control (KDS, Storage tab; POS Advanced menu links to it):** dishes and rules come from the Back Office (Shelf-life dishes, Storage control rules). Cook, write off, write off all, correct the last operation within the window (a late correction is flagged risky), a report of cooking, write-offs, expired sales and risky corrections. Sales take from the oldest batch; deleting a sent dish with no write-off puts it back. With "show cashiers" on, menu tiles show portions left.
- **Closed orders:** search by external number; customer and banquet details need `CLOSED_ORDER_CUSTOMER_VIEW`.
- **Reservations and banquets:** restore a canceled or no-show booking; start and un-start a banquet. **Guest book:** consent to data processing (declining clears email and notes) and order-status notifications.
- The ordering guide (modifiers, schemes, sizes, fractions, weighed items, mix, splitting, transfers, discounts) was already built in earlier phases; no rework was needed.
