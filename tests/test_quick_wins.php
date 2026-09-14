<?php
declare(strict_types=1);

/**
 * Quick-Wins Bundle Tests — G4 / G5 / G7 / G9
 *
 * Validates the four "Quick-wins" handlers introduced in migration 033:
 *   - Impersonation       (impersonation.php)
 *   - Tenant Health       (tenant_health.php)
 *   - Approval Inbox      (approval_inbox.php)
 *   - Bulk Dues Console   (bulk_dues.php)
 *
 * The shared bootstrap schema differs slightly from production (e.g. uses
 * `homeowner_accounts.is_active` instead of `status`). We add the columns
 * the production handlers expect so the test environment matches behaviour.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patch-up to match production columns ───────────────────────────
$pdo->exec("ALTER TABLE homeowner_accounts
    ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active',
    ADD COLUMN account_type VARCHAR(20) NOT NULL DEFAULT 'owner',
    ADD COLUMN email VARCHAR(200) NULL,
    ADD COLUMN session_token CHAR(64) NULL,
    ADD COLUMN session_expires_at DATETIME NULL,
    ADD COLUMN last_activity_at DATETIME NULL,
    ADD COLUMN visible_modules TEXT NULL,
    ADD COLUMN soa_email_opt_in TINYINT(1) DEFAULT 1,
    ADD COLUMN otp_login_enabled TINYINT(1) DEFAULT 0,
    ADD COLUMN notify_login TINYINT(1) DEFAULT 1,
    ADD COLUMN notify_announcements TINYINT(1) DEFAULT 1,
    ADD COLUMN notify_events TINYINT(1) DEFAULT 1,
    ADD COLUMN notify_payments TINYINT(1) DEFAULT 1,
    ADD COLUMN notify_bookings TINYINT(1) DEFAULT 1,
    ADD COLUMN display_name VARCHAR(100) NULL,
    ADD COLUMN avatar VARCHAR(500) NULL");

// Production users table has a status column; bootstrap only has is_active.
$pdo->exec("ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");

// ── Supplemental tables not covered by bootstrap ──────────────────────────
$pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS portal_impersonation_sessions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) NOT NULL UNIQUE,
    homeowner_account_id INT NOT NULL,
    started_by_user_id INT NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    reason VARCHAR(255) NULL,
    INDEX idx_pis_target (homeowner_account_id),
    INDEX idx_pis_starter (started_by_user_id),
    INDEX idx_pis_active (ended_at, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS schema_migrations (
    filename VARCHAR(150) PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL);

// ── Seed minimal users, properties, homeowner_accounts ────────────────────
$pdo->exec("INSERT INTO users (id, username, password_hash, role, is_active, status)
    VALUES (901, 'qw_super',  'x', 'superadmin', 1, 'active'),
           (902, 'qw_staff', 'x', 'staff',      1, 'active')");

$pdo->exec("INSERT INTO properties (id, block, lot, owner_id)
    VALUES (901, 91, 1, 902)");

$pdo->exec("INSERT INTO homeowner_accounts (id, property_id, username, password_hash, status, account_type, email)
    VALUES (910, 901, 'jdoe', 'x', 'active', 'owner', 'jdoe@example.com')");

// ── Load handlers ─────────────────────────────────────────────────────────
require_once __DIR__ . '/../app/php/modules/impersonation.php';
require_once __DIR__ . '/../app/php/modules/tenant_health.php';
require_once __DIR__ . '/../app/php/modules/approval_inbox.php';
require_once __DIR__ . '/../app/php/modules/bulk_dues.php';

// Stub log_action — handlers expect it from api.php but we're outside that.
if (!function_exists('log_action')) {
    function log_action(PDO $pdo, ?int $user_id, string $action, ?string $details = null): void
    {
        $pdo->prepare("INSERT INTO audit_log (user_id, action, details, ip_address) VALUES (?,?,?,?)")
            ->execute([$user_id, $action, $details, '127.0.0.1']);
    }
}

// ─────────────────────────────────────────────────────────────────────────
echo "\n=== G4: Impersonation ===\n";

try {
    handle_start_homeowner_impersonation($pdo, ['homeowner_account_id' => 910], 902, 'staff', false);
    assert_true(false, 'should have thrown without permission');
} catch (Exception $e) {
    assert_contains('Permission denied', $e->getMessage(), 'denies start when not granted');
}

$r = handle_start_homeowner_impersonation($pdo, ['homeowner_account_id' => 910], 902, 'staff', true);
assert_eq('error', $r['status'], 'staff role rejected even when granted');

$r = handle_start_homeowner_impersonation($pdo, [
    'homeowner_account_id' => 910,
    'reason' => 'unit test',
], 901, 'superadmin', true);
assert_eq('success', $r['status'], 'superadmin can start session');
assert_true(!empty($r['data']['token']), 'token returned');
assert_eq(64, strlen($r['data']['token']), 'token is 64 hex chars');
assert_eq('/portal/', $r['data']['portal_url'], 'portal url has no query-string token');
assert_false(str_contains((string)$r['data']['portal_url'], 'imp='), 'portal url does not leak token');

$session_id = (int)$r['data']['session_id'];
$token      = $r['data']['token'];

$row = $pdo->query("SELECT token_hash, ended_at FROM portal_impersonation_sessions WHERE id={$session_id}")->fetch();
assert_eq(hash('sha256', $token), $row['token_hash'], 'token stored as sha256 hash');
assert_eq(null, $row['ended_at'], 'session is active (ended_at NULL)');

$r = handle_list_active_impersonations($pdo, [], 901, 'superadmin', true);
assert_eq('success', $r['status'], 'list ok');
assert_gt(0, count($r['data']), 'at least one active session listed');

$r = handle_end_homeowner_impersonation($pdo, ['session_id' => $session_id], 901, 'superadmin', true);
assert_eq('success', $r['status'], 'end ok');
$row2 = $pdo->query("SELECT ended_at FROM portal_impersonation_sessions WHERE id={$session_id}")->fetch();
assert_true($row2['ended_at'] !== null, 'ended_at stamped');

$r = handle_list_impersonation_targets($pdo, ['q' => 'jdoe'], 901, 'superadmin', true);
assert_eq('success', $r['status'], 'target picker ok');
assert_eq(1, count($r['data']), 'exactly one match');
assert_eq('jdoe', $r['data'][0]['username'], 'username matches');

// ─────────────────────────────────────────────────────────────────────────
echo "\n=== G7: Approval Inbox ===\n";

try {
    handle_get_approval_inbox($pdo, [], 1, 'superadmin', false);
    assert_true(false, 'should have thrown without permission');
} catch (Exception $e) {
    assert_contains('Permission denied', $e->getMessage(), 'inbox denied without granted');
}

$r = handle_get_approval_inbox($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'inbox returns success even with no rows');
assert_true(isset($r['data']),           'data present');
assert_true(isset($r['meta']['counts']), 'counts present');

$r = handle_get_approval_inbox($pdo, ['type' => 'discount'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'filter discount ok');
foreach ($r['data'] as $row) {
    assert_eq('discount', $row['type'], 'discount filter restricts type');
}

$r = handle_get_approval_inbox($pdo, ['limit' => 99999], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'large limit clamped, no error');

// ─────────────────────────────────────────────────────────────────────────
echo "\n=== G9: Tenant Health ===\n";

$pdo->exec("INSERT INTO schema_migrations (filename) VALUES ('001_construction_permits_and_settings.sql')");

try {
    handle_get_tenant_health($pdo, [], 1, 'superadmin', false);
    assert_true(false, 'should have thrown without permission');
} catch (Exception $e) {
    assert_contains('Permission denied', $e->getMessage(), 'health denied without granted');
}

$r = handle_get_tenant_health($pdo, [], 2, 'staff', true);
assert_eq('error', $r['status'], 'staff role rejected for tenant_health');

$r = handle_get_tenant_health($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'health ok');
assert_true(isset($r['data']['sections']), 'sections present');
assert_true(isset($r['data']['overall']),  'overall level present');
assert_true(in_array($r['data']['overall'], ['ok', 'warn', 'critical'], true), 'overall is valid level');
assert_true(isset($r['data']['sections']['migrations']), 'migrations section present');
assert_true(isset($r['data']['sections']['runtime']),    'runtime section present');

// ─────────────────────────────────────────────────────────────────────────
echo "\n=== G5: Bulk Dues ===\n";

try {
    handle_get_bulk_dues_status($pdo, ['year' => 2026], 1, 'superadmin', false);
    assert_true(false, 'should have thrown without permission');
} catch (Exception $e) {
    assert_contains('Permission denied', $e->getMessage(), 'status denied without granted');
}

$r = handle_get_bulk_dues_status($pdo, ['year' => 2026], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'status ok');
assert_eq(12, count($r['data']), '12 month rows');
assert_true(isset($r['data'][0]['status']),   'status field present');
assert_true(isset($r['data'][0]['eligible']), 'eligible count present');

$r = handle_bulk_generate_dues($pdo, ['year' => 2026, 'month' => 13, 'dry_run' => true], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'rejects invalid month');

$r = handle_bulk_generate_dues($pdo, ['year' => 1800, 'month' => 1, 'dry_run' => true], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'rejects invalid year');

$r = handle_bulk_generate_dues($pdo, ['year' => 2026, 'month' => 1, 'dry_run' => false], 2, 'admin', true);
assert_eq('error', $r['status'], 'admin role denied live generation');

$r = handle_bulk_generate_dues($pdo, ['year' => 2026, 'month' => 1, 'dry_run' => true], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'dry-run ok');
assert_true(isset($r['data']['will_generate']), 'will_generate present');
assert_true($r['data']['dry_run'] === true,     'dry_run flag echoed');

print_results();
exit($GLOBALS['tests_failed'] > 0 ? 1 : 0);
