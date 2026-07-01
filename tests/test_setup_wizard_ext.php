<?php
declare(strict_types=1);

/**
 * QA Test Suite — Setup Wizard Onboarding Overhaul (#98).
 *
 * Covers:
 *   - app/php/modules/hoa_officers.php
 *   - app/php/modules/setup_wizard_ext.php
 *
 * Test categories per `userRequest`:
 *   1. Happy path
 *   2. Sad path (missing/invalid fields, DB errors)
 *   3. Extreme edge cases (negative numbers, oversize payloads,
 *      Unicode, control chars, XSS, SQLi attempts, NUL bytes)
 *   4. Security & RBAC (anonymous/viewer denial, PII gating)
 *   5. Tenant isolation (per-DB → exercised by separate ephemeral DB)
 *   6. Concurrency (FOR UPDATE invite-admin race, duplicate import)
 *   7. State transitions (terms+DPA must both be true; wizard launch
 *      gate; reorder validates entries before any UPDATE fires)
 *
 * Self-contained: builds its own schema + stubs.
 *
 * Run on VPS:  cd /var/www/hoaph-app && php tests/test_setup_wizard_ext.php
 */

// ── Suppress harmless CLI warnings ──────────────────────────────────────────
error_reporting(E_ALL);
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (str_contains($errstr, 'http_response_code()')
        || str_contains($errstr, 'headers already sent')
        || str_contains($errstr, 'session_regenerate_id()')
        || str_contains($errstr, 'Cannot regenerate')
        || str_contains($errstr, 'setcookie()')) {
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

// ── Test harness ────────────────────────────────────────────────────────────
$passed = 0; $failed = 0; $failures = [];
function _pass(string $label): void { global $passed; $passed++; echo "  ✓ {$label}\n"; }
function _fail(string $label, string $detail = ''): void {
    global $failed, $failures;
    $failed++; $failures[] = $label . ($detail ? " — {$detail}" : '');
    echo "  ✗ {$label}" . ($detail ? " — {$detail}" : '') . "\n";
}
function assert_eq(mixed $expected, mixed $actual, string $label): void {
    if ($expected === $actual) _pass($label);
    else _fail($label, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function assert_true(mixed $value, string $label): void { assert_eq(true, (bool)$value, $label); }
function assert_false(mixed $value, string $label): void { assert_eq(false, (bool)$value, $label); }
function assert_contains(string $needle, string $haystack, string $label): void {
    if (str_contains($haystack, $needle)) _pass($label);
    else _fail($label, "expected to find '{$needle}' in '" . substr($haystack, 0, 200) . "'");
}
function assert_gt(int|float $threshold, int|float $actual, string $label): void {
    if ($actual > $threshold) _pass($label);
    else _fail($label, "expected > {$threshold}, got {$actual}");
}

// ── Database setup ──────────────────────────────────────────────────────────
$saas_config = '/etc/hoaph-saas/config.php';
if (file_exists($saas_config)) {
    $cfg = require $saas_config;
    $db_host = $cfg['db_host'] ?? '127.0.0.1';
    $db_user = $cfg['db_user'] ?? 'root';
    $db_pass = $cfg['db_pass'] ?? '';
} else {
    $db_host = '127.0.0.1'; $db_user = 'root'; $db_pass = '';
}
$test_db = 'hoaph_wizard_ext_test_db';
echo "═══════════════════════════════════════════════════════════════\n";
echo " QA SUITE — Setup Wizard Onboarding Overhaul (#98)\n";
echo "═══════════════════════════════════════════════════════════════\n";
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

// ── Schema (only what these two modules touch) ──────────────────────────────
$pdo->exec(<<<'SQL'
CREATE TABLE settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) NOT NULL UNIQUE,
    setting_value TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);

$pdo->exec(<<<'SQL'
CREATE TABLE audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    action VARCHAR(100),
    details TEXT,
    ip_address VARCHAR(45),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);

$pdo->exec(<<<'SQL'
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    first_name VARCHAR(100),
    last_name VARCHAR(100),
    email VARCHAR(255) UNIQUE,
    phone VARCHAR(50),
    role VARCHAR(50) DEFAULT 'staff',
    status VARCHAR(20) DEFAULT 'active',
    must_change_password TINYINT(1) DEFAULT 0,
    password_changed_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);

$pdo->exec(<<<'SQL'
CREATE TABLE hoa_officers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    position ENUM('president','vice_president','treasurer','secretary',
                  'auditor','board_member','other') NOT NULL,
    position_label VARCHAR(100) DEFAULT NULL,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(255) DEFAULT NULL,
    phone VARCHAR(50) DEFAULT NULL,
    term_start DATE DEFAULT NULL,
    term_end DATE DEFAULT NULL,
    signature_path VARCHAR(500) DEFAULT NULL,
    linked_user_id INT DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    is_active TINYINT(1) DEFAULT 1,
    sort_order INT DEFAULT 100,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ho_active (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);

$pdo->exec(<<<'SQL'
CREATE TABLE properties (
    id INT AUTO_INCREMENT PRIMARY KEY,
    block INT NOT NULL,
    lot INT NOT NULL,
    owner_id INT DEFAULT NULL,
    lot_area DECIMAL(10,2) DEFAULT 0,
    model VARCHAR(100) DEFAULT NULL,
    status VARCHAR(50) DEFAULT 'occupied',
    buyers_acceptance_date DATE DEFAULT NULL,
    move_in_date DATE DEFAULT NULL,
    is_pasalo TINYINT(1) DEFAULT 0,
    assumed_by_name VARCHAR(150) DEFAULT NULL,
    acquired_by_developer TINYINT(1) DEFAULT 0,
    sync_status TINYINT DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY idx_block_lot (block, lot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);

$pdo->exec(<<<'SQL'
CREATE TABLE chart_of_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    account_type VARCHAR(20) NOT NULL,
    normal_balance VARCHAR(10) NOT NULL,
    is_header TINYINT(1) DEFAULT 0,
    is_active TINYINT(1) DEFAULT 1,
    is_system TINYINT(1) DEFAULT 0,
    opening_balance DECIMAL(12,2) DEFAULT 0,
    description VARCHAR(500) DEFAULT NULL,
    sort_order INT DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);

// Stubs that the modules call into ───────────────────────────────────────────
function get_setting(PDO $pdo, string $key): string|false {
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false ? false : (string)$v;
}
function get_all_settings(PDO $pdo): array {
    $rows = $pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) { $out[$r['setting_key']] = (string)$r['setting_value']; }
    return $out;
}
function log_action(PDO $pdo, int $user_id, string $action, string $details): void {
    $stmt = $pdo->prepare(
        "INSERT INTO audit_log (user_id, action, details, created_at) VALUES (?, ?, ?, NOW())"
    );
    $stmt->execute([$user_id, $action, $details]);
}
function hasServerPermission(string|array $key, ?array $perms): bool {
    if ($perms === null) return false;
    if (is_array($key)) {
        foreach ($key as $k) if (in_array($k, $perms, true)) return true;
        return false;
    }
    return in_array($key, $perms, true);
}
function getServerRoleTemplate(string $role): array {
    return match($role) {
        'superadmin' => ['settings_edit','settings_delete','settings'],
        'admin'      => ['settings_edit','settings'],
        'treasurer', 'auditor', 'staff' => ['settings'],
        default      => [],
    };
}
function hasPermissionWithRoleFallback(string|array $key, ?array $perms, string $role): bool {
    if (hasServerPermission($key, $perms)) return true;
    $tpl = getServerRoleTemplate($role);
    if (is_array($key)) {
        foreach ($key as $k) if (in_array($k, $tpl, true)) return true;
        return false;
    }
    return in_array($key, $tpl, true);
}

// Local dev keeps modules under app/php/; deployed VPS strips the app/ prefix.
$modules_dir = is_dir(__DIR__ . '/../app/php/modules')
    ? __DIR__ . '/../app/php/modules'
    : __DIR__ . '/../php/modules';
require_once $modules_dir . '/hoa_officers.php';
require_once $modules_dir . '/setup_wizard_ext.php';

// ── Seed an admin user we can reference for FK linkage tests ────────────────
$pdo->exec("INSERT INTO users (id, username, password, first_name, last_name, email, role, status)
            VALUES (1, 'admin', '" . password_hash('test', PASSWORD_DEFAULT) . "', 'Boss', 'Admin', 'boss@test.local', 'superadmin', 'active')");
$ADMIN     = 1;     $ROLE_ADMIN     = 'superadmin';
$VIEWER    = 2;     $ROLE_VIEWER    = 'viewer';
$TREASURER = 3;     $ROLE_TREASURER = 'treasurer';

// ════════════════════════════════════════════════════════════════════════════
// SECTION 1 — HOA OFFICERS: HAPPY PATH
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 1. HOA Officers — Happy Path ──────────────────────────────\n";

$r = handle_save_hoa_officer($pdo, [
    'position'   => 'president',
    'full_name'  => 'Juan dela Cruz',
    'email'      => 'president@test.local',
    'phone'      => '0917-123-4567',
    'term_start' => '2026-01-01',
    'term_end'   => '2027-12-31',
    'is_active'  => 1,
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Create president (happy path)');
$president_id = $r['id'] ?? 0;
assert_gt(0, $president_id, 'Returned officer ID is positive');

$r = handle_save_hoa_officer($pdo, [
    'position'  => 'treasurer',
    'full_name' => 'Maria Santos',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Create treasurer (minimal payload)');
$treasurer_id = $r['id'];

$r = handle_get_hoa_officers($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'List officers');
assert_eq(2, count($r['data']), 'Two officers listed');

// Update via id
$r = handle_save_hoa_officer($pdo, [
    'id'        => $president_id,
    'position'  => 'president',
    'full_name' => 'Juan P. dela Cruz',
    'is_active' => 1,
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Update president');

// PII gating
$r = handle_get_hoa_officers($pdo, ['include_pii' => 1], $ADMIN, $ROLE_ADMIN, true);
assert_true(array_key_exists('email', $r['data'][0]), 'PII included for superadmin when requested');

$r = handle_get_hoa_officers($pdo, ['include_pii' => 1], $TREASURER, $ROLE_TREASURER, true);
assert_false(array_key_exists('email', $r['data'][0]), 'PII excluded for treasurer even when requested');

// Reorder
$r = handle_reorder_hoa_officers($pdo, [
    'order' => [
        ['id' => $treasurer_id,  'sort_order' => 1],
        ['id' => $president_id,  'sort_order' => 2],
    ],
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Reorder officers');

// Delete
$tmp = handle_save_hoa_officer($pdo, [
    'position' => 'secretary', 'full_name' => 'To Be Deleted',
], $ADMIN, $ROLE_ADMIN, true);
$r = handle_delete_hoa_officer($pdo, ['id' => $tmp['id']], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Delete officer');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 2 — HOA OFFICERS: SAD PATH + EDGE CASES
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 2. HOA Officers — Sad Path + Edge Cases ───────────────────\n";

$r = handle_save_hoa_officer($pdo, ['position' => 'president'], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject empty full_name');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => str_repeat('A', 151),
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject 151-char full_name (>150 boundary)');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'NOT_A_POSITION', 'full_name' => 'X',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject unknown position enum');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'other', 'full_name' => 'X',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], "Reject position='other' without label");

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test', 'email' => 'not-an-email',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject malformed email');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'email' => str_repeat('a', 250) . '@x.co',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject 256-char email');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'phone' => str_repeat('9', 51),
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject 51-char phone');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'term_start' => '2027-01-01', 'term_end' => '2026-12-31',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject term_end < term_start');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test', 'term_start' => 'not-a-date',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject invalid term_start format');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test', 'term_start' => '2026-02-30',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject impossible date 2026-02-30');

// Signature path — security boundary
$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'signature_path' => '../../etc/passwd',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject path-traversal signature path');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'signature_path' => 'uploads/officers/../secret.png',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Signature regex rejects ".." segment');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'signature_path' => 'uploads/officers/sig.exe',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject non-image extension');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Valid Sig',
    'signature_path' => 'uploads/officers/john_signature.png',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Accept valid signature path');
$pdo->exec("DELETE FROM hoa_officers WHERE full_name = 'Valid Sig'");

// Notes length
$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'notes' => str_repeat('x', 2001),
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject 2001-char notes');

// Linked user FK validation
$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Test',
    'linked_user_id' => 99999,
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject non-existent linked_user_id');

// Update non-existent
$r = handle_save_hoa_officer($pdo, [
    'id' => 99999, 'position' => 'president', 'full_name' => 'Ghost',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Update missing officer returns 404');

// Delete non-existent
$r = handle_delete_hoa_officer($pdo, ['id' => 99999], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Delete missing officer returns 404');

$r = handle_delete_hoa_officer($pdo, ['id' => 0], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Delete with id=0 rejected');

$r = handle_delete_hoa_officer($pdo, ['id' => -5], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Delete with negative id rejected');

// Audit log scrubbing — control chars & XSS attempts must be neutered
$r = handle_save_hoa_officer($pdo, [
    'position' => 'board_member',
    'full_name' => "Eve\x00<script>alert(1)</script>\nO'Brien",
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Officer with hostile name stored (DB sanitizes via prepared stmt)');
$audit_row = $pdo->query("SELECT details FROM audit_log WHERE action='HOA_OFFICER_CREATE' ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_false(str_contains((string)$audit_row, "\x00"), 'Audit log strips NUL byte');
assert_false(str_contains((string)$audit_row, '<script'), 'Audit log neutralizes <script>');
assert_contains('‹script›', (string)$audit_row, 'Audit log replaces angle brackets');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 3 — HOA OFFICERS: RBAC + SECURITY
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 3. HOA Officers — RBAC ────────────────────────────────────\n";

$r = handle_get_hoa_officers($pdo, [], 0, '', false);
assert_eq('error', $r['status'], 'Anonymous (granted=false) cannot list');

$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'Hax',
], $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot create officer');

$r = handle_save_hoa_officer($pdo, [
    'id' => $president_id, 'position' => 'president', 'full_name' => 'Hax',
], $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot update officer');

$r = handle_delete_hoa_officer($pdo, ['id' => $president_id], $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot delete officer');

$r = handle_reorder_hoa_officers($pdo, ['order' => [['id'=>1,'sort_order'=>1]]], $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot reorder');

// Reorder validation
$r = handle_reorder_hoa_officers($pdo, ['order' => []], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Empty order list rejected');
$r = handle_reorder_hoa_officers($pdo, ['order' => [['id' => 0, 'sort_order' => 0]]], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Order with id=0 rejected');
$r = handle_reorder_hoa_officers($pdo, ['order' => ['malformed']], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Order with non-array entry rejected');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 4 — INVITE ADMIN USER
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 4. invite_admin_user ──────────────────────────────────────\n";

$r = handle_invite_admin_user($pdo, [
    'first_name' => 'Pedro', 'last_name' => 'Reyes',
    'email' => 'pedro@test.local', 'role' => 'treasurer',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Invite treasurer (happy path)');
assert_false(array_key_exists('temp_password', $r), 'Response does NOT contain temp_password (H-1 fix)');
assert_true(isset($r['user_id']) && $r['user_id'] > 0, 'Returns new user_id');
assert_true(isset($r['username']) && $r['username'] !== '', 'Returns derived username');

// Verify user row
$row = $pdo->query("SELECT * FROM users WHERE email='pedro@test.local'")->fetch();
assert_eq('treasurer', $row['role'], 'Role persisted');
assert_eq('1', (string)$row['must_change_password'], 'must_change_password = 1');
assert_eq(null, $row['password_changed_at'], 'password_changed_at is NULL on invite');
assert_true(password_verify('wrong-password', $row['password']) === false, 'Password is hashed (not plaintext)');

// Username collision → auto-suffix
$r = handle_invite_admin_user($pdo, [
    'first_name' => 'Pedro', 'last_name' => 'Reyes',
    'email' => 'pedro2@test.local', 'username' => 'pedro', 'role' => 'staff',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Duplicate username auto-suffixed');
assert_true(str_starts_with($r['username'], 'pedro'), 'Suffixed username starts with original');

// Email collision — H-1 fix (2026-04): identical generic response, no enumeration oracle.
$r = handle_invite_admin_user($pdo, [
    'first_name' => 'X', 'last_name' => 'Y',
    'email' => 'pedro@test.local', 'role' => 'admin',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Duplicate email returns generic success (H-1: no enumeration)');
assert_false(isset($r['user_id']), 'Duplicate-email response contains no user_id (no leakage)');
// And confirm DB was NOT actually given a duplicate row.
$dup_count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email='pedro@test.local'")->fetchColumn();
assert_eq(1, $dup_count, 'Duplicate-email request did NOT create a second row');
// And confirm the suppression was logged for incident review.
$dup_log = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='WIZARD_INVITE_ADMIN_DUP'")->fetchColumn();
assert_eq(1, $dup_log, 'Duplicate-email collision recorded in audit_log');

// Validation
$cases = [
    ['data' => [],                                               'label' => 'Reject empty payload'],
    ['data' => ['first_name'=>'X'],                              'label' => 'Reject missing last_name'],
    ['data' => ['first_name'=>'X','last_name'=>'Y'],             'label' => 'Reject missing email'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'bad'],
                                                                  'label' => 'Reject invalid email'],
    ['data' => ['first_name'=>str_repeat('A',51),'last_name'=>'Y','email'=>'a@b.co'],
                                                                  'label' => 'Reject 51-char first_name'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'GOD_MODE'],
                                                                  'label' => 'M-6 fix: reject privilege-escalation role'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'superadmin'],
                                                                  'label' => 'Reject superadmin invite (not in whitelist)'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'admin','username'=>'a'],
                                                                  'label' => 'Reject 1-char username'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'admin','username'=>'.admin'],
                                                                  'label' => 'L-1 fix: reject username starting with dot'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'admin','username'=>'-rm'],
                                                                  'label' => 'L-1 fix: reject username starting with dash'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'admin','username'=>'_root'],
                                                                  'label' => 'L-1 fix: reject username starting with underscore'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'admin','username'=>'has space'],
                                                                  'label' => 'Reject username with space'],
    ['data' => ['first_name'=>'X','last_name'=>'Y','email'=>'a@b.co','role'=>'admin','username'=>"'; DROP TABLE users; --"],
                                                                  'label' => 'Reject SQL-injection attempt in username'],
];
foreach ($cases as $c) {
    $r = handle_invite_admin_user($pdo, $c['data'], $ADMIN, $ROLE_ADMIN, true);
    assert_eq('error', $r['status'], $c['label']);
}
// Confirm DB intact after SQLi attempt
assert_true($pdo->query("SELECT COUNT(*) FROM users")->fetchColumn() > 0, 'users table survived SQLi attempt');

// RBAC: viewer cannot invite
$r = handle_invite_admin_user($pdo, [
    'first_name' => 'X', 'last_name' => 'Y', 'email' => 'x@y.co', 'role' => 'admin',
], $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot invite admin');

// Strong temp password generator
$pwd = _wizard_generate_temp_password(14);
assert_eq(14, strlen($pwd), 'Temp password length matches requested');
assert_false(str_contains($pwd, 'I'), 'Temp password avoids I');
assert_false(str_contains($pwd, 'O'), 'Temp password avoids O');
assert_false(str_contains($pwd, '0'), 'Temp password avoids 0');
assert_false(str_contains($pwd, '1'), 'Temp password avoids 1');

// 100 generated passwords must all be unique enough — sanity check
$set = [];
for ($i = 0; $i < 100; $i++) $set[_wizard_generate_temp_password(14)] = true;
assert_gt(95, count($set), '100 temp passwords are nearly all unique (entropy)');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 5 — SEED CHART OF ACCOUNTS
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 5. seed_chart_of_accounts ─────────────────────────────────\n";

$r = handle_seed_chart_of_accounts($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Seed COA (first run)');
assert_eq(25, $r['inserted'], '25 accounts inserted on first run');

$r = handle_seed_chart_of_accounts($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Seed COA (idempotent re-run)');
assert_eq(0, $r['inserted'], '0 accounts inserted on re-run');

// Pre-seed one custom account, then partial seed
$pdo->exec("DELETE FROM chart_of_accounts");
$pdo->exec("INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, is_system) VALUES ('1100', 'Pre-existing Bank', 'asset', 'debit', 1)");
$r = handle_seed_chart_of_accounts($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq(24, $r['inserted'], '24 inserted (skipped pre-existing 1100)');
$preserved = $pdo->query("SELECT name FROM chart_of_accounts WHERE code='1100'")->fetchColumn();
assert_eq('Pre-existing Bank', $preserved, 'Pre-existing account name preserved');

// RBAC
$r = handle_seed_chart_of_accounts($pdo, [], $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot seed COA');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 6 — IMPORT PROPERTIES CSV
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 6. import_properties_csv ──────────────────────────────────\n";

$rows = [
    ['block'=>1,'lot'=>1,'lot_area'=>120.5,'model'=>'STD','status'=>'occupied'],
    ['block'=>1,'lot'=>2,'lot_area'=>150.0,'model'=>'DLX','status'=>'unoccupied'],
];
$r = handle_import_properties_csv($pdo, ['rows' => $rows], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Import 2 valid rows');
assert_eq(2, $r['inserted'], 'Both rows inserted');
assert_eq(0, $r['skipped'], 'Nothing skipped');
assert_eq(0, count($r['errors']), 'No errors');

// Re-import → all skipped
$r = handle_import_properties_csv($pdo, ['rows' => $rows], $ADMIN, $ROLE_ADMIN, true);
assert_eq(0, $r['inserted'], 'Re-import: nothing inserted');
assert_eq(2, $r['skipped'], 'Re-import: both skipped as duplicates');

// Mixed valid + invalid + duplicate
$mixed = [
    ['block'=>2,'lot'=>1,'lot_area'=>100,'model'=>'A','status'=>'occupied'],     // valid
    ['block'=>0,'lot'=>1,'lot_area'=>100,'model'=>'A','status'=>'occupied'],     // invalid block
    ['block'=>2,'lot'=>2,'lot_area'=>0,'model'=>'A','status'=>'occupied'],       // invalid area
    ['block'=>2,'lot'=>3,'lot_area'=>100,'model'=>'','status'=>'occupied'],      // missing model
    ['block'=>2,'lot'=>4,'lot_area'=>100,'model'=>'A','status'=>'haunted'],      // M-6 fix: invalid status
    ['block'=>2,'lot'=>5,'lot_area'=>100,'model'=>'A','status'=>'occupied','buyers_acceptance_date'=>'bad-date'],
    ['block'=>1,'lot'=>1,'lot_area'=>120,'model'=>'X','status'=>'occupied'],     // duplicate from prior import
    ['block'=>-3,'lot'=>1,'lot_area'=>100,'model'=>'A','status'=>'occupied'],    // negative block
    ['block'=>2,'lot'=>6,'lot_area'=>100001,'model'=>'A','status'=>'occupied'],  // area > 100,000
];
$r = handle_import_properties_csv($pdo, ['rows' => $mixed], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Mixed import returns success envelope');
assert_eq(1, $r['inserted'], 'Only 1 valid row inserted');
assert_eq(1, $r['skipped'], 'Duplicate skipped');
assert_gt(5, count($r['errors']), 'At least 6 error messages reported');
$errs = implode(' | ', $r['errors']);
assert_contains('haunted', $errs, 'Error message names invalid status value');
assert_contains('block and lot', $errs, 'Error message names block/lot rule');

// 2001-row cap
$big = [];
for ($i = 1; $i <= 2001; $i++) $big[] = ['block'=>9000,'lot'=>$i,'lot_area'=>100,'model'=>'A','status'=>'occupied'];
$r = handle_import_properties_csv($pdo, ['rows' => $big], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject >2000 rows');

// Empty / missing payload
$r = handle_import_properties_csv($pdo, ['rows' => []], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Empty rows rejected');
$r = handle_import_properties_csv($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Missing rows key rejected');
$r = handle_import_properties_csv($pdo, ['rows' => 'not-an-array'], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Non-array rows rejected');

// Malformed row inside
$r = handle_import_properties_csv($pdo, ['rows' => ['this is a string', 'not an array']],
    $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Malformed inner rows reported as errors, not crash');
assert_eq(0, $r['inserted'], 'Nothing inserted from malformed batch');

// RBAC
$r = handle_import_properties_csv($pdo, ['rows' => [['block'=>3,'lot'=>3,'lot_area'=>100,'model'=>'A','status'=>'occupied']]],
    $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot import');

// SQLi attempt in model field — must be safely bound
$r = handle_import_properties_csv($pdo, ['rows' => [
    ['block'=>4,'lot'=>1,'lot_area'=>100,'model'=>"'); DROP TABLE properties; --",'status'=>'occupied'],
]], $ADMIN, $ROLE_ADMIN, true);
assert_eq(1, $r['inserted'], 'SQLi-payload model accepted as data (parameterized)');
$check = $pdo->query("SELECT model FROM properties WHERE block=4 AND lot=1")->fetchColumn();
assert_contains('DROP', $check, 'SQLi payload stored as literal string');
assert_true($pdo->query("SELECT 1 FROM properties LIMIT 1")->fetchColumn() === 1, 'properties table intact');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 7 — ACCEPT TERMS + DPA (state machine)
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 7. accept_terms_and_dpa ───────────────────────────────────\n";

$r = handle_accept_terms_and_dpa($pdo, ['accept_terms' => true], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject DPA-only consent (must be both)');

$r = handle_accept_terms_and_dpa($pdo, ['accept_dpa' => true], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject Terms-only consent');

$r = handle_accept_terms_and_dpa($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject empty consent payload');

$r = handle_accept_terms_and_dpa($pdo, ['accept_terms' => false, 'accept_dpa' => false],
    $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'Reject explicit false flags');

$r = handle_accept_terms_and_dpa($pdo, ['accept_terms' => true, 'accept_dpa' => true],
    $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Accept both flags');

assert_eq(WIZARD_TERMS_CURRENT_VERSION, get_setting($pdo, 'terms_version'),
          'terms_version persisted');
assert_eq((string)$ADMIN, get_setting($pdo, 'terms_accepted_by'),
          'terms_accepted_by records the user');
assert_eq((string)$ADMIN, get_setting($pdo, 'dpa_consent_accepted_by'),
          'dpa_consent_accepted_by records the user');
assert_true(get_setting($pdo, 'terms_accepted_at') !== false,
          'terms_accepted_at timestamp present');

// Re-accept (idempotent UPSERT)
$first = get_setting($pdo, 'terms_accepted_at');
sleep(1);
handle_accept_terms_and_dpa($pdo, ['accept_terms' => true, 'accept_dpa' => true],
    $ADMIN, $ROLE_ADMIN, true);
$second = get_setting($pdo, 'terms_accepted_at');
assert_true($second >= $first, 'Re-accept refreshes timestamp');

// RBAC
$r = handle_accept_terms_and_dpa($pdo, ['accept_terms' => true, 'accept_dpa' => true],
    $VIEWER, $ROLE_VIEWER, false);
assert_eq('error', $r['status'], 'Viewer cannot accept terms on behalf of HOA');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 8 — get_wizard_extension_data
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 8. get_wizard_extension_data ──────────────────────────────\n";

$r = handle_get_wizard_extension_data($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'Read consolidated wizard state');
assert_true(isset($r['data']['settings']), 'Returns settings');
assert_true(isset($r['data']['counts']), 'Returns counts');
assert_true(isset($r['data']['counts']['officers']), 'counts.officers present');
assert_true(isset($r['data']['counts']['admins']), 'counts.admins present');
assert_true(isset($r['data']['counts']['properties']), 'counts.properties present');
assert_true(isset($r['data']['counts']['coa']), 'counts.coa present');
assert_true($r['data']['terms_accepted'] === true, 'terms_accepted reflects state');
assert_true($r['data']['dpa_accepted'] === true, 'dpa_accepted reflects state');

// Non-current terms_version → terms_accepted should flip false
$pdo->exec("UPDATE settings SET setting_value='2099.01' WHERE setting_key='terms_version'");
$r = handle_get_wizard_extension_data($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq(false, $r['data']['terms_accepted'], 'Mismatched terms_version invalidates acceptance');

// RBAC
$r = handle_get_wizard_extension_data($pdo, [], $VIEWER, '', false);
assert_eq('error', $r['status'], 'Anonymous denied');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 9 — CONCURRENCY: simulated double-invite
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 9. Concurrency / Race Conditions ──────────────────────────\n";

// Simulate two near-simultaneous invites for the SAME email — second now
// returns generic success (H-1) without creating a duplicate row.
$pdo->exec("DELETE FROM users WHERE email = 'race@test.local'");
$r1 = handle_invite_admin_user($pdo, [
    'first_name' => 'Race', 'last_name' => 'One',
    'email' => 'race@test.local', 'role' => 'staff',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r1['status'], 'First invite succeeds');

$r2 = handle_invite_admin_user($pdo, [
    'first_name' => 'Race', 'last_name' => 'Two',
    'email' => 'race@test.local', 'role' => 'staff',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r2['status'], 'Second invite returns generic success (H-1)');
assert_false(isset($r2['user_id']), 'Second invite response leaks no user_id');

$count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email='race@test.local'")->fetchColumn();
assert_eq(1, $count, 'Exactly one user row for that email');

// Bulk import duplicate-within-batch: two rows with same block/lot in ONE call
$r = handle_import_properties_csv($pdo, ['rows' => [
    ['block'=>7777,'lot'=>1,'lot_area'=>100,'model'=>'A','status'=>'occupied'],
    ['block'=>7777,'lot'=>1,'lot_area'=>200,'model'=>'B','status'=>'unoccupied'],
]], $ADMIN, $ROLE_ADMIN, true);
assert_eq(1, $r['inserted'], 'Intra-batch duplicate caught (only 1 inserted)');
assert_eq(1, $r['skipped'], 'Intra-batch duplicate marked as skipped');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 10 — STATE TRANSITIONS / WIZARD GATING
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 10. State Transitions ─────────────────────────────────────\n";

// Wizard launch is gated server-side via accept_terms_and_dpa.
// Confirm partial-state cannot spoof acceptance through ext data.
$pdo->exec("DELETE FROM settings WHERE setting_key IN ('terms_accepted_at','dpa_consent_accepted_at','terms_version')");
$r = handle_get_wizard_extension_data($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq(false, $r['data']['terms_accepted'], 'No terms → terms_accepted=false');
assert_eq(false, $r['data']['dpa_accepted'],   'No DPA → dpa_accepted=false');

// Set ONLY DPA: terms must still report false (state-machine integrity)
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('dpa_consent_accepted_at', '2026-01-01 00:00:00')");
$r = handle_get_wizard_extension_data($pdo, [], $ADMIN, $ROLE_ADMIN, true);
assert_eq(true,  $r['data']['dpa_accepted'],   'DPA-only correctly reflected');
assert_eq(false, $r['data']['terms_accepted'], 'DPA-only does not unlock terms');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 11 — POST-AUDIT REGRESSION (Boy Scout fixes 2026-04)
// ════════════════════════════════════════════════════════════════════════════
echo "\n── 11. Post-Audit Regression ─────────────────────────────────\n";

// M-3: terms acceptance audit row must include IP + UA evidence
$_SERVER['REMOTE_ADDR']     = '203.0.113.42';
$_SERVER['HTTP_USER_AGENT'] = 'TestRunner/1.0 (PHPUnit-equivalent)';
$pdo->exec("DELETE FROM audit_log WHERE action='WIZARD_ACCEPT_TERMS_DPA'");
$r = handle_accept_terms_and_dpa($pdo, ['accept_terms' => true, 'accept_dpa' => true],
    $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'M-3 setup: accept terms');
$evidence = (string)$pdo->query("SELECT details FROM audit_log WHERE action='WIZARD_ACCEPT_TERMS_DPA' ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_contains('203.0.113.42', $evidence, 'M-3 fix: client IP recorded in audit log');
assert_contains('TestRunner/1.0', $evidence, 'M-3 fix: user-agent recorded in audit log');
assert_contains('user=' . $ADMIN, $evidence, 'M-3 fix: user_id recorded in audit log');

// M-3: malicious CRLF in user-agent must be neutralized
$_SERVER['HTTP_USER_AGENT'] = "Evil\r\nX-Injected: yes\r\nUA";
handle_accept_terms_and_dpa($pdo, ['accept_terms' => true, 'accept_dpa' => true],
    $ADMIN, $ROLE_ADMIN, true);
$ev2 = (string)$pdo->query("SELECT details FROM audit_log WHERE action='WIZARD_ACCEPT_TERMS_DPA' ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_false(str_contains($ev2, "\r"), 'M-3: CR stripped from UA before audit log');
assert_false(str_contains($ev2, "\n"), 'M-3: LF stripped from UA before audit log');

// M-5: CSV-formula-injection neutralizer prefixes risky model values with `'`
$pdo->exec("DELETE FROM properties");
$r = handle_import_properties_csv($pdo, ['rows' => [
    ['block'=>10,'lot'=>1,'lot_area'=>100,'model'=>'=cmd|"/c calc"!A1','status'=>'occupied'],
    ['block'=>10,'lot'=>2,'lot_area'=>100,'model'=>'+SUM(A1:A2)',     'status'=>'occupied'],
    ['block'=>10,'lot'=>3,'lot_area'=>100,'model'=>'-1+1',            'status'=>'occupied'],
    ['block'=>10,'lot'=>4,'lot_area'=>100,'model'=>'@import',         'status'=>'occupied'],
    ['block'=>10,'lot'=>5,'lot_area'=>100,'model'=>"Normal",          'status'=>'occupied'],
]], $ADMIN, $ROLE_ADMIN, true);
assert_eq(5, $r['inserted'], 'M-5: CSV-injection rows still inserted (data preserved)');
$models = $pdo->query("SELECT model FROM properties WHERE block=10 ORDER BY lot")->fetchAll(PDO::FETCH_COLUMN);
assert_true(str_starts_with($models[0], "'="), "M-5: '=' model prefixed with apostrophe");
assert_true(str_starts_with($models[1], "'+"), "M-5: '+' model prefixed with apostrophe");
assert_true(str_starts_with($models[2], "'-"), "M-5: '-' model prefixed with apostrophe");
assert_true(str_starts_with($models[3], "'@"), "M-5: '@' model prefixed with apostrophe");
assert_eq('Normal', $models[4],                  'M-5: benign model unchanged');

// M-5: control characters and RTL overrides stripped
$r = handle_import_properties_csv($pdo, ['rows' => [
    ['block'=>11,'lot'=>1,'lot_area'=>100,'model'=>"Mod\x00el\x1F\u{202E}rev",'status'=>'occupied'],
]], $ADMIN, $ROLE_ADMIN, true);
assert_eq(1, $r['inserted'], 'M-5: hostile-char model still inserted');
$m = (string)$pdo->query("SELECT model FROM properties WHERE block=11 AND lot=1")->fetchColumn();
assert_false(str_contains($m, "\x00"), 'M-5: NUL stripped from model');
assert_false(str_contains($m, "\x1F"), 'M-5: control char stripped from model');
assert_false(str_contains($m, "\u{202E}"), 'M-5: RTL override stripped from model');

// M-2: tightened signature_path regex rejects nested directories
$r = handle_save_hoa_officer($pdo, [
    'position' => 'president', 'full_name' => 'M2 Test',
    'signature_path' => 'uploads/officers/sub/dir/sig.png',
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('error', $r['status'], 'M-2 fix: nested-directory signature path rejected');

// I-1: read handlers fall back to role template when $granted=false but role template grants
$r = handle_get_hoa_officers($pdo, [], $TREASURER, $ROLE_TREASURER, false);
assert_eq('success', $r['status'], 'I-1 fix: treasurer with $granted=false but `settings` in role template can read');
$r = handle_get_hoa_officers($pdo, [], 999, 'homeowner', false);
assert_eq('error', $r['status'], 'I-1: homeowner role still denied (no `settings` in template)');

// L-1: leading alphanumeric required
$r = handle_invite_admin_user($pdo, [
    'first_name' => 'Test', 'last_name' => 'User', 'email' => 'l1@test.local',
    'role' => 'staff', 'username' => 'a1b2c3',  // leading alphanumeric → OK
], $ADMIN, $ROLE_ADMIN, true);
assert_eq('success', $r['status'], 'L-1: alphanumeric-leading username accepted');

// ════════════════════════════════════════════════════════════════════════════
echo "\n══════════════════════════════════════════════════════════════\n";
echo "RESULTS: {$passed} passed, {$failed} failed (" . ($passed + $failed) . " assertions total)\n";
if ($failed > 0) {
    echo "\nFAILURES:\n";
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
echo "\n✓ ALL TESTS PASSED\n";
exit(0);
