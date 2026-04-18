<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/collection.php
 *
 * Covers: CRUD, validation, superadmin-only delete.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ───────────────────────────────────────────────
echo "=== PATCH: collection_logs schema ===\n";
foreach ([
    'user_id'         => "INT DEFAULT NULL",
    'contact_date'    => "DATE DEFAULT NULL",
    'contact_type'    => "VARCHAR(50) DEFAULT NULL",
    'status'          => "VARCHAR(50) DEFAULT NULL",
    'amount_promised' => "DECIMAL(12,2) DEFAULT NULL",
    'promised_date'   => "DATE DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM collection_logs LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE collection_logs ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/collection.php';

$ADMIN = 1;
$PROP1 = 1;

// ── 1. Get collection logs (empty) ──────────────────────────────
$r = handle_get_collection_logs($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get collection logs');

// ── 2. Log collection attempt ───────────────────────────────────
$r = handle_log_collection_attempt($pdo, [
    'property_id'    => $PROP1,
    'contact_date'   => '2025-06-01',
    'contact_type'   => 'phone',
    'status'         => 'contacted',
    'notes'          => 'Spoke with owner, will pay next week',
    'amount_promised' => '5000.00',
    'promised_date'   => '2025-06-08',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Log collection attempt');

$logId = (int)$pdo->query("SELECT id FROM collection_logs ORDER BY id DESC LIMIT 1")->fetchColumn();

// ── 3. Get logs with data ───────────────────────────────────────
$r = handle_get_collection_logs($pdo, ['property_id' => $PROP1], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get logs for property');

// ── 4. Validation: missing property_id ──────────────────────────
$r = handle_log_collection_attempt($pdo, [
    'contact_date' => '2025-06-01',
    'contact_type' => 'email',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing property_id rejected');

// ── 5. Delete (superadmin) ──────────────────────────────────────
$r = handle_delete_collection_log($pdo, ['id' => $logId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete collection log');

$count = (int)$pdo->query("SELECT COUNT(*) FROM collection_logs WHERE id = {$logId}")->fetchColumn();
assert_eq(0, $count, 'Log deleted from DB');

// ── 6. Delete requires superadmin ───────────────────────────────
handle_log_collection_attempt($pdo, [
    'property_id' => $PROP1, 'contact_date' => '2025-06-02', 'contact_type' => 'visit', 'status' => 'no_response',
], $ADMIN, 'superadmin', true);
$logId2 = (int)$pdo->query("SELECT id FROM collection_logs ORDER BY id DESC LIMIT 1")->fetchColumn();

$r = handle_delete_collection_log($pdo, ['id' => $logId2], $ADMIN, 'admin', true);
assert_eq('error', $r['status'], 'Non-superadmin cannot delete');

// ── 7. Audit trail ──────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'COLLECTION%'")->fetchColumn();
assert_true((int)$log >= 1, 'Collection audit trail exists');

print_results();
