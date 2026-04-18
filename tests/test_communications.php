<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/communications.php
 *
 * Covers: sync stub, reply, delete thread, get, mark read, notification prefs.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: module expects chat-style communications ─────
echo "=== PATCH: communications schema ===\n";
foreach ([
    'sheet_id'  => "VARCHAR(100) DEFAULT NULL",
    'sender'    => "VARCHAR(200) DEFAULT NULL",
    'message'   => "TEXT DEFAULT NULL",
    'is_admin'  => "TINYINT(1) DEFAULT 0",
    'synced_at' => "DATETIME DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM communications LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE communications ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/communications.php';

$ADMIN = 1;
$PROP1 = 1;

// ── 1. Sync stub ────────────────────────────────────────────────
$r = handle_sync_communications($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Sync returns success');

// ── 2. Reply to communication ───────────────────────────────────
$r = handle_reply_communication($pdo, [
    'property_id' => $PROP1,
    'message'     => 'Hello, your request has been processed.',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Reply to communication');

// ── 3. Get communications ───────────────────────────────────────
$r = handle_get_communications($pdo, ['property_id' => $PROP1], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get communications');
assert_true(count($r['data']) >= 1, 'Has messages');

// ── 4. Mark communication read ──────────────────────────────────
$msgId = (int)$pdo->query("SELECT id FROM communications ORDER BY id DESC LIMIT 1")->fetchColumn();
$r = handle_mark_communication_read($pdo, ['id' => $msgId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Mark read');

$isRead = (int)$pdo->query("SELECT is_read FROM communications WHERE id = {$msgId}")->fetchColumn();
assert_eq(1, $isRead, 'Message marked as read');

// ── 5. Mark all read ────────────────────────────────────────────
// Add another unread msg
$pdo->exec("INSERT INTO communications (property_id, sender, message, is_admin, is_read)
            VALUES ({$PROP1}, 'Homeowner', 'Question about dues', 0, 0)");
$r = handle_mark_all_communications_read($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Mark all read');

// ── 6. Validation: empty reply ──────────────────────────────────
$r = handle_reply_communication($pdo, [
    'property_id' => $PROP1,
    'message'     => '',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Empty message rejected');

// ── 7. Validation: missing property_id ──────────────────────────
$r = handle_reply_communication($pdo, [
    'message' => 'Test',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing property_id rejected');

// ── 8. Delete thread (superadmin) ───────────────────────────────
$r = handle_delete_communication_thread($pdo, ['property_id' => $PROP1], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete thread');

$count = (int)$pdo->query("SELECT COUNT(*) FROM communications WHERE property_id = {$PROP1}")->fetchColumn();
assert_eq(0, $count, 'Thread messages deleted');

// ── 9. Delete thread requires superadmin ─────────────────────────
$r = handle_delete_communication_thread($pdo, ['property_id' => $PROP1], $ADMIN, 'viewer', true);
assert_eq('error', $r['status'], 'Non-superadmin cannot delete thread');

// ── 10. Mark read: missing id ───────────────────────────────────
$r = handle_mark_communication_read($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Mark read without id rejected');

// ── 11. Save notification prefs ─────────────────────────────────
$r = handle_save_notification_prefs($pdo, [
    'maintenance' => true,
    'fines'       => false,
    'bookings'    => true,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Save notification prefs');

// ── 12. Get notification prefs ──────────────────────────────────
$r = handle_get_notification_prefs($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get notification prefs');

// ── 13. Audit trail ─────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'COMM%'")->fetchColumn();
assert_true((int)$log >= 1, 'Communications audit trail');

print_results();
