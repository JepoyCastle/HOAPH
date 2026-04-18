<?php
/**
 * Unit tests for app/php/modules/delinquency.php
 *
 * Covers: get_delinquents_list, get_delinquency_snapshot_dates,
 *         get_delinquency_snapshot, generate_delinquency_snapshot,
 *         get_property_standing_history, get_standing_trend
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: properties schema ===\n";
$p_cols = ['buyers_acceptance_date' => "DATE DEFAULT NULL"];
foreach ($p_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
        echo "  Added properties.{$col}\n";
    }
}

require_once __DIR__ . '/../app/php/modules/delinquency.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get delinquents list (stub returns empty) ────────────────────────────
$r = handle_get_delinquents_list($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delinquents: status');
assert_true(is_array($r['data']), 'delinquents: data is array');

// ── 2. Get delinquency snapshot dates ───────────────────────────────────────
$r = handle_get_delinquency_snapshot_dates($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'snapshot_dates: status');
assert_true(is_array($r['data']), 'snapshot_dates: data is array');

// ── 3. Get delinquency snapshot ─────────────────────────────────────────────
$_GET = ['date' => '2026-04-18'];
$r = handle_get_delinquency_snapshot($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'snapshot: status');
assert_true(isset($r['summary']), 'snapshot: has summary');
assert_eq('2026-04-18', $r['snapshot_date'], 'snapshot: date');
reset_get();

// ── 4. Snapshot — invalid date ──────────────────────────────────────────────
$_GET = ['date' => 'bad-date'];
$r = handle_get_delinquency_snapshot($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'snapshot: invalid date');
reset_get();

// ── 5. Generate delinquency snapshot ────────────────────────────────────────
$r = handle_generate_delinquency_snapshot($pdo, ['date' => '2026-04-18'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'generate_snapshot: status');
assert_true(isset($r['summary']), 'generate_snapshot: has summary');
assert_true(isset($r['summary']['delinquent']), 'generate_snapshot: has delinquent count');
assert_true(isset($r['summary']['good_standing']), 'generate_snapshot: has good_standing count');

// ── 6. Generate snapshot — invalid date ─────────────────────────────────────
$r = handle_generate_delinquency_snapshot($pdo, ['date' => 'xxx'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'generate_snapshot: invalid date');

// ── 7. Get property standing history ────────────────────────────────────────
$_GET = ['property_id' => '1'];
$r = handle_get_property_standing_history($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'standing_history: status');
assert_eq(1, $r['property_id'], 'standing_history: property_id');
assert_true(is_array($r['data']), 'standing_history: data is array');
reset_get();

// ── 8. Standing history — missing property_id ───────────────────────────────
$_GET = [];
$r = handle_get_property_standing_history($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'standing_history: missing property_id');
reset_get();

// ── 9. Get standing trend ───────────────────────────────────────────────────
$_GET = ['months' => '6'];
$r = handle_get_standing_trend($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'standing_trend: status');
assert_true(is_array($r['data']), 'standing_trend: data is array');
reset_get();

print_results();
