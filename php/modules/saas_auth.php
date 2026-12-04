<?php
declare(strict_types=1);
/**
 * saas_auth.php — SaaS registration, login, email verification, and provisioning.
 *
 * Handlers: handle_saas_register, handle_saas_login, handle_saas_verify_email,
 *           handle_saas_resend_verification, handle_saas_logout
 */

// Platform mailer: config, branded templates and the sender (HOAPH-11).
require_once __DIR__ . '/saas_mail.php';
require_once __DIR__ . '/saas_provision_queue.php';

/**
 * Versions of the legal texts a new account agrees to at registration. They must match
 * the "Effective Date" on terms.html / privacy.html and SAAS_WIZARD_TERMS_VERSION in
 * saas_wizard.php (which the wizard records at launch). Change them all together.
 */
const SAAS_TERMS_VERSION   = '2026.12';
const SAAS_PRIVACY_VERSION = '2026.12';

require_once dirname(__DIR__) . '/reserved_slugs.php';

// ─────────────────────────────────────────────────────────────────────────────
// Internal helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Convert an HOA name into a URL-safe slug (e.g. "La Belle HOA" → "la-belle-hoa").
 *
 * @param string $name Raw HOA name
 * @return string      Lowercase, dash-separated, max 60 chars
 */
function generate_slug(string $name): string
{
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9\s-]/', '', $slug);
    $slug = preg_replace('/[\s-]+/', '-', $slug);
    return substr(trim($slug, '-'), 0, 60);
}

/**
 * Ensure the slug is unique in saas_tenants, appending -2, -3 … as needed.
 *
 * @param PDO    $pdo
 * @param string $base Base slug
 * @return string      Unique slug
 */
function ensure_unique_slug(PDO $pdo, string $base): string
{
    if ($base === '' || hoaph_is_reserved_tenant_slug($base)) {
        $base = ($base === '' ? 'hoa' : $base . '-hoa');
    }
    $slug = $base;
    $i    = 2;
    while (true) {
        if (!hoaph_is_reserved_tenant_slug($slug)) {
            $stmt = $pdo->prepare('SELECT id FROM saas_tenants WHERE slug = ? LIMIT 1');
            $stmt->execute([$slug]);
            if (!$stmt->fetch()) {
                break;
            }
        }
        $slug = $base . '-' . $i++;
    }
    return $slug;
}

/**
 * Send an account verification email (branded HTML + plain text).
 *
 * @param string   $to_email   Recipient address
 * @param string   $to_name    Recipient display name
 * @param string   $token      Raw verification token (64 hex chars)
 * @param string   $hoa_name   The HOA being registered (shown only when it is safe to print)
 * @param int|null $expires_ts When the token stops working; default now + SAAS_VERIFY_TTL_HOURS
 * @return bool                true on success, false on failure (non-fatal)
 */
function send_verification_email(string $to_email, string $to_name, string $token, string $hoa_name = '', ?int $expires_ts = null): bool
{
    $conf       = saas_mail_config();
    $verify_url = $conf['app_url'] . '/#verify?token=' . urlencode($token);
    $expires_ts ??= time() + SAAS_VERIFY_TTL_HOURS * 3600;

    return saas_send_mail(
        $to_email,
        $to_name,
        saas_mail_tpl_verification($to_name, $hoa_name, $verify_url, $expires_ts, $conf),
        ['conf' => $conf]
    );
}

/**
 * Send the confirmation link for an email-change request to the NEW address.
 * The login email only changes once this link is confirmed.
 *
 * @param string   $to_email   New email address to confirm
 * @param string   $to_name    User's display name
 * @param string   $token      64-hex confirmation token
 * @param int|null $expires_ts When the token stops working; default now + SAAS_EMAIL_CHANGE_TTL_HOURS
 * @return bool
 */
function send_email_change_confirmation(string $to_email, string $to_name, string $token, ?int $expires_ts = null): bool
{
    $conf        = saas_mail_config();
    $confirm_url = $conf['app_url'] . '/#confirm-email?token=' . urlencode($token);
    $expires_ts ??= time() + SAAS_EMAIL_CHANGE_TTL_HOURS * 3600;

    return saas_send_mail(
        $to_email,
        $to_name,
        saas_mail_tpl_email_change($to_name, $confirm_url, $expires_ts, $conf),
        ['conf' => $conf]
    );
}

/** Seconds a client must wait between "Request a new link" clicks for one address. */
const SAAS_RESEND_COOLDOWN_SECONDS = 60;

/**
 * Secret used to hash rate-limit subjects (emails, IP addresses) before they are stored.
 * The config key rate_limit_secret if set; otherwise a key derived from secrets already in
 * the platform config, so nothing has to be added by hand. Never logged or returned.
 */
function saas_rate_limit_secret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }
    $path = '/etc/hoaph-saas/config.php';
    $cfg  = is_file($path) ? require $path : [];
    $cfg  = is_array($cfg) ? $cfg : [];
    $own  = isset($cfg['rate_limit_secret']) && is_string($cfg['rate_limit_secret']) ? $cfg['rate_limit_secret'] : '';
    $secret = strlen($own) >= 16
        ? $own
        : hash('sha256', 'hoaph-rate-limit|' . (string) ($cfg['db_pass'] ?? '') . '|' . (string) ($cfg['smtp_pass'] ?? $cfg['smtp_password'] ?? ''));
    return $secret;
}

/** HMAC of a rate-limit subject; raw emails and IP addresses are never stored. */
function saas_rate_subject_hash(string $action, string $subject): string
{
    return hash_hmac('sha256', $action . '|' . strtolower($subject), saas_rate_limit_secret());
}

/**
 * Sliding-window request limiter.
 *
 * Counts the allowed requests for ($action, $subject) in the last $window_s seconds. Under
 * the limit it records this request and returns 0. At the limit it records nothing and
 * returns the seconds until a slot frees up. Windows are computed in SQL (NOW()), so PHP's
 * Asia/Manila clock cannot skew them. Fails OPEN: if the table is missing or the query
 * fails the request is allowed and the problem is logged, so a late migration never blocks
 * sign-ups.
 *
 * @return int 0 = allowed; otherwise seconds to wait
 */
function saas_rate_limit_hit(PDO $pdo, string $action, string $subject, int $max, int $window_s): int
{
    try {
        $hash = saas_rate_subject_hash($action, $subject);
        $st = $pdo->prepare(
            'SELECT COUNT(*) AS n, TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()) AS age
               FROM saas_rate_events
              WHERE action = ? AND subject_hash = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)'
        );
        $st->execute([$action, $hash, $window_s]);
        $row = $st->fetch();
        if ($row && (int) $row['n'] >= $max) {
            return max(1, $window_s - (int) $row['age']);
        }
        $pdo->prepare('INSERT INTO saas_rate_events (action, subject_hash) VALUES (?, ?)')->execute([$action, $hash]);
        if (random_int(1, 100) === 1) {
            $pdo->exec('DELETE FROM saas_rate_events WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY) LIMIT 1000');
        }
        return 0;
    } catch (\Throwable $e) {
        error_log('saas_rate_limit_hit failed open (' . $action . '): ' . $e->getMessage());
        return 0;
    }
}

/** "45 seconds", "12 minutes", "5 hours". */
function saas_wait_text(int $seconds): string
{
    if ($seconds < 90) {
        return $seconds . ' second' . ($seconds === 1 ? '' : 's');
    }
    if ($seconds < 5400) {
        $m = (int) ceil($seconds / 60);
        return $m . ' minute' . ($m === 1 ? '' : 's');
    }
    $h = (int) ceil($seconds / 3600);
    return $h . ' hour' . ($h === 1 ? '' : 's');
}

/**
 * The 429 answer for a refused request. Never says which limit was hit or whether the
 * address exists.
 *
 * @return array{status:string,code:string,retry_after:int,message:string}
 */
function saas_rate_limited(int $retry_after, ?string $message = null): array
{
    http_response_code(429);
    if (!headers_sent()) {
        header('Retry-After: ' . $retry_after);
    }
    return [
        'status'      => 'error',
        'code'        => 'rate_limited',
        'retry_after' => $retry_after,
        'message'     => $message ?? ('Please wait ' . saas_wait_text($retry_after) . ' before requesting another link.'),
    ];
}

/**
 * Issue a fresh verification link for an existing account and email it. Earlier links
 * stop working. The one place that mints a verification token for an existing user.
 *
 * @return bool false if the email could not be sent (the token exists either way)
 */
function saas_issue_verification(PDO $pdo, int $user_id, string $email, string $name, string $hoa_name = ''): bool
{
    $pdo->prepare('UPDATE saas_email_verifications SET is_used = 1 WHERE user_id = ? AND is_used = 0')
        ->execute([$user_id]);

    $token      = bin2hex(random_bytes(32));
    $expires_ts = time() + SAAS_VERIFY_TTL_HOURS * 3600;
    $pdo->prepare('INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$user_id, hash('sha256', $token), date('Y-m-d H:i:s', $expires_ts)]);

    return send_verification_email($email, $name, $token, $hoa_name, $expires_ts);
}

/**
 * Start a signed-in SaaS session: a fresh session id (no session fixation), the user and
 * tenant ids, and a new CSRF token. Used by login and by the sign-in that follows a verified
 * email link.
 *
 * @return string the CSRF token for this session
 */
function saas_begin_session(int $user_id, int $tenant_id, bool $first_visit): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    session_regenerate_id(true);
    unset($_SESSION['saas_signup_uid'], $_SESSION['saas_signup_at']);
    $_SESSION['saas_user_id']     = $user_id;
    $_SESSION['saas_tenant_id']   = $tenant_id;
    $_SESSION['csrf_token']       = bin2hex(random_bytes(32));
    $_SESSION['saas_first_visit'] = $first_visit ? 1 : 0;
    return $_SESSION['csrf_token'];
}

/**
 * Was this account created from THIS browser session, recently? Registration leaves a marker
 * in the session; only then may the verification link sign the user in. A link opened in any
 * other browser or app (a phone mail client, a link scanner) only verifies the email.
 * That one rule closes "login CSRF" (an attacker getting a victim signed in to the attacker's
 * own account) and the pre-account-takeover variant of it.
 */
function saas_signup_session_matches(int $user_id): bool
{
    return isset($_SESSION['saas_signup_uid'], $_SESSION['saas_signup_at'])
        && (int) $_SESSION['saas_signup_uid'] === $user_id
        && (time() - (int) $_SESSION['saas_signup_at']) <= SAAS_VERIFY_TTL_HOURS * 3600;
}

/**
 * MySQL identifiers for a tenant.
 * Database names may be 64 characters. Account names may be 32.
 * Short slugs keep the historical `hoaph_{slug}_u` account so existing
 * HOAs stay on the same user. Longer slugs fold in the tenant id.
 *
 * @return array{db_name: string, db_user: string}
 */
function saas_tenant_db_identifiers(string $slug, int $tenant_id): array
{
    $clean = strtolower($slug);
    $clean = preg_replace('/[^a-z0-9]/', '_', $clean) ?? '';
    $clean = trim($clean, '_');
    if ($clean === '') {
        $clean = 'hoa';
    }

    $db_name = 'hoaph_' . substr($clean, 0, 50);
    $prefix  = 'hoaph_';
    $legacy  = $prefix . $clean . '_u';
    if (strlen($legacy) <= 32) {
        $db_user = $legacy;
    } else {
        $tail = '_' . (string) max(1, $tenant_id);
        $room = 32 - strlen($prefix) - strlen($tail);
        if ($room < 4) {
            $db_user = substr('h' . (string) max(1, $tenant_id), 0, 32);
        } else {
            $db_user = $prefix . substr($clean, 0, $room) . $tail;
        }
    }

    if (
        strlen($db_name) > 64
        || strlen($db_user) > 32
        || !preg_match('/^[a-z0-9_]+$/', $db_name)
        || !preg_match('/^[a-z0-9_]+$/', $db_user)
    ) {
        throw new \RuntimeException('Tenant database identifiers are not valid.');
    }

    return ['db_name' => $db_name, 'db_user' => $db_user];
}


/**
 * Add {slug}.hoaph.site to the live certificate before the URL is published.
 * The installed cert is a name list, not a wildcard, so a new HOA hostname
 * otherwise presents hoaph.site and Chrome reports NET::ERR_CERT_COMMON_NAME_INVALID.
 */
function ensure_tenant_certificate(string $slug): void
{
    if (getenv('HOAPH_SKIP_TENANT_CERT') === '1') {
        return;
    }
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $slug)) {
        throw new SaasProvisionPermanentException('Refusing a certificate for an invalid HOA address.');
    }
    if (hoaph_is_reserved_tenant_slug($slug)) {
        throw new SaasProvisionPermanentException('Refusing a certificate for a reserved address.');
    }

    $script = '/opt/hoaph-saas/bin/ensure-tenant-cert';
    if (!is_file($script)) {
        throw new \RuntimeException('Certificate helper is not installed.');
    }

    $cmd    = 'sudo -n ' . escapeshellarg($script) . ' ' . escapeshellarg($slug);
    $output = [];
    $code   = 0;
    exec($cmd . ' 2>&1', $output, $code);
    if ($code !== 0) {
        error_log('[ensure_tenant_certificate] ' . $slug . ' exit ' . $code . ' ' . trim(implode("\n", $output)));
        // Helper exit 2 = unusable slug, 3 = the shared certificate is full: retrying cannot help.
        if ($code === 2 || $code === 3) {
            throw new SaasProvisionPermanentException('Cannot install a TLS certificate for ' . $slug . '.hoaph.site (helper exit ' . $code . ').');
        }
        throw new \RuntimeException('Could not install a TLS certificate for ' . $slug . '.hoaph.site.');
    }
}

/**
 * Provision a dedicated HOA database plus tenant-scoped config and uploads.
 *
 * Called by the background worker (php/cron_provision.php), never from a web
 * request. Safe to call again for a tenant that is still pending_provisioning.
 *
 * @param PDO           $saas_pdo     Active connection to hoaph_saas_db
 * @param int           $tenant_id
 * @param int           $saas_user_id The tenant owner's saas_users.id
 * @param int           $lock_wait    Seconds to wait for another run on this tenant (0 = do not wait)
 * @param callable|null $runner       Replaces provision_tenant_run (tests)
 * @throws SaasProvisionBusyException    another process is provisioning this tenant
 * @throws SaasProvisionAbortedException the tenant is no longer waiting for provisioning
 * @throws \Throwable                    the run failed; the failure is already recorded
 */
function provision_tenant(PDO $saas_pdo, int $tenant_id, int $saas_user_id, int $lock_wait = 0, ?callable $runner = null): void
{
    @set_time_limit(900);

    $lock_name = 'hoaph_provision_' . $tenant_id;
    $locked = $saas_pdo->query(
        'SELECT GET_LOCK(' . $saas_pdo->quote($lock_name) . ', ' . max(0, $lock_wait) . ')'
    )->fetchColumn();
    if ((int) $locked !== 1) {
        throw new SaasProvisionBusyException('Provisioning is already running for this HOA.');
    }

    try {
        // Counted only now that the lock is held, so a busy tenant does not burn an attempt.
        if (!saas_provision_mark_started($saas_pdo, $tenant_id)) {
            throw new SaasProvisionAbortedException('Tenant is not waiting for provisioning.');
        }
        ($runner ?? 'provision_tenant_run')($saas_pdo, $tenant_id, $saas_user_id);
        saas_provision_mark_success($saas_pdo, $tenant_id);
    } catch (SaasProvisionAbortedException $e) {
        saas_provision_mark_aborted($saas_pdo, $tenant_id);
        throw $e;
    } catch (\Throwable $e) {
        saas_provision_mark_failure($saas_pdo, $tenant_id, $e, $e instanceof SaasProvisionPermanentException);
        throw $e;
    } finally {
        $saas_pdo->query('SELECT RELEASE_LOCK(' . $saas_pdo->quote($lock_name) . ')');
    }
}

/**
 * The actual work. Idempotent: it can be run again for a tenant that failed part-way.
 *
 * @throws SaasProvisionAbortedException   the tenant is not (or no longer) pending_provisioning
 * @throws SaasProvisionPermanentException retrying cannot help
 * @throws \RuntimeException               a step failed; a later attempt may succeed
 */
function provision_tenant_run(PDO $saas_pdo, int $tenant_id, int $saas_user_id): void
{
    $stmt = $saas_pdo->prepare(
        'SELECT t.id, t.slug, t.hoa_name, t.plan, t.status, t.provision_import_done_at,
                u.full_name, u.email, u.password_hash
         FROM saas_tenants t
         JOIN saas_users u ON u.tenant_id = t.id
         WHERE t.id = ? AND u.id = ?
         LIMIT 1'
    );
    $stmt->execute([$tenant_id, $saas_user_id]);
    $tenant = $stmt->fetch();
    if (!$tenant) {
        throw new SaasProvisionAbortedException("Tenant {$tenant_id} not found.");
    }
    // Only a tenant that is waiting for provisioning may be provisioned. Anything else
    // (deleted, suspended, cancelled, already live) must never be touched by a retry.
    if ((string) $tenant['status'] !== 'pending_provisioning') {
        throw new SaasProvisionAbortedException('Tenant is not waiting for provisioning (status ' . $tenant['status'] . ').');
    }

    $ids     = saas_tenant_db_identifiers((string) $tenant['slug'], $tenant_id);
    $db_name = $ids['db_name'];
    $db_user = $ids['db_user'];

    // Two long slugs can map to the same database name. Never share a database.
    $clash = $saas_pdo->prepare('SELECT id FROM saas_tenants WHERE db_name = ? AND id <> ? LIMIT 1');
    $clash->execute([$db_name, $tenant_id]);
    if ($clash->fetchColumn()) {
        throw new SaasProvisionPermanentException('Another HOA already uses the database name ' . $db_name . '.');
    }
    // Record the names before anything is created, so a failed or deleted provision
    // can always find (and clean up) what it made.
    $saas_pdo->prepare('UPDATE saas_tenants SET db_name = ?, db_user = ? WHERE id = ?')
        ->execute([$db_name, $db_user, $tenant_id]);

    $config_dir  = '/etc/hoaph-saas/tenants';
    $config_path = "{$config_dir}/{$db_name}.php";

    // Reuse the database password from an earlier run, so a retry does not change it
    // underneath a config file that may already be in use.
    $db_pass = '';
    if (is_file($config_path)) {
        $existing = (static function (string $path) {
            try {
                return require $path;
            } catch (\Throwable $e) {
                return null;
            }
        })($config_path);
        if (is_array($existing) && preg_match('/^[a-f0-9]{32}$/', (string) ($existing['db_pass'] ?? '')) === 1) {
            $db_pass = (string) $existing['db_pass'];
        }
    }
    if ($db_pass === '') {
        $db_pass = bin2hex(random_bytes(16));   // 32-char hex password
    }

    saas_provision_mark_stage($saas_pdo, $tenant_id, 'database');

    // ── Root PDO for DDL (no dbname — creating the database) ─────────────────
    $cfg      = require '/etc/hoaph-saas/config.php';
    $root_pdo = new PDO(
        'mysql:host=' . ($cfg['db_host'] ?? 'localhost') . ';charset=utf8mb4',
        $cfg['db_user'] ?? 'root',
        $cfg['db_pass'] ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // Create tenant database
    $root_pdo->exec(sprintf(
        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        $db_name
    ));

    // Create dedicated MySQL user
    $root_pdo->exec(sprintf(
        "CREATE USER IF NOT EXISTS '%s'@'localhost' IDENTIFIED BY '%s'",
        $db_user,
        $db_pass
    ));
    // IF NOT EXISTS keeps the old password. The config file below is written
    // with $db_pass, so a retry must reset the account to the same secret.
    $root_pdo->exec(sprintf(
        "ALTER USER '%s'@'localhost' IDENTIFIED BY '%s'",
        $db_user,
        $db_pass
    ));
    $root_pdo->exec(sprintf(
        "GRANT ALL PRIVILEGES ON `%s`.* TO '%s'@'localhost'",
        $db_name,
        $db_user
    ));
    $root_pdo->exec('FLUSH PRIVILEGES');
    saas_provision_mark_stage($saas_pdo, $tenant_id, 'schema');

    // ── Run HOA schema on the new DB ─────────────────────────────────────────
    // Import the pre-built schema dump (tables + seed data) from the demo DB.
    // This is faster and more reliable than running upgrade.php which was
    // designed for migrating existing databases, not bootstrapping new ones.
    $schema_sql = '/opt/hoaph-saas/provisioning/schema.sql';
    if (!is_file($schema_sql)) {
        throw new \RuntimeException('Provisioning schema is missing.');
    }
    $tenant_pdo = new PDO(
        sprintf(
            'mysql:host=%s;dbname=%s;charset=utf8mb4',
            $cfg['db_host'] ?? 'localhost',
            $db_name
        ),
        $cfg['db_user'],
        $cfg['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $users_ready = (bool) $tenant_pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
    // The import is complete when this tenant is marked so on the platform side, or when it
    // is a tenant that went live before that marker existed (config file + users table).
    $import_done = !empty($tenant['provision_import_done_at']) || ($users_ready && is_file($config_path));
    if (!$import_done) {
        if ($users_ready) {
            // A half-finished import from an earlier attempt. The dump has no DROP TABLE, so
            // it cannot be applied over existing tables: start again from an empty database.
            // Safe because this tenant never went live (no config file, not marked done) --
            // but refuse if anything looks like real data.
            foreach (['properties', 'owners', 'payments'] as $guard_table) {
                try {
                    if ((int) $tenant_pdo->query("SELECT COUNT(*) FROM {$guard_table}")->fetchColumn() > 0) {
                        throw new SaasProvisionPermanentException("Refusing to recreate {$db_name}: table {$guard_table} has rows.");
                    }
                } catch (SaasProvisionPermanentException $guard) {
                    throw $guard;
                } catch (\Throwable $missing) {
                    // table does not exist yet: nothing to protect
                }
            }
            unset($tenant_pdo);
            $root_pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $db_name));
            $root_pdo->exec(sprintf(
                'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                $db_name
            ));
            $root_pdo->exec(sprintf("GRANT ALL PRIVILEGES ON `%s`.* TO '%s'@'localhost'", $db_name, $db_user));
            $root_pdo->exec('FLUSH PRIVILEGES');
            $tenant_pdo = new PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'] ?? 'localhost', $db_name),
                $cfg['db_user'],
                $cfg['db_pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        }
        $sql = file_get_contents($schema_sql);
        if ($sql === false || $sql === '') {
            throw new SaasProvisionPermanentException('Provisioning schema is empty.');
        }
        $tenant_pdo->exec($sql);
        // PDO::exec on a multi-statement dump can hide an error after the first statement,
        // so check the result: the table count must equal the dump's CREATE TABLE count.
        $expected_tables = (int) preg_match_all('/^CREATE TABLE\b/m', $sql);
        $actual_tables   = (int) $tenant_pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
        )->fetchColumn();
        if ($expected_tables < 1 || $actual_tables !== $expected_tables) {
            throw new \RuntimeException("Schema import incomplete: expected {$expected_tables} tables, found {$actual_tables}.");
        }
        // Lean module set for this new database only. Existing tenants are
        // never updated here, because this block runs only when users did
        // not exist yet (first schema import).
        $lean_on = [
            'module_properties_enabled',
            'module_payments_enabled',
            'module_invoices_enabled',
            'module_announcements_enabled',
        ];
        $module_rows = $tenant_pdo->query(
            "SELECT setting_key FROM settings WHERE setting_key LIKE 'module\\_%\\_enabled'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $set_mod = $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE setting_key = ?"
        );
        foreach ($module_rows as $mod_key) {
            $set_mod->execute([in_array($mod_key, $lean_on, true) ? '1' : '0', $mod_key]);
        }
        // Identity placeholders exist only because the schema dump just ran.
        // This is the first import, not a re-run, so these writes are the
        // initial values. A later provision call does not enter this block.
        $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE setting_key = 'company_name'"
        )->execute([$tenant['hoa_name']]);
        $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE setting_key = 'website_title'"
        )->execute([$tenant['hoa_name']]);
        $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE setting_key = 'hoa_contact_email'"
        )->execute([$tenant['email']]);
        $seed_clear = [
            'hoa_address'       => 'Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas',
            'hoa_contact_phone' => '(043) 555-1234',
            'hoa_phone'         => '(043) 555-1234',
            'tin_id'            => '000-000-000-000',
            'logo'              => 'uploads/logo.png',
            'logo_url'          => 'https://demo.hoaph.site/uploads/logo.png',
        ];
        $clear_stmt = $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = '' WHERE setting_key = ? AND setting_value = ?"
        );
        foreach ($seed_clear as $seed_key => $seed_val) {
            $clear_stmt->execute([$seed_key, $seed_val]);
        }
        $seed_month = (string) $tenant_pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'hoa_billing_start_month'")->fetchColumn();
        $seed_year = (string) $tenant_pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'hoa_billing_start_year'")->fetchColumn();
        if ($seed_month === '1' && $seed_year === '2024') {
            $tenant_pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'hoa_billing_start_month'")->execute([(string) date('n')]);
            $tenant_pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'hoa_billing_start_year'")->execute([(string) date('Y')]);
        }
        saas_neutralize_tenant_seed($tenant_pdo);
        try {
            $tenant_pdo->exec(
                "CREATE TABLE IF NOT EXISTS integration_credentials (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    provider VARCHAR(50) NOT NULL,
                    key_name VARCHAR(100) NOT NULL,
                    environment VARCHAR(20) NOT NULL DEFAULT '',
                    value_encrypted TEXT DEFAULT NULL,
                    is_encrypted TINYINT(1) NOT NULL DEFAULT 1,
                    last4 VARCHAR(8) DEFAULT NULL,
                    updated_by INT DEFAULT NULL,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_provider_key_env (provider, key_name, environment),
                    KEY idx_ic_provider (provider)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (\Throwable $e) {
            error_log('[provision_tenant] integration_credentials create skipped: ' . $e->getMessage());
        }
    }

    if (!$import_done) {
        $saas_pdo->prepare('UPDATE saas_tenants SET provision_import_done_at = NOW() WHERE id = ?')->execute([$tenant_id]);
    }

    // ── Create superadmin user in tenant DB ──────────────────────────────
    // Use the SaaS registrant's details so they can log in immediately.
    // Username = email (most memorable), password = same as SaaS account.
    // A retry after a partial import must not insert a second owner.
    $name_parts = explode(' ', $tenant['full_name'], 2);
    $first_name = $name_parts[0] ?? '';
    $last_name  = $name_parts[1] ?? '';
    $existing_admin = $tenant_pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $existing_admin->execute([$tenant['email']]);
    if (!$existing_admin->fetch()) {
        $tenant_pdo->prepare(
            'INSERT INTO users (username, password, role, first_name, last_name, email, status, must_change_password)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenant['email'],
            $tenant['password_hash'],
            'superadmin',
            $first_name,
            $last_name,
            $tenant['email'],
            'active',
            0,
        ]);
    }

        // Re-runs must not change settings a tenant already has (billing start,
        // logo, name, caps). Insert the plan keys only when the row is absent.
        $insert_if_missing = $tenant_pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value)
             SELECT ?, ? FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM settings s WHERE s.setting_key = ?)"
        );
        $insert_if_missing->execute(['max_properties', '999999', 'max_properties']);
        $insert_if_missing->execute(['saas_plan', 'community', 'saas_plan']);

        // ── Seed Chart of Accounts (Apr 25, 2026) ────────────────────────────
        // New HOAs ship with a starter CoA so Accounting works on day 1.
        // Mirrors handle_seed_chart_of_accounts() in setup_wizard_ext.php.
        // INSERT IGNORE = idempotent if the schema dump ever pre-seeds CoA.
        // Failures are logged and swallowed so they never block provisioning.
        try {
            $coa_starter = [
                ['1000', 'Operating Cash on Hand',     'asset',     'debit',  10,  'Petty cash and undeposited collections.'],
                ['1100', 'Bank — Operating Account',   'asset',     'debit',  20,  'Primary HOA bank account.'],
                ['1200', 'Reserve Fund',               'asset',     'debit',  30,  'Funds set aside for capital projects (RA 9904).'],
                ['1300', 'Dues Receivable',            'asset',     'debit',  40,  'Outstanding monthly dues from homeowners.'],
                ['1400', 'Bond Receivable',            'asset',     'debit',  50,  'Construction bonds collected and refundable.'],
                ['1500', 'Prepaid Expenses',           'asset',     'debit',  60,  'Insurance, retainer fees, and similar prepayments.'],
                ['2000', 'Accounts Payable',           'liability', 'credit', 110, 'Outstanding vendor and contractor bills.'],
                ['2100', 'Construction Bond Liability','liability', 'credit', 120, 'Refundable construction bonds held in trust.'],
                ['2200', 'Withheld Taxes Payable',     'liability', 'credit', 130, 'BIR creditable withholding tax owed.'],
                ['2300', 'Tenant Deposits',            'liability', 'credit', 140, 'Refundable deposits from tenants/lessees.'],
                ['3000', 'Homeowners Equity',          'equity',    'credit', 210, 'Accumulated members equity.'],
                ['3100', 'Retained Surplus',           'equity',    'credit', 220, 'Cumulative surplus carried over from prior years.'],
                ['4000', 'Dues Revenue',               'revenue',   'credit', 310, 'Monthly homeowner dues collected.'],
                ['4100', 'Penalty Revenue',            'revenue',   'credit', 320, 'Late-payment penalties collected.'],
                ['4200', 'Membership Fee Revenue',     'revenue',   'credit', 330, 'One-time membership fees collected.'],
                ['4300', 'Facility Booking Revenue',   'revenue',   'credit', 340, 'Clubhouse / amenity booking fees.'],
                ['4400', 'Sticker / Permit Revenue',   'revenue',   'credit', 350, 'Vehicle stickers and construction permits.'],
                ['4900', 'Other Income',               'revenue',   'credit', 390, 'Bank interest and miscellaneous income.'],
                ['5000', 'Security Services Expense',  'expense',   'debit',  410, 'Guard contracts and security operations.'],
                ['5100', 'Maintenance & Repairs',      'expense',   'debit',  420, 'Facilities, roads, drainage and equipment upkeep.'],
                ['5200', 'Utilities Expense',          'expense',   'debit',  430, 'Electricity, water and internet for common areas.'],
                ['5300', 'Office & Administrative',    'expense',   'debit',  440, 'Supplies, printing, software subscriptions.'],
                ['5400', 'Professional Fees',          'expense',   'debit',  450, 'Legal, audit, and consultancy retainers.'],
                ['5500', 'Bank & Payment Charges',     'expense',   'debit',  460, 'Bank fees and online payment processing.'],
                ['5600', 'Beautification & Greenery',  'expense',   'debit',  470, 'Landscaping, planting, and common-area aesthetics.'],
            ];
            $coa_stmt = $tenant_pdo->prepare(
                "INSERT IGNORE INTO chart_of_accounts
                    (code, name, account_type, normal_balance, is_header, is_active,
                     is_system, opening_balance, description, sort_order)
                 VALUES (?, ?, ?, ?, 0, 1, 0, '0.00', ?, ?)"
            );
            foreach ($coa_starter as [$code, $name, $type, $balance, $sort, $desc]) {
                $coa_stmt->execute([$code, $name, $type, $balance, $desc, $sort]);
            }
        } catch (\Throwable $coa_e) {
            error_log('[provision_tenant] CoA seed failed for tenant ' . $tenant_id . ': ' . $coa_e->getMessage());
        }

        unset($tenant_pdo);

    // ── Write tenant-specific config file ─────────────────────────────────────
    saas_provision_mark_stage($saas_pdo, $tenant_id, 'config');
    if (!is_dir($config_dir) && !mkdir($config_dir, 0750, true) && !is_dir($config_dir)) {
        throw new \RuntimeException('Could not create the tenant config directory.');
    }
    $config_content = sprintf(
        "<?php\nreturn [\n    'db_host'    => 'localhost',\n    'db_name'    => '%s',\n"
        . "    'db_user'    => '%s',\n    'db_pass'    => '%s',\n    'db_charset' => 'utf8mb4',\n];\n",
        $db_name,
        $db_user,
        $db_pass
    );
    $current_config = is_file($config_path) ? file_get_contents($config_path) : false;
    if ($current_config !== $config_content) {
        // Atomic: write beside the target under a dot-name (so hoaph_*.php globs never see
        // it), then rename. A reader never sees a half-written file.
        $tmp = "{$config_dir}/.{$db_name}.tmp";
        if (file_put_contents($tmp, $config_content, LOCK_EX) === false || !chmod($tmp, 0640) || !rename($tmp, $config_path)) {
            @unlink($tmp);
            throw new \RuntimeException('Could not write the tenant config file.');
        }
    }

    // ── Create tenant uploads directory ───────────────────────────────────────
    // All wildcard tenant hosts are served from the shared tenant app codebase
    // at /var/www/hoaph-app. Only uploads are tenant-specific, stored at
    // /var/www/hoaph-data/{slug}/uploads/.
    $uploads_dir = '/var/www/hoaph-data/' . $tenant['slug'] . '/uploads';
    $subdirs = ['avatars', 'documents', 'violations', 'proofs', 'backups', 'construction_docs'];
    foreach (array_merge([''], $subdirs) as $sub) {
        $dir = $sub === '' ? $uploads_dir : $uploads_dir . '/' . $sub;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create ' . $dir);
        }
    }
    @chown($uploads_dir, 'www-data');
    @chgrp($uploads_dir, 'www-data');

    // ── Add the hostname to the certificate, then go live ─────────────────────
    // Deliberately last: a tenant that fails earlier (name clash, bad schema) must not use
    // up one of the ~100 names on the shared certificate or a Let's Encrypt order.
    saas_provision_mark_stage($saas_pdo, $tenant_id, 'certificate');
    ensure_tenant_certificate((string) $tenant['slug']);

    saas_provision_mark_stage($saas_pdo, $tenant_id, 'finishing');
    $instance_url = 'https://' . $tenant['slug'] . '.hoaph.site';
    $trial_days   = defined('SAAS_TRIAL_DAYS') ? (int) SAAS_TRIAL_DAYS : 14;
    $trial_ends   = date('Y-m-d H:i:s', strtotime('+' . $trial_days . ' days'));
    // COALESCE: a re-run must never extend a trial. The status guard: it must never revive a
    // tenant that was cancelled, suspended or deleted while it was being provisioned.
    $upd = $saas_pdo->prepare(
        "UPDATE saas_tenants
            SET db_name = ?, db_user = ?, instance_url = ?, status = 'active',
                trial_ends_at = COALESCE(trial_ends_at, ?)
          WHERE id = ? AND status = 'pending_provisioning'"
    );
    $upd->execute([$db_name, $db_user, $instance_url, $trial_ends, $tenant_id]);
    if ($upd->rowCount() !== 1) {
        throw new SaasProvisionAbortedException('Tenant changed state while it was being provisioned.');
    }

    // No auto-subscription. User must add a payment method via PayMongo
    // card validation before subscribing. Trial runs on tenant.trial_ends_at only.
}

// ─────────────────────────────────────────────────────────────────────────────
// Public handlers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * The mailbox an address really delivers to, used so one person cannot start several free
 * trials with aliases of the same inbox: lower-case, everything from the first "+" in the local
 * part dropped, split on the LAST "@", and dots ignored only at gmail.com / googlemail.com
 * (where they genuinely mean nothing). An empty local part after dropping the tag is kept as is.
 */
function saas_normalize_email(string $email): string
{
    $email = strtolower(trim($email));
    $at    = strrpos($email, '@');
    if ($at === false || $at === 0 || $at === strlen($email) - 1) {
        return $email;
    }
    $local  = substr($email, 0, $at);
    $domain = substr($email, $at + 1);

    $plus = strpos($local, '+');
    if ($plus !== false && $plus > 0) {
        $local = substr($local, 0, $plus);
    }
    if ($domain === 'googlemail.com') {
        $domain = 'gmail.com';
    }
    if ($domain === 'gmail.com') {
        $local = str_replace('.', '', $local);
    }
    return $local . '@' . $domain;
}

/**
 * The answer to a sign-up request. A brand-new account and an address that already has one
 * get exactly the same body, so the form cannot be used to find out who is registered. The
 * "mail could not be sent" variant exists only for a genuine SMTP failure on a new account.
 */
function saas_register_response(bool $mailed): array
{
    $conf = saas_mail_config();
    return [
        'status'           => 'success',
        'message'          => $mailed
            ? 'Almost there. Check your email to continue.'
            : 'We could not send the email. Use "Request a new link", or write to '
                . ($conf['reply_to'] !== '' ? $conf['reply_to'] : 'us') . '.',
        'mail_sent'        => $mailed,
        'sender'           => $conf['from_email'] !== '' ? $conf['from_name'] . ' <' . $conf['from_email'] . '>' : '',
        'expires_in_hours' => SAAS_VERIFY_TTL_HOURS,
    ];
}

/**
 * The sign-up THIS browser created and nobody has verified yet, if there is one: the account the registration
 * marker in the session points at (see saas_signup_session_matches), still unverified, its tenant still waiting
 * for verification. Only that browser can reach it, so it is safe to let it correct its own sign-up.
 *
 * @return array{id:int,tenant_id:int,slug:string}|null
 */
function saas_find_replaceable_signup(PDO $pdo): ?array
{
    $uid = (int) ($_SESSION['saas_signup_uid'] ?? 0);
    if ($uid <= 0 || !saas_signup_session_matches($uid)) {
        return null;
    }
    $st = $pdo->prepare(
        "SELECT u.id, u.tenant_id, t.slug
           FROM saas_users u
           JOIN saas_tenants t ON t.id = u.tenant_id
          WHERE u.id = ? AND u.is_email_verified = 0 AND u.is_platform_admin = 0 AND t.status = 'pending_verification'
          LIMIT 1"
    );
    $st->execute([$uid]);
    $row = $st->fetch();
    return $row ? ['id' => (int) $row['id'], 'tenant_id' => (int) $row['tenant_id'], 'slug' => (string) $row['slug']] : null;
}

/**
 * Apply a corrected sign-up (new email, name, HOA name, password) to the pending one: same user and tenant rows,
 * every earlier verification link retired, a fresh link sent to the NEW address. The address has already been
 * checked against existing accounts by the caller.
 *
 * @param array{id:int,tenant_id:int,slug:string} $pending
 * @return array<string,mixed>
 */
function saas_replace_pending_signup(
    PDO $pdo,
    array $pending,
    string $hoa_name,
    string $full_name,
    string $email,
    string $norm,
    string $password_hash,
    ?string $consent_ip,
    string $consent_ua
): array {
    // Keep the slug unless the HOA name changed to something that would give a different one.
    $base = generate_slug($hoa_name);
    $slug = $pending['slug'];
    if ($slug !== $base && !preg_match('/^' . preg_quote($base, '/') . '-\d+$/', $slug)) {
        $slug = ensure_unique_slug($pdo, $base);
    }

    $token      = bin2hex(random_bytes(32));
    $expires_ts = time() + SAAS_VERIFY_TTL_HOURS * 3600;
    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE saas_tenants SET hoa_name = ?, slug = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$hoa_name, $slug, $pending['tenant_id']]);
        $pdo->prepare(
            'UPDATE saas_users
                SET full_name = ?, email = ?, email_normalized = ?, password_hash = ?,
                    terms_accepted_at = NOW(), terms_version = ?, privacy_accepted_at = NOW(), privacy_version = ?,
                    consent_ip = ?, consent_user_agent = ?, updated_at = NOW()
              WHERE id = ?'
        )->execute([
            $full_name, $email, $norm, $password_hash,
            SAAS_TERMS_VERSION, SAAS_PRIVACY_VERSION, $consent_ip, $consent_ua, $pending['id'],
        ]);
        $pdo->prepare('UPDATE saas_email_verifications SET is_used = 1 WHERE user_id = ? AND is_used = 0')
            ->execute([$pending['id']]);
        $pdo->prepare('INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([$pending['id'], hash('sha256', $token), date('Y-m-d H:i:s', $expires_ts)]);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SaaS register (replace pending) failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Registration failed. Please try again.'];
    }

    // The link opened in this browser may still sign in the (corrected) account.
    $_SESSION['saas_signup_at'] = time();
    $mailed = send_verification_email($email, $full_name, $token, $hoa_name, $expires_ts);
    return saas_register_response($mailed);
}

/**
 * The existing account, if any, that a new sign-up for this address would duplicate: the same
 * address, or another address for the same mailbox (alias, case, Gmail dots). Platform admins
 * are matched by their exact address only. Exact matches win, then verified accounts, then the
 * oldest.
 *
 * @return array<string,mixed>|null
 */
function saas_find_existing_account(PDO $pdo, string $email, string $norm): ?array
{
    $st = $pdo->prepare(
        'SELECT u.id, u.tenant_id, u.full_name, u.email, u.is_email_verified, u.is_platform_admin,
                t.hoa_name, t.status AS tenant_status
           FROM saas_users u
           LEFT JOIN saas_tenants t ON t.id = u.tenant_id
          WHERE u.email = ? OR (u.is_platform_admin = 0 AND u.email_normalized = ?)
          ORDER BY (u.email = ?) DESC, u.is_email_verified DESC, u.id ASC
          LIMIT 1'
    );
    $st->execute([$email, $norm, $email]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * A sign-up for a mailbox that already has an account. Nothing is created or changed. The
 * address that already owns the account is emailed, never the one typed into the form, and the
 * mail is throttled (1 per 15 minutes, 3 per day per mailbox) so the form cannot be used to
 * flood an inbox. A verified account is told it already exists; one that never verified gets
 * a fresh verification link for the SAME account (its password and name are not overwritten).
 * Platform admin accounts are never mailed.
 *
 * @param array<string,mixed> $existing
 */
function saas_handle_duplicate_signup(PDO $pdo, array $existing, string $norm): void
{
    if (!saas_send_duplicate_signup_mail($pdo, $existing, $norm)) {
        // Nothing was sent (throttled, or a platform admin). A new account spends 1-2 seconds
        // on SMTP; answering instantly here would tell a patient observer which one it was.
        saas_register_pad_delay();
    }
}

/** Sleep a random 1.2-2.2 s, about what a sign-up that sends its email takes. */
function saas_register_pad_delay(): void
{
    if (getenv('HOAPH_NO_REGISTER_DELAY') === '1') {
        return;
    }
    usleep(random_int(1200000, 2200000));
}

/**
 * @param array<string,mixed> $existing
 * @return bool true if an email was handed to the mailer
 */
function saas_send_duplicate_signup_mail(PDO $pdo, array $existing, string $norm): bool
{
    if ((int) $existing['is_platform_admin'] === 1) {
        return false;
    }
    if (saas_rate_limit_hit($pdo, 'dup_signup_15m', $norm, 1, 900) > 0) {
        return false;
    }
    if (saas_rate_limit_hit($pdo, 'dup_signup_day', $norm, 3, 86400) > 0) {
        return false;
    }

    $to   = (string) $existing['email'];
    $name = (string) $existing['full_name'];

    if ((int) $existing['is_email_verified'] === 0) {
        saas_issue_verification($pdo, (int) $existing['id'], $to, $name, (string) ($existing['hoa_name'] ?? ''));
        return true;
    }

    $conf = saas_mail_config();
    saas_send_mail(
        $to,
        $name,
        saas_mail_tpl_duplicate_signup($name, $conf['app_url'] . '/#login', $conf['app_url'] . '/#forgot-password', $conf),
        ['conf' => $conf]
    );
    return true;
}

/**
 * The provisioning schema is a dump of the demo HOA, so a brand-new tenant database starts with the
 * demo's own settings and catalog. This removes the ones that would be wrong, misleading or harmful
 * to keep, ONLY where the value is still exactly the demo value (so a re-run, or anything an officer
 * has since typed, is never touched). Runs once, at the first schema import.
 *
 *  - SMTP: smtp.example.com / greenfieldhoa@example.com / demo_placeholder made the tenant look as if
 *    it had its own mail server, so the platform mailbox was never used as the fallback and officer
 *    password resets, OTPs and invitations silently failed.
 *  - Dues: the demo's 8.00 per sqm (and 32.00 membership fee) would bill real homeowners at the demo's
 *    rates, and made "set your monthly dues" look done on day one. They start at 0 until the officer
 *    sets them (the wizard's step 2, or the catalog).
 *  - Invoice numbering started at 133 (the demo's counter); it now starts at 1.
 *  - max_properties 1500 contradicted "no limit on properties"; setup_wizard_completed = 1 and a Terms
 *    version were claims about a wizard nobody had run; the "test" catalog product was a stray demo row.
 */
function saas_neutralize_tenant_seed(PDO $t): void
{
    $blank_if = $t->prepare("UPDATE settings SET setting_value = '' WHERE setting_key = ? AND setting_value = ?");
    foreach ([
        ['smtp_host', 'smtp.example.com'],
        ['smtp_user', 'greenfieldhoa@example.com'],
        ['smtp_pass', 'demo_placeholder'],
        ['terms_version', '2026.04'],
        ['pesos_per_sqm', '8.00'],
        ['membership_fee_per_sqm', '32.00'],
    ] as [$key, $demo]) {
        $blank_if->execute([$key, $demo]);
    }
    $set_if = $t->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ? AND setting_value = ?');
    foreach ([
        ['setup_wizard_completed', '1', '0'],
        ['invoice_counter', '132', '0'],
        ['max_properties', '1500', '999999'],
    ] as [$key, $demo, $new]) {
        $set_if->execute([$new, $key, $demo]);
    }
    try {
        $t->exec("UPDATE products_services SET unit_amount = 0.00 WHERE code = 'MONTHLY_DUES' AND unit_amount = 8.00");
        $t->exec("UPDATE products_services SET unit_amount = 0.00 WHERE code = 'MEMBERSHIP_FEE' AND unit_amount = 32.00");
        $t->exec("DELETE FROM products_services WHERE code = 'test' AND name = 'test'");
    } catch (\Throwable $e) {
        error_log('[provision_tenant] catalog seed cleanup skipped: ' . $e->getMessage());
    }
}

/**
 * Register a new HOA organization + admin user.
 *
 * @param PDO   $pdo
 * @param array $data { hoa_name: string, full_name: string, email: string, password: string }
 * @return array{ status: string, message: string }
 */
function handle_saas_register(PDO $pdo, array $data): array
{
    $hoa_name  = trim($data['hoa_name']  ?? '');
    $full_name = trim($data['full_name'] ?? '');
    $email     = strtolower(trim($data['email']    ?? ''));
    $password  = $data['password'] ?? '';

    if ($hoa_name === '' || $full_name === '' || $email === '' || $password === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'All fields are required.'];
    }
    if (strlen($hoa_name) > 200 || strlen($full_name) > 200) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Name too long (max 200 characters).'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid email address.'];
    }
    if (strlen($password) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Password must be at least 8 characters.'];
    }

    // Consent is required and checked BEFORE anything looks at the database, so the answer
    // is the same whether or not the email is already registered (no account enumeration).
    $accept_terms   = filter_var($data['accept_terms'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $accept_privacy = filter_var($data['accept_privacy'] ?? false, FILTER_VALIDATE_BOOLEAN);
    // A browser still running the old cached page sends no consent keys and shows no
    // checkbox; tell it to reload instead of leaving the user stuck.
    $reload_hint = array_key_exists('accept_terms', $data) ? '' : ' Please reload this page and try again.';
    if (!$accept_terms) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'field'   => 'accept_terms',
            'message' => 'Please agree to the Terms of Service to create your account.' . $reload_hint,
        ];
    }
    if (!$accept_privacy) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'field'   => 'accept_privacy',
            'message' => 'Please confirm you have read the Data Privacy Notice.' . $reload_hint,
        ];
    }
    // Evidence of where the agreement came from (the wizard records the same at step 10).
    $consent_ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;
    $consent_ua = mb_substr(
        preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) ?? '',
        0,
        255,
        'UTF-8'
    );

    // Per-network cap on sign-ups. Applied to every request that got this far, identically,
    // so it tells an attacker nothing about which addresses are registered.
    $wait = saas_rate_limit_hit($pdo, 'register_ip', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 20, 3600);
    if ($wait > 0) {
        return saas_rate_limited($wait, 'Too many sign-ups from this network. Please try again in ' . saas_wait_text($wait) . '.');
    }

    // Always pay for the password hash, so an address that already has an account costs the
    // server the same CPU time as a new one.
    $password_hash = password_hash($password, PASSWORD_BCRYPT);
    $norm          = saas_normalize_email($email);

    // One sign-up per mailbox at a time: without this, two simultaneous requests for the same
    // address could both pass the "already registered?" check and create two trials.
    $lock = 'hoaph_reg_' . substr(sha1($norm), 0, 40);
    $got  = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $got->execute([$lock]);
    if ((int) $got->fetchColumn() !== 1) {
        http_response_code(503);
        return ['status' => 'error', 'message' => 'We are busy right now. Please try again in a moment.'];
    }
    try {
        return saas_register_account($pdo, $hoa_name, $full_name, $email, $norm, $password_hash, $consent_ip, $consent_ua);
    } finally {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        } catch (\Throwable $e) {
            // the lock goes away with the connection anyway
        }
    }
}

/**
 * Create the account, or quietly treat the request as a duplicate. Runs under the per-mailbox lock
 * taken by handle_saas_register.
 *
 * @return array<string,mixed> the same body for a new account and for a duplicate
 */
function saas_register_account(
    PDO $pdo,
    string $hoa_name,
    string $full_name,
    string $email,
    string $norm,
    string $password_hash,
    ?string $consent_ip,
    string $consent_ua
): array {
    // "Wrong email? Change it": the same browser that created a sign-up still waiting for verification is
    // correcting it, so that sign-up is updated in place rather than a second tenant being created. The
    // address is still checked against every OTHER account first, with the same neutral answer as ever.
    $pending  = saas_find_replaceable_signup($pdo);
    $existing = saas_find_existing_account($pdo, $email, $norm);
    if ($existing !== null && ($pending === null || (int) $existing['id'] !== $pending['id'])) {
        saas_handle_duplicate_signup($pdo, $existing, $norm);
        return saas_register_response(true);
    }
    if ($pending !== null) {
        return saas_replace_pending_signup($pdo, $pending, $hoa_name, $full_name, $email, $norm, $password_hash, $consent_ip, $consent_ua);
    }

    $slug       = ensure_unique_slug($pdo, generate_slug($hoa_name));
    $token      = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $token);          // store hash, send raw token in email
    $expires_ts = time() + SAAS_VERIFY_TTL_HOURS * 3600;
    $expires_at = date('Y-m-d H:i:s', $expires_ts);

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$hoa_name, $slug, 'trial', 'pending_verification']);
        $tenant_id = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'INSERT INTO saas_users
                 (tenant_id, full_name, email, email_normalized, password_hash, role,
                  terms_accepted_at, terms_version, privacy_accepted_at, privacy_version,
                  consent_ip, consent_user_agent)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, NOW(), ?, ?, ?)'
        );
        $stmt->execute([
            $tenant_id, $full_name, $email, $norm, $password_hash, 'owner',
            SAAS_TERMS_VERSION, SAAS_PRIVACY_VERSION, $consent_ip, $consent_ua,
        ]);
        $user_id = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$user_id, $token_hash, $expires_at]);

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS register failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Registration failed. Please try again.'];
    }

    // Remember, in THIS browser's session only, which account was just created. The
    // verification link opened here may then sign it in (see saas_signup_session_matches).
    $_SESSION['saas_signup_uid'] = $user_id;
    $_SESSION['saas_signup_at']  = time();

    // Account is created even if SMTP fails; tell the user the truth so they
    // can use Resend instead of waiting for an email that will never arrive.
    $mailed = send_verification_email($email, $full_name, $token, $hoa_name, $expires_ts);

    return saas_register_response($mailed);
}

/**
 * Authenticate an existing SaaS user and start a session.
 *
 * @param PDO   $pdo
 * @param array $data { email: string, password: string }
 * @return array{ status: string, message?: string, user?: array, csrf_token?: string }
 */
function handle_saas_login(PDO $pdo, array $data): array
{
    $email    = strtolower(trim($data['email']    ?? ''));
    $password = $data['password'] ?? '';

    if ($email === '' || $password === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Email and password are required.'];
    }

    // Rate limiting: max 20 attempts per IP in 15 min, max 10 per email in 15 min
    // The window is computed by MySQL, the same clock that stamps attempted_at (NOW()). It used
    // to be built in PHP (Asia/Manila) and compared with a UTC column, 8 hours in the future, so
    // no attempt ever counted and the limit never fired.
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_login_attempts
          WHERE ip_address = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
    );
    $stmt->execute([$ip]);
    if ((int) $stmt->fetchColumn() >= 20) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Please try again later.'];
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_login_attempts
          WHERE email = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
    );
    $stmt->execute([$email]);
    if ((int) $stmt->fetchColumn() >= 10) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Please try again later.'];
    }

    // Record attempt before checking credentials
    $pdo->prepare('INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES (?, ?, NOW())')
        ->execute([$ip, $email]);

    $stmt = $pdo->prepare(
        'SELECT u.id, u.tenant_id, u.full_name, u.email, u.password_hash, u.role,
                u.is_email_verified, u.last_login_at,
                t.status       AS tenant_status,
                t.instance_url,
                t.hoa_name,
                t.plan,
                t.created_at   AS tenant_created_at
         FROM saas_users u
         JOIN saas_tenants t ON t.id = u.tenant_id
         WHERE u.email = ? LIMIT 1'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Constant-time: always run password_verify to prevent timing attacks
    $dummy = '$2y$10$abcdefghijklmnopqrstuuTGi1C5BqAMxIb4ZaQ1FX7m8.1pFLCg2';
    $valid = $user !== false && password_verify($password, $user['password_hash']);
    if ($user === false) {
        password_verify($password, $dummy);
    }

    if (!$valid) {
        http_response_code(401);
        return ['status' => 'error', 'message' => 'Invalid email or password.'];
    }
    if (!(bool) $user['is_email_verified']) {
        http_response_code(403);
        return [
            'status'  => 'error',
            'message' => 'Please verify your email before logging in.',
            'code'    => 'email_not_verified',
        ];
    }
    if (in_array($user['tenant_status'], ['suspended', 'cancelled'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'This account is not active. Contact support.'];
    }

    // No earlier last_login_at means this is the very first sign-in: the dashboard then
    // says "Welcome", not "Welcome back".
    $csrf = saas_begin_session((int) $user['id'], (int) $user['tenant_id'], $user['last_login_at'] === null);

    $pdo->prepare('UPDATE saas_users SET last_login_at = NOW() WHERE id = ?')
        ->execute([$user['id']]);

    // Optional "Remember me" — issue a long-lived rotating cookie token.
    // Requires the user to have explicitly accepted cookies (consent flag in payload)
    // AND opted in via the remember checkbox.
    $remember = !empty($data['remember']) && !empty($data['cookie_consent']);
    if ($remember) {
        saas_issue_remember_token($pdo, (int) $user['id']);
    }

    return [
        'status'     => 'success',
        'user'       => [
            'id'            => (int) $user['id'],
            'full_name'     => $user['full_name'],
            'email'         => $user['email'],
            'role'          => $user['role'],
            'hoa_name'      => $user['hoa_name'],
            'tenant_status' => $user['tenant_status'],
            'instance_url'  => $user['instance_url'],
            'plan'          => $user['plan'],
            'created_at'    => $user['tenant_created_at'],
        ],
        'csrf_token' => $csrf,
    ];
}

/**
 * Consume a one-time email verification token, queue the HOA for provisioning and, if the
 * link is opened in the browser that registered the account, sign the user in.
 *
 * Provisioning itself (database, schema, certificate, config) runs in a background worker, so
 * this answers in well under a second. The dashboard polls get_provision_status until the HOA
 * is ready.
 *
 * Sign-in rule: only the browser session that created the account (saas_signup_session_matches)
 * is signed in. Anywhere else the email is verified and the user logs in normally.
 *
 * @param PDO   $pdo
 * @param array $data { token: string }  (also accepts $_GET['token'])
 * @return array{ status: string, message: string, code?: string, session?: bool, user?: array, csrf_token?: string }
 */
function handle_saas_verify_email(PDO $pdo, array $data): array
{
    $token = trim($data['token'] ?? '');

    if ($token === '' || strlen($token) > 128) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid verification token.'];
    }

    $token_hash = hash('sha256', $token);

    $stmt = $pdo->prepare(
        'SELECT v.id, v.user_id, v.expires_at, v.is_used,
                u.tenant_id, u.is_email_verified, u.last_login_at, u.full_name, u.email, u.role,
                t.status AS tenant_status
           FROM saas_email_verifications v
           JOIN saas_users u ON u.id = v.user_id
           LEFT JOIN saas_tenants t ON t.id = u.tenant_id
          WHERE v.token_hash = ? LIMIT 1'
    );
    $stmt->execute([$token_hash]);
    $row = $stmt->fetch();

    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Verification link not found.'];
    }

    $user_id   = (int) $row['user_id'];
    $tenant_id = (int) $row['tenant_id'];
    $bound     = saas_signup_session_matches($user_id);
    $expired   = new \DateTime() > new \DateTime($row['expires_at']);
    $blocked   = in_array((string) $row['tenant_status'], ['suspended', 'cancelled'], true);

    if ((bool) $row['is_used']) {
        // The email is already verified and the link is clicked again in the browser that
        // registered the account (a mail scanner may have opened it first): sign in rather
        // than leave a dead end.
        if ((bool) $row['is_email_verified'] && $bound && !$expired && !$blocked) {
            return saas_verified_signin($pdo, $row, 'Your email was already verified.');
        }
        http_response_code(409);
        if ((bool) $row['is_email_verified']) {
            return [
                'status'  => 'error',
                'code'    => 'already_verified',
                'message' => 'This link has already been used. Your email is verified: log in to continue.',
            ];
        }
        return [
            'status'  => 'error',
            'code'    => 'link_replaced',
            'message' => 'A newer link was sent to you. Use the latest email, or request a new link.',
        ];
    }
    if ($expired) {
        http_response_code(410);
        return [
            'status'  => 'error',
            'message' => 'Verification link has expired. Please request a new one.',
            'code'    => 'token_expired',
        ];
    }

    try {
        $pdo->beginTransaction();
        // Single use, atomically: of two concurrent requests carrying the same token
        // (a double click, a link scanner) only one can flip is_used from 0 to 1.
        $used = $pdo->prepare('UPDATE saas_email_verifications SET is_used = 1 WHERE id = ? AND is_used = 0');
        $used->execute([$row['id']]);
        if ($used->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            return ['status' => 'error', 'code' => 'already_verified', 'message' => 'This link has already been used. Your email is verified: log in to continue.'];
        }
        $pdo->prepare('UPDATE saas_users SET is_email_verified = 1, email_verified_at = NOW() WHERE id = ?')
            ->execute([$user_id]);
        // Only a tenant still waiting for verification moves on. A suspended, cancelled or
        // already-live tenant must not be re-provisioned by a leftover link.
        $queue = $pdo->prepare(
            "UPDATE saas_tenants
                SET status = 'pending_provisioning', provision_attempts = 0, provision_stage = 'queued',
                    provision_next_attempt_at = NULL, provision_last_error = NULL
              WHERE id = ? AND status = 'pending_verification'"
        );
        $queue->execute([$tenant_id]);
        $queued = $queue->rowCount() === 1;
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SaaS verify_email DB error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Verification failed. Please try again.'];
    }

    $st = $pdo->prepare('SELECT status FROM saas_tenants WHERE id = ?');
    $st->execute([$tenant_id]);
    $tenant_status = (string) $st->fetchColumn();

    $message = $tenant_status === 'active'
        ? 'Email verified! Your HOA instance is ready.'
        : ($tenant_status === 'pending_provisioning'
            ? 'Email verified! We are setting up your HOA system. This usually takes a minute or two.'
            : 'Email verified. Your account is not active right now; please contact support.');
    $code = $tenant_status === 'active' ? 'active' : ($tenant_status === 'pending_provisioning' ? 'provisioning' : 'verified');

    // Sign in BEFORE handing off to the worker: the hand-off closes the session to release its
    // file lock, so anything written to the session afterwards would be lost.
    $response = ['status' => 'success', 'message' => $message, 'code' => $code, 'session' => false];
    if ($bound && !$blocked) {
        $response = saas_verified_signin($pdo, $row, $message, $code);
    }

    // Hand the work to the background worker and return at once. If the hand-off is
    // lost for any reason, the minute timer provisions the tenant anyway.
    if ($queued) {
        saas_provision_kick($tenant_id);
    }

    return $response;
}

/**
 * Sign a just-verified user in and build the same user payload login returns.
 *
 * @param array<string,mixed> $row Verification row (needs user_id, tenant_id, last_login_at, full_name, email, role)
 * @return array<string,mixed>
 */
function saas_verified_signin(PDO $pdo, array $row, string $message, ?string $code = null): array
{
    $user_id   = (int) $row['user_id'];
    $tenant_id = (int) $row['tenant_id'];

    $t = $pdo->prepare('SELECT status, hoa_name, plan, instance_url, created_at FROM saas_tenants WHERE id = ? LIMIT 1');
    $t->execute([$tenant_id]);
    $tenant = $t->fetch() ?: [];
    $status = (string) ($tenant['status'] ?? '');

    $csrf = saas_begin_session($user_id, $tenant_id, $row['last_login_at'] === null);
    $pdo->prepare('UPDATE saas_users SET last_login_at = NOW() WHERE id = ?')->execute([$user_id]);

    return [
        'status'     => 'success',
        'message'    => $message,
        'code'       => $code ?? ($status === 'active' ? 'active' : ($status === 'pending_provisioning' ? 'provisioning' : 'verified')),
        'session'    => true,
        'user'       => [
            'id'            => $user_id,
            'full_name'     => $row['full_name'],
            'email'         => $row['email'],
            'role'          => $row['role'],
            'hoa_name'      => $tenant['hoa_name'] ?? '',
            'tenant_status' => $status,
            'instance_url'  => $tenant['instance_url'] ?? null,
            'plan'          => $tenant['plan'] ?? 'trial',
            'created_at'    => $tenant['created_at'] ?? null,
        ],
        'csrf_token' => $csrf,
    ];
}

/**
 * Resend a verification email to an unverified address.
 *
 * Answers the same for unknown, verified and unverified addresses, so it cannot be used to
 * find out which emails are registered. Abuse limits run BEFORE the lookup, identically
 * for every address: 1 per minute per address, 5 a day per address and network, 10 an
 * hour per network. The daily cap is keyed on address AND network so a stranger cannot
 * lock a victim out of their own verification link.
 *
 * @param PDO   $pdo
 * @param array $data { email: string }
 * @return array{ status: string, message: string, retry_after?: int, code?: string }
 */
function handle_saas_resend_verification(PDO $pdo, array $data): array
{
    $email = strtolower(trim($data['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid email address.'];
    }

    $ip   = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $wait = saas_rate_limit_hit($pdo, 'resend_ip', $ip, 10, 3600)
        ?: saas_rate_limit_hit($pdo, 'resend_email', $email, 1, SAAS_RESEND_COOLDOWN_SECONDS)
        ?: saas_rate_limit_hit($pdo, 'resend_email_day', $email . '|' . $ip, 5, 86400);
    if ($wait > 0) {
        return saas_rate_limited($wait);
    }

    $stmt = $pdo->prepare(
        'SELECT u.id, u.full_name, u.is_email_verified, t.hoa_name
           FROM saas_users u LEFT JOIN saas_tenants t ON t.id = u.tenant_id
          WHERE u.email = ? LIMIT 1'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Prevent user enumeration: always the same answer.
    $generic = [
        'status'      => 'success',
        'message'     => 'If an unverified account exists for that email, a new link has been sent.',
        'retry_after' => SAAS_RESEND_COOLDOWN_SECONDS,
    ];
    if (!$user || (bool) $user['is_email_verified']) {
        return $generic;
    }

    if (!saas_issue_verification($pdo, (int) $user['id'], $email, (string) $user['full_name'], (string) ($user['hoa_name'] ?? ''))) {
        error_log('SaaS resend: the verification email could not be sent to ' . saas_mail_mask_email($email));
    }

    return $generic;
}

/**
 * Destroy the current SaaS session.
 *
 * @return array{ status: string }
 */
function handle_saas_logout(): array
{
    // Clear remember-me token first (needs DB + current cookie)
    if (function_exists('get_saas_db_connection')) {
        try { saas_clear_remember_cookie(get_saas_db_connection()); } catch (\Throwable $e) {}
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(
            session_name(), '', time() - 42000,
            $p['path'], $p['domain'], $p['secure'], $p['httponly']
        );
    }
    session_destroy();
    return ['status' => 'success'];
}

// ─────────────────────────────────────────────────────────────────────────────
// Remember-me persistent login (selector + validator pattern)
// ─────────────────────────────────────────────────────────────────────────────

const SAAS_REMEMBER_COOKIE   = 'hoaph_saas_remember';
const SAAS_REMEMBER_LIFETIME = 60 * 60 * 24 * 30; // 30 days

/**
 * Issue a new remember-me cookie for the given user.
 * Cookie format: "<selector>:<validator>" where selector is a public lookup key
 * and validator is hashed before storage (so DB compromise can't replay cookies).
 */
function saas_issue_remember_token(PDO $pdo, int $user_id): void
{
    $selector  = bin2hex(random_bytes(12));        // 24 hex chars, fits CHAR(24)
    $validator = bin2hex(random_bytes(32));        // 64 hex chars
    $hash      = hash('sha256', $validator);
    $expires   = date('Y-m-d H:i:s', time() + SAAS_REMEMBER_LIFETIME);
    $ua        = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $ip        = substr((string) ($_SERVER['REMOTE_ADDR']    ?? ''), 0, 45);

    $stmt = $pdo->prepare(
        'INSERT INTO saas_remember_tokens
            (user_id, selector, validator_hash, user_agent, ip_address, expires_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$user_id, $selector, $hash, $ua, $ip, $expires]);

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    setcookie(SAAS_REMEMBER_COOKIE, $selector . ':' . $validator, [
        'expires'  => time() + SAAS_REMEMBER_LIFETIME,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * If the request carries a valid remember cookie, restore the session.
 * Rotates the validator on every successful use to mitigate replay.
 * Called from api.php BEFORE the auth guard for protected actions.
 */
function saas_try_remember_login(PDO $pdo): void
{
    if (!empty($_SESSION['saas_user_id'])) return;
    $raw = $_COOKIE[SAAS_REMEMBER_COOKIE] ?? '';
    if ($raw === '' || strpos($raw, ':') === false) return;

    [$selector, $validator] = explode(':', $raw, 2);
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        return;
    }

    $stmt = $pdo->prepare(
        'SELECT t.id, t.user_id, t.validator_hash, t.expires_at,
                u.tenant_id
         FROM saas_remember_tokens t
         JOIN saas_users u ON u.id = t.user_id
         WHERE t.selector = ? LIMIT 1'
    );
    $stmt->execute([$selector]);
    $row = $stmt->fetch();
    if (!$row) return;

    if (strtotime($row['expires_at']) < time()) {
        $pdo->prepare('DELETE FROM saas_remember_tokens WHERE id = ?')->execute([$row['id']]);
        saas_clear_remember_cookie_only();
        return;
    }

    if (!hash_equals($row['validator_hash'], hash('sha256', $validator))) {
        // Possible theft — invalidate the entire family by user.
        $pdo->prepare('DELETE FROM saas_remember_tokens WHERE user_id = ?')->execute([$row['user_id']]);
        saas_clear_remember_cookie_only();
        return;
    }

    // Authenticate
    session_regenerate_id(true);
    $_SESSION['saas_user_id']   = (int) $row['user_id'];
    $_SESSION['saas_tenant_id'] = (int) $row['tenant_id'];
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    // Rotate validator
    $newValidator = bin2hex(random_bytes(32));
    $newHash      = hash('sha256', $newValidator);
    $pdo->prepare('UPDATE saas_remember_tokens SET validator_hash = ?, last_used_at = NOW() WHERE id = ?')
        ->execute([$newHash, $row['id']]);

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie(SAAS_REMEMBER_COOKIE, $selector . ':' . $newValidator, [
        'expires'  => time() + SAAS_REMEMBER_LIFETIME,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Delete remember row referenced by the current cookie, then clear the cookie. */
function saas_clear_remember_cookie(PDO $pdo): void
{
    $raw = $_COOKIE[SAAS_REMEMBER_COOKIE] ?? '';
    if ($raw !== '' && strpos($raw, ':') !== false) {
        [$selector] = explode(':', $raw, 2);
        if (preg_match('/^[a-f0-9]{24}$/', $selector)) {
            $pdo->prepare('DELETE FROM saas_remember_tokens WHERE selector = ?')->execute([$selector]);
        }
    }
    saas_clear_remember_cookie_only();
}

function saas_clear_remember_cookie_only(): void
{
    setcookie(SAAS_REMEMBER_COOKIE, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'domain'   => '',
        'secure'   => false,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE[SAAS_REMEMBER_COOKIE]);
}

// ─────────────────────────────────────────────────────────────────────────────
// Password reset
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Send a password-reset email. Returns generic success to prevent user enumeration.
 *
 * @param PDO   $pdo
 * @param array $data { email: string }
 * @return array{ status: string, message: string }
 */
function handle_saas_forgot_password(PDO $pdo, array $data): array
{
    $email = strtolower(trim($data['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please enter a valid email address.'];
    }

    $generic = [
        'status'  => 'success',
        'message' => 'If an account exists for that email, a password reset link has been sent.',
    ];

    $stmt = $pdo->prepare('SELECT id, full_name, is_email_verified FROM saas_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Prevent enumeration — return same message whether user exists or not
    if (!$user || !(bool) $user['is_email_verified']) {
        return $generic;
    }

    // 2-minute cooldown per user to prevent email flooding
    $stmt = $pdo->prepare(
        'SELECT created_at FROM saas_password_resets WHERE user_id = ? ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute([$user['id']]);
    $last_sent = $stmt->fetchColumn();
    if ($last_sent && (time() - strtotime($last_sent)) < 120) {
        return $generic;
    }

    // Expire all previous tokens for this user
    $pdo->prepare('UPDATE saas_password_resets SET is_used = 1 WHERE user_id = ? AND is_used = 0')
        ->execute([$user['id']]);

    // Generate and store new token (store hash, email raw)
    $token      = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $token);
    $expires_ts = time() + SAAS_RESET_TTL_MINUTES * 60;
    $expires_at = date('Y-m-d H:i:s', $expires_ts);

    $pdo->prepare('INSERT INTO saas_password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$user['id'], $token_hash, $expires_at]);

    send_password_reset_email($email, $user['full_name'], $token, $expires_ts);

    return $generic;
}

/**
 * Validate a password reset token (for the frontend form to check before showing the form).
 *
 * @param PDO   $pdo
 * @param array $data { token: string }
 * @return array{ status: string, message?: string }
 */
function handle_saas_validate_reset_token(PDO $pdo, array $data): array
{
    $token = trim($data['token'] ?? '');

    if ($token === '' || strlen($token) > 128) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid reset link.'];
    }

    $token_hash = hash('sha256', $token);

    $stmt = $pdo->prepare(
        'SELECT id, expires_at, is_used FROM saas_password_resets WHERE token_hash = ? LIMIT 1'
    );
    $stmt->execute([$token_hash]);
    $row = $stmt->fetch();

    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invalid or expired reset link.'];
    }
    if ((bool) $row['is_used']) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This reset link has already been used.'];
    }
    if (new \DateTime() > new \DateTime($row['expires_at'])) {
        http_response_code(410);
        return ['status' => 'error', 'message' => 'This reset link has expired. Please request a new one.', 'code' => 'token_expired'];
    }

    return ['status' => 'success', 'message' => 'Token is valid.'];
}

/**
 * Reset the user's password using a valid token.
 *
 * @param PDO   $pdo
 * @param array $data { token: string, password: string, confirm_password: string }
 * @return array{ status: string, message: string }
 */
function handle_saas_reset_password(PDO $pdo, array $data): array
{
    $token            = trim($data['token'] ?? '');
    $password         = $data['password'] ?? '';
    $confirm_password = $data['confirm_password'] ?? '';

    if ($token === '' || strlen($token) > 128) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid reset link.'];
    }
    if (strlen($password) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Password must be at least 8 characters.'];
    }
    if ($password !== $confirm_password) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Passwords do not match.'];
    }

    $token_hash = hash('sha256', $token);

    $stmt = $pdo->prepare(
        'SELECT r.id, r.user_id, r.expires_at, r.is_used, u.email, u.full_name
         FROM saas_password_resets r
         JOIN saas_users u ON u.id = r.user_id
         WHERE r.token_hash = ? LIMIT 1'
    );
    $stmt->execute([$token_hash]);
    $row = $stmt->fetch();

    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invalid or expired reset link.'];
    }
    if ((bool) $row['is_used']) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This reset link has already been used.'];
    }
    if (new \DateTime() > new \DateTime($row['expires_at'])) {
        http_response_code(410);
        return ['status' => 'error', 'message' => 'This reset link has expired. Please request a new one.'];
    }

    $password_hash = password_hash($password, PASSWORD_BCRYPT);

    try {
        $pdo->beginTransaction();

        // Mark token as used
        $pdo->prepare('UPDATE saas_password_resets SET is_used = 1 WHERE id = ?')
            ->execute([$row['id']]);

        // Update password
        $pdo->prepare('UPDATE saas_users SET password_hash = ? WHERE id = ?')
            ->execute([$password_hash, $row['user_id']]);

        // Also update the tenant DB user's password so HOA login stays in sync
        update_tenant_password($pdo, (int) $row['user_id'], $password_hash);

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS reset_password failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Password reset failed. Please try again.'];
    }

    return [
        'status'  => 'success',
        'message' => 'Your password has been reset successfully. You can now log in.',
    ];
}

/**
 * Sync updated password to the tenant's HOA database user record.
 *
 * @param PDO    $pdo           SaaS database connection
 * @param int    $saas_user_id  User ID in saas_users
 * @param string $password_hash New bcrypt hash
 * @return void
 */
function update_tenant_password(PDO $pdo, int $saas_user_id, string $password_hash): void
{
    $stmt = $pdo->prepare(
        'SELECT u.email, t.slug
         FROM saas_users u
         JOIN saas_tenants t ON t.id = u.tenant_id
         WHERE u.id = ? LIMIT 1'
    );
    $stmt->execute([$saas_user_id]);
    $row = $stmt->fetch();

    if (!$row || !$row['slug']) {
        return;
    }

    $slug = preg_replace('/[^a-z0-9]/', '_', $row['slug']);
    $tenant_db = 'hoaph_' . substr($slug, 0, 50);
    $config_path = '/etc/hoaph-saas/tenants/' . $tenant_db . '.php';
    $real_config = realpath($config_path);

    if ($real_config === false || !str_starts_with($real_config, '/etc/hoaph-saas/tenants/')) {
        return;
    }

    try {
        $t_cfg = require $real_config;
        $t_pdo = new \PDO(
            "mysql:host={$t_cfg['db_host']};dbname={$t_cfg['db_name']};charset=utf8mb4",
            $t_cfg['db_user'],
            $t_cfg['db_pass'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $t_pdo->prepare('UPDATE users SET password = ? WHERE username = ? OR email = ?')
            ->execute([$password_hash, $row['email'], $row['email']]);
    } catch (\Exception $e) {
        error_log('SaaS tenant password sync failed for user ' . $saas_user_id . ': ' . $e->getMessage());
    }
}

/**
 * Send a password reset email.
 *
 * @param string   $to_email
 * @param string   $to_name
 * @param string   $token      Raw token (64 hex chars)
 * @param int|null $expires_ts When the token stops working; default now + SAAS_RESET_TTL_MINUTES
 * @return bool
 */
function send_password_reset_email(string $to_email, string $to_name, string $token, ?int $expires_ts = null): bool
{
    $conf      = saas_mail_config();
    $reset_url = $conf['app_url'] . '/#reset-password?token=' . urlencode($token);
    $expires_ts ??= time() + SAAS_RESET_TTL_MINUTES * 60;

    return saas_send_mail(
        $to_email,
        $to_name,
        saas_mail_tpl_password_reset($to_name, $reset_url, $expires_ts, 'owner', $conf),
        ['conf' => $conf]
    );
}
