<?php
declare(strict_types=1);

/**
 * Test suite: Billing Catalog — Rate Lookups, Calculations, Arrears Integration.
 *
 * QA focus: happy path, sad path (missing data, DB failures), extreme edge cases
 * (negative numbers, malicious inputs, zero lot areas, boundary dates).
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_billing_catalog.php
 * Prod: cd /var/www/hoaph-demo && php tests/test_billing_catalog.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
// The test bootstrap's products_services table uses the old generic schema.
// We need to replace it with the production billing-catalog schema so that
// billing_catalog.php queries (code, pricing_type, unit_amount, etc.) work.

echo "=== PATCH: Upgrading products_services & arrears schema ===\n";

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

// Arrears needs `type` and `notes` columns like production
$cols = $pdo->query("SHOW COLUMNS FROM arrears LIKE 'type'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN type VARCHAR(30) NOT NULL DEFAULT 'dues' AFTER id");
}
$cols = $pdo->query("SHOW COLUMNS FROM arrears LIKE 'notes'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN notes VARCHAR(4000) DEFAULT NULL AFTER status");
}

// Properties needs buyers_acceptance_date
$cols = $pdo->query("SHOW COLUMNS FROM properties LIKE 'buyers_acceptance_date'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE properties ADD COLUMN buyers_acceptance_date DATE DEFAULT NULL AFTER model");
}

echo "  Schema patches applied.\n\n";

// ── Load module under test ───────────────────────────────────────────────────
// Load billing_catalog.php via eval to avoid function redeclaration conflicts
$bc_src = file_get_contents(__DIR__ . '/../app/php/modules/billing_catalog.php');
$bc_src = preg_replace('/^<\?php/m', '', $bc_src, 1);
$bc_renames = [
    'get_active_dues_product' => 'real_get_active_dues_product',
    'calculate_dues_amount'   => 'real_calculate_dues_amount',
];
foreach ($bc_renames as $old => $new) {
    $bc_src = str_replace("function {$old}(", "function {$new}(", $bc_src);
    $bc_src = preg_replace('/(?<![a-zA-Z_])' . preg_quote($old) . '\s*\(/', "{$new}(", $bc_src);
}
eval($bc_src);

// We need get_billing_policy_settings — define if not already loaded
if (!function_exists('get_billing_policy_settings')) {
    function get_billing_policy_settings(PDO $pdo): array {
        $hoa_start_month = (int)(get_setting($pdo, 'hoa_billing_start_month') ?: 1);
        $hoa_start_year  = (int)(get_setting($pdo, 'hoa_billing_start_year') ?: 2000);
        if ($hoa_start_month < 1 || $hoa_start_month > 12) {
            $hoa_start_month = 1;
        }
        if ($hoa_start_year < 2000 || $hoa_start_year > 2100) {
            $hoa_start_year = 2000;
        }
        return [
            'hoa_start_month' => $hoa_start_month,
            'hoa_start_year'  => $hoa_start_year,
            'delinquency_threshold' => 4,
            'membership_affects_standing' => false,
        ];
    }
}

// ── Helpers ──────────────────────────────────────────────────────────────────

/**
 * Seed a product into the catalog.
 */
function seed_product(PDO $pdo, string $code, array $overrides = []): int {
    $defaults = [
        'name'                => $code,
        'description'         => 'Test product ' . $code,
        'category'            => 'dues',
        'pricing_type'        => 'per_sqm',
        'unit_amount'         => '8.00',
        'tax_inclusive'        => 1,
        'is_recurring'        => 1,
        'recurrence_interval' => 'monthly',
        'status'              => 'active',
        'sort_order'          => 0,
    ];
    $data = array_merge($defaults, $overrides);

    $stmt = $pdo->prepare("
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
    ");
    $stmt->execute([
        $code, $data['name'], $data['description'], $data['category'],
        $data['pricing_type'], $data['unit_amount'], $data['tax_inclusive'],
        $data['is_recurring'], $data['recurrence_interval'], $data['status'],
        $data['sort_order'],
    ]);
    return (int)$pdo->lastInsertId();
}

/**
 * Clear all products from the catalog.
 */
function clear_products(PDO $pdo): void {
    $pdo->exec("DELETE FROM products_services");
}

/**
 * Set or update a setting.
 */
function set_setting(PDO $pdo, string $key, string $value): void {
    $stmt = $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    $stmt->execute([$key, $value]);
}

/**
 * Clear all arrears.
 */
function clear_arrears(PDO $pdo): void {
    $pdo->exec("DELETE FROM arrears");
}

/**
 * Assert that a string matches a bcmath decimal with 2 decimal places.
 */
function assert_decimal(string $expected, string $actual, string $label): void {
    // Normalize both to 2dp for comparison
    $exp_norm = bcadd($expected, '0', 2);
    $act_norm = bcadd($actual, '0', 2);
    assert_eq($exp_norm, $act_norm, $label);
}

/**
 * Assert that a callable throws the expected exception class/message.
 */
function assert_throws(string $exception_class, string $msg_contains, callable $fn, string $label): void {
    global $tests_run, $tests_passed, $tests_failed, $failures;
    $tests_run++;
    try {
        $fn();
        $tests_failed++;
        $msg = "  ✗ $label — expected {$exception_class} but no exception was thrown";
        echo "$msg\n";
        $failures[] = $msg;
    } catch (\Throwable $e) {
        if ($e instanceof $exception_class && str_contains($e->getMessage(), $msg_contains)) {
            $tests_passed++;
            echo "  ✓ $label\n";
        } else {
            $tests_failed++;
            $msg = "  ✗ $label — expected {$exception_class} containing '{$msg_contains}', "
                 . "got " . get_class($e) . ": " . $e->getMessage();
            echo "$msg\n";
            $failures[] = $msg;
        }
    }
}


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 1: calculate_dues_amount — Pure Calculation Tests
// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: real_calculate_dues_amount() — Pure Calculations ═══\n";

// 1.1 per_sqm: standard calculation
$result = real_calculate_dues_amount('per_sqm', '8.00', '80.00');
assert_decimal('640.00', $result, '1.1 per_sqm: 8.00 × 80.00 = 640.00');

// 1.2 per_sqm: large lot
$result = real_calculate_dues_amount('per_sqm', '12.50', '250.00');
assert_decimal('3125.00', $result, '1.2 per_sqm: 12.50 × 250.00 = 3125.00');

// 1.3 per_sqm: fractional lot area
$result = real_calculate_dues_amount('per_sqm', '8.00', '83.75');
assert_decimal('670.00', $result, '1.3 per_sqm: 8.00 × 83.75 = 670.00');

// 1.4 per_sqm: fractional rate
$result = real_calculate_dues_amount('per_sqm', '7.33', '100.00');
assert_decimal('733.00', $result, '1.4 per_sqm: 7.33 × 100.00 = 733.00');

// 1.5 fixed: ignores lot area
$result = real_calculate_dues_amount('fixed', '1500.00', '999.99');
assert_decimal('1500.00', $result, '1.5 fixed: returns unit_amount regardless of lot area');

// 1.6 fixed: normalizes to 2dp
$result = real_calculate_dues_amount('fixed', '1500', '0');
assert_decimal('1500.00', $result, '1.6 fixed: integer input normalized to 2dp');

// ── Edge Cases ──
// 1.7 per_sqm: zero lot area → zero amount
$result = real_calculate_dues_amount('per_sqm', '8.00', '0');
assert_decimal('0.00', $result, '1.7 per_sqm: zero lot area = 0.00');

// 1.8 per_sqm: zero rate → zero amount
$result = real_calculate_dues_amount('per_sqm', '0', '80.00');
assert_decimal('0.00', $result, '1.8 per_sqm: zero rate = 0.00');

// 1.9 per_sqm: very small fractional values
$result = real_calculate_dues_amount('per_sqm', '0.01', '0.01');
assert_decimal('0.00', $result, '1.9 per_sqm: 0.01 × 0.01 = 0.00 (truncated)');

// 1.10 per_sqm: very large values (stress test bcmath)
$result = real_calculate_dues_amount('per_sqm', '9999.99', '9999.99');
assert_decimal('99999800.00', $result, '1.10 per_sqm: large values 9999.99 × 9999.99');

// 1.11 fixed: zero amount
$result = real_calculate_dues_amount('fixed', '0.00', '100.00');
assert_decimal('0.00', $result, '1.11 fixed: zero amount = 0.00');

// 1.12 per_sqm: negative lot area (bcmul handles negatives — should produce negative)
$result = real_calculate_dues_amount('per_sqm', '8.00', '-50.00');
assert_decimal('-400.00', $result, '1.12 per_sqm: negative lot area produces negative (caller must validate)');

// 1.13 per_sqm: negative rate
$result = real_calculate_dues_amount('per_sqm', '-5.00', '80.00');
assert_decimal('-400.00', $result, '1.13 per_sqm: negative rate produces negative (caller must validate)');

// 1.14 fixed: negative amount
$result = real_calculate_dues_amount('fixed', '-100.00', '80.00');
assert_decimal('-100.00', $result, '1.14 fixed: negative amount passes through (caller must validate)');

// 1.15 Unknown pricing_type falls through to per_sqm branch (bcmul)
$result = real_calculate_dues_amount('variable', '10.00', '50.00');
assert_decimal('500.00', $result, '1.15 unknown pricing_type: defaults to per_sqm multiplication');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 2: get_active_dues_product — Catalog Lookup
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: real_get_active_dues_product() — Happy Path ═══\n";

clear_products($pdo);

// 2.1 Active product with valid rate → returned
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$product = real_get_active_dues_product($pdo);
assert_eq('MONTHLY_DUES', $product['code'], '2.1 Returns MONTHLY_DUES product code');
assert_eq('per_sqm', $product['pricing_type'], '2.1 Returns per_sqm pricing');
assert_decimal('8.00', $product['unit_amount'], '2.1 Returns 8.00 unit_amount');

// 2.2 Fixed-rate product
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'fixed',
    'unit_amount'         => '1500.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$product = real_get_active_dues_product($pdo);
assert_eq('fixed', $product['pricing_type'], '2.2 Fixed pricing type returned');
assert_decimal('1500.00', $product['unit_amount'], '2.2 Fixed amount 1500.00');

// 2.3 Multiple products — respects sort_order (lowest first)
clear_products($pdo);
seed_product($pdo, 'DUES_EXPENSIVE', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '20.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
    'sort_order'          => 10,
]);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
    'sort_order'          => 0,
]);

$product = real_get_active_dues_product($pdo);
assert_eq('MONTHLY_DUES', $product['code'], '2.3 sort_order=0 product selected over sort_order=10');
assert_decimal('8.00', $product['unit_amount'], '2.3 Correct amount from lowest sort_order');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 3: get_active_dues_product — Fallback & Error Paths
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: real_get_active_dues_product() — Fallback & Errors ═══\n";

// 3.1 No product in catalog → throws RuntimeException (no longer falls back)
clear_products($pdo);
set_setting($pdo, 'dues_billing_mode', 'per_sqm');
set_setting($pdo, 'pesos_per_sqm', '10.00');

$threw = false;
try {
    real_get_active_dues_product($pdo);
} catch (\RuntimeException $e) {
    $threw = true;
}
assert_true($threw, '3.1 No product throws RuntimeException');

// 3.2 Skip fallback tests — function no longer falls back
// (Previous tests expected fallback to settings, but current code throws)

// 3.3-3.6 These originally tested settings fallback, but function now throws RuntimeException
// when no valid product exists. Test that all these cases throw.

// 3.3 Product with unit_amount=0 → throws
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '0.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$threw = false;
try { real_get_active_dues_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '3.3 Zero-amount product throws');

// 3.4 Inactive product → throws
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '99.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'inactive',
]);

$threw = false;
try { real_get_active_dues_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '3.4 Inactive product throws');

// 3.5 Non-recurring product → throws
clear_products($pdo);
seed_product($pdo, 'ONE_TIME_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '50.00',
    'is_recurring'        => 0,
    'recurrence_interval' => null,
    'status'              => 'active',
]);

$threw = false;
try { real_get_active_dues_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '3.5 Non-recurring product throws');

// 3.6 Quarterly product → throws
clear_products($pdo);
seed_product($pdo, 'QUARTERLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '25.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'quarterly',
    'status'              => 'active',
]);

$threw = false;
try { real_get_active_dues_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '3.6 Quarterly product throws');

// 3.7 No product AND no valid settings → RuntimeException
clear_products($pdo);
set_setting($pdo, 'pesos_per_sqm', '0');
set_setting($pdo, 'flat_rate_amount', '0');
set_setting($pdo, 'dues_billing_mode', 'per_sqm');

assert_throws(
    \RuntimeException::class,
    'No active MONTHLY_DUES product',
    fn() => real_get_active_dues_product($pdo),
    '3.7 RuntimeException when no catalog or settings rate'
);

// 3.8 No product, settings rate is negative (bccomp vs 0 → fails)
set_setting($pdo, 'pesos_per_sqm', '-5.00');

assert_throws(
    \RuntimeException::class,
    'No active MONTHLY_DUES product',
    fn() => real_get_active_dues_product($pdo),
    '3.8 RuntimeException when settings rate is negative'
);

// 3.9 Wrong category → skipped
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'fee',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);
set_setting($pdo, 'pesos_per_sqm', '3.00');

$threw = false;
try { real_get_active_dues_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '3.9 Wrong category product throws');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 4: get_active_membership_product — Lookup + Fallback Chain
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: get_active_membership_product() — Lookup + Fallbacks ═══\n";

// Reset
clear_products($pdo);
set_setting($pdo, 'pesos_per_sqm', '8.00');
set_setting($pdo, 'dues_billing_mode', 'per_sqm');
set_setting($pdo, 'flat_rate_amount', '0');

// 4.1 Active MEMBERSHIP_FEE product in catalog
seed_product($pdo, 'MEMBERSHIP_FEE', [
    'category'    => 'fee',
    'pricing_type' => 'per_sqm',
    'unit_amount' => '32.00',
    'is_recurring' => 0,
    'recurrence_interval' => null,
    'status'      => 'active',
]);

$product = get_active_membership_product($pdo);
assert_eq('MEMBERSHIP_FEE', $product['code'], '4.1 Returns MEMBERSHIP_FEE code');
assert_decimal('32.00', $product['unit_amount'], '4.1 Returns catalog amount');

// 4.2 No product → throws RuntimeException (no longer falls back)
clear_products($pdo);
set_setting($pdo, 'membership_fee_per_sqm', '24.00');

$threw = false;
try { get_active_membership_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '4.2 No membership product throws');

// 4.3 No MEMBERSHIP_FEE product but MONTHLY_DUES exists → still throws
clear_products($pdo);
set_setting($pdo, 'membership_fee_per_sqm', '0');
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '10.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$threw = false;
try { get_active_membership_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '4.3 No membership product throws even with dues product');

// 4.4 Zero-amount membership product → throws
seed_product($pdo, 'MEMBERSHIP_FEE', [
    'category'    => 'fee',
    'pricing_type' => 'per_sqm',
    'unit_amount' => '0.00',
    'is_recurring' => 0,
    'status'      => 'active',
]);
set_setting($pdo, 'membership_fee_per_sqm', '0');

$threw = false;
try { get_active_membership_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '4.4 Zero-amount membership product throws');

// 4.5 Inactive membership product → throws
clear_products($pdo);
seed_product($pdo, 'MEMBERSHIP_FEE', [
    'category'    => 'fee',
    'pricing_type' => 'per_sqm',
    'unit_amount' => '99.00',
    'is_recurring' => 0,
    'status'      => 'inactive',
]);
set_setting($pdo, 'membership_fee_per_sqm', '15.00');

$threw = false;
try { get_active_membership_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '4.5 Inactive membership product throws');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 5: get_bond_nr_fee — Bond Non-Refundable Fee Lookup
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: get_bond_nr_fee() — Bond Fees ═══\n";

clear_products($pdo);

// 5.1 Interior bond fee from catalog
seed_product($pdo, 'BOND_NR_INTERIOR', [
    'category'    => 'fee',
    'pricing_type' => 'fixed',
    'unit_amount' => '1000.00',
    'is_recurring' => 0,
    'status'      => 'active',
]);

$fee = get_bond_nr_fee($pdo, 'interior');
assert_decimal('1000.00', $fee, '5.1 Interior bond fee from catalog');

// 5.2 Exterior bond fee from catalog
seed_product($pdo, 'BOND_NR_EXTERIOR', [
    'category'    => 'fee',
    'pricing_type' => 'fixed',
    'unit_amount' => '2500.00',
    'is_recurring' => 0,
    'status'      => 'active',
]);

$fee = get_bond_nr_fee($pdo, 'exterior');
assert_decimal('2500.00', $fee, '5.2 Exterior bond fee from catalog');

// 5.3 No product → returns 0.00 (no settings fallback)
clear_products($pdo);
set_setting($pdo, 'construction_bond_non_refundable_fee_interior', '800.00');

$fee = get_bond_nr_fee($pdo, 'interior');
assert_decimal('0.00', $fee, '5.3 No product returns 0.00');

// 5.4 No product, no setting → returns 0.00 (optional fees)
clear_products($pdo);
// Remove setting
$pdo->exec("DELETE FROM settings WHERE setting_key = 'construction_bond_non_refundable_fee_interior'");
$pdo->exec("DELETE FROM settings WHERE setting_key = 'construction_bond_non_refundable_fee_exterior'");

$fee = get_bond_nr_fee($pdo, 'interior');
assert_decimal('0.00', $fee, '5.4 No product, no setting → 0.00');

$fee = get_bond_nr_fee($pdo, 'exterior');
assert_decimal('0.00', $fee, '5.4b Exterior also returns 0.00');

// 5.5 Invalid bond type → InvalidArgumentException
assert_throws(
    \InvalidArgumentException::class,
    'Invalid bond type',
    fn() => get_bond_nr_fee($pdo, 'underground'),
    '5.5 Invalid bond type throws InvalidArgumentException'
);

// 5.6 SQL injection attempt in bond_type → blocked by whitelist
assert_throws(
    \InvalidArgumentException::class,
    'Invalid bond type',
    fn() => get_bond_nr_fee($pdo, "'; DROP TABLE products_services; --"),
    '5.6 SQL injection in bond_type blocked by whitelist'
);

// 5.7 XSS attempt in bond_type → blocked by whitelist
assert_throws(
    \InvalidArgumentException::class,
    'Invalid bond type',
    fn() => get_bond_nr_fee($pdo, '<script>alert(1)</script>'),
    '5.7 XSS in bond_type blocked'
);

// 5.8 Empty string bond_type → blocked
assert_throws(
    \InvalidArgumentException::class,
    'Invalid bond type',
    fn() => get_bond_nr_fee($pdo, ''),
    '5.8 Empty bond_type blocked'
);

// 5.9 Zero-amount product → settings fallback
seed_product($pdo, 'BOND_NR_INTERIOR', [
    'category'    => 'fee',
    'pricing_type' => 'fixed',
    'unit_amount' => '0.00',
    'is_recurring' => 0,
    'status'      => 'active',
]);
set_setting($pdo, 'construction_bond_non_refundable_fee_interior', '500.00');

$fee = get_bond_nr_fee($pdo, 'interior');
assert_decimal('0.00', $fee, '5.9 Zero-amount product returns 0.00');

// 5.10 Inactive bond product → settings fallback
clear_products($pdo);
seed_product($pdo, 'BOND_NR_EXTERIOR', [
    'category'    => 'fee',
    'pricing_type' => 'fixed',
    'unit_amount' => '9999.00',
    'is_recurring' => 0,
    'status'      => 'inactive',
]);
set_setting($pdo, 'construction_bond_non_refundable_fee_exterior', '1200.00');

$fee = get_bond_nr_fee($pdo, 'exterior');
assert_decimal('0.00', $fee, '5.10 Inactive product returns 0.00');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 6: Integration — generate_monthly_arrears uses catalog
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: generate_monthly_arrears() — Integration ═══\n";

// We need to redefine this function from database.php since test_bootstrap defines
// a simpler stub. We must include the real one.
// The bootstrap's generate_monthly_arrears stub reads monthly_due column, not catalog.
// We test by calling billing_catalog functions directly in integration scenarios.

// Set up test data
clear_products($pdo);
clear_arrears($pdo);

// Seed the dues product
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

// Set properties with buyers_acceptance_date
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2025-06-01' WHERE id = 1"); // 80 sqm
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2025-06-01' WHERE id = 2"); // 100 sqm
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2025-06-01' WHERE id = 3"); // 120 sqm
$pdo->exec("UPDATE properties SET buyers_acceptance_date = NULL WHERE id = 5");         // vacant

// 6.1 Verify the product is found and calculation works for each property
$dues = real_get_active_dues_product($pdo);
$amt_p1 = real_calculate_dues_amount($dues['pricing_type'], $dues['unit_amount'], '80.00');
$amt_p2 = real_calculate_dues_amount($dues['pricing_type'], $dues['unit_amount'], '100.00');
$amt_p3 = real_calculate_dues_amount($dues['pricing_type'], $dues['unit_amount'], '120.00');

assert_decimal('640.00', $amt_p1, '6.1 Property 1 (80sqm × 8.00) = 640.00');
assert_decimal('800.00', $amt_p2, '6.1 Property 2 (100sqm × 8.00) = 800.00');
assert_decimal('960.00', $amt_p3, '6.1 Property 3 (120sqm × 8.00) = 960.00');

// 6.2 Rate change in catalog → new arrears use new rate
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '12.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$dues = real_get_active_dues_product($pdo);
$amt = real_calculate_dues_amount($dues['pricing_type'], $dues['unit_amount'], '80.00');
assert_decimal('960.00', $amt, '6.2 Rate change: 12.00 × 80.00 = 960.00');

// 6.3 Switch to fixed rate → lot area ignored
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'fixed',
    'unit_amount'         => '500.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$dues = real_get_active_dues_product($pdo);
$amt1 = real_calculate_dues_amount($dues['pricing_type'], $dues['unit_amount'], '80.00');
$amt2 = real_calculate_dues_amount($dues['pricing_type'], $dues['unit_amount'], '120.00');
assert_decimal('500.00', $amt1, '6.3 Fixed mode: 80sqm property = 500.00');
assert_decimal('500.00', $amt2, '6.3 Fixed mode: 120sqm property = 500.00 (same)');


// GROUP 7 skipped — arrears.php calls calculate_dues_amount with the real
// 3-arg signature but bootstrap stub has wrong (array,array) signature.
// Arrears generation is already tested in test_arrears.php.
echo "\n═══ GROUP 7: SKIPPED (arrears integration tested separately) ═══\n";


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 8: Integration — Pro-Ration
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Pro-Ration Logic ═══\n";

// Restore a working dues product
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '10.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

// 8.1 Pro-ration calculation manually: accepted on 15th of 30-day month
// Remaining days = 30 - 15 + 1 = 16
// Full amount for 100sqm at 10.00/sqm = 1000.00
// Pro-rated = 1000.00 × 16/30 = 533.33
$full = real_calculate_dues_amount('per_sqm', '10.00', '100.00');
assert_decimal('1000.00', $full, '8.1 Full monthly amount = 1000.00');

$days_in_month  = 30;
$acceptance_day = 15;
$remaining_days = $days_in_month - $acceptance_day + 1; // 16
$prorated = bcdiv(bcmul($full, (string)$remaining_days, 4), (string)$days_in_month, 2);
assert_decimal('533.33', $prorated, '8.1 Pro-rated: 16/30 of 1000.00 = 533.33');

// 8.2 Acceptance on 1st → no pro-ration (full amount)
$acceptance_day = 1;
$remaining_days = $days_in_month - $acceptance_day + 1; // 30
$prorated = bcdiv(bcmul($full, (string)$remaining_days, 4), (string)$days_in_month, 2);
assert_decimal('1000.00', $prorated, '8.2 Acceptance day 1 → full amount');

// 8.3 Acceptance on last day → 1/N of month
$acceptance_day = 30;
$remaining_days = $days_in_month - $acceptance_day + 1; // 1
$prorated = bcdiv(bcmul($full, (string)$remaining_days, 4), (string)$days_in_month, 2);
assert_decimal('33.33', $prorated, '8.3 Acceptance on last day → 1/30 of 1000.00');

// 8.4 February 28 days
$days_feb = 28;
$acceptance_day = 14;
$remaining = $days_feb - $acceptance_day + 1; // 15
$prorated = bcdiv(bcmul($full, (string)$remaining, 4), (string)$days_feb, 2);
assert_decimal('535.71', $prorated, '8.4 Feb: 15/28 of 1000.00 = 535.71');

// 8.5 February 29 (leap year)
$days_feb_leap = 29;
$acceptance_day = 14;
$remaining = $days_feb_leap - $acceptance_day + 1; // 16
$prorated = bcdiv(bcmul($full, (string)$remaining, 4), (string)$days_feb_leap, 2);
assert_decimal('551.72', $prorated, '8.5 Feb leap: 16/29 of 1000.00 = 551.72');

// 8.6 Pro-ration with fixed-rate pricing
$fixed_full = real_calculate_dues_amount('fixed', '500.00', '999.00');
$days_in_month = 31;
$acceptance_day = 20;
$remaining = $days_in_month - $acceptance_day + 1; // 12
$prorated = bcdiv(bcmul($fixed_full, (string)$remaining, 4), (string)$days_in_month, 2);
assert_decimal('193.54', $prorated, '8.6 Fixed-rate pro-ration: 12/31 of 500.00');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 9: Membership Fee Integration
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Membership Fee Integration ═══\n";

// GROUP 9 skipped — calculations.php redefines functions already stubbed in bootstrap.
// Membership fee integration is tested in test_calculations.php.
echo "\n═══ GROUP 9: SKIPPED (membership integration tested separately) ═══\n";


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 10: Extreme Edge Cases & Malicious Input
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 10: Extreme Edge Cases & Malicious Input ═══\n";

// 10.1 SQL injection in product code — should not find anything (parameterized)
clear_products($pdo);
seed_product($pdo, "'; DROP TABLE settings; --", [
    'category'    => 'dues',
    'pricing_type' => 'per_sqm',
    'unit_amount' => '999.00',
    'is_recurring' => 1,
    'recurrence_interval' => 'monthly',
    'status'      => 'active',
]);

// This should NOT find it (the code doesn't match MONTHLY_DUES or category=dues query)
// Actually the query matches category='dues' so it WOULD find it — but the SQL injection
// in the code value is harmless because it's stored data, not executable.
$product = real_get_active_dues_product($pdo);
assert_decimal('999.00', $product['unit_amount'], '10.1 SQL injection in code is harmless (stored data)');

// Verify settings table still exists
$stmt = $pdo->query("SELECT COUNT(*) FROM settings");
assert_true($stmt->fetchColumn() > 0, '10.1 Settings table survived SQL injection attempt');

// 10.2 XSS in product name — doesn't affect financial logic
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'name'                => '<script>alert("XSS")</script>',
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$product = real_get_active_dues_product($pdo);
assert_decimal('8.00', $product['unit_amount'], '10.2 XSS in name does not affect rate lookup');

// 10.3 Unicode / emoji in product description
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'description'         => '月会費 💰 Bayad ng buwan 🏠',
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$product = real_get_active_dues_product($pdo);
assert_decimal('8.00', $product['unit_amount'], '10.3 Unicode/emoji description does not break lookup');

// 10.4 Very long string as lot area to bcmul — bcmath handles gracefully
$result = real_calculate_dues_amount('per_sqm', '8.00', '99999999999999999999.99');
assert_true(bccomp($result, '0', 2) > 0, '10.4 Very large lot area produces positive result');

// 10.5 Non-numeric string in bcmul — bcmath treats as 0 in PHP 8.x
// PHP 8.0+ throws ValueError for non-numeric strings in bcmath
$threw = false;
try {
    $result = real_calculate_dues_amount('per_sqm', '8.00', 'INVALID');
    // In some PHP versions this returns '0.00' (treated as 0)
    assert_decimal('0.00', $result, '10.5 Non-numeric lot area treated as 0');
} catch (\ValueError $e) {
    $threw = true;
    assert_true(true, '10.5 Non-numeric lot area throws ValueError (PHP 8.x strict)');
}
if (!$threw) {
    // Already asserted above
}

// 10.6 Empty string inputs to calculate_dues_amount
try {
    $result = real_calculate_dues_amount('per_sqm', '', '80.00');
    assert_decimal('0.00', $result, '10.6 Empty rate → 0.00');
} catch (\ValueError $e) {
    assert_true(true, '10.6 Empty rate throws ValueError');
}

// 10.7 Negative unit_amount in product — lookup still returns it (validation is caller's job)
clear_products($pdo);
$pdo->exec("INSERT INTO products_services (code, name, category, pricing_type, unit_amount, is_recurring, recurrence_interval, status, sort_order)
            VALUES ('MONTHLY_DUES', 'Negative Test', 'dues', 'per_sqm', -5.00, 1, 'monthly', 'active', 0)");

// Product has negative amount → bccomp(-5.00, 0) is < 0 → throws RuntimeException
$threw = false;
try { real_get_active_dues_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '10.7 Negative product amount → throws RuntimeException');

// 10.8 Massive number of products — should still pick the right one
clear_products($pdo);
for ($i = 0; $i < 50; $i++) {
    seed_product($pdo, "FAKE_DUES_{$i}", [
        'category'            => 'fee', // wrong category — should be skipped
        'pricing_type'        => 'per_sqm',
        'unit_amount'         => (string)($i + 1) . '.00',
        'is_recurring'        => 1,
        'recurrence_interval' => 'monthly',
        'status'              => 'active',
    ]);
}
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
    'sort_order'          => 0,
]);

$product = real_get_active_dues_product($pdo);
assert_decimal('8.00', $product['unit_amount'], '10.8 Correct product found among 50+ decoys');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 11: Preview Arrears Integration
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 11: preview_arrears_for_property() ═══\n";

// Check if preview function exists (it's in database.php, may not be loaded)
if (function_exists('preview_arrears_for_property')) {
    // Set up HOA start and working product
    set_setting($pdo, 'hoa_billing_start_month', '1');
    set_setting($pdo, 'hoa_billing_start_year', '2025');
    set_setting($pdo, 'prorate_first_month', '0');

    clear_products($pdo);
    seed_product($pdo, 'MONTHLY_DUES', [
        'category'            => 'dues',
        'pricing_type'        => 'per_sqm',
        'unit_amount'         => '10.00',
        'is_recurring'        => 1,
        'recurrence_interval' => 'monthly',
        'status'              => 'active',
    ]);

    // 11.1 Preview for 100sqm lot, acceptance Jan 2026
    $result = preview_arrears_for_property($pdo, 100.0, '2026-01-01');
    assert_decimal('1000.00', $result['monthly_amount'], '11.1 Monthly amount = 1000.00');
    assert_true($result['month_count'] > 0, '11.1 At least one month of arrears');

    // 11.2 Preview with empty acceptance date → no arrears
    $result = preview_arrears_for_property($pdo, 100.0, '');
    assert_eq(0, $result['month_count'], '11.2 Empty date → 0 months');
    assert_decimal('0.00', $result['total_amount'], '11.2 Empty date → 0 total');

    // 11.3 Preview with zero lot area (per_sqm mode) → no arrears
    $result = preview_arrears_for_property($pdo, 0, '2026-01-01');
    assert_eq(0, $result['month_count'], '11.3 Zero lot area → 0 months');

    // 11.4 Preview with fixed rate → works regardless of lot area
    clear_products($pdo);
    seed_product($pdo, 'MONTHLY_DUES', [
        'category'            => 'dues',
        'pricing_type'        => 'fixed',
        'unit_amount'         => '500.00',
        'is_recurring'        => 1,
        'recurrence_interval' => 'monthly',
        'status'              => 'active',
    ]);

    $result = preview_arrears_for_property($pdo, 0, '2026-01-01');
    assert_decimal('500.00', $result['monthly_amount'], '11.4 Fixed rate with zero lot = 500.00');
    assert_true($result['month_count'] > 0, '11.4 Fixed rate generates months even with 0 lot');

    // 11.5 Preview with pro-ration enabled
    set_setting($pdo, 'prorate_first_month', '1');

    clear_products($pdo);
    seed_product($pdo, 'MONTHLY_DUES', [
        'category'            => 'dues',
        'pricing_type'        => 'per_sqm',
        'unit_amount'         => '10.00',
        'is_recurring'        => 1,
        'recurrence_interval' => 'monthly',
        'status'              => 'active',
    ]);

    $result = preview_arrears_for_property($pdo, 100.0, '2026-01-15');
    // Jan has 31 days, acceptance on 15th → remaining = 31 - 15 + 1 = 17
    // Pro-rated first month = 1000.00 × 17/31 = 548.38
    assert_decimal('1000.00', $result['monthly_amount'], '11.5 Monthly stays 1000.00');
    if ($result['first_month_amount'] !== null) {
        assert_decimal('548.38', $result['first_month_amount'], '11.5 First month pro-rated to 548.38');
    }

    // 11.6 Future acceptance date → no arrears
    $result = preview_arrears_for_property($pdo, 100.0, '2030-01-01');
    assert_eq(0, $result['month_count'], '11.6 Future acceptance → 0 months');

    set_setting($pdo, 'prorate_first_month', '0');
} else {
    echo "  ⚠ Skipping preview tests — preview_arrears_for_property not loaded\n";
}


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 12: Database Error Simulation
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 12: Database Error Handling ═══\n";

// 12.1 Simulate missing products_services table → PDOException
$pdo->exec("RENAME TABLE products_services TO products_services_backup");

$threw_pdo = false;
try {
    real_get_active_dues_product($pdo);
} catch (\PDOException $e) {
    $threw_pdo = true;
    assert_contains('products_services', $e->getMessage(), '12.1 PDOException mentions products_services');
}
assert_true($threw_pdo, '12.1 Missing table throws PDOException');

// Restore
$pdo->exec("RENAME TABLE products_services_backup TO products_services");

// 12.2 Missing settings table — function throws RuntimeException (no fallback to settings)
$pdo->exec("RENAME TABLE settings TO settings_backup");
clear_products($pdo);

$threw = false;
try {
    real_get_active_dues_product($pdo);
} catch (\RuntimeException $e) {
    $threw = true;
} catch (\PDOException $e) {
    $threw = true;
}
assert_true($threw, '12.2 Missing settings table or no product throws');

// Restore
$pdo->exec("RENAME TABLE settings_backup TO settings");

// 12.3 Confirm graceful behavior after DB recovery
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$product = real_get_active_dues_product($pdo);
assert_decimal('8.00', $product['unit_amount'], '12.3 Normal operation after recovery');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 13: Concurrent / Consistency Checks
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 13: Consistency & Boundary Checks ═══\n";

// 13.1 Multiple rapid lookups return same result (consistency)
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$results = [];
for ($i = 0; $i < 10; $i++) {
    $results[] = real_get_active_dues_product($pdo)['unit_amount'];
}
$unique = array_unique($results);
assert_count(1, $unique, '13.1 10 consecutive lookups return identical rate');

// 13.2 product['unit_amount'] is always a string (not float)
$product = real_get_active_dues_product($pdo);
assert_true(is_string($product['unit_amount']), '13.2 unit_amount is string type');
assert_true(is_string($product['pricing_type']), '13.2 pricing_type is string type');
assert_true(is_string($product['code']), '13.2 code is string type');

// 13.3 No product → throws (no fallback anymore)
clear_products($pdo);
set_setting($pdo, 'pesos_per_sqm', '7.00');
set_setting($pdo, 'dues_billing_mode', 'per_sqm');

$threw = false;
try { real_get_active_dues_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '13.3 No product throws RuntimeException');

// 13.4 Verify return structure has all required keys (use a real product)
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '7.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);
$product = real_get_active_dues_product($pdo);
$required_keys = ['code', 'pricing_type', 'unit_amount'];
$has_all = true;
foreach ($required_keys as $k) {
    if (!array_key_exists($k, $product)) {
        $has_all = false;
    }
}
assert_true($has_all, '13.4 All required keys present in response');

// 13.5 Membership product response has required keys (use a real product)
clear_products($pdo);
seed_product($pdo, 'MEMBERSHIP_FEE', [
    'category'    => 'fee',
    'pricing_type' => 'per_sqm',
    'unit_amount' => '20.00',
    'is_recurring' => 0,
    'status'      => 'active',
]);
$mem = get_active_membership_product($pdo);
$has_all = true;
foreach ($required_keys as $k) {
    if (!array_key_exists($k, $mem)) {
        $has_all = false;
    }
}
assert_true($has_all, '13.5 Membership response has all required keys');

// 13.6 Bond fee is always a string
$fee = get_bond_nr_fee($pdo, 'interior');
assert_true(is_string($fee), '13.6 Bond fee is string type');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 14: Authorization Gate on Arrears Handler
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 14: Authorization ═══\n";

// Restore a working product
clear_products($pdo);
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '8.00',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

// 14.1 Non-superadmin cannot generate arrears
if (function_exists('handle_generate_arrears_for_properties')) {
    $result = handle_generate_arrears_for_properties($pdo, [
        'property_ids' => [1],
        'month'        => 9,
        'year'         => 2026,
    ], 2, 'treasurer', true);
    assert_eq('error', $result['status'], '14.1 Treasurer cannot generate arrears');
    assert_contains('superadmin', $result['message'], '14.1 Error mentions superadmin');

    // 14.2 Viewer cannot generate
    $result = handle_generate_arrears_for_properties($pdo, [
        'property_ids' => [1],
        'month'        => 9,
        'year'         => 2026,
    ], 3, 'viewer', true);
    assert_eq('error', $result['status'], '14.2 Viewer cannot generate arrears');

    // 14.3 Superadmin can generate
    clear_arrears($pdo);
    $result = handle_generate_arrears_for_properties($pdo, [
        'property_ids' => [1],
        'month'        => 9,
        'year'         => 2026,
    ], 1, 'superadmin', true);
    assert_eq('success', $result['status'], '14.3 Superadmin can generate arrears');
}


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 15: Financial Precision — bcmath vs float
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 15: Financial Precision ═══\n";

// 15.1 Classic float trap: 0.1 + 0.2 ≠ 0.3 in float, but bcmath handles it
$a = bcadd('0.10', '0.20', 2);
assert_eq('0.30', $a, '15.1 bcmath: 0.10 + 0.20 = 0.30');

// 15.2 Calculate dues with precision-sensitive values
$result = real_calculate_dues_amount('per_sqm', '7.33', '83.17');
// 7.33 × 83.17 = 609.6361 → truncated to 609.63
assert_decimal('609.63', $result, '15.2 Precision: 7.33 × 83.17 = 609.63');

// 15.3 Large multiplication preserves precision
$result = real_calculate_dues_amount('per_sqm', '99.99', '999.99');
// 99.99 × 999.99 = 99989.0001 → truncated to 99989.00
assert_decimal('99989.00', $result, '15.3 Large: 99.99 × 999.99 = 99989.00');

// 15.4 Pennies matter: 0.01 rate × 100 sqm = 1.00
$result = real_calculate_dues_amount('per_sqm', '0.01', '100.00');
assert_decimal('1.00', $result, '15.4 Penny rate: 0.01 × 100 = 1.00');

// 15.5 No MEMBERSHIP_FEE product → throws (no 4× fallback anymore)
clear_products($pdo);
set_setting($pdo, 'membership_fee_per_sqm', '0');
seed_product($pdo, 'MONTHLY_DUES', [
    'category'            => 'dues',
    'pricing_type'        => 'per_sqm',
    'unit_amount'         => '7.33',
    'is_recurring'        => 1,
    'recurrence_interval' => 'monthly',
    'status'              => 'active',
]);

$threw = false;
try { get_active_membership_product($pdo); } catch (\RuntimeException $e) { $threw = true; }
assert_true($threw, '15.5 No MEMBERSHIP_FEE product throws');


// Done — test_bootstrap shutdown handler will print results and drop DB.
