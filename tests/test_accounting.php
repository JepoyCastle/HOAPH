<?php
/**
 * Unit tests for accounting modules:
 *   - chart_of_accounts.php
 *   - journal_entries.php
 *   - transactions.php
 *   - fund_transfers.php
 *   - financial_reports.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Accounting tables ───────────────────────────────────────────────────────
echo "=== CREATE: accounting tables ===\n";

$pdo->exec("CREATE TABLE IF NOT EXISTS chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    account_type VARCHAR(50) NOT NULL,
    normal_balance VARCHAR(10) DEFAULT 'debit',
    parent_id INT DEFAULT NULL,
    opening_balance DECIMAL(14,2) DEFAULT 0.00,
    is_header TINYINT(1) DEFAULT 0,
    is_system TINYINT(1) DEFAULT 0,
    dhsud_category VARCHAR(100) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS journal_entries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    entry_no VARCHAR(30) DEFAULT NULL,
    entry_date DATE NOT NULL,
    description TEXT DEFAULT NULL,
    reference VARCHAR(200) DEFAULT NULL,
    entry_type VARCHAR(20) DEFAULT 'manual',
    source_type VARCHAR(50) DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'draft',
    created_by INT DEFAULT NULL,
    posted_at DATETIME DEFAULT NULL,
    posted_by INT DEFAULT NULL,
    reversed_by_id INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS journal_lines (
    id INT AUTO_INCREMENT PRIMARY KEY,
    journal_entry_id INT NOT NULL,
    account_id INT NOT NULL,
    debit DECIMAL(14,2) DEFAULT 0.00,
    credit DECIMAL(14,2) DEFAULT 0.00,
    description TEXT DEFAULT NULL,
    INDEX idx_jl_je (journal_entry_id),
    INDEX idx_jl_acc (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS expense_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Patch expenses
$chk = $pdo->query("SHOW COLUMNS FROM expenses LIKE 'category_id'")->fetchAll();
if (empty($chk)) { $pdo->exec("ALTER TABLE expenses ADD COLUMN category_id INT DEFAULT NULL"); }

// Patch properties
$prop_cols = ['consolidated_with_id' => "INT DEFAULT NULL", 'model' => "VARCHAR(100) DEFAULT NULL"];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}"); }
}

// ── Stubs ───────────────────────────────────────────────────────────────────
if (!function_exists('generate_journal_entry_no')) {
    function generate_journal_entry_no(PDO $pdo): string {
        static $seq = 0;
        $seq++;
        return 'JE-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
    }
}

if (!function_exists('compute_account_balance_for_range')) {
    function compute_account_balance_for_range(PDO $pdo, int $account_id, string $normal, $opening, ?string $from, ?string $to): string {
        $sql = "SELECT COALESCE(SUM(jl.debit),0) as dr, COALESCE(SUM(jl.credit),0) as cr
                FROM journal_lines jl JOIN journal_entries je ON jl.journal_entry_id = je.id
                WHERE jl.account_id = ? AND je.status = 'posted'";
        $params = [$account_id];
        if ($from) { $sql .= " AND je.entry_date >= ?"; $params[] = $from; }
        if ($to)   { $sql .= " AND je.entry_date <= ?"; $params[] = $to; }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $dr = (string)$row['dr'];
        $cr = (string)$row['cr'];
        $op = (string)($opening ?? '0.00');
        if ($normal === 'debit') {
            return bcadd($op, bcsub($dr, $cr, 2), 2);
        }
        return bcadd($op, bcsub($cr, $dr, 2), 2);
    }
}

if (!function_exists('compute_account_balance_as_of')) {
    function compute_account_balance_as_of(PDO $pdo, int $account_id, string $normal, $opening, string $as_of): string {
        return compute_account_balance_for_range($pdo, $account_id, $normal, $opening, null, $as_of);
    }
}

if (!function_exists('get_coa_account_id_by_code')) {
    function get_coa_account_id_by_code(PDO $pdo, string $code): ?int {
        $stmt = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE code = ?");
        $stmt->execute([$code]);
        $id = $stmt->fetchColumn();
        return $id ? (int)$id : null;
    }
}

// ── Seed COA accounts ───────────────────────────────────────────────────────
$pdo->exec("INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, opening_balance)
            VALUES ('1010', 'Cash on Hand', 'asset', 'debit', 10000.00)");
$cash_id = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, opening_balance)
            VALUES ('1020', 'Bank Account', 'asset', 'debit', 50000.00)");
$bank_id = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, opening_balance)
            VALUES ('2010', 'Accounts Payable', 'liability', 'credit', 5000.00)");
$ap_id = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, opening_balance)
            VALUES ('4100', 'HOA Dues Revenue', 'revenue', 'credit', 0.00)");
$rev_acct_id = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, opening_balance)
            VALUES ('5100', 'Salaries Expense', 'expense', 'debit', 0.00)");
$exp_acct_id = (int)$pdo->lastInsertId();

// ── Load modules ────────────────────────────────────────────────────────────
require_once __DIR__ . '/../app/php/modules/accounting/chart_of_accounts.php';
require_once __DIR__ . '/../app/php/modules/accounting/journal_entries.php';
require_once __DIR__ . '/../app/php/modules/accounting/transactions.php';
require_once __DIR__ . '/../app/php/modules/accounting/fund_transfers.php';
require_once __DIR__ . '/../app/php/modules/accounting/financial_reports.php';

// ═══════════════════════════════════════════════════════════════════════════════
// CHART OF ACCOUNTS TESTS
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_chart_of_accounts($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'coa: get all');
assert_eq(5, count($r['data']), 'coa: 5 accounts');
assert_true(isset($r['summary']['total_assets']), 'coa: summary has assets');

$r = handle_save_account($pdo, [
    'code' => '3010', 'name' => 'Members Equity',
    'account_type' => 'equity', 'normal_balance' => 'credit', 'opening_balance' => '100000.00',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'coa: save new');
$equity_id = $r['id'];

$r = handle_save_account($pdo, ['code' => '1010', 'name' => 'Dup', 'account_type' => 'asset'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'coa: dup code');

$r = handle_save_account($pdo, ['code' => '', 'name' => '', 'account_type' => ''], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'coa: missing fields');

$r = handle_save_account($pdo, [
    'id' => $equity_id, 'code' => '3010', 'name' => 'HOA Members Equity',
    'account_type' => 'equity', 'normal_balance' => 'credit',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'coa: update');

$r = handle_delete_account($pdo, ['id' => $equity_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'coa: delete');

$r = handle_delete_account($pdo, ['id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'coa: delete nonexistent');

$pdo->exec("INSERT INTO chart_of_accounts (code, name, account_type, is_system) VALUES ('9999', 'System', 'asset', 1)");
$sys_id = (int)$pdo->lastInsertId();
$r = handle_delete_account($pdo, ['id' => $sys_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'coa: delete system blocked');

// ═══════════════════════════════════════════════════════════════════════════════
// JOURNAL ENTRIES TESTS
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_save_journal_entry($pdo, [
    'entry_date' => '2025-01-15', 'description' => 'Dues collection',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '1000.00', 'credit' => '0.00'],
        ['account_id' => $rev_acct_id, 'debit' => '0.00', 'credit' => '1000.00'],
    ],
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'je: save draft');
$je1_id = $r['id'];

$r = handle_save_journal_entry($pdo, [
    'description' => 'Bad', 'lines' => [
        ['account_id' => $cash_id, 'debit' => '500', 'credit' => '0'],
        ['account_id' => $rev_acct_id, 'debit' => '0', 'credit' => '300'],
    ],
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'je: unbalanced');

$r = handle_save_journal_entry($pdo, ['description' => '', 'lines' => [
    ['account_id' => 1, 'debit' => '100', 'credit' => '0'],
    ['account_id' => 2, 'debit' => '0', 'credit' => '100'],
]], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'je: no description');

$r = handle_save_journal_entry($pdo, ['description' => 'One line', 'lines' => [
    ['account_id' => $cash_id, 'debit' => '100', 'credit' => '0'],
]], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'je: too few lines');

$r = handle_get_journal_entries($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'je: get all');
assert_true(count($r['data']) >= 1, 'je: has entries');

$r = handle_get_journal_entries($pdo, ['status' => 'draft'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'je: filter draft');

$r = handle_get_journal_entry_detail($pdo, ['id' => $je1_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'je: detail');
assert_eq(2, count($r['data']['lines']), 'je: 2 lines');

$r = handle_post_journal_entry($pdo, ['id' => $je1_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'je: post');

$r = handle_post_journal_entry($pdo, ['id' => $je1_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'je: post again blocked');

$r = handle_save_journal_entry($pdo, [
    'id' => $je1_id, 'description' => 'Edit posted',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '500', 'credit' => '0'],
        ['account_id' => $rev_acct_id, 'debit' => '0', 'credit' => '500'],
    ],
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'je: edit posted blocked');

$r = handle_delete_journal_entry($pdo, ['id' => $je1_id], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'je: delete posted by treasurer');

// Create and post second entry for reversal test
$r2 = handle_save_journal_entry($pdo, [
    'entry_date' => '2025-02-01', 'description' => 'Expense',
    'lines' => [
        ['account_id' => $exp_acct_id, 'debit' => '2000.00', 'credit' => '0.00'],
        ['account_id' => $cash_id, 'debit' => '0.00', 'credit' => '2000.00'],
    ],
], 1, 'superadmin', true);
$je2_id = $r2['id'];
handle_post_journal_entry($pdo, ['id' => $je2_id], 1, 'superadmin', true);

$r = handle_delete_journal_entry($pdo, ['id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'je: delete nonexistent');

$r = handle_reverse_journal_entry($pdo, ['id' => $je2_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'je: reverse');
assert_true($r['reversal_id'] > 0, 'je: has reversal id');

// ═══════════════════════════════════════════════════════════════════════════════
// TRANSACTIONS TESTS
// ═══════════════════════════════════════════════════════════════════════════════

$_GET = [];
$r = handle_get_transaction_history($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'txn: history');
assert_true(count($r['data']) >= 2, 'txn: has lines');

$_GET = ['account_id' => (string)$cash_id];
$r = handle_get_transaction_history($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'txn: filter account');
reset_get();

$_GET = ['account_id' => (string)$cash_id, 'date_from' => '2025-01-01', 'date_to' => '2025-12-31'];
$r = handle_get_account_ledger($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'txn: ledger');
assert_true(isset($r['opening_balance']), 'txn: ledger opening');
reset_get();

$_GET = ['as_of_date' => '2025-12-31'];
$r = handle_get_trial_balance($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'txn: trial balance');
assert_true(count($r['data']) >= 1, 'txn: has accounts');
reset_get();

// ═══════════════════════════════════════════════════════════════════════════════
// FUND TRANSFERS TESTS
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_fund_transfers($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'ft: get all');

$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => $cash_id, 'to_account_id' => $bank_id,
    'amount' => '5000.00', 'transfer_date' => '2025-03-01', 'description' => 'Deposit',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'ft: save');

$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => $cash_id, 'to_account_id' => $bank_id, 'amount' => '0',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'ft: zero amount');

$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => $cash_id, 'to_account_id' => $cash_id, 'amount' => '100',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'ft: same account');

// ═══════════════════════════════════════════════════════════════════════════════
// FINANCIAL REPORTS TESTS
// ═══════════════════════════════════════════════════════════════════════════════

$_GET = ['date_from' => '2025-01-01', 'date_to' => '2025-12-31'];
$r = handle_get_profit_loss($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'fin: p&l');
assert_true(isset($r['net_income']), 'fin: p&l net_income');
reset_get();

$_GET = ['as_of_date' => '2025-12-31'];
$r = handle_get_balance_sheet($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'fin: balance sheet');
assert_true(isset($r['total_assets']), 'fin: bs total_assets');
reset_get();

$_GET = ['as_of_date' => '2025-06-30'];
$r = handle_get_aging_report($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'fin: aging');
reset_get();

$_GET = ['month' => '1', 'year' => '2025'];
$r = handle_get_daily_expenses($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'fin: daily expenses');
reset_get();

// COA balances after postings
$r = handle_get_chart_of_accounts($pdo, [], 1, 'superadmin', true);
$cash_acc = null;
foreach ($r['data'] as $acc) {
    if ($acc['code'] === '1010') { $cash_acc = $acc; break; }
}
assert_true($cash_acc !== null, 'coa: cash found');
assert_true(isset($cash_acc['balance']), 'coa: balance computed');

print_results();
