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

    // Rate limiting: max 10 attempts per IP in 15 min
    $ip     = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $window = date('Y-m-d H:i:s', strtotime('-15 minutes'));

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_login_attempts WHERE ip_address = ? AND attempted_at > ?'
    );
    $stmt->execute([$ip, $window]);
    if ((int) $stmt->fetchColumn() >= 10) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many attempts. Please try again later.'];
    }

    // Per-username lockout: 5 attempts per username per 15 min
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_login_attempts WHERE email = ? AND attempted_at > ?'
    );
    $stmt->execute([$username, $window]);
    if ((int) $stmt->fetchColumn() >= 5) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Account temporarily locked. Try again later.'];
    }

    // Record attempt (reuse email column for username — it's just for rate limiting)
    $pdo->prepare('INSERT INTO saas_login_attempts (ip_address, email, attempted_at) VALUES (?, ?, NOW())')
        ->execute([$ip, $username]);

    $stmt = $pdo->prepare(
        'SELECT id, tenant_id, full_name, email, password_hash, role, is_platform_admin
         FROM saas_users
         WHERE platform_admin_username = ? AND is_platform_admin = 1 LIMIT 1'
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    // Constant-time comparison
    $dummy = '$2y$10$abcdefghijklmnopqrstuuTGi1C5BqAMxIb4ZaQ1FX7m8.1pFLCg2';
    $valid = $user !== false && password_verify($password, $user['password_hash']);
    if ($user === false) {
        password_verify($password, $dummy);
    }

    if (!$valid) {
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
