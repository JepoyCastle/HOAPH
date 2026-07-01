#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * scripts/reconcile_saas_subscriptions.php (M8)
 *
 * Nightly sweep that hardens SaaS billing against missed PayMongo webhooks.
 *
 *   1. Find subscriptions where status='active' AND current_period_end < NOW() - 3 days.
 *   2. Mark them 'past_due' and stamp updated_at.
 *   3. Insert a `saas_billing_events` row recording the reconciliation
 *      (so platform admins can audit auto-mark-downs vs. webhook events).
 *
 * Idempotent. Safe to re-run.
 *
 * Cron entry (run nightly at 02:30):
 *   30 2 * * * php /var/www/hoaph/scripts/reconcile_saas_subscriptions.php >> /var/log/hoaph/saas_reconcile.log 2>&1
 *
 * Tunable via environment variables:
 *   HOAPH_PASTDUE_GRACE_DAYS  (default 3)
 *   HOAPH_DRY_RUN             (default 0)
 *   HOAPH_SAAS_CONFIG_PATH    (default /etc/hoaph-saas/config.php)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    fwrite(STDERR, "Reconciler must be executed from the command line.\n");
    exit(1);
}

$saasConfigPath = (string)(getenv('HOAPH_SAAS_CONFIG_PATH') ?: '/etc/hoaph-saas/config.php');
$realCfg        = realpath($saasConfigPath);
if ($realCfg === false || !str_starts_with($realCfg, '/etc/hoaph-saas')) {
    fwrite(STDERR, "FATAL: SaaS config path is outside allowed directory: {$saasConfigPath}\n");
    exit(2);
}
if (!is_readable($realCfg)) {
    fwrite(STDERR, "FATAL: cannot read SaaS config at {$realCfg}\n");
    exit(2);
}
/** @var array<string,string> $cfg */
$cfg = require $realCfg;
if (!is_array($cfg) || empty($cfg['db_name'])) {
    fwrite(STDERR, "FATAL: SaaS config malformed.\n");
    exit(2);
}

$graceDays = (int)(getenv('HOAPH_PASTDUE_GRACE_DAYS') ?: 3);
if ($graceDays < 0) {
    $graceDays = 0;
}
$dryRun = (bool)(int)(getenv('HOAPH_DRY_RUN') ?: 0);

$startedAt = date('c');
fwrite(STDOUT, "[reconcile] started at {$startedAt} (grace={$graceDays}d, dry_run="
    . ($dryRun ? '1' : '0') . ")\n");

try {
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $cfg['db_host']    ?? 'localhost',
        $cfg['db_name'],
        $cfg['db_charset'] ?? 'utf8mb4'
    );
    $pdo = new PDO($dsn, $cfg['db_user'] ?? 'root', $cfg['db_pass'] ?? '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (\Throwable $e) {
    fwrite(STDERR, "[reconcile] FATAL: cannot open SaaS PDO: " . $e->getMessage() . "\n");
    exit(3);
}

// 1. Select stale active subscriptions.
$stmt = $pdo->prepare(
    "SELECT id, tenant_id, current_period_end, status
       FROM saas_subscriptions
      WHERE status = 'active'
        AND current_period_end < (NOW() - INTERVAL ? DAY)"
);
$stmt->execute([$graceDays]);
$stale = $stmt->fetchAll(\PDO::FETCH_ASSOC);

$count = count($stale);
fwrite(STDOUT, "[reconcile] found {$count} stale active subscription(s)\n");

if ($count === 0) {
    fwrite(STDOUT, "[reconcile] nothing to do\n");
    exit(0);
}

// Optional audit table — present only if the SaaS schema includes it.
$hasEvents = false;
try {
    $hasEvents = (bool)$pdo->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_billing_events' LIMIT 1"
    )->fetchColumn();
} catch (\Throwable $e) {
    $hasEvents = false;
}

$marked  = 0;
$skipped = 0;
foreach ($stale as $sub) {
    $tenantId = (int)$sub['tenant_id'];
    $subId    = (int)$sub['id'];
    $endedAt  = (string)$sub['current_period_end'];

    if ($dryRun) {
        fwrite(STDOUT, "[reconcile] DRY: would mark sub#{$subId} tenant#{$tenantId} "
            . "(period_end={$endedAt}) as past_due\n");
        $skipped++;
        continue;
    }

    try {
        $pdo->beginTransaction();
        $upd = $pdo->prepare(
            "UPDATE saas_subscriptions
                SET status = 'past_due', updated_at = NOW()
              WHERE id = ? AND status = 'active'"
        );
        $upd->execute([$subId]);
        $rows = $upd->rowCount();

        if ($rows > 0 && $hasEvents) {
            $pdo->prepare(
                "INSERT INTO saas_billing_events
                   (tenant_id, event_type, payload, created_at)
                 VALUES (?, 'reconciliation_past_due', ?, NOW())"
            )->execute([
                $tenantId,
                json_encode([
                    'subscription_id'    => $subId,
                    'current_period_end' => $endedAt,
                    'grace_days'         => $graceDays,
                    'source'             => 'cron_reconcile_saas_subscriptions',
                ], JSON_UNESCAPED_SLASHES),
            ]);
        }

        $pdo->commit();
        if ($rows > 0) {
            $marked++;
            fwrite(STDOUT, "[reconcile] marked sub#{$subId} tenant#{$tenantId} as past_due\n");
        } else {
            $skipped++;
            fwrite(STDOUT, "[reconcile] sub#{$subId} status raced (already changed); skipped\n");
        }
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $skipped++;
        fwrite(STDERR, "[reconcile] ERROR sub#{$subId}: " . $e->getMessage() . "\n");
    }
}

fwrite(STDOUT, "[reconcile] done: marked={$marked} skipped={$skipped}\n");
exit(0);
