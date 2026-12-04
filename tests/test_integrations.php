<?php
declare(strict_types=1);

/**
 * tests/test_integrations.php  (HOAPH-INT-SAVE)
 *
 * Saving the PayMongo card with empty boxes used to answer "saved" (or, from the browser, a bare "Save failed").
 * It must now say what is missing, change nothing, and never wipe a stored value with a blank box. Credentials
 * are written encrypted and are never echoed back.
 *
 * Runs against a scratch database. Needs the local test config at /etc/hoaph-saas/config.php. Never run on production.
 * The throwaway encryption key the module creates is removed afterwards unless one already existed.
 */

error_reporting(E_ALL);
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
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

// The module encrypts secrets with libsodium. A stock XAMPP ships the DLL switched off; load it for this run.
if (!extension_loaded('sodium')) {
    @dl(PHP_OS_FAMILY === 'Windows' ? 'php_sodium.dll' : 'sodium.so');
}
if (!extension_loaded('sodium')) {
    echo "libsodium is not available (enable extension=sodium in php.ini): cannot run here.\n";
    exit(2);
}

$cfg_path = '/etc/hoaph-saas/config.php';
if (!is_readable($cfg_path)) {
    echo "No $cfg_path: cannot run here.\n";
    exit(2);
}
$cfg  = require $cfg_path;
$host = $cfg['db_host'] ?? '127.0.0.1';
$root = new PDO("mysql:host=$host;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db   = 'hoaph_integrations_test_db';
$root->exec("DROP DATABASE IF EXISTS `$db`");
$root->exec("CREATE DATABASE `$db` DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_general_ci");

$key_file    = __DIR__ . '/../app/php/.integration.key';
$had_key     = is_file($key_file);
register_shutdown_function(function () use ($root, $db, $key_file, $had_key) {
    $root->exec("DROP DATABASE IF EXISTS `$db`");
    if (!$had_key && is_file($key_file)) {
        @unlink($key_file);
    }
});

$pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("CREATE TABLE settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value TEXT)");
$pdo->exec("CREATE TABLE audit_log (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, action VARCHAR(100), details TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, ip_address VARCHAR(45) NULL, prev_hash CHAR(64) NULL, row_hash CHAR(64) NULL)");
// The same DDL migration 042 applies to every tenant.
$pdo->exec("CREATE TABLE integration_credentials (
    id INT AUTO_INCREMENT PRIMARY KEY, provider VARCHAR(50) NOT NULL, key_name VARCHAR(100) NOT NULL,
    environment VARCHAR(20) NOT NULL DEFAULT '', value_encrypted TEXT DEFAULT NULL, is_encrypted TINYINT(1) NOT NULL DEFAULT 1,
    last4 VARCHAR(8) DEFAULT NULL, updated_by INT DEFAULT NULL, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_provider_key_env (provider, key_name, environment), KEY idx_ic_provider (provider)
) ENGINE=InnoDB");

require_once __DIR__ . '/../app/php/modules/helpers.php';
require_once __DIR__ . '/../app/php/modules/integrations.php';
if (!function_exists('log_action')) {
    function log_action(PDO $pdo, int $user_id, string $action, string $details): void {
        $pdo->prepare('INSERT INTO audit_log (user_id, action, details) VALUES (?, ?, ?)')->execute([$user_id, $action, $details]);
    }
}
if (!function_exists('get_all_settings')) {
    function get_all_settings(PDO $pdo): array {
        return $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}

const ADMIN = 1;
// Built at run time so no key-shaped literal sits in the source (the pre-commit secret scan rightly refuses those).
$SK   = 'sk_' . 'test_' . str_repeat('Z', 10) . '9876';
$PW   = 'fixture' . '-' . 'pass1';
$MASK = str_repeat("\u{2022}", 6) . 'abcd';
$save = function (array $data, string $role = 'superadmin') use ($pdo): array {
    http_response_code(200);
    $r = handle_save_integration($pdo, $data, ADMIN, $role, true);
    $r['_http'] = http_response_code();
    return $r;
};
$rows  = fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM integration_credentials WHERE key_name NOT LIKE '\\_\\_%'")->fetchColumn();
$audit = fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'INTEGRATION_UPDATE'")->fetchColumn();

// ───────────────────────────────────────────────────────────────────────────
echo "── 1. An empty PayMongo save explains itself and changes nothing\n";
$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['public_key' => '', 'secret_key' => '', 'webhook_secret' => '']]);
check($r['status'] === 'error' && $r['_http'] === 400, '1.1 all boxes blank: an error with HTTP 400, not "saved"');
check(str_contains($r['message'], 'Public Key') && str_contains($r['message'], 'Secret Key') && !str_contains($r['message'], 'Webhook'), '1.2 it names exactly the two required boxes', $r['message']);
check(($r['missing'] ?? null) === ['public_key', 'secret_key'], '1.3 it also returns the field names for the page to highlight');
check($rows() === 0 && $audit() === 0, '1.4 nothing was stored and nothing was audited');
check(!str_contains($r['message'], 'sk_') && !str_contains($r['message'], 'pk_'), '1.5 the message holds no key text');

$r = $save(['provider' => 'paymongo', 'fields' => []]);
check($r['status'] === 'error' && $r['_http'] === 400, '1.6 a save with no fields at all is refused too');
$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['public_key' => '   ']]);
check($r['status'] === 'error', '1.7 spaces count as blank');
$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['secret_key' => $MASK]]);
check($r['status'] === 'error', '1.8 the masked placeholder the page sends back for an untouched secret counts as blank');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 2. A partial save is kept, and the officer is told what is still needed\n";
$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['public_key' => 'pk_test_ABCDEFGHIJKL', 'secret_key' => '']]);
check($r['status'] === 'success' && $r['_http'] === 200, '2.1 a typed public key saves');
check(str_contains($r['message'], 'Still needed: Secret Key') && ($r['missing'] ?? null) === ['secret_key'], '2.2 the reply says the secret key is still needed', $r['message']);
check($rows() === 1 && $audit() === 1, '2.3 one credential row and one audit row');
$stored = integration_read_value($pdo, 'paymongo', 'public_key', 'test');
check($stored === 'pk_test_ABCDEFGHIJKL', '2.4 the public key was stored');

$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['public_key' => '', 'secret_key' => $SK]]);
check($r['status'] === 'success' && $r['missing'] === [], '2.5 now the secret key arrives and nothing is missing', $r['message']);
check(integration_read_value($pdo, 'paymongo', 'public_key', 'test') === 'pk_test_ABCDEFGHIJKL', '2.6 the blank public key box did NOT erase the stored public key');
check(integration_read_value($pdo, 'paymongo', 'secret_key', 'test') === $SK, '2.7 the secret key round-trips through the encryption');
$raw = (string) $pdo->query("SELECT value_encrypted FROM integration_credentials WHERE key_name = 'secret_key'")->fetchColumn();
check(!str_contains($raw, substr($SK, 0, 12)) && $pdo->query("SELECT last4 FROM integration_credentials WHERE key_name = 'secret_key'")->fetchColumn() === '9876', '2.8 the secret is stored encrypted, with only the last 4 characters beside it');

$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['public_key' => '', 'secret_key' => '']]);
check($r['status'] === 'error' && $r['_http'] === 400 && str_contains($r['message'], 'no new'), '2.9 with both keys stored, an empty save says there is nothing new to save (and is still not "saved")', $r['message']);
check(integration_read_value($pdo, 'paymongo', 'secret_key', 'test') === $SK, '2.10 and the stored secret is untouched');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 3. Test and live keep separate keys\n";
$r = $save(['provider' => 'paymongo', 'mode' => 'live', 'fields' => []]);
check($r['status'] === 'success' && integration_get_mode($pdo, 'paymongo') === 'live', '3.1 flipping to live is a real change and is saved');
check(str_contains($r['message'], 'Still needed') && $r['missing'] === ['public_key', 'secret_key'], '3.2 and it says live has no keys yet', $r['message']);
$r = $save(['provider' => 'paymongo', 'mode' => 'live', 'fields' => ['public_key' => '', 'secret_key' => '']]);
check($r['status'] === 'error' && str_contains($r['message'], 'live mode'), '3.3 an empty save in live mode names the mode', $r['message']);
check(integration_read_value($pdo, 'paymongo', 'secret_key', 'test') === $SK, '3.4 the test keys are not touched by any of it');
$save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => []]);
check(integration_get_mode($pdo, 'paymongo') === 'test', '3.5 and back to test');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 4. Who and what is allowed\n";
$before = $rows();
$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['public_key' => 'pk_test_NOPE']], 'admin');
check(($r['status'] ?? '') === 'error' && $rows() === $before, '4.1 only a superadmin may save');
$r = $save(['provider' => 'nope', 'fields' => ['x' => 'y']]);
check($r['status'] === 'error' && $r['_http'] === 400, '4.2 an unknown provider is rejected');
$r = $save(['provider' => 'paymongo', 'mode' => 'test', 'fields' => ['not_a_field' => 'x']]);
check($r['status'] === 'error', '4.3 an unknown field name counts as nothing typed (allowlist)');
$list = handle_get_integrations($pdo, [], ADMIN, 'superadmin', true);
$pm = null;
foreach ($list['providers'] as $p) { if ($p['key'] === 'paymongo') { $pm = $p; } }
$req = array_values(array_map(fn ($f) => $f['name'], array_filter($pm['fields'], fn ($f) => $f['required'])));
check($req === ['public_key', 'secret_key'], '4.4 the page is told which boxes are required');
check(!str_contains(json_encode($list), substr($SK, 0, 12)), '4.5 the listing never carries a secret');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 5. SMTP (settings-backed) behaves as before\n";
$r = $save(['provider' => 'smtp', 'fields' => ['smtp_host' => 'smtp.example.test', 'smtp_port' => '587', 'smtp_secure' => 'tls', 'smtp_user' => 'u@example.test', 'smtp_pass' => $PW]]);
check($r['status'] === 'success' && $r['missing'] === [], '5.1 a full SMTP save works');
check(get_all_settings($pdo)['smtp_host'] === 'smtp.example.test', '5.2 it lands in the settings table');
$r = $save(['provider' => 'smtp', 'fields' => ['smtp_host' => 'smtp.example.test', 'smtp_port' => '587', 'smtp_secure' => 'tls', 'smtp_user' => '', 'smtp_pass' => '']]);
check($r['status'] === 'success' && get_all_settings($pdo)['smtp_user'] === '', '5.3 blanking the SMTP username is still allowed (it is optional for relays)');
check(get_all_settings($pdo)['smtp_pass'] === $PW, '5.4 a blank SMTP password keeps the stored one');

echo "\n══════════════════════════════════════════\n";
echo "Results: $passed / $run passed\n";
if ($failures) {
    echo "FAILURES:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
exit(0);
