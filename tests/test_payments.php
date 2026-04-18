<?php
/**
 * Unit tests for app/php/modules/payments.php
 *
 * Covers: get_payments, save_payment, delete_payment, reconcile_payments,
 *         bulk_update_payments, get_payment_reconciliation_status
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: payments schema ===\n";
$pay_cols = [
    'cashier_id'         => "INT DEFAULT NULL",
    'updated_by_user_id' => "INT DEFAULT NULL",
    'sync_status'        => "TINYINT DEFAULT 0",
    'last_synced_at'     => "DATETIME DEFAULT NULL",
    'journal_entry_id'   => "INT DEFAULT NULL",
    'membership_fee_paid_date' => "DATE DEFAULT NULL",
];
foreach ($pay_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}");
        echo "  Added payments.{$col}\n";
    }
}

// Properties patches
echo "=== PATCH: properties schema ===\n";
$prop_cols = [
    'membership_fee_paid'      => "TINYINT(1) DEFAULT 0",
    'membership_fee_paid_date' => "DATE DEFAULT NULL",
    'membership_fee_or_number' => "VARCHAR(50) DEFAULT NULL",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
        echo "  Added properties.{$col}\n";
    }
}

// Create missing tables
echo "=== PATCH: payment auxiliary tables ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS payment_deletions_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    property_id INT NOT NULL,
    or_number VARCHAR(50) DEFAULT NULL,
    payment_type VARCHAR(50) DEFAULT NULL,
    amount DECIMAL(12,2) DEFAULT NULL,
    payment_date DATE DEFAULT NULL,
    deleted_by_user_id INT DEFAULT NULL,
    deleted_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS payment_reconciliations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    reconciliation_date DATE NOT NULL,
    recorded_total DECIMAL(12,2) DEFAULT 0,
    physical_count DECIMAL(12,2) DEFAULT 0,
    variance DECIMAL(12,2) DEFAULT 0,
    notes TEXT DEFAULT NULL,
    user_id INT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS payment_reconciliation_details (
    id INT AUTO_INCREMENT PRIMARY KEY,
    reconciliation_id INT NOT NULL,
    payment_id INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

require_once __DIR__ . '/../app/php/modules/payments.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get payments (seeded) ────────────────────────────────────────────────
$_GET = [];
$r = handle_get_payments($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_payments: status');
assert_true(count($r['data']) >= 4, 'get_payments: has seeded payments');
reset_get();

// ── 2. Get payments — filter by year ────────────────────────────────────────
$_GET = ['year' => '2025'];
$r = handle_get_payments($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_payments: filter year');
reset_get();

// ── 3. Get payments — filter by payment_type ────────────────────────────────
$_GET = ['payment_type' => 'monthly_dues'];
$r = handle_get_payments($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_payments: filter type');
reset_get();

// ── 4. Get payments — filter by search ──────────────────────────────────────
$_GET = ['search' => 'OR-001'];
$r = handle_get_payments($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_payments: search');
reset_get();

// ── 5. Get payments — all bonds filter ──────────────────────────────────────
$_GET = ['payment_type' => 'all_bonds'];
$r = handle_get_payments($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_payments: all_bonds');
reset_get();

// ── 6. Save payment (update) ───────────────────────────────────────────────
$r = handle_save_payment($pdo, [
    'id'                    => 1,
    'or_number'             => 'OR-001-UPDATED',
    'amount'                => '640.00',
    'payment_date'          => '2025-01-15',
    'payment_type'          => 'monthly_dues',
    'processed_by_user_id'  => 1,
    'payment_method'        => 'cash',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_payment: update');

// ── 7. Save payment — invalid data ─────────────────────────────────────────
$r = handle_save_payment($pdo, [
    'id' => 0,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_payment: invalid data');

// ── 8. Delete payment ──────────────────────────────────────────────────────
// Create a fresh payment to delete
$pdo->exec("INSERT INTO payments (property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, processed_by_user_id)
            VALUES (1, '2026-01-01', 'OR-DEL-001', 'OR', 'monthly_dues', 500.00, 'cash', 1)");
$del_id = (int)$pdo->lastInsertId();

$r = handle_delete_payment($pdo, ['id' => $del_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_payment: success');

// Verify deleted
$chk = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE id = ?");
$chk->execute([$del_id]);
assert_eq(0, (int)$chk->fetchColumn(), 'delete_payment: verified');

// ── 9. Delete payment — missing id ─────────────────────────────────────────
$r = handle_delete_payment($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_payment: missing id');

// ── 10. Reconcile payments ─────────────────────────────────────────────────
$r = handle_reconcile_payments($pdo, [
    'payment_ids'    => [1, 2],
    'physical_count' => 1280.00,
    'notes'          => 'Monthly reconciliation',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'reconcile: success');

// ── 11. Get reconciliation status ──────────────────────────────────────────
$r = handle_get_payment_reconciliation_status($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'recon_status: status');
assert_true(is_array($r['data']), 'recon_status: data is array');

// ── 12. Bulk update payments ───────────────────────────────────────────────
$r = handle_bulk_update_payments($pdo, [
    'ids'     => [2, 3],
    'updates' => [['field' => 'payment_date', 'value' => '2025-03-01']],
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'bulk_update: success');

// ── 13. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'PAYMENT%'")->fetchColumn();
assert_true((int)$audit >= 2, 'payments: audit entries recorded');

print_results();
