<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/refunds.php
 *
 * Covers: get refunds, get refund data, process refund, update refund, validation.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ───────────────────────────────────────────────
echo "=== PATCH: refunds/payments/bond_types schema ===\n";

// refunds needs: type, refund_date, notes
foreach ([
    'type'        => "VARCHAR(20) DEFAULT 'refund'",
    'refund_date' => "DATE DEFAULT NULL",
    'notes'       => "TEXT DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM refunds LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE refunds ADD COLUMN {$col} {$def}");
    }
}

// payments needs: category, bond_type_code, description
foreach ([
    'category'       => "VARCHAR(50) DEFAULT NULL",
    'bond_type_code' => "VARCHAR(50) DEFAULT NULL",
    'description'    => "TEXT DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}");
    }
}

// bond_types needs: code, non_refundable_fee
foreach ([
    'code'               => "VARCHAR(50) DEFAULT NULL",
    'non_refundable_fee' => "DECIMAL(12,2) DEFAULT 0",
    'display_name'       => "VARCHAR(200) DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM bond_types LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE bond_types ADD COLUMN {$col} {$def}");
    }
}

// Seed a bond type with code
$pdo->exec("UPDATE bond_types SET code = 'CONSTRUCTION', non_refundable_fee = 500.00 WHERE id = 1");
$pdo->exec("UPDATE bond_types SET code = 'RENOVATION', non_refundable_fee = 300.00 WHERE id = 2");

echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/refunds.php';

$ADMIN = 1;
$PROP1 = 1;

// ── Seed a bond payment ──────────────────────────────────────────
$pdo->exec("INSERT INTO payments (property_id, payment_date, payment_type, amount, category, bond_type_code, description)
            VALUES ({$PROP1}, '2025-01-15', 'bond', 10000.00, 'bond', 'CONSTRUCTION', 'Construction Bond')");
$bondPayId = (int)$pdo->lastInsertId();

// ── 1. Get all refunds (empty) ───────────────────────────────────
$r = handle_get_all_refunds($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get all refunds');

// ── 2. Get refund data ───────────────────────────────────────────
$r = handle_get_refund_data($pdo, ['property_id' => $PROP1], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get refund data');
assert_true(count($r['data']) >= 1, 'Has property bond data');

// Verify refundable calculation: 10000 - 500 (non-refundable) = 9500
$bond = $r['data'][0]['bonds'][0] ?? [];
assert_eq('9500.00', $bond['refundable'], 'Refundable = paid - non_refundable_fee');
assert_eq('500.00', $bond['non_refundable'], 'Non-refundable fee correct');

// ── 3. Process refund ────────────────────────────────────────────
$r = handle_process_refund($pdo, [
    'payment_id'  => $bondPayId,
    'amount'      => '5000.00',
    'reason'      => 'Project completed - partial refund',
    'refund_date' => '2025-06-15',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Process refund');
assert_true(isset($r['refund_id']), 'Returns refund_id');
$refundId = $r['refund_id'];

// ── 4. Verify refund record ─────────────────────────────────────
$row = $pdo->query("SELECT * FROM refunds WHERE id = {$refundId}")->fetch(PDO::FETCH_ASSOC);
assert_eq('5000.00', $row['amount'], 'Refund amount correct');
assert_eq('refund', $row['type'], 'Type is refund');
assert_eq($ADMIN, (int)$row['processed_by'], 'Processed by admin');

// ── 5. Refundable balance reduced ────────────────────────────────
$r = handle_get_refund_data($pdo, ['property_id' => $PROP1], $ADMIN, 'superadmin', true);
$bond = $r['data'][0]['bonds'][0] ?? [];
assert_eq('4500.00', $bond['refundable'], 'Refundable reduced after partial refund');

// ── 6. Over-refund rejected ─────────────────────────────────────
$r = handle_process_refund($pdo, [
    'payment_id' => $bondPayId,
    'amount'     => '9999.99',
    'reason'     => 'Too much',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Over-refund rejected');
assert_contains('exceeds', $r['message'], 'Message mentions exceeding balance');

// ── 7. Update refund ─────────────────────────────────────────────
$r = handle_update_refund($pdo, [
    'id'     => $refundId,
    'status' => 'completed',
    'notes'  => 'Cheque released',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update refund');

$row = $pdo->query("SELECT status, notes FROM refunds WHERE id = {$refundId}")->fetch();
assert_eq('completed', $row['status'], 'Status updated');
assert_eq('Cheque released', $row['notes'], 'Notes updated');

// ── 8. Update with nothing ──────────────────────────────────────
$r = handle_update_refund($pdo, ['id' => $refundId], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Update with nothing rejected');

// ── 9. Validation: missing payment_id ────────────────────────────
$r = handle_process_refund($pdo, ['amount' => '100'], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing payment_id rejected');

// ── 10. Validation: zero amount ─────────────────────────────────
$r = handle_process_refund($pdo, [
    'payment_id' => $bondPayId,
    'amount'     => '0',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Zero amount rejected');

// ── 11. Validation: non-existent payment ─────────────────────────
$r = handle_process_refund($pdo, [
    'payment_id' => 99999,
    'amount'     => '100',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Non-existent payment rejected');

// ── 12. Audit trail ─────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'REFUND%'")->fetchColumn();
assert_true((int)$log >= 2, 'Refund audit trail exists');

print_results();
