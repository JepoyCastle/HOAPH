<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/transfers.php
 *
 * Covers: transfer property, get history, validation, delete.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ───────────────────────────────────────────────
echo "=== PATCH: transfers schema ===\n";

// property_transfers needs 'remarks'
foreach ([
    'remarks' => "TEXT DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM property_transfers LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE property_transfers ADD COLUMN {$col} {$def}");
    }
}

// properties needs columns for transfer logic
foreach ([
    'previous_owner_id'          => "INT DEFAULT NULL",
    'is_pasalo'                  => "TINYINT(1) DEFAULT 0",
    'assumed_by_name'            => "VARCHAR(200) DEFAULT NULL",
    'membership_fee_paid'        => "TINYINT(1) DEFAULT 0",
    'membership_fee_paid_date'   => "DATE DEFAULT NULL",
    'membership_fee_or_number'   => "VARCHAR(50) DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
    }
}

echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/transfers.php';

$ADMIN = 1;
$PROP1 = 1;

// Ensure property 1 has owner 1
$pdo->exec("UPDATE properties SET owner_id = 1 WHERE id = {$PROP1}");

// ── 1. Transfer property ─────────────────────────────────────────
$r = handle_transfer_property($pdo, [
    'property_id'    => $PROP1,
    'to_owner_id'    => 2,
    'transfer_date'  => '2025-06-01',
    'remarks'        => 'Sale to new owner',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Transfer property');

// Verify owner changed
$newOwner = (int)$pdo->query("SELECT owner_id FROM properties WHERE id = {$PROP1}")->fetchColumn();
assert_eq(2, $newOwner, 'Owner updated to new owner');

// Verify previous_owner_id set
$prevOwner = (int)$pdo->query("SELECT previous_owner_id FROM properties WHERE id = {$PROP1}")->fetchColumn();
assert_eq(1, $prevOwner, 'Previous owner recorded');

// ── 2. Get transfer history ─────────────────────────────────────
$_GET['property_id'] = (string)$PROP1;
$r = handle_get_transfers($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get transfers');
assert_true(count($r['data']) >= 1, 'Has transfer record');
reset_get();

// ── 3. Validation: missing property_id ──────────────────────────
$r = handle_transfer_property($pdo, [
    'to_owner_id' => 3,
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing property_id rejected');

// ── 4. Validation: missing to_owner_id ──────────────────────────
$r = handle_transfer_property($pdo, [
    'property_id' => $PROP1,
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing to_owner_id rejected');

// ── 5. Validation: same owner transfer ──────────────────────────
$r = handle_transfer_property($pdo, [
    'property_id' => $PROP1,
    'to_owner_id' => 2, // already owner 2 from test 1
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Same-owner transfer rejected');

// ── 6. Delete transfer (superadmin) ─────────────────────────────
$txId = (int)$pdo->query("SELECT id FROM property_transfers ORDER BY id DESC LIMIT 1")->fetchColumn();
$r = handle_delete_transfer($pdo, ['id' => $txId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete transfer');

// ── 7. Delete requires superadmin ───────────────────────────────
// Re-create a transfer first
handle_transfer_property($pdo, [
    'property_id' => $PROP1, 'to_owner_id' => 3, 'transfer_date' => '2025-07-01',
], $ADMIN, 'superadmin', true);
$txId2 = (int)$pdo->query("SELECT id FROM property_transfers ORDER BY id DESC LIMIT 1")->fetchColumn();
$r = handle_delete_transfer($pdo, ['id' => $txId2], $ADMIN, 'viewer', true);
assert_eq('error', $r['status'], 'Non-superadmin cannot delete transfer');

// ── 8. Delete validation: id = 0 ────────────────────────────────
$r = handle_delete_transfer($pdo, ['id' => 0], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Delete with id=0 rejected');

// ── 9. Audit trail ──────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'TRANSFER%' OR action LIKE 'PROPERTY_TRANSFER%'")->fetchColumn();
assert_true((int)$log >= 1, 'Transfer audit trail exists');

print_results();
