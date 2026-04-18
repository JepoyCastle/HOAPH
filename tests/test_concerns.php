<?php
declare(strict_types=1);

/**
 * Test suite: Concerns — CRUD, Comments, Status Workflow, Assignment.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_concerns.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
echo "=== PATCH: Adding concerns extra columns ===\n";
$cols = $pdo->query("SHOW COLUMNS FROM concern_comments LIKE 'comment_type'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE concern_comments ADD COLUMN comment_type VARCHAR(20) DEFAULT 'admin' AFTER comment");
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/concerns.php';

$ADMIN = 1;
$VIEWER = 3;

function reset_concerns(PDO $pdo): void {
    $pdo->exec("DELETE FROM concern_comments");
    $pdo->exec("DELETE FROM concerns");
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. CRUD – HAPPY PATH
// ═══════════════════════════════════════════════════════════════════════════════
echo "── 1. CRUD – Happy Path ────────────────────────────────────────\n";

reset_concerns($pdo);

// Create
$r = handle_save_concern($pdo, [
    'property_id' => 1,
    'subject'     => 'Broken streetlight',
    'description' => 'The streetlight at Block 1 is broken.',
    'category'    => 'maintenance',
    'priority'    => 'high',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create concern');
$concern_id = $r['concern_id'] ?? 0;
assert_true($concern_id > 0, 'Returns concern_id');

// Read list
$r = handle_get_concerns($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get concerns');
assert_true(count($r['data']) >= 1, 'Has concerns');
assert_eq('Broken streetlight', $r['data'][0]['subject'], 'Subject matches');

// Read detail
$_GET['id'] = (string)$concern_id;
$r = handle_get_concern_detail($pdo, ['id' => $concern_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get concern detail');
assert_eq('Broken streetlight', $r['concern']['subject'], 'Detail subject matches');
reset_get();

// Summary
$r = handle_get_concern_summary($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get concern summary');
assert_true(isset($r['data']['open']) || isset($r['data']['total']), 'Summary has counts');

// Update
$r = handle_save_concern($pdo, [
    'id'          => $concern_id,
    'property_id' => 1,
    'subject'     => 'Broken streetlight (updated)',
    'description' => 'Still broken.',
    'category'    => 'infrastructure',
    'priority'    => 'critical',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update concern');

// Delete
$r2 = handle_save_concern($pdo, [
    'subject' => 'To delete',
], $ADMIN, 'superadmin', true);
$del_id = $r2['concern_id'];

$r = handle_delete_concern($pdo, ['id' => $del_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete concern');

// ═══════════════════════════════════════════════════════════════════════════════
// 2. STATUS WORKFLOW
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. Status Workflow ──────────────────────────────────────────\n";

$r = handle_update_concern_status($pdo, [
    'id'     => $concern_id,
    'status' => 'in_progress',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update status to in_progress');

$r = handle_update_concern_status($pdo, [
    'id'     => $concern_id,
    'status' => 'resolved',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update status to resolved');

// Invalid status
$r = handle_update_concern_status($pdo, [
    'id'     => $concern_id,
    'status' => 'invalid_status',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Invalid status rejected');

// ═══════════════════════════════════════════════════════════════════════════════
// 3. COMMENTS
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Comments ─────────────────────────────────────────────────\n";

$r = handle_add_concern_comment($pdo, [
    'concern_id' => $concern_id,
    'comment'    => 'Will check tomorrow.',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Add comment');
assert_true(($r['comment_id'] ?? 0) > 0, 'Returns comment_id');

// Missing comment text
$r = handle_add_concern_comment($pdo, [
    'concern_id' => $concern_id,
    'comment'    => '',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Empty comment rejected');

// Missing concern_id
$r = handle_add_concern_comment($pdo, [
    'comment' => 'No concern ID',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing concern_id rejected');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. ASSIGNMENT
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Assignment ───────────────────────────────────────────────\n";

$r = handle_assign_concern($pdo, [
    'id'          => $concern_id,
    'assigned_to' => 2,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Assign concern to user 2');

// Unassign
$r = handle_assign_concern($pdo, [
    'id'          => $concern_id,
    'assigned_to' => 0,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Unassign concern');

// ═══════════════════════════════════════════════════════════════════════════════
// 5. VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 5. Validation ───────────────────────────────────────────────\n";

$r = handle_save_concern($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Save without subject fails');

// Ticket number auto-generation
$row = $pdo->query("SELECT ticket_number FROM concerns WHERE id = {$concern_id}")->fetch();
assert_true(!empty($row['ticket_number']), 'Ticket number generated');
assert_contains('TKT-', $row['ticket_number'], 'Ticket format is TKT-');

// ═══════════════════════════════════════════════════════════════════════════════
// 6. CASCADE DELETE
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 6. Cascade Delete ───────────────────────────────────────────\n";

$comments_before = (int)$pdo->query("SELECT COUNT(*) FROM concern_comments WHERE concern_id = {$concern_id}")->fetchColumn();
assert_true($comments_before > 0, 'Has comments before delete');

$r = handle_delete_concern($pdo, ['id' => $concern_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete concern with comments');

$comments_after = (int)$pdo->query("SELECT COUNT(*) FROM concern_comments WHERE concern_id = {$concern_id}")->fetchColumn();
assert_eq(0, $comments_after, 'Comments deleted on cascade');
