<?php
declare(strict_types=1);

/**
 * verify_audit_chain.php — H3 nightly tamper-evidence check.
 *
 * Iterates every active tenant, runs audit_chain_verify(), and prints
 * a JSON summary to stdout. Non-zero exit code if ANY tenant has a
 * broken chain so cron can pipe to alerting.
 *
 * Usage:
 *   php scripts/verify_audit_chain.php             # all tenants
 *   php scripts/verify_audit_chain.php hoaph_demo  # one tenant
 *
 * Tenant configs live in /etc/hoaph-saas/tenants/*.php.
 */

ini_set('display_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the CLI.\n");
    exit(2);
}

// Locate audit_chain.php — workspace layout uses app/php/, deployed VPS uses php/.
$candidates = [
    __DIR__ . '/../app/php/audit_chain.php',
    __DIR__ . '/../php/audit_chain.php',
];
$loaded = false;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        $loaded = true;
        break;
    }
}
if (!$loaded) {
    fwrite(STDERR, "audit_chain.php not found in any expected location.\n");
    exit(2);
}

$tenant_dir = '/etc/hoaph-saas/tenants';
if (!is_dir($tenant_dir)) {
    fwrite(STDERR, "Tenant config dir not found: {$tenant_dir}\n");
    exit(2);
}

$only = $argv[1] ?? null;

$files = glob($tenant_dir . '/hoaph_*.php') ?: [];
if (!$files) {
    fwrite(STDERR, "No tenant config files found.\n");
    exit(2);
}

$summary = [];
$any_break = false;

foreach ($files as $file) {
    $base = basename($file, '.php'); // hoaph_demo
    if ($only !== null && $base !== $only) {
        continue;
    }
    try {
        $cfg = require $file;
        if (!is_array($cfg) || empty($cfg['db_host']) || empty($cfg['db_name'])) {
            $summary[$base] = ['ok' => false, 'error' => 'invalid tenant config'];
            $any_break = true;
            continue;
        }
        $pdo = new PDO(
            "mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4",
            $cfg['db_user'] ?? '',
            $cfg['db_pass'] ?? '',
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );

        // Skip tenants where the chain columns aren't deployed yet.
        $cols = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = 'audit_log'
               AND column_name IN ('prev_hash','row_hash')"
        )->fetchColumn();
        if ((int)$cols < 2) {
            $summary[$base] = ['ok' => true, 'skipped' => 'chain columns not present'];
            continue;
        }

        $result = audit_chain_verify($pdo);
        $summary[$base] = $result;
        if (!$result['ok']) {
            $any_break = true;
        }
    } catch (\Throwable $e) {
        $summary[$base] = ['ok' => false, 'error' => $e->getMessage()];
        $any_break = true;
    }
}

echo json_encode([
    'timestamp' => date('c'),
    'tenants'   => $summary,
    'ok'        => !$any_break,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

exit($any_break ? 1 : 0);
