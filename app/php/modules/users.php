<?php
declare(strict_types=1);

/**
 * Users module.
 *
 * User management: CRUD, password operations, profile, avatar, OTP toggle.
 */

/**
 * Get all users (excluding password hash).
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_users(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        return ['status' => 'error', 'message' => 'You do not have permission to perform this action.'];
    }
    $stmt = $pdo->query(
        "SELECT id, username, first_name, last_name, email, phone, avatar, role,
                custom_permissions, status, otp_enabled, must_change_password,
                last_login_at, login_count, created_at
         FROM users ORDER BY last_name, first_name"
    );
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($users as &$u) {
        $u['custom_permissions'] = $u['custom_permissions'] ? json_decode($u['custom_permissions'], true) : null;
    }
    return ['status' => 'success', 'data' => $users];
}

/**
 * Save (insert/update) a user account.
 *
 * @return array{status: string, message: string}
 */
function handle_save_user(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id       = $data['id'] ?? null;
    $username = $data['username'] ?? '';

    // Username uniqueness check
    $check = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
    $check->execute([$username, $id ?: 0]);
    if ($check->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Username already exists.'];
    }

    // Email uniqueness check
    $email = trim($data['email'] ?? '');
    if (!empty($email)) {
        $ck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $ck->execute([$email, $id ?: 0]);
        if ($ck->fetch()) {
            http_response_code(409);
            return ['status' => 'error', 'message' => 'Email already in use.'];
        }
    }

    // ── Privilege guard (C2) ────────────────────────────────────────────────
    // Only superadmins may assign the superadmin role, modify an existing
    // superadmin account, or grant custom permissions. Without this, any caller
    // that passes the users_edit gate (e.g. an 'admin') could escalate an
    // account — including their own — to superadmin or arbitrary permissions.
    $requestedRole = $data['role'] ?? 'staff';
    if ($role !== 'superadmin') {
        if ($requestedRole === 'superadmin') {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Only a superadmin can assign the superadmin role.'];
        }
        if ($id) {
            $cur = $pdo->prepare("SELECT role FROM users WHERE id = ?");
            $cur->execute([(int)$id]);
            if ($cur->fetchColumn() === 'superadmin') {
                http_response_code(403);
                return ['status' => 'error', 'message' => 'Only a superadmin can modify a superadmin account.'];
            }
        }
        if (!empty($data['custom_permissions'])) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Only a superadmin can assign custom permissions.'];
        }
    }

    $customPerms = isset($data['custom_permissions']) ? json_encode($data['custom_permissions']) : null;

    $params = [
        ':username'           => $username,
        ':first_name'         => mb_strtoupper(trim($data['first_name'] ?? ''), 'UTF-8'),
        ':last_name'          => mb_strtoupper(trim($data['last_name'] ?? ''), 'UTF-8'),
        ':email'              => $email ?: null,
        ':phone'              => trim($data['phone'] ?? '') ?: null,
        ':role'               => $data['role'] ?? 'staff',
        ':status'             => $data['status'] ?? 'active',
        ':custom_permissions' => $customPerms,
        ':otp_enabled'        => !empty($data['otp_enabled']) ? 1 : 0,
    ];

    if ($id) {
        $setClauses = "username=:username, first_name=:first_name, last_name=:last_name,
                       email=:email, phone=:phone, role=:role, status=:status,
                       custom_permissions=:custom_permissions, otp_enabled=:otp_enabled";

        if (!empty($data['password'])) {
            $setClauses .= ", password=:password, password_changed_at=NOW()";
            $params[':password'] = password_hash($data['password'], PASSWORD_DEFAULT);
            if ($role === 'superadmin') {
                $setClauses .= ", must_change_password=:must_change_password";
                $params[':must_change_password'] = !empty($data['force_password_change']) ? 1 : 0;
            } else {
                $setClauses .= ", must_change_password=0";
            }
        }

        if ($role === 'superadmin' && !empty($data['force_password_change']) && empty($data['password'])) {
            $setClauses .= ", must_change_password=1";
        }

        $params[':id'] = (int)$id;
        $pdo->prepare("UPDATE users SET {$setClauses} WHERE id=:id")->execute($params);
    } else {
        if (empty($data['password'])) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Password is required for new users.'];
        }
        $params[':password']             = password_hash($data['password'], PASSWORD_DEFAULT);
        $params[':must_change_password'] = 1;
        $sql = "INSERT INTO users (username, first_name, last_name, email, phone, role, status,
                password, custom_permissions, otp_enabled, must_change_password, password_changed_at)
                VALUES (:username, :first_name, :last_name, :email, :phone, :role, :status,
                :password, :custom_permissions, :otp_enabled, :must_change_password, NOW())";
        $pdo->prepare($sql)->execute($params);

        // Welcome email for new users
        if (!empty($email)) {
            try {
                $body = "<h2>Welcome</h2><p>Hello {$data['first_name']},</p>
                    <p>An account has been created for you.</p>
                    <p><strong>Username:</strong> {$username}<br>
                    <strong>Role:</strong> " . ucfirst($data['role'] ?? 'staff') . "</p>
                    <p><strong>You will be asked to change your password on first login.</strong></p>";
                send_notification_email($pdo, 'Welcome - Your Account Has Been Created', $body, [
                    'email' => $email,
                    'name' => trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')),
                ]);
            } catch (\Exception $e) {
                error_log("Welcome email failed for user {$username}: " . $e->getMessage());
            }
        }
    }

    log_action($pdo, $user_id, 'USER_SAVE', "Saved user: {$username}" . ($id ? ' (update)' : ' (new)'));

    // Update session permissions if user edited their own account
    if ($id && (int)$id === $user_id && isset($data['custom_permissions'])) {
        $_SESSION['custom_permissions'] = $data['custom_permissions'];
    }

    return ['status' => 'success', 'message' => 'User saved successfully.'];
}

/**
 * Delete a user (or deactivate if they have payment records).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_user(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $delId = (int)($data['id'] ?? 0);
    if ($delId === $user_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'You cannot delete your own account.'];
    }

    $stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $stmt->execute([$delId]);
    $delUser = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$delUser) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'User not found.'];
    }

    // Check if user has payment records
    $chk = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE processed_by_user_id = ?");
    $chk->execute([$delId]);

    if ((int)$chk->fetchColumn() > 0) {
        $pdo->prepare("UPDATE users SET status = 'inactive' WHERE id = ?")->execute([$delId]);
        log_action($pdo, $user_id, 'USER_DEACTIVATE', "Deactivated user: {$delUser['username']} (has payment records)");
        return ['status' => 'success', 'message' => 'User deactivated (has associated payment records and cannot be fully deleted).'];
    }

    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$delId]);
    log_action($pdo, $user_id, 'USER_DELETE', "Deleted user: {$delUser['username']}");
    return ['status' => 'success', 'message' => 'User deleted successfully.'];
}

/**
 * Toggle OTP for a user.
 *
 * @return array{status: string, message: string}
 */
function handle_toggle_user_otp(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $uid    = (int)($data['user_id'] ?? 0);
    $enable = !empty($data['enable']);
    // Privilege guard (C2): only a superadmin may alter a superadmin's OTP,
    // so a non-superadmin holding users_edit cannot weaken a superadmin's MFA.
    if ($role !== 'superadmin') {
        $cur = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $cur->execute([$uid]);
        if ($cur->fetchColumn() === 'superadmin') {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Only a superadmin can modify a superadmin account.'];
        }
    }
    $pdo->prepare("UPDATE users SET otp_enabled = ? WHERE id = ?")->execute([$enable ? 1 : 0, $uid]);
    log_action($pdo, $user_id, 'USER_OTP_TOGGLE', ($enable ? 'Enabled' : 'Disabled') . " OTP for user ID: {$uid}");
    return ['status' => 'success', 'message' => 'OTP ' . ($enable ? 'enabled' : 'disabled') . '.'];
}

/**
 * Unlock a locked user account.
 *
 * @return array{status: string, message: string}
 */
function handle_unlock_user(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $uid = (int)($data['user_id'] ?? 0);
    // Privilege guard (C2): only a superadmin may clear a superadmin's lockout,
    // so a non-superadmin holding users_edit cannot defeat brute-force lockout on it.
    if ($role !== 'superadmin') {
        $cur = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $cur->execute([$uid]);
        if ($cur->fetchColumn() === 'superadmin') {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Only a superadmin can modify a superadmin account.'];
        }
    }
    $pdo->prepare("UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?")->execute([$uid]);
    log_action($pdo, $user_id, 'USER_UNLOCK', "Unlocked user ID: {$uid}");
    return ['status' => 'success', 'message' => 'User account unlocked.'];
}

/**
 * Reset a user's password (superadmin only, forces password change).
 *
 * @return array{status: string, message: string}
 */
function handle_reset_user_password(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $uid   = (int)($data['user_id'] ?? 0);
    $newPw = $data['new_password'] ?? '';
    if (empty($newPw) || strlen($newPw) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Password must be at least 8 characters.'];
    }

    $pdo->prepare("UPDATE users SET password = ?, must_change_password = 1, password_changed_at = NOW() WHERE id = ?")
        ->execute([password_hash($newPw, PASSWORD_DEFAULT), $uid]);
    log_action($pdo, $user_id, 'USER_PASSWORD_RESET', "Admin reset password for user ID: {$uid}");

    return ['status' => 'success', 'message' => 'Password reset. User will be prompted to change it on next login.'];
}

/**
 * Bulk update users (status or role).
 *
 * @return array{status: string, message: string}
 */
function handle_bulk_update_users(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $ids   = $data['ids'] ?? [];
    $field = $data['field'] ?? '';
    $value = $data['value'] ?? '';

    // Self-protection: cannot deactivate own account
    if (in_array($user_id, array_map('intval', $ids)) && $field === 'status' && $value === 'inactive') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'You cannot make your own account inactive.'];
    }

    $result = bulk_update_by_ids($pdo, 'users', $ids, $field, $value, ['status', 'role']);
    if ($result['status'] === 'success') {
        log_action($pdo, $user_id, 'BULK_USER_UPDATE', "Updated {$field} for " . count($ids) . " users.");
    }
    return $result;
}

/**
 * Change own password.
 *
 * @return array{status: string, message: string}
 */
function handle_change_password(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $currentPw = $data['current_password'] ?? '';
    $newPw     = $data['new_password'] ?? '';
    $confirmPw = $data['confirm_password'] ?? '';

    if (empty($currentPw) || empty($newPw) || empty($confirmPw)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'All fields are required.'];
    }
    if (strlen($newPw) < 8) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Password must be at least 8 characters.'];
    }
    if ($newPw !== $confirmPw) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'New passwords do not match.'];
    }

    $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || !password_verify($currentPw, $user['password'])) {
        http_response_code(401);
        return ['status' => 'error', 'message' => 'Incorrect current password.'];
    }

    $pdo->prepare("UPDATE users SET password = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?")
        ->execute([password_hash($newPw, PASSWORD_DEFAULT), $user_id]);
    log_action($pdo, $user_id, 'PASSWORD_CHANGE', "User changed their own password.");

    return ['status' => 'success', 'message' => 'Password changed successfully.'];
}

/**
 * Update own profile details.
 *
 * @return array{status: string, message: string, user?: array}
 */
function handle_update_profile(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $newUsername = $data['username'] ?? '';
    $newEmail   = trim($data['email'] ?? '');
    $newPhone   = trim($data['phone'] ?? '');
    $newFirst   = trim($data['first_name'] ?? '');
    $newLast    = trim($data['last_name'] ?? '');

    if (!empty($newUsername)) {
        $check = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
        $check->execute([$newUsername, $user_id]);
        if ($check->fetch()) {
            http_response_code(409);
            return ['status' => 'error', 'message' => 'Username already exists.'];
        }
    }
    if (!empty($newEmail)) {
        $ck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $ck->execute([$newEmail, $user_id]);
        if ($ck->fetch()) {
            http_response_code(409);
            return ['status' => 'error', 'message' => 'Email already in use.'];
        }
    }

    $pdo->prepare(
        "UPDATE users SET username = COALESCE(NULLIF(?, ''), username),
         first_name = COALESCE(NULLIF(?, ''), first_name),
         last_name = COALESCE(NULLIF(?, ''), last_name),
         email = ?, phone = ? WHERE id = ?"
    )->execute([$newUsername, $newFirst, $newLast, $newEmail ?: null, $newPhone ?: null, $user_id]);

    if (!empty($newUsername)) {
        $_SESSION['username'] = $newUsername;
    }
    if (!empty($newFirst)) {
        $_SESSION['first_name'] = $newFirst;
    }
    if (!empty($newLast)) {
        $_SESSION['last_name'] = $newLast;
    }

    log_action($pdo, $user_id, 'PROFILE_UPDATE', "User updated their profile.");

    $stmt = $pdo->prepare(
        "SELECT id, username, first_name, last_name, email, phone, avatar, role, custom_permissions, otp_enabled
         FROM users WHERE id = ?"
    );
    $stmt->execute([$user_id]);
    $updated = $stmt->fetch(PDO::FETCH_ASSOC);
    $updated['custom_permissions'] = $updated['custom_permissions'] ? json_decode($updated['custom_permissions'], true) : null;

    return ['status' => 'success', 'message' => 'Profile updated.', 'user' => $updated];
}

/**
 * Upload user avatar.
 *
 * @return array{status: string, message: string, avatar?: string}
 */
function handle_upload_avatar(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!isset($_FILES['avatar'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No file uploaded.'];
    }

    $targetUserId = (int)($_POST['user_id'] ?? $user_id);
    if ($targetUserId !== $user_id && !in_array($role, ['admin', 'superadmin'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $upload = validate_and_upload_file('avatar', allowed_image_mimes(), 'avatars', "avatar_{$targetUserId}_", 2 * 1024 * 1024);
    if ($upload['status'] !== 'success') {
        http_response_code(400);
        return $upload;
    }

    // Delete old avatar
    $old = $pdo->prepare("SELECT avatar FROM users WHERE id = ?");
    $old->execute([$targetUserId]);
    $oldAvatar = $old->fetchColumn();
    if ($oldAvatar) {
        delete_uploaded_file($oldAvatar);
    }

    $pdo->prepare("UPDATE users SET avatar = ? WHERE id = ?")->execute([$upload['path'], $targetUserId]);
    log_action($pdo, $user_id, 'AVATAR_UPLOAD', "Uploaded avatar for user ID: {$targetUserId}");
    return ['status' => 'success', 'message' => 'Avatar uploaded.', 'avatar' => $upload['path']];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_remove_avatar(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $targetUserId = (int)($data['user_id'] ?? $user_id);
    if ($targetUserId !== $user_id && !in_array($role, ['admin', 'superadmin'], true) && !$granted) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $s = $pdo->prepare("SELECT avatar FROM users WHERE id = ?");
    $s->execute([$targetUserId]);
    $old = $s->fetchColumn();
    if ($old) {
        delete_uploaded_file($old);
    }
    $pdo->prepare("UPDATE users SET avatar = NULL WHERE id = ?")->execute([$targetUserId]);
    log_action($pdo, $user_id, 'AVATAR_REMOVE', "Removed avatar for user ID: {$targetUserId}");
    return ['status' => 'success', 'message' => 'Avatar removed.'];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_force_change_password(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $s = $pdo->prepare("SELECT must_change_password, password_changed_at FROM users WHERE id = ?");
    $s->execute([$user_id]);
    $user = $s->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return ['status' => 'error', 'message' => 'User not found.'];
    }
    $must_change = (bool)$user['must_change_password'];
    $password_age_days = $user['password_changed_at']
        ? (int)((time() - strtotime($user['password_changed_at'])) / 86400)
        : 999;
    if (!$must_change && $password_age_days <= 60) {
        return ['status' => 'error', 'message' => 'Password change not required.'];
    }

    $new_password = $data['new_password'] ?? '';
    if (strlen($new_password) < 8) {
        return ['status' => 'error', 'message' => 'Password must be at least 8 characters.'];
    }
    $hash = password_hash($new_password, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE users SET password = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?")
        ->execute([$hash, $user_id]);
    log_action($pdo, $user_id, 'FORCE_CHANGE_PASSWORD', "User force-changed their password.");
    return ['status' => 'success', 'message' => 'Password updated successfully.'];
}
