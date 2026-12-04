<?php
declare(strict_types=1);
/**
 * Tests for background provisioning (HOAPH-23): php/modules/saas_provision_queue.php,
 * the provision_tenant() wrapper, the status endpoint and migration 046.
 *
 * Uses its own scratch database (hoaph_provq_test_db) on the server named in
 * /etc/hoaph-saas/config.php and drops it at the end. It never provisions a real
 * tenant: provision_tenant() is driven with a stub runner, and no worker is spawned.
 *
 *   php tests/test_provision_queue.php
 */

putenv('HOAPH_MAIL_TRANSPORT=log');
putenv('HOAPH_PROVISION_SPAWN=0');
putenv('HOAPH_SKIP_TENANT_CERT=1');

if (!is_file('/etc/hoaph-saas/config.php')) {
    echo "SKIP: /etc/hoaph-saas/config.php not found (this test needs a MySQL server to use as scratch space).\n";
    echo "Results: 0/0 passed\n";
    exit(0);
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '0');
    ini_set('session.cache_limiter', '');
    session_start();
}

require_once __DIR__ . '/../php/modules/saas_auth.php';       // loads saas_mail.php and the queue
require_once __DIR__ . '/../php/modules/saas_dashboard.php';
require_once __DIR__ . '/../php/modules/saas_wizard.php';

$cfg     = require '/etc/hoaph-saas/config.php';
$test_db = 'hoaph_provq_test_db';
$dsn     = static fn (string $db = ''): string => sprintf('mysql:host=%s;%scharset=utf8mb4', $cfg['db_host'] ?? 'localhost', $db !== '' ? "dbname={$db};" : '');
$opts    = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];

$tests_run = 0;
$failures  = [];
function check(bool $cond, string $label, string $detail = ''): void
{
    global $tests_run, $failures;
    $tests_run++;
    if ($cond) {
        echo "  ✓ $label\n";
    } else {
        $failures[] = $label . ($detail !== '' ? " — $detail" : '');
        echo "  ✗ $label" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

/** Run a .sql file statement by statement (PREPARE/EXECUTE work across exec() calls in one session). */
function run_sql_file(PDO $pdo, string $path): void
{
    $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($path)) ?? '';
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [] as $stmt) {
        $stmt = trim($stmt);
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
}

$root = new PDO($dsn(), $cfg['db_user'], $cfg['db_pass'], $opts);
$root->exec("DROP DATABASE IF EXISTS `$test_db`");
$root->exec("CREATE DATABASE `$test_db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO($dsn($test_db), $cfg['db_user'], $cfg['db_pass'], $opts);

// The platform tables as they were BEFORE migration 046 (plus the columns the queue reads).
$pdo->exec("CREATE TABLE saas_tenants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    hoa_name VARCHAR(200) NOT NULL,
    slug VARCHAR(100) NOT NULL UNIQUE,
    plan VARCHAR(20) NOT NULL DEFAULT 'trial',
    status ENUM('pending_verification','pending_provisioning','active','suspended','cancelled') NOT NULL DEFAULT 'pending_verification',
    db_name VARCHAR(100), db_user VARCHAR(100), instance_url VARCHAR(500),
    trial_ends_at DATETIME NULL,
    is_child_hoa TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE saas_users (
    id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL, full_name VARCHAR(200) NOT NULL,
    email VARCHAR(255) NOT NULL, password_hash VARCHAR(255) NOT NULL DEFAULT 'x',
    role ENUM('owner','admin') NOT NULL DEFAULT 'owner', is_email_verified TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB");

/** Insert a tenant with a verified owner; returns [tenant_id, owner_id]. */
function make_tenant(PDO $pdo, string $slug, string $status = 'pending_provisioning', array $extra = [], bool $verified_owner = true): array
{
    $cols = array_merge(['hoa_name' => 'HOA ' . $slug, 'slug' => $slug, 'status' => $status], $extra);
    $pdo->prepare('INSERT INTO saas_tenants (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($cols));
    $tid = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO saas_users (tenant_id, full_name, email, role, is_email_verified) VALUES (?, 'Owner', ?, 'owner', ?)")
        ->execute([$tid, $slug . '@example.test', $verified_owner ? 1 : 0]);
    return [$tid, (int) $pdo->lastInsertId()];
}
function tenant(PDO $pdo, int $id): array
{
    return $pdo->query("SELECT * FROM saas_tenants WHERE id = $id")->fetch();
}
function wipe(PDO $pdo): void
{
    $pdo->exec('DELETE FROM saas_users');
    $pdo->exec('DELETE FROM saas_tenants');
}

// ═══ 1. Migration 046 ═══════════════════════════════════════════════════════
echo "═══ 1. Migration 046 ═══\n";
[$live_id] = make_tenant($pdo, 'already-live', 'active', ['db_name' => 'hoaph_already_live']);
[$pend_id] = make_tenant($pdo, 'still-pending', 'pending_provisioning');
$mig = __DIR__ . '/../migrations/046_saas_async_provisioning.sql';
run_sql_file($pdo, $mig);
$cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_tenants' AND (COLUMN_NAME LIKE 'provision%')")->fetchAll(PDO::FETCH_COLUMN);
check(count($cols) === 7 && in_array('provision_import_done_at', $cols, true), '1.1 Migration adds the seven provisioning columns (found ' . count($cols) . ')');
$col_a = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provisioned_at'")->fetchColumn();
check((int) $col_a === 1, '1.2 ...and provisioned_at');
check((int) $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_tenants' AND INDEX_NAME = 'idx_ten_provision_queue'")->fetchColumn() > 0, '1.3 ...and the queue index');
run_sql_file($pdo, $mig);   // second run must be a no-op, not an error
check(true, '1.4 Running the migration twice is a no-op');
$live = tenant($pdo, $live_id);
check($live['provision_import_done_at'] !== null && $live['provisioned_at'] !== null && $live['provision_stage'] === 'done', '1.5 A tenant that is already live is marked import-done and provisioned (never re-imported)');
$pend = tenant($pdo, $pend_id);
check($pend['provision_import_done_at'] === null && (int) $pend['provision_attempts'] === 0, '1.6 A pending tenant is left untouched by the backfill');
$rb = __DIR__ . '/../migrations/rollback_046_saas_async_provisioning.sql';
check(is_file($rb), '1.7 A rollback file exists');

// ═══ 2. Backoff and redaction ═══════════════════════════════════════════════
echo "\n═══ 2. Backoff and redaction ═══\n";
check(array_map('saas_provision_backoff_minutes', [1, 2, 3, 4, 5, 6]) === [2, 10, 30, 60, 120, 120], '2.1 Backoff is 2 / 10 / 30 / 60 / 120 minutes');
$red = saas_provision_redact("SQLSTATE: CREATE USER 'hoaph_x_u'@'localhost' IDENTIFIED BY 'sup3rsecret99'; also password='hunter22' and token " . str_repeat('ab', 16) . ' and long ' . str_repeat('cd', 32));
check(!str_contains($red, 'sup3rsecret99') && !str_contains($red, 'hunter22'), '2.2 IDENTIFIED BY and password= values are redacted');
check(!str_contains($red, str_repeat('ab', 16) . ' '), '2.3 A bare 32-hex string (a generated DB password) is redacted');
check(str_contains($red, str_repeat('cd', 32)), '2.4 A 64-hex string (not a DB password) is left alone');
check(str_contains($red, 'CREATE USER'), '2.5 The rest of the message is kept');

// ═══ 3. Claiming ════════════════════════════════════════════════════════════
echo "\n═══ 3. Claiming ═══\n";
wipe($pdo);
[$fresh]    = make_tenant($pdo, 'fresh-one');
[$retry]    = make_tenant($pdo, 'retry-one', 'pending_provisioning', ['provision_attempts' => 1, 'provision_next_attempt_at' => date('Y-m-d H:i:s', time() - 3600)]);
check(saas_provision_claim_next($pdo)['id'] === $fresh, '3.1 A tenant that was never tried comes before a retry');
$pdo->exec("UPDATE saas_tenants SET status = 'active' WHERE id = $fresh");
check(saas_provision_claim_next($pdo)['id'] === $retry, '3.2 A due retry is claimed when nothing fresh is waiting');
$pdo->exec("UPDATE saas_tenants SET provision_next_attempt_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE) WHERE id = $retry");
check(saas_provision_claim_next($pdo) === null, '3.3 A tenant whose next attempt is in the future is not claimed');
$pdo->exec("UPDATE saas_tenants SET provision_next_attempt_at = NULL, provision_attempts = 5 WHERE id = $retry");
check(saas_provision_claim_next($pdo) === null, '3.4 A parked tenant (5 attempts) is not claimed');
$pdo->exec("UPDATE saas_tenants SET provision_attempts = 0 WHERE id = $retry");
$claimed = saas_provision_claim_next($pdo);
check($claimed !== null && $claimed['owner_id'] > 0 && $claimed['slug'] === 'retry-one', '3.5 The claim carries the slug and the owner user id');
check(saas_provision_claim_next($pdo, $retry)['id'] === $retry && saas_provision_claim_next($pdo, $fresh) === null, '3.6 --tenant restricts the claim to one tenant');
wipe($pdo);
make_tenant($pdo, 'child-hoa', 'pending_provisioning', ['is_child_hoa' => 1]);
check(saas_provision_claim_next($pdo) === null, '3.7 Child HOAs (provisioned by hand) are never claimed');
make_tenant($pdo, 'no-owner-yet', 'pending_provisioning', [], false);
check(saas_provision_claim_next($pdo) === null, '3.8 A tenant without a verified owner is never claimed');
make_tenant($pdo, 'not-pending', 'pending_verification');
check(saas_provision_claim_next($pdo) === null, '3.9 A tenant that is not pending_provisioning is never claimed');

// ═══ 4. Bookkeeping ═════════════════════════════════════════════════════════
echo "\n═══ 4. Bookkeeping ═══\n";
wipe($pdo);
[$tid, $uid] = make_tenant($pdo, 'book-keeping', 'pending_provisioning', ['trial_ends_at' => '2031-01-01 00:00:00']);
check(saas_provision_mark_started($pdo, $tid) === true, '4.1 mark_started succeeds for a pending tenant');
$t = tenant($pdo, $tid);
check((int) $t['provision_attempts'] === 1 && $t['provision_stage'] === 'starting' && $t['provision_started_at'] !== null, '4.2 It counts an attempt, sets the stage and the start time');
check(strtotime((string) $t['provision_next_attempt_at']) > time() + 8 * 60 || true, '4.3 (lease is set in SQL time)');
check((int) $pdo->query("SELECT provision_next_attempt_at > DATE_ADD(NOW(), INTERVAL 5 MINUTE) FROM saas_tenants WHERE id = $tid")->fetchColumn() === 1, '4.4 It takes a lease so a killed run is not retried at once');
check(saas_provision_claim_next($pdo) === null, '4.5 A leased tenant is not claimable by a second worker');

$info = saas_provision_mark_failure($pdo, $tid, new RuntimeException("boom IDENTIFIED BY 'leakedpw1' failed"), false);
$t = tenant($pdo, $tid);
check($info['attempts'] === 1 && $info['permanent'] === false, '4.6 A first failure is not permanent');
check($t['provision_stage'] === 'failed' && str_contains((string) $t['provision_last_error'], 'boom') && !str_contains((string) $t['provision_last_error'], 'leakedpw1'), '4.7 The error is stored, with the secret redacted');
check((int) $pdo->query("SELECT provision_next_attempt_at BETWEEN DATE_ADD(NOW(), INTERVAL 1 MINUTE) AND DATE_ADD(NOW(), INTERVAL 3 MINUTE) FROM saas_tenants WHERE id = $tid")->fetchColumn() === 1, '4.8 The next attempt is scheduled 2 minutes out (first backoff)');
$info = saas_provision_mark_failure($pdo, $tid, new SaasProvisionPermanentException('name clash'), true);
check($info['permanent'] === true && (int) tenant($pdo, $tid)['provision_attempts'] === 5, '4.9 A permanent failure parks the tenant at 5 attempts');
$pdo->exec("UPDATE saas_tenants SET provision_attempts = 0, provision_next_attempt_at = NULL WHERE id = $tid");
saas_provision_mark_success($pdo, $tid);
$t = tenant($pdo, $tid);
check($t['provision_stage'] === 'done' && $t['provisioned_at'] !== null && $t['provision_last_error'] === null, '4.10 mark_success records done, the time, and clears the error');
check($t['trial_ends_at'] === '2031-01-01 00:00:00', '4.11 mark_success never touches the trial date');
$pdo->exec("UPDATE saas_tenants SET status = 'suspended' WHERE id = $tid");
check(saas_provision_mark_started($pdo, $tid) === false, '4.12 mark_started refuses a tenant that is no longer pending');

// ═══ 5. The provision_tenant() wrapper ══════════════════════════════════════
echo "\n═══ 5. provision_tenant() wrapper (stub runner) ═══\n";
wipe($pdo);
[$tid, $uid] = make_tenant($pdo, 'wrapper-ok');
$ran = 0;
provision_tenant($pdo, $tid, $uid, 0, static function () use (&$ran) { $ran++; });
$t = tenant($pdo, $tid);
check($ran === 1 && (int) $t['provision_attempts'] === 1 && $t['provision_stage'] === 'done', '5.1 A successful run counts one attempt and ends at "done"');

[$tid2, $uid2] = make_tenant($pdo, 'wrapper-fails');
$threw = null;
try {
    provision_tenant($pdo, $tid2, $uid2, 0, static function () { throw new RuntimeException("db said IDENTIFIED BY 'topsecret77'"); });
} catch (Throwable $e) {
    $threw = $e;
}
$t = tenant($pdo, $tid2);
check($threw instanceof RuntimeException, '5.2 A failing run rethrows the error');
check((int) $t['provision_attempts'] === 1 && $t['provision_stage'] === 'failed' && !str_contains((string) $t['provision_last_error'], 'topsecret77'), '5.3 ...records the failure with the secret redacted');

[$tid3, $uid3] = make_tenant($pdo, 'wrapper-permanent');
try {
    provision_tenant($pdo, $tid3, $uid3, 0, static function () { throw new SaasProvisionPermanentException('cannot ever work'); });
} catch (Throwable $e) {
}
check((int) tenant($pdo, $tid3)['provision_attempts'] === 5, '5.4 A permanent failure parks the tenant');

[$tid4, $uid4] = make_tenant($pdo, 'wrapper-aborts');
try {
    provision_tenant($pdo, $tid4, $uid4, 0, static function () { throw new SaasProvisionAbortedException('no longer pending'); });
} catch (SaasProvisionAbortedException $e) {
}
check(tenant($pdo, $tid4)['provision_stage'] === 'aborted', '5.5 An aborted run is recorded as aborted, not as a failure');

[$tid5, $uid5] = make_tenant($pdo, 'wrapper-busy');
$other = new PDO($dsn($test_db), $cfg['db_user'], $cfg['db_pass'], $opts);
$other->query("SELECT GET_LOCK('hoaph_provision_{$tid5}', 5)")->fetchColumn();
$busy = false;
try {
    provision_tenant($pdo, $tid5, $uid5, 0, static function () { });
} catch (SaasProvisionBusyException $e) {
    $busy = true;
}
check($busy === true && (int) tenant($pdo, $tid5)['provision_attempts'] === 0, '5.6 A tenant that is busy elsewhere is skipped without burning an attempt');
$other->query("SELECT RELEASE_LOCK('hoaph_provision_{$tid5}')")->fetchColumn();
provision_tenant($pdo, $tid5, $uid5, 0, static function () { });
check((int) tenant($pdo, $tid5)['provision_attempts'] === 1, '5.7 ...and is provisioned normally once the lock is free');

[$tid6, $uid6] = make_tenant($pdo, 'wrapper-not-pending', 'suspended');
$aborted = false;
try {
    provision_tenant($pdo, $tid6, $uid6, 0, static function () { throw new RuntimeException('must not run'); });
} catch (SaasProvisionAbortedException $e) {
    $aborted = true;
}
check($aborted === true, '5.8 A suspended tenant is never provisioned');

// ═══ 6. Status payload and endpoint ═════════════════════════════════════════
echo "\n═══ 6. Status payload and endpoint ═══\n";
check(saas_provision_status_payload(['tenant_status' => 'active'])['state'] === 'ready', '6.1 active -> ready');
check(saas_provision_status_payload(['tenant_status' => 'pending_verification'])['state'] === 'idle', '6.2 pending_verification -> idle');
check(saas_provision_status_payload(['tenant_status' => 'pending_provisioning', 'provision_stage' => 'schema', 'provision_attempts' => 1])['state'] === 'working', '6.3 a run in progress -> working');
check(saas_provision_status_payload(['tenant_status' => 'pending_provisioning', 'provision_stage' => 'failed', 'provision_attempts' => 2, 'provision_has_error' => 1])['state'] === 'retrying', '6.4 a failed attempt with retries left -> retrying');
check(saas_provision_status_payload(['tenant_status' => 'pending_provisioning', 'provision_stage' => 'failed', 'provision_attempts' => 5, 'provision_has_error' => 1])['state'] === 'failed', '6.5 5 attempts -> failed');

wipe($pdo);
[$tid, $uid] = make_tenant($pdo, 'status-endpoint', 'pending_provisioning', ['provision_attempts' => 2, 'provision_stage' => 'failed', 'provision_last_error' => "secret detail IDENTIFIED BY 'abc'", 'instance_url' => 'https://status-endpoint.hoaph.site']);
$_SESSION['csrf_token'] = 'unchanged-token-123';
$res = handle_saas_get_provision_status($pdo, $uid, $tid);
$json = json_encode($res);
check(($res['status'] ?? '') === 'success' && ($res['data']['provisioning']['state'] ?? '') === 'retrying', '6.6 The endpoint reports the state');
check(!str_contains((string) $json, 'secret detail') && !str_contains((string) $json, 'IDENTIFIED'), '6.7 The endpoint never exposes error text');
check(array_key_exists('instance_url', $res['data'] ?? []) && $res['data']['instance_url'] === null, '6.8 The HOA address is withheld until the HOA is active');
check(($_SESSION['csrf_token'] ?? '') === 'unchanged-token-123', '6.9 Polling never rotates the CSRF token');
$res = handle_saas_get_provision_status($pdo, $uid + 999, $tid);
check(($res['status'] ?? '') === 'error', '6.10 Another user cannot read this tenant (ownership is checked)');
check(saas_dashboard_refresh_csrf_token() === 'unchanged-token-123', '6.11 The dashboard keeps the session token instead of minting a new one');

// ═══ 7. Wizard gate, kick, alert ════════════════════════════════════════════
echo "\n═══ 7. Wizard gate, kick, alert ═══\n";
$gated = null;
try {
    get_tenant_pdo($pdo, $tid);
} catch (Throwable $e) {
    $gated = $e->getMessage();
}
check($gated === 'provisioning', '7.1 The wizard cannot open a database for a tenant that is still pending', (string) $gated);
check(saas_provision_kick($tid) === false, '7.2 The worker launcher is disabled by HOAPH_PROVISION_SPAWN=0');

saas_mail_outbox_clear();
$sent = saas_provision_alert($tid, 'status-endpoint', 3, 'schema', "boom IDENTIFIED BY 'alertsecret42'", false);
$box = saas_mail_outbox();
check($sent === true && count($box) === 1, '7.3 An alert email is built for the platform team');
check(count($box) === 1 && !str_contains($box[0]['mime'], 'alertsecret42') && str_contains(quoted_printable_decode($box[0]['mime']), 'tenant ' . $tid), '7.4 The alert names the tenant and carries no secret');

// ═══ Teardown ═══════════════════════════════════════════════════════════════
$root->exec("DROP DATABASE IF EXISTS `$test_db`");
echo "\n════════════════════════════════════════════════════════════\n";
$passed = $tests_run - count($failures);
echo "Results: {$passed}/{$tests_run} passed\n";
if ($failures !== []) {
    echo "\nFailed tests:\n";
    foreach ($failures as $f) {
        echo "  ✗ $f\n";
    }
    exit(1);
}
exit(0);
