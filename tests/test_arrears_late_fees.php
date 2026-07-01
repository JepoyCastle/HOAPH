<?php
declare(strict_types=1);

/**
 * Test suite: Arrears late-fee engine (#85)
 *
 * Validates compute_late_fee_amount(), resolve_arrears_due_date(),
 * apply_late_fees_for_property() across all 3 modes (none/flat/percentage),
 * grace-period boundaries, compounding on/off, and idempotency.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_arrears_late_fees.php
 */

require_once __DIR__ . '/test_bootstrap.php';
require_once __DIR__ . '/../app/php/modules/settings.php';
require_once __DIR__ . '/../app/php/modules/arrears.php';

$ADMIN = 1;

/** Helper to seed a property + a single dues arrear for that property. */
function seed_dues(PDO $pdo, int $month, int $year, string $amount = '5000.00'): array {
    static $seq = 1000;
    $propId = $seq++;
    $pdo->prepare(
        "INSERT INTO properties (id, block, lot, lot_area, status)
         VALUES (?, ?, ?, ?, 'active')"
    )->execute([$propId, 9, $propId, '100.00']);
    $pdo->prepare(
        "INSERT INTO arrears (type, property_id, month, year, amount, status)
         VALUES ('dues', ?, ?, ?, ?, 'unpaid')"
    )->execute([$propId, $month, $year, $amount]);
    return [
        'property_id' => $propId,
        'dues_id'     => (int)$pdo->lastInsertId(),
    ];
}

/** Wipe arrears + properties between scenarios. */
function reset_arrears(PDO $pdo): void {
    $pdo->exec('DELETE FROM arrears');
    $pdo->exec("DELETE FROM properties WHERE id >= 1000");
}

/** Seed every late-fee setting at once. */
function set_late_fee_settings(PDO $pdo, array $kv): void {
    foreach ($kv as $k => $v) {
        $pdo->prepare("REPLACE INTO settings (setting_key, setting_value) VALUES (?, ?)")
            ->execute([$k, (string)$v]);
    }
}

echo "── 1. compute_late_fee_amount() ───────────────────────────────────\n";

assert_eq('0.00',   compute_late_fee_amount('5000.00', 'none',       '2.00', '0.00'),   'mode=none → 0.00');
assert_eq('250.00', compute_late_fee_amount('5000.00', 'flat',       '2.00', '250.00'), 'mode=flat → flat amount, ignores pct');
assert_eq('100.00', compute_late_fee_amount('5000.00', 'percentage', '2.00', '0.00'),   'mode=percentage → principal * pct/100');
assert_eq('75.00',  compute_late_fee_amount('5000.00', 'percentage', '1.50', '0.00'),   'mode=percentage with 1.5%');
assert_eq('0.00',   compute_late_fee_amount('5000.00', 'percentage', '0',    '0.00'),   'mode=percentage with 0% → 0.00');
assert_eq('0.00',   compute_late_fee_amount('5000.00', 'flat',       '2.00', '-50'),    'flat negative clamped to 0');

echo "\n── 2. resolve_arrears_due_date() ──────────────────────────────────\n";

assert_eq('2026-03-15', resolve_arrears_due_date(3, 2026, 15),  'standard March 15');
assert_eq('2026-02-28', resolve_arrears_due_date(2, 2026, 31),  'Feb 31 → Feb 28 (non-leap)');
assert_eq('2024-02-29', resolve_arrears_due_date(2, 2024, 31),  'Feb 31 → Feb 29 (leap year)');
assert_eq('2026-04-30', resolve_arrears_due_date(4, 2026, 31),  'Apr 31 → Apr 30');
assert_eq('2026-01-01', resolve_arrears_due_date(1, 2026, 0),   'day 0 clamped to 1');
assert_eq('2026-12-31', resolve_arrears_due_date(12, 2026, 99), 'day 99 clamped to last');

echo "\n── 3. mode='none' → no late fees ever ─────────────────────────────\n";
reset_arrears($pdo);
set_late_fee_settings($pdo, [
    'mod_arrears_late_fee_mode'      => 'none',
    'mod_arrears_grace_period_days'  => '7',
    'mod_arrears_late_fee_pct'       => '2.00',
    'mod_arrears_late_fee_flat'      => '500.00',
    'mod_arrears_compounding'        => '0',
    'mod_invoices_due_day'           => '15',
]);
$s = seed_dues($pdo, 2, 2026, '5000.00');                  // due 2026-02-15, grace ends 2026-02-22
$r = apply_late_fees_for_property($pdo, $s['property_id'], '2026-12-31');
assert_eq(0,      $r['added'],      "none: nothing added even months overdue");
assert_eq('0.00', $r['fee_total'],  "none: zero total");

echo "\n── 4. Within grace period → nothing added ─────────────────────────\n";
reset_arrears($pdo);
set_late_fee_settings($pdo, [
    'mod_arrears_late_fee_mode'      => 'percentage',
    'mod_arrears_grace_period_days'  => '7',
    'mod_arrears_late_fee_pct'       => '2.00',
    'mod_arrears_late_fee_flat'      => '0.00',
    'mod_arrears_compounding'        => '0',
    'mod_invoices_due_day'           => '15',
]);
$s = seed_dues($pdo, 2, 2026, '5000.00');                  // grace ends 2026-02-22
$r = apply_late_fees_for_property($pdo, $s['property_id'], '2026-02-22');
assert_eq(0, $r['added'], "exactly on grace-end day → still inside grace");
$r = apply_late_fees_for_property($pdo, $s['property_id'], '2026-02-23');
assert_eq(1, $r['added'], "1 day past grace → 1 penalty added");
assert_eq('100.00', $r['fee_total'], "2% of 5000 = 100.00");

echo "\n── 5. mode='flat' adds fixed amount ───────────────────────────────\n";
reset_arrears($pdo);
set_late_fee_settings($pdo, [
    'mod_arrears_late_fee_mode'      => 'flat',
    'mod_arrears_grace_period_days'  => '5',
    'mod_arrears_late_fee_pct'       => '2.00',
    'mod_arrears_late_fee_flat'      => '250.00',
    'mod_arrears_compounding'        => '0',
    'mod_invoices_due_day'           => '15',
]);
$s = seed_dues($pdo, 2, 2026, '5000.00');                  // grace ends 2026-02-20
$r = apply_late_fees_for_property($pdo, $s['property_id'], '2026-03-01');
assert_eq(1,        $r['added'],     "flat: 1 penalty added past grace");
assert_eq('250.00', $r['fee_total'], "flat: amount = mod_arrears_late_fee_flat");

echo "\n── 6. Non-compounding is one-shot (idempotent) ────────────────────\n";
reset_arrears($pdo);
set_late_fee_settings($pdo, [
    'mod_arrears_late_fee_mode'      => 'percentage',
    'mod_arrears_grace_period_days'  => '7',
    'mod_arrears_late_fee_pct'       => '2.00',
    'mod_arrears_late_fee_flat'      => '0.00',
    'mod_arrears_compounding'        => '0',
    'mod_invoices_due_day'           => '15',
]);
$s = seed_dues($pdo, 1, 2026, '5000.00');                  // grace ends 2026-01-22
// Run on 3 separate days, each well past grace.
$r1 = apply_late_fees_for_property($pdo, $s['property_id'], '2026-03-15');
$r2 = apply_late_fees_for_property($pdo, $s['property_id'], '2026-04-15');
$r3 = apply_late_fees_for_property($pdo, $s['property_id'], '2026-12-15');
assert_eq(1, $r1['added'], "first run: 1 penalty");
assert_eq(0, $r2['added'], "second run: idempotent → 0");
assert_eq(0, $r3['added'], "third run far in future: still 0 (non-compounding)");
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM arrears WHERE type='penalty' AND source_arrear_id={$s['dues_id']}")->fetchColumn();
assert_eq(1, $cnt, "exactly 1 penalty row in DB");

echo "\n── 7. Compounding mode adds one penalty per month overdue ─────────\n";
reset_arrears($pdo);
set_late_fee_settings($pdo, [
    'mod_arrears_late_fee_mode'      => 'percentage',
    'mod_arrears_grace_period_days'  => '7',
    'mod_arrears_late_fee_pct'       => '2.00',
    'mod_arrears_late_fee_flat'      => '0.00',
    'mod_arrears_compounding'        => '1',
    'mod_invoices_due_day'           => '15',
]);
$s = seed_dues($pdo, 1, 2026, '5000.00');                  // grace ends 2026-01-22
// Today = 2026-03-15 (~52 days past grace = 2 month windows: Jan 22 + Feb 22).
$r = apply_late_fees_for_property($pdo, $s['property_id'], '2026-03-15');
assert_eq(2, $r['added'], "compounding: 2 monthly penalties accrued by Mar 15");
assert_eq('200.00', $r['fee_total'], "2 * (2% of 5000) = 200.00");
// Run again same day → idempotent.
$r2 = apply_late_fees_for_property($pdo, $s['property_id'], '2026-03-15');
assert_eq(0, $r2['added'], "compounding idempotent on same day");
// Advance one more month → 1 more penalty.
$r3 = apply_late_fees_for_property($pdo, $s['property_id'], '2026-04-15');
assert_eq(1, $r3['added'], "compounding: 1 more penalty after another month");
$total = (int)$pdo->query("SELECT COUNT(*) FROM arrears WHERE type='penalty' AND source_arrear_id={$s['dues_id']}")->fetchColumn();
assert_eq(3, $total, "3 penalty rows total in DB after 3 months overdue");

echo "\n── 8. Compounding rows have distinct accrual months ───────────────\n";
$rows = $pdo->query(
    "SELECT month, year FROM arrears
     WHERE type='penalty' AND source_arrear_id={$s['dues_id']}
     ORDER BY year, month"
)->fetchAll(PDO::FETCH_ASSOC);
assert_eq(3, count($rows), "3 rows fetched");
$pairs = array_map(fn($r) => "{$r['year']}-{$r['month']}", $rows);
$unique = array_unique($pairs);
assert_eq(3, count($unique), "all 3 accrual (month,year) pairs unique → satisfies UNIQUE KEY");

echo "\n── 9. Multiple unpaid dues each accrue independently ──────────────\n";
reset_arrears($pdo);
set_late_fee_settings($pdo, [
    'mod_arrears_late_fee_mode'      => 'percentage',
    'mod_arrears_grace_period_days'  => '7',
    'mod_arrears_late_fee_pct'       => '2.00',
    'mod_arrears_late_fee_flat'      => '0.00',
    'mod_arrears_compounding'        => '0',
    'mod_invoices_due_day'           => '15',
]);
$propId = 9999;
$pdo->prepare(
    "INSERT INTO properties (id, block, lot, lot_area, status)
     VALUES (?, 9, 999, '100.00', 'active')"
)->execute([$propId]);
$pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status) VALUES ('dues', ?, 1, 2026, '5000.00', 'unpaid')")->execute([$propId]);
$pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status) VALUES ('dues', ?, 2, 2026, '5000.00', 'unpaid')")->execute([$propId]);
$pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status) VALUES ('dues', ?, 3, 2026, '5000.00', 'unpaid')")->execute([$propId]);
$r = apply_late_fees_for_property($pdo, $propId, '2026-04-30');
// Jan due grace ends 2026-01-22 — past → 1 penalty
// Feb due grace ends 2026-02-22 — past → 1 penalty
// Mar due grace ends 2026-03-22 — past → 1 penalty
assert_eq(3,        $r['added'],     "3 dues rows each get 1 penalty");
assert_eq('300.00', $r['fee_total'], "3 * 100 = 300.00");

echo "\n── 10. Paid dues are skipped ──────────────────────────────────────\n";
$pdo->exec("UPDATE arrears SET status='paid' WHERE type='dues' AND property_id={$propId}");
$pdo->exec("DELETE FROM arrears WHERE type='penalty' AND property_id={$propId}");
$r = apply_late_fees_for_property($pdo, $propId, '2026-04-30');
assert_eq(0, $r['added'], "all dues paid → no penalties");

echo "\n── 11. handle_apply_late_fees_for_properties API surface ──────────\n";
reset_arrears($pdo);
set_late_fee_settings($pdo, [
    'mod_arrears_late_fee_mode'      => 'percentage',
    'mod_arrears_grace_period_days'  => '7',
    'mod_arrears_late_fee_pct'       => '2.00',
    'mod_arrears_late_fee_flat'      => '0.00',
    'mod_arrears_compounding'        => '0',
    'mod_invoices_due_day'           => '15',
]);
$a = seed_dues($pdo, 1, 2026, '3000.00');                  // 60 = 2% of 3000
$b = seed_dues($pdo, 1, 2026, '4000.00');                  // 80 = 2% of 4000
// Force both well past grace by manipulating dates indirectly through
// using future today.
$_SESSION['user_id'] = $ADMIN;
$_SESSION['role']    = 'superadmin';
$resp = handle_apply_late_fees_for_properties($pdo,
    ['property_ids' => [$a['property_id'], $b['property_id']]],
    $ADMIN, 'superadmin', true
);
// NOTE: handler uses real "today" — only assert structure + no errors.
assert_eq('success', $resp['status'], "endpoint returns success");
assert_true(isset($resp['data']['added']),        "payload has 'added'");
assert_true(isset($resp['data']['fee_total']),    "payload has 'fee_total'");
assert_true(isset($resp['data']['per_property']), "payload has 'per_property'");

echo "\n── 12. Non-superadmin is rejected ─────────────────────────────────\n";
$resp = handle_apply_late_fees_for_properties($pdo, ['property_ids' => [1]], 1, 'admin', true);
assert_eq('error', $resp['status'], "non-superadmin → error");

print_results();
