<?php
declare(strict_types=1);

/**
 * Test suite: Users, Settings, Dashboard, Reports, Guard Accounts,
 *             Communications, Tenants, Tenant Management, Products, Discounts.
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_admin.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// Load modules under test
require_once __DIR__ . '/../php/modules/users.php';
require_once __DIR__ . '/../php/modules/settings.php';
require_once __DIR__ . '/../php/modules/dashboard.php';
require_once __DIR__ . '/../php/modules/reports.php';
require_once __DIR__ . '/../php/modules/guard_accounts.php';
require_once __DIR__ . '/../php/modules/communications.php';
require_once __DIR__ . '/../php/modules/tenants.php';
require_once __DIR__ . '/../php/modules/tenant_management.php';
require_once __DIR__ . '/../php/modules/products_services.php';
require_once __DIR__ . '/../php/modules/discount_rules.php';
require_once __DIR__ . '/../php/modules/dues_matrix.php';

$uid = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Users — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get users
$r = handle_get_users($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Get users succeeds');
assert_eq(3, count($r['data']), '1.1 Returns 3 seeded users');

// Save new user
$r = handle_save_user($pdo, [
    'username' => 'newuser1',
    'first_name' => 'Test',
    'last_name' => 'User',
    'email' => 'testuser@testhoa.com',
    'password' => 'SecureP@ss1',
    'role' => 'staff',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.2 Create user succeeds');
$new_user_id = (int)$r['id'];

// Verify password hashed (not stored plaintext)
$check = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
$check->execute([$new_user_id]);
$hash = $check->fetchColumn();
assert_true(password_verify('SecureP@ss1', $hash), '1.2 Password correctly hashed');
assert_true($hash !== 'SecureP@ss1', '1.2 Password not stored in plaintext');

// Update user (no password change)
$r = handle_save_user($pdo, [
    'id' => $new_user_id,
    'username' => 'newuser1',
    'first_name' => 'Updated',
    'last_name' => 'User',
    'email' => 'updated@testhoa.com',
    'role' => 'staff',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.3 Update user succeeds');

$check2 = $pdo->prepare("SELECT first_name, email FROM users WHERE id = ?");
$check2->execute([$new_user_id]);
$row = $check2->fetch(PDO::FETCH_ASSOC);
assert_eq('Updated', $row['first_name'], '1.3 Name updated');
assert_eq('updated@testhoa.com', $row['email'], '1.3 Email updated');

// Toggle OTP
$r = handle_toggle_user_otp($pdo, ['id' => $new_user_id], $uid, $role, true);
assert_eq('success', $r['status'], '1.4 Toggle OTP succeeds');

$check3 = $pdo->prepare("SELECT otp_enabled FROM users WHERE id = ?");
$check3->execute([$new_user_id]);
assert_eq(1, (int)$check3->fetchColumn(), '1.4 OTP enabled');

// Toggle back
$r = handle_toggle_user_otp($pdo, ['id' => $new_user_id], $uid, $role, true);
$check3->execute([$new_user_id]);
assert_eq(0, (int)$check3->fetchColumn(), '1.5 OTP disabled');

// Unlock user (first lock them)
$pdo->prepare("UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL 1 HOUR), failed_logins = 5 WHERE id = ?")->execute([$new_user_id]);
$r = handle_unlock_user($pdo, ['id' => $new_user_id], $uid, $role, true);
assert_eq('success', $r['status'], '1.6 Unlock user succeeds');

$check4 = $pdo->prepare("SELECT locked_until, failed_logins FROM users WHERE id = ?");
$check4->execute([$new_user_id]);
$row = $check4->fetch(PDO::FETCH_ASSOC);
assert_true($row['locked_until'] === null, '1.6 Lock cleared');
assert_eq(0, (int)$row['failed_logins'], '1.6 Failed logins reset');

// Reset password
$r = handle_reset_user_password($pdo, [
    'id' => $new_user_id,
    'new_password' => 'NewPass@123',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.7 Reset password succeeds');

$check->execute([$new_user_id]);
$new_hash = $check->fetchColumn();
assert_true(password_verify('NewPass@123', $new_hash), '1.7 New password works');

// Change own password
$_SESSION['user_id'] = $new_user_id;
$r = handle_change_password($pdo, [
    'current_password' => 'NewPass@123',
    'new_password' => 'Changed@456',
], $new_user_id, 'staff', true);
assert_eq('success', $r['status'], '1.8 Change own password succeeds');

// Update profile
$r = handle_update_profile($pdo, [
    'first_name' => 'Profile',
    'last_name' => 'Updated',
    'email' => 'profile@testhoa.com',
], $new_user_id, 'staff', true);
assert_eq('success', $r['status'], '1.9 Update profile succeeds');

// Bulk update
$r = handle_bulk_update_users($pdo, [
    'ids' => [$new_user_id],
    'field' => 'is_active',
    'value' => 0,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.10 Bulk deactivate user');

$check5 = $pdo->prepare("SELECT is_active FROM users WHERE id = ?");
$check5->execute([$new_user_id]);
assert_eq(0, (int)$check5->fetchColumn(), '1.10 User deactivated');

// Delete user
$r = handle_delete_user($pdo, ['id' => $new_user_id], $uid, $role, true);
assert_eq('success', $r['status'], '1.11 Delete user succeeds');

// Prevent self-delete
$r = handle_delete_user($pdo, ['id' => $uid], $uid, $role, true);
assert_eq('error', $r['status'], '1.12 Cannot delete self');

// Duplicate username
$r = handle_save_user($pdo, [
    'username' => 'admin',
    'first_name' => 'Dup',
    'last_name' => 'User',
    'password' => 'DupPass@123',
    'role' => 'viewer',
], $uid, $role, true);
assert_eq('error', $r['status'], '1.13 Duplicate username rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Settings ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Save settings
$r = handle_save_settings($pdo, [
    'settings' => [
        'company_name' => 'Updated HOA Name',
        'hoa_contact_phone' => '(02) 555-9999',
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '2.1 Save settings succeeds');
assert_eq('Updated HOA Name', get_setting($pdo, 'company_name'), '2.1 Setting persisted');

// Save module config
$r = handle_save_module_config($pdo, [
    'modules' => [
        'module_bookings_enabled' => '0',
        'module_events_enabled' => '1',
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '2.2 Save module config succeeds');
assert_eq('0', get_setting($pdo, 'module_bookings_enabled'), '2.2 Bookings disabled');

// Save portal settings
$r = handle_save_portal_settings($pdo, [
    'settings' => [
        'portal_welcome_message' => 'Welcome to our portal!',
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '2.3 Save portal settings succeeds');

// Apply arrears event
$r = handle_apply_arrears_event($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '2.4 Apply arrears event succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Dashboard ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_dashboard_data($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 Get dashboard data succeeds');
assert_true(isset($r['data']), '3.1 Has data field');

$r = handle_get_overdue_summary($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.2 Get overdue summary succeeds');

$r = handle_get_billing_cron_status($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.3 Get billing cron status succeeds');

$r = handle_get_reminder_history($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.4 Get reminder history succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Reports ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Collections report
$r = handle_get_reports($pdo, ['type' => 'collections'], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Collections report succeeds');

// Expenses report
$r = handle_get_reports($pdo, ['type' => 'expenses'], $uid, $role, true);
assert_eq('success', $r['status'], '4.2 Expenses report succeeds');

// Delinquents report
$r = handle_get_reports($pdo, ['type' => 'delinquents'], $uid, $role, true);
assert_eq('success', $r['status'], '4.3 Delinquents report succeeds');

// Good standing report
$r = handle_get_reports($pdo, ['type' => 'good_standing'], $uid, $role, true);
assert_eq('success', $r['status'], '4.4 Good standing report succeeds');

// Budget vs actual
$r = handle_get_reports($pdo, ['type' => 'budget_vs_actual', 'fiscal_year' => 2026], $uid, $role, true);
assert_eq('success', $r['status'], '4.5 Budget vs actual report succeeds');

// Monthly income
$r = handle_get_reports($pdo, ['type' => 'monthly_income', 'year' => 2026], $uid, $role, true);
assert_eq('success', $r['status'], '4.6 Monthly income report succeeds');

// Audit log
$r = handle_get_audit_log($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '4.7 Get audit log succeeds');
assert_true(count($r['data']) >= 1, '4.7 Has audit entries');

// Invalid report type
$r = handle_get_reports($pdo, ['type' => 'nonexistent'], $uid, $role, true);
assert_eq('error', $r['status'], '4.8 Invalid report type returns error');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Guard Accounts ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get guard accounts
$r = handle_get_guard_accounts($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Get guard accounts succeeds');

// Create guard account
$r = handle_save_guard_account($pdo, [
    'username' => 'guard1',
    'first_name' => 'Security',
    'last_name' => 'Guard',
    'email' => 'guard@testhoa.com',
    'password' => 'GuardP@ss1',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.2 Create guard account succeeds');
$guard_id = (int)$r['id'];

// Verify role is guard
$check = $pdo->prepare("SELECT role FROM users WHERE id = ?");
$check->execute([$guard_id]);
assert_eq('guard', $check->fetchColumn(), '5.2 Guard role assigned');

// Delete guard
$r = handle_delete_guard_account($pdo, ['id' => $guard_id], $uid, $role, true);
assert_eq('success', $r['status'], '5.3 Delete guard account succeeds');

// Seed gate logs
$pdo->exec("INSERT INTO gate_vehicle_logs (plate_number, vehicle_type, direction, guard_id)
    VALUES ('ABC123', 'sedan', 'in', 1), ('DEF456', 'truck', 'out', 1)");
$pdo->exec("INSERT INTO gate_visitors (visitor_name, purpose, visiting_property_id, guard_id)
    VALUES ('Delivery Man', 'Package', 1, 1)");
$pdo->exec("INSERT INTO gate_incidents (incident_type, description, severity, guard_id)
    VALUES ('Unauthorized Entry', 'Someone tried to enter without ID', 'medium', 1)");

// Get gate log — vehicle_logs
$r = handle_get_gate_log($pdo, ['type' => 'vehicle_logs'], $uid, $role, true);
assert_eq('success', $r['status'], '5.4 Get vehicle logs succeeds');
assert_eq(2, count($r['data']), '5.4 Returns 2 vehicle logs');

// Get gate log — visitors
$r = handle_get_gate_log($pdo, ['type' => 'visitors'], $uid, $role, true);
assert_eq('success', $r['status'], '5.5 Get visitors succeeds');
assert_eq(1, count($r['data']), '5.5 Returns 1 visitor');

// Get gate log — incidents
$r = handle_get_gate_log($pdo, ['type' => 'incidents'], $uid, $role, true);
assert_eq('success', $r['status'], '5.6 Get incidents succeeds');
assert_eq(1, count($r['data']), '5.6 Returns 1 incident');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Communications ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Seed communications
$pdo->exec("INSERT INTO communications (id, thread_id, direction, from_email, subject, body, property_id)
    VALUES (1, 'T001', 'inbound', 'john@test.com', 'Question about dues', 'How much do I owe?', 1)");

// Sync communications
$r = handle_sync_communications($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 Sync communications succeeds');

// Reply
$r = handle_reply_communication($pdo, [
    'thread_id' => 'T001',
    'to_email' => 'john@test.com',
    'subject' => 'Re: Question about dues',
    'body' => 'Please check your portal.',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.2 Reply communication succeeds');

// Delete thread
$r = handle_delete_communication_thread($pdo, ['thread_id' => 'T001'], $uid, $role, true);
assert_eq('success', $r['status'], '6.3 Delete communication thread succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Property Tenants ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get tenants
$r = handle_get_tenants($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Get tenants succeeds');

// Save tenant
$r = handle_save_tenant($pdo, [
    'property_id' => 1,
    'tenant_name' => 'Mark Renter',
    'contact_number' => '09181234567',
    'email' => 'mark@test.com',
    'move_in_date' => '2026-03-01',
    'status' => 'active',
], $uid, $role, true);
assert_eq('success', $r['status'], '7.2 Create tenant succeeds');
$tenant_id = (int)$r['id'];

// Delete tenant
$r = handle_delete_tenant($pdo, ['id' => $tenant_id], $uid, $role, true);
assert_eq('success', $r['status'], '7.3 Delete tenant succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Tenant Management (Records) ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get records
$r = handle_get_tenant_records($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 Get tenant records succeeds');

// Add record
$r = handle_add_tenant_record($pdo, [
    'property_id' => 2,
    'name' => 'Ana Renter',
    'contact' => '09182345678',
    'start_date' => '2026-01-01',
    'status' => 'active',
], $uid, $role, true);
assert_eq('success', $r['status'], '8.2 Add tenant record succeeds');
$rec_id = (int)$r['id'];

// Delete record
$r = handle_delete_tenant_record($pdo, ['id' => $rec_id], $uid, $role, true);
assert_eq('success', $r['status'], '8.3 Delete tenant record succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Products & Services ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get (empty)
$r = handle_get_products_services($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '9.1 Get products/services succeeds');

// Create
$r = handle_save_product_service($pdo, [
    'name' => 'Swimming Pool Access',
    'description' => 'Daily pool access pass',
    'category' => 'Amenity',
    'unit_price' => 150.00,
    'unit' => 'pass',
], $uid, $role, true);
assert_eq('success', $r['status'], '9.2 Create product succeeds');
$prod_id = (int)$r['id'];

// Toggle status
$r = handle_toggle_product_service_status($pdo, ['id' => $prod_id], $uid, $role, true);
assert_eq('success', $r['status'], '9.3 Toggle product status');

$check = $pdo->prepare("SELECT is_active FROM products_services WHERE id = ?");
$check->execute([$prod_id]);
assert_eq(0, (int)$check->fetchColumn(), '9.3 Product deactivated');

// Delete
$r = handle_delete_product_service($pdo, ['id' => $prod_id], $uid, $role, true);
assert_eq('success', $r['status'], '9.4 Delete product succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 10: Discount Rules ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get (empty)
$r = handle_get_discount_rules($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '10.1 Get discount rules succeeds');

// Create
$r = handle_save_discount_rule($pdo, [
    'name' => 'Early Bird Discount',
    'discount_type' => 'percentage',
    'discount_value' => 10.00,
    'applies_to' => 'monthly_dues',
    'valid_from' => '2026-01-01',
    'valid_until' => '2026-12-31',
], $uid, $role, true);
assert_eq('success', $r['status'], '10.2 Create discount rule succeeds');
$disc_id = (int)$r['id'];

// Toggle
$r = handle_toggle_discount_rule_status($pdo, ['id' => $disc_id], $uid, $role, true);
assert_eq('success', $r['status'], '10.3 Toggle discount rule status');

// Get applications (empty)
$r = handle_get_discount_applications($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '10.4 Get discount applications succeeds');

// Delete
$r = handle_delete_discount_rule($pdo, ['id' => $disc_id], $uid, $role, true);
assert_eq('success', $r['status'], '10.5 Delete discount rule succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 11: Dues Matrix ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_dues_matrix($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '11.1 Get dues matrix succeeds');
assert_true(isset($r['data']), '11.1 Has data');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 12: Edge Cases ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// User with empty username
$r = handle_save_user($pdo, [
    'username' => '',
    'first_name' => 'No',
    'last_name' => 'Username',
    'password' => 'Test@123',
    'role' => 'viewer',
], $uid, $role, true);
assert_eq('error', $r['status'], '12.1 Empty username rejected');

// Wrong current password on change
$r = handle_change_password($pdo, [
    'current_password' => 'WrongPassword',
    'new_password' => 'NewP@ss123',
], $uid, $role, true);
assert_eq('error', $r['status'], '12.2 Wrong current password rejected');

// Delete non-existent user
$r = handle_delete_user($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '12.3 Delete non-existent user fails');

// Delete non-existent guard
$r = handle_delete_guard_account($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '12.4 Delete non-existent guard fails');

// Invalid gate log type
$r = handle_get_gate_log($pdo, ['type' => 'nonexistent'], $uid, $role, true);
assert_eq('error', $r['status'], '12.5 Invalid gate log type rejected');

echo "\n";
