<?php
declare(strict_types=1);
/**
 * One-shot deployer for migrations 026-029 (M1, M2/M3, M4, M6, M5).
 * Applies ONLY these four files to the named tenants and records them
 * in schema_migrations. Idempotent; skips if already applied.
 *
 * Usage:
 *   php apply_026_029.php demo la-aldea nuvista-la-bubu
 */
if (PHP_SAPI !== 'cli') { exit(1); }

$tenants    = array_slice($argv, 1);
$migrations = [
    '026_inventory_pos_link.sql',
    '027_violation_fines_arrears.sql',
    '028_transfer_balance_migration.sql',
    '029_maintenance_expense_link.sql',
];
$migDir = '/var/www/hoaph-app/migrations';

if (empty($tenants)) {
    fwrite(STDERR, "Usage: php apply_026_029.php <slug> [<slug> ...]\n");
    exit(1);
}

foreach ($tenants as $slug) {
    // Tenant config files use underscores in the slug.
    $slugFs = str_replace('-', '_', $slug);
    $cfgPath = "/etc/hoaph-saas/tenants/hoaph_{$slugFs}.php";
    if (!is_readable($cfgPath)) {
        fwrite(STDERR, "[$slug] missing config $cfgPath — skip\n");
        continue;
    }
    $cfg = require $cfgPath;
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s',
        $cfg['db_host'] ?? 'localhost', $cfg['db_name'], $cfg['db_charset'] ?? 'utf8mb4');
    try {
        $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        fwrite(STDERR, "[$slug] connect failed: " . $e->getMessage() . "\n");
        continue;
    }

    // Ensure schema_migrations exists (matches 004_schema_migrations.sql).
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        migration   VARCHAR(255) NOT NULL UNIQUE,
        applied_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        checksum    CHAR(64) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    foreach ($migrations as $file) {
        $applied = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration = ?");
        $applied->execute([$file]);
        if ($applied->fetchColumn()) {
            echo "[$slug] $file already applied — skip\n";
            continue;
        }
        $sqlPath = $migDir . '/' . $file;
        if (!is_readable($sqlPath)) {
            fwrite(STDERR, "[$slug] missing $sqlPath\n");
            continue;
        }
        $sql = file_get_contents($sqlPath);
        // Split on `;` but respect MySQL DELIMITER usage: our migrations use plain `;`.
        // Simple approach: execute the whole string; PDO accepts multi-statement when emulated.
        try {
            // Re-open with emulated prepares to allow multi-statement exec.
            $pdo2 = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
            ]);
            $pdo2->exec($sql);
            // Drain any unread result sets.
            while ($pdo2->query('SELECT 1')) {
                if (!$pdo2->query('SELECT 1')->fetch()) { break; }
                break;
            }
            unset($pdo2);
            $checksum = hash('sha256', $sql);
            $ins = $pdo->prepare("INSERT IGNORE INTO schema_migrations (migration, checksum, applied_at) VALUES (?, ?, NOW())");
            $ins->execute([$file, $checksum]);
            echo "[$slug] $file applied\n";
        } catch (Throwable $e) {
            fwrite(STDERR, "[$slug] $file FAILED: " . $e->getMessage() . "\n");
        }
    }
}
echo "done\n";
