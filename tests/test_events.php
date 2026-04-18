<?php
/**
 * Unit tests for app/php/modules/events.php
 *
 * Covers: get_events, save_event, delete_event, get_event_rsvps
 * NOTE: handle_print_attendance_sheet skipped (uses TCPDF + exit())
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: events schema ===\n";
$ev_cols = [
    'event_time'            => "TIME DEFAULT NULL",
    'status'                => "VARCHAR(30) DEFAULT 'upcoming'",
    'recurrence_parent_id'  => "INT DEFAULT NULL",
];
foreach ($ev_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM events LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE events ADD COLUMN {$col} {$def}");
        echo "  Added events.{$col}\n";
    }
}

echo "=== PATCH: event_rsvps schema ===\n";
$rsvp_cols = [
    'property_id' => "INT DEFAULT NULL",
];
foreach ($rsvp_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM event_rsvps LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE event_rsvps ADD COLUMN {$col} {$def}");
        echo "  Added event_rsvps.{$col}\n";
    }
}

require_once __DIR__ . '/../app/php/modules/events.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Create event ────────────────────────────────────────────────────────
$r = handle_save_event($pdo, [
    'title'       => 'General Assembly',
    'description' => 'Annual HOA general assembly',
    'event_date'  => '2025-06-15',
    'event_time'  => '14:00:00',
    'location'    => 'Clubhouse',
    'category'    => 'meeting',
    'status'      => 'upcoming',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_event: create');
$event1_id = $r['id'];
assert_true($event1_id > 0, 'save_event: has id');

// ── 2. Create second event ─────────────────────────────────────────────────
$r = handle_save_event($pdo, [
    'title'      => 'Christmas Party',
    'event_date' => '2025-12-20',
    'category'   => 'social',
], 1, 'superadmin', true);
$event2_id = $r['id'];

// ── 3. Update event ────────────────────────────────────────────────────────
$r = handle_save_event($pdo, [
    'id'          => $event1_id,
    'title'       => 'General Assembly 2025',
    'event_date'  => '2025-06-20',
    'location'    => 'Covered Court',
    'category'    => 'meeting',
    'status'      => 'upcoming',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_event: update');

// Verify updated
$chk = $pdo->prepare("SELECT title, location FROM events WHERE id = ?");
$chk->execute([$event1_id]);
$ev = $chk->fetch(PDO::FETCH_ASSOC);
assert_eq('General Assembly 2025', $ev['title'], 'save_event: title updated');
assert_eq('Covered Court', $ev['location'], 'save_event: location updated');

// ── 4. Get events ──────────────────────────────────────────────────────────
$r = handle_get_events($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_events: status');
assert_eq(2, count($r['data']), 'get_events: 2 events');

// ── 5. Events include RSVP count ───────────────────────────────────────────
// Add RSVP
$pdo->prepare("INSERT INTO event_rsvps (event_id, owner_id, property_id, status) VALUES (?, ?, ?, 'attending')")
    ->execute([$event1_id, 1, 1]);
$pdo->prepare("INSERT INTO event_rsvps (event_id, owner_id, property_id, status) VALUES (?, ?, ?, 'attending')")
    ->execute([$event1_id, 2, 2]);

$r = handle_get_events($pdo, [], 1, 'superadmin', true);
$ev1 = null;
foreach ($r['data'] as $row) {
    if ((int)$row['id'] === $event1_id) { $ev1 = $row; break; }
}
assert_eq(2, (int)$ev1['rsvp_count'], 'get_events: rsvp_count');

// ── 6. Recurrence parent excluded ──────────────────────────────────────────
// Create a child event that references parent
$pdo->exec("INSERT INTO events (title, event_date, recurrence_parent_id, created_by)
            VALUES ('Recurring child', '2025-07-15', {$event1_id}, 1)");
$r = handle_get_events($pdo, [], 1, 'superadmin', true);
assert_eq(2, count($r['data']), 'get_events: child excluded');

// ── 7. Get event RSVPs ─────────────────────────────────────────────────────
$_GET = ['event_id' => (string)$event1_id];
$r = handle_get_event_rsvps($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_rsvps: status');
assert_eq(2, count($r['data']), 'get_rsvps: 2 rsvps');
assert_true(isset($r['data'][0]['owner_name']), 'get_rsvps: has owner_name');
reset_get();

// ── 8. Get RSVPs — missing event_id ────────────────────────────────────────
$_GET = [];
$r = handle_get_event_rsvps($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_rsvps: missing event_id');
reset_get();

// ── 9. Delete event ────────────────────────────────────────────────────────
$r = handle_delete_event($pdo, ['id' => $event2_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_event: success');

// Verify deleted
$chk = $pdo->prepare("SELECT COUNT(*) FROM events WHERE id = ?");
$chk->execute([$event2_id]);
assert_eq(0, (int)$chk->fetchColumn(), 'delete_event: verified');

// ── 10. Remaining events ───────────────────────────────────────────────────
$r = handle_get_events($pdo, [], 1, 'superadmin', true);
// event1 + the recurrence child (but child is excluded by WHERE clause)
assert_eq(1, count($r['data']), 'get_events: after delete');

// ── 11. Audit trail ────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'EVENT%'")->fetchColumn();
assert_true((int)$audit >= 3, 'events: audit entries recorded');

print_results();
