-- Mentor POS — Order & Guest Management data model (v2)
-- Built directly from Mentor-POS-Development-Guide.html §1 (Core
-- Concepts & Data Model), Appendix A (Permissions Matrix), and
-- Appendix B (Event Log & Audit Hooks).
--
-- This is a NEW schema, not a patch to database/schema.sql. The
-- current schema.sql is what the existing PHP API (api/orders/*,
-- api/tables/*, api/tabs/*) and the Vue app already run against —
-- swapping straight to this one would break every endpoint that
-- reads/writes `orders`/`order_items` today. Treat this file as the
-- Phase 0 target: review it, then Phase 1 is updating the API layer
-- to match it (see database/MIGRATION-NOTES.md alongside this file).
--
-- Run against a fresh database for review/testing:
--   mysql -u root -p mentor_pos_v2 < database/schema_v2.sql
-- (create the database first: CREATE DATABASE mentor_pos_v2;)

-- ============================================================
-- Staff, sections, tables — unchanged from schema.sql.
-- Repeated here so this file is runnable on its own for review.
-- ============================================================

CREATE TABLE IF NOT EXISTS staff (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(80)  NOT NULL,
    role           VARCHAR(40)  NOT NULL DEFAULT 'server',
    pin_hash       VARCHAR(255) NOT NULL,
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    clocked_in_at  DATETIME     NULL,
    last_login_at  DATETIME     NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sections (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(60) NOT NULL,
    sort_order  INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS restaurant_tables (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    section_id  INT NOT NULL,
    label       VARCHAR(20) NOT NULL,
    shape       ENUM('square','circle') NOT NULL DEFAULT 'square',
    pos_x       DECIMAL(5,2) NOT NULL DEFAULT 50,
    pos_y       DECIMAL(5,2) NOT NULL DEFAULT 50,
    seats       INT NOT NULL DEFAULT 2,
    CONSTRAINT fk_tables_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Permissions matrix (Appendix A) — a lookup table + a per-staff
-- join, rather than a single `role` string. A role like "manager"
-- is now just a convenient bundle of these codes at seed time, not
-- something the API checks directly.
-- ============================================================

CREATE TABLE IF NOT EXISTS permissions (
    code   VARCHAR(20) PRIMARY KEY,
    label  VARCHAR(120) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO permissions (code, label) VALUES
    ('F_CHO',  'Open orders as waiter'),
    ('F_COW',  'Authorise transfer of order to another waiter'),
    ('F_CMP',  'Change the number of the table with printed items'),
    ('F_AOT',  'Create and edit orders of other waiters'),
    ('F_OMO',  'Authorise moving selected items into a new/different order'),
    ('F_CGC',  'Change the number of guests'),
    ('F_DP',   'Delete printed items from order before printing guest bill'),
    ('F_CCB',  'Cancel guest bill'),
    ('F_IDGC', 'Set surcharge or discount by guest card'),
    ('F_IDCN', 'Set surcharge or discount by guest card without swiping'),
    ('F_ID',   'Set a surcharge or discount for order'),
    ('F_IPS',  'Manage price schedule / sell off-schedule'),
    ('F_EFA',  'Allow fractional quantity of product'),
    ('F_VPSD', 'View wages on personal page');

CREATE TABLE IF NOT EXISTS staff_permissions (
    staff_id        INT NOT NULL,
    permission_code VARCHAR(20) NOT NULL,
    PRIMARY KEY (staff_id, permission_code),
    CONSTRAINT fk_sp_staff FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_sp_perm  FOREIGN KEY (permission_code) REFERENCES permissions(code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Registered customers — the "bound guest" concept from §1.
-- Guest binding is order-scoped (see order_customers below), not a
-- property of the customer record itself.
-- ============================================================

CREATE TABLE IF NOT EXISTS customers (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    name              VARCHAR(120) NOT NULL,
    phone             VARCHAR(40)  NULL,
    card_number       VARCHAR(60)  NULL,
    card_type         VARCHAR(40)  NULL,
    price_category_id INT NULL, -- FK to price_lists, added below after that table exists
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Price lists (§21). schedule_days_mask is a 7-bit mask, bit 0 =
-- Sunday .. bit 6 = Saturday, evaluated together with the start/end
-- time-of-day for a simple time-window schedule. `schedule_type =
-- 'cron'` is reserved for a future real cron-expression scheduler —
-- store the raw expression in schedule_cron and leave interpretation
-- to the application layer rather than the database.
-- ============================================================

CREATE TABLE IF NOT EXISTS price_lists (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    name                VARCHAR(80) NOT NULL,
    schedule_type       ENUM('none','time_window','cron') NOT NULL DEFAULT 'none',
    schedule_start_time TIME NULL,
    schedule_end_time   TIME NULL,
    schedule_days_mask  TINYINT UNSIGNED NULL,
    schedule_cron       VARCHAR(120) NULL,
    is_base             TINYINT(1) NOT NULL DEFAULT 0,
    effective_from      DATE NULL,
    effective_to        DATE NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE customers
    ADD CONSTRAINT fk_customers_price_category
    FOREIGN KEY (price_category_id) REFERENCES price_lists(id) ON DELETE SET NULL;

-- ============================================================
-- Orders (§1, §2-§20 throughout). Status enum matches the guide's
-- lifecycle exactly: open -> printed -> guest_bill_printed ->
-- closed/cancelled. `service_type` covers dine_in/tab/quick_service/
-- take_out the way the existing schema's order_type did, renamed to
-- match the guide's vocabulary.
-- ============================================================

CREATE TABLE IF NOT EXISTS orders (
    id                     INT AUTO_INCREMENT PRIMARY KEY,
    status                 ENUM('open','printed','guest_bill_printed','closed','cancelled') NOT NULL DEFAULT 'open',
    service_type           ENUM('dine_in','tab','quick_service','take_out') NOT NULL,
    tab_name               VARCHAR(60) NULL, -- set when service_type = 'tab' or 'take_out'
    waiter_id              INT NOT NULL,
    course_mode            TINYINT(1) NOT NULL DEFAULT 0,
    guest_count            INT NOT NULL DEFAULT 1,
    price_list_active_id   INT NULL,
    off_schedule_price_list_id INT NULL,
    is_top_priority        TINYINT(1) NOT NULL DEFAULT 0,
    discount_pct           DECIMAL(5,2) NOT NULL DEFAULT 0, -- convenience roll-up; per-line/per-order detail lives in `discounts`
    surcharge_pct          DECIMAL(5,2) NOT NULL DEFAULT 0,
    opened_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    printed_at             DATETIME NULL,
    guest_bill_at          DATETIME NULL,
    closed_at              DATETIME NULL,
    CONSTRAINT fk_orders_staff FOREIGN KEY (waiter_id) REFERENCES staff(id),
    CONSTRAINT fk_orders_pricelist_active FOREIGN KEY (price_list_active_id) REFERENCES price_lists(id),
    CONSTRAINT fk_orders_pricelist_offsched FOREIGN KEY (off_schedule_price_list_id) REFERENCES price_lists(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One order may span several tables (§4, multi-table orders) — a
-- join table rather than a single table_id column.
CREATE TABLE IF NOT EXISTS order_tables (
    order_id  INT NOT NULL,
    table_id  INT NOT NULL,
    PRIMARY KEY (order_id, table_id),
    CONSTRAINT fk_ot_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_ot_table FOREIGN KEY (table_id) REFERENCES restaurant_tables(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Guest binding is order-scoped (§1). Multi-binding is a store-level
-- setting (allow_multi_binding_customers_to_order), not a per-order
-- flag — enforce that in the application layer, not here.
CREATE TABLE IF NOT EXISTS order_customers (
    order_id     INT NOT NULL,
    customer_id  INT NOT NULL,
    PRIMARY KEY (order_id, customer_id),
    CONSTRAINT fk_oc_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_oc_customer FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- linked_order_refs from §1 — tab merges and order transfers, kept
-- as an explicit link row rather than a denormalized array column so
-- Appendix B's audit trail has something concrete to reference.
CREATE TABLE IF NOT EXISTS order_links (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    order_id       INT NOT NULL,
    linked_order_id INT NOT NULL,
    link_type      ENUM('merge','transfer') NOT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ol_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_ol_linked FOREIGN KEY (linked_order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- OrderGuest (§1, §14-§15). sequence_no is what the UI shows as
-- "Guest 1", "Guest 2". moved_from_order_id supports a guest being
-- carried over during an order transfer/merge without losing their
-- identity (their line items re-parent via order_items.guest_id).
-- ============================================================

CREATE TABLE IF NOT EXISTS order_guests (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    order_id            INT NOT NULL,
    sequence_no         INT NOT NULL,
    display_name        VARCHAR(80) NULL,
    moved_from_order_id INT NULL,
    CONSTRAINT fk_og_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_og_moved_from FOREIGN KEY (moved_from_order_id) REFERENCES orders(id) ON DELETE SET NULL,
    UNIQUE KEY uq_order_guest_seq (order_id, sequence_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- OrderItem (§1, and nearly every workflow section). This is the
-- row every re-parenting operation (§14-§17) ultimately mutates —
-- see the "why the data model matters" note in the guide: splitting,
-- dividing, transferring, and merging are all "change guest_id" /
-- "change order_id" / "change table via order_tables" / "change
-- waiter via orders.waiter_id" applied to rows in this table.
--
-- `status` (queued/cooking/served) is kept from the pre-guide schema
-- for compatibility with the Kitchen Display screen already built;
-- it's a coarser view of is_printed/cook_started_at/served_at and
-- can be derived from those instead once KDS is updated to do so.
-- ============================================================

CREATE TABLE IF NOT EXISTS order_items (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    order_id         INT NOT NULL,
    guest_id         INT NULL,
    name             VARCHAR(120) NOT NULL, -- stand-in for item_ref until a menu_items catalog table exists
    course           VARCHAR(40) NULL,
    qty              DECIMAL(8,3) NOT NULL DEFAULT 1, -- decimal to support half servings / fractional qty (§9)
    unit             ENUM('serving','kg','l') NOT NULL DEFAULT 'serving',
    size_id          INT NULL, -- reserved for an item_sizes catalog table (§7), not modeled yet
    is_printed       TINYINT(1) NOT NULL DEFAULT 0,
    cook_started_at  DATETIME NULL,
    served_at        DATETIME NULL,
    status           ENUM('queued','cooking','served') NOT NULL DEFAULT 'queued',
    price_list_id    INT NULL,
    unit_price       DECIMAL(8,2) NOT NULL DEFAULT 0,
    line_discount    DECIMAL(8,2) NULL,
    mix_group_id     INT NULL, -- rows sharing a mix_group_id are combined into one mixed drink (§11)
    split_parent_id  INT NULL, -- set when this row was split off another item (§13)
    split_ratio      DECIMAL(5,4) NULL, -- e.g. 0.5000 for a half share
    container_id     INT NULL, -- reserved for a container/packaging catalog, not modeled yet
    weight_source    ENUM('scale','manual') NULL, -- populated only for unit = 'kg'/'l' items (§8)
    is_modifier      TINYINT(1) NOT NULL DEFAULT 0, -- true for legacy-style inline modifier text rows; prefer item_modifiers below for anything with its own price
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_items_order  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_items_guest  FOREIGN KEY (guest_id) REFERENCES order_guests(id) ON DELETE SET NULL,
    CONSTRAINT fk_items_pricelist FOREIGN KEY (price_list_id) REFERENCES price_lists(id),
    CONSTRAINT fk_items_split_parent FOREIGN KEY (split_parent_id) REFERENCES order_items(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ItemModifier (§1, §5-§6). Distinct from the legacy is_modifier flag
-- on order_items: this table is for modifiers that carry their own
-- price/group/default-state, which is what §5 (Items with Modifiers)
-- and §6 (Modifier Schemes / Build-Your-Own) actually need.
CREATE TABLE IF NOT EXISTS item_modifiers (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    order_item_id  INT NOT NULL,
    modifier_ref   VARCHAR(120) NOT NULL, -- stand-in for a modifier catalog row
    group_ref      VARCHAR(80) NULL,      -- e.g. "Toppings", "Preparation" — the scheme group this came from
    qty            INT NOT NULL DEFAULT 1,
    is_default     TINYINT(1) NOT NULL DEFAULT 0,
    price          DECIMAL(8,2) NOT NULL DEFAULT 0,
    CONSTRAINT fk_mod_item FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Discount (§1, §20). Can attach to a whole order or a single line.
-- ============================================================

CREATE TABLE IF NOT EXISTS discounts (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    order_id         INT NOT NULL,
    order_item_id    INT NULL,
    type             ENUM('percent','fixed_amount','price_category','coupon','flyer','rounding') NOT NULL,
    source           ENUM('card','name','manual','auto') NOT NULL,
    value            DECIMAL(10,2) NOT NULL,
    stackable        TINYINT(1) NOT NULL DEFAULT 0,
    applied_by_staff_id INT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_disc_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_disc_item  FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_disc_staff FOREIGN KEY (applied_by_staff_id) REFERENCES staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Audit log (Appendix B). One immutable row per money/ownership/
-- stock-changing action. `payload` holds the event-specific fields
-- Appendix B lists (kept as JSON rather than one column per possible
-- field, since the payload shape genuinely differs per event_type).
-- ============================================================

CREATE TABLE IF NOT EXISTS audit_log (
    id          BIGINT AUTO_INCREMENT PRIMARY KEY,
    event_type  VARCHAR(60) NOT NULL, -- e.g. 'order_transferred', 'item_deleted_post_print', 'guest_count_changed',
                                       -- 'discount_applied', 'discount_removed', 'guest_bill_printed', 'guest_bill_voided',
                                       -- 'price_list_changed_off_schedule', 'weight_adjusted_post_cook', 'orders_merged'
    order_id    INT NULL,
    actor_staff_id INT NULL, -- who performed the action
    authorizing_staff_id INT NULL, -- who authorized it, if different (e.g. manager override)
    payload     JSON NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_audit_actor FOREIGN KEY (actor_staff_id) REFERENCES staff(id),
    CONSTRAINT fk_audit_authorizer FOREIGN KEY (authorizing_staff_id) REFERENCES staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_orders_status       ON orders(status);
CREATE INDEX idx_orders_waiter       ON orders(waiter_id);
CREATE INDEX idx_order_items_order   ON order_items(order_id);
CREATE INDEX idx_order_items_guest   ON order_items(guest_id);
CREATE INDEX idx_order_items_split   ON order_items(split_parent_id);
CREATE INDEX idx_discounts_order     ON discounts(order_id);
CREATE INDEX idx_audit_order         ON audit_log(order_id);
CREATE INDEX idx_audit_event_type    ON audit_log(event_type);
