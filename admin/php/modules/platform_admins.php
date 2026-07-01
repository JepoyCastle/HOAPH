<?php
declare(strict_types=1);
/**
 * Platform Admin — Platform Admin User Management
 *
 * Manage who can log into admin.hoaph.site. All actions are audit-logged.
 */

/**
 * List all platform admin accounts.
 *
 * @return array{status: string, data: array}
 */
function handle_list_platform_admins(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT id, full_name, email, platform_admin_username,
                is_email_verified, last_login_at, created_at, is_platform_admin
         FROM saas_users
         WHERE is_platform_admin = 1
         ORDER BY full_name'
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll()];
}

/**
 * Create a new platform admin account (or promote an existing saas_user by email).
 *
 * Required: full_name, email, username, password
 */
function handle_create_platform_admin(PDO $pdo, array $data): array
{
    $full_name = trim((string) ($data['full_name'] ?? ''));
    $email     = strtolower(trim((string) ($data['email'] ?? '')));
    $username  = strtolower(trim((string) ($data['username'] ?? '')));
    $password  = (string) ($data['password'] ?? '');

    if ($full_name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !preg_match('/^[a-z0-9_.-]{3,50}$/', $username)
        || strlen($password) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Provide name, email, username (3-50 chars, a-z 0-9 . _ -), and password (≥ 8 chars).'];
    }

    // Username uniqueness
    $stmt = $pdo->prepare('SELECT id FROM saas_users WHERE platform_admin_username = ? LIMIT 1');
    $stmt->execute([$username]);
    if ($stmt->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'That username is already taken.'];
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);

    // If email already exists, promote that user.
    $stmt = $pdo->prepare('SELECT id, tenant_id, is_platform_admin FROM saas_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $existing = $stmt->fetch();

    if ($existing) {
        $pdo->prepare(
            'UPDATE saas_users
             SET full_name = ?, password_hash = ?, platform_admin_username = ?,
                 is_platform_admin = 1, is_email_verified = 1, email_verified_at = NOW()
             WHERE id = ?'
        )->execute([$full_name, $hash, $username, $existing['id']]);
        $new_id = (int) $existing['id'];
        $msg = 'Existing user promoted to platform admin.';
    } else {
        // Tenant_id 0 → "platform" pseudo-tenant.
        $pdo->prepare(
            "INSERT INTO saas_users
                (tenant_id, full_name, email, password_hash, role, is_platform_admin,
                 platform_admin_username, is_email_verified, email_verified_at)
             VALUES (0, ?, ?, ?, 'admin', 1, ?, 1, NOW())"
        )->execute([$full_name, $email, $hash, $username]);
        $new_id = (int) $pdo->lastInsertId();
        $msg = 'Platform admin account created.';
    }

    pa_audit($pdo, 'create_platform_admin', null,
        "Created/promoted platform admin {$email} (username: {$username})",
        ['username' => $username, 'email' => $email],
        'platform_admin', $new_id);

    return ['status' => 'success', 'message' => $msg, 'admin_id' => $new_id];
}

/**
 * Toggle is_platform_admin off (cannot revoke last remaining admin or yourself).
 */
function handle_revoke_platform_admin(PDO $pdo, array $data): array
{
    $target_id = (int) ($data['admin_id'] ?? 0);
    $self_id   = (int) ($_SESSION['platform_admin_id'] ?? 0);

    if ($target_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'admin_id is required.'];
    }
    if ($target_id === $self_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'You cannot revoke your own access.'];
    }

    $count = (int) $pdo->query('SELECT COUNT(*) FROM saas_users WHERE is_platform_admin = 1')->fetchColumn();
    if ($count <= 1) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot revoke the last platform admin.'];
    }

    $stmt = $pdo->prepare('SELECT email, full_name FROM saas_users WHERE id = ? AND is_platform_admin = 1 LIMIT 1');
    $stmt->execute([$target_id]);
    $u = $stmt->fetch();
    if (!$u) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Platform admin not found.'];
    }

    $pdo->prepare(
        'UPDATE saas_users
         SET is_platform_admin = 0, platform_admin_username = NULL
         WHERE id = ?'
    )->execute([$target_id]);

    pa_audit($pdo, 'revoke_platform_admin', null,
        "Revoked platform admin {$u['email']}",
        ['email' => $u['email']],
        'platform_admin', $target_id);

    return ['status' => 'success', 'message' => 'Platform admin revoked.'];
}

/**
 * Reset another platform admin's password to a new value (only the same admin
 * can change their own — for others we issue a one-time reset link).
 */
function handle_reset_platform_admin_password(PDO $pdo, array $data): array
{
    $target_id = (int) ($data['admin_id'] ?? 0);
    $self_id   = (int) ($_SESSION['platform_admin_id'] ?? 0);

    if ($target_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'admin_id is required.'];
    }

    $stmt = $pdo->prepare('SELECT id, full_name, email FROM saas_users WHERE id = ? AND is_platform_admin = 1 LIMIT 1');
    $stmt->execute([$target_id]);
    $u = $stmt->fetch();
    if (!$u) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Platform admin not found.'];
    }

    $token      = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $token);
    $expires_at = date('Y-m-d H:i:s', strtotime('+1 hour'));

    $pdo->prepare('UPDATE saas_password_resets SET is_used = 1 WHERE user_id = ? AND is_used = 0')
        ->execute([$u['id']]);
    $pdo->prepare('INSERT INTO saas_password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$u['id'], $token_hash, $expires_at]);

    $sent = false;
    if (function_exists('send_platform_admin_reset_email')) {
        $sent = (bool) @send_platform_admin_reset_email($u['email'], $u['full_name'], $token);
    }

    $cfg = @include '/etc/hoaph-saas/config.php';
    $admin_url = is_array($cfg) && !empty($cfg['admin_url'])
        ? rtrim((string) $cfg['admin_url'], '/')
        : 'https://admin.hoaph.site';
    $reset_url = $admin_url . '/#reset-password/' . urlencode($token);

    pa_audit($pdo, 'reset_platform_admin_password', null,
        "Issued reset link for platform admin {$u['email']}",
        ['email_sent' => $sent],
        'platform_admin', $target_id);

    return [
        'status'     => 'success',
        'message'    => $sent ? 'Reset email sent.' : 'Reset link generated (email failed).',
        'reset_url'  => $reset_url,
        'expires_at' => $expires_at,
    ];
}
