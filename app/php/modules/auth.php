<?php
declare(strict_types=1);

/**
 * Authentication module.
 *
 * Handles login (with OTP & account lockout), session checks,
 * remember-me tokens, and the Officer Portal token-based auth flow.
 */

use PHPMailer\PHPMailer\PHPMailer;

function staff_client_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return is_string($ip) && $ip !== '' ? $ip : '0.0.0.0';
}

function staff_login_throttle_file(string $ip): string {
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hoaph_staff_login_' . hash('sha256', $ip) . '.json';
}

/** @return string|null Block message when the IP is over the limit. */
function staff_login_throttle_blocked(string $ip): ?string {
    $window = 900;
    $max    = 20;
    $file   = staff_login_throttle_file($ip);
    if (!is_file($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || !isset($data['start'], $data['n'])) {
        return null;
    }
    $elapsed = time() - (int)$data['start'];
    if ($elapsed >= $window) {
        @unlink($file);
        return null;
    }
    if ((int)$data['n'] >= $max) {
        $mins = (int)ceil(($window - $elapsed) / 60);
        return "Too many login attempts. Try again in {$mins} minute(s).";
    }
    return null;
}

function staff_login_throttle_hit(string $ip): void {
    $file = staff_login_throttle_file($ip);
    $now  = time();
    $data = ['start' => $now, 'n' => 0];
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded) && isset($decoded['start'], $decoded['n']) && ($now - (int)$decoded['start']) < 900) {
            $data = ['start' => (int)$decoded['start'], 'n' => (int)$decoded['n']];
        }
    }
    $data['n']++;
    @file_put_contents($file, json_encode($data), LOCK_EX);
}

function staff_login_throttle_clear(string $ip): void {
    $file = staff_login_throttle_file($ip);
    if (is_file($file)) {
        @unlink($file);
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// LOGIN
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Handle user login with OTP support, account lockout, and remember-me.
 */
function handle_login(PDO $pdo, array $data): void {
    $username    = $data['username'] ?? '';
    $password    = $data['password'] ?? '';
    $remember_me = !empty($data['remember_me']);
    $client_ip   = staff_client_ip();

    $blocked = staff_login_throttle_blocked($client_ip);
    if ($blocked !== null) {
        http_response_code(429);
        echo json_encode(['status' => 'error', 'message' => $blocked]);
        return;
    }

    $stmt = $pdo->prepare(
        "SELECT id, username, first_name, last_name, email, role, password, avatar,
                custom_permissions, must_change_password, password_changed_at, created_at,
                otp_enabled, otp_code, otp_expires_at,
                failed_login_attempts, locked_until, login_count, last_login_at, status
         FROM users WHERE username = ?"
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active') {
        staff_login_throttle_hit($client_ip);
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Invalid credentials.']);
        return;
    }

    // Account lockout check
    if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        $mins_left = (int)ceil((strtotime($user['locked_until']) - time()) / 60);
        http_response_code(423);
        echo json_encode(['status' => 'error', 'message' => "Account locked due to too many failed attempts. Try again in {$mins_left} minute(s)."]);
        log_login_history($pdo, (int)$user['id'], 'locked');
        return;
    }

    // Verify password
    if (!password_verify($password, $user['password'])) {
        staff_login_throttle_hit($client_ip);
        handle_failed_login($pdo, $user);
        return;
    }
    staff_login_throttle_clear($client_ip);

    // OTP flow
    if ($user['otp_enabled'] && !empty($user['email'])) {
        $otp_input = $data['otp'] ?? null;

        if ($otp_input === null) {
            // Generate and send OTP
            $otp         = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $otp_expires = date('Y-m-d H:i:s', strtotime('+10 minutes'));
            $pdo->prepare("UPDATE users SET otp_code = ?, otp_expires_at = ? WHERE id = ?")
                ->execute([$otp, $otp_expires, $user['id']]);

            send_otp_email($pdo, $user, $otp);
            log_login_history($pdo, (int)$user['id'], 'otp_pending');

            $_SESSION['pending_otp_remember_me'] = $remember_me;

            $masked_email = preg_replace('/(?<=.{2}).(?=.*@)/', '*', $user['email']);
            echo json_encode([
                'status'   => 'otp_required',
                'message'  => "A verification code has been sent to {$masked_email}.",
                'username' => $username,
            ]);
            return;
        }

        // Verify inline OTP (constant-time; throttle + lock on wrong code)
        if (!$user['otp_expires_at'] || strtotime($user['otp_expires_at']) < time()) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Verification code has expired. Please login again.']);
            return;
        }
        if (!hash_equals((string)$user['otp_code'], (string)$otp_input)) {
            handle_failed_otp($pdo, $user);
            return;
        }

        $pdo->prepare("UPDATE users SET otp_code = NULL, otp_expires_at = NULL WHERE id = ?")
            ->execute([$user['id']]);
    } elseif ($user['otp_enabled'] && empty($user['email'])) {
        // Auto-disable OTP when no email exists
        $pdo->prepare("UPDATE users SET otp_enabled = 0, otp_code = NULL, otp_expires_at = NULL WHERE id = ?")
            ->execute([$user['id']]);
    }

    // Successful login
    complete_login($pdo, $user, $remember_me);
}

// ═══════════════════════════════════════════════════════════════════════════
// VERIFY OTP (separate endpoint for two-step flow)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Verify an OTP code submitted from the OTP verification screen.
 */
function handle_verify_otp(PDO $pdo, array $data): void {
    $username  = $data['username'] ?? '';
    $otp_input = $data['otp_code'] ?? '';

    $stmt = $pdo->prepare(
        "SELECT id, username, first_name, last_name, email, role, password, avatar,
                custom_permissions, must_change_password, password_changed_at, created_at,
                otp_enabled, otp_code, otp_expires_at,
                failed_login_attempts, locked_until, login_count, last_login_at, status
         FROM users WHERE username = ?"
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid session. Please login again.']);
        return;
    }

    // SECURITY (H3): enforce account lockout on the OTP step too, so a stolen
    // password cannot be leveraged to brute-force the 6-digit 2FA code.
    if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        $mins_left = (int)ceil((strtotime($user['locked_until']) - time()) / 60);
        http_response_code(423);
        echo json_encode(['status' => 'error', 'message' => "Account locked. Try again in {$mins_left} minute(s)."]);
        return;
    }

    if (!$user['otp_code'] || !$user['otp_expires_at']) {
        echo json_encode(['status' => 'error', 'message' => 'No OTP pending. Please login again.']);
        return;
    }
    if (new \DateTime() > new \DateTime($user['otp_expires_at'])) {
        echo json_encode(['status' => 'error', 'message' => 'OTP code has expired. Please login again.']);
        return;
    }
    // Constant-time comparison; throttle + lock on repeated wrong codes.
    if (!hash_equals((string)$user['otp_code'], (string)$otp_input)) {
        handle_failed_otp($pdo, $user);
        return;
    }

    // Clear OTP
    $pdo->prepare(
        "UPDATE users SET otp_code = NULL, otp_expires_at = NULL, failed_login_attempts = 0,
                last_login_at = NOW(), login_count = COALESCE(login_count, 0) + 1 WHERE id = ?"
    )->execute([$user['id']]);

    log_login_history($pdo, (int)$user['id'], 'success');

    // Carry forward remember_me from pending OTP session
    $remember_me = !empty($_SESSION['pending_otp_remember_me']);
    unset($_SESSION['pending_otp_remember_me']);

    complete_login($pdo, $user, $remember_me);
}

// ═══════════════════════════════════════════════════════════════════════════
// CHECK OFFICER SESSION
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Re-hydrate user state from the PHP session (new tab detection).
 */
function handle_check_officer_session(PDO $pdo): void {
    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['status' => 'error', 'message' => 'No active session.']);
        return;
    }

    $stmt = $pdo->prepare(
        "SELECT id, username, first_name, last_name, email, role, avatar,
                custom_permissions, must_change_password, password_changed_at, created_at, login_count, status
         FROM users WHERE id = ? AND status = 'active' LIMIT 1"
    );
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user) {
        session_destroy();
        echo json_encode(['status' => 'error', 'message' => 'User not found.']);
        return;
    }

    $parsed_perms    = $user['custom_permissions'] ? json_decode($user['custom_permissions'], true) : null;
    $settings        = get_all_settings($pdo);
    $password_age    = officer_password_age_days($user['password_changed_at'] ?? null, $user['created_at'] ?? null);

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    echo json_encode([
        'status' => 'success',
        'user'   => [
            'id'                      => (int)$user['id'],
            'username'                => $user['username'],
            'first_name'              => $user['first_name'],
            'last_name'               => $user['last_name'],
            'email'                   => $user['email'] ?? '',
            'role'                    => $user['role'],
            'avatar'                  => $user['avatar'] ?? null,
            'custom_permissions'      => $parsed_perms,
            'must_change_password'    => (int)$user['must_change_password'],
            'password_expired'        => $password_age >= 60,
            'password_age_days'       => $password_age,
            'login_count'             => (int) ($user['login_count'] ?? 0),
            'session_timeout_minutes' => $settings['session_timeout_minutes'] ?? 30,
            'csrf_token'              => $_SESSION['csrf_token'],
        ],
    ]);
}

// ═══════════════════════════════════════════════════════════════════════════
// RESTORE REMEMBER-ME TOKEN
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Validate a remember-me token and rebuild the session.
 * Rotates the token on every successful restore.
 */
function handle_restore_officer_remember(PDO $pdo, array $data): void {
    $raw_token = trim($data['remember_token'] ?? '');
    if ($raw_token === '') {
        echo json_encode(['status' => 'error', 'message' => 'No token.']);
        return;
    }

    $token_hash = hash('sha256', $raw_token);
    $client_ip  = $_SERVER['REMOTE_ADDR'] ?? '';

    $stmt = $pdo->prepare("
        SELECT urt.id AS token_id, urt.expires_at,
               u.id, u.username, u.first_name, u.last_name, u.email, u.role, u.avatar,
               u.custom_permissions, u.must_change_password, u.password_changed_at, u.created_at, u.login_count, u.status
        FROM user_remember_tokens urt
        JOIN users u ON u.id = urt.user_id
        WHERE urt.token_hash = ? AND urt.expires_at > NOW() AND u.status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$token_hash]);
    $row = $stmt->fetch();

    if (!$row) {
        $pdo->prepare("DELETE FROM user_remember_tokens WHERE token_hash = ?")
            ->execute([$token_hash]);
        echo json_encode([
            'status'     => 'error',
            'message'    => 'Remember token expired or invalid.',
            'auth_error' => true,
        ]);
        return;
    }

    // Rotate token
    $new_raw    = bin2hex(random_bytes(32));
    $new_hash   = hash('sha256', $new_raw);
    $new_expiry = date('Y-m-d H:i:s', strtotime('+30 days'));

    $pdo->prepare("DELETE FROM user_remember_tokens WHERE id = ?")->execute([$row['token_id']]);
    $pdo->prepare(
        "INSERT INTO user_remember_tokens (user_id, token_hash, ip_address, user_agent, expires_at) VALUES (?,?,?,?,?)"
    )->execute([
        $row['id'],
        $new_hash,
        $client_ip,
        substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
        $new_expiry,
    ]);

    // Rebuild session
    session_regenerate_id(true);
    $_SESSION['user_id']            = $row['id'];
    $_SESSION['role']               = $row['role'];
    $_SESSION['username']           = $row['username'];
    $_SESSION['first_name']         = $row['first_name'];
    $_SESSION['last_name']          = $row['last_name'];
    $_SESSION['csrf_token']         = bin2hex(random_bytes(32));
    $_SESSION['tenant_slug']        = defined('TENANT_SLUG') ? TENANT_SLUG : '';
    $_SESSION['custom_permissions'] = $row['custom_permissions']
        ? json_decode($row['custom_permissions'], true) : null;

    // Stamp the current force-logout epoch (see stamp_session_epoch()).
    if (function_exists('stamp_session_epoch')) {
        stamp_session_epoch($pdo, (int)$row['id']);
    }

    $settings        = get_all_settings($pdo);
    $password_age    = officer_password_age_days($row['password_changed_at'] ?? null, $row['created_at'] ?? null);

    echo json_encode([
        'status'         => 'success',
        'user'           => [
            'id'                      => (int)$row['id'],
            'username'                => $row['username'],
            'first_name'              => $row['first_name'],
            'last_name'               => $row['last_name'],
            'email'                   => $row['email'] ?? '',
            'role'                    => $row['role'],
            'avatar'                  => $row['avatar'] ?? null,
            'custom_permissions'      => $_SESSION['custom_permissions'],
            'must_change_password'    => (int)$row['must_change_password'],
            'password_expired'        => $password_age >= 60,
            'password_age_days'       => $password_age,
            'login_count'             => (int) ($row['login_count'] ?? 0),
            'session_timeout_minutes' => $settings['session_timeout_minutes'] ?? 30,
            'csrf_token'              => $_SESSION['csrf_token'],
        ],
        'remember_token' => $new_raw,
    ]);
}

// ═══════════════════════════════════════════════════════════════════════════
// OFFICER PORTAL — TOKEN-BASED AUTH
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Officer Portal login. Generates a session token (not cookies).
 * Only superadmin/admin/auditor/staff roles may use this.
 */
function handle_officer_login(PDO $pdo, array $data): void {
    $username = trim($data['username'] ?? '');
    $password = $data['password'] ?? '';

    if ($username === '' || $password === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Username and password are required.']);
        return;
    }

    $stmt = $pdo->prepare(
        "SELECT id, username, first_name, last_name, email, role, password,
                custom_permissions, status, failed_login_attempts, locked_until
         FROM users
         WHERE username = ? AND role IN ('superadmin','admin','auditor','staff')"
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Invalid credentials.']);
        return;
    }
    if ($user['status'] !== 'active') {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Account inactive. Contact the administrator.']);
        return;
    }
    if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        $mins = (int)ceil((strtotime($user['locked_until']) - time()) / 60);
        http_response_code(423);
        echo json_encode(['ok' => false, 'error' => "Account locked. Try again in {$mins} minute(s)."]);
        return;
    }

    if (!password_verify($password, $user['password'])) {
        $attempts = ($user['failed_login_attempts'] ?? 0) + 1;
        if ($attempts >= 5) {
            $pdo->prepare(
                "UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE), failed_login_attempts = 0 WHERE id = ?"
            )->execute([$user['id']]);
            $msg = 'Account locked for 15 minutes due to too many failed attempts.';
        } else {
            $pdo->prepare("UPDATE users SET failed_login_attempts = ? WHERE id = ?")
                ->execute([$attempts, $user['id']]);
            $msg = 'Invalid credentials. ' . (5 - $attempts) . ' attempt(s) remaining.';
        }
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => $msg]);
        return;
    }

    // Generate session token
    $token   = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime('+8 hours'));

    ensure_user_sessions_table($pdo);

    $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ? AND expires_at < NOW()")
        ->execute([$user['id']]);
    $pdo->prepare(
        "INSERT INTO user_sessions (user_id, session_token, ip_address, expires_at) VALUES (?,?,?,?)"
    )->execute([$user['id'], $token, $_SERVER['REMOTE_ADDR'] ?? '', $expires]);

    $pdo->prepare(
        "UPDATE users SET failed_login_attempts = 0, locked_until = NULL,
                login_count = login_count + 1, last_login_at = NOW() WHERE id = ?"
    )->execute([$user['id']]);

    $perms = $user['custom_permissions'] ? json_decode($user['custom_permissions'], true) : null;

    echo json_encode([
        'ok'    => true,
        'token' => $token,
        'user'  => [
            'id'          => (int)$user['id'],
            'username'    => $user['username'],
            'firstName'   => $user['first_name'],
            'lastName'    => $user['last_name'],
            'fullName'    => trim($user['first_name'] . ' ' . $user['last_name']),
            'email'       => $user['email'] ?? '',
            'role'        => $user['role'],
            'permissions' => $perms,
        ],
    ]);
}

/**
 * Heartbeat for Officer Portal — extends session, returns user info.
 */
function handle_officer_heartbeat(PDO $pdo, array $data): void {
    $token = $data['token'] ?? $_GET['token'] ?? '';
    if ($token === '') {
        echo json_encode(['valid' => false]);
        return;
    }

    $stmt = $pdo->prepare(
        "SELECT us.expires_at, u.username, u.first_name, u.last_name, u.role, u.status
         FROM user_sessions us
         JOIN users u ON u.id = us.user_id
         WHERE us.session_token = ?"
    );
    $stmt->execute([$token]);
    $sess = $stmt->fetch();

    if (!$sess || $sess['status'] !== 'active' || strtotime($sess['expires_at']) < time()) {
        if ($sess) {
            $pdo->prepare("DELETE FROM user_sessions WHERE session_token = ?")
                ->execute([$token]);
        }
        echo json_encode(['valid' => false]);
        return;
    }

    $pdo->prepare("UPDATE user_sessions SET expires_at = DATE_ADD(NOW(), INTERVAL 8 HOUR) WHERE session_token = ?")
        ->execute([$token]);

    echo json_encode([
        'valid' => true,
        'user'  => [
            'username' => $sess['username'],
            'fullName' => trim($sess['first_name'] . ' ' . $sess['last_name']),
            'role'     => $sess['role'],
        ],
    ]);
}

/**
 * Officer Portal logout — destroys the token.
 */
function handle_officer_logout(PDO $pdo, array $data): void {
    $token = $data['token'] ?? '';
    if ($token !== '') {
        $pdo->prepare("DELETE FROM user_sessions WHERE session_token = ?")
            ->execute([$token]);
    }
    echo json_encode(['ok' => true]);
}

/**
 * Officer Portal password change (token-based).
 */
function handle_officer_change_password(PDO $pdo, array $data): void {
    $token    = $data['token'] ?? '';
    $old_pass = $data['old_password'] ?? '';
    $new_pass = $data['new_password'] ?? '';

    if ($token === '' || $old_pass === '' || $new_pass === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'All fields are required.']);
        return;
    }
    if (strlen($new_pass) < 6) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'New password must be at least 6 characters.']);
        return;
    }

    $stmt = $pdo->prepare(
        "SELECT us.user_id, us.expires_at, u.password
         FROM user_sessions us JOIN users u ON u.id = us.user_id
         WHERE us.session_token = ?"
    );
    $stmt->execute([$token]);
    $sess = $stmt->fetch();

    if (!$sess || strtotime($sess['expires_at']) < time()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Session expired. Please log in again.']);
        return;
    }
    if (!password_verify($old_pass, $sess['password'])) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Current password is incorrect.']);
        return;
    }

    $pdo->prepare("UPDATE users SET password = ?, password_changed_at = NOW() WHERE id = ?")
        ->execute([password_hash($new_pass, PASSWORD_DEFAULT), $sess['user_id']]);

    echo json_encode(['ok' => true]);
}

// ═══════════════════════════════════════════════════════════════════════════
// INTERNAL HELPERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Complete login: set session, build response, send login notification.
 */
function complete_login(PDO $pdo, array $user, bool $remember_me): void {
    $pdo->prepare(
        "UPDATE users SET failed_login_attempts = 0, locked_until = NULL,
                login_count = login_count + 1, last_login_at = NOW() WHERE id = ?"
    )->execute([$user['id']]);

    log_login_history($pdo, (int)$user['id'], 'success');

    // Set session
    session_regenerate_id(true);
    $_SESSION['user_id']            = $user['id'];
    $_SESSION['role']               = $user['role'];
    $_SESSION['username']           = $user['username'];
    $_SESSION['first_name']         = $user['first_name'];
    $_SESSION['last_name']          = $user['last_name'];
    $_SESSION['csrf_token']         = bin2hex(random_bytes(32));
    $_SESSION['tenant_slug']        = defined('TENANT_SLUG') ? TENANT_SLUG : '';

    $parsed_perms = $user['custom_permissions']
        ? json_decode($user['custom_permissions'], true) : null;
    $_SESSION['custom_permissions'] = $parsed_perms;

    // Stamp the current force-logout epoch so a later admin force-logout ends
    // this session on its next request.
    if (function_exists('stamp_session_epoch')) {
        stamp_session_epoch($pdo, (int)$user['id']);
    }

    $settings = get_all_settings($pdo);

    // Password age
    $password_age = officer_password_age_days($user['password_changed_at'] ?? null, $user['created_at'] ?? null);

    // Build user payload
    $user_payload = [
        'id'                      => (int)$user['id'],
        'username'                => $user['username'],
        'first_name'              => $user['first_name'],
        'last_name'               => $user['last_name'],
        'email'                   => $user['email'] ?? '',
        'role'                    => $user['role'],
        'avatar'                  => $user['avatar'] ?? null,
        'custom_permissions'      => $parsed_perms,
        'must_change_password'    => (int)$user['must_change_password'],
        'password_expired'        => $password_age >= 60,
        'password_age_days'       => $password_age,
        'login_count'             => (int) ($user['login_count'] ?? 0),
        'session_timeout_minutes' => $settings['session_timeout_minutes'] ?? 30,
        'csrf_token'              => $_SESSION['csrf_token'],
    ];

    // Login notification email (best-effort)
    send_login_notification($pdo, $user, $settings);

    // Remember-me token
    $response_payload = ['status' => 'success', 'user' => $user_payload];
    if ($remember_me) {
        $response_payload['remember_token'] = generate_remember_token($pdo, (int)$user['id']);
    }

    echo json_encode($response_payload);
}

/**
 * Handle failed login: increment failed attempts, possibly lock account.
 */
function handle_failed_login(PDO $pdo, array $user): void {
    $attempts = ($user['failed_login_attempts'] ?? 0) + 1;

    if ($attempts >= 5) {
        $pdo->prepare(
            "UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE), failed_login_attempts = 0 WHERE id = ?"
        )->execute([$user['id']]);
        $msg = 'Account locked for 15 minutes due to too many failed login attempts.';
    } else {
        $pdo->prepare("UPDATE users SET failed_login_attempts = ? WHERE id = ?")
            ->execute([$attempts, $user['id']]);
        $remaining = 5 - $attempts;
        $msg = "Invalid credentials. {$remaining} attempt(s) remaining before lockout.";
    }

    log_login_history($pdo, (int)$user['id'], 'failed');

    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => $msg]);
}

/**
 * Throttle a failed OTP verification (SECURITY H3). Reuses the account-lockout
 * counter so the 2FA step cannot be brute-forced; locks after 5 total failures.
 */
function handle_failed_otp(PDO $pdo, array $user): void {
    $attempts = ($user['failed_login_attempts'] ?? 0) + 1;

    if ($attempts >= 5) {
        $pdo->prepare(
            "UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE), failed_login_attempts = 0 WHERE id = ?"
        )->execute([$user['id']]);
        http_response_code(423);
        echo json_encode(['status' => 'error', 'message' => 'Too many incorrect codes. Account locked for 15 minutes.']);
    } else {
        $pdo->prepare("UPDATE users SET failed_login_attempts = ? WHERE id = ?")
            ->execute([$attempts, $user['id']]);
        $remaining = 5 - $attempts;
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => "Invalid verification code. {$remaining} attempt(s) remaining."]);
    }

    log_login_history($pdo, (int)$user['id'], 'failed');
}

/**
 * Record a login attempt in login_history.
 */
function log_login_history(PDO $pdo, int $user_id, string $status): void {
    $pdo->prepare(
        "INSERT INTO login_history (user_id, login_at, ip_address, user_agent, status) VALUES (?, NOW(), ?, ?, ?)"
    )->execute([
        $user_id,
        $_SERVER['REMOTE_ADDR'] ?? '',
        substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
        $status,
    ]);
}

/**
 * Generate a 30-day remember-me token.
 *
 * @return string  Raw token to send to client
 */
function generate_remember_token(PDO $pdo, int $user_id): string {
    ensure_remember_tokens_table($pdo);

    $raw_token  = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $raw_token);
    $expires_at = date('Y-m-d H:i:s', strtotime('+30 days'));
    $client_ip  = $_SERVER['REMOTE_ADDR'] ?? '';
    $client_ua  = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);

    // Purge expired tokens
    $pdo->prepare("DELETE FROM user_remember_tokens WHERE user_id = ? AND expires_at < NOW()")
        ->execute([$user_id]);

    $pdo->prepare(
        "INSERT INTO user_remember_tokens (user_id, token_hash, ip_address, user_agent, expires_at) VALUES (?,?,?,?,?)"
    )->execute([$user_id, $token_hash, $client_ip, $client_ua, $expires_at]);

    return $raw_token;
}

/**
 * Send OTP email to user (best-effort).
 */
function send_otp_email(PDO $pdo, array $user, string $otp): void {
    if (empty($user['email']) || !ensure_phpmailer()) {
        return;
    }

    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    try {
        $mail = new PHPMailer(true);
        $mail->setFrom($settings['smtp_user'] ?? '', $settings['company_name'] ?? 'HOA System');
        $mail->addAddress($user['email'], $user['first_name'] . ' ' . $user['last_name']);
        $mail->isHTML(true);
        $mail->Subject = 'Your Login Verification Code';
        $mail->Body = "
            <div style='font-family:Arial,sans-serif;max-width:500px;margin:0 auto;padding:20px;'>
                <h2 style='color:#059669;'>Login Verification Code</h2>
                <p>Hello {$user['first_name']},</p>
                <p>Your one-time verification code is:</p>
                <div style='background:#f0fdf4;border:2px solid #059669;border-radius:8px;padding:20px;text-align:center;margin:20px 0;'>
                    <span style='font-size:32px;font-weight:bold;letter-spacing:8px;color:#059669;'>{$otp}</span>
                </div>
                <p>This code expires in <strong>10 minutes</strong>.</p>
                <p style='color:#666;font-size:12px;'>If you did not attempt to log in, please change your password immediately.</p>
            </div>
        ";
        send_mail_with_fallback($mail, $settings);
    } catch (\Exception $e) {
        error_log("OTP email failed for user {$user['id']}: " . $e->getMessage());
    }
}

/**
 * Send login notification email with IP geolocation (best-effort, non-blocking).
 */
function send_login_notification(PDO $pdo, array $user, array $settings): void {
    if (empty($user['email'])) {
        return;
    }
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host'])) {
        return;
    }
    if (!ensure_phpmailer()) {
        return;
    }

    try {
        $login_time = date('F j, Y g:i A T');
        $ip         = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
        $ua         = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
        $company    = $settings['company_name'] ?? 'HOA System';

        // Browser & OS detection (basic)
        $browser = 'Unknown Browser';
        if (preg_match('/(Chrome|Firefox|Safari|Edg|OPR|Opera)\/?([\d\.]+)/i', $ua, $bm)) {
            $browser = ucfirst(str_ireplace(['Edg', 'OPR'], ['Edge', 'Opera'], $bm[1])) . ' ' . $bm[2];
        }
        $os = 'Unknown OS';
        if (preg_match('/(Windows NT [\d\.]+|Mac OS X [\d_]+|Android [\d\.]+|iPhone OS [\d_]+|Linux)/i', $ua, $om)) {
            $os = str_replace(['_', 'NT '], ['.', ''], $om[1]);
        }

        // IP is included in the email; skip third-party geo lookup (cleartext
        // HTTP, extra latency on the login path).
        $location_rows = '';

        $mail = new PHPMailer(true);
        $mail->setFrom($settings['smtp_user'] ?? '', $company);
        $mail->addAddress($user['email'], $user['first_name'] . ' ' . $user['last_name']);
        $mail->isHTML(true);
        $mail->Subject = "[{$company}] New Login Detected — {$login_time}";
        $mail->Body = build_login_notification_html(
            $user, $company, $login_time, $ip, $browser, $os, $location_rows
        );
        send_mail_with_fallback($mail, $settings);
    } catch (\Exception $e) {
        error_log("Login notification email failed for user {$user['id']}: " . $e->getMessage());
    }
}

/**
 * Build the HTML for the login notification email.
 */
function build_login_notification_html(
    array $user,
    string $company,
    string $login_time,
    string $ip,
    string $browser,
    string $os,
    string $location_rows
): string {
    $name = htmlspecialchars($user['first_name'] . ' ' . $user['last_name'], ENT_QUOTES);
    $safe_company = htmlspecialchars($company, ENT_QUOTES);

    return <<<HTML
<!DOCTYPE html>
<html><head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f8fafc;font-family:Arial,Helvetica,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f8fafc;padding:32px 0;">
<tr><td align="center">
<table width="560" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 4px 16px rgba(0,0,0,.08);">
  <tr><td style="background:linear-gradient(135deg,#022c22,#065f46);padding:28px 32px;text-align:center;">
    <div style="font-size:28px;margin-bottom:6px;">&#128274;</div>
    <h2 style="margin:0;color:#fff;font-size:20px;font-weight:700;">Login Notification</h2>
    <p style="margin:4px 0 0;color:rgba(255,255,255,.7);font-size:13px;">{$safe_company}</p>
  </td></tr>
  <tr><td style="padding:28px 32px;">
    <p style="margin:0 0 6px;font-size:15px;color:#1e293b;">Hello, <strong>{$name}</strong></p>
    <p style="margin:0 0 22px;font-size:14px;color:#64748b;">A new sign-in was detected on your HOA Officer account.</p>
    <table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;font-size:14px;">
      <tr style="background:#f8fafc;"><td colspan="2" style="padding:9px 12px;font-weight:700;color:#065f46;font-size:12px;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;">Login Details</td></tr>
      <tr><td style="padding:9px 12px;border-bottom:1px solid #f1f5f9;font-weight:600;color:#374151;width:120px;">Date &amp; Time</td><td style="padding:9px 12px;border-bottom:1px solid #f1f5f9;color:#1f2937;">{$login_time}</td></tr>
      <tr><td style="padding:9px 12px;border-bottom:1px solid #f1f5f9;font-weight:600;color:#374151;">IP Address</td><td style="padding:9px 12px;border-bottom:1px solid #f1f5f9;color:#1f2937;font-family:monospace;">{$ip}</td></tr>
      {$location_rows}
      <tr><td style="padding:9px 12px;border-bottom:1px solid #f1f5f9;font-weight:600;color:#374151;">Browser</td><td style="padding:9px 12px;border-bottom:1px solid #f1f5f9;color:#1f2937;">{$browser}</td></tr>
      <tr><td style="padding:9px 12px;font-weight:600;color:#374151;">OS/Device</td><td style="padding:9px 12px;color:#1f2937;">{$os}</td></tr>
    </table>
    <div style="margin-top:22px;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:14px 16px;">
      <strong style="color:#92400e;font-size:13px;">&#9888;&#65039; Not you?</strong>
      <p style="margin:4px 0 0;font-size:13px;color:#78350f;">If you did not initiate this login, change your password immediately and notify your HOA administrator.</p>
    </div>
  </td></tr>
  <tr><td style="background:#f8fafc;padding:16px 32px;text-align:center;border-top:1px solid #e2e8f0;">
    <p style="margin:0;font-size:12px;color:#94a3b8;">Automated security notification from {$safe_company}. Do not reply.</p>
  </td></tr>
</table>
</td></tr>
</table>
</body></html>
HTML;
}

/**
 * Ensure the user_remember_tokens table exists (migration 042 — no runtime DDL).
 */
function ensure_remember_tokens_table(PDO $pdo): void {
    static $ok = null;
    if ($ok === true) {
        return;
    }
    try {
        $pdo->query('SELECT 1 FROM user_remember_tokens LIMIT 1');
        $ok = true;
    } catch (\PDOException $e) {
        $ok = false;
        error_log('ensure_remember_tokens_table: missing — apply migrations/042_runtime_ddl_tables.sql');
    }
}

/**
 * Ensure the user_sessions table exists (migration 042 — no runtime DDL).
 */
function ensure_user_sessions_table(PDO $pdo): void {
    static $ok = null;
    if ($ok === true) {
        return;
    }
    try {
        $pdo->query('SELECT 1 FROM user_sessions LIMIT 1');
        $ok = true;
    } catch (\PDOException $e) {
        $ok = false;
        error_log('ensure_user_sessions_table: missing — apply migrations/042_runtime_ddl_tables.sql');
    }
}
