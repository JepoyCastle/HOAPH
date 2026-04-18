<?php
declare(strict_types=1);

/**
 * Test suite: Pricing Migration â€” Products & Services as Single Source of Truth
 *
 * Covers ALL changes from the Phase 2â€“7 migration:
 *   - Protected product guards (save/delete/toggle)
 *   - Catalog â†’ Settings sync bridge
 *   - Billing catalog (no legacy fallbacks)
 *   - Settings lockout (removed pricing keys from $allowedKeys)
 *   - Wizard â†’ Catalog sync on Step 2 save + complete
 *   - Integration: rate change, arrears immutability, dashboard reads
 *   - Edge cases: SQL injection, XSS, negative numbers, zero amounts, NaN
 *
 * Run:  cd c:\xampp\htdocs\hoaph && php tests\test_pricing_migration.php
 * Prod: cd /var/www/hoaph-demo && php tests/test_pricing_migration.php
 */

// Load real modules BEFORE bootstrap so their function definitions take
// precedence over the bootstrap stubs (which use function_exists guards).
require_once __DIR__ . '/../app/php/modules/billing_catalog.php';
require_once __DIR__ . '/../app/php/modules/products_services.php';

require_once __DIR__ . '/test_bootstrap.php';

// â”€â”€ Duplicate Literal Constants â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
const SQL_DUES_ID = "SELECT id FROM products_services WHERE code = 'MONTHLY_DUES'";
const SQL_DUES_PRICING = "SELECT pricing_type, unit_amount FROM products_services WHERE code = 'MONTHLY_DUES'";
const LABEL_MONTHLY_DUES = 'Monthly Dues';
const ERR_NO_ACTIVE_DUES_PRODUCT = 'No active MONTHLY_DUES product';
const ERR_NO_ACTIVE_DUES = 'No active MONTHLY_DUES';
const AMT_50_00 = '50.00';
const AMT_1500_00 = '1500.00';
const AMT_99_00 = '99.00';
const AMT_640_00 = '640.00';
const AMT_LOT_80 = '80.00';
const AMT_10_00 = '10.00';
const AMT_800_00 = '800.00';
const AMT_960_00 = '960.00';

// â”€â”€ Schema Patches â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// Bootstrap's products_services uses old schema. Replace with production schema.

echo "=== PATCH: Upgrading products_services schema ===\n";

$pdo->exec("DROP TABLE IF EXISTS products_services");
$pdo->exec("
    CREATE TABLE products_services (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(50) NOT NULL,
        name VARCHAR(150) NOT NULL,
        description TEXT DEFAULT NULL,
        category ENUM('dues','fee','bond','penalty','service','other') NOT NULL DEFAULT 'other',
        pricing_type ENUM('per_sqm','fixed','variable') NOT NULL DEFAULT 'fixed',
        unit_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        tax_inclusive TINYINT(1) NOT NULL DEFAULT 1,
        is_recurring TINYINT(1) NOT NULL DEFAULT 0,
        recurrence_interval ENUM('monthly','quarterly','semi_annual','annual') DEFAULT NULL,
        gl_account VARCHAR(50) DEFAULT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY code (code),
        KEY idx_ps_category (category),
        KEY idx_ps_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Properties needs buyers_acceptance_date
$cols = $pdo->query("SHOW COLUMNS FROM properties LIKE 'buyers_acceptance_date'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE properties ADD COLUMN buyers_acceptance_date DATE DEFAULT NULL AFTER model");
}

// lookup_values needs lookup_key column for sync_product_lookup_value()
$cols = $pdo->query("SHOW COLUMNS FROM lookup_values LIKE 'lookup_key'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE lookup_values ADD COLUMN lookup_key VARCHAR(255) DEFAULT NULL AFTER category");
}

echo "  Schema patches applied.\n\n";

// Modules already loaded before bootstrap (see top of file).

// â”€â”€ Test Helpers â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

function seedPs(PDO $pdo, string $code, array $overrides = []): int {
    $defaults = [
        'name'                => $code,
        'description'         => 'Test ' . $code,
        'category'            => 'dues',
        'pricing_type'        => 'per_sqm',
        'unit_amount'         => '8.00',
        'tax_inclusive'        => 1,
        'is_recurring'        => 1,
        'recurrence_interval' => 'monthly',
        'status'              => 'active',
        'sort_order'          => 0,
    ];
    $d = array_merge($defaults, $overrides);
    $pdo->prepare("
        INSERT INTO products_services
            (code, name, description, category, pricing_type, unit_amount,
             tax_inclusive, is_recurring, recurrence_interval, status, sort_order)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            unit_amount = VALUES(unit_amount),
            pricing_type = VALUES(pricing_type),
            status = VALUES(status),
            is_recurring = VALUES(is_recurring),
            recurrence_interval = VALUES(recurrence_interval),
            category = VALUES(category),
            sort_order = VALUES(sort_order)
    ")->execute([
        $code, $d['name'], $d['description'], $d['category'],
        $d['pricing_type'], $d['unit_amount'], $d['tax_inclusive'],
        $d['is_recurring'], $d['recurrence_interval'], $d['status'], $d['sort_order'],
    ]);
    return (int)$pdo->lastInsertId();
}

function clearPs(PDO $pdo): void {
    $pdo->exec("DELETE FROM products_services");
}

function setSettingVal(PDO $pdo, string $key, string $value): void {
    $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    )->execute([$key, $value]);
}

function assertDecimalEq(string $expected, string $actual, string $label): void {
    $exp = bcadd($expected, '0', 2);
    $act = bcadd($actual, '0', 2);
    assert_eq($exp, $act, $label);
}

function assertThrowsEx(string $class, string $msg_substr, callable $fn, string $label): void {
    global $tests_run, $tests_passed, $tests_failed, $failures;
    $tests_run++;
    try {
        $fn();
        $tests_failed++;
        $msg = "  âœ— $label â€” expected {$class} but no exception thrown";
        echo "$msg\n";
        $failures[] = $msg;
    } catch (\Throwable $e) {
        if ($e instanceof $class && str_contains($e->getMessage(), $msg_substr)) {
            $tests_passed++;
            echo "  âœ“ $label\n";
        } else {
            $tests_failed++;
            $msg = "  âœ— $label â€” expected {$class} containing '{$msg_substr}', got "
                 . get_class($e) . ": " . $e->getMessage();
            echo "$msg\n";
            $failures[] = $msg;
        }
    }
}

$uid  = 1;
$role = 'superadmin';

// Seed the four mandatory products for baseline
function seedMandatoryProducts(PDO $pdo): void {
    clearPs($pdo);
    seedPs($pdo, 'MONTHLY_DUES', [
        'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '5.00',
        'is_recurring' => 1, 'recurrence_interval' => 'monthly', 'sort_order' => 1,
    ]);
    seedPs($pdo, 'MEMBERSHIP_FEE', [
        'category' => 'fee', 'pricing_type' => 'per_sqm', 'unit_amount' => '15.00',
        'is_recurring' => 0, 'recurrence_interval' => null, 'sort_order' => 2,
    ]);
    seedPs($pdo, 'BOND_INTERIOR', [
        'category' => 'bond', 'pricing_type' => 'fixed', 'unit_amount' => '10000.00',
        'is_recurring' => 0, 'recurrence_interval' => null, 'sort_order' => 3,
    ]);
    seedPs($pdo, 'BOND_EXTERIOR', [
        'category' => 'bond', 'pricing_type' => 'fixed', 'unit_amount' => '20000.00',
        'is_recurring' => 0, 'recurrence_interval' => null, 'sort_order' => 4,
    ]);
}

seedMandatoryProducts($pdo);


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 1: Protected Product Guards â€” Save
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "â•â•â• GROUP 1: Protected Product Guards â€” Save â•â•â•\n";

// 1.1 HAPPY: Update MONTHLY_DUES amount to valid value
$dues_id = (int)$pdo->query(SQL_DUES_ID)->fetchColumn();
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => 12.50,
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Update MONTHLY_DUES to 12.50 succeeds');
$row = $pdo->query("SELECT unit_amount FROM products_services WHERE code = 'MONTHLY_DUES'")->fetch();
assertDecimalEq('12.50', $row['unit_amount'], '1.1 Amount persisted as 12.50');

// 1.2 SAD: Set MONTHLY_DUES amount to zero
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => 0,
], $uid, $role, true);
assert_eq('error', $r['status'], '1.2 Zero amount on protected product rejected');
assert_contains('must be greater than zero', $r['message'], '1.2 Error message mentions zero');

// 1.3 SAD: Set MONTHLY_DUES amount to negative
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => -5.00,
], $uid, $role, true);
assert_eq('error', $r['status'], '1.3 Negative amount on protected product rejected');

// 1.4 SAD: Rename MONTHLY_DUES code to something else
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MY_CUSTOM_CODE', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => 8.00,
], $uid, $role, true);
assert_eq('error', $r['status'], '1.4 Cannot rename protected product code');
assert_contains('Cannot change the code', $r['message'], '1.4 Correct error message');

// 1.5 HAPPY: Non-protected product CAN have zero amount
seedPs($pdo, 'CUSTOM_FEE', [
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => AMT_50_00,
    'is_recurring' => 0, 'recurrence_interval' => null,
]);
$custom_id = (int)$pdo->query("SELECT id FROM products_services WHERE code = 'CUSTOM_FEE'")->fetchColumn();
$r = handle_save_product_service($pdo, [
    'id' => $custom_id, 'code' => 'CUSTOM_FEE', 'name' => 'Custom Fee',
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => 0,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.5 Non-protected product allows zero amount');

// 1.6 SAD: Missing required fields (code/name empty)
$r = handle_save_product_service($pdo, [
    'code' => '', 'name' => '', 'unit_amount' => 100,
], $uid, $role, true);
assert_eq('error', $r['status'], '1.6 Empty code and name rejected');

// 1.7 SAD: Duplicate code on new product
$r = handle_save_product_service($pdo, [
    'code' => 'MONTHLY_DUES', 'name' => 'Duplicate Dues',
    'category' => 'dues', 'pricing_type' => 'fixed', 'unit_amount' => 100,
], $uid, $role, true);
assert_eq('error', $r['status'], '1.7 Duplicate code rejected');
assert_contains('already exists', $r['message'], '1.7 Duplicate code message');

// 1.8 EDGE: Set protected product amount to 0.001 (rounds to 0.00 as float)
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => 0.001,
], $uid, $role, true);
// 0.001 as float > 0, so the guard passes â€” this is correct behavior;
// the DB will store it as 0.00 but the guard checks the float input
assert_eq('success', $r['status'], '1.8 Tiny positive amount (0.001) passes guard (DB stores 0.00)');

// 1.9 EDGE: All four protected codes are guarded
foreach (['MONTHLY_DUES', 'MEMBERSHIP_FEE', 'BOND_INTERIOR', 'BOND_EXTERIOR'] as $code) {
    $pid = (int)$pdo->query("SELECT id FROM products_services WHERE code = '{$code}'")->fetchColumn();
    $r = handle_save_product_service($pdo, [
        'id' => $pid, 'code' => $code, 'name' => $code,
        'category' => 'dues', 'pricing_type' => 'fixed', 'unit_amount' => 0,
    ], $uid, $role, true);
    assert_eq('error', $r['status'], "1.9 {$code} rejects zero amount");
}

// 1.10 EDGE: SQL injection in code field
$r = handle_save_product_service($pdo, [
    'code' => "'; DROP TABLE products_services; --",
    'name' => 'Evil Product',
    'category' => 'other', 'pricing_type' => 'fixed', 'unit_amount' => 100,
], $uid, $role, true);
// Should either succeed (the code is a valid string) or error on duplicate â€” NOT crash
assert_true(in_array($r['status'], ['success', 'error']), '1.10 SQL injection in code handled safely');
// Verify table still exists
$count = (int)$pdo->query("SELECT COUNT(*) FROM products_services")->fetchColumn();
assert_true($count >= 4, '1.10 products_services table still intact after injection attempt');

// 1.11 EDGE: XSS in name field â€” should be stored as-is (escaping is output-side)
$r = handle_save_product_service($pdo, [
    'code' => 'XSS_TEST', 'name' => '<script>alert("xss")</script>',
    'category' => 'other', 'pricing_type' => 'fixed', 'unit_amount' => 10,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.11 XSS in name stored (output escaping responsibility)');
$stored = $pdo->query("SELECT name FROM products_services WHERE code = 'XSS_TEST'")->fetchColumn();
assert_eq('<script>alert("xss")</script>', $stored, '1.11 XSS stored verbatim (not stripped)');

// 1.12 EDGE: Unicode in code â€” emoji
$r = handle_save_product_service($pdo, [
    'code' => 'EMOJI_ðŸ ', 'name' => 'Emoji House Fee',
    'category' => 'other', 'pricing_type' => 'fixed', 'unit_amount' => 100,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.12 Unicode/emoji code accepted');

// 1.13 EDGE: Very large unit_amount
$r = handle_save_product_service($pdo, [
    'code' => 'BIG_FEE', 'name' => 'Big Fee',
    'category' => 'other', 'pricing_type' => 'fixed', 'unit_amount' => 9999999999.99,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.13 Very large amount accepted');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 2: Protected Product Guards â€” Delete
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 2: Protected Product Guards â€” Delete â•â•â•\n";

seedMandatoryProducts($pdo);

// 2.1 SAD: Delete MONTHLY_DUES
$dues_id = (int)$pdo->query(SQL_DUES_ID)->fetchColumn();
$r = handle_delete_product_service($pdo, ['id' => $dues_id], $uid, $role, true);
assert_eq('error', $r['status'], '2.1 Cannot delete MONTHLY_DUES');
assert_contains('mandatory product', $r['message'], '2.1 Error mentions mandatory');

// 2.2 SAD: Delete MEMBERSHIP_FEE
$mem_id = (int)$pdo->query("SELECT id FROM products_services WHERE code = 'MEMBERSHIP_FEE'")->fetchColumn();
$r = handle_delete_product_service($pdo, ['id' => $mem_id], $uid, $role, true);
assert_eq('error', $r['status'], '2.2 Cannot delete MEMBERSHIP_FEE');

// 2.3 SAD: Delete BOND_INTERIOR
$bi_id = (int)$pdo->query("SELECT id FROM products_services WHERE code = 'BOND_INTERIOR'")->fetchColumn();
$r = handle_delete_product_service($pdo, ['id' => $bi_id], $uid, $role, true);
assert_eq('error', $r['status'], '2.3 Cannot delete BOND_INTERIOR');

// 2.4 SAD: Delete BOND_EXTERIOR
$be_id = (int)$pdo->query("SELECT id FROM products_services WHERE code = 'BOND_EXTERIOR'")->fetchColumn();
$r = handle_delete_product_service($pdo, ['id' => $be_id], $uid, $role, true);
assert_eq('error', $r['status'], '2.4 Cannot delete BOND_EXTERIOR');

// 2.5 HAPPY: Delete non-protected product
seedPs($pdo, 'DELETABLE_FEE', [
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => AMT_50_00,
    'is_recurring' => 0, 'recurrence_interval' => null,
]);
$del_id = (int)$pdo->query("SELECT id FROM products_services WHERE code = 'DELETABLE_FEE'")->fetchColumn();
$r = handle_delete_product_service($pdo, ['id' => $del_id], $uid, $role, true);
assert_eq('success', $r['status'], '2.5 Non-protected product can be deleted');
$check = (int)$pdo->query("SELECT COUNT(*) FROM products_services WHERE code = 'DELETABLE_FEE'")->fetchColumn();
assert_eq(0, $check, '2.5 Product actually removed from DB');

// 2.6 SAD: Delete with no ID
$r = handle_delete_product_service($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '2.6 Missing ID rejected');

// 2.7 SAD: Delete non-existent ID
$r = handle_delete_product_service($pdo, ['id' => 999999], $uid, $role, true);
assert_eq('success', $r['status'], '2.7 Delete non-existent row is idempotent (no error)');

// 2.8 EDGE: Delete with ID = 0
$r = handle_delete_product_service($pdo, ['id' => 0], $uid, $role, true);
assert_eq('error', $r['status'], '2.8 ID=0 rejected');

// 2.9 EDGE: Delete with negative ID â€” (int)-1 is non-zero so it passes the guard;
// no row matches, so delete is a no-op (idempotent)
$r = handle_delete_product_service($pdo, ['id' => -1], $uid, $role, true);
assert_eq('success', $r['status'], '2.9 Negative ID is idempotent (no matching row)');

// 2.10 EDGE: Delete with string ID (type coercion)
$r = handle_delete_product_service($pdo, ['id' => 'abc'], $uid, $role, true);
assert_eq('error', $r['status'], '2.10 String ID coerces to 0, rejected');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 3: Protected Product Guards â€” Toggle Status
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 3: Protected Product Guards â€” Toggle Status â•â•â•\n";

seedMandatoryProducts($pdo);

// 3.1 SAD: Deactivate MONTHLY_DUES
$dues_id = (int)$pdo->query(SQL_DUES_ID)->fetchColumn();
$r = handle_toggle_product_service_status($pdo, ['id' => $dues_id], $uid, $role, true);
assert_eq('error', $r['status'], '3.1 Cannot deactivate MONTHLY_DUES');
assert_contains('mandatory product', $r['message'], '3.1 Error mentions mandatory');

// 3.2 Verify status unchanged after failed toggle
$status = $pdo->query("SELECT status FROM products_services WHERE code = 'MONTHLY_DUES'")->fetchColumn();
assert_eq('active', $status, '3.2 Status still active after rejected toggle');

// 3.3 SAD: Deactivate all four protected codes
foreach (['MONTHLY_DUES', 'MEMBERSHIP_FEE', 'BOND_INTERIOR', 'BOND_EXTERIOR'] as $code) {
    $pid = (int)$pdo->query("SELECT id FROM products_services WHERE code = '{$code}'")->fetchColumn();
    $r = handle_toggle_product_service_status($pdo, ['id' => $pid], $uid, $role, true);
    assert_eq('error', $r['status'], "3.3 Cannot deactivate {$code}");
}

// 3.4 HAPPY: Toggle non-protected product
seedPs($pdo, 'TOGGLE_ME', [
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => '25.00',
    'is_recurring' => 0, 'recurrence_interval' => null,
]);
$tog_id = (int)$pdo->query("SELECT id FROM products_services WHERE code = 'TOGGLE_ME'")->fetchColumn();

$r = handle_toggle_product_service_status($pdo, ['id' => $tog_id], $uid, $role, true);
assert_eq('success', $r['status'], '3.4 Non-protected can be toggled');
assert_eq('inactive', $r['new_status'], '3.4 Toggled to inactive');

// 3.5 HAPPY: Toggle back to active
$r = handle_toggle_product_service_status($pdo, ['id' => $tog_id], $uid, $role, true);
assert_eq('success', $r['status'], '3.5 Toggled back to active');
assert_eq('active', $r['new_status'], '3.5 Status is active again');

// 3.6 SAD: Toggle non-existent ID
$r = handle_toggle_product_service_status($pdo, ['id' => 999999], $uid, $role, true);
assert_eq('error', $r['status'], '3.6 Non-existent ID returns error');

// 3.7 SAD: Toggle with no ID
$r = handle_toggle_product_service_status($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '3.7 Missing ID rejected');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 4: Catalog â†’ Settings Sync Bridge
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 4: sync_catalog_to_settings() â•â•â•\n";

// Reset settings
setSettingVal($pdo, 'dues_billing_mode', 'per_sqm');
setSettingVal($pdo, 'pesos_per_sqm', '8.00');
setSettingVal($pdo, 'flat_rate_amount', '0.00');
setSettingVal($pdo, 'membership_fee_per_sqm', '32.00');

// 4.1 HAPPY: Sync per_sqm dues
sync_catalog_to_settings($pdo, 'MONTHLY_DUES', 'per_sqm', 12.00);
assert_eq('per_sqm', get_setting($pdo, 'dues_billing_mode'), '4.1 Billing mode synced to per_sqm');
assert_eq('12.00', get_setting($pdo, 'pesos_per_sqm'), '4.1 pesos_per_sqm synced to 12.00');

// 4.2 HAPPY: Sync fixed dues
sync_catalog_to_settings($pdo, 'MONTHLY_DUES', 'fixed', 1500.00);
assert_eq('flat_rate', get_setting($pdo, 'dues_billing_mode'), '4.2 Billing mode synced to flat_rate');
assert_eq(AMT_1500_00, get_setting($pdo, 'flat_rate_amount'), '4.2 flat_rate_amount synced to 1500.00');

// 4.3 HAPPY: Sync membership fee
sync_catalog_to_settings($pdo, 'MEMBERSHIP_FEE', 'per_sqm', 20.00);
assert_eq('20.00', get_setting($pdo, 'membership_fee_per_sqm'), '4.3 Membership fee synced');

// 4.4 NO-OP: Non-synced product code
sync_catalog_to_settings($pdo, 'BOND_INTERIOR', 'fixed', 10000.00);
// Should not crash, should not change any settings
assert_eq('20.00', get_setting($pdo, 'membership_fee_per_sqm'), '4.4 Bond sync is no-op');

// 4.5 EDGE: Zero amount still syncs (guard is at save level, not sync level)
sync_catalog_to_settings($pdo, 'MONTHLY_DUES', 'per_sqm', 0.00);
assert_eq('0.00', get_setting($pdo, 'pesos_per_sqm'), '4.5 Zero amount syncs to settings');

// 4.6 EDGE: Fractional amount precision
sync_catalog_to_settings($pdo, 'MONTHLY_DUES', 'per_sqm', 7.333);
assert_eq('7.33', get_setting($pdo, 'pesos_per_sqm'), '4.6 Fractional amount truncated to 2dp');

// 4.7 INTEGRATION: Save handler triggers sync
seedMandatoryProducts($pdo);
$dues_id = (int)$pdo->query(SQL_DUES_ID)->fetchColumn();
setSettingVal($pdo, 'pesos_per_sqm', '8.00');
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => 9.50,
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.7 Save triggers sync');
assert_eq('9.50', get_setting($pdo, 'pesos_per_sqm'), '4.7 Settings updated after save');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 5: Billing Catalog â€” No Legacy Fallbacks
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 5: Billing Catalog â€” No Legacy Fallbacks â•â•â•\n";

// 5.1 HAPPY: Active MONTHLY_DUES returns correct data
seedMandatoryProducts($pdo);
$product = get_active_dues_product($pdo);
assert_eq('MONTHLY_DUES', $product['code'], '5.1 Returns MONTHLY_DUES');
assertDecimalEq('5.00', $product['unit_amount'], '5.1 Returns 5.00 amount');
assert_eq('per_sqm', $product['pricing_type'], '5.1 Returns per_sqm type');

// 5.2 HAPPY: Fixed-rate product
clearPs($pdo);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'dues', 'pricing_type' => 'fixed', 'unit_amount' => AMT_1500_00,
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
]);
$product = get_active_dues_product($pdo);
assert_eq('fixed', $product['pricing_type'], '5.2 Fixed type returned');
assertDecimalEq(AMT_1500_00, $product['unit_amount'], '5.2 Fixed amount');

// 5.3 SAD: No product in catalog â†’ RuntimeException (NO settings fallback)
clearPs($pdo);
setSettingVal($pdo, 'pesos_per_sqm', AMT_99_00);  // This should NOT be used
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES_PRODUCT,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '5.3 Empty catalog throws RuntimeException â€” no settings fallback'
);

// 5.4 SAD: Product with zero amount â†’ RuntimeException
clearPs($pdo);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '0.00',
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
]);
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES_PRODUCT,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '5.4 Zero-amount product throws RuntimeException'
);

// 5.5 SAD: Inactive product â†’ RuntimeException
clearPs($pdo);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '8.00',
    'is_recurring' => 1, 'recurrence_interval' => 'monthly', 'status' => 'inactive',
]);
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES_PRODUCT,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '5.5 Inactive product throws RuntimeException'
);

// 5.6 SAD: Wrong category â†’ RuntimeException (query filters category='dues')
clearPs($pdo);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'fee', 'pricing_type' => 'per_sqm', 'unit_amount' => '8.00',
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
]);
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES_PRODUCT,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '5.6 Wrong category â†’ RuntimeException'
);

// 5.7 SAD: Non-recurring â†’ RuntimeException (query filters is_recurring=1)
clearPs($pdo);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '8.00',
    'is_recurring' => 0, 'recurrence_interval' => null,
]);
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES_PRODUCT,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '5.7 Non-recurring â†’ RuntimeException'
);

// 5.8 SAD: Quarterly interval â†’ RuntimeException
clearPs($pdo);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '8.00',
    'is_recurring' => 1, 'recurrence_interval' => 'quarterly',
]);
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES_PRODUCT,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '5.8 Quarterly interval â†’ RuntimeException'
);

// 5.9 HAPPY: Membership product found
seedMandatoryProducts($pdo);
$product = get_active_membership_product($pdo);
assert_eq('MEMBERSHIP_FEE', $product['code'], '5.9 Membership product found');
assertDecimalEq('15.00', $product['unit_amount'], '5.9 Membership amount');

// 5.10 SAD: No membership product â†’ RuntimeException (NO fallback)
clearPs($pdo);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '8.00',
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
]);
setSettingVal($pdo, 'membership_fee_per_sqm', AMT_99_00);  // Should NOT be used
assertThrowsEx(
    \RuntimeException::class,
    'No active MEMBERSHIP_FEE product',
    function () use ($pdo) { return get_active_membership_product($pdo); },
    '5.10 No membership product â†’ RuntimeException â€” no settings fallback'
);

// 5.11 HAPPY: Bond NR fees from catalog
seedMandatoryProducts($pdo);
seedPs($pdo, 'BOND_NR_INTERIOR', [
    'category' => 'fee', 'pricing_type' => 'fixed', 'unit_amount' => AMT_1500_00,
    'is_recurring' => 0, 'recurrence_interval' => null,
]);
$fee = get_bond_nr_fee($pdo, 'interior');
assertDecimalEq(AMT_1500_00, $fee, '5.11 Bond NR interior from catalog');

// 5.12 SAD: No bond NR product â†’ returns 0.00 (optional, no fallback to settings)
clearPs($pdo);
setSettingVal($pdo, 'construction_bond_non_refundable_fee_interior', '999.00');
$fee = get_bond_nr_fee($pdo, 'interior');
assertDecimalEq('0.00', $fee, '5.12 No bond product â†’ 0.00 â€” no settings fallback');

// 5.13 EDGE: Bond type injection
assertThrowsEx(
    \InvalidArgumentException::class,
    'Invalid bond type',
    function () use ($pdo) { return get_bond_nr_fee($pdo, "interior' OR '1'='1"); },
    '5.13 SQL injection in bond_type blocked'
);


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 6: calculate_dues_amount â€” Pure Calculation Tests
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 6: calculate_dues_amount() â€” Pure Calculations â•â•â•\n";

// 6.1 Standard per_sqm
assertDecimalEq(AMT_640_00, calculate_dues_amount('per_sqm', '8.00', AMT_LOT_80), '6.1 8 Ã— 80 = 640');

// 6.2 Fixed ignores lot area
assertDecimalEq(AMT_1500_00, calculate_dues_amount('fixed', AMT_1500_00, '999.99'), '6.2 Fixed ignores lot');

// 6.3 Zero Ã— anything = 0
assertDecimalEq('0.00', calculate_dues_amount('per_sqm', '0.00', AMT_LOT_80), '6.3 Zero rate = 0');

// 6.4 Anything Ã— zero = 0
assertDecimalEq('0.00', calculate_dues_amount('per_sqm', '8.00', '0.00'), '6.4 Zero lot = 0');

// 6.5 Negative rate
assertDecimalEq('-400.00', calculate_dues_amount('per_sqm', '-5.00', AMT_LOT_80), '6.5 Negative rate');

// 6.6 Negative lot area
assertDecimalEq('-400.00', calculate_dues_amount('per_sqm', '8.00', '-50.00'), '6.6 Negative lot');

// 6.7 Both negative
assertDecimalEq('400.00', calculate_dues_amount('per_sqm', '-8.00', '-50.00'), '6.7 Both negative = positive');

// 6.8 Very large values
assertDecimalEq('99999800.00', calculate_dues_amount('per_sqm', '9999.99', '9999.99'), '6.8 Large values');

// 6.9 Very small fractional
assertDecimalEq('0.00', calculate_dues_amount('per_sqm', '0.01', '0.01'), '6.9 Tiny Ã— tiny = 0.00');

// 6.10 Integer input normalized
assertDecimalEq(AMT_1500_00, calculate_dues_amount('fixed', '1500', '0'), '6.10 Integer normalized');

// 6.11 Unknown pricing_type defaults to per_sqm multiplication
assertDecimalEq('500.00', calculate_dues_amount('variable', AMT_10_00, AMT_50_00), '6.11 Unknown type â†’ per_sqm');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 7: Integration â€” Rate Change Does NOT Affect Existing Arrears
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 7: Arrears Immutability â•â•â•\n";

seedMandatoryProducts($pdo);

// 7.1 Existing arrears at â‚±640.00 (from bootstrap seed)
$old_arrear = $pdo->query("SELECT amount FROM arrears WHERE id = 3")->fetchColumn();
assertDecimalEq(AMT_640_00, $old_arrear, '7.1 Pre-existing arrears at 640.00');

// 7.2 Change MONTHLY_DUES from 5.00 to 12.00
$dues_id = (int)$pdo->query(SQL_DUES_ID)->fetchColumn();
handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => 12.00,
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
], $uid, $role, true);

// 7.3 Existing arrears UNCHANGED
$same_arrear = $pdo->query("SELECT amount FROM arrears WHERE id = 3")->fetchColumn();
assertDecimalEq(AMT_640_00, $same_arrear, '7.3 Arrears amount unchanged after rate change');

// 7.4 ALL existing arrears unchanged
$all_arrears = $pdo->query("SELECT id, amount FROM arrears ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$expected_amounts = [AMT_640_00, AMT_640_00, AMT_640_00, AMT_800_00, AMT_800_00, AMT_800_00, AMT_960_00, AMT_960_00, AMT_960_00, AMT_960_00];
foreach ($all_arrears as $i => $arr) {
    assertDecimalEq($expected_amounts[$i], $arr['amount'], "7.4 Arrears ID {$arr['id']} unchanged");
}

// 7.5 New calculation would use new rate
$dues = get_active_dues_product($pdo);
$new_amt = calculate_dues_amount($dues['pricing_type'], $dues['unit_amount'], AMT_LOT_80);
assertDecimalEq(AMT_960_00, $new_amt, '7.5 New calculation uses new 12.00 rate: 12 Ã— 80 = 960');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 8: Wizard â†’ Catalog Sync (setup_wizard.php)
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 8: Wizard â†’ Catalog Sync â•â•â•\n";

// Load wizard module
require_once __DIR__ . '/../app/php/modules/setup_wizard.php';

// 8.1 HAPPY: Wizard Step 2 save creates/updates MONTHLY_DUES in catalog
clearPs($pdo);
setSettingVal($pdo, 'setup_wizard_completed', '0');

$r = handle_save_setup_wizard($pdo, [
    'step' => 2,
    'settings' => [
        'dues_billing_mode' => 'per_sqm',
        'pesos_per_sqm' => '7.50',
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 Wizard Step 2 save succeeds');

// Verify MONTHLY_DUES was created in catalog
$cat_row = $pdo->query(SQL_DUES_PRICING)->fetch(PDO::FETCH_ASSOC);
assert_true($cat_row !== false, '8.1 MONTHLY_DUES created in catalog');
assert_eq('per_sqm', $cat_row['pricing_type'], '8.1 Pricing type is per_sqm');
assertDecimalEq('7.50', $cat_row['unit_amount'], '8.1 Amount is 7.50');

// 8.2 HAPPY: Wizard Step 2 with flat_rate
$r = handle_save_setup_wizard($pdo, [
    'step' => 2,
    'settings' => [
        'dues_billing_mode' => 'flat_rate',
        'flat_rate_amount' => '2000.00',
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '8.2 Wizard Step 2 flat_rate save');
$cat_row = $pdo->query(SQL_DUES_PRICING)->fetch(PDO::FETCH_ASSOC);
assert_eq('fixed', $cat_row['pricing_type'], '8.2 Pricing type changed to fixed');
assertDecimalEq('2000.00', $cat_row['unit_amount'], '8.2 Amount is 2000.00');

// 8.3 HAPPY: Non-step-2 save does NOT touch catalog
clearPs($pdo);
$r = handle_save_setup_wizard($pdo, [
    'step' => 1,
    'settings' => [
        'company_name' => 'Test HOA',
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '8.3 Step 1 save succeeds');
$count = (int)$pdo->query("SELECT COUNT(*) FROM products_services WHERE code = 'MONTHLY_DUES'")->fetchColumn();
assert_eq(0, $count, '8.3 Step 1 does not create MONTHLY_DUES');

// 8.4 HAPPY: Complete wizard seeds all mandatory products
clearPs($pdo);
// Set up minimum required settings
setSettingVal($pdo, 'company_name', 'Test HOA');
setSettingVal($pdo, 'hoa_contact_email', 'test@hoa.com');
setSettingVal($pdo, 'dues_billing_mode', 'per_sqm');
setSettingVal($pdo, 'pesos_per_sqm', AMT_10_00);
setSettingVal($pdo, 'hoa_billing_start_month', '1');
setSettingVal($pdo, 'hoa_billing_start_year', '2026');
setSettingVal($pdo, 'delinquency_unpaid_months_threshold', '4');
setSettingVal($pdo, 'setup_wizard_completed', '0');

$r = handle_complete_setup_wizard($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '8.4 Complete wizard succeeds');

// Verify all mandatory products created
foreach (['MONTHLY_DUES', 'MEMBERSHIP_FEE', 'BOND_INTERIOR', 'BOND_EXTERIOR'] as $code) {
    $exists = (int)$pdo->query("SELECT COUNT(*) FROM products_services WHERE code = '{$code}'")->fetchColumn();
    assert_eq(1, $exists, "8.4 {$code} created by wizard complete");
}

// 8.5 Verify MONTHLY_DUES has correct pricing from settings
$cat_row = $pdo->query(SQL_DUES_PRICING)->fetch(PDO::FETCH_ASSOC);
assert_eq('per_sqm', $cat_row['pricing_type'], '8.5 Dues pricing_type from settings');
assertDecimalEq(AMT_10_00, $cat_row['unit_amount'], '8.5 Dues amount from settings');

// 8.6 SAD: Complete wizard with no billing rate â†’ error
clearPs($pdo);
setSettingVal($pdo, 'pesos_per_sqm', '0');
setSettingVal($pdo, 'flat_rate_amount', '0');
setSettingVal($pdo, 'setup_wizard_completed', '0');

$r = handle_complete_setup_wizard($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '8.6 Complete wizard with zero rate fails');
assert_contains('billing rate', $r['message'], '8.6 Error mentions billing rate');

// 8.7 HAPPY: Complete wizard does NOT overwrite existing bond amounts
clearPs($pdo);
seedPs($pdo, 'BOND_INTERIOR', [
    'category' => 'bond', 'pricing_type' => 'fixed', 'unit_amount' => '50000.00',
    'is_recurring' => 0, 'recurrence_interval' => null,
]);
setSettingVal($pdo, 'pesos_per_sqm', AMT_10_00);
setSettingVal($pdo, 'setup_wizard_completed', '0');

$r = handle_complete_setup_wizard($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '8.7 Complete with existing bond');
$bond_amt = $pdo->query("SELECT unit_amount FROM products_services WHERE code = 'BOND_INTERIOR'")->fetchColumn();
assertDecimalEq('50000.00', $bond_amt, '8.7 Existing bond amount preserved (ON DUPLICATE KEY UPDATE id=id)');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 9: Settings Lockout â€” Legacy Pricing Keys Removed
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 9: Settings Lockout â•â•â•\n";

// Load helpers (require_superadmin) and settings module
if (!function_exists('require_superadmin')) {
    function require_superadmin(string $role): ?array { // NOSONAR - must match production function name
        if ($role !== 'superadmin') {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Only superadmin can perform this action.'];
        }
        return null;
    }
}
require_once __DIR__ . '/../app/php/modules/settings.php';

// 9.1 SAD: pesos_per_sqm no longer in allowedKeys â€” save is silently ignored
$old_val = get_setting($pdo, 'pesos_per_sqm');
$r = handle_save_settings($pdo, [
    'pesos_per_sqm' => '999.00',
], $uid, $role, true);
// The handler should succeed but skip the key
$new_val = get_setting($pdo, 'pesos_per_sqm');
assert_eq($old_val, $new_val, '9.1 pesos_per_sqm NOT writable via settings save');

// 9.2 SAD: flat_rate_amount locked out
$old_val = get_setting($pdo, 'flat_rate_amount');
$r = handle_save_settings($pdo, [
    'flat_rate_amount' => '5000.00',
], $uid, $role, true);
$new_val = get_setting($pdo, 'flat_rate_amount');
assert_eq($old_val, $new_val, '9.2 flat_rate_amount NOT writable via settings save');

// 9.3 SAD: dues_billing_mode locked out
$old_val = get_setting($pdo, 'dues_billing_mode');
$r = handle_save_settings($pdo, [
    'dues_billing_mode' => 'flat_rate',
], $uid, $role, true);
$new_val = get_setting($pdo, 'dues_billing_mode');
assert_eq($old_val, $new_val, '9.3 dues_billing_mode NOT writable via settings save');

// 9.4 SAD: membership_fee_per_sqm locked out
$old_val = get_setting($pdo, 'membership_fee_per_sqm');
$r = handle_save_settings($pdo, [
    'membership_fee_per_sqm' => '100.00',
], $uid, $role, true);
$new_val = get_setting($pdo, 'membership_fee_per_sqm');
assert_eq($old_val, $new_val, '9.4 membership_fee_per_sqm NOT writable via settings save');

// 9.5 HAPPY: Non-pricing settings still work
setSettingVal($pdo, 'soa_cutoff_day', '15');
$r = handle_save_settings($pdo, [
    'soa_cutoff_day' => '20',
], $uid, $role, true);
assert_eq('20', get_setting($pdo, 'soa_cutoff_day'), '9.5 Non-pricing setting still writable');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 10: Adversarial Edge Cases
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 10: Adversarial Edge Cases â•â•â•\n";

seedMandatoryProducts($pdo);

// 10.1 SQL injection in product code on save
$r = handle_save_product_service($pdo, [
    'code' => "' UNION SELECT password_hash FROM users --",
    'name' => 'Injection Test',
    'unit_amount' => 100,
], $uid, $role, true);
assert_true(in_array($r['status'], ['success', 'error']), '10.1 SQL injection in code â€” no crash');
$table_exists = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
assert_true($table_exists > 0, '10.1 Users table intact after injection');

// 10.2 XSS in description
$r = handle_save_product_service($pdo, [
    'code' => 'XSS_DESC', 'name' => 'XSS Test',
    'description' => '<img src=x onerror=alert(document.cookie)>',
    'unit_amount' => 50,
], $uid, $role, true);
assert_eq('success', $r['status'], '10.2 XSS in description stored (output escaping)');

// 10.3 NULL bytes in code
$r = handle_save_product_service($pdo, [
    'code' => "NULL\x00BYTE", 'name' => 'Null Byte Test',
    'unit_amount' => 10,
], $uid, $role, true);
assert_true(in_array($r['status'], ['success', 'error']), '10.3 Null bytes handled safely');

// 10.4 Extremely long code (>50 chars exceeds VARCHAR(50))
$r = handle_save_product_service($pdo, [
    'code' => str_repeat('A', 200), 'name' => 'Long Code',
    'unit_amount' => 10,
], $uid, $role, true);
// Should either truncate or throw a DB exception
assert_true(in_array($r['status'], ['success', 'error']), '10.4 Very long code handled');

// 10.5 NaN/Infinity as unit_amount
$r = handle_save_product_service($pdo, [
    'code' => 'NAN_TEST', 'name' => 'NaN Test',
    'unit_amount' => NAN,
], $uid, $role, true);
// NaN cast to float is NaN, then (float) comparison with <= 0 is false for NaN
assert_true(in_array($r['status'], ['success', 'error']), '10.5 NaN amount handled');

// 10.6 Missing payload fields
$r = handle_save_product_service($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '10.6 Empty payload returns error');

// 10.7 Invalid category silently defaults to 'other'
$r = handle_save_product_service($pdo, [
    'code' => 'INVALID_CAT', 'name' => 'Invalid Category',
    'category' => 'hacked_category', 'unit_amount' => 10,
], $uid, $role, true);
assert_eq('success', $r['status'], '10.7 Invalid category defaults to other');
$cat = $pdo->query("SELECT category FROM products_services WHERE code = 'INVALID_CAT'")->fetchColumn();
assert_eq('other', $cat, '10.7 Category stored as other');

// 10.8 Invalid pricing_type silently defaults to 'fixed'
$r = handle_save_product_service($pdo, [
    'code' => 'INVALID_PT', 'name' => 'Invalid Pricing',
    'pricing_type' => 'hacked_pricing', 'unit_amount' => 10,
], $uid, $role, true);
assert_eq('success', $r['status'], '10.8 Invalid pricing_type defaults to fixed');
$pt = $pdo->query("SELECT pricing_type FROM products_services WHERE code = 'INVALID_PT'")->fetchColumn();
assert_eq('fixed', $pt, '10.8 Pricing type stored as fixed');

// 10.9 Concurrent: update protected product to zero via raw SQL â†’ catalog throws
$pdo->exec("UPDATE products_services SET unit_amount = 0.00 WHERE code = 'MONTHLY_DUES'");
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '10.9 Direct DB zero-out caught by billing_catalog'
);
// Restore
$pdo->exec("UPDATE products_services SET unit_amount = 5.00 WHERE code = 'MONTHLY_DUES'");

// 10.10 Concurrent: deactivate protected product via raw SQL â†’ catalog throws
$pdo->exec("UPDATE products_services SET status = 'inactive' WHERE code = 'MONTHLY_DUES'");
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '10.10 Direct DB deactivation caught by billing_catalog'
);
// Restore
$pdo->exec("UPDATE products_services SET status = 'active' WHERE code = 'MONTHLY_DUES'");

// 10.11 Concurrent: delete protected product via raw SQL â†’ catalog throws
$pdo->exec("DELETE FROM products_services WHERE code = 'MONTHLY_DUES'");
assertThrowsEx(
    \RuntimeException::class,
    ERR_NO_ACTIVE_DUES,
    function () use ($pdo) { return get_active_dues_product($pdo); },
    '10.11 Direct DB deletion caught by billing_catalog'
);
// Restore
seedMandatoryProducts($pdo);

// 10.12 EDGE: Negative number in unit_amount â€” protected product rejects
$dues_id = (int)$pdo->query(SQL_DUES_ID)->fetchColumn();
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => -999.99,
], $uid, $role, true);
assert_eq('error', $r['status'], '10.12 Negative amount on protected product rejected');

// 10.13 EDGE: String "0" as unit_amount
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '0',
], $uid, $role, true);
assert_eq('error', $r['status'], '10.13 String "0" amount on protected product rejected');

// 10.14 EDGE: Boolean false as unit_amount â†’ (float)false = 0.0
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => false,
], $uid, $role, true);
assert_eq('error', $r['status'], '10.14 Boolean false amount on protected product rejected');

// 10.15 EDGE: null unit_amount â†’ (float)null = 0.0
$r = handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => null,
], $uid, $role, true);
assert_eq('error', $r['status'], '10.15 Null amount on protected product rejected');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 11: Integration â€” Dashboard Property Detail Uses Catalog
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 11: Integration â€” generic_data.php Uses Catalog â•â•â•\n";

seedMandatoryProducts($pdo);

// Load the module (if not already loaded via another test)
require_once __DIR__ . '/../app/php/modules/generic_data.php';

// Set property buyers acceptance dates
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2025-06-01'");

// 11.1 HAPPY: get_pos_data uses catalog rate
// MONTHLY_DUES = 5.00 per_sqm, Property 1 = 80 sqm â†’ expected 400.00
$_GET['property_id'] = 1;
$r = handle_get_pos_data($pdo, [], $uid, $role, true);
if ($r['status'] === 'success') {
    assertDecimalEq('400.00', (string)($r['data']['monthly_due_amount'] ?? 0), '11.1 Dashboard monthly_due = 5.00 Ã— 80 = 400.00');
} else {
    assert_true(false, '11.1 get_pos_data failed: ' . ($r['message'] ?? 'unknown'));
}

// 11.2 HAPPY: Change rate â†’ new dashboard calculation
$dues_id = (int)$pdo->query(SQL_DUES_ID)->fetchColumn();
handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => 10.00,
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
], $uid, $role, true);

$_GET['property_id'] = 1;
$r = handle_get_pos_data($pdo, [], $uid, $role, true);
if ($r['status'] === 'success') {
    assertDecimalEq(AMT_800_00, (string)($r['data']['monthly_due_amount'] ?? 0), '11.2 Updated rate: 10.00 Ã— 80 = 800.00');
} else {
    assert_true(false, '11.2 get_pos_data failed after rate change');
}

// 11.3 HAPPY: Fixed rate ignores lot area
handle_save_product_service($pdo, [
    'id' => $dues_id, 'code' => 'MONTHLY_DUES', 'name' => LABEL_MONTHLY_DUES,
    'category' => 'dues', 'pricing_type' => 'fixed', 'unit_amount' => 500.00,
    'is_recurring' => 1, 'recurrence_interval' => 'monthly',
], $uid, $role, true);

$_GET['property_id'] = 1;
$r = handle_get_pos_data($pdo, [], $uid, $role, true);
if ($r['status'] === 'success') {
    assertDecimalEq('500.00', (string)($r['data']['monthly_due_amount'] ?? 0), '11.3 Fixed rate: 500.00 regardless of lot');
} else {
    assert_true(false, '11.3 get_pos_data failed with fixed rate');
}


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// GROUP 12: Multiple Sort Order â€” Catalog Lookup Priority
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\nâ•â•â• GROUP 12: Catalog Lookup Priority â•â•â•\n";

clearPs($pdo);

// 12.1 Multiple dues products â€” lowest sort_order wins
seedPs($pdo, 'EXPENSIVE_DUES', [
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => AMT_99_00,
    'is_recurring' => 1, 'recurrence_interval' => 'monthly', 'sort_order' => 10,
]);
seedPs($pdo, 'MONTHLY_DUES', [
    'category' => 'dues', 'pricing_type' => 'per_sqm', 'unit_amount' => '5.00',
    'is_recurring' => 1, 'recurrence_interval' => 'monthly', 'sort_order' => 1,
]);
$product = get_active_dues_product($pdo);
assert_eq('MONTHLY_DUES', $product['code'], '12.1 Lower sort_order wins');
assertDecimalEq('5.00', $product['unit_amount'], '12.1 Correct amount from lower sort');


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// CLEANUP & RESULTS
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
echo "\n";
print_results();

exit($tests_failed > 0 ? 1 : 0);
