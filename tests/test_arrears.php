<?php
declare(strict_types=1);

/**
 * Test suite: Arrears — CRUD, Status Toggling, Generation, Validation.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_arrears.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
echo "=== PATCH: Adding arrears extra columns ===\n";
$cols = $pdo->query("SHOW COLUMNS FROM arrears LIKE 'sync_status'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN sync_status TINYINT DEFAULT 0");
    $pdo->exec("ALTER TABLE arrears ADD COLUMN last_synced_at DATETIME DEFAULT NULL");
}
$cols = $pdo->query("SHOW COLUMNS FROM properties LIKE 'buyers_acceptance_date'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE properties ADD COLUMN buyers_acceptance_date DATE DEFAULT NULL");
}
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2025-01-01' WHERE id IN (1, 2, 3)");
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/arrears.php';

$ADMIN = 1;
$VIEWER = 3;

function reset_test_arrears(PDO $pdo): void {
    $pdo->exec("DELETE FROM arrears WHERE id > 100");
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. NOTE: Permission gating is handled by API router (action_permission_map).
// ═══════════════════════════════════════════════════════════════════════════════

// ═══════════════════════════════════════════════════════════════════════════════
// 2. CRUD – HAPPY PATH
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. CRUD – Happy Path ────────────────────────────────────────\n";

// Read (property_id=1 has seed data)
$_GET['property_id'] = '1';
$r = handle_get_arrears($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get arrears for property 1');
assert_true(count($r['data']) >= 3, 'Property 1 has seeded arrears');
reset_get();

// Create
$r = handle_save_arrear($pdo, [
    'property_id' => 1,
    'month'       => 6,
    'year'        => 2026,
    'amount'      => '640.00',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create arrear');

// Verify created
$_GET['property_id'] = '1';
$r = handle_get_arrears($pdo, [], $ADMIN, 'superadmin', true);
$found = false;
foreach ($r['data'] as $a) {
    if ((int)$a['month'] === 6 && (int)$a['year'] === 2026) {
        $found = true;
        break;
    }
}
assert_true($found, 'New arrear for month 6 exists');
reset_get();

// ═══════════════════════════════════════════════════════════════════════════════
// 3. STATUS TOGGLING
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Status Toggling ──────────────────────────────────────────\n";

// Get an unpaid arrear
$unpaid = $pdo->query("SELECT id FROM arrears WHERE property_id = 1 AND status = 'unpaid' LIMIT 1")->fetch();
$arr_id = (int)$unpaid['id'];

$r = handle_mark_arrear_paid($pdo, ['id' => $arr_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Mark arrear paid');

$row = $pdo->query("SELECT status FROM arrears WHERE id = {$arr_id}")->fetch();
assert_eq('paid', $row['status'], 'Status is now paid');

$r = handle_mark_arrear_unpaid($pdo, ['id' => $arr_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Mark arrear unpaid');

$row = $pdo->query("SELECT status FROM arrears WHERE id = {$arr_id}")->fetch();
assert_eq('unpaid', $row['status'], 'Status is now unpaid');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Validation ───────────────────────────────────────────────\n";

// Missing property_id
$_GET['property_id'] = '0';
$r = handle_get_arrears($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Get with property_id=0 fails');
reset_get();

// Missing required fields
$r = handle_save_arrear($pdo, ['property_id' => 1], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Save without month/year/amount fails');

// Invalid ID for mark paid
$r = handle_mark_arrear_paid($pdo, ['id' => 0], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Mark paid with id=0 fails');

// Invalid ID for delete
$r = handle_delete_arrear($pdo, ['id' => 0], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Delete with id=0 fails');

// Negative amount
$r = handle_save_arrear($pdo, [
    'property_id' => 1, 'month' => 7, 'year' => 2026, 'amount' => '-100',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Negative amount rejected');

// ═══════════════════════════════════════════════════════════════════════════════
// 5. DELETE
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 5. Delete ───────────────────────────────────────────────────\n";

$new = $pdo->query("SELECT id FROM arrears WHERE property_id = 1 AND month = 6 AND year = 2026")->fetch();
$r = handle_delete_arrear($pdo, ['id' => (int)$new['id']], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete arrear');

// ═══════════════════════════════════════════════════════════════════════════════
// 6. BULK GENERATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 6. Bulk Generation ──────────────────────────────────────────\n";

$r = handle_generate_arrears_for_properties($pdo, [
    'property_ids' => [1, 2],
    'month'        => 7,
    'year'         => 2026,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Bulk generate arrears');

// Non-superadmin cannot generate
$r = handle_generate_arrears_for_properties($pdo, [
    'property_ids' => [1],
    'month'        => 8,
    'year'         => 2026,
], $VIEWER, 'viewer', true);
assert_eq('error', $r['status'], 'Non-superadmin cannot generate arrears');
