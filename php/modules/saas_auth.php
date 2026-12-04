<?php
declare(strict_types=1);
/**
 * saas_auth.php — SaaS registration, login, email verification, and provisioning.
 *
 * Handlers: handle_saas_register, handle_saas_login, handle_saas_verify_email,
 *           handle_saas_resend_verification, handle_saas_logout
 */

/**
 * Load PHPMailer from the local tree first, then known VPS paths.
 */
function saas_ensure_phpmailer(): bool
{
    if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false)) {
        return true;
    }
    $root = dirname(__DIR__, 2);
    foreach ([
        $root . '/vendor/autoload.php',
        '/var/www/hoaph/vendor/autoload.php',
    ] as $autoload) {
        if (!is_file($autoload)) {
            continue;
        }
        require_once $autoload;
        if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            return true;
        }
    }
    $candidates = [
        $root . '/vendor/phpmailer/phpmailer/src/',
        $root . '/app/php/PHPMailer/',
        $root . '/app/PHPMailer/',
        $root . '/PHPMailer/',
        '/var/www/hoaph-app/php/PHPMailer/',
        '/var/www/hoaph-app/PHPMailer/',
        '/var/www/hoaph/PHPMailer/',
    ];
    foreach ($candidates as $pm) {
        if (is_file($pm . 'PHPMailer.php')) {
            require_once $pm . 'Exception.php';
            require_once $pm . 'PHPMailer.php';
            require_once $pm . 'SMTP.php';
            return class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false);
        }
    }
    return false;
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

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
 * Send an account verification email.
 *
 * @param string $to_email Recipient address
 * @param string $to_name  Recipient display name
 * @param string $token    Raw verification token (64 hex chars)
 * @return bool            true on success, false on failure (non-fatal)
 */
function send_verification_email(string $to_email, string $to_name, string $token): bool
{
    $cfg        = require '/etc/hoaph-saas/config.php';
    $verify_url = rtrim($cfg['app_url'], '/') . '/#verify?token='
                  . urlencode($token);

    $safe_name = htmlspecialchars($to_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe_url  = htmlspecialchars($verify_url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html_body = <<<HTML
    <div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto">
        <h2 style="color:#0d6efd">Welcome to HOA PH!</h2>
        <p>Hi {$safe_name},</p>
        <p>Click the button below to verify your email and activate your HOA instance:</p>
        <p style="text-align:center;margin:30px 0">
            <a href="{$safe_url}"
               style="background:#0d6efd;color:#fff;padding:12px 28px;border-radius:6px;
                      text-decoration:none;font-size:16px">
                Verify Email &amp; Activate
            </a>
        </p>
        <p style="color:#666;font-size:13px">
            This link expires in 24 hours. If you did not register, ignore this email.
        </p>
        <p style="color:#666;font-size:12px">Or copy: {$safe_url}</p>
    </div>
    HTML;

    if (!saas_ensure_phpmailer()) {
        error_log('saas_auth: PHPMailer not available');
        return false;
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $cfg['smtp_host']   ?? 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $cfg['smtp_user']   ?? '';
        $mail->Password   = $cfg['smtp_pass']   ?? '';
        $mail->SMTPSecure = $cfg['smtp_secure'] ?? 'tls';
        $mail->Port       = (int) ($cfg['smtp_port'] ?? 587);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ];
        $mail->setFrom($cfg['mail_from'] ?? '', $cfg['mail_from_name'] ?? 'HOA PH');
        $mail->addAddress($to_email, $to_name);
        $mail->Subject  = 'Verify your HOA PH account';
        $mail->isHTML(true);
        $mail->Body     = $html_body;
        $mail->AltBody  = "Verify your email: $verify_url\n\nThis link expires in 24 hours.";
        $mail->send();
        return true;
    } catch (PHPMailerException $e) {
        error_log('SaaS verification email failed for ' . $to_email . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Send the confirmation link for an email-change request to the NEW address.
 * The login email only changes once this link is confirmed.
 *
 * @param string $to_email New email address to confirm
 * @param string $to_name  User's display name
 * @param string $token    64-hex confirmation token
 * @return bool
 */
function send_email_change_confirmation(string $to_email, string $to_name, string $token): bool
{
    $cfg         = require '/etc/hoaph-saas/config.php';
    $confirm_url = rtrim($cfg['app_url'], '/') . '/#confirm-email?token=' . urlencode($token);

    $safe_name = htmlspecialchars($to_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe_url  = htmlspecialchars($confirm_url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html_body = <<<HTML
    <div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto">
        <h2 style="color:#0d6efd">Confirm your new email</h2>
        <p>Hi {$safe_name},</p>
        <p>We received a request to change the email on your HOA PH account to this address.
           Click below to confirm — your sign-in email will only change after you do.</p>
        <p style="text-align:center;margin:30px 0">
            <a href="{$safe_url}"
               style="background:#0d6efd;color:#fff;padding:12px 28px;border-radius:6px;
                      text-decoration:none;font-size:16px">
                Confirm New Email
            </a>
        </p>
        <p style="color:#666;font-size:13px">
            This link expires in 24 hours. If you did not request this, you can ignore this email.
        </p>
        <p style="color:#666;font-size:12px">Or copy: {$safe_url}</p>
    </div>
    HTML;

    if (!saas_ensure_phpmailer()) {
        error_log('saas_auth: PHPMailer not available');
        return false;
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $cfg['smtp_host']   ?? 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $cfg['smtp_user']   ?? '';
        $mail->Password   = $cfg['smtp_pass']   ?? '';
        $mail->SMTPSecure = $cfg['smtp_secure'] ?? 'tls';
        $mail->Port       = (int) ($cfg['smtp_port'] ?? 587);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ];
        $mail->setFrom($cfg['mail_from'] ?? '', $cfg['mail_from_name'] ?? 'HOA PH');
        $mail->addAddress($to_email, $to_name);
        $mail->Subject  = 'Confirm your new HOA PH email';
        $mail->isHTML(true);
        $mail->Body     = $html_body;
        $mail->AltBody  = "Confirm your new email: $confirm_url\n\nThis link expires in 24 hours.";
        $mail->send();
        return true;
    } catch (PHPMailerException $e) {
        error_log('SaaS email-change confirmation failed for ' . $to_email . ': ' . $e->getMessage());
        return false;
    }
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
 * Stamp path used to keep a failed provision from hammering Let's Encrypt.
 */
function saas_provision_retry_stamp(int $tenant_id): string
{
    return '/var/lib/hoaph-saas/provision-retry/' . $tenant_id;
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
        throw new \RuntimeException('Refusing a certificate for an invalid HOA address.');
    }
    if (hoaph_is_reserved_tenant_slug($slug)) {
        throw new \RuntimeException('Refusing a certificate for a reserved address.');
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
        throw new \RuntimeException('Could not install a TLS certificate for ' . $slug . '.hoaph.site.');
    }
}

/**
 * Provision a dedicated HOA database plus tenant-scoped config and uploads.
 * Called after email verification succeeds. Safe to call again while the
 * tenant is still pending_provisioning.
 *
 * @param PDO $saas_pdo Active connection to hoaph_saas_db
 * @param int $tenant_id
 * @return void
 * @throws \RuntimeException on critical provisioning failure
 */
function provision_tenant(PDO $saas_pdo, int $tenant_id, int $saas_user_id): void
{
    @set_time_limit(180);

    $stamp = saas_provision_retry_stamp($tenant_id);
    if (is_file($stamp) && (time() - (int) filemtime($stamp)) < 720) {
        throw new \RuntimeException('Provisioning will retry shortly.');
    }

    $lock_name = 'hoaph_provision_' . $tenant_id;
    $locked = $saas_pdo->query('SELECT GET_LOCK(' . $saas_pdo->quote($lock_name) . ', 30)')->fetchColumn();
    if ((int) $locked !== 1) {
        throw new \RuntimeException('Provisioning is already running for this HOA.');
    }

    try {
        provision_tenant_run($saas_pdo, $tenant_id, $saas_user_id);
        if (is_file($stamp)) {
            @unlink($stamp);
        }
    } catch (\Throwable $e) {
        $dir = dirname($stamp);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @touch($stamp);
        throw $e;
    } finally {
        $saas_pdo->query('SELECT RELEASE_LOCK(' . $saas_pdo->quote($lock_name) . ')');
    }
}

/**
 * @throws \RuntimeException on critical provisioning failure
 */
function provision_tenant_run(PDO $saas_pdo, int $tenant_id, int $saas_user_id): void
{
    $stmt = $saas_pdo->prepare(
        'SELECT t.id, t.slug, t.hoa_name, t.plan, u.full_name, u.email, u.password_hash
         FROM saas_tenants t
         JOIN saas_users u ON u.tenant_id = t.id
         WHERE t.id = ? AND u.id = ?
         LIMIT 1'
    );
    $stmt->execute([$tenant_id, $saas_user_id]);
    $tenant = $stmt->fetch();
    if (!$tenant) {
        throw new \RuntimeException("Tenant {$tenant_id} not found.");
    }

    $ids     = saas_tenant_db_identifiers((string) $tenant['slug'], $tenant_id);
    $db_name = $ids['db_name'];
    $db_user = $ids['db_user'];
    $db_pass = bin2hex(random_bytes(16));   // 32-char hex password

    // Publish a matching certificate before any URL is marked live. A later
    // database failure can be retried; the hostname must not be served with
    // the platform certificate in the meantime.
    ensure_tenant_certificate((string) $tenant['slug']);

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
    if (!$users_ready) {
        $sql = file_get_contents($schema_sql);
        if ($sql === false || $sql === '') {
            throw new \RuntimeException('Provisioning schema is empty.');
        }
        $tenant_pdo->exec($sql);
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
    $config_dir  = '/etc/hoaph-saas/tenants';
    $config_path = "{$config_dir}/{$db_name}.php";
    if (!is_dir($config_dir)) {
        mkdir($config_dir, 0750, true);
    }
    $config_content = sprintf(
        "<?php\nreturn [\n    'db_host'    => 'localhost',\n    'db_name'    => '%s',\n"
        . "    'db_user'    => '%s',\n    'db_pass'    => '%s',\n    'db_charset' => 'utf8mb4',\n];\n",
        $db_name,
        $db_user,
        $db_pass
    );
    file_put_contents($config_path, $config_content);
    chmod($config_path, 0640);

    // ── Create tenant uploads directory ───────────────────────────────────────
    // All wildcard tenant hosts are served from the shared tenant app codebase
    // at /var/www/hoaph-app. Only uploads are tenant-specific, stored at
    // /var/www/hoaph-data/{slug}/uploads/.
    $uploads_dir = '/var/www/hoaph-data/' . $tenant['slug'] . '/uploads';
    $subdirs = ['avatars', 'documents', 'violations', 'proofs', 'backups', 'construction_docs'];
    if (!is_dir($uploads_dir)) {
        mkdir($uploads_dir, 0750, true);
        foreach ($subdirs as $sub) {
            mkdir($uploads_dir . '/' . $sub, 0750, true);
        }
        chown($uploads_dir, 'www-data');
        chgrp($uploads_dir, 'www-data');
    }

    $instance_url = 'https://' . $tenant['slug'] . '.hoaph.site';

    // ── Update tenant record ──────────────────────────────────────────────────
    $trial_ends = date('Y-m-d H:i:s', strtotime('+14 days'));
    $upd = $saas_pdo->prepare(
        'UPDATE saas_tenants SET db_name = ?, db_user = ?, instance_url = ?, status = ?,
                trial_ends_at = ? WHERE id = ?'
    );
    $upd->execute([$db_name, $db_user, $instance_url, 'active', $trial_ends, $tenant_id]);

    // No auto-subscription. User must add a payment method via PayMongo
    // card validation before subscribing. Trial runs on tenant.trial_ends_at only.
}

// ─────────────────────────────────────────────────────────────────────────────
// Public handlers
// ─────────────────────────────────────────────────────────────────────────────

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

    $slug          = ensure_unique_slug($pdo, generate_slug($hoa_name));
    $password_hash = password_hash($password, PASSWORD_BCRYPT);
    $token         = bin2hex(random_bytes(32));
    $token_hash    = hash('sha256', $token);          // store hash, send raw token in email
    $expires_at    = date('Y-m-d H:i:s', strtotime('+24 hours'));

    // Check email uniqueness
    $stmt = $pdo->prepare('SELECT id FROM saas_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        http_response_code(409);
        return [
            'status'  => 'error',
            'field'   => 'email',
            'message' => 'An account with this email already exists. Please log in instead.',
        ];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO saas_tenants (hoa_name, slug, plan, status) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$hoa_name, $slug, 'trial', 'pending_verification']);
        $tenant_id = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'INSERT INTO saas_users (tenant_id, full_name, email, password_hash, role) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$tenant_id, $full_name, $email, $password_hash, 'owner']);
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

    // Account is created even if SMTP fails; tell the user the truth so they
    // can use Resend instead of waiting for an email that will never arrive.
    $mailed = send_verification_email($email, $full_name, $token);

    return [
        'status'  => 'success',
        'message' => $mailed
            ? 'Account created! Please check your email to verify your address.'
            : 'Account created, but the verification email could not be sent. Use Resend on the login page, or email hoamsph@gmail.com.',
    ];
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
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $window = date('Y-m-d H:i:s', strtotime('-15 minutes'));

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_login_attempts WHERE ip_address = ? AND attempted_at > ?'
    );
    $stmt->execute([$ip, $window]);
    if ((int) $stmt->fetchColumn() >= 20) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Please try again later.'];
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_login_attempts WHERE email = ? AND attempted_at > ?'
    );
    $stmt->execute([$email, $window]);
    if ((int) $stmt->fetchColumn() >= 10) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Please try again later.'];
    }

    // Record attempt before checking credentials
    $pdo->prepare('INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES (?, ?, NOW())')
        ->execute([$ip, $email]);

    $stmt = $pdo->prepare(
        'SELECT u.id, u.tenant_id, u.full_name, u.email, u.password_hash, u.role,
                u.is_email_verified,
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

    session_regenerate_id(true);
    $_SESSION['saas_user_id']   = (int) $user['id'];
    $_SESSION['saas_tenant_id'] = (int) $user['tenant_id'];
    $_SESSION['csrf_token']     = bin2hex(random_bytes(32));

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
        'csrf_token' => $_SESSION['csrf_token'],
    ];
}

/**
 * Consume a one-time email verification token, then provision the tenant instance.
 *
 * @param PDO   $pdo
 * @param array $data { token: string }  (also accepts $_GET['token'])
 * @return array{ status: string, message: string, code?: string }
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
        'SELECT v.id, v.user_id, v.expires_at, v.is_used, u.tenant_id
         FROM saas_email_verifications v
         JOIN saas_users u ON u.id = v.user_id
         WHERE v.token_hash = ? LIMIT 1'
    );
    $stmt->execute([$token_hash]);
    $row = $stmt->fetch();

    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Verification link not found.'];
    }
    if ((bool) $row['is_used']) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This verification link has already been used.'];
    }
    if (new \DateTime() > new \DateTime($row['expires_at'])) {
        http_response_code(410);
        return [
            'status'  => 'error',
            'message' => 'Verification link has expired. Please request a new one.',
            'code'    => 'token_expired',
        ];
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE saas_email_verifications SET is_used = 1 WHERE id = ?')
            ->execute([$row['id']]);
        $pdo->prepare('UPDATE saas_users SET is_email_verified = 1, email_verified_at = NOW() WHERE id = ?')
            ->execute([$row['user_id']]);
        $pdo->prepare('UPDATE saas_tenants SET status = ? WHERE id = ?')
            ->execute(['pending_provisioning', $row['tenant_id']]);
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS verify_email DB error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Verification failed. Please try again.'];
    }

    // Provision the HOA instance (may take a few seconds)
    try {
        provision_tenant($pdo, (int) $row['tenant_id'], (int) $row['user_id']);
    } catch (\Throwable $e) {
        error_log('SaaS provisioning failed for tenant ' . $row['tenant_id'] . ': ' . $e->getMessage());
        return [
            'status'  => 'success',
            'message' => 'Email verified! Your HOA instance is being set up and will be ready shortly.',
            'code'    => 'provisioning',
        ];
    }

    return [
        'status'  => 'success',
        'message' => 'Email verified! Your HOA instance is ready. You can now log in.',
        'code'    => 'active',
    ];
}

/**
 * Resend a verification email to an unverified address.
 * Always returns success to prevent user enumeration.
 *
 * @param PDO   $pdo
 * @param array $data { email: string }
 * @return array{ status: string, message: string }
 */
function handle_saas_resend_verification(PDO $pdo, array $data): array
{
    $email = strtolower(trim($data['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid email address.'];
    }

    $stmt = $pdo->prepare(
        'SELECT id, full_name, is_email_verified FROM saas_users WHERE email = ? LIMIT 1'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Prevent user enumeration — always return same message
    $generic = ['status' => 'success', 'message' => 'If an unverified account exists for that email, a new link has been sent.'];
    if (!$user || (bool) $user['is_email_verified']) {
        return $generic;
    }

    // 2-minute cooldown to prevent email flooding
    $stmt = $pdo->prepare(
        'SELECT created_at FROM saas_email_verifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute([$user['id']]);
    $last_sent = $stmt->fetchColumn();
    if ($last_sent && (time() - strtotime($last_sent)) < 120) {
        return $generic; // silently throttle — don't reveal cooldown timing
    }

    // Expire all previous tokens for this user
    $pdo->prepare('UPDATE saas_email_verifications SET is_used = 1 WHERE user_id = ?')
        ->execute([$user['id']]);

    $token      = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $token);      // store hash only
    $expires_at = date('Y-m-d H:i:s', strtotime('+24 hours'));
    $pdo->prepare('INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$user['id'], $token_hash, $expires_at]);

    send_verification_email($email, $user['full_name'], $token);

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
    $expires_at = date('Y-m-d H:i:s', strtotime('+1 hour'));

    $pdo->prepare('INSERT INTO saas_password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$user['id'], $token_hash, $expires_at]);

    send_password_reset_email($email, $user['full_name'], $token);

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
 * Send a password reset email via PHPMailer.
 *
 * @param string $to_email
 * @param string $to_name
 * @param string $token     Raw token (64 hex chars)
 * @return bool
 */
function send_password_reset_email(string $to_email, string $to_name, string $token): bool
{
    $cfg       = require '/etc/hoaph-saas/config.php';
    $reset_url = rtrim($cfg['app_url'], '/') . '/#reset-password?token='
                 . urlencode($token);

    $safe_name = htmlspecialchars($to_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe_url  = htmlspecialchars($reset_url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html_body = <<<HTML
    <div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto">
        <h2 style="color:#0d6efd">Reset Your Password</h2>
        <p>Hi {$safe_name},</p>
        <p>We received a request to reset your HOA PH password. Click the button below to choose a new password:</p>
        <p style="text-align:center;margin:30px 0">
            <a href="{$safe_url}"
               style="background:#0d6efd;color:#fff;padding:12px 28px;border-radius:6px;
                      text-decoration:none;font-size:16px">
                Reset Password
            </a>
        </p>
        <p style="color:#666;font-size:13px">
            This link expires in 1 hour. If you did not request this, you can safely ignore this email.
        </p>
        <p style="color:#666;font-size:12px">Or copy: {$safe_url}</p>
    </div>
    HTML;

    if (!saas_ensure_phpmailer()) {
        error_log('saas_auth: PHPMailer not available');
        return false;
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $cfg['smtp_host']   ?? 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $cfg['smtp_user']   ?? '';
        $mail->Password   = $cfg['smtp_pass']   ?? '';
        $mail->SMTPSecure = $cfg['smtp_secure'] ?? 'tls';
        $mail->Port       = (int) ($cfg['smtp_port'] ?? 587);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ];
        $mail->setFrom($cfg['mail_from'] ?? '', $cfg['mail_from_name'] ?? 'HOA PH');
        $mail->addAddress($to_email, $to_name);
        $mail->Subject  = 'Reset your HOA PH password';
        $mail->isHTML(true);
        $mail->Body     = $html_body;
        $mail->AltBody  = "Reset your password: $reset_url\n\nThis link expires in 1 hour.";
        $mail->send();
        return true;
    } catch (PHPMailerException $e) {
        error_log('SaaS password reset email failed for ' . $to_email . ': ' . $e->getMessage());
        return false;
    }
}
