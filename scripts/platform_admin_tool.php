#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * scripts/platform_admin_tool.php
 *
 * CLI recovery / management tool for platform-admin accounts (admin.hoaph.site).
 * Operates directly on hoaph_saas_db, so it works even when SMTP (and therefore
 * the "Forgot password" email flow) is unavailable.
 *
 * Runs on the server that hosts the SaaS control DB (the VPS). CLI-only.
 *
 * Usage:
 *   php scripts/platform_admin_tool.php list
 *   php scripts/platform_admin_tool.php unlock <username|email>
 *   php scripts/platform_admin_tool.php reset  <username|email> [--password=NEWPASS]
 *   php scripts/platform_admin_tool.php create <email> <username> [--name="Full Name"] [--password=NEWPASS]
 *
 * Notes:
 *   - `reset` / `create` without --password generate a strong random password
 *     and print it once. Log in with it, then change it in the panel.
 *   - `unlock` clears the rate-limit rows in saas_login_attempts for the account
 *     (by email) and, optionally, an IP with `--ip=1.2.3.4`.
 *   - Never prints password hashes.
 *
 * Config path override:  HOAPH_SAAS_CONFIG_PATH  (default /etc/hoaph-saas/config.php)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    fwrite(STDERR, "This tool must be run from the command line.\n");
    exit(1);
}

// ── Parse args ────────────────────────────────────────────────────────────────
$argvCopy = array_slice($argv, 1);
$command  = array_shift($argvCopy) ?? 'help';
$opts     = [];
$pos      = [];
foreach ($argvCopy as $arg) {
    if (str_starts_with($arg, '--')) {
        $pair = explode('=', substr($arg, 2), 2);
        $opts[$pair[0]] = $pair[1] ?? true;
    } else {
        $pos[] = $arg;
    }
}

function out(string $s): void { fwrite(STDOUT, $s . "\n"); }
function err(string $s): void { fwrite(STDERR, $s . "\n"); }

function usage(): void {
    out("Platform Admin Tool");
    out("  php scripts/platform_admin_tool.php list");
    out("  php scripts/platform_admin_tool.php unlock <username|email> [--ip=1.2.3.4]");
    out("  php scripts/platform_admin_tool.php reset  <username|email> [--password=NEWPASS]");
    out("  php scripts/platform_admin_tool.php create <email> <username> [--name=\"Full Name\"] [--password=NEWPASS]");
}

if ($command === 'help' || $command === '--help' || $command === '-h') {
    usage();
    exit(0);
}

// ── Load SaaS config + connect ──────────────────────────────────────────────────
$cfgPath = (string)(getenv('HOAPH_SAAS_CONFIG_PATH') ?: '/etc/hoaph-saas/config.php');
if (!is_readable($cfgPath)) {
    err("FATAL: cannot read SaaS config at {$cfgPath}");
    err("       Set HOAPH_SAAS_CONFIG_PATH if it lives elsewhere.");
    exit(2);
}
$cfg = require $cfgPath;
if (!is_array($cfg) || empty($cfg['db_name'])) {
    err("FATAL: SaaS config is malformed (missing db_name).");
    exit(2);
}

try {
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
} catch (\Throwable $e) {
    err("FATAL: DB connection failed: " . $e->getMessage());
    exit(2);
}

/** Resolve a platform admin by username or email. */
function find_admin(PDO $pdo, string $needle): ?array {
    $needle = trim($needle);
    $stmt = $pdo->prepare(
        'SELECT id, tenant_id, full_name, email, role, is_platform_admin,
                platform_admin_username, is_email_verified, last_login_at
         FROM saas_users
         WHERE (platform_admin_username = ? OR LOWER(email) = LOWER(?))
         ORDER BY is_platform_admin DESC LIMIT 1'
    );
    $stmt->execute([$needle, $needle]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Generate a readable strong password. */
function gen_password(int $len = 16): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $out = '';
    $max = strlen($alphabet) - 1;
    for ($i = 0; $i < $len; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

// ── Commands ─────────────────────────────────────────────────────────────────
try {
    switch ($command) {
        case 'list': {
            $rows = $pdo->query(
                "SELECT id, platform_admin_username AS username, email, full_name,
                        is_email_verified, last_login_at
                 FROM saas_users WHERE is_platform_admin = 1 ORDER BY id"
            )->fetchAll();
            if (!$rows) {
                out("No platform-admin accounts found (is_platform_admin = 1).");
                break;
            }
            out(str_pad('ID', 5) . str_pad('USERNAME', 20) . str_pad('EMAIL', 32) . str_pad('VERIFIED', 10) . 'LAST LOGIN');
            out(str_repeat('-', 90));
            foreach ($rows as $r) {
                out(
                    str_pad((string)$r['id'], 5) .
                    str_pad((string)($r['username'] ?? '(none)'), 20) .
                    str_pad((string)$r['email'], 32) .
                    str_pad($r['is_email_verified'] ? 'yes' : 'no', 10) .
                    (string)($r['last_login_at'] ?? 'never')
                );
            }
            break;
        }

        case 'unlock': {
            $needle = $pos[0] ?? '';
            if ($needle === '') { err("Usage: unlock <username|email> [--ip=1.2.3.4]"); exit(1); }
            $admin = find_admin($pdo, $needle);
            $email = $admin['email'] ?? $needle;
            $n1 = $pdo->prepare('DELETE FROM saas_login_attempts WHERE email = ?');
            $n1->execute([strtolower($email)]);
            $cleared = $n1->rowCount();
            if (!empty($opts['ip']) && is_string($opts['ip'])) {
                $n2 = $pdo->prepare('DELETE FROM saas_login_attempts WHERE ip_address = ?');
                $n2->execute([$opts['ip']]);
                $cleared += $n2->rowCount();
                out("Cleared attempts for email '{$email}' and IP '{$opts['ip']}'.");
            } else {
                out("Cleared {$cleared} login-attempt row(s) for '{$email}'.");
            }
            out("The account is no longer rate-limited. Try logging in again.");
            break;
        }

        case 'reset': {
            $needle = $pos[0] ?? '';
            if ($needle === '') { err("Usage: reset <username|email> [--password=NEWPASS]"); exit(1); }
            $admin = find_admin($pdo, $needle);
            if (!$admin) { err("No account found for '{$needle}'."); exit(1); }
            if (!(int)$admin['is_platform_admin']) {
                err("Account '{$admin['email']}' exists but is not a platform admin.");
                err("Use `create` to promote it, or fix is_platform_admin manually.");
                exit(1);
            }
            $password = (is_string($opts['password'] ?? null) && $opts['password'] !== '') ? $opts['password'] : gen_password();
            if (strlen($password) < 8) { err("Password must be at least 8 characters."); exit(1); }
            $pdo->prepare('UPDATE saas_users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_BCRYPT), $admin['id']]);
            // Also clear any lockout so login works immediately.
            $pdo->prepare('DELETE FROM saas_login_attempts WHERE email = ?')->execute([strtolower($admin['email'])]);
            out("Password reset for platform admin:");
            out("  username: " . ($admin['platform_admin_username'] ?? '(none set)'));
            out("  email:    " . $admin['email']);
            out("  NEW PASSWORD: {$password}");
            out("Log in with this, then change it in the panel. This is the only time it is shown.");
            break;
        }

        case 'create': {
            $email    = strtolower(trim($pos[0] ?? ''));
            $username = trim($pos[1] ?? '');
            if ($email === '' || $username === '') {
                err("Usage: create <email> <username> [--name=\"Full Name\"] [--password=NEWPASS]");
                exit(1);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { err("Invalid email."); exit(1); }
            $password = (is_string($opts['password'] ?? null) && $opts['password'] !== '') ? $opts['password'] : gen_password();
            if (strlen($password) < 8) { err("Password must be at least 8 characters."); exit(1); }
            $name = (is_string($opts['name'] ?? null) && $opts['name'] !== '') ? $opts['name'] : $username;
            $hash = password_hash($password, PASSWORD_BCRYPT);

            // Ensure username is unique among platform admins.
            $chk = $pdo->prepare('SELECT id FROM saas_users WHERE platform_admin_username = ? LIMIT 1');
            $chk->execute([$username]);
            $existingByUsername = $chk->fetchColumn();

            $existing = find_admin($pdo, $email);
            if ($existing) {
                if ($existingByUsername && (int)$existingByUsername !== (int)$existing['id']) {
                    err("Username '{$username}' is already taken by another account.");
                    exit(1);
                }
                // Promote / update the existing account.
                $pdo->prepare(
                    'UPDATE saas_users
                        SET is_platform_admin = 1, platform_admin_username = ?, is_email_verified = 1,
                            password_hash = ?, full_name = COALESCE(NULLIF(full_name, ""), ?)
                      WHERE id = ?'
                )->execute([$username, $hash, $name, $existing['id']]);
                out("Promoted existing account to platform admin.");
            } else {
                if ($existingByUsername) { err("Username '{$username}' is already taken."); exit(1); }
                $pdo->prepare(
                    'INSERT INTO saas_users (full_name, email, password_hash, role, is_platform_admin, platform_admin_username, is_email_verified, created_at)
                     VALUES (?, ?, ?, ?, 1, ?, 1, NOW())'
                )->execute([$name, $email, $hash, 'admin', $username]);
                out("Created new platform-admin account.");
            }
            out("  username: {$username}");
            out("  email:    {$email}");
            out("  NEW PASSWORD: {$password}");
            out("Log in with this, then change it in the panel.");
            break;
        }

        case 'help':
        default:
            usage();
            break;
    }
} catch (\Throwable $e) {
    err("ERROR: " . $e->getMessage());
    exit(2);
}
