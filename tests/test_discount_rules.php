<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/discount_rules.php
 *
 * Covers: CRUD, toggle status, validation, delete protection.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ───────────────────────────────────────────────
echo "=== PATCH: discount_rules/discount_applications schema ===\n";
foreach ([
    'description'             => "TEXT DEFAULT NULL",
    'calculation_method'      => "VARCHAR(20) DEFAULT 'percentage'",
    'min_months_advance'      => "INT DEFAULT 0",
    'requires_approval'       => "TINYINT(1) DEFAULT 0",
    'max_uses_per_property'   => "INT DEFAULT NULL",
    'status'                  => "VARCHAR(20) DEFAULT 'active'",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM discount_rules LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE discount_rules ADD COLUMN {$col} {$def}");
    }
}

foreach ([
    'applied_by'  => "INT DEFAULT NULL",
    'approved_by' => "INT DEFAULT NULL",
    'created_at'  => "DATETIME DEFAULT CURRENT_TIMESTAMP",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM discount_applications LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE discount_applications ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/discount_rules.php';

$ADMIN = 1;

// ── 1. Get discount rules (empty) ───────────────────────────────
$r = handle_get_discount_rules($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get discount rules empty');

// ── 2. Create discount rule ─────────────────────────────────────
$r = handle_save_discount_rule($pdo, [
    'name'               => 'Early Payment Discount',
    'description'        => '5% off if paid before 10th',
    'discount_type'      => 'early_payment',
    'calculation_method' => 'percentage',
    'discount_value'     => '5',
    'applies_to'         => 'monthly_dues',
    'valid_from'         => '2025-01-01',
    'valid_until'        => '2025-12-31',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create discount rule');
$ruleId = $r['id'] ?? (int)$pdo->query("SELECT id FROM discount_rules ORDER BY id DESC LIMIT 1")->fetchColumn();

// ── 3. Get rules with data ──────────────────────────────────────
$r = handle_get_discount_rules($pdo, [], $ADMIN, 'superadmin', true);
assert_true(count($r['data']) >= 1, 'Has discount rules');

// ── 4. Update rule ──────────────────────────────────────────────
$r = handle_save_discount_rule($pdo, [
    'id'             => $ruleId,
    'name'           => 'Early Payment Discount (revised)',
    'discount_type'  => 'early_payment',
    'discount_value' => '7',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update discount rule');

$val = $pdo->query("SELECT discount_value FROM discount_rules WHERE id = {$ruleId}")->fetchColumn();
assert_eq('7.00', $val, 'Discount value updated');

// ── 5. Toggle status ────────────────────────────────────────────
$r = handle_toggle_discount_rule_status($pdo, ['id' => $ruleId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Toggle status');

$status = $pdo->query("SELECT status FROM discount_rules WHERE id = {$ruleId}")->fetchColumn();
assert_eq('inactive', $status, 'Status toggled to inactive');

// Toggle back
$r = handle_toggle_discount_rule_status($pdo, ['id' => $ruleId], $ADMIN, 'superadmin', true);
$status = $pdo->query("SELECT status FROM discount_rules WHERE id = {$ruleId}")->fetchColumn();
assert_eq('active', $status, 'Status toggled back to active');

// ── 6. Validation: empty name ───────────────────────────────────
$r = handle_save_discount_rule($pdo, [
    'name'           => '',
    'discount_value' => '5',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Empty name rejected');

// ── 7. Validation: zero discount value ──────────────────────────
$r = handle_save_discount_rule($pdo, [
    'name'           => 'Bad Rule',
    'discount_value' => '0',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Zero discount value rejected');

// ── 8. Validation: percentage > 100 ─────────────────────────────
$r = handle_save_discount_rule($pdo, [
    'name'               => 'Over 100',
    'calculation_method' => 'percentage',
    'discount_value'     => '150',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Percentage > 100 rejected');

// ── 9. Validation: valid_from > valid_until ─────────────────────
$r = handle_save_discount_rule($pdo, [
    'name'           => 'Bad Dates',
    'discount_value' => '5',
    'valid_from'     => '2025-12-31',
    'valid_until'    => '2025-01-01',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Bad date range rejected');

// ── 10. Delete rule ─────────────────────────────────────────────
$r = handle_delete_discount_rule($pdo, ['id' => $ruleId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete discount rule');

// ── 11. Delete rule with applications blocked ───────────────────
handle_save_discount_rule($pdo, [
    'name' => 'Used Rule', 'discount_value' => '10', 'discount_type' => 'promo',
], $ADMIN, 'superadmin', true);
$ruleId2 = (int)$pdo->query("SELECT id FROM discount_rules ORDER BY id DESC LIMIT 1")->fetchColumn();

// Seed an application
$pdo->exec("INSERT INTO discount_applications (discount_rule_id, property_id, applied_by) VALUES ({$ruleId2}, 1, {$ADMIN})");

$r = handle_delete_discount_rule($pdo, ['id' => $ruleId2], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Delete with applications blocked');

// ── 12. Get discount applications ───────────────────────────────
$r = handle_get_discount_applications($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get discount applications');
assert_true(count($r['data']) >= 1, 'Has application records');

// ── 13. Audit trail ─────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'DISCOUNT%'")->fetchColumn();
assert_true((int)$log >= 3, 'Discount rule audit trail');

print_results();
