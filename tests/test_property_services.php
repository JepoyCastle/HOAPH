<?php
/**
 * Unit tests for app/php/modules/property_services.php
 *
 * Covers: get_property_services, assign_property_service, update_property_service,
 *         remove_property_service
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: products_services schema ===\n";
$ps_cols = [
    'code'                => "VARCHAR(50) DEFAULT NULL",
    'unit_amount'         => "DECIMAL(12,2) DEFAULT 0",
    'is_recurring'        => "TINYINT(1) DEFAULT 0",
    'recurrence_interval' => "VARCHAR(50) DEFAULT NULL",
    'gl_account'          => "VARCHAR(50) DEFAULT NULL",
];
foreach ($ps_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM products_services LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE products_services ADD COLUMN {$col} {$def}");
        echo "  Added products_services.{$col}\n";
    }
}

echo "=== PATCH: users schema ===\n";
$chk = $pdo->query("SHOW COLUMNS FROM users LIKE 'full_name'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE users ADD COLUMN full_name VARCHAR(200) DEFAULT NULL");
    $pdo->exec("UPDATE users SET full_name = CONCAT(first_name, ' ', last_name)");
    echo "  Added users.full_name\n";
}

echo "=== CREATE: property_services table ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS property_services (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    product_id INT NOT NULL,
    status VARCHAR(20) DEFAULT 'active',
    started_at DATE DEFAULT NULL,
    ended_at DATE DEFAULT NULL,
    override_amount DECIMAL(12,2) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY idx_ps_prop_prod (property_id, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

echo "=== PATCH: invoice_items schema ===\n";
$chk = $pdo->query("SHOW COLUMNS FROM invoice_items LIKE 'product_service_id'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE invoice_items ADD COLUMN product_service_id INT DEFAULT NULL");
    echo "  Added invoice_items.product_service_id\n";
}

// Seed a product/service
$pdo->exec("INSERT INTO products_services (name, code, unit_amount, is_recurring, recurrence_interval, category, unit_price)
            VALUES ('Monthly Dues', 'DUES', 500.00, 1, 'monthly', 'dues', 500.00)");
$product1_id = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO products_services (name, code, unit_amount, category, unit_price)
            VALUES ('ID Card', 'IDCARD', 150.00, 'one-time', 150.00)");
$product2_id = (int)$pdo->lastInsertId();

require_once __DIR__ . '/../app/php/modules/property_services.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get services — empty ────────────────────────────────────────────────
$r = handle_get_property_services($pdo, ['property_id' => 1], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_services: empty');
assert_eq(0, count($r['data']), 'get_services: no assignments yet');

// ── 2. Get services — missing property_id ──────────────────────────────────
$r = handle_get_property_services($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_services: missing prop_id');

// ── 3. Get services — nonexistent property ─────────────────────────────────
$r = handle_get_property_services($pdo, ['property_id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_services: prop not found');

// ── 4. Assign service ──────────────────────────────────────────────────────
$r = handle_assign_property_service($pdo, [
    'property_id' => 1,
    'product_id'  => $product1_id,
    'started_at'  => '2025-01-01',
    'notes'       => 'Initial assignment',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'assign: success');
$assign_id = $r['id'];
assert_true($assign_id > 0, 'assign: has id');

// ── 5. Assign — duplicate ──────────────────────────────────────────────────
$r = handle_assign_property_service($pdo, [
    'property_id' => 1,
    'product_id'  => $product1_id,
    'started_at'  => '2025-01-01',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'assign: duplicate rejected');

// ── 6. Assign — invalid date format ────────────────────────────────────────
$r = handle_assign_property_service($pdo, [
    'property_id' => 1,
    'product_id'  => $product2_id,
    'started_at'  => '01/01/2025',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'assign: bad date format');

// ── 7. Assign — missing product ────────────────────────────────────────────
$r = handle_assign_property_service($pdo, [
    'property_id' => 1,
    'product_id'  => 0,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'assign: missing product');

// ── 8. Assign — nonexistent product ────────────────────────────────────────
$r = handle_assign_property_service($pdo, [
    'property_id' => 1,
    'product_id'  => 9999,
    'started_at'  => '2025-01-01',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'assign: product not found');

// ── 9. Assign with override amount ─────────────────────────────────────────
$r = handle_assign_property_service($pdo, [
    'property_id'     => 2,
    'product_id'      => $product1_id,
    'started_at'      => '2025-02-01',
    'override_amount' => '600.00',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'assign: with override');
$assign2_id = $r['id'];

// ── 10. Assign — negative override ─────────────────────────────────────────
$r = handle_assign_property_service($pdo, [
    'property_id'     => 3,
    'product_id'      => $product1_id,
    'started_at'      => '2025-03-01',
    'override_amount' => '-100',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'assign: negative override');

// ── 11. Get services — has data ────────────────────────────────────────────
$r = handle_get_property_services($pdo, ['property_id' => 1], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_services: has data');
assert_eq(1, count($r['data']), 'get_services: 1 assignment');
assert_eq('Monthly Dues', $r['data'][0]['product_name'], 'get_services: product name');

// ── 12. Update service — pause ─────────────────────────────────────────────
$r = handle_update_property_service($pdo, [
    'id'     => $assign_id,
    'status' => 'paused',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update: pause');

// Verify ended_at auto-set
$chk = $pdo->prepare("SELECT status, ended_at FROM property_services WHERE id = ?");
$chk->execute([$assign_id]);
$row = $chk->fetch(PDO::FETCH_ASSOC);
assert_eq('paused', $row['status'], 'update: status paused');
assert_true($row['ended_at'] !== null, 'update: ended_at auto-set');

// ── 13. Update service — re-activate ───────────────────────────────────────
$r = handle_update_property_service($pdo, [
    'id'     => $assign_id,
    'status' => 'active',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update: re-activate');

$chk->execute([$assign_id]);
$row = $chk->fetch(PDO::FETCH_ASSOC);
assert_eq('active', $row['status'], 'update: status active');
assert_true($row['ended_at'] === null, 'update: ended_at cleared');

// ── 14. Update — invalid status ────────────────────────────────────────────
$r = handle_update_property_service($pdo, [
    'id'     => $assign_id,
    'status' => 'deleted',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update: invalid status');

// ── 15. Update — missing id ────────────────────────────────────────────────
$r = handle_update_property_service($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update: missing id');

// ── 16. Update — nonexistent id ────────────────────────────────────────────
$r = handle_update_property_service($pdo, ['id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update: not found');

// ── 17. Remove service ─────────────────────────────────────────────────────
$r = handle_remove_property_service($pdo, ['id' => $assign2_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'remove: success');

// Verify deleted
$chk2 = $pdo->prepare("SELECT COUNT(*) FROM property_services WHERE id = ?");
$chk2->execute([$assign2_id]);
assert_eq(0, (int)$chk2->fetchColumn(), 'remove: verified');

// ── 18. Remove — missing id ───────────────────────────────────────────────
$r = handle_remove_property_service($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'remove: missing id');

// ── 19. Remove — nonexistent ───────────────────────────────────────────────
$r = handle_remove_property_service($pdo, ['id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'remove: not found');

// ── 20. Remove blocked if invoiced ─────────────────────────────────────────
// Create an invoice + invoice_item referencing this service
$pdo->exec("INSERT INTO invoices (property_id, total_amount, status) VALUES (1, 500, 'sent')");
$inv_id = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO invoice_items (invoice_id, product_service_id, amount, description) VALUES (?, ?, 500, 'Dues')")
    ->execute([$inv_id, $product1_id]);

$r = handle_remove_property_service($pdo, ['id' => $assign_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'remove: blocked by invoice');
assert_contains('invoices', $r['message'], 'remove: invoice message');

print_results();
