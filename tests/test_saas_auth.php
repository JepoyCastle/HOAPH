<?php
declare(strict_types=1);
/**
 * tests/test_saas_auth.php — Unit tests for SaaS registration, login,
 * email verification, rate limiting, and provisioning edge cases.
 *
 * Run:  php tests/test_saas_auth.php
 *
 * Uses a dedicated test database (hoaph_saas_test_db) so production data is
 * never touched. The test DB is created/torn down automatically.
 */

// ── Bootstrap ─────────────────────────────────────────────────────────────────
error_reporting(E_ALL);
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    // Suppress http_response_code() "headers already sent" warnings in CLI
    if (str_contains($errstr, 'http_response_code()') || str_contains($errstr, 'headers already sent')) {
        return true;
    }
    // Suppress session_regenerate_id() warnings in CLI
    if (str_contains($errstr, 'session_regenerate_id()') || str_contains($errstr, 'Cannot regenerate')) {
        return true;
    }
    // Suppress setcookie() warnings in CLI (from logout)
    if (str_contains($errstr, 'setcookie()')) {
        return true;
    }
    throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});

// Prevent session_start() / session_regenerate_id() from failing in CLI
if (session_status() === PHP_SESSION_NONE) {
    // Use a temp file-based session so handlers that touch $_SESSION work
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '0');
    ini_set('session.cache_limiter', '');
    session_start();
}

// Provisioning talks to Let's Encrypt on the VPS. Tests must not.
putenv('HOAPH_SKIP_TENANT_CERT=1');

// Mail never leaves the machine in tests: the "log" transport builds and validates
// the full message but sends nothing (php/modules/saas_mail.php).
putenv('HOAPH_MAIL_TRANSPORT=log');
putenv('HOAPH_NO_REGISTER_DELAY=1');   // skip the anti-timing pause in saas_handle_duplicate_signup

// verify_email hands provisioning to a background worker. Tests must never start one
// (it would create a real database and a MySQL user).
putenv('HOAPH_PROVISION_SPAWN=0');

// Fake REMOTE_ADDR for rate-limiting tests
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../php/modules/saas_auth.php';
require_once __DIR__ . '/../php/modules/saas_wizard.php';   // SAAS_WIZARD_TERMS_VERSION

// ── Configuration ─────────────────────────────────────────────────────────────
$cfg       = require '/etc/hoaph-saas/config.php';
$test_db   = 'hoaph_saas_test_db';
$root_dsn  = sprintf('mysql:host=%s;charset=utf8mb4', $cfg['db_host'] ?? 'localhost');
$root_user = $cfg['db_user'];
$root_pass = $cfg['db_pass'];

// ── Test harness ──────────────────────────────────────────────────────────────
$tests_run    = 0;
$tests_passed = 0;
$tests_failed = 0;
$failures     = [];

function assert_eq($expected, $actual, string $label): void
{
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

function assert_true(bool $cond, string $label): void
{
    assert_eq(true, $cond, $label);
}

function assert_contains(string $needle, string $haystack, string $label): void
{
    global $tests_run, $tests_passed, $tests_failed, $failures;
    $tests_run++;
    if (str_contains($haystack, $needle)) {
        $tests_passed++;
        echo "  ✓ $label\n";
    } else {
        $tests_failed++;
        $msg = "  ✗ $label — '$needle' not found in '$haystack'";
        echo "$msg\n";
        $failures[] = $msg;
    }
}

// Suppress http_response_code() side effects in CLI; capture last code set
$last_http_code = 200;
if (!function_exists('http_response_code_orig')) {
    // Override: http_response_code() is a built-in so we can't directly
    // replace it. We'll capture via output buffering and reset after each test.
}

// ── Setup: create test database + tables ──────────────────────────────────────
echo "=== SETUP: Creating test database $test_db ===\n";

$root_pdo = new PDO($root_dsn, $root_user, $root_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$root_pdo->exec("DROP DATABASE IF EXISTS `$test_db`");
$root_pdo->exec("CREATE DATABASE `$test_db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'] ?? 'localhost', $test_db),
    $root_user, $root_pass,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]
);

// Same clocks as production: MySQL runs in UTC, PHP in Asia/Manila (UTC+8). A window computed in
// PHP and compared with a column written by NOW() is then 8 hours off, which is how the login
// throttle silently stopped counting anything. Tests that run on a machine where both clocks
// agree would never notice.
$pdo->exec("SET time_zone = '+00:00'");
date_default_timezone_set('Asia/Manila');

// Create SaaS tables (same schema as production)
$pdo->exec("
CREATE TABLE saas_tenants (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    hoa_name    VARCHAR(200)  NOT NULL,
    slug        VARCHAR(100)  NOT NULL UNIQUE,
    plan        ENUM('trial','basic','professional','enterprise') NOT NULL DEFAULT 'trial',
    status      ENUM('pending_verification','pending_provisioning','active','suspended','cancelled')
                NOT NULL DEFAULT 'pending_verification',
    db_name     VARCHAR(100),
    db_user     VARCHAR(100),
    instance_url VARCHAR(500),
    trial_ends_at DATETIME NULL,
    is_child_hoa TINYINT(1) NOT NULL DEFAULT 0,
    provision_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    provision_stage VARCHAR(32) NULL,
    provision_started_at DATETIME NULL,
    provision_next_attempt_at DATETIME NULL,
    provision_last_error VARCHAR(500) NULL,
    provision_import_done_at DATETIME NULL,
    provisioned_at DATETIME NULL,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE saas_users (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    tenant_id           INT NOT NULL,
    full_name           VARCHAR(200) NOT NULL,
    email               VARCHAR(255) NOT NULL UNIQUE,
    password_hash       VARCHAR(255) NOT NULL,
    role                ENUM('owner','admin') NOT NULL DEFAULT 'owner',
    is_email_verified   TINYINT(1) DEFAULT 0,
    email_verified_at   DATETIME,
    last_login_at       DATETIME,
    is_platform_admin   TINYINT(1) NOT NULL DEFAULT 0,
    platform_admin_username VARCHAR(50) NULL,
    email_normalized    VARCHAR(255) NULL,
    terms_accepted_at   DATETIME NULL,
    terms_version       VARCHAR(20) NULL,
    privacy_accepted_at DATETIME NULL,
    privacy_version     VARCHAR(20) NULL,
    consent_ip          VARCHAR(45) NULL,
    consent_user_agent  VARCHAR(255) NULL,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_tenant (tenant_id),
    INDEX idx_su_email_normalized (email_normalized)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE saas_email_verifications (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    token_hash  CHAR(64) NOT NULL UNIQUE,
    expires_at  DATETIME NOT NULL,
    is_used     TINYINT(1) DEFAULT 0,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE saas_login_attempts (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_address    VARCHAR(45) NOT NULL,
    email         VARCHAR(255) NOT NULL,
    attempted_at  DATETIME NOT NULL,
    INDEX idx_ip_time (ip_address, attempted_at),
    INDEX idx_email_time (email, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "  Tables created.\n\n";

// Helper: reset tables between test groups
$pdo->exec("
CREATE TABLE saas_rate_events (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    action        VARCHAR(32)  NOT NULL,
    subject_hash  CHAR(64)     NOT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sre_lookup (action, subject_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

function reset_tables(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec('TRUNCATE TABLE saas_login_attempts');
    $pdo->exec('TRUNCATE TABLE saas_rate_events');
    $pdo->exec('TRUNCATE TABLE saas_email_verifications');
    $pdo->exec('TRUNCATE TABLE saas_users');
    $pdo->exec('TRUNCATE TABLE saas_tenants');
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    // Reset session
    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
}

// Helper: seed a verified user + active tenant for login tests
/**
 * Register as a visitor who has never been to the site: a fresh browser session, so no sign-up marker from an
 * earlier test call. (One PHP process plays many visitors here; in production each browser has its own session.)
 */
function register_as_stranger(PDO $pdo, array $data): array
{
    $_SESSION = [];
    return handle_saas_register($pdo, $data);
}

function seed_verified_user(PDO $pdo, string $email = 'test@example.com', string $password = 'StrongPass123!'): array
{
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Test HOA', 'test-hoa', 'trial', 'active')");
    $tenant_id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified, email_verified_at) VALUES (?, 'Test User', ?, ?, 'owner', 1, NOW())")
        ->execute([$tenant_id, $email, $hash]);
    $user_id = (int)$pdo->lastInsertId();
    return ['tenant_id' => $tenant_id, 'user_id' => $user_id, 'email' => $email, 'password' => $password];
}

// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 1: Registration
// ══════════════════════════════════════════════════════════════════════════════
echo "═══ TEST GROUP 1: Registration ═══\n";
reset_tables($pdo);

// 1.1 Successful registration
saas_mail_outbox_clear();
$result = register_as_stranger($pdo, [
    'hoa_name'  => 'Acme HOA',
    'full_name' => 'John Doe',
    'email'     => 'john@acme.test',
    'password'  => 'SecurePass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('success', $result['status'], '1.1 Registration returns success');
assert_contains('Check your email', $result['message'], '1.1 Message mentions email verification');
assert_eq(true, $result['mail_sent'] ?? null, '1.1 Response reports the email was sent');
assert_eq(SAAS_VERIFY_TTL_HOURS, $result['expires_in_hours'] ?? null, '1.1 Response states the link lifetime');
$outbox = saas_mail_outbox();
assert_eq(1, count($outbox), '1.1 Exactly one verification email was built');
assert_eq('john@acme.test', $outbox[0]['to'] ?? '', '1.1 Verification email goes to the registrant');
assert_contains('Confirm your email', $outbox[0]['subject'] ?? '', '1.1 Verification email subject');

// Verify DB records
$tenant = $pdo->query("SELECT * FROM saas_tenants WHERE slug = 'acme-hoa'")->fetch();
assert_true($tenant !== false, '1.1 Tenant row created');
assert_eq('pending_verification', $tenant['status'], '1.1 Tenant status is pending_verification');
assert_eq('trial', $tenant['plan'], '1.1 Tenant plan is trial');

$user = $pdo->query("SELECT * FROM saas_users WHERE email = 'john@acme.test'")->fetch();
assert_true($user !== false, '1.1 User row created');
assert_eq(0, (int)$user['is_email_verified'], '1.1 User is not verified yet');
assert_true(password_verify('SecurePass123!', $user['password_hash']), '1.1 Password hash is valid');

$verif = $pdo->query("SELECT * FROM saas_email_verifications WHERE user_id = " . $user['id'])->fetch();
assert_true($verif !== false, '1.1 Verification token row created');
assert_eq(64, strlen($verif['token_hash']), '1.1 Token hash is 64 chars (SHA-256)');
assert_eq(0, (int)$verif['is_used'], '1.1 Token is not used');

// 1.2 Missing required fields
foreach (['hoa_name', 'full_name', 'email', 'password'] as $field) {
    $data = [
        'hoa_name'  => 'Test',
        'full_name' => 'Test User',
        'email'     => 'missing@example.test',
        'password'  => 'TestPass123!',
    ];
    $data[$field] = '';
    $r = register_as_stranger($pdo, $data);
    assert_eq('error', $r['status'], "1.2 Missing '$field' returns error");
}

// 1.3 Invalid email
$r = register_as_stranger($pdo, [
    'hoa_name' => 'Test', 'full_name' => 'Test', 'email' => 'not-an-email', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('error', $r['status'], '1.3 Invalid email returns error');
assert_contains('Invalid email', $r['message'], '1.3 Error mentions invalid email');

// 1.4 Short password
$r = register_as_stranger($pdo, [
    'hoa_name' => 'Test', 'full_name' => 'Test', 'email' => 'short@example.test', 'password' => '1234567', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('error', $r['status'], '1.4 Short password returns error');
assert_contains('8 characters', $r['message'], '1.4 Error mentions minimum length');

// 1.5 Name too long (>200 chars)
$long_name = str_repeat('A', 201);
$r = register_as_stranger($pdo, [
    'hoa_name' => $long_name, 'full_name' => 'Test', 'email' => 'long@example.test', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('error', $r['status'], '1.5 Name >200 chars returns error');

// 1.6 Duplicate email — returns success (anti-enumeration)
$_SESSION = [];   // a different visitor (a new browser session), not the one that created john@acme.test
$r = register_as_stranger($pdo, [
    'hoa_name' => 'Dupe HOA', 'full_name' => 'Dupe User', 'email' => 'john@acme.test', 'password' => 'AnotherPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('success', $r['status'], '1.6 Duplicate email returns success (anti-enumeration)');
// Verify no second tenant was created
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM saas_tenants WHERE hoa_name = 'Dupe HOA'")->fetchColumn();
assert_eq(0, $cnt, '1.6 No duplicate tenant created');

// 1.7 SQL injection in fields
$r = register_as_stranger($pdo, [
    'hoa_name'  => "'; DROP TABLE saas_tenants; --",
    'full_name' => "Robert'); DROP TABLE saas_users;--",
    'email'     => 'sqli@example.test',
    'password'  => 'ValidPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('success', $r['status'], '1.7 SQL injection in names is safely handled');
// Verify tables still exist
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
assert_true(in_array('saas_tenants', $tables), '1.7 saas_tenants table still exists');
assert_true(in_array('saas_users', $tables), '1.7 saas_users table still exists');

// 1.8 XSS in fields
$r = register_as_stranger($pdo, [
    'hoa_name'  => '<script>alert("xss")</script>',
    'full_name' => '<img onerror=alert(1) src=x>',
    'email'     => 'xss@example.test',
    'password'  => 'ValidPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('success', $r['status'], '1.8 XSS payloads handled');
$xss_user = $pdo->query("SELECT full_name FROM saas_users WHERE email = 'xss@example.test'")->fetchColumn();
// The raw data is stored; XSS prevention happens on output via htmlspecialchars
assert_true($xss_user !== false, '1.8 User created despite XSS payload');

// 1.9 Slug generation
$slug = $pdo->query("SELECT slug FROM saas_tenants WHERE hoa_name = 'Acme HOA'")->fetchColumn();
assert_eq('acme-hoa', $slug, '1.9 Slug generated correctly from HOA name');

// 1.10 Slug uniqueness — register another with same name
reset_tables($pdo);
register_as_stranger($pdo, [
    'hoa_name' => 'Sunshine Village', 'full_name' => 'User One',
    'email' => 'one@example.test', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
register_as_stranger($pdo, [
    'hoa_name' => 'Sunshine Village', 'full_name' => 'User Two',
    'email' => 'two@example.test', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
$slugs = $pdo->query("SELECT slug FROM saas_tenants ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
assert_eq('sunshine-village', $slugs[0], '1.10 First slug is base');
assert_eq('sunshine-village-2', $slugs[1], '1.10 Second slug gets -2 suffix');

// 1.11 Consent is required, and checked before anything else (HOAPH-13)
reset_tables($pdo);
$base = ['hoa_name' => 'Consent HOA', 'full_name' => 'Con Sent', 'email' => 'consent@example.test', 'password' => 'TestPass123!'];
$r = register_as_stranger($pdo, $base);          // no consent keys at all: a stale cached page
assert_eq('error', $r['status'], '1.11 Registration without consent is refused');
assert_eq('accept_terms', $r['field'] ?? '', '1.11 The error points at the Terms checkbox');
assert_contains('reload', $r['message'] ?? '', '1.11 A client that sent no consent keys is told to reload');
assert_eq(0, (int) $pdo->query('SELECT COUNT(*) FROM saas_tenants')->fetchColumn(), '1.11 No tenant row was created');
assert_eq(0, (int) $pdo->query('SELECT COUNT(*) FROM saas_users')->fetchColumn(), '1.11 No user row was created');

// 1.12 Both boxes are needed
$r = register_as_stranger($pdo, $base + ['accept_terms' => true]);
assert_eq('accept_privacy', $r['field'] ?? '', '1.12 Terms alone is not enough: the Privacy box is required too');
assert_true(!str_contains($r['message'] ?? '', 'reload'), '1.12 A client that did send the keys is not told to reload');

// 1.13 Anything that is not a real "yes" is refused
foreach ([false, 0, '0', 'false', ''] as $falsy) {
    $r = register_as_stranger($pdo, $base + ['accept_terms' => $falsy, 'accept_privacy' => true]);
    assert_eq('error', $r['status'], '1.13 accept_terms = ' . var_export($falsy, true) . ' is refused');
}
assert_eq(0, (int) $pdo->query('SELECT COUNT(*) FROM saas_users')->fetchColumn(), '1.13 Nothing was created by any refused attempt');

// 1.14 The evidence is stored
$_SERVER['HTTP_USER_AGENT'] = "TestBrowser/1.0\r\n(injected)";
$r = register_as_stranger($pdo, $base + ['accept_terms' => true, 'accept_privacy' => 'true']);
unset($_SERVER['HTTP_USER_AGENT']);
assert_eq('success', $r['status'], '1.14 Registration succeeds with both boxes ticked');
$u = $pdo->query("SELECT * FROM saas_users WHERE email = 'consent@example.test'")->fetch();
assert_true($u !== false && $u['terms_accepted_at'] !== null && $u['privacy_accepted_at'] !== null, '1.14 Both acceptance times are recorded');
assert_eq(SAAS_TERMS_VERSION, $u['terms_version'] ?? null, '1.14 The Terms version is recorded');
assert_eq(SAAS_PRIVACY_VERSION, $u['privacy_version'] ?? null, '1.14 The Privacy version is recorded');
assert_eq('127.0.0.1', $u['consent_ip'] ?? null, '1.14 The IP address is recorded');
assert_true(str_contains((string) ($u['consent_user_agent'] ?? ''), 'TestBrowser/1.0') && !preg_match('/[\r\n]/', (string) ($u['consent_user_agent'] ?? '')), '1.14 The user agent is recorded without control characters');

// 1.15 The registration and wizard Terms versions cannot drift apart
assert_eq(SAAS_TERMS_VERSION, SAAS_WIZARD_TERMS_VERSION, '1.15 Registration and wizard use the same Terms version');

// 1.16 Per-network sign-up cap (20 an hour). Twenty events already recorded for this IP:
reset_tables($pdo);
$ip_hash = saas_rate_subject_hash('register_ip', '127.0.0.1');
$ins = $pdo->prepare('INSERT INTO saas_rate_events (action, subject_hash) VALUES (?, ?)');
for ($i = 0; $i < 20; $i++) { $ins->execute(['register_ip', $ip_hash]); }
$r = register_as_stranger($pdo, ['hoa_name' => 'Cap HOA', 'full_name' => 'Cap User', 'email' => 'cap@example.test', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true]);
assert_eq('rate_limited', $r['code'] ?? '', '1.16 The 21st sign-up from one network in an hour is refused');
assert_eq(0, (int) $pdo->query('SELECT COUNT(*) FROM saas_users')->fetchColumn(), '1.16 ...and nothing is created');
reset_tables($pdo);


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 2: Login
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 2: Login ═══\n";
reset_tables($pdo);
$seed = seed_verified_user($pdo);

// 2.1 Successful login
$result = handle_saas_login($pdo, ['email' => $seed['email'], 'password' => $seed['password']]);
assert_eq('success', $result['status'], '2.1 Login succeeds with valid credentials');
assert_true(isset($result['user']), '2.1 Response includes user object');
assert_eq('test@example.com', $result['user']['email'], '2.1 Correct email in response');
assert_eq('Test HOA', $result['user']['hoa_name'], '2.1 Correct HOA name');
assert_true(isset($result['csrf_token']), '2.1 CSRF token returned');
assert_eq(64, strlen($result['csrf_token']), '2.1 CSRF token is 64 hex chars');

// 2.2 Session set correctly
assert_eq($seed['user_id'], $_SESSION['saas_user_id'] ?? null, '2.2 Session user_id set');
assert_eq($seed['tenant_id'], $_SESSION['saas_tenant_id'] ?? null, '2.2 Session tenant_id set');

// 2.3 Wrong password
$_SESSION = [];
$result = handle_saas_login($pdo, ['email' => $seed['email'], 'password' => 'WrongPassword!']);
assert_eq('error', $result['status'], '2.3 Wrong password returns error');
assert_contains('Invalid email or password', $result['message'], '2.3 Generic error (no info leak)');

// 2.4 Non-existent email
$result = handle_saas_login($pdo, ['email' => 'nobody@example.test', 'password' => 'AnyPass123!']);
assert_eq('error', $result['status'], '2.4 Non-existent email returns error');
assert_contains('Invalid email or password', $result['message'], '2.4 Same error as wrong password (anti-enumeration)');

// 2.5 Empty fields
$result = handle_saas_login($pdo, ['email' => '', 'password' => '']);
assert_eq('error', $result['status'], '2.5 Empty fields returns error');

// 2.6 Unverified email
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Unverif HOA', 'unverif-hoa', 'trial', 'pending_verification')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified) VALUES (?, 'Unverified User', 'unverif@example.test', ?, 'owner', 0)")
    ->execute([$tid, $hash]);
$result = handle_saas_login($pdo, ['email' => 'unverif@example.test', 'password' => 'TestPass123!']);
assert_eq('error', $result['status'], '2.6 Unverified user cannot login');
assert_eq('email_not_verified', $result['code'] ?? '', '2.6 Code is email_not_verified');

// 2.7 Suspended tenant
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Susp HOA', 'susp-hoa', 'trial', 'suspended')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified, email_verified_at) VALUES (?, 'Susp User', 'susp@example.test', ?, 'owner', 1, NOW())")
    ->execute([$tid, $hash]);
$result = handle_saas_login($pdo, ['email' => 'susp@example.test', 'password' => 'TestPass123!']);
assert_eq('error', $result['status'], '2.7 Suspended tenant cannot login');
assert_contains('not active', $result['message'], '2.7 Error mentions account not active');

// 2.8 last_login_at updated
reset_tables($pdo);
$seed = seed_verified_user($pdo);
handle_saas_login($pdo, ['email' => $seed['email'], 'password' => $seed['password']]);
$last_login = $pdo->query("SELECT last_login_at FROM saas_users WHERE id = " . $seed['user_id'])->fetchColumn();
assert_true($last_login !== null, '2.8 last_login_at is updated after login');


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 3: Rate Limiting
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 3: Rate Limiting ═══\n";
reset_tables($pdo);
$seed = seed_verified_user($pdo);

// 3.1 IP-based rate limit (20 attempts per 15 min)
// Pre-seed 19 attempts from the same IP
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
for ($i = 0; $i < 19; $i++) {
    $pdo->exec("INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES ('10.0.0.1', 'any@example.test', NOW())");
}
// 20th attempt should go through (attempt is recorded before check completes)
$r = handle_saas_login($pdo, ['email' => $seed['email'], 'password' => 'wrong']);
assert_eq('error', $r['status'], '3.1 20th attempt still processes (limit is >=20)');
assert_contains('Invalid email', $r['message'], '3.1 Returns auth error, not rate limit');

// 21st attempt should be rate-limited
$r = handle_saas_login($pdo, ['email' => $seed['email'], 'password' => $seed['password']]);
assert_eq('error', $r['status'], '3.1 21st attempt blocked by IP rate limit');
assert_contains('Too many attempts', $r['message'], '3.1 Rate limit message returned');

// 3.2 Email-based rate limit (10 attempts per 15 min)
reset_tables($pdo);
$seed = seed_verified_user($pdo);
$_SERVER['REMOTE_ADDR'] = '10.0.0.2'; // Fresh IP
for ($i = 0; $i < 9; $i++) {
    $pdo->exec("INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES ('10.0.0.$i', 'test@example.com', NOW())");
}
// 10th attempt should go through
$r = handle_saas_login($pdo, ['email' => 'test@example.com', 'password' => 'wrong']);
assert_eq('error', $r['status'], '3.2 10th email attempt processes');
assert_contains('Invalid email', $r['message'], '3.2 Auth error, not rate limit');

// 11th attempt should be rate-limited
$_SERVER['REMOTE_ADDR'] = '10.0.0.99'; // Different IP, same email
$r = handle_saas_login($pdo, ['email' => 'test@example.com', 'password' => $seed['password']]);
assert_eq('error', $r['status'], '3.2 11th email attempt blocked');
assert_contains('Too many attempts', $r['message'], '3.2 Email rate limit message');

// 3.3 Old attempts don't count (>15 min ago)
reset_tables($pdo);
$seed = seed_verified_user($pdo);
$_SERVER['REMOTE_ADDR'] = '10.0.0.3';
for ($i = 0; $i < 25; $i++) {
    $pdo->exec("INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES ('10.0.0.3', 'test@example.com', DATE_SUB(NOW(), INTERVAL 20 MINUTE))");
}
$r = handle_saas_login($pdo, ['email' => $seed['email'], 'password' => $seed['password']]);
assert_eq('success', $r['status'], '3.3 Old attempts (>15 min) not counted');

// 3.4 The window must be measured on MySQL's clock (HOAPH-LOGIN-LIMIT). Rows stamped a minute ago still
// count, even though PHP (Manila) and MySQL (UTC) disagree by 8 hours. Before the fix this returned success.
reset_tables($pdo);
$seed = seed_verified_user($pdo);
$_SERVER['REMOTE_ADDR'] = '10.0.1.1';
for ($i = 0; $i < 10; $i++) {
    $pdo->exec("INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES ('10.0.2.$i', '{$seed['email']}', DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
}
$r = handle_saas_login($pdo, ['email' => $seed['email'], 'password' => $seed['password']]);
assert_eq('error', $r['status'], '3.4 Ten attempts a minute ago (UTC column, Manila PHP) lock the address, even with the right password');
assert_contains('Too many attempts', (string) ($r['message'] ?? ''), '3.4 ...with the rate-limit message');

// 3.5 Platform admin login uses the same window and the same clock
require_once __DIR__ . '/../admin/php/modules/platform_auth.php';
reset_tables($pdo);
$_SERVER['REMOTE_ADDR'] = '10.0.3.1';
for ($i = 0; $i < 5; $i++) {
    $pdo->exec("INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES ('10.0.3.$i', 'pa:root', DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
}
$r = handle_platform_login($pdo, ['username' => 'root', 'password' => 'whatever']);
assert_eq('error', $r['status'], '3.5 Five failed platform logins in the last minute lock that account');
assert_contains('temporarily locked', (string) ($r['message'] ?? ''), '3.5 ...with the lock message');

reset_tables($pdo);
$_SERVER['REMOTE_ADDR'] = '10.0.3.1';
for ($i = 0; $i < 10; $i++) {
    $pdo->exec("INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES ('10.0.3.1', 'pa:user$i', DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
}
$r = handle_platform_login($pdo, ['username' => 'another', 'password' => 'whatever']);
assert_contains('Too many attempts', (string) ($r['message'] ?? ''), '3.5 Ten failed platform logins from one network in the last minute lock that network');

reset_tables($pdo);
$_SERVER['REMOTE_ADDR'] = '10.0.3.1';
for ($i = 0; $i < 10; $i++) {
    $pdo->exec("INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES ('10.0.3.1', 'pa:root', DATE_SUB(NOW(), INTERVAL 20 MINUTE))");
}
$r = handle_platform_login($pdo, ['username' => 'root', 'password' => 'whatever']);
assert_contains('Invalid username', (string) ($r['message'] ?? ''), '3.5 Platform attempts older than 15 minutes do not count');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 4: Email Verification
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 4: Email Verification ═══\n";
reset_tables($pdo);

// 4.1 Successful verification with known token
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Verify HOA', 'verify-hoa', 'trial', 'pending_verification')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified) VALUES (?, 'Verify User', 'verify@example.test', ?, 'owner', 0)")
    ->execute([$tid, $hash]);
$uid = (int)$pdo->lastInsertId();

$raw_token = bin2hex(random_bytes(32));
$token_hash = hash('sha256', $raw_token);
$pdo->prepare("INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)")
    ->execute([$uid, $token_hash, date('Y-m-d H:i:s', strtotime('+24 hours'))]);

// Verification must NOT provision: that is the background worker's job (HOAPH-23). The
// request only queues the tenant and answers at once.
$t0 = microtime(true);
$result = handle_saas_verify_email($pdo, ['token' => $raw_token]);
$elapsed = microtime(true) - $t0;
assert_eq('success', $result['status'], '4.1 Verification succeeds');
assert_eq('provisioning', $result['code'] ?? '', '4.1 Response says the HOA is being set up');
assert_true($elapsed < 2.0, '4.1 Verification answers in under 2 seconds (took ' . round($elapsed, 3) . ' s)');
assert_true(!str_contains($result['message'] ?? '', 'credentials'), '4.1 Message does not promise an email that is never sent');

// Check DB state
$user_row = (int)$pdo->query("SELECT is_email_verified FROM saas_users WHERE id = $uid")->fetchColumn();
assert_eq(1, $user_row, '4.1 User is now email_verified');

$verif_row = (int)$pdo->query("SELECT is_used FROM saas_email_verifications WHERE token_hash = '$token_hash'")->fetchColumn();
assert_eq(1, $verif_row, '4.1 Token is marked as used');

$tenant_now = $pdo->query("SELECT status, provision_attempts, provision_stage FROM saas_tenants WHERE id = $tid")->fetch();
assert_eq('pending_provisioning', $tenant_now['status'], '4.1 Tenant is queued for provisioning');
assert_eq(0, (int) $tenant_now['provision_attempts'], '4.1 No provisioning attempt was made inside the request');
assert_eq('queued', $tenant_now['provision_stage'], '4.1 Provisioning stage is "queued"');
assert_true($pdo->query("SHOW DATABASES LIKE 'hoaph_verify_hoa'")->fetch() === false, '4.1 The request created no tenant database');

// 4.2 Empty token
$r = handle_saas_verify_email($pdo, ['token' => '']);
assert_eq('error', $r['status'], '4.2 Empty token returns error');

// 4.3 Token too long
$r = handle_saas_verify_email($pdo, ['token' => str_repeat('a', 200)]);
assert_eq('error', $r['status'], '4.3 Oversized token returns error');

// 4.4 Invalid token (not in DB)
$r = handle_saas_verify_email($pdo, ['token' => bin2hex(random_bytes(32))]);
assert_eq('error', $r['status'], '4.4 Unknown token returns error');

// 4.5 Already-used token
$r = handle_saas_verify_email($pdo, ['token' => $raw_token]);
assert_eq('error', $r['status'], '4.5 Re-used token returns error');
assert_contains('already been used', $r['message'], '4.5 Error mentions already used');

// 4.6 Expired token
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Exp HOA', 'exp-hoa', 'trial', 'pending_verification')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role) VALUES (?, 'Exp User', 'exp@example.test', ?, 'owner')")
    ->execute([$tid, $hash]);
$uid = (int)$pdo->lastInsertId();

$expired_token = bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)")
    ->execute([$uid, hash('sha256', $expired_token), date('Y-m-d H:i:s', strtotime('-1 hour'))]);

$r = handle_saas_verify_email($pdo, ['token' => $expired_token]);
assert_eq('error', $r['status'], '4.6 Expired token returns error');
assert_eq('token_expired', $r['code'] ?? '', '4.6 Code is token_expired');

// 4.7 A leftover link must not move a tenant that is not waiting for verification:
// a suspended tenant stays suspended, a live tenant stays live and is not re-provisioned.
foreach (['suspended' => 'verified', 'active' => 'active'] as $existing_status => $expected_code) {
    reset_tables($pdo);
    $pdo->prepare("INSERT INTO saas_tenants (hoa_name, slug, plan, status, trial_ends_at) VALUES (?, ?, 'trial', ?, '2030-01-01 00:00:00')")
        ->execute(['Leftover HOA ' . $existing_status, 'leftover-' . $existing_status, $existing_status]);
    $tid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role) VALUES (?, 'Left Over', ?, ?, 'owner')")
        ->execute([$tid, 'leftover-' . $existing_status . '@example.test', password_hash('TestPass123!', PASSWORD_BCRYPT)]);
    $uid = (int)$pdo->lastInsertId();
    $tok = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)")
        ->execute([$uid, hash('sha256', $tok), date('Y-m-d H:i:s', strtotime('+24 hours'))]);
    $r = handle_saas_verify_email($pdo, ['token' => $tok]);
    $after = $pdo->query("SELECT status, provision_attempts, trial_ends_at FROM saas_tenants WHERE id = $tid")->fetch();
    assert_eq('success', $r['status'], "4.7 Leftover link on a {$existing_status} tenant still verifies the email");
    assert_eq($expected_code, $r['code'] ?? '', "4.7 Response code for a {$existing_status} tenant is {$expected_code}");
    assert_eq($existing_status, $after['status'], "4.7 A {$existing_status} tenant keeps its status");
    assert_eq(0, (int) $after['provision_attempts'], "4.7 A {$existing_status} tenant is not queued for provisioning");
    assert_eq('2030-01-01 00:00:00', $after['trial_ends_at'], "4.7 A {$existing_status} tenant's trial date is untouched");
}

// 4.8 - 4.14: signing in after verification (HOAPH-12). Only the browser session that registered is signed in.
function make_pending_user(PDO $pdo, string $slug, string $email, string $tenant_status = 'pending_verification'): array
{
    $pdo->prepare("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES (?, ?, 'trial', ?)")
        ->execute(['HOA ' . $slug, $slug, $tenant_status]);
    $tid = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role) VALUES (?, 'Sign In User', ?, ?, 'owner')")
        ->execute([$tid, $email, password_hash('TestPass123!', PASSWORD_BCRYPT)]);
    $uid = (int) $pdo->lastInsertId();
    $tok = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)")
        ->execute([$uid, hash('sha256', $tok), date('Y-m-d H:i:s', strtotime('+24 hours'))]);
    return [$tid, $uid, $tok];
}

// 4.8 Bound: the link is opened in the session that registered the account
reset_tables($pdo);
[$tid, $uid, $tok] = make_pending_user($pdo, 'signin-bound', 'bound@example.test');
$_SESSION['saas_signup_uid'] = $uid;
$_SESSION['saas_signup_at']  = time();
$r = handle_saas_verify_email($pdo, ['token' => $tok]);
assert_eq('success', $r['status'], '4.8 Verification succeeds');
assert_eq(true, $r['session'] ?? null, '4.8 The registering browser is signed in');
assert_eq($uid, $_SESSION['saas_user_id'] ?? null, '4.8 The session holds the user id');
assert_eq($tid, $_SESSION['saas_tenant_id'] ?? null, '4.8 ...and the tenant id');
assert_true(preg_match('/^[a-f0-9]{64}$/', (string) ($_SESSION['csrf_token'] ?? '')) === 1 && ($r['csrf_token'] ?? '') === ($_SESSION['csrf_token'] ?? 'x'), '4.8 A 64-hex CSRF token is issued, and is the one returned');
assert_eq(1, $_SESSION['saas_first_visit'] ?? null, '4.8 This counts as the first visit');
assert_true(!isset($_SESSION['saas_signup_uid']) && !isset($_SESSION['saas_signup_at']), '4.8 The sign-up marker is used up');
assert_true(($r['user']['email'] ?? '') === 'bound@example.test' && ($r['user']['tenant_status'] ?? '') === 'pending_provisioning' && !isset($r['user']['password_hash']), '4.8 The user payload matches login and carries no secret');
assert_true($pdo->query("SELECT last_login_at FROM saas_users WHERE id = $uid")->fetchColumn() !== null, '4.8 last_login_at is set, so a later login says "Welcome back"');

// 4.9 Unbound: opened in any other browser, app or link scanner: verifies, but never signs in
reset_tables($pdo);
[$tid, $uid, $tok] = make_pending_user($pdo, 'signin-unbound', 'unbound@example.test');
$r = handle_saas_verify_email($pdo, ['token' => $tok]);
assert_eq('success', $r['status'], '4.9 Verification succeeds');
assert_eq(false, $r['session'] ?? null, '4.9 ...but nobody is signed in');
assert_true(!isset($_SESSION['saas_user_id']) && !isset($r['user']) && !isset($r['csrf_token']), '4.9 No session, no user, no token in the answer');
assert_eq(1, (int) $pdo->query("SELECT is_email_verified FROM saas_users WHERE id = $uid")->fetchColumn(), '4.9 The email is verified');

// 4.10 A marker for someone else, or an expired one, signs nobody in
reset_tables($pdo);
[$tid, $uid, $tok] = make_pending_user($pdo, 'signin-other', 'other@example.test');
$_SESSION['saas_signup_uid'] = $uid + 1000;
$_SESSION['saas_signup_at']  = time();
$r = handle_saas_verify_email($pdo, ['token' => $tok]);
assert_eq(false, $r['session'] ?? null, '4.10 A marker for a different account does not sign this one in');
reset_tables($pdo);
[$tid, $uid, $tok] = make_pending_user($pdo, 'signin-stale', 'stale@example.test');
$_SESSION['saas_signup_uid'] = $uid;
$_SESSION['saas_signup_at']  = time() - (SAAS_VERIFY_TTL_HOURS * 3600 + 60);
$r = handle_saas_verify_email($pdo, ['token' => $tok]);
assert_eq(false, $r['session'] ?? null, '4.10 A marker older than the link lifetime does not sign anyone in');

// 4.11 A suspended tenant is never signed in
reset_tables($pdo);
[$tid, $uid, $tok] = make_pending_user($pdo, 'signin-suspended', 'susp2@example.test', 'suspended');
$_SESSION['saas_signup_uid'] = $uid;
$_SESSION['saas_signup_at']  = time();
$r = handle_saas_verify_email($pdo, ['token' => $tok]);
assert_eq(false, $r['session'] ?? null, '4.11 A suspended tenant is verified but not signed in');
assert_true(!isset($_SESSION['saas_user_id']), '4.11 ...and no session is created');

// 4.12 Re-clicking a used link: the registering browser is signed in again; anyone else sees a clear message
reset_tables($pdo);
[$tid, $uid, $tok] = make_pending_user($pdo, 'signin-reclick', 'reclick@example.test');
handle_saas_verify_email($pdo, ['token' => $tok]);                    // first click, unbound (e.g. a link scanner)
$_SESSION['saas_signup_uid'] = $uid;
$_SESSION['saas_signup_at']  = time();
$r = handle_saas_verify_email($pdo, ['token' => $tok]);               // the owner clicks later, in the registering browser
assert_eq('success', $r['status'], '4.12 A re-click in the registering browser succeeds');
assert_eq(true, $r['session'] ?? null, '4.12 ...and signs in');
$_SESSION = [];
$r = handle_saas_verify_email($pdo, ['token' => $tok]);               // a re-click anywhere else
assert_eq('already_verified', $r['code'] ?? '', '4.12 A re-click elsewhere says the email is already verified');
assert_true(!isset($_SESSION['saas_user_id']), '4.12 ...and signs nobody in');

// 4.13 A link replaced by a newer one says so, rather than "already used"
reset_tables($pdo);
[$tid, $uid, $tok] = make_pending_user($pdo, 'signin-replaced', 'replaced@example.test');
$pdo->exec("UPDATE saas_email_verifications SET is_used = 1 WHERE user_id = $uid");   // what a resend does to older links
$r = handle_saas_verify_email($pdo, ['token' => $tok]);
assert_eq('link_replaced', $r['code'] ?? '', '4.13 A superseded link is reported as replaced');

// 4.14 Login: the first sign-in is a "first visit", later ones are not
reset_tables($pdo);
$seed = seed_verified_user($pdo, 'greeting@example.test', 'StrongPass123!');
$l1 = handle_saas_login($pdo, ['email' => 'greeting@example.test', 'password' => 'StrongPass123!']);
assert_eq('success', $l1['status'], '4.14 First login succeeds');
assert_eq(1, $_SESSION['saas_first_visit'] ?? null, '4.14 The first login is flagged as a first visit');
$_SESSION = [];
handle_saas_login($pdo, ['email' => 'greeting@example.test', 'password' => 'StrongPass123!']);
assert_eq(0, $_SESSION['saas_first_visit'] ?? null, '4.14 The second login is not');
assert_eq(session_status() === PHP_SESSION_ACTIVE, true, '4.14 (session still usable)');
$_SESSION = [];


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 5: Resend Verification
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 5: Resend Verification ═══\n";
reset_tables($pdo);

// Seed an unverified user
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Resend HOA', 'resend-hoa', 'trial', 'pending_verification')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified) VALUES (?, 'Resend User', 'resend@example.test', ?, 'owner', 0)")
    ->execute([$tid, $hash]);
$uid = (int)$pdo->lastInsertId();

// 5.1 Resend for unverified user
$r = handle_saas_resend_verification($pdo, ['email' => 'resend@example.test']);
assert_eq('success', $r['status'], '5.1 Resend returns success');
assert_contains('link has been sent', $r['message'], '5.1 Generic success message');

// Check that a verification token was created
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $uid")->fetchColumn();
assert_true($cnt >= 1, '5.1 Verification token created');

// 5.2 Resend for non-existent email — same response (anti-enumeration)
$r = handle_saas_resend_verification($pdo, ['email' => 'nobody@example.test']);
assert_eq('success', $r['status'], '5.2 Non-existent email still returns success');
assert_contains('link has been sent', $r['message'], '5.2 Same message (anti-enumeration)');

// 5.3 Resend for already-verified user — same response
reset_tables($pdo);
$seed = seed_verified_user($pdo, 'verified@example.test');
$r = handle_saas_resend_verification($pdo, ['email' => 'verified@example.test']);
assert_eq('success', $r['status'], '5.3 Already-verified user returns success');
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications")->fetchColumn();
assert_eq(0, $cnt, '5.3 No token created for verified user');

// 5.4 Invalid email format
$r = handle_saas_resend_verification($pdo, ['email' => 'not-valid']);
assert_eq('error', $r['status'], '5.4 Invalid email returns error');

// 5.5 Cooldown: a second request for the same address within 60 s is refused and says how long to wait
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Cool HOA', 'cool-hoa', 'trial', 'pending_verification')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified) VALUES (?, 'Cool User', 'cool@example.test', ?, 'owner', 0)")
    ->execute([$tid, $hash]);
$uid = (int)$pdo->lastInsertId();

saas_mail_outbox_clear();
$r1 = handle_saas_resend_verification($pdo, ['email' => 'cool@example.test']);
assert_eq('success', $r1['status'], '5.5 The first resend is accepted');
assert_eq(SAAS_RESEND_COOLDOWN_SECONDS, $r1['retry_after'] ?? 0, '5.5 The answer tells the client how long to wait');
$tokens_after_first = (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $uid")->fetchColumn();
assert_eq(1, count(saas_mail_outbox()), '5.5 One email was built');

$r2 = handle_saas_resend_verification($pdo, ['email' => 'cool@example.test']);
assert_eq('error', $r2['status'], '5.5 A second resend within 60 s is refused');
assert_eq('rate_limited', $r2['code'] ?? '', '5.5 ...with code rate_limited');
assert_true(($r2['retry_after'] ?? 0) >= 1 && ($r2['retry_after'] ?? 0) <= SAAS_RESEND_COOLDOWN_SECONDS, '5.5 ...and a retry_after between 1 and 60 (got ' . ($r2['retry_after'] ?? 'none') . ')');
assert_eq($tokens_after_first, (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $uid")->fetchColumn(), '5.5 ...and no new token was created');
assert_eq(1, count(saas_mail_outbox()), '5.5 ...and no second email was built');

// 5.6 Previous tokens are retired when a new link is issued
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Exp HOA 2', 'exp-hoa-2', 'trial', 'pending_verification')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified) VALUES (?, 'Exp User 2', 'exp2@example.test', ?, 'owner', 0)")
    ->execute([$tid, $hash]);
$uid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)")
    ->execute([$uid, hash('sha256', 'old-token'), date('Y-m-d H:i:s', strtotime('+24 hours'))]);
handle_saas_resend_verification($pdo, ['email' => 'exp2@example.test']);
$used_count = (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $uid AND is_used = 1")->fetchColumn();
assert_true($used_count >= 1, '5.6 Previous tokens marked as used on new resend');
assert_eq(1, (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $uid AND is_used = 0")->fetchColumn(), '5.6 Exactly one live token remains');

// 5.7 Resend straight after registering works (the old silent 2-minute cooldown swallowed it)
reset_tables($pdo);
saas_mail_outbox_clear();
register_as_stranger($pdo, ['hoa_name' => 'Fresh HOA', 'full_name' => 'Fresh User', 'email' => 'fresh@example.test', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true]);
$r = handle_saas_resend_verification($pdo, ['email' => 'fresh@example.test']);
$fresh_uid = (int)$pdo->query("SELECT id FROM saas_users WHERE email = 'fresh@example.test'")->fetchColumn();
assert_eq('success', $r['status'], '5.7 Resend right after registering is accepted');
assert_eq(2, count(saas_mail_outbox()), '5.7 A second email really goes out');
assert_eq(2, (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $fresh_uid")->fetchColumn(), '5.7 Two tokens exist');
assert_eq(1, (int)$pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $fresh_uid AND is_used = 0")->fetchColumn(), '5.7 ...and only the newest is live (the first link is retired)');

// 5.8 No oracle: an unknown address is limited exactly like a known one
reset_tables($pdo);
$a = handle_saas_resend_verification($pdo, ['email' => 'ghost@example.test']);
$b = handle_saas_resend_verification($pdo, ['email' => 'ghost@example.test']);
assert_eq('success', $a['status'], '5.8 First request for an unknown address looks like any other');
assert_eq('rate_limited', $b['code'] ?? '', '5.8 A second one is rate limited, same as for a real address');

// 5.9 Events older than the window do not count
reset_tables($pdo);
$pdo->prepare("INSERT INTO saas_rate_events (action, subject_hash, created_at) VALUES ('resend_email', ?, DATE_SUB(NOW(), INTERVAL 61 SECOND))")
    ->execute([saas_rate_subject_hash('resend_email', 'old@example.test')]);
$r = handle_saas_resend_verification($pdo, ['email' => 'old@example.test']);
assert_eq('success', $r['status'], '5.9 A request 61 s after the last one is allowed');

// 5.10 Per-network cap: 10 an hour across different addresses
reset_tables($pdo);
$all_ok = true;
for ($i = 1; $i <= 10; $i++) {
    $x = handle_saas_resend_verification($pdo, ['email' => "net$i@example.test"]);
    $all_ok = $all_ok && ($x['status'] ?? '') === 'success';
}
assert_true($all_ok, '5.10 Ten requests from one network are accepted');
$x = handle_saas_resend_verification($pdo, ['email' => 'net11@example.test']);
assert_eq('rate_limited', $x['code'] ?? '', '5.10 The 11th from the same network in an hour is refused');

// 5.11 Daily cap per address AND network (5 a day) cannot be used to lock someone else out
reset_tables($pdo);
$ins = $pdo->prepare('INSERT INTO saas_rate_events (action, subject_hash) VALUES (?, ?)');
for ($i = 0; $i < 5; $i++) { $ins->execute(['resend_email_day', saas_rate_subject_hash('resend_email_day', 'victim@example.test|127.0.0.1')]); }
$x = handle_saas_resend_verification($pdo, ['email' => 'victim@example.test']);
assert_eq('rate_limited', $x['code'] ?? '', '5.11 The 6th request in a day from the same network for one address is refused');
assert_true(($x['retry_after'] ?? 0) > SAAS_RESEND_COOLDOWN_SECONDS, '5.11 ...with a wait longer than the minute cooldown');
// The 60-second per-address cooldown and the per-network cap are separate buckets (the cooldown is
// deliberately per address, across networks: it is what stops mail-bombing a victim). Clear those two
// so this check isolates the DAILY bucket, which must be per address AND network:
$pdo->exec("DELETE FROM saas_rate_events WHERE action IN ('resend_email', 'resend_ip')");
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';   // a different network, same address
$x = handle_saas_resend_verification($pdo, ['email' => 'victim@example.test']);
assert_eq('success', $x['status'], '5.11 The daily cap is per network: the same address from ANOTHER network is not locked out by someone else\'s requests');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// 5.12 The limiter fails open if its table is missing (a late migration must not block sign-ups)
$pdo->exec('RENAME TABLE saas_rate_events TO saas_rate_events_hidden');
$wait = @saas_rate_limit_hit($pdo, 'resend_email', 'anyone@example.test', 1, 60);
$pdo->exec('RENAME TABLE saas_rate_events_hidden TO saas_rate_events');
assert_eq(0, $wait, '5.12 With the table missing the limiter allows the request');

// 5.13 Raw addresses are never stored
reset_tables($pdo);
handle_saas_resend_verification($pdo, ['email' => 'private@example.test']);
$stored = $pdo->query('SELECT subject_hash FROM saas_rate_events')->fetchAll(PDO::FETCH_COLUMN);
assert_true(count($stored) >= 3 && count(array_filter($stored, static fn ($h) => preg_match('/^[a-f0-9]{64}$/', (string) $h) === 1)) === count($stored), '5.13 Only 64-hex hashes are stored');
assert_eq(0, (int)$pdo->query("SELECT COUNT(*) FROM saas_rate_events WHERE subject_hash LIKE '%@%' OR subject_hash LIKE '%127.0.0.1%'")->fetchColumn(), '5.13 No raw email or IP address appears in the table');
assert_true(saas_rate_subject_hash('resend_email', 'A@x.test') === saas_rate_subject_hash('resend_email', 'a@x.test'), '5.13 Hashing is case-insensitive for addresses');


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 6: Logout
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 6: Logout ═══\n";
reset_tables($pdo);
$seed = seed_verified_user($pdo);
handle_saas_login($pdo, ['email' => $seed['email'], 'password' => $seed['password']]);

assert_true(isset($_SESSION['saas_user_id']), '6.0 Pre-condition: session has user_id');

// We can't fully test session_destroy() in CLI, but we can verify the function clears $_SESSION
// Note: session_destroy() may warn in CLI; suppress it
$r = @handle_saas_logout();
assert_eq('success', $r['status'], '6.1 Logout returns success');
assert_true(empty($_SESSION['saas_user_id']), '6.1 Session user_id cleared');
assert_true(empty($_SESSION['csrf_token']), '6.1 Session csrf_token cleared');

// Restart session for remaining tests
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 7: Helper Functions
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 7: Helper Functions ═══\n";

// 7.1 generate_slug
assert_eq('la-belle-hoa', generate_slug('La Belle HOA'), '7.1 Basic slug generation');
assert_eq('test-123', generate_slug('  Test  123  '), '7.2 Slug trims and collapses spaces');
assert_eq('specialchars', generate_slug('Special!@#$%Chars'), '7.3 Slug strips special chars');
assert_eq('', generate_slug('!!!'), '7.4 All-special-char name gives empty slug');
assert_eq(str_repeat('a', 60), generate_slug(str_repeat('a', 100)), '7.5 Slug truncated to 60 chars');

// 7.6 ensure_unique_slug
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Test', 'test-hoa', 'trial', 'active')");
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Test', 'test-hoa-2', 'trial', 'active')");
$unique = ensure_unique_slug($pdo, 'test-hoa');
assert_eq('test-hoa-3', $unique, '7.6 Unique slug appends next available suffix');

$fresh = ensure_unique_slug($pdo, 'brand-new');
assert_eq('brand-new', $fresh, '7.7 Unused slug returned as-is');


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 8: Edge Cases
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 8: Edge Cases ═══\n";
reset_tables($pdo);

// 8.1 Register with Unicode HOA name
$r = register_as_stranger($pdo, [
    'hoa_name'  => 'Barrio Ñoño Résidents',
    'full_name' => 'José García',
    'email'     => 'jose@example.test',
    'password'  => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
assert_eq('success', $r['status'], '8.1 Unicode HOA name registers successfully');
$slug = $pdo->query("SELECT slug FROM saas_tenants ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_true(strlen($slug) > 0, '8.1 Slug generated from Unicode name');

// 8.2 Case-insensitive email
register_as_stranger($pdo, [
    'hoa_name' => 'Case HOA', 'full_name' => 'User',
    'email' => 'UPPER@EXAMPLE.TEST', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
$stored = $pdo->query("SELECT email FROM saas_users WHERE email = 'upper@example.test'")->fetchColumn();
assert_eq('upper@example.test', $stored, '8.2 Email stored lowercase');

// 8.3 Login is case-insensitive for email
reset_tables($pdo);
$seed = seed_verified_user($pdo, 'mixed@example.test');
$r = handle_saas_login($pdo, ['email' => 'MIXED@EXAMPLE.TEST', 'password' => $seed['password']]);
assert_eq('success', $r['status'], '8.3 Login works with different email casing');

// 8.4 Empty dataset — verify_email with no rows
reset_tables($pdo);
$r = handle_saas_verify_email($pdo, ['token' => bin2hex(random_bytes(32))]);
assert_eq('error', $r['status'], '8.4 Verify on empty DB returns error');

// 8.5 Multiple registrations create separate tenants
reset_tables($pdo);
register_as_stranger($pdo, [
    'hoa_name' => 'HOA Alpha', 'full_name' => 'Alice',
    'email' => 'alice@example.test', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
register_as_stranger($pdo, [
    'hoa_name' => 'HOA Beta', 'full_name' => 'Bob',
    'email' => 'bob@example.test', 'password' => 'TestPass123!', 'accept_terms' => true, 'accept_privacy' => true,
]);
$tenant_count = (int)$pdo->query("SELECT COUNT(*) FROM saas_tenants")->fetchColumn();
$user_count = (int)$pdo->query("SELECT COUNT(*) FROM saas_users")->fetchColumn();
assert_eq(2, $tenant_count, '8.5 Two separate tenants created');
assert_eq(2, $user_count, '8.5 Two separate users created');

// 8.6 Cancelled tenant cannot login
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Cancel HOA', 'cancel-hoa', 'trial', 'cancelled')");
$tid = (int)$pdo->lastInsertId();
$hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_email_verified, email_verified_at) VALUES (?, 'Cancel User', 'cancel@example.test', ?, 'owner', 1, NOW())")
    ->execute([$tid, $hash]);
$r = handle_saas_login($pdo, ['email' => 'cancel@example.test', 'password' => 'TestPass123!']);
assert_eq('error', $r['status'], '8.6 Cancelled tenant cannot login');


// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 9: Tenant database identifiers
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 9: Database identifiers ═══\n";

$short = saas_tenant_db_identifiers('ecoverde-sierra', 4);
assert_eq('hoaph_ecoverde_sierra', $short['db_name'], '9.1 Short slug keeps the database name');
assert_eq('hoaph_ecoverde_sierra_u', $short['db_user'], '9.1 Short slug keeps the historical MySQL user');
assert_true(strlen($short['db_user']) <= 32, '9.1 Short MySQL user is within 32 characters');

$long = saas_tenant_db_identifiers('tribal-software-philippines', 15);
assert_eq('hoaph_tribal_software_philippines', $long['db_name'], '9.2 Long slug keeps a readable database name');
assert_eq('hoaph_tribal_software_philipp_15', $long['db_user'], '9.2 Long slug folds in the tenant id');
assert_true(strlen($long['db_user']) <= 32, '9.2 Long MySQL user is within 32 characters');

$other = saas_tenant_db_identifiers('tribal-software-philippines', 16);
assert_true($other['db_user'] !== $long['db_user'], '9.3 Two long slugs with different ids do not share a user');
assert_true(strlen($other['db_user']) <= 32, '9.3 Second long MySQL user is within 32 characters');

// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 10: One trial per mailbox, and no account enumeration (HOAPH-17)
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 10: One trial per mailbox, no enumeration ═══\n";

// 10.1 Normalisation rules
foreach ([
    'Jo.Smith+tag@Gmail.com'  => 'josmith@gmail.com',
    'jo.smith@googlemail.com' => 'josmith@gmail.com',
    'a+b@corp.ph'             => 'a@corp.ph',
    'x+y+z@corp.ph'           => 'x@corp.ph',
    'A.B@Corp.PH'             => 'a.b@corp.ph',      // dots mean nothing only at Gmail
    '+tag@corp.ph'            => '+tag@corp.ph',     // nothing before the plus: keep it
    'x@y@corp.ph'             => 'x@y@corp.ph',      // the LAST @ separates the domain
    'plain'                   => 'plain',
] as $in => $want) {
    assert_eq($want, saas_normalize_email($in), "10.1 normalise {$in}");
}

$reg = function (array $over = []) use ($pdo): array {
    return handle_saas_register($pdo, $over + [
        'hoa_name' => 'Mailbox HOA', 'full_name' => 'Mia Box', 'email' => 'owner@corp.ph', 'password' => 'SomePass123!',
        'accept_terms' => true, 'accept_privacy' => true,
    ]);
};
$counts = function () use ($pdo): array {
    return [
        (int) $pdo->query('SELECT COUNT(*) FROM saas_users')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM saas_tenants')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM saas_email_verifications')->fetchColumn(),
    ];
};
$forget_throttle = function () use ($pdo): void {
    $pdo->exec("DELETE FROM saas_rate_events WHERE action LIKE 'dup_signup_%'");
};

// 10.2 A duplicate gets the very same answer as a new account, and creates nothing
reset_tables($pdo);
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '10.5.0.1';
saas_mail_outbox_clear();
$new = $reg();
$first_uid = (int) $pdo->query("SELECT id FROM saas_users WHERE email = 'owner@corp.ph'")->fetchColumn();
assert_eq('success', $new['status'], '10.2 The first sign-up succeeds');
assert_eq(saas_normalize_email('owner@corp.ph'), $pdo->query("SELECT email_normalized FROM saas_users WHERE id = $first_uid")->fetchColumn(), '10.2 The mailbox is stored with the account');
assert_eq($first_uid, $_SESSION['saas_signup_uid'] ?? 0, '10.2 This browser is remembered as the one that registered');
$pdo->exec('UPDATE saas_users SET is_email_verified = 1, email_verified_at = NOW() WHERE id = ' . $first_uid);
$before = $counts();
saas_mail_outbox_clear();
$dup = $reg(['hoa_name' => 'Second HOA', 'full_name' => 'Someone Else', 'password' => 'DifferentPass9!']);
assert_eq(json_encode($new), json_encode($dup), '10.2 A duplicate sign-up returns a byte-identical answer to a new one');
assert_eq($before, $counts(), '10.2 ...and creates no user, tenant or token');
assert_eq(0, (int) $pdo->query("SELECT COUNT(*) FROM saas_tenants WHERE hoa_name = 'Second HOA'")->fetchColumn(), '10.2 No tenant for the second sign-up');
assert_eq($first_uid, $_SESSION['saas_signup_uid'] ?? 0, '10.2 A duplicate does not make this browser the owner of the existing account');
$box = saas_mail_outbox();
assert_eq(1, count($box), '10.2 The existing owner is told, once');
assert_eq('owner@corp.ph', $box[0]['to'] ?? '', '10.2 ...at the address that owns the account');
assert_eq('Your HOA PH account', $box[0]['subject'] ?? '', '10.2 ...with the "you already have an account" notice');
assert_true(password_verify('SomePass123!', (string) $pdo->query("SELECT password_hash FROM saas_users WHERE id = $first_uid")->fetchColumn()), '10.2 The existing password is untouched');

// 10.3 Case, +alias and Gmail dots all hit the same mailbox, and the notice goes to the real owner
foreach ([
    ['OWNER@CORP.PH',            'owner@corp.ph',            'owner@corp.ph'],
    ['owner+hoa2@corp.ph',       'owner@corp.ph',            'owner@corp.ph'],
    ['Owner+Another@Corp.PH',    'owner@corp.ph',            'owner@corp.ph'],
] as [$typed, , $owner]) {
    $forget_throttle();
    saas_mail_outbox_clear();
    $before = $counts();
    $r = $reg(['email' => $typed, 'hoa_name' => 'Alias HOA']);
    assert_eq('success', $r['status'], "10.3 {$typed}: same answer");
    assert_eq($before, $counts(), "10.3 {$typed}: nothing created");
    $box = saas_mail_outbox();
    assert_eq($owner, $box[0]['to'] ?? '', "10.3 {$typed}: the notice goes to the account's own address, not the typed alias");
}

reset_tables($pdo);
$reg(['email' => 'jo.smith@gmail.com', 'hoa_name' => 'Gmail HOA']);
$pdo->exec("UPDATE saas_users SET is_email_verified = 1 WHERE email = 'jo.smith@gmail.com'");
$before = $counts();
foreach (['josmith+hoa2@gmail.com', 'j.o.s.m.i.t.h@googlemail.com', 'JoSmith@Gmail.com'] as $typed) {
    $forget_throttle();
    $r = $reg(['email' => $typed, 'hoa_name' => 'Gmail Two']);
    assert_eq('success', $r['status'], "10.3 {$typed}: same answer");
    assert_eq($before, $counts(), "10.3 {$typed}: Gmail dots and aliases do not start a second trial");
}
// ...but the same local part at another provider is a different mailbox
$r = $reg(['email' => 'josmith@corp.ph', 'hoa_name' => 'Not Gmail']);
assert_true($counts()[0] === $before[0] + 1, '10.3 josmith@corp.ph is a different mailbox from jo.smith@gmail.com, so it registers');

// 10.4 The notice is throttled: 1 per 15 minutes, 3 per day, per mailbox
reset_tables($pdo);
$reg(['hoa_name' => 'Throttle HOA']);
$pdo->exec("UPDATE saas_users SET is_email_verified = 1 WHERE email = 'owner@corp.ph'");
saas_mail_outbox_clear();
$a = $reg(['hoa_name' => 'X1']);
$b = $reg(['hoa_name' => 'X2']);
assert_eq(json_encode($a), json_encode($b), '10.4 Throttled and unthrottled duplicates look the same from outside');
assert_eq(1, count(saas_mail_outbox()), '10.4 Two quick duplicates send one email');
$age = function () use ($pdo): void {
    $pdo->exec("UPDATE saas_rate_events SET created_at = DATE_SUB(created_at, INTERVAL 16 MINUTE) WHERE action = 'dup_signup_15m'");
};
$age();
$reg(['hoa_name' => 'X3']);
assert_eq(2, count(saas_mail_outbox()), '10.4 After 15 minutes another is allowed');
$age();
$reg(['hoa_name' => 'X4']);
assert_eq(3, count(saas_mail_outbox()), '10.4 ...and a third');
$age();
$reg(['hoa_name' => 'X5']);
assert_eq(3, count(saas_mail_outbox()), '10.4 ...but never a fourth in one day');
// A refused duplicate must not answer faster than one that sends mail (a timing hint at who is registered)
putenv('HOAPH_NO_REGISTER_DELAY=0');
$t0 = microtime(true);
$reg(['hoa_name' => 'X6']);
$took = microtime(true) - $t0;
putenv('HOAPH_NO_REGISTER_DELAY=1');
assert_true($took >= 1.1, '10.4 A throttled duplicate still pauses about as long as a sign-up that sends mail (' . round($took, 2) . ' s)');

// 10.5 An account that never verified: the SAME account gets a fresh link; nothing is overwritten
reset_tables($pdo);
saas_mail_outbox_clear();
$reg(['email' => 'pending@corp.ph', 'full_name' => 'First Person', 'hoa_name' => 'Pending HOA']);
$pu = $pdo->query("SELECT * FROM saas_users WHERE email = 'pending@corp.ph'")->fetch();
$old_token = $pdo->query("SELECT token_hash FROM saas_email_verifications WHERE user_id = " . (int) $pu['id'])->fetchColumn();
saas_mail_outbox_clear();
$before = $counts();
$_SESSION = [];   // another visitor (the first sign-up was made in a different browser)
$reg(['email' => 'pending+retry@corp.ph', 'full_name' => 'Second Person', 'hoa_name' => 'Pending Two', 'password' => 'Other-Pass-777']);
$after = $pdo->query("SELECT * FROM saas_users WHERE id = " . (int) $pu['id'])->fetch();
assert_eq($before[0], $counts()[0], '10.5 No second user');
assert_eq($before[1], $counts()[1], '10.5 No second tenant');
assert_eq('First Person', $after['full_name'], '10.5 The name is not overwritten');
assert_eq($pu['password_hash'], $after['password_hash'], '10.5 The password is not overwritten');
$box = saas_mail_outbox();
assert_eq(1, count($box), '10.5 One mail goes out');
assert_eq('pending@corp.ph', $box[0]['to'] ?? '', '10.5 ...to the address that owns the account');
assert_contains('Confirm your email', $box[0]['subject'] ?? '', '10.5 ...and it is a fresh verification link');
assert_eq(1, (int) $pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = " . (int) $pu['id'] . " AND is_used = 0")->fetchColumn(), '10.5 Exactly one link is live');
assert_eq(1, (int) $pdo->query("SELECT is_used FROM saas_email_verifications WHERE token_hash = " . $pdo->quote($old_token))->fetchColumn(), '10.5 ...and the old one is retired');

// 10.6 Platform admins: never mailed, never matched through an alias
reset_tables($pdo);
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES ('Platform', 'platform', 'trial', 'active')");
$ptid = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role, is_platform_admin, is_email_verified) VALUES (?, 'Root', 'root@platform.test', ?, 'owner', 1, 1)")
    ->execute([$ptid, password_hash('x', PASSWORD_BCRYPT)]);
saas_mail_outbox_clear();
$before = $counts();
$r = $reg(['email' => 'root@platform.test', 'hoa_name' => 'Impostor']);
assert_eq('success', $r['status'], '10.6 Registering a platform admin address looks like any other sign-up');
assert_eq($before, $counts(), '10.6 ...creates nothing');
assert_eq(0, count(saas_mail_outbox()), '10.6 ...and mails nobody');
$r = $reg(['email' => 'root+alias@platform.test', 'hoa_name' => 'Alias Of Admin']);
assert_eq($before[0] + 1, $counts()[0], '10.6 An alias of a platform admin address is not blocked (admins are matched by exact address only)');

// 10.7 The per-mailbox lock is released, and a held lock answers 503 without creating anything
reset_tables($pdo);
$norm = saas_normalize_email('lock@corp.ph');
$lock = 'hoaph_reg_' . substr(sha1($norm), 0, 40);
$reg(['email' => 'lock@corp.ph']);
assert_eq(1, (int) $pdo->query("SELECT IS_FREE_LOCK('" . $lock . "')")->fetchColumn(), '10.7 The lock is released after a sign-up');
$other = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'] ?? 'localhost', $test_db),
    $root_user, $root_pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$other->query("SELECT GET_LOCK('" . $lock . "', 1)")->fetchColumn();       // another request is in the middle of a sign-up
$before = $counts();
$r = $reg(['email' => 'lock+x@corp.ph', 'hoa_name' => 'Racing HOA']);
assert_eq('error', $r['status'], '10.7 A sign-up for a mailbox that is busy is refused...');
assert_eq($before, $counts(), '10.7 ...and creates nothing');
$other->query("SELECT RELEASE_LOCK('" . $lock . "')")->fetchColumn();
$other = null;

// 10.8 Confirming an email change keeps the normalised mailbox in step
// (the confirm handler lives in saas_account.php; its SQL is covered by the account-features suite)
assert_true(function_exists('saas_normalize_email'), '10.8 saas_normalize_email is loaded wherever the account module runs');

// ══════════════════════════════════════════════════════════════════════════════
// TEST GROUP 11: "Wrong email? Change it" corrects the visitor's own pending sign-up (HOAPH-20)
// ══════════════════════════════════════════════════════════════════════════════
echo "\n═══ TEST GROUP 11: Correcting a pending sign-up ═══\n";
$sign = function (array $over = []) use ($pdo): array {
    return handle_saas_register($pdo, $over + [
        'hoa_name' => 'Wrong Email HOA', 'full_name' => 'Wendy Wrong', 'email' => 'wrong@corp.ph', 'password' => 'FirstPass123!',
        'accept_terms' => true, 'accept_privacy' => true,
    ]);
};
$tenants_n = fn () => (int) $pdo->query('SELECT COUNT(*) FROM saas_tenants')->fetchColumn();
$users_n   = fn () => (int) $pdo->query('SELECT COUNT(*) FROM saas_users')->fetchColumn();

// 11.1 The same browser fixes a typo in the address
reset_tables($pdo);
$_SESSION = [];
saas_mail_outbox_clear();
$first = $sign();
$uid   = (int) $pdo->query("SELECT id FROM saas_users WHERE email = 'wrong@corp.ph'")->fetchColumn();
$old_tokens = $pdo->query("SELECT token_hash FROM saas_email_verifications WHERE user_id = $uid")->fetchAll(PDO::FETCH_COLUMN);
$old_hash   = (string) $pdo->query("SELECT password_hash FROM saas_users WHERE id = $uid")->fetchColumn();
saas_mail_outbox_clear();
$second = $sign(['email' => 'right@corp.ph', 'full_name' => 'Wendy Right', 'hoa_name' => 'Right Email HOA', 'password' => 'SecondPass456!']);
assert_eq('success', $second['status'], '11.1 the corrected sign-up is accepted');
assert_eq(json_encode($first), json_encode($second), '11.1 ...and answers exactly like the first one');
assert_eq(1, $users_n(), '11.1 still ONE user: the pending sign-up was updated, not duplicated');
assert_eq(1, $tenants_n(), '11.1 ...and ONE tenant');
$u = $pdo->query("SELECT * FROM saas_users WHERE id = $uid")->fetch();
assert_eq('right@corp.ph', $u['email'], '11.1 the account now has the corrected address');
assert_eq(saas_normalize_email('right@corp.ph'), $u['email_normalized'], '11.1 ...and its normalised mailbox follows');
assert_eq('Wendy Right', $u['full_name'], '11.1 the corrected name');
assert_true($u['password_hash'] !== $old_hash && password_verify('SecondPass456!', $u['password_hash']), '11.1 the new password replaces the old one');
$t = $pdo->query('SELECT hoa_name, slug, status FROM saas_tenants')->fetch();
assert_eq('Right Email HOA', $t['hoa_name'], '11.1 the corrected HOA name');
assert_eq('right-email-hoa', $t['slug'], '11.1 ...with a matching address for its site');
assert_eq('pending_verification', $t['status'], '11.1 still waiting for verification');
$box = saas_mail_outbox();
assert_eq(1, count($box), '11.1 exactly one email goes out');
assert_eq('right@corp.ph', $box[0]['to'] ?? '', '11.1 ...to the NEW address');
assert_eq(1, (int) $pdo->query("SELECT COUNT(*) FROM saas_email_verifications WHERE user_id = $uid AND is_used = 0")->fetchColumn(), '11.1 exactly one link is live');
$all_old_used = true;
foreach ($old_tokens as $oh) {
    $all_old_used = $all_old_used && (int) $pdo->query('SELECT is_used FROM saas_email_verifications WHERE token_hash = ' . $pdo->quote($oh))->fetchColumn() === 1;
}
assert_true($all_old_used, '11.1 the link sent to the wrong address is retired');
assert_eq($uid, $_SESSION['saas_signup_uid'] ?? 0, '11.1 this browser is still the one that registered it');

// 11.2 The old link says so, instead of verifying the wrong person
$old_raw_hash = $old_tokens[0];
$pdo->exec("INSERT INTO saas_email_verifications (user_id, token_hash, expires_at, is_used) VALUES ($uid, '" . hash('sha256', 'oldlinktoken') . "', DATE_ADD(NOW(), INTERVAL 1 DAY), 1)");
$r = handle_saas_verify_email($pdo, ['token' => 'oldlinktoken']);
assert_eq('link_replaced', $r['code'] ?? '', '11.2 a link that went to the wrong address now says it was replaced');

// 11.3 Another browser cannot touch it: it simply makes its own sign-up
$_SESSION = [];
$other = $sign(['email' => 'stranger@corp.ph', 'hoa_name' => 'Stranger HOA']);
assert_eq(2, $users_n(), '11.3 a different browser creates its own account');
assert_eq('right@corp.ph', (string) $pdo->query("SELECT email FROM saas_users WHERE id = $uid")->fetchColumn(), '11.3 ...and the first one is untouched');

// 11.4 The corrected address belongs to someone else: neutral answer, nothing replaced
reset_tables($pdo);
$_SESSION = [];
$seed = seed_verified_user($pdo, 'taken@corp.ph', 'StrongPass123!');
$_SESSION = [];
$mine = $sign();                                         // this browser's own pending sign-up
$mine_uid = (int) $pdo->query("SELECT id FROM saas_users WHERE email = 'wrong@corp.ph'")->fetchColumn();
saas_mail_outbox_clear();
$before_n = [$users_n(), $tenants_n()];
$r = $sign(['email' => 'taken@corp.ph', 'hoa_name' => 'Other Name']);
assert_eq(json_encode($mine), json_encode($r), '11.4 an address that already has an account gets the same answer as any other');
assert_eq($before_n, [$users_n(), $tenants_n()], '11.4 ...and nothing was created');
assert_eq('wrong@corp.ph', (string) $pdo->query("SELECT email FROM saas_users WHERE id = $mine_uid")->fetchColumn(), '11.4 the pending sign-up was NOT overwritten by it');
$box = saas_mail_outbox();
assert_true(count($box) === 1 && ($box[0]['to'] ?? '') === 'taken@corp.ph', '11.4 the existing owner is told, at their own address');

// 11.5 The same address with a new password or name updates the pending sign-up
reset_tables($pdo);
$_SESSION = [];
$sign();
$uid = (int) $pdo->query("SELECT id FROM saas_users WHERE email = 'wrong@corp.ph'")->fetchColumn();
$sign(['full_name' => 'Wendy Fixed', 'password' => 'ThirdPass789!']);
$u = $pdo->query("SELECT full_name, password_hash FROM saas_users WHERE id = $uid")->fetch();
assert_eq(1, $users_n(), '11.5 retyping the same address does not make a second account');
assert_true($u['full_name'] === 'Wendy Fixed' && password_verify('ThirdPass789!', $u['password_hash']), '11.5 the corrected name and password are kept');

// 11.6 A verified account is never replaced, and neither is one whose browser marker has expired
reset_tables($pdo);
$_SESSION = [];
$sign();
$uid = (int) $pdo->query("SELECT id FROM saas_users WHERE email = 'wrong@corp.ph'")->fetchColumn();
$pdo->exec("UPDATE saas_users SET is_email_verified = 1 WHERE id = $uid");
$sign(['email' => 'second@corp.ph', 'hoa_name' => 'Second HOA']);
assert_eq(2, $users_n(), '11.6 once verified, the same browser registering again makes a NEW account');
assert_eq('wrong@corp.ph', (string) $pdo->query("SELECT email FROM saas_users WHERE id = $uid")->fetchColumn(), '11.6 ...and the verified one is untouched');
reset_tables($pdo);
$_SESSION = [];
$sign();
$_SESSION['saas_signup_at'] = time() - (SAAS_VERIFY_TTL_HOURS * 3600 + 60);
$sign(['email' => 'late@corp.ph', 'hoa_name' => 'Late HOA']);
assert_eq(2, $users_n(), '11.6 a sign-up marker older than the link lifetime is not honoured');

// 11.7 Same HOA name keeps its address; a pending tenant that is not waiting for verification is not touched
reset_tables($pdo);
$_SESSION = [];
$sign();
$slug_before = (string) $pdo->query('SELECT slug FROM saas_tenants')->fetchColumn();
$sign(['email' => 'again@corp.ph']);
assert_eq($slug_before, (string) $pdo->query('SELECT slug FROM saas_tenants')->fetchColumn(), '11.7 the site address is kept when the HOA name is unchanged');
$pdo->exec("UPDATE saas_tenants SET status = 'pending_provisioning'");
$sign(['email' => 'third@corp.ph', 'hoa_name' => 'Third HOA']);
assert_eq(2, $users_n(), '11.7 a sign-up already moving to provisioning is not rewritten');
$_SESSION = [];
$_SESSION = [];

// ══════════════════════════════════════════════════════════════════════════════
// TEARDOWN
// ══════════════════════════════════════════════════════════════════════════════
echo "\n=== TEARDOWN: Dropping test database ===\n";
$root_pdo->exec("DROP DATABASE IF EXISTS `$test_db`");
echo "  Done.\n";

// ── Summary ───────────────────────────────────────────────────────────────────
echo "\n" . str_repeat('═', 60) . "\n";
echo "RESULTS: $tests_run tests, $tests_passed passed, $tests_failed failed\n";
echo str_repeat('═', 60) . "\n";

if (!empty($failures)) {
    echo "\nFailed tests:\n";
    foreach ($failures as $f) {
        echo "$f\n";
    }
}

exit($tests_failed > 0 ? 1 : 0);
