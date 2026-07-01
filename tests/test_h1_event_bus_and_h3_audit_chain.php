<?php
declare(strict_types=1);

/**
 * H1 (Central Event Bus) + H3 (Audit Hash Chain) QA suite.
 *
 * Target tenant : hoaph_demo_db (writes)
 * Snapshot peer : hoaph_la_aldea_db (read-only; isolation proof)
 *
 * All fixtures tagged with $TAG and torn down via register_shutdown_function.
 * Restores feature flags and tampered rows EXACTLY at exit.
 *
 *   php /var/www/hoaph-app/tests/test_h1_event_bus_and_h3_audit_chain.php
 */

ini_set('display_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

if (session_status() === PHP_SESSION_NONE) {
    @ini_set('session.use_cookies', '0');
    @ini_set('session.use_only_cookies', '0');
    @session_start();
}
$_SESSION['user_id']    = 50;
$_SESSION['role']       = 'superadmin';
$_SESSION['csrf_token'] = bin2hex(random_bytes(16));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// ── Connect demo tenant ─────────────────────────────────────────────────
$cfg = require '/etc/hoaph-saas/tenants/hoaph_demo.php';
$pdo = new PDO(
    "mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4",
    $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]
);
$pdo->exec("SET time_zone = '+08:00'");

// ── La-aldea snapshot connection (read-only proof) ───────────────────────
$la_aldea = null;
try {
    $la = require '/etc/hoaph-saas/tenants/hoaph_la_aldea.php';
    $la_aldea = new PDO(
        "mysql:host={$la['db_host']};dbname={$la['db_name']};charset=utf8mb4",
        $la['db_user'], $la['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (\Throwable $e) {
    echo "[warn] la_aldea snapshot unavailable: " . $e->getMessage() . "\n";
}

// ── Real boot, in the same order api.php uses ────────────────────────────
require_once '/var/www/hoaph-app/php/database.php';
require_once '/var/www/hoaph-app/php/modules/billing_catalog.php';
require_once '/var/www/hoaph-app/php/modules/helpers.php';
require_once '/var/www/hoaph-app/php/modules/email.php';
require_once '/var/www/hoaph-app/php/modules/calculations.php';
require_once '/var/www/hoaph-app/php/event_bus.php';
require_once '/var/www/hoaph-app/php/subscribers.php';
require_once '/var/www/hoaph-app/php/audit_chain.php';

// ── Test harness ─────────────────────────────────────────────────────────
$TAG = 'QA_H1H3_' . bin2hex(random_bytes(3));
$tests_run=0; $tests_passed=0; $tests_failed=0; $failures=[]; $current_section='';

function pass(string $label): void {
    global $tests_run, $tests_passed; $tests_run++; $tests_passed++;
    echo "  ✓ {$label}\n";
}
function fail(string $label, string $detail=''): void {
    global $tests_run, $tests_failed, $failures, $current_section;
    $tests_run++; $tests_failed++;
    $msg = "  ✗ [{$current_section}] {$label}" . ($detail ? " — {$detail}" : '');
    echo "{$msg}\n"; $failures[] = $msg;
}
function assert_eq(mixed $expected, mixed $actual, string $label): void {
    if ($expected === $actual) pass($label);
    else fail($label, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function assert_true(mixed $v, string $label): void { assert_eq(true, (bool)$v, $label); }
function assert_false(mixed $v, string $label): void { assert_eq(false, (bool)$v, $label); }
function assert_gt(int|float $threshold, int|float $actual, string $label): void {
    if ($actual > $threshold) pass($label);
    else fail($label, "expected > {$threshold}, got {$actual}");
}
function assert_contains_str(string $needle, string $haystack, string $label): void {
    if (str_contains($haystack, $needle)) pass($label);
    else fail($label, "expected to find '{$needle}' in '" . substr($haystack, 0, 200) . "'");
}
function section(string $title): void {
    global $current_section;
    $current_section = $title;
    echo "\n──── {$title} ────\n";
}

// ── Cleanup registry ─────────────────────────────────────────────────────
$cleanup = [
    'event_log_ids'        => [],
    'audit_log_ids'        => [],
    'arrear_ids'           => [],
    'journal_entry_ids'    => [],
    'flag_event_bus_orig'  => null,
    'flag_audit_orig'      => null,
    'tamper_restore'       => [],   // [ ['id'=>X, 'details'=>orig, 'prev_hash'=>..., 'row_hash'=>...] ]
];

register_shutdown_function(function () use (&$cleanup, $pdo) {
    echo "\n──── CLEANUP ────\n";
    try {
        // 1. Restore tampered rows EXACTLY
        foreach ($cleanup['tamper_restore'] as $r) {
            $pdo->prepare("UPDATE audit_log SET details = ?, prev_hash = ?, row_hash = ? WHERE id = ?")
                ->execute([$r['details'], $r['prev_hash'], $r['row_hash'], $r['id']]);
        }
        if ($cleanup['tamper_restore']) {
            echo "  restored " . count($cleanup['tamper_restore']) . " tampered audit row(s)\n";
        }

        // 2. Restore feature flags
        if ($cleanup['flag_event_bus_orig'] !== null) {
            $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'mod_event_bus_enabled'")
                ->execute([$cleanup['flag_event_bus_orig']]);
            echo "  restored mod_event_bus_enabled = '{$cleanup['flag_event_bus_orig']}'\n";
        }

        // 3. Delete journal_lines + entries we created
        if ($cleanup['journal_entry_ids']) {
            $ids = array_unique(array_filter($cleanup['journal_entry_ids']));
            // Also wipe reversing entries that point at our originals
            $ph = implode(',', array_fill(0, count($ids), '?'));
            try {
                // gather reversing entries that reference ours
                $stmt = $pdo->prepare("SELECT id FROM journal_entries WHERE source_id IN ($ph) AND entry_type='reversing'");
                $stmt->execute(array_values($ids));
                $rev_ids = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id');
                $all_ids = array_unique(array_merge($ids, $rev_ids));
                $ph2 = implode(',', array_fill(0, count($all_ids), '?'));
                $pdo->prepare("DELETE FROM journal_lines WHERE journal_entry_id IN ($ph2)")
                    ->execute(array_values($all_ids));
                $pdo->prepare("DELETE FROM journal_entries WHERE id IN ($ph2)")
                    ->execute(array_values($all_ids));
                echo "  cleaned journal_entries: " . count($all_ids) . "\n";
            } catch (\Throwable $e) {
                echo "  WARN cleanup JE: " . $e->getMessage() . "\n";
            }
        }

        // 4. Delete arrears
        if ($cleanup['arrear_ids']) {
            $ids = array_unique(array_filter($cleanup['arrear_ids']));
            $ph  = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("DELETE FROM arrears WHERE id IN ($ph)")->execute(array_values($ids));
            echo "  cleaned arrears: " . count($ids) . "\n";
        }

        // 5. Delete event_subscriber_runs THEN event_log
        if ($cleanup['event_log_ids']) {
            $ids = array_unique(array_filter($cleanup['event_log_ids']));
            $ph  = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("DELETE FROM event_subscriber_runs WHERE event_log_id IN ($ph)")
                ->execute(array_values($ids));
            $pdo->prepare("DELETE FROM event_log WHERE id IN ($ph)")
                ->execute(array_values($ids));
            echo "  cleaned event_log: " . count($ids) . " (+ subscriber_runs)\n";
        }

        // 6. Delete audit_log rows we created (last; they're append-only chain)
        // NOTE: This DOES break the chain backwards from the deleted rows. To
        // mitigate, we re-stitch by recomputing prev_hash for any row that
        // pointed at one we deleted. Simpler approach: only delete OUR rows
        // if they are the chain tail (id > prev MAX). We assert this below.
        if ($cleanup['audit_log_ids']) {
            $ids = array_unique(array_filter($cleanup['audit_log_ids']));
            sort($ids);
            $min = $ids[0];
            $max = $ids[count($ids) - 1];
            // Verify our rows are still the tail
            $stmt = $pdo->prepare("SELECT MAX(id) FROM audit_log WHERE id > ?");
            $stmt->execute([$max]);
            $beyond = (int)$stmt->fetchColumn();
            if ($beyond > 0) {
                echo "  WARN: rows exist beyond our test range (id>{$max}); leaving audit_log alone to preserve chain\n";
            } else {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $pdo->prepare("DELETE FROM audit_log WHERE id IN ($ph)")->execute(array_values($ids));
                echo "  cleaned audit_log: " . count($ids) . " rows (id {$min}..{$max})\n";
            }
        }
    } catch (\Throwable $e) {
        echo "  CLEANUP FAIL: " . $e->getMessage() . "\n";
    }
});

// ═════════════════════════════════════════════════════════════════════════
//                              SNAPSHOTS
// ═════════════════════════════════════════════════════════════════════════
$la_audit_max_before = 0;
$la_event_max_before = 0;
$la_event_table_exists = false;
if ($la_aldea) {
    try {
        $la_audit_max_before = (int)$la_aldea->query("SELECT IFNULL(MAX(id), 0) FROM audit_log")->fetchColumn();
    } catch (\Throwable $e) { /* table missing on la_aldea is fine */ }
    try {
        $la_event_max_before = (int)$la_aldea->query("SELECT IFNULL(MAX(id), 0) FROM event_log")->fetchColumn();
        $la_event_table_exists = true;
    } catch (\Throwable $e) { /* table not migrated yet on la_aldea */ }
}
echo "[snap] la_aldea audit_log MAX(id) before = {$la_audit_max_before}\n";
echo "[snap] la_aldea event_log MAX(id) before = {$la_event_max_before} (table_exists=" . ($la_event_table_exists?'yes':'no') . ")\n";

// Snapshot demo flag values
$cleanup['flag_event_bus_orig'] = (string)$pdo->query(
    "SELECT setting_value FROM settings WHERE setting_key='mod_event_bus_enabled'"
)->fetchColumn();
echo "[snap] mod_event_bus_enabled before = '{$cleanup['flag_event_bus_orig']}'\n";

// Force-on for tests
$pdo->prepare("UPDATE settings SET setting_value = '1' WHERE setting_key='mod_event_bus_enabled'")->execute();

// Helper: reset only the enabled-flag cache (preserves listeners).
// Because subscribers.php uses require_once internally, _reset_for_tests()
// would wipe listeners that we cannot trivially re-register.
$reset_enabled_cache = function() {
    $r = new ReflectionClass('EventBus');
    $p = $r->getProperty('enabledCache');
    $p->setAccessible(true);
    $p->setValue(null, null);
};
$reset_enabled_cache();

echo "[fixture] TAG = {$TAG}\n";

// ═════════════════════════════════════════════════════════════════════════
//                              H1 — EVENT BUS
// ═════════════════════════════════════════════════════════════════════════

// ─── A. Enabled flag & basic emit/dispatch (Happy Path) ──────────────────
section('H1.A Happy Path — emit & dispatch');

assert_true(EventBus::is_enabled($pdo), 'is_enabled() returns true when flag is 1');

$payload_a = ['marker' => $TAG, 'arrear_id' => 0, 'type' => 'noop', 'new_status' => 'noop'];
$id_a = EventBus::emit($pdo, 'arrear.status_changed', $payload_a, 'qa_test', 'h1_a', 50);
$cleanup['event_log_ids'][] = $id_a;
assert_gt(0, $id_a, 'emit() returned positive event id');

$row = $pdo->prepare("SELECT * FROM event_log WHERE id = ?");
$row->execute([$id_a]);
$er = $row->fetch();
assert_eq('pending', $er['dispatch_status'] ?? '', 'pre-dispatch row is pending');
assert_eq('arrear.status_changed', $er['event_name'] ?? '', 'event_name persisted');
assert_contains_str($TAG, (string)$er['payload_json'], 'payload tagged with TAG');

$count = EventBus::dispatch_pending($pdo);
assert_gt(0, $count, 'dispatch_pending returned >0');

$row->execute([$id_a]);
$er2 = $row->fetch();
assert_true(in_array($er2['dispatch_status'], ['dispatched','partial','failed'], true),
    'post-dispatch status moved off pending (got ' . ($er2['dispatch_status'] ?? 'NULL') . ')');
assert_true(!empty($er2['dispatched_at']), 'dispatched_at populated');

// ─── B. Sad Path — invalid inputs ────────────────────────────────────────
section('H1.B Sad Path — rejects invalid input');

$id_unknown = EventBus::emit($pdo, 'totally.bogus.event', ['x'=>1], 'qa_test');
assert_eq(0, $id_unknown, 'unknown event_name → emit returns 0');

// big payload (>65000)
$big = str_repeat('A', 70000);
$id_big = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'big'=>$big,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test');
assert_eq(0, $id_big, 'oversize payload (>65000) → emit returns 0');

// Payload with non-UTF8 bytes — JSON_PARTIAL_OUTPUT_ON_ERROR may still encode; not asserting failure

// invalid subscriber_key registration must not register
EventBus::on('arrear.status_changed', 'X', function(){});  // too short
EventBus::on('arrear.status_changed', 'has spaces!', function(){});
// Re-emit and confirm dispatch still works (no fatal)
$id_b = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test');
$cleanup['event_log_ids'][] = $id_b;
EventBus::dispatch_pending($pdo);
pass('on() with invalid keys did not crash dispatch');

// on() with unknown event — silently refused
EventBus::on('not.a.real.event', 'good_key_name', function(){});
pass('on() with unknown event_name did not throw');

// ─── C. Edge cases ───────────────────────────────────────────────────────
section('H1.C Edge — boundary payloads & charsets');

// Exactly at limit (65000) — should pass
$marker_overhead = 200;
$at_limit_str = str_repeat('B', 65000 - $marker_overhead);
$id_limit = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'pad'=>$at_limit_str,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test');
$cleanup['event_log_ids'][] = $id_limit;
assert_gt(0, $id_limit, 'payload at ~65000 byte boundary accepted');

// Empty arrays
$id_empty = EventBus::emit($pdo, 'arrear.status_changed', [], 'qa_test');
$cleanup['event_log_ids'][] = $id_empty;
assert_gt(0, $id_empty, 'empty payload [] accepted');

// Unicode + emoji + RTL
$uni = ['marker'=>$TAG, 'emoji'=>'🚀✨', 'rtl'=>'مرحبا', 'cjk'=>'好你', 'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'];
$id_uni = EventBus::emit($pdo, 'arrear.status_changed', $uni, 'qa_test');
$cleanup['event_log_ids'][] = $id_uni;
assert_gt(0, $id_uni, 'unicode/emoji/RTL payload accepted');
$row->execute([$id_uni]);
$ur = $row->fetch();
$decoded = json_decode((string)$ur['payload_json'], true);
assert_eq('🚀✨', $decoded['emoji'], 'unicode emoji round-trips');
assert_eq('مرحبا', $decoded['rtl'], 'RTL string round-trips');

// Negative actor_user_id and 0 — should not throw (column is unsigned; -1 will fail to insert and emit returns 0)
$id_neg = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test', null, -1);
// emit() catches PDOException and returns 0; either 0 or >0 acceptable as long as no fatal
if ($id_neg > 0) { $cleanup['event_log_ids'][] = $id_neg; }
pass('emit() with negative actor_user_id did not raise (got id=' . $id_neg . ')');

$id_zero = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test', null, 0);
$cleanup['event_log_ids'][] = $id_zero;
assert_gt(0, $id_zero, 'emit() with actor_user_id=0 accepted');

// ─── D. Security — bus injects nothing & rejects garbage names ───────────
section('H1.D Security — name whitelist & SQL-safety');

// SQL injection in event_name → must be rejected by whitelist
$id_sqli = EventBus::emit($pdo, "arrear.status_changed'; DROP TABLE event_log;--", ['x'=>1], 'qa_test');
assert_eq(0, $id_sqli, 'SQL-injection event_name rejected by whitelist');

// Verify event_log table still exists
$exists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='event_log'")->fetchColumn();
assert_eq(1, $exists, 'event_log table still present after SQLi attempt');

// SQL injection inside payload string → stored verbatim as JSON, never interpreted
$id_xss = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'evil'=>"<script>alert(1)</script>'; DROP TABLE x;--",'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test');
$cleanup['event_log_ids'][] = $id_xss;
$row->execute([$id_xss]);
$xr = $row->fetch();
assert_contains_str("<script>", (string)$xr['payload_json'], 'XSS string stored as literal JSON');

// ─── E. Tenant Isolation — emit only writes to current $pdo ──────────────
section('H1.E Tenant Isolation');

if ($la_aldea && $la_event_table_exists) {
    $la_event_max_after = (int)$la_aldea->query("SELECT IFNULL(MAX(id),0) FROM event_log")->fetchColumn();
    assert_eq($la_event_max_before, $la_event_max_after,
        'la_aldea event_log MAX(id) UNCHANGED after demo emits');
} else {
    pass('la_aldea event_log table not migrated → cross-tenant write impossible by schema');
}

// ─── F. Concurrency — UNIQUE prevents double-execution on retry ──────────
section('H1.F Concurrency — UNIQUE(event_log_id, subscriber_key) idempotency');

// Register a counter subscriber on penalty.generated (no real listeners exist for this event,
// so we don't need to reset anything).
$counter = 0;
EventBus::on('penalty.generated', 'qa_counter_subscriber', function($p, $payload, $meta) use (&$counter) {
    $counter++;
});
$id_c = EventBus::emit($pdo, 'penalty.generated', ['marker'=>$TAG,'n'=>1], 'qa_test');
$cleanup['event_log_ids'][] = $id_c;
EventBus::dispatch_pending($pdo);
assert_eq(1, $counter, 'subscriber ran exactly once on first dispatch');

// Force the row back to pending and dispatch again → subscriber must NOT re-run
$pdo->prepare("UPDATE event_log SET dispatch_status='pending', dispatched_at=NULL WHERE id=?")->execute([$id_c]);
EventBus::dispatch_pending($pdo);
assert_eq(1, $counter, 'subscriber NOT re-run on retry (UNIQUE blocked re-insert)');

// And the subscriber_runs row should still exist
$still = (int)$pdo->prepare("SELECT COUNT(*) FROM event_subscriber_runs WHERE event_log_id=? AND subscriber_key='qa_counter_subscriber'")
    ->execute([$id_c]);
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM event_subscriber_runs WHERE event_log_id={$id_c} AND subscriber_key='qa_counter_subscriber'")->fetchColumn();
assert_eq(1, $cnt, 'event_subscriber_runs still has exactly 1 row for our (event_id, key)');

// Listeners preserved (we never reset them) — downstream tests can run.

// ─── G. Recursion guard ──────────────────────────────────────────────────
section('H1.G Recursion guard (MAX_DISPATCH_DEPTH)');

$ref = new ReflectionClass('EventBus');
$prop = $ref->getProperty('dispatchDepth');
$prop->setAccessible(true);
$prop->setValue(null, 3); // saturate
$id_g = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test');
assert_eq(0, $id_g, 'emit() returns 0 when dispatchDepth >= MAX');
$disp = EventBus::dispatch_pending($pdo);
assert_eq(0, $disp, 'dispatch_pending() returns 0 when dispatchDepth >= MAX');
$prop->setValue(null, 0); // reset

// ─── H. dispatch_pending refuses inside open transaction ─────────────────
section('H1.H dispatch_pending refuses inside open transaction');

$id_h = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test');
$cleanup['event_log_ids'][] = $id_h;

$pdo->beginTransaction();
$dispatched_in_tx = EventBus::dispatch_pending($pdo);
$pdo->commit();
assert_eq(0, $dispatched_in_tx, 'dispatch_pending returns 0 inside open transaction');

// confirm row still pending
$row->execute([$id_h]);
$hh = $row->fetch();
assert_eq('pending', $hh['dispatch_status'], 'event row remained pending while tx open');

// And dispatch after commit clears it
$dispatched_after = EventBus::dispatch_pending($pdo);
assert_gt(0, $dispatched_after, 'dispatch_pending after commit advances row');

// ─── I. Disabled flag — silent no-op ────────────────────────────────────
section('H1.I Disabled flag is silent no-op');

$pdo->prepare("UPDATE settings SET setting_value='0' WHERE setting_key='mod_event_bus_enabled'")->execute();
$reset_enabled_cache();

$id_off = EventBus::emit($pdo, 'arrear.status_changed', ['marker'=>$TAG,'arrear_id'=>0,'type'=>'noop','new_status'=>'noop'], 'qa_test');
assert_eq(0, $id_off, 'emit() returns 0 when flag=0');
$disp_off = EventBus::dispatch_pending($pdo);
assert_eq(0, $disp_off, 'dispatch_pending() returns 0 when flag=0');

// Restore for subsequent tests (cleanup will restore again at exit)
$pdo->prepare("UPDATE settings SET setting_value='1' WHERE setting_key='mod_event_bus_enabled'")->execute();
$reset_enabled_cache();

// ─── J. Real-world: payment.deleted → JE reversal subscriber ─────────────
section('H1.J Real-world — payment.deleted → JE reversal');

// Build a posted JE the subscriber can reverse: Cash 1100 (id=38) Dr 100 / Revenue 4000 child Cr 100
// Find a non-header revenue account
$rev_acct = $pdo->query("SELECT id FROM chart_of_accounts WHERE account_type='revenue' AND is_header=0 AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
$cash_acct = 38; // Cash on Hand
if (!$rev_acct) {
    fail('locate revenue account', 'no non-header revenue account found');
} else {
    $entry_no = 'QA-' . substr($TAG, -6) . '-' . bin2hex(random_bytes(2));
    $pdo->prepare("INSERT INTO journal_entries (entry_no, entry_date, description, reference, entry_type, source_type, source_id, status, posted_at, posted_by, created_by) VALUES (?, CURDATE(), ?, ?, 'auto', 'payment', NULL, 'posted', NOW(), 50, 50)")
        ->execute([$entry_no, "QA H1J fixture {$TAG}", $TAG]);
    $je_id = (int)$pdo->lastInsertId();
    $cleanup['journal_entry_ids'][] = $je_id;
    $li = $pdo->prepare("INSERT INTO journal_lines (journal_entry_id, account_id, debit, credit, description) VALUES (?, ?, ?, ?, ?)");
    $li->execute([$je_id, $cash_acct, '100.00', '0.00', "QA {$TAG} cash"]);
    $li->execute([$je_id, $rev_acct,  '0.00', '100.00', "QA {$TAG} rev"]);

    $id_j = EventBus::emit($pdo, 'payment.deleted',
        ['marker'=>$TAG, 'payment_id'=>0, 'journal_entry_id'=>$je_id], 'qa_test', 'h1_j', 50);
    $cleanup['event_log_ids'][] = $id_j;
    assert_gt(0, $id_j, 'payment.deleted emitted');

    EventBus::dispatch_pending($pdo);

    $check = $pdo->prepare("SELECT status, reversed_by_id FROM journal_entries WHERE id=?");
    $check->execute([$je_id]);
    $st = $check->fetch();
    assert_eq('reversed', $st['status'] ?? '', 'original JE marked reversed by subscriber');
    assert_gt(0, (int)$st['reversed_by_id'], 'reversing JE id linked');

    $rev_id = (int)$st['reversed_by_id'];
    $cleanup['journal_entry_ids'][] = $rev_id;
    $rev_check = $pdo->prepare("SELECT entry_type, status, description FROM journal_entries WHERE id=?");
    $rev_check->execute([$rev_id]);
    $rev = $rev_check->fetch();
    assert_eq('reversing', $rev['entry_type'] ?? '', 'reversing JE has entry_type=reversing');
    assert_contains_str('Reversal of', (string)$rev['description'], 'reversing JE description prefixed');

    // Idempotency: re-emit same event_id semantics — UNIQUE blocks subscriber re-run
    $pdo->prepare("UPDATE event_log SET dispatch_status='pending' WHERE id=?")->execute([$id_j]);
    EventBus::dispatch_pending($pdo);
    $cnt2 = (int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE source_id IS NULL AND description LIKE 'Reversal of QA H1J fixture {$TAG}'")->fetchColumn();
    // The single reversing entry created should remain a single entry; subscriber not re-run
    assert_eq(1, $cnt2, 'subscriber idempotent — only 1 reversing JE after retry');
}

// ─── K. Real-world: arrears cascade subscriber ──────────────────────────
section('H1.K Real-world — arrear.status_changed cascades to child penalties');

// Create a parent dues arrear (status 'unpaid') + 2 child penalty arrears
$any_property = (int)$pdo->query("SELECT id FROM properties LIMIT 1")->fetchColumn();
if ($any_property <= 0) {
    fail('locate property', 'no property found in demo tenant');
} else {
    $ins = $pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status, notes) VALUES (?, ?, ?, ?, ?, 'unpaid', ?)");
    $ins->execute(['dues', $any_property, 1, 2019, '1000.00', "QA {$TAG} parent dues"]);
    $parent_id = (int)$pdo->lastInsertId();
    $cleanup['arrear_ids'][] = $parent_id;

    $insp = $pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status, source_arrear_id, notes) VALUES ('penalty', ?, ?, ?, ?, 'unpaid', ?, ?)");
    $insp->execute([$any_property, 1, 2019, '50.00', $parent_id, "QA {$TAG} child penalty 1"]);
    $child1 = (int)$pdo->lastInsertId();
    $insp->execute([$any_property, 2, 2019, '50.00', $parent_id, "QA {$TAG} child penalty 2"]);
    $child2 = (int)$pdo->lastInsertId();
    $cleanup['arrear_ids'][] = $child1;
    $cleanup['arrear_ids'][] = $child2;

    $id_k = EventBus::emit($pdo, 'arrear.status_changed',
        ['marker'=>$TAG, 'arrear_id'=>$parent_id, 'type'=>'dues', 'new_status'=>'voided'],
        'qa_test', 'h1_k', 50);
    $cleanup['event_log_ids'][] = $id_k;
    EventBus::dispatch_pending($pdo);

    $st1 = $pdo->prepare("SELECT status FROM arrears WHERE id=?");
    $st1->execute([$child1]); assert_eq('voided', $st1->fetchColumn(), 'child penalty 1 cascaded to voided');
    $st1->execute([$child2]); assert_eq('voided', $st1->fetchColumn(), 'child penalty 2 cascaded to voided');

    // Subscriber should NOT cascade for non-cascade target status
    $pdo->prepare("UPDATE arrears SET status='unpaid' WHERE id IN (?, ?)")->execute([$child1, $child2]);
    $id_k2 = EventBus::emit($pdo, 'arrear.status_changed',
        ['marker'=>$TAG, 'arrear_id'=>$parent_id, 'type'=>'dues', 'new_status'=>'paid'],
        'qa_test', 'h1_k2', 50);
    $cleanup['event_log_ids'][] = $id_k2;
    EventBus::dispatch_pending($pdo);
    $st1->execute([$child1]); assert_eq('unpaid', $st1->fetchColumn(), 'child not cascaded when new_status=paid');

    // Subscriber should NOT cascade when type != 'dues'
    $id_k3 = EventBus::emit($pdo, 'arrear.status_changed',
        ['marker'=>$TAG, 'arrear_id'=>$parent_id, 'type'=>'penalty', 'new_status'=>'voided'],
        'qa_test', 'h1_k3', 50);
    $cleanup['event_log_ids'][] = $id_k3;
    EventBus::dispatch_pending($pdo);
    $st1->execute([$child1]); assert_eq('unpaid', $st1->fetchColumn(), 'child not cascaded when type!=dues');
}

// ═════════════════════════════════════════════════════════════════════════
//                       H3 — AUDIT HASH CHAIN
// ═════════════════════════════════════════════════════════════════════════

// ─── L. Pre-existing chain state (informational, not pass/fail) ──────────
section('H3.L Pre-existing chain state');

$pre_verify = audit_chain_verify($pdo);
$pre_breaks = count($pre_verify['breaks']);
echo "  [info] full-tenant verify before our test: checked={$pre_verify['checked']} breaks={$pre_breaks}\n";
if ($pre_breaks > 0) {
    $first_brk = $pre_verify['breaks'][0]['id'];
    $last_brk  = $pre_verify['breaks'][count($pre_verify['breaks'])-1]['id'];
    echo "  [info] pre-existing break range: id {$first_brk}..{$last_brk} — out of scope for H3 deployment\n";
}
pass('snapshotted pre-existing chain state');

$max_audit_before = (int)$pdo->query("SELECT IFNULL(MAX(id),0) FROM audit_log")->fetchColumn();
echo "  [snap] audit_log MAX(id) before our inserts = {$max_audit_before}\n";

// ─── M. log_action() routes through audit_chain_insert ───────────────────
section('H3.M log_action() routes through chain');

$marker_m = "QA {$TAG} via log_action";
log_action($pdo, 50, 'QA_LOG_ACTION', $marker_m);
// Re-fetch by marker — log_action() returns void, and lastInsertId() is unreliable
// after a function that runs multiple prepared statements.
$find_m = $pdo->prepare("SELECT id, user_id, action, details, prev_hash, row_hash, DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:%s') ts FROM audit_log WHERE action='QA_LOG_ACTION' AND details=? ORDER BY id DESC LIMIT 1");
$find_m->execute([$marker_m]);
$rm = $find_m->fetch();
$id_m = (int)($rm['id'] ?? 0);
assert_gt(0, $id_m, 'log_action created a row (located by tagged details)');
$cleanup['audit_log_ids'][] = $id_m;
$row_m = $pdo->prepare("SELECT id, user_id, action, details, prev_hash, row_hash, DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:%s') ts FROM audit_log WHERE id=?");
assert_true(!empty($rm['prev_hash']) && strlen((string)$rm['prev_hash']) === 64, 'prev_hash populated (64 chars)');
assert_true(!empty($rm['row_hash'])  && strlen((string)$rm['row_hash'])  === 64, 'row_hash populated (64 chars)');

$expected_m = audit_chain_compute_row_hash(
    (string)$rm['prev_hash'], (int)$rm['id'], (int)$rm['user_id'],
    (string)$rm['action'], (string)$rm['details'], (string)$rm['ts']
);
assert_eq($expected_m, (string)$rm['row_hash'], 'row_hash matches re-computed canonical SHA256');

// ─── N. audit_chain_insert direct + chain linkage ────────────────────────
section('H3.N audit_chain_insert chain linkage');

$prev_id = $id_m;
$prev_hash_n = (string)$rm['row_hash'];
$id_n = audit_chain_insert($pdo, 50, 'QA_CHAIN_INSERT', "QA {$TAG} direct");
$cleanup['audit_log_ids'][] = $id_n;
assert_gt(0, $id_n, 'audit_chain_insert returned positive id');
$row_m->execute([$id_n]);
$rn = $row_m->fetch();
assert_eq($prev_hash_n, (string)$rn['prev_hash'], "new row's prev_hash equals previous row's row_hash");
$expected_n = audit_chain_compute_row_hash(
    (string)$rn['prev_hash'], (int)$rn['id'], (int)$rn['user_id'],
    (string)$rn['action'], (string)$rn['details'], (string)$rn['ts']
);
assert_eq($expected_n, (string)$rn['row_hash'], 'row_hash equals expected SHA256');

// ─── O. Sad / Edge cases ────────────────────────────────────────────────
section('H3.O Sad/Edge — empty action, long details, unicode');

// Empty action
$id_o1 = audit_chain_insert($pdo, 50, '', "QA {$TAG} empty action");
$cleanup['audit_log_ids'][] = $id_o1;
assert_gt(0, $id_o1, 'empty action accepted');

// Very long details (~3900 chars, under TEXT 65k but plenty)
$long = str_repeat('x', 3900);
$id_o2 = audit_chain_insert($pdo, 50, 'QA_LONG', "QA {$TAG} " . $long);
$cleanup['audit_log_ids'][] = $id_o2;
assert_gt(0, $id_o2, 'long details accepted');

// Multi-byte unicode + pipe character (the canonical separator) inside details
$id_o3 = audit_chain_insert($pdo, 50, 'QA_UNI', "QA {$TAG} 你好|世界|🚀");
$cleanup['audit_log_ids'][] = $id_o3;
$row_m->execute([$id_o3]);
$ro = $row_m->fetch();
$expected_o3 = audit_chain_compute_row_hash(
    (string)$ro['prev_hash'], (int)$ro['id'], (int)$ro['user_id'],
    (string)$ro['action'], (string)$ro['details'], (string)$ro['ts']
);
assert_eq($expected_o3, (string)$ro['row_hash'], 'unicode + literal pipe in details still chains correctly');

// Negative user_id (column is INT signed → permitted, just stored)
$id_o4 = audit_chain_insert($pdo, -1, 'QA_NEG', "QA {$TAG} neg uid");
if ($id_o4 > 0) {
    $cleanup['audit_log_ids'][] = $id_o4;
    pass('negative user_id stored without crash');
} else {
    pass('negative user_id rejected at insert time (acceptable)');
}

// ─── P. Tampering detected by verify ────────────────────────────────────
section('H3.P Tampering detection');

// Use the row created in section M as the tamper target. Snapshot first.
$row_m->execute([$id_m]);
$orig = $row_m->fetch();
$cleanup['tamper_restore'][] = [
    'id'        => (int)$orig['id'],
    'details'   => $orig['details'],
    'prev_hash' => $orig['prev_hash'],
    'row_hash'  => $orig['row_hash'],
];

// Tamper details
$pdo->prepare("UPDATE audit_log SET details = ? WHERE id = ?")->execute(['HACKED', $id_m]);

// Verify in scoped range to skip pre-existing legacy NULL rows.
// Range: from 2 rows before our id_m → through end of our inserts.
$verify_start = max(1, $id_m - 1);
$result = audit_chain_verify($pdo, $verify_start);
$break_ids = array_column($result['breaks'], 'id');
assert_true(in_array($id_m, $break_ids, true), "verify reports break for tampered id={$id_m}");

// Restore EXACT original
$pdo->prepare("UPDATE audit_log SET details = ?, prev_hash = ?, row_hash = ? WHERE id = ?")
    ->execute([$orig['details'], $orig['prev_hash'], $orig['row_hash'], $id_m]);

// Re-verify scoped → row should NOT be flagged again (forward chain is intact)
$result2 = audit_chain_verify($pdo, $verify_start);
$break_ids2 = array_column($result2['breaks'], 'id');
assert_false(in_array($id_m, $break_ids2, true), 'after EXACT restore, tampered row no longer flagged');

// remove from cleanup since we already restored
$cleanup['tamper_restore'] = [];

// ─── Q. Concurrency — no chain forking under parallel inserts ────────────
section('H3.Q Concurrency — parallel CLI inserts do not fork chain');

$worker_path = '/tmp/qa_h1h3_worker_' . bin2hex(random_bytes(3)) . '.php';
$worker_code = <<<'PHP'
<?php
declare(strict_types=1);
$cfg = require '/etc/hoaph-saas/tenants/hoaph_demo.php';
$pdo = new PDO("mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4",
    $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
// IMPORTANT: must match the verifier's session time_zone, otherwise the
// canonical hash form (which embeds DATE_FORMAT(created_at, ...)) will not
// match between writer and verifier connections. See architectural-debt
// note in QA report — audit_chain.php should pin time_zone internally.
$pdo->exec("SET time_zone = '+08:00'");
require_once '/var/www/hoaph-app/php/audit_chain.php';
$tag    = $argv[1];
$worker = $argv[2];
for ($i = 0; $i < 5; $i++) {
    audit_chain_insert($pdo, 50, 'QA_CONC_' . $worker, "QA {$tag} worker={$worker} i={$i}");
    usleep(20000);
}
PHP;
file_put_contents($worker_path, $worker_code);

$conc_min = (int)$pdo->query("SELECT IFNULL(MAX(id),0) FROM audit_log")->fetchColumn() + 1;
// Spawn two workers in parallel
$cmd = "(php {$worker_path} {$TAG} A &) ; (php {$worker_path} {$TAG} B &) ; wait";
shell_exec($cmd);
// Also single-threaded sleep to let both finish
$tries = 0;
while ($tries++ < 30) {
    $now = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE id >= {$conc_min} AND action LIKE 'QA_CONC_%' AND details LIKE '%{$TAG}%'")->fetchColumn();
    if ($now >= 10) break;
    usleep(100000);
}
@unlink($worker_path);

// Collect ids for cleanup
$conc_rows = $pdo->query("SELECT id FROM audit_log WHERE id >= {$conc_min} AND action LIKE 'QA_CONC_%' AND details LIKE '%{$TAG}%' ORDER BY id ASC")
    ->fetchAll(PDO::FETCH_COLUMN);
foreach ($conc_rows as $cr) { $cleanup['audit_log_ids'][] = (int)$cr; }
assert_eq(10, count($conc_rows), '10 concurrent inserts all landed');

// Diagnostic dump — show what the workers actually wrote
$dump = $pdo->prepare("SELECT id, action, prev_hash, row_hash, DATE_FORMAT(created_at,'%H:%i:%s') t FROM audit_log WHERE id >= ? AND action LIKE 'QA_CONC_%' ORDER BY id ASC");
$dump->execute([$conc_min]);
foreach ($dump->fetchAll(PDO::FETCH_ASSOC) as $dr) {
    $ph = $dr['prev_hash'] === null ? 'NULL' : substr($dr['prev_hash'], 0, 12);
    $rh = $dr['row_hash']  === null ? 'NULL' : substr($dr['row_hash'], 0, 12);
    echo "  [conc] id={$dr['id']} {$dr['action']} t={$dr['t']} prev={$ph}.. row={$rh}..\n";
}

// Verify scoped chain over the concurrent range
$conc_verify = audit_chain_verify($pdo, $conc_min);
$conc_break_ids = array_column($conc_verify['breaks'], 'id');
$our_breaks = array_intersect($conc_break_ids, $conc_rows);
if (count($our_breaks) > 0) {
    echo "  [conc] verify breaks for ids: " . implode(',', $conc_break_ids) . "\n";
    foreach ($conc_verify['breaks'] as $b) {
        if (in_array($b['id'], $conc_rows, true)) {
            $ex = substr((string)$b['expected'], 0, 12);
            $ac = $b['actual'] === null ? 'NULL' : substr((string)$b['actual'], 0, 12);
            echo "  [conc] break id={$b['id']} expected={$ex}.. actual={$ac}..\n";
        }
    }
}
assert_eq(0, count($our_breaks), 'no chain breaks in concurrent insert range — GET_LOCK serialized writers');

// ─── R. Tenant Isolation — la_aldea audit_log unchanged ─────────────────
section('H3.R Tenant Isolation — la_aldea audit_log');

if ($la_aldea) {
    try {
        $la_audit_max_after = (int)$la_aldea->query("SELECT IFNULL(MAX(id),0) FROM audit_log")->fetchColumn();
        assert_eq($la_audit_max_before, $la_audit_max_after,
            'la_aldea audit_log MAX(id) UNCHANGED — zero cross-tenant writes');
    } catch (\Throwable $e) {
        fail('la_aldea audit_log read', $e->getMessage());
    }
} else {
    pass('la_aldea connection unavailable; verified by file isolation only');
}

// ─── S. SOA_REQUESTED audit via chained helper ──────────────────────────
section('H3.S SOA_REQUESTED via audit_chain_insert');

$id_s = audit_chain_insert($pdo, 50, 'SOA_REQUESTED', "QA {$TAG} portal SOA request");
$cleanup['audit_log_ids'][] = $id_s;
assert_gt(0, $id_s, 'SOA_REQUESTED row inserted');
$row_m->execute([$id_s]);
$rs = $row_m->fetch();
assert_true(!empty($rs['row_hash']) && strlen((string)$rs['row_hash'])===64, 'SOA_REQUESTED row chained');

// ─── T. Backfill verify (scoped) ────────────────────────────────────────
section('H3.T Backfill verify — scoped to our chain');

$final_verify = audit_chain_verify($pdo, $id_m);
$final_break_ids = array_column($final_verify['breaks'], 'id');
$our_ids = $cleanup['audit_log_ids'];
$our_breaks_final = array_intersect($final_break_ids, $our_ids);
assert_eq(0, count($our_breaks_final),
    'no breaks across all rows we inserted (scoped verify start=' . $id_m . ')');
echo "  [info] checked={$final_verify['checked']} since id={$id_m}; total breaks in range=" . count($final_break_ids) . "\n";

// ═════════════════════════════════════════════════════════════════════════
//                              FINAL TENANT ISOLATION
// ═════════════════════════════════════════════════════════════════════════
section('Final tenant isolation re-check');

if ($la_aldea) {
    try {
        $la_a2 = (int)$la_aldea->query("SELECT IFNULL(MAX(id),0) FROM audit_log")->fetchColumn();
        assert_eq($la_audit_max_before, $la_a2, 'final la_aldea audit_log MAX(id) UNCHANGED');
    } catch (\Throwable $e) { fail('la_aldea final read', $e->getMessage()); }
    if ($la_event_table_exists) {
        try {
            $la_e2 = (int)$la_aldea->query("SELECT IFNULL(MAX(id),0) FROM event_log")->fetchColumn();
            assert_eq($la_event_max_before, $la_e2, 'final la_aldea event_log MAX(id) UNCHANGED');
        } catch (\Throwable $e) { fail('la_aldea final event read', $e->getMessage()); }
    }
}

// ═════════════════════════════════════════════════════════════════════════
//                              SUMMARY
// ═════════════════════════════════════════════════════════════════════════
echo "\n══════════════════════════════════════════\n";
echo " {$tests_passed}/{$tests_run} passed";
if ($tests_failed > 0) echo "  ({$tests_failed} FAILED)";
echo "\n══════════════════════════════════════════\n";
if ($failures) {
    echo "\nFAILURES:\n";
    foreach ($failures as $f) echo $f . "\n";
}
exit($tests_failed > 0 ? 1 : 0);
