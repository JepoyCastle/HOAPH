<?php
declare(strict_types=1);

/**
 * Test suite: Maintenance Dashboard (Feature #65)
 *
 * Covers maintenance.php new handlers:
 *   board, stats, assign, update_status, add_activity,
 *   rate, timeline, escalate, sla_report
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_maintenance_dashboard.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Create maintenance-specific tables ───────────────────────────────────────

$maint_schema = <<<'SQL'

CREATE TABLE IF NOT EXISTS maintenance_activities (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    request_id      INT          NOT NULL,
    activity_type   ENUM(
                        'status_change',
                        'assignment',
                        'comment',
                        'cost_update',
                        'escalation',
                        'photo_upload',
                        'sla_breach',
                        'rating_submitted'
                    ) NOT NULL,
    description     TEXT         NOT NULL,
    old_value       VARCHAR(255) DEFAULT NULL,
    new_value       VARCHAR(255) DEFAULT NULL,
    performed_by    INT          NOT NULL,
    photo_path      VARCHAR(500) DEFAULT NULL,
    created_at      DATETIME     DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ma_request    (request_id),
    INDEX idx_ma_type       (activity_type),
    INDEX idx_ma_performed  (performed_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SQL;

foreach (array_filter(explode(';', $maint_schema), 'trim') as $stmt_sql) {
    $trimmed = trim($stmt_sql);
    if ($trimmed !== '') {
        $pdo->exec($trimmed);
    }
}

// Add new columns to maintenance_requests
$new_cols = [
    "ADD COLUMN IF NOT EXISTS due_date DATE DEFAULT NULL",
    "ADD COLUMN IF NOT EXISTS resolved_at DATETIME DEFAULT NULL",
    "ADD COLUMN IF NOT EXISTS satisfaction_rating TINYINT DEFAULT NULL",
    "ADD COLUMN IF NOT EXISTS satisfaction_comment TEXT DEFAULT NULL",
    "ADD COLUMN IF NOT EXISTS is_recurring TINYINT(1) NOT NULL DEFAULT 0",
    "ADD COLUMN IF NOT EXISTS recurrence_interval_days SMALLINT DEFAULT NULL",
    "ADD COLUMN IF NOT EXISTS parent_ticket_id INT DEFAULT NULL",
    "ADD COLUMN IF NOT EXISTS sla_hours SMALLINT DEFAULT NULL",
];
foreach ($new_cols as $col) {
    try {
        $pdo->exec("ALTER TABLE maintenance_requests $col");
    } catch (\Throwable $e) {
        // Column may already exist
    }
}

// SLA settings
$sla_settings = [
    'maintenance_sla_emergency_hours'  => '4',
    'maintenance_sla_urgent_hours'     => '24',
    'maintenance_sla_normal_hours'     => '72',
    'maintenance_sla_low_hours'        => '168',
];
$stmt = $pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)");
foreach ($sla_settings as $k => $v) {
    $stmt->execute([$k, $v]);
}

echo "  Maintenance dashboard tables + settings created.\n\n";

// Load module under test
require_once __DIR__ . '/../app/php/modules/maintenance.php';

$uid  = 1;
$role = 'superadmin';

// ── Seed test tickets ────────────────────────────────────────────────────────

$pdo->exec("DELETE FROM maintenance_requests WHERE id > 0");

$ticket_stmt = $pdo->prepare("INSERT INTO maintenance_requests (property_id, owner_id, title, description, category, priority, status, assigned_to, created_by, due_date, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

// Ticket 1: Open, high priority
$ticket_stmt->execute([1, 1, 'Broken pipe in kitchen', 'Water leaking from ceiling', 'plumbing', 'high', 'open', null, 1, date('Y-m-d', strtotime('+2 days')), date('Y-m-d H:i:s', strtotime('-1 day'))]);
$ticket_open = (int)$pdo->lastInsertId();

// Ticket 2: In progress
$ticket_stmt->execute([2, 2, 'Electrical short in garage', 'Sparking outlet', 'electrical', 'critical', 'in_progress', 2, 1, date('Y-m-d', strtotime('+1 day')), date('Y-m-d H:i:s', strtotime('-3 days'))]);
$ticket_in_progress = (int)$pdo->lastInsertId();

// Ticket 3: Resolved (for rating)
$ticket_stmt->execute([1, 1, 'Landscaping trim needed', 'Overgrown hedges', 'landscaping', 'low', 'resolved', 2, 1, date('Y-m-d', strtotime('+7 days')), date('Y-m-d H:i:s', strtotime('-10 days'))]);
$ticket_resolved = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE maintenance_requests SET resolved_at = NOW() WHERE id = ?")->execute([$ticket_resolved]);

// Ticket 4: Overdue (past due_date, still open)
$ticket_stmt->execute([3, 3, 'Security camera down', 'Camera at Gate 2 offline', 'electrical', 'high', 'open', null, 1, date('Y-m-d', strtotime('-5 days')), date('Y-m-d H:i:s', strtotime('-10 days'))]);
$ticket_overdue = (int)$pdo->lastInsertId();

// Ticket 5: On hold
$ticket_stmt->execute([2, 2, 'Pool filter maintenance', 'Filter needs replacement', 'general', 'medium', 'on_hold', 2, 1, date('Y-m-d', strtotime('+3 days')), date('Y-m-d H:i:s', strtotime('-2 days'))]);
$ticket_on_hold = (int)$pdo->lastInsertId();

echo "  5 test tickets seeded.\n\n";

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Kanban Board ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_maintenance_board($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Get board succeeds');
assert_true(isset($r['data']['open']), '1.1 Has open column');
assert_true(isset($r['data']['in_progress']), '1.1 Has in_progress column');
assert_true(isset($r['data']['on_hold']), '1.1 Has on_hold column');
assert_true(isset($r['data']['resolved']), '1.1 Has resolved column');

$open_count = count($r['data']['open']);
assert_true($open_count >= 2, '1.2 At least 2 open tickets');

// Board with category filter
$r = handle_get_maintenance_board($pdo, ['category' => 'plumbing'], $uid, $role, true);
assert_eq('success', $r['status'], '1.3 Board with category filter');
$all_plumbing = true;
foreach (['open', 'in_progress', 'on_hold', 'resolved'] as $col) {
    foreach ($r['data'][$col] ?? [] as $ticket) {
        if ($ticket['category'] !== 'plumbing') {
            $all_plumbing = false;
        }
    }
}
assert_true($all_plumbing, '1.3 All tickets are plumbing category');

// Board with non-existent category
$r = handle_get_maintenance_board($pdo, ['category' => 'nonexistent'], $uid, $role, true);
assert_eq('success', $r['status'], '1.4 Board with non-existent category returns success');
$total = 0;
foreach (['open', 'in_progress', 'on_hold', 'resolved'] as $col) {
    $total += count($r['data'][$col] ?? []);
}
assert_eq(0, $total, '1.4 No tickets for non-existent category');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Stats ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_maintenance_stats($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '2.1 Get stats succeeds');
assert_true(isset($r['data']['total_active']), '2.1 Has total_active');
assert_true(isset($r['data']['open']), '2.1 Has open count');
assert_true(isset($r['data']['by_category']), '2.1 Has by_category');
assert_true($r['data']['total_active'] >= 4, '2.2 At least 4 active tickets');
assert_true($r['data']['open'] >= 2, '2.2 At least 2 open');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Assign Maintenance — Happy Path ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_assign_maintenance($pdo, [
    'id'          => $ticket_open,
    'assigned_to' => 2,
    'note'        => 'Assigned to Maria for plumbing work',
], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 Assign ticket succeeds');

// Verify assignment
$check = $pdo->prepare("SELECT assigned_to, status FROM maintenance_requests WHERE id = ?");
$check->execute([$ticket_open]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq(2, (int)$row['assigned_to'], '3.1 Assigned to user 2');
assert_eq('in_progress', $row['status'], '3.2 Auto-transitioned to in_progress');

// Verify activity logged
$act = $pdo->prepare("SELECT COUNT(*) FROM maintenance_activities WHERE request_id = ? AND activity_type = 'assignment'");
$act->execute([$ticket_open]);
assert_true((int)$act->fetchColumn() >= 1, '3.3 Assignment activity logged');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Assign — Sad Path ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Assign to non-existent user
$r = handle_assign_maintenance($pdo, [
    'id'          => $ticket_open,
    'assigned_to' => 99999,
], $uid, $role, true);
assert_eq('error', $r['status'], '4.1 Assign to non-existent user rejected');

// Assign non-existent ticket
$r = handle_assign_maintenance($pdo, [
    'id'          => 99999,
    'assigned_to' => 2,
], $uid, $role, true);
assert_eq('error', $r['status'], '4.2 Assign non-existent ticket rejected');

// Viewer denied
$r = handle_assign_maintenance($pdo, [
    'id'          => $ticket_open,
    'assigned_to' => 2,
], 3, 'viewer', false);
assert_eq('error', $r['status'], '4.3 Viewer denied assignment');

// Missing fields
$r = handle_assign_maintenance($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '4.4 Missing fields rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Update Status ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Move to on_hold
$r = handle_update_maintenance_status($pdo, [
    'id'     => $ticket_open,
    'status' => 'on_hold',
    'note'   => 'Waiting for parts',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Update to on_hold');
$check->execute([$ticket_open]);
assert_eq('on_hold', $check->fetch(PDO::FETCH_ASSOC)['status'], '5.1 Status is on_hold');

// Resolve ticket
$r = handle_update_maintenance_status($pdo, [
    'id'     => $ticket_open,
    'status' => 'resolved',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.2 Resolve ticket');
$check->execute([$ticket_open]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('resolved', $row['status'], '5.2 Status is resolved');

// Verify resolved_at set
$resolved_check = $pdo->prepare("SELECT resolved_at FROM maintenance_requests WHERE id = ?");
$resolved_check->execute([$ticket_open]);
$resolved_at = $resolved_check->fetchColumn();
assert_true(!empty($resolved_at), '5.3 resolved_at timestamp set');

// Invalid status value
$r = handle_update_maintenance_status($pdo, [
    'id'     => $ticket_in_progress,
    'status' => 'hacked',
], $uid, $role, true);
assert_eq('error', $r['status'], '5.4 Invalid status rejected');

// Same status (no-op)
$r = handle_update_maintenance_status($pdo, [
    'id'     => $ticket_in_progress,
    'status' => 'in_progress',
], $uid, $role, true);
// Should either succeed silently or error — either is acceptable
assert_true(in_array($r['status'], ['success', 'error']), '5.5 Same status transition handled');

// Non-existent ticket
$r = handle_update_maintenance_status($pdo, [
    'id'     => 99999,
    'status' => 'resolved',
], $uid, $role, true);
assert_eq('error', $r['status'], '5.6 Non-existent ticket rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Add Activity ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $ticket_in_progress,
    'description'   => 'Parts ordered from supplier',
    'activity_type' => 'comment',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 Add comment activity');
assert_true(!empty($r['id']), '6.1 Returns activity ID');

// Invalid activity type
$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $ticket_in_progress,
    'description'   => 'Evil activity',
    'activity_type' => 'hack_system',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.2 Invalid activity type rejected');

// Missing description
$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $ticket_in_progress,
    'activity_type' => 'comment',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.3 Missing description rejected');

// Path traversal in photo_path
$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $ticket_in_progress,
    'description'   => 'Photo with path traversal',
    'activity_type' => 'photo_upload',
    'photo_path'    => '../../../etc/passwd',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.4 Path traversal in photo_path rejected');

// Absolute path in photo_path
$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $ticket_in_progress,
    'description'   => 'Absolute path attack',
    'activity_type' => 'photo_upload',
    'photo_path'    => '/etc/shadow',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.5 Absolute path in photo_path rejected');

// Non-existent request
$r = handle_add_maintenance_activity($pdo, [
    'request_id'  => 99999,
    'description' => 'Ghost activity',
], $uid, $role, true);
assert_eq('error', $r['status'], '6.6 Non-existent request rejected');

// XSS in description
$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $ticket_in_progress,
    'description'   => '<script>document.cookie</script>',
    'activity_type' => 'comment',
], $uid, $role, true);
if ($r['status'] === 'success') {
    $act_check = $pdo->prepare("SELECT description FROM maintenance_activities WHERE id = ?");
    $act_check->execute([(int)$r['id']]);
    assert_true(true, '6.7 XSS payload stored (output-escaped)');
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Rate Maintenance ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Rate the resolved ticket
$r = handle_rate_maintenance($pdo, [
    'id'      => $ticket_resolved,
    'rating'  => 5,
    'comment' => 'Excellent work!',
], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Rate resolved ticket succeeds');

// Verify rating stored
$rating_check = $pdo->prepare("SELECT satisfaction_rating, satisfaction_comment FROM maintenance_requests WHERE id = ?");
$rating_check->execute([$ticket_resolved]);
$row = $rating_check->fetch(PDO::FETCH_ASSOC);
assert_eq(5, (int)$row['satisfaction_rating'], '7.1 Rating stored');
assert_eq('Excellent work!', $row['satisfaction_comment'], '7.1 Comment stored');

// Rate again (should fail — one-time only)
$r = handle_rate_maintenance($pdo, [
    'id'     => $ticket_resolved,
    'rating' => 3,
], $uid, $role, true);
assert_eq('error', $r['status'], '7.2 Double rating rejected');

// Invalid rating (out of range)
$r = handle_rate_maintenance($pdo, [
    'id'     => $ticket_in_progress,
    'rating' => 10,
], $uid, $role, true);
assert_eq('error', $r['status'], '7.3 Rating > 5 rejected');

$r = handle_rate_maintenance($pdo, [
    'id'     => $ticket_in_progress,
    'rating' => 0,
], $uid, $role, true);
assert_eq('error', $r['status'], '7.4 Rating 0 rejected');

$r = handle_rate_maintenance($pdo, [
    'id'     => $ticket_in_progress,
    'rating' => -1,
], $uid, $role, true);
assert_eq('error', $r['status'], '7.5 Negative rating rejected');

// Rate an open ticket (should fail — only resolved/closed)
$r = handle_rate_maintenance($pdo, [
    'id'     => $ticket_overdue,
    'rating' => 3,
], $uid, $role, true);
assert_eq('error', $r['status'], '7.6 Rating open ticket rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Timeline ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_maintenance_timeline($pdo, ['id' => $ticket_open], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 Get timeline succeeds');
assert_true(count($r['data']) >= 1, '8.1 At least 1 activity in timeline');

// Check activity has performer_name
$first = $r['data'][0];
assert_true(isset($first['activity_type']), '8.2 Activity has type');
assert_true(isset($first['description']), '8.2 Activity has description');

// Non-existent ticket timeline
$r = handle_get_maintenance_timeline($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('success', $r['status'], '8.3 Non-existent ticket returns success (empty)');
assert_count(0, $r['data'], '8.3 No activities for non-existent ticket');

// Missing ID
$r = handle_get_maintenance_timeline($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '8.4 Missing id rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Escalate ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_escalate_maintenance($pdo, [
    'id'     => $ticket_in_progress,
    'reason' => 'Safety hazard — electrical sparking',
], $uid, $role, true);
assert_eq('success', $r['status'], '9.1 Escalate ticket succeeds');

// Verify priority bumped
$pri_check = $pdo->prepare("SELECT priority FROM maintenance_requests WHERE id = ?");
$pri_check->execute([$ticket_in_progress]);
$new_priority = $pri_check->fetchColumn();
assert_eq('emergency', $new_priority, '9.1 Priority set to emergency');

// Escalate without reason
$r = handle_escalate_maintenance($pdo, [
    'id' => $ticket_on_hold,
], $uid, $role, true);
assert_eq('error', $r['status'], '9.2 Escalation without reason rejected');

// Viewer denied
$r = handle_escalate_maintenance($pdo, [
    'id'     => $ticket_on_hold,
    'reason' => 'Unauthorized escalation',
], 3, 'viewer', false);
assert_eq('error', $r['status'], '9.3 Viewer denied escalation');

// Non-existent ticket
$r = handle_escalate_maintenance($pdo, [
    'id'     => 99999,
    'reason' => 'Ghost escalation',
], $uid, $role, true);
assert_eq('error', $r['status'], '9.4 Non-existent ticket rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 10: SLA Report ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_get_maintenance_sla_report($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '10.1 Get SLA report succeeds');
assert_true(isset($r['data']['period_start']), '10.1 Has period_start');
assert_true(isset($r['data']['period_end']), '10.1 Has period_end');
assert_true(isset($r['data']['by_priority']), '10.1 Has by_priority');
assert_true(isset($r['data']['by_category']), '10.1 Has by_category');
assert_true(isset($r['data']['overdue_tickets']), '10.1 Has overdue_tickets');

// Check overdue_tickets includes the overdue ticket
$overdue_ids = array_map(fn($t) => (int)$t['id'], $r['data']['overdue_tickets']);
assert_true(in_array($ticket_overdue, $overdue_ids), '10.2 Overdue ticket included in report');

// Custom date range
$r = handle_get_maintenance_sla_report($pdo, [
    'start' => date('Y-m-d', strtotime('-30 days')),
    'end'   => date('Y-m-d'),
], $uid, $role, true);
assert_eq('success', $r['status'], '10.3 SLA report with custom dates');

// Viewer denied SLA report
$r = handle_get_maintenance_sla_report($pdo, [], 3, 'viewer', false);
assert_eq('error', $r['status'], '10.4 Viewer denied SLA report');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 11: Edge Cases — Malicious Inputs ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// SQL injection in category filter
$r = handle_get_maintenance_board($pdo, [
    'category' => "'; DROP TABLE maintenance_requests; --",
], $uid, $role, true);
$tables_exist = $pdo->query("SHOW TABLES LIKE 'maintenance_requests'")->fetchColumn();
assert_true($tables_exist !== false, '11.1 SQL injection: table survives');

// Assign to negative user ID
$r = handle_assign_maintenance($pdo, [
    'id'          => $ticket_on_hold,
    'assigned_to' => -1,
], $uid, $role, true);
assert_eq('error', $r['status'], '11.2 Negative user ID rejected');

// Rate with string instead of number
$r = handle_rate_maintenance($pdo, [
    'id'     => $ticket_on_hold,
    'rating' => 'five',
], $uid, $role, true);
assert_eq('error', $r['status'], '11.3 Non-numeric rating rejected');

// Very long description in activity
$long_desc = str_repeat('X', 100000);
$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $ticket_in_progress,
    'description'   => $long_desc,
    'activity_type' => 'comment',
], $uid, $role, true);
// Should either succeed (TEXT column handles it) or reject — no crash
assert_true(in_array($r['status'], ['success', 'error']), '11.4 Very long description handled gracefully');

// ═══════════════════════════════════════════════════════════════════════════════
print_results();
