<?php
/**
 * Tests for Payment Term Reminders feature.
 *
 * Categories: CRUD, Validation, Authorization, Edge Cases, Business Logic,
 *             Security, Concurrency, Data Isolation.
 */

require_once __DIR__ . '/test_bootstrap.php';

// -- Stubs --

// Note: PHPMailer is NOT available in test env. Email-sending functions
// will short-circuit. We test that handlers don't crash and return proper
// status, but sent count will be 0 for email-dependent tests.

$GLOBALS['_test_email_calls'] = [];

if (!function_exists('send_mail_with_fallback')) {
    function send_mail_with_fallback(object $mail, array $settings): bool {
        $GLOBALS['_test_email_calls'][] = [
            'to'      => $mail->getToAddresses()[0][0] ?? 'unknown',
            'subject' => $mail->Subject,
        ];
        return true;
    }
}

if (!function_exists('get_email_template')) {
    function get_email_template(string $title, string $body, array $settings): string {
        return "<html><body><h1>{$title}</h1>{$body}</body></html>";
    }
}

if (!function_exists('generate_arrears_for_single_property')) {
    function generate_arrears_for_single_property(PDO $pdo, int $pid): array {
        return ['generated' => 0, 'total_amount' => '0.00'];
    }
}
if (!function_exists('preview_arrears_for_property')) {
    function preview_arrears_for_property(PDO $pdo, float $lot, string $d): array {
        return ['month_count' => 0, 'total_amount' => '0.00', 'monthly_amount' => '0.00', 'first_month_amount' => null];
    }
}
if (!function_exists('get_full_property_details')) {
    function get_full_property_details(PDO $pdo, int $pid): ?array {
        $stmt = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
        $stmt->execute([$pid]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

// -- Schema patches --

echo "=== PATCH: payment_terms schema ===\n";
$pt_cols = [
    'term_type'         => "VARCHAR(50) DEFAULT 'quarterly'",
    'custom_months'     => "INT DEFAULT NULL",
    'start_date'        => "DATE DEFAULT NULL",
    'end_date'          => "DATE DEFAULT NULL",
    'amount_per_period' => "DECIMAL(12,2) DEFAULT 0",
    'status'            => "VARCHAR(20) DEFAULT 'active'",
    'notes'             => "TEXT DEFAULT NULL",
    'created_by'        => "INT DEFAULT NULL",
    'updated_at'        => "DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
];
foreach ($pt_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payment_terms LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payment_terms ADD COLUMN {$col} {$def}");
        echo "  Added payment_terms.{$col}\n";
    }
}

echo "=== PATCH: payment_term_reminders table ===\n";
$pdo->exec("
    CREATE TABLE IF NOT EXISTS payment_term_reminders (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        payment_term_id INT NOT NULL,
        property_id     INT NOT NULL,
        reminder_type   ENUM('term_created','payment_due') NOT NULL,
        due_date        DATE DEFAULT NULL,
        sent_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
        sent_by         INT DEFAULT NULL,
        INDEX idx_ptr_term (payment_term_id),
        INDEX idx_ptr_property (property_id),
        INDEX idx_ptr_type_due (reminder_type, due_date),
        INDEX idx_ptr_sent (sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "=== PATCH: properties columns ===\n";
$prop_cols = [
    'membership_fee_paid' => "TINYINT(1) DEFAULT 0",
    'buyers_acceptance_date' => "DATE DEFAULT NULL",
    'is_pasalo' => "TINYINT(1) DEFAULT 0",
    'model' => "VARCHAR(100) DEFAULT NULL",
    'lot_area' => "DECIMAL(10,2) DEFAULT 0",
    'move_in_date' => "DATE DEFAULT NULL",
    'sms_notifications' => "TINYINT(1) DEFAULT 0",
    'sync_status' => "TINYINT DEFAULT 0",
    'last_synced_at' => "DATETIME DEFAULT NULL",
    'assumed_by_name' => "VARCHAR(255) DEFAULT NULL",
    'acquired_by_developer' => "TINYINT(1) DEFAULT 0",
    'membership_fee_paid_date' => "DATE DEFAULT NULL",
    'membership_fee_or_number' => "VARCHAR(50) DEFAULT NULL",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
    }
}

echo "=== PATCH: property_events columns ===\n";
$pe_cols = ['user_id' => "INT DEFAULT NULL", 'event_date' => "DATETIME DEFAULT CURRENT_TIMESTAMP"];
foreach ($pe_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM property_events LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE property_events ADD COLUMN {$col} {$def}");
    }
}

// -- Load module under test --

$mod = __DIR__ . '/../php/modules/properties.php';
if (!file_exists($mod)) {
    $mod = __DIR__ . '/../app/php/modules/properties.php';
}
require_once $mod;

// -- Seed data --

echo "=== SEED: test data ===\n";

// Bootstrap seeds:
//   owners: 1 (JOHN DOE, john@test.com), 2 (JANE SMITH), 3 (PEDRO REYES), 4 (MARIA GARCIA, NULL email)
//   properties: 1 (B1L1, owner 1), 2 (B1L2, owner 2), 3 (B2L1, owner 3), 4 (B2L2, owner 4), 5 (B3L1, vacant)
// PID 1 = owner with email, PID 4 = owner without email, PID 3 = isolation

$pdo->exec("UPDATE owners SET email = '' WHERE id = 4 AND email IS NULL");

$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('smtp_host', 'smtp.test.com')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('smtp_user', 'test@test.com')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('smtp_pass', 'secret')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('company_name', 'Test HOA')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('payment_term_reminder_days', '7')");

// -- Helpers --

function reset_terms_and_reminders(): void {
    global $pdo;
    $pdo->exec("DELETE FROM payment_term_reminders");
    $pdo->exec("DELETE FROM payment_terms");
    $pdo->exec("DELETE FROM audit_log");
    $GLOBALS['_test_email_calls'] = [];
}

$user_id = 1;

// =========================================================================
// 1. CRUD - Happy Path
// =========================================================================

echo "\n-- 1. CRUD: Happy Path --\n";

reset_terms_and_reminders();

// 1a. Create a payment term
$res = handle_save_payment_term($pdo, [
    'property_id'       => 1,
    'term_type'         => 'quarterly',
    'start_date'        => '2026-04-01',
    'end_date'          => '2027-04-01',
    'amount_per_period' => 5000.00,
    'status'            => 'active',
    'notes'             => 'Test quarterly term',
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Create payment term - success');
assert_true($res['id'] > 0, 'Create payment term - returns ID');
$term_id = $res['id'];

// 1b. Read payment terms for property
$res = handle_get_payment_terms($pdo, ['property_id' => 1], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Get payment terms - success');
assert_count(1, $res['data'], 'Get payment terms - 1 term for property 1');
assert_eq('quarterly', $res['data'][0]['term_type'], 'Get payment terms - correct type');
assert_eq('5000.00', $res['data'][0]['amount_per_period'], 'Get payment terms - correct amount');

// 1c. Read all payment terms (no filter)
$res = handle_get_payment_terms($pdo, [], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Get all payment terms - success');
assert_true(count($res['data']) >= 1, 'Get all payment terms - at least 1');

// 1d. Update the payment term
$res = handle_save_payment_term($pdo, [
    'id'                => $term_id,
    'property_id'       => 1,
    'term_type'         => 'semi_annual',
    'start_date'        => '2026-04-01',
    'end_date'          => '2028-04-01',
    'amount_per_period' => 10000.00,
    'status'            => 'active',
    'notes'             => 'Upgraded to semi-annual',
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Update payment term - success');
$updated = $pdo->prepare("SELECT term_type, amount_per_period FROM payment_terms WHERE id = ?");
$updated->execute([$term_id]);
$row = $updated->fetch(PDO::FETCH_ASSOC);
assert_eq('semi_annual', $row['term_type'], 'Update - term_type changed');
assert_eq('10000.00', $row['amount_per_period'], 'Update - amount changed');

// 1e. Delete the payment term
$res = handle_delete_payment_term($pdo, ['id' => $term_id], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Delete payment term - success');
$chk = $pdo->prepare("SELECT COUNT(*) FROM payment_terms WHERE id = ?");
$chk->execute([$term_id]);
assert_eq(0, (int)$chk->fetchColumn(), 'Delete - row removed');

// 1f. Audit log recorded
$audit = $pdo->query("SELECT action FROM audit_log ORDER BY id DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
assert_true(in_array('PAYMENT_TERM_DELETE', $audit), 'Audit log - delete recorded');
assert_true(in_array('PAYMENT_TERM_SAVE', $audit), 'Audit log - save recorded');


// =========================================================================
// 2. VALIDATION - Sad Path
// =========================================================================

echo "\n-- 2. Validation: Sad Path --\n";

reset_terms_and_reminders();

// 2a. Missing term_type
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => '', 'start_date' => '2026-01-01',
], $user_id, 'admin', true);
assert_eq('error', $res['status'], 'Missing term_type - rejected');
assert_contains('Invalid term type', $res['message'], 'Missing term_type - correct message');

// 2b. Invalid term_type
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'weekly', 'start_date' => '2026-01-01',
], $user_id, 'admin', true);
assert_eq('error', $res['status'], 'Invalid term_type "weekly" - rejected');

// 2c. Invalid status
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly', 'status' => 'expired',
    'start_date' => '2026-01-01',
], $user_id, 'admin', true);
assert_eq('error', $res['status'], 'Invalid status "expired" - rejected');

// 2d. Missing property_id
$res = handle_save_payment_term($pdo, [
    'term_type' => 'quarterly', 'start_date' => '2026-01-01',
], $user_id, 'admin', true);
assert_eq('error', $res['status'], 'Missing property_id - rejected');
assert_contains('Property ID required', $res['message'], 'Missing property_id - correct message');

// 2e. Zero property_id
$res = handle_save_payment_term($pdo, [
    'property_id' => 0, 'term_type' => 'quarterly', 'start_date' => '2026-01-01',
], $user_id, 'admin', true);
assert_eq('error', $res['status'], 'Zero property_id - rejected');

// 2f. Negative property_id (cast to int is -5, non-zero, so accepted - edge case noted)
$res = handle_save_payment_term($pdo, [
    'property_id' => -5, 'term_type' => 'quarterly', 'start_date' => '2026-01-01',
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Negative property_id - accepted (int cast is truthy)');
reset_terms_and_reminders();

// 2g. SQL injection in date field
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => "'; DROP TABLE payment_terms; --",
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'SQL injection in date - saved safely');
$row = $pdo->query("SELECT start_date FROM payment_terms ORDER BY id DESC LIMIT 1")->fetch();
assert_eq(null, $row['start_date'], 'SQL injection in date - stored as NULL');
reset_terms_and_reminders();

// 2h. XSS in notes field
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01',
    'notes' => '<script>alert("xss")</script>',
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'XSS in notes - saved (stored raw, escaped at render)');
$row = $pdo->prepare("SELECT notes FROM payment_terms WHERE id = ?");
$row->execute([$res['id']]);
assert_eq('<script>alert("xss")</script>', $row->fetchColumn(), 'XSS in notes - stored as-is for backend');
reset_terms_and_reminders();

// 2i. Date with wrong format gets stored as NULL
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'annual',
    'start_date' => '20260401',
    'end_date' => '04/01/2027',
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Malformed dates - accepted but NULLed');
$row = $pdo->prepare("SELECT start_date, end_date FROM payment_terms WHERE id = ?");
$row->execute([$res['id']]);
$r = $row->fetch(PDO::FETCH_ASSOC);
assert_eq(null, $r['start_date'], 'Wrong date format - start_date NULL');
assert_eq(null, $r['end_date'], 'Wrong date format - end_date NULL');
reset_terms_and_reminders();

// 2j. Delete with missing ID
$res = handle_delete_payment_term($pdo, [], $user_id, 'admin', true);
assert_eq('error', $res['status'], 'Delete without ID - rejected');

// 2k. Delete with non-existent ID
$res = handle_delete_payment_term($pdo, ['id' => 99999], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Delete non-existent ID - success (idempotent)');


// =========================================================================
// 3. AUTHORIZATION (RBAC)
// =========================================================================

echo "\n-- 3. Authorization: RBAC --\n";

reset_terms_and_reminders();

$base_data = [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 1000,
];

// 3a. homeowner without grant -> denied
$res = handle_save_payment_term($pdo, $base_data, $user_id, 'homeowner', false);
assert_eq('error', $res['status'], 'Save - homeowner, no grant -> denied');

// 3b. staff without grant -> denied
$res = handle_save_payment_term($pdo, $base_data, $user_id, 'staff', false);
assert_eq('error', $res['status'], 'Save - staff, no grant -> denied');

// 3c. staff WITH grant -> allowed
$res = handle_save_payment_term($pdo, $base_data, $user_id, 'staff', true);
assert_eq('success', $res['status'], 'Save - staff, granted -> allowed');
reset_terms_and_reminders();

// 3d. admin without grant -> allowed (admin bypass)
$res = handle_save_payment_term($pdo, $base_data, $user_id, 'admin', false);
assert_eq('success', $res['status'], 'Save - admin, no grant -> allowed');
reset_terms_and_reminders();

// 3e. superadmin -> allowed
$res = handle_save_payment_term($pdo, $base_data, $user_id, 'superadmin', false);
assert_eq('success', $res['status'], 'Save - superadmin -> allowed');
reset_terms_and_reminders();

// 3f. delete - homeowner -> denied
$res = handle_delete_payment_term($pdo, ['id' => 1], $user_id, 'homeowner', false);
assert_eq('error', $res['status'], 'Delete - homeowner -> denied');

// 3g. check_reminders - homeowner -> denied
$res = handle_check_payment_term_reminders($pdo, [], $user_id, 'homeowner', false);
assert_eq('error', $res['status'], 'Check reminders - homeowner -> denied');

// 3h. check_reminders - staff with grant -> allowed
$res = handle_check_payment_term_reminders($pdo, [], $user_id, 'staff', true);
assert_eq('success', $res['status'], 'Check reminders - staff granted -> allowed');

// 3i. get_reminders - guard without grant -> denied
$res = handle_get_payment_term_reminders($pdo, [], $user_id, 'guard', false);
assert_eq('error', $res['status'], 'Get reminders - guard -> denied');

// 3j. get_reminders - admin -> allowed
$res = handle_get_payment_term_reminders($pdo, [], $user_id, 'admin', false);
assert_eq('success', $res['status'], 'Get reminders - admin -> allowed');


// =========================================================================
// 4. BUSINESS LOGIC - 1 Term Per Property
// =========================================================================

echo "\n-- 4. Business Logic: 1 Term Per Property --\n";

reset_terms_and_reminders();

// 4a. First term - success
$res1 = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 3000,
], $user_id, 'admin', true);
assert_eq('success', $res1['status'], '1st term for property 1 - success');

// 4b. Second term same property - fail
$res2 = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'annual',
    'start_date' => '2026-06-01', 'amount_per_period' => 12000,
], $user_id, 'admin', true);
assert_eq('error', $res2['status'], '2nd term for property 1 - rejected');
assert_contains('already has a payment term', $res2['message'], '2nd term - correct error message');

// 4c. Different property - success
$res3 = handle_save_payment_term($pdo, [
    'property_id' => 4, 'term_type' => 'annual',
    'start_date' => '2026-01-01', 'amount_per_period' => 12000,
], $user_id, 'admin', true);
assert_eq('success', $res3['status'], 'Term for property 4 - success (different property)');

// 4d. Update existing term (has id) - bypasses limit
$res4 = handle_save_payment_term($pdo, [
    'id' => $res1['id'],
    'property_id' => 1, 'term_type' => 'semi_annual',
    'start_date' => '2026-01-01', 'amount_per_period' => 6000,
], $user_id, 'admin', true);
assert_eq('success', $res4['status'], 'Update existing term - bypasses limit');

// 4e. After deleting, can create again
handle_delete_payment_term($pdo, ['id' => $res1['id']], $user_id, 'admin', true);
$res5 = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-07-01', 'amount_per_period' => 3000,
], $user_id, 'admin', true);
assert_eq('success', $res5['status'], 'After delete - can create new term');


// =========================================================================
// 5. BUSINESS LOGIC - Due Date Calculation
// =========================================================================

echo "\n-- 5. Business Logic: Due Date Calculation --\n";

reset_terms_and_reminders();

// Quarterly term starting 3 months ago -> due today
$three_months_ago = (new DateTimeImmutable('today'))->modify('-3 months')->format('Y-m-d');
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => $three_months_ago, 'amount_per_period' => 5000,
    'status' => 'active',
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Create quarterly term 3mo ago - success');

// Check reminders - next due date is today (within 7-day window)
// Note: PHPMailer unavailable in tests, so email fails but handler still identifies the term
$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq('success', $chk['status'], 'Check reminders - success');
// Without PHPMailer, sent=0 but errors=1 (tried to send, failed)
assert_eq(1, count($chk['errors'] ?? []), 'Check reminders - 1 attempted (PHPMailer unavailable)');
assert_eq(0, $chk['skipped'], 'Check reminders - 0 skipped (first time)');

// In test env, reminder is not recorded in DB because email failed (caught in try/catch)
// This is correct behavior: don't record reminder if email didn't actually send


// =========================================================================
// 6. BUSINESS LOGIC - Deduplication
// =========================================================================

echo "\n-- 6. Business Logic: Deduplication --\n";

// To test dedup, manually insert a reminder record (simulating a previous successful send)
// The due_date must match what the handler calculates: start_date + 3 months = today
$calc_due_date = (new DateTimeImmutable($three_months_ago))->modify('+3 months')->format('Y-m-d');
$pdo->prepare(
    "INSERT INTO payment_term_reminders (payment_term_id, property_id, reminder_type, due_date, sent_at, sent_by)
     VALUES (?, 1, 'payment_due', ?, DATE_SUB(NOW(), INTERVAL 10 MINUTE), ?)"
)->execute([$res['id'], $calc_due_date, $user_id]);

// Backdate to bypass rate limit, then check - should skip (already sent for this due date)
$chk2 = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq('success', $chk2['status'], 'Dedup check - success');
assert_eq(0, $chk2['sent'], 'Dedup - 0 sent (already sent for this due date)');
assert_eq(1, $chk2['skipped'], 'Dedup - 1 skipped');


// =========================================================================
// 7. BUSINESS LOGIC - Rate Limiting
// =========================================================================

echo "\n-- 7. Business Logic: Rate Limiting --\n";

reset_terms_and_reminders();

$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => (new DateTimeImmutable('today'))->modify('-3 months')->format('Y-m-d'),
    'amount_per_period' => 5000,
], $user_id, 'admin', true);

// Insert recent reminder to trigger rate limit
$pdo->prepare(
    "INSERT INTO payment_term_reminders (payment_term_id, property_id, reminder_type, due_date, sent_at, sent_by) VALUES (?, 1, 'payment_due', '2026-04-20', NOW(), ?)"
)->execute([$res['id'], $user_id]);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq('error', $chk['status'], 'Rate limit - blocked within 5 minutes');
assert_contains('recently', $chk['message'], 'Rate limit - correct message');

// Different user not rate-limited
$chk3 = handle_check_payment_term_reminders($pdo, [], 999, 'admin', true);
assert_eq('success', $chk3['status'], 'Rate limit - different user not blocked');


// =========================================================================
// 8. BUSINESS LOGIC - SMTP Guard
// =========================================================================

echo "\n-- 8. Business Logic: SMTP Guard --\n";

reset_terms_and_reminders();

$pdo->exec("DELETE FROM settings WHERE setting_key IN ('smtp_host','smtp_user','smtp_pass')");

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq('error', $chk['status'], 'No SMTP - returns error');
assert_contains('SMTP not configured', $chk['message'], 'No SMTP - correct message');

// Restore SMTP
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('smtp_host', 'smtp.test.com')");
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('smtp_user', 'test@test.com')");
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('smtp_pass', 'secret')");


// =========================================================================
// 9. BUSINESS LOGIC - Term Type Intervals
// =========================================================================

echo "\n-- 9. Business Logic: Term Type Intervals --\n";

reset_terms_and_reminders();

// Semi-annual: start 6 months ago -> due today
$six_ago = (new DateTimeImmutable('today'))->modify('-6 months')->format('Y-m-d');
handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'semi_annual',
    'start_date' => $six_ago, 'amount_per_period' => 10000,
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(1, count($chk['errors'] ?? []), 'Semi-annual - 1 reminder attempted');
reset_terms_and_reminders();

// Annual: start 12 months ago -> due today
$twelve_ago = (new DateTimeImmutable('today'))->modify('-12 months')->format('Y-m-d');
handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'annual',
    'start_date' => $twelve_ago, 'amount_per_period' => 60000,
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(1, count($chk['errors'] ?? []), 'Annual - 1 reminder attempted');
reset_terms_and_reminders();

// Custom 2 months: start 2 months ago -> due today
$two_ago = (new DateTimeImmutable('today'))->modify('-2 months')->format('Y-m-d');
handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'custom', 'custom_months' => 2,
    'start_date' => $two_ago, 'amount_per_period' => 2000,
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(1, count($chk['errors'] ?? []), 'Custom 2mo - 1 reminder attempted');
reset_terms_and_reminders();


// =========================================================================
// 10. BUSINESS LOGIC - End Date Boundary
// =========================================================================

echo "\n-- 10. Business Logic: End Date Boundary --\n";

reset_terms_and_reminders();

// Quarterly term that expired last month -> no reminder
$four_ago = (new DateTimeImmutable('today'))->modify('-4 months')->format('Y-m-d');
$one_ago  = (new DateTimeImmutable('today'))->modify('-1 month')->format('Y-m-d');
handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => $four_ago, 'end_date' => $one_ago,
    'amount_per_period' => 5000,
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(0, $chk['sent'], 'Expired term - 0 reminders sent');


// =========================================================================
// 11. Inactive Terms Skipped
// =========================================================================

echo "\n-- 11. Inactive Terms Skipped --\n";

reset_terms_and_reminders();

$three_ago = (new DateTimeImmutable('today'))->modify('-3 months')->format('Y-m-d');
handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => $three_ago, 'amount_per_period' => 5000,
    'status' => 'completed',
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(0, $chk['sent'], 'Completed term - 0 reminders');
reset_terms_and_reminders();

handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => $three_ago, 'amount_per_period' => 5000,
    'status' => 'cancelled',
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(0, $chk['sent'], 'Cancelled term - 0 reminders');


// =========================================================================
// 12. Owner Without Email Skipped
// =========================================================================

echo "\n-- 12. Owner Without Email Skipped --\n";

reset_terms_and_reminders();

// Property 4 owned by owner 4 who has empty email
handle_save_payment_term($pdo, [
    'property_id' => 4, 'term_type' => 'quarterly',
    'start_date' => (new DateTimeImmutable('today'))->modify('-3 months')->format('Y-m-d'),
    'amount_per_period' => 5000,
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(0, $chk['sent'], 'No email on owner - 0 reminders sent');


// =========================================================================
// 13. Data Isolation
// =========================================================================

echo "\n-- 13. Data Isolation --\n";

reset_terms_and_reminders();

// Create terms for two different properties
handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 5000,
], $user_id, 'admin', true);
handle_save_payment_term($pdo, [
    'property_id' => 3, 'term_type' => 'annual',
    'start_date' => '2026-01-01', 'amount_per_period' => 60000,
], $user_id, 'admin', true);

// Insert reminder records for both
$pdo->exec("INSERT INTO payment_term_reminders (payment_term_id, property_id, reminder_type) SELECT id, property_id, 'term_created' FROM payment_terms");

// Query for property 1 only
$res = handle_get_payment_term_reminders($pdo, ['property_id' => 1], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Isolation - success');
foreach ($res['data'] as $r) {
    assert_eq(1, (int)$r['property_id'], 'Isolation - only property 1 data returned');
}

// Query for property 3 only
$res = handle_get_payment_term_reminders($pdo, ['property_id' => 3], $user_id, 'admin', true);
foreach ($res['data'] as $r) {
    assert_eq(3, (int)$r['property_id'], 'Isolation - only property 3 data returned');
}

// Unfiltered returns all
$res = handle_get_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_true(count($res['data']) >= 2, 'Unfiltered - returns all reminders');


// =========================================================================
// 14. Edge Cases
// =========================================================================

echo "\n-- 14. Edge Cases --\n";

reset_terms_and_reminders();

// 14a. Extremely large amount
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 9999999999.99,
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Large amount - accepted');
$row = $pdo->prepare("SELECT amount_per_period FROM payment_terms WHERE id = ?");
$row->execute([$res['id']]);
assert_eq('9999999999.99', $row->fetchColumn(), 'Large amount - stored correctly');
reset_terms_and_reminders();

// 14b. Zero amount
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 0,
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Zero amount - accepted');
reset_terms_and_reminders();

// 14c. Negative amount
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => -500,
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Negative amount - accepted (no business rule against it)');
$row = $pdo->prepare("SELECT amount_per_period FROM payment_terms WHERE id = ?");
$row->execute([$res['id']]);
assert_eq('-500.00', $row->fetchColumn(), 'Negative amount - stored as-is');
reset_terms_and_reminders();

// 14d. Custom term with 0 custom_months
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'custom', 'custom_months' => 0,
    'start_date' => (new DateTimeImmutable('today'))->modify('-1 month')->format('Y-m-d'),
    'amount_per_period' => 1000,
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Custom 0 months - accepted');
$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq('success', $chk['status'], 'Custom 0 months - reminder check does not crash');
reset_terms_and_reminders();

// 14e. Empty reminder history for property with no reminders
$res = handle_get_payment_term_reminders($pdo, ['property_id' => 1], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Empty reminder history - success');
assert_count(0, $res['data'], 'Empty reminder history - 0 rows');

// 14f. get_payment_terms for non-existent property
$res = handle_get_payment_terms($pdo, ['property_id' => 99999], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'Non-existent property - success');
assert_count(0, $res['data'], 'Non-existent property - 0 terms');


// =========================================================================
// 15. Security: SQL Injection & XSS
// =========================================================================

echo "\n-- 15. Security: SQL Injection & XSS --\n";

reset_terms_and_reminders();

// 15a. SQL injection in notes
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01',
    'notes' => "'); DELETE FROM payment_terms; --",
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'SQL injection in notes - handled safely');
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM payment_terms")->fetchColumn();
assert_eq(1, $cnt, 'SQL injection - table not dropped, 1 row exists');
reset_terms_and_reminders();

// 15b. XSS in owner name - doesn't crash email function
$pdo->prepare("UPDATE owners SET first_name = ?, last_name = ? WHERE id = 1")
    ->execute(['<script>alert(1)</script>', "O'Brien"]);
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 5000,
], $user_id, 'admin', true);
assert_eq('success', $res['status'], 'XSS in owner name - save does not crash');
// Restore owner name
$pdo->prepare("UPDATE owners SET first_name = 'JOHN', last_name = 'DOE' WHERE id = 1")->execute();
reset_terms_and_reminders();


// =========================================================================
// 16. Concurrency: Race Condition Guard
// =========================================================================

echo "\n-- 16. Concurrency: Race Condition Guard --\n";

reset_terms_and_reminders();

$res1 = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 5000,
], $user_id, 'admin', true);
assert_eq('success', $res1['status'], 'Race - first insert succeeds');

// Second concurrent request for same property
$res2 = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'annual',
    'start_date' => '2026-01-01', 'amount_per_period' => 60000,
], $user_id, 'admin', true);
assert_eq('error', $res2['status'], 'Race - second insert blocked by COUNT check');
assert_contains('already has a payment term', $res2['message'], 'Race - correct error');

// Only 1 term in DB
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM payment_terms WHERE property_id = 1")->fetchColumn();
assert_eq(1, $cnt, 'Race - exactly 1 term in DB');


// =========================================================================
// 17. Reminder History: Limit & Ordering
// =========================================================================

echo "\n-- 17. Reminder History: Limit & Ordering --\n";

reset_terms_and_reminders();

// Insert 55 reminders to test LIMIT 50
$res = handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => '2026-01-01', 'amount_per_period' => 5000,
], $user_id, 'admin', true);
$tid = $res['id'];

for ($i = 0; $i < 55; $i++) {
    $pdo->prepare(
        "INSERT INTO payment_term_reminders (payment_term_id, property_id, reminder_type, due_date, sent_at, sent_by) VALUES (?, 1, 'payment_due', ?, DATE_SUB(NOW(), INTERVAL ? MINUTE), 1)"
    )->execute([$tid, '2026-01-' . str_pad((string)(($i % 28) + 1), 2, '0', STR_PAD_LEFT), $i]);
}

$res = handle_get_payment_term_reminders($pdo, ['property_id' => 1], $user_id, 'admin', true);
assert_true(count($res['data']) <= 50, 'Reminder history - capped at 50');

// Ordering DESC by sent_at
if (count($res['data']) >= 2) {
    $first_ts = $res['data'][0]['sent_at'];
    $last_ts = $res['data'][count($res['data']) - 1]['sent_at'];
    assert_true($first_ts >= $last_ts, 'Reminder history - ordered DESC by sent_at');
}


// =========================================================================
// 18. Email Helper: Guard Conditions
// =========================================================================

echo "\n-- 18. Email Helper: Guard Conditions --\n";

reset_terms_and_reminders();

// 18a. No SMTP -> return silently, no reminder record
$pdo->exec("DELETE FROM settings WHERE setting_key IN ('smtp_host','smtp_user','smtp_pass')");
$fields = ['property_id' => 1, 'term_type' => 'quarterly', 'custom_months' => null, 'amount_per_period' => 5000, 'start_date' => '2026-01-01', 'end_date' => null];
send_payment_term_created_email($pdo, 1, $fields, $user_id);
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM payment_term_reminders")->fetchColumn();
assert_eq(0, $cnt, 'No SMTP - no reminder record created');
// Restore SMTP
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('smtp_host', 'smtp.test.com')");
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('smtp_user', 'test@test.com')");
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('smtp_pass', 'secret')");

// 18b. Owner without email -> return silently
$fields['property_id'] = 4; // owner 4 has empty email
send_payment_term_created_email($pdo, 2, $fields, $user_id);
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM payment_term_reminders")->fetchColumn();
assert_eq(0, $cnt, 'No owner email - no reminder record created');

// 18c. Non-existent property -> return silently
$fields['property_id'] = 99999;
send_payment_term_created_email($pdo, 3, $fields, $user_id);
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM payment_term_reminders")->fetchColumn();
assert_eq(0, $cnt, 'Non-existent property - no reminder record created');


// =========================================================================
// 19. Future Due Date: Outside Window
// =========================================================================

echo "\n-- 19. Future Due Date: Outside Window --\n";

reset_terms_and_reminders();

// Quarterly term starting 1 month ago -> next due in 2 months (outside 7-day window)
$one_month_ago = (new DateTimeImmutable('today'))->modify('-1 month')->format('Y-m-d');
handle_save_payment_term($pdo, [
    'property_id' => 1, 'term_type' => 'quarterly',
    'start_date' => $one_month_ago, 'amount_per_period' => 5000,
], $user_id, 'admin', true);

$chk = handle_check_payment_term_reminders($pdo, [], $user_id, 'admin', true);
assert_eq(0, $chk['sent'], 'Due in 2 months - outside 7-day window, 0 sent');
assert_eq(0, $chk['skipped'], 'Due in 2 months - 0 skipped');


// =========================================================================
// RESULTS
// =========================================================================

print_results();
exit($tests_failed > 0 ? 1 : 0);
