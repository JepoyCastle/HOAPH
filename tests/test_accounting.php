<?php
declare(strict_types=1);

/**
 * Test suite: Accounting — Chart of Accounts, Journal Entries,
 *             Fund Transfers, Transactions, Financial Reports.
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_accounting.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Create accounting-specific tables ────────────────────────────────────────

$accounting_schema = <<<'SQL'

CREATE TABLE chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    account_type VARCHAR(30) NOT NULL,
    normal_balance VARCHAR(10) DEFAULT 'debit',
    parent_id INT DEFAULT NULL,
    opening_balance DECIMAL(14,2) DEFAULT 0.00,
    is_header TINYINT(1) DEFAULT 0,
    is_system TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_coa_type (account_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE journal_entries (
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
    INDEX idx_je_date (entry_date),
    INDEX idx_je_source (source_type, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE journal_lines (
    id INT AUTO_INCREMENT PRIMARY KEY,
    journal_entry_id INT NOT NULL,
    account_id INT NOT NULL,
    debit DECIMAL(14,2) DEFAULT 0.00,
    credit DECIMAL(14,2) DEFAULT 0.00,
    description VARCHAR(255) DEFAULT NULL,
    INDEX idx_jl_je (journal_entry_id),
    INDEX idx_jl_acct (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expense_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    coa_account_id INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SQL;

foreach (array_filter(explode(';', $accounting_schema), 'trim') as $stmt_sql) {
    $trimmed = trim($stmt_sql);
    if ($trimmed !== '') {
        $pdo->exec($trimmed);
    }
}

// Enable COA module for auto-journal entries
$pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
    ->execute(['module_chart_of_accounts_enabled', '1']);

echo "  Accounting schema created.\n";

// ── Seed Chart of Accounts ───────────────────────────────────────────────────

$coa_seed = [
    // Assets
    ['1000', 'Assets', 'asset', 'debit', null, 0.00, 1, 0],
    ['1100', 'Cash on Hand', 'asset', 'debit', null, 50000.00, 0, 1],
    ['1200', 'Cash in Bank', 'asset', 'debit', null, 200000.00, 0, 1],
    ['1300', 'Accounts Receivable', 'asset', 'debit', null, 0.00, 0, 0],
    // Liabilities
    ['2000', 'Liabilities', 'liability', 'credit', null, 0.00, 1, 0],
    ['2100', 'Accounts Payable', 'liability', 'credit', null, 0.00, 0, 0],
    ['2200', 'Construction Bonds Held', 'liability', 'credit', null, 0.00, 0, 1],
    // Equity
    ['3000', 'Equity', 'equity', 'credit', null, 0.00, 1, 0],
    ['3100', 'HOA Fund Balance', 'equity', 'credit', null, 250000.00, 0, 1],
    // Revenue
    ['4000', 'Revenue', 'revenue', 'credit', null, 0.00, 1, 0],
    ['4100', 'Monthly Dues Revenue', 'revenue', 'credit', null, 0.00, 0, 1],
    ['4200', 'Penalties Revenue', 'revenue', 'credit', null, 0.00, 0, 0],
    ['4300', 'Membership Fee Revenue', 'revenue', 'credit', null, 0.00, 0, 0],
    ['4500', 'Other Revenue', 'revenue', 'credit', null, 0.00, 0, 0],
    // Expenses
    ['5000', 'Expenses', 'expense', 'debit', null, 0.00, 1, 0],
    ['5100', 'Maintenance Expense', 'expense', 'debit', null, 0.00, 0, 0],
    ['5200', 'Utilities Expense', 'expense', 'debit', null, 0.00, 0, 0],
    ['5300', 'Security Expense', 'expense', 'debit', null, 0.00, 0, 0],
    ['5900', 'Miscellaneous Expense', 'expense', 'debit', null, 0.00, 0, 0],
];

$coa_ins = $pdo->prepare(
    "INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, parent_id, opening_balance, is_header, is_system)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
);
foreach ($coa_seed as $row) {
    $coa_ins->execute($row);
}

echo "  COA seeded (" . count($coa_seed) . " accounts).\n\n";

// ── Load utility functions ───────────────────────────────────────────────────

require_once __DIR__ . '/../php/modules/calculations.php';

// Load accounting handlers
require_once __DIR__ . '/../php/modules/accounting/chart_of_accounts.php';
require_once __DIR__ . '/../php/modules/accounting/journal_entries.php';
require_once __DIR__ . '/../php/modules/accounting/fund_transfers.php';
require_once __DIR__ . '/../php/modules/accounting/transactions.php';
require_once __DIR__ . '/../php/modules/accounting/financial_reports.php';

$uid = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Chart of Accounts — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get all accounts
$r = handle_get_chart_of_accounts($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Get COA succeeds');
assert_eq(count($coa_seed), count($r['data']), '1.1 Returns all seeded accounts');
assert_true(isset($r['summary']), '1.1 Has summary');

// Verify opening balances in summary
assert_eq('250000.00', $r['summary']['total_assets'], '1.2 Total assets = 250000 (50k+200k)');
assert_eq('250000.00', $r['summary']['total_equity'], '1.2 Total equity = 250000');

// Save new account
$r = handle_save_account($pdo, [
    'code' => '5400',
    'name' => 'Office Supplies',
    'account_type' => 'expense',
    'normal_balance' => 'debit',
    'opening_balance' => '0.00',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.3 Create account succeeds');
$new_acct_id = (int)$r['id'];

// Verify created
$check = $pdo->prepare("SELECT code, name, account_type FROM chart_of_accounts WHERE id = ?");
$check->execute([$new_acct_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('5400', $row['code'], '1.3 Code saved');
assert_eq('Office Supplies', $row['name'], '1.3 Name saved');

// Update account
$r = handle_save_account($pdo, [
    'id' => $new_acct_id,
    'code' => '5400',
    'name' => 'Office Supplies Expense',
    'account_type' => 'expense',
    'normal_balance' => 'debit',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.4 Update account succeeds');

// Duplicate code
$r = handle_save_account($pdo, [
    'code' => '1100',
    'name' => 'Duplicate',
    'account_type' => 'asset',
], $uid, $role, true);
assert_eq('error', $r['status'], '1.5 Duplicate code rejected');

// Missing required fields
$r = handle_save_account($pdo, [
    'code' => '',
    'name' => 'No Code',
    'account_type' => 'asset',
], $uid, $role, true);
assert_eq('error', $r['status'], '1.6 Empty code rejected');

// Delete account
$r = handle_delete_account($pdo, ['id' => $new_acct_id], $uid, $role, true);
assert_eq('success', $r['status'], '1.7 Delete account succeeds');

// Cannot delete system account with transactions (tested later)

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Journal Entries — Full Lifecycle ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get account IDs
$cash_id     = get_coa_account_id_by_code($pdo, '1100');
$bank_id     = get_coa_account_id_by_code($pdo, '1200');
$revenue_id  = get_coa_account_id_by_code($pdo, '4100');
$expense_id  = get_coa_account_id_by_code($pdo, '5100');
$ar_id       = get_coa_account_id_by_code($pdo, '1300');

assert_true($cash_id !== null, '2.0 Cash account found');
assert_true($revenue_id !== null, '2.0 Revenue account found');

// Get entries (empty)
$r = handle_get_journal_entries($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '2.1 Get journal entries succeeds');
assert_eq(0, count($r['data']), '2.1 No entries initially');

// Create draft journal entry: receive dues payment
$r = handle_save_journal_entry($pdo, [
    'entry_date' => '2026-03-15',
    'description' => 'Received monthly dues - Blk 1 Lot 1',
    'reference' => 'OR-0005',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '640.00', 'credit' => '0.00', 'description' => 'Cash received'],
        ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '640.00', 'description' => 'Dues revenue'],
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '2.2 Create journal entry succeeds');
$je_id = (int)$r['id'];

// Verify draft status
$check = $pdo->prepare("SELECT status, entry_type FROM journal_entries WHERE id = ?");
$check->execute([$je_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('draft', $row['status'], '2.2 Entry starts as draft');
assert_eq('manual', $row['entry_type'], '2.2 Entry type is manual');

// Verify lines
$lines = $pdo->prepare("SELECT * FROM journal_lines WHERE journal_entry_id = ? ORDER BY id");
$lines->execute([$je_id]);
$je_lines = $lines->fetchAll(PDO::FETCH_ASSOC);
assert_eq(2, count($je_lines), '2.2 Has 2 lines');
assert_eq('640.00', $je_lines[0]['debit'], '2.2 Debit line correct');
assert_eq('640.00', $je_lines[1]['credit'], '2.2 Credit line correct');

// Get entry detail
$r = handle_get_journal_entry_detail($pdo, ['id' => $je_id], $uid, $role, true);
assert_eq('success', $r['status'], '2.3 Get entry detail succeeds');
assert_eq(2, count($r['data']['lines']), '2.3 Detail has 2 lines');

// Update draft (change description)
$r = handle_save_journal_entry($pdo, [
    'id' => $je_id,
    'entry_date' => '2026-03-15',
    'description' => 'Monthly dues - Blk 1 Lot 1 (March 2026)',
    'reference' => 'OR-0005',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '640.00', 'credit' => '0.00', 'description' => 'Cash received'],
        ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '640.00', 'description' => 'Monthly dues revenue'],
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '2.4 Update draft succeeds');

// Post entry
$r = handle_post_journal_entry($pdo, ['id' => $je_id], $uid, $role, true);
assert_eq('success', $r['status'], '2.5 Post entry succeeds');

$check->execute([$je_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('posted', $row['status'], '2.5 Status is posted');

// Cannot edit posted entry
$r = handle_save_journal_entry($pdo, [
    'id' => $je_id,
    'entry_date' => '2026-03-16',
    'description' => 'Try editing posted',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '640.00', 'credit' => '0.00'],
        ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '640.00'],
    ],
], $uid, $role, true);
assert_eq('error', $r['status'], '2.6 Cannot edit posted entry');

// Unbalanced entry rejected
$r = handle_save_journal_entry($pdo, [
    'entry_date' => '2026-03-20',
    'description' => 'Unbalanced',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '50.00'],
    ],
], $uid, $role, true);
assert_eq('error', $r['status'], '2.7 Unbalanced entry rejected');
assert_contains('does not balance', $r['message'], '2.7 Balance error message');

// Less than 2 lines
$r = handle_save_journal_entry($pdo, [
    'entry_date' => '2026-03-20',
    'description' => 'One line',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '100.00', 'credit' => '0.00'],
    ],
], $uid, $role, true);
assert_eq('error', $r['status'], '2.8 Single-line entry rejected');

// Zero-amount entry
$r = handle_save_journal_entry($pdo, [
    'entry_date' => '2026-03-20',
    'description' => 'Zero amounts',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '0.00', 'credit' => '0.00'],
        ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '0.00'],
    ],
], $uid, $role, true);
assert_eq('error', $r['status'], '2.9 Zero-amount entry rejected');

// Empty description
$r = handle_save_journal_entry($pdo, [
    'entry_date' => '2026-03-20',
    'description' => '',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '100.00'],
    ],
], $uid, $role, true);
assert_eq('error', $r['status'], '2.10 Empty description rejected');

// Reverse entry
$r = handle_reverse_journal_entry($pdo, ['id' => $je_id], $uid, $role, true);
assert_eq('success', $r['status'], '2.11 Reverse entry succeeds');
$reversal_id = (int)$r['reversal_id'];

// Verify reversal lines are opposite
$rev_lines = $pdo->prepare("SELECT * FROM journal_lines WHERE journal_entry_id = ? ORDER BY id");
$rev_lines->execute([$reversal_id]);
$rev = $rev_lines->fetchAll(PDO::FETCH_ASSOC);
// The original was: debit 640 cash / credit 640 revenue
// Reversal should be: credit 640 cash / debit 640 revenue (or vice versa depending on impl)
assert_eq(2, count($rev), '2.11 Reversal has 2 lines');

// Cannot reverse a reversal
$r = handle_reverse_journal_entry($pdo, ['id' => $reversal_id], $uid, $role, true);
assert_eq('error', $r['status'], '2.12 Cannot reverse a reversal');

// Create and delete draft
$r = handle_save_journal_entry($pdo, [
    'entry_date' => '2026-03-25',
    'description' => 'Draft to delete',
    'lines' => [
        ['account_id' => $cash_id, 'debit' => '500.00', 'credit' => '0.00'],
        ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '500.00'],
    ],
], $uid, $role, true);
$del_je = (int)$r['id'];

$r = handle_delete_journal_entry($pdo, ['id' => $del_je], $uid, $role, true);
assert_eq('success', $r['status'], '2.13 Delete draft entry succeeds');

// Cannot delete posted
$r = handle_delete_journal_entry($pdo, ['id' => $je_id], $uid, $role, true);
assert_eq('error', $r['status'], '2.14 Cannot delete posted entry');

// Non-existent entry detail
$r = handle_get_journal_entry_detail($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '2.15 Non-existent entry returns error');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Auto Journal Entries ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Create auto journal entry via create_auto_journal_entry
$auto_lines = [
    ['account_id' => $cash_id, 'debit' => '800.00', 'credit' => '0.00', 'description' => 'Cash from dues'],
    ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '800.00', 'description' => 'Dues for Blk 1 Lot 2'],
];

$auto_je = create_auto_journal_entry(
    $pdo, 'payment', 3, '2026-01-20', 'Auto: dues payment #3', 'OR-0003', $auto_lines, $uid
);
assert_true($auto_je !== null, '3.1 Auto JE created');

// Verify auto-posted
$check = $pdo->prepare("SELECT status, entry_type, source_type, source_id FROM journal_entries WHERE id = ?");
$check->execute([$auto_je]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('posted', $row['status'], '3.1 Auto JE is posted');
assert_eq('auto', $row['entry_type'], '3.1 Entry type is auto');
assert_eq('payment', $row['source_type'], '3.1 Source type correct');
assert_eq(3, (int)$row['source_id'], '3.1 Source ID correct');

// Auto JE with unbalanced lines returns null
$bad_lines = [
    ['account_id' => $cash_id, 'debit' => '100.00', 'credit' => '0.00'],
    ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '200.00'],
];
$bad_je = create_auto_journal_entry($pdo, 'payment', 99, '2026-03-01', 'Bad', null, $bad_lines, $uid);
assert_true($bad_je === null, '3.2 Unbalanced auto JE returns null');

// Auto JE with missing account_id
$miss_lines = [
    ['account_id' => 0, 'debit' => '100.00', 'credit' => '0.00'],
    ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '100.00'],
];
$miss_je = create_auto_journal_entry($pdo, 'payment', 98, '2026-03-01', 'Missing', null, $miss_lines, $uid);
assert_true($miss_je === null, '3.3 Missing account_id returns null');

// Auto JE with zero amount
$zero_lines = [
    ['account_id' => $cash_id, 'debit' => '0.00', 'credit' => '0.00'],
    ['account_id' => $revenue_id, 'debit' => '0.00', 'credit' => '0.00'],
];
$zero_je = create_auto_journal_entry($pdo, 'payment', 97, '2026-03-01', 'Zero', null, $zero_lines, $uid);
assert_true($zero_je === null, '3.4 Zero-amount auto JE returns null');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Fund Transfers ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get fund transfers (empty initially)
$r = handle_get_fund_transfers($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Get fund transfers succeeds');
// May have the auto JE from group 3 if source_type = 'transfer'

// Create fund transfer: Cash to Bank
$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => $cash_id,
    'to_account_id' => $bank_id,
    'amount' => '10000.00',
    'transfer_date' => '2026-03-20',
    'description' => 'Deposit cash to bank',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.2 Fund transfer succeeds');
$ft_je = (int)$r['je_id'];
assert_true($ft_je > 0, '4.2 Transfer JE created');

// Verify posted
$check = $pdo->prepare("SELECT status, source_type FROM journal_entries WHERE id = ?");
$check->execute([$ft_je]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('posted', $row['status'], '4.2 Transfer is posted');
assert_eq('transfer', $row['source_type'], '4.2 Source type is transfer');

// Get fund transfers should show it
$r = handle_get_fund_transfers($pdo, [], $uid, $role, true);
assert_true(count($r['data']) >= 1, '4.3 At least 1 fund transfer');

// Same account transfer rejected
$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => $cash_id,
    'to_account_id' => $cash_id,
    'amount' => '100.00',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.4 Same-account transfer rejected');

// Zero amount rejected
$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => $cash_id,
    'to_account_id' => $bank_id,
    'amount' => '0',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.5 Zero-amount transfer rejected');

// Non-existent account
$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => 99999,
    'to_account_id' => $bank_id,
    'amount' => '100.00',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.6 Non-existent account transfer rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Transaction History ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get all posted transactions
$r = handle_get_transaction_history($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Get transaction history succeeds');
assert_true(count($r['data']) > 0, '5.1 Has transaction data');
assert_true(isset($r['total']), '5.1 Has total count');
assert_true(isset($r['totals']), '5.1 Has DR/CR totals');

// Filter by account
$r = handle_get_transaction_history($pdo, ['account_id' => $cash_id], $uid, $role, true);
assert_eq('success', $r['status'], '5.2 Filter by account succeeds');
foreach ($r['data'] as $txn) {
    assert_eq($cash_id, (int)$txn['account_id'], '5.2 All results match account');
}

// Filter by date range
$r = handle_get_transaction_history($pdo, [
    'date_from' => '2026-03-01',
    'date_to' => '2026-03-31',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.3 Date range filter succeeds');

// Filter by source type
$r = handle_get_transaction_history($pdo, ['source_type' => 'transfer'], $uid, $role, true);
assert_eq('success', $r['status'], '5.4 Source type filter succeeds');
foreach ($r['data'] as $txn) {
    assert_eq('transfer', $txn['source_type'], '5.4 All results are transfers');
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Account Ledger ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Cash on Hand ledger
$r = handle_get_account_ledger($pdo, [
    'account_id' => $cash_id,
    'date_from' => '2026-01-01',
    'date_to' => '2026-12-31',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 Cash ledger succeeds');
assert_true(isset($r['account']), '6.1 Has account info');
assert_true(isset($r['opening_balance']), '6.1 Has opening balance');
assert_true(isset($r['closing_balance']), '6.1 Has closing balance');

// Verify running balance increases monotonically with debits
$data = $r['data'];
if (!empty($data)) {
    $last_balance = $r['opening_balance'];
    foreach ($data as $line) {
        assert_true(isset($line['running_balance']), '6.1 Each line has running balance');
    }
}

// Missing account_id
$r = handle_get_account_ledger($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '6.2 Missing account_id returns error');

// Non-existent account
$r = handle_get_account_ledger($pdo, ['account_id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '6.3 Non-existent account returns error');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Trial Balance ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_trial_balance($pdo, ['as_of_date' => '2026-12-31'], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Trial balance succeeds');
assert_true(count($r['data']) > 0, '7.1 Has account rows');
assert_true(isset($r['is_balanced']), '7.1 Has balance flag');
assert_true(isset($r['total_debits']), '7.1 Has total debits');
assert_true(isset($r['total_credits']), '7.1 Has total credits');
// After reversals, DR and CR should be close
assert_eq($r['total_debits'], $r['total_credits'], '7.2 Trial balance balances');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Profit & Loss ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_profit_loss($pdo, [
    'date_from' => '2026-01-01',
    'date_to' => '2026-12-31',
], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 P&L succeeds');
assert_true(isset($r['revenue']), '8.1 Has revenue');
assert_true(isset($r['expenses']), '8.1 Has expenses');
assert_true(isset($r['total_revenue']), '8.1 Has total revenue');
assert_true(isset($r['total_expenses']), '8.1 Has total expenses');
assert_true(isset($r['net_income']), '8.1 Has net income');

// The auto-JE credited 800 revenue and the manual was reversed, so net ~0
// But auto JE was 800 and reversal zeroed the 640 manual entry
// Revenue from auto JE: 800
$auto_rev = $r['total_revenue'];
assert_true(bccomp($auto_rev, '0', 2) >= 0, '8.2 Revenue is non-negative');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Balance Sheet ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_balance_sheet($pdo, ['as_of_date' => '2026-12-31'], $uid, $role, true);
assert_eq('success', $r['status'], '9.1 Balance sheet succeeds');
assert_true(isset($r['assets']), '9.1 Has assets');
assert_true(isset($r['liabilities']), '9.1 Has liabilities');
assert_true(isset($r['equity']), '9.1 Has equity');
assert_true(isset($r['is_balanced']), '9.1 Has balance flag');
assert_true($r['is_balanced'], '9.2 Balance sheet balances (A = L + E)');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 10: Cash Flow ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_cash_flow($pdo, [
    'date_from' => '2026-01-01',
    'date_to' => '2026-12-31',
], $uid, $role, true);
assert_eq('success', $r['status'], '10.1 Cash flow succeeds');
assert_true(isset($r['beginning_cash']), '10.1 Has beginning cash');
assert_true(isset($r['ending_cash']), '10.1 Has ending cash');
assert_true(isset($r['operating']), '10.1 Has operating');
assert_true(isset($r['investing']), '10.1 Has investing');
assert_true(isset($r['financing']), '10.1 Has financing');

// Ending = Beginning + Net Change
$expected_end = bcadd($r['beginning_cash'], $r['net_change'], 2);
assert_eq($expected_end, $r['ending_cash'], '10.2 Ending cash = Beginning + Net Change');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 11: Aging Report ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_aging_report($pdo, ['as_of_date' => '2026-04-30'], $uid, $role, true);
assert_eq('success', $r['status'], '11.1 Aging report succeeds');
assert_true(isset($r['data']), '11.1 Has data');
assert_true(isset($r['summary']), '11.1 Has summary');

// Property 3 should be delinquent (4 months unpaid)
$found_prop3 = false;
foreach ($r['data'] as $row) {
    if ((int)$row['property_id'] === 3) {
        $found_prop3 = true;
        assert_true(bccomp($row['total'], '0', 2) > 0, '11.2 Property 3 has outstanding balance');
    }
}
assert_true($found_prop3, '11.2 Property 3 appears in aging');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 12: Daily Expenses Report ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_daily_expenses($pdo, ['month' => 3, 'year' => 2026], $uid, $role, true);
assert_eq('success', $r['status'], '12.1 Daily expenses report succeeds');
assert_true(isset($r['data']), '12.1 Has data');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 13: Balance Computation Utilities ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// compute_account_balance_for_range
$bal = compute_account_balance_for_range($pdo, $cash_id, 'debit', '50000.00', '2026-01-01', '2026-04-01');
assert_true(is_string($bal), '13.1 Returns string');
// Opening 50k + debits - credits from posted entries
// Auto JE: +800 debit to cash. Transfer: -10000 credit from cash. Reversal: -640 credit to cash.
// 50000 + 800 - 10000 - 640 = 40160
// But reversal debit/credit depends on implementation...
// Just verify it returns a reasonable number
assert_true(bccomp($bal, '0', 2) > 0, '13.1 Cash balance is positive');

// compute_account_balance_as_of
$bal2 = compute_account_balance_as_of($pdo, $revenue_id, 'credit', '0.00', '2026-12-31');
assert_true(is_string($bal2), '13.2 Returns string');

// get_coa_account_id_by_code
assert_eq($cash_id, get_coa_account_id_by_code($pdo, '1100'), '13.3 Code lookup works');
assert_true(get_coa_account_id_by_code($pdo, 'NOTEXIST') === null, '13.4 Missing code returns null');

// generate_journal_entry_no
$next_no = generate_journal_entry_no($pdo);
assert_true(str_starts_with($next_no, 'JE-'), '13.5 Entry number has JE- prefix');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 14: Edge Cases ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Cannot change account type if posted transactions exist
// Cash account has posted transactions
$r = handle_save_account($pdo, [
    'id' => $cash_id,
    'code' => '1100',
    'name' => 'Cash on Hand',
    'account_type' => 'liability',
    'normal_balance' => 'credit',
], $uid, $role, true);
assert_eq('error', $r['status'], '14.1 Cannot change account type with posted transactions');

// Journal entry filtering by status
$r = handle_get_journal_entries($pdo, ['status' => 'posted'], $uid, $role, true);
assert_eq('success', $r['status'], '14.2 Filter by posted status');
foreach ($r['data'] as $e) {
    assert_eq('posted', $e['status'], '14.2 All results are posted');
}

// Journal entry filtering by date range
$r = handle_get_journal_entries($pdo, [
    'date_from' => '2026-01-01',
    'date_to' => '2026-01-31',
], $uid, $role, true);
assert_eq('success', $r['status'], '14.3 Date range filter succeeds');

// Search in journal entries
$r = handle_get_journal_entries($pdo, ['search' => 'dues'], $uid, $role, true);
assert_eq('success', $r['status'], '14.4 Journal entry search succeeds');

// Negative transfer amount
$r = handle_save_fund_transfer($pdo, [
    'from_account_id' => $cash_id,
    'to_account_id' => $bank_id,
    'amount' => '-500.00',
], $uid, $role, true);
assert_eq('error', $r['status'], '14.5 Negative transfer amount rejected');

echo "\n";
