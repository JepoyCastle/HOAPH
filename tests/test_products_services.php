<?php
/**
 * Unit tests for app/php/modules/products_services.php
 *
 * Covers: get_products_services, save_product_service, delete_product_service,
 *         toggle_product_service_status, protected product rules
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: products_services ───────────────────────────────────────
echo "=== PATCH: products_services schema ===\n";
$ps_cols = [
    'code'                => "VARCHAR(50) DEFAULT NULL",
    'pricing_type'        => "VARCHAR(20) DEFAULT 'fixed'",
    'unit_amount'         => "DECIMAL(12,2) DEFAULT 0",
    'tax_inclusive'       => "TINYINT(1) DEFAULT 1",
    'is_recurring'        => "TINYINT(1) DEFAULT 0",
    'recurrence_interval' => "VARCHAR(20) DEFAULT NULL",
    'gl_account'          => "VARCHAR(50) DEFAULT ''",
    'sort_order'          => "INT DEFAULT 0",
    'status'              => "VARCHAR(20) DEFAULT 'active'",
];
foreach ($ps_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM products_services LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE products_services ADD COLUMN {$col} {$def}");
        echo "  Added products_services.{$col}\n";
    }
}

// Need chart_of_accounts table for gl_account validation
echo "=== PATCH: chart_of_accounts table ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    account_type VARCHAR(50) DEFAULT 'income'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT IGNORE INTO chart_of_accounts (code, name) VALUES ('4010', 'Dues Revenue'), ('5010', 'Operating Expenses')");

// Patch lookup_values for sync_product_lookup_value
echo "=== PATCH: lookup_values schema ===\n";
$lv_cols = ['lookup_key' => "VARCHAR(255) DEFAULT NULL"];
foreach ($lv_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM lookup_values LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE lookup_values ADD COLUMN {$col} {$def}");
        echo "  Added lookup_values.{$col}\n";
    }
}

// Clear any seeded products
$pdo->exec("DELETE FROM products_services");

require_once __DIR__ . '/../app/php/modules/products_services.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get products (empty) ─────────────────────────────────────────────────
$r = handle_get_products_services($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_products: status');
assert_eq(0, count($r['data']), 'get_products: empty');

// ── 2. Create product ──────────────────────────────────────────────────────
$r = handle_save_product_service($pdo, [
    'code'         => 'MONTHLY_DUES',
    'name'         => 'Monthly Dues',
    'category'     => 'dues',
    'pricing_type' => 'per_sqm',
    'unit_amount'  => 25.00,
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_product: create');
assert_true(!empty($r['id']), 'save_product: returns id');
$dues_id = (int)$r['id'];

// ── 3. Create second product ────────────────────────────────────────────────
$r = handle_save_product_service($pdo, [
    'code'         => 'PARKING_FEE',
    'name'         => 'Parking Fee',
    'category'     => 'fee',
    'pricing_type' => 'fixed',
    'unit_amount'  => 500.00,
    'gl_account'   => '4010',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_product: create parking');
$parking_id = (int)$r['id'];

// ── 4. Get products (2 results) ─────────────────────────────────────────────
$r = handle_get_products_services($pdo, [], 1, 'superadmin', true);
assert_eq(2, count($r['data']), 'get_products: 2 products');

// ── 5. Update product ──────────────────────────────────────────────────────
$r = handle_save_product_service($pdo, [
    'id'           => $dues_id,
    'code'         => 'MONTHLY_DUES',
    'name'         => 'Monthly Association Dues',
    'category'     => 'dues',
    'pricing_type' => 'fixed',
    'unit_amount'  => 1500.00,
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_product: update');

// ── 6. Missing code/name ────────────────────────────────────────────────────
$r = handle_save_product_service($pdo, [
    'code' => '',
    'name' => '',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_product: missing code/name');

// ── 7. Duplicate code ──────────────────────────────────────────────────────
$r = handle_save_product_service($pdo, [
    'code' => 'MONTHLY_DUES',
    'name' => 'Duplicate',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_product: duplicate code');

// ── 8. Protected product — zero amount ──────────────────────────────────────
$r = handle_save_product_service($pdo, [
    'id'           => $dues_id,
    'code'         => 'MONTHLY_DUES',
    'name'         => 'Monthly Dues',
    'unit_amount'  => 0,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_product: protected zero amount');

// ── 9. Protected product — code change blocked ─────────────────────────────
$r = handle_save_product_service($pdo, [
    'id'           => $dues_id,
    'code'         => 'CHANGED_CODE',
    'name'         => 'Monthly Dues',
    'unit_amount'  => 1500.00,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_product: protected code change');

// ── 10. Invalid GL account ──────────────────────────────────────────────────
$r = handle_save_product_service($pdo, [
    'code'       => 'BAD_GL',
    'name'       => 'Bad GL Product',
    'gl_account' => '9999',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_product: bad gl_account');

// ── 11. Toggle status ──────────────────────────────────────────────────────
$r = handle_toggle_product_service_status($pdo, ['id' => $parking_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'toggle: success');
assert_eq('inactive', $r['new_status'], 'toggle: to inactive');

// Toggle back
$r = handle_toggle_product_service_status($pdo, ['id' => $parking_id], 1, 'superadmin', true);
assert_eq('active', $r['new_status'], 'toggle: to active');

// ── 12. Toggle — protected product cannot deactivate ────────────────────────
$r = handle_toggle_product_service_status($pdo, ['id' => $dues_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'toggle: protected cannot deactivate');

// ── 13. Toggle — missing id ────────────────────────────────────────────────
$r = handle_toggle_product_service_status($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'toggle: missing id');

// ── 14. Toggle — not found ─────────────────────────────────────────────────
$r = handle_toggle_product_service_status($pdo, ['id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'toggle: not found');

// ── 15. Delete product ──────────────────────────────────────────────────────
$r = handle_delete_product_service($pdo, ['id' => $parking_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete: success');

// ── 16. Delete — protected product blocked ──────────────────────────────────
$r = handle_delete_product_service($pdo, ['id' => $dues_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete: protected blocked');

// ── 17. Delete — missing id ────────────────────────────────────────────────
$r = handle_delete_product_service($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete: missing id');

// ── 18. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'product_service%'")->fetchColumn();
assert_true((int)$audit >= 3, 'products: audit entries recorded');

print_results();
