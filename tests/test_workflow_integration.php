<?php
declare(strict_types=1);

/**
 * tests/test_workflow_integration.php
 *
 * Verifies the workflow-bridge integration across the three modules
 * (discount_applications, construction_permits, gate_passes) running
 * in PARALLEL with the existing legacy approval flows during cutover.
 *
 * Coverage matrix
 *   1. Bridge in isolation        — engine off / on, mapping absent / present, can_act gating
 *   2. Parallel discount flow     — legacy approve unchanged when engine off
 *   3. Workflow-driven discount   — engine on + mapping → multi-step approval
 *   4. Workflow rejection mirror  — legacy status mirrors to 'rejected'
 *   5. Role denial                — admin blocked from a superadmin-only step
 *
 * The discount_applications table is rebuilt with the full schema the handler
 * expects (the shared bootstrap ships only a minimal stub).
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Inline workflow tables (engine schema is not in bootstrap) ──────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS workflows (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    description VARCHAR(500) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_wf_name_entity (name, entity_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS workflow_steps (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id INT UNSIGNED NOT NULL,
    step_order INT UNSIGNED NOT NULL,
    name VARCHAR(120) NOT NULL,
    action_required VARCHAR(60) NOT NULL DEFAULT 'approve',
    allowed_roles_json VARCHAR(500) NOT NULL DEFAULT '[\"admin\"]',
    is_terminal TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS workflow_instances (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id INT UNSIGNED NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    entity_id INT UNSIGNED NOT NULL,
    current_step_id INT UNSIGNED DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    started_by INT DEFAULT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME DEFAULT NULL,
    UNIQUE KEY uniq_wfi_entity (workflow_id, entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS workflow_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    instance_id INT UNSIGNED NOT NULL,
    step_id INT UNSIGNED DEFAULT NULL,
    action VARCHAR(40) NOT NULL,
    actor_id INT DEFAULT NULL,
    notes VARCHAR(500) DEFAULT NULL,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// ── Rebuild discount_applications with the columns the handler needs ────────
$pdo->exec("DROP TABLE IF EXISTS discount_applications");
$pdo->exec("CREATE TABLE discount_applications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    discount_rule_id INT NOT NULL,
    property_id INT NOT NULL,
    payment_id INT DEFAULT NULL,
    original_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    final_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    applied_by INT DEFAULT NULL,
    approved_by INT DEFAULT NULL,
    status VARCHAR(40) NOT NULL DEFAULT 'applied',
    notes TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

require_once dirname(__DIR__) . '/app/php/modules/workflows.php';
require_once dirname(__DIR__) . '/app/php/modules/discount_rules.php';
require_once dirname(__DIR__) . '/app/php/workflow_bridge.php';

// Settings helpers
function _wf_int_set(PDO $pdo, string $key, string $value): void {
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value)
        VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
        ->execute([$key, $value]);
}

// ─── 1. Bridge in isolation ─────────────────────────────────────────────────
echo "── Bridge: engine off (default) ───────────────────────────────────\n";
wf_bridge_reset_cache();
_wf_int_set($pdo, 'mod_workflow_engine_enabled', '0');
assert_false(wf_bridge_enabled($pdo), 'engine disabled when setting=0');
$id = wf_bridge_start($pdo, 'discount_application', 1, 1);
assert_eq(null, $id, 'start returns null when engine off');
assert_true(wf_bridge_can_act($pdo, 'discount_application', 1, 'admin'), 'can_act true (no instance) when engine off');

echo "\n── Bridge: engine on, no mapping ──────────────────────────────────\n";
wf_bridge_reset_cache();
_wf_int_set($pdo, 'mod_workflow_engine_enabled', '1');
assert_true(wf_bridge_enabled($pdo), 'engine enabled when setting=1');
$id = wf_bridge_start($pdo, 'discount_application', 1, 1);
assert_eq(null, $id, 'start returns null when no workflow mapped');

echo "\n── Bridge: engine on, mapping present ─────────────────────────────\n";
wf_bridge_reset_cache();
$res = handle_save_workflow($pdo, [
    'name' => 'Discount Approval', 'entity_type' => 'discount_application', 'is_active' => 1,
    'steps' => [
        ['name' => 'Treasurer Review', 'action_required' => 'review', 'allowed_roles' => ['admin']],
        ['name' => 'President Sign-off', 'action_required' => 'sign', 'allowed_roles' => ['superadmin']],
    ],
], 1, 'admin', true);
assert_eq('success', $res['status'], 'workflow saved');

$id = wf_bridge_start($pdo, 'discount_application', 999, 1);
assert_true($id !== null && $id > 0, 'start returns instance_id when mapped');

$inst = wf_bridge_get_instance($pdo, 'discount_application', 999);
assert_true($inst !== null, 'get_instance finds the open instance');
assert_eq('in_progress', $inst['status'], 'instance is in_progress');

// Duplicate start is a no-op (1062)
$dup = wf_bridge_start($pdo, 'discount_application', 999, 1);
assert_eq(null, $dup, 'duplicate start tolerated (returns null)');

echo "\n── Bridge: can_act role gating ────────────────────────────────────\n";
assert_true(wf_bridge_can_act($pdo, 'discount_application', 999, 'admin'), 'admin can act on step 1');
assert_false(wf_bridge_can_act($pdo, 'discount_application', 999, 'cashier'), 'cashier cannot act on step 1');
assert_true(wf_bridge_can_act($pdo, 'discount_application', 999, 'superadmin'), 'superadmin always allowed');

// ─── 2. Parallel discount flow: engine off → legacy unchanged ──────────────
echo "\n── Parallel: legacy discount approve (engine off) ─────────────────\n";
wf_bridge_reset_cache();
_wf_int_set($pdo, 'mod_workflow_engine_enabled', '0');
$pdo->exec("INSERT INTO discount_applications (id, discount_rule_id, property_id, status, original_amount, discount_amount, final_amount, applied_by)
    VALUES (1001, 1, 1, 'pending_approval', 1000, 100, 900, 1)");
$res = handle_approve_discount_application($pdo, ['id' => 1001], 1, 'admin', true);
assert_eq('success', $res['status'], 'legacy approve succeeds');
$status = $pdo->query("SELECT status FROM discount_applications WHERE id = 1001")->fetchColumn();
assert_eq('applied', $status, 'legacy status mirrored to applied immediately');

// Cannot re-approve
$res = handle_approve_discount_application($pdo, ['id' => 1001], 1, 'admin', true);
assert_eq('error', $res['status'], 'cannot re-approve already applied');

// ─── 3. Workflow-driven discount (engine on, mapping present) ──────────────
echo "\n── Workflow-driven: multi-step discount approval ──────────────────\n";
wf_bridge_reset_cache();
_wf_int_set($pdo, 'mod_workflow_engine_enabled', '1');
$pdo->exec("INSERT INTO discount_applications (id, discount_rule_id, property_id, status, original_amount, discount_amount, final_amount, applied_by)
    VALUES (1002, 1, 1, 'pending_approval', 5000, 500, 4500, 1)");
// Simulate apply_discount_to_payment having called wf_bridge_start
$instId = wf_bridge_start($pdo, 'discount_application', 1002, 1);
assert_true($instId !== null, 'workflow instance started for app 1002');

// Step 1 (admin) advances
$res = handle_approve_discount_application($pdo, ['id' => 1002, 'notes' => 'reviewed'], 1, 'admin', true);
assert_eq('success', $res['status'], 'step 1 advance success');
$status = $pdo->query("SELECT status FROM discount_applications WHERE id = 1002")->fetchColumn();
assert_eq('pending_approval', $status, 'legacy status NOT mirrored after intermediate step');
assert_contains('remains pending', $res['message'], 'message indicates pending until final step');

// Admin tries step 2 (superadmin only) — denied
$res = handle_approve_discount_application($pdo, ['id' => 1002], 1, 'admin', true);
assert_eq('error', $res['status'], 'admin denied on superadmin-only step');

// Superadmin completes step 2
$res = handle_approve_discount_application($pdo, ['id' => 1002, 'notes' => 'final ok'], 2, 'superadmin', true);
assert_eq('success', $res['status'], 'final step completes');
$status = $pdo->query("SELECT status FROM discount_applications WHERE id = 1002")->fetchColumn();
assert_eq('applied', $status, 'legacy status mirrored to applied after final step');
$wfStatus = $pdo->query("SELECT status FROM workflow_instances WHERE entity_type='discount_application' AND entity_id=1002")->fetchColumn();
assert_eq('approved', $wfStatus, 'workflow instance is approved');

// ─── 4. Workflow rejection mirrors to legacy ───────────────────────────────
echo "\n── Workflow-driven: rejection mirrors legacy status ───────────────\n";
$pdo->exec("INSERT INTO discount_applications (id, discount_rule_id, property_id, status, original_amount, discount_amount, final_amount, applied_by)
    VALUES (1003, 1, 1, 'pending_approval', 2000, 200, 1800, 1)");
wf_bridge_start($pdo, 'discount_application', 1003, 1);
$res = handle_reject_discount_application($pdo, ['id' => 1003, 'reason' => 'not eligible'], 1, 'admin', true);
assert_eq('success', $res['status'], 'workflow reject success');
$status = $pdo->query("SELECT status FROM discount_applications WHERE id = 1003")->fetchColumn();
assert_eq('rejected', $status, 'legacy status mirrored to rejected');
$wfStatus = $pdo->query("SELECT status FROM workflow_instances WHERE entity_type='discount_application' AND entity_id=1003")->fetchColumn();
assert_eq('rejected', $wfStatus, 'workflow instance is rejected');

// ─── 5. Bridge advance/reject contract for closed instances ────────────────
echo "\n── Bridge: closed instances are no-ops on subsequent calls ────────\n";
$wf = wf_bridge_advance($pdo, 'discount_application', 1002, 1, 'superadmin', null);
assert_false((bool)($wf['handled'] ?? false), 'advance after completion returns handled=false (no open instance)');
$wf = wf_bridge_reject($pdo, 'discount_application', 1003, 1, 'admin', null);
assert_false((bool)($wf['handled'] ?? false), 'reject after completion returns handled=false');

// ─── 6. Engine ON but entity has no instance → falls back to legacy ────────
echo "\n── Parallel: no instance for entity → legacy path used ────────────\n";
wf_bridge_reset_cache();
_wf_int_set($pdo, 'mod_workflow_engine_enabled', '1');
// Mapping exists for discount_application but we never call wf_bridge_start
$pdo->exec("INSERT INTO discount_applications (id, discount_rule_id, property_id, status, original_amount, discount_amount, final_amount, applied_by)
    VALUES (1004, 1, 1, 'pending_approval', 750, 75, 675, 1)");
$res = handle_approve_discount_application($pdo, ['id' => 1004], 1, 'admin', true);
assert_eq('success', $res['status'], 'legacy approve succeeds when no instance even with engine on');
$status = $pdo->query("SELECT status FROM discount_applications WHERE id = 1004")->fetchColumn();
assert_eq('applied', $status, 'legacy mirror happens immediately (no workflow gate)');

// ─── 7. Permission gate ────────────────────────────────────────────────────
echo "\n── Permission: non-admin role denied ──────────────────────────────\n";
$res = handle_approve_discount_application($pdo, ['id' => 9999], 1, 'cashier', false);
assert_eq('error', $res['status'], 'cashier denied');
assert_contains('Only admins', $res['message'], 'denial message correct');

print_results();
