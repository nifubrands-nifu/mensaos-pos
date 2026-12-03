-- Mentor POS — Migration 001: add v2 tables alongside the live schema
--
-- Unlike schema_v2.sql (a standalone schema for review), this is
-- meant to run against the REAL database from schema.sql/seed.php.
-- It only ADDS tables — nothing here touches or renames the existing
-- `orders` / `order_items` columns the current API depends on, so
-- every endpoint that works today keeps working after this runs.
-- Adopting the new tables into existing endpoints happens
-- incrementally afterward (see database/MIGRATION-NOTES.md).
--
-- Run once, after schema.sql + seed.php:
--   mysql -u root -p mentor_pos < database/migration_001_add_v2_tables.sql

USE mentor_pos;

-- ---- Permissions matrix (Appendix A) ----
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

-- ---- Audit log (Appendix B) ----
CREATE TABLE IF NOT EXISTS audit_log (
    id                    BIGINT AUTO_INCREMENT PRIMARY KEY,
    event_type            VARCHAR(60) NOT NULL,
    order_id              INT NULL,
    actor_staff_id        INT NULL,
    authorizing_staff_id  INT NULL,
    payload               JSON NULL,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_audit_actor FOREIGN KEY (actor_staff_id) REFERENCES staff(id),
    CONSTRAINT fk_audit_authorizer FOREIGN KEY (authorizing_staff_id) REFERENCES staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_audit_order      ON audit_log(order_id);
CREATE INDEX idx_audit_event_type ON audit_log(event_type);

-- ---- Order guests as real rows (§1, §14-§15) ----
-- Additive: order_items keeps its existing guest_number INT column
-- for now (nothing currently reads/writes order_guests yet). This
-- table exists so Order Screen's guest-tab logic can start creating
-- real rows here incrementally, per MIGRATION-NOTES.md step 2,
-- without a breaking cutover.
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

-- ---- Discounts as real rows (§1, §20) ----
CREATE TABLE IF NOT EXISTS discounts (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    order_id            INT NOT NULL,
    order_item_id       INT NULL,
    type                ENUM('percent','fixed_amount','price_category','coupon','flyer','rounding') NOT NULL,
    source              ENUM('card','name','manual','auto') NOT NULL,
    value               DECIMAL(10,2) NOT NULL,
    stackable           TINYINT(1) NOT NULL DEFAULT 0,
    applied_by_staff_id INT NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_disc_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_disc_item  FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_disc_staff FOREIGN KEY (applied_by_staff_id) REFERENCES staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_discounts_order ON discounts(order_id);
