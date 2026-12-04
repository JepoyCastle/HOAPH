<?php
declare(strict_types=1);

/**
 * tests/test_tenant_resolver_lock.php  (HOAPH-PRICING 3/3)
 *
 * The trial lock. Runs the real app/php/tenant_resolver.php (through tests/helpers/resolver_probe.php,
 * one process per simulated request) against a scratch platform database, for every audience that can be
 * locked out: the officer app (page and API), the homeowner portal and the guard portal.
 *
 * Rule under test: open only while the wizard is done AND the account is active AND (the trial or the
 * 15 days after it have not run out, OR an active/past_due subscription is within its paid period + 15
 * days). A "trialing" subscription row and an account status of "active" grant nothing by themselves.
 *
 * Needs /etc/hoaph-saas/config.php whose db_name contains "test" (it drops and recreates that database).
 * NEVER run against production.
 */

$cfg_path = '/etc/hoaph-saas/config.php';
if (!is_readable($cfg_path)) {
    echo "No $cfg_path: cannot run the resolver tests here.\n";
    exit(2);
}
$cfg = require $cfg_path;
$db  = (string) ($cfg['db_name'] ?? '');
if (!str_contains($db, 'test')) {
    echo "Refusing to run: the configured platform database \"$db\" is not a test database.\n";
    exit(2);
}
date_default_timezone_set('Asia/Manila');

$run = $passed = 0;
$failures = [];
function check(bool $cond, string $label, string $detail = ''): void {
    global $run, $passed, $failures;
    $run++;
    if ($cond) { $passed++; echo "  ✓ $label\n"; return; }
    $failures[] = $label . ($detail !== '' ? " — $detail" : '');
    echo "  ✗ $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$root = new PDO('mysql:host=' . ($cfg['db_host'] ?? 'localhost') . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec("DROP DATABASE IF EXISTS `$db`");
$root->exec("CREATE DATABASE `$db` DEFAULT CHARSET=utf8mb4");
$pdo = new PDO('mysql:host=' . ($cfg['db_host'] ?? 'localhost') . ";dbname=$db;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE saas_tenants (id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(100) NOT NULL, wizard_completed TINYINT(1) NOT NULL DEFAULT 0,
    trial_ends_at DATETIME NULL, status VARCHAR(32) NOT NULL DEFAULT 'active')");
$pdo->exec("CREATE TABLE saas_subscriptions (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL, status VARCHAR(20) NOT NULL,
    current_period_end DATETIME NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");

$slug      = 'lockprobe';
$host      = $slug . '.hoaph.site';
$tenantCfg = '/etc/hoaph-saas/tenants/hoaph_lockprobe.php';
$cacheFile = '/tmp/hoaph_sub_lockprobe.json';
@mkdir(dirname($tenantCfg), 0777, true);
@mkdir(dirname($cacheFile), 0777, true);
file_put_contents($tenantCfg, "<?php\nreturn ['db_host' => '127.0.0.1', 'db_name' => 'hoaph_lockprobe', 'db_user' => 'x', 'db_pass' => 'x', 'db_charset' => 'utf8mb4'];\n");
register_shutdown_function(function () use ($tenantCfg, $cacheFile, $root, $db) {
    @unlink($tenantCfg);
    @unlink($cacheFile);
    $root->exec("DROP DATABASE IF EXISTS `$db`");
});

$probe = realpath(__DIR__ . '/helpers/resolver_probe.php');
const AUDIENCES = [
    'officer page' => ['/index.php', ''],
    'officer API'  => ['/php/api.php', 'application/json'],
    'portal page'  => ['/portal/index.php', ''],
    'portal API'   => ['/php/portal_api.php', 'application/json'],
    'guard page'   => ['/guardportal/index.php', ''],
    'guard API'    => ['/php/guard_api.php', 'application/json'],
];
/** @return array{out:string,http:int} */
function request(string $probe, string $host, string $script, string $accept): array {
    putenv('PROBE_HOST=' . $host);
    putenv('PROBE_SCRIPT=' . $script);
    putenv('PROBE_ACCEPT=' . $accept);
    $out = (string) shell_exec('"' . PHP_BINARY . '" "' . $probe . '" 2>NUL');
    preg_match('/\[HTTP (\d+)\]\s*$/', $out, $m);
    return ['out' => $out, 'http' => (int) ($m[1] ?? 0)];
}
function ago(int $days): string { return date('Y-m-d H:i:s', strtotime("-{$days} days")); }
function ahead(int $days): string { return date('Y-m-d H:i:s', strtotime("+{$days} days")); }
function setup(PDO $pdo, string $slug, string $trial_end, array $over = [], ?array $sub = null): void {
    global $cacheFile;
    @unlink($cacheFile);
    $pdo->exec('DELETE FROM saas_subscriptions');
    $pdo->exec('DELETE FROM saas_tenants');
    $pdo->prepare('INSERT INTO saas_tenants (slug, wizard_completed, trial_ends_at, status) VALUES (?, ?, ?, ?)')
        ->execute([$slug, $over['wizard'] ?? 1, $trial_end, $over['status'] ?? 'active']);
    if ($sub !== null) {
        $pdo->prepare('INSERT INTO saas_subscriptions (tenant_id, status, current_period_end) VALUES (?, ?, ?)')
            ->execute([(int) $pdo->lastInsertId(), $sub[0], $sub[1]]);
    }
}
function all_open(string $label, string $probe, string $host, bool $expect_open): void {
    foreach (AUDIENCES as $name => [$script, $accept]) {
        $r = request($probe, $host, $script, $accept);
        $open = str_contains($r['out'], 'OPEN slug=lockprobe');
        check($open === $expect_open, "$label: $name is " . ($expect_open ? 'open' : 'locked'), $expect_open === $open ? '' : trim(substr($r['out'], 0, 160)));
    }
}

echo "── 1. Inside the trial, and inside the 15-day grace after it: open for everyone\n";
setup($pdo, $slug, ahead(5));
all_open('1.1 trial running', $probe, $host, true);
setup($pdo, $slug, ago(10));
all_open('1.2 trial ended 10 days ago (grace)', $probe, $host, true);
setup($pdo, $slug, ago(14));
all_open('1.3 trial ended 14 days ago (last day of grace)', $probe, $host, true);

echo "\n── 2. Trial and grace over, nothing paid: locked, and each audience hears the right thing\n";
setup($pdo, $slug, ago(16));
all_open('2.1 trial ended 16 days ago', $probe, $host, false);
$r = request($probe, $host, '/index.php', '');
check($r['http'] === 402, '2.2 officer page: HTTP 402', (string) $r['http']);
check(str_contains($r['out'], 'Your HOA PH trial has ended') && str_contains($r['out'], 'https://hoaph.site/#billing'), '2.3 officer page: says the trial ended and links to billing');
check(str_contains($r['out'], 'Nothing has been deleted'), '2.4 officer page: says nothing was deleted');
$r = request($probe, $host, '/php/api.php', 'application/json');
$j = json_decode(trim(preg_replace('/\[HTTP \d+\]\s*$/', '', $r['out'])), true) ?: [];
check($r['http'] === 402 && ($j['code'] ?? '') === 'subscription_required', '2.5 officer API: 402 with code subscription_required', $r['out']);
check(($j['redirect_to'] ?? '') === 'https://hoaph.site/#billing', '2.6 officer API: redirect_to the billing page');
foreach (['portal page' => '/portal/index.php', 'guard page' => '/guardportal/index.php'] as $name => $script) {
    $r = request($probe, $host, $script, '');
    check($r['http'] === 403 && str_contains($r['out'], 'Service paused') && str_contains($r['out'], 'contact your HOA office'), "2.7 $name: 403 \"Service paused, contact your HOA office\"");
    check(!str_contains($r['out'], 'hoaph.site/#billing') && !str_contains($r['out'], 'Subscribe'), "2.8 $name: does not send a homeowner or guard to billing");
}
foreach (['portal API' => '/php/portal_api.php', 'guard API' => '/php/guard_api.php'] as $name => $script) {
    $r = request($probe, $host, $script, 'application/json');
    $j = json_decode(trim(preg_replace('/\[HTTP \d+\]\s*$/', '', $r['out'])), true) ?: [];
    check($r['http'] === 403 && ($j['code'] ?? '') === 'service_paused' && !isset($j['redirect_to']), "2.9 $name: 403 service_paused, no redirect", $r['out']);
}

echo "\n── 3. A subscription keeps it open, for its paid period plus 15 days\n";
setup($pdo, $slug, ago(60), [], ['active', ahead(10)]);
all_open('3.1 active, paid until 10 days from now', $probe, $host, true);
setup($pdo, $slug, ago(60), [], ['active', ago(10)]);
all_open('3.2 active, period ended 10 days ago (grace)', $probe, $host, true);
setup($pdo, $slug, ago(60), [], ['active', ago(16)]);
all_open('3.3 active, period ended 16 days ago', $probe, $host, false);
setup($pdo, $slug, ago(60), [], ['past_due', ago(10)]);
all_open('3.4 past_due, period ended 10 days ago (grace)', $probe, $host, true);
setup($pdo, $slug, ago(60), [], ['past_due', ago(16)]);
all_open('3.5 past_due, period ended 16 days ago', $probe, $host, false);

echo "\n── 4. Things that must NOT open it\n";
setup($pdo, $slug, ago(60), [], ['trialing', ahead(20)]);
all_open('4.1 a "trialing" subscription row with an expired trial', $probe, $host, false);
setup($pdo, $slug, ago(60), [], ['cancelled', ahead(20)]);
all_open('4.2 a cancelled subscription', $probe, $host, false);
setup($pdo, $slug, ago(60), [], ['expired', ahead(20)]);
all_open('4.3 an expired subscription', $probe, $host, false);
setup($pdo, $slug, ago(60));
all_open('4.4 account status "active" alone (the old hole)', $probe, $host, false);
$pdo->exec('DELETE FROM saas_tenants'); $pdo->prepare('INSERT INTO saas_tenants (slug, wizard_completed, trial_ends_at, status) VALUES (?, 1, NULL, ?)')->execute([$slug, 'active']);
@unlink($cacheFile);
all_open('4.5 no trial date and no subscription', $probe, $host, false);

echo "\n── 5. Suspended or cancelled accounts are locked even inside the trial\n";
foreach (['suspended', 'cancelled'] as $st) {
    setup($pdo, $slug, ahead(5), ['status' => $st]);
    all_open("5.1 $st account with a running trial", $probe, $host, false);
}
setup($pdo, $slug, ahead(5), ['status' => 'suspended']);
$r = request($probe, $host, '/php/api.php', 'application/json');
$j = json_decode(trim(preg_replace('/\[HTTP \d+\]\s*$/', '', $r['out'])), true) ?: [];
check($r['http'] === 403 && ($j['code'] ?? '') === 'account_suspended' && !isset($j['redirect_to']), '5.2 officer API: 403 account_suspended, no billing redirect', $r['out']);
$r = request($probe, $host, '/index.php', '');
check($r['http'] === 403 && str_contains($r['out'], 'suspended') && !str_contains($r['out'], 'Go to billing'), '5.3 officer page: says suspended, no billing button');

echo "
── 6. The setup wizard is optional: it never opens or closes the door (HOAPH-16)
";
setup($pdo, $slug, ahead(5), ['wizard' => 0]);
all_open('6.1 wizard never run, trial running', $probe, $host, true);
setup($pdo, $slug, ago(10), ['wizard' => 0]);
all_open('6.2 wizard never run, inside the grace', $probe, $host, true);
setup($pdo, $slug, ago(16), ['wizard' => 0]);
all_open('6.3 wizard never run, trial and grace over: locked all the same', $probe, $host, false);
setup($pdo, $slug, ago(16), ['wizard' => 1]);
all_open('6.4 wizard finished, trial and grace over: still locked', $probe, $host, false);

echo "\n── 7. Caching: only access is cached, and only briefly\n";
setup($pdo, $slug, ahead(5));
$r = request($probe, $host, '/php/api.php', 'application/json');
check(str_contains($r['out'], 'OPEN') && is_file($cacheFile), '7.1 an open request writes the access cache');
$pdo->exec("UPDATE saas_tenants SET trial_ends_at = '" . ago(60) . "'");
$r = request($probe, $host, '/php/api.php', 'application/json');
check(str_contains($r['out'], 'OPEN'), '7.2 within the 5-minute cache window the earlier "open" still stands');
@unlink($cacheFile);
$r = request($probe, $host, '/php/api.php', 'application/json');
check($r['http'] === 402 && !is_file($cacheFile), '7.3 once the cache is gone the lock applies, and a lock is never cached');
$pdo->exec("UPDATE saas_tenants SET trial_ends_at = '" . ahead(5) . "'");
$r = request($probe, $host, '/php/api.php', 'application/json');
check(str_contains($r['out'], 'OPEN'), '7.4 a locked tenant opens again the moment it is allowed (no sticky denial)');

echo "\n── 8. The lock never touches other hosts\n";
$r = request($probe, 'hoaph.site', '/index.php', '');
check(str_contains($r['out'], 'OPEN slug='), '8.1 the main site is not a tenant and is never locked');

echo "\nResults: $passed/$run passed\n";
if ($failures) {
    echo "\nFailures:\n";
    foreach ($failures as $f) { echo "  ✗ $f\n"; }
    exit(1);
}
