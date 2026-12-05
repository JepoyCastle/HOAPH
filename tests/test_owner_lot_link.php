<?php
declare(strict_types=1);

/**
 * tests/test_owner_lot_link.php  (HOAPH owners: lot picker + acceptance date on Add Owner)
 *
 * What the owner decided: "Add Owner" can also pick the lot and the buyer's acceptance date.
 *   - No lot picked: exactly what it always did.
 *   - Lot picked: the owner and the link are ONE transaction. If the lot is taken, gone, or consolidated, no owner is
 *     created at all (no orphan owner left behind).
 *   - The acceptance date needs a lot, and must be a real date.
 *   - Only someone who may edit properties can assign a lot; the owner is not created if they may not.
 *   - Dues for the acceptance date are generated after the commit (same helper as saving a lot); if that fails the
 *     link stands and the officer is told to check the dues.
 *   - An existing owner cannot be given a lot through this door.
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
$db   = 'hoaph_owner_link_test_db';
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
// tests/prod_schema.sql predates migration 027: bring arrears up to what every live tenant has (late fees and
// fine-arrears read source_arrear_id; the status column was widened from an ENUM).
$pdo->exec("ALTER TABLE arrears ADD COLUMN source_arrear_id INT NULL DEFAULT NULL, ADD COLUMN source_fine_id INT NULL DEFAULT NULL, MODIFY status VARCHAR(20) NOT NULL DEFAULT 'unpaid'");

function gsheets_queue_sync(PDO $pdo, int $user_id, string $table, ?int $id = null, string $op = 'insert'): void {}

// The real modules: the same helpers the live app uses to log, price and generate dues.
require_once __DIR__ . '/../app/php/database.php';
require_once __DIR__ . '/../app/php/modules/billing_catalog.php';
require_once __DIR__ . '/../app/php/modules/calculations.php';
require_once __DIR__ . '/../app/php/modules/arrears.php';
require_once __DIR__ . '/../app/php/modules/owners.php';

$pdo->exec("INSERT INTO users (id, username, password, first_name, last_name, role) VALUES (1, 'root', 'x', 'Super', 'Admin', 'superadmin'), (2, 'adm', 'x', 'Plain', 'Admin', 'admin')");
$setting = function (string $k, string $v) use ($pdo) {
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$setting('mod_billing_period_offset', 'current');
$setting('hoa_billing_start_month', '1');
$setting('hoa_billing_start_year', '2020');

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
    'status' => 'active', 'pricing_type' => 'per_sqm', 'unit_amount' => '5.00', 'sort_order' => 1]);

$new_lot = function (int $block, int $lot, array $extra = []) use ($pdo): int {
    $f = ['block' => $block, 'lot' => $lot, 'lot_area' => 100, 'model' => 'Standard', 'status' => 'Vacant'] + $extra;
    $pdo->prepare('INSERT INTO properties (' . implode(',', array_keys($f)) . ') VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
    return (int) $pdo->lastInsertId();
};
$owners = fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM owners')->fetchColumn();
$prop   = fn (int $id): array => $pdo->query("SELECT * FROM properties WHERE id = $id")->fetch();
$arrearsCount = fn (int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM arrears WHERE property_id = $id AND type = 'dues'")->fetchColumn();   // late-fee penalties are a separate type
$save = function (array $d, string $role = 'superadmin') use ($pdo): array {
    http_response_code(200);
    $d += ['first_name' => 'ana', 'last_name' => 'cruz'];
    $r = handle_save_owner($pdo, $d, $role === 'superadmin' ? 1 : 2, $role, true);
    $r['_http'] = http_response_code();
    return $r;
};
$base = ['email' => 'ana@example.test', 'phone' => '09170000000'];   // names default to ana cruz inside $save (array union: explicit keys win)
$thisMonth = date('Y-m-01');
$twoBack   = date('Y-m-01', strtotime('-2 months'));

// ───────────────────────────── 1. no lot: unchanged
echo "\n── Without a lot\n";
$lot0 = $new_lot(1, 1);
$r = $save($base);
check($r['status'] === 'success' && $r['message'] === 'Owner saved.' && $owners() === 1, '1.1 an owner with no lot is saved exactly as before');
check($pdo->query('SELECT first_name, last_name FROM owners')->fetch() === ['first_name' => 'ANA', 'last_name' => 'CRUZ'], '1.2 names are stored in capitals (the owner chose to keep that everywhere)');
check($prop($lot0)['owner_id'] === null && !array_key_exists('property_id', $r), '1.3 no lot was touched');
$ownerA = (int) $r['id'];

// ───────────────────────────── 2. permission, before any lot exists to be taken
echo "\n── Permission to assign a lot\n";
$lot1 = $new_lot(5, 8, ['status' => 'Vacant']);
$before = $owners();
$r = $save($base + ['property_id' => $lot1], 'admin');
check($r['status'] === 'error' && $r['_http'] === 403 && $owners() === $before && $prop($lot1)['owner_id'] === null, '2.1 without properties_edit (helper unavailable: fail closed) nothing is created');
check(str_contains($r['message'], 'permission'), '2.1b the 403 text contains "permission" (the app client signs a user out on any other 403)', $r['message']);
$GLOBALS['__perm'] = false;
if (!function_exists('hasPermissionWithRoleFallback')) {   // declared now (not at compile time), like api.php does after its auth gate
    function hasPermissionWithRoleFallback(string|array $key, ?array $perms, string $role): bool { return (bool) $GLOBALS['__perm']; }
}
$r = $save($base + ['property_id' => $lot1], 'admin');
check($r['_http'] === 403 && $owners() === $before, '2.2 an admin who lacks properties_edit is refused and no owner is created');
$r = $save($base, 'admin');
check($r['status'] === 'success', '2.3 the same admin can still add an owner WITHOUT a lot');
$GLOBALS['__perm'] = true;

// ───────────────────────────── 3. the happy path
echo "\n── Owner + lot + acceptance date\n";
$before = $owners();
$r = $save($base + ['first_name' => 'ben', 'last_name' => 'reyes', 'property_id' => $lot1, 'buyers_acceptance_date' => $twoBack]);
check($r['status'] === 'success' && $r['_http'] === 200 && $owners() === $before + 1, '3.1 the owner is created');
$p = $prop($lot1);
check((int) $p['owner_id'] === (int) $r['id'] && $p['buyers_acceptance_date'] === $twoBack, '3.2 the lot now has that owner and that acceptance date');
check($p['status'] === 'Vacant', '3.3 the lot\'s status is left alone (owning a lot is not the same as living on it)');
check($r['property_id'] === $lot1 && str_contains($r['message'], 'Block 5 Lot 8'), '3.4 the message names the lot', $r['message']);
check($arrearsCount($lot1) === 3 && $r['arrears_generated'] === 3 && str_contains($r['message'], '3 month(s) of dues'), '3.5 dues are generated for the acceptance month up to the current billing period (3 months here)', json_encode([$arrearsCount($lot1), $r['message']]));
$ev = $pdo->query("SELECT event_type, reference_id FROM property_events WHERE property_id = $lot1")->fetchAll();
check(count($ev) === 1 && $ev[0]['event_type'] === 'OWNER_CHANGE' && (int) $ev[0]['reference_id'] === (int) $r['id'], '3.6 the lot\'s history records the assignment');
$au = $pdo->query("SELECT details FROM audit_log WHERE action = 'OWNER_SAVE' ORDER BY id DESC LIMIT 1")->fetchColumn();
check(str_contains((string) $au, 'BEN REYES') && str_contains((string) $au, 'Block 5 Lot 8'), '3.7 the audit trail says who was saved and which lot', (string) $au);

// a lot with an acceptance date already on file, none typed
$lot2 = $new_lot(5, 9, ['buyers_acceptance_date' => $thisMonth]);
$r = $save($base + ['first_name' => 'cara', 'last_name' => 'diaz', 'property_id' => $lot2]);
check($r['status'] === 'success' && $prop($lot2)['buyers_acceptance_date'] === $thisMonth && $arrearsCount($lot2) === 1, '3.8 a lot that already had an acceptance date keeps it and still gets its dues');

// a lot, no date at all
$lot3 = $new_lot(5, 10);
$r = $save($base + ['first_name' => 'dan', 'last_name' => 'eve', 'property_id' => $lot3]);
check($r['status'] === 'success' && $prop($lot3)['buyers_acceptance_date'] === null && $arrearsCount($lot3) === 0 && $r['arrears_generated'] === 0, '3.9 a lot with no acceptance date at all gets the owner and no dues');
check(!str_contains($r['message'], 'month(s)'), '3.10 and the message does not claim dues');

// ───────────────────────────── 4. refusals leave nothing behind
echo "\n── Refusals create nothing\n";
$before = $owners();
$r = $save($base + ['first_name' => 'late', 'last_name' => 'comer', 'property_id' => $lot1]);
check($r['status'] === 'error' && $r['_http'] === 409 && $owners() === $before, '4.1 a lot that already has an owner is refused (409) and no owner is created');
check(str_contains($r['message'], 'Block 5 Lot 8') && str_contains($r['message'], 'already has an owner'), '4.2 the message says so', $r['message']);
check((int) $prop($lot1)['owner_id'] !== 0 && $arrearsCount($lot1) === 3, '4.3 the existing owner and dues are untouched');

$r = $save($base + ['property_id' => 999999]);
check($r['_http'] === 404 && $owners() === $before, '4.4 a lot that does not exist is a 404 and no owner is created');

$primary = $new_lot(6, 1);
$swallowed = $new_lot(6, 2, ['consolidated_with_id' => $primary]);
$r = $save($base + ['property_id' => $swallowed]);
check($r['_http'] === 409 && $owners() === $before && $prop($swallowed)['owner_id'] === null, '4.5 a lot consolidated into another is refused and no owner is created');

$lot4 = $new_lot(7, 1);
$r = $save($base + ['property_id' => $lot4, 'buyers_acceptance_date' => '2026-02-30']);
check($r['_http'] === 400 && $owners() === $before && $prop($lot4)['owner_id'] === null, '4.6 an impossible date is a 400 and nothing is created');
$r = $save($base + ['buyers_acceptance_date' => $thisMonth]);
check($r['_http'] === 400 && $owners() === $before && str_contains($r['message'], 'Choose a lot'), '4.7 a date with no lot is a 400 and nothing is created', $r['message']);
$r = $save($base + ['id' => $ownerA, 'property_id' => $lot4]);
check($r['_http'] === 400 && $prop($lot4)['owner_id'] === null, '4.8 an existing owner cannot be given a lot through Add Owner');
$r = $save(['first_name' => '', 'last_name' => '', 'property_id' => $lot4]);
check($r['_http'] === 400 && $owners() === $before, '4.9 a missing name is still a 400, lot or no lot');

// ───────────────────────────── 5. dues trouble never undoes the link
echo "\n── Dues generation fails\n";
$pdo->exec("UPDATE products_services SET status = 'inactive' WHERE code = 'MONTHLY_DUES'");
$lot5 = $new_lot(7, 2);
$before = $owners();
$r = $save($base + ['first_name' => 'fay', 'last_name' => 'gil', 'property_id' => $lot5, 'buyers_acceptance_date' => $thisMonth]);
check($r['status'] === 'success' && $owners() === $before + 1 && (int) $prop($lot5)['owner_id'] === (int) $r['id'], '5.1 the owner and link stand even when dues cannot be generated');
check(str_contains($r['message'], 'Dues could not be generated') && $arrearsCount($lot5) === 0, '5.2 and the officer is told to check the dues', $r['message']);
$pdo->exec("UPDATE products_services SET status = 'active' WHERE code = 'MONTHLY_DUES'");

// ───────────────────────────── 6. all or nothing, for real
echo "\n── Atomic\n";
$lot6 = $new_lot(7, 3);
$pdo->exec('CREATE TRIGGER zz_fail_owner_event BEFORE INSERT ON property_events FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'boom\'');
$before = $owners();
$r = $save($base + ['first_name' => 'hal', 'last_name' => 'ito', 'property_id' => $lot6]);
check($r['status'] === 'error' && $r['_http'] === 500, '6.1 a failure part-way through is reported as an error');
check($owners() === $before && $prop($lot6)['owner_id'] === null, '6.2 and neither the owner nor the link was saved');
$pdo->exec('DROP TRIGGER zz_fail_owner_event');
$r = $save($base + ['first_name' => 'hal', 'last_name' => 'ito', 'property_id' => $lot6]);
check($r['status'] === 'success', '6.3 and the same save works once the fault is gone');

echo "\nResults: $passed / $run passed\n";
if ($failures) { echo "\nFailures:\n - " . implode("\n - ", $failures) . "\n"; exit(1); }
