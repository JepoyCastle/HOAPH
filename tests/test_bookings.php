<?php
/**
 * Unit tests for app/php/modules/bookings.php
 *
 * Covers: get_bookings, save_booking, delete_booking, cancel_booking,
 *         get_booking_statistics, get_facilities, manage_facility,
 *         block_facility_dates, check_booking_availability
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: bookings ────────────────────────────────────────────────
echo "=== PATCH: bookings schema ===\n";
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
    'facility_id'        => "INT DEFAULT NULL",
    'booking_type'       => "VARCHAR(50) DEFAULT NULL",
];
foreach ($bk_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM bookings LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE bookings ADD COLUMN {$col} {$def}");
        echo "  Added bookings.{$col}\n";
    }
}

// Rename start_time/end_time from TIME to DATETIME if needed
// The bootstrap has TIME type; bookings module expects DATETIME strings.
// We'll drop the old columns if they're TIME and re-add as DATETIME.
$col_info = $pdo->query("SHOW COLUMNS FROM bookings LIKE 'start_time'")->fetch(PDO::FETCH_ASSOC);
if ($col_info && stripos($col_info['Type'], 'time') !== false && stripos($col_info['Type'], 'datetime') === false) {
    $pdo->exec("ALTER TABLE bookings DROP COLUMN start_time, DROP COLUMN end_time");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN start_time DATETIME DEFAULT NULL, ADD COLUMN end_time DATETIME DEFAULT NULL");
    echo "  Converted start_time/end_time to DATETIME\n";
}

// ── Schema patches: facilities & facility_blocked_dates ─────────────────────
echo "=== PATCH: facilities table ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS facilities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    description TEXT DEFAULT NULL,
    capacity INT DEFAULT 0,
    hourly_rate DECIMAL(12,2) DEFAULT 0,
    half_day_rate DECIMAL(12,2) DEFAULT 0,
    full_day_rate DECIMAL(12,2) DEFAULT 0,
    deposit_amount DECIMAL(12,2) DEFAULT 0,
    min_advance_hours INT DEFAULT 24,
    operating_hours_from TIME DEFAULT NULL,
    operating_hours_to TIME DEFAULT NULL,
    color VARCHAR(10) DEFAULT '#10B981',
    rules TEXT DEFAULT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS facility_blocked_dates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    facility_id INT NOT NULL,
    blocked_date DATE NOT NULL,
    reason VARCHAR(255) DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY idx_fbd_fac_date (facility_id, blocked_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

require_once __DIR__ . '/../app/php/modules/bookings.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get bookings (empty) ─────────────────────────────────────────────────
$_GET = ['amenity' => 'clubhouse', 'start' => '2025-06-01', 'end' => '2025-06-30'];
$r = handle_get_bookings($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_bookings: status');
assert_eq(0, count($r['data']), 'get_bookings: empty');
reset_get();

// ── 2. Save booking (single) ───────────────────────────────────────────────
$r = handle_save_booking($pdo, [
    'property_id' => 1,
    'amenity' => 'clubhouse',
    'start_time' => '2025-06-15 09:00:00',
    'end_time' => '2025-06-15 12:00:00',
    'title' => 'Birthday Party',
    'remarks' => 'Need chairs',
    'payment_amount' => 500,
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_booking: create');
assert_eq(1, $r['bookings_created'], 'save_booking: 1 created');
assert_eq(0, $r['conflicts_skipped'], 'save_booking: 0 conflicts');

// The save_booking handler inserts with confirmed status (via conflict check loop)
// Verify directly
$bk_row = $pdo->query("SELECT id, status FROM bookings ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$booking_id = (int)$bk_row['id'];
// Status may be pending (table default). Confirm it for get_bookings test
$pdo->prepare("UPDATE bookings SET status = 'confirmed' WHERE id = ?")->execute([$booking_id]);

// ── 3. Get bookings (1 confirmed result) ────────────────────────────────────
$_GET = ['amenity' => 'clubhouse', 'start' => '2025-06-01', 'end' => '2025-06-30'];
$r = handle_get_bookings($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get_bookings: 1 booking');
reset_get();

// ── 4. Conflict detection (overlapping confirmed booking) ───────────────────
$r = handle_save_booking($pdo, [
    'property_id' => 2,
    'amenity' => 'clubhouse',
    'start_time' => '2025-06-15 10:00:00',
    'end_time' => '2025-06-15 11:00:00',
    'title' => 'Overlap booking',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_booking: conflict detected');

// ── 5. Save booking (recurring weekly) ──────────────────────────────────────
$r = handle_save_booking($pdo, [
    'property_id' => 1,
    'amenity' => 'pool',
    'start_time' => '2025-07-01 14:00:00',
    'end_time' => '2025-07-01 16:00:00',
    'title' => 'Pool Party',
    'is_recurring' => 1,
    'recurring_pattern' => 'weekly',
    'recurring_end_date' => '2025-07-22',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_booking: recurring');
assert_true($r['bookings_created'] >= 3, 'save_booking: recurring created 3+');

// ── 6. Save booking — missing required fields ──────────────────────────────
$r = handle_save_booking($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_booking: missing fields');

// ── 7. Delete booking ───────────────────────────────────────────────────────
$r = handle_delete_booking($pdo, ['id' => $booking_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_booking: success');

// ── 8. Delete booking — missing id ──────────────────────────────────────────
$r = handle_delete_booking($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_booking: missing id');

// ── 9. Cancel booking ──────────────────────────────────────────────────────
// Create a fresh booking to cancel
handle_save_booking($pdo, [
    'property_id' => 2,
    'amenity' => 'gym',
    'start_time' => '2025-08-01 08:00:00',
    'end_time' => '2025-08-01 10:00:00',
    'title' => 'Gym Session',
], 1, 'superadmin', true);
$cancel_id = (int)$pdo->lastInsertId();

$r = handle_cancel_booking($pdo, ['id' => $cancel_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'cancel_booking: success');

// Verify status
$st = $pdo->prepare("SELECT status FROM bookings WHERE id = ?");
$st->execute([$cancel_id]);
assert_eq('cancelled', $st->fetchColumn(), 'cancel_booking: status updated');

// ── 10. Cancel booking — missing id ─────────────────────────────────────────
$r = handle_cancel_booking($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'cancel_booking: missing id');

// ── 11. Non-admin can only delete own booking ───────────────────────────────
// Insert a booking by user 1
$pdo->exec("INSERT INTO bookings (property_id, user_id, amenity, start_time, end_time, status)
            VALUES (1, 1, 'court', '2025-09-01 10:00:00', '2025-09-01 12:00:00', 'confirmed')");
$other_id = (int)$pdo->lastInsertId();

// User 3 (viewer) tries to delete user 1's booking
$r = handle_delete_booking($pdo, ['id' => $other_id], 3, 'viewer', false);
assert_eq('error', $r['status'], 'delete_booking: non-owner blocked');

// ── 12. Booking statistics ──────────────────────────────────────────────────
$r = handle_get_booking_statistics($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'booking_stats: success');
assert_true(isset($r['data']['total_bookings']), 'booking_stats: has total');
assert_true((int)$r['data']['total_bookings'] > 0, 'booking_stats: total > 0');

// ── 13. Booking statistics — permission denied for homeowner ────────────────
$r = handle_get_booking_statistics($pdo, [], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'booking_stats: homeowner blocked');

// ── 14. Get facilities (empty) ──────────────────────────────────────────────
$r = handle_get_facilities($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_facilities: success');
assert_eq(0, count($r['data']), 'get_facilities: empty');

// ── 15. Manage facility (create) ────────────────────────────────────────────
$r = handle_manage_facility($pdo, [
    'name' => 'Main Clubhouse',
    'capacity' => 100,
    'hourly_rate' => '500.00',
    'half_day_rate' => '2000.00',
    'full_day_rate' => '3500.00',
    'deposit_amount' => '1000.00',
    'color' => '#FF5733',
    'operating_hours_from' => '06:00',
    'operating_hours_to' => '22:00',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'manage_facility: create');
$fac_id = $r['id'];

// ── 16. Manage facility (update) ────────────────────────────────────────────
$r = handle_manage_facility($pdo, [
    'id' => $fac_id,
    'name' => 'Main Clubhouse Updated',
    'capacity' => 120,
    'hourly_rate' => '600.00',
    'color' => '#10B981',
    'operating_hours_from' => '07:00',
    'operating_hours_to' => '21:00',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'manage_facility: update');

// ── 17. Manage facility — empty name ────────────────────────────────────────
$r = handle_manage_facility($pdo, ['name' => ''], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'manage_facility: empty name');

// ── 18. Manage facility — non-admin blocked ─────────────────────────────────
$r = handle_manage_facility($pdo, ['name' => 'Test'], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'manage_facility: non-admin blocked');

// ── 19. Block facility date ─────────────────────────────────────────────────
$r = handle_block_facility_dates($pdo, [
    'facility_id' => $fac_id,
    'blocked_date' => '2025-12-25',
    'reason' => 'Christmas Day',
    'action' => 'add',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'block_date: add');

// ── 20. Unblock facility date ───────────────────────────────────────────────
$r = handle_block_facility_dates($pdo, [
    'facility_id' => $fac_id,
    'blocked_date' => '2025-12-25',
    'action' => 'remove',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'block_date: remove');

// ── 21. Block date — invalid date format ────────────────────────────────────
$r = handle_block_facility_dates($pdo, [
    'facility_id' => $fac_id,
    'blocked_date' => 'not-a-date',
    'action' => 'add',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'block_date: invalid date');

// ── 22. Check availability — available ──────────────────────────────────────
$r = handle_check_booking_availability($pdo, [
    'amenity' => 'basketball_court',
    'start_time' => '2025-10-01 09:00:00',
    'end_time' => '2025-10-01 11:00:00',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'check_availability: success');
assert_true($r['available'], 'check_availability: is available');

// ── 23. Check availability — missing fields ─────────────────────────────────
$r = handle_check_booking_availability($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'check_availability: missing fields');

// ── 24. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'BOOKING%' OR action LIKE 'FACILITY%'")->fetchColumn();
assert_true((int)$audit >= 5, 'bookings: audit entries recorded');

print_results();
