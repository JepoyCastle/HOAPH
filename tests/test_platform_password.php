<?php
declare(strict_types=1);

/**
 * Platform-admin password module: include-time safety + forgot-password validation.
 *
 * The production outage on admin.hoaph.site/#forgot-password was an include-time
 * fatal (hard require of a PHPMailer path that does not exist). This suite must
 * stay runnable on Windows without /etc/hoaph-saas.
 *
 * Run: php tests/test_platform_password.php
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

echo "═══ Platform password module ═══\n";

$mod = __DIR__ . '/../admin/php/modules/platform_password.php';
try {
    require_once $mod;
    assert_true(true, '1.1 Including platform_password.php does not fatal');
} catch (\Throwable $e) {
    assert_eq('no throw', $e->getMessage(), '1.1 Including platform_password.php does not fatal');
}

assert_true(function_exists('platform_ensure_phpmailer'), '1.2 platform_ensure_phpmailer() is defined');
assert_true(function_exists('handle_platform_forgot_password'), '1.3 handle_platform_forgot_password() is defined');
assert_true(function_exists('handle_platform_reset_password'), '1.4 handle_platform_reset_password() is defined');

$loaded = false;
try {
    $loaded = platform_ensure_phpmailer();
    assert_true(true, '1.5 platform_ensure_phpmailer() does not throw when library is missing');
} catch (\Throwable $e) {
    assert_eq('no throw', $e->getMessage(), '1.5 platform_ensure_phpmailer() does not throw when library is missing');
}
assert_true(is_bool($loaded), '1.6 platform_ensure_phpmailer() returns bool');

$src = (string) file_get_contents($mod);
assert_true(!preg_match('/require_once\s+\$pm\s*\.\s*[\'"]Exception\.php[\'"]/', $src)
    || str_contains($src, 'is_file($pm . \'PHPMailer.php\')'),
    '1.7 PHPMailer is only required after an is_file() guard');
assert_true(!str_contains($src, "\$pm = '/var/www/hoaph-app/PHPMailer/';"),
    '1.8 Does not hard-require the stale /var/www/hoaph-app/PHPMailer/ path');

$dummyPdo = in_array('sqlite', PDO::getAvailableDrivers(), true)
    ? new PDO('sqlite::memory:')
    : null;
if ($dummyPdo === null) {
    echo "  · 2.x skipped (no sqlite PDO driver; validation already covered locally)\n";
} else {
$r = handle_platform_forgot_password($dummyPdo, ['email' => 'not-an-email']);
assert_eq('error', $r['status'] ?? null, '2.1 Invalid email is rejected');
assert_true(isset($r['message']) && $r['message'] !== '', '2.2 Invalid email returns a message');

$r = handle_platform_forgot_password($dummyPdo, []);
assert_eq('error', $r['status'] ?? null, '2.3 Missing email is rejected');

$r = handle_platform_validate_reset_token($dummyPdo, ['token' => '']);
assert_eq('error', $r['status'] ?? null, '2.4 Empty reset token is rejected');

$r = handle_platform_reset_password($dummyPdo, [
    'token' => 'abc',
    'password' => 'short',
    'confirm_password' => 'short',
]);
assert_eq('error', $r['status'] ?? null, '2.5 Short password is rejected');
}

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
