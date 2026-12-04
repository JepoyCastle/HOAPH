<?php
declare(strict_types=1);

/**
 * tests/test_wizard_resume.php  (HOAPH-16)
 *
 * The setup wizard is optional and resumable. Each saved step records wizard_step_N_completed_at in the HOA's
 * own database, and get_wizard reopens at the step after the furthest one saved (step 1 for a wizard nobody has
 * saved a step in; never reopened once launched). Runs the real handlers against scratch databases (one for the
 * platform, one for the HOA).
 *
 * Needs /etc/hoaph-saas/config.php with a "test" database name. Never run on production.
 */

error_reporting(E_ALL);
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no) || str_contains($str, 'http_response_code')) {
        return true;
    }
    throw new \ErrorException($str, 0, $no, $file, $line);
});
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
if (!is_readable($cfg_path)) { echo "No $cfg_path: cannot run here.\n"; exit(2); }
$cfg = require $cfg_path;
if (!str_contains((string) ($cfg['db_name'] ?? ''), 'test')) { echo "Refusing to run against a non-test configuration.\n"; exit(2); }

require_once __DIR__ . '/../php/db.php';
foreach (['saas_auth', 'saas_dashboard', 'saas_billing', 'saas_account', 'saas_wizard'] as $m) {
    require_once __DIR__ . '/../php/modules/' . $m . '.php';
}

$host = $cfg['db_host'] ?? 'localhost';
$root = new PDO("mysql:host=$host;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$plat = 'hoaph_wizresume_platform_test_db';
$hoa  = 'hoaph_wizresume_hoa_test_db';
$tenant_cfg = '/etc/hoaph-saas/tenants/hoaph_wizresume.php';
foreach ([$plat, $hoa] as $d) {
    $root->exec("DROP DATABASE IF EXISTS `$d`");
    $root->exec("CREATE DATABASE `$d` DEFAULT CHARSET=utf8mb4");
}
@mkdir(dirname($tenant_cfg), 0777, true);
file_put_contents($tenant_cfg, "<?php\nreturn ['db_host' => " . var_export($host, true) . ", 'db_name' => '$hoa', 'db_user' => " . var_export($cfg['db_user'], true) . ", 'db_pass' => " . var_export($cfg['db_pass'], true) . "];\n");
register_shutdown_function(function () use ($root, $plat, $hoa, $tenant_cfg) {
    @unlink($tenant_cfg);
    $root->exec("DROP DATABASE IF EXISTS `$plat`");
    $root->exec("DROP DATABASE IF EXISTS `$hoa`");
});

$pdo = new PDO("mysql:host=$host;dbname=$plat;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$tdb = new PDO("mysql:host=$host;dbname=$hoa;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE saas_tenants (id INT AUTO_INCREMENT PRIMARY KEY, hoa_name VARCHAR(200), slug VARCHAR(100), status VARCHAR(32) DEFAULT 'active', wizard_completed TINYINT(1) DEFAULT 0, updated_at DATETIME NULL)");
$pdo->exec("CREATE TABLE saas_users (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT, email VARCHAR(255), role VARCHAR(20) DEFAULT 'owner')");
$pdo->exec("INSERT INTO saas_tenants (hoa_name, slug, status) VALUES ('Resume HOA', 'wizresume', 'active')");
$tid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO saas_users (tenant_id, email) VALUES ($tid, 'owner@example.test')");
$tdb->exec("CREATE TABLE settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value TEXT NULL)");
$tdb->exec("CREATE TABLE products_services (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(50) UNIQUE, name VARCHAR(150), description TEXT NULL, category VARCHAR(20), pricing_type VARCHAR(20), unit_amount DECIMAL(12,2) DEFAULT 0, is_recurring TINYINT DEFAULT 0, recurrence_interval VARCHAR(20) NULL, status VARCHAR(20), is_system TINYINT DEFAULT 0, sort_order INT DEFAULT 0)");

function step_of(PDO $pdo, int $tid): int {
    $r = handle_saas_get_wizard($pdo, $tid);
    return (int) ($r['data']['step'] ?? -1);
}
function stamp(PDO $tdb, int $n): string {
    return (string) $tdb->query("SELECT setting_value FROM settings WHERE setting_key = 'wizard_step_{$n}_completed_at'")->fetchColumn();
}

echo "── 1. A wizard nobody has saved a step in opens at step 1\n";
check(step_of($pdo, $tid) === 1, '1.1 first visit: step 1');

echo "\n── 2. Saving a step records it and moves the resume point on\n";
$r = handle_saas_save_wizard($pdo, $tid, ['step' => 1, 'settings' => ['company_name' => 'Resume HOA', 'hoa_contact_email' => 'owner@example.test']]);
check(($r['status'] ?? '') === 'success', '2.1 step 1 saves', json_encode($r));
check(stamp($tdb, 1) !== '' && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', stamp($tdb, 1)) === 1, '2.2 step 1 is stamped');
check(step_of($pdo, $tid) === 2, '2.3 reopening resumes at step 2');
$r = handle_saas_save_wizard($pdo, $tid, ['step' => 2, 'settings' => ['dues_billing_mode' => 'per_sqm', 'pesos_per_sqm' => '9.00']]);
check(($r['status'] ?? '') === 'success', '2.4 step 2 saves', json_encode($r));
check(step_of($pdo, $tid) === 3, '2.5 ...and the wizard resumes at step 3');
check((string) $tdb->query("SELECT unit_amount FROM products_services WHERE code = 'MONTHLY_DUES'")->fetchColumn() === '9.00', '2.6 the dues rate reaches the catalog (unchanged behaviour)');

echo "\n── 3. Skipping around never moves the resume point backwards\n";
$r = handle_saas_save_wizard($pdo, $tid, ['step' => 6, 'settings' => ['module_properties_enabled' => '1']]);
check(($r['status'] ?? '') === 'success', '3.1 step 6 saves', json_encode($r));
check(step_of($pdo, $tid) === 7, '3.2 steps 3 to 5 were skipped: resumes after the furthest step saved (7)');
handle_saas_save_wizard($pdo, $tid, ['step' => 3, 'settings' => ['penalty_enabled' => '0']]);
check(step_of($pdo, $tid) === 7, '3.3 saving an earlier step later does not pull it back');

echo "\n── 4. Edge cases\n";
$r = handle_saas_save_wizard($pdo, $tid, ['step' => 10, 'settings' => ['company_name' => 'Resume HOA']]);
check(stamp($tdb, 10) === '', '4.1 step 10 (review and launch) is stamped by launch, never by a save');
$r = handle_saas_save_wizard($pdo, $tid, ['settings' => ['company_name' => 'Resume HOA']]);
check(($r['status'] ?? '') === 'success' && (int) $tdb->query("SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'wizard\\_step\\_%'")->fetchColumn() === 4, '4.2 a save with no step number records nothing extra');
$pdo->exec("UPDATE saas_tenants SET wizard_completed = 1 WHERE id = $tid");
$r = handle_saas_get_wizard($pdo, $tid);
check(($r['data']['completed'] ?? false) === true && (int) ($r['data']['step'] ?? 0) === 1, '4.3 a launched wizard reports completed and does not resume');

echo "\nResults: $passed/$run passed\n";
if ($failures) {
    echo "\nFailures:\n";
    foreach ($failures as $f) { echo "  ✗ $f\n"; }
    exit(1);
}
