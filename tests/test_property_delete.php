<?php
declare(strict_types=1);

/**
 * tests/test_property_delete.php  (HOAPH properties: guarded delete)
 *
 * What the owner decided: a property can be deleted by a SUPERADMIN only, and only when nothing is attached to it.
 *   - Admins (even with a custom grant) are refused; the handler enforces it, not just the permission map.
 *   - Anything attached refuses the delete and says what: an owner, a previous owner, a consolidation either way,
 *     and ANY row in ANY table that has a property_id column (found from the schema, so a table added next year
 *     is protected without anyone remembering to list it).
 *   - Only the lot's own bookkeeping goes with it: its history entries, activity feed and sample-data registry row.
 *   - A refused delete changes nothing at all.
 *   - Bulk delete still refuses properties; the permission exists only in the superadmin template.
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
$db   = 'hoaph_prop_delete_test_db';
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
// The sample-data registry is created by the sample-data loader on a real tenant; build the same shape here.
$pdo->exec("CREATE TABLE IF NOT EXISTS sample_data_rows (id INT AUTO_INCREMENT PRIMARY KEY, table_name VARCHAR(64) NOT NULL, row_id INT NOT NULL, KEY (table_name, row_id))");

function log_action(PDO $pdo, int $user_id, string $action, string $details): void {
    $pdo->prepare('INSERT INTO audit_log (user_id, action, details, created_at) VALUES (?, ?, ?, NOW())')->execute([$user_id, $action, $details]);
}
function gsheets_queue_sync(PDO $pdo, int $user_id, string $table, ?int $id, string $op = 'insert'): void {}

require_once __DIR__ . '/../app/php/modules/helpers.php';
require_once __DIR__ . '/../app/php/modules/properties.php';
require_once __DIR__ . '/../app/php/modules/generic_data.php';

$pdo->exec("INSERT INTO users (id, username, password, first_name, last_name, role) VALUES (1, 'root', 'x', 'Super', 'Admin', 'superadmin'), (2, 'adm', 'x', 'Plain', 'Admin', 'admin')");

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
        elseif (in_array($t, ['date'], true)) { $vals[] = '2026-01-01'; }
        elseif (in_array($t, ['datetime', 'timestamp'], true)) { $vals[] = '2026-01-01 00:00:00'; }
        elseif ($t === 'time') { $vals[] = '00:00:00'; }
        elseif ($t === 'json') { $vals[] = '{}'; }
        else { $vals[] = 'x'; }
    }
    $sql = "INSERT INTO `$table` (" . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ')';
    $pdo->prepare($sql)->execute($vals);
    return (int) $pdo->lastInsertId();
};

$new_lot = function (int $block, int $lot, array $extra = []) use ($pdo): int {
    $f = ['block' => $block, 'lot' => $lot, 'lot_area' => 100, 'model' => 'Standard', 'status' => 'Vacant'] + $extra;
    $pdo->prepare('INSERT INTO properties (' . implode(',', array_keys($f)) . ') VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO property_events (property_id, event_date, event_type, description, user_id) VALUES (?, NOW(), 'PROPERTY_CREATED', 'created', 1)")->execute([$id]);
    return $id;
};
$exists  = fn (int $id): bool => (bool) $pdo->query("SELECT 1 FROM properties WHERE id = $id")->fetchColumn();
$events  = fn (int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM property_events WHERE property_id = $id")->fetchColumn();
$del = function (int $id, string $role = 'superadmin', bool $granted = true) use ($pdo): array {
    http_response_code(200);
    $r = handle_delete_property($pdo, ['id' => $id], $role === 'superadmin' ? 1 : 2, $role, $granted);
    $r['_http'] = http_response_code();
    return $r;
};
$audit = fn (string $action): array => $pdo->query("SELECT details FROM audit_log WHERE action = '$action' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);

// ───────────────────────────── 1. who may
echo "\n── Only a superadmin\n";
$a = $new_lot(5, 9);
$r = $del($a, 'admin', true);
check($r['status'] === 'error' && $r['_http'] === 403 && $exists($a) && $events($a) === 1, '1.1 an admin is refused (403) even when the permission map let the request through; nothing changes');
check(str_contains($r['message'], 'permission'), '1.1b the 403 text contains "permission": the app client signs a user out on any other 403', $r['message']);
$r = $del($a, 'admin', false);
check($r['_http'] === 403 && $exists($a), '1.2 and without the grant too');
$r = $del($a, 'treasurer', true);
check($r['_http'] === 403 && $exists($a), '1.3 so is any other role');
$r = $del(0);
check($r['status'] === 'error' && $r['_http'] === 400, '1.4 a missing id is a 400');
$r = $del(999999);
check($r['status'] === 'error' && $r['_http'] === 404, '1.5 an unknown property is a 404');

// ───────────────────────────── 2. the happy path
echo "\n── An empty lot\n";
$other = $new_lot(5, 10);
$pdo->prepare("INSERT INTO property_activities (property_id, activity_type, description) VALUES (?, 'status_change', 'x')")->execute([$a]);
$pdo->prepare("INSERT INTO property_activities (property_id, activity_type, description) VALUES (?, 'status_change', 'x')")->execute([$other]);
$pdo->prepare("INSERT INTO sample_data_rows (table_name, row_id) VALUES ('properties', ?), ('properties', ?)")->execute([$a, $other]);
$r = $del($a);
check($r['status'] === 'success' && $r['_http'] === 200 && !$exists($a), '2.1 a superadmin deletes a lot with nothing attached');
check(str_contains($r['message'], 'Block 5') && str_contains($r['message'], 'Lot 9'), '2.2 the message names the lot', $r['message']);
check($events($a) === 0 && (int) $pdo->query("SELECT COUNT(*) FROM property_activities WHERE property_id = $a")->fetchColumn() === 0, '2.3 its own history entries and activity feed go with it');
check((int) $pdo->query("SELECT COUNT(*) FROM sample_data_rows WHERE table_name='properties' AND row_id=$a")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM sample_data_rows WHERE table_name='properties' AND row_id=$other")->fetchColumn() === 1, '2.4 its sample-data registry row goes, another lot\'s stays');
check($exists($other) && $events($other) === 1 && (int) $pdo->query("SELECT COUNT(*) FROM property_activities WHERE property_id = $other")->fetchColumn() === 1, '2.5 a neighbouring lot is untouched');
$au = $audit('PROPERTY_DELETE');
check(count($au) === 1 && str_contains($au[0], 'Block 5') && str_contains($au[0], 'Lot 9') && str_contains($au[0], (string) $a), '2.6 one audit entry records what was deleted', json_encode($au));
$r = $del($a);
check($r['_http'] === 404 && count($audit('PROPERTY_DELETE')) === 1, '2.7 deleting it again is a 404 and writes no second audit entry');

// ───────────────────────────── 3. things attached
echo "\n── Refused while anything is attached\n";
$attached = function (string $label, callable $arrange, string $mustMention) use ($new_lot, $del, $exists, $events, $pdo) {
    $id = $new_lot(7, random_int(100, 999999));
    $pdo->prepare("INSERT INTO property_activities (property_id, activity_type, description) VALUES (?, 'status_change', 'x')")->execute([$id]);
    $arrange($id);
    $r = $del($id);
    $acts = (int) $pdo->query("SELECT COUNT(*) FROM property_activities WHERE property_id = $id")->fetchColumn();
    check($r['status'] === 'error' && $r['_http'] === 409 && $exists($id), "3 $label: refused (409)", json_encode($r));
    check(stripos($r['message'], $mustMention) !== false, "3 $label: says what is attached", $r['message']);
    check($events($id) === 1 && $acts === 1, "3 $label: nothing was deleted, not even its history");
    return $id;
};
$ownerId = $insert_min('owners', ['first_name' => 'Ana', 'last_name' => 'Cruz']);
$attached('an owner is assigned', fn ($id) => $pdo->exec("UPDATE properties SET owner_id = $ownerId WHERE id = $id"), 'owner');
$attached('a previous owner is on record', fn ($id) => $pdo->exec("UPDATE properties SET previous_owner_id = $ownerId WHERE id = $id"), 'previous owner');
$target = $new_lot(8, 1);
$attached('it was consolidated into another lot', fn ($id) => $pdo->exec("UPDATE properties SET consolidated_with_id = $target WHERE id = $id"), 'consolidat');
$swallowed = $new_lot(8, 2);
$into = $attached('another lot was consolidated into it', fn ($id) => $pdo->exec("UPDATE properties SET consolidated_with_id = $id WHERE id = $swallowed"), 'consolidat');
$pdo->exec("UPDATE properties SET consolidated_with_id = NULL WHERE id = $swallowed");
check($del($into)['status'] === 'success', '3.0 once nothing points at it any more it can go');

foreach (['payments', 'arrears', 'invoices', 'fines', 'violations', 'tenants', 'homeowner_accounts', 'payment_deletions_log',
          'delinquency_snapshots', 'arrears_deleted_backup', 'gate_visitors', 'bookings', 'concerns', 'car_stickers',
          'property_transfers', 'refunds', 'payment_proofs', 'payment_terms', 'maintenance_requests', 'construction_permits',
          'collection_logs', 'communications'] as $tbl) {
    $attached("a row in $tbl", fn ($id) => $insert_min($tbl, ['property_id' => $id]), str_replace('_', ' ', $tbl));
}

// A table nobody has listed anywhere: still protected, because the check reads the schema.
$pdo->exec("CREATE TABLE zz_future_feature (id INT AUTO_INCREMENT PRIMARY KEY, property_id INT NOT NULL, note VARCHAR(20) NULL)");
$attached('a row in a table created after this feature was written', fn ($id) => $pdo->exec("INSERT INTO zz_future_feature (property_id) VALUES ($id)"), 'zz future feature');

$many = $new_lot(9, 1);
$pdo->exec("INSERT INTO zz_future_feature (property_id) VALUES ($many), ($many), ($many)");
$r = $del($many);
check($r['_http'] === 409 && preg_match('/3\s+zz future feature/i', $r['message']) === 1, '3.x the message carries the count', $r['message']);
check(isset($r['attached']) && ($r['attached']['zz_future_feature'] ?? null) === 3, '3.y and the response lists what is attached, for the screen', json_encode($r['attached'] ?? null));
$pdo->exec("DELETE FROM zz_future_feature WHERE property_id = $many");
check($del($many)['status'] === 'success', '3.z remove what was attached and the delete goes through');

// Empty tables and unrelated rows never block.
$clean = $new_lot(9, 2);
$otherLot = $new_lot(9, 3);
$pdo->exec("INSERT INTO zz_future_feature (property_id) VALUES ($otherLot)");
check($del($clean)['status'] === 'success', '3.q rows that belong to ANOTHER lot do not block this one');

// ───────────────────────────── 4. cannot go through the back door
echo "\n── Other doors\n";
$b = $new_lot(9, 4);
$r = handle_bulk_delete($pdo, ['ids' => [$b], 'type' => 'properties'], 1, 'superadmin', true);
check($r['status'] === 'error' && $exists($b), '4.1 bulk delete still refuses properties');

$api = (string) file_get_contents(__DIR__ . '/../app/php/api.php');
check(preg_match("/'delete_property'\s*=>\s*'properties_delete'/", $api) === 1, '4.2 the action is in the permission map as properties_delete');
check(preg_match("/'delete_property'\s*=>\s*\['properties\.php',\s*'handle_delete_property'\]/", $api) === 1, '4.3 and is routed to the handler');
preg_match("/'superadmin'\s*=>\s*\[(.*?)\n\s*\],\s*'admin'/s", $api, $sa);
preg_match("/'admin'\s*=>\s*\[(.*?)\n\s*\],/s", $api, $ad);
check(isset($sa[1]) && str_contains($sa[1], "'properties_delete'"), '4.4 only the superadmin template has the permission (server)');
check(isset($ad[1]) && !str_contains($ad[1], "'properties_delete'"), '4.5 the admin template does not (server)');
$appjs = (string) file_get_contents(__DIR__ . '/../app/js/app.js');
check(substr_count($appjs, 'properties_delete') >= 1, '4.6 the front end knows the permission');

echo "\nResults: $passed / $run passed\n";
if ($failures) { echo "\nFailures:\n - " . implode("\n - ", $failures) . "\n"; exit(1); }
