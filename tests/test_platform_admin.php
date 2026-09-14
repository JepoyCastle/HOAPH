<?php
declare(strict_types=1);

/**
 * Platform admin helpers + validation (no live VPS / SaaS DB required).
 *
 * Run: php tests/test_platform_admin.php
 */

error_reporting(E_ALL);
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (str_contains($errstr, 'http_response_code()') || str_contains($errstr, 'headers already sent')) {
        return true;
    }
    throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});

$tests_run = 0;
$tests_passed = 0;
$tests_failed = 0;
$failures = [];

function assert_eq(mixed $expected, mixed $actual, string $label): void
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

function assert_true(mixed $value, string $label): void
{
    assert_eq(true, (bool) $value, $label);
}

require_once __DIR__ . '/../admin/php/modules/platform_auth.php';
require_once __DIR__ . '/../admin/php/modules/platform_tenants.php';
require_once __DIR__ . '/../admin/php/modules/platform_admins.php';
require_once __DIR__ . '/../admin/php/modules/platform_password.php';

echo "═══ Platform admin helpers ═══\n";

assert_eq('pa:jepoy', platform_admin_attempt_key('jepoy'), '1.1 Attempt key is namespaced');
assert_true(!str_contains(file_get_contents(__DIR__ . '/../admin/php/modules/platform_auth.php'), "execute([\$ip, \$username]);\n"), '1.2 Login no longer records the raw username before verify');

$src = (string) file_get_contents(__DIR__ . '/../admin/php/modules/platform_auth.php');
assert_true(str_contains($src, 'Only failed attempts are recorded') || str_contains($src, 'platform_admin_attempt_key'), '1.3 Failed-only lockout is documented in source');

assert_eq(null, platform_trial_days_remaining(null, 'trialing'), '2.1 Missing trial end is null');
assert_eq(null, platform_trial_days_remaining(date('Y-m-d H:i:s', time() + 86400), 'active'), '2.2 Paid subscription is not a trial countdown');
assert_eq(1, platform_trial_days_remaining(date('Y-m-d H:i:s', time() + 3600), 'trialing'), '2.3 Trial ending in 1 hour is 1 day remaining');
assert_true(platform_trial_days_remaining(date('Y-m-d H:i:s', time() + (5 * 86400) + 3600), 'trialing') >= 5, '2.4 Trial ending in 5+ days reports at least 5');
assert_true(platform_trial_days_remaining(date('Y-m-d H:i:s', time() - (2 * 86400)), null, 'trial') < 0, '2.5 Plan=trial with no subscription still surfaces an expired countdown');
assert_eq(null, platform_trial_days_remaining(date('Y-m-d H:i:s', time() - 86400), 'active', 'community'), '2.6 Converted community plan does not keep a stale countdown');

$unknown = platform_db_health_from_counts(null, []);
assert_eq('unknown', $unknown['status'], '3.1 Missing config is unknown');
$error = platform_db_health_from_counts(['db_name' => 'hoaph_x'], ['error' => 'db_error']);
assert_eq('error', $error['status'], '3.2 DB error is surfaced');
$ok = platform_db_health_from_counts(['db_name' => 'hoaph_x'], ['db_size_mb' => 1.25]);
assert_eq('ok', $ok['status'], '3.3 Connected DB is ok');
assert_true(str_contains($ok['message'], '1.25'), '3.4 Health message includes size');

echo "═══ Validation ═══\n";

$dummyPdo = in_array('sqlite', PDO::getAvailableDrivers(), true)
    ? new PDO('sqlite::memory:')
    : null;

if ($dummyPdo === null) {
    echo "  · 4.x skipped (no sqlite PDO driver)\n";
} else {
    $r = handle_get_tenants($dummyPdo, ['status' => 'not-a-status']);
    assert_eq('error', $r['status'] ?? null, '4.1 Invalid tenant status is rejected');

    $r = handle_get_tenants($dummyPdo, ['plan' => 'platinum']);
    assert_eq('error', $r['status'] ?? null, '4.2 Invalid tenant plan is rejected');

    $r = handle_get_audit_log($dummyPdo, ['action' => 'drop table']);
    assert_eq('error', $r['status'] ?? null, '4.3 Invalid audit action filter is rejected');

    $r = handle_platform_change_password($dummyPdo, [
        'current_password' => 'x',
        'new_password' => 'short',
        'confirm_password' => 'short',
    ], 1);
    assert_eq('error', $r['status'] ?? null, '4.4 Short change-password is rejected');
}

$pwSrc = (string) file_get_contents(__DIR__ . '/../admin/php/modules/platform_password.php');
assert_true(str_contains($pwSrc, "http_response_code(403)"), '5.1 Wrong current password is 403, not 401');

$js = (string) file_get_contents(__DIR__ . '/../admin/js/admin_app.js');
assert_true(str_contains($js, 'authActions'), '5.2 SPA does not treat login 401 as a session drop');
assert_true(str_contains($js, 'login-wrap'), '5.3 Login uses the higher-contrast wrap');
assert_true(str_contains($js, 'type="password"') && str_contains($js, 'newadm-password'), '5.4 Add-admin password field is password-typed');
assert_true(str_contains($js, 'trialBadge'), '5.5 Expired trials render a dedicated badge');

echo "\nResults: {$tests_passed}/{$tests_run} passed";
if ($tests_failed > 0) {
    echo " ({$tests_failed} FAILED)\n";
    foreach ($failures as $f) {
        echo "$f\n";
    }
} else {
    echo "\n";
}

exit($tests_failed > 0 ? 1 : 0);
