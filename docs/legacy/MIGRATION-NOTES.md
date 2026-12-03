# Migration Notes: schema.sql → schema_v2.sql

This documents the gap between what the current API (`api/orders/*`,
`api/tables/*`, `api/tabs/*`) runs against today and what
`schema_v2.sql` introduces, so Phase 1 (updating the API layer) has a
concrete checklist instead of starting from scratch.

**Nothing currently running is broken by adding this file** —
`schema_v2.sql` is a separate, standalone schema for review/testing
(point it at a fresh database, e.g. `mentor_pos_v2`). Nothing swaps
over until Phase 1 explicitly updates the endpoints below.

## What stays identical

- `staff`, `sections`, `restaurant_tables` — unchanged.
- `order_items.status` (`queued`/`cooking`/`served`) — kept so
  Kitchen Display keeps working without modification in Phase 1's
  first pass. It's now a derived/coarse view of `is_printed` +
  `cook_started_at` + `served_at`; a later pass can compute it
  instead of storing it, but there's no rush.

## What every endpoint touching `orders` needs to account for

- `orders.order_type` → renamed `service_type` (same values).
- `orders.table_id` → moved to the `order_tables` join table (an
  order can now span more than one table). Every query that did
  `WHERE table_id = ?` becomes a join through `order_tables`.
- New required field: `orders.status` has three more states than
  before (`printed`, `guest_bill_printed` join `open`/`closed`/
  `cancelled`). `api/orders/_helpers.php`'s `order_status()` — which
  currently derives available/occupied/flagged/urgent from timing —
  needs to also account for these lifecycle states, not just elapsed
  time.
- `orders.guest_count` stays, but individual guests are now real rows
  in `order_guests` (with their own id), not just a number. Anything
  that assigned items to "guest 1, guest 2" by plain integer now
  needs to look up/create an `order_guests` row first.

## What every endpoint touching order items needs to account for

- `order_items.guest_id` is now a foreign key to `order_guests.id`,
  not a raw guest number.
- `order_items.qty` is `DECIMAL(8,3)`, not an integer — half-servings
  and weighed quantities are now representable. Any code doing
  `qty++`/`qty--` should keep working (decimal math), but anything
  that formatted qty as `parseInt()` needs to change to a proper
  decimal format.
- Modifiers with their own price/group now belong in `item_modifiers`,
  a real table, instead of being implied by a flag on `order_items`.
  `order_items.is_modifier` is kept only for simple inline-text
  modifiers (the "Balsamic Vinegar" style sub-rows already in the
  Order Screen demo data) — anything with a price or a scheme group
  should go in `item_modifiers` instead.
- `unit_price` replaces the old plain `price` column name.

## New concepts with no existing endpoint at all

These need new API endpoints in Phase 1, not modifications to
existing ones:

- **Discounts** (`discounts` table) — nothing today models a
  per-line or per-order discount as its own record; `orders.discount_pct`
  is kept as a convenience roll-up but the real detail (type, source,
  stackability, who applied it) has nowhere to live until this table
  is wired up.
- **Price lists** (`price_lists` table) — no off-schedule selling,
  no price categories, nothing scheduling-aware exists yet.
- **Audit log** (`audit_log` table) — nothing is currently logged.
  This is the one I'd wire up earliest in Phase 1 regardless of what
  else is prioritized, since retrofitting an audit trail onto
  mutations that already exist is much easier than adding one after
  more mutation types pile up.
- **Permissions** (`permissions` / `staff_permissions`) — the
  existing `api/permissions.php` role→view map (which Orders-section
  views a role can switch to) is a *different* concept from this and
  can stay as-is; this new table is for the guide's 14 action-level
  codes (F_CHO, F_CGC, etc.), which nothing currently checks.

## Suggested Phase 1 order of attack

1. ✅ **Done.** Audit log + a `log_event()` helper
   (`api/audit.php`), wired into `orders/open.php`, `orders/close.php`,
   and `tabs/create.php`. Each now writes an `order_opened`,
   `order_closed` (flagging manager overrides via
   `authorizing_staff_id`), or `tab_created` row.
2. `order_guests` as real rows, updating Order Screen's guest-tab
   logic to create/reference them instead of bare integers. **Not
   started** — this is the bigger lift of the remaining steps, since
   Order Screen currently manages its ticket entirely client-side
   with no persistence API at all; doing this properly means first
   deciding what a "live order detail" GET/PATCH endpoint looks like,
   not just adding a table.
3. ✅ **Done, partially.** `require_permission()` added to
   `bootstrap.php` alongside the existing `require_view()`, backed by
   `has_permission()` (fails open if the migration hasn't run on a
   given install, so this can't lock anyone out of an install that's
   behind). Applied so far only to the one code with an unambiguous
   mapping to an existing action: **`F_CHO`** ("open orders as
   waiter") now guards both `orders/open.php` and `tabs/create.php`.
   The other 13 codes aren't wired to anything yet — most don't have
   a corresponding endpoint to attach to until step 2 and step 4
   exist (e.g. `F_CGC` needs a "change guest count" endpoint,
   `F_COW`/`F_AOT` need real transfer endpoints).
4. Discounts as real rows, replacing the `orders.discount_pct` demo
   value in Order Screen's discount editor.
5. Everything else per the phased roadmap already discussed.

**To actually test step 3**, run `database/seed_v2_permissions.php`
after the migration — a server without `F_CHO` assigned (edit the
`$SERVER_PERMISSIONS` bundle to leave it off, re-seed) should get a
403 from both endpoints instead of silently succeeding.
