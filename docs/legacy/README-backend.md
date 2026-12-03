# Mentor POS — Backend Setup (Login & Auth slice)

This is the first slice of the PHP backend: staff PIN login, session
handling, and logout. The rest of the app (menu, orders, tables, etc.)
still runs on its own local demo data in JS — this wires up exactly
the login screen and the dashboard's session guard, on top of a real
MySQL/MariaDB database.

## 1. Requirements

- PHP 8.1+ with the `pdo_mysql` extension
- MySQL or MariaDB, reachable from the machine running PHP

## 2. Create the database

```bash
mysql -u root -p < database/schema.sql
```

This creates the `mentor_pos` database and an empty `staff` table.

## 3. Configure credentials

Edit `api/config.php`, or — preferred — set environment variables
before starting PHP so nothing sensitive lives in the repo:

```bash
export DB_HOST=127.0.0.1
export DB_NAME=mentor_pos
export DB_USER=root
export DB_PASS=yourpassword
```

## 4. Seed demo staff

PINs are hashed in PHP (`password_hash()`), never written as raw SQL,
so seeding is a script rather than part of schema.sql:

```bash
php database/seed.php
```

This creates four demo accounts:

| Name   | Role    | PIN  |
|--------|---------|------|
| Kerry  | manager | 1234 |
| James  | server  | 2345 |
| Eugene | server  | 3456 |
| Lily   | server  | 4567 |

These are for local development only — change or remove them before
this touches a real venue.

## 5. Run the app through PHP, not file://

Sessions and `fetch()` calls to the API need a real HTTP origin.
From the project root:

```bash
php -S localhost:8000
```

Then open **http://localhost:8000/index.html** (not the file directly).
Signing in with one of the PINs above should land you on `menu.html`
with that staff member's name in the Team tile instead of the static
"Kerry" placeholder, and the lock icon will actually end the session
before returning to the PIN screen.

If you open the HTML files directly (file://) instead of through a
server, the front end still works exactly as before this change — the
login screen falls back to its old static-demo redirect, since there's
no server there to talk to.

## What's implemented

- `api/auth/login.php` — verifies a PIN against every active staff
  member's bcrypt hash, starts a session, throttles repeated failures
  (5 wrong attempts → 30s lockout per session).
- `api/auth/logout.php` — destroys the session.
- `api/auth/me.php` — returns the signed-in staff member, or 401.

### Order-taking slice (Orders section: Tabs / Floor Plan / All Tables / By Waiter)

- `api/permissions.php` — role → allowed view modes map. Assumption
  (not specified in the brief): servers get Tabs, Floor Plan, and All
  Tables; By Waiter — which shows every other server's order detail —
  is manager-only. Adjust the map if that split is wrong.
- `api/permissions/me.php` — returns the current role's allowed views;
  `assets/js/order-view-permissions.js` uses this to hide bottom-bar
  buttons the signed-in role can't use, on all four Orders pages.
- `api/tables/floorplan.php` — sections + tables + each table's live
  order status (available / idle / occupied / flagged / urgent, based
  on `TABLE_FLAG_MINUTES` / `TABLE_URGENT_MINUTES` in
  `api/orders/_helpers.php`).
- `api/tables/all_tables.php` — clocked-in waiters (or anyone with an
  open table order) and the tables they're serving.
- `api/tables/by_waiter.php` — same waiter list, with full order/item
  detail per table.
- `api/tabs/list.php` / `api/tabs/create.php` — same shape as All
  Tables/By Waiter but for tabs (name-based, not table-based). Tabs
  are always created under the logged-in staff member — the API never
  trusts a client-supplied waiter id.
- `api/orders/open.php` — opens a real order for a free table (called
  when you tap an available table on the Floor Plan).
- `api/orders/close.php` — closes an order; only its owning waiter or
  a manager can close it.
- `api/orders/_helpers.php` — shared `fetch_open_orders()` /
  `order_status()` so all four views agree on what "open" and
  "flagged/urgent" mean.

**Every one of the four Orders pages** (`dine-in.html`, `all-tables.html`,
`by-waiter.html`, `tabs.html`) now tries its real endpoint first and
falls back to the same local demo dataset it always had if the API
isn't reachable — so the frontend is still fully browsable on its own
over file://, and nothing regresses while you get MySQL running.

Run `php database/seed.php` again after pulling this in (on a fresh
database) to get demo sections/tables/orders/tabs to look at
immediately — it seeds 3 sections, ~30 tables, 5 open table orders,
and 2 tabs on top of the 4 staff accounts.

## Phase 0 / Phase 1: the guide-driven data model

`database/schema_v2.sql` is the full target schema from
`Mentor-POS-Development-Guide.html` (Order/OrderGuest/OrderItem/
ItemModifier/Discount/PriceList, the Appendix A permissions matrix,
and the Appendix B audit log) — a standalone schema for review,
separate from the live `mentor_pos` database.

`database/migration_001_add_v2_tables.sql` is the practical first
step: it adds `permissions`, `staff_permissions`, `audit_log`,
`order_guests`, and `discounts` to the **live** database additively,
without touching or renaming anything the current API depends on.
Run it after `schema.sql` + `seed.php`:

```bash
mysql -u root -p mentor_pos < database/migration_001_add_v2_tables.sql
```

Audit logging is already wired into `orders/open.php`,
`orders/close.php`, and `tabs/create.php` via `api/audit.php`'s
`log_event()` — it fails silently if the migration hasn't been run
yet, so nothing breaks if you pull this before running the migration.

See `database/MIGRATION-NOTES.md` for the full gap analysis between
the current schema and the guide's data model, and the suggested
order to bring the rest of the API in line with it.

## What's next

- **Order Screen itself** doesn't read `?order=`/`?table=` from the
  URL yet — tapping a table now correctly opens/loads a real order
  server-side and links to `order-screen.html?order=123`, but that
  page still shows its own static demo ticket regardless of the query
  string. Wiring the Order Screen up to `order_items` is the natural
  next step so adding/firing items there actually persists.
- **Kitchen Display** and **Out of Stock** still run on entirely local
  data, disconnected from `order_items` — once Order Screen writes
  real rows, both of those become straightforward reads against the
  same table.
- No menu/pricing API yet — `unit_price` on `order_items` has to be
  supplied by whatever creates the item; there's no `menu_items` table
  yet to look prices up against.

