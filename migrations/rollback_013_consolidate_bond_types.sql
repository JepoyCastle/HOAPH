-- Rollback 013: Recreate bond_types table from products_services data
-- Run this to undo migration 013 if needed

CREATE TABLE IF NOT EXISTS bond_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE,
    display_name VARCHAR(128) NOT NULL,
    total_amount DECIMAL(10,2) NOT NULL,
    non_refundable_amount DECIMAL(10,2) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Repopulate from products_services
INSERT INTO bond_types (code, display_name, total_amount, non_refundable_amount, active)
SELECT
    LOWER(REPLACE(ps_bond.code, 'BOND_', '')) AS code,
    ps_bond.name AS display_name,
    ps_bond.unit_amount AS total_amount,
    COALESCE(ps_nr.unit_amount, 0.00) AS non_refundable_amount,
    CASE ps_bond.status WHEN 'active' THEN 1 ELSE 0 END AS active
FROM products_services ps_bond
LEFT JOIN products_services ps_nr
    ON ps_nr.code = CONCAT('BOND_NR_', REPLACE(ps_bond.code, 'BOND_', ''))
WHERE ps_bond.code IN ('BOND_INTERIOR', 'BOND_EXTERIOR');
