<?php
declare(strict_types=1);

/**
 * Test suite: Violations — CRUD, Bulk Update, Validation.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_violations.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
echo "=== PATCH: Adding violations extra columns ===\n";
$cols = $pdo->query("SHOW COLUMNS FROM violations LIKE 'violation_date'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE violations ADD COLUMN violation_date DATE DEFAULT NULL AFTER description");
}
$cols = $pdo->query("SHOW COLUMNS FROM violations LIKE 'photo_path'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE violations ADD COLUMN photo_path VARCHAR(500) DEFAULT NULL");
}
$cols = $pdo->query("SHOW COLUMNS FROM violations LIKE 'user_id'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE violations ADD COLUMN user_id INT DEFAULT NULL AFTER created_by");
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/violations.php';

$ADMIN = 1;

function reset_violations(PDO $pdo): void {
    $pdo->exec("DELETE FROM violations");
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. CRUD – HAPPY PATH
// ═══════════════════════════════════════════════════════════════════════════════
echo "── 1. CRUD – Happy Path ────────────────────────────────────────\n";

reset_violations($pdo);

// Create
$_POST = [
    'property_id'    => '1',
    'violation_date' => '2026-03-15',
    'violation_type' => 'Noise complaint',
    'status'         => 'pending',
    'description'    => 'Loud music after 10pm.',
];
$r = handle_save_violation($pdo, $_POST, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create violation');
$_POST = [];

$vio_id = (int)$pdo->query("SELECT id FROM violations ORDER BY id DESC LIMIT 1")->fetchColumn();

// Read
$r = handle_get_violations($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get violations');
assert_true(count($r['data']) >= 1, 'Has violations');
assert_eq('Noise complaint', $r['data'][0]['violation_type'], 'Type matches');

// Update
$_POST = [
    'id'             => (string)$vio_id,
    'property_id'    => '1',
    'violation_date' => '2026-03-15',
    'violation_type' => 'Noise complaint (Updated)',
    'status'         => 'resolved',
    'description'    => 'Warned the homeowner.',
];
$r = handle_save_violation($pdo, $_POST, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update violation');
$_POST = [];

// Delete
$r = handle_delete_violation($pdo, ['id' => $vio_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete violation');

$r = handle_get_violations($pdo, [], $ADMIN, 'superadmin', true);
assert_eq(0, count($r['data']), 'No violations after delete');

// ═══════════════════════════════════════════════════════════════════════════════
// 2. BULK UPDATE
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. Bulk Update ──────────────────────────────────────────────\n";

// Create multiple violations
for ($i = 1; $i <= 3; $i++) {
    $pdo->exec("INSERT INTO violations (property_id, violation_type, status, description, violation_date)
                VALUES (1, 'Type {$i}', 'pending', 'Desc {$i}', '2026-04-0{$i}')");
}
$ids = array_column($pdo->query("SELECT id FROM violations ORDER BY id")->fetchAll(), 'id');

$r = handle_bulk_update_violations($pdo, [
    'ids'   => array_map('intval', $ids),
    'field' => 'status',
    'value' => 'resolved',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Bulk update status');

$pending = (int)$pdo->query("SELECT COUNT(*) FROM violations WHERE status = 'pending'")->fetchColumn();
assert_eq(0, $pending, 'All violations resolved after bulk update');

// ═══════════════════════════════════════════════════════════════════════════════
// 3. VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Validation ───────────────────────────────────────────────\n";

// Missing required fields
$_POST = ['description' => 'No property_id'];
$r = handle_save_violation($pdo, $_POST, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Save without property_id fails');
$_POST = [];

// Delete non-existent
$r = handle_delete_violation($pdo, ['id' => 99999], $ADMIN, 'superadmin', true);
assert_true(true, 'Delete non-existent does not crash');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. AUDIT TRAIL
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Audit Trail ──────────────────────────────────────────────\n";

$logs = $pdo->query("SELECT * FROM audit_log WHERE action LIKE '%violation%' OR action LIKE '%VIOLATION%'")->fetchAll();
assert_true(count($logs) >= 1, 'Audit entries exist for violations');
