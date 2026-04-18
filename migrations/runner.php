#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * HOA Migration Runner
 *
 * Tracks and applies SQL migration files across the SaaS database and
 * all per-tenant databases. Uses the schema_migrations table (created by
 * 004_schema_migrations.sql) to record which files have been applied.
 *
 * Usage:
 *   php migrations/runner.php status  [--saas] [--tenant=slug] [--all-tenants]
 *   php migrations/runner.php up      [--saas] [--tenant=slug] [--all-tenants] [--dry-run]
 *   php migrations/runner.php down <migration_filename>  --saas|--tenant=slug
 *
 * Flags:
 *   --saas           Target the central hoaph_saas_db
 *   --tenant=slug    Target a single tenant database (e.g. --tenant=la-belle)
 *   --all-tenants    Target every active tenant database in hoaph_saas_db
 *   --dry-run        Print which migrations would run without executing them
 *
 * Examples:
 *   php migrations/runner.php status --all-tenants
 *   php migrations/runner.php up --saas
 *   php migrations/runner.php up --all-tenants --dry-run
 *   php migrations/runner.php up --tenant=la-belle
 *   php migrations/runner.php down rollback_005_performance_indexes.sql --tenant=la-belle
 */

// ─── Bootstrap ───────────────────────────────────────────────────────────────

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Migration runner must be executed from the command line.' . PHP_EOL;
    exit(1);
}

define('MIGRATIONS_DIR', __DIR__);
define('SAAS_CONFIG_PATH', '/etc/hoaph-saas/config.php');
define('TENANT_CONFIGS_DIR', '/etc/hoaph-saas/tenants');

// ─── Argument parsing ─────────────────────────────────────────────────────────

$args    = array_slice($argv, 1);
$command = array_shift($args) ?? 'status';
$flags   = [];
$opts    = [];

foreach ($args as $arg) {
    if (str_starts_with($arg, '--')) {
        $pair = explode('=', ltrim($arg, '-'), 2);
        $flags[$pair[0]] = $pair[1] ?? true;
    } else {
        $opts[] = $arg;
    }
}

$is_saas        = isset($flags['saas']);
$is_all_tenants = isset($flags['all-tenants']);
$tenant_slug    = isset($flags['tenant']) ? (string)$flags['tenant'] : null;
$dry_run        = isset($flags['dry-run']);

// ─── Helpers ──────────────────────────────────────────────────────────────────

function log_info(string $msg): void
{
    echo "\033[36m[INFO]\033[0m  {$msg}" . PHP_EOL;
}

function log_ok(string $msg): void
{
    echo "\033[32m[ OK ]\033[0m  {$msg}" . PHP_EOL;
}

function log_skip(string $msg): void
{
    echo "\033[33m[SKIP]\033[0m  {$msg}" . PHP_EOL;
}

function log_err(string $msg): void
{
    echo "\033[31m[ERR ]\033[0m  {$msg}" . PHP_EOL;
}

function log_dry(string $msg): void
{
    echo "\033[35m[DRY ]\033[0m  {$msg}" . PHP_EOL;
}

/**
 * Build a PDO connection from an array of credentials.
 *
 * @param array{db_host: string, db_name: string, db_user: string, db_pass: string, db_charset?: string} $cfg
 */
function make_pdo(array $cfg): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $cfg['db_host']    ?? 'localhost',
        $cfg['db_name'],
        $cfg['db_charset'] ?? 'utf8mb4'
    );
    return new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

/**
 * Load and return credentials from a config file.
 *
 * @return array<string, string>
 * @throws RuntimeException
 */
function load_config(string $path): array
{
    $real = realpath($path);
    if ($real === false || !str_starts_with($real, '/etc/hoaph-saas')) {
        throw new \RuntimeException("Config path is outside allowed directory: {$path}");
    }
    if (!file_exists($real)) {
        throw new \RuntimeException("Config not found: {$real}");
    }
    $cfg = require $real;
    if (!is_array($cfg)) {
        throw new \RuntimeException("Config file must return an array: {$real}");
    }
    return $cfg;
}

/**
 * Return sorted list of forward migration files (numeric prefix, not rollbacks).
 *
 * @return list<string>  Basenames sorted numerically
 */
function get_migration_files(): array
{
    $files = glob(MIGRATIONS_DIR . '/[0-9]*.sql');
    if ($files === false) {
        return [];
    }
    sort($files);
    return array_map('basename', $files);
}

/**
 * Return the set of migrations already applied to this database.
 *
 * @return array<string, string>  migration => checksum
 */
function get_applied_migrations(PDO $pdo): array
{
    try {
        $stmt = $pdo->query("SELECT migration, checksum FROM schema_migrations ORDER BY applied_at");
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (\PDOException $e) {
        if (str_contains($e->getMessage(), "schema_migrations")) {
            log_err("schema_migrations table not found. Run 004_schema_migrations.sql first.");
            return [];
        }
        throw $e;
    }
}

/**
 * Apply a single forward migration SQL file.
 */
function apply_migration(PDO $pdo, string $filename, bool $dry_run): bool
{
    $path = MIGRATIONS_DIR . '/' . $filename;
    if (!file_exists($path)) {
        log_err("Migration file not found: {$filename}");
        return false;
    }

    $sql      = file_get_contents($path);
    $checksum = hash('sha256', $sql);

    if ($dry_run) {
        log_dry("Would apply: {$filename}");
        return true;
    }

    try {
        // Split on statement boundaries, filter empty
        $statements = array_filter(
            array_map('trim', explode(';', $sql)),
            fn($s) => $s !== '' && !str_starts_with($s, '--')
        );

        $pdo->beginTransaction();

        foreach ($statements as $stmt_sql) {
            $pdo->exec($stmt_sql);
        }

        // Record the migration
        $stmt = $pdo->prepare(
            "INSERT IGNORE INTO schema_migrations (migration, checksum) VALUES (?, ?)"
        );
        $stmt->execute([$filename, $checksum]);

        $pdo->commit();
        log_ok("Applied: {$filename}");
        return true;

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_err("Failed [{$filename}]: " . $e->getMessage());
        return false;
    }
}

/**
 * Apply a rollback SQL file (not tracked in schema_migrations,
 * but removes the forward migration record).
 */
function apply_rollback(PDO $pdo, string $rollback_filename): bool
{
    $path = MIGRATIONS_DIR . '/' . $rollback_filename;
    if (!file_exists($path)) {
        log_err("Rollback file not found: {$rollback_filename}");
        return false;
    }

    $sql = file_get_contents($path);

    // Derive the forward migration name from the rollback filename
    // e.g. rollback_005_performance_indexes.sql → 005_performance_indexes.sql
    $forward = preg_replace('/^rollback_/', '', $rollback_filename);

    try {
        $statements = array_filter(
            array_map('trim', explode(';', $sql)),
            fn($s) => $s !== '' && !str_starts_with($s, '--')
        );

        $pdo->beginTransaction();

        foreach ($statements as $stmt_sql) {
            $pdo->exec($stmt_sql);
        }

        // Remove the forward migration record
        $stmt = $pdo->prepare("DELETE FROM schema_migrations WHERE migration = ?");
        $stmt->execute([$forward]);

        $pdo->commit();
        log_ok("Rolled back: {$rollback_filename} (removed record for {$forward})");
        return true;

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_err("Rollback failed [{$rollback_filename}]: " . $e->getMessage());
        return false;
    }
}

/**
 * Print migration status for a database connection.
 */
function print_status(PDO $pdo, string $label): void
{
    $all_files = get_migration_files();
    $applied   = get_applied_migrations($pdo);

    echo PHP_EOL . "\033[1m{$label}\033[0m" . PHP_EOL;
    echo str_repeat('─', 60) . PHP_EOL;

    foreach ($all_files as $file) {
        if (isset($applied[$file])) {
            echo "\033[32m  ✓ {$file}\033[0m" . PHP_EOL;
        } else {
            echo "\033[33m  ○ {$file}  ← pending\033[0m" . PHP_EOL;
        }
    }

    $pending = array_diff($all_files, array_keys($applied));
    echo PHP_EOL . "  " . count($applied) . " applied, " . count($pending) . " pending." . PHP_EOL;
}

/**
 * Run all pending migrations for a database connection.
 *
 * @return array{applied: int, failed: int, skipped: int}
 */
function run_up(PDO $pdo, string $label, bool $dry_run): array
{
    $all_files = get_migration_files();
    $applied   = get_applied_migrations($pdo);
    $pending   = array_diff($all_files, array_keys($applied));

    $counts = ['applied' => 0, 'failed' => 0, 'skipped' => 0];

    if (empty($pending)) {
        log_skip("{$label}: already up to date.");
        return $counts;
    }

    echo PHP_EOL . "\033[1m{$label}\033[0m — {$label}: " . count($pending) . " pending" . PHP_EOL;

    foreach ($pending as $file) {
        $ok = apply_migration($pdo, $file, $dry_run);
        if ($ok) {
            $counts['applied']++;
        } else {
            $counts['failed']++;
            // Stop on first failure to avoid cascading errors
            log_err("Stopping at {$file} due to failure.");
            break;
        }
    }

    return $counts;
}

// ─── SaaS DB loader ───────────────────────────────────────────────────────────

function get_saas_pdo(): PDO
{
    $cfg = load_config(SAAS_CONFIG_PATH);
    return make_pdo($cfg);
}

/**
 * Load all active tenant slugs from hoaph_saas_db.
 *
 * @return list<string>
 */
function get_active_tenant_slugs(): array
{
    $pdo  = get_saas_pdo();
    $stmt = $pdo->query(
        "SELECT slug FROM saas_tenants WHERE status IN ('active', 'trialing') ORDER BY slug"
    );
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Get PDO for a specific tenant slug.
 */
function get_tenant_pdo(string $slug): PDO
{
    // Validate slug format to prevent path traversal
    if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,58}[a-z0-9]?$/', $slug)) {
        throw new \InvalidArgumentException("Invalid tenant slug: {$slug}");
    }
    $config_path = TENANT_CONFIGS_DIR . '/hoaph_' . str_replace('-', '_', $slug) . '.php';
    $cfg = load_config($config_path);
    return make_pdo($cfg);
}

// ─── Command execution ────────────────────────────────────────────────────────

try {
    switch ($command) {
        // ── status ────────────────────────────────────────────────────────
        case 'status':
            if ($is_saas) {
                $pdo = get_saas_pdo();
                print_status($pdo, 'hoaph_saas_db');
            } elseif ($tenant_slug !== null) {
                $pdo = get_tenant_pdo($tenant_slug);
                print_status($pdo, "hoaph_tenant [{$tenant_slug}]");
            } elseif ($is_all_tenants) {
                $slugs = get_active_tenant_slugs();
                log_info(count($slugs) . ' active tenants found.');
                foreach ($slugs as $slug) {
                    try {
                        $pdo = get_tenant_pdo($slug);
                        print_status($pdo, "tenant [{$slug}]");
                    } catch (\Throwable $e) {
                        log_err("[{$slug}] " . $e->getMessage());
                    }
                }
            } else {
                log_err("Specify a target: --saas, --tenant=slug, or --all-tenants");
                exit(1);
            }
            break;

        // ── up ────────────────────────────────────────────────────────────
        case 'up':
            $totals = ['applied' => 0, 'failed' => 0, 'skipped' => 0];

            if ($is_saas) {
                $pdo    = get_saas_pdo();
                $counts = run_up($pdo, 'hoaph_saas_db', $dry_run);
                foreach ($counts as $k => $v) {
                    $totals[$k] += $v;
                }
            } elseif ($tenant_slug !== null) {
                $pdo    = get_tenant_pdo($tenant_slug);
                $counts = run_up($pdo, "tenant [{$tenant_slug}]", $dry_run);
                foreach ($counts as $k => $v) {
                    $totals[$k] += $v;
                }
            } elseif ($is_all_tenants) {
                $slugs = get_active_tenant_slugs();
                log_info(count($slugs) . ' active tenants found.');
                foreach ($slugs as $slug) {
                    try {
                        $pdo    = get_tenant_pdo($slug);
                        $counts = run_up($pdo, "tenant [{$slug}]", $dry_run);
                        foreach ($counts as $k => $v) {
                            $totals[$k] += $v;
                        }
                    } catch (\Throwable $e) {
                        log_err("[{$slug}] " . $e->getMessage());
                        $totals['failed']++;
                    }
                }
            } else {
                log_err("Specify a target: --saas, --tenant=slug, or --all-tenants");
                exit(1);
            }

            echo PHP_EOL;
            log_info("Done. Applied: {$totals['applied']}, Failed: {$totals['failed']}");
            exit($totals['failed'] > 0 ? 1 : 0);

        // ── down ─────────────────────────────────────────────────────────
        case 'down':
            $rollback_file = $opts[0] ?? '';
            if ($rollback_file === '') {
                log_err("Usage: runner.php down <rollback_filename.sql> --saas|--tenant=slug");
                exit(1);
            }
            if (!str_starts_with($rollback_file, 'rollback_')) {
                log_err("Rollback filename must start with 'rollback_': {$rollback_file}");
                exit(1);
            }

            if ($is_saas) {
                $pdo = get_saas_pdo();
                $ok  = apply_rollback($pdo, $rollback_file);
            } elseif ($tenant_slug !== null) {
                $pdo = get_tenant_pdo($tenant_slug);
                $ok  = apply_rollback($pdo, $rollback_file);
            } else {
                log_err("Specify --saas or --tenant=slug for rollback.");
                exit(1);
            }
            exit($ok ? 0 : 1);

        default:
            echo <<<HELP
HOA Migration Runner — Usage:

  php migrations/runner.php status  --saas|--tenant=slug|--all-tenants
  php migrations/runner.php up      --saas|--tenant=slug|--all-tenants [--dry-run]
  php migrations/runner.php down <rollback_file.sql> --saas|--tenant=slug

HELP;
            exit(0);
    }

} catch (\Throwable $e) {
    log_err('Fatal: ' . $e->getMessage());
    exit(1);
}
