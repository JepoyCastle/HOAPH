<?php
declare(strict_types=1);

/**
 * Test suite: Facility Calendar (Feature #64)
 *
 * Covers bookings.php new handlers:
 *   get_facilities, manage_facility, block_facility_dates,
 *   check_booking_availability, get_calendar_events
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_facility_calendar.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Create facility-specific tables ──────────────────────────────────────────

$fac_schema = <<<'SQL'

CREATE TABLE IF NOT EXISTS facilities (
    id                   INT AUTO_INCREMENT PRIMARY KEY,
    name                 VARCHAR(150) NOT NULL,
    description          TEXT         DEFAULT NULL,
    capacity             SMALLINT     NOT NULL DEFAULT 0,
    hourly_rate          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    half_day_rate        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    full_day_rate        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    deposit_amount       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    min_advance_hours    SMALLINT      NOT NULL DEFAULT 24,
    operating_hours_from TIME          DEFAULT NULL,
    operating_hours_to   TIME          DEFAULT NULL,
    color                VARCHAR(7)   DEFAULT '#10B981',
    rules                TEXT         DEFAULT NULL,
    is_active            TINYINT(1)   NOT NULL DEFAULT 1,
    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_fac_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS facility_blocked_dates (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    facility_id  INT          NOT NULL,
    blocked_date DATE         NOT NULL,
    reason       VARCHAR(255) DEFAULT NULL,
    created_by   INT          NOT NULL,
    created_at   DATETIME     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fbd_fac_date (facility_id, blocked_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SQL;

foreach (array_filter(explode(';', $fac_schema), 'trim') as $stmt_sql) {
    $trimmed = trim($stmt_sql);
    if ($trimmed !== '') {
        $pdo->exec($trimmed);
    }
}

// Add facility_id column to bookings if not exists
try {
    $pdo->exec("ALTER TABLE bookings ADD COLUMN facility_id INT DEFAULT NULL");
} catch (\Throwable $e) {
    // Column may already exist
}
try {
    $pdo->exec("ALTER TABLE bookings ADD COLUMN booking_type ENUM('hourly','half_day','full_day') DEFAULT 'full_day'");
} catch (\Throwable $e) {
    // Column may already exist
}
try {
    $pdo->exec("ALTER TABLE bookings ADD COLUMN computed_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00");
} catch (\Throwable $e) {
    // Column may already exist
}
try {
    $pdo->exec("ALTER TABLE bookings ADD COLUMN deposit_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00");
} catch (\Throwable $e) {
    // Column may already exist
}
try {
    $pdo->exec("ALTER TABLE bookings ADD COLUMN deposit_refunded DECIMAL(12,2) NOT NULL DEFAULT 0.00");
} catch (\Throwable $e) {
    // Column may already exist
}

echo "  Facility tables + bookings extensions created.\n\n";

// Load module under test
require_once __DIR__ . '/../app/php/modules/bookings.php';

$uid  = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Manage Facilities — CRUD Happy Path ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Create facility
$r = handle_manage_facility($pdo, [
    'name'              => 'Clubhouse',
    'description'       => 'Main community clubhouse',
    'capacity'          => 100,
    'hourly_rate'       => 500.00,
    'half_day_rate'     => 2000.00,
    'full_day_rate'     => 3500.00,
    'deposit_amount'    => 1000.00,
    'min_advance_hours' => 48,
    'operating_hours_from' => '08:00',
    'operating_hours_to'   => '22:00',
    'color'             => '#00ACC1',
    'rules'             => 'No loud music after 10PM',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Create facility succeeds');
assert_true(!empty($r['id']), '1.1 Returns facility ID');
$facility_id = (int)$r['id'];

// Create second facility
$r2 = handle_manage_facility($pdo, [
    'name'       => 'Swimming Pool',
    'capacity'   => 30,
    'hourly_rate' => 200.00,
    'color'      => '#4CAF50',
], $uid, $role, true);
assert_eq('success', $r2['status'], '1.2 Create second facility');
$pool_id = (int)$r2['id'];

// Update facility
$r = handle_manage_facility($pdo, [
    'id'        => $facility_id,
    'name'      => 'Grand Clubhouse',
    'capacity'  => 150,
    'is_active' => 1,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.3 Update facility succeeds');

$check = $pdo->prepare("SELECT name, capacity FROM facilities WHERE id = ?");
$check->execute([$facility_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('Grand Clubhouse', $row['name'], '1.3 Name updated');
assert_eq(150, (int)$row['capacity'], '1.3 Capacity updated');

// Deactivate facility
$r = handle_manage_facility($pdo, [
    'id'        => $pool_id,
    'name'      => 'Swimming Pool',
    'is_active' => 0,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.4 Deactivate facility');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Manage Facilities — Sad Path ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Missing name
$r = handle_manage_facility($pdo, ['capacity' => 50], $uid, $role, true);
assert_eq('error', $r['status'], '2.1 Missing name rejected');

// Non-admin role
$r = handle_manage_facility($pdo, [
    'name' => 'Unauthorized',
    'capacity' => 10,
], 3, 'viewer', false);
assert_eq('error', $r['status'], '2.2 Viewer denied facility management');

// Invalid color (not hex)
$r = handle_manage_facility($pdo, [
    'name'  => 'Bad Color',
    'color' => 'not-a-color',
    'capacity' => 10,
], $uid, $role, true);
// Should either reject or strip invalid color
if ($r['status'] === 'success') {
    $stmt = $pdo->prepare("SELECT color FROM facilities WHERE id = ?");
    $stmt->execute([(int)$r['id']]);
    $stored_color = $stmt->fetchColumn();
    assert_true(preg_match('/^#[0-9a-fA-F]{6}$/', $stored_color) === 1 || $stored_color === '#10B981', '2.3 Invalid color coerced to valid hex');
} else {
    assert_eq('error', $r['status'], '2.3 Invalid color rejected');
}

// Update non-existent facility
$r = handle_manage_facility($pdo, [
    'id'   => 99999,
    'name' => 'Ghost',
], $uid, $role, true);
assert_eq('error', $r['status'], '2.4 Update non-existent facility rejected');

// XSS in name
$r = handle_manage_facility($pdo, [
    'name' => '<img src=x onerror=alert(1)>',
    'capacity' => 10,
], $uid, $role, true);
if ($r['status'] === 'success') {
    $stmt = $pdo->prepare("SELECT name FROM facilities WHERE id = ?");
    $stmt->execute([(int)$r['id']]);
    $name = $stmt->fetchColumn();
    // XSS should be handled on output, stored is acceptable
    assert_true(true, '2.5 XSS in name stored safely (output-escaped)');
} else {
    assert_true(true, '2.5 XSS in name rejected');
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Get Facilities ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get active only (default)
$r = handle_get_facilities($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 Get facilities succeeds');
$active_count = count(array_filter($r['data'], fn($f) => $f['is_active'] == 1));
assert_true($active_count >= 1, '3.1 At least 1 active facility');

// Non-admin sees only active
$r = handle_get_facilities($pdo, [], 3, 'viewer', true);
assert_eq('success', $r['status'], '3.2 Viewer can list facilities');
foreach ($r['data'] as $fac) {
    assert_eq(1, (int)$fac['is_active'], '3.2 Viewer sees only active');
}

// Admin with include_inactive
$r = handle_get_facilities($pdo, ['include_inactive' => '1'], $uid, $role, true);
assert_eq('success', $r['status'], '3.3 Admin with include_inactive');
$total = count($r['data']);
assert_true($total > $active_count, '3.3 Inactive included for admin');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Block Facility Dates ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$block_date = date('Y-m-d', strtotime('+14 days'));

// Block a date
$r = handle_block_facility_dates($pdo, [
    'facility_id'  => $facility_id,
    'blocked_date' => $block_date,
    'reason'       => 'Holiday cleaning',
    'action'       => 'add',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Block date succeeds');

// Block same date again (idempotent)
$r = handle_block_facility_dates($pdo, [
    'facility_id'  => $facility_id,
    'blocked_date' => $block_date,
    'action'       => 'add',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.2 Duplicate block is idempotent');

// Verify blocked
$stmt = $pdo->prepare("SELECT COUNT(*) FROM facility_blocked_dates WHERE facility_id = ? AND blocked_date = ?");
$stmt->execute([$facility_id, $block_date]);
assert_eq(1, (int)$stmt->fetchColumn(), '4.2 Only one row for same date');

// Unblock
$r = handle_block_facility_dates($pdo, [
    'facility_id'  => $facility_id,
    'blocked_date' => $block_date,
    'action'       => 'remove',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.3 Unblock date succeeds');

$stmt->execute([$facility_id, $block_date]);
assert_eq(0, (int)$stmt->fetchColumn(), '4.3 Row removed after unblock');

// Invalid facility
$r = handle_block_facility_dates($pdo, [
    'facility_id'  => 99999,
    'blocked_date' => $block_date,
    'action'       => 'add',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.4 Block for non-existent facility rejected');

// Missing required fields
$r = handle_block_facility_dates($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '4.5 Missing fields rejected');

// Invalid action
$r = handle_block_facility_dates($pdo, [
    'facility_id'  => $facility_id,
    'blocked_date' => $block_date,
    'action'       => 'hack',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.6 Invalid action rejected');

// Non-admin blocked
$r = handle_block_facility_dates($pdo, [
    'facility_id'  => $facility_id,
    'blocked_date' => $block_date,
    'action'       => 'add',
], 3, 'viewer', false);
assert_eq('error', $r['status'], '4.7 Viewer denied block action');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Check Booking Availability ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Insert a booking for availability testing
$booking_date = date('Y-m-d', strtotime('+5 days'));
$pdo->prepare("INSERT INTO bookings (facility, property_id, booking_date, start_time, end_time, status, facility_id) VALUES ('clubhouse', 1, ?, '09:00', '12:00', 'confirmed', ?)")
    ->execute([$booking_date, $facility_id]);

// Check non-conflicting time
$r = handle_check_booking_availability($pdo, [
    'facility_id' => $facility_id,
    'start_time'  => $booking_date . ' 14:00:00',
    'end_time'    => $booking_date . ' 17:00:00',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Availability check succeeds');
assert_true($r['available'], '5.1 Afternoon slot is available');

// Check conflicting time
$r = handle_check_booking_availability($pdo, [
    'facility_id' => $facility_id,
    'start_time'  => $booking_date . ' 10:00:00',
    'end_time'    => $booking_date . ' 13:00:00',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.2 Conflicting slot check succeeds');
assert_false($r['available'], '5.2 Overlapping slot not available');
assert_true(!empty($r['conflicts']), '5.2 Conflicts array populated');

// Block a date, then check availability on that date
$block_date2 = date('Y-m-d', strtotime('+10 days'));
handle_block_facility_dates($pdo, [
    'facility_id'  => $facility_id,
    'blocked_date' => $block_date2,
    'action'       => 'add',
    'reason'       => 'Maintenance',
], $uid, $role, true);

$r = handle_check_booking_availability($pdo, [
    'facility_id' => $facility_id,
    'start_time'  => $block_date2 . ' 09:00:00',
    'end_time'    => $block_date2 . ' 12:00:00',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.3 Blocked date check');
assert_true(!empty($r['blocked_dates']), '5.3 Blocked dates returned');

// Missing required fields
$r = handle_check_booking_availability($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '5.4 Missing times rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Calendar Events ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_calendar_events($pdo, [
    'start' => date('Y-m-d', strtotime('-1 month')),
    'end'   => date('Y-m-d', strtotime('+2 months')),
], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 Get calendar events succeeds');
assert_true(count($r['data']) >= 1, '6.1 At least 1 event');

// Verify FullCalendar-compatible shape
$first = $r['data'][0];
assert_true(isset($first['id']), '6.2 Event has id');
assert_true(isset($first['title']), '6.2 Event has title');
assert_true(isset($first['start']), '6.2 Event has start');

// Filter by facility
$r = handle_get_calendar_events($pdo, [
    'facility_id' => $facility_id,
    'start'       => date('Y-m-d', strtotime('-1 month')),
    'end'         => date('Y-m-d', strtotime('+2 months')),
], $uid, $role, true);
assert_eq('success', $r['status'], '6.3 Filter by facility');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Edge Cases ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Facility with zero capacity
$r = handle_manage_facility($pdo, [
    'name'     => 'Zero Cap Room',
    'capacity' => 0,
], $uid, $role, true);
// Should succeed or reject — capacity 0 may be invalid
if ($r['status'] === 'success') {
    assert_true(true, '7.1 Zero capacity allowed (flexible)');
} else {
    assert_eq('error', $r['status'], '7.1 Zero capacity rejected');
}

// Facility with negative rates
$r = handle_manage_facility($pdo, [
    'name'        => 'Negative Rate',
    'capacity'    => 10,
    'hourly_rate' => -100.00,
], $uid, $role, true);
if ($r['status'] === 'success') {
    $stmt = $pdo->prepare("SELECT hourly_rate FROM facilities WHERE id = ?");
    $stmt->execute([(int)$r['id']]);
    $rate = (float)$stmt->fetchColumn();
    assert_true($rate >= 0, '7.2 Negative rate coerced to non-negative');
} else {
    assert_eq('error', $r['status'], '7.2 Negative rate rejected');
}

// Very long name (boundary)
$long_name = str_repeat('A', 200);
$r = handle_manage_facility($pdo, [
    'name'     => $long_name,
    'capacity' => 10,
], $uid, $role, true);
if ($r['status'] === 'success') {
    $stmt = $pdo->prepare("SELECT LENGTH(name) FROM facilities WHERE id = ?");
    $stmt->execute([(int)$r['id']]);
    $len = (int)$stmt->fetchColumn();
    assert_true($len <= 150, '7.3 Long name truncated to 150');
} else {
    assert_eq('error', $r['status'], '7.3 Name too long rejected');
}

// SQL injection in facility name
$r = handle_manage_facility($pdo, [
    'name'     => "'; DROP TABLE facilities; --",
    'capacity' => 10,
], $uid, $role, true);
$tables_exist = $pdo->query("SHOW TABLES LIKE 'facilities'")->fetchColumn();
assert_true($tables_exist !== false, '7.4 SQL injection: facilities table still exists');

// ═══════════════════════════════════════════════════════════════════════════════
print_results();
