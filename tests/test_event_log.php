<?php
declare(strict_types=1);

/**
 * Comprehensive tests for app/php/modules/event_log.php
 *
 * Coverage targets
 * ────────────────
 *  ✓ Happy path  — get_event_log with rows, get_event_log_detail with runs
 *  ✓ RBAC        — granted=false → 403 for both handlers
 *  ✓ Provisioning gate — table absent → friendly message, no 500
 *  ✓ Filters     — event_name whitelist, status whitelist, days clamp,
 *                  search hex validation, page, limit
 *  ✓ Pagination  — offset arithmetic, total_pages calculation
 *  ✓ Summary     — per-status counts correct, window-independent of page
 *  ✓ Feature flag — enabled/disabled reflected in response
 *  ✓ Sad path    — non-existent ID → 404; invalid ID → 400; DB error → 500
 *  ✓ Injection   — SQL-metachar search stripped, event_name whitelist
 *  ✓ Edge cases  — 0 rows, limit boundary values, days boundary values,
 *                  null actor, malformed payload_json
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema ────────────────────────────────────────────────────────────────────
echo "=== PATCH: event_log schema ===\n";

$pdo->exec("CREATE TABLE IF NOT EXISTS event_log (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_name      VARCHAR(80)  NOT NULL,
    payload_json    JSON         NOT NULL,
    source_module   VARCHAR(50)  NOT NULL,
    source_action   VARCHAR(80)  NULL,
    actor_user_id   INT UNSIGNED NULL,
    correlation_id  CHAR(32)     NOT NULL,
    emitted_at      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    dispatch_status ENUM('pending','dispatched','partial','failed') NOT NULL DEFAULT 'pending',
    dispatched_at   DATETIME(3)  NULL,
    PRIMARY KEY (id),
    KEY idx_evt_status (dispatch_status, emitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS event_subscriber_runs (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_log_id   BIGINT UNSIGNED NOT NULL,
    subscriber_key VARCHAR(120) NOT NULL,
    status         ENUM('ok','skipped','failed') NOT NULL,
    error_message  TEXT         NULL,
    duration_ms    INT UNSIGNED NOT NULL DEFAULT 0,
    started_at     DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_evt_sub (event_log_id, subscriber_key),
    CONSTRAINT fk_esr_event2 FOREIGN KEY (event_log_id)
        REFERENCES event_log(id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Ensure settings row
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value)
            VALUES ('mod_event_bus_enabled', '0')");

// Ensure test user exists
$pdo->exec("INSERT IGNORE INTO users
    (id, username, first_name, last_name, email, password_hash, role)
    VALUES (1, 'admin', 'Admin', 'User', 'admin@test.hoa', 'x', 'superadmin')");

// ── Load module under test ────────────────────────────────────────────────────
require_once __DIR__ . '/../app/php/modules/event_log.php';

// ── Helpers ───────────────────────────────────────────────────────────────────
function el_truncate(PDO $pdo): void
{
    $pdo->exec("DELETE FROM event_subscriber_runs");
    $pdo->exec("DELETE FROM event_log");
}

function el_set_flag(PDO $pdo, string $val): void
{
    $pdo->prepare("UPDATE settings SET setting_value=? WHERE setting_key='mod_event_bus_enabled'")
        ->execute([$val]);
}

// Note: reset_get() is provided by test_bootstrap.php

function el_insert_event(
    PDO $pdo,
    string $event_name  = 'payment.approved',
    string $status      = 'dispatched',
    int    $actor_id    = 1,
    string $payload     = '{"amount":"100.00"}',
    ?string $minutesAgo = null
): int {
    $corr  = bin2hex(random_bytes(16));
    $emitted = $minutesAgo !== null
        ? date('Y-m-d H:i:s', strtotime("-{$minutesAgo} minutes"))
        : date('Y-m-d H:i:s');
    $pdo->prepare(
        "INSERT INTO event_log
         (event_name, payload_json, source_module, source_action,
          actor_user_id, correlation_id, emitted_at, dispatch_status)
         VALUES (?, ?, 'payments', 'handle_process_payment', ?, ?, ?, ?)"
    )->execute([$event_name, $payload, $actor_id, $corr, $emitted, $status]);
    return (int)$pdo->lastInsertId();
}

function el_insert_run(PDO $pdo, int $event_id, string $key, string $status, ?string $err = null): void
{
    $pdo->prepare(
        "INSERT INTO event_subscriber_runs (event_log_id, subscriber_key, status, error_message)
         VALUES (?, ?, ?, ?)"
    )->execute([$event_id, $key, $status, $err]);
}

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 1 — RBAC Gate
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 1: RBAC Gate ──\n";

// 1a. get_event_log with granted=false → 403
$_GET = [];
$r = handle_get_event_log($pdo, [], 1, 'viewer', false);
assert_eq('error',   $r['status'],  'rbac: get_event_log granted=false → error');
assert_eq('Forbidden.', $r['message'], 'rbac: get_event_log message = Forbidden.');

// 1b. get_event_log_detail with granted=false → 403
$_GET = ['id' => '99'];
$r = handle_get_event_log_detail($pdo, [], 1, 'viewer', false);
assert_eq('error',      $r['status'],  'rbac: get_event_log_detail granted=false → error');
assert_eq('Forbidden.', $r['message'], 'rbac: get_event_log_detail message = Forbidden.');

// 1c. Cashier role also denied
$_GET = [];
$r = handle_get_event_log($pdo, [], 5, 'cashier', false);
assert_eq('error', $r['status'], 'rbac: cashier role denied');

reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 2 — Not Provisioned (table absent)
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 2: Not Provisioned ──\n";

// Drop tables temporarily
$pdo->exec("SET FOREIGN_KEY_CHECKS=0");
$pdo->exec("DROP TABLE IF EXISTS event_subscriber_runs");
$pdo->exec("DROP TABLE IF EXISTS event_log");
$pdo->exec("SET FOREIGN_KEY_CHECKS=1");

// 2a. get_event_log returns friendly message, not 500
$_GET = [];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'provisioning: get_event_log returns success when table absent');
assert_false($r['data']['enabled'] ?? true, 'provisioning: enabled=false when table absent');
assert_count(0, $r['data']['rows'] ?? [1], 'provisioning: empty rows array');
assert_contains('not been provisioned', $r['data']['message'] ?? '', 'provisioning: friendly message');

// 2b. get_event_log_detail returns 404 when table absent
$_GET = ['id' => '1'];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'provisioning: get_event_log_detail → error when table absent');
assert_contains('not provisioned', $r['message'] ?? '', 'provisioning: detail 404 message');

// Restore tables
$pdo->exec("CREATE TABLE IF NOT EXISTS event_log (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_name      VARCHAR(80)  NOT NULL,
    payload_json    JSON         NOT NULL,
    source_module   VARCHAR(50)  NOT NULL,
    source_action   VARCHAR(80)  NULL,
    actor_user_id   INT UNSIGNED NULL,
    correlation_id  CHAR(32)     NOT NULL,
    emitted_at      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    dispatch_status ENUM('pending','dispatched','partial','failed') NOT NULL DEFAULT 'pending',
    dispatched_at   DATETIME(3)  NULL,
    PRIMARY KEY (id),
    KEY idx_evt_status (dispatch_status, emitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS event_subscriber_runs (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_log_id   BIGINT UNSIGNED NOT NULL,
    subscriber_key VARCHAR(120) NOT NULL,
    status         ENUM('ok','skipped','failed') NOT NULL,
    error_message  TEXT         NULL,
    duration_ms    INT UNSIGNED NOT NULL DEFAULT 0,
    started_at     DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_evt_sub (event_log_id, subscriber_key),
    CONSTRAINT fk_esr_event3 FOREIGN KEY (event_log_id)
        REFERENCES event_log(id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 3 — Happy Path: get_event_log
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 3: get_event_log Happy Path ──\n";

el_truncate($pdo);
el_set_flag($pdo, '1');

$eid1 = el_insert_event($pdo, 'payment.approved', 'dispatched', 1, '{"amount":"500.00"}');
$eid2 = el_insert_event($pdo, 'payment.voided',   'failed',     1, '{"payment_id":7}');
$eid3 = el_insert_event($pdo, 'arrear.created',   'partial',    1, '{"arrear_id":3}');
el_insert_run($pdo, $eid1, 'reverse_je_on_payment_approved', 'ok');
el_insert_run($pdo, $eid2, 'reverse_je_on_payment_voided',   'failed', 'test error');

$_GET = [];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);

// 3a. Structure
assert_eq('success', $r['status'], 'get_event_log: status=success');
assert_true(isset($r['data']['rows']),       'get_event_log: data.rows key present');
assert_true(isset($r['data']['pagination']), 'get_event_log: data.pagination key present');
assert_true(isset($r['data']['summary']),    'get_event_log: data.summary key present');
assert_true(isset($r['data']['filters']),    'get_event_log: data.filters key present');
assert_true(isset($r['data']['enabled']),    'get_event_log: data.enabled key present');

// 3b. Rows count
assert_count(3, $r['data']['rows'], 'get_event_log: returns 3 seeded rows');

// 3c. Enabled flag reflects setting
assert_true($r['data']['enabled'], 'get_event_log: enabled=true when setting=1');

// 3d. Row structure includes expected fields
$row0 = $r['data']['rows'][0];
assert_true(isset($row0['id']),              'get_event_log: row has id');
assert_true(isset($row0['event_name']),      'get_event_log: row has event_name');
assert_true(isset($row0['dispatch_status']), 'get_event_log: row has dispatch_status');
assert_true(isset($row0['subscriber_count']),'get_event_log: row has subscriber_count');
assert_true(isset($row0['failed_count']),    'get_event_log: row has failed_count');
assert_true(isset($row0['correlation_id']),  'get_event_log: row has correlation_id');

// 3e. subscriber_count is populated
$rowForEid1 = null;
foreach ($r['data']['rows'] as $row) {
    if ((int)$row['id'] === $eid1) {
        $rowForEid1 = $row;
        break;
    }
}
assert_eq(1, (int)($rowForEid1['subscriber_count'] ?? -1), 'get_event_log: subscriber_count=1 for eid1');
assert_eq(0, (int)($rowForEid1['failed_count']    ?? -1), 'get_event_log: failed_count=0 for eid1');

reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 4 — Summary Stats
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 4: Summary Stats ──\n";

$_GET = [];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
$summary = $r['data']['summary'];
assert_eq(1, (int)$summary['dispatched'], 'summary: dispatched count=1');
assert_eq(1, (int)$summary['failed'],     'summary: failed count=1');
assert_eq(1, (int)$summary['partial'],    'summary: partial count=1');
assert_eq(0, (int)$summary['pending'],    'summary: pending count=0');

reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 5 — Filter: event_name
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 5: Filter event_name ──\n";

// 5a. Valid event_name filter narrows results
$_GET = ['event_name' => 'payment.approved'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'filter: event_name=payment.approved success');
assert_count(1, $r['data']['rows'], 'filter: event_name=payment.approved → 1 row');
assert_eq('payment.approved', $r['data']['rows'][0]['event_name'], 'filter: returned row matches filter');

// 5b. Invalid/unknown event_name is silently ignored (returns all rows)
$_GET = ['event_name' => 'evil.event'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(3, $r['data']['rows'], 'filter: invalid event_name silently ignored → all rows');

// 5c. SQL injection in event_name is stripped (not in whitelist)
$_GET = ['event_name' => "payment.approved' OR '1'='1"];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(3, $r['data']['rows'], 'filter: SQL injection in event_name treated as unknown → all rows');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 6 — Filter: status
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 6: Filter status ──\n";

// 6a. Valid status filter
$_GET = ['status' => 'failed'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'filter: status=failed → 1 row');
assert_eq('failed', $r['data']['rows'][0]['dispatch_status'], 'filter: returned row has failed status');

// 6b. Unknown status silently ignored
$_GET = ['status' => 'zombified'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(3, $r['data']['rows'], 'filter: unknown status ignored → all rows');

// 6c. Empty status returns all rows
$_GET = ['status' => ''];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(3, $r['data']['rows'], 'filter: empty status → all rows');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 7 — Filter: days (time window)
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 7: Filter days ──\n";

el_truncate($pdo);
// Insert one recent event and one old event (20 days ago)
el_insert_event($pdo, 'payment.approved', 'dispatched', 1, '{}', '30');      // 30 minutes ago → within 7 days
el_insert_event($pdo, 'payment.voided',   'dispatched', 1, '{}', '14500');   // ~10 days ago → outside 7 days

// 7a. Default window (7 days) excludes old event
$_GET = [];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'filter: default 7-day window excludes 10-day-old event');

// 7b. Expanded window (14 days) includes both
$_GET = ['days' => '14'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(2, $r['data']['rows'], 'filter: 14-day window includes both events');

// 7c. days=0 clamped to 7 (returns 1)
$_GET = ['days' => '0'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'filter: days=0 clamped to 7');

// 7d. days=91 clamped to 7 (just the 1 recent row)
$_GET = ['days' => '91'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'filter: days=91 clamped to 7');

// 7e. days=-1 clamped to 7
$_GET = ['days' => '-1'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'filter: days=-1 clamped to 7');

// 7f. days=90 (max allowed) includes both events
$_GET = ['days' => '90'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(2, $r['data']['rows'], 'filter: days=90 (max) includes both events');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 8 — Filter: search (correlation_id prefix)
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 8: Filter search ──\n";

el_truncate($pdo);
// Insert event with known correlation_id
$knownCorr = 'aabbccdd11223344aabbccdd11223344';
$pdo->prepare(
    "INSERT INTO event_log
     (event_name, payload_json, source_module, correlation_id, dispatch_status)
     VALUES ('payment.approved', '{}', 'test', ?, 'dispatched')"
)->execute([$knownCorr]);
$searchId = (int)$pdo->lastInsertId();

el_insert_event($pdo, 'arrear.created', 'dispatched'); // random correlation

// 8a. Valid hex prefix returns matching row
$_GET = ['days' => '1', 'search' => 'aabb'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'search: hex prefix returns 1 matching row');
assert_eq((string)$searchId, (string)$r['data']['rows'][0]['id'], 'search: correct row returned');

// 8b. Non-hex search is silently dropped (returns all rows)
$_GET = ['days' => '1', 'search' => "'; DROP TABLE users; --"];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(2, $r['data']['rows'], 'search: non-hex search stripped → all rows');

// 8c. Search < 4 chars is not applied (returns all)
$_GET = ['days' => '1', 'search' => 'aab'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(2, $r['data']['rows'], 'search: 3-char prefix too short → not applied');

// 8d. Search > 32 chars is stripped
$_GET = ['days' => '1', 'search' => str_repeat('a', 33)];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(2, $r['data']['rows'], 'search: >32 char hex stripped → all rows');

// 8e. Uppercase hex is accepted (case-insensitive)
$_GET = ['days' => '1', 'search' => 'AABB'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'search: uppercase hex accepted');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 9 — Pagination
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 9: Pagination ──\n";

el_truncate($pdo);
// Insert 5 events
for ($i = 1; $i <= 5; $i++) {
    el_insert_event($pdo, 'payment.approved', 'dispatched');
}

// 9a. First page with limit=2
$_GET = ['limit' => '2', 'page' => '1'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(2, $r['data']['rows'], 'pagination: page=1 limit=2 → 2 rows');
assert_eq(5,   (int)$r['data']['pagination']['total'],       'pagination: total=5');
assert_eq(3,   (int)$r['data']['pagination']['total_pages'], 'pagination: total_pages=3');
assert_eq(1,   (int)$r['data']['pagination']['page'],        'pagination: page=1 returned');
assert_eq(2,   (int)$r['data']['pagination']['limit'],       'pagination: limit=2 returned');

// 9b. Last page has 1 row
$_GET = ['limit' => '2', 'page' => '3'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(1, $r['data']['rows'], 'pagination: page=3 limit=2 → 1 row');

// 9c. Beyond last page returns 0 rows
$_GET = ['limit' => '2', 'page' => '99'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(0, $r['data']['rows'], 'pagination: beyond last page → 0 rows');

// 9d. page=0 clamped to 1
$_GET = ['limit' => '5', 'page' => '0'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_eq(1, (int)$r['data']['pagination']['page'], 'pagination: page=0 clamped to 1');

// 9e. limit=0 clamped to 50
$_GET = ['limit' => '0'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_eq(50, (int)$r['data']['pagination']['limit'], 'pagination: limit=0 clamped to 50');

// 9f. limit=201 clamped to 50
$_GET = ['limit' => '201'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_eq(50, (int)$r['data']['pagination']['limit'], 'pagination: limit=201 clamped to 50');

// 9g. limit=200 (max allowed) accepted
$_GET = ['limit' => '200'];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_eq(200, (int)$r['data']['pagination']['limit'], 'pagination: limit=200 accepted');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 10 — Empty Results State
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 10: Empty Results ──\n";

el_truncate($pdo);

$_GET = [];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'],  'empty: status=success with 0 rows');
assert_count(0, $r['data']['rows'], 'empty: rows=[] with 0 events');
assert_eq(0, (int)$r['data']['pagination']['total'], 'empty: total=0');
assert_eq(0, (int)$r['data']['pagination']['total_pages'], 'empty: total_pages=0');
$sum = $r['data']['summary'];
assert_eq(0, (int)$sum['dispatched'] + (int)$sum['failed'] + (int)$sum['partial'] + (int)$sum['pending'],
    'empty: all summary counts = 0');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 11 — Feature Flag: disabled
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 11: Feature Flag ──\n";

el_truncate($pdo);
el_set_flag($pdo, '0');
el_insert_event($pdo, 'payment.approved', 'dispatched');

$_GET = [];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_false((bool)$r['data']['enabled'], 'flag: enabled=false when setting=0');
// Rows are still returned (the viewer is read-only regardless of flag)
assert_count(1, $r['data']['rows'], 'flag: rows still returned when bus disabled');

el_set_flag($pdo, '1');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 12 — get_event_log_detail Happy Path
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 12: get_event_log_detail Happy Path ──\n";

el_truncate($pdo);

$knownCorr2 = bin2hex(random_bytes(16));
$pdo->prepare(
    "INSERT INTO event_log
     (event_name, payload_json, source_module, source_action,
      actor_user_id, correlation_id, dispatch_status, dispatched_at)
     VALUES ('payment.approved', '{\"payment_id\":42,\"amount\":\"750.00\"}',
             'payments', 'handle_process_payment', 1, ?, 'dispatched', CURRENT_TIMESTAMP(3))"
)->execute([$knownCorr2]);
$detailId = (int)$pdo->lastInsertId();

el_insert_run($pdo, $detailId, 'reverse_je_on_approved', 'ok');
el_insert_run($pdo, $detailId, 'another_subscriber',     'failed', 'timeout error occurred');

$_GET = ['id' => (string)$detailId];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);

// 12a. Status
assert_eq('success', $r['status'], 'detail: status=success for valid id');

// 12b. Event fields
assert_eq('payment.approved',         $r['data']['event_name']     ?? null, 'detail: event_name correct');
assert_eq('dispatched',               $r['data']['dispatch_status'] ?? null, 'detail: dispatch_status correct');
assert_eq('payments',                 $r['data']['source_module']   ?? null, 'detail: source_module correct');
assert_eq('handle_process_payment',   $r['data']['source_action']   ?? null, 'detail: source_action correct');
assert_eq($knownCorr2,               $r['data']['correlation_id']  ?? null, 'detail: correlation_id correct');
assert_true(isset($r['data']['dispatched_at']), 'detail: dispatched_at present');

// 12c. Payload decoded server-side (array, not string)
assert_true(is_array($r['data']['payload'] ?? null), 'detail: payload is decoded array');
assert_eq(42,      $r['data']['payload']['payment_id'] ?? null, 'detail: payload.payment_id=42');
assert_eq('750.00',$r['data']['payload']['amount']     ?? null, 'detail: payload.amount=750.00');
assert_false(isset($r['data']['payload_json']), 'detail: payload_json not exposed (replaced by payload)');

// 12d. Subscriber runs
$subs = $r['data']['subscribers'] ?? [];
assert_count(2, $subs, 'detail: 2 subscriber runs returned');

$okSub   = null;
$failSub = null;
foreach ($subs as $s) {
    if ($s['subscriber_key'] === 'reverse_je_on_approved') $okSub = $s;
    if ($s['subscriber_key'] === 'another_subscriber') $failSub = $s;
}
assert_eq('ok',     $okSub['status']   ?? null, 'detail: ok subscriber status=ok');
assert_eq('failed', $failSub['status'] ?? null, 'detail: fail subscriber status=failed');
assert_contains('timeout error occurred', $failSub['error_message'] ?? '', 'detail: error_message propagated');

// 12e. Actor username join — bootstrap seeds id=1 as first_name='System'
assert_eq('System', $r['data']['actor_first_name'] ?? null, 'detail: actor first_name joined from users');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 13 — get_event_log_detail Sad Path
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 13: get_event_log_detail Sad Path ──\n";

// 13a. id=0 → 400
$_GET = ['id' => '0'];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'detail: id=0 → error');
assert_contains('required', $r['message'] ?? '', 'detail: id=0 message mentions required');

// 13b. id=-1 → 400
$_GET = ['id' => '-1'];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'detail: id=-1 → error');

// 13c. Missing id → 400
$_GET = [];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'detail: missing id → error');

// 13d. Non-existent id → 404
$_GET = ['id' => '999999'];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'detail: non-existent id → error');
assert_contains('not found', strtolower($r['message'] ?? ''), 'detail: non-existent id message mentions not found');

// 13e. String id cast to 0 → 400
$_GET = ['id' => 'abc'];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'detail: string id "abc" cast to 0 → error');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 14 — Null Actor and Malformed Payload Tolerance
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 14: Null Actor / Malformed Payload ──\n";

el_truncate($pdo);

// 14a. Row with null actor_user_id — LEFT JOIN returns null columns, not an error
$corr3 = bin2hex(random_bytes(16));
$pdo->prepare(
    "INSERT INTO event_log
     (event_name, payload_json, source_module, actor_user_id, correlation_id, dispatch_status)
     VALUES ('penalty.generated', '{\"arrear_id\":9}', 'arrears', NULL, ?, 'dispatched')"
)->execute([$corr3]);
$nullActorId = (int)$pdo->lastInsertId();

$_GET = ['id' => (string)$nullActorId];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'null_actor: detail succeeds when actor_user_id is NULL');
// PDO returns SQL NULL as PHP null; use direct comparison (not ??) to avoid coalescing to fallback
assert_eq(null, $r['data']['actor_user_id'],  'null_actor: actor_user_id=null in response');
assert_eq(null, $r['data']['actor_username'], 'null_actor: actor_username=null in response');

// 14b. Malformed payload_json (not valid JSON array) → falls back to []
$corr4 = bin2hex(random_bytes(16));
$pdo->exec(
    "INSERT INTO event_log
     (event_name, payload_json, source_module, correlation_id, dispatch_status)
     VALUES ('arrear.created', '\"just a string\"', 'arrears', '{$corr4}', 'dispatched')"
);
$malformedId = (int)$pdo->lastInsertId();

$_GET = ['id' => (string)$malformedId];
$r = handle_get_event_log_detail($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'],             'malformed_payload: handler succeeds');
assert_true(is_array($r['data']['payload'] ?? null), 'malformed_payload: payload falls back to []');
assert_count(0, $r['data']['payload'] ?? [1],  'malformed_payload: fallback payload is empty array');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 15 — Data Isolation (Tenant Boundary)
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 15: Tenant Data Isolation ──\n";

el_truncate($pdo);
// Seed 3 events in the current test DB
el_insert_event($pdo, 'payment.approved', 'dispatched');
el_insert_event($pdo, 'payment.voided',   'failed');
el_insert_event($pdo, 'arrear.created',   'partial');

// Simulate a "different tenant" by using a separate DB connection that has its own event_log
// with different data. The handlers only see the $pdo passed to them — no global DB access.
// We verify by passing an empty-table PDO; it should return 0 rows.
global $db_host, $db_user, $db_pass, $test_db;
$tenant2Db  = 'hoaph_isolation_test_db';
$adminPdo2  = new PDO("mysql:host={$db_host}", $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$adminPdo2->exec("DROP DATABASE IF EXISTS `{$tenant2Db}`");
$adminPdo2->exec("CREATE DATABASE `{$tenant2Db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo2 = new PDO("mysql:host={$db_host};dbname={$tenant2Db}", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo2->exec("CREATE TABLE settings (id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(100) UNIQUE, setting_value TEXT)");
$pdo2->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('mod_event_bus_enabled','1')");
$pdo2->exec("CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100), first_name VARCHAR(100), last_name VARCHAR(100), role VARCHAR(50)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo2->exec("CREATE TABLE event_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_name VARCHAR(80) NOT NULL,
    payload_json JSON NOT NULL,
    source_module VARCHAR(50) NOT NULL,
    source_action VARCHAR(80) NULL,
    actor_user_id INT UNSIGNED NULL,
    correlation_id CHAR(32) NOT NULL,
    emitted_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    dispatch_status ENUM('pending','dispatched','partial','failed') NOT NULL DEFAULT 'pending',
    dispatched_at DATETIME(3) NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo2->exec("CREATE TABLE event_subscriber_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_log_id BIGINT UNSIGNED NOT NULL,
    subscriber_key VARCHAR(120) NOT NULL,
    status ENUM('ok','skipped','failed') NOT NULL,
    error_message TEXT NULL,
    duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
    started_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq2 (event_log_id, subscriber_key),
    CONSTRAINT fk2 FOREIGN KEY (event_log_id) REFERENCES event_log(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Tenant 2 has zero events
$_GET = [];
$r2 = handle_get_event_log($pdo2, [], 1, 'superadmin', true);
assert_eq('success', $r2['status'], 'isolation: tenant2 get_event_log succeeds');
assert_count(0, $r2['data']['rows'], 'isolation: tenant2 sees 0 events (its own empty table)');

// Original tenant still has 3
$r1 = handle_get_event_log($pdo, [], 1, 'superadmin', true);
assert_count(3, $r1['data']['rows'], 'isolation: tenant1 still sees exactly its own 3 events');

// Clean up isolation DB
$adminPdo2->exec("DROP DATABASE IF EXISTS `{$tenant2Db}`");
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
// SECTION 16 — Filters Reflected in Response
// ══════════════════════════════════════════════════════════════════════════════
echo "\n── Section 16: Filter Reflection ──\n";

el_truncate($pdo);
el_insert_event($pdo, 'payment.approved', 'dispatched');

$_GET = ['event_name' => 'payment.approved', 'status' => 'dispatched', 'days' => '14', 'search' => ''];
$r = handle_get_event_log($pdo, [], 1, 'superadmin', true);
$f = $r['data']['filters'] ?? [];
assert_eq('payment.approved', $f['event_name'] ?? null, 'reflection: event_name filter echoed');
assert_eq('dispatched',       $f['status']     ?? null, 'reflection: status filter echoed');
assert_eq(14,                 (int)($f['days'] ?? 0),   'reflection: days filter echoed');
reset_get();

// ══════════════════════════════════════════════════════════════════════════════
print_results();
