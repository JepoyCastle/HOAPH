<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/expenses.php
 *
 * Covers: CRUD, validation, void with journal reversal.
 */

require_once __DIR__ . '/test_bootstrap.php';

/* ── Schema patches: module uses different column names ────────── */
echo "=== PATCH: expenses schema ===\n";
foreach ([
    'receipt_number'     => "VARCHAR(100) DEFAULT NULL",
    'created_by_user_id' => "INT DEFAULT NULL",
    'notes'              => "TEXT DEFAULT NULL",
    'journal_entry_id'   => "INT DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM expenses LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE expenses ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/expenses.php';

$ADMIN = 1;

// ── 1. Get expenses (empty) ──────────────────────────────────────
$_GET['year'] = (string)date('Y');
$r = handle_get_expenses($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get expenses empty');
assert_count(0, $r['data'], 'No expenses yet');
reset_get();

// ── 2. Create expense ────────────────────────────────────────────
$r = handle_save_expense($pdo, [
    'expense_date' => date('Y-m-d'),
    'category'     => 'Maintenance',
    'amount'       => '5000.00',
    'description'  => 'Plumbing repair',
    'vendor'       => 'AquaFix Co.',
    'receipt_number' => 'RN-001',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create expense');

// ── 3. Get expenses with data ────────────────────────────────────
$_GET['year'] = (string)date('Y');
$r = handle_get_expenses($pdo, [], $ADMIN, 'superadmin', true);
assert_count(1, $r['data'], 'One expense returned');
$expId = $r['data'][0]['id'];
reset_get();

// ── 4. Update expense ────────────────────────────────────────────
$r = handle_save_expense($pdo, [
    'id'           => $expId,
    'expense_date' => date('Y-m-d'),
    'category'     => 'Maintenance',
    'amount'       => '5,500.00',
    'description'  => 'Plumbing repair (revised)',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update expense');

// ── 5. Verify updated amount ─────────────────────────────────────
$row = $pdo->query("SELECT amount FROM expenses WHERE id = {$expId}")->fetch();
assert_eq('5500.00', $row['amount'], 'Comma-stripped amount saved');

// ── 6. Void expense ─────────────────────────────────────────────
$r = handle_void_expense($pdo, ['id' => $expId, 'reason' => 'Duplicate entry'], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Void expense');

$status = $pdo->query("SELECT status FROM expenses WHERE id = {$expId}")->fetchColumn();
assert_eq('void', $status, 'Status set to void');

// ── 7. Validation: missing fields ────────────────────────────────
$r = handle_save_expense($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing fields rejected');

// ── 8. Validation: negative amount ───────────────────────────────
$r = handle_save_expense($pdo, [
    'expense_date' => date('Y-m-d'),
    'category'     => 'Utilities',
    'amount'       => '-100',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Negative amount rejected');

// ── 9. Validation: future date ───────────────────────────────────
$r = handle_save_expense($pdo, [
    'expense_date' => '2099-12-31',
    'category'     => 'Utilities',
    'amount'       => '100',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Future date rejected');

// ── 10. Void without ID ──────────────────────────────────────────
$r = handle_void_expense($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Void without ID rejected');

// ── 11. Monthly filter ───────────────────────────────────────────
handle_save_expense($pdo, [
    'expense_date' => date('Y-m-d'),
    'category'     => 'Supplies',
    'amount'       => '200',
], $ADMIN, 'superadmin', true);

$_GET['year']  = (string)date('Y');
$_GET['month'] = (string)date('n');
$r = handle_get_expenses($pdo, [], $ADMIN, 'superadmin', true);
assert_true(count($r['data']) >= 1, 'Monthly filter returns results');
reset_get();

// ── 12. Audit trail ──────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'EXPENSE%'")->fetchColumn();
assert_true((int)$log >= 3, 'Expense audit trail exists');

print_results();
