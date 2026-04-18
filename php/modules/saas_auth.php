<?php
declare(strict_types=1);
/**
 * saas_auth.php — SaaS registration, login, email verification, and provisioning.
 *
 * Handlers: handle_saas_register, handle_saas_login, handle_saas_verify_email,
 *           handle_saas_resend_verification, handle_saas_logout
 */

// ── PHPMailer bootstrap ───────────────────────────────────────────────────────
if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
    $pm = '/var/www/hoaph-demo/PHPMailer/';
    require_once $pm . 'Exception.php';
    require_once $pm . 'PHPMailer.php';
    require_once $pm . 'SMTP.php';
}
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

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
    $slug = $base;
    $i    = 2;
    while (true) {
        $stmt = $pdo->prepare('SELECT id FROM saas_tenants WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        if (!$stmt->fetch()) {
            break;
        }
        $slug = $base . '-' . $i++;
    }
    return $slug;
}

/**
 * Recursively copy a directory tree from $src to $dst.
 *
 * @param string $src Source directory
 * @param string $dst Destination directory
 * @return void
 */
function recursive_copy(string $src, string $dst): void
{
    if (!is_dir($dst)) {
        mkdir($dst, 0750, true);
    }
    $iter = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($src, \RecursiveDirectoryIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iter as $item) {
        $target = $dst . DIRECTORY_SEPARATOR . $iter->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0750, true);
            }
        } else {
            copy($item->getPathname(), $target);
        }
    }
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
 * Provision a dedicated HOA database and file instance for a tenant.
 * Called after email verification succeeds.
 *
 * @param PDO $saas_pdo Active connection to hoaph_saas_db
 * @param int $tenant_id
 * @return void
 * @throws \RuntimeException on critical provisioning failure
 */
function provision_tenant(PDO $saas_pdo, int $tenant_id, int $saas_user_id): void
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

    // Sanitize slug for use as DB identifier (only lowercase letters, digits, underscores)
    $slug    = preg_replace('/[^a-z0-9]/', '_', $tenant['slug']);
    $db_name = 'hoaph_' . substr($slug, 0, 50);
    $db_user = 'hoaph_' . substr($slug, 0, 40) . '_u';
    $db_pass = bin2hex(random_bytes(16));   // 32-char hex password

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
    if (file_exists($schema_sql)) {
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
        $sql = file_get_contents($schema_sql);
        $tenant_pdo->exec($sql);

        // ── Create superadmin user in tenant DB ──────────────────────────────
        // Use the SaaS registrant's details so they can log in immediately.
        // Username = email (most memorable), password = same as SaaS account.
        $name_parts = explode(' ', $tenant['full_name'], 2);
        $first_name = $name_parts[0] ?? '';
        $last_name  = $name_parts[1] ?? '';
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

        // ── Update settings with actual HOA name ─────────────────────────────
        $hoa_name_safe = $tenant['hoa_name'];
        $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE setting_key = 'company_name'"
        )->execute([$hoa_name_safe]);
        $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE setting_key = 'website_title'"
        )->execute([$hoa_name_safe]);
        $tenant_pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE setting_key = 'hoa_contact_email'"
        )->execute([$tenant['email']]);

        // ── Write plan property limit into tenant settings ────────────────────
        $plan_limits = ['standard' => 150, 'professional' => 500, 'enterprise' => 0];
        $max_props = $plan_limits[$tenant['plan'] ?? 'standard'] ?? 150;
        $tenant_pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('max_properties', ?) ON DUPLICATE KEY UPDATE setting_value = ?"
        )->execute([(string) $max_props, (string) $max_props]);
        $tenant_pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('saas_plan', ?) ON DUPLICATE KEY UPDATE setting_value = ?"
        )->execute([$tenant['plan'] ?? 'standard', $tenant['plan'] ?? 'standard']);

        unset($tenant_pdo);
    }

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
    // All tenants share one codebase (/var/www/hoaph-demo). Only uploads are
    // tenant-specific, stored at /var/www/hoaph-data/{slug}/uploads/.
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

    // ── Create trial subscription ─────────────────────────────────────────────
    // Require saas_billing for create_trial_subscription() if not already loaded
    if (!function_exists('create_trial_subscription')) {
        require_once __DIR__ . '/saas_billing.php';
    }
    create_trial_subscription($saas_pdo, $tenant_id, $tenant['plan'] ?? 'standard');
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

    // Check email uniqueness — return generic success to prevent enumeration
    $stmt = $pdo->prepare('SELECT id FROM saas_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        // Silent: return same message as success to prevent email enumeration
        return [
            'status'  => 'success',
            'message' => 'Account created! Please check your email to verify your address.',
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

    // Email failure is non-fatal — user is registered and can request a resend
    send_verification_email($email, $full_name, $token);

    return [
        'status'  => 'success',
        'message' => 'Account created! Please check your email to verify your address.',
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
