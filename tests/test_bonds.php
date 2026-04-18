<?php
/**
 * Unit tests for app/php/modules/bonds.php
 *
 * Covers: list_bond_types, save_bond_type, delete_bond_type,
 *         toggle_bond_type_status, get_bond_receipt, forfeit_bond
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: bond_types schema ===\n";
$bt_cols = [
    'code'               => "VARCHAR(50) DEFAULT NULL AFTER name",
    'non_refundable_fee' => "DECIMAL(12,2) DEFAULT 0 AFTER amount",
    'active'             => "TINYINT(1) DEFAULT 1",
    'display_name'       => "VARCHAR(200) DEFAULT NULL",
];
foreach ($bt_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM bond_types LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE bond_types ADD COLUMN {$col} {$def}");
        echo "  Added bond_types.{$col}\n";
    }
}

echo "=== PATCH: payments schema ===\n";
$pay_cols = [
    'category'       => "VARCHAR(50) DEFAULT NULL",
    'bond_type_code' => "VARCHAR(50) DEFAULT NULL",
];
foreach ($pay_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}");
        echo "  Added payments.{$col}\n";
    }
}

echo "=== PATCH: refunds schema ===\n";
$ref_cols = [
    'type'        => "VARCHAR(50) DEFAULT 'refund'",
    'refund_date' => "DATE DEFAULT NULL",
];
foreach ($ref_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM refunds LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE refunds ADD COLUMN {$col} {$def}");
        echo "  Added refunds.{$col}\n";
    }
}

require_once __DIR__ . '/../app/php/modules/bonds.php';

// ── Clear seeded bond_types to start fresh ──────────────────────────────────
$pdo->exec("DELETE FROM bond_types");

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. List bond types (empty) ──────────────────────────────────────────────
$r = handle_list_bond_types($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'list_bond_types: status');
assert_eq(0, count($r['data']), 'list_bond_types: empty list');

// ── 2. Save bond type (create) ──────────────────────────────────────────────
$r = handle_save_bond_type($pdo, [
    'code' => 'CONST',
    'name' => 'Construction Bond',
    'amount' => '50000.00',
    'non_refundable_fee' => '5000.00',
    'description' => 'For construction projects',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_bond_type: create');

// ── 3. List bond types (1 active) ───────────────────────────────────────────
$r = handle_list_bond_types($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'list_bond_types: 1 type');
$bt_id = (int)$r['data'][0]['id'];

// ── 4. Save bond type (update) ─────────────────────────────────────────────
$r = handle_save_bond_type($pdo, [
    'id' => $bt_id,
    'code' => 'CONST',
    'name' => 'Construction Bond v2',
    'amount' => '55000.00',
    'non_refundable_fee' => '5500.00',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_bond_type: update');

// Verify update
$r = handle_list_bond_types($pdo, [], 1, 'superadmin', true);
assert_eq('Construction Bond v2', $r['data'][0]['name'], 'save_bond_type: name updated');

// ── 5. Duplicate code check ────────────────────────────────────────────────
$r = handle_save_bond_type($pdo, [
    'code' => 'CONST',
    'name' => 'Duplicate Bond',
    'amount' => '10000.00',
    'non_refundable_fee' => '0.00',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_bond_type: duplicate code rejected');
assert_contains('already exists', $r['message'], 'save_bond_type: duplicate msg');

// ── 6. Validation: empty code/name ─────────────────────────────────────────
$r = handle_save_bond_type($pdo, ['code' => '', 'name' => '', 'amount' => '100'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_bond_type: empty code/name');

// ── 7. Validation: non-numeric amounts ─────────────────────────────────────
$r = handle_save_bond_type($pdo, [
    'code' => 'BAD',
    'name' => 'Bad Bond',
    'amount' => 'abc',
    'non_refundable_fee' => '0',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_bond_type: non-numeric amount');

// ── 8. Validation: non_refundable > amount ─────────────────────────────────
$r = handle_save_bond_type($pdo, [
    'code' => 'OVER',
    'name' => 'Over Bond',
    'amount' => '1000.00',
    'non_refundable_fee' => '2000.00',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_bond_type: non_refundable > amount');
assert_contains('cannot exceed', $r['message'], 'save_bond_type: exceed msg');

// ── 9. Superadmin gating on save ────────────────────────────────────────────
$r = handle_save_bond_type($pdo, [
    'code' => 'TEST',
    'name' => 'Test Bond',
    'amount' => '100',
    'non_refundable_fee' => '0',
], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'save_bond_type: non-superadmin blocked');

// ── 10. Toggle bond type status ─────────────────────────────────────────────
$r = handle_toggle_bond_type_status($pdo, ['id' => $bt_id, 'is_active' => 0], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'toggle_status: deactivate');

// Inactive should not appear in default list
$r = handle_list_bond_types($pdo, [], 1, 'superadmin', true);
assert_eq(0, count($r['data']), 'list_bond_types: inactive hidden');

// include_inactive should show it
$r = handle_list_bond_types($pdo, ['include_inactive' => true], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'list_bond_types: include_inactive');

// Reactivate
handle_toggle_bond_type_status($pdo, ['id' => $bt_id, 'is_active' => 1], 1, 'superadmin', true);

// ── 11. Delete bond type (no payments) ──────────────────────────────────────
// Create a second bond type to delete
handle_save_bond_type($pdo, [
    'code' => 'DEL',
    'name' => 'Deletable Bond',
    'amount' => '1000.00',
    'non_refundable_fee' => '0.00',
], 1, 'superadmin', true);
$r = handle_list_bond_types($pdo, ['include_inactive' => true], 1, 'superadmin', true);
$del_id = null;
foreach ($r['data'] as $bt) {
    if ($bt['code'] === 'DEL') { $del_id = (int)$bt['id']; break; }
}
$r = handle_delete_bond_type($pdo, ['id' => $del_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_bond_type: no payments');

// ── 12. Delete bond type (with payments) blocks ─────────────────────────────
// Seed a bond payment referencing CONST code
$pdo->exec("INSERT INTO payments (property_id, payment_date, payment_type, amount, category, bond_type_code)
            VALUES (1, '2025-06-01', 'bond', 55000.00, 'bond', 'CONST')");
$bond_payment_id = (int)$pdo->lastInsertId();

$r = handle_delete_bond_type($pdo, ['id' => $bt_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_bond_type: in-use blocked');
assert_contains('Cannot delete', $r['message'], 'delete_bond_type: in-use msg');

// ── 13. Superadmin gating on delete ─────────────────────────────────────────
$r = handle_delete_bond_type($pdo, ['id' => $bt_id], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'delete_bond_type: non-superadmin blocked');

// ── 14. Get bond receipt (stub returns null → error) ────────────────────────
$_GET['payment_id'] = $bond_payment_id;
$r = handle_get_bond_receipt($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_bond_receipt: PDF stub returns error');
reset_get();

// ── 15. Get bond receipt — missing payment_id ───────────────────────────────
$r = handle_get_bond_receipt($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_bond_receipt: missing payment_id');

// ── 16. Forfeit bond ────────────────────────────────────────────────────────
$r = handle_forfeit_bond($pdo, [
    'payment_id' => $bond_payment_id,
    'reason' => 'Project abandoned',
    'forfeiture_date' => '2025-07-01',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'forfeit_bond: success');
assert_true(isset($r['forfeiture_id']), 'forfeit_bond: has forfeiture_id');

// Verify refund record
$ref = $pdo->prepare("SELECT * FROM refunds WHERE id = ?");
$ref->execute([$r['forfeiture_id']]);
$refRow = $ref->fetch(PDO::FETCH_ASSOC);
assert_eq('forfeiture', $refRow['type'], 'forfeit_bond: type is forfeiture');
assert_eq(55000.00, (float)$refRow['amount'], 'forfeit_bond: correct amount');

// ── 17. Forfeit bond (already fully forfeited) ──────────────────────────────
$r = handle_forfeit_bond($pdo, [
    'payment_id' => $bond_payment_id,
    'reason' => 'Double forfeit',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'forfeit_bond: no remaining amount');

// ── 18. Forfeit bond — missing payment_id ───────────────────────────────────
$r = handle_forfeit_bond($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'forfeit_bond: missing payment_id');

// ── 19. Forfeit bond — non-bond payment ─────────────────────────────────────
$pdo->exec("INSERT INTO payments (property_id, payment_date, payment_type, amount, category)
            VALUES (1, '2025-06-01', 'dues', 1000.00, 'dues')");
$dues_pay_id = (int)$pdo->lastInsertId();
$r = handle_forfeit_bond($pdo, ['payment_id' => $dues_pay_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'forfeit_bond: non-bond payment rejected');

// ── 20. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'BOND%'")->fetchColumn();
assert_true((int)$audit >= 4, 'bonds: audit entries recorded');

print_results();
