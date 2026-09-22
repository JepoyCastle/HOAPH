<?php
declare(strict_types=1);

/**
 * Officer (HOA staff) forgot-password via email OTP.
 *
 * Pre-auth actions:
 *   - officer_forgot_password
 *   - officer_forgot_password_reset
 *
 * Always returns a generic success message on request so usernames/emails
 * cannot be enumerated.
 */

use PHPMailer\PHPMailer\PHPMailer;

function officer_pw_client_ip(): string
{
    $raw = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    $ip  = trim(explode(',', $raw)[0]);
    return $ip !== '' ? $ip : '0.0.0.0';
}

function officer_pw_rate_file(): string
{
    $slug = defined('TENANT_SLUG') && TENANT_SLUG !== '' ? (string)TENANT_SLUG : 'local';
    $safe = preg_replace('/[^a-z0-9_\-]/', '_', strtolower($slug)) ?: 'local';
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hoaph_officer_pw_' . $safe . '.json';
}

/**
 * Simple IP rate limiter (8 attempts / 15 minutes per bucket).
 */
function officer_pw_rate_limited(string $bucket = 'forgot'): bool
{
    $max    = 8;
    $window = 900;
    $ipHash = hash('sha256', officer_pw_client_ip() . '|' . $bucket);
    $path   = officer_pw_rate_file();
    $now    = time();
    $store  = [];

    if (is_file($path)) {
        $decoded = json_decode((string)file_get_contents($path), true);
        if (is_array($decoded)) {
            $store = $decoded;
        }
    }

    foreach ($store as $k => $row) {
        if (!is_array($row) || ($now - (int)($row['start'] ?? 0)) > $window) {
            unset($store[$k]);
        }
    }

    $row = $store[$ipHash] ?? ['start' => $now, 'n' => 0];
    if (($now - (int)$row['start']) > $window) {
        $row = ['start' => $now, 'n' => 0];
    }
    $row['n'] = (int)$row['n'] + 1;
    $store[$ipHash] = $row;
    @file_put_contents($path, json_encode($store), LOCK_EX);

    return $row['n'] > $max;
}

function officer_pw_invalidate_remember_tokens(PDO $pdo, int $userId): void
{
    try {
        $pdo->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?')->execute([$userId]);
    } catch (Throwable $e) {
        error_log('[officer_password] remember token wipe: ' . $e->getMessage());
    }
}

function officer_pw_apply_new_password(PDO $pdo, int $userId, string $plain, bool $mustChange = false): void
{
    $pdo->prepare(
        'UPDATE users SET password = ?, must_change_password = ?, password_changed_at = NOW(),
                failed_login_attempts = 0, locked_until = NULL, otp_code = NULL, otp_expires_at = NULL,
                password_reset_hash = NULL, password_reset_expires_at = NULL
         WHERE id = ?'
    )->execute([
        password_hash($plain, PASSWORD_DEFAULT),
        $mustChange ? 1 : 0,
        $userId,
    ]);
    officer_pw_invalidate_remember_tokens($pdo, $userId);
}

function officer_pw_issue_reset_otp(PDO $pdo, int $userId): string
{
    $otp     = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expires = date('Y-m-d H:i:s', time() + 600);
    $pdo->prepare('UPDATE users SET password_reset_hash = ?, password_reset_expires_at = ? WHERE id = ?')
        ->execute([password_hash($otp, PASSWORD_DEFAULT), $expires, $userId]);
    return $otp;
}

function officer_pw_verify_reset_otp(PDO $pdo, int $userId, string $otp): bool
{
    $stmt = $pdo->prepare('SELECT password_reset_hash, password_reset_expires_at FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || empty($row['password_reset_hash']) || empty($row['password_reset_expires_at'])) {
        return false;
    }
    if (strtotime((string)$row['password_reset_expires_at']) < time()) {
        return false;
    }
    if (!password_verify($otp, (string)$row['password_reset_hash'])) {
        return false;
    }
    $pdo->prepare('UPDATE users SET password_reset_hash = NULL, password_reset_expires_at = NULL WHERE id = ?')
        ->execute([$userId]);
    return true;
}

function officer_pw_find_user_by_login(PDO $pdo, string $lookup): ?array
{
    $lookup = trim($lookup);
    if ($lookup === '') {
        return null;
    }
    if (str_contains($lookup, '@')) {
        $stmt = $pdo->prepare(
            'SELECT id, username, first_name, last_name, email, role, status
             FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1'
        );
        $stmt->execute([$lookup]);
    } else {
        $stmt = $pdo->prepare(
            'SELECT id, username, first_name, last_name, email, role, status
             FROM users WHERE username = ? LIMIT 1'
        );
        $stmt->execute([$lookup]);
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function officer_pw_user_is_active(array $user): bool
{
    $status = strtolower(trim((string)($user['status'] ?? 'active')));
    return !in_array($status, ['inactive', 'disabled', 'suspended', 'deleted'], true);
}

function officer_pw_send_email(PDO $pdo, string $to, string $toName, string $subject, string $bodyHtml): bool
{
    if (!ensure_phpmailer()) {
        return false;
    }
    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host']) || empty($settings['smtp_user']) || empty($settings['smtp_pass'])) {
        return false;
    }
    try {
        $mail = new PHPMailer(true);
        $fromName = $settings['company_name'] ?? $settings['hoa_name'] ?? 'HOA System';
        $mail->setFrom((string)$settings['smtp_user'], (string)$fromName);
        $mail->addAddress($to, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = function_exists('get_email_template')
            ? get_email_template($subject, $bodyHtml, $settings)
            : $bodyHtml;
        send_mail_with_fallback($mail, $settings);
        return true;
    } catch (Throwable $e) {
        error_log('[officer_password] email failed: ' . $e->getMessage());
        return false;
    }
}

function officer_pw_send_reset_otp_email(PDO $pdo, array $user, string $otp): bool
{
    $email = trim((string)($user['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''))
        ?: (string)($user['username'] ?? 'Officer');
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeOtp  = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
    $body = '<p>Hello ' . $safeName . ',</p>'
        . '<p>We received a request to reset the password for your HOA officer account. '
        . 'Use this 6-digit code on the login page under <strong>Forgot Password</strong>:</p>'
        . '<p style="text-align:center;font-size:28px;font-weight:700;letter-spacing:8px;color:#065f46;margin:24px 0;">'
        . $safeOtp . '</p>'
        . '<p>This code expires in <strong>10 minutes</strong>. If you did not request this, you can ignore this email. '
        . 'Your password was not changed.</p>';
    return officer_pw_send_email($pdo, $email, $name, 'HOA officer password reset code', $body);
}

function officer_pw_generic_message(): string
{
    return 'If an officer account with that email or username exists, a verification code has been sent.';
}

/**
 * Pre-auth: request a reset OTP.
 */
function handle_officer_forgot_password(PDO $pdo, array $data): array
{
    if (officer_pw_rate_limited('forgot')) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Try again in 15 minutes.'];
    }

    $lookup = trim((string)($data['email'] ?? $data['username'] ?? ''));
    if ($lookup === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please enter your email or username.'];
    }

    $generic = ['status' => 'success', 'message' => officer_pw_generic_message()];
    $user = officer_pw_find_user_by_login($pdo, $lookup);
    if (!$user || !officer_pw_user_is_active($user) || empty($user['email'])) {
        return $generic;
    }

    try {
        $otp = officer_pw_issue_reset_otp($pdo, (int)$user['id']);
        officer_pw_send_reset_otp_email($pdo, $user, $otp);
    } catch (Throwable $e) {
        error_log('[officer_password] forgot send failed: ' . $e->getMessage());
    }

    return $generic;
}

/**
 * Pre-auth: verify OTP and set a new password.
 */
function handle_officer_forgot_password_reset(PDO $pdo, array $data): array
{
    if (officer_pw_rate_limited('forgot_reset')) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Try again in 15 minutes.'];
    }

    $lookup  = trim((string)($data['email'] ?? $data['username'] ?? ''));
    $otp     = trim((string)($data['otp'] ?? ''));
    $newPass = (string)($data['new_password'] ?? '');

    if ($lookup === '' || $otp === '' || $newPass === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Email/username, verification code, and new password are required.'];
    }
    if (!preg_match('/^\d{6}$/', $otp)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Enter the 6-digit verification code from your email.'];
    }
    if (strlen($newPass) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Password must be at least 8 characters.'];
    }

    $user = officer_pw_find_user_by_login($pdo, $lookup);
    if (!$user || !officer_pw_user_is_active($user)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid or expired verification code.'];
    }

    if (!officer_pw_verify_reset_otp($pdo, (int)$user['id'], $otp)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid or expired verification code.'];
    }

    officer_pw_apply_new_password($pdo, (int)$user['id'], $newPass, false);
    if (function_exists('log_action')) {
        log_action($pdo, (int)$user['id'], 'PASSWORD_RESET_SELF', 'Officer reset password via forgot-password.');
    }

    return [
        'status'  => 'success',
        'message' => 'Password reset successfully. You can now sign in with your new password.',
    ];
}
