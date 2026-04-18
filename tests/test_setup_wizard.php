<?php
declare(strict_types=1);

/**
 * Test suite for the Setup Wizard module (php/modules/setup_wizard.php).
 *
 * Tests:  CRUD, Validation, Authorization (via permission map),
 *         Edge cases, Business logic (step detection, SMTP masking, etc.)
 *
 * Uses a dedicated test database: hoaph_wizard_test_db
 * Run:  cd /var/www/hoaph-demo && php tests/test_setup_wizard.php
 */

// ── Bootstrap ───────────────────────────────────────────────────────────────

error_reporting(E_ALL);
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    // Suppress http_response_code() "headers already sent" warnings in CLI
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

// Prevent session issues in CLI
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '0');
    ini_set('session.cache_limiter', '');
    session_start();
}

// ── Test framework ──────────────────────────────────────────────────────────

$passed = 0;
$failed = 0;
$failures = [];

function assert_eq(mixed $expected, mixed $actual, string $label): void {
    global $passed, $failed, $failures;
    if ($expected === $actual) {
        echo "  ✓ {$label}\n";
        $passed++;
    } else {
        echo "  ✗ {$label} — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
        $failed++;
        $failures[] = $label;
    }
}

function assert_true(mixed $value, string $label): void { assert_eq(true, (bool)$value, $label); }
function assert_false(mixed $value, string $label): void { assert_eq(false, (bool)$value, $label); }
function assert_contains(string $needle, string $haystack, string $label): void {
    global $passed, $failed, $failures;
    if (str_contains($haystack, $needle)) {
        echo "  ✓ {$label}\n";
        $passed++;
    } else {
        echo "  ✗ {$label} — expected to find '{$needle}' in '{$haystack}'\n";
        $failed++;
        $failures[] = $label;
    }
}

// ── Database setup ──────────────────────────────────────────────────────────

// Load SaaS config for MySQL credentials
$saas_config = '/etc/hoaph-saas/config.php';
if (file_exists($saas_config)) {
    $saas = require $saas_config;
    $db_host = $saas['db_host'] ?? '127.0.0.1';
    $db_user = $saas['db_user'] ?? 'root';
    $db_pass = $saas['db_pass'] ?? '';
} else {
    // Fallback for local testing
    $db_host = '127.0.0.1';
    $db_user = 'root';
    $db_pass = '';
}

$test_db = 'hoaph_wizard_test_db';

echo "=== SETUP: Creating test database {$test_db} ===\n";

$admin_pdo = new PDO("mysql:host={$db_host}", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$admin_pdo->exec("DROP DATABASE IF EXISTS `{$test_db}`");
$admin_pdo->exec("CREATE DATABASE `{$test_db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$pdo = new PDO("mysql:host={$db_host};dbname={$test_db}", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Create required tables
$pdo->exec("
    CREATE TABLE settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        setting_key VARCHAR(100) NOT NULL UNIQUE,
        setting_value TEXT,
        sync_status VARCHAR(20),
        last_synced_at DATETIME
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE audit_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT,
        action VARCHAR(100),
        details TEXT,
        ip_address VARCHAR(45),
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_al_user_action (user_id, action, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Seed default settings (same as provisioning)
$defaults = [
    'company_name'              => 'My HOA',
    'website_title'             => 'HOA Management System',
    'hoa_address'               => 'Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas',
    'hoa_contact_email'         => 'greenfieldhoa@example.com',
    'hoa_contact_phone'         => '(043) 555-1234',
    'tin_id'                    => '000-000-000-000',
    'logo'                      => 'https://cdn-icons-png.flaticon.com/512/2544/2544087.png',
    'logo_url'                  => 'https://cdn-icons-png.flaticon.com/512/2544/2544087.png',
    'dues_billing_mode'         => 'per_sqm',
    'pesos_per_sqm'             => '8.00',
    'flat_rate_amount'          => '0.00',
    'soa_cutoff_day'            => '17',
    'esoa_generation_mode'      => 'generate_only',
    'penalty_enabled'           => '0',
    'penalty_type'              => 'percentage',
    'penalty_rate'              => '2.00',
    'penalty_grace_days'        => '30',
    'penalty_cap_pct'           => '0',
    'auto_calculate_late_fees'  => '1',
    'late_fee_percentage'       => '5',
    'late_fee_cap_days'         => '90',
    'overdue_reminder_enabled'  => '1',
    'overdue_reminder_day'      => '14',
    'overdue_reminder_frequency' => 'monthly',
    'enable_collection_tracking' => '1',
    'smtp_host'                 => 'smtp.example.com',
    'smtp_port'                 => '587',
    'smtp_secure'               => 'tls',
    'smtp_user'                 => 'greenfieldhoa@example.com',
    'smtp_pass'                 => 'demo_placeholder',
    'module_properties_enabled' => '1',
    'module_bookings_enabled'   => '1',
    'module_violations_enabled' => '1',
    'setup_wizard_completed'    => '0',
];

$stmt = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)");
foreach ($defaults as $k => $v) {
    $stmt->execute([$k, $v]);
}
echo "  " . count($defaults) . " default settings seeded.\n";

// ── Load module under test ──────────────────────────────────────────────────

// Need get_setting() and get_all_settings() helpers
function get_setting(PDO $pdo, string $key): string|false {
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    return $stmt->fetchColumn();
}

function get_all_settings(PDO $pdo): array {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

function log_action(PDO $pdo, int $user_id, string $action, string $details = ''): void {
    $stmt = $pdo->prepare("INSERT INTO audit_log (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
    $stmt->execute([$user_id, $action, $details, '127.0.0.1']);
}

// Stub apply_arrears_event
function apply_arrears_event(PDO $pdo): void { /* no-op in tests */ }

// Create products_services table (needed by step 2 sync)
$pdo->exec("CREATE TABLE IF NOT EXISTS products_services (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    code VARCHAR(50) DEFAULT NULL,
    category VARCHAR(50) DEFAULT NULL,
    pricing_type VARCHAR(20) DEFAULT 'flat',
    unit_amount DECIMAL(12,2) DEFAULT 0,
    gl_account VARCHAR(20) DEFAULT NULL,
    is_active TINYINT(1) DEFAULT 1,
    is_recurring TINYINT(1) DEFAULT 0,
    recurrence_interval VARCHAR(20) DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'active',
    sort_order INT DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO products_services (name, code, category, pricing_type, unit_amount) VALUES ('Monthly Dues', 'MONTHLY_DUES', 'dues', 'per_sqm', 8.00)");

require_once __DIR__ . '/../app/php/modules/setup_wizard.php';

$test_user_id = 1;

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 1: Get Setup Wizard
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 1: Get Wizard State ═══\n";

$result = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '1.1 Returns success');
assert_false($result['data']['completed'], '1.1 Not completed initially');
assert_eq(1, $result['data']['step'], '1.1 Starts at step 1 (defaults not configured)');
assert_true(isset($result['data']['settings']['company_name']), '1.1 Settings include company_name');
assert_true(isset($result['data']['settings']['smtp_host']), '1.1 Settings include smtp_host');

// SMTP password should be masked if not the placeholder
$pdo->prepare("UPDATE settings SET setting_value = 'real_secret_pass' WHERE setting_key = 'smtp_pass'")->execute();
$result2 = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq('••••••••', $result2['data']['settings']['smtp_pass'], '1.2 SMTP password is masked');

// Reset back
$pdo->prepare("UPDATE settings SET setting_value = 'demo_placeholder' WHERE setting_key = 'smtp_pass'")->execute();

// Placeholder password is NOT masked (so user knows it's not configured)
$result3 = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq('demo_placeholder', $result3['data']['settings']['smtp_pass'], '1.3 Placeholder password not masked');

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 2: Save Wizard Settings
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 2: Save Wizard Settings ═══\n";

// 2.1 Valid step 1 save
$step1_data = [
    'step' => 1,
    'settings' => [
        'company_name' => 'Test Heights HOA',
        'hoa_address' => '123 Test Street, Test City',
        'hoa_contact_email' => 'admin@testheights.com',
        'hoa_contact_phone' => '(02) 123-4567',
        'tin_id' => '123-456-789-000',
    ],
];
$result = handle_save_setup_wizard($pdo, $step1_data, $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '2.1 Step 1 save succeeds');
assert_eq(2, $result['data']['next_step'], '2.1 Next step is 2');
assert_eq('Test Heights HOA', get_setting($pdo, 'company_name'), '2.1 company_name persisted');
assert_eq('admin@testheights.com', get_setting($pdo, 'hoa_contact_email'), '2.1 email persisted');

// website_title auto-synced from company_name
assert_eq('Test Heights HOA', get_setting($pdo, 'website_title'), '2.1 website_title synced from company_name');

// hoa_phone auto-synced from hoa_contact_phone
assert_eq('(02) 123-4567', get_setting($pdo, 'hoa_phone'), '2.1 hoa_phone synced from hoa_contact_phone');

// 2.2 Valid step 2 save
$step2_data = [
    'step' => 2,
    'settings' => [
        'dues_billing_mode' => 'flat_rate',
        'flat_rate_amount' => '500.00',
        'soa_cutoff_day' => '15',
        'esoa_generation_mode' => 'automatic',
    ],
];
$result = handle_save_setup_wizard($pdo, $step2_data, $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '2.2 Step 2 save succeeds');
assert_eq('flat_rate', get_setting($pdo, 'dues_billing_mode'), '2.2 billing mode persisted');
assert_eq('500.00', get_setting($pdo, 'flat_rate_amount'), '2.2 flat rate persisted');
assert_eq('15', get_setting($pdo, 'soa_cutoff_day'), '2.2 cutoff day persisted');

// 2.3 Step 3 — penalties
$step3_data = [
    'step' => 3,
    'settings' => [
        'penalty_enabled' => '1',
        'penalty_type' => 'percentage',
        'penalty_rate' => '3.50',
        'penalty_grace_days' => '15',
        'penalty_cap_pct' => '25.00',
        'auto_calculate_late_fees' => '1',
        'late_fee_percentage' => '2.50',
        'late_fee_cap_days' => '60',
    ],
];
$result = handle_save_setup_wizard($pdo, $step3_data, $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '2.3 Step 3 save succeeds');
assert_eq('1', get_setting($pdo, 'penalty_enabled'), '2.3 penalty enabled');
assert_eq('3.50', get_setting($pdo, 'penalty_rate'), '2.3 penalty rate persisted');
assert_eq('25.00', get_setting($pdo, 'penalty_cap_pct'), '2.3 penalty cap persisted');

// 2.4 Step 4 — reminders
$step4_data = [
    'step' => 4,
    'settings' => [
        'overdue_reminder_enabled' => '1',
        'overdue_reminder_day' => '10',
        'overdue_reminder_frequency' => 'biweekly',
        'enable_collection_tracking' => '0',
    ],
];
$result = handle_save_setup_wizard($pdo, $step4_data, $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '2.4 Step 4 save succeeds');
assert_eq('biweekly', get_setting($pdo, 'overdue_reminder_frequency'), '2.4 frequency persisted');
assert_eq('0', get_setting($pdo, 'enable_collection_tracking'), '2.4 collection tracking disabled');

// 2.5 Step 5 — SMTP
$step5_data = [
    'step' => 5,
    'settings' => [
        'smtp_host' => 'smtp.gmail.com',
        'smtp_port' => '587',
        'smtp_secure' => 'tls',
        'smtp_user' => 'myhoatest@gmail.com',
        'smtp_pass' => 'test_app_password_123',
    ],
];
$result = handle_save_setup_wizard($pdo, $step5_data, $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '2.5 Step 5 save succeeds');
assert_eq('smtp.gmail.com', get_setting($pdo, 'smtp_host'), '2.5 SMTP host persisted');
assert_eq('myhoatest@gmail.com', get_setting($pdo, 'smtp_user'), '2.5 SMTP user persisted');
// Verify password was stored (not masked)
assert_eq('test_app_password_123', get_setting($pdo, 'smtp_pass'), '2.5 SMTP password stored correctly');

// 2.6 Step 6 — modules
$step6_data = [
    'step' => 6,
    'settings' => [
        'module_properties_enabled' => '1',
        'module_bookings_enabled' => '0',
        'module_violations_enabled' => '1',
        'enable_membership_fee' => '0',
    ],
];
$result = handle_save_setup_wizard($pdo, $step6_data, $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '2.6 Step 6 save succeeds');
assert_eq('0', get_setting($pdo, 'module_bookings_enabled'), '2.6 bookings disabled');
assert_eq('0', get_setting($pdo, 'enable_membership_fee'), '2.6 membership fee disabled');

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 3: Validation
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 3: Validation ═══\n";

// 3.1 Empty settings
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => []], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.1 Empty settings returns error');

// 3.2 No settings key
$result = handle_save_setup_wizard($pdo, ['step' => 1], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.2 Missing settings key returns error');

// 3.3 Invalid email
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['hoa_contact_email' => 'not-an-email']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.3 Invalid email returns error');
assert_contains('invalid email', strtolower($result['message']), '3.3 Error mentions email');

// 3.4 Invalid billing mode enum
$result = handle_save_setup_wizard($pdo, ['step' => 2, 'settings' => ['dues_billing_mode' => 'invalid_mode']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.4 Invalid enum returns error');
assert_contains('must be one of', strtolower($result['message']), '3.4 Error mentions allowed values');

// 3.5 Cutoff day out of range
$result = handle_save_setup_wizard($pdo, ['step' => 2, 'settings' => ['soa_cutoff_day' => '32']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.5 Cutoff day > 28 returns error');

$result = handle_save_setup_wizard($pdo, ['step' => 2, 'settings' => ['soa_cutoff_day' => '0']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.5b Cutoff day 0 returns error');

// 3.6 Negative decimal
$result = handle_save_setup_wizard($pdo, ['step' => 2, 'settings' => ['pesos_per_sqm' => '-5']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.6 Negative rate returns error');

// 3.7 Penalty rate > 100
$result = handle_save_setup_wizard($pdo, ['step' => 3, 'settings' => ['penalty_rate' => '150']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.7 Rate > 100 returns error');

// 3.8 Invalid SMTP port
$result = handle_save_setup_wizard($pdo, ['step' => 5, 'settings' => ['smtp_port' => '99999']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.8 Invalid port returns error');

// 3.9 Invalid bool value
$result = handle_save_setup_wizard($pdo, ['step' => 3, 'settings' => ['penalty_enabled' => 'maybe']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.9 Invalid bool returns error');

// 3.10 Unknown keys are silently ignored (but if ALL are unknown, nothing to save)
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['nonexistent_key' => 'value']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.10 All-unknown keys returns error (nothing to save)');

// 3.11 SQL injection in settings value
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['company_name' => "'; DROP TABLE settings; --"]], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '3.11 SQL injection handled safely');
// Verify table still exists
$tables = $pdo->query("SHOW TABLES LIKE 'settings'")->fetchColumn();
assert_true($tables, '3.11 settings table still exists');
// Verify the malicious string was stored as-is (sanitized by prepared statements)
assert_eq("'; DROP TABLE settings; --", get_setting($pdo, 'company_name'), '3.11 Malicious value stored as literal string');

// 3.12 XSS in company_name
$xss = '<script>alert("xss")</script>';
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['company_name' => $xss]], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '3.12 XSS payload handled');
assert_eq($xss, get_setting($pdo, 'company_name'), '3.12 XSS stored as-is (output escaping is frontend responsibility)');

// 3.13 Integer validation rejects malformed input
$result = handle_save_setup_wizard($pdo, ['step' => 2, 'settings' => ['soa_cutoff_day' => '---5']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.13 Malformed integer rejected');

// 3.14 URL validation for logo
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['logo_url' => 'javascript:alert(1)']], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.14 javascript: URL rejected');

$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['logo_url' => 'https://example.com/logo.png']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '3.14b Valid https URL accepted');

// 3.15 Boolean normalization
$result = handle_save_setup_wizard($pdo, ['step' => 3, 'settings' => ['penalty_enabled' => 'true']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '3.15 Boolean "true" accepted');
assert_eq('1', get_setting($pdo, 'penalty_enabled'), '3.15 "true" normalized to "1"');

$result = handle_save_setup_wizard($pdo, ['step' => 3, 'settings' => ['penalty_enabled' => 'false']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '3.15b Boolean "false" accepted');
assert_eq('0', get_setting($pdo, 'penalty_enabled'), '3.15b "false" normalized to "0"');

// 3.16 Company name max length
$long_name = str_repeat('A', 201);
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['company_name' => $long_name]], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '3.16 Name >200 chars rejected');

// 3.17 Decimal precision
$result = handle_save_setup_wizard($pdo, ['step' => 2, 'settings' => ['pesos_per_sqm' => '8.5']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '3.17 Decimal value accepted');
assert_eq('8.50', get_setting($pdo, 'pesos_per_sqm'), '3.17 Decimal formatted to 2 places');

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 4: Complete & Skip Wizard
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 4: Complete & Skip ═══\n";

// Reset
$pdo->prepare("UPDATE settings SET setting_value = '0' WHERE setting_key = 'setup_wizard_completed'")->execute();

// 4.1 Complete wizard
$result = handle_complete_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '4.1 Complete returns success');
assert_contains('ready', strtolower($result['message']), '4.1 Message mentions ready');
assert_eq('1', get_setting($pdo, 'setup_wizard_completed'), '4.1 Flag set to 1');

// 4.2 Get wizard shows completed
$result = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_true($result['data']['completed'], '4.2 Wizard shows as completed');

// 4.3 Skip wizard (reset first)
$pdo->prepare("UPDATE settings SET setting_value = '0' WHERE setting_key = 'setup_wizard_completed'")->execute();
$result = handle_skip_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '4.3 Skip returns success');
assert_contains('skipped', strtolower($result['message']), '4.3 Message mentions skipped');
assert_eq('1', get_setting($pdo, 'setup_wizard_completed'), '4.3 Flag set to 1 after skip');

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 5: Step Detection Logic
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 5: Step Detection ═══\n";

// Reset all to defaults
foreach ($defaults as $k => $v) {
    $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?")->execute([$v, $k]);
}

// 5.1 Default state → step 1 (company_name = 'My HOA' = placeholder)
$result = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq(1, $result['data']['step'], '5.1 Default state starts at step 1');

// 5.2 Set real company name + email → advances past step 1
$pdo->prepare("UPDATE settings SET setting_value = 'Real HOA' WHERE setting_key = 'company_name'")->execute();
$pdo->prepare("UPDATE settings SET setting_value = 'real@hoa.com' WHERE setting_key = 'hoa_contact_email'")->execute();
$result = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_true($result['data']['step'] > 1, '5.2 After identity → moves past step 1');

// 5.3 Set billing fields + SMTP → step advances past 5
$pdo->prepare("UPDATE settings SET setting_value = 'smtp.gmail.com' WHERE setting_key = 'smtp_host'")->execute();
$pdo->prepare("UPDATE settings SET setting_value = 'real@gmail.com' WHERE setting_key = 'smtp_user'")->execute();
// Must also set billing fields for step 2 to pass
$billing_keys = ['hoa_billing_start_month' => '1', 'hoa_billing_start_year' => '2025', 'delinquency_unpaid_months_threshold' => '4'];
foreach ($billing_keys as $bk => $bv) {
    $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('{$bk}', '{$bv}') ON DUPLICATE KEY UPDATE setting_value = '{$bv}'");
}
$result = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_true($result['data']['step'] > 5, '5.3 After SMTP → moves past step 5');

// 5.4 Set module → step 7 (all done)
$pdo->prepare("UPDATE settings SET setting_value = '1' WHERE setting_key = 'module_properties_enabled'")->execute();
$result = handle_get_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq(7, $result['data']['step'], '5.4 All configured → step 7 (review)');

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 6: SMTP Test (without real connection)
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 6: SMTP Test Validation ═══\n";

// 6.1 Missing required fields
$result = handle_test_wizard_smtp($pdo, [], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '6.1 Empty SMTP data returns error');
assert_contains('required', strtolower($result['message']), '6.1 Error mentions required');

// 6.2 Missing password
$result = handle_test_wizard_smtp($pdo, ['smtp_host' => 'smtp.test.com', 'smtp_user' => 'test@test.com'], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '6.2 Missing password returns error');

// 6.3 Invalid test email
$result = handle_test_wizard_smtp($pdo, [
    'smtp_host' => 'smtp.test.com',
    'smtp_user' => 'test@test.com',
    'smtp_pass' => 'pass123',
    'test_email' => 'not-an-email',
], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '6.3 Invalid test email rejected');

// 6.4 Rate limiting — insert 5 fake SMTP_TEST logs
for ($i = 0; $i < 5; $i++) {
    $pdo->prepare("INSERT INTO audit_log (user_id, action, details, created_at) VALUES (?, 'SMTP_TEST', 'test', NOW())")->execute([$test_user_id]);
}
$result = handle_test_wizard_smtp($pdo, [
    'smtp_host' => 'smtp.test.com',
    'smtp_user' => 'test@test.com',
    'smtp_pass' => 'pass123',
], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '6.4 Rate limited after 5 attempts');
assert_contains('too many', strtolower($result['message']), '6.4 Error mentions rate limit');

// 6.5 Different user not rate limited
$result = handle_test_wizard_smtp($pdo, [
    'smtp_host' => 'smtp.test.com',
    'smtp_user' => 'test@test.com',
    'smtp_pass' => 'pass123',
], 999, 'superadmin', true);
// This will fail at SSRF check or connection, but NOT at rate limit
assert_true($result['status'] === 'error' && !str_contains(strtolower($result['message']), 'too many'), '6.5 Different user not rate limited');

// 6.6 SSRF protection — localhost blocked
$pdo->exec("DELETE FROM audit_log WHERE user_id = {$test_user_id}"); // clear rate limit
$result = handle_test_wizard_smtp($pdo, [
    'smtp_host' => 'localhost',
    'smtp_user' => 'test@test.com',
    'smtp_pass' => 'pass123',
], $test_user_id, 'superadmin', true);
// localhost resolves to 127.0.0.1 which is private
assert_eq('error', $result['status'], '6.6 localhost SMTP blocked (SSRF)');

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 7: Edge Cases
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 7: Edge Cases ═══\n";

// 7.1 Saving the same key twice (idempotent)
$result1 = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['company_name' => 'Idempotent Test']], $test_user_id, 'superadmin', true);
$result2 = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['company_name' => 'Idempotent Test']], $test_user_id, 'superadmin', true);
assert_eq('success', $result2['status'], '7.1 Duplicate save is idempotent');
assert_eq('Idempotent Test', get_setting($pdo, 'company_name'), '7.1 Value unchanged');

// 7.2 Mixed valid + invalid keys in same request
$result = handle_save_setup_wizard($pdo, ['step' => 2, 'settings' => [
    'soa_cutoff_day' => '10',           // valid
    'dues_billing_mode' => 'INVALID',   // invalid
]], $test_user_id, 'superadmin', true);
assert_eq('error', $result['status'], '7.2 Mixed valid+invalid returns error');

// 7.3 Very large step number (shouldn't crash)
$result = handle_save_setup_wizard($pdo, ['step' => 9999, 'settings' => ['company_name' => 'Big Step']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '7.3 Large step number handled');
assert_eq(10000, $result['data']['next_step'], '7.3 Next step calculated correctly');

// 7.4 Unicode in settings
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['company_name' => '日本語テスト HOA']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '7.4 Unicode name accepted');
assert_eq('日本語テスト HOA', get_setting($pdo, 'company_name'), '7.4 Unicode preserved');

// 7.5 Empty string for optional field
$result = handle_save_setup_wizard($pdo, ['step' => 1, 'settings' => ['tin_id' => '']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '7.5 Empty optional field accepted');

// 7.6 SMTP password trimming (should NOT trim passwords)
$result = handle_save_setup_wizard($pdo, ['step' => 5, 'settings' => ['smtp_pass' => '  pass with spaces  ']], $test_user_id, 'superadmin', true);
assert_eq('success', $result['status'], '7.6 Password with spaces accepted');
assert_eq('  pass with spaces  ', get_setting($pdo, 'smtp_pass'), '7.6 Password spaces preserved (not trimmed)');

// 7.7 Audit log entries created
$count = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'SETUP_WIZARD%'")->fetchColumn();
assert_true($count > 0, '7.7 Audit log entries created');

// 7.8 Complete wizard is idempotent
handle_complete_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
handle_complete_setup_wizard($pdo, [], $test_user_id, 'superadmin', true);
assert_eq('1', get_setting($pdo, 'setup_wizard_completed'), '7.8 Double-complete is idempotent');

// ═══════════════════════════════════════════════════════════════════════════
// TEST GROUP 8: Helper Functions
// ═══════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 8: Helper Functions ═══\n";

// 8.1 validate_wizard_setting — valid cases
assert_eq(null, validate_wizard_setting('company_name', 'Test'), '8.1 Valid company_name passes');
assert_eq(null, validate_wizard_setting('soa_cutoff_day', '15'), '8.1b Valid int passes');
assert_eq(null, validate_wizard_setting('penalty_rate', '5.50'), '8.1c Valid decimal passes');
assert_eq(null, validate_wizard_setting('penalty_enabled', '1'), '8.1d Valid bool passes');
assert_eq(null, validate_wizard_setting('dues_billing_mode', 'per_sqm'), '8.1e Valid enum passes');

// 8.2 validate_wizard_setting — invalid cases
assert_true(validate_wizard_setting('hoa_contact_email', 'bad') !== null, '8.2 Invalid email caught');
assert_true(validate_wizard_setting('soa_cutoff_day', 'abc') !== null, '8.2b Non-numeric int caught');
assert_true(validate_wizard_setting('penalty_rate', 'xyz') !== null, '8.2c Non-numeric decimal caught');
assert_true(validate_wizard_setting('penalty_enabled', 'maybe') !== null, '8.2d Invalid bool caught');
assert_true(validate_wizard_setting('dues_billing_mode', 'hourly') !== null, '8.2e Invalid enum caught');

// 8.3 sanitize_wizard_value — bool normalization
assert_eq('1', sanitize_wizard_value('penalty_enabled', 'true'), '8.3 "true" → "1"');
assert_eq('0', sanitize_wizard_value('penalty_enabled', 'false'), '8.3b "false" → "0"');
assert_eq('1', sanitize_wizard_value('penalty_enabled', '1'), '8.3c "1" stays "1"');

// 8.4 sanitize_wizard_value — decimal formatting
assert_eq('8.50', sanitize_wizard_value('pesos_per_sqm', '8.5'), '8.4 Decimal formatted');
assert_eq('0.00', sanitize_wizard_value('pesos_per_sqm', '0'), '8.4b Zero formatted');

// 8.5 sanitize_wizard_value — string trimming
assert_eq('Test HOA', sanitize_wizard_value('company_name', '  Test HOA  '), '8.5 Strings trimmed');

// 8.6 sanitize_wizard_value — password not trimmed
assert_eq('  secret  ', sanitize_wizard_value('smtp_pass', '  secret  '), '8.6 Password not trimmed');

// 8.7 Unknown key passes validation (no rules)
assert_eq(null, validate_wizard_setting('some_random_key', 'anything'), '8.7 Unknown key has no rules');

// ═══════════════════════════════════════════════════════════════════════════
// TEARDOWN
// ═══════════════════════════════════════════════════════════════════════════
echo "\n=== TEARDOWN: Dropping test database ===\n";
$admin_pdo->exec("DROP DATABASE IF EXISTS `{$test_db}`");
echo "  Done.\n";

// ═══════════════════════════════════════════════════════════════════════════
// RESULTS
// ═══════════════════════════════════════════════════════════════════════════
echo "\n════════════════════════════════════════════════════════════\n";
echo "RESULTS: " . ($passed + $failed) . " tests, {$passed} passed, {$failed} failed\n";
echo "════════════════════════════════════════════════════════════\n";

if (!empty($failures)) {
    echo "\nFailed tests:\n";
    foreach ($failures as $f) {
        echo "  ✗ {$f}\n";
    }
    echo "\n";
    exit(1);
}

exit(0);
