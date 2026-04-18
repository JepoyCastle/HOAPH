<?php
/**
 * Unit tests for app/php/modules/tenant_management.php
 *
 * Covers: get_tenant_records, add_tenant_record, delete_tenant_record
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema ──────────────────────────────────────────────────────────────────
echo "=== CREATE: tenant_tracking table ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS tenant_tracking (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    tenant_name VARCHAR(255) DEFAULT NULL,
    contact_info VARCHAR(255) DEFAULT NULL,
    move_in_date DATE DEFAULT NULL,
    move_out_date DATE DEFAULT NULL,
    monthly_rent DECIMAL(12,2) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

require_once __DIR__ . '/../app/php/modules/tenant_management.php';

// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get records — empty ─────────────────────────────────────────────────
$r = handle_get_tenant_records($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get: empty');
assert_eq(0, count($r['data']), 'get: no records');

// ── 2. Add tenant ──────────────────────────────────────────────────────────
$r = handle_add_tenant_record($pdo, [
    'property_id'  => 1,
    'tenant_name'  => 'Juan Dela Cruz',
    'contact_info' => '09171234567',
    'move_in_date' => '2025-01-01',
    'monthly_rent' => '8000.00',
    'notes'        => 'Good tenant',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'add: success');
$tenant1_id = $r['id'];
assert_true($tenant1_id > 0, 'add: has id');

// ── 3. Name uppercased ─────────────────────────────────────────────────────
$chk = $pdo->prepare("SELECT tenant_name FROM tenant_tracking WHERE id = ?");
$chk->execute([$tenant1_id]);
assert_eq('JUAN DELA CRUZ', $chk->fetchColumn(), 'add: name uppercased');

// ── 4. Add — missing property_id ───────────────────────────────────────────
$r = handle_add_tenant_record($pdo, ['tenant_name' => 'Test'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'add: missing property_id');

// ── 5. Get records — has data ──────────────────────────────────────────────
$r = handle_get_tenant_records($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get: 1 record');
assert_true(isset($r['data'][0]['block']), 'get: has block');
assert_true(isset($r['data'][0]['owner_name']), 'get: has owner_name');

// ── 6. Filter by property ──────────────────────────────────────────────────
$r = handle_get_tenant_records($pdo, ['property_id' => 1], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get: filter by prop');

$r = handle_get_tenant_records($pdo, ['property_id' => 99], 1, 'superadmin', true);
assert_eq(0, count($r['data']), 'get: filter no match');

// ── 7. Delete — superadmin ─────────────────────────────────────────────────
$r = handle_delete_tenant_record($pdo, ['id' => $tenant1_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete: success');

// ── 8. Delete — non-superadmin blocked ─────────────────────────────────────
$r = handle_delete_tenant_record($pdo, ['id' => 1], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'delete: non-superadmin blocked');

// ── 9. Verify deletion ────────────────────────────────────────────────────
$r = handle_get_tenant_records($pdo, [], 1, 'superadmin', true);
assert_eq(0, count($r['data']), 'delete: verified');

print_results();
