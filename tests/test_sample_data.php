<?php
declare(strict_types=1);

/**
 * tests/test_sample_data.php  (HOAPH-16, sample data)
 *
 * The optional sample HOA must (a) load atomically and only into an empty HOA, (b) be obviously fake, (c) never be
 * billed or tick the getting-started checklist, and (d) come off in one click without touching a single real
 * record, including the records an officer adds to sample properties while exploring.
 *
 * Runs against a scratch database built from tests/prod_schema.sql (the real tenant schema, not the test
 * bootstrap's approximation). Needs the local test config at /etc/hoaph-saas/config.php. Never run on production.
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
$cfg = require $cfg_path;
$host = $cfg['db_host'] ?? '127.0.0.1';
$root = new PDO("mysql:host=$host;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db   = 'hoaph_sample_data_test_db';
$root->exec("DROP DATABASE IF EXISTS `$db`");
$root->exec("CREATE DATABASE `$db` DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_general_ci");
register_shutdown_function(fn () => $root->exec("DROP DATABASE IF EXISTS `$db`"));
$pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, // as the tenant app connects
]);

// The real tenant schema (every table, as in production).
$schema_sql = (string) file_get_contents(__DIR__ . '/prod_schema.sql');
$schema_sql = preg_replace('/utf8mb4_0900_ai_ci/', 'utf8mb4_general_ci', $schema_sql);
// The checked-in dump has its constraint lines stripped, which leaves a comma before each closing parenthesis.
$schema_sql = preg_replace('/,(\s*\n\s*\))/', '$1', (string) $schema_sql);
$pdo->exec($schema_sql);
// ...and it predates the tamper-evident audit chain that every live tenant database has (see audit_chain.php).
$pdo->exec("ALTER TABLE audit_log ADD COLUMN prev_hash CHAR(64) NULL, ADD COLUMN row_hash CHAR(64) NULL");

if (!function_exists('get_setting')) {
    function get_setting(PDO $pdo, string $key): string|false {
        $st = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $st->execute([$key]);
        return $st->fetchColumn();
    }
}
require_once __DIR__ . '/../app/php/audit_chain.php';
require_once __DIR__ . '/../app/php/modules/sample_data.php';
require_once __DIR__ . '/../app/php/modules/dashboard.php';
require_once __DIR__ . '/../php/modules/saas_billing.php';

const ADMIN = 1;
$n  = fn (string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $s = $pdo->prepare($sql); $s->execute($p); return (int) $s->fetchColumn(); })();
$all_counts = function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchAll() as $r) {
        $out[$r['t']] = (int) $pdo->query("SELECT COUNT(*) FROM `{$r['t']}`")->fetchColumn();
    }
    ksort($out);
    return $out;
};
$pdo->exec("INSERT INTO users (id, username, password, first_name, last_name, role) VALUES (1, 'admin', 'x', 'Test', 'Admin', 'superadmin')");
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('hoa_name', 'Test HOA')");

// ───────────────────────────────────────────────────────────────────────────
echo "── 0. The sample loader covers the real schema\n";
$schema_by_table = sample_data_schema($pdo);
$missing_id = [];
foreach ($schema_by_table as $t => $cols) {
    if ((in_array('property_id', $cols, true) || in_array('owner_id', $cols, true)) && !in_array('id', $cols, true)) {
        $missing_id[] = $t;
    }
}
check($missing_id === [], '0.1 every table that points at a property or owner has an id column (so removal can find its rows)', implode(',', $missing_id));
$bad_links = [];
foreach (SAMPLE_DATA_CHILD_LINKS as [$child, $col, $parent]) {
    if (!isset($schema_by_table[$child]) || !in_array($col, $schema_by_table[$child], true) || !isset($schema_by_table[$parent])) {
        $bad_links[] = "$child.$col->$parent";
    }
}
check($bad_links === [], '0.2 every declared child link exists in the production schema', implode(',', $bad_links));

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 1. Status before anything is loaded\n";
$before = $all_counts();
$st = handle_get_sample_data_status($pdo, [], ADMIN, 'superadmin', true)['data'];
check($st['loaded'] === false && $st['can_load'] === true && $st['blocked_reason'] === null, '1.1 an empty HOA is offered the sample data');
check(!sample_data_registry_ready($pdo), '1.2 asking for the status creates nothing');
$r = handle_remove_sample_data($pdo, ['confirm' => true], ADMIN, 'superadmin', true);
check($r['status'] === 'error' && $r['code'] === 'not_loaded', '1.3 removing when nothing is loaded is a clean error');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 2. Loading into a non-empty HOA is refused, and a failed load changes nothing\n";
$pdo->exec("INSERT INTO properties (id, block, lot, lot_area, model) VALUES (5001, 1, 1, 100, 'Real')");
$r = handle_load_sample_data($pdo, [], ADMIN, 'superadmin', true);
check($r['status'] === 'error' && $r['code'] === 'not_empty', '2.1 an HOA that already has properties is refused');
check(!sample_data_registry_ready($pdo) && $n('SELECT COUNT(*) FROM owners') === 0, '2.2 ...and nothing was written');
$st = handle_get_sample_data_status($pdo, [], ADMIN, 'superadmin', true)['data'];
check($st['can_load'] === false && str_contains((string) $st['blocked_reason'], 'empty HOA'), '2.3 the status says why');
$pdo->exec("DELETE FROM properties WHERE id = 5001");

// A clash on the very last tables the loader writes (a real ticket numbered like a sample one) must roll everything back.
$pdo->exec("INSERT INTO concerns (ticket_number, property_id, title, description) VALUES ('SAMPLE-0002', 0, 'real', 'real')");
$r = handle_load_sample_data($pdo, [], ADMIN, 'superadmin', true);
check($r['status'] === 'error' && $r['code'] === 'load_failed', '2.4 a mid-load failure is reported');
check($n('SELECT COUNT(*) FROM owners') === 0 && $n('SELECT COUNT(*) FROM properties') === 0 && $n('SELECT COUNT(*) FROM arrears') === 0
    && $n('SELECT COUNT(*) FROM payments') === 0 && $n('SELECT COUNT(*) FROM announcements') === 0 && $n('SELECT COUNT(*) FROM `sample_data_rows`') === 0,
    '2.5 ...and the whole load was rolled back (no owners, properties, dues, payments, announcements or registry rows)');
$pdo->exec("DELETE FROM concerns");

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 3. A successful load\n";
$before = $all_counts();
$r = handle_load_sample_data($pdo, [], ADMIN, 'superadmin', true);
check($r['status'] === 'success', '3.1 loads into an empty HOA', json_encode($r));
$c = $r['data']['tables'] ?? [];
check(($c['owners'] ?? 0) === 10 && ($c['properties'] ?? 0) === 12, '3.2 ten homeowners on twelve lots', json_encode($c));
check(($c['arrears'] ?? 0) === 30 && ($c['payments'] ?? 0) === 22, '3.3 three billed months, with 22 payments covering the paid ones', json_encode($c));
check(($c['announcements'] ?? 0) === 2 && ($c['events'] ?? 0) === 1 && ($c['concerns'] ?? 0) === 2 && ($c['expenses'] ?? 0) === 3, '3.4 announcements, an event, two tickets and three expenses');
check($n("SELECT COUNT(*) FROM `sample_data_rows`") === array_sum($c), '3.5 every created row is in the registry');
check($n("SELECT COUNT(*) FROM owners WHERE first_name <> 'SAMPLE' OR email NOT LIKE '%@sample.invalid'") === 0, '3.6 every sample homeowner is called SAMPLE and has a .invalid address (no email can reach a person)');
check($n('SELECT COUNT(*) FROM properties WHERE block <> ' . SAMPLE_DATA_BLOCK) === 0 && $n("SELECT COUNT(*) FROM properties WHERE model NOT LIKE 'SAMPLE%'") === 0, '3.7 every sample property is in Block 900 and marked SAMPLE');
check($n("SELECT COUNT(*) FROM payments WHERE or_number NOT LIKE 'SAMPLE-%'") === 0 && $n('SELECT COUNT(*) FROM payments WHERE cashier_id <> ' . ADMIN) === 0, '3.8 sample receipts cannot be mistaken for real OR numbers; the cashier is the officer who loaded them');
check(get_next_receipt_numbers_unaffected($pdo), '3.9 the next real receipt number is unaffected by sample receipts');
check($n("SELECT COUNT(*) FROM audit_log WHERE action = 'SAMPLE_DATA_LOADED'") === 1, '3.10 loading is recorded in the audit trail');
check($n("SELECT COUNT(*) FROM arrears a JOIN properties p ON p.id = a.property_id WHERE a.status = 'unpaid'") === 8, '3.11 eight unpaid months across the four behind lots (1 + 1 + 3 + 3)');
$r2 = handle_load_sample_data($pdo, [], ADMIN, 'superadmin', true);
check($r2['status'] === 'error' && $r2['code'] === 'already_loaded' && $n('SELECT COUNT(*) FROM owners') === 10, '3.12 loading twice is refused and adds nothing');
$st = handle_get_sample_data_status($pdo, [], ADMIN, 'superadmin', true)['data'];
check($st['loaded'] === true && $st['can_load'] === false && $st['attached_total'] === 0 && $st['blockers'] === [], '3.13 status: loaded, nothing attached yet');
$by_label = array_column($st['summary'], null, 'table');
check(($by_label['payments']['sample'] ?? 0) === 22 && ($by_label['owners']['sample'] ?? 0) === 10, '3.14 the summary counts sample rows per type');

function get_next_receipt_numbers_unaffected(PDO $pdo): bool {
    $max = $pdo->query("SELECT MAX(CAST(or_number AS UNSIGNED)) FROM payments WHERE receipt_type = 'OR' AND or_number REGEXP '^[0-9]+$'")->fetchColumn();
    return $max === null;   // no numeric receipt exists, so the real sequence starts clean
}

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 4. Sample data is not billed and does not tick the checklist\n";
$tenant = ['db_name' => $db, 'status' => 'active'];
check(saas_billing_count_hoa_properties($pdo, $tenant) === 0, '4.1 twelve sample properties are billed as zero');
$pdo->exec("INSERT INTO properties (id, block, lot, lot_area, model, status) VALUES (7001, 1, 1, 100, 'Real', 'Occupied')");
check(saas_billing_count_hoa_properties($pdo, $tenant) === 1, '4.2 a real property added next to them is billed (1 x PHP 5.00)');
$pdo->exec("INSERT INTO properties (id, block, lot, lot_area, model, status) VALUES (7002, 1, 2, 100, 'Real', 'deleted')");
check(saas_billing_count_hoa_properties($pdo, $tenant) === 1, '4.3 deleted real properties still are not billed');

$ob = handle_get_onboarding_progress($pdo, [], ADMIN, 'superadmin', true)['data']['steps'];
$done = array_column($ob, 'done', 'key');
check(($done['owners'] ?? null) === false && ($done['properties'] ?? null) === false && ($done['payments'] ?? null) === false,
    '4.4 with only sample data, "Add homeowners / properties / record first payment" stay undone');
$pdo->exec("INSERT INTO owners (id, first_name, last_name) VALUES (8001, 'Real', 'Owner')");
$pdo->exec("UPDATE properties SET owner_id = 8001 WHERE id = 7001");
$pdo->exec("INSERT INTO payments (id, property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id) VALUES (9001, 7001, 'monthly_dues', 500, '1', 'OR', CURDATE(), 1)");
$ob = handle_get_onboarding_progress($pdo, [], ADMIN, 'superadmin', true)['data']['steps'];
$done = array_column($ob, 'done', 'key');
$hints = array_column($ob, 'hint', 'key');
check(($done['owners'] ?? null) === true && ($done['properties'] ?? null) === true && ($done['payments'] ?? null) === true, '4.5 real records tick them off');
check(str_contains((string) ($hints['owners'] ?? ''), '1 homeowner') && str_contains((string) ($hints['properties'] ?? ''), '1 property'), '4.6 ...and the counts shown are the real ones (1, not 11)', ($hints['owners'] ?? '') . ' | ' . ($hints['properties'] ?? ''));
$pdo->exec("DELETE FROM payments WHERE id = 9001");
$pdo->exec("UPDATE properties SET owner_id = NULL WHERE id = 7001");
$pdo->exec("DELETE FROM owners WHERE id = 8001");
$pdo->exec("DELETE FROM properties WHERE id IN (7001, 7002)");

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 5. Removal: guards\n";
$r = handle_remove_sample_data($pdo, [], ADMIN, 'superadmin', true);
check($r['status'] === 'error' && $r['code'] === 'confirm_required' && $n('SELECT COUNT(*) FROM owners') === 10, '5.1 removal needs an explicit confirm');

// Real records that must survive, added AFTER the sample data is loaded and unrelated to it.
$pdo->exec("INSERT INTO owners (id, first_name, last_name, email) VALUES (8101, 'Real', 'Homeowner', 'real@example.test')");
$pdo->exec("INSERT INTO properties (id, block, lot, lot_area, model, owner_id, status) VALUES (7101, 5, 8, 150, 'Real Model', 8101, 'Occupied')");
$pdo->exec("INSERT INTO payments (id, property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id) VALUES (9101, 7101, 'monthly_dues', 750, '1001', 'OR', CURDATE(), 1)");
$pdo->exec("INSERT INTO arrears (id, type, property_id, month, year, amount, status) VALUES (9201, 'dues', 7101, 1, 2026, 750, 'paid')");
$pdo->exec("INSERT INTO expenses (id, expense_date, category, amount, description, created_by_user_id) VALUES (9301, CURDATE(), 'Utilities', 100, 'real expense', 1)");
$pdo->exec("INSERT INTO announcements (id, user_id, title, content) VALUES (9401, 1, 'Real notice', 'Real body')");
$pdo->exec("INSERT INTO concerns (id, ticket_number, property_id, owner_id, title, description) VALUES (9501, 'T-0001', 7101, 8101, 'Real ticket', 'real')");
$pdo->exec("INSERT INTO property_events (property_id, event_date, event_type, description) VALUES (7101, NOW(), 'NOTE', 'real history')");
$real_snapshot = [
    'owners'        => $n('SELECT COUNT(*) FROM owners WHERE id = 8101'),
    'properties'    => $n('SELECT COUNT(*) FROM properties WHERE id = 7101 AND owner_id = 8101'),
    'payments'      => $n('SELECT COUNT(*) FROM payments WHERE id = 9101'),
    'arrears'       => $n('SELECT COUNT(*) FROM arrears WHERE id = 9201'),
    'expenses'      => $n('SELECT COUNT(*) FROM expenses WHERE id = 9301'),
    'announcements' => $n('SELECT COUNT(*) FROM announcements WHERE id = 9401'),
    'concerns'      => $n('SELECT COUNT(*) FROM concerns WHERE id = 9501'),
    'events'        => $n("SELECT COUNT(*) FROM property_events WHERE property_id = 7101"),
];

// A real property linked to a sample homeowner blocks removal.
$sample_owner = $n("SELECT MIN(row_id) FROM sample_data_rows WHERE table_name = 'owners'");
$pdo->exec("UPDATE properties SET owner_id = {$sample_owner} WHERE id = 7101");
$r = handle_remove_sample_data($pdo, ['confirm' => true, 'confirm_attached' => true], ADMIN, 'superadmin', true);
check($r['status'] === 'error' && $r['code'] === 'blocked' && $n('SELECT COUNT(*) FROM owners') === 11, '5.2 a real property linked to a sample homeowner blocks removal (nothing deleted)', json_encode($r));
$st = handle_get_sample_data_status($pdo, [], ADMIN, 'superadmin', true)['data'];
check(count($st['blockers']) === 1, '5.3 the status shows the blocker so the screen can say so');
$pdo->exec("UPDATE properties SET owner_id = 8101 WHERE id = 7101");

// Records the officer added to sample properties while exploring.
$sample_prop = $n("SELECT MIN(row_id) FROM sample_data_rows WHERE table_name = 'properties'");
$pdo->exec("INSERT INTO payments (id, property_id, payment_type, amount, or_number, receipt_type, payment_date, cashier_id, journal_entry_id) VALUES (9601, {$sample_prop}, 'monthly_dues', 600, '1002', 'OR', CURDATE(), 1, 9701)");
$pdo->exec("INSERT INTO journal_entries (id, entry_no, entry_date, description, entry_type) VALUES (9701, 'JE-T-1', CURDATE(), 'explore', 'auto')");
$pdo->exec("INSERT INTO journal_lines (journal_entry_id, account_id, debit, credit) VALUES (9701, 1, 600, 0), (9701, 2, 0, 600)");
$pdo->exec("INSERT INTO invoices (id, invoice_number, property_id, owner_id, issue_date, due_date, status) VALUES (9801, 'INV-T-1', {$sample_prop}, {$sample_owner}, CURDATE(), CURDATE(), 'sent')");
$pdo->exec("INSERT INTO invoice_items (invoice_id, description, quantity, unit_price, amount) VALUES (9801, 'explore', 1, 600, 600)");
$pdo->exec("INSERT INTO invoice_payments (invoice_id, payment_id, amount_applied) VALUES (9801, 9601, 600)");
$pdo->exec("INSERT INTO property_events (property_id, event_date, event_type, description) VALUES ({$sample_prop}, NOW(), 'NOTE', 'explored')");
$sample_concern = $n("SELECT MIN(row_id) FROM sample_data_rows WHERE table_name = 'concerns'");
$pdo->exec("INSERT INTO concern_comments (concern_id, author_type, comment) VALUES ({$sample_concern}, 'admin', 'explored')");

$st = handle_get_sample_data_status($pdo, [], ADMIN, 'superadmin', true)['data'];
$att = array_column($st['summary'], 'attached', 'table');
check(($att['payments'] ?? 0) === 1 && ($att['invoices'] ?? 0) === 1 && ($att['invoice_items'] ?? 0) === 1 && ($att['invoice_payments'] ?? 0) === 1
    && ($att['journal_entries'] ?? 0) === 1 && ($att['journal_lines'] ?? 0) === 2 && ($att['property_events'] ?? 0) === 1 && ($att['concern_comments'] ?? 0) === 1,
    '5.4 the preview lists what the officer added: payment, invoice + lines, journal entry + lines, history, comment', json_encode($att));
check($st['attached_total'] === 9, '5.5 ...nine records in total', (string) $st['attached_total']);
check(($att['owners'] ?? 0) === 0 && ($att['properties'] ?? 0) === 0 && ($att['expenses'] ?? 0) === 0, '5.6 none of the real, unrelated records are in the preview');

$r = handle_remove_sample_data($pdo, ['confirm' => true], ADMIN, 'superadmin', true);
check($r['status'] === 'error' && $r['code'] === 'attached_confirm_required' && $n('SELECT COUNT(*) FROM payments WHERE id = 9601') === 1 && $n('SELECT COUNT(*) FROM owners') === 11,
    '5.7 without the second confirmation, removal stops and deletes nothing', json_encode($r['code'] ?? $r));

// A sample row the officer already deleted by hand must not break anything.
$pdo->exec("DELETE FROM events");
// ───────────────────────────────────────────────────────────────────────────
echo "\n── 6. Removal\n";
$r = handle_remove_sample_data($pdo, ['confirm' => true, 'confirm_attached' => true], ADMIN, 'superadmin', true);
check($r['status'] === 'success', '6.1 removal succeeds once confirmed twice', json_encode($r));
check($n('SELECT COUNT(*) FROM `sample_data_rows`') === 0 && get_setting($pdo, 'sample_data_loaded_at') === false, '6.2 the registry and the loaded-at stamp are cleared');
check($n("SELECT COUNT(*) FROM owners WHERE first_name = 'SAMPLE'") === 0 && $n('SELECT COUNT(*) FROM properties WHERE block = ' . SAMPLE_DATA_BLOCK) === 0
    && $n("SELECT COUNT(*) FROM payments WHERE or_number LIKE 'SAMPLE-%'") === 0 && $n("SELECT COUNT(*) FROM arrears WHERE notes = 'SAMPLE DATA'") === 0
    && $n("SELECT COUNT(*) FROM announcements WHERE title LIKE 'SAMPLE:%'") === 0 && $n("SELECT COUNT(*) FROM expenses WHERE receipt_number LIKE 'SAMPLE-%'") === 0,
    '6.3 no sample owner, property, receipt, dues, announcement or expense is left');
check($n('SELECT COUNT(*) FROM payments WHERE id = 9601') === 0 && $n('SELECT COUNT(*) FROM invoices WHERE id = 9801') === 0 && $n('SELECT COUNT(*) FROM invoice_items WHERE invoice_id = 9801') === 0
    && $n('SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = 9801') === 0 && $n('SELECT COUNT(*) FROM journal_entries WHERE id = 9701') === 0
    && $n('SELECT COUNT(*) FROM journal_lines WHERE journal_entry_id = 9701') === 0 && $n("SELECT COUNT(*) FROM property_events WHERE description = 'explored'") === 0
    && $n("SELECT COUNT(*) FROM concern_comments WHERE comment = 'explored'") === 0,
    '6.4 everything the officer attached to sample records went with them (payment, invoice and lines, journal, history, comment)');
$after_real = [
    'owners'        => $n('SELECT COUNT(*) FROM owners WHERE id = 8101'),
    'properties'    => $n('SELECT COUNT(*) FROM properties WHERE id = 7101 AND owner_id = 8101'),
    'payments'      => $n('SELECT COUNT(*) FROM payments WHERE id = 9101'),
    'arrears'       => $n('SELECT COUNT(*) FROM arrears WHERE id = 9201'),
    'expenses'      => $n('SELECT COUNT(*) FROM expenses WHERE id = 9301'),
    'announcements' => $n('SELECT COUNT(*) FROM announcements WHERE id = 9401'),
    'concerns'      => $n('SELECT COUNT(*) FROM concerns WHERE id = 9501'),
    'events'        => $n("SELECT COUNT(*) FROM property_events WHERE property_id = 7101"),
];
check($after_real === $real_snapshot && !in_array(0, $after_real, true), '6.5 every real record is exactly as it was (owner, property, payment, dues, expense, announcement, ticket, history)', json_encode($after_real));
check($n("SELECT COUNT(*) FROM audit_log WHERE action = 'SAMPLE_DATA_REMOVED'") === 1, '6.6 removal is recorded in the audit trail');
check(saas_billing_count_hoa_properties($pdo, $tenant) === 1, '6.7 billing still counts the one real property');
$st = handle_get_sample_data_status($pdo, [], ADMIN, 'superadmin', true)['data'];
check($st['loaded'] === false && $st['can_load'] === false, '6.8 the status is "not loaded", and the HOA is no longer empty so it is not offered again');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 7. Load then remove returns an empty HOA to exactly where it started\n";
$pdo->exec("DELETE FROM payments");
$pdo->exec("DELETE FROM arrears");
$pdo->exec("DELETE FROM expenses");
$pdo->exec("DELETE FROM announcements");
$pdo->exec("DELETE FROM concerns");
$pdo->exec("DELETE FROM property_events");
$pdo->exec("DELETE FROM properties");
$pdo->exec("DELETE FROM owners");
$start = $all_counts();
$r = handle_load_sample_data($pdo, [], ADMIN, 'superadmin', true);
$r_ok = $r['status'] === 'success';
$r2 = handle_remove_sample_data($pdo, ['confirm' => true], ADMIN, 'superadmin', true);
$end = $all_counts();
unset($start['audit_log'], $end['audit_log'], $start['settings'], $end['settings'], $start['sample_data_rows'], $end['sample_data_rows']);
$diff = array_keys(array_diff_assoc($end, $start));
check($r_ok && $r2['status'] === 'success' && $diff === [], '7.1 every table has the same row count after load + remove as before (audit trail and the registry table aside)', implode(',', $diff));

// A removal that fails halfway rolls back: poison one delete with a trigger.
$r = handle_load_sample_data($pdo, [], ADMIN, 'superadmin', true);
$pdo->exec("CREATE TRIGGER sample_test_block BEFORE DELETE ON expenses FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked for test'");
$owners_before = $n('SELECT COUNT(*) FROM owners');
$r2 = handle_remove_sample_data($pdo, ['confirm' => true], ADMIN, 'superadmin', true);
check($r2['status'] === 'error' && $r2['code'] === 'remove_failed' && $n('SELECT COUNT(*) FROM owners') === $owners_before && $n('SELECT COUNT(*) FROM `sample_data_rows`') > 0,
    '7.2 a removal that fails midway is rolled back completely (still loaded, nothing half-deleted)');
$pdo->exec("DROP TRIGGER sample_test_block");
$r2 = handle_remove_sample_data($pdo, ['confirm' => true], ADMIN, 'superadmin', true);
check($r2['status'] === 'success' && $n('SELECT COUNT(*) FROM owners') === 0, '7.3 and once the fault is gone, removal completes');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 8. The wiring\n";
$api = (string) file_get_contents(__DIR__ . '/../app/php/api.php');
foreach (['get_sample_data_status' => "'settings'", 'load_sample_data' => "'settings_edit'", 'remove_sample_data' => "'settings_edit'"] as $action => $perm) {
    check(preg_match("/'{$action}'\s*=>\s*{$perm}/", $api) === 1, "8.1 api.php guards {$action} with {$perm}");
    check(preg_match("/'{$action}'\s*=>\s*\['sample_data\.php', 'handle_{$action}'\]/", $api) === 1, "8.2 api.php routes {$action}");
}

echo "\nResults: $passed/$run passed\n";
if ($failures) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo "  ✗ $f\n";
    }
    exit(1);
}
