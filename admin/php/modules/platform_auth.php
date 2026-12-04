<?php
declare(strict_types=1);
/**
 * Platform Admin — Authentication
 *
 * Login/logout for platform admins. Reuses saas_users with is_platform_admin=1.
 */

/**
 * Handle platform admin login.
 *
 * @param PDO   $pdo  SaaS DB connection
 * @param array $data {email: string, password: string}
 * @return array{status: string, message?: string, user?: array, csrf_token?: string}
 */
function handle_platform_login(PDO $pdo, array $data): array
{
    $username = strtolower(trim($data['username'] ?? ''));
    $password = $data['password'] ?? '';

    if ($username === '' || $password === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Username and password are required.'];
    }

    // Rate limiting is isolated from tenant-app logins via the pa: prefix.
    // Only failed attempts are recorded — successful sign-ins must not lock the account.
    $ip          = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // Window computed by MySQL, the clock that stamps attempted_at (NOW()); a PHP-built window
    // (Asia/Manila) against a UTC column was 8 hours ahead and made every count zero.
    $attempt_key = platform_admin_attempt_key($username);

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM saas_login_attempts
         WHERE ip_address = ? AND email LIKE 'pa:%' AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $stmt->execute([$ip]);
    if ((int) $stmt->fetchColumn() >= 10) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Please try again later.'];
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_login_attempts
          WHERE email = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
    );
    $stmt->execute([$attempt_key]);
    if ((int) $stmt->fetchColumn() >= 5) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Account temporarily locked. Try again later.'];
    }

    $stmt = $pdo->prepare(
        'SELECT id, tenant_id, full_name, email, password_hash, role, is_platform_admin
         FROM saas_users
         WHERE (platform_admin_username = ? OR email = ?) AND is_platform_admin = 1 LIMIT 1'
    );
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch();

    // Constant-time comparison
    $dummy = '$2y$10$abcdefghijklmnopqrstuuTGi1C5BqAMxIb4ZaQ1FX7m8.1pFLCg2';
    $valid = $user !== false && password_verify($password, $user['password_hash']);
    if ($user === false) {
        password_verify($password, $dummy);
    }

    if (!$valid) {
        $pdo->prepare('INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES (?, ?, NOW())')
            ->execute([$ip, $attempt_key]);
        http_response_code(401);
        return ['status' => 'error', 'message' => 'Invalid username or password.'];
    }

    session_regenerate_id(true);
    $_SESSION['platform_admin_id']   = (int) $user['id'];
    $_SESSION['platform_admin_name'] = $user['full_name'];
    $_SESSION['csrf_token']          = bin2hex(random_bytes(32));

    $pdo->prepare('UPDATE saas_users SET last_login_at = NOW() WHERE id = ?')
        ->execute([$user['id']]);

    return [
        'status'     => 'success',
        'user'       => [
            'id'        => (int) $user['id'],
            'full_name' => $user['full_name'],
            'email'     => $user['email'],
        ],
        'csrf_token' => $_SESSION['csrf_token'],
    ];
}

/**
 * Handle platform admin logout.
 *
 * @return array{status: string}
 */
function handle_platform_logout(): array
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    return ['status' => 'success'];
}

/**
 * Namespace platform-admin lockout rows so tenant SaaS logins cannot lock this panel.
 */
function platform_admin_attempt_key(string $username): string
{
    return 'pa:' . $username;
}
