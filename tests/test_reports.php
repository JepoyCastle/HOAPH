<?php
/**
 * Unit tests for app/php/modules/reports.php
 *
 * Covers: get_reports (8 report types), get_audit_log
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: schema for reports ===\n";

$prop_cols = [
    'consolidated_with_id'     => "INT DEFAULT NULL",
    'model'                    => "VARCHAR(100) DEFAULT NULL",
    'buyers_acceptance_date'   => "DATE DEFAULT NULL",
    'membership_fee_paid'      => "TINYINT(1) DEFAULT 0",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}"); }
}

$pay_cols = ['processed_by_user_id' => "INT DEFAULT NULL"];
foreach ($pay_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}"); }
}
// Set processed_by on seeded payments
$pdo->exec("UPDATE payments SET processed_by_user_id = 1 WHERE processed_by_user_id IS NULL");

$exp_cols = ['vendor' => "VARCHAR(200) DEFAULT NULL", 'expense_date' => "DATE DEFAULT NULL", 'status' => "VARCHAR(20) DEFAULT 'active'"];
foreach ($exp_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM expenses LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE expenses ADD COLUMN {$col} {$def}"); }
}

$budget_cols = ['year' => "INT DEFAULT NULL", 'budgeted_amount' => "DECIMAL(12,2) DEFAULT 0"];
foreach ($budget_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM budget LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE budget ADD COLUMN {$col} {$def}"); }
}

// Set property BAD for good_standing check
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2020-01-15', membership_fee_paid = 1 WHERE id IN (1,2)");

// Seed budget
$pdo->exec("INSERT INTO budget (category, amount, year, budgeted_amount) VALUES ('Security', 50000, 2025, 50000)");

// Seed audit log entry
$pdo->exec("INSERT INTO audit_log (user_id, action, details) VALUES (1, 'TEST', 'Test audit')");

require_once __DIR__ . '/../app/php/modules/reports.php';

// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Collections report ──────────────────────────────────────────────────
$r = handle_get_reports($pdo, [
    'report_type' => 'collections',
    'start_date'  => '2025-01-01',
    'end_date'    => '2025-12-31',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: collections');

// ── 2. Expenses report ─────────────────────────────────────────────────────
$r = handle_get_reports($pdo, ['report_type' => 'expenses'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: expenses');

// ── 3. Delinquents report ──────────────────────────────────────────────────
$r = handle_get_reports($pdo, ['report_type' => 'delinquents'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: delinquents');

// ── 4. Good standing report ────────────────────────────────────────────────
$r = handle_get_reports($pdo, ['report_type' => 'good_standing'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: good_standing');

// ── 5. Delinquency aging ───────────────────────────────────────────────────
$r = handle_get_reports($pdo, ['report_type' => 'delinquency_aging'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: aging');

// ── 6. Budget vs actual ────────────────────────────────────────────────────
$r = handle_get_reports($pdo, ['report_type' => 'budget_vs_actual', 'year' => '2025'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: budget_vs_actual');

// ── 7. Monthly income ──────────────────────────────────────────────────────
$r = handle_get_reports($pdo, ['report_type' => 'monthly_income', 'year' => '2025'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: monthly_income');
assert_eq(12, count($r['data']), 'rpt: monthly has 12 months');
assert_true(isset($r['summary']['grand_total']), 'rpt: monthly summary');

// ── 8. Daily income ────────────────────────────────────────────────────────
$r = handle_get_reports($pdo, [
    'report_type' => 'daily_income',
    'start_date'  => '2025-01-01',
    'end_date'    => '2025-12-31',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: daily_income');
assert_true(isset($r['summary']), 'rpt: daily summary');

// ── 9. Invalid report type ─────────────────────────────────────────────────
$r = handle_get_reports($pdo, ['report_type' => 'invalid'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'rpt: invalid type');

// ── 10. Audit log ──────────────────────────────────────────────────────────
$_GET = ['limit' => '10', 'offset' => '0'];
$r = handle_get_audit_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'rpt: audit_log');
assert_true(count($r['data']) >= 1, 'rpt: audit has entries');
reset_get();

print_results();
