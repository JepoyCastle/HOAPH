<?php
/**
 * Unit tests for app/php/modules/payment_proofs.php
 *
 * Covers: get_payment_proofs, update_payment_proof, delete_payment_proof
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: payment_proofs ──────────────────────────────────────────
echo "=== PATCH: payment_proofs schema ===\n";
$pp_cols = [
    'account_id'     => "INT DEFAULT NULL",
    'reference_no'   => "VARCHAR(100) DEFAULT NULL",
    'payment_method' => "VARCHAR(50) DEFAULT NULL",
    'image_path'     => "VARCHAR(500) DEFAULT NULL",
    'submitted_at'   => "DATETIME DEFAULT CURRENT_TIMESTAMP",
    'review_note'    => "TEXT DEFAULT NULL",
];
foreach ($pp_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payment_proofs LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payment_proofs ADD COLUMN {$col} {$def}");
        echo "  Added payment_proofs.{$col}\n";
    }
}

require_once __DIR__ . '/../app/php/modules/payment_proofs.php';

// ── Seed test data ──────────────────────────────────────────────────────────
// Seed a homeowner_account
$pdo->exec("INSERT INTO homeowner_accounts (property_id, owner_id, username, password_hash)
            VALUES (1, 1, 'homeowner1', 'hash123')");
$ha_id = (int)$pdo->lastInsertId();

// Seed payment proofs
$pdo->exec("INSERT INTO payment_proofs (property_id, account_id, payment_type, amount, reference_no, payment_method, image_path, status, submitted_at)
            VALUES (1, {$ha_id}, 'dues', 2500.00, 'REF001', 'gcash', '/uploads/proof1.jpg', 'Pending', NOW())");
$proof1_id = (int)$pdo->lastInsertId();

$pdo->exec("INSERT INTO payment_proofs (property_id, account_id, payment_type, amount, reference_no, payment_method, image_path, status, submitted_at)
            VALUES (2, NULL, 'bond', 5000.00, 'REF002', 'bank_transfer', '/uploads/proof2.jpg', 'Pending', NOW())");
$proof2_id = (int)$pdo->lastInsertId();

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get payment proofs ───────────────────────────────────────────────────
$r = handle_get_payment_proofs($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_proofs: status');
assert_eq(2, count($r['data']), 'get_proofs: 2 proofs');

// ── 2. Verify proof data ───────────────────────────────────────────────────
$proof = $r['data'][0]; // Most recent first (proof2)
assert_true(isset($proof['property_label']), 'get_proofs: has property_label');
assert_true(isset($proof['status']), 'get_proofs: has status');

// ── 3. Update proof status — Verified ───────────────────────────────────────
$r = handle_update_payment_proof($pdo, [
    'proof_id'    => $proof1_id,
    'status'      => 'Verified',
    'review_note' => 'Confirmed via GCash reference',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update_proof: verified');
assert_contains('Verified', $r['message'], 'update_proof: msg has status');

// Verify in DB
$st = $pdo->prepare("SELECT status, review_note, reviewed_by FROM payment_proofs WHERE id = ?");
$st->execute([$proof1_id]);
$row = $st->fetch(PDO::FETCH_ASSOC);
assert_eq('Verified', $row['status'], 'update_proof: DB status');
assert_eq(1, (int)$row['reviewed_by'], 'update_proof: reviewed_by');
assert_eq('Confirmed via GCash reference', $row['review_note'], 'update_proof: review_note');

// ── 4. Update proof status — Rejected ───────────────────────────────────────
$r = handle_update_payment_proof($pdo, [
    'proof_id'    => $proof2_id,
    'status'      => 'Rejected',
    'review_note' => 'Blurry image',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update_proof: rejected');

// ── 5. Update proof status — Recorded ───────────────────────────────────────
$r = handle_update_payment_proof($pdo, [
    'proof_id' => $proof1_id,
    'status'   => 'Recorded',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update_proof: recorded');

// ── 6. Update proof — invalid status ────────────────────────────────────────
$r = handle_update_payment_proof($pdo, [
    'proof_id' => $proof1_id,
    'status'   => 'bogus',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update_proof: invalid status');

// ── 7. Update proof — missing proof_id ──────────────────────────────────────
$r = handle_update_payment_proof($pdo, [
    'status' => 'Verified',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update_proof: missing proof_id');

// ── 8. Delete proof — superadmin only ───────────────────────────────────────
$r = handle_delete_payment_proof($pdo, ['proof_id' => $proof2_id], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'delete_proof: non-superadmin blocked');

// ── 9. Delete proof — success ───────────────────────────────────────────────
$r = handle_delete_payment_proof($pdo, ['proof_id' => $proof2_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_proof: success');

// Verify deleted
$chk = $pdo->prepare("SELECT COUNT(*) FROM payment_proofs WHERE id = ?");
$chk->execute([$proof2_id]);
assert_eq(0, (int)$chk->fetchColumn(), 'delete_proof: verified');

// ── 10. Delete proof — not found ────────────────────────────────────────────
$r = handle_delete_payment_proof($pdo, ['proof_id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_proof: not found');

// ── 11. Delete proof — missing id ───────────────────────────────────────────
$r = handle_delete_payment_proof($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_proof: missing id');

// ── 12. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'PAYMENT_PROOF%'")->fetchColumn();
assert_true((int)$audit >= 1, 'proofs: audit entries recorded');

print_results();
