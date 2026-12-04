<?php
declare(strict_types=1);

/**
 * tests/test_onboarding_seed.php  (HOAPH-15)
 *
 * A new tenant database is created from a dump of the demo HOA. saas_neutralize_tenant_seed() must remove
 * the demo values that would be wrong or harmful (dummy SMTP that blocks the platform-mail fallback, the
 * demo's dues rates, invoice counter, 1500-property cap, stray "test" product) without ever touching a value
 * an officer has changed. hoaph_smtp_is_placeholder() keeps the same dummy SMTP from counting as "own mail
 * server" on legacy tenants that already hold it.
 *
 * Needs /etc/hoaph-saas/config.php (local test config). Uses its own scratch database; never run on production.
 */

error_reporting(E_ALL);
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return true;
    }
    throw new \ErrorException($str, 0, $no, $file, $line);
});
putenv('HOAPH_MAIL_TRANSPORT=log');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

$run = $passed = 0;
$failures = [];
function check(bool $cond, string $label, string $detail = ''): void {
    global $run, $passed, $failures;
    $run++;
    if ($cond) { $passed++; echo "  ✓ $label\n"; return; }
    $failures[] = $label . ($detail !== '' ? " — $detail" : '');
    echo "  ✗ $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$cfg_path = '/etc/hoaph-saas/config.php';
if (!is_readable($cfg_path)) {
    echo "No $cfg_path: cannot run here.\n";
    exit(2);
}
$cfg = require $cfg_path;
if (!str_contains((string) ($cfg['db_name'] ?? ''), 'test')) {
    echo "Refusing to run against a non-test configuration.\n";
    exit(2);
}

require_once __DIR__ . '/../php/db.php';
require_once __DIR__ . '/../php/modules/saas_auth.php';
require_once __DIR__ . '/../app/php/modules/email.php';

$host = $cfg['db_host'] ?? 'localhost';
$root = new PDO("mysql:host=$host;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db   = 'hoaph_onboarding_seed_test_db';
$root->exec("DROP DATABASE IF EXISTS `$db`");
$root->exec("CREATE DATABASE `$db` DEFAULT CHARSET=utf8mb4");
$pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
register_shutdown_function(fn () => $root->exec("DROP DATABASE IF EXISTS `$db`"));

$pdo->exec("CREATE TABLE settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value TEXT NULL)");
$pdo->exec("CREATE TABLE products_services (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(50) NOT NULL UNIQUE, name VARCHAR(150) NOT NULL, unit_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00)");

function seed(PDO $pdo): void {
    $pdo->exec('DELETE FROM settings');
    $pdo->exec('DELETE FROM products_services');
    foreach ([
        ['smtp_host', 'smtp.example.com'], ['smtp_port', '587'], ['smtp_secure', 'tls'], ['smtp_user', 'greenfieldhoa@example.com'],
        ['smtp_pass', 'demo_placeholder'], ['terms_version', '2026.04'], ['pesos_per_sqm', '8.00'], ['membership_fee_per_sqm', '32.00'],
        ['setup_wizard_completed', '1'], ['invoice_counter', '132'], ['max_properties', '1500'], ['soa_cutoff_day', '17'],
        ['company_name', 'Keep Me HOA'],
    ] as [$k, $v]) {
        $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, $v]);
    }
    foreach ([['MONTHLY_DUES', 'Monthly Dues', '8.00'], ['MEMBERSHIP_FEE', 'Membership Fee', '32.00'], ['BOND_INTERIOR', 'Construction Bond - Interior', '10000.00'], ['test', 'test', '300.00'], ['CAR_STICKER', 'Car Sticker', '0.00']] as [$c, $n, $a]) {
        $pdo->prepare('INSERT INTO products_services (code, name, unit_amount) VALUES (?, ?, ?)')->execute([$c, $n, $a]);
    }
}
function setting(PDO $pdo, string $k): string {
    return (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = " . $pdo->quote($k))->fetchColumn();
}
function amount(PDO $pdo, string $code): string {
    return (string) $pdo->query("SELECT unit_amount FROM products_services WHERE code = " . $pdo->quote($code))->fetchColumn();
}

echo "── 1. A fresh demo seed is neutralized\n";
seed($pdo);
saas_neutralize_tenant_seed($pdo);
check(setting($pdo, 'smtp_host') === '' && setting($pdo, 'smtp_user') === '' && setting($pdo, 'smtp_pass') === '', '1.1 the dummy SMTP host, user and password are blank');
check(setting($pdo, 'pesos_per_sqm') === '' && setting($pdo, 'membership_fee_per_sqm') === '', '1.2 the demo dues rates are blank');
check(amount($pdo, 'MONTHLY_DUES') === '0.00' && amount($pdo, 'MEMBERSHIP_FEE') === '0.00', '1.3 the catalog dues and membership fee start at 0.00, not the demo 8.00 and 32.00');
check(setting($pdo, 'invoice_counter') === '0', '1.4 invoice numbering starts at 1, not 133');
check(setting($pdo, 'max_properties') === '999999', '1.5 the property cap is the "unlimited" marker, not 1500');
check(setting($pdo, 'setup_wizard_completed') === '0' && setting($pdo, 'terms_version') === '', '1.6 no claim that the wizard was run or Terms accepted');
check((int) $pdo->query("SELECT COUNT(*) FROM products_services WHERE code = 'test'")->fetchColumn() === 0, '1.7 the stray "test" product is gone');
check(amount($pdo, 'BOND_INTERIOR') === '10000.00' && amount($pdo, 'CAR_STICKER') === '0.00', '1.8 other catalog rows are untouched');
check(setting($pdo, 'soa_cutoff_day') === '17' && setting($pdo, 'smtp_port') === '587' && setting($pdo, 'company_name') === 'Keep Me HOA', '1.9 unrelated settings are untouched');

echo "\n── 2. Anything an officer changed is never touched, and a re-run is a no-op\n";
seed($pdo);
$pdo->exec("UPDATE settings SET setting_value = 'mail.realhoa.ph' WHERE setting_key = 'smtp_host'");
$pdo->exec("UPDATE settings SET setting_value = 'treasurer@realhoa.ph' WHERE setting_key = 'smtp_user'");
$pdo->exec("UPDATE settings SET setting_value = '12.50' WHERE setting_key = 'pesos_per_sqm'");
$pdo->exec("UPDATE settings SET setting_value = '250' WHERE setting_key = 'invoice_counter'");
$pdo->exec("UPDATE settings SET setting_value = '300' WHERE setting_key = 'max_properties'");
$pdo->exec("UPDATE products_services SET unit_amount = 15.00 WHERE code = 'MONTHLY_DUES'");
$pdo->exec("UPDATE products_services SET name = 'Test Product' WHERE code = 'test'");
saas_neutralize_tenant_seed($pdo);
check(setting($pdo, 'smtp_host') === 'mail.realhoa.ph' && setting($pdo, 'smtp_user') === 'treasurer@realhoa.ph', '2.1 a real SMTP host and user are kept');
check(setting($pdo, 'smtp_pass') === '', '2.2 (only the demo password value was blanked)');
check(setting($pdo, 'pesos_per_sqm') === '12.50' && amount($pdo, 'MONTHLY_DUES') === '15.00', '2.3 a rate the officer set is kept');
check(setting($pdo, 'invoice_counter') === '250' && setting($pdo, 'max_properties') === '300', '2.4 a counter and cap that moved off the seed are kept');
check((int) $pdo->query("SELECT COUNT(*) FROM products_services WHERE code = 'test'")->fetchColumn() === 1, '2.5 a "test" product with a different name is kept');
$before = $pdo->query('SELECT setting_key, setting_value FROM settings ORDER BY setting_key')->fetchAll(PDO::FETCH_KEY_PAIR);
saas_neutralize_tenant_seed($pdo);
check($before === $pdo->query('SELECT setting_key, setting_value FROM settings ORDER BY setting_key')->fetchAll(PDO::FETCH_KEY_PAIR), '2.6 running it again changes nothing');

echo "\n── 3. A placeholder SMTP never counts as the tenant's own mail server\n";
foreach ([
    ['smtp.example.com', 'greenfieldhoa@example.com', 'demo_placeholder', true],
    ['SMTP.EXAMPLE.COM', 'x@realhoa.ph', 'realpass', true],
    ['mail.example.org', 'x@realhoa.ph', 'realpass', true],
    ['smtp.gmail.com', 'someone@example.com', 'realpass', true],
    ['smtp.gmail.com', 'treasurer@realhoa.ph', 'demo_placeholder', true],
    ['smtp.gmail.com', 'treasurer@realhoa.ph', 'app-password-123', false],
    ['mail.realhoa.ph', 'treasurer@realhoa.ph', 'realpass', false],
    ['notexample.com', 'a@b.ph', 'p', false],
] as [$h, $u, $p, $want]) {
    check(hoaph_smtp_is_placeholder(['smtp_host' => $h, 'smtp_user' => $u, 'smtp_pass' => $p]) === $want, "3.1 $h / $u: " . ($want ? 'placeholder' : 'a real server'));
}
seed($pdo);                      // legacy tenant that still holds the demo SMTP
$smtp = get_effective_smtp_settings($pdo);
check($smtp['using_platform_fallback'] === true && $smtp['smtp_host'] === ($cfg['smtp_host'] ?? ''), '3.2 a tenant that still holds the demo SMTP falls back to the platform mailbox');
$pdo->exec("UPDATE settings SET setting_value = 'mail.realhoa.ph' WHERE setting_key = 'smtp_host'");
$pdo->exec("UPDATE settings SET setting_value = 'treasurer@realhoa.ph' WHERE setting_key = 'smtp_user'");
$pdo->exec("UPDATE settings SET setting_value = 'a-real-password' WHERE setting_key = 'smtp_pass'");
$smtp = get_effective_smtp_settings($pdo);
check($smtp['using_platform_fallback'] === false && $smtp['smtp_host'] === 'mail.realhoa.ph', '3.3 a real tenant SMTP is still used as its own');

echo "\nResults: $passed/$run passed\n";
if ($failures) {
    echo "\nFailures:\n";
    foreach ($failures as $f) { echo "  ✗ $f\n"; }
    exit(1);
}
