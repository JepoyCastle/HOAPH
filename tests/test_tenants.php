<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/tenants.php
 *
 * Covers: CRUD, name uppercasing, null coercion.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: module uses 'tenants' table ──────────────────
echo "=== PATCH: tenants table ===\n";
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS tenants (
        id INT AUTO_INCREMENT PRIMARY KEY,
        property_id INT NOT NULL,
        first_name VARCHAR(100) DEFAULT NULL,
        last_name VARCHAR(100) DEFAULT NULL,
        email VARCHAR(200) DEFAULT NULL,
        phone VARCHAR(50) DEFAULT NULL,
        move_in_date DATE DEFAULT NULL,
        move_out_date DATE DEFAULT NULL,
        status VARCHAR(20) DEFAULT 'active',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_ten_prop (property_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (\Throwable $e) {}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/tenants.php';

$ADMIN = 1;
$PROP1 = 1;

// ── 1. Get tenants (empty) ──────────────────────────────────────
$r = handle_get_tenants($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get tenants empty');

// ── 2. Create tenant ────────────────────────────────────────────
$r = handle_save_tenant($pdo, [
    'property_id'  => $PROP1,
    'first_name'   => 'Juan',
    'last_name'    => 'Dela Cruz',
    'email'        => 'juan@example.com',
    'phone'        => '09171234567',
    'move_in_date' => '2025-01-15',
    'status'       => 'active',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create tenant');

$tenantId = (int)$pdo->query("SELECT id FROM tenants ORDER BY id DESC LIMIT 1")->fetchColumn();

// ── 3. Verify name uppercased ───────────────────────────────────
$row = $pdo->query("SELECT first_name, last_name FROM tenants WHERE id = {$tenantId}")->fetch();
assert_eq('JUAN', $row['first_name'], 'First name uppercased');
assert_eq('DELA CRUZ', $row['last_name'], 'Last name uppercased');

// ── 4. Update tenant ────────────────────────────────────────────
$r = handle_save_tenant($pdo, [
    'id'           => $tenantId,
    'property_id'  => $PROP1,
    'first_name'   => 'Maria',
    'last_name'    => 'Santos',
    'email'        => '',
    'phone'        => '',
    'move_in_date' => '2025-02-01',
    'status'       => 'active',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update tenant');

// ── 5. Empty email/phone become null ─────────────────────────────
$row = $pdo->query("SELECT email, phone FROM tenants WHERE id = {$tenantId}")->fetch();
assert_true($row['email'] === null, 'Empty email becomes null');
assert_true($row['phone'] === null, 'Empty phone becomes null');

// ── 6. Get with data ───────────────────────────────────────────
$r = handle_get_tenants($pdo, [], $ADMIN, 'superadmin', true);
assert_true(count($r['data']) >= 1, 'Has tenant records');

// ── 7. Delete tenant ────────────────────────────────────────────
$r = handle_delete_tenant($pdo, ['id' => $tenantId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete tenant');

$count = (int)$pdo->query("SELECT COUNT(*) FROM tenants WHERE id = {$tenantId}")->fetchColumn();
assert_eq(0, $count, 'Tenant removed from DB');

// ── 8. Audit trail ──────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'TENANT%'")->fetchColumn();
assert_true((int)$log >= 2, 'Tenant audit trail exists');

print_results();
