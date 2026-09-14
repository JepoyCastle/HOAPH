<?php
declare(strict_types=1);
/**
 * Platform Admin — Password Management
 *
 * Forgot-password / reset-password / change-password for platform admins.
 * Reuses saas_password_resets table. Only accounts with is_platform_admin=1
 * and is_email_verified=1 can receive reset emails.
 */

/**
 * Load PHPMailer from the local tree, Composer vendor, then known VPS paths.
 * Must not fatal if the library is missing — that used to 500 the entire
 * admin API (including login / forgot-password) with an empty body.
 */
function platform_ensure_phpmailer(): bool
{
    if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false)) {
        return true;
    }
    $root = dirname(__DIR__, 3);
    $candidates = [
        $root . '/app/PHPMailer/',
        $root . '/app/php/PHPMailer/',
        $root . '/PHPMailer/',
        $root . '/vendor/phpmailer/phpmailer/src/',
        '/var/www/hoaph-app/php/PHPMailer/',
        '/var/www/hoaph-app/PHPMailer/',
        '/var/www/hoaph/PHPMailer/',
        '/var/www/hoaph/vendor/phpmailer/phpmailer/src/',
    ];
    foreach ($candidates as $pm) {
        if (is_file($pm . 'PHPMailer.php') && is_file($pm . 'Exception.php') && is_file($pm . 'SMTP.php')) {
            require_once $pm . 'Exception.php';
            require_once $pm . 'PHPMailer.php';
            require_once $pm . 'SMTP.php';
            return class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false);
        }
    }
    return false;
}

/**
 * Send a "forgot password" reset email to a platform admin.
 *
 * @param PDO   $pdo
 * @param array $data { email: string }
 * @return array
 */
function handle_platform_forgot_password(PDO $pdo, array $data): array
{
    $email = strtolower(trim($data['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please enter a valid email address.'];
    }

    // Generic response prevents email enumeration
    $generic = [
        'status'  => 'success',
        'message' => 'If a platform admin account exists for that email, a reset link has been sent.',
    ];

    $stmt = $pdo->prepare(
        'SELECT id, full_name, is_email_verified, is_platform_admin
         FROM saas_users WHERE email = ? LIMIT 1'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Only send to verified platform admins
    if (!$user || !(bool) $user['is_platform_admin'] || !(bool) $user['is_email_verified']) {
        return $generic;
    }

    // 2-minute cooldown to prevent email flooding
    $stmt = $pdo->prepare(
        'SELECT created_at FROM saas_password_resets
         WHERE user_id = ? ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute([$user['id']]);
    $last_sent = $stmt->fetchColumn();
    if ($last_sent && (time() - strtotime((string) $last_sent)) < 120) {
        return $generic;
    }

    // Expire all previous tokens for this user
    $pdo->prepare('UPDATE saas_password_resets SET is_used = 1 WHERE user_id = ? AND is_used = 0')
        ->execute([$user['id']]);

    $token      = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $token);
    $expires_at = date('Y-m-d H:i:s', strtotime('+1 hour'));

    $pdo->prepare('INSERT INTO saas_password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$user['id'], $token_hash, $expires_at]);

    send_platform_admin_reset_email($email, $user['full_name'], $token);

    return $generic;
}

/**
 * Validate a platform-admin password reset token.
 *
 * @param PDO   $pdo
 * @param array $data { token: string }
 * @return array
 */
function handle_platform_validate_reset_token(PDO $pdo, array $data): array
{
    $token = trim($data['token'] ?? '');

    if ($token === '' || strlen($token) > 128) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid reset link.'];
    }

    $token_hash = hash('sha256', $token);

    $stmt = $pdo->prepare(
        'SELECT r.id, r.expires_at, r.is_used, u.is_platform_admin
         FROM saas_password_resets r
         JOIN saas_users u ON u.id = r.user_id
         WHERE r.token_hash = ? LIMIT 1'
    );
    $stmt->execute([$token_hash]);
    $row = $stmt->fetch();

    if (!$row || !(bool) $row['is_platform_admin']) {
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
 * Reset a platform admin password using a valid token.
 *
 * @param PDO   $pdo
 * @param array $data { token: string, password: string, confirm_password: string }
 * @return array
 */
function handle_platform_reset_password(PDO $pdo, array $data): array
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
        'SELECT r.id, r.user_id, r.expires_at, r.is_used, u.is_platform_admin
         FROM saas_password_resets r
         JOIN saas_users u ON u.id = r.user_id
         WHERE r.token_hash = ? LIMIT 1'
    );
    $stmt->execute([$token_hash]);
    $row = $stmt->fetch();

    if (!$row || !(bool) $row['is_platform_admin']) {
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

        $pdo->prepare('UPDATE saas_password_resets SET is_used = 1 WHERE id = ?')
            ->execute([$row['id']]);

        $pdo->prepare('UPDATE saas_users SET password_hash = ? WHERE id = ?')
            ->execute([$password_hash, $row['user_id']]);

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('Platform admin reset_password failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Password reset failed. Please try again.'];
    }

    return [
        'status'  => 'success',
        'message' => 'Password reset successfully. You can now log in.',
    ];
}

/**
 * Change the currently logged-in platform admin's password.
 *
 * @param PDO   $pdo
 * @param array $data        { current_password: string, new_password: string, confirm_password: string }
 * @param int   $admin_id    $_SESSION['platform_admin_id']
 * @return array
 */
function handle_platform_change_password(PDO $pdo, array $data, int $admin_id): array
{
    $current  = $data['current_password'] ?? '';
    $new_pw   = $data['new_password'] ?? '';
    $confirm  = $data['confirm_password'] ?? '';

    if ($current === '' || $new_pw === '' || $confirm === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'All fields are required.'];
    }
    if (strlen($new_pw) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'New password must be at least 8 characters.'];
    }
    if ($new_pw !== $confirm) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Passwords do not match.'];
    }

    $stmt = $pdo->prepare('SELECT password_hash FROM saas_users WHERE id = ? AND is_platform_admin = 1 LIMIT 1');
    $stmt->execute([$admin_id]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($current, $row['password_hash'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Current password is incorrect.'];
    }

    $pdo->prepare('UPDATE saas_users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($new_pw, PASSWORD_BCRYPT), $admin_id]);

    if (function_exists('pa_audit')) {
        pa_audit($pdo, 'change_password', null, 'Platform admin changed their own password', [], 'platform_admin', $admin_id);
    }

    return ['status' => 'success', 'message' => 'Password changed successfully.'];
}

/**
 * Send a password reset email to a platform admin.
 *
 * @param string $to_email
 * @param string $to_name
 * @param string $token     Raw (unhashed) token
 * @return bool
 */
function send_platform_admin_reset_email(string $to_email, string $to_name, string $token): bool
{
    $cfg_path = '/etc/hoaph-saas/config.php';
    if (!is_file($cfg_path)) {
        error_log('Platform admin password reset email skipped: SaaS config not found');
        return false;
    }
    $cfg = require $cfg_path;
    if (!is_array($cfg)) {
        error_log('Platform admin password reset email skipped: SaaS config is invalid');
        return false;
    }

    if (!platform_ensure_phpmailer()) {
        error_log('Platform admin password reset email skipped: PHPMailer not available');
        return false;
    }

    // Reset URL points to admin panel (hash/token format matches JS router)
    $admin_url = rtrim($cfg['admin_url'] ?? str_replace('hoaph.site', 'admin.hoaph.site', rtrim($cfg['app_url'] ?? '', '/')), '/');
    $reset_url = $admin_url . '/#reset-password/' . urlencode($token);

    $safe_name = htmlspecialchars($to_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe_url  = htmlspecialchars($reset_url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html_body = <<<HTML
    <div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto">
        <h2 style="color:#0d6efd">Platform Admin — Reset Password</h2>
        <p>Hi {$safe_name},</p>
        <p>We received a password reset request for the HOA PH Platform Admin panel. Click the button below:</p>
        <p style="text-align:center;margin:30px 0">
            <a href="{$safe_url}"
               style="background:#0d6efd;color:#fff;padding:12px 28px;border-radius:6px;
                      text-decoration:none;font-size:16px">
                Reset Admin Password
            </a>
        </p>
        <p style="color:#666;font-size:13px">
            This link expires in 1 hour. If you did not request this, someone may be attempting to access your admin account.
        </p>
        <p style="color:#666;font-size:12px">Or copy: {$safe_url}</p>
    </div>
    HTML;

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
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
        $mail->Subject  = '[HOA PH Admin] Reset your platform admin password';
        $mail->isHTML(true);
        $mail->Body     = $html_body;
        $mail->AltBody  = "Reset your platform admin password: $reset_url\n\nThis link expires in 1 hour.";
        $mail->send();
        return true;
    } catch (\Throwable $e) {
        error_log('Platform admin password reset email failed for ' . $to_email . ': ' . $e->getMessage());
        return false;
    }
}
