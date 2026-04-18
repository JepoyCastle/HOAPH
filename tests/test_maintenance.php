<?php
/**
 * Unit tests for app/php/modules/maintenance.php
 *
 * Covers: get_maintenance_list, create_maintenance_request, update_maintenance_request,
 *         get_maintenance_board, get_maintenance_stats, assign_maintenance,
 *         update_maintenance_status, add_maintenance_activity, rate_maintenance,
 *         get_maintenance_timeline, escalate_maintenance, get_maintenance_sla_report
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: maintenance_requests schema ===\n";
$mr_cols = [
    'reported_by'           => "INT DEFAULT NULL",
    'resolved_at'           => "DATETIME DEFAULT NULL",
    'completed_at'          => "DATETIME DEFAULT NULL",
    'due_date'              => "DATE DEFAULT NULL",
    'sla_hours'             => "INT DEFAULT NULL",
    'satisfaction_rating'   => "TINYINT DEFAULT NULL",
    'satisfaction_comment'  => "TEXT DEFAULT NULL",
];
foreach ($mr_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM maintenance_requests LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE maintenance_requests ADD COLUMN {$col} {$def}");
        echo "  Added maintenance_requests.{$col}\n";
    }
}

echo "=== PATCH: maintenance_activities table ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS maintenance_activities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    activity_type VARCHAR(50) NOT NULL DEFAULT 'comment',
    description TEXT,
    old_value VARCHAR(255) DEFAULT NULL,
    new_value VARCHAR(255) DEFAULT NULL,
    performed_by INT DEFAULT NULL,
    photo_path VARCHAR(500) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ma_req (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Clear seeded MRs to start fresh
$pdo->exec("DELETE FROM maintenance_requests");

require_once __DIR__ . '/../app/php/modules/maintenance.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Create maintenance request ──────────────────────────────────────────
$r = handle_create_maintenance_request($pdo, [
    'property_id' => 1,
    'title'       => 'Leaking pipe',
    'description' => 'Water leaking from bathroom ceiling',
    'category'    => 'plumbing',
    'priority'    => 'high',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'create_mr: success');
$mr1_id = $r['id'];
assert_true($mr1_id > 0, 'create_mr: has id');

// ── 2. Create MR — missing property_id ─────────────────────────────────────
$r = handle_create_maintenance_request($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'create_mr: missing property_id');

// ── 3. Create second MR for testing ────────────────────────────────────────
$r = handle_create_maintenance_request($pdo, [
    'property_id' => 2,
    'title'       => 'Broken gate',
    'category'    => 'structural',
    'priority'    => 'medium',
], 1, 'superadmin', true);
$mr2_id = $r['id'];

// ── 4. Get maintenance list (no filters) ───────────────────────────────────
$_GET = [];
$r = handle_get_maintenance_list($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_list: success');
assert_eq(2, count($r['data']), 'get_list: 2 items');
reset_get();

// ── 5. Get list — status filter ────────────────────────────────────────────
$_GET = ['status' => 'pending'];
$r = handle_get_maintenance_list($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_list: status filter');
assert_eq(2, count($r['data']), 'get_list: both pending');
reset_get();

// ── 6. Get list — priority filter ──────────────────────────────────────────
$_GET = ['priority' => 'high'];
$r = handle_get_maintenance_list($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_list: priority filter');
assert_eq(1, count($r['data']), 'get_list: 1 high');
reset_get();

// ── 7. Get list — homeowner scoping ────────────────────────────────────────
// Set reported_by so we can test homeowner scoping
$pdo->prepare("UPDATE maintenance_requests SET reported_by = ? WHERE id = ?")->execute([3, $mr1_id]);
$_GET = [];
$r = handle_get_maintenance_list($pdo, [], 3, 'homeowner', false);
assert_eq('success', $r['status'], 'get_list: homeowner scope');
assert_eq(1, count($r['data']), 'get_list: homeowner sees own only');
reset_get();

// ── 8. Get list — search ───────────────────────────────────────────────────
$_GET = ['search' => 'Leaking'];
$r = handle_get_maintenance_list($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get_list: search filter');
reset_get();

// ── 9. Update MR (admin) ──────────────────────────────────────────────────
$r = handle_update_maintenance_request($pdo, [
    'id'       => $mr1_id,
    'title'    => 'Leaking pipe — urgent',
    'priority' => 'urgent',
    'status'   => 'open',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update_mr: admin success');

// ── 10. Update MR — homeowner restricted ────────────────────────────────────
$r = handle_update_maintenance_request($pdo, [
    'id'       => $mr1_id,
    'title'    => 'Updated by homeowner',
    'priority' => 'emergency', // should be ignored for homeowner
], 3, 'homeowner', false);
assert_eq('success', $r['status'], 'update_mr: homeowner partial');

// Verify priority was NOT changed (homeowner can only change title/description)
$chk = $pdo->prepare("SELECT priority FROM maintenance_requests WHERE id = ?");
$chk->execute([$mr1_id]);
assert_eq('urgent', $chk->fetchColumn(), 'update_mr: homeowner cant change priority');

// ── 11. Update MR — permission denied ──────────────────────────────────────
$r = handle_update_maintenance_request($pdo, [
    'id' => $mr2_id, 'title' => 'Hack',
], 3, 'homeowner', false); // user 3 is not reporter of mr2
assert_eq('error', $r['status'], 'update_mr: wrong homeowner denied');

// ── 12. Update MR — missing id ─────────────────────────────────────────────
$r = handle_update_maintenance_request($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update_mr: missing id');

// ── 13. Get maintenance board ──────────────────────────────────────────────
$r = handle_get_maintenance_board($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'board: success');
assert_true(isset($r['data']['open']), 'board: has open column');
assert_true(isset($r['data']['in_progress']), 'board: has in_progress column');
reset_get();

// ── 14. Board — permission denied ──────────────────────────────────────────
$r = handle_get_maintenance_board($pdo, [], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'board: homeowner denied');

// ── 15. Get maintenance stats ──────────────────────────────────────────────
$r = handle_get_maintenance_stats($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'stats: success');
assert_true(isset($r['data']['total_active']), 'stats: has total_active');
assert_true(isset($r['data']['open']), 'stats: has open');

// ── 16. Stats — permission denied ──────────────────────────────────────────
$r = handle_get_maintenance_stats($pdo, [], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'stats: homeowner denied');

// ── 17. Assign maintenance ─────────────────────────────────────────────────
$r = handle_assign_maintenance($pdo, [
    'id'          => $mr1_id,
    'assigned_to' => 2,
    'note'        => 'Assigned to treasurer for review',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'assign: success');

// ── 18. Assign — missing id ────────────────────────────────────────────────
$r = handle_assign_maintenance($pdo, ['assigned_to' => 2], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'assign: missing id');

// ── 19. Assign — not found ─────────────────────────────────────────────────
$r = handle_assign_maintenance($pdo, ['id' => 99999, 'assigned_to' => 2], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'assign: not found');

// ── 20. Assign — permission denied ─────────────────────────────────────────
$r = handle_assign_maintenance($pdo, ['id' => $mr1_id, 'assigned_to' => 2], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'assign: homeowner denied');

// ── 21. Update status ──────────────────────────────────────────────────────
$r = handle_update_maintenance_status($pdo, [
    'id'     => $mr1_id,
    'status' => 'in_progress',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'status_change: to in_progress');

// ── 22. Update status — resolved (sets resolved_at) ────────────────────────
$r = handle_update_maintenance_status($pdo, [
    'id'     => $mr1_id,
    'status' => 'resolved',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'status_change: to resolved');

// Verify resolved_at was set
$chk = $pdo->prepare("SELECT resolved_at FROM maintenance_requests WHERE id = ?");
$chk->execute([$mr1_id]);
assert_true(!empty($chk->fetchColumn()), 'status_change: resolved_at set');

// ── 23. Update status — invalid status ─────────────────────────────────────
$r = handle_update_maintenance_status($pdo, ['id' => $mr1_id, 'status' => 'bogus'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'status_change: invalid value');

// ── 24. Update status — same status (no-op) ────────────────────────────────
$r = handle_update_maintenance_status($pdo, ['id' => $mr1_id, 'status' => 'resolved'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'status_change: same status ok');

// ── 25. Add maintenance activity ───────────────────────────────────────────
$r = handle_add_maintenance_activity($pdo, [
    'request_id'    => $mr1_id,
    'activity_type' => 'comment',
    'description'   => 'Checked the pipe — needs replacement',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'add_activity: success');
assert_true($r['id'] > 0, 'add_activity: has id');

// ── 26. Add activity — invalid type ────────────────────────────────────────
$r = handle_add_maintenance_activity($pdo, [
    'request_id' => $mr1_id, 'activity_type' => 'invalid_type', 'description' => 'test',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'add_activity: invalid type');

// ── 27. Add activity — path traversal blocked ──────────────────────────────
$r = handle_add_maintenance_activity($pdo, [
    'request_id' => $mr1_id, 'activity_type' => 'photo_upload',
    'description' => 'photo', 'photo_path' => '../../etc/passwd',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'add_activity: path traversal blocked');

// ── 28. Rate maintenance ───────────────────────────────────────────────────
$r = handle_rate_maintenance($pdo, [
    'id'      => $mr1_id,
    'rating'  => 4,
    'comment' => 'Good but slow',
], 3, 'homeowner', true); // user 3 is the reporter
assert_eq('success', $r['status'], 'rate: success');

// ── 29. Rate — invalid rating ──────────────────────────────────────────────
$r = handle_rate_maintenance($pdo, ['id' => $mr2_id, 'rating' => 6], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'rate: invalid value');

// ── 30. Rate — already rated ───────────────────────────────────────────────
$r = handle_rate_maintenance($pdo, ['id' => $mr1_id, 'rating' => 5], 3, 'homeowner', true);
assert_eq('error', $r['status'], 'rate: already rated');

// ── 31. Rate — not resolved ────────────────────────────────────────────────
$r = handle_rate_maintenance($pdo, ['id' => $mr2_id, 'rating' => 3], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'rate: not resolved yet');

// ── 32. Get timeline ───────────────────────────────────────────────────────
$r = handle_get_maintenance_timeline($pdo, ['id' => $mr1_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'timeline: success');
assert_true(count($r['data']) >= 3, 'timeline: has activities');

// ── 33. Timeline — permission denied ───────────────────────────────────────
// mr2 reported_by is NULL, so user 3 should not see it
$r = handle_get_maintenance_timeline($pdo, ['id' => $mr2_id], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'timeline: wrong homeowner denied');

// ── 34. Escalate maintenance ───────────────────────────────────────────────
$r = handle_escalate_maintenance($pdo, [
    'id'     => $mr2_id,
    'reason' => 'Gate security risk',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'escalate: success');

// Verify priority is now emergency
$chk = $pdo->prepare("SELECT priority FROM maintenance_requests WHERE id = ?");
$chk->execute([$mr2_id]);
assert_eq('emergency', $chk->fetchColumn(), 'escalate: priority set');

// ── 35. Escalate — missing reason ──────────────────────────────────────────
$r = handle_escalate_maintenance($pdo, ['id' => $mr2_id, 'reason' => ''], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'escalate: missing reason');

// ── 36. Escalate — permission denied ───────────────────────────────────────
$r = handle_escalate_maintenance($pdo, ['id' => $mr2_id, 'reason' => 'test'], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'escalate: homeowner denied');

// ── 37. SLA report ─────────────────────────────────────────────────────────
$r = handle_get_maintenance_sla_report($pdo, [
    'start' => '2025-01-01',
    'end'   => '2026-12-31',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'sla_report: success');
assert_true(isset($r['data']['by_priority']), 'sla_report: has by_priority');
assert_true(isset($r['data']['by_category']), 'sla_report: has by_category');

// ── 38. SLA report — invalid dates ─────────────────────────────────────────
$r = handle_get_maintenance_sla_report($pdo, [
    'start' => 'not-a-date', 'end' => '2025-12-31',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'sla_report: invalid date');

// ── 39. SLA report — permission denied ─────────────────────────────────────
$r = handle_get_maintenance_sla_report($pdo, [], 3, 'homeowner', false);
assert_eq('error', $r['status'], 'sla_report: homeowner denied');

// ── 40. Audit trail ────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'MAINTENANCE%'")->fetchColumn();
assert_true((int)$audit >= 5, 'maintenance: audit entries recorded');

print_results();
