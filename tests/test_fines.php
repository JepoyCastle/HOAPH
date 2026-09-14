<?php
declare(strict_types=1);

/**
 * Test suite: Fines — CRUD, Status Transitions, Superadmin Gate.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_fines.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
// Align the test fines table with the PRODUCTION schema (issued_date / waived_by
// / waived_date / notes), which is what app/php/modules/fines.php now targets.
// The obsolete fine_date / waived_reason columns previously patched here never
// existed in production and masked the schema-drift crashes.
echo "=== PATCH: Adding fines extra columns ===\n";
foreach ([
    'description' => "TEXT DEFAULT NULL AFTER fine_type",
    'issued_date' => "DATE DEFAULT NULL AFTER amount",
    'waived_by'   => "INT DEFAULT NULL AFTER status",
    'waived_date' => "DATE DEFAULT NULL AFTER waived_by",
    'notes'       => "TEXT DEFAULT NULL AFTER waived_date",
] as $col => $def) {
    $cols = $pdo->query("SHOW COLUMNS FROM fines LIKE '{$col}'")->fetchAll();
    if (empty($cols)) {
        $pdo->exec("ALTER TABLE fines ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/fines.php';

$ADMIN = 1;
$VIEWER = 3;

function reset_fines(PDO $pdo): void {
    $pdo->exec("DELETE FROM fines");
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. CRUD – HAPPY PATH
// ═══════════════════════════════════════════════════════════════════════════════
echo "── 1. CRUD – Happy Path ────────────────────────────────────────\n";

reset_fines($pdo);

// Create
$r = handle_create_fine($pdo, [
    'property_id' => 1,
    'fine_type'   => 'Parking violation',
    'description' => 'Parked in fire lane',
    'amount'      => '500.00',
    'fine_date'   => '2026-04-01',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create fine');
$fine_id = $r['fine_id'] ?? 0;
assert_true($fine_id > 0, 'Returns fine_id');

// Read
$r = handle_get_fines_data($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get fines data');
assert_true(count($r['all_fines'] ?? $r['data'] ?? []) >= 1, 'Has fines');

// ═══════════════════════════════════════════════════════════════════════════════
// 2. STATUS TRANSITIONS
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. Status Transitions ───────────────────────────────────────\n";

// Mark paid
$r = handle_update_fine_status($pdo, [
    'fine_id' => $fine_id,
    'status'  => 'paid',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Mark fine paid');

$row = $pdo->query("SELECT status, paid_date FROM fines WHERE id = {$fine_id}")->fetch();
assert_eq('paid', $row['status'], 'Status is paid');
assert_true(!empty($row['paid_date']), 'Paid date set');

// Waive
$r2 = handle_create_fine($pdo, [
    'property_id' => 2,
    'fine_type'   => 'Late payment',
    'amount'      => '200.00',
], $ADMIN, 'superadmin', true);
$fine_id2 = $r2['fine_id'];

$r = handle_update_fine_status($pdo, [
    'fine_id'       => $fine_id2,
    'status'        => 'waived',
    'waived_reason' => 'First offense',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Waive fine');

// Invalid status
$r = handle_update_fine_status($pdo, [
    'fine_id' => $fine_id,
    'status'  => 'bogus',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Invalid status rejected');

// ═══════════════════════════════════════════════════════════════════════════════
// 3. DELETE (SUPERADMIN ONLY)
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Delete (Superadmin Only) ──────────────────────────────────\n";

$r = handle_delete_fine($pdo, ['fine_id' => $fine_id], $VIEWER, 'viewer', true);
assert_eq('error', $r['status'], 'Non-superadmin cannot delete fine');

$r = handle_delete_fine($pdo, ['fine_id' => $fine_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Superadmin can delete fine');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Validation ───────────────────────────────────────────────\n";

$r = handle_create_fine($pdo, ['property_id' => 1], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing fine_type and amount fails');

$r = handle_create_fine($pdo, [
    'property_id' => 1,
    'fine_type'   => 'Test',
    'amount'      => 'not_a_number',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Non-numeric amount rejected');
