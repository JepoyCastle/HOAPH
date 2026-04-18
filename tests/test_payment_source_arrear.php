<?php
declare(strict_types=1);

/**
 * Regression test: payments must not crash when source_arrear_id column
 * is missing from the arrears table (migration 001 not applied).
 *
 * Bug: SQLSTATE[42S22] Column not found: 1054 Unknown column 'source_arrear_id'
 *       in payments.php line 286 — process_payment crashed on tenant DBs
 *       that hadn't run migration 001.
 *
 * Run:  cd c:\xampp\htdocs\hoaph && php tests\test_payment_source_arrear.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Stubs for modules not loaded in test harness ─────────────────────────────

if (!function_exists('get_membership_fee_details')) {
    function get_membership_fee_details(PDO $pdo, array $property): ?array {
        return null; // Stub — membership not under test
    }
}
if (!function_exists('create_payment_journal_entry')) {
    function create_payment_journal_entry(
        PDO $pdo, int $paymentId, string $paymentType,
        string $amount, ?string $paymentMethod,
        string $paymentDate, ?string $receiptNumber,
        string $description, int $userId
    ): void {
        // no-op stub
    }
}

// ── Load module under test ───────────────────────────────────────────────────
require_once __DIR__ . '/../app/php/modules/payments.php';

// ── Schema: arrears WITHOUT source_arrear_id (simulates pre-migration state) ─
echo "=== SETUP: Preparing arrears WITHOUT source_arrear_id ===\n";

// The bootstrap arrears table lacks: type, notes, sync_status, last_synced_at, source_arrear_id
// We need type and sync_status for the payment handler but deliberately omit source_arrear_id
$pdo->exec("DROP TABLE IF EXISTS arrears");
$pdo->exec("
    CREATE TABLE arrears (
        id INT AUTO_INCREMENT PRIMARY KEY,
        property_id INT NOT NULL,
        type VARCHAR(20) NOT NULL DEFAULT 'dues',
        month INT NOT NULL,
        year INT NOT NULL,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        status VARCHAR(20) DEFAULT 'unpaid',
        notes TEXT DEFAULT NULL,
        sync_status TINYINT DEFAULT 0,
        last_synced_at DATETIME DEFAULT NULL,
        voided_reason TEXT DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_arr_prop (property_id),
        INDEX idx_arr_status (status),
        UNIQUE KEY idx_arr_unique (property_id, month, year, type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// NOTE: source_arrear_id deliberately NOT added

// Seed unpaid arrears for property 1 (Block 1 Lot 1, 80 sqm)
$pdo->exec("INSERT INTO arrears (property_id, type, month, year, amount, status) VALUES
    (1, 'dues', 2, 2026, 960.00, 'unpaid'),
    (1, 'dues', 3, 2026, 960.00, 'unpaid'),
    (1, 'dues', 4, 2026, 960.00, 'unpaid')
");

$uid  = 1;
$role = 'superadmin';

echo "\n";


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 1: REGRESSION — Payment must succeed WITHOUT source_arrear_id column
// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Payment Without source_arrear_id Column ═══\n";

// 1.1 CRITICAL: process_payment must NOT crash with missing column
$r = handle_process_payment($pdo, [
    'property_id'    => 1,
    'or_number'      => 'OR-001',
    'payment_amount' => 2880.00,
    'payment_date'   => '2026-04-18',
    'pay_dues'       => true,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Payment succeeds without source_arrear_id column');

// 1.2 All 3 unpaid arrears should be marked paid
$unpaid = (int)$pdo->query("SELECT COUNT(*) FROM arrears WHERE property_id = 1 AND status = 'unpaid'")->fetchColumn();
assert_eq(0, $unpaid, '1.2 All arrears marked paid');

$paid = (int)$pdo->query("SELECT COUNT(*) FROM arrears WHERE property_id = 1 AND status = 'paid'")->fetchColumn();
assert_eq(3, $paid, '1.2 Three arrears now paid');

// 1.3 Payment record created
$payRec = $pdo->query("SELECT * FROM payments WHERE property_id = 1 AND payment_type = 'monthly_dues' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assert_true($payRec !== false, '1.3 Payment record exists');
assert_eq('2880.00', number_format((float)$payRec['amount'], 2, '.', ''), '1.3 Payment amount is 2880.00');
assert_eq('OR-001', $payRec['or_number'], '1.3 OR number stored');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 2: Payment WITH source_arrear_id column (full schema)
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Payment With source_arrear_id Column ═══\n";

// Add the column to simulate migration-applied state
$pdo->exec("ALTER TABLE arrears ADD COLUMN source_arrear_id INT DEFAULT NULL, ADD INDEX idx_arr_source (source_arrear_id)");

// Clear and re-seed
$pdo->exec("DELETE FROM arrears");
$pdo->exec("DELETE FROM payments");

$pdo->exec("INSERT INTO arrears (id, property_id, type, month, year, amount, status) VALUES
    (10, 1, 'dues', 2, 2026, 960.00, 'unpaid'),
    (11, 1, 'dues', 3, 2026, 960.00, 'unpaid'),
    (12, 1, 'dues', 4, 2026, 960.00, 'unpaid')
");

// Add linked penalties for arrear 10 and 11
$pdo->exec("INSERT INTO arrears (property_id, type, month, year, amount, status, source_arrear_id) VALUES
    (1, 'penalty', 2, 2026, 50.00, 'unpaid', 10),
    (1, 'penalty', 3, 2026, 75.00, 'unpaid', 11)
");

// 2.1 Full payment covering dues + penalties
$totalDue = 960.00 * 3 + 50.00 + 75.00; // 3005.00
$r = handle_process_payment($pdo, [
    'property_id'    => 1,
    'or_number'      => 'OR-002',
    'payment_amount' => $totalDue,
    'payment_date'   => '2026-04-18',
    'pay_dues'       => true,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('success', $r['status'], '2.1 Payment with penalties succeeds');

// 2.2 All dues arrears paid
$unpaid_dues = (int)$pdo->query("SELECT COUNT(*) FROM arrears WHERE property_id = 1 AND type = 'dues' AND status = 'unpaid'")->fetchColumn();
assert_eq(0, $unpaid_dues, '2.2 All dues paid');

// 2.3 All linked penalties paid
$unpaid_pen = (int)$pdo->query("SELECT COUNT(*) FROM arrears WHERE property_id = 1 AND type = 'penalty' AND status = 'unpaid'")->fetchColumn();
assert_eq(0, $unpaid_pen, '2.3 All penalties paid');

// 2.4 Penalty for arrear 12 (no linked penalty) — dues still paid
$arr12 = $pdo->query("SELECT status FROM arrears WHERE id = 12")->fetchColumn();
assert_eq('paid', $arr12, '2.4 Arrear 12 (no penalty) paid');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 3: Partial Payments
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Partial Payments (FIFO with penalties) ═══\n";

$pdo->exec("DELETE FROM arrears");
$pdo->exec("DELETE FROM payments");

$pdo->exec("INSERT INTO arrears (id, property_id, type, month, year, amount, status) VALUES
    (20, 1, 'dues', 2, 2026, 960.00, 'unpaid'),
    (21, 1, 'dues', 3, 2026, 960.00, 'unpaid')
");
$pdo->exec("INSERT INTO arrears (property_id, type, month, year, amount, status, source_arrear_id) VALUES
    (1, 'penalty', 2, 2026, 100.00, 'unpaid', 20)
");

// 3.1 Pay only enough for penalty + first dues
$r = handle_process_payment($pdo, [
    'property_id'    => 1,
    'or_number'      => 'OR-003',
    'payment_amount' => 1060.00, // 100 penalty + 960 first dues
    'payment_date'   => '2026-04-18',
    'pay_dues'       => true,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 Partial payment succeeds');

// 3.2 First dues paid
$a20 = $pdo->query("SELECT status FROM arrears WHERE id = 20")->fetchColumn();
assert_eq('paid', $a20, '3.2 First dues (id=20) paid');

// 3.3 Penalty linked to first dues paid
$penPaid = (int)$pdo->query("SELECT COUNT(*) FROM arrears WHERE source_arrear_id = 20 AND type = 'penalty' AND status = 'paid'")->fetchColumn();
assert_eq(1, $penPaid, '3.3 Linked penalty paid');

// 3.4 Second dues still unpaid
$a21 = $pdo->query("SELECT status FROM arrears WHERE id = 21")->fetchColumn();
assert_eq('unpaid', $a21, '3.4 Second dues (id=21) still unpaid');


// ═══════════════════════════════════════════════════════════════════════════════
// GROUP 4: Edge Cases
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Edge Cases ═══\n";

// 4.1 Zero payment amount
$r = handle_process_payment($pdo, [
    'property_id'    => 1,
    'or_number'      => 'OR-004',
    'payment_amount' => 0,
    'payment_date'   => '2026-04-18',
    'pay_dues'       => true,
    'payment_method' => 'cash',
], $uid, $role, true);
// Zero payment: no arrears should change, handler should succeed gracefully
assert_eq('success', $r['status'], '4.1 Zero payment is accepted (no-op)');
$stillUnpaid = $pdo->query("SELECT status FROM arrears WHERE id = 21")->fetchColumn();
assert_eq('unpaid', $stillUnpaid, '4.1 Arrears unchanged on zero payment');

// 4.2 Missing property_id
$r = handle_process_payment($pdo, [
    'or_number'      => 'OR-005',
    'payment_amount' => 1000,
    'pay_dues'       => true,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.2 Missing property_id returns error');

// 4.3 Missing OR number for dues payment
$r = handle_process_payment($pdo, [
    'property_id'    => 1,
    'payment_amount' => 1000,
    'pay_dues'       => true,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.3 Missing OR number returns error');

// 4.4 Non-existent property
$r = handle_process_payment($pdo, [
    'property_id'    => 99999,
    'or_number'      => 'OR-006',
    'payment_amount' => 1000,
    'pay_dues'       => true,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.4 Non-existent property returns error');


// ═══════════════════════════════════════════════════════════════════════════════
// RESULTS
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n";
print_results();

exit($tests_failed > 0 ? 1 : 0);
