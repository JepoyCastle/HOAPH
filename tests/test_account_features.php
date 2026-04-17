<?php
/**
 * Quick smoke test for account deletion + portal toggle features.
 * Run on VPS: php /tmp/test_account_features.php
 */
declare(strict_types=1);

$cfg = require '/etc/hoaph-saas/config.php';
$pdo = new PDO(
    "mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4",
    $cfg['db_user'],
    $cfg['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

require_once '/var/www/hoaph/php/modules/saas_account.php';
require_once '/var/www/hoaph/php/modules/saas_dashboard.php';

$pass = 0;
$fail = 0;
function test(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { echo "  PASS: $name\n"; $pass++; }
    else     { echo "  FAIL: $name\n"; $fail++; }
}

echo "\n=== Account Features Smoke Tests ===\n\n";

// ── Test 1: get_tenant_db_connection ───────────────────────────────────────
echo "1. get_tenant_db_connection()\n";
$t_pdo = get_tenant_db_connection('nuvista-la-bubu');
test('Valid slug returns PDO', $t_pdo instanceof PDO);
$bad_pdo = get_tenant_db_connection('nonexistent-slug-xyz');
test('Invalid slug returns null', $bad_pdo === null);
$evil_pdo = get_tenant_db_connection('../../etc/passwd');
test('Path traversal returns null', $evil_pdo === null);

// ── Test 2: Portal toggle ──────────────────────────────────────────────────
echo "\n2. Portal toggle\n";
// Get tenant_id for nuvista-la-bubu
$t = $pdo->prepare('SELECT id FROM saas_tenants WHERE slug = ? LIMIT 1');
$t->execute(['nuvista-la-bubu']);
$tenant = $t->fetch();
$tid = (int) $tenant['id'];

// Get portal status
$status = handle_saas_get_portal_status($pdo, $tid);
test('get_portal_status returns success', $status['status'] === 'success');
test('Response has portal_enabled key', isset($status['data']['portal_enabled']));
test('Response has can_toggle key', isset($status['data']['can_toggle']));

// Toggle off
$off = handle_saas_toggle_portal($pdo, $tid, ['enabled' => false]);
test('Toggle off returns success', $off['status'] === 'success');
test('Portal is now disabled', $off['data']['portal_enabled'] === false);

// Verify in tenant DB
$check_pdo = get_tenant_db_connection('nuvista-la-bubu');
$s = $check_pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'portal_enabled'");
$s->execute();
$val = $s->fetchColumn();
test('Tenant DB has portal_enabled=0', $val === '0');

// Toggle back on
$on = handle_saas_toggle_portal($pdo, $tid, ['enabled' => true]);
test('Toggle on returns success', $on['status'] === 'success');
test('Portal is now enabled', $on['data']['portal_enabled'] === true);

// ── Test 3: Delete account guards ──────────────────────────────────────────
echo "\n3. Delete account guards\n";

// Missing password
$r = handle_saas_delete_account($pdo, 3, $tid, []);
test('Missing password → error', $r['status'] === 'error');

// Wrong password
$r = handle_saas_delete_account($pdo, 3, $tid, ['password' => 'wrongpassword']);
test('Wrong password → error', $r['status'] === 'error');

// Check subscription guard (tenant 4 has trial subscription which is trialing)
$sub_check = $pdo->prepare("SELECT status FROM saas_subscriptions WHERE tenant_id = ? ORDER BY id DESC LIMIT 1");
$sub_check->execute([$tid]);
$sub_status = $sub_check->fetchColumn();
if ($sub_status && in_array($sub_status, ['trialing', 'active', 'past_due'])) {
    // Need a valid user to test this - get user for this tenant
    $u = $pdo->prepare('SELECT id FROM saas_users WHERE tenant_id = ? LIMIT 1');
    $u->execute([$tid]);
    $uid = (int) $u->fetchColumn();
    // We still can't test without the real password, but the subscription check should block
    echo "  INFO: Tenant has {$sub_status} subscription (deletion would be blocked)\n";
}

// ── Test 4: Toggle validation ──────────────────────────────────────────────
echo "\n4. Toggle validation\n";
$r = handle_saas_toggle_portal($pdo, $tid, []);
test('Missing enabled field → error', $r['status'] === 'error');

$r = handle_saas_toggle_portal($pdo, 99999, ['enabled' => true]);
test('Non-existent tenant → error', $r['status'] === 'error');

// ── Test 5: Dashboard includes portal_enabled ──────────────────────────────
echo "\n5. Dashboard includes portal_enabled\n";
$u = $pdo->prepare('SELECT id FROM saas_users WHERE tenant_id = ? LIMIT 1');
$u->execute([$tid]);
$uid = (int) $u->fetchColumn();

// We need a session for the dashboard, simulate it
if (session_status() === PHP_SESSION_NONE) session_start();
$_SESSION['saas_user_id'] = $uid;
$_SESSION['saas_tenant_id'] = $tid;

$dash = handle_saas_get_dashboard($pdo, $uid, $tid);
test('Dashboard returns success', $dash['status'] === 'success');
test('Dashboard has portal_enabled', array_key_exists('portal_enabled', $dash['data']));
test('portal_enabled is boolean', is_bool($dash['data']['portal_enabled']));

// ── Summary ────────────────────────────────────────────────────────────────
echo "\n=== Results: {$pass} passed, {$fail} failed ===\n";
exit($fail > 0 ? 1 : 0);
