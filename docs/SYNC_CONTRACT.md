# MensaOS POS ⇄ Back Office sync contract — version 1

The POS **always initiates**. It works from the last verified configuration when the back office is unreachable and queues what
happened until it can be sent. Both sides must be safe to repeat any call.

Base path `/api/v1/sync`. Every call carries `Authorization: Bearer <site token>` (Back Office → Sites → New token; shown once, stored
as a SHA-256 hash). The site, not a user, is the caller. Errors are `{ "ok": false, "code": "...", "error": "..." }`.

## 1. Configuration (back office → POS)

`GET /config?have=<version>&terminal=<code>`
- Nothing published: `{ok, version: null, up_to_date: true}`.
- `have` equals the live version: `{ok, version, up_to_date: true}`.
- Otherwise `{ok, up_to_date: false, version, checksum, published_at, site, entities}`.

`entities` maps an entity name to rows, already filtered to this site (rows scoped to other sites are not sent):
`payment_type, movement_type, order_type, void_reason, currency, exchange_rate, service_fee, tax, house_account`. A row is
`{code, name, data{...}, site_ids[], is_active, effective_from, effective_to}` (UTC ISO times, null = open).

**Checksum.** `sha256( json(entities) )` where `entities` is decoded to plain arrays (an empty object equals an empty list), object
keys are sorted recursively (lists keep their order), and JSON is encoded with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`.
The POS recomputes it and refuses a package that does not match. Versions only go up: a rollback is published as a **new** version, so a
POS ignores any version lower than the one it runs.

`POST /ack {terminal, version, result: applied|failed, error?}` — after applying (or failing to). Unknown/unpublished version → 404.
The POS remembers an unacknowledged apply and re-sends the ack on its next pull.

Effective windows are judged by the POS clock at use time, so a change scheduled for 18:00 takes effect at 18:00 even when offline.

## 2. Journal (POS → back office)

`POST /events {terminal, events: [{event_id, type, occurred_at, payload}]}` (≤ 500 per call)
→ `{ok, accepted[], duplicates[], rejected[{event_id, error}]}`.

`event_id` is the POS's stable id (`<type>:<local id>`), unique per site. An id already stored is a **duplicate** (success). A
**rejected** event is malformed and will never be accepted; the POS keeps it marked and does not retry. An **unknown type** is stored,
not projected, and reported as accepted (a newer POS must not be blocked by an older back office). Money is integer minor units.

| type | required payload | also used |
|---|---|---|
| `order.closed` | `order_id, closed_at, total_cents` | `order_type, waiter, table, guests, opened_at, currency, subtotal_cents, discount_cents, fee_cents, tax_cents, shift_id, config_version, lines[{name,qty,unit_price_cents,total_cents}]` |
| `order.voided` | `order_id, voided_at` | `reason, waiter` |
| `payment.succeeded` | `payment_id, order_id, amount_cents` | `method, tender_label, shift_id, paid_at, currency, reference` (reference = the merchant reference sent to the payment provider; used to match settlement statements) |
| `refund.issued` | `refund_id, payment_id, amount_cents` | `order_id, method, reason` |
| `shift.opened` | `shift_id, opened_at` | `cashier, opening_cents, open_note` |
| `shift.closed` | `shift_id, closed_at` | `expected_cents, counted_cents, variance_cents, note, count_result (exact/short/over), count_attempts, counts[{attempt, amount_cents, at}], shortage_cents, surplus_cents` |
| `cash.movement` | `movement_id, type, amount_cents` | `shift_id, reason` |
| `attendance.clock_in`, `attendance.clock_out` | `session_id, employee_code` | `employee_name, source, at` (`session_id` is the POS attendance session's uuid; `employee_code` is the back-office employee number, null for a person made on the POS, whose events the back office keeps but does not project) |

Events may arrive in any order. The back office upserts on the POS's ids and recomputes a sale's paid/refunded amounts from its payment
rows, so a payment arriving before its order, or a retry, never double-counts.

## 3. Heartbeat

`POST /heartbeat {terminal, app_version, active_version, pending_events}` → `{ok, latest_version, server_time, api_version, marks}`. `marks` = `{config, staff, commands, online_orders, bookings}` change tokens; the till compares them with the last applied set and pulls only on a difference (`sync:pulse`, every 2 s).
Feeds the Sites screen (stale after 15 minutes, config behind, events queued).

## Compatibility
Fields may be added; existing ones keep their meaning within version 1. A breaking change gets `/api/v2` with both served until every
site has moved.


## price_list and list_price (11d)

`price_list`: data `is_default`, `priority`, `days` ("1,2,…" ISO weekdays), `starts_at`/`ends_at` (HH:MM). `list_price`: data `price_list` (the list's code), `sku`, `size` (name or null), `price`. The POS matches items by SKU and sizes by name, replaces the prices of each list it received, and judges each list's effective window at sale time.


## price_category (11e)

`price_category`: data `price_list` (list code). `order_type` data `price_category` names the category its POS type starts on.

## house accounts and line detail (11f)

`house_account` data: `kind` (staff | complimentary | other), `employee` (POS staff name, staff only), `debt_limit`, `notes`. The POS adopts a matching existing account (same employee, or same name and kind) and stores the Back Office code as its external code.

`order.closed` lines gain `sku`, `category` (first category the item is listed under) and `size`. New events: `house.charge` and `house.repayment` with `entry_id`, `account_code` (null for a POS-made account), `account_name`, `kind`, `employee`, `amount_cents`, `order_id`, `method`, `note`, `shift_id`, `at`. A repeated `order.closed` replaces that sale's lines.

## category and item (11g)

`category`: `code`, `name`, data `parent` (a category code or null), `position`, `color`, `is_light`. `item`: `code` (the SKU), `name`, data `categories` (list of category codes; empty = top level), `position`, `course`, `description`, `icon`, `barcode`, `allergens` (comma text), `size_scale`, `modifier_groups` (POS codes; blank = leave as on the POS), `is_weighed`, `is_splittable`. Both are global (no site scope). The POS adopts by code/SKU (case-insensitive), removes owned categories no longer active, and switches off owned items no longer active. Export/import file: `format: "mentor-pos-catalog-1"`.

## Size scales and modifier groups (11i)

Package entities `size_scale` and `modifier_group` (both unscoped). `size_scale.data.sizes` is text, one size per line, a trailing `*` marks the default. `modifier_group.data` has `min_select`, `max_select` (blank = no limit), `is_optional_for_all` and `options`, text with one option per line: `Name | extra price | default`. Items reference them by code: `item.data.size_scale` (a `size_scale` code) and `item.data.modifier_groups` (list of `modifier_group` codes; a comma string and POS codes from 11g are still accepted). The POS adopts a record with the same lower-case code, stores the sent code in `external_code`, matches sizes and options by name, and removes scales and groups that left the package when no item uses them. A blank item field leaves the POS value alone. The catalog export format gains `size_scales` and `modifier_groups` (format name unchanged; older files import without them).

## item_availability and price_override (11j)

Both are scoped entities, so a POS receives only the rows for its own site (or for all sites). `item_availability.data`: `item` (an item code), `available` (false = not sold at this site; rows with `available: true` are ignored). `price_override.data`: `item`, optional `size` (name), `price`. The POS applies active rows with every package: unavailable items get `is_active = false`; an override sets the price of the item (all sizes when `size` is blank) on every Back Office-owned price list. Effective dates on these rows are not evaluated by the POS.

## movement_type and order_type behaviour (11k)

`movement_type.data`: `direction` (`in` deposit / `out` withdrawal), `requires_reason`, `requires_approval`, `requires_reference`. When at least one active type exists for a direction the POS requires one to be chosen; `cash.movement` journal events carry `type_code`, `type_name` and `reference`. `order_type.data.pos_type` maps to POS types (`takeout` and `delivery` run as POS `take_out`; a delivery order prefers a `delivery` type); `order.closed` events carry `order_type_code`. `service_fee` false on the order type suppresses the service charge for orders of that type; `requires_customer` makes the POS refuse a named order with no name or phone.

## 4. Staff (back office → POS), added in 13a

`GET /staff?have=<checksum>&terminal=<code>` → `{ok, up_to_date: true, checksum}` when `have` equals the current checksum, otherwise
`{ok, up_to_date: false, checksum, staff[], server_time}`.

`staff[]` lists everyone assigned to this site today or in the last 400 days, so a revocation is explicit:
`{code, name, role, permissions[], pin_hash, is_active}`. `code` is the employee number (stable). `pin_hash` is a bcrypt hash and is `null`
when the person may not sign in; `is_active` is true only when the employee is active, inside their start/end dates, assigned to this site
today, on an active POS role template and holding a PIN. `permissions[]` is empty when not active. `checksum` is the same canonical
`sha256` as for configuration, over `staff[]`; the POS refuses a list that does not match.

The POS applies the list as follows. Only people carrying a back-office `code` are managed; people made on the POS are never touched. A listed
active person is created or updated; a listed inactive person, and any back-office person no longer listed, is switched off, loses all
permissions and has open sessions ended. Applying the same list twice changes nothing. When the back office cannot be reached the last list stays
in force, optionally limited by `POS_STAFF_MAX_AGE_HOURS` (0 = no limit): past that many hours without confirmation, synced people cannot
sign in until the next successful pull. Revocation therefore reaches a connected POS at its next sync run (run `sync:run` every minute or two).

## Reservations (Phase 9)

The till pulls `GET bookings` on every sync (conditional on its checksum) and journals `reservation.synced` for reservations created here or whose status, arrival or table changed. Payloads and rules are in the Back Office project's `docs/SYNC_CONTRACT.md`.


- `ops.sensitive` (Smart Ops) — `audit_id`, `event`, `kind`, `severity` (low|medium|high), `title`, `order_id`, `place`, `waiter`, `actor`, `authorised_by`, `reason`, `amount_cents`, `detail`, `at`. One per sensitive audit row (void, reprint, refund, discount, no-sale and so on).

### Live floor: `POST /api/v1/sync/live` (Smart Ops)
Not an event and not queued: the till sends one snapshot of its floor (kpis, sections with tables, open orders, waiters) on every sync run when something changed (or every 4 minutes). The Back Office keeps only the latest per till.

### Heartbeat answer: `till_writeoffs`
Cash shortages a Back Office manager wrote off (or put on someone other than the cashier), from the last 60 days: `[{id, pos_shift_id, amount_cents, outcome}]`. The till clears each from the cashier's staff account once; it recognises one it has applied by `id`.

## Loyalty (plugin `mensaos-loyalty`)
- `POST /api/v1/sync/loyalty/identify {token, order_ref}` spends the guest's one-time code and returns `guest {ref, name (masked), points, worth_cents, tier, status}`.
- `POST /api/v1/sync/loyalty/quote {ref, order_type, total_cents, lines[{sku,category,qty}]}` has no side effects and returns `offers[{campaign_id, version, name, discount_cents, bonus_points}]`, `discount_cents`, `bonus_points`, `gifts`, `messages`.
- `order.closed` gains `customer` (guest ref) and `loyalty {ref, applied[{campaign_id, version, discount_cents}]}` when loyalty was used. The Back Office commits once per (site, order, campaign) and reverses on `order.voided`.

## Wallets, combos and e-receipts (loyalty 2)
- `loyalty/quote` now takes `ref` optionally (no guest: only automatic combos apply) and lines `{id, sku, category, qty, unit_price_cents}`. It returns `combos[{combo_id, version, name, times, original_cents, package_cents, saving_cents, allocations}]` and a `discount_cents` that already includes the combo saving.
- `loyalty/quote` also takes optional `gift_card_series` and per-line `mod_cents`, and returns `surcharge_cents` (an amount the till adds as an adjustment with sign +1) and `custom_discount_percent` (the most a cashier may take off, 0 = none). Each offer carries its own `surcharge_cents`.
- `POST customers/assist/start {phone}` texts a 6-digit code (always answers `{sent:true}`); `POST customers/assist/verify {phone, code}` returns `customer{number,name,card_number}` or `BAD_CODE`. `GET customers` honours the store setting that sends only guests served at that site. `GET gift-cards/{number}` includes `series`.
- `loyalty/identify` returns `wallets[{program, name, balance_cents, available_cents, currency, offline{mode, max_cents, grace_hours, secret}}]` and `categories`. The secret is for the till's encrypted cache only.
- `POST wallet/pay {ref, program, amount_cents, order_ref, edge_id, order_cents?, hold_ref?}` is idempotent on `edge_id`. `wallet/reverse {edge_id}`, `wallet/topup {ref, program, amount_cents, edge_id}`, `wallet/hold`, `wallet/release`.
- Event `wallet.debit {edge_id, order_id, ref, program, amount_cents, offline_since}`: an offline spend, always booked; the same `edge_id` as an online attempt makes it a no-op.
- `order.closed` may carry `loyalty.combos` and `eceipt {phone, channel}`; the Back Office sends the e-receipt once per order.
- Offline code: HMAC-SHA256(secret, 8-byte big-endian floor(unix/300)), dynamic truncation, 8 digits; accept the current window and one either side.

## Modifiers on sale lines, and immediate push (stock)

Each `order.closed` line gains `modifiers[{name, qty, default_qty, half}]`: the choices on that line (toppings, extras, ingredients taken off), not the containers of a weighed item. `qty` is the number of portions chosen, `default_qty` the number the item already includes, `half` true for a half-pizza topping. The Back Office takes stock out for the portions above `default_qty` (halved when `half`) times the line's quantity.

The till sends `order.closed`, `order.voided`, `payment.succeeded` and `refund.issued` right after the request that made them (`POS_SYNC_PUSH_ON_CLOSE`, default on); the 30-second run stays as the safety net. The Back Office ignores an event it already has, so both can send the same event.

## Production place on sale lines (stock routing)

Each `order.closed` line carries `production_place` (the Back Office code of the place that makes the item), and each modifier carries `production_place` when its group is made at a place of its own (null: it follows the item). The Back Office takes stock out of the store that serves that place; categories play no part. A line without a place takes no stock there and is counted as skipped.

## Commands (Back Office to till)
- `GET /api/v1/sync/commands?terminal=T1` returns `{ok, commands: [{id, device, command: "test"}]}` for this site and till (a command with no till goes to whichever asks first). A command not finished in two minutes is offered again.
- `POST /api/v1/sync/commands/{id}/result` with `{ok: bool, message}` records the outcome.
- Modifier option lines in a modifier group's `options` text are `Name | extra price | default | PRODUCTION-PLACE-CODE`; the last column is optional.

## Online orders (website orders, Back Office to till)
- `GET /api/v1/sync/online-orders` returns `{ok, orders: [{ref, mode: delivery|pickup|dine_in, customer{name,phone,email}, address{street,landmark,district,lat,lng}, table, lines[{sku,name,size,qty,unit,total,note}], notes, fee_cents, total_cents, zone, promised_at, payment{method,status,ref}}]}`: orders not yet taken whose payment is `unpaid` (cash, card at delivery) or `paid` (M-Pesa, card). Prices are in major units.
- `POST .../online-orders/ack {refs: [..]}` after the till has entered them; an order not acked is offered again.
- `POST .../online-orders/states {states: {ref: accepted|preparing|ready|out|completed|cancelled}}` reports progress; unknown states are ignored.

### Online orders: later additions
- Each order also carries `as_tab` (general QR code: open a tab named after `customer.name` with `table` as typed), `settle` (record `payment.status = paid` as the payment and settle) and `etims` (issue a KRA eTIMS receipt for it).
- Each line may carry `mods: [{group, group_name, option, price}]`. `group` is the Back Office modifier group code; `price` is the extra per portion in major units; `unit` stays the item's own price.

### Online orders: loyalty
- Orders carry `discount_cents` (all loyalty discounts: combos, offers and points) and `loyalty: {guest (customer number), label, applied[{campaign_id, version, name, discount_cents, bonus_points}], combos[], gifts[], messages[], bonus_points, redeem_points}`. `total_cents` is already net of the discount. Points are spent at the Back Office when the order is placed and returned if it is cancelled.

- Website orders (`online-orders`): `loyalty.surcharge_cents` (optional) is a campaign surcharge already included in `total_cents`; the till adds it as an adjustment with sign +1.
