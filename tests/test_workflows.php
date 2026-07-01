<?php
declare(strict_types=1);

/**
 * tests/test_workflows.php
 *
 * Workflow Engine — save → start → advance → reject → permission gates.
 */

require_once __DIR__ . '/test_bootstrap.php';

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

require_once dirname(__DIR__) . '/app/php/modules/workflows.php';

echo "── Workflow Engine: save + load ────────────────────────────────────\n";

$payload = [
    'name'        => 'Discount > 10K',
    'entity_type' => 'discount_application',
    'description' => 'Two-step approval for large discounts',
    'is_active'   => 1,
    'steps'       => [
        ['name' => 'Treasurer Review', 'action_required' => 'review', 'allowed_roles' => ['admin']],
        ['name' => 'President Sign-off', 'action_required' => 'sign', 'allowed_roles' => ['superadmin']],
    ],
];
$res = handle_save_workflow($pdo, $payload, 1, 'admin', true);
assert_eq('success', $res['status'], 'save_workflow success');
$wfId = (int)$res['data']['id'];
assert_true($wfId > 0, 'workflow id assigned');

$res = handle_get_workflow($pdo, ['id' => $wfId], 1, 'admin', true);
assert_eq('success', $res['status'], 'get_workflow success');
assert_eq(2, count($res['data']['steps']), '2 steps persisted');
assert_eq('Treasurer Review', $res['data']['steps'][0]['name'], 'first step name');
assert_eq('1', (string)$res['data']['steps'][0]['step_order'], 'order=1 for first step');

echo "\n── Workflow Engine: start + advance ────────────────────────────────\n";

$res = handle_start_workflow($pdo, ['workflow_id' => $wfId, 'entity_type' => 'discount_application', 'entity_id' => 555], 1, 'admin', true);
assert_eq('success', $res['status'], 'start_workflow success');
$instId = (int)$res['data']['instance_id'];

// Duplicate start should fail
$dup = handle_start_workflow($pdo, ['workflow_id' => $wfId, 'entity_type' => 'discount_application', 'entity_id' => 555], 1, 'admin', true);
assert_eq('error', $dup['status'], 'duplicate workflow start rejected');

// admin advances step 1 → moves to step 2
$res = handle_advance_workflow($pdo, ['instance_id' => $instId, 'notes' => 'looks good'], 1, 'admin', true);
assert_eq('success', $res['status'], 'first advance success');
assert_eq('in_progress', $res['data']['status'], 'still in_progress after step 1');

// admin tries step 2 (only superadmin allowed) → forbidden
$res = handle_advance_workflow($pdo, ['instance_id' => $instId], 1, 'admin', true);
assert_eq('error', $res['status'], 'admin cannot act on superadmin step');

// superadmin advances step 2 → completes
$res = handle_advance_workflow($pdo, ['instance_id' => $instId, 'notes' => 'approved'], 2, 'superadmin', true);
assert_eq('success', $res['status'], 'superadmin advance success');
assert_eq('approved', $res['data']['status'], 'workflow completes as approved');

$row = $pdo->query("SELECT status, current_step_id, completed_at FROM workflow_instances WHERE id = $instId")->fetch();
assert_eq('approved', $row['status'], 'persisted status=approved');
assert_eq(null, $row['current_step_id'], 'current_step_id cleared');
assert_true(!empty($row['completed_at']), 'completed_at set');

// History trail
$histCount = (int)$pdo->query("SELECT COUNT(*) FROM workflow_history WHERE instance_id = $instId")->fetchColumn();
assert_eq(3, $histCount, 'history has 3 entries (start + 2 advances)');

echo "\n── Workflow Engine: reject path ────────────────────────────────────\n";

$res = handle_start_workflow($pdo, ['workflow_id' => $wfId, 'entity_type' => 'discount_application', 'entity_id' => 556], 1, 'admin', true);
$inst2 = (int)$res['data']['instance_id'];
$res = handle_reject_workflow($pdo, ['instance_id' => $inst2, 'notes' => 'incomplete docs'], 1, 'admin', true);
assert_eq('success', $res['status'], 'reject success');
$status = $pdo->query("SELECT status FROM workflow_instances WHERE id = $inst2")->fetchColumn();
assert_eq('rejected', $status, 'instance is rejected');

// Cannot advance a rejected instance
$res = handle_advance_workflow($pdo, ['instance_id' => $inst2], 1, 'admin', true);
assert_eq('error', $res['status'], 'cannot advance rejected instance');

echo "\n── Workflow Engine: validation ─────────────────────────────────────\n";

$res = handle_save_workflow($pdo, ['name' => '', 'entity_type' => 'discount_application', 'steps' => [['name' => 'x']]], 1, 'admin', true);
assert_eq('error', $res['status'], 'empty name rejected');

$res = handle_save_workflow($pdo, ['name' => 'Bad', 'entity_type' => 'unknown_entity', 'steps' => [['name' => 'x']]], 1, 'admin', true);
assert_eq('error', $res['status'], 'unknown entity_type rejected');

$res = handle_save_workflow($pdo, ['name' => 'Empty Steps', 'entity_type' => 'expense', 'steps' => []], 1, 'admin', true);
assert_eq('error', $res['status'], 'no steps rejected');

// Permission denied
try {
    handle_save_workflow($pdo, $payload, 1, 'admin', false);
    assert_true(false, 'expected exception when granted=false');
} catch (Throwable $e) {
    assert_true(str_contains($e->getMessage(), 'Permission'), 'permission throws');
}

// Auditor (read-only) cannot save
$res = handle_save_workflow($pdo, $payload + ['name' => 'Other', 'entity_type' => 'expense', 'steps' => [['name' => 'a']]], 1, 'auditor', true);
assert_eq('error', $res['status'], 'auditor cannot write');

// Auditor CAN list
$res = handle_list_workflows($pdo, [], 1, 'auditor', true);
assert_eq('success', $res['status'], 'auditor can list');

echo "\n── Workflow Engine: list instances ─────────────────────────────────\n";

$res = handle_list_workflow_instances($pdo, ['workflow_id' => $wfId], 1, 'admin', true);
assert_eq('success', $res['status'], 'list instances success');
assert_true(count($res['data']) >= 2, 'at least 2 instances returned');

$res = handle_list_workflow_instances($pdo, ['status' => 'rejected'], 1, 'admin', true);
assert_eq('success', $res['status'], 'filter by status success');
assert_true(count($res['data']) >= 1, 'rejected filter returns instance(s)');

echo "\n── Workflow Engine: delete with open instances ─────────────────────\n";

// Cannot delete: there is still the in-progress flow seeded above (we approved it)
// But there is a fresh workflow we'll create with no instances — test both paths.
$res = handle_save_workflow($pdo, ['name' => 'Solo', 'entity_type' => 'expense', 'is_active' => 1, 'steps' => [['name' => 'one', 'allowed_roles' => ['admin']]]], 1, 'admin', true);
$soloId = (int)$res['data']['id'];
$res = handle_delete_workflow($pdo, ['id' => $soloId], 1, 'admin', true);
assert_eq('success', $res['status'], 'delete unused workflow success');

print_results();
