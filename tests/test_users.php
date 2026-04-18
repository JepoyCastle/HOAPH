<?php
declare(strict_types=1);

/**
 * Test suite: Users — CRUD, Password, OTP Toggle, Profile, Unlock.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_users.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
echo "=== PATCH: Adding users extra columns ===\n";
$extra_cols = [
    'custom_permissions' => "JSON DEFAULT NULL",
    'must_change_password' => "TINYINT(1) DEFAULT 0",
    'status' => "VARCHAR(20) DEFAULT 'active'",
    'password_changed_at' => "DATETIME DEFAULT NULL",
    'login_count' => "INT DEFAULT 0",
    'last_login_at' => "DATETIME DEFAULT NULL",
    'failed_login_attempts' => "INT DEFAULT 0",
    'phone' => "VARCHAR(50) DEFAULT NULL",
    'password' => "VARCHAR(255) DEFAULT NULL",
];
foreach ($extra_cols as $col => $def) {
    $exists = $pdo->query("SHOW COLUMNS FROM users LIKE '{$col}'")->fetchAll();
    if (empty($exists)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/users.php';

$ADMIN = 1;
$VIEWER = 3;

// ═══════════════════════════════════════════════════════════════════════════════
// 1. CRUD – HAPPY PATH
// ═══════════════════════════════════════════════════════════════════════════════
echo "── 1. CRUD – Happy Path ────────────────────────────────────────\n";

// Read
$r = handle_get_users($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get users');
assert_true(count($r['data']) >= 3, 'Has seeded users');

// Create user
$r = handle_save_user($pdo, [
    'username'   => 'newuser',
    'first_name' => 'New',
    'last_name'  => 'User',
    'email'      => 'newuser@test.com',
    'role'       => 'staff',
    'password'   => 'SecureP@ss1',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create user');

$new_user_id = (int)$pdo->query("SELECT id FROM users WHERE username = 'newuser'")->fetchColumn();
assert_true($new_user_id > 0, 'New user created in DB');

// Update user
$r = handle_save_user($pdo, [
    'id'         => $new_user_id,
    'username'   => 'newuser',
    'first_name' => 'Updated',
    'last_name'  => 'User',
    'email'      => 'updated@test.com',
    'role'       => 'staff',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update user');

// Delete user
$r = handle_delete_user($pdo, ['id' => $new_user_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete user');

// ═══════════════════════════════════════════════════════════════════════════════
// 2. OTP TOGGLE
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. OTP Toggle ───────────────────────────────────────────────\n";

$r = handle_toggle_user_otp($pdo, ['user_id' => $VIEWER, 'enable' => true], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Enable OTP');

$otp = (int)$pdo->query("SELECT otp_enabled FROM users WHERE id = {$VIEWER}")->fetchColumn();
assert_eq(1, $otp, 'OTP is enabled');

$r = handle_toggle_user_otp($pdo, ['user_id' => $VIEWER, 'enable' => false], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Disable OTP');

// ═══════════════════════════════════════════════════════════════════════════════
// 3. UNLOCK USER
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Unlock User ──────────────────────────────────────────────\n";

$pdo->exec("UPDATE users SET failed_login_attempts = 5, locked_until = '2099-12-31' WHERE id = {$VIEWER}");
$r = handle_unlock_user($pdo, ['user_id' => $VIEWER], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Unlock user');

$row = $pdo->query("SELECT failed_login_attempts, locked_until FROM users WHERE id = {$VIEWER}")->fetch();
assert_eq(0, (int)$row['failed_login_attempts'], 'Failed login attempts reset');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. PASSWORD RESET
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Password Reset ───────────────────────────────────────────\n";

$r = handle_reset_user_password($pdo, ['user_id' => $VIEWER, 'new_password' => 'NewP@ss123'], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Reset password');

// Verify new password works (column is 'password' not 'password_hash')
$hash = $pdo->query("SELECT password FROM users WHERE id = {$VIEWER}")->fetchColumn();
assert_true(password_verify('NewP@ss123', $hash), 'New password hash is valid');

// ═══════════════════════════════════════════════════════════════════════════════
// 5. CHANGE PASSWORD (Self)
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 5. Change Password (Self) ────────────────────────────────────\n";

$r = handle_change_password($pdo, [
    'current_password'  => 'NewP@ss123',
    'new_password'      => 'EvenBetter@1',
    'confirm_password'  => 'EvenBetter@1',
], $VIEWER, 'viewer', true);
assert_eq('success', $r['status'], 'Change own password');

// ═══════════════════════════════════════════════════════════════════════════════
// 6. VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 6. Validation ───────────────────────────────────────────────\n";

// Duplicate username
$r = handle_save_user($pdo, [
    'username'   => 'admin',
    'first_name' => 'Dupe',
    'last_name'  => 'Test',
    'role'       => 'viewer',
    'password'   => 'Test123!',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Duplicate username rejected');

// Can't delete self
$r = handle_delete_user($pdo, ['id' => $ADMIN], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Cannot delete self');

// Change password with wrong current
$r = handle_change_password($pdo, [
    'current_password' => 'WrongPassword',
    'new_password'     => 'Whatever1!',
    'confirm_password' => 'Whatever1!',
], $VIEWER, 'viewer', true);
assert_eq('error', $r['status'], 'Wrong current password rejected');
