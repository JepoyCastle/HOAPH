<?php
declare(strict_types=1);
/**
 * saas_account.php — Account deletion and portal publish/unpublish for SaaS tenants.
 *
 * Handlers: handle_saas_delete_account, handle_saas_get_portal_status, handle_saas_toggle_portal
 */

/**
 * Get a PDO connection to a tenant's own database using their config file.
 *
 * @param string $slug Tenant slug (sanitized)
 * @return \PDO|null   Connection or null if config missing / connection fails
 */
function get_tenant_db_connection(string $slug): ?\PDO
{
    $safe_slug = preg_replace('/[^a-z0-9_-]/', '', $slug);
    $db_name   = 'hoaph_' . preg_replace('/[^a-z0-9]/', '_', $safe_slug);
    $config_path = '/etc/hoaph-saas/tenants/' . $db_name . '.php';

    $real = realpath($config_path);
    if ($real === false || !str_starts_with($real, '/etc/hoaph-saas/tenants/')) {
        return null;
    }

    try {
        $t_cfg = require $real;
        return new \PDO(
            sprintf(
                'mysql:host=%s;dbname=%s;charset=utf8mb4',
                $t_cfg['db_host'] ?? 'localhost',
                $t_cfg['db_name'] ?? $db_name
            ),
            $t_cfg['db_user'] ?? '',
            $t_cfg['db_pass'] ?? '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]
        );
    } catch (\Exception $e) {
        error_log('Tenant DB connection failed for slug=' . $safe_slug . ': ' . $e->getMessage());
        return null;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// Delete account
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Permanently delete a tenant account and all associated data.
 *
 * Guards:
 * - Requires password confirmation
 * - Blocks if any subscription has status trialing/active/past_due
 *
 * Cleanup sequence:
 * 1. Drop tenant MySQL database
 * 2. Drop tenant MySQL user
 * 3. Remove tenant config file
 * 4. Remove tenant upload directory
 * 5. Delete all SaaS DB rows for this tenant
 * 6. Destroy session
 *
 * @param PDO   $pdo       SaaS DB connection
 * @param int   $user_id   Authenticated user ID
 * @param int   $tenant_id Authenticated tenant ID
 * @param array $data      { password: string }
 * @return array{ status: string, message: string }
 */
function handle_saas_delete_account(PDO $pdo, int $user_id, int $tenant_id, array $data): array
{
    // ── Validate password ────────────────────────────────────────────────────
    $password = $data['password'] ?? '';
    if ($password === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Password is required to delete your account.'];
    }

    // Verify the user's password
    $stmt = $pdo->prepare('SELECT password_hash, role FROM saas_users WHERE id = ? AND tenant_id = ? LIMIT 1');
    $stmt->execute([$user_id, $tenant_id]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Incorrect password.'];
    }

    // Only owner can delete the account
    if ($user['role'] !== 'owner') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only the account owner can delete the account.'];
    }

    // ── Advisory lock to prevent concurrent deletion ─────────────────────────
    $lock_stmt = $pdo->prepare("SELECT GET_LOCK(CONCAT('delete_tenant_', ?), 5) AS acquired");
    $lock_stmt->execute([$tenant_id]);
    $lock = $lock_stmt->fetch();
    if (!$lock || (int) $lock['acquired'] !== 1) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Account deletion is already in progress.'];
    }

    // A tenant that is still being provisioned must not be deleted underneath the
    // background worker. This lock is held by this connection until the request ends,
    // which covers the whole deletion; the worker, if it starts meanwhile, finds the
    // tenant busy and then finds the row gone.
    $prov_lock = $pdo->prepare("SELECT GET_LOCK(CONCAT('hoaph_provision_', ?), 5)");
    $prov_lock->execute([$tenant_id]);
    if ((int) $prov_lock->fetchColumn() !== 1) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Your HOA is still being set up. Please try again in a minute.'];
    }

    // ── Check for active subscriptions ───────────────────────────────────────
    $sub_stmt = $pdo->prepare(
        "SELECT id, status FROM saas_subscriptions
         WHERE tenant_id = ? AND status IN ('trialing', 'active', 'past_due')
         LIMIT 1"
    );
    $sub_stmt->execute([$tenant_id]);
    $active_sub = $sub_stmt->fetch();

    if ($active_sub) {
        http_response_code(409);
        $status_label = $active_sub['status'] === 'past_due' ? 'past due' : $active_sub['status'];
        return [
            'status'  => 'error',
            'message' => "You have an {$status_label} subscription. Please cancel your subscription first before deleting your account.",
        ];
    }

    // ── Fetch tenant info for cleanup ────────────────────────────────────────
    $t_stmt = $pdo->prepare('SELECT slug, db_name, db_user FROM saas_tenants WHERE id = ? LIMIT 1');
    $t_stmt->execute([$tenant_id]);
    $tenant = $t_stmt->fetch();

    if (!$tenant) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Tenant not found.'];
    }

    $slug    = $tenant['slug'];
    $db_name = $tenant['db_name'];
    $db_user = $tenant['db_user'];

    // ── Begin cleanup ────────────────────────────────────────────────────────
    // 1. Drop tenant database and MySQL user (requires root-level PDO)
    try {
        $cfg      = require '/etc/hoaph-saas/config.php';
        $root_pdo = new \PDO(
            'mysql:host=' . ($cfg['db_host'] ?? 'localhost') . ';charset=utf8mb4',
            $cfg['db_user'] ?? 'root',
            $cfg['db_pass'] ?? '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        if ($db_name !== '' && $db_name !== null) {
            // Validate db_name is safe (only alphanumeric + underscore)
            $safe_db = preg_replace('/[^a-zA-Z0-9_]/', '', $db_name);
            if ($safe_db === $db_name) {
                $root_pdo->exec("DROP DATABASE IF EXISTS `{$safe_db}`");
            }
        }

        if ($db_user !== '' && $db_user !== null) {
            // Validate db_user is safe
            $safe_user = preg_replace('/[^a-zA-Z0-9_]/', '', $db_user);
            if ($safe_user === $db_user) {
                // Use prepared-like approach: DROP USER is not parameterizable
                $root_pdo->exec("DROP USER IF EXISTS `{$safe_user}`@`localhost`");
                $root_pdo->exec('FLUSH PRIVILEGES');
            }
        }
    } catch (\Exception $e) {
        error_log('Account deletion: DB/user drop failed for tenant_id=' . $tenant_id . ': ' . $e->getMessage());
        // Continue with rest of cleanup even if DB drop fails
    }

    // 2. Remove tenant config file
    $safe_slug_fs = preg_replace('/[^a-z0-9_-]/', '', $slug);
    $config_path  = '/etc/hoaph-saas/tenants/hoaph_' . preg_replace('/[^a-z0-9]/', '_', $safe_slug_fs) . '.php';
    $real_cfg = realpath($config_path);
    if ($real_cfg !== false && str_starts_with($real_cfg, '/etc/hoaph-saas/tenants/')) {
        if (!unlink($real_cfg)) {
            error_log('Account deletion: Failed to remove config file: ' . $real_cfg . ' for tenant_id=' . $tenant_id . ' (slug=' . $slug . '). Manual cleanup required.');
        }
    } elseif ($real_cfg === false && file_exists($config_path)) {
        // realpath() returns false if the file doesn't exist, but also if there's a permissions issue
        error_log('Account deletion: realpath() failed for config path: ' . $config_path . ' for tenant_id=' . $tenant_id . '. File may still exist. Manual cleanup required.');
    }

    // 3. Remove tenant upload directory
    $uploads_dir = '/var/www/hoaph-data/' . $safe_slug_fs;
    if (is_dir($uploads_dir)) {
        recursive_rmdir($uploads_dir);
    }

    // 4. Delete all SaaS DB rows for this tenant (order matters for FK constraints)
    $pdo->beginTransaction();
    try {
        // First, collect user IDs and emails for this tenant (needed for tables without tenant_id)
        $user_stmt = $pdo->prepare('SELECT id, email FROM saas_users WHERE tenant_id = ? AND COALESCE(is_platform_admin, 0) = 0');
        $user_stmt->execute([$tenant_id]);
        $tenant_users = $user_stmt->fetchAll(\PDO::FETCH_ASSOC);
        $user_ids = array_column($tenant_users, 'id');
        $user_emails = array_column($tenant_users, 'email');

        // Delete from tables that reference user_id (no tenant_id column)
        if (!empty($user_ids)) {
            $placeholders = implode(',', array_fill(0, count($user_ids), '?'));
            $pdo->prepare("DELETE FROM saas_email_verifications WHERE user_id IN ({$placeholders})")->execute($user_ids);
            $pdo->prepare("DELETE FROM saas_password_resets WHERE user_id IN ({$placeholders})")->execute($user_ids);
        }

        // Delete login attempts by email (no tenant_id column)
        if (!empty($user_emails)) {
            $placeholders = implode(',', array_fill(0, count($user_emails), '?'));
            $pdo->prepare("DELETE FROM saas_login_attempts WHERE email IN ({$placeholders})")->execute($user_emails);
        }

        // Delete from tables that have tenant_id
        $tables_with_tenant_id = [
            'saas_refunds',
            'saas_payments',
            'saas_invoices',
            'saas_subscriptions',
            'saas_payment_methods',
            'saas_users',
        ];
        foreach ($tables_with_tenant_id as $table) {
            if (!preg_match('/^[a-z_]+$/', $table)) {
                throw new \RuntimeException('Invalid table name in cleanup: ' . $table);
            }
            if ($table === 'saas_users') {
                $pdo->prepare('DELETE FROM saas_users WHERE tenant_id = ? AND COALESCE(is_platform_admin, 0) = 0')->execute([$tenant_id]);
                continue;
            }
            $pdo->prepare("DELETE FROM `{$table}` WHERE tenant_id = ?")->execute([$tenant_id]);
        }
        $pdo->prepare('DELETE FROM saas_tenants WHERE id = ?')->execute([$tenant_id]);
        $pdo->commit();
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log('Account deletion: DB row cleanup failed for tenant_id=' . $tenant_id . ': ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Account deletion failed. Please contact support.'];
    }

    // 5. Release advisory lock and destroy session
    $pdo->prepare("SELECT RELEASE_LOCK(CONCAT('delete_tenant_', ?))")->execute([$tenant_id]);

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();

    return ['status' => 'success', 'message' => 'Your account has been permanently deleted.'];
}

/**
 * Recursively remove a directory and all its contents.
 *
 * @param string $dir Absolute directory path
 * @return void
 */
function recursive_rmdir(string $dir): void
{
    $real = realpath($dir);
    $base = '/var/www/hoaph-data';
    if ($real === false || !str_starts_with($real, $base . '/')) {
        error_log('recursive_rmdir: refused to delete path outside base: ' . $dir);
        return;
    }
    if (!is_dir($real)) {
        return;
    }
    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($dir);
}

// ─────────────────────────────────────────────────────────────────────────────
// Portal publish / unpublish
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Get the current portal_enabled status for a tenant.
 *
 * @param PDO $pdo       SaaS DB connection
 * @param int $tenant_id Authenticated tenant ID
 * @return array{ status: string, data?: array{ portal_enabled: bool, instance_url: string }, message?: string }
 */
function handle_saas_get_portal_status(PDO $pdo, int $tenant_id): array
{
    // Get tenant slug and instance_url
    $stmt = $pdo->prepare('SELECT slug, instance_url, status FROM saas_tenants WHERE id = ? LIMIT 1');
    $stmt->execute([$tenant_id]);
    $tenant = $stmt->fetch();

    if (!$tenant) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Tenant not found.'];
    }

    // Only active tenants have a portal to toggle
    if ($tenant['status'] !== 'active') {
        return [
            'status' => 'success',
            'data'   => [
                'portal_enabled' => false,
                'instance_url'   => $tenant['instance_url'] ?? '',
                'can_toggle'     => false,
                'reason'         => 'Your account must be active to manage the portal.',
            ],
        ];
    }

    $t_pdo = get_tenant_db_connection($tenant['slug']);
    if (!$t_pdo) {
        return [
            'status' => 'success',
            'data'   => [
                'portal_enabled' => false,
                'instance_url'   => $tenant['instance_url'] ?? '',
                'can_toggle'     => false,
                'reason'         => 'Unable to connect to your HOA database.',
            ],
        ];
    }

    // Read portal_enabled from tenant settings (default: '1' — published)
    $s_stmt = $t_pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'portal_enabled' LIMIT 1");
    $s_stmt->execute();
    $row = $s_stmt->fetch();
    $portal_enabled = $row ? ($row['setting_value'] === '1') : true; // Default on if not set

    return [
        'status' => 'success',
        'data'   => [
            'portal_enabled' => $portal_enabled,
            'instance_url'   => $tenant['instance_url'] ?? '',
            'can_toggle'     => true,
        ],
    ];
}

/**
 * Toggle portal_enabled setting in the tenant's own database.
 *
 * @param PDO   $pdo       SaaS DB connection
 * @param int   $tenant_id Authenticated tenant ID
 * @param array $data      { enabled: bool }
 * @return array{ status: string, data?: array{ portal_enabled: bool }, message?: string }
 */
function handle_saas_toggle_portal(PDO $pdo, int $tenant_id, array $data): array
{
    $enabled = isset($data['enabled']) ? (bool) $data['enabled'] : null;
    if ($enabled === null) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'The "enabled" field is required.'];
    }

    // Get tenant info
    $stmt = $pdo->prepare('SELECT slug, status FROM saas_tenants WHERE id = ? LIMIT 1');
    $stmt->execute([$tenant_id]);
    $tenant = $stmt->fetch();

    if (!$tenant) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Tenant not found.'];
    }

    if ($tenant['status'] !== 'active') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Your account must be active to manage the portal.'];
    }

    $t_pdo = get_tenant_db_connection($tenant['slug']);
    if (!$t_pdo) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Unable to connect to your HOA database.'];
    }

    $value = $enabled ? '1' : '0';

    // Upsert portal_enabled setting
    $t_pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('portal_enabled', ?)
         ON DUPLICATE KEY UPDATE setting_value = ?"
    )->execute([$value, $value]);

    $label = $enabled ? 'published' : 'unpublished';
    return [
        'status' => 'success',
        'data'   => ['portal_enabled' => $enabled],
        'message' => "Your HOA portal has been {$label}.",
    ];
}

/**
 * Change the logged-in user's password (requires the current password).
 *
 * @param array $data {current_password: string, new_password: string, confirm_password: string}
 */
function handle_saas_change_password(PDO $pdo, int $user_id, array $data): array
{
    $current = (string) ($data['current_password'] ?? '');
    $new     = (string) ($data['new_password'] ?? '');
    $confirm = (string) ($data['confirm_password'] ?? '');

    if ($current === '' || $new === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Current and new password are required.'];
    }
    if (strlen($new) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Your new password must be at least 8 characters.'];
    }
    if ($new !== $confirm) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'New password and confirmation do not match.'];
    }

    $stmt = $pdo->prepare('SELECT password_hash FROM saas_users WHERE id = ? LIMIT 1');
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($current, $row['password_hash'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Your current password is incorrect.'];
    }
    if (password_verify($new, $row['password_hash'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Your new password must be different from the current one.'];
    }

    $hash = password_hash($new, PASSWORD_BCRYPT);
    $pdo->prepare('UPDATE saas_users SET password_hash = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$hash, $user_id]);

    return ['status' => 'success', 'message' => 'Your password has been updated.'];
}

/**
 * Update the logged-in user's display name.
 *
 * @param array $data {full_name: string}
 */
function handle_saas_update_profile(PDO $pdo, int $user_id, int $tenant_id, array $data): array
{
    $full_name = trim((string) ($data['full_name'] ?? ''));
    if ($full_name === '' || strlen($full_name) < 2 || strlen($full_name) > 200) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please enter a name between 2 and 200 characters.'];
    }

    $pdo->prepare('UPDATE saas_users SET full_name = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?')
        ->execute([$full_name, $user_id, $tenant_id]);

    return ['status' => 'success', 'message' => 'Your profile has been updated.', 'data' => ['full_name' => $full_name]];
}

/**
 * Request a change of the account (login/billing) email. Sends a confirmation
 * link to the NEW address; the switch only happens once that link is confirmed,
 * so a typo can never lock the user out.
 *
 * @param array $data {new_email: string, current_password: string}
 */
function handle_saas_request_email_change(PDO $pdo, int $user_id, int $tenant_id, array $data): array
{
    $new_email = strtolower(trim((string) ($data['new_email'] ?? '')));
    $password  = (string) ($data['current_password'] ?? '');

    if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please enter a valid email address.'];
    }

    $stmt = $pdo->prepare('SELECT full_name, email, password_hash FROM saas_users WHERE id = ? LIMIT 1');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    if (!$user) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'User not found.'];
    }
    if (!password_verify($password, $user['password_hash'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Your password is incorrect.'];
    }
    if (strtolower($user['email']) === $new_email) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'That is already your current email.'];
    }

    // Email is globally unique — reject if taken by anyone else.
    $dupe = $pdo->prepare('SELECT id FROM saas_users WHERE email = ? AND id <> ? LIMIT 1');
    $dupe->execute([$new_email, $user_id]);
    if ($dupe->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'That email is already in use by another account.'];
    }

    $token      = bin2hex(random_bytes(32));
    $ttl_hours  = defined('SAAS_EMAIL_CHANGE_TTL_HOURS') ? (int) SAAS_EMAIL_CHANGE_TTL_HOURS : 24;
    $expires_ts = time() + $ttl_hours * 3600;
    $expires    = date('Y-m-d H:i:s', $expires_ts);
    $pdo->prepare(
        'UPDATE saas_users SET pending_email = ?, pending_email_token = ?, pending_email_expires = ?, updated_at = NOW() WHERE id = ?'
    )->execute([$new_email, $token, $expires, $user_id]);

    $sent = false;
    if (function_exists('send_email_change_confirmation')) {
        $sent = send_email_change_confirmation($new_email, (string) $user['full_name'], $token, $expires_ts);
    }

    return [
        'status'  => 'success',
        'message' => $sent
            ? 'We sent a confirmation link to ' . $new_email . '. Click it to finish changing your email.'
            : 'We saved your request, but the confirmation email could not be sent. Please try again later.',
    ];
}

/**
 * Confirm an email change via the token from the confirmation link (public).
 *
 * @param array $data {token: string}
 */
function handle_saas_confirm_email_change(PDO $pdo, array $data): array
{
    $token = trim((string) ($data['token'] ?? ''));
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid or missing confirmation token.'];
    }

    $stmt = $pdo->prepare(
        'SELECT id, pending_email, pending_email_expires FROM saas_users WHERE pending_email_token = ? LIMIT 1'
    );
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user || empty($user['pending_email'])) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'This confirmation link is invalid or has already been used.'];
    }
    if (strtotime($user['pending_email_expires']) < time()) {
        http_response_code(410);
        return ['status' => 'error', 'message' => 'This confirmation link has expired. Please request the change again.'];
    }

    // Final uniqueness check (someone may have taken it since the request).
    $dupe = $pdo->prepare('SELECT id FROM saas_users WHERE email = ? AND id <> ? LIMIT 1');
    $dupe->execute([$user['pending_email'], (int) $user['id']]);
    if ($dupe->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'That email is now in use by another account.'];
    }

    $pdo->prepare(
        'UPDATE saas_users
            SET email = ?, email_normalized = IF(is_platform_admin = 1, NULL, ?),
                is_email_verified = 1, email_verified_at = NOW(),
                pending_email = NULL, pending_email_token = NULL, pending_email_expires = NULL,
                updated_at = NOW()
          WHERE id = ?'
    )->execute([$user['pending_email'], saas_normalize_email((string) $user['pending_email']), (int) $user['id']]);

    return ['status' => 'success', 'message' => 'Your email has been updated. Please use it the next time you sign in.'];
}

/**
 * Stream the tenant's full payment history as a CSV download, then exit.
 * On error, returns a normal JSON error array.
 */
function handle_saas_export_payments(PDO $pdo, int $tenant_id): array
{
    $stmt = $pdo->prepare(
        'SELECT p.id, p.amount, p.currency, p.payment_method, p.status, p.gateway_payment_id,
                p.paid_at, p.created_at,
                i.invoice_number, i.property_count, i.billing_period_start, i.billing_period_end
         FROM saas_payments p
         LEFT JOIN saas_invoices i ON i.id = p.invoice_id
         WHERE p.tenant_id = ?
         ORDER BY p.created_at DESC'
    );
    $stmt->execute([$tenant_id]);
    $rows = $stmt->fetchAll();

    $out = fopen('php://temp', 'r+');
    fputcsv($out, ['Date', 'Reference No', 'Invoice No', 'Amount', 'Currency', 'Properties Covered', 'Billing Period', 'Method', 'Status']);
    foreach ($rows as $r) {
        $ref = $r['gateway_payment_id'] ?: ('PAY-' . str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT));
        $period = ($r['billing_period_start'] && $r['billing_period_end'])
            ? $r['billing_period_start'] . ' to ' . $r['billing_period_end'] : '';
        fputcsv($out, [
            $r['paid_at'] ?: $r['created_at'],
            $ref,
            $r['invoice_number'] ?? '',
            number_format((float) $r['amount'], 2, '.', ''),
            $r['currency'] ?: 'PHP',
            $r['property_count'] !== null ? (int) $r['property_count'] : '',
            $period,
            $r['payment_method'] ?? '',
            $r['status'] ?? '',
        ]);
    }
    rewind($out);
    $csv = stream_get_contents($out);
    fclose($out);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hoaph-payment-history.csv"');
    header('Content-Length: ' . strlen($csv));
    header('Cache-Control: private, no-store');
    echo $csv;
    exit;
}
