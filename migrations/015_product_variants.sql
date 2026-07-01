CREATE TABLE IF NOT EXISTS product_variants (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    product_id      INT NOT NULL COMMENT 'FK → products_services.id',
    code            VARCHAR(50) NOT NULL,
    name            VARCHAR(150) NOT NULL,
    description     TEXT,
    unit_amount     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    sort_order      INT NOT NULL DEFAULT 0,
    status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pv_code (code),
    KEY idx_pv_product (product_id),
    KEY idx_pv_status (status),
    CONSTRAINT fk_pv_product FOREIGN KEY (product_id)
        REFERENCES products_services (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE products_services ADD COLUMN has_variants TINYINT(1) NOT NULL DEFAULT 0 AFTER sort_order;

INSERT IGNORE INTO products_services (code, name, description, category, pricing_type, unit_amount, has_variants, status, sort_order)
VALUES ('CAR_STICKER', 'Car Sticker', 'Vehicle sticker fee', 'fee', 'fixed', 0.00, 1, 'active', 90);

INSERT IGNORE INTO product_variants (product_id, code, name, description, unit_amount, sort_order)
SELECT id, 'CAR_STICKER_4WHEEL', '4-Wheel Vehicle', 'Cars, SUVs, vans, trucks', 200.00, 1
FROM products_services WHERE code = 'CAR_STICKER';

INSERT IGNORE INTO product_variants (product_id, code, name, description, unit_amount, sort_order)
SELECT id, 'CAR_STICKER_2WHEEL', '2/3-Wheel Vehicle', 'E-bikes, trikes, motorcycles', 150.00, 2
FROM products_services WHERE code = 'CAR_STICKER'
