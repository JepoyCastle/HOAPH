<?php
/**
 * Unit tests for app/php/modules/calculations.php
 *
 * Covers: build_arrears_ledger, compute_expected_arrear_statuses,
 *         generate_journal_entry_no, get_coa_account_id_by_code,
 *         create_auto_journal_entry, create_reversing_auto_journal_entry,
 *         compute_account_balance_for_range, compute_account_balance_as_of,
 *         get_membership_fee_details, calculate_outstanding_balance,
 *         sync_arrear_statuses, get_soa_data_for_property
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema: tables needed by calculations.php ──────────────────────────────
echo "=== CREATE: accounting tables ===\n";

$pdo->exec("CREATE TABLE IF NOT EXISTS chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    type ENUM('asset','liability','equity','revenue','expense') NOT NULL,
    normal_balance ENUM('debit','credit') NOT NULL,
    opening_balance DECIMAL(14,2) DEFAULT 0.00,
    is_active TINYINT(1) DEFAULT 1
) ENGINE=InnoDB");

$pdo->exec("CREATE TABLE IF NOT EXISTS journal_entries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    entry_no VARCHAR(50) NOT NULL,
    entry_date DATE NOT NULL,
    description TEXT,
    reference VARCHAR(100) DEFAULT NULL,
    entry_type VARCHAR(20) DEFAULT 'manual',
    source_type VARCHAR(50) DEFAULT NULL,
    source_id INT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'draft',
    posted_at DATETIME DEFAULT NULL,
    posted_by INT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    reversed_by_id INT DEFAULT NULL
) ENGINE=InnoDB");

$pdo->exec("CREATE TABLE IF NOT EXISTS journal_lines (
    id INT AUTO_INCREMENT PRIMARY KEY,
    journal_entry_id INT NOT NULL,
    account_id INT NOT NULL,
    debit DECIMAL(14,2) DEFAULT 0.00,
    credit DECIMAL(14,2) DEFAULT 0.00,
    description TEXT DEFAULT NULL
) ENGINE=InnoDB");

$pdo->exec("CREATE TABLE IF NOT EXISTS expense_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    coa_account_id INT DEFAULT NULL
) ENGINE=InnoDB");

// Patch properties
$prop_cols = [
    'lot_area'              => "DECIMAL(10,2) DEFAULT 0",
    'is_pasalo'             => "TINYINT(1) DEFAULT 0",
    'assumed_by_name'       => "VARCHAR(200) DEFAULT NULL",
    'has_payment_terms'     => "TINYINT(1) DEFAULT 0",
    'buyers_acceptance_date'=> "DATE DEFAULT NULL",
    'membership_fee_paid'   => "TINYINT(1) DEFAULT 0",
    'consolidated_with_id'  => "INT DEFAULT NULL",
    'model'                 => "VARCHAR(100) DEFAULT NULL",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}"); }
}

// Patch payments
$pay_cols = ['journal_entry_id' => "INT DEFAULT NULL"];
foreach ($pay_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}"); }
}

// Patch expenses
$exp_cols = ['journal_entry_id' => "INT DEFAULT NULL", 'vendor' => "VARCHAR(200) DEFAULT NULL"];
foreach ($exp_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM expenses LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE expenses ADD COLUMN {$col} {$def}"); }
}

// Patch products_services
$ps_cols = ['code' => "VARCHAR(50) DEFAULT NULL", 'gl_account' => "VARCHAR(20) DEFAULT NULL", 'unit_amount' => "DECIMAL(12,2) DEFAULT 0"];
foreach ($ps_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM products_services LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE products_services ADD COLUMN {$col} {$def}"); }
}

// Seed COA accounts
$pdo->exec("INSERT INTO chart_of_accounts (code, name, type, normal_balance, opening_balance) VALUES
    ('1100', 'Cash on Hand', 'asset', 'debit', 0),
    ('1200', 'Cash in Bank', 'asset', 'debit', 0),
    ('2200', 'Bonds Payable', 'liability', 'credit', 0),
    ('4100', 'Monthly Dues Revenue', 'revenue', 'credit', 0),
    ('4200', 'Penalties Revenue', 'revenue', 'credit', 0),
    ('4300', 'Membership Fees Revenue', 'revenue', 'credit', 0),
    ('4500', 'Other Revenue', 'revenue', 'credit', 0),
    ('5100', 'Security Expense', 'expense', 'debit', 0),
    ('5900', 'Miscellaneous Expense', 'expense', 'debit', 0)");

// Seed membership product
$pdo->exec("INSERT INTO products_services (name, code, gl_account, unit_amount, category, is_active) VALUES
    ('Monthly Dues', 'MONTHLY_DUES', '4100', 500, 'dues', 1),
    ('Membership Fee', 'MEMBERSHIP_FEE', '4300', 4.00, 'membership', 1)");

// Set property lot_area
$pdo->exec("UPDATE properties SET lot_area = 100.00 WHERE id = 1");

// Seed settings for COA enabled
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('module_chart_of_accounts_enabled', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('soa_cutoff_day', '17') ON DUPLICATE KEY UPDATE setting_value = '17'");

// ── Stubs for helper functions used by calculations.php ────────────────────

if (!function_exists('get_active_membership_product')) {
    function get_active_membership_product(PDO $pdo): array {
        $stmt = $pdo->query("SELECT * FROM products_services WHERE code = 'MEMBERSHIP_FEE' LIMIT 1");
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: ['unit_amount' => '4.00'];
    }
}

if (!function_exists('get_property_by_id')) {
    function get_property_by_id(PDO $pdo, int $id): ?array {
        $stmt = $pdo->prepare("SELECT p.*, o.first_name AS owner_first_name, o.last_name AS owner_last_name,
            CONCAT(o.last_name, ', ', o.first_name) AS owner_name
            FROM properties p LEFT JOIN owners o ON p.owner_id = o.id WHERE p.id = ?");
        $stmt->execute([$id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }
}

if (!function_exists('get_property_payments')) {
    function get_property_payments(PDO $pdo, int $id): array {
        $stmt = $pdo->prepare("SELECT * FROM payments WHERE property_id = ? ORDER BY payment_date");
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('get_property_arrears')) {
    function get_property_arrears(PDO $pdo, int $id): array {
        $stmt = $pdo->prepare("SELECT * FROM arrears WHERE property_id = ? ORDER BY year, month");
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('get_total_arrears_charges')) {
    function get_total_arrears_charges(PDO $pdo, int $id): string {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = ? AND status NOT IN ('void','voided','cancelled','waived')");
        $stmt->execute([$id]);
        return (string)$stmt->fetchColumn();
    }
}

if (!function_exists('get_total_monthly_dues_payments')) {
    function get_total_monthly_dues_payments(PDO $pdo, int $id): string {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = ? AND payment_type IN ('monthly_dues','monthly dues')");
        $stmt->execute([$id]);
        return (string)$stmt->fetchColumn();
    }
}

if (!function_exists('get_arrears_for_period')) {
    function get_arrears_for_period(PDO $pdo, int $id, int $month, int $year): string {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = ? AND month = ? AND year = ? AND status NOT IN ('void','voided')");
        $stmt->execute([$id, $month, $year]);
        return (string)$stmt->fetchColumn();
    }
}

if (!function_exists('get_charges_before_date')) {
    function get_charges_before_date(PDO $pdo, int $id, string $date): string {
        return '0.00';
    }
}

if (!function_exists('get_payments_before_date')) {
    function get_payments_before_date(PDO $pdo, int $id, string $date): string {
        return '0.00';
    }
}

if (!function_exists('get_payments_between_dates')) {
    function get_payments_between_dates(PDO $pdo, int $id, string $from, string $to): string {
        return '0.00';
    }
}

// Load calculations.php via eval, renaming functions that conflict with bootstrap stubs
$calc_src = file_get_contents(__DIR__ . '/../app/php/modules/calculations.php');
$calc_src = preg_replace('/^<\?php/m', '', $calc_src, 1);
// Rename conflicting functions so we can test the real implementations
$renames = [
    'build_arrears_ledger'                  => 'real_build_arrears_ledger',
    'create_auto_journal_entry'             => 'real_create_auto_journal_entry',
    'create_reversing_auto_journal_entry'   => 'real_create_reversing_auto_journal_entry',
    'create_expense_journal_entry'          => 'real_create_expense_journal_entry',
    'create_payment_journal_entry'          => 'real_create_payment_journal_entry',
];
foreach ($renames as $old => $new) {
    // Rename function declarations
    $calc_src = str_replace("function {$old}(", "function {$new}(", $calc_src);
    // Rename internal calls to renamed functions
    $calc_src = preg_replace('/(?<![a-zA-Z_])' . preg_quote($old) . '\s*\(/', "{$new}(", $calc_src);
}
eval($calc_src);

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── build_arrears_ledger ───────────────────────────────────────────────────
echo "--- build_arrears_ledger ---\n";

$arrears = [
    ['id' => 1, 'type' => 'dues', 'month' => 1, 'year' => 2025, 'amount' => '500.00', 'status' => 'unpaid', 'notes' => null],
    ['id' => 2, 'type' => 'dues', 'month' => 2, 'year' => 2025, 'amount' => '500.00', 'status' => 'unpaid', 'notes' => null],
    ['id' => 3, 'type' => 'dues', 'month' => 3, 'year' => 2025, 'amount' => '500.00', 'status' => 'unpaid', 'notes' => null],
];
$payments = [
    ['amount' => '800.00', 'payment_type' => 'monthly_dues', 'payment_date' => '2025-01-15'],
];

$r = real_build_arrears_ledger($arrears, $payments);
assert_eq('paid', $r['ledger'][0]['status'], 'ledger: Jan paid');
assert_eq('partial', $r['ledger'][1]['status'], 'ledger: Feb partial');
assert_eq('200.00', $r['ledger'][1]['remaining_balance'], 'ledger: Feb remaining');
assert_eq('unpaid', $r['ledger'][2]['status'], 'ledger: Mar unpaid');
assert_eq('700.00', $r['total_due'], 'ledger: total_due');
assert_eq('0.00', $r['advance_credit'], 'ledger: no advance');

// Overpayment → advance credit
$payments2 = [
    ['amount' => '2000.00', 'payment_type' => 'monthly_dues', 'payment_date' => '2025-01-01'],
];
$r2 = real_build_arrears_ledger($arrears, $payments2);
assert_eq('0.00', $r2['total_due'], 'ledger: overpay total 0');
assert_eq('500.00', $r2['advance_credit'], 'ledger: advance credit');

// Voided arrears filtered out
$arrears_voided = array_merge($arrears, [
    ['id' => 4, 'type' => 'dues', 'month' => 4, 'year' => 2025, 'amount' => '500.00', 'status' => 'voided', 'notes' => null],
]);
$r3 = real_build_arrears_ledger($arrears_voided, []);
assert_eq(3, count($r3['ledger']), 'ledger: voided filtered');

// Non-dues payments ignored
$mixed_payments = [
    ['amount' => '1000.00', 'payment_type' => 'membership_fee', 'payment_date' => '2025-01-01'],
];
$r4 = real_build_arrears_ledger($arrears, $mixed_payments);
assert_eq('1500.00', $r4['total_due'], 'ledger: non-dues ignored');

// Empty
$r5 = real_build_arrears_ledger([], []);
assert_eq(0, count($r5['ledger']), 'ledger: empty');
assert_eq('0.00', $r5['total_due'], 'ledger: empty total');

// Penalty type label
$pen_arrears = [
    ['id' => 10, 'type' => 'penalty', 'month' => 6, 'year' => 2025, 'amount' => '100.00', 'status' => 'unpaid', 'notes' => null],
];
$r6 = real_build_arrears_ledger($pen_arrears, []);
assert_contains('Late Penalty', $r6['ledger'][0]['period_label'], 'ledger: penalty label');

// ── compute_expected_arrear_statuses ───────────────────────────────────────
echo "--- compute_expected_arrear_statuses ---\n";
// compute_expected_arrear_statuses calls build_arrears_ledger internally
// but through eval rename it calls real_build_arrears_ledger
$map = compute_expected_arrear_statuses($arrears, $payments);
assert_eq('paid', $map[1], 'statuses: id1 paid');
assert_eq('partial', $map[2], 'statuses: id2 partial');
assert_eq('unpaid', $map[3], 'statuses: id3 unpaid');

// ── generate_journal_entry_no ──────────────────────────────────────────────
echo "--- generate_journal_entry_no ---\n";
$je_no = generate_journal_entry_no($pdo);
$year = date('Y');
assert_contains("JE-{$year}-", $je_no, 'je_no: prefix');
assert_eq("JE-{$year}-0001", $je_no, 'je_no: first');

// ── get_coa_account_id_by_code ─────────────────────────────────────────────
echo "--- get_coa_account_id_by_code ---\n";
$cash_id = get_coa_account_id_by_code($pdo, '1100');
assert_true($cash_id !== null, 'coa: 1100 found');
$none = get_coa_account_id_by_code($pdo, '9999');
assert_true($none === null, 'coa: 9999 not found');

// ── create_auto_journal_entry ──────────────────────────────────────────────
echo "--- create_auto_journal_entry ---\n";
$cash_acct = get_coa_account_id_by_code($pdo, '1100');
$rev_acct  = get_coa_account_id_by_code($pdo, '4100');

$je_id = real_create_auto_journal_entry($pdo, 'payment', 1, '2025-01-15', 'Test payment', 'OR-001', [
    ['account_id' => $cash_acct, 'debit' => '500.00', 'credit' => '0.00'],
    ['account_id' => $rev_acct,  'debit' => '0.00',   'credit' => '500.00'],
], 1);
assert_true($je_id !== null && $je_id > 0, 'auto-je: created');

// Unbalanced entry rejected
$bad_je = real_create_auto_journal_entry($pdo, 'payment', 2, '2025-01-15', 'Bad', null, [
    ['account_id' => $cash_acct, 'debit' => '500.00', 'credit' => '0.00'],
    ['account_id' => $rev_acct,  'debit' => '0.00',   'credit' => '100.00'],
], 1);
assert_true($bad_je === null, 'auto-je: unbalanced rejected');

// Missing account_id rejected
$bad_je2 = real_create_auto_journal_entry($pdo, 'payment', 3, '2025-01-15', 'Bad2', null, [
    ['account_id' => null, 'debit' => '100.00', 'credit' => '0.00'],
    ['account_id' => $rev_acct, 'debit' => '0.00', 'credit' => '100.00'],
], 1);
assert_true($bad_je2 === null, 'auto-je: null acct rejected');

// Zero amount rejected
$bad_je3 = real_create_auto_journal_entry($pdo, 'payment', 4, '2025-01-15', 'Zero', null, [
    ['account_id' => $cash_acct, 'debit' => '0.00', 'credit' => '0.00'],
    ['account_id' => $rev_acct,  'debit' => '0.00', 'credit' => '0.00'],
], 1);
assert_true($bad_je3 === null, 'auto-je: zero rejected');

// ── create_reversing_auto_journal_entry ────────────────────────────────────
echo "--- create_reversing_auto_journal_entry ---\n";
$rev_je_id = real_create_reversing_auto_journal_entry($pdo, $je_id, 1);
assert_true($rev_je_id !== null && $rev_je_id > 0, 'rev-je: created');

// Original marked as reversed
$orig = $pdo->prepare("SELECT status, reversed_by_id FROM journal_entries WHERE id = ?");
$orig->execute([$je_id]);
$orig_row = $orig->fetch(PDO::FETCH_ASSOC);
assert_eq('reversed', $orig_row['status'], 'rev-je: original reversed');
assert_eq($rev_je_id, (int)$orig_row['reversed_by_id'], 'rev-je: linked');

// Cannot reverse already-reversed
$rev2 = real_create_reversing_auto_journal_entry($pdo, $je_id, 1);
assert_true($rev2 === null, 'rev-je: double reverse blocked');

// Invalid ID
$rev3 = real_create_reversing_auto_journal_entry($pdo, 0, 1);
assert_true($rev3 === null, 'rev-je: zero id null');

// ── compute_account_balance ────────────────────────────────────────────────
echo "--- compute_account_balance ---\n";

// Create a fresh posted JE for balance testing
$je2 = real_create_auto_journal_entry($pdo, 'test', 100, '2025-06-01', 'Balance test', null, [
    ['account_id' => $cash_acct, 'debit' => '1000.00', 'credit' => '0.00'],
    ['account_id' => $rev_acct,  'debit' => '0.00',    'credit' => '1000.00'],
], 1);
assert_true($je2 > 0, 'bal: je created');

$bal = compute_account_balance_for_range($pdo, $cash_acct, 'debit', '0.00', '2025-01-01', '2025-12-31');
// Should include the 1000 debit (the reversed one shouldn't count since it's reversed status)
assert_true(bccomp($bal, '0.00', 2) > 0, 'bal: cash positive');

$bal_asof = compute_account_balance_as_of($pdo, $cash_acct, 'debit', '0.00', '2025-06-30');
assert_true(bccomp($bal_asof, '0.00', 2) > 0, 'bal: as_of positive');

// ── get_membership_fee_details ─────────────────────────────────────────────
echo "--- get_membership_fee_details ---\n";
$prop = ['id' => 1, 'lot_area' => '100.00'];
$mf = get_membership_fee_details($pdo, $prop);
assert_eq('400.00', $mf['required'], 'memfee: required 100*4');
assert_eq('400.00', $mf['balance'], 'memfee: balance = required (no payments)');

// Add a membership fee payment
// Patch payments.status if missing
$chk = $pdo->query("SHOW COLUMNS FROM payments LIKE 'status'")->fetchAll();
if (empty($chk)) { $pdo->exec("ALTER TABLE payments ADD COLUMN status VARCHAR(20) DEFAULT 'confirmed'"); }
$pdo->exec("INSERT INTO payments (property_id, amount, payment_type, payment_date, status) VALUES (1, 200, 'membership_fee', '2025-03-01', 'confirmed')");
$mf2 = get_membership_fee_details($pdo, $prop);
assert_eq('200.00', $mf2['balance'], 'memfee: partial balance');
assert_contains('already paid', $mf2['description'], 'memfee: partial desc');

// ── calculate_outstanding_balance ──────────────────────────────────────────
echo "--- calculate_outstanding_balance ---\n";
$ob = calculate_outstanding_balance($pdo, 1);
// This is arrears charges minus monthly_dues payments — just ensure it returns a string
assert_true(is_string($ob), 'outstanding: is string');

// ── sync_arrear_statuses ───────────────────────────────────────────────────
echo "--- sync_arrear_statuses ---\n";
// Clear existing arrears and add fresh ones for property 2
$pdo->exec("DELETE FROM arrears WHERE property_id = 2");
// Patch arrears.label if missing
$chk = $pdo->query("SHOW COLUMNS FROM arrears LIKE 'label'")->fetchAll();
if (empty($chk)) { $pdo->exec("ALTER TABLE arrears ADD COLUMN label VARCHAR(100) DEFAULT NULL"); }
$pdo->exec("INSERT INTO arrears (property_id, month, year, amount, status, label) VALUES (2, 1, 2025, 500, 'unpaid', 'Jan'), (2, 2, 2025, 500, 'unpaid', 'Feb')");
$pdo->exec("INSERT INTO payments (property_id, amount, payment_type, payment_date) VALUES (2, 500, 'monthly_dues', '2025-01-15')");

$sync = sync_arrear_statuses($pdo, 2);
assert_true($sync['updated'] >= 1, 'sync: updated at least 1');

// Invalid prop
$sync2 = sync_arrear_statuses($pdo, 0);
assert_eq(0, $sync2['updated'], 'sync: invalid prop 0');

// ── get_soa_data_for_property ──────────────────────────────────────────────
echo "--- get_soa_data_for_property ---\n";
$soa = get_soa_data_for_property($pdo, 1);
assert_true($soa !== null, 'soa: prop 1 exists');
assert_true(isset($soa['property']), 'soa: has property');
assert_true(isset($soa['total_due']), 'soa: has total_due');
assert_true(isset($soa['period_covered']), 'soa: has period');

$soa_bad = get_soa_data_for_property($pdo, 9999);
assert_true($soa_bad === null, 'soa: nonexistent null');

print_results();
