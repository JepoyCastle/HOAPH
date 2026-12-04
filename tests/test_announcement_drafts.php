<?php
declare(strict_types=1);

/**
 * tests/test_announcement_drafts.php  (HOAPH announcements: Draft state, Priority/Category lists)
 *
 * What the officer was promised:
 *   - Saving a draft publishes nothing and emails nobody; homeowners, the portal and the dashboard never see it.
 *   - Publishing is the only moment homeowners are emailed, and it happens exactly once.
 *   - A published announcement cannot go back to draft.
 *   - The auto-expiry window counts from publication.
 *   - Fail closed: a database without the draft column refuses "save as draft" and never publishes it instead.
 *   - Migration 050 is idempotent, and its rollback hides drafts instead of publishing them.
 *   - The Priority and Category lists are never empty.
 *
 * Runs against a scratch database built from tests/prod_schema.sql (the real tenant schema). Needs the local test
 * config at /etc/hoaph-saas/config.php. Mail is stubbed: nothing here can send an email. Never run on production.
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
$db   = 'hoaph_ann_drafts_test_db';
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

// ── stubs: settings, audit, and a mail seam that records instead of sending ──
function get_setting(PDO $pdo, string $key): string|false {
    $st = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $st->execute([$key]);
    return $st->fetchColumn();
}
function log_action(PDO $pdo, int $user_id, string $action, string $details): void {
    $pdo->prepare('INSERT INTO audit_log (user_id, action, details, created_at) VALUES (?, ?, ?, NOW())')->execute([$user_id, $action, $details]);
}
$GLOBALS['__notify'] = [];
function notify_all_homeowners(PDO $pdo, string $prefKey, string $subject, string $bodyHtml): int {
    $GLOBALS['__notify'][] = ['pref' => $prefKey, 'subject' => $subject, 'body' => $bodyHtml];
    return 3;   // pretend three homeowners were emailed
}
$mails = fn (): int => count($GLOBALS['__notify']);

require_once __DIR__ . '/../app/php/modules/helpers.php';
require_once __DIR__ . '/../app/php/modules/announcements.php';
require_once __DIR__ . '/../app/php/modules/generic_data.php';
require_once __DIR__ . '/../app/php/modules/lookup.php';

const ADMIN = 1;
$pdo->exec("INSERT INTO users (id, username, password, first_name, last_name, role) VALUES (1, 'admin', 'x', 'Test', 'Admin', 'superadmin')");
$setting = function (string $k, string $v) use ($pdo) {
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$save = function (array $d) use ($pdo): array {
    http_response_code(200);
    $r = handle_save_announcement($pdo, $d, ADMIN, 'superadmin', true);
    $r['_http'] = http_response_code();
    return $r;
};
$row   = fn (int $id) => $pdo->query("SELECT * FROM announcements WHERE id = $id")->fetch();
$count = fn (string $where = '1=1'): int => (int) $pdo->query("SELECT COUNT(*) FROM announcements WHERE $where")->fetchColumn();
$list  = function (bool $drafts = false) use ($pdo): array {
    $_GET = $drafts ? ['include_drafts' => '1'] : [];
    $r = handle_get_announcements($pdo, [], ADMIN, 'superadmin', true);
    $_GET = [];
    return array_map(fn ($x) => $x['title'], $r['data']);
};
$portal_titles = fn (): array => array_column($pdo->query(
    "SELECT title FROM announcements WHERE is_recalled=0 AND (expires_at IS NULL OR expires_at >= CURDATE())" . announcements_published_only_sql($pdo)
)->fetchAll(), 'title');
$get_data = function (bool $drafts = false) use ($pdo): array {
    $_GET = ['type' => 'announcements'] + ($drafts ? ['include_drafts' => '1'] : []);
    $r = handle_get_data($pdo, [], ADMIN, 'superadmin', true);
    $_GET = [];
    return array_column($r['data'], 'title');
};
// Migration files are applied the way migrations/runner.php applies them: split on ';', drop empties and chunks that start with '--'.
$apply_sql_file = function (string $file) use ($pdo): void {
    $sql = (string) file_get_contents(__DIR__ . '/../migrations/' . $file);
    foreach (array_filter(array_map('trim', explode(';', $sql)), fn ($s) => $s !== '' && !str_starts_with($s, '--')) as $stmt) {
        $pdo->exec($stmt);
    }
};
$has_col = fn (): bool => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements' AND COLUMN_NAME = 'is_draft'")->fetchColumn() === 1;

// ───────────────────────────────────────────────────────────────────────────
echo "── 1. A database that has not been migrated yet (no draft column): fail closed\n";
$pdo->exec("INSERT INTO announcements (user_id, title, content) VALUES (1, 'Old notice', '<p>old</p>')");
$pdo->exec("ALTER TABLE announcements DROP COLUMN is_draft");
check(!$has_col(), '1.0 setup: the column is gone');
$r = $save(['title' => 'Secret plan', 'content' => '<p>x</p>', 'status' => 'draft']);
check($r['status'] === 'error' && $r['_http'] === 409, '1.1 "save as draft" is refused with 409', json_encode($r));
check($count("title = 'Secret plan'") === 0 && $mails() === 0, '1.2 and nothing was stored or emailed (it did NOT quietly publish)');
check(str_contains($r['message'], 'Nothing was saved or sent'), '1.3 the officer is told so', $r['message']);
$r = $save(['title' => 'Plain notice', 'content' => '<p>x</p>']);
check($r['status'] === 'success' && $r['published'] === true, '1.4 publishing still works exactly as before');
check($mails() === 1 && $GLOBALS['__notify'][0]['pref'] === 'notify_announcements', '1.5 and emails homeowners once through the opt-in channel');
check(announcements_published_only_sql($pdo) === '', '1.6 with no column there is nothing to filter');
check(in_array('Old notice', $portal_titles(), true), '1.7 existing announcements still show');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 2. Migration 050 is idempotent, and applies without a restart\n";
$apply_sql_file('050_announcement_draft.sql');
check($has_col(), '2.1 the column exists after the migration');
$apply_sql_file('050_announcement_draft.sql');
check($has_col(), '2.2 running it a second time is a no-op, not an error');
check((int) $pdo->query("SELECT COUNT(*) FROM announcements WHERE is_draft = 1")->fetchColumn() === 0, '2.3 every existing announcement stays published');
check(announcements_published_only_sql($pdo) === ' AND COALESCE(is_draft, 0) = 0', '2.4 the app notices the new column in the same process (the answer is not cached)');
$col = $pdo->query("SELECT COLUMN_DEFAULT AS d, IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements' AND COLUMN_NAME = 'is_draft'")->fetch();
check((string) $col['d'] === '0' && $col['n'] === 'NO', '2.5 default 0, not null');
// Production-shaped schema check: the checked-in dump has the column too.
check(str_contains((string) file_get_contents(__DIR__ . '/prod_schema.sql'), '`is_draft` tinyint(1) NOT NULL DEFAULT'), '2.6 tests/prod_schema.sql carries the column');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 3. Saving a draft\n";
$before = $mails();
$setting('mod_announcements_auto_expire_days', '30');
$r = $save(['title' => 'Draft: pool rules', 'content' => '<p>wip</p>', 'status' => 'draft', 'priority' => 'high', 'category' => 'events']);
check($r['status'] === 'success' && $r['is_draft'] === true && $r['published'] === false, '3.1 a draft saves', json_encode($r));
$id = $r['announcement_id'];
check((int) $row($id)['is_draft'] === 1, '3.2 and is stored as a draft');
check($mails() === $before && $r['emails_sent'] === 0, '3.3 nobody is emailed');
check($row($id)['expires_at'] === null, '3.4 no auto-expiry yet (it counts from publication)');
check(str_contains($r['message'], 'no email was sent'), '3.5 the message says so', $r['message']);
check(!in_array('Draft: pool rules', $list(false), true) && in_array('Draft: pool rules', $list(true), true), '3.6 officers see it only when they ask for drafts');
check(!in_array('Draft: pool rules', $portal_titles(), true), '3.7 the homeowner portal does not');
check(!in_array('Draft: pool rules', $get_data(false), true) && in_array('Draft: pool rules', $get_data(true), true), '3.8 get_data hides it by default (dashboard) and shows it to the Announcements page');
$pdo->exec("UPDATE announcements SET created_at = NOW() WHERE id = $id");
$cnt = (int) $pdo->query("SELECT COUNT(*) FROM announcements WHERE COALESCE(is_recalled, 0) = 0 AND (expires_at IS NULL OR expires_at >= CURDATE()) AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)" . announcements_published_only_sql($pdo))->fetchColumn();
$cntWith = (int) $pdo->query("SELECT COUNT(*) FROM announcements WHERE COALESCE(is_recalled, 0) = 0 AND (expires_at IS NULL OR expires_at >= CURDATE()) AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
check($cntWith === $cnt + 1, '3.9 the dashboard "active announcements" count leaves the draft out');

$r2 = $save(['id' => $id, 'title' => 'Draft: pool rules v2', 'content' => '<p>more</p>', 'status' => 'draft']);
check($r2['status'] === 'success' && (int) $row($id)['is_draft'] === 1 && $mails() === $before, '3.10 editing a draft keeps it a draft and still sends nothing');
$r = $save(['title' => '', 'content' => 'x', 'status' => 'draft']);
check($r['status'] === 'error' && $r['_http'] === 400, '3.11 even a draft needs a title');
$setting('mod_announcements_require_category', '1');
$r = $save(['title' => 'Unfinished draft', 'content' => '', 'status' => 'draft']);
check($r['status'] === 'success', '3.12 a draft may be unfinished (no category yet)');
$r = $save(['title' => 'No category', 'content' => 'x', 'status' => 'published']);
check($r['status'] === 'error' && $r['_http'] === 400 && $count("title = 'No category'") === 0, '3.13 publishing without the category the HOA requires is refused');
$setting('mod_announcements_require_category', '0');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 4. Publishing a draft emails once\n";
$before = $mails();
$r = $save(['id' => $id, 'title' => 'Pool rules', 'content' => '<p>final</p>', 'status' => 'published', 'priority' => 'high', 'category' => 'events']);
check($r['status'] === 'success' && $r['published'] === true && $r['is_draft'] === false, '4.1 the draft publishes', json_encode($r));
check((int) $row($id)['is_draft'] === 0, '4.2 and is no longer a draft');
check($mails() === $before + 1 && $r['emails_sent'] === 3, '4.3 homeowners are emailed exactly once', (string) ($mails() - $before));
check($GLOBALS['__notify'][$before]['subject'] === 'Pool rules' && str_contains($GLOBALS['__notify'][$before]['body'], '<p>final</p>'), '4.4 with the published title and content');
check($row($id)['expires_at'] === date('Y-m-d', strtotime('+30 days')), '4.5 the auto-expiry window starts at publication', (string) $row($id)['expires_at']);
check(in_array('Pool rules', $portal_titles(), true), '4.6 the portal shows it now');
$r = $save(['id' => $id, 'title' => 'Pool rules (fixed typo)', 'content' => '<p>final</p>', 'status' => 'published']);
check($r['status'] === 'success' && $r['published'] === false && $mails() === $before + 1, '4.7 editing a published announcement does not email again');
// Second publish attempt on the same draft id (double click): the guarded UPDATE matches nothing.
$d = $save(['title' => 'Double click', 'content' => 'x', 'status' => 'draft']);
$b2 = $mails();
$first  = $save(['id' => $d['announcement_id'], 'title' => 'Double click', 'content' => 'x', 'status' => 'published']);
$second = $save(['id' => $d['announcement_id'], 'title' => 'Double click', 'content' => 'x', 'status' => 'published']);
check($mails() === $b2 + 1 && $first['published'] === true && $second['published'] === false, '4.8 publishing twice (a double click) sends one email, not two');
// A lost race: another officer publishes between this officer's read and write. Simulate with the guarded UPDATE.
$race = $save(['title' => 'Race', 'content' => 'x', 'status' => 'draft']);
$rid = $race['announcement_id'];
$b3 = $mails();
$pdo->exec("UPDATE announcements SET is_draft = 0 WHERE id = $rid AND is_draft = 1");   // the other officer
$stmt = $pdo->prepare("UPDATE announcements SET is_draft=0, created_at=NOW() WHERE id=? AND is_draft=1");
$stmt->execute([$rid]);
check($stmt->rowCount() === 0 && $mails() === $b3, '4.9 the publish UPDATE only matches a row that is still a draft (the guard that makes "once" true)');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 5. Published stays published\n";
$r = $save(['id' => $id, 'title' => 'Pool rules', 'content' => 'x', 'status' => 'draft']);
check($r['status'] === 'error' && $r['_http'] === 409 && str_contains($r['message'], 'Recall'), '5.1 published -> draft is refused and points at Recall', json_encode($r));
check((int) $row($id)['is_draft'] === 0 && $row($id)['title'] === 'Pool rules (fixed typo)', '5.2 the announcement is untouched');
$r = $save(['id' => 999999, 'title' => 'Ghost', 'content' => 'x']);
check($r['status'] === 'error' && $r['_http'] === 404, '5.3 editing an announcement that is gone is a clean 404, not a silent no-op');
handle_recall_announcement($pdo, ['id' => $id], ADMIN, 'superadmin', true);
check(!in_array('Pool rules (fixed typo)', $portal_titles(), true), '5.4 recall still hides it');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 6. Publishing directly\n";
$b = $mails();
$r = $save(['title' => 'Water outage', 'content' => '<script>alert(1)</script><p>Tuesday</p>', 'status' => 'published', 'priority' => 'urgent', 'category' => 'maintenance']);
check($r['published'] === true && $mails() === $b + 1, '6.1 a new published announcement emails once');
$a = $row($r['announcement_id']);
check($a['priority'] === 'urgent' && $a['category'] === 'maintenance' && (int) $a['is_draft'] === 0, '6.2 priority and category are stored as chosen');
check(!str_contains($a['content'], '<script') && str_contains($a['content'], 'Tuesday'), '6.3 the content is sanitized');
check($a['expires_at'] === date('Y-m-d', strtotime('+30 days')), '6.4 auto-expiry applies from publication');
$r = $save(['title' => 'Fixed expiry', 'content' => 'x', 'expires_at' => '2030-01-31']);
check($row($r['announcement_id'])['expires_at'] === '2030-01-31', '6.5 an explicit expiry date wins over the automatic one');
$r = $save(['title' => 'Bad date', 'content' => 'x', 'expires_at' => '31/01/2030']);
check($r['status'] === 'error' && $r['_http'] === 400 && $count("title = 'Bad date'") === 0, '6.6 an invalid expiry date is a clean 400, not a database error');
$r = $save(['title' => 'Defaults', 'content' => 'x']);
check($row($r['announcement_id'])['priority'] === 'normal' && $row($r['announcement_id'])['category'] === 'general', '6.7 no priority/category chosen: normal / general');
$r = $save(['title' => 'Kept value', 'content' => 'x', 'priority' => 'critical']);
check($row($r['announcement_id'])['priority'] === 'critical', '6.8 a value that is no longer in the list is stored as sent (editing never silently resets it)');
$setting('mod_announcements_auto_expire_days', '0');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 7. Rollback hides drafts instead of publishing them\n";
$dr = $save(['title' => 'Draft at rollback', 'content' => 'x', 'status' => 'draft']);
$apply_sql_file('rollback_050_announcement_draft.sql');
check(!$has_col(), '7.1 the column is gone');
check((int) $row($dr['announcement_id'])['is_recalled'] === 1, '7.2 the draft was recalled (hidden), not left to appear as a published announcement');
check(!in_array('Draft at rollback', $portal_titles(), true), '7.3 homeowners still cannot see it');
$apply_sql_file('rollback_050_announcement_draft.sql');
check(!$has_col(), '7.4 the rollback is idempotent too');
$apply_sql_file('050_announcement_draft.sql');
check($has_col(), '7.5 and the migration can be re-applied afterwards');

// ───────────────────────────────────────────────────────────────────────────
echo "\n── 8. Priority and Category lists are never empty\n";
check((int) $pdo->query("SELECT COUNT(*) FROM lookup_values WHERE category IN ('announcement_priority','announcement_category')")->fetchColumn() === 0, '8.0 setup: this tenant has no rows for them (like a new tenant)');
$lv = handle_get_lookup_values($pdo, [], ADMIN, 'superadmin', true)['data'];
$pk = array_column($lv['announcement_priority'] ?? [], 'lookup_key');
$ck = array_column($lv['announcement_category'] ?? [], 'lookup_key');
check($pk === ['low', 'normal', 'high', 'urgent'], '8.1 Priority lists low / normal / high / urgent', json_encode($pk));
check(in_array('general', $ck, true) && count($ck) >= 4, '8.2 Category lists general and the usual topics', json_encode($ck));
$defaults = array_column(array_filter($lv['announcement_priority'], fn ($x) => (int) $x['is_default'] === 1), 'lookup_key');
check($defaults === ['normal'], '8.3 normal is the default priority');
$_GET = ['category' => 'announcement_priority'];
$only = handle_get_lookup_values($pdo, [], ADMIN, 'superadmin', true)['data'];
$_GET = [];
check(isset($only['announcement_priority']) && !isset($only['announcement_category']), '8.4 asking for one list returns just that list');
$pdo->exec("INSERT INTO lookup_values (category, lookup_key, label, sort_order, is_active, is_default) VALUES ('announcement_priority', 'asap', 'ASAP', 1, 1, 1)");
$lv = handle_get_lookup_values($pdo, [], ADMIN, 'superadmin', true)['data'];
check(array_column($lv['announcement_priority'], 'lookup_key') === ['asap'], '8.5 once the HOA defines its own list, the built-in one steps aside');

// Sample data announcements stay published (the column default).
$pdo->exec("INSERT INTO announcements (user_id, title, content, priority, category, is_pinned) VALUES (1, 'SAMPLE: x', 'x', 'normal', 'general', 0)");
check((int) $pdo->query("SELECT is_draft FROM announcements WHERE title = 'SAMPLE: x'")->fetchColumn() === 0, '8.6 rows inserted without the column (sample data) are published');

echo "\n══════════════════════════════════════════\n";
echo "Results: $passed / $run passed\n";
if ($failures) {
    echo "FAILURES:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
exit(0);
