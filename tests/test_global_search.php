<?php
declare(strict_types=1);

/**
 * Global Search (G8) – regression tests.
 *
 * Covers the 5 mandatory axes:
 *   1. Happy Path        – returns hits in expected domains
 *   2. Validation        – empty / short / over-long queries
 *   3. Authorization     – $granted=false rejected; per-domain RBAC enforced
 *   4. Edge cases        – LIKE metacharacters, unicode, malicious strings
 *   5. Business logic    – domain whitelist, LIMIT cap, multi-tenant scope
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: tables/columns the bootstrap omits ─────────────────────

// Bootstrap creates `concerns` with `subject NOT NULL` (legacy) — production uses `title`.
// Patch both: add a nullable `title` column, and relax `subject` so seeds can omit it.
$cols = $pdo->query("SHOW COLUMNS FROM concerns LIKE 'title'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE concerns ADD COLUMN title VARCHAR(255) DEFAULT NULL AFTER category");
}
$subj = $pdo->query("SHOW COLUMNS FROM concerns LIKE 'subject'")->fetch(PDO::FETCH_ASSOC);
if ($subj && stripos((string)$subj['Null'], 'YES') === false) {
    $pdo->exec("ALTER TABLE concerns MODIFY subject VARCHAR(255) DEFAULT NULL");
}

// Bootstrap does not create `construction_permits`. Create a minimal compatible table.
$pdo->exec("CREATE TABLE IF NOT EXISTS construction_permits (
    id INT AUTO_INCREMENT PRIMARY KEY,
    permit_number VARCHAR(50) NOT NULL UNIQUE,
    property_id INT DEFAULT NULL,
    project_description TEXT,
    status VARCHAR(50) DEFAULT 'pending',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// ── Stub the permission helper so the handler can resolve it ───────────────
// In production, hasPermissionWithRoleFallback() is defined inside api.php.
// Since we don't include api.php (it would also boot the dispatcher), provide a stub.
if (!function_exists('hasPermissionWithRoleFallback')) {
    function hasPermissionWithRoleFallback(string|array $key, ?array $perms, string $role): bool {
        // Test stub: superadmin/admin see everything; cashier sees payments only;
        // guard sees nothing relevant; auditor sees most.
        $rolePerms = [
            'superadmin' => ['dashboard', 'properties', 'owners', 'payments', 'pos', 'construction_permits', 'concerns'],
            'admin'      => ['dashboard', 'properties', 'owners', 'payments', 'pos', 'construction_permits', 'concerns'],
            'cashier'    => ['dashboard', 'pos', 'payments'],
            'auditor'    => ['dashboard', 'properties', 'payments'],
            'guard'      => ['dashboard'],
        ];
        $allowed = $rolePerms[$role] ?? ['dashboard'];
        $keys = is_array($key) ? $key : [$key];
        foreach ($keys as $k) {
            if (in_array($k, $allowed, true)) { return true; }
        }
        return false;
    }
}

// Resolve handler path: local layout is `app/php/modules/...`, VPS deployed layout is `php/modules/...`.
$handlerPath = __DIR__ . '/../app/php/modules/global_search.php';
if (!is_file($handlerPath)) {
    $handlerPath = __DIR__ . '/../php/modules/global_search.php';
}
require_once $handlerPath;

// ── Seed data ───────────────────────────────────────────────────────────────

$pdo->exec("DELETE FROM payments");
$pdo->exec("DELETE FROM properties");
$pdo->exec("DELETE FROM owners");
$pdo->exec("DELETE FROM concerns");
$pdo->exec("DELETE FROM construction_permits");

$pdo->exec("INSERT INTO owners (id, first_name, last_name, email, phone) VALUES
    (1, 'Juan',  'Dela Cruz', 'juan@example.com',     '09171111111'),
    (2, 'Maria', 'Santos',    'maria.s@example.com',  '09172222222'),
    (3, 'Jose',  'Rizal',     'rizal@example.com',    '09173333333')");

$pdo->exec("INSERT INTO properties (id, block, lot, owner_id) VALUES
    (10, 1, 5,  1),
    (11, 2, 8,  2),
    (12, 3, 12, 3)");

$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, payment_type, amount) VALUES
    (100, 10, '2025-01-15', 'OR-2025-0001', 'monthly_due', 1500.00),
    (101, 11, '2025-02-20', 'OR-2025-0042', 'special_assessment', 2500.00),
    (102, 12, '2025-03-10', 'OR-2025-0099', 'monthly_due', 1500.00)");

$pdo->exec("INSERT INTO construction_permits (id, permit_number, property_id, project_description, status) VALUES
    (200, 'CP-2025-001', 10, 'Two-storey extension with roof deck', 'approved'),
    (201, 'CP-2025-002', 11, 'Perimeter fence repair', 'pending')");

$pdo->exec("INSERT INTO concerns (id, ticket_number, property_id, title, description, status) VALUES
    (300, 'TKT-001', 10, 'Streetlight broken near gate', 'Has been off for three nights', 'open'),
    (301, 'TKT-002', 11, 'Flooded drainage', 'After heavy rain, water overflows', 'in_progress')");

echo "\n=== Global Search (G8) ===\n\n";

// ───────────────────────────────────────────────────────────────────────────
// Section 1 – Happy Path
// ───────────────────────────────────────────────────────────────────────────
echo "-- Happy Path --\n";

$res = handle_global_search($pdo, ['q' => 'Maria'], 1, 'admin', true);
assert_eq('success', $res['status'], 'admin search "Maria" returns success');
$ownerHits = array_filter($res['data'], fn($r) => $r['domain'] === 'owners');
assert_gt(0, count($ownerHits), 'admin search "Maria" returns at least one owner hit');

$res = handle_global_search($pdo, ['q' => 'OR-2025-0042'], 1, 'admin', true);
$payHits = array_filter($res['data'], fn($r) => $r['domain'] === 'payments');
assert_eq(1, count($payHits), 'exact OR number lookup returns exactly one payment');

$res = handle_global_search($pdo, ['q' => 'CP-2025'], 1, 'admin', true);
$permitHits = array_filter($res['data'], fn($r) => $r['domain'] === 'permits');
assert_eq(2, count($permitHits), 'permit prefix returns both seeded permits');

$res = handle_global_search($pdo, ['q' => 'streetlight'], 1, 'admin', true);
$concernHits = array_filter($res['data'], fn($r) => $r['domain'] === 'concerns');
assert_eq(1, count($concernHits), 'concern title search returns exactly one match');

// All result rows must carry the canonical 6-key shape.
$res = handle_global_search($pdo, ['q' => 'Blk 1'], 1, 'admin', true);
$row = $res['data'][0] ?? null;
if ($row !== null) {
    foreach (['domain', 'id', 'label', 'sublabel', 'route', 'icon'] as $k) {
        assert_true(array_key_exists($k, $row), "result row carries key '$k'");
    }
} else {
    assert_true(false, 'expected at least one Blk 1 hit');
}

// ───────────────────────────────────────────────────────────────────────────
// Section 2 – Validation
// ───────────────────────────────────────────────────────────────────────────
echo "\n-- Validation --\n";

$res = handle_global_search($pdo, ['q' => ''], 1, 'admin', true);
assert_eq(0, count($res['data']), 'empty q returns no rows');
assert_eq(0, $res['meta']['total'], 'empty q meta.total = 0');

$res = handle_global_search($pdo, ['q' => 'a'], 1, 'admin', true);
assert_eq(0, count($res['data']), 'single-char q returns no rows (min length 2)');

$longQ = str_repeat('x', 200);
$res = handle_global_search($pdo, ['q' => $longQ], 1, 'admin', true);
assert_eq('success', $res['status'], 'over-long q is truncated, not rejected');
assert_true(mb_strlen($res['meta']['q']) <= 80, 'q is truncated to <= 80 chars');

$res = handle_global_search($pdo, ['q' => 'Maria', 'limit' => 9999], 1, 'admin', true);
assert_true($res['meta']['limit'] <= 25, 'limit is capped at 25');

$res = handle_global_search($pdo, ['q' => 'Maria', 'limit' => -5], 1, 'admin', true);
assert_eq(1, $res['meta']['limit'], 'negative limit clamps to 1');

// ───────────────────────────────────────────────────────────────────────────
// Section 3 – Authorization
// ───────────────────────────────────────────────────────────────────────────
echo "\n-- Authorization --\n";

$threw = false;
try {
    handle_global_search($pdo, ['q' => 'Maria'], 1, 'admin', false);
} catch (Throwable $e) {
    $threw = true;
}
assert_true($threw, '$granted=false throws Permission denied');

// Cashier should see only payments (per stub: pos+payments).
$res = handle_global_search($pdo, ['q' => 'Maria'], 2, 'cashier', true);
$ownerHits = array_filter($res['data'], fn($r) => $r['domain'] === 'owners');
assert_eq(0, count($ownerHits), 'cashier does NOT see owner PII via search');

// Cashier searching an OR number SHOULD return the payment.
$res = handle_global_search($pdo, ['q' => 'OR-2025-0001'], 2, 'cashier', true);
$payHits = array_filter($res['data'], fn($r) => $r['domain'] === 'payments');
assert_eq(1, count($payHits), 'cashier CAN search OR numbers (has payments perm)');

// Guard role: dashboard only — should get empty result.
$res = handle_global_search($pdo, ['q' => 'Maria'], 3, 'guard', true);
assert_eq(0, count($res['data']), 'guard with dashboard-only sees no results');

// ───────────────────────────────────────────────────────────────────────────
// Section 4 – Edge cases (LIKE metacharacters, unicode, injection attempts)
// ───────────────────────────────────────────────────────────────────────────
echo "\n-- Edge cases --\n";

// Insert a row with LIKE metacharacters in a real value.
$pdo->exec("INSERT INTO owners (id, first_name, last_name, email) VALUES
    (4, 'Ann_underscore', 'Test', 'ann_test@example.com'),
    (5, 'Bo%percent',     'Test', 'bo_test@example.com')");

// `_` should match literally, not as wildcard.
$res = handle_global_search($pdo, ['q' => 'Ann_underscore'], 1, 'admin', true);
$hits = array_filter($res['data'], fn($r) => $r['domain'] === 'owners');
assert_eq(1, count($hits), 'underscore is treated as literal, not wildcard');

$res = handle_global_search($pdo, ['q' => 'Bo%percent'], 1, 'admin', true);
$hits = array_filter($res['data'], fn($r) => $r['domain'] === 'owners');
assert_eq(1, count($hits), 'percent is treated as literal, not wildcard');

// Backslash literal must not blow up the ESCAPE clause.
$res = handle_global_search($pdo, ['q' => 'foo\\bar'], 1, 'admin', true);
assert_eq('success', $res['status'], 'backslash in query does not cause SQL error');

// SQL injection attempt in q
$inj = "Maria'; DROP TABLE owners; --";
$res = handle_global_search($pdo, ['q' => $inj], 1, 'admin', true);
assert_eq('success', $res['status'], 'SQL injection attempt in q is harmless');
$ownersStillExist = (int)$pdo->query("SELECT COUNT(*) FROM owners")->fetchColumn();
assert_gt(0, $ownersStillExist, 'owners table survived injection attempt');

// Unicode
$pdo->exec("INSERT INTO owners (id, first_name, last_name) VALUES (6, 'Niño', 'García')");
$res = handle_global_search($pdo, ['q' => 'Niño'], 1, 'admin', true);
$hits = array_filter($res['data'], fn($r) => $r['domain'] === 'owners');
assert_gt(0, count($hits), 'unicode (Niño) matches owner');

// ───────────────────────────────────────────────────────────────────────────
// Section 5 – Business logic (domain filter, LIMIT cap, shape consistency)
// ───────────────────────────────────────────────────────────────────────────
echo "\n-- Business logic --\n";

// Domain filter limits the fan-out.
$res = handle_global_search($pdo, ['q' => 'OR-2025', 'domains' => 'payments'], 1, 'admin', true);
$nonPay = array_filter($res['data'], fn($r) => $r['domain'] !== 'payments');
assert_eq(0, count($nonPay), 'domains=payments filters out non-payment hits');

// Bogus domain in filter is silently ignored, full whitelist applies.
$res = handle_global_search($pdo, ['q' => 'OR-2025', 'domains' => 'bogus_table'], 1, 'admin', true);
assert_eq('success', $res['status'], 'unknown domain falls back to whitelist');

// Per-domain LIMIT honored
for ($i = 0; $i < 30; $i++) {
    $pdo->exec("INSERT INTO owners (first_name, last_name) VALUES ('SpamUser{$i}', 'Bulk')");
}
$res = handle_global_search($pdo, ['q' => 'SpamUser', 'limit' => 5], 1, 'admin', true);
$ownerHits = array_filter($res['data'], fn($r) => $r['domain'] === 'owners');
assert_true(count($ownerHits) <= 5, 'per-domain LIMIT 5 honored');

// Meta carries q + domains + total
assert_eq('SpamUser', $res['meta']['q'], 'meta.q echoes back input');
assert_true(is_array($res['meta']['domains']), 'meta.domains is an array');
assert_eq(count($res['data']), $res['meta']['total'], 'meta.total matches data length');

print_results();
exit($tests_failed > 0 ? 1 : 0);
