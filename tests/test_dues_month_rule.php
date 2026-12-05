<?php
declare(strict_types=1);

/**
 * tests/test_dues_month_rule.php  (HOAPH billing: "which month are dues billed for?")
 *
 * What the owner decided: each HOA's superadmin chooses its own billing-month rule (Settings > Billing and Fees):
 *   prior   = the month after   (November dues are billed in December)  <- the default
 *   current = the same month    (November dues are billed in November)
 *   advance = the month before  (November dues are billed in October)
 *
 * Before: three code paths each picked their own "last month to bill" (saving a lot used the calendar month, the
 * backfill used the rule, the automatic monthly run was hard-wired to "previous month"), so a lot accepted on
 * 2026-11-01 showed "No outstanding dues" for one path and November dues for another.
 *
 * Now: one planner (plan_dues_months) feeds saving a lot, the "will generate" preview, the backfill, and the
 * automatic run follows the same rule. This suite pins that they agree, for every mode, with and without pro-rating,
 * and that a fine/penalty row for a month never hides that month's dues.
 *
 * Runs against a scratch database built from tests/prod_schema.sql. Needs the local test config at
 * /etc/hoaph-saas/config.php. Never run on production.
 */

error_reporting(E_ALL);
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return true;
    }
    throw new \ErrorException($str, 0, $no, $file, $line);
});
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
date_default_timezone_set('Asia/Manila');

$run = $passed = 0;
$failures = [];
function check(bool $cond, string $label, string $detail = ''): void {
    global $run, $passed, $failures;
    $run++;
    if ($cond) { $passed++; echo "  ✓ $label\n"; return; }
    $failures[] = $label . ($detail !== '' ? " — $detail" : '');
    echo "  ✗ $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$cfg_path = '/etc/hoaph-saas/config.php';
if (!is_readable($cfg_path)) {
    echo "No $cfg_path: cannot run here.\n";
    exit(2);
}
$cfg  = require $cfg_path;
$host = $cfg['db_host'] ?? '127.0.0.1';
$root = new PDO("mysql:host=$host;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db   = 'hoaph_dues_rule_test_db';
$root->exec("DROP DATABASE IF EXISTS `$db`");
$root->exec("CREATE DATABASE `$db` DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_general_ci");
register_shutdown_function(fn () => $root->exec("DROP DATABASE IF EXISTS `$db`"));
$pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, // as the tenant app connects
]);

$schema_sql = (string) file_get_contents(__DIR__ . '/prod_schema.sql');
$schema_sql = preg_replace('/utf8mb4_0900_ai_ci/', 'utf8mb4_general_ci', $schema_sql);
$schema_sql = preg_replace('/,(\s*\n\s*\))/', '$1', (string) $schema_sql);   // the dump has its constraint lines stripped
$pdo->exec($schema_sql);
$pdo->exec("ALTER TABLE audit_log ADD COLUMN prev_hash CHAR(64) NULL, ADD COLUMN row_hash CHAR(64) NULL");
// tests/prod_schema.sql predates migration 027: bring arrears up to what every live tenant has.
$pdo->exec("ALTER TABLE arrears ADD COLUMN source_arrear_id INT NULL DEFAULT NULL, ADD COLUMN source_fine_id INT NULL DEFAULT NULL, MODIFY status VARCHAR(20) NOT NULL DEFAULT 'unpaid'");

function gsheets_queue_sync(PDO $pdo, int $user_id, string $table, ?int $id = null, string $op = 'insert'): void {}
if (!function_exists('require_superadmin')) {
    function require_superadmin(string $role): ?array {
        if ($role === 'superadmin') { return null; }
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only a superadmin can do this.'];
    }
}

// The real modules: the same code the live app runs.
require_once __DIR__ . '/../app/php/database.php';
require_once __DIR__ . '/../app/php/modules/billing_catalog.php';
require_once __DIR__ . '/../app/php/modules/calculations.php';
require_once __DIR__ . '/../app/php/modules/invoices.php';
require_once __DIR__ . '/../app/php/modules/arrears.php';
require_once __DIR__ . '/../app/php/modules/settings.php';

$pdo->exec("INSERT INTO users (id, username, password, first_name, last_name, role) VALUES (1, 'root', 'x', 'Super', 'Admin', 'superadmin'), (2, 'adm', 'x', 'Plain', 'Admin', 'admin')");
$setting = function (string $k, string $v) use ($pdo) {
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$setting('hoa_billing_start_month', '1');
$setting('hoa_billing_start_year', '2020');
$setting('prorate_first_month', '0');

/** Insert one minimal row into $table, filling every NOT NULL column that has no default. */
$insert_min = function (string $table, array $set = []) use ($pdo): int {
    $cols = $pdo->prepare("SELECT COLUMN_NAME c, DATA_TYPE t, COLUMN_TYPE ct, IS_NULLABLE n, COLUMN_DEFAULT d, EXTRA e
                           FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION");
    $cols->execute([$table]);
    $names = []; $vals = [];
    foreach ($cols->fetchAll() as $c) {
        $name = $c['c'];
        if (array_key_exists($name, $set)) { $names[] = "`$name`"; $vals[] = $set[$name]; continue; }
        if (stripos((string) $c['e'], 'auto_increment') !== false || stripos((string) $c['e'], 'GENERATED') !== false) { continue; }
        if ($c['n'] === 'YES' || $c['d'] !== null) { continue; }
        $names[] = "`$name`";
        $t = strtolower((string) $c['t']);
        if ($t === 'enum') { preg_match("/enum\('([^']*)'/i", (string) $c['ct'], $m); $vals[] = $m[1] ?? ''; }
        elseif (in_array($t, ['int', 'bigint', 'smallint', 'tinyint', 'mediumint', 'decimal', 'float', 'double'], true)) { $vals[] = 1; }
        elseif ($t === 'date') { $vals[] = '2026-01-01'; }
        elseif (in_array($t, ['datetime', 'timestamp'], true)) { $vals[] = '2026-01-01 00:00:00'; }
        elseif ($t === 'json') { $vals[] = '{}'; }
        else { $vals[] = 'x'; }
    }
    $pdo->prepare("INSERT INTO `$table` (" . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ')')->execute($vals);
    return (int) $pdo->lastInsertId();
};
$insert_min('products_services', ['code' => 'MONTHLY_DUES', 'category' => 'dues', 'is_recurring' => 1, 'recurrence_interval' => 'monthly',
    'status' => 'active', 'pricing_type' => 'per_sqm', 'unit_amount' => '5.00', 'sort_order' => 1]);   // a 100 sqm lot owes 500.00 a month

$lotNo = 0;
$new_lot = function (?string $accepted, array $extra = []) use ($pdo, &$lotNo): int {
    $lotNo++;
    $f = ['block' => 1, 'lot' => $lotNo, 'lot_area' => 100, 'model' => 'Standard', 'status' => 'Vacant', 'buyers_acceptance_date' => $accepted] + $extra;
    $pdo->prepare('INSERT INTO properties (' . implode(',', array_keys($f)) . ') VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
    return (int) $pdo->lastInsertId();
};
/** @return array{n:int, total:string, months:string} the dues rows a lot holds, oldest first ("2026-11,2026-12"). */
$dues = function (int $id) use ($pdo): array {
    $r = $pdo->query("SELECT month, year, amount FROM arrears WHERE property_id = $id AND type = 'dues' ORDER BY year, month")->fetchAll();
    $total = '0.00';
    foreach ($r as $x) { $total = bcadd($total, (string) $x['amount'], 2); }
    return ['n' => count($r), 'total' => $total, 'months' => implode(',', array_map(fn ($x) => sprintf('%04d-%02d', $x['year'], $x['month']), $r))];
};
$mode = fn (string $m) => $setting('mod_billing_period_offset', $m);
$product = get_active_dues_product($pdo);

// ───────────────────────────── 1. the rule itself
echo "\n── The three rules, on 2026-11-26 (the day the November bug was found)\n";
$mode('prior');   $p = get_default_billing_period($pdo, '2026-11-26');
check($p['month'] === 10 && $p['year'] === 2026, '1.1 the month after: on 26 Nov the month being billed is October');
$mode('current'); $p = get_default_billing_period($pdo, '2026-11-26');
check($p['month'] === 11 && $p['year'] === 2026, '1.2 the same month: it is November');
$mode('advance'); $p = get_default_billing_period($pdo, '2026-11-26');
check($p['month'] === 12 && $p['year'] === 2026, '1.3 the month before: it is December');
$mode('prior');   $p = get_default_billing_period($pdo, '2026-01-10');
check($p['month'] === 12 && $p['year'] === 2025, '1.5 the month after wraps back over New Year (10 Jan bills December of last year)');
check(billing_rule_shift('prior') === 1 && billing_rule_shift('current') === 0 && billing_rule_shift('advance') === -1, '1.6 months between a dues month and the month it is billed: +1, 0, -1');

// ───────────────────────────── 2. a lot accepted 2026-11-01 (the reported case)
echo "\n── Lot accepted 2026-11-01, today 2026-11-26\n";
$mode('prior');
$plan = plan_dues_months($pdo, $product, 100.0, '2026-11-01', '2026-11-26');
check($plan['rows'] === [] && $plan['first_dues_label'] === 'November 2026' && $plan['first_billed_label'] === 'December 2026',
    '2.1 the month after: nothing owed yet; first dues are November, billed in December');
check(billing_rule_not_yet_message($plan) === "Your HOA bills a month's dues the month after it, so November 2026 dues are billed in December 2026.",
    '2.2 and the officer is told why in one plain sentence');
$mode('current');
$plan = plan_dues_months($pdo, $product, 100.0, '2026-11-01', '2026-11-26');
check(count($plan['rows']) === 1 && $plan['rows'][0]['month'] === 11 && $plan['rows'][0]['amount'] === '500.00', '2.3 the same month: November is owed, 500.00');
$mode('advance');
$plan = plan_dues_months($pdo, $product, 100.0, '2026-11-01', '2026-11-26');
check(count($plan['rows']) === 2 && $plan['rows'][1]['month'] === 12, '2.4 the month before: November and December (December is billed now)');
$mode('prior');
$plan = plan_dues_months($pdo, $product, 100.0, '2026-11-01', '2026-12-05');
check(count($plan['rows']) === 1 && $plan['rows'][0]['month'] === 11, '2.5 the month after, on 5 Dec: November is now billed');

// ───────────────────────────── 3. saving a lot, the preview and the backfill always agree
echo "\n── Generator, preview and backfill agree (3 rules x 6 dates x pro-rating on/off)\n";
$today = '2026-11-26';
$disagree = [];
$combos = 0;
foreach (['prior', 'current', 'advance'] as $m) {
    $mode($m);
    foreach (['0', '1'] as $prorate) {
        $setting('prorate_first_month', $prorate);
        foreach (['2025-01-01', '2026-09-10', '2026-11-01', '2026-11-15', '2026-12-01', '2027-02-01'] as $accepted) {
            $combos++;
            $a = $new_lot($accepted);
            $b = $new_lot($accepted);
            generate_arrears_for_single_property($pdo, $a, $today);
            backfill_arrears_for_property($pdo, $b, 0, $today);
            $pv = preview_arrears_for_property($pdo, 100.0, $accepted, $today);
            $ga = $dues($a); $gb = $dues($b);
            if ($ga !== $gb || $ga['n'] !== $pv['month_count'] || $ga['total'] !== $pv['total_amount']) {
                $disagree[] = "$m/prorate=$prorate/$accepted: save={$ga['n']}@{$ga['total']} backfill={$gb['n']}@{$gb['total']} preview={$pv['month_count']}@{$pv['total_amount']}";
            }
        }
    }
}
check($disagree === [], "3.1 all $combos combinations give the same months and the same total on all three paths", implode(' | ', $disagree));
$setting('prorate_first_month', '0');

// ───────────────────────────── 4. pro-rating and the HOA's own start date
echo "\n── Pro-rating and HOA start\n";
$mode('current');
$setting('prorate_first_month', '1');
$lot = $new_lot('2026-11-15');
generate_arrears_for_single_property($pdo, $lot, $today);
$row = $pdo->query("SELECT amount, notes FROM arrears WHERE property_id = $lot AND type = 'dues'")->fetch();
check($row && $row['amount'] === '266.66' && $row['notes'] === 'Pro-rated: 16/30 days', '4.1 accepted 15 Nov: 16 of 30 days = 266.66 (the amount is cut, not rounded, as it always was), with the reason in the note');
$lot = $new_lot('2026-11-15');
backfill_arrears_for_property($pdo, $lot, 0, $today);
$row = $pdo->query("SELECT amount, notes FROM arrears WHERE property_id = $lot AND type = 'dues'")->fetch();
check($row && $row['amount'] === '266.66' && $row['notes'] === 'Pro-rated: 16/30 days', '4.2 the backfill pro-rates the same way (it used to bill the full month)');
$setting('prorate_first_month', '0');
$lot = $new_lot('2026-11-15');
generate_arrears_for_single_property($pdo, $lot, $today);
check($dues($lot)['total'] === '500.00', '4.3 with pro-rating off the full month is billed');
$setting('hoa_billing_start_month', '10');
$setting('hoa_billing_start_year', '2026');
$plan = plan_dues_months($pdo, $product, 100.0, '2025-03-01', $today);
check($plan['first_dues_label'] === 'October 2026' && count($plan['rows']) === 2, '4.4 nothing is billed before the HOA\'s own billing start (October 2026), even for an older acceptance date');
$setting('hoa_billing_start_month', '1');
$setting('hoa_billing_start_year', '2020');

// ───────────────────────────── 5. a fine or penalty row never hides the dues
echo "\n── A fine or penalty row for the same month\n";
$mode('current');
foreach (['generate', 'backfill'] as $path) {
    $lot = $new_lot('2026-10-01');
    $insert_min('arrears', ['type' => 'penalty', 'property_id' => $lot, 'month' => 11, 'year' => 2026, 'amount' => '50.00', 'status' => 'unpaid']);
    $path === 'generate' ? generate_arrears_for_single_property($pdo, $lot, $today) : backfill_arrears_for_property($pdo, $lot, 0, $today);
    check($dues($lot)['months'] === '2026-10,2026-11', "5.1 ($path) November dues are still billed next to the November penalty row");
    $path === 'generate' ? generate_arrears_for_single_property($pdo, $lot, $today) : backfill_arrears_for_property($pdo, $lot, 0, $today);
    check($dues($lot)['n'] === 2, "5.2 ($path) running it again adds nothing");
}

// ───────────────────────────── 6. future acceptance date
echo "\n── Acceptance date in the future\n";
$mode('prior');
$pv = preview_arrears_for_property($pdo, 100.0, '2027-03-01', '2026-12-05');
check($pv['month_count'] === 0 && $pv['message'] === "Your HOA bills a month's dues the month after it, so March 2027 dues are billed in April 2027.", '6.1 the month after: says March dues are billed in April');
$mode('current');
$pv = preview_arrears_for_property($pdo, 100.0, '2027-03-01', '2026-12-05');
check($pv['message'] === "Your HOA bills a month's dues during that month, so March 2027 dues are billed in March 2027.", '6.2 the same month: billed in March');
$mode('advance');
$pv = preview_arrears_for_property($pdo, 100.0, '2027-03-01', '2026-12-05');
check($pv['message'] === "Your HOA bills a month's dues the month before it, so March 2027 dues are billed in February 2027.", '6.3 the month before: billed in February');
check(preview_arrears_for_property($pdo, 100.0, '', '2026-12-05')['message'] === null, '6.4 no date, no message');
$mode('current');
$pv = preview_arrears_for_property($pdo, 100.0, '2026-09-10', '2026-11-26');
check($pv['month_count'] === 3 && $pv['range_label'] === 'September 2026 to November 2026' && $pv['total_amount'] === '1500.00', '6.5 the preview names the span it will bill');
$lot = $new_lot('2027-03-01');
$gen = generate_arrears_for_single_property($pdo, $lot, '2026-12-05');
check($gen['generated'] === 0 && is_string($gen['note'] ?? null) && str_contains($gen['note'], 'March 2027'), '6.6 saving such a lot bills nothing and carries the same explanation');
$bf = backfill_arrears_for_property($pdo, $lot, 0, '2026-12-05');
check($bf['status'] === 'success' && $bf['data']['generated'] === 0 && str_starts_with($bf['message'], 'No dues are billed yet.'), '6.7 the backfill says nothing is billed yet instead of "all up to date"');

// ───────────────────────────── 7. the automatic monthly run follows the rule
echo "\n── Automatic monthly run (on or after the cutoff day, 17th by default)\n";
$pdo->exec('DELETE FROM arrears');
$pdo->exec('DELETE FROM properties');
$l1 = $new_lot('2026-01-01');
$l2 = $new_lot('2026-01-01');
$billed = function () use ($pdo): string {
    return implode(',', array_map(fn ($x) => sprintf('%04d-%02d:%d', $x['year'], $x['month'], $x['n']),
        $pdo->query("SELECT year, month, COUNT(*) n FROM arrears WHERE type = 'dues' GROUP BY year, month ORDER BY year, month")->fetchAll()));
};
$mode('current');
$r = auto_generate_arrears_if_needed($pdo, 1, '2026-12-10');
check($r['skipped'] === true && $billed() === '', '7.1 before the cutoff day nothing is generated');
$r = auto_generate_arrears_if_needed($pdo, 1, '2026-12-20');
check($r['generated'] === 2 && $billed() === '2026-12:2', '7.2 the same month: on 20 Dec the December dues are generated');
$r = auto_generate_arrears_if_needed($pdo, 1, '2026-12-21');
check($r['skipped'] === true && $billed() === '2026-12:2', '7.3 and the next login does not generate them again');
$pdo->exec('DELETE FROM arrears');
$mode('prior');
auto_generate_arrears_if_needed($pdo, 1, '2026-12-20');
check($billed() === '2026-11:2', '7.4 the month after: on 20 Dec the November dues are generated (as it always was)');
$pdo->exec('DELETE FROM arrears');
$mode('advance');
auto_generate_arrears_if_needed($pdo, 1, '2026-12-20');
check($billed() === '2027-01:2', '7.5 the month before: on 20 Dec the January dues are generated');
$pdo->exec('DELETE FROM arrears');
$mode('current');
$insert_min('arrears', ['type' => 'penalty', 'property_id' => $l1, 'month' => 12, 'year' => 2026, 'amount' => '50.00', 'status' => 'unpaid']);
$r = auto_generate_arrears_if_needed($pdo, 1, '2026-12-20');
check($r['generated'] === 2 && $billed() === '2026-12:2', '7.6 a penalty row in the month neither stops the run nor skips that lot');

// ───────────────────────────── 8. generating chosen lots for a month pro-rates the acceptance month
echo "\n── Generating arrears for chosen lots\n";
$pdo->exec('DELETE FROM arrears');
$setting('prorate_first_month', '1');
$mid  = $new_lot('2026-11-15');
$full = $new_lot('2026-10-01');
$r = handle_generate_arrears_for_properties($pdo, ['property_ids' => [$mid, $full], 'month' => 11, 'year' => 2026], 1, 'superadmin', true);
check(($r['status'] ?? '') === 'success', '8.1 generating November for two lots succeeds', json_encode($r));
$row = $pdo->query("SELECT amount, notes FROM arrears WHERE property_id = $mid AND type = 'dues'")->fetch();
check($row && $row['amount'] === '266.66' && $row['notes'] === 'Pro-rated: 16/30 days', '8.2 the lot accepted 15 Nov is pro-rated, as when saving the lot');
$row = $pdo->query("SELECT amount, notes FROM arrears WHERE property_id = $full AND type = 'dues'")->fetch();
check($row && $row['amount'] === '500.00' && $row['notes'] === null, '8.3 a lot accepted earlier pays the full month');
$setting('prorate_first_month', '0');

// ───────────────────────────── 9. the setting itself
echo "\n── Saving the rule (superadmin only, three answers only)\n";
$mode('prior');
$prevScheduler = null;
try { $prevScheduler = (string) $pdo->query('SELECT @@global.event_scheduler')->fetchColumn(); } catch (\Throwable $e) { /* not readable: nothing to restore */ }
foreach (['bogus', '', 'PRIOR', 'next'] as $bad) {
    http_response_code(200);
    $r = handle_save_settings($pdo, ['mod_billing_period_offset' => $bad, 'prorate_first_month' => '1'], 1, 'superadmin', true);
    check(($r['status'] ?? '') === 'error' && http_response_code() === 422, "9.1 '$bad' is refused with a 422");
}
check(get_setting($pdo, 'mod_billing_period_offset') === 'prior' && get_setting($pdo, 'prorate_first_month') === '0', '9.2 a refused save writes nothing at all (not even the other settings in it)');
check(!str_contains(json_encode($r), 'permission'), '9.3 the refusal does not use the word that signs the officer out');
http_response_code(200);
$r = handle_save_settings($pdo, ['mod_billing_period_offset' => 'advance'], 2, 'admin', true);
check(($r['status'] ?? '') === 'error' && get_setting($pdo, 'mod_billing_period_offset') === 'prior', '9.4 a plain admin cannot change it');
http_response_code(200);
$r = handle_save_settings($pdo, ['mod_billing_period_offset' => 'current'], 1, 'superadmin', true);
check(($r['status'] ?? '') === 'success' && get_setting($pdo, 'mod_billing_period_offset') === 'current', '9.5 a superadmin can');
$r = handle_save_settings($pdo, ['mod_billing_period_offset' => 'advance'], 1, 'superadmin', true);
check(get_setting($pdo, 'mod_billing_period_offset') === 'advance' && get_default_billing_period($pdo, '2026-12-05')['month'] === 1, '9.6 and the new rule is what billing reads straight away');
// An old tenant with no value (or junk written by hand) keeps the default.
$pdo->exec("DELETE FROM settings WHERE setting_key = 'mod_billing_period_offset'");
check(get_default_billing_period($pdo, '2026-12-05')['mode'] === 'prior', '9.7 no saved rule means the month after, as it has always been');

// The database event that bills on the cutoff day (only where the database user may create events) follows the rule too.
$body = null;
try {
    if (apply_arrears_event($pdo)) {
        $body = (string) $pdo->query("SELECT EVENT_DEFINITION FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() AND EVENT_NAME = 'generate_monthly_arrears_event'")->fetchColumn();
    }
} catch (\Throwable $e) { /* no EVENT privilege here */ }
if ($body !== null && $body !== '') {
    $flat = preg_replace('/\s+/', ' ', $body);
    check(str_contains($flat, "setting_key = 'mod_billing_period_offset'")
        && str_contains($flat, "CASE v_rule WHEN 'current' THEN 0 WHEN 'advance' THEN 1 ELSE -1 END")
        && str_contains($flat, 'DATE_ADD(v_current_date, INTERVAL v_shift MONTH)'),
        '9.8 the daily database event reads the billing rule (prior = last month, current = this month, advance = next month)');
    check(str_contains($body, "ea.type = 'dues'"), '9.9 and only counts dues rows when deciding whether a month is already billed');
} else {
    echo "  - 9.8/9.9 skipped: this database user cannot create events\n";
}
if ($prevScheduler !== null && $prevScheduler !== '') {
    try { $pdo->exec("SET GLOBAL event_scheduler = " . ($prevScheduler === 'ON' ? 'ON' : 'OFF')); } catch (\Throwable $e) { /* nothing to restore */ }
}

// ───────────────────────────── 10. the statement of account says when billing starts
echo "\n── Statement of account for a lot whose first dues month is still ahead\n";
$pdo->exec('DELETE FROM arrears');
$pdo->exec('DELETE FROM properties');
$setting('prorate_first_month', '0');
$on = new \DateTimeImmutable('2026-11-26 12:00:00');   // after the 17th cutoff: the statement covers October
$soa = fn (int $id, \DateTimeImmutable $at) => get_soa_data_for_property($pdo, $id, $at);

$mode('prior');
$lot = $new_lot('2026-11-01');   // the reported case
$d = $soa($lot, $on);
check($d['current_bill_period'] === 'October 2026' && $d['period_covered'] === 'October 1-31, 2026',
    '10.1 the statement period is not shifted: it still covers October (it follows the cutoff day)', $d['period_covered']);
check($d['no_charges_note'] === 'No charges yet. The first dues, for November 2026, are billed in December 2026.'
    && $d['first_dues_label'] === 'November 2026' && $d['first_billing_label'] === 'December 2026',
    '10.2 the month after: "first dues, for November 2026, are billed in December 2026"', (string) $d['no_charges_note']);
check(bccomp((string) $d['current_bill'], '0', 2) === 0 && bccomp((string) $d['total_due'], '0', 2) === 0, '10.3 and the figures are the plain zeros they always were', $d['current_bill'] . ' / ' . $d['total_due']);
$mode('current');
check($soa($lot, $on)['first_billing_label'] === 'November 2026', '10.4 the same month: billed in November');
$mode('advance');
check($soa($lot, $on)['first_billing_label'] === 'October 2026', '10.5 the month before: billed in October');
$mode('prior');

$older = $new_lot('2026-09-10');
$d = $soa($older, $on);
check($d['no_charges_note'] === null && $d['first_dues_label'] === null, '10.6 a lot whose first dues month is before the statement month gets no note');
$same = $new_lot('2026-10-01');
check($soa($same, $on)['no_charges_note'] === null, '10.7 nor a lot whose first dues month IS the statement month');
$none = $new_lot(null);
check($soa($none, $on)['no_charges_note'] === null, '10.8 nor a lot with no acceptance date');

$before = new \DateTimeImmutable('2026-11-10 12:00:00');   // before the cutoff: the statement covers September
$oct = $new_lot('2026-10-05');
$d = $soa($oct, $before);
check($d['current_bill_period'] === 'September 2026' && $d['first_dues_label'] === 'October 2026',
    '10.9 before the cutoff day the statement covers September, so an October lot is "not yet" too', $d['current_bill_period'] . ' / ' . (string) $d['first_dues_label']);

$setting('hoa_billing_start_month', '12');
$setting('hoa_billing_start_year', '2026');
$d = $soa($older, $on);
check($d['first_dues_label'] === 'December 2026' && $d['first_billing_label'] === 'January 2027', '10.10 the HOA\'s own billing start counts: a September lot is not billed before December', (string) $d['no_charges_note']);
$setting('hoa_billing_start_month', '1');
$setting('hoa_billing_start_year', '2020');

// Real dues still flow into the statement exactly as before.
generate_arrears_for_single_property($pdo, $older, '2026-11-26');
$mode('prior');
$d = $soa($older, $on);
check(bccomp((string) $d['current_bill'], '500', 2) === 0 && $d['no_charges_note'] === null, '10.11 an October dues row is the current bill, with no note', $d['current_bill']);

echo "\nResults: $passed / $run passed\n";
if ($failures) {
    echo "FAILED:\n";
    foreach ($failures as $f) { echo "  - $f\n"; }
    exit(1);
}
