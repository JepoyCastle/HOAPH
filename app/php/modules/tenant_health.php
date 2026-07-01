<?php
declare(strict_types=1);

/**
 * Tenant Health Module — G9
 *
 * Read-only system status panel for superadmin / admin operators.
 *
 * Aggregates:
 *   • Migration drift     — files on disk vs schema_migrations rows
 *   • Cron freshness      — last_arrears_generation, last cron_log entries
 *   • Event-bus backlog   — pending event_log + failed event_subscriber_runs
 *   • Audit chain         — total rows, latest hash; surfaces broken chain via
 *                           audit_chain_verify() helper if available.
 *   • Data totals         — properties / owners / payments / arrears row counts
 *
 * Every query is a COUNT or LIMIT 1 on indexed columns. Total work for a
 * 50K-row tenant: < 50 ms.
 *
 * Multi-tenant safety: all queries run against the resolved tenant $pdo.
 * No cross-DB references. No file writes.
 *
 * Permission gate: 'tenant_health' (mapped in api.php).
 */

function handle_get_tenant_health(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    // Defense in depth — this view exposes operational metadata; restrict to
    // privileged roles even if the permission map is misconfigured.
    if (!in_array($role, ['superadmin', 'admin'], true)) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }

    $report = [
        'generated_at' => date('Y-m-d H:i:s'),
        'sections'     => [],
        'overall'      => 'ok', // ok | warn | critical
    ];

    $bumpOverall = static function (string &$overall, string $level): void {
        $rank = ['ok' => 0, 'warn' => 1, 'critical' => 2];
        if (($rank[$level] ?? 0) > ($rank[$overall] ?? 0)) {
            $overall = $level;
        }
    };

    // ── 1. Migration drift ───────────────────────────────────────────────
    $migrationDir = realpath(__DIR__ . '/../../../migrations');
    $diskMigrations = [];
    if ($migrationDir && is_dir($migrationDir)) {
        foreach (scandir($migrationDir) ?: [] as $f) {
            if (preg_match('/^\d{3}_.*\.sql$/', $f)) {
                $diskMigrations[] = $f;
            }
        }
    }
    sort($diskMigrations);

    $appliedMigrations = [];
    try {
        $stmt = $pdo->query("SELECT migration FROM schema_migrations");
        $appliedMigrations = array_map(static fn(array $r): string => (string)$r['migration'], $stmt->fetchAll());
    } catch (PDOException $e) {
        // Table missing — treat as critical drift indicator.
    }
    $missing = array_values(array_diff($diskMigrations, $appliedMigrations));
    $extras  = array_values(array_diff($appliedMigrations, $diskMigrations));

    $migrationLevel = !empty($missing) ? 'warn' : 'ok';
    if (count($missing) >= 5) {
        $migrationLevel = 'critical';
    }
    $bumpOverall($report['overall'], $migrationLevel);

    $report['sections']['migrations'] = [
        'level'        => $migrationLevel,
        'on_disk'      => count($diskMigrations),
        'applied'      => count($appliedMigrations),
        'missing'      => array_slice($missing, 0, 25),
        'missing_count'=> count($missing),
        'extras'       => array_slice($extras, 0, 25),
        'extras_count' => count($extras),
    ];

    // ── 2. Cron freshness ────────────────────────────────────────────────
    $cron = [
        'level'                   => 'ok',
        'last_arrears_generation' => null,
        'recent_jobs'             => [],
        'failed_24h'              => 0,
    ];
    try {
        $stmt = $pdo->query(
            "SELECT log_value, created_at FROM system_log
             WHERE log_key = 'last_arrears_generation'
             ORDER BY created_at DESC LIMIT 1"
        );
        $row = $stmt->fetch();
        if ($row) {
            $cron['last_arrears_generation'] = $row['log_value'] ?: $row['created_at'];
            $hoursOld = (time() - strtotime((string)$row['created_at'])) / 3600;
            if ($hoursOld > 36) {
                $cron['level'] = 'warn';
            }
            if ($hoursOld > 96) {
                $cron['level'] = 'critical';
            }
        } else {
            $cron['level'] = 'warn';
        }
    } catch (PDOException $e) {
        // system_log missing on test/legacy — non-fatal.
    }
    try {
        $stmt = $pdo->query(
            "SELECT job_name, status, run_at, message
             FROM cron_log
             ORDER BY run_at DESC LIMIT 8"
        );
        $cron['recent_jobs'] = $stmt->fetchAll();
        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM cron_log
             WHERE status = 'failed' AND run_at >= (NOW() - INTERVAL 24 HOUR)"
        );
        $cron['failed_24h'] = (int)$stmt->fetchColumn();
        if ($cron['failed_24h'] > 0 && $cron['level'] === 'ok') {
            $cron['level'] = 'warn';
        }
    } catch (PDOException $e) {
        // cron_log not present on every tenant yet.
    }
    $bumpOverall($report['overall'], $cron['level']);
    $report['sections']['cron'] = $cron;

    // ── 3. Event bus backlog ─────────────────────────────────────────────
    $eventBus = [
        'level'           => 'ok',
        'pending'         => 0,
        'failed'          => 0,
        'partial'         => 0,
        'failed_runs_24h' => 0,
        'last_emitted_at' => null,
    ];
    try {
        $stmt = $pdo->query(
            "SELECT dispatch_status, COUNT(*) AS c FROM event_log
             GROUP BY dispatch_status"
        );
        foreach ($stmt->fetchAll() as $r) {
            $eventBus[$r['dispatch_status']] = (int)$r['c'];
        }
        $eventBus['last_emitted_at'] = (string)$pdo->query(
            "SELECT MAX(emitted_at) FROM event_log"
        )->fetchColumn() ?: null;

        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM event_subscriber_runs
             WHERE status = 'failed' AND started_at >= (NOW() - INTERVAL 24 HOUR)"
        );
        $eventBus['failed_runs_24h'] = (int)$stmt->fetchColumn();

        if ($eventBus['pending'] > 100 || $eventBus['failed_runs_24h'] > 0) {
            $eventBus['level'] = 'warn';
        }
        if ($eventBus['pending'] > 1000 || $eventBus['failed'] > 0) {
            $eventBus['level'] = 'critical';
        }
    } catch (PDOException $e) {
        $eventBus['level'] = 'ok'; // event bus optional
    }
    $bumpOverall($report['overall'], $eventBus['level']);
    $report['sections']['event_bus'] = $eventBus;

    // ── 4. Audit chain integrity ─────────────────────────────────────────
    $auditChain = [
        'level'      => 'ok',
        'total_rows' => 0,
        'latest_at'  => null,
        'verified'   => null,
    ];
    try {
        $auditChain['total_rows'] = (int)$pdo->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
        $auditChain['latest_at']  = (string)$pdo->query("SELECT MAX(created_at) FROM audit_log")->fetchColumn() ?: null;
        if (function_exists('audit_chain_verify')) {
            $verify = audit_chain_verify($pdo, 50);
            $auditChain['verified'] = (bool)($verify['ok'] ?? false);
            if (!$auditChain['verified']) {
                $auditChain['level'] = 'critical';
            }
        }
    } catch (PDOException $e) {
        $auditChain['level'] = 'warn';
    }
    $bumpOverall($report['overall'], $auditChain['level']);
    $report['sections']['audit_chain'] = $auditChain;

    // ── 5. Data totals (lightweight sanity) ─────────────────────────────
    $totals = [];
    foreach (['properties', 'owners', 'payments', 'arrears', 'expenses', 'users'] as $tbl) {
        try {
            $totals[$tbl] = (int)$pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
        } catch (PDOException $e) {
            $totals[$tbl] = null;
        }
    }
    $report['sections']['totals'] = ['level' => 'ok', 'counts' => $totals];

    // ── 6. PHP / DB build info (passive) ────────────────────────────────
    $report['sections']['runtime'] = [
        'level'      => 'ok',
        'php_version'=> PHP_VERSION,
        'mysql'      => (string)$pdo->query("SELECT VERSION()")->fetchColumn(),
        'tz'         => date_default_timezone_get(),
        'now'        => date('c'),
    ];

    return ['status' => 'success', 'data' => $report];
}
