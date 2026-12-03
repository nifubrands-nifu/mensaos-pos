-- Mentor POS — schema, staff/auth slice.
-- Run once against a MySQL/MariaDB server, e.g.:
--   mysql -u root -p < database/schema.sql

CREATE DATABASE IF NOT EXISTS mentor_pos
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE mentor_pos;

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

-- Staff PINs are never stored in plain text or as raw SQL — see
-- database/seed.php, which hashes them with PHP's password_hash()
-- before inserting. Running schema.sql alone creates an empty,
-- ready-to-seed staff table.

-- ============================================================
-- Order-taking slice: sections, tables, orders, order items.
-- ============================================================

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

-- An order is either a table order (table_id set) or a tab (tab_name
-- set, table_id NULL) — "tabs work exactly like tables, they just
-- don't exist until created and are named rather than numbered."
CREATE TABLE IF NOT EXISTS orders (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    order_type     ENUM('table','tab','quick_service','take_out') NOT NULL,
    table_id       INT NULL,
    tab_name       VARCHAR(60) NULL,
    customer_phone VARCHAR(30) NULL,
    waiter_id      INT NOT NULL,
    guest_count    INT NOT NULL DEFAULT 1,
    status         ENUM('open','closed') NOT NULL DEFAULT 'open',
    discount_pct   DECIMAL(5,2) NOT NULL DEFAULT 0,
    surcharge_pct  DECIMAL(5,2) NOT NULL DEFAULT 0,
    opened_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at      DATETIME NULL,
    CONSTRAINT fk_orders_table  FOREIGN KEY (table_id)  REFERENCES restaurant_tables(id) ON DELETE SET NULL,
    CONSTRAINT fk_orders_staff FOREIGN KEY (waiter_id) REFERENCES staff(id),
    CONSTRAINT chk_order_target CHECK (
        (order_type = 'table' AND table_id IS NOT NULL AND tab_name IS NULL) OR
        (order_type = 'tab'   AND table_id IS NULL AND tab_name IS NOT NULL) OR
        (order_type IN ('quick_service','take_out') AND table_id IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS order_items (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    order_id      INT NOT NULL,
    name          VARCHAR(120) NOT NULL,
    course        VARCHAR(40) NULL,
    guest_number  INT NOT NULL DEFAULT 1,
    qty           INT NOT NULL DEFAULT 1,
    unit_price    DECIMAL(8,2) NOT NULL DEFAULT 0,
    is_modifier   TINYINT(1) NOT NULL DEFAULT 0,
    status        ENUM('queued','cooking','served') NOT NULL DEFAULT 'queued',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_orders_status  ON orders(status);
CREATE INDEX idx_orders_waiter  ON orders(waiter_id);
CREATE INDEX idx_orders_table   ON orders(table_id);
CREATE INDEX idx_items_order    ON order_items(order_id);
