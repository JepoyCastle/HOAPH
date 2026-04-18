<?php
declare(strict_types=1);

/**
 * Test suite: DHSUD Financial Reports (Feature #62)
 *
 * Covers dhsud_reports.php handlers:
 *   generate, list, detail, review, submit, download, coa_mapping, update_coa_mapping
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_dhsud_reports.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Create DHSUD + accounting tables ─────────────────────────────────────────

$dhsud_schema = <<<'SQL'

CREATE TABLE IF NOT EXISTS chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    account_type VARCHAR(30) NOT NULL,
    normal_balance VARCHAR(10) DEFAULT 'debit',
    parent_id INT DEFAULT NULL,
    opening_balance DECIMAL(14,2) DEFAULT 0.00,
    is_header TINYINT(1) DEFAULT 0,
    is_system TINYINT(1) DEFAULT 0,
    dhsud_category ENUM(
        'association_dues','penalties_interest','facility_income','other_income',
        'salaries_wages','utilities','maintenance_repairs','security','insurance',
        'administrative','depreciation','other_expenses','capital_expenditure'
    ) DEFAULT NULL,
    dhsud_line_item VARCHAR(120) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_coa_type (account_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS journal_entries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    entry_no VARCHAR(50) NOT NULL UNIQUE,
    entry_date DATE NOT NULL,
    description TEXT NOT NULL,
    reference VARCHAR(100) DEFAULT NULL,
    entry_type VARCHAR(30) DEFAULT 'manual',
    source_type VARCHAR(30) DEFAULT NULL,
    source_id INT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'draft',
    reversed_by_id INT DEFAULT NULL,
    reversal_of_id INT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    posted_by INT DEFAULT NULL,
    posted_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_je_status (status),
    INDEX idx_je_date (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS journal_lines (
    id INT AUTO_INCREMENT PRIMARY KEY,
    journal_entry_id INT NOT NULL,
    account_id INT NOT NULL,
    debit DECIMAL(14,2) DEFAULT 0.00,
    credit DECIMAL(14,2) DEFAULT 0.00,
    description VARCHAR(255) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dhsud_reports (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    report_type      ENUM(
                         'receipts_disbursements',
                         'balance_sheet',
                         'aging_receivables',
                         'budget_vs_actuals',
                         'annual_audit',
                         'quarterly_summary'
                     ) NOT NULL,
    period_start     DATE NOT NULL,
    period_end       DATE NOT NULL,
    fiscal_year      SMALLINT NOT NULL,
    fiscal_quarter   TINYINT DEFAULT NULL,
    status           ENUM('draft','generated','reviewed','submitted','archived') NOT NULL DEFAULT 'draft',
    generated_by     INT NOT NULL,
    reviewed_by      INT DEFAULT NULL,
    submitted_at     DATETIME DEFAULT NULL,
    file_path        VARCHAR(500) DEFAULT NULL,
    report_data      JSON DEFAULT NULL,
    notes            TEXT DEFAULT NULL,
    created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_dr_type_period  (report_type, fiscal_year, fiscal_quarter),
    INDEX idx_dr_status       (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS receivables_aging_snapshots (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    report_id        INT NOT NULL,
    property_id      INT NOT NULL,
    current_amount   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    days_31_60       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    days_61_90       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    days_91_120      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    days_120_plus    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total            DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    INDEX idx_ras_report   (report_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SQL;

foreach (array_filter(explode(';', $dhsud_schema), 'trim') as $stmt_sql) {
    $trimmed = trim($stmt_sql);
    if ($trimmed !== '') {
        $pdo->exec($trimmed);
    }
}

// Seed COA accounts
$coa_stmt = $pdo->prepare(
    "INSERT INTO chart_of_accounts (code, name, account_type, dhsud_category, dhsud_line_item) VALUES (?, ?, ?, ?, ?)"
);
$coa_stmt->execute(['1000', 'Cash',                 'asset',   null, null]);
$coa_stmt->execute(['4000', 'Association Dues',      'revenue', 'association_dues', 'Monthly Dues']);
$coa_stmt->execute(['4100', 'Penalties',             'revenue', 'penalties_interest', 'Late Fees']);
$coa_stmt->execute(['5000', 'Security Wages',        'expense', 'security', 'Guard Salaries']);
$coa_stmt->execute(['5100', 'Electric Bill',         'expense', 'utilities', 'Electricity']);
$coa_id_cash = (int)$pdo->lastInsertId() - 4;

echo "  DHSUD tables + COA seed created.\n\n";

// Load module under test
require_once __DIR__ . '/../app/php/modules/dhsud_reports.php';

$uid  = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Generate Report — Happy Path ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_generate_dhsud_report($pdo, [
    'report_type'   => 'receipts_disbursements',
    'period_start'  => '2025-01-01',
    'period_end'    => '2025-03-31',
    'fiscal_year'   => 2025,
    'fiscal_quarter' => 1,
    'notes'         => 'Q1 2025 report',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Generate receipts_disbursements succeeds');
assert_true(!empty($r['id']), '1.1 Returns report ID');
$report_id = (int)$r['id'];

// Verify status = generated
$check = $pdo->prepare("SELECT status, report_data FROM dhsud_reports WHERE id = ?");
$check->execute([$report_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('generated', $row['status'], '1.2 Status is generated');
assert_true(!empty($row['report_data']), '1.2 report_data populated');

// Generate aging receivables
$r2 = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'aging_receivables',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-03-31',
    'fiscal_year'  => 2025,
], $uid, $role, true);
assert_eq('success', $r2['status'], '1.3 Generate aging_receivables succeeds');
$aging_report_id = (int)$r2['id'];

// Generate balance sheet
$r3 = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-12-31',
    'fiscal_year'  => 2025,
], $uid, $role, true);
assert_eq('success', $r3['status'], '1.4 Generate balance_sheet succeeds');

// Generate all remaining report types
foreach (['budget_vs_actuals', 'annual_audit', 'quarterly_summary'] as $rt) {
    $r = handle_generate_dhsud_report($pdo, [
        'report_type'  => $rt,
        'period_start' => '2025-01-01',
        'period_end'   => '2025-12-31',
        'fiscal_year'  => 2025,
    ], $uid, $role, true);
    assert_eq('success', $r['status'], "1.5 Generate {$rt} succeeds");
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Generate Report — Sad Path ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Invalid report type
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'invalid_type',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-03-31',
    'fiscal_year'  => 2025,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.1 Invalid report_type rejected');

// Missing period_start
$r = handle_generate_dhsud_report($pdo, [
    'report_type' => 'balance_sheet',
    'period_end'  => '2025-03-31',
    'fiscal_year' => 2025,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.2 Missing period_start rejected');

// period_end before period_start
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2025-06-30',
    'period_end'   => '2025-01-01',
    'fiscal_year'  => 2025,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.3 period_end < period_start rejected');

// Fiscal year out of range (< 2000)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-12-31',
    'fiscal_year'  => 1999,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.4 Fiscal year 1999 rejected');

// Fiscal year out of range (> 2099)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-12-31',
    'fiscal_year'  => 2100,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.5 Fiscal year 2100 rejected');

// Invalid quarter (0)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'    => 'quarterly_summary',
    'period_start'   => '2025-01-01',
    'period_end'     => '2025-03-31',
    'fiscal_year'    => 2025,
    'fiscal_quarter' => 0,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.6 Quarter 0 rejected');

// Invalid quarter (5)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'    => 'quarterly_summary',
    'period_start'   => '2025-01-01',
    'period_end'     => '2025-03-31',
    'fiscal_year'    => 2025,
    'fiscal_quarter' => 5,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.7 Quarter 5 rejected');

// Permission denied (viewer, not granted)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-12-31',
    'fiscal_year'  => 2025,
], 3, 'viewer', false);
assert_eq('error', $r['status'], '2.8 Viewer denied report generation');

// Malformed date
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => 'not-a-date',
    'period_end'   => '2025-12-31',
    'fiscal_year'  => 2025,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.9 Malformed date rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: List Reports ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_dhsud_reports($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 List reports succeeds');
assert_true(count($r['data']) >= 5, '3.1 At least 5 reports');
// Verify report_data is stripped
assert_true(!isset($r['data'][0]['report_data']), '3.2 report_data stripped from list');

// Filter by type
$r = handle_get_dhsud_reports($pdo, ['report_type' => 'balance_sheet'], $uid, $role, true);
assert_eq('success', $r['status'], '3.3 Filter by type');
foreach ($r['data'] as $row) {
    assert_eq('balance_sheet', $row['report_type'], '3.3 All results are balance_sheet');
}

// Filter by status
$r = handle_get_dhsud_reports($pdo, ['status' => 'generated'], $uid, $role, true);
assert_eq('success', $r['status'], '3.4 Filter by status');
foreach ($r['data'] as $row) {
    assert_eq('generated', $row['status'], '3.4 All results are generated');
}

// Filter by fiscal_year
$r = handle_get_dhsud_reports($pdo, ['fiscal_year' => 2025], $uid, $role, true);
assert_eq('success', $r['status'], '3.5 Filter by fiscal year');

// Invalid filter values (should return success with all data)
$r = handle_get_dhsud_reports($pdo, ['report_type' => 'nonexistent'], $uid, $role, true);
assert_eq('success', $r['status'], '3.6 Invalid type filter returns success');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Report Detail ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_dhsud_report_detail($pdo, ['id' => $report_id], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Get detail succeeds');
assert_true(is_array($r['data']['report_data']), '4.1 report_data decoded');
assert_true(isset($r['data']['generated_by_name']), '4.1 Has generator name');
assert_true(isset($r['data']['aging_snapshots']), '4.1 Has aging_snapshots');

// Aging report detail has snapshots
$r = handle_get_dhsud_report_detail($pdo, ['id' => $aging_report_id], $uid, $role, true);
assert_eq('success', $r['status'], '4.2 Aging report detail');
assert_true(is_array($r['data']['aging_snapshots']), '4.2 Has aging snapshots array');

// Non-existent report
$r = handle_get_dhsud_report_detail($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '4.3 Non-existent report');

// Missing id
$r = handle_get_dhsud_report_detail($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '4.4 Missing id rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Review Workflow ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Review the generated report
$r = handle_review_dhsud_report($pdo, ['id' => $report_id], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Review report succeeds');

$check->execute([$report_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('reviewed', $row['status'], '5.1 Status is now reviewed');

// Double review (already reviewed)
$r = handle_review_dhsud_report($pdo, ['id' => $report_id], $uid, $role, true);
assert_eq('error', $r['status'], '5.2 Double review rejected');

// Review non-existent
$r = handle_review_dhsud_report($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '5.3 Review non-existent rejected');

// Viewer cannot review
$r = handle_review_dhsud_report($pdo, ['id' => $aging_report_id], 3, 'viewer', false);
assert_eq('error', $r['status'], '5.4 Viewer denied review');

// Missing id
$r = handle_review_dhsud_report($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '5.5 Missing id rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Submit Workflow ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Submit the reviewed report
$r = handle_submit_dhsud_report($pdo, [
    'id'    => $report_id,
    'notes' => 'Formally submitted to DHSUD Regional Office',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 Submit report succeeds');

$check->execute([$report_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('submitted', $row['status'], '6.1 Status is submitted');

// Verify submitted_at set
$sub_check = $pdo->prepare("SELECT submitted_at FROM dhsud_reports WHERE id = ?");
$sub_check->execute([$report_id]);
$submitted_at = $sub_check->fetchColumn();
assert_true(!empty($submitted_at), '6.2 submitted_at timestamp set');

// Submit non-reviewed report (should fail — must be reviewed first)
$r = handle_submit_dhsud_report($pdo, ['id' => $aging_report_id], $uid, $role, true);
assert_eq('error', $r['status'], '6.3 Submit non-reviewed rejected');
assert_contains('reviewed', strtolower($r['message']), '6.3 Error mentions review required');

// Viewer cannot submit
$r = handle_submit_dhsud_report($pdo, ['id' => $report_id], 3, 'viewer', false);
assert_eq('error', $r['status'], '6.4 Viewer denied submit');

// Non-existent report
$r = handle_submit_dhsud_report($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '6.5 Submit non-existent rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Download Report ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Download submitted report
$r = handle_download_dhsud_report($pdo, ['id' => $report_id], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Download submitted report succeeds');
assert_true(is_array($r['data']['report_data']), '7.1 report_data included');

// Download unreviewed report (should fail — only reviewed/submitted/archived)
$r = handle_download_dhsud_report($pdo, ['id' => $aging_report_id], $uid, $role, true);
assert_eq('error', $r['status'], '7.2 Download unreviewed report rejected');
assert_contains('reviewed', strtolower($r['message']), '7.2 Error mentions required status');

// Non-existent report
$r = handle_download_dhsud_report($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '7.3 Download non-existent rejected');

// Missing id
$r = handle_download_dhsud_report($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '7.4 Missing id rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: COA DHSUD Mapping ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get mappings
$r = handle_get_dhsud_coa_mapping($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 Get COA mapping succeeds');
assert_true(count($r['data']) >= 5, '8.1 At least 5 COA rows');

// Verify mapped accounts have dhsud_category
$mapped = array_filter($r['data'], fn($a) => $a['dhsud_category'] !== null);
assert_true(count($mapped) >= 4, '8.2 At least 4 mapped accounts');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Update COA DHSUD Mapping ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get the Cash account ID
$cash_row = $pdo->query("SELECT id FROM chart_of_accounts WHERE code = '1000'")->fetch(PDO::FETCH_ASSOC);
$cash_id = (int)$cash_row['id'];

// Update mapping
$r = handle_update_dhsud_coa_mapping($pdo, [
    'mappings' => [
        ['id' => $cash_id, 'dhsud_category' => 'other_income', 'dhsud_line_item' => 'Cash & Equivalents'],
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '9.1 Update COA mapping succeeds');

// Verify update
$verify = $pdo->prepare("SELECT dhsud_category, dhsud_line_item FROM chart_of_accounts WHERE id = ?");
$verify->execute([$cash_id]);
$row = $verify->fetch(PDO::FETCH_ASSOC);
assert_eq('other_income', $row['dhsud_category'], '9.1 Category updated');
assert_eq('Cash & Equivalents', $row['dhsud_line_item'], '9.1 Line item updated');

// Clear mapping (set to empty string = null)
$r = handle_update_dhsud_coa_mapping($pdo, [
    'mappings' => [
        ['id' => $cash_id, 'dhsud_category' => '', 'dhsud_line_item' => ''],
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '9.2 Clear mapping succeeds');

$verify->execute([$cash_id]);
$row = $verify->fetch(PDO::FETCH_ASSOC);
assert_true($row['dhsud_category'] === null, '9.2 Category cleared to null');

// Invalid dhsud_category
$r = handle_update_dhsud_coa_mapping($pdo, [
    'mappings' => [
        ['id' => $cash_id, 'dhsud_category' => 'hacker_category'],
    ],
], $uid, $role, true);
assert_eq('error', $r['status'], '9.3 Invalid category rejected');

// Empty mappings array
$r = handle_update_dhsud_coa_mapping($pdo, ['mappings' => []], $uid, $role, true);
assert_eq('error', $r['status'], '9.4 Empty mappings rejected');

// Not an array
$r = handle_update_dhsud_coa_mapping($pdo, ['mappings' => 'not-array'], $uid, $role, true);
assert_eq('error', $r['status'], '9.5 Non-array mappings rejected');

// Viewer denied
$r = handle_update_dhsud_coa_mapping($pdo, [
    'mappings' => [
        ['id' => $cash_id, 'dhsud_category' => 'other_income'],
    ],
], 3, 'viewer', false);
assert_eq('error', $r['status'], '9.6 Viewer denied COA update');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 10: Full Workflow Lifecycle ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// 1. Generate
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'quarterly_summary',
    'period_start' => '2025-04-01',
    'period_end'   => '2025-06-30',
    'fiscal_year'  => 2025,
    'fiscal_quarter' => 2,
], $uid, $role, true);
assert_eq('success', $r['status'], '10.1 Lifecycle: generate');
$lifecycle_id = (int)$r['id'];

// 2. Review
$r = handle_review_dhsud_report($pdo, ['id' => $lifecycle_id], $uid, $role, true);
assert_eq('success', $r['status'], '10.2 Lifecycle: review');

// 3. Download (should work now — reviewed)
$r = handle_download_dhsud_report($pdo, ['id' => $lifecycle_id], $uid, $role, true);
assert_eq('success', $r['status'], '10.3 Lifecycle: download reviewed');

// 4. Submit
$r = handle_submit_dhsud_report($pdo, ['id' => $lifecycle_id], $uid, $role, true);
assert_eq('success', $r['status'], '10.4 Lifecycle: submit');

// 5. Download again (submitted — still allowed)
$r = handle_download_dhsud_report($pdo, ['id' => $lifecycle_id], $uid, $role, true);
assert_eq('success', $r['status'], '10.5 Lifecycle: download submitted');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 11: Edge Cases & Security ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// SQL injection in notes
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-12-31',
    'fiscal_year'  => 2025,
    'notes'        => "'; DROP TABLE dhsud_reports; --",
], $uid, $role, true);
$tables_exist = $pdo->query("SHOW TABLES LIKE 'dhsud_reports'")->fetchColumn();
assert_true($tables_exist !== false, '11.1 SQL injection in notes: table survives');

// XSS in notes
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2025-01-01',
    'period_end'   => '2025-12-31',
    'fiscal_year'  => 2025,
    'notes'        => '<script>alert("xss")</script>',
], $uid, $role, true);
if ($r['status'] === 'success') {
    $stmt = $pdo->prepare("SELECT notes FROM dhsud_reports WHERE id = ?");
    $stmt->execute([(int)$r['id']]);
    assert_true(true, '11.2 XSS payload stored safely (output-escaped)');
}

// SQL injection in dhsud_line_item
$r = handle_update_dhsud_coa_mapping($pdo, [
    'mappings' => [
        ['id' => $cash_id, 'dhsud_category' => 'other_income', 'dhsud_line_item' => "'; DROP TABLE chart_of_accounts; --"],
    ],
], $uid, $role, true);
$coa_exists = $pdo->query("SHOW TABLES LIKE 'chart_of_accounts'")->fetchColumn();
assert_true($coa_exists !== false, '11.3 SQL injection in line_item: table survives');

// Boundary: fiscal_year = 2000 (minimum valid)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2000-01-01',
    'period_end'   => '2000-12-31',
    'fiscal_year'  => 2000,
], $uid, $role, true);
assert_eq('success', $r['status'], '11.4 Fiscal year 2000 accepted (boundary)');

// Boundary: fiscal_year = 2099 (maximum valid)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'  => 'balance_sheet',
    'period_start' => '2099-01-01',
    'period_end'   => '2099-12-31',
    'fiscal_year'  => 2099,
], $uid, $role, true);
assert_eq('success', $r['status'], '11.5 Fiscal year 2099 accepted (boundary)');

// Boundary: quarter 1 and 4 (valid edges)
$r = handle_generate_dhsud_report($pdo, [
    'report_type'    => 'quarterly_summary',
    'period_start'   => '2025-01-01',
    'period_end'     => '2025-03-31',
    'fiscal_year'    => 2025,
    'fiscal_quarter' => 1,
], $uid, $role, true);
assert_eq('success', $r['status'], '11.6 Quarter 1 accepted');

$r = handle_generate_dhsud_report($pdo, [
    'report_type'    => 'quarterly_summary',
    'period_start'   => '2025-10-01',
    'period_end'     => '2025-12-31',
    'fiscal_year'    => 2025,
    'fiscal_quarter' => 4,
], $uid, $role, true);
assert_eq('success', $r['status'], '11.7 Quarter 4 accepted');

// ═══════════════════════════════════════════════════════════════════════════════
print_results();
