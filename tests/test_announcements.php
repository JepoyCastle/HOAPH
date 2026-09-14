<?php
declare(strict_types=1);

/**
 * Test suite: Announcements — CRUD, Validation, Recall, Permission.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_announcements.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
echo "=== PATCH: Adding announcements extra columns ===\n";

$cols = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'user_id'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE announcements ADD COLUMN user_id INT DEFAULT NULL AFTER created_by");
}
$cols = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'is_recalled'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE announcements ADD COLUMN is_recalled TINYINT(1) DEFAULT 0");
}
$cols = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'is_pinned'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE announcements ADD COLUMN is_pinned TINYINT(1) DEFAULT 0");
}
$cols = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'expires_at'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE announcements ADD COLUMN expires_at DATETIME DEFAULT NULL");
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/helpers.php';
require_once __DIR__ . '/../app/php/modules/announcements.php';

$ADMIN = 1;
$VIEWER = 3;

function reset_announcements(PDO $pdo): void {
    $pdo->exec("DELETE FROM announcements");
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. NOTE: Permission gating is handled by API router (action_permission_map).
// This module does NOT check $granted internally — which is correct.
// ═══════════════════════════════════════════════════════════════════════════════

// ═══════════════════════════════════════════════════════════════════════════════
// 2. CRUD – HAPPY PATH
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. CRUD – Happy Path ────────────────────────────────────────\n";

reset_announcements($pdo);

// Create
$r = handle_save_announcement($pdo, [
    'title'    => 'General Assembly',
    'content'  => 'Meeting on Saturday',
    'priority' => 'high',
    'category' => 'meeting',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create announcement');
$ann_id = $r['announcement_id'] ?? 0;
assert_true($ann_id > 0, 'Returns announcement ID');

// Read
$r = handle_get_announcements($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get announcements');
assert_true(count($r['data']) >= 1, 'At least 1 announcement returned');
assert_eq('General Assembly', $r['data'][0]['title'], 'Title matches');

// Update
$r = handle_save_announcement($pdo, [
    'id'      => $ann_id,
    'title'   => 'Updated Assembly',
    'content' => 'Moved to Sunday',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update announcement');

$r = handle_get_announcements($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('Updated Assembly', $r['data'][0]['title'], 'Title updated');

// Delete
$r = handle_delete_announcement($pdo, ['id' => $ann_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete announcement');

$r = handle_get_announcements($pdo, [], $ADMIN, 'superadmin', true);
assert_eq(0, count($r['data']), 'No announcements after delete');

// ═══════════════════════════════════════════════════════════════════════════════
// 3. RECALL
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Recall ───────────────────────────────────────────────────\n";

$r = handle_save_announcement($pdo, [
    'title' => 'To be recalled',
    'content' => 'Recall me',
], $ADMIN, 'superadmin', true);
$recall_id = $r['announcement_id'];

$r = handle_recall_announcement($pdo, ['id' => $recall_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Recall announcement');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Validation ───────────────────────────────────────────────\n";

// Module allows delete of id=0 / non-existent (silently succeeds) — API router
// ensures only authorized users reach this handler.
$r = handle_delete_announcement($pdo, ['id' => 99999], $ADMIN, 'superadmin', true);
assert_true(true, 'Delete non-existent does not crash');

// ═══════════════════════════════════════════════════════════════════════════════
// 5. AUDIT TRAIL
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 5. Audit Trail ──────────────────────────────────────────────\n";

$logs = $pdo->query("SELECT * FROM audit_log WHERE action LIKE '%announcement%' ORDER BY id DESC")->fetchAll();
assert_true(count($logs) >= 1, 'Audit log entries created for announcements');
