<?php
declare(strict_types=1);

/**
 * Shared test bootstrap for all module test suites.
 *
 * Creates a dedicated test database with full schema, seeds reference data,
 * and provides assertion helpers + DB reset functions.
 *
 * Usage from a test file:
 *   require_once __DIR__ . '/test_bootstrap.php';
 *   // $pdo is ready, all tables exist, seed data loaded
 */

error_reporting(E_ALL);
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (str_contains($errstr, 'http_response_code()') || str_contains($errstr, 'headers already sent')) {
        return true;
    }
    if (str_contains($errstr, 'session_regenerate_id()') || str_contains($errstr, 'Cannot regenerate')) {
        return true;
    }
    if (str_contains($errstr, 'setcookie()')) {
        return true;
    }
    throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '0');
    ini_set('session.cache_limiter', '');
    session_start();
}

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// ── Test Harness ─────────────────────────────────────────────────────────────

$tests_run    = 0;
$tests_passed = 0;
$tests_failed = 0;
$failures     = [];

function assert_eq(mixed $expected, mixed $actual, string $label): void {
    global $tests_run, $tests_passed, $tests_failed, $failures;
    $tests_run++;
    if ($expected === $actual) {
        $tests_passed++;
        echo "  ✓ $label\n";
    } else {
        $tests_failed++;
        $msg = "  ✗ $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true);
        echo "$msg\n";
        $failures[] = $msg;
    }
}

function assert_true(mixed $value, string $label): void {
    assert_eq(true, (bool)$value, $label);
}

function assert_false(mixed $value, string $label): void {
    assert_eq(false, (bool)$value, $label);
}

function assert_contains(string $needle, string $haystack, string $label): void {
    global $tests_run, $tests_passed, $tests_failed, $failures;
    $tests_run++;
    if (str_contains($haystack, $needle)) {
        $tests_passed++;
        echo "  ✓ $label\n";
    } else {
        $tests_failed++;
        $msg = "  ✗ $label — expected to find '$needle' in '$haystack'";
        echo "$msg\n";
        $failures[] = $msg;
    }
}

function assert_gt(int|float $threshold, int|float $actual, string $label): void {
    global $tests_run, $tests_passed, $tests_failed, $failures;
    $tests_run++;
    if ($actual > $threshold) {
        $tests_passed++;
        echo "  ✓ $label\n";
    } else {
        $tests_failed++;
        $msg = "  ✗ $label — expected > $threshold, got $actual";
        echo "$msg\n";
        $failures[] = $msg;
    }
}

function assert_count(int $expected, array $arr, string $label): void {
    assert_eq($expected, count($arr), $label);
}

function print_results(): void {
    global $tests_run, $tests_passed, $tests_failed, $failures;
    echo "\n══════════════════════════════════════════════════\n";
    echo "Results: {$tests_passed}/{$tests_run} passed";
    if ($tests_failed > 0) {
        echo " ({$tests_failed} FAILED)";
    }
    echo "\n";
    if (!empty($failures)) {
        echo "\nFailures:\n";
        foreach ($failures as $f) {
            echo "  $f\n";
        }
    }
    echo "══════════════════════════════════════════════════\n";
}

// ── Database Setup ───────────────────────────────────────────────────────────

$saas_config = '/etc/hoaph-saas/config.php';
if (file_exists($saas_config)) {
    $cfg = require $saas_config;
    $db_host = $cfg['db_host'] ?? '127.0.0.1';
    $db_user = $cfg['db_user'] ?? 'root';
    $db_pass = $cfg['db_pass'] ?? '';
} else {
    $db_host = '127.0.0.1';
    $db_user = 'root';
    $db_pass = '';
}

$test_db = 'hoaph_module_test_db';

echo "=== SETUP: Creating test database {$test_db} ===\n";

$admin_pdo = new PDO("mysql:host={$db_host}", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$admin_pdo->exec("DROP DATABASE IF EXISTS `{$test_db}`");
$admin_pdo->exec("CREATE DATABASE `{$test_db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$pdo = new PDO("mysql:host={$db_host};dbname={$test_db}", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);

// ── Schema ───────────────────────────────────────────────────────────────────

$schema = <<<'SQL'

CREATE TABLE settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) NOT NULL UNIQUE,
    setting_value TEXT,
    sync_status VARCHAR(20) DEFAULT NULL,
    last_synced_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    action VARCHAR(100),
    details TEXT,
    ip_address VARCHAR(45),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_al_user_action (user_id, action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE property_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    event_type VARCHAR(50) NOT NULL,
    amount DECIMAL(12,2) DEFAULT NULL,
    details TEXT,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pe_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lookup_values (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category VARCHAR(100) NOT NULL,
    `value` VARCHAR(255) NOT NULL,
    label VARCHAR(255),
    sort_order INT DEFAULT 0,
    is_default TINYINT(1) DEFAULT 0,
    is_active TINYINT(1) DEFAULT 1,
    INDEX idx_lv_cat (category, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE owners (
    id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(100),
    last_name VARCHAR(100),
    email VARCHAR(200),
    phone VARCHAR(50),
    sync_status TINYINT DEFAULT 0,
    last_synced_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE properties (
    id INT AUTO_INCREMENT PRIMARY KEY,
    block INT NOT NULL,
    lot INT NOT NULL,
    owner_id INT DEFAULT NULL,
    lot_area DECIMAL(10,2) DEFAULT NULL,
    floor_area DECIMAL(10,2) DEFAULT NULL,
    model VARCHAR(100) DEFAULT NULL,
    status VARCHAR(50) DEFAULT 'active',
    monthly_due DECIMAL(12,2) DEFAULT 0,
    advance_months INT DEFAULT 0,
    pasalo TINYINT(1) DEFAULT 0,
    moved_in TINYINT(1) DEFAULT 0,
    developer TINYINT(1) DEFAULT 0,
    membership_status VARCHAR(50) DEFAULT 'non_member',
    outstanding_balance DECIMAL(12,2) DEFAULT 0,
    consolidated_with_id INT DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    sync_status TINYINT DEFAULT 0,
    last_synced_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY idx_block_lot (block, lot),
    INDEX idx_prop_owner (owner_id),
    INDEX idx_prop_consol (consolidated_with_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    payment_date DATE NOT NULL,
    or_number VARCHAR(50) DEFAULT NULL,
    receipt_type VARCHAR(20) DEFAULT 'OR',
    payment_type VARCHAR(50) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    payment_method VARCHAR(50) DEFAULT 'cash',
    reference_number VARCHAR(100) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    covers_month INT DEFAULT NULL,
    covers_year INT DEFAULT NULL,
    period_covered VARCHAR(100) DEFAULT NULL,
    processed_by_user_id INT DEFAULT NULL,
    cashier_id INT DEFAULT NULL,
    updated_by_user_id INT DEFAULT NULL,
    is_reconciled TINYINT(1) DEFAULT 0,
    reconciled_at DATETIME DEFAULT NULL,
    reconciled_by INT DEFAULT NULL,
    bond_type_id INT DEFAULT NULL,
    refund_status VARCHAR(20) DEFAULT NULL,
    refunded_amount DECIMAL(12,2) DEFAULT NULL,
    sync_status TINYINT DEFAULT 0,
    last_synced_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_pay_prop (property_id),
    INDEX idx_pay_type (payment_type),
    INDEX idx_pay_date (payment_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_terms (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    advance_months INT DEFAULT 0,
    discount_rate DECIMAL(5,2) DEFAULT 0,
    effective_date DATE DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pt_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE arrears (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    month INT NOT NULL,
    year INT NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) DEFAULT 'unpaid',
    voided_reason TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_arr_prop (property_id),
    INDEX idx_arr_status (status),
    UNIQUE KEY idx_arr_unique (property_id, month, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_proofs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    homeowner_account_id INT DEFAULT NULL,
    payment_type VARCHAR(50) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    reference_number VARCHAR(100) DEFAULT NULL,
    proof_image VARCHAR(500) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'pending',
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_pp_prop (property_id),
    INDEX idx_pp_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE homeowner_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    owner_id INT DEFAULT NULL,
    username VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ha_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    first_name VARCHAR(100),
    last_name VARCHAR(100),
    email VARCHAR(200),
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(50) DEFAULT 'viewer',
    is_active TINYINT(1) DEFAULT 1,
    otp_enabled TINYINT(1) DEFAULT 0,
    otp_secret VARCHAR(255) DEFAULT NULL,
    failed_logins INT DEFAULT 0,
    locked_until DATETIME DEFAULT NULL,
    last_login DATETIME DEFAULT NULL,
    avatar VARCHAR(500) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    expense_date DATE NOT NULL,
    category VARCHAR(100) DEFAULT NULL,
    description TEXT,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    receipt_no VARCHAR(100) DEFAULT NULL,
    vendor VARCHAR(200) DEFAULT NULL,
    approved_by INT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'active',
    created_by INT DEFAULT NULL,
    sync_status TINYINT DEFAULT 0,
    last_synced_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_exp_date (expense_date),
    INDEX idx_exp_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE budget (
    id INT AUTO_INCREMENT PRIMARY KEY,
    fiscal_year INT NOT NULL,
    category VARCHAR(100) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    description TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY idx_budget_year_cat (fiscal_year, category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_number VARCHAR(50) NOT NULL UNIQUE,
    property_id INT NOT NULL,
    issue_date DATE NOT NULL,
    due_date DATE NOT NULL,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    amount_paid DECIMAL(12,2) DEFAULT 0,
    status VARCHAR(20) DEFAULT 'draft',
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_inv_prop (property_id),
    INDEX idx_inv_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoice_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NOT NULL,
    description VARCHAR(255) NOT NULL,
    quantity DECIMAL(10,2) DEFAULT 1,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    INDEX idx_ii_inv (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoice_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NOT NULL,
    payment_id INT NOT NULL,
    amount_applied DECIMAL(12,2) NOT NULL DEFAULT 0,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    applied_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY idx_ip_inv_pay (invoice_id, payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE concerns (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ticket_number VARCHAR(20) DEFAULT NULL UNIQUE,
    property_id INT DEFAULT NULL,
    owner_id INT DEFAULT NULL,
    category VARCHAR(100) DEFAULT NULL,
    subject VARCHAR(255) NOT NULL,
    description TEXT,
    priority VARCHAR(20) DEFAULT 'medium',
    status VARCHAR(20) DEFAULT 'open',
    assigned_to INT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    resolved_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_con_status (status),
    INDEX idx_con_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE concern_comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    concern_id INT NOT NULL,
    user_id INT DEFAULT NULL,
    comment TEXT NOT NULL,
    is_internal TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cc_concern (concern_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE violations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    owner_id INT DEFAULT NULL,
    violation_type VARCHAR(100) NOT NULL,
    description TEXT,
    date_reported DATE DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'pending',
    fine_amount DECIMAL(12,2) DEFAULT 0,
    resolved_date DATE DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_vio_prop (property_id),
    INDEX idx_vio_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fines (
    id INT AUTO_INCREMENT PRIMARY KEY,
    violation_id INT DEFAULT NULL,
    property_id INT NOT NULL,
    owner_id INT DEFAULT NULL,
    fine_type VARCHAR(100) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) DEFAULT 'unpaid',
    issued_date DATE DEFAULT NULL,
    due_date DATE DEFAULT NULL,
    paid_date DATE DEFAULT NULL,
    waived_by INT DEFAULT NULL,
    waived_date DATE DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_fin_prop (property_id),
    INDEX idx_issued_date (issued_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bookings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    facility VARCHAR(100) NOT NULL,
    booked_by_owner_id INT DEFAULT NULL,
    property_id INT DEFAULT NULL,
    booking_date DATE NOT NULL,
    start_time TIME DEFAULT NULL,
    end_time TIME DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'pending',
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_bk_date (booking_date),
    INDEX idx_bk_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(200) NOT NULL,
    category VARCHAR(100) DEFAULT NULL,
    quantity INT DEFAULT 0,
    available_quantity INT DEFAULT 0,
    unit VARCHAR(50) DEFAULT 'pcs',
    location VARCHAR(200) DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'available',
    rental_rate DECIMAL(12,2) DEFAULT 0,
    notes TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE equipment_rentals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    inventory_id INT NOT NULL,
    owner_id INT DEFAULT NULL,
    property_id INT DEFAULT NULL,
    quantity INT DEFAULT 1,
    rental_date DATE NOT NULL,
    return_date DATE DEFAULT NULL,
    actual_return_date DATE DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'rented',
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_er_inv (inventory_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE maintenance_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT DEFAULT NULL,
    owner_id INT DEFAULT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT,
    category VARCHAR(100) DEFAULT NULL,
    priority VARCHAR(20) DEFAULT 'medium',
    status VARCHAR(20) DEFAULT 'pending',
    assigned_to INT DEFAULT NULL,
    assigned_to_user_id INT DEFAULT NULL,
    estimated_cost DECIMAL(12,2) DEFAULT NULL,
    actual_cost DECIMAL(12,2) DEFAULT NULL,
    scheduled_date DATE DEFAULT NULL,
    completed_date DATE DEFAULT NULL,
    actual_completion_date DATE DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_mr_status (status),
    INDEX idx_mr_assignee (assigned_to_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    content TEXT,
    category VARCHAR(100) DEFAULT NULL,
    priority VARCHAR(20) DEFAULT 'normal',
    is_published TINYINT(1) DEFAULT 1,
    published_at DATETIME DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    event_date DATE NOT NULL,
    start_time TIME DEFAULT NULL,
    end_time TIME DEFAULT NULL,
    location VARCHAR(200) DEFAULT NULL,
    category VARCHAR(100) DEFAULT NULL,
    max_attendees INT DEFAULT NULL,
    is_published TINYINT(1) DEFAULT 1,
    requires_rsvp TINYINT(1) DEFAULT 0,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ev_date (event_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE event_rsvps (
    id INT AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL,
    owner_id INT DEFAULT NULL,
    name VARCHAR(200) DEFAULT NULL,
    email VARCHAR(200) DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'attending',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY idx_er_event_owner (event_id, owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    description TEXT DEFAULT NULL,
    file_path VARCHAR(500) NOT NULL,
    file_type VARCHAR(50) DEFAULT NULL,
    file_size INT DEFAULT NULL,
    category VARCHAR(100) DEFAULT NULL,
    uploaded_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE car_stickers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    owner_id INT DEFAULT NULL,
    vehicle_type VARCHAR(50) DEFAULT NULL,
    plate_number VARCHAR(50) DEFAULT NULL,
    sticker_number VARCHAR(50) DEFAULT NULL,
    color VARCHAR(50) DEFAULT NULL,
    brand VARCHAR(100) DEFAULT NULL,
    model VARCHAR(100) DEFAULT NULL,
    year INT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'active',
    issued_date DATE DEFAULT NULL,
    expiry_date DATE DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cs_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bond_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    category VARCHAR(50) DEFAULT 'construction',
    description TEXT DEFAULT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE refunds (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    property_id INT NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    reason TEXT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'pending',
    approved_by INT DEFAULT NULL,
    approved_at DATETIME DEFAULT NULL,
    processed_by INT DEFAULT NULL,
    processed_at DATETIME DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ref_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE collection_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    method VARCHAR(50) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    attempt_date DATE DEFAULT NULL,
    result VARCHAR(50) DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cl_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE property_transfers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    from_owner_id INT DEFAULT NULL,
    to_owner_id INT NOT NULL,
    transfer_date DATE NOT NULL,
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pt_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE property_tenants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    tenant_name VARCHAR(200) NOT NULL,
    contact_number VARCHAR(50) DEFAULT NULL,
    email VARCHAR(200) DEFAULT NULL,
    move_in_date DATE DEFAULT NULL,
    move_out_date DATE DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'active',
    notes TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ptenant_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tenant_records (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    name VARCHAR(200) NOT NULL,
    contact VARCHAR(100) DEFAULT NULL,
    start_date DATE DEFAULT NULL,
    end_date DATE DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'active',
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tr_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE communications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    thread_id VARCHAR(100) DEFAULT NULL,
    direction VARCHAR(10) DEFAULT 'inbound',
    from_email VARCHAR(200) DEFAULT NULL,
    to_email VARCHAR(200) DEFAULT NULL,
    subject VARCHAR(255) DEFAULT NULL,
    body TEXT,
    property_id INT DEFAULT NULL,
    owner_id INT DEFAULT NULL,
    is_read TINYINT(1) DEFAULT 0,
    replied_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_comm_thread (thread_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products_services (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    description TEXT DEFAULT NULL,
    category VARCHAR(100) DEFAULT NULL,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
    unit VARCHAR(50) DEFAULT 'pcs',
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE discount_rules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    discount_type VARCHAR(20) DEFAULT 'percentage',
    discount_value DECIMAL(12,2) NOT NULL DEFAULT 0,
    applies_to VARCHAR(50) DEFAULT 'monthly_dues',
    conditions TEXT DEFAULT NULL,
    valid_from DATE DEFAULT NULL,
    valid_until DATE DEFAULT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE discount_applications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    discount_rule_id INT NOT NULL,
    property_id INT NOT NULL,
    payment_id INT DEFAULT NULL,
    applied_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_da_rule (discount_rule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    level VARCHAR(20) DEFAULT 'info',
    source VARCHAR(100) DEFAULT NULL,
    message TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cron_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    job_name VARCHAR(100),
    status VARCHAR(20) DEFAULT 'success',
    message TEXT DEFAULT NULL,
    run_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cron_job (job_name, run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE overdue_flags (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    months_overdue INT DEFAULT 0,
    flagged_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_of_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE overdue_reminders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    method VARCHAR(50) DEFAULT 'email',
    details TEXT DEFAULT NULL,
    INDEX idx_or_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_vehicle_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    plate_number VARCHAR(50),
    vehicle_type VARCHAR(50),
    direction VARCHAR(10) DEFAULT 'in',
    guard_id INT DEFAULT NULL,
    property_id INT DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    logged_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gvl_plate (plate_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_visitors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    visitor_name VARCHAR(200),
    purpose VARCHAR(200) DEFAULT NULL,
    visiting_property_id INT DEFAULT NULL,
    guard_id INT DEFAULT NULL,
    time_in DATETIME DEFAULT CURRENT_TIMESTAMP,
    time_out DATETIME DEFAULT NULL,
    plate_number VARCHAR(50) DEFAULT NULL,
    id_type VARCHAR(50) DEFAULT NULL,
    id_number VARCHAR(100) DEFAULT NULL,
    INDEX idx_gv_prop (visiting_property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_incidents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    incident_type VARCHAR(100),
    description TEXT,
    severity VARCHAR(20) DEFAULT 'low',
    guard_id INT DEFAULT NULL,
    property_id INT DEFAULT NULL,
    reported_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gi_guard (guard_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_delinquent_warnings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    guard_id INT DEFAULT NULL,
    warning_type VARCHAR(50) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gdw_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_shift_notes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    guard_id INT NOT NULL,
    shift_date DATE NOT NULL,
    notes TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gsn_guard (guard_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_watchlist (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200),
    description TEXT DEFAULT NULL,
    plate_number VARCHAR(50) DEFAULT NULL,
    is_active TINYINT(1) DEFAULT 1,
    added_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    from_guard_id INT DEFAULT NULL,
    to_guard_id INT DEFAULT NULL,
    message TEXT,
    is_read TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gm_to (to_guard_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lot_annotations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    lot_id INT DEFAULT NULL,
    block INT DEFAULT NULL,
    lot INT DEFAULT NULL,
    annotation_type VARCHAR(50) DEFAULT NULL,
    label VARCHAR(200) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    is_deleted TINYINT(1) DEFAULT 0,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delinquency_snapshots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    snapshot_date DATE NOT NULL,
    property_id INT NOT NULL,
    block INT DEFAULT NULL,
    lot INT DEFAULT NULL,
    owner_name VARCHAR(200) DEFAULT NULL,
    unpaid_months INT DEFAULT 0,
    outstanding_balance DECIMAL(12,2) DEFAULT 0,
    standing VARCHAR(20) DEFAULT 'delinquent',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ds_date (snapshot_date),
    INDEX idx_ds_prop (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SQL;

// Execute schema statements one at a time
foreach (array_filter(explode(';', $schema), 'trim') as $stmt_sql) {
    $trimmed = trim($stmt_sql);
    if ($trimmed !== '') {
        $pdo->exec($trimmed);
    }
}

echo "  Schema created (" . count(array_filter(explode(';', $schema), 'trim')) . " statements).\n";

// ── Seed Data ────────────────────────────────────────────────────────────────

// Settings
$defaults = [
    'company_name'         => 'Test HOA Community',
    'website_title'        => 'Test HOA Community',
    'hoa_contact_email'    => 'admin@testhoa.com',
    'hoa_contact_phone'    => '(02) 555-0001',
    'dues_billing_mode'    => 'per_sqm',
    'pesos_per_sqm'        => '8.00',
    'flat_rate_amount'     => '0.00',
    'soa_cutoff_day'       => '15',
    'penalty_enabled'      => '0',
    'penalty_rate'         => '2.00',
    'penalty_grace_days'   => '30',
    'enable_collection_tracking' => '1',
    'module_properties_enabled'  => '1',
    'module_bookings_enabled'    => '1',
    'module_violations_enabled'  => '1',
    'module_concerns_enabled'    => '1',
    'module_invoices_enabled'    => '1',
    'module_announcements_enabled' => '1',
    'setup_wizard_completed'     => '1',
];
$stmt = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)");
foreach ($defaults as $k => $v) {
    $stmt->execute([$k, $v]);
}

// Users
$pdo->exec("INSERT INTO users (id, username, first_name, last_name, email, password_hash, role)
    VALUES
    (1, 'admin', 'System', 'Admin', 'admin@testhoa.com', '" . password_hash('Test123!', PASSWORD_DEFAULT) . "', 'superadmin'),
    (2, 'treasurer1', 'Maria', 'Santos', 'maria@testhoa.com', '" . password_hash('Test123!', PASSWORD_DEFAULT) . "', 'treasurer'),
    (3, 'viewer1', 'Juan', 'Cruz', 'juan@testhoa.com', '" . password_hash('Test123!', PASSWORD_DEFAULT) . "', 'viewer')
");

// Owners
$pdo->exec("INSERT INTO owners (id, first_name, last_name, email, phone) VALUES
    (1, 'JOHN', 'DOE', 'john@test.com', '09171234567'),
    (2, 'JANE', 'SMITH', 'jane@test.com', '09179876543'),
    (3, 'PEDRO', 'REYES', 'pedro@test.com', '09173456789'),
    (4, 'MARIA', 'GARCIA', NULL, NULL)
");

// Properties
$pdo->exec("INSERT INTO properties (id, block, lot, owner_id, lot_area, floor_area, model, status, monthly_due, moved_in) VALUES
    (1, 1, 1, 1, 80.00, 60.00, 'Aria', 'active', 640.00, 1),
    (2, 1, 2, 2, 100.00, 75.00, 'Bella', 'active', 800.00, 1),
    (3, 2, 1, 3, 120.00, 90.00, 'Carina', 'active', 960.00, 0),
    (4, 2, 2, 4, 80.00, 60.00, 'Aria', 'active', 640.00, 0),
    (5, 3, 1, NULL, 80.00, 60.00, 'Aria', 'vacant', 640.00, 0)
");

// Payments
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id) VALUES
    (1, 1, '2026-01-15', 'OR-0001', 'OR', 'monthly_dues', 640.00, 'cash', 1, 2026, 2),
    (2, 1, '2026-02-14', 'OR-0002', 'OR', 'monthly_dues', 640.00, 'cash', 2, 2026, 2),
    (3, 2, '2026-01-20', 'OR-0003', 'OR', 'monthly_dues', 800.00, 'gcash', 1, 2026, 2),
    (4, 1, '2026-01-10', 'BS-0001', 'BS', 'construction_bond_exterior', 5000.00, 'cash', NULL, NULL, 2)
");

// Arrears
$pdo->exec("INSERT INTO arrears (id, property_id, month, year, amount, status) VALUES
    (1, 1, 1, 2026, 640.00, 'paid'),
    (2, 1, 2, 2026, 640.00, 'paid'),
    (3, 1, 3, 2026, 640.00, 'unpaid'),
    (4, 2, 1, 2026, 800.00, 'paid'),
    (5, 2, 2, 2026, 800.00, 'unpaid'),
    (6, 2, 3, 2026, 800.00, 'unpaid'),
    (7, 3, 1, 2026, 960.00, 'unpaid'),
    (8, 3, 2, 2026, 960.00, 'unpaid'),
    (9, 3, 3, 2026, 960.00, 'unpaid'),
    (10, 3, 4, 2026, 960.00, 'unpaid')
");

// Bond types
$pdo->exec("INSERT INTO bond_types (id, name, amount, category, is_active) VALUES
    (1, 'Exterior Renovation Bond', 5000.00, 'construction', 1),
    (2, 'Interior Renovation Bond', 3000.00, 'construction', 1)
");

echo "  Seed data loaded.\n\n";

// ── Load dependencies ────────────────────────────────────────────────────────
// Provide database.php functions as stubs that work with our test PDO
// These stubs mirror the real functions but are self-contained

// Check if functions already defined (in case of multiple test files in one run)
if (!function_exists('get_setting')) {
    function get_setting(PDO $pdo, string $key): string|false {
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        return $stmt->fetchColumn();
    }
}

if (!function_exists('get_all_settings')) {
    function get_all_settings(PDO $pdo): array {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}

if (!function_exists('log_action')) {
    function log_action(PDO $pdo, int $user_id, string $action, string $details = ''): void {
        $stmt = $pdo->prepare("INSERT INTO audit_log (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
        $stmt->execute([$user_id, $action, $details, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
    }
}

if (!function_exists('log_property_event')) {
    function log_property_event(PDO $pdo, int $property_id, string $event_type, mixed $arg4 = null, mixed $arg5 = null, mixed $arg6 = null): void {
        // Flexible stub: some modules pass (pdo, id, type, amount, details, by)
        // others pass (pdo, id, type, details, user_id, ref_id)
        $stmt = $pdo->prepare("INSERT INTO property_events (property_id, event_type, amount, details, created_by) VALUES (?, ?, ?, ?, ?)");
        if (is_string($arg4) && (is_int($arg5) || is_null($arg5))) {
            // (pdo, id, type, details, user_id, ref_id)
            $stmt->execute([$property_id, $event_type, null, $arg4, $arg5]);
        } else {
            // (pdo, id, type, amount, details, created_by)
            $stmt->execute([$property_id, $event_type, $arg4, (string)($arg5 ?? ''), $arg6]);
        }
    }
}

if (!function_exists('get_property_by_id')) {
    function get_property_by_id(PDO $pdo, int $property_id): ?array {
        $stmt = $pdo->prepare("
            SELECT p.*, o.first_name, o.last_name, o.email AS owner_email, o.phone AS owner_phone
            FROM properties p LEFT JOIN owners o ON p.owner_id = o.id
            WHERE p.id = ?
        ");
        $stmt->execute([$property_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

if (!function_exists('get_lookup_values')) {
    function get_lookup_values(PDO $pdo, string $category): array {
        $stmt = $pdo->prepare("SELECT `value`, label FROM lookup_values WHERE category = ? AND is_active = 1 ORDER BY sort_order");
        $stmt->execute([$category]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('get_lookup_default')) {
    function get_lookup_default(PDO $pdo, string $category, string $fallback = ''): string {
        $stmt = $pdo->prepare("SELECT `value` FROM lookup_values WHERE category = ? AND is_default = 1 AND is_active = 1 LIMIT 1");
        $stmt->execute([$category]);
        $val = $stmt->fetchColumn();
        return $val !== false ? $val : $fallback;
    }
}

if (!function_exists('get_receipt_type_for_payment')) {
    function get_receipt_type_for_payment(string $payment_type): string {
        return match (true) {
            str_contains($payment_type, 'bond') => 'BS',
            $payment_type === 'car_sticker'      => 'CS',
            $payment_type === 'membership_fee'   => 'MF',
            default                              => 'OR',
        };
    }
}

if (!function_exists('get_next_receipt_number')) {
    function get_next_receipt_number(PDO $pdo, string $receipt_type = 'OR'): int {
        $stmt = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(or_number, '-', -1) AS UNSIGNED)), 0) + 1 FROM payments WHERE receipt_type = ?");
        $stmt->execute([$receipt_type]);
        return (int)$stmt->fetchColumn();
    }
}

if (!function_exists('get_total_arrears_charges')) {
    function get_total_arrears_charges(PDO $pdo, int $property_id): float {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = ? AND status != 'voided'");
        $stmt->execute([$property_id]);
        return (float)$stmt->fetchColumn();
    }
}

if (!function_exists('get_total_monthly_dues_payments')) {
    function get_total_monthly_dues_payments(PDO $pdo, int $property_id): float {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = ? AND LOWER(payment_type) IN ('monthly_dues', 'monthly dues')");
        $stmt->execute([$property_id]);
        return (float)$stmt->fetchColumn();
    }
}

if (!function_exists('get_unpaid_arrears')) {
    function get_unpaid_arrears(PDO $pdo, int $property_id): array {
        $stmt = $pdo->prepare("SELECT * FROM arrears WHERE property_id = ? AND status = 'unpaid' ORDER BY year, month");
        $stmt->execute([$property_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('get_property_payments')) {
    function get_property_payments(PDO $pdo, int $property_id): array {
        $stmt = $pdo->prepare("SELECT * FROM payments WHERE property_id = ? ORDER BY payment_date DESC");
        $stmt->execute([$property_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('get_property_arrears')) {
    function get_property_arrears(PDO $pdo, int $property_id): array {
        $stmt = $pdo->prepare("SELECT * FROM arrears WHERE property_id = ? ORDER BY year DESC, month DESC");
        $stmt->execute([$property_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('recalculate_property_arrears')) {
    function recalculate_property_arrears(PDO $pdo, int $property_id): void {
        // Simplified stub — real version recalculates outstanding_balance
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = ? AND status = 'unpaid'");
        $stmt->execute([$property_id]);
        $balance = $stmt->fetchColumn();
        $pdo->prepare("UPDATE properties SET outstanding_balance = ? WHERE id = ?")->execute([$balance, $property_id]);
    }
}

if (!function_exists('generate_monthly_arrears')) {
    function generate_monthly_arrears(PDO $pdo, int $month, int $year): int {
        $stmt = $pdo->query("SELECT id, monthly_due FROM properties WHERE status = 'active' AND monthly_due > 0");
        $count = 0;
        $ins = $pdo->prepare("INSERT IGNORE INTO arrears (property_id, month, year, amount, status) VALUES (?, ?, ?, ?, 'unpaid')");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $ins->execute([$p['id'], $month, $year, $p['monthly_due']]);
            if ($ins->rowCount() > 0) {
                $count++;
            }
        }
        return $count;
    }
}

// Stubs for functions some modules call but are not part of the test scope
if (!function_exists('gsheets_queue_sync')) {
    function gsheets_queue_sync(PDO $pdo, int $user_id, string $table, ?int $id = null, string $op = 'insert'): void { /* no-op */ }
}
if (!function_exists('send_notification_email')) {
    function send_notification_email(mixed ...$args): bool { return true; }
}
if (!function_exists('notify_concern_update')) {
    function notify_concern_update(PDO $pdo, int $concern_id, string $action): void { /* no-op */ }
}
if (!function_exists('run_post_payment_automation')) {
    function run_post_payment_automation(PDO $pdo, int $property_id, int $user_id, string $trigger): void { /* no-op */ }
}
if (!function_exists('apply_arrears_event')) {
    function apply_arrears_event(PDO $pdo): bool { return true; }
}
if (!function_exists('auto_generate_arrears_if_needed')) {
    function auto_generate_arrears_if_needed(PDO $pdo, int $user_id): array { return ['generated' => 0]; }
}
if (!function_exists('calculate_standing_as_of')) {
    function calculate_standing_as_of(PDO $pdo, string $date): array { return []; }
}
if (!function_exists('calculate_standing_for_property')) {
    function calculate_standing_for_property(PDO $pdo, int $property_id, string $date, ?array $ledger = null): ?array { return null; }
}
if (!function_exists('hoa_load_property_standing_ledger')) {
    function hoa_load_property_standing_ledger(PDO $pdo, int $property_id): ?array { return null; }
}
if (!function_exists('hoa_month_range')) {
    function hoa_month_range(int $year, int $month): array {
        $month = max(1, min(12, $month));
        $start = sprintf('%04d-%02d-01', $year, $month);
        return [$start, date('Y-m-d', strtotime($start . ' +1 month'))];
    }
}
if (!function_exists('hoa_year_range')) {
    function hoa_year_range(int $year): array {
        return [sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)];
    }
}
if (!function_exists('calculate_standing_trend')) {
    function calculate_standing_trend(PDO $pdo, int $months = 12, ?string $end_date = null): array { return []; }
}

// Helper functions that modules use
if (!function_exists('fetch_property_row')) {
    function fetch_property_row(PDO $pdo, int $property_id): ?array {
        return get_property_by_id($pdo, $property_id);
    }
}

if (!function_exists('resolve_property_id')) {
    function resolve_property_id(PDO $pdo, int $block, int $lot): ?int {
        $stmt = $pdo->prepare("SELECT id FROM properties WHERE block = ? AND lot = ?");
        $stmt->execute([$block, $lot]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int)$val : null;
    }
}

if (!function_exists('format_block_lot')) {
    function format_block_lot(int|string $block, int|string $lot): string {
        return "Blk {$block} Lot {$lot}";
    }
}

if (!function_exists('bulk_update_by_ids')) {
    function bulk_update_by_ids(PDO $pdo, string $table, array $ids, string $field, mixed $value, array $allowed_fields): array {
        if (!in_array($field, $allowed_fields, true)) {
            return ['status' => 'error', 'message' => "Field '$field' is not allowed."];
        }
        if (empty($ids)) {
            return ['status' => 'error', 'message' => 'No IDs provided.'];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE `{$table}` SET `{$field}` = ? WHERE id IN ({$placeholders})");
        $stmt->execute(array_merge([$value], $ids));
        return ['status' => 'success', 'updated' => $stmt->rowCount()];
    }
}

if (!function_exists('get_recent_property_payments')) {
    function get_recent_property_payments(PDO $pdo, int $property_id, int $limit = 5): array {
        $stmt = $pdo->prepare("SELECT * FROM payments WHERE property_id = ? ORDER BY payment_date DESC LIMIT ?");
        $stmt->execute([$property_id, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// ── Additional stubs for untested modules ────────────────────────────────────

if (!function_exists('require_superadmin')) {
    function require_superadmin(string $role): ?array {
        if ($role !== 'superadmin') {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Superadmin access required.'];
        }
        return null;
    }
}

if (!function_exists('require_role')) {
    function require_role(string $role, array $allowed): ?array {
        if (!in_array($role, $allowed, true)) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Access denied. Required role: ' . implode(' or ', $allowed)];
        }
        return null;
    }
}

if (!function_exists('validate_and_upload_file')) {
    function validate_and_upload_file(mixed ...$args): array {
        return ['status' => 'error', 'message' => 'No file uploaded (test stub).'];
    }
}

if (!function_exists('delete_uploaded_file')) {
    function delete_uploaded_file(?string $path): bool { return true; }
}

if (!function_exists('allowed_image_mimes')) {
    function allowed_image_mimes(): array {
        return ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    }
}

if (!function_exists('allowed_document_mimes')) {
    function allowed_document_mimes(): array {
        return ['application/pdf', 'application/msword', 'image/jpeg', 'image/png'];
    }
}

if (!function_exists('create_auto_journal_entry')) {
    function create_auto_journal_entry(mixed ...$args): ?int { return 999; }
}

if (!function_exists('create_reversing_auto_journal_entry')) {
    function create_reversing_auto_journal_entry(mixed ...$args): ?int { return 998; }
}

if (!function_exists('create_expense_journal_entry')) {
    function create_expense_journal_entry(mixed ...$args): ?int { return 997; }
}

if (!function_exists('render_letter_placeholders')) {
    function render_letter_placeholders(string $template, array $data): string {
        foreach ($data as $k => $v) {
            $template = str_replace("[{$k}]", (string)$v, $template);
        }
        return $template;
    }
}

if (!function_exists('get_email_template')) {
    function get_email_template(string $body, string $title = ''): string { return "<html><body>{$body}</body></html>"; }
}

if (!function_exists('send_mail_with_fallback')) {
    function send_mail_with_fallback(string $to, string $subject, string $body, ?string $from = null): bool { return true; }
}

// Mirrors app/php/modules/email.php's "tenant has their own config" branch
// only — the platform-fallback branch (@include /etc/hoaph-saas/config.php)
// is skipped since that file never exists on a local/CI test box anyway, so
// skipping it doesn't change behavior. Reads the real settings table (not a
// hardcoded value) so tests that seed smtp_host/user/pass to exercise the
// "configured" path still see them, while tests that don't seed anything
// still correctly see "not configured".
if (!function_exists('get_effective_smtp_settings')) {
    function get_effective_smtp_settings(PDO $pdo): array {
        $stmt = $pdo->prepare(
            "SELECT setting_key, setting_value FROM settings
             WHERE setting_key IN ('smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass')"
        );
        $stmt->execute();
        $own = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        return [
            'smtp_host'               => $own['smtp_host'] ?? '',
            'smtp_port'                => $own['smtp_port'] ?? '587',
            'smtp_secure'              => $own['smtp_secure'] ?? 'tls',
            'smtp_user'                => $own['smtp_user'] ?? '',
            'smtp_pass'                => $own['smtp_pass'] ?? '',
            'using_platform_fallback'  => false,
        ];
    }
}

// sync_catalog_to_settings is defined in products_services.php — no stub needed

if (!function_exists('generate_bond_receipt_pdf')) {
    function generate_bond_receipt_pdf(mixed ...$args): ?string { return null; }
}

if (!function_exists('get_active_dues_product')) {
    function get_active_dues_product(PDO $pdo): ?array {
        $mode = get_setting($pdo, 'dues_billing_mode') ?: 'per_sqm';
        return [
            'id' => 1,
            'code' => 'DUES-MONTHLY',
            'name' => 'Monthly Dues',
            'pricing_type' => $mode,
            'unit_amount' => (float)(get_setting($pdo, $mode === 'per_sqm' ? 'pesos_per_sqm' : 'flat_rate_amount') ?: '0'),
        ];
    }
}

if (!function_exists('calculate_dues_amount')) {
    function calculate_dues_amount(array $product, array $property): float {
        if ($product['pricing_type'] === 'per_sqm') {
            return round((float)($property['lot_area'] ?? 0) * (float)$product['unit_amount'], 2);
        }
        return (float)$product['unit_amount'];
    }
}

if (!function_exists('build_arrears_ledger')) {
    function build_arrears_ledger(mixed ...$args): array { return ['ledger' => [], 'advance_credit' => 0]; }
}

// ── Teardown registration ────────────────────────────────────────────────────

register_shutdown_function(function () use ($admin_pdo, $test_db) {
    echo "\n=== TEARDOWN: Dropping test database {$test_db} ===\n";
    $admin_pdo->exec("DROP DATABASE IF EXISTS `{$test_db}`");
    print_results();
    global $tests_failed;
    exit($tests_failed > 0 ? 1 : 0);
});

// Helper to reset $_GET between tests
function reset_get(): void {
    $_GET = [];
}
