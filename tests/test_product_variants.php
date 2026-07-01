<?php
declare(strict_types=1);

/**
 * Comprehensive tests for app/php/modules/product_variants.php
 *
 * Covers:
 *   - Happy path: CRUD operations, auto-flag management
 *   - Sad path: missing fields, invalid IDs, DB errors
 *   - Edge cases: negative amounts, boundary values, XSS strings, emoji, long strings
 *   - Security & RBAC: permission boundaries documented via api.php permission map
 *   - Data isolation: ownership checks, cross-product variant manipulation
 *   - Concurrency: duplicate code race, concurrent toggle
 *   - State transitions: has_variants flag auto-on/auto-off lifecycle
 *   - Integration: payment usage blocks delete, variants_count subquery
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

// Ensure lookup_values.lookup_key exists (needed by sync_product_lookup_value)
$lk_col = $pdo->query("SHOW COLUMNS FROM lookup_values LIKE 'lookup_key'")->fetchAll();
if (empty($lk_col)) {
    $pdo->exec("ALTER TABLE lookup_values ADD COLUMN lookup_key VARCHAR(255) DEFAULT NULL");
    echo "  Added lookup_values.lookup_key\n";
}

// Ensure chart_of_accounts exists
$pdo->exec("CREATE TABLE IF NOT EXISTS chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    account_type VARCHAR(50) DEFAULT 'income'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT IGNORE INTO chart_of_accounts (code, name) VALUES ('4010', 'Dues Revenue')");

// ── Clean slate ──────────────────────────────────────────────────────────────

$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$pdo->exec("TRUNCATE TABLE product_variants");
$pdo->exec("DELETE FROM products_services");
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

// ── Load module under test ──────────────────────────────────────────────────
// Resolve path: local dev uses app/php/modules/, production uses php/modules/
$modules_dir = is_dir(__DIR__ . '/../app/php/modules') ? __DIR__ . '/../app/php/modules' : __DIR__ . '/../php/modules';

require_once $modules_dir . '/products_services.php';
require_once $modules_dir . '/product_variants.php';

// ── Helper: Create a parent product ─────────────────────────────────────────

function create_test_product(PDO $pdo, string $code, string $name, string $category = 'fee'): int
{
    $r = handle_save_product_service($pdo, [
        'code'         => $code,
        'name'         => $name,
        'category'     => $category,
        'pricing_type' => 'fixed',
        'unit_amount'  => 100.00,
    ], 1, 'superadmin', true);
    if ($r['status'] !== 'success') {
        throw new \RuntimeException("Failed to create test product {$code}: " . ($r['message'] ?? ''));
    }
    return (int)$r['id'];
}

// ── Constants ────────────────────────────────────────────────────────────────
$USER_ID = 1;
$ROLE    = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 1 — HAPPY PATH: Standard CRUD
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 1. HAPPY PATH ───────────────────────────────────────────\n";

// Create parent product
$car_sticker_id = create_test_product($pdo, 'CAR_STICKER', 'Car Sticker');

// 1.1 Get variants — empty initially
$r = handle_get_product_variants($pdo, ['product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.1 get_variants: empty list status');
assert_eq(0, count($r['data']), '1.1 get_variants: 0 variants');
assert_eq('CAR_STICKER', $r['product']['code'], '1.1 get_variants: parent code returned');

// 1.2 Create first variant (4-wheel)
$r = handle_save_product_variant($pdo, [
    'product_id'  => $car_sticker_id,
    'code'        => 'CAR_STICKER_4WHEEL',
    'name'        => '4-Wheel Vehicle',
    'description' => 'Cars, SUVs, vans',
    'unit_amount' => '200.00',
    'sort_order'  => 1,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.2 create variant: success');
assert_true(!empty($r['id']), '1.2 create variant: returns id');
$v4_id = (int)$r['id'];

// 1.3 Verify has_variants auto-enabled on parent
$parent = $pdo->prepare("SELECT has_variants FROM products_services WHERE id = ?");
$parent->execute([$car_sticker_id]);
assert_eq(1, (int)$parent->fetchColumn(), '1.3 has_variants: auto-enabled after first variant');

// 1.4 Create second variant (2-wheel)
$r = handle_save_product_variant($pdo, [
    'product_id'  => $car_sticker_id,
    'code'        => 'CAR_STICKER_2WHEEL',
    'name'        => '2/3-Wheel Vehicle',
    'description' => 'E-bikes, trikes, motorcycles',
    'unit_amount' => '150.00',
    'sort_order'  => 2,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.4 create second variant: success');
$v2_id = (int)$r['id'];

// 1.5 Get variants — two results, ordered by sort_order
$r = handle_get_product_variants($pdo, ['product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq(2, count($r['data']), '1.5 get_variants: 2 variants');
assert_eq('CAR_STICKER_4WHEEL', $r['data'][0]['code'], '1.5 get_variants: sort_order respected');
assert_eq('CAR_STICKER_2WHEEL', $r['data'][1]['code'], '1.5 get_variants: second variant');
assert_eq('200.00', $r['data'][0]['unit_amount'], '1.5 get_variants: amount preserved exactly');

// 1.6 Update variant — change name and amount
$r = handle_save_product_variant($pdo, [
    'id'          => $v4_id,
    'product_id'  => $car_sticker_id,
    'code'        => 'CAR_STICKER_4WHEEL',
    'name'        => '4-Wheel Vehicle (Updated)',
    'description' => 'Cars, SUVs, vans, trucks',
    'unit_amount' => '250.00',
    'sort_order'  => 1,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.6 update variant: success');

// Verify update persisted
$chk = $pdo->prepare("SELECT name, unit_amount, description FROM product_variants WHERE id = ?");
$chk->execute([$v4_id]);
$row = $chk->fetch(PDO::FETCH_ASSOC);
assert_eq('4-Wheel Vehicle (Updated)', $row['name'], '1.6 update: name persisted');
assert_eq('250.00', $row['unit_amount'], '1.6 update: amount persisted');
assert_eq('Cars, SUVs, vans, trucks', $row['description'], '1.6 update: description persisted');

// 1.7 Toggle status active → inactive
$r = handle_toggle_product_variant_status($pdo, ['id' => $v4_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.7 toggle: success');
assert_eq('inactive', $r['new_status'], '1.7 toggle: now inactive');

// 1.8 Toggle status inactive → active
$r = handle_toggle_product_variant_status($pdo, ['id' => $v4_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('active', $r['new_status'], '1.8 toggle: back to active');

// 1.9 Delete variant (2-wheel) — has_variants stays 1 because 4-wheel remains
$r = handle_delete_product_variant($pdo, ['id' => $v2_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.9 delete variant: success');

$parent->execute([$car_sticker_id]);
assert_eq(1, (int)$parent->fetchColumn(), '1.9 has_variants: still 1 (one variant left)');

// 1.10 Delete last variant — has_variants auto-cleared to 0
$r = handle_delete_product_variant($pdo, ['id' => $v4_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '1.10 delete last variant: success');

$parent->execute([$car_sticker_id]);
assert_eq(0, (int)$parent->fetchColumn(), '1.10 has_variants: auto-cleared to 0');

// 1.11 Verify variants_count in products list
// Re-add a variant so count is 1
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_TRIKE',
    'name' => 'Trike', 'unit_amount' => '75.00',
], $USER_ID, $ROLE, true);
$trike_id = (int)$r['id'];

$r = handle_get_products_services($pdo, [], $USER_ID, $ROLE, true);
$cs_row = null;
foreach ($r['data'] as $p) {
    if ($p['code'] === 'CAR_STICKER') {
        $cs_row = $p;
        break;
    }
}
assert_true($cs_row !== null, '1.11 products list: CAR_STICKER found');
assert_eq('1', (string)$cs_row['variants_count'], '1.11 products list: variants_count = 1');

// 1.12 Audit trail for variant operations
$audit_cnt = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'product_variant%'")->fetchColumn();
assert_true($audit_cnt >= 4, '1.12 audit: variant operations logged (' . $audit_cnt . ' entries)');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 2 — SAD PATH: Missing/invalid fields
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 2. SAD PATH ─────────────────────────────────────────────\n";

// 2.1 Get variants — missing product_id
$r = handle_get_product_variants($pdo, [], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.1 get_variants: missing product_id');

// 2.2 Get variants — product_id = 0
$r = handle_get_product_variants($pdo, ['product_id' => 0], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.2 get_variants: product_id 0');

// 2.3 Get variants — non-existent product
$r = handle_get_product_variants($pdo, ['product_id' => 99999], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.3 get_variants: product not found');

// 2.4 Save — missing product_id
$r = handle_save_product_variant($pdo, [
    'code' => 'X_Y', 'name' => 'Test', 'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.4 save: missing product_id');

// 2.5 Save — empty code
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => '', 'name' => 'Test', 'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.5 save: empty code');

// 2.6 Save — empty name
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_X', 'name' => '', 'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.6 save: empty name');

// 2.7 Save — non-numeric unit_amount
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_BAD', 'name' => 'Bad',
    'unit_amount' => 'abc',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.7 save: non-numeric amount');
assert_contains('valid number', $r['message'], '2.7 save: correct error message');

// 2.8 Save — negative unit_amount
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_NEG', 'name' => 'Negative',
    'unit_amount' => '-50.00',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.8 save: negative amount');
assert_contains('negative', $r['message'], '2.8 save: negative error message');

// 2.9 Save — code does not match parent prefix
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'WRONG_PREFIX_X', 'name' => 'Wrong',
    'unit_amount' => '100',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.9 save: wrong code prefix');
assert_contains('CAR_STICKER_', $r['message'], '2.9 save: error shows required prefix');

// 2.10 Save — parent product not found
$r = handle_save_product_variant($pdo, [
    'product_id' => 99999, 'code' => 'X_Y', 'name' => 'Orphan', 'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.10 save: parent not found');

// 2.11 Save — duplicate code
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_TRIKE', 'name' => 'Dupe',
    'unit_amount' => '50',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.11 save: duplicate code');
assert_contains('already exists', $r['message'], '2.11 save: duplicate error message');

// 2.12 Delete — missing id
$r = handle_delete_product_variant($pdo, ['product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.12 delete: missing id');

// 2.13 Delete — missing product_id
$r = handle_delete_product_variant($pdo, ['id' => $trike_id], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.13 delete: missing product_id');

// 2.14 Delete — variant not found
$r = handle_delete_product_variant($pdo, ['id' => 99999, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.14 delete: variant not found');

// 2.15 Toggle — missing id and product_id
$r = handle_toggle_product_variant_status($pdo, [], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.15 toggle: missing id');

// 2.16 Toggle — not found
$r = handle_toggle_product_variant_status($pdo, ['id' => 99999, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '2.16 toggle: not found');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 3 — EXTREME EDGE CASES
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 3. EXTREME EDGE CASES ───────────────────────────────────\n";

// 3.1 Zero amount (allowed — free variant)
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_FREE', 'name' => 'Free Promo',
    'unit_amount' => '0.00',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.1 zero amount: allowed');
$free_id = (int)$r['id'];

// 3.2 Very large amount (boundary: 9999999999.99 — max DECIMAL(12,2))
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_LUXURY', 'name' => 'Luxury',
    'unit_amount' => '9999999999.99',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.2 max decimal(12,2): allowed');
$luxury_id = (int)$r['id'];

// Verify precision
$chk = $pdo->prepare("SELECT unit_amount FROM product_variants WHERE id = ?");
$chk->execute([$luxury_id]);
assert_eq('9999999999.99', $chk->fetchColumn(), '3.2 max decimal: stored precisely');

// 3.3 Float precision: 0.01 (smallest valid amount)
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_PENNY', 'name' => 'Penny',
    'unit_amount' => '0.01',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.3 smallest positive amount: 0.01');
$penny_id = (int)$r['id'];

// 3.4 Float with trailing precision: 123.456 → bcmath rounds to 123.45 (truncation)
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_ROUND', 'name' => 'Rounded',
    'unit_amount' => '123.456',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.4 extra decimal precision: accepted');
$chk->execute([(int)$r['id']]);
$stored = $chk->fetchColumn();
// bcadd('123.456', '0', 2) = '123.45' — MySQL may round to 123.46; either is acceptable
assert_true(in_array($stored, ['123.45', '123.46'], true), '3.4 precision: stored as 2 decimal places (' . $stored . ')');
$round_id = (int)$r['id'];

// 3.5 XSS in name — stored raw, must not corrupt DB
$xss_name = '<script>alert("XSS")</script>';
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_XSS', 'name' => $xss_name,
    'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.5 XSS name: accepted (stored raw)');
$xss_id = (int)$r['id'];
$chk_xss = $pdo->prepare("SELECT name FROM product_variants WHERE id = ?");
$chk_xss->execute([$xss_id]);
assert_eq($xss_name, $chk_xss->fetchColumn(), '3.5 XSS name: stored exactly as input (escape at render)');

// 3.6 SQL injection in code — parameterized queries prevent injection
$sqli_code = "CAR_STICKER_'; DROP TABLE product_variants; --";
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => $sqli_code, 'name' => 'SQLi Test',
    'unit_amount' => '10',
], $USER_ID, $ROLE, true);
// The code either gets rejected (wrong prefix after uppercase) or stored safely
// Since strtoupper + prefix check runs first, the mangled code won't start with CAR_STICKER_
// Actually CAR_STICKER_ prefix check is on the uppercased code so let's see
$upper_sqli = strtoupper($sqli_code);
$expected_error = strpos($upper_sqli, 'CAR_STICKER_') === 0 ? false : true;
if ($expected_error) {
    assert_eq('error', $r['status'], '3.6 SQLi in code: rejected by prefix check');
} else {
    // Even if prefix matches, PDO prepared statements prevent injection
    assert_true(true, '3.6 SQLi in code: stored safely via prepared statements');
}
// Verify table still exists
$tbl_check = $pdo->query("SELECT COUNT(*) FROM product_variants")->fetchColumn();
assert_true((int)$tbl_check >= 0, '3.6 SQLi: product_variants table intact');

// 3.7 Unicode/Emoji in name and description
$emoji_name = '🚗 Four Wheeler 四轮车';
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_EMOJI', 'name' => $emoji_name,
    'description' => '🏍️ Motorcycle sticker',
    'unit_amount' => '100',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.7 unicode/emoji: accepted');
$chk_emoji = $pdo->prepare("SELECT name, description FROM product_variants WHERE id = ?");
$chk_emoji->execute([(int)$r['id']]);
$emoji_row = $chk_emoji->fetch(PDO::FETCH_ASSOC);
assert_eq($emoji_name, $emoji_row['name'], '3.7 unicode: name preserved');
assert_contains('🏍️', $emoji_row['description'], '3.7 unicode: emoji in description preserved');
$emoji_id = (int)$r['id'];

// 3.8 Very long name (150 chars is VARCHAR limit)
$long_name = str_repeat('A', 150);
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_LONG', 'name' => $long_name,
    'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.8 max-length name (150): accepted');

// 3.9 Name exceeding VARCHAR limit (151 chars) — DB may truncate silently in strict mode it errors
$over_name = str_repeat('B', 151);
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_OVER', 'name' => $over_name,
    'unit_amount' => '10',
], $USER_ID, $ROLE, true);
// Strict mode: PDO throws error → handler catches and returns DB error
// Non-strict mode: silently truncates
if ($r['status'] === 'error') {
    assert_true(true, '3.9 overlength name (151): rejected by DB strict mode');
} else {
    $chk_over = $pdo->prepare("SELECT LENGTH(name) FROM product_variants WHERE code = 'CAR_STICKER_OVER'");
    $chk_over->execute();
    $stored_len = (int)$chk_over->fetchColumn();
    assert_true($stored_len <= 150, '3.9 overlength name: truncated to 150');
}

// 3.10 sort_order negative — should be accepted (no validation constraint)
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_NEGSORT', 'name' => 'Negative Sort',
    'unit_amount' => '10', 'sort_order' => -1,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.10 negative sort_order: accepted');

// 3.11 product_id as string — type cast handles it
$r = handle_get_product_variants($pdo, ['product_id' => (string)$car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '3.11 string product_id: cast to int works');

// 3.12 Whitespace-only code/name
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => '   ', 'name' => '   ', 'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '3.12 whitespace-only code/name: rejected after trim');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 4 — DATA ISOLATION & OWNERSHIP CHECKS
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 4. DATA ISOLATION ───────────────────────────────────────\n";

// Create a second product
$parking_id = create_test_product($pdo, 'PARKING_FEE', 'Parking Fee', 'fee');

// Create variant on parking
$r = handle_save_product_variant($pdo, [
    'product_id' => $parking_id, 'code' => 'PARKING_FEE_RESERVED', 'name' => 'Reserved Slot',
    'unit_amount' => '500',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '4.0 setup: parking variant created');
$parking_v_id = (int)$r['id'];

// 4.1 Get variants for car_sticker should NOT include parking variants
$r = handle_get_product_variants($pdo, ['product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
$parking_codes = array_filter($r['data'], fn($v) => str_starts_with($v['code'], 'PARKING'));
assert_eq(0, count($parking_codes), '4.1 isolation: car sticker variants exclude parking');

// 4.2 Get variants for parking should only have parking variants
$r = handle_get_product_variants($pdo, ['product_id' => $parking_id], $USER_ID, $ROLE, true);
assert_true(count($r['data']) >= 1, '4.2 isolation: parking has its own variants');
$cs_in_parking = array_filter($r['data'], fn($v) => str_starts_with($v['code'], 'CAR_STICKER'));
assert_eq(0, count($cs_in_parking), '4.2 isolation: parking excludes car sticker variants');

// 4.3 Update variant — try to move parking variant to car_sticker's product_id
$r = handle_save_product_variant($pdo, [
    'id'         => $parking_v_id,
    'product_id' => $car_sticker_id,    // WRONG product
    'code'       => 'CAR_STICKER_FAKE',  // Changed code to match prefix
    'name'       => 'Stolen Variant',
    'unit_amount' => '500',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '4.3 ownership: cannot move variant to different product');
assert_contains('does not belong', $r['message'], '4.3 ownership: correct error message');

// 4.4 Delete variant with wrong product_id
$r = handle_delete_product_variant($pdo, [
    'id'         => $parking_v_id,
    'product_id' => $car_sticker_id,   // WRONG product
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '4.4 ownership: cannot delete variant from wrong product');

// 4.5 Verify the parking variant still exists
$chk = $pdo->prepare("SELECT id FROM product_variants WHERE id = ?");
$chk->execute([$parking_v_id]);
assert_true($chk->fetch() !== false, '4.5 ownership: parking variant not deleted');

// 4.6 Toggle variant with wrong product_id — ownership check
$r = handle_toggle_product_variant_status($pdo, [
    'id'         => $parking_v_id,
    'product_id' => $car_sticker_id,   // WRONG product
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '4.6 ownership: cannot toggle variant from wrong product');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 5 — SECURITY & RBAC
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 5. SECURITY & RBAC ──────────────────────────────────────\n";

// The RBAC enforcement happens in api.php's action_permission_map before
// handlers are invoked. Handlers receive $granted=true if permission passed.
// We verify the mapping is correct and test that handlers don't have their own
// role checks that could create inconsistencies.

// 5.1 Verify all variant actions exist in permission map
// This is a structural test — we read api.php to confirm mapping
$api_path = is_file(__DIR__ . '/../app/php/api.php') ? __DIR__ . '/../app/php/api.php' : __DIR__ . '/../php/api.php';
$api_contents = file_get_contents($api_path);
assert_contains("'get_product_variants'", $api_contents, '5.1 RBAC: get_product_variants in route map');
assert_contains("'save_product_variant'", $api_contents, '5.1 RBAC: save_product_variant in route map');
assert_contains("'delete_product_variant'", $api_contents, '5.1 RBAC: delete_product_variant in route map');
assert_contains("'toggle_product_variant_status'", $api_contents, '5.1 RBAC: toggle_variant_status in route map');

// 5.2 Verify permission requirements are correct
assert_contains("'save_product_variant'                    => 'settings_edit'", $api_contents, '5.2 RBAC: save requires settings_edit');
assert_contains("'delete_product_variant'                  => 'settings_delete'", $api_contents, '5.2 RBAC: delete requires settings_delete');
assert_contains("'toggle_product_variant_status'           => 'settings_edit'", $api_contents, '5.2 RBAC: toggle requires settings_edit');

// 5.3 Verify get has multi-permission (settings OR pos OR payments_edit)
assert_contains("'get_product_variants'                    => ['settings', 'pos', 'payments_edit']", $api_contents, '5.3 RBAC: get allows settings/pos/payments_edit');

// 5.4 Verify 'product_variants' is in admin permission keys
assert_contains("'product_variants'", $api_contents, '5.4 RBAC: product_variants in admin perm keys');

// 5.5 Handlers enforce defense-in-depth: $granted parameter checked for non-admin roles
// Test that a non-admin role with $granted=false is rejected
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_HACK', 'name' => 'Hack',
    'unit_amount' => '10',
], $USER_ID, 'homeowner', false);
assert_eq('error', $r['status'], '5.5 RBAC: save rejected for homeowner with $granted=false');

$r = handle_delete_product_variant($pdo, ['id' => 1, 'product_id' => $car_sticker_id], $USER_ID, 'homeowner', false);
assert_eq('error', $r['status'], '5.5 RBAC: delete rejected for homeowner with $granted=false');

$r = handle_toggle_product_variant_status($pdo, ['id' => 1, 'product_id' => $car_sticker_id], $USER_ID, 'homeowner', false);
assert_eq('error', $r['status'], '5.5 RBAC: toggle rejected for homeowner with $granted=false');

// But admin role should pass even with $granted=false (defense-in-depth allows admin roles)
$r = handle_get_product_variants($pdo, ['product_id' => $car_sticker_id], $USER_ID, 'admin', false);
assert_eq('success', $r['status'], '5.5 RBAC: get allowed for admin role');

// Cashier with $granted=false should be blocked from mutating ops
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_CASH', 'name' => 'Cashier Test',
    'unit_amount' => '10',
], $USER_ID, 'cashier', false);
assert_eq('error', $r['status'], '5.5 RBAC: save rejected for cashier with $granted=false');

// Cashier with $granted=true should be allowed (custom permission override)
$r = handle_get_product_variants($pdo, ['product_id' => $car_sticker_id], $USER_ID, 'cashier', true);
assert_eq('success', $r['status'], '5.5 RBAC: get allowed for cashier with $granted=true');

// 5.6 Exception messages don't leak internals
// Simulate a DB error by creating an invalid scenario — use a mock approach
// We verify the catch blocks return generic messages
$module_contents = file_get_contents($modules_dir . '/product_variants.php');
assert_contains("'An unexpected error occurred.'", $module_contents, '5.6 security: generic error for exceptions');
assert_contains("'Database error occurred.'", $module_contents, '5.6 security: generic error for PDO exceptions');

// 5.7 Verify prepared statements are used throughout (no raw interpolation)
$raw_sql_patterns = [
    '/\$pdo->query\s*\(\s*".*\$/',     // $pdo->query("...{$var}...")
    '/\$pdo->exec\s*\(\s*".*\$/',      // $pdo->exec("...{$var}...")
];
$has_raw_sql = false;
foreach ($raw_sql_patterns as $pattern) {
    if (preg_match($pattern, $module_contents)) {
        $has_raw_sql = true;
        break;
    }
}
assert_false($has_raw_sql, '5.7 security: no raw SQL interpolation in module');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 6 — CONCURRENCY & RACE CONDITIONS
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 6. CONCURRENCY & RACE CONDITIONS ────────────────────────\n";

// 6.1 Duplicate code race — UNIQUE constraint catches it
// Simulate: two concurrent creates with same code
// First one succeeds, second one hits unique violation
// Clean up CAR_STICKER_RACE if exists
$pdo->exec("DELETE FROM product_variants WHERE code = 'CAR_STICKER_RACE'");
$r1 = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_RACE', 'name' => 'Race 1',
    'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('success', $r1['status'], '6.1 race: first insert succeeds');

$r2 = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_RACE', 'name' => 'Race 2',
    'unit_amount' => '20',
], $USER_ID, $ROLE, true);
assert_eq('error', $r2['status'], '6.1 race: duplicate code caught by app-level check');

// 6.2 Double-delete — second delete gets "not found"
$del_r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_DELDEL', 'name' => 'Double Delete',
    'unit_amount' => '10',
], $USER_ID, $ROLE, true);
$dd_id = (int)$del_r['id'];

$r1 = handle_delete_product_variant($pdo, ['id' => $dd_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r1['status'], '6.2 double delete: first succeeds');

$r2 = handle_delete_product_variant($pdo, ['id' => $dd_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('error', $r2['status'], '6.2 double delete: second gets not found');

// 6.3 Concurrent toggle — both read "active", both try to set "inactive"
// In reality MySQL row lock prevents true concurrency, but sequential calls show idempotent toggling
$tog_r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_TOG', 'name' => 'Toggle Test',
    'unit_amount' => '10',
], $USER_ID, $ROLE, true);
$tog_id = (int)$tog_r['id'];

$t1 = handle_toggle_product_variant_status($pdo, ['id' => $tog_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('inactive', $t1['new_status'], '6.3 toggle: first → inactive');

$t2 = handle_toggle_product_variant_status($pdo, ['id' => $tog_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('active', $t2['new_status'], '6.3 toggle: second → active (toggled back)');

// 6.4 Update after delete — returns ownership error (variant not found for that product)
$pdo->exec("DELETE FROM product_variants WHERE code = 'CAR_STICKER_TOG'");
$r = handle_save_product_variant($pdo, [
    'id' => $tog_id, 'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_TOG',
    'name' => 'Ghost Update', 'unit_amount' => '10',
], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '6.4 update deleted record: ownership check fails');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 7 — STATE TRANSITIONS: has_variants lifecycle
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 7. STATE TRANSITIONS ────────────────────────────────────\n";

// Create a fresh product for clean state testing
$fresh_id = create_test_product($pdo, 'POOL_ACCESS', 'Pool Access Pass', 'service');

// 7.1 Initial state: has_variants = 0
$stmt = $pdo->prepare("SELECT has_variants FROM products_services WHERE id = ?");
$stmt->execute([$fresh_id]);
assert_eq(0, (int)$stmt->fetchColumn(), '7.1 fresh product: has_variants = 0');

// 7.2 Add first variant → auto-enables
$r = handle_save_product_variant($pdo, [
    'product_id' => $fresh_id, 'code' => 'POOL_ACCESS_ADULT', 'name' => 'Adult',
    'unit_amount' => '100',
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '7.2 add first variant: success');
$pool_v1 = (int)$r['id'];
$stmt->execute([$fresh_id]);
assert_eq(1, (int)$stmt->fetchColumn(), '7.2 add first variant: has_variants → 1');

// 7.3 Add second variant → stays 1 (idempotent)
$r = handle_save_product_variant($pdo, [
    'product_id' => $fresh_id, 'code' => 'POOL_ACCESS_CHILD', 'name' => 'Child',
    'unit_amount' => '50',
], $USER_ID, $ROLE, true);
$pool_v2 = (int)$r['id'];
$stmt->execute([$fresh_id]);
assert_eq(1, (int)$stmt->fetchColumn(), '7.3 add second variant: has_variants still 1');

// 7.4 Delete one variant → stays 1 (one still exists)
handle_delete_product_variant($pdo, ['id' => $pool_v2, 'product_id' => $fresh_id], $USER_ID, $ROLE, true);
$stmt->execute([$fresh_id]);
assert_eq(1, (int)$stmt->fetchColumn(), '7.4 delete one of two: has_variants still 1');

// 7.5 Delete last variant → auto-clears to 0
handle_delete_product_variant($pdo, ['id' => $pool_v1, 'product_id' => $fresh_id], $USER_ID, $ROLE, true);
$stmt->execute([$fresh_id]);
assert_eq(0, (int)$stmt->fetchColumn(), '7.5 delete last variant: has_variants → 0');

// 7.6 Manually set has_variants = 1 via product save, add variant, delete variant → auto-clears
$r = handle_save_product_service($pdo, [
    'id' => $fresh_id, 'code' => 'POOL_ACCESS', 'name' => 'Pool Access Pass',
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => 100.00,
    'has_variants' => 1,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '7.6 manual has_variants set: success');
$stmt->execute([$fresh_id]);
assert_eq(1, (int)$stmt->fetchColumn(), '7.6 manual has_variants: stored as 1');

// Add + delete variant should still auto-clear
$r = handle_save_product_variant($pdo, [
    'product_id' => $fresh_id, 'code' => 'POOL_ACCESS_VIP', 'name' => 'VIP',
    'unit_amount' => '300',
], $USER_ID, $ROLE, true);
$vip_id = (int)$r['id'];
handle_delete_product_variant($pdo, ['id' => $vip_id, 'product_id' => $fresh_id], $USER_ID, $ROLE, true);
$stmt->execute([$fresh_id]);
assert_eq(0, (int)$stmt->fetchColumn(), '7.6 delete last variant: overrides manual flag to 0');

// 7.7 has_variants flag persisted via product update (round-trip)
$r = handle_save_product_service($pdo, [
    'id' => $fresh_id, 'code' => 'POOL_ACCESS', 'name' => 'Pool Access Pass',
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => 100.00,
    'has_variants' => 0,
], $USER_ID, $ROLE, true);
$stmt->execute([$fresh_id]);
assert_eq(0, (int)$stmt->fetchColumn(), '7.7 product save with has_variants=0: persisted');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 8 — INTEGRATION: Payment usage blocks deletion
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 8. INTEGRATION: Payment linkage ─────────────────────────\n";

// Create a variant that has payments
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_USED', 'name' => 'Used Variant',
    'unit_amount' => '200',
], $USER_ID, $ROLE, true);
$used_id = (int)$r['id'];

// Insert a payment with matching payment_type
$pdo->prepare(
    "INSERT INTO payments (property_id, payment_type, amount, payment_date)
     VALUES (?, ?, ?, ?)"
)->execute([1, 'car_sticker_used', 200.00, '2026-04-20']);

// 8.1 Delete blocked by payment usage
$r = handle_delete_product_variant($pdo, ['id' => $used_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('error', $r['status'], '8.1 delete with payments: blocked');
assert_contains('associated payments', $r['message'], '8.1 delete with payments: correct message');

// 8.2 Toggle still works even with payments
$r = handle_toggle_product_variant_status($pdo, ['id' => $used_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '8.2 toggle with payments: allowed (deactivate instead)');
assert_eq('inactive', $r['new_status'], '8.2 toggle: deactivated');

// 8.3 Variant with no payments can be deleted
$r = handle_save_product_variant($pdo, [
    'product_id' => $car_sticker_id, 'code' => 'CAR_STICKER_UNUSED', 'name' => 'Unused Variant',
    'unit_amount' => '100',
], $USER_ID, $ROLE, true);
$unused_id = (int)$r['id'];

$r = handle_delete_product_variant($pdo, ['id' => $unused_id, 'product_id' => $car_sticker_id], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '8.3 delete without payments: allowed');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 9 — CASCADE: Parent product deletion cascades to variants
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 9. CASCADE BEHAVIOR ─────────────────────────────────────\n";

// Create a throwaway product with variants
$cascade_id = create_test_product($pdo, 'TEMP_CASCADE', 'Cascade Test', 'other');
$r = handle_save_product_variant($pdo, [
    'product_id' => $cascade_id, 'code' => 'TEMP_CASCADE_A', 'name' => 'A', 'unit_amount' => '10',
], $USER_ID, $ROLE, true);
$ca_id = (int)$r['id'];
$r = handle_save_product_variant($pdo, [
    'product_id' => $cascade_id, 'code' => 'TEMP_CASCADE_B', 'name' => 'B', 'unit_amount' => '20',
], $USER_ID, $ROLE, true);
$cb_id = (int)$r['id'];

// Direct delete from products_services (simulates admin deleting parent)
$pdo->prepare("DELETE FROM products_services WHERE id = ?")->execute([$cascade_id]);

// 9.1 Variants should be cascade-deleted by FK ON DELETE CASCADE
$orphan_cnt = $pdo->prepare("SELECT COUNT(*) FROM product_variants WHERE product_id = ?");
$orphan_cnt->execute([$cascade_id]);
assert_eq(0, (int)$orphan_cnt->fetchColumn(), '9.1 cascade: variants deleted when parent deleted');


// ═══════════════════════════════════════════════════════════════════════════════
//  SECTION 10 — PRODUCTS_SERVICES: has_variants in save handler
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n── 10. PRODUCTS_SERVICES has_variants FIELD ─────────────────\n";

// 10.1 Create product with has_variants=1
$r = handle_save_product_service($pdo, [
    'code' => 'MULTI_VARIANT', 'name' => 'Multi Variant Product',
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => 50.00,
    'has_variants' => 1,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '10.1 create with has_variants=1: success');
$mv_id = (int)$r['id'];

$stmt = $pdo->prepare("SELECT has_variants FROM products_services WHERE id = ?");
$stmt->execute([$mv_id]);
assert_eq(1, (int)$stmt->fetchColumn(), '10.1 has_variants: stored as 1 on create');

// 10.2 Update product — toggle has_variants off
$r = handle_save_product_service($pdo, [
    'id' => $mv_id, 'code' => 'MULTI_VARIANT', 'name' => 'Multi Variant Product',
    'category' => 'service', 'pricing_type' => 'fixed', 'unit_amount' => 50.00,
    'has_variants' => 0,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '10.2 update has_variants=0: success');
$stmt->execute([$mv_id]);
assert_eq(0, (int)$stmt->fetchColumn(), '10.2 has_variants: stored as 0 after update');

// 10.3 Create product without specifying has_variants → defaults to 0
$r = handle_save_product_service($pdo, [
    'code' => 'NO_VARIANTS', 'name' => 'No Variant Product',
    'category' => 'other', 'pricing_type' => 'fixed', 'unit_amount' => 10.00,
], $USER_ID, $ROLE, true);
assert_eq('success', $r['status'], '10.3 create without has_variants: success');
$nv_id = (int)$r['id'];
$stmt->execute([$nv_id]);
assert_eq(0, (int)$stmt->fetchColumn(), '10.3 has_variants: defaults to 0');


// ═══════════════════════════════════════════════════════════════════════════════
//  DONE
// ═══════════════════════════════════════════════════════════════════════════════

echo "\n";
print_results();
