-- Migration: 011_property_services
-- Database:  Tenant DB (hoaph_{slug})
-- Purpose:   Per-property service subscriptions for catalog-driven billing.
--            Links properties to products_services catalog items.
-- Date:      2026-04-18

-- ─── Property ↔ Service assignments ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS property_services (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    property_id     INT NOT NULL                   COMMENT 'FK → properties.id',
    product_id      INT NOT NULL                   COMMENT 'FK → products_services.id',
    status          ENUM('active','paused','cancelled') NOT NULL DEFAULT 'active',
    started_at      DATE NOT NULL                  COMMENT 'Billing starts from this date',
    ended_at        DATE DEFAULT NULL              COMMENT 'NULL = ongoing; set on cancel/pause',
    override_amount DECIMAL(12,2) DEFAULT NULL     COMMENT 'Per-property price override (NULL = use catalog price)',
    notes           TEXT DEFAULT NULL,
    created_by      INT NOT NULL                   COMMENT 'FK → users.id',
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_propserv_prop_product (property_id, product_id),
    INDEX idx_propserv_product (product_id),
    INDEX idx_propserv_status  (status),

    CONSTRAINT fk_propserv_property FOREIGN KEY (property_id) REFERENCES properties(id),
    CONSTRAINT fk_propserv_product  FOREIGN KEY (product_id)  REFERENCES products_services(id),
    CONSTRAINT fk_propserv_creator  FOREIGN KEY (created_by)  REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Track this migration ────────────────────────────────────────────────────
INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('011_property_services.sql', SHA2('011_property_services', 256));
