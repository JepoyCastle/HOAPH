<?php
declare(strict_types=1);

/**
 * Test suite: Module Settings Wiring (#81/#82)
 *
 * Verifies that mod_* behavior settings actually take effect in:
 *   - payments handler (require_reference, allow_backdate, max_backdate_days)
 *   - bookings handler (auto_approve, advance_days, min_advance_hours,
 *                       max_duration_hours, allow_same_day)
 *   - violations handler (require_photo)
 *   - gate_passes handler (validity_hours)
 *   - settings whitelist accepts all new keys (incl. module_*_enabled)
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_module_settings.php
 */

require_once __DIR__ . '/test_bootstrap.php';
require_once __DIR__ . '/../app/php/modules/settings.php';
require_once __DIR__ . '/../app/php/modules/payments.php';
require_once __DIR__ . '/../app/php/modules/bookings.php';
require_once __DIR__ . '/../app/php/modules/violations.php';
require_once __DIR__ . '/../app/php/modules/gate_passes.php';

// ── Schema patches (mirror tests/test_bookings.php + test_gate_passes.php) ──
$bk_cols = [
    'amenity'            => "VARCHAR(100) DEFAULT 'clubhouse'",
    'user_id'            => "INT DEFAULT NULL",
    'title'              => "VARCHAR(255) DEFAULT NULL",
    'remarks'            => "TEXT DEFAULT NULL",
    'payment_amount'     => "DECIMAL(12,2) DEFAULT 0",
    'is_recurring'       => "TINYINT(1) DEFAULT 0",
    'recurring_pattern'  => "VARCHAR(50) DEFAULT NULL",
    'recurring_end_date' => "DATE DEFAULT NULL",
    'parent_booking_id'  => "INT DEFAULT NULL",
    'email_sent'         => "TINYINT(1) DEFAULT 0",
    'email_sent_at'      => "DATETIME DEFAULT NULL",
];
foreach ($bk_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM bookings LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE bookings ADD COLUMN {$col} {$def}"); }
}
$col_info = $pdo->query("SHOW COLUMNS FROM bookings LIKE 'start_time'")->fetch(PDO::FETCH_ASSOC);
if ($col_info && stripos($col_info['Type'], 'time') !== false && stripos($col_info['Type'], 'datetime') === false) {
    $pdo->exec("ALTER TABLE bookings DROP COLUMN start_time, DROP COLUMN end_time");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN start_time DATETIME DEFAULT NULL, ADD COLUMN end_time DATETIME DEFAULT NULL");
}

// violations patches
foreach ([
    "ALTER TABLE violations ADD COLUMN violation_date DATE DEFAULT NULL AFTER description" => 'violation_date',
    "ALTER TABLE violations ADD COLUMN photo_path VARCHAR(500) DEFAULT NULL"               => 'photo_path',
    "ALTER TABLE violations ADD COLUMN user_id INT DEFAULT NULL AFTER created_by"          => 'user_id',
] as $sql => $col) {
    $chk = $pdo->query("SHOW COLUMNS FROM violations LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec($sql); }
}

// gate_passes table
$pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS gate_passes (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    pass_code        VARCHAR(64)  NOT NULL UNIQUE,
    pass_type        ENUM('visitor','delivery','contractor','move_in','move_out','other') NOT NULL DEFAULT 'visitor',
    property_id      INT          NOT NULL,
    requested_by     INT          NOT NULL,
    approved_by      INT          DEFAULT NULL,
    visitor_name     VARCHAR(200) NOT NULL,
    visitor_id_type  ENUM('id_card','drivers_license','passport','other') DEFAULT NULL,
    visitor_id_ref   VARCHAR(100) DEFAULT NULL,
    vehicle_plate    VARCHAR(20)  DEFAULT NULL,
    purpose          TEXT         DEFAULT NULL,
    valid_from       DATETIME     NOT NULL,
    valid_until      DATETIME     NOT NULL,
    max_entries      TINYINT      NOT NULL DEFAULT 1,
    entry_count      INT          NOT NULL DEFAULT 0,
    status           ENUM('pending','approved','active','used','expired','revoked') NOT NULL DEFAULT 'pending',
    revoked_by       INT          DEFAULT NULL,
    revoked_reason   TEXT         DEFAULT NULL,
    notes            TEXT         DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);
$pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)")
    ->execute(['gate_pass_auto_approve_types', 'visitor']);

$ADMIN = 1;

/** Helper: set a setting directly (bypasses whitelist for arrange-step). */
function set_setting_raw(PDO $pdo, string $key, string $value): void {
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
        ->execute([$key, $value]);
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. SETTINGS WHITELIST — all new keys must be accepted
// ═══════════════════════════════════════════════════════════════════════════════
echo "── 1. Settings whitelist accepts new keys ───────────────────────\n";

$newKeys = [
    // module enables
    'module_payments_enabled', 'module_bookings_enabled', 'module_violations_enabled',
    'module_gate_passes_enabled', 'module_invoices_enabled',
    // payment behavior
    'mod_payments_require_reference', 'mod_payments_allow_backdate',
    'mod_payments_max_backdate_days', 'mod_payments_or_prefix', 'mod_payments_or_pad_width',
    // booking behavior
    'mod_bookings_advance_days', 'mod_bookings_auto_approve', 'mod_bookings_max_duration_hours',
    'mod_bookings_min_advance_hours', 'mod_bookings_allow_same_day',
    // violations / gate passes
    'mod_violations_require_photo', 'mod_gatepass_validity_hours',
    // PH-specific arrears
    'mod_arrears_grace_period_days', 'mod_arrears_late_fee_mode', 'mod_arrears_late_fee_pct',
    'mod_invoices_due_day', 'mod_invoices_auto_generate_day',
    // permits / bonds / portal
    'mod_permits_max_duration_days', 'mod_bonds_refund_after_days',
    'mod_portal_show_balance', 'mod_good_standing_max_arrears_months',
];
$payload = [];
foreach ($newKeys as $k) { $payload[$k] = '1'; }
$r = handle_save_settings($pdo, $payload, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'save_settings accepts all new whitelist keys');
foreach ($newKeys as $k) {
    assert_eq('1', get_setting($pdo, $k), "key persisted: $k");
}

// ═══════════════════════════════════════════════════════════════════════════════
// 2. PAYMENTS — require_reference for electronic methods
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. Payments: require_reference enforced ──────────────────────\n";

set_setting_raw($pdo, 'mod_payments_require_reference', '1');
set_setting_raw($pdo, 'mod_payments_allow_backdate', '1');

$basePay = [
    'property_id'    => 1,
    'payment_date'   => date('Y-m-d'),
    'payment_method' => 'GCash',
    'or_number'      => 'OR-TEST-001',
    'covers_month'   => (int)date('m'),
    'covers_year'    => (int)date('Y'),
    'pay_dues'       => '1',
    'amount_dues'    => '500',
    // intentionally omit reference_num
];
$r = handle_process_payment($pdo, $basePay, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'GCash without reference rejected when require_reference=1');
assert_contains('Reference number', $r['message'] ?? '', 'error message mentions reference');

// Cash never requires reference
$cashPay = $basePay;
$cashPay['payment_method'] = 'Cash';
$cashPay['or_number'] = 'OR-TEST-002';
$r = handle_process_payment($pdo, $cashPay, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Cash payment OK without reference');

// Toggle off — GCash without ref now allowed
set_setting_raw($pdo, 'mod_payments_require_reference', '0');
$r = handle_process_payment($pdo, array_merge($basePay, ['or_number' => 'OR-TEST-003']),
    $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'GCash without reference allowed when require_reference=0');

// ═══════════════════════════════════════════════════════════════════════════════
// 3. PAYMENTS — backdate gating
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Payments: backdate gating ─────────────────────────────────\n";

set_setting_raw($pdo, 'mod_payments_require_reference', '0');
set_setting_raw($pdo, 'mod_payments_allow_backdate', '0');

$backdated = $basePay;
$backdated['payment_date']   = date('Y-m-d', strtotime('-3 days'));
$backdated['payment_method'] = 'Cash';
$backdated['or_number']      = 'OR-TEST-004';
$r = handle_process_payment($pdo, $backdated, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Backdated payment rejected when allow_backdate=0');
assert_contains('Backdated', $r['message'] ?? '', 'error mentions backdated');

// Re-enable and set narrow window
set_setting_raw($pdo, 'mod_payments_allow_backdate', '1');
set_setting_raw($pdo, 'mod_payments_max_backdate_days', '2');

$tooFar = $backdated;
$tooFar['payment_date'] = date('Y-m-d', strtotime('-30 days'));
$tooFar['or_number']    = 'OR-TEST-005';
$r = handle_process_payment($pdo, $tooFar, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Backdate beyond max_backdate_days rejected');

// Within window OK
$inWindow = $backdated;
$inWindow['payment_date'] = date('Y-m-d', strtotime('-1 day'));
$inWindow['or_number']    = 'OR-TEST-006';
$r = handle_process_payment($pdo, $inWindow, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Backdate within window accepted');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. BOOKINGS — auto_approve, min_advance_hours, max_duration_hours, advance_days
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Bookings: behavior gating ─────────────────────────────────\n";

// Wide-open defaults so we can test each gate independently
set_setting_raw($pdo, 'mod_bookings_advance_days', '60');
set_setting_raw($pdo, 'mod_bookings_allow_same_day', '1');
set_setting_raw($pdo, 'mod_bookings_min_advance_hours', '0');
set_setting_raw($pdo, 'mod_bookings_max_duration_hours', '8');
set_setting_raw($pdo, 'mod_bookings_auto_approve', '1');

$startGood = date('Y-m-d H:i:s', strtotime('+2 days 10:00'));
$endGood   = date('Y-m-d H:i:s', strtotime('+2 days 12:00'));

$bookingBase = [
    'property_id' => 1,
    'amenity'     => 'Test Clubhouse',
    'title'       => 'Behavior test',
    'remarks'     => '',
    'start_time'  => $startGood,
    'end_time'    => $endGood,
];

// auto_approve = 1 → status confirmed
$r = handle_save_booking($pdo, $bookingBase, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Booking accepted with auto_approve=1');
$row = $pdo->query("SELECT status FROM bookings ORDER BY id DESC LIMIT 1")->fetch();
assert_eq('confirmed', $row['status'], 'auto_approve=1 sets status=confirmed');

// auto_approve = 0 → status pending
set_setting_raw($pdo, 'mod_bookings_auto_approve', '0');
$bk2 = $bookingBase;
$bk2['amenity'] = 'Test Clubhouse 2';
$bk2['start_time'] = date('Y-m-d H:i:s', strtotime('+3 days 10:00'));
$bk2['end_time']   = date('Y-m-d H:i:s', strtotime('+3 days 12:00'));
$r = handle_save_booking($pdo, $bk2, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Booking accepted with auto_approve=0');
$row = $pdo->query("SELECT status FROM bookings ORDER BY id DESC LIMIT 1")->fetch();
assert_eq('pending', $row['status'], 'auto_approve=0 sets status=pending');

// max_duration_hours violation
set_setting_raw($pdo, 'mod_bookings_auto_approve', '1');
set_setting_raw($pdo, 'mod_bookings_max_duration_hours', '2');
$bkLong = $bookingBase;
$bkLong['amenity'] = 'Test Hall Long';
$bkLong['start_time'] = date('Y-m-d H:i:s', strtotime('+4 days 09:00'));
$bkLong['end_time']   = date('Y-m-d H:i:s', strtotime('+4 days 18:00'));
$r = handle_save_booking($pdo, $bkLong, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], '9h booking rejected when max_duration_hours=2');
assert_contains('cannot exceed', $r['message'] ?? '', 'duration error message');

// advance_days violation
set_setting_raw($pdo, 'mod_bookings_max_duration_hours', '8');
set_setting_raw($pdo, 'mod_bookings_advance_days', '7');
$bkFar = $bookingBase;
$bkFar['amenity'] = 'Test Hall Far';
$bkFar['start_time'] = date('Y-m-d H:i:s', strtotime('+30 days 10:00'));
$bkFar['end_time']   = date('Y-m-d H:i:s', strtotime('+30 days 12:00'));
$r = handle_save_booking($pdo, $bkFar, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], '30d-out booking rejected when advance_days=7');

// min_advance_hours violation
set_setting_raw($pdo, 'mod_bookings_advance_days', '60');
set_setting_raw($pdo, 'mod_bookings_min_advance_hours', '48');
$bkSoon = $bookingBase;
$bkSoon['amenity'] = 'Test Hall Soon';
$bkSoon['start_time'] = date('Y-m-d H:i:s', strtotime('+2 hours'));
$bkSoon['end_time']   = date('Y-m-d H:i:s', strtotime('+3 hours'));
$r = handle_save_booking($pdo, $bkSoon, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Same-day booking rejected when min_advance_hours=48');
assert_contains('advance notice', $r['message'] ?? '', 'min advance error message');

// allow_same_day off
set_setting_raw($pdo, 'mod_bookings_min_advance_hours', '0');
set_setting_raw($pdo, 'mod_bookings_allow_same_day', '0');
$bkToday = $bookingBase;
$bkToday['amenity'] = 'Test Hall Today';
$bkToday['start_time'] = date('Y-m-d') . ' 14:00:00';
$bkToday['end_time']   = date('Y-m-d') . ' 15:00:00';
$r = handle_save_booking($pdo, $bkToday, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Same-day booking rejected when allow_same_day=0');

// ═══════════════════════════════════════════════════════════════════════════════
// 5. VIOLATIONS — require_photo
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 5. Violations: require_photo enforced ────────────────────────\n";

set_setting_raw($pdo, 'mod_violations_require_photo', '1');
$_POST  = [
    'property_id'    => 1,
    'violation_type' => 'Noise',
    'description'    => 'test',
    'violation_date' => date('Y-m-d'),
    'severity'       => 'low',
    'status'         => 'Open',
    'date_reported'  => date('Y-m-d'),
];
$_FILES = [];
$r = handle_save_violation($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Violation without photo rejected when require_photo=1');
assert_contains('Photo', $r['message'] ?? '', 'photo-required error message');

set_setting_raw($pdo, 'mod_violations_require_photo', '0');
$r = handle_save_violation($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Violation w/o photo accepted when require_photo=0');
$_POST = [];

// ═══════════════════════════════════════════════════════════════════════════════
// 6. GATE PASSES — validity_hours cap
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 6. Gate passes: validity_hours cap ───────────────────────────\n";

set_setting_raw($pdo, 'mod_gatepass_validity_hours', '24');
$gpBase = [
    'property_id' => 1,
    'pass_type'   => 'visitor',
    'visitor_name'=> 'Test Visitor',
    'valid_from'  => date('Y-m-d H:i:s'),
    'valid_until' => date('Y-m-d H:i:s', strtotime('+12 hours')),
    'max_entries' => 1,
];
$r = handle_create_gate_pass($pdo, $gpBase, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], '12h gate pass OK when cap=24h');

$gpLong = $gpBase;
$gpLong['valid_until'] = date('Y-m-d H:i:s', strtotime('+72 hours'));
$gpLong['visitor_name'] = 'Test Long Visitor';
$r = handle_create_gate_pass($pdo, $gpLong, $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], '72h gate pass rejected when cap=24h');
assert_contains('cannot exceed', $r['message'] ?? '', 'gate pass cap error message');

// Cap = 0 means unlimited
set_setting_raw($pdo, 'mod_gatepass_validity_hours', '0');
$gpLong['visitor_name'] = 'Test Unlimited';
$r = handle_create_gate_pass($pdo, $gpLong, $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], '72h gate pass OK when cap=0 (unlimited)');

// ═══════════════════════════════════════════════════════════════════════════════
// SUMMARY
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n────────────────────────────────────────────────────────────────\n";
echo "Tests run: $tests_run | Passed: $tests_passed | Failed: $tests_failed\n";
if ($tests_failed > 0) {
    foreach ($failures as $f) { echo "$f\n"; }
    exit(1);
}
exit(0);
