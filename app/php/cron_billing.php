<?php
declare(strict_types=1);

/**
 * cron_billing.php — Multi-tenant billing automation (CLI only).
 *
 * Recommended crontab (hourly):
 *   0 * * * * /usr/bin/php /var/www/hoaph-app/app/php/cron_billing.php >> /var/log/hoaph_cron.log 2>&1
 *
 * Options:
 *   --tenant=slug   Process only one tenant
 *
 * Per tenant (when cron_billing_enabled != 0):
 *   1. Monthly dues generation
 *   2. Overdue flagging
 *   3. Overdue reminder emails (day-gated)
 *   4. Penalty / late-fee sweep
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

date_default_timezone_set('Asia/Manila');

$tenantsDir = getenv('HOAPH_TENANTS_DIR') ?: '/etc/hoaph-saas/tenants';
$lockRoot   = getenv('HOAPH_CRON_LOCK_DIR') ?: '/tmp/hoaph-cron-locks';
$onlySlug   = null;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--tenant=')) {
        $onlySlug = substr($arg, strlen('--tenant='));
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Usage: php cron_billing.php [--tenant=slug]\n");
        exit(0);
    }
}

if (!is_dir($lockRoot)) {
    @mkdir($lockRoot, 0750, true);
}

function clog(string $msg): void
{
    echo '[' . date('Y-m-d H:i:s') . "] {$msg}\n";
}

/**
 * @return list<array{slug:string,cfg:array}>
 */
function cron_list_tenants(string $dir, ?string $onlySlug): array
{
    if (!is_dir($dir)) {
        clog("FATAL: tenants dir missing: {$dir}");
        return [];
    }
    $out = [];
    foreach (glob(rtrim($dir, '/\\') . '/hoaph_*.php') ?: [] as $file) {
        $base = basename($file, '.php');
        $dbSlug = preg_replace('/^hoaph_/', '', $base) ?? '';
        $slug = str_replace('_', '-', $dbSlug);
        if ($onlySlug !== null
            && $slug !== $onlySlug
            && $dbSlug !== str_replace('-', '_', $onlySlug)
        ) {
            continue;
        }
        $cfg = @include $file;
        if (!is_array($cfg) || empty($cfg['db_name'])) {
            clog("SKIP {$slug}: invalid config");
            continue;
        }
        $out[] = ['slug' => $slug, 'cfg' => $cfg];
    }
    return $out;
}

function cron_connect(array $cfg): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $cfg['db_host'] ?? 'localhost',
        $cfg['db_name'],
        $cfg['db_charset'] ?? 'utf8mb4'
    );
    $pdo = new PDO($dsn, $cfg['db_user'] ?? 'root', $cfg['db_pass'] ?? '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET time_zone = '+08:00'");
    return $pdo;
}

function cron_setting(PDO $pdo, string $key, string $default = ''): string
{
    $v = get_setting($pdo, $key);
    if ($v === false || $v === null || $v === '') {
        return $default;
    }
    return (string)$v;
}

function cron_log_start(PDO $pdo): ?int
{
    try {
        $pdo->prepare(
            "INSERT INTO cron_log (job_name, started_at, status) VALUES ('billing_cron', NOW(), 'running')"
        )->execute();
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        clog('  cron_log start skipped: ' . $e->getMessage());
        return null;
    }
}

function cron_log_finish(PDO $pdo, ?int $id, string $status, array $summary, ?string $error = null): void
{
    if ($id === null) {
        return;
    }
    try {
        $pdo->prepare(
            "UPDATE cron_log SET finished_at = NOW(), status = ?, summary = ?, error_message = ? WHERE id = ?"
        )->execute([
            $status,
            json_encode($summary, JSON_UNESCAPED_UNICODE),
            $error,
            $id,
        ]);
    } catch (Throwable $e) {
        clog('  cron_log finish skipped: ' . $e->getMessage());
    }
}

function cron_run_late_fees(PDO $pdo): array
{
    $result = ['penalty' => null, 'late_fees' => ['added' => 0, 'skipped' => 0]];

    if (function_exists('auto_generate_penalties_if_needed')) {
        $result['penalty'] = auto_generate_penalties_if_needed($pdo, 0);
    }

    $autoLate = cron_setting($pdo, 'auto_calculate_late_fees', '0') === '1';
    $mode     = cron_setting($pdo, 'mod_arrears_late_fee_mode', 'percentage');
    if ($autoLate && $mode !== 'none' && function_exists('apply_late_fees_for_property')) {
        $ids = $pdo->query(
            "SELECT DISTINCT property_id FROM arrears WHERE type = 'dues' AND status = 'unpaid'"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $pid) {
            $r = apply_late_fees_for_property($pdo, (int)$pid);
            $result['late_fees']['added']   += (int)($r['added'] ?? 0);
            $result['late_fees']['skipped'] += (int)($r['skipped'] ?? 0);
        }
    }

    return $result;
}

function cron_process_tenant(array $tenant, string $lockRoot): void
{
    $slug = $tenant['slug'];
    $cfg  = $tenant['cfg'];
    $lockPath = $lockRoot . '/billing_' . preg_replace('/[^a-z0-9_\-]/', '_', $slug) . '.lock';
    $fh = @fopen($lockPath, 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        clog("{$slug}: already running, skip");
        return;
    }

    clog("=== {$slug} ({$cfg['db_name']}) ===");
    $summary = [];
    $logId   = null;
    $pdo     = null;

    try {
        $pdo = cron_connect($cfg);

        if (cron_setting($pdo, 'cron_billing_enabled', '1') === '0') {
            clog('  billing cron disabled in settings');
            return;
        }

        $logId = cron_log_start($pdo);

        // 1. Monthly dues
        clog('  [1] arrears generation');
        try {
            $gen = auto_generate_arrears_if_needed($pdo, 0);
            clog('      generated=' . (int)($gen['generated'] ?? 0)
                . ' skipped=' . (!empty($gen['skipped']) ? 'yes' : 'no'));
            $summary['arrears'] = $gen;
        } catch (Throwable $e) {
            clog('      ERROR: ' . $e->getMessage());
            $summary['arrears'] = ['error' => $e->getMessage()];
        }

        // 2. Overdue flags
        clog('  [2] overdue flagging');
        try {
            $flags = handle_run_overdue_flagging($pdo, [], 0, 'superadmin', true);
            clog('      ' . ($flags['message'] ?? json_encode($flags)));
            $summary['flagging'] = $flags;
        } catch (Throwable $e) {
            clog('      ERROR: ' . $e->getMessage());
            $summary['flagging'] = ['error' => $e->getMessage()];
        }

        // 3. Reminders (day-gated)
        clog('  [3] overdue reminders');
        try {
            $enabled = cron_setting($pdo, 'overdue_reminder_enabled', '1');
            $day     = (int)(cron_setting($pdo, 'overdue_reminder_day', '1') ?: 1);
            if ($enabled === '0') {
                $summary['reminders'] = ['skipped_reason' => 'disabled'];
                clog('      skipped: disabled');
            } elseif ((int)date('j') !== $day) {
                $summary['reminders'] = ['skipped_reason' => "not_day (today=" . date('j') . ", day={$day})"];
                clog('      skipped: not reminder day');
            } else {
                $rem = handle_send_bulk_reminders($pdo, [], 0, 'superadmin', true);
                clog('      ' . ($rem['message'] ?? json_encode($rem)));
                $summary['reminders'] = $rem;
            }
        } catch (Throwable $e) {
            clog('      ERROR: ' . $e->getMessage());
            $summary['reminders'] = ['error' => $e->getMessage()];
        }

        // 4. Penalties / late fees
        clog('  [4] penalties / late fees');
        try {
            $fees = cron_run_late_fees($pdo);
            clog('      ' . json_encode($fees));
            $summary['late_fees'] = $fees;
        } catch (Throwable $e) {
            clog('      ERROR: ' . $e->getMessage());
            $summary['late_fees'] = ['error' => $e->getMessage()];
        }

        cron_log_finish($pdo, $logId, 'success', $summary);
        clog('  done');
    } catch (Throwable $e) {
        clog('  FATAL: ' . $e->getMessage());
        if ($pdo instanceof PDO) {
            cron_log_finish($pdo, $logId, 'error', $summary, $e->getMessage());
        }
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

// Shared libraries (no HTTP tenant resolution — we connect per tenant ourselves)
require_once __DIR__ . '/modules/billing_catalog.php';
require_once __DIR__ . '/modules/helpers.php';
require_once __DIR__ . '/modules/email.php';
require_once __DIR__ . '/modules/calculations.php';
require_once __DIR__ . '/modules/pdf_generators.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/event_bus.php';
require_once __DIR__ . '/subscribers.php';
require_once __DIR__ . '/audit_chain.php';
require_once __DIR__ . '/modules/arrears.php';
require_once __DIR__ . '/modules/settings.php';
require_once __DIR__ . '/modules/soa.php';

clog('HOAPH billing cron start');
$tenants = cron_list_tenants($tenantsDir, $onlySlug);
if ($tenants === []) {
    clog('No tenants found.');
    exit(0);
}

foreach ($tenants as $tenant) {
    cron_process_tenant($tenant, $lockRoot);
}

clog('HOAPH billing cron complete');
exit(0);
