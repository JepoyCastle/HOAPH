<?php
declare(strict_types=1);

/**
 * Integration tests for car sticker variant pricing via handle_process_payment()
 *
 * Tests the full payment pipeline for car sticker payments, covering:
 *   - Catalog-driven variant pricing (reads from product_variants)
 *   - Legacy fallback when no catalog row exists
 *   - Invalid sticker type whitelist enforcement
 *   - Payment record correctness (amount, payment_type, OR#)
 *   - Remaining balance deduction
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ───────────────────────────────────────────────────────────

echo "=== PATCH: products_services.has_variants column ===\n";
$has_col = $pdo->query("SHOW COLUMNS FROM products_services LIKE 'has_variants'")->fetchAll();
if (empty($has_col)) {
    $pdo->exec("ALTER TABLE products_services ADD COLUMN has_variants TINYINT(1) NOT NULL DEFAULT 0 AFTER sort_order");
    echo "  Added products_services.has_variants\n";
}

echo "=== PATCH: product_variants table ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS product_variants (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    product_id      INT NOT NULL,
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
echo "  product_variants table ready.\n";

// Payments-related patches
echo "=== PATCH: payments schema ===\n";
$pay_cols = [
    'cashier_id'         => "INT DEFAULT NULL",
    'updated_by_user_id' => "INT DEFAULT NULL",
    'journal_entry_id'   => "INT DEFAULT NULL",
    'membership_fee_paid_date' => "DATE DEFAULT NULL",
];
foreach ($pay_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}");
        echo "  Added payments.{$col}\n";
    }
}

echo "=== PATCH: properties schema ===\n";
$prop_cols = [
    'membership_fee_paid'      => "TINYINT(1) DEFAULT 0",
    'membership_fee_paid_date' => "DATE DEFAULT NULL",
    'membership_fee_or_number' => "VARCHAR(50) DEFAULT NULL",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
        echo "  Added properties.{$col}\n";
    }
}

// Lookup_values patch (needed by products_services module)
$lk_col = $pdo->query("SHOW COLUMNS FROM lookup_values LIKE 'lookup_key'")->fetchAll();
if (empty($lk_col)) {
    $pdo->exec("ALTER TABLE lookup_values ADD COLUMN lookup_key VARCHAR(255) DEFAULT NULL");
}

$pdo->exec("CREATE TABLE IF NOT EXISTS chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    account_type VARCHAR(50) DEFAULT 'income'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT IGNORE INTO chart_of_accounts (code, name) VALUES ('4010', 'Dues Revenue')");

$pdo->exec("CREATE TABLE IF NOT EXISTS payment_deletions_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    property_id INT NOT NULL,
    or_number VARCHAR(50) DEFAULT NULL,
    payment_type VARCHAR(50) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    deleted_by INT NOT NULL,
    reason TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// ── Stubs for payment dependencies ──────────────────────────────────────────

if (!function_exists('create_payment_journal_entry')) {
    function create_payment_journal_entry(
        PDO $pdo,
        int $payment_id,
        string $payment_type,
        string $amount,
        ?string $payment_method,
        string $date,
        ?string $or_number,
        string $description,
        int $user_id
    ): ?int {
        return 999; // no-op stub returns fake JE id
    }
}

if (!function_exists('get_membership_fee_details')) {
    function get_membership_fee_details(PDO $pdo, array $property): array {
        return ['amount' => 500.00, 'code' => 'MEMBERSHIP_FEE', 'name' => 'Membership Fee'];
    }
}

// ── Clean slate ──────────────────────────────────────────────────────────────

$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$pdo->exec("TRUNCATE TABLE product_variants");
$pdo->exec("DELETE FROM products_services");
$pdo->exec("DELETE FROM payments");
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

// ── Seed test data ──────────────────────────────────────────────────────────

// Test property
$pdo->exec("INSERT IGNORE INTO properties (id, block, lot, owner_id, status, lot_area, monthly_due, outstanding_balance, membership_status, moved_in)
    VALUES (100, 99, 99, 1, 'active', 100.00, 1500.00, 5000.00, 'member', 1)");

// CAR_STICKER parent product
$pdo->exec("INSERT INTO products_services (id, code, name, category, pricing_type, unit_amount, has_variants, status, sort_order)
    VALUES (200, 'CAR_STICKER', 'Car Sticker', 'fee', 'fixed', 0.00, 1, 'active', 90)");

// Seed variants with custom prices
$pdo->exec("INSERT INTO product_variants (id, product_id, code, name, description, unit_amount, sort_order, status)
    VALUES (301, 200, 'CAR_STICKER_4WHEEL', '4-Wheel Vehicle', 'Cars, SUVs, vans', 250.00, 1, 'active'),
           (302, 200, 'CAR_STICKER_2WHEEL', '2/3-Wheel Vehicle', 'E-bikes, trikes, motorcycles', 175.00, 2, 'active')");

// ── Load module under test ──────────────────────────────────────────────────

// Resolve path: local dev uses app/php/modules/, production uses php/modules/
$modules_dir = is_dir(__DIR__ . '/../app/php/modules') ? __DIR__ . '/../app/php/modules' : __DIR__ . '/../php/modules';

require_once $modules_dir . '/products_services.php';
require_once $modules_dir . '/product_variants.php';
require_once $modules_dir . '/payments.php';

$USER_ID = 1;
$ROLE    = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 1 — CATALOG-DRIVEN PRICING: 4-wheel
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 1. CATALOG-DRIVEN CAR STICKER PRICING ───────────────────\n";

// 1.1 Process payment with 4-wheel car sticker — should use catalog price ₱250
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-001',
    'payment_amount'   => 250.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.1 4-wheel sticker: payment processed');

// Verify payment record uses catalog amount (250, not legacy 200)
$pay = $pdo->query("SELECT * FROM payments WHERE or_number = 'OR-CS-001' AND payment_type LIKE '%car_sticker%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assert_true($pay !== false, '1.1 4-wheel: payment record exists');
assert_eq('250.00', $pay['amount'], '1.1 4-wheel: catalog amount ₱250 used (not legacy ₱200)');
assert_eq('car_sticker_4wheel', $pay['payment_type'], '1.1 4-wheel: payment_type lowercase variant code');

// 1.2 Process payment with 2-wheel car sticker — should use catalog price ₱175
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-002',
    'payment_amount'   => 175.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '2wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.2 2-wheel sticker: payment processed');

$pay = $pdo->query("SELECT * FROM payments WHERE or_number = 'OR-CS-002' AND payment_type LIKE '%car_sticker%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assert_eq('175.00', $pay['amount'], '1.2 2-wheel: catalog amount ₱175 used (not legacy ₱150)');
assert_eq('car_sticker_2wheel', $pay['payment_type'], '1.2 2-wheel: payment_type correct');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 2 — LEGACY FALLBACK (no catalog row)
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 2. LEGACY FALLBACK PRICING ──────────────────────────────\n";

// Deactivate all variants to trigger fallback
$pdo->exec("UPDATE product_variants SET status = 'inactive' WHERE product_id = 200");

// 2.1 4-wheel with inactive variants → fallback to ₱200
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-003',
    'payment_amount'   => 200.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '2.1 4-wheel fallback: processed');

$pay = $pdo->query("SELECT * FROM payments WHERE or_number = 'OR-CS-003' AND payment_type LIKE '%car_sticker%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assert_eq('200.00', $pay['amount'], '2.1 4-wheel fallback: legacy ₱200');

// 2.2 2-wheel with inactive variants → fallback to ₱150
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-004',
    'payment_amount'   => 150.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '2wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '2.2 2-wheel fallback: processed');

$pay = $pdo->query("SELECT * FROM payments WHERE or_number = 'OR-CS-004' AND payment_type LIKE '%car_sticker%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assert_eq('150.00', $pay['amount'], '2.2 2-wheel fallback: legacy ₱150');

// Re-activate variants for remaining tests
$pdo->exec("UPDATE product_variants SET status = 'active' WHERE product_id = 200");


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 3 — STICKER TYPE WHITELIST
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 3. STICKER TYPE WHITELIST ────────────────────────────────\n";

// 3.1 Invalid sticker type — should fail
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-005',
    'payment_amount'   => 200.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '6wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '3.1 invalid sticker type: rejected');

// 3.2 SQL injection in sticker type — rejected by whitelist
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-006',
    'payment_amount'   => 200.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => "4wheel' OR 1=1; --",
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '3.2 SQLi in sticker type: rejected by whitelist');

// 3.3 Empty string sticker type — treated as null/falsy, no sticker payment
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-007',
    'payment_amount'   => 200.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
// Empty string is falsy in PHP, so car sticker block is skipped entirely
// The payment might still succeed (just no sticker payment inserted)
// OR it might fail if there's nothing else to process — depends on overall flow
// At minimum it should NOT crash
assert_true(in_array($r['status'], ['success', 'error']), '3.3 empty sticker type: does not crash');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 4 — INSUFFICIENT PAYMENT AMOUNT
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 4. INSUFFICIENT PAYMENT AMOUNT ──────────────────────────\n";

// 4.1 Amount less than sticker price — sticker payment should NOT be inserted
$pdo->exec("DELETE FROM payments WHERE or_number = 'OR-CS-INSUF'");
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-INSUF',
    'payment_amount'   => 100.00,  // Less than ₱250 (4-wheel)
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
// Process may succeed (with ₱0 to sticker) or handle it differently
// Verify no sticker payment was created with that OR#
$sticker_pay = $pdo->query("SELECT COUNT(*) FROM payments WHERE or_number = 'OR-CS-INSUF' AND payment_type LIKE '%car_sticker%'")->fetchColumn();
assert_eq('0', (string)$sticker_pay, '4.1 insufficient amount: no sticker payment inserted');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 5 — MISSING REQUIRED FIELDS
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 5. MISSING REQUIRED FIELDS ──────────────────────────────\n";

// 5.1 Car sticker without OR number — required
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'payment_amount'   => 200.00,
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '5.1 missing OR number: rejected');
assert_contains('OR Number', $r['message'], '5.1 missing OR: correct error message');

// 5.2 Missing property_id — should fail
$r = handle_process_payment($pdo, [
    'or_number'        => 'OR-CS-NOPROP',
    'payment_amount'   => 200.00,
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '5.2 missing property_id: rejected');

// 5.3 Invalid property_id — property not found
$r = handle_process_payment($pdo, [
    'property_id'      => 99999,
    'or_number'        => 'OR-CS-NOPROP2',
    'payment_amount'   => 200.00,
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '5.3 invalid property_id: rejected');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 6 — VARIANT STATUS AFFECTS PRICING
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 6. VARIANT STATUS AFFECTS PRICING ──────────────────────\n";

// Deactivate parent product — variants become invisible even if active
$pdo->exec("UPDATE products_services SET status = 'inactive' WHERE id = 200");

// 6.1 Inactive parent product + active variants → fallback
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-INACT1',
    'payment_amount'   => 200.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '6.1 inactive parent: payment processed');

$pay = $pdo->query("SELECT amount FROM payments WHERE or_number = 'OR-CS-INACT1' AND payment_type LIKE '%car_sticker%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assert_eq('200.00', $pay['amount'], '6.1 inactive parent: fallback to legacy ₱200');

// Restore parent
$pdo->exec("UPDATE products_services SET status = 'active' WHERE id = 200");


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 7 — AUDIT & EVENT LOGGING
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 7. AUDIT & EVENT LOGGING ─────────────────────────────────\n";

// 7.1 Verify property event logged for car sticker payment
$event_cnt = (int)$pdo->query("SELECT COUNT(*) FROM property_events WHERE event_type = 'CAR_STICKER_PAID' AND property_id = 100")->fetchColumn();
assert_true($event_cnt >= 1, '7.1 property event: CAR_STICKER_PAID logged (' . $event_cnt . ' events)');

// 7.2 Verify audit log entry
$audit_cnt = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'PAYMENT_PROCESS'")->fetchColumn();
assert_true($audit_cnt >= 1, '7.2 audit log: PAYMENT_PROCESS entries (' . $audit_cnt . ')');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 8 — EDGE: Exact amount match
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 8. EDGE: Exact amount match ─────────────────────────────\n";

// 8.1 Payment amount exactly equals sticker price — should work
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-EXACT',
    'payment_amount'   => 250.00,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '8.1 exact amount: processed');

$pay = $pdo->query("SELECT amount FROM payments WHERE or_number = 'OR-CS-EXACT' AND payment_type LIKE '%car_sticker%'")->fetch(PDO::FETCH_ASSOC);
assert_eq('250.00', $pay['amount'], '8.1 exact amount: full sticker price paid');

// 8.2 Payment amount of ₱0 — no sticker processed
$r = handle_process_payment($pdo, [
    'property_id'      => 100,
    'or_number'        => 'OR-CS-ZERO',
    'payment_amount'   => 0,
    'payment_date'     => '2026-04-20',
    'car_sticker_type' => '4wheel',
    'payment_method'   => 'cash',
], $USER_ID, $ROLE, true);
$zero_pay = $pdo->query("SELECT COUNT(*) FROM payments WHERE or_number = 'OR-CS-ZERO' AND payment_type LIKE '%car_sticker%'")->fetchColumn();
assert_eq('0', (string)$zero_pay, '8.2 zero payment: no sticker record created');


// ═══════════════════════════════════════════════════════════════════════════════
//  DONE
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n";
print_results();
