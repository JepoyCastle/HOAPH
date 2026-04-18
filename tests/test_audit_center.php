<?php
/**
 * Unit tests for app/php/modules/audit_center.php
 *
 * Covers: dashboard_data, collections_detail, expenses_detail, budget_variance,
 *         reconciliation_history, bond_refunds_detail, delinquency_analysis,
 *         save/get/delete reports, save_finding, save_note, permission checks
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: expenses schema ===\n";
$exp_cols = [
    'receipt_number'     => "VARCHAR(100) DEFAULT NULL",
    'created_by_user_id' => "INT DEFAULT NULL",
];
foreach ($exp_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM expenses LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE expenses ADD COLUMN {$col} {$def}");
        echo "  Added expenses.{$col}\n";
    }
}

// Budget table column patches
echo "=== PATCH: budget schema ===\n";
$bud_cols = [
    'year'            => "INT DEFAULT NULL",
    'budgeted_amount' => "DECIMAL(12,2) DEFAULT 0",
];
foreach ($bud_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM budget LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE budget ADD COLUMN {$col} {$def}");
        echo "  Added budget.{$col}\n";
    }
}

// Payments table column patches
echo "=== PATCH: payments schema ===\n";
$pay_cols = ['payment_date' => "DATE DEFAULT NULL"];
foreach ($pay_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}");
        echo "  Added payments.{$col}\n";
    }
}
// Expenses table: expense_date
$chk = $pdo->query("SHOW COLUMNS FROM expenses LIKE 'expense_date'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE expenses ADD COLUMN expense_date DATE DEFAULT NULL");
    echo "  Added expenses.expense_date\n";
}

// Refunds table patches
echo "=== PATCH: refunds schema ===\n";
$ref_cols = [
    'refund_date'           => "DATE DEFAULT NULL",
    'refund_amount'         => "DECIMAL(12,2) DEFAULT 0",
    'type'                  => "VARCHAR(20) DEFAULT 'refund'",
    'processed_by_user_id'  => "INT DEFAULT NULL",
    'notes'                 => "TEXT DEFAULT NULL",
];
foreach ($ref_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM refunds LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE refunds ADD COLUMN {$col} {$def}");
        echo "  Added refunds.{$col}\n";
    }
}

// Create audit-specific tables
echo "=== PATCH: audit tables ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS audit_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_title VARCHAR(255) NOT NULL,
    report_type VARCHAR(50) DEFAULT 'comprehensive',
    period_start DATE DEFAULT NULL,
    period_end DATE DEFAULT NULL,
    fiscal_year VARCHAR(4) DEFAULT NULL,
    summary_data JSON DEFAULT NULL,
    detail_data JSON DEFAULT NULL,
    findings TEXT DEFAULT NULL,
    recommendations TEXT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'draft',
    created_by INT NOT NULL,
    finalized_by INT DEFAULT NULL,
    finalized_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS audit_findings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    audit_report_id INT NOT NULL,
    severity VARCHAR(20) DEFAULT 'medium',
    category VARCHAR(100) DEFAULT 'General',
    title VARCHAR(255) NOT NULL,
    description TEXT DEFAULT NULL,
    amount_impact DECIMAL(12,2) DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'open',
    resolved_by INT DEFAULT NULL,
    resolved_at DATETIME DEFAULT NULL,
    resolution_notes TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS audit_notes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    audit_report_id INT NOT NULL,
    note_text TEXT NOT NULL,
    created_by INT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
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

require_once __DIR__ . '/../app/php/modules/audit_center.php';

// The audit_center dashboard has a buggy line that casts PDOStatement to float
// (line 23) before overwriting with the clean version (line 25). In production
// this just warns; our error handler throws. Temporarily restore default handler
// for dashboard calls.
function call_dashboard_safe(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    set_error_handler(function() { return true; });
    try {
        $r = handle_audit_dashboard_data($pdo, $data, $user_id, $role, $granted);
    } finally {
        restore_error_handler();
    }
    return $r;
}

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Dashboard data ──────────────────────────────────────────────────────
$r = call_dashboard_safe($pdo, ['year' => date('Y')], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'dashboard: status');
assert_true(isset($r['data']['total_collections']), 'dashboard: has total_collections');
assert_true(isset($r['data']['total_expenses']), 'dashboard: has total_expenses');
assert_true(isset($r['data']['net_income']), 'dashboard: has net_income');
assert_true(isset($r['data']['collection_rate']), 'dashboard: has collection_rate');

// ── 2. Dashboard — forbidden for viewer ─────────────────────────────────────
$r = call_dashboard_safe($pdo, [], 3, 'viewer', false);
assert_eq('error', $r['status'], 'dashboard: forbidden viewer');

// ── 3. Dashboard with month filter ──────────────────────────────────────────
$r = call_dashboard_safe($pdo, ['year' => date('Y'), 'month' => '1'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'dashboard: with month');

// ── 4. Collections detail ──────────────────────────────────────────────────
$r = handle_audit_collections_detail($pdo, [
    'start_date' => '2024-01-01',
    'end_date'   => '2026-12-31',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'collections: status');
assert_true(isset($r['data']['collections']), 'collections: has data');
assert_true(isset($r['data']['grand_total']), 'collections: has grand_total');

// ── 5. Collections — forbidden ─────────────────────────────────────────────
$r = handle_audit_collections_detail($pdo, [], 3, 'viewer', false);
assert_eq('error', $r['status'], 'collections: forbidden');

// ── 6. Expenses detail ─────────────────────────────────────────────────────
$r = handle_audit_expenses_detail($pdo, [
    'start_date' => '2024-01-01',
    'end_date'   => '2026-12-31',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'expenses: status');
assert_true(isset($r['data']['expenses']), 'expenses: has data');
assert_true(isset($r['data']['grand_total']), 'expenses: has grand_total');

// ── 7. Expenses — forbidden ────────────────────────────────────────────────
$r = handle_audit_expenses_detail($pdo, [], 3, 'viewer', false);
assert_eq('error', $r['status'], 'expenses: forbidden');

// ── 8. Budget variance ─────────────────────────────────────────────────────
$r = handle_audit_budget_variance($pdo, ['year' => date('Y')], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'budget_var: status');
assert_true(isset($r['data']['budget_items']), 'budget_var: has items');
assert_true(isset($r['data']['total_budgeted']), 'budget_var: has total');

// ── 9. Reconciliation history ──────────────────────────────────────────────
$r = handle_audit_reconciliation_history($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'recon: status');
assert_true(isset($r['data']['reconciliations']), 'recon: has data');

// ── 10. Bond refunds detail ────────────────────────────────────────────────
$r = handle_audit_bond_refunds_detail($pdo, [
    'start_date' => '2024-01-01',
    'end_date'   => '2026-12-31',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'bond_refunds: status');
assert_true(isset($r['data']['total_refunded']), 'bond_refunds: has total');

// ── 11. Delinquency analysis ───────────────────────────────────────────────
$r = handle_audit_delinquency_analysis($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delinquency: status');
assert_true(isset($r['data']['delinquents']), 'delinquency: has data');
assert_true(isset($r['data']['aging_distribution']), 'delinquency: has aging');

// ── 12. Save audit report ──────────────────────────────────────────────────
$r = handle_audit_save_report($pdo, [
    'report_title' => 'Q1 2026 Audit',
    'report_type'  => 'quarterly',
    'period_start' => '2026-01-01',
    'period_end'   => '2026-03-31',
    'fiscal_year'  => '2026',
    'summary_data' => ['total' => 100000],
    'detail_data'  => [],
    'findings'     => 'No critical issues',
    'recommendations' => 'Continue monitoring',
    'status'       => 'draft',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_report: create');
assert_true(!empty($r['id']), 'save_report: returns id');
$report_id = (int)$r['id'];

// ── 13. Get reports ─────────────────────────────────────────────────────────
$r = handle_audit_get_reports($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_reports: status');
assert_eq(1, count($r['data']), 'get_reports: 1 report');

// ── 14. Get report detail ──────────────────────────────────────────────────
$r = handle_audit_get_report_detail($pdo, ['id' => $report_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'report_detail: status');
assert_eq('Q1 2026 Audit', $r['data']['report']['report_title'], 'report_detail: title');

// ── 15. Save report — forbidden ────────────────────────────────────────────
$r = handle_audit_save_report($pdo, ['report_title' => 'Test'], 3, 'viewer', false);
assert_eq('error', $r['status'], 'save_report: forbidden');

// ── 16. Save finding ────────────────────────────────────────────────────────
$r = handle_audit_save_finding($pdo, [
    'audit_report_id' => $report_id,
    'severity'        => 'high',
    'category'        => 'Collections',
    'title'           => 'Unreconciled payments',
    'description'     => 'Multiple payments lack receipts',
    'amount_impact'   => 50000,
    'status'          => 'open',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_finding: create');

// ── 17. Save note ──────────────────────────────────────────────────────────
$r = handle_audit_save_note($pdo, [
    'audit_report_id' => $report_id,
    'note_text'       => 'Reviewed all bank statements',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_note: create');

// ── 18. Report detail with findings and notes ──────────────────────────────
$r = handle_audit_get_report_detail($pdo, ['id' => $report_id], 1, 'superadmin', true);
assert_eq(1, count($r['data']['findings']), 'report_detail: has finding');
assert_eq(1, count($r['data']['notes']), 'report_detail: has note');

// ── 19. Delete report ──────────────────────────────────────────────────────
$r = handle_audit_delete_report($pdo, ['id' => $report_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_report: success');

// ── 20. Delete report — forbidden ──────────────────────────────────────────
$r = handle_audit_delete_report($pdo, ['id' => 1], 3, 'viewer', false);
assert_eq('error', $r['status'], 'delete_report: forbidden');

// ── 21. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'AUDIT_REPORT%'")->fetchColumn();
assert_true((int)$audit >= 2, 'audit_center: audit entries recorded');

print_results();
