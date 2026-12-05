<?php
declare(strict_types=1);

/**
 * tests/test_payment_split_or.php  (HOAPH payments: split choice, OR numbers, bulk delete, cashier name)
 *
 * What the owner decided:
 *   - When one payment covers both the membership fee and dues, the officer chooses which is settled first;
 *     membership first is the default (the server keeps that behaviour when no choice is sent, and refuses a
 *     choice that makes no sense instead of guessing).
 *   - An OR/AR number that belonged to a deleted payment is never SUGGESTED again, but a cashier may still type it.
 *   - Deleting payments in bulk must leave the same trail as deleting each one: deletion log, voided OR number,
 *     membership flag reverted, arrears recalculated, audit entry.
 *   - The payments list carries the cashier's name, so "Processed by" is not a dash.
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
$db   = 'hoaph_pay_split_test_db';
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
// tests/prod_schema.sql predates migrations 025 and 027: bring the tables up to what every live tenant has.
$pdo->exec("ALTER TABLE arrears ADD COLUMN source_arrear_id INT NULL DEFAULT NULL, ADD COLUMN source_fine_id INT NULL DEFAULT NULL, MODIFY status VARCHAR(20) NOT NULL DEFAULT 'unpaid'");
$pdo->exec("CREATE TABLE IF NOT EXISTS voided_or_numbers (
    id INT AUTO_INCREMENT PRIMARY KEY, prefix VARCHAR(20) NOT NULL, or_number VARCHAR(50) NOT NULL,
    voided_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reason VARCHAR(100) NOT NULL DEFAULT 'payment_deleted',
    payment_id INT NULL, voided_by INT NULL, notes TEXT NULL)");

function gsheets_queue_sync(PDO $pdo, int $user_id, string $table, ?int $id = null, string $op = 'insert'): void {}

// The real modules: the same code the live app runs.
require_once __DIR__ . '/../app/php/database.php';
require_once __DIR__ . '/../app/php/modules/helpers.php';
require_once __DIR__ . '/../app/php/modules/billing_catalog.php';
require_once __DIR__ . '/../app/php/modules/calculations.php';
require_once __DIR__ . '/../app/php/modules/invoices.php';
require_once __DIR__ . '/../app/php/modules/arrears.php';
require_once __DIR__ . '/../app/php/modules/payments.php';
require_once __DIR__ . '/../app/php/modules/generic_data.php';

$pdo->exec("INSERT INTO users (id, username, password, first_name, last_name, role) VALUES (1, 'root', 'x', 'Super', 'Admin', 'superadmin'), (2, 'adm', 'x', 'Plain', 'Admin', 'admin')");
$setting = function (string $k, string $v) use ($pdo) {
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$setting('hoa_billing_start_month', '1');
$setting('hoa_billing_start_year', '2020');
$setting('mod_payments_require_reference', '0');
$setting('mod_payments_allow_backdate', '1');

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
// A 100 sqm lot owes 500.00 dues a month and a 1,000.00 membership fee.
$insert_min('products_services', ['code' => 'MONTHLY_DUES', 'category' => 'dues', 'is_recurring' => 1, 'recurrence_interval' => 'monthly',
    'status' => 'active', 'pricing_type' => 'per_sqm', 'unit_amount' => '5.00', 'sort_order' => 1]);
$insert_min('products_services', ['code' => 'MEMBERSHIP_FEE', 'category' => 'fee', 'status' => 'active', 'pricing_type' => 'per_sqm', 'unit_amount' => '10.00', 'sort_order' => 2]);

$lotNo = 0;
/** A lot with $months unpaid dues rows of 500.00 (so it owes 500 x $months in dues and 1,000 membership). */
$new_lot = function (int $months = 2) use ($pdo, &$lotNo): int {
    $lotNo++;
    $pdo->prepare("INSERT INTO properties (block, lot, lot_area, model, status, buyers_acceptance_date) VALUES (7, ?, 100, 'Standard', 'Vacant', '2026-01-01')")->execute([$lotNo]);
    $id = (int) $pdo->lastInsertId();
    for ($m = 1; $m <= $months; $m++) {
        $pdo->prepare("INSERT INTO arrears (property_id, month, year, amount, status, type) VALUES (?, ?, 2026, 500.00, 'unpaid', 'dues')")->execute([$id, $m]);
    }
    return $id;
};
$pay = function (array $f) use ($pdo): array {
    http_response_code(200);
    $r = handle_process_payment($pdo, $f + ['payment_date' => date('Y-m-d'), 'payment_method' => 'Cash'], 1, 'superadmin', true);
    $r['_http'] = http_response_code();
    return $r;
};
$rows = function (int $prop) use ($pdo): array {
    return $pdo->query("SELECT payment_type, amount, or_number FROM payments WHERE property_id = $prop ORDER BY id")->fetchAll();
};
$amt = function (array $rows, string $type): string {
    $t = '0.00';
    foreach ($rows as $r) { if ($r['payment_type'] === $type) { $t = bcadd($t, (string) $r['amount'], 2); } }
    return $t;
};
$count = fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$memFlag = fn (int $prop): int => (int) $pdo->query("SELECT membership_fee_paid FROM properties WHERE id = $prop")->fetchColumn();
$unpaid = fn (int $prop): int => $count("SELECT COUNT(*) FROM arrears WHERE property_id = $prop AND type = 'dues' AND status = 'unpaid'");
$del = function (int $id) use ($pdo): array {
    http_response_code(200);
    return handle_delete_payment($pdo, ['id' => $id], 1, 'superadmin', true);
};
$next = fn (string $t = 'OR'): int => get_next_receipt_number($pdo, $t);

// ───────────────────────────── 1. OR numbers are never suggested twice
echo "\n── A deleted OR/AR number is not suggested again\n";
$lot = $new_lot(1);
check($next('OR') === 1 && $next('AR') === 1, '1.1 an empty book suggests 1 for both OR and AR');
$pdo->exec("INSERT INTO payments (property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id) VALUES ($lot, 'monthly_dues', 500, '5', 'OR', CURDATE(), 1)");
$or5 = (int) $pdo->lastInsertId();
check($next('OR') === 6, '1.2 the suggestion is one past the highest number in use');
$pdo->exec("INSERT INTO payments (property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id) VALUES ($lot, 'monthly_dues', 500, '6', 'OR', CURDATE(), 1)");
$or6 = (int) $pdo->lastInsertId();
check($next('OR') === 7, '1.3 6 is now in use, so 7 is next');
$r = $del($or6);
check($r['status'] === 'success' && $next('OR') === 7, '1.4 deleting OR 6 does NOT bring 6 back as the suggestion (it stays 7)', (string) $next('OR'));
$r = $del($or5);
check($next('OR') === 7, '1.5 deleting OR 5 as well changes nothing: 7');
check($next('AR') === 1, '1.6 an OR deletion does not move the AR sequence');

$pdo->exec("INSERT INTO payments (property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id) VALUES ($lot, 'construction_bond_interior', 10000, '40', 'AR', CURDATE(), 1)");
$ar40 = (int) $pdo->lastInsertId();
check($next('AR') === 41 && $next('OR') === 7, '1.7 an AR payment moves only the AR sequence');
$del($ar40);
check($next('AR') === 41, '1.8 deleting AR 40 does not bring 40 back; the OR sequence is untouched (still 7)', $next('AR') . '/' . $next('OR'));
check($next('OR') === 7, '1.8b OR sequence untouched by the AR deletion');

$pdo->exec("INSERT INTO payment_deletions_log (payment_id, property_id, or_number, payment_type, amount, payment_date, deleted_by_user_id) VALUES (900, $lot, '9000', 'monthly_dues', 500, DATE_SUB(CURDATE(), INTERVAL 1 YEAR), 1)");
check($next('OR') === 7, '1.9 a number deleted in an earlier YEAR does not push this year\'s suggestion');
$pdo->exec("INSERT INTO payment_deletions_log (payment_id, property_id, or_number, payment_type, amount, payment_date, deleted_by_user_id) VALUES (901, $lot, 'OR-2026-00123', 'monthly_dues', 500, CURDATE(), 1)");
check($next('OR') === 7, '1.10 a non-numeric deleted number is ignored rather than breaking the arithmetic');

$pdo->exec('RENAME TABLE payment_deletions_log TO payment_deletions_log_off');
$threw = false;
try { $n = $next('OR'); } catch (\Throwable $e) { $threw = true; $n = -1; }
$pdo->exec('RENAME TABLE payment_deletions_log_off TO payment_deletions_log');
check(!$threw && $n === 1, '1.11 a tenant without the deletion log still gets a suggestion (falls back to payments only)', "n=$n");

// Typing a number that was deleted is still allowed: the owner wants a suggestion rule, not a lock.
$lot2 = $new_lot(1);
$r = $pay(['property_id' => $lot2, 'payment_amount' => 500, 'or_number' => '6', 'pay_dues' => true]);
check($r['status'] === 'success' && $count("SELECT COUNT(*) FROM payments WHERE property_id = $lot2 AND or_number = '6'") === 1, '1.12 a cashier can still type a deleted number by hand (OR 6)', json_encode($r));

// ───────────────────────────── 2. bulk delete behaves like single delete
echo "\n── Bulk delete of payments\n";
$lot3 = $new_lot(2);
$r = $pay(['property_id' => $lot3, 'payment_amount' => 1500, 'or_number' => '101', 'pay_dues' => true, 'pay_membership' => true]);
check($r['status'] === 'success' && $memFlag($lot3) === 1, '2.0 setup: membership paid in full and 500 toward dues', json_encode($r));
$ids = array_map('intval', $pdo->query("SELECT id FROM payments WHERE property_id = $lot3 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
check(count($ids) === 2, '2.0b two payment rows exist (membership + dues)', (string) count($ids));
$logBefore = $count('SELECT COUNT(*) FROM payment_deletions_log');
$voidBefore = $count('SELECT COUNT(*) FROM voided_or_numbers');
$r = handle_bulk_delete($pdo, ['type' => 'payments', 'ids' => array_merge($ids, [0, 'abc', 99999999])], 1, 'superadmin', true);
check($r['status'] === 'success' && str_contains($r['message'], 'deleted 2 items'), '2.1 bulk delete removes the two real payments and skips ids that are not payments', json_encode($r));
check($count("SELECT COUNT(*) FROM payments WHERE property_id = $lot3") === 0, '2.2 the payment rows are gone');
check($count('SELECT COUNT(*) FROM payment_deletions_log') === $logBefore + 2, '2.3 each payment is written to the deletion log');
check($count('SELECT COUNT(*) FROM voided_or_numbers') === $voidBefore + 2, '2.4 each OR number is recorded as voided (no unexplained gaps)');
check($memFlag($lot3) === 0, '2.5 the membership-paid flag is reverted');
check($unpaid($lot3) === 2, '2.6 arrears are recalculated: both dues months are unpaid again', (string) $unpaid($lot3));
check($count("SELECT COUNT(*) FROM audit_log WHERE action = 'PAYMENT_DELETE'") >= 2 && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'BULK_DELETE'") === 1, '2.7 one audit entry per payment plus one for the bulk action');
check($next('OR') >= 102, '2.8 the bulk-deleted OR 101 is not suggested again', (string) $next('OR'));

$r = handle_bulk_delete($pdo, ['type' => 'payments', 'ids' => [99999998]], 1, 'superadmin', true);
check($r['status'] === 'success' && str_contains($r['message'], 'deleted 0 items'), '2.9 ids that match nothing delete nothing and say so', json_encode($r));
$r = handle_bulk_delete($pdo, ['type' => 'payments', 'ids' => [1]], 2, 'admin', false);
check($r['status'] === 'error' && $count('SELECT COUNT(*) FROM payments') > 0, '2.10 an admin without the grant is still refused');
$expense = $insert_min('expenses', ['status' => 'approved']);
$r = handle_bulk_delete($pdo, ['type' => 'expenses', 'ids' => [$expense]], 1, 'superadmin', true);
check($r['status'] === 'success' && $count("SELECT COUNT(*) FROM expenses WHERE id = $expense") === 0, '2.11 other record types still bulk delete the old way');

// ───────────────────────────── 3. the payments list names the cashier
echo "\n── Payments list: Processed by\n";
$lot4 = $new_lot(1);
$pdo->exec("INSERT INTO payments (property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id, processed_by_user_id) VALUES ($lot4, 'monthly_dues', 500, '301', 'OR', CURDATE(), 1, 1)");
$pdo->exec("INSERT INTO payments (property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id, processed_by_user_id) VALUES ($lot4, 'monthly_dues', 500, '302', 'OR', CURDATE(), 1, NULL)");
$_GET = ['type' => 'payments'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
$by = [];
foreach ($r['data'] as $p) { $by[$p['or_number']] = $p; }
check(($by['301']['cashier_first_name'] ?? null) === 'Super' && ($by['301']['cashier_last_name'] ?? null) === 'Admin', '3.1 a payment carries the name of the user who processed it', json_encode($by['301'] ?? null));
check(isset($by['302']) && $by['302']['cashier_first_name'] === null, '3.2 a payment with no processor still lists (the name is just empty)');
check(isset($by['301']['owner_first_name']) || array_key_exists('owner_first_name', $by['301'] ?? []), '3.3 the owner columns are still there');
$_GET = [];

// ───────────────────────────── 4. the officer's split
echo "\n── Membership fee vs dues in one payment\n";
$lot5 = $new_lot(2);
$r = $pay(['property_id' => $lot5, 'payment_amount' => 1200, 'or_number' => '401', 'pay_dues' => true, 'pay_membership' => true]);
$x = $rows($lot5);
check($r['status'] === 'success' && $amt($x, 'membership_fee') === '1000.00' && $amt($x, 'monthly_dues') === '200.00', '4.1 no choice sent: membership is settled first (1,000), the rest goes to dues (200)', json_encode($x));

$lot6 = $new_lot(2);
$r = $pay(['property_id' => $lot6, 'payment_amount' => 600, 'or_number' => '402', 'pay_dues' => true, 'pay_membership' => true, 'allocation' => ['membership' => 0]]);
$x = $rows($lot6);
check($r['status'] === 'success' && $amt($x, 'membership_fee') === '0.00' && $amt($x, 'monthly_dues') === '600.00', '4.2 dues first: choosing 0 for membership puts the whole 600 on dues and writes no membership row', json_encode($x));
check($memFlag($lot6) === 0 && count($x) === 1 && $x[0]['or_number'] === '402', '4.2b membership is not marked paid; the OR number is on the dues receipt');
check($count("SELECT COUNT(*) FROM arrears WHERE property_id = $lot6 AND status = 'paid'") === 1, '4.2c 600 settles exactly one 500 month and part of the next');

$lot7 = $new_lot(2);
$r = $pay(['property_id' => $lot7, 'payment_amount' => 800, 'or_number' => '403', 'pay_dues' => true, 'pay_membership' => true, 'allocation' => ['membership' => 300]]);
$x = $rows($lot7);
check($r['status'] === 'success' && $amt($x, 'membership_fee') === '300.00' && $amt($x, 'monthly_dues') === '500.00', '4.3 a chosen 300 goes to membership and the other 500 to dues', json_encode($x));
check($memFlag($lot7) === 0, '4.3b a partial membership payment does not mark membership as paid');
$mf = get_membership_fee_details($pdo, ['id' => $lot7, 'lot_area' => 100]);
check(bccomp((string) $mf['balance'], '700.00', 2) === 0, '4.3c 700 of the membership fee is still owed', json_encode($mf));

$lot8 = $new_lot(2);
$r = $pay(['property_id' => $lot8, 'payment_amount' => 1500, 'or_number' => '404', 'pay_dues' => true, 'pay_membership' => true, 'allocation' => ['membership' => 1000]]);
$x = $rows($lot8);
check($r['status'] === 'success' && $amt($x, 'membership_fee') === '1000.00' && $amt($x, 'monthly_dues') === '500.00' && $memFlag($lot8) === 1, '4.4 choosing the full fee settles it and the rest goes to dues', json_encode($x));

// refusals change nothing
$lot9 = $new_lot(2);
$before = $count('SELECT COUNT(*) FROM payments');
foreach ([[-5, 'a negative share'], [1500, 'more than the membership fee due'], ['abc', 'a non-number'], [900, 'more than the amount paid']] as [$bad, $why]) {
    $amount = $why === 'more than the amount paid' ? 800 : 2000;
    $r = $pay(['property_id' => $lot9, 'payment_amount' => $amount, 'or_number' => '405', 'pay_dues' => true, 'pay_membership' => true, 'allocation' => ['membership' => $bad]]);
    check($r['status'] === 'error' && $r['_http'] === 422, "4.5 $why is refused with a 422", json_encode($r));
}
check($count('SELECT COUNT(*) FROM payments') === $before && $unpaid($lot9) === 2 && $memFlag($lot9) === 0, '4.5b the refusals wrote nothing (no payment, nothing marked paid)');
check(!$pdo->inTransaction(), '4.5c and left no transaction open');
$r = $pay(['property_id' => $lot9, 'payment_amount' => 1000, 'or_number' => '405', 'pay_dues' => true, 'pay_membership' => true]);
check($r['status'] === 'success', '4.5d the same OR number works on the next, valid attempt (it was not consumed)', json_encode($r));

// the choice only means something when dues are paid in the same transaction
$lot10 = $new_lot(1);
$r = $pay(['property_id' => $lot10, 'payment_amount' => 1000, 'or_number' => '406', 'pay_membership' => true, 'allocation' => ['membership' => 10]]);
$x = $rows($lot10);
check($r['status'] === 'success' && $amt($x, 'membership_fee') === '1000.00' && $memFlag($lot10) === 1, '4.6 a choice sent without paying dues is ignored: membership alone is still paid in full', json_encode($x));

echo "\n══════════════════════════════════════════\n";
echo "Results: $passed/$run passed\n";
if ($failures) {
    echo "Failures:\n";
    foreach ($failures as $f) { echo "  ✗ $f\n"; }
    exit(1);
}
exit(0);
