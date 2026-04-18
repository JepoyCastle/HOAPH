<?php
/**
 * Unit tests for app/php/modules/dues_matrix.php
 *
 * Covers: get_dues_matrix with various filters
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

require_once __DIR__ . '/../app/php/modules/dues_matrix.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get dues matrix — current year ───────────────────────────────────────
$_GET = ['year' => (string)date('Y')];
$r = handle_get_dues_matrix($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'matrix: status');
assert_true(isset($r['data']['matrix']), 'matrix: has matrix');
assert_true(isset($r['data']['summary']), 'matrix: has summary');
assert_true(isset($r['data']['month_summary']), 'matrix: has month_summary');
assert_true(isset($r['data']['blocks']), 'matrix: has blocks');
assert_true(isset($r['data']['years']), 'matrix: has years');
assert_eq((int)date('Y'), $r['data']['year'], 'matrix: year');
reset_get();

// ── 2. Matrix has properties ────────────────────────────────────────────────
assert_true(count($r['data']['matrix']) > 0, 'matrix: has properties');
$first = $r['data']['matrix'][0];
assert_true(isset($first['block']), 'matrix: row has block');
assert_true(isset($first['lot']), 'matrix: row has lot');
assert_true(isset($first['owner_name']), 'matrix: row has owner_name');
assert_true(isset($first['months']), 'matrix: row has months');
assert_eq(12, count($first['months']), 'matrix: 12 months');

// ── 3. Matrix month structure ───────────────────────────────────────────────
$m1 = $first['months'][1];
assert_true(isset($m1['amount']), 'matrix: month has amount');
assert_true(isset($m1['paid']), 'matrix: month has paid');
assert_true(isset($m1['remaining']), 'matrix: month has remaining');
assert_true(isset($m1['status']), 'matrix: month has status');

// ── 4. Matrix — filter by block ─────────────────────────────────────────────
$_GET = ['year' => (string)date('Y'), 'block' => '1'];
$r = handle_get_dues_matrix($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'matrix_block: status');
// All results should be block 1
$all_block1 = true;
foreach ($r['data']['matrix'] as $row) {
    if ((int)$row['block'] !== 1) { $all_block1 = false; break; }
}
assert_true($all_block1, 'matrix_block: all block 1');
reset_get();

// ── 5. Matrix — historical year ─────────────────────────────────────────────
$_GET = ['year' => '2024'];
$r = handle_get_dues_matrix($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'matrix_hist: status');
assert_eq(2024, $r['data']['year'], 'matrix_hist: year 2024');
reset_get();

// ── 6. Matrix — no properties for bogus block ───────────────────────────────
$_GET = ['year' => (string)date('Y'), 'block' => '999'];
$r = handle_get_dues_matrix($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'matrix_empty: status');
assert_eq(0, count($r['data']['matrix']), 'matrix_empty: no rows');
reset_get();

// ── 7. Summary structure ────────────────────────────────────────────────────
$_GET = ['year' => (string)date('Y')];
$r = handle_get_dues_matrix($pdo, [], 1, 'superadmin', true);
$sum = $r['data']['summary'];
assert_true(isset($sum['charged']), 'summary: has charged');
assert_true(isset($sum['paid']), 'summary: has paid');
assert_true(isset($sum['outstanding']), 'summary: has outstanding');
reset_get();

print_results();
