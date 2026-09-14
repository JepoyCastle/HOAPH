#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * One-shot / cron-friendly Wave 5 phase 3 backfill:
 * create invoice docs for open arrears missing invoice_items.
 *
 * Usage (VPS tenant config):
 *   php scripts/backfill_invoice_arrears.php /etc/hoaph-saas/tenants/hoaph_ecoverde_sierra.php
 *   php scripts/backfill_invoice_arrears.php /etc/hoaph-saas/tenants/hoaph_ecoverde_sierra.php --property=12
 *   php scripts/backfill_invoice_arrears.php /etc/hoaph-saas/tenants/hoaph_ecoverde_sierra.php /var/www/hoaph-app
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: php scripts/backfill_invoice_arrears.php <tenant_config.php> [--property=ID] [/path/to/hoaph-app]\n");
    exit(1);
}

$configPath = $argv[1];
if (!is_file($configPath)) {
    fwrite(STDERR, "Config not found: {$configPath}\n");
    exit(1);
}

$propertyId = null;
$appRootArg = null;
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--property=')) {
        $propertyId = (int)substr($arg, strlen('--property='));
    } elseif ($arg !== '' && $arg[0] !== '-') {
        $appRootArg = $arg;
    }
}

$candidates = array_filter([
    $appRootArg,
    getenv('HOAPH_APP_ROOT') ?: null,
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app',
    '/var/www/hoaph-app',
]);
$appRoot = null;
foreach ($candidates as $candidate) {
    if (is_string($candidate) && is_file($candidate . '/php/modules/invoices.php')) {
        $appRoot = $candidate;
        break;
    }
}
if ($appRoot === null) {
    fwrite(STDERR, "Could not locate app root (invoices.php). Pass as argv or HOAPH_APP_ROOT.\n");
    exit(1);
}

$cfg = require $configPath;
$dsn = sprintf(
    'mysql:host=%s;dbname=%s;charset=utf8mb4',
    $cfg['db_host'] ?? '127.0.0.1',
    $cfg['db_name'] ?? ''
);
$pdo = new PDO($dsn, $cfg['db_user'] ?? '', $cfg['db_pass'] ?? '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

require_once $appRoot . '/php/modules/invoices.php';
if (is_file($appRoot . '/php/modules/helpers.php')) {
    require_once $appRoot . '/php/modules/helpers.php';
}

$result = backfill_invoices_for_open_arrears($pdo, $propertyId, 0);
echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
exit(($result['failed'] ?? 0) > 0 ? 2 : 0);
