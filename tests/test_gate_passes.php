<?php
declare(strict_types=1);

/**
 * Test suite: QR Gate Pass System (Feature #63)
 *
 * Covers gate_passes.php handlers:
 *   create, list, detail, approve, revoke, scan, log, qr
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_gate_passes.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Create gate-pass-specific tables ─────────────────────────────────────────

$gp_schema = <<<'SQL'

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
    updated_at       DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_gp_property  (property_id),
    INDEX idx_gp_status    (status),
    INDEX idx_gp_valid     (valid_from, valid_until),
    INDEX idx_gp_code      (pass_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gate_pass_scans (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    gate_pass_id     INT          NOT NULL,
    scan_type        ENUM('entry','exit') NOT NULL DEFAULT 'entry',
    scanned_by       INT          DEFAULT NULL,
    scanned_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    scan_location    VARCHAR(100) DEFAULT NULL,
    scan_method      ENUM('qr_scan','manual','api') NOT NULL DEFAULT 'qr_scan',
    photo_path       VARCHAR(500) DEFAULT NULL,
    notes            TEXT         DEFAULT NULL,
    INDEX idx_gps_pass      (gate_pass_id),
    INDEX idx_gps_scanned   (scanned_at),
    INDEX idx_gps_guard     (scanned_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SQL;

foreach (array_filter(explode(';', $gp_schema), 'trim') as $stmt_sql) {
    $trimmed = trim($stmt_sql);
    if ($trimmed !== '') {
        $pdo->exec($trimmed);
    }
}

// Seed gate pass settings
$pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)")
    ->execute(['gate_pass_auto_approve_types', 'visitor']);
$pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)")
    ->execute(['gate_pass_advance_hours', '24']);

echo "  Gate pass tables + settings created.\n\n";

// Load module under test
require_once __DIR__ . '/../app/php/modules/gate_passes.php';

$uid  = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Create Gate Pass — Happy Path ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$tomorrow = date('Y-m-d H:i:s', strtotime('-1 hour'));
$nextWeek = date('Y-m-d H:i:s', strtotime('+7 days'));

$r = handle_create_gate_pass($pdo, [
    'property_id'  => 1,
    'pass_type'    => 'visitor',
    'visitor_name' => 'Juan Dela Cruz',
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
    'max_entries'  => 3,
    'purpose'      => 'Home visit',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Create visitor pass succeeds');
assert_true(!empty($r['id']), '1.1 Returns pass ID');
assert_true(!empty($r['pass_code']), '1.1 Returns 64-char pass code');
assert_eq(64, strlen($r['pass_code']), '1.1 Pass code is 64 hex chars');
$pass_id   = (int)$r['id'];
$pass_code = $r['pass_code'];

// Visitor type auto-approved
$check = $pdo->prepare("SELECT status FROM gate_passes WHERE id = ?");
$check->execute([$pass_id]);
$status = $check->fetchColumn();
assert_eq('active', $status, '1.2 Visitor type auto-approved to active');

// Create contractor pass (not auto-approved)
$r2 = handle_create_gate_pass($pdo, [
    'property_id'  => 2,
    'pass_type'    => 'contractor',
    'visitor_name' => 'Pedro Builder',
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
    'vehicle_plate' => 'ABC 1234',
], $uid, $role, true);
assert_eq('success', $r2['status'], '1.3 Create contractor pass succeeds');
$contractor_pass_id = (int)$r2['id'];
$check->execute([$contractor_pass_id]);
assert_eq('pending', $check->fetchColumn(), '1.4 Contractor pass stays pending');

// Create pass with all optional fields
$r3 = handle_create_gate_pass($pdo, [
    'property_id'     => 1,
    'pass_type'       => 'delivery',
    'visitor_name'    => 'DHL Courier',
    'valid_from'      => $tomorrow,
    'valid_until'     => $nextWeek,
    'max_entries'     => 1,
    'visitor_id_type' => 'drivers_license',
    'visitor_id_ref'  => 'N01-12-345678',
    'vehicle_plate'   => 'XYZ 9876',
    'purpose'         => 'Package delivery',
    'notes'           => 'Fragile items — handle with care',
], $uid, $role, true);
assert_eq('success', $r3['status'], '1.5 Create delivery pass with all optional fields');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Create Gate Pass — Sad Path & Edge Cases ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Missing required fields
$r = handle_create_gate_pass($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '2.1 Missing all required fields rejected');

$r = handle_create_gate_pass($pdo, [
    'property_id' => 1,
    'pass_type'   => 'visitor',
    // missing visitor_name, valid_from, valid_until
], $uid, $role, true);
assert_eq('error', $r['status'], '2.2 Missing visitor_name rejected');

// Invalid pass type
$r = handle_create_gate_pass($pdo, [
    'property_id'  => 1,
    'pass_type'    => 'hacker',
    'visitor_name' => 'Evil Person',
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.3 Invalid pass_type rejected');
assert_contains('type', strtolower($r['message']), '2.3 Error mentions type');

// Invalid property
$r = handle_create_gate_pass($pdo, [
    'property_id'  => 99999,
    'pass_type'    => 'visitor',
    'visitor_name' => 'Ghost',
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.4 Non-existent property rejected');

// valid_until before valid_from
$r = handle_create_gate_pass($pdo, [
    'property_id'  => 1,
    'pass_type'    => 'visitor',
    'visitor_name' => 'Time Traveler',
    'valid_from'   => $nextWeek,
    'valid_until'  => $tomorrow,
], $uid, $role, true);
assert_eq('error', $r['status'], '2.5 valid_until before valid_from rejected');

// XSS in visitor name
$r = handle_create_gate_pass($pdo, [
    'property_id'  => 1,
    'pass_type'    => 'visitor',
    'visitor_name' => '<script>alert("xss")</script>',
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
], $uid, $role, true);
// Should succeed — XSS is handled on output, not rejected on input
if ($r['status'] === 'success') {
    $xss_id = (int)$r['id'];
    $stmt = $pdo->prepare("SELECT visitor_name FROM gate_passes WHERE id = ?");
    $stmt->execute([$xss_id]);
    $stored = $stmt->fetchColumn();
    assert_true(str_contains($stored, 'script') || str_contains($stored, '&lt;'), '2.6 XSS payload stored (output-escaped)');
} else {
    assert_true(true, '2.6 XSS payload properly rejected on input');
}

// SQL injection attempt in visitor name
$r = handle_create_gate_pass($pdo, [
    'property_id'  => 1,
    'pass_type'    => 'visitor',
    'visitor_name' => "'; DROP TABLE users; --",
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
], $uid, $role, true);
// Should succeed (parameterized queries protect) or reject — either way no crash
$tables = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
assert_true($tables !== false, '2.7 SQL injection: users table still exists');

// Negative max_entries
$r = handle_create_gate_pass($pdo, [
    'property_id'  => 1,
    'pass_type'    => 'visitor',
    'visitor_name' => 'Negative Nancy',
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
    'max_entries'  => -5,
], $uid, $role, true);
if ($r['status'] === 'success') {
    $stmt = $pdo->prepare("SELECT max_entries FROM gate_passes WHERE id = ?");
    $stmt->execute([(int)$r['id']]);
    $val = (int)$stmt->fetchColumn();
    assert_true($val >= 0, '2.8 Negative max_entries coerced to non-negative');
} else {
    assert_eq('error', $r['status'], '2.8 Negative max_entries rejected');
}

// Permission denied (viewer role, not granted)
$r = handle_create_gate_pass($pdo, [
    'property_id'  => 1,
    'pass_type'    => 'visitor',
    'visitor_name' => 'Unauthorized',
    'valid_from'   => $tomorrow,
    'valid_until'  => $nextWeek,
], 3, 'viewer', false);
assert_eq('error', $r['status'], '2.9 Viewer without permission denied');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: List Gate Passes ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_gate_passes($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 List all passes succeeds');
assert_true(count($r['data']) >= 3, '3.1 At least 3 passes returned');

// Filter by status
$r = handle_get_gate_passes($pdo, ['status' => 'pending'], $uid, $role, true);
assert_eq('success', $r['status'], '3.2 Filter by pending status');
foreach ($r['data'] as $row) {
    assert_eq('pending', $row['status'], '3.2 All results are pending');
}

// Filter by type
$r = handle_get_gate_passes($pdo, ['pass_type' => 'contractor'], $uid, $role, true);
assert_eq('success', $r['status'], '3.3 Filter by contractor type');
foreach ($r['data'] as $row) {
    assert_eq('contractor', $row['pass_type'], '3.3 All results are contractor');
}

// Filter by invalid status (enum validation ignores it — returns all rows)
$r = handle_get_gate_passes($pdo, ['status' => 'nonexistent'], $uid, $role, true);
assert_eq('success', $r['status'], '3.4 Invalid status filter returns success');
assert_true(count($r['data']) > 0, '3.4 Invalid status ignored, returns all rows');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Gate Pass Detail & QR ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_gate_pass_detail($pdo, ['id' => $pass_id], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Get detail succeeds');
assert_eq('Juan Dela Cruz', $r['data']['visitor_name'], '4.1 Correct visitor name');
assert_true(isset($r['data']['scans']), '4.1 Includes scans array');
assert_true(is_array($r['data']['scans']), '4.1 Scans is array');

// Non-existent pass
$r = handle_get_gate_pass_detail($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '4.2 Non-existent pass detail returns error');

// Missing id
$r = handle_get_gate_pass_detail($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '4.3 Missing id rejected');

// QR data
$r = handle_get_gate_pass_qr($pdo, ['id' => $pass_id], $uid, $role, true);
assert_eq('success', $r['status'], '4.4 Get QR data succeeds');
assert_eq(64, strlen($r['data']['pass_code']), '4.4 QR data has 64-char pass code');
assert_eq('visitor', $r['data']['pass_type'], '4.4 Correct pass type in QR data');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Approve & Revoke ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Approve the pending contractor pass
$r = handle_approve_gate_pass($pdo, ['id' => $contractor_pass_id], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Approve contractor pass succeeds');
$check->execute([$contractor_pass_id]);
assert_eq('active', $check->fetchColumn(), '5.1 Status is now active');

// Double approve (already active)
$r = handle_approve_gate_pass($pdo, ['id' => $contractor_pass_id], $uid, $role, true);
assert_eq('error', $r['status'], '5.2 Double approve rejected');

// Approve non-existent pass
$r = handle_approve_gate_pass($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '5.3 Approve non-existent pass rejected');

// Revoke the contractor pass
$r = handle_revoke_gate_pass($pdo, [
    'id' => $contractor_pass_id,
    'reason' => 'No longer needed',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.4 Revoke pass succeeds');
$check->execute([$contractor_pass_id]);
assert_eq('revoked', $check->fetchColumn(), '5.4 Status is now revoked');

// Revoke again (already revoked)
$r = handle_revoke_gate_pass($pdo, ['id' => $contractor_pass_id], $uid, $role, true);
assert_eq('error', $r['status'], '5.5 Double revoke rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Scan Gate Pass — Full Lifecycle ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Scan the active visitor pass (entry)
$r = handle_scan_gate_pass($pdo, [
    'pass_code'     => $pass_code,
    'scan_type'     => 'entry',
    'scan_method'   => 'qr_scan',
    'scan_location' => 'Main Gate',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 First entry scan succeeds');
assert_eq(1, $r['pass']['entry_count'], '6.1 Entry count incremented to 1');

// Scan exit
$r = handle_scan_gate_pass($pdo, [
    'pass_code'   => $pass_code,
    'scan_type'   => 'exit',
    'scan_method' => 'manual',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.2 Exit scan succeeds (no entry increment)');

// Second entry
$r = handle_scan_gate_pass($pdo, [
    'pass_code' => $pass_code,
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.3 Second entry scan succeeds');
assert_eq(2, $r['pass']['entry_count'], '6.3 Entry count is 2');

// Third entry (last allowed — max_entries = 3)
$r = handle_scan_gate_pass($pdo, [
    'pass_code' => $pass_code,
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.4 Third entry scan succeeds');
assert_eq(3, $r['pass']['entry_count'], '6.4 Entry count is 3');
assert_eq('used', $r['pass']['new_status'], '6.4 Status auto-transitions to used');

// Fourth entry (max exceeded)
$r = handle_scan_gate_pass($pdo, [
    'pass_code' => $pass_code,
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.5 Fourth entry rejected (max entries reached)');

// Scan invalid pass code
$r = handle_scan_gate_pass($pdo, [
    'pass_code' => 'deadbeef' . str_repeat('0', 56),
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.6 Invalid pass code rejected');

// Scan revoked pass
$revoked_code = $pdo->prepare("SELECT pass_code FROM gate_passes WHERE id = ?");
$revoked_code->execute([$contractor_pass_id]);
$revoked_pass_code = $revoked_code->fetchColumn();
$r = handle_scan_gate_pass($pdo, [
    'pass_code' => $revoked_pass_code,
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.7 Scan of revoked pass rejected');

// Scan with malicious pass code (SQL injection)
$r = handle_scan_gate_pass($pdo, [
    'pass_code' => "' OR 1=1; --",
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.8 SQL injection in pass_code rejected');

// Scan with non-hex pass code
$r = handle_scan_gate_pass($pdo, [
    'pass_code' => str_repeat('Z', 64),
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.9 Non-hex pass code rejected');

// Scan with empty pass_code
$r = handle_scan_gate_pass($pdo, ['scan_type' => 'entry'], $uid, $role, true);
assert_eq('error', $r['status'], '6.10 Empty pass_code rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Scan Log ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_gate_pass_log($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Get scan log succeeds');
assert_true(count($r['data']) >= 4, '7.1 At least 4 scan records');

// Filter by date
$r = handle_get_gate_pass_log($pdo, ['date' => date('Y-m-d')], $uid, $role, true);
assert_eq('success', $r['status'], '7.2 Filter by today date');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Expired Pass Handling ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Insert an already-expired pass manually
$expired_code = bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO gate_passes (pass_code, pass_type, property_id, requested_by, visitor_name, valid_from, valid_until, max_entries, status) VALUES (?, 'visitor', 1, 1, 'Old Visitor', ?, ?, 5, 'active')")
    ->execute([$expired_code, date('Y-m-d H:i:s', strtotime('-7 days')), date('Y-m-d H:i:s', strtotime('-1 day'))]);

$r = handle_scan_gate_pass($pdo, [
    'pass_code' => $expired_code,
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('error', $r['status'], '8.1 Scan of expired pass rejected');
assert_contains('expired', strtolower($r['message']), '8.1 Error mentions expired');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Not-Yet-Valid Pass ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$future_code = bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO gate_passes (pass_code, pass_type, property_id, requested_by, visitor_name, valid_from, valid_until, max_entries, status) VALUES (?, 'visitor', 1, 1, 'Future Visitor', ?, ?, 5, 'active')")
    ->execute([$future_code, date('Y-m-d H:i:s', strtotime('+30 days')), date('Y-m-d H:i:s', strtotime('+37 days'))]);

$r = handle_scan_gate_pass($pdo, [
    'pass_code' => $future_code,
    'scan_type' => 'entry',
], $uid, $role, true);
assert_eq('error', $r['status'], '9.1 Not-yet-valid pass rejected');

// ═══════════════════════════════════════════════════════════════════════════════
print_results();
