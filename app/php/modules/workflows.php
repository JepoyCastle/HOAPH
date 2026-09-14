<?php
declare(strict_types=1);

/**
 * Workflow Engine — opt-in step-based approval engine.
 *
 * SCOPE: this module ships the engine and admin UI ONLY. It does not refactor
 * the existing hardcoded approval flows (discount applications, construction
 * permits, gate passes). Per-module integration is a follow-up task.
 *
 * Concepts:
 *   workflow          : named template (e.g. "Discount > P10K Approval")
 *   workflow_step     : ordered gate within a workflow
 *   workflow_instance : a single live execution against entity_type+entity_id
 *
 * Endpoints:
 *   list_workflows       (GET)
 *   get_workflow         (GET, id)         — header + steps
 *   save_workflow        (POST)            — create or replace by id
 *   delete_workflow      (POST, id)
 *   start_workflow       (POST)            — instantiate against an entity
 *   advance_workflow     (POST, instance_id, notes?)
 *   reject_workflow      (POST, instance_id, notes?)
 *   list_workflow_instances (GET, workflow_id?, status?)
 *
 * Permission key: 'workflow_engine' (read), 'workflow_engine_edit' (write).
 */

const WORKFLOW_VALID_STATUSES   = ['pending', 'in_progress', 'approved', 'rejected', 'cancelled'];
const WORKFLOW_VALID_ACTIONS    = ['approve', 'review', 'sign', 'verify', 'inspect'];
const WORKFLOW_KNOWN_ENTITIES   = ['discount_application', 'construction_permit', 'gate_pass', 'expense', 'custom'];
const WORKFLOW_MAX_STEPS        = 12;

function _wf_require_role(string $role, bool $write): ?array
{
    $allowed = $write ? ['superadmin', 'admin'] : ['superadmin', 'admin', 'auditor'];
    if (!in_array($role, $allowed, true)) {
        return ['status' => 'error', 'message' => 'Forbidden for role: ' . $role];
    }
    return null;
}

function _wf_validate_steps(array $steps): array
{
    if (count($steps) < 1 || count($steps) > WORKFLOW_MAX_STEPS) {
        throw new InvalidArgumentException('Steps must be between 1 and ' . WORKFLOW_MAX_STEPS . '.');
    }
    $clean = [];
    $order = 1;
    foreach ($steps as $s) {
        if (!is_array($s) || empty($s['name'])) {
            throw new InvalidArgumentException('Step missing name.');
        }
        $name = mb_substr(trim((string)$s['name']), 0, 120);
        if ($name === '') {
            throw new InvalidArgumentException('Step name cannot be empty.');
        }
        $action = (string)($s['action_required'] ?? 'approve');
        if (!in_array($action, WORKFLOW_VALID_ACTIONS, true)) {
            $action = 'approve';
        }
        $roles = $s['allowed_roles'] ?? ['admin'];
        if (!is_array($roles) || !$roles) {
            $roles = ['admin'];
        }
        $roles = array_values(array_filter(array_map(fn($r) => preg_replace('/[^a-z_]/', '', strtolower((string)$r)), $roles)));
        if (!$roles) { $roles = ['admin']; }
        $clean[] = [
            'step_order'         => $order++,
            'name'               => $name,
            'action_required'    => $action,
            'allowed_roles_json' => json_encode($roles),
            'is_terminal'        => !empty($s['is_terminal']) ? 1 : 0,
        ];
    }
    return $clean;
}

function handle_list_workflows(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    if ($err = _wf_require_role($role, false)) { return $err; }
    $stmt = $pdo->query(
        "SELECT w.id, w.name, w.entity_type, w.is_active, w.created_at,
                (SELECT COUNT(*) FROM workflow_steps WHERE workflow_id = w.id) AS step_count,
                (SELECT COUNT(*) FROM workflow_instances WHERE workflow_id = w.id AND status IN ('pending','in_progress')) AS open_instances
         FROM workflows w
         ORDER BY w.entity_type, w.name"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll()];
}

function handle_get_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    if ($err = _wf_require_role($role, false)) { return $err; }
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        return ['status' => 'error', 'message' => 'id required.'];
    }
    $hdr = $pdo->prepare("SELECT * FROM workflows WHERE id = ?");
    $hdr->execute([$id]);
    $wf = $hdr->fetch();
    if (!$wf) { return ['status' => 'error', 'message' => 'Not found.']; }

    $steps = $pdo->prepare("SELECT * FROM workflow_steps WHERE workflow_id = ? ORDER BY step_order ASC");
    $steps->execute([$id]);
    return ['status' => 'success', 'data' => ['workflow' => $wf, 'steps' => $steps->fetchAll()]];
}

function handle_save_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    if ($err = _wf_require_role($role, true)) { return $err; }

    $id          = (int)($data['id'] ?? 0);
    $name        = mb_substr(trim((string)($data['name'] ?? '')), 0, 120);
    $entityType  = trim((string)($data['entity_type'] ?? ''));
    $description = mb_substr(trim((string)($data['description'] ?? '')), 0, 500);
    $isActive    = !empty($data['is_active']) ? 1 : 0;
    $steps       = $data['steps'] ?? [];

    if ($name === '' || $entityType === '') {
        return ['status' => 'error', 'message' => 'name and entity_type required.'];
    }
    if (!in_array($entityType, WORKFLOW_KNOWN_ENTITIES, true)) {
        return ['status' => 'error', 'message' => 'Unknown entity_type.'];
    }
    if (!is_array($steps)) {
        return ['status' => 'error', 'message' => 'steps must be array.'];
    }
    try {
        $cleanSteps = _wf_validate_steps($steps);
    } catch (InvalidArgumentException $e) {
        return ['status' => 'error', 'message' => $e->getMessage()];
    }

    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $pdo->prepare(
                "UPDATE workflows SET name = ?, entity_type = ?, description = ?, is_active = ? WHERE id = ?"
            )->execute([$name, $entityType, $description !== '' ? $description : null, $isActive, $id]);
            $pdo->prepare("DELETE FROM workflow_steps WHERE workflow_id = ?")->execute([$id]);
        } else {
            $pdo->prepare(
                "INSERT INTO workflows (name, entity_type, description, is_active, created_by)
                 VALUES (?, ?, ?, ?, ?)"
            )->execute([$name, $entityType, $description !== '' ? $description : null, $isActive, $user_id]);
            $id = (int)$pdo->lastInsertId();
        }

        $insStep = $pdo->prepare(
            "INSERT INTO workflow_steps (workflow_id, step_order, name, action_required, allowed_roles_json, is_terminal)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        foreach ($cleanSteps as $s) {
            $insStep->execute([$id, $s['step_order'], $s['name'], $s['action_required'], $s['allowed_roles_json'], $s['is_terminal']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['status' => 'error', 'message' => 'Save failed. Please try again.'];
    }

    log_action($pdo, $user_id, 'WORKFLOW_SAVE', sprintf('id=%d name=%s steps=%d', $id, $name, count($cleanSteps)));
    return ['status' => 'success', 'message' => 'Workflow saved.', 'data' => ['id' => $id]];
}

function handle_delete_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    if ($err = _wf_require_role($role, true)) { return $err; }
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) { return ['status' => 'error', 'message' => 'id required.']; }

    $open = $pdo->prepare("SELECT COUNT(*) FROM workflow_instances WHERE workflow_id = ? AND status IN ('pending','in_progress')");
    $open->execute([$id]);
    if ((int)$open->fetchColumn() > 0) {
        return ['status' => 'error', 'message' => 'Cannot delete: workflow has open instances.'];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM workflow_history WHERE instance_id IN (SELECT id FROM workflow_instances WHERE workflow_id = ?)")
            ->execute([$id]);
        $pdo->prepare("DELETE FROM workflow_instances WHERE workflow_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM workflow_steps WHERE workflow_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM workflows WHERE id = ?")->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['status' => 'error', 'message' => 'Delete failed.'];
    }
    log_action($pdo, $user_id, 'WORKFLOW_DELETE', 'id=' . $id);
    return ['status' => 'success', 'message' => 'Workflow deleted.'];
}

function handle_start_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    if ($err = _wf_require_role($role, true)) { return $err; }

    $workflowId = (int)($data['workflow_id'] ?? 0);
    $entityType = (string)($data['entity_type'] ?? '');
    $entityId   = (int)($data['entity_id'] ?? 0);
    if ($workflowId <= 0 || $entityType === '' || $entityId <= 0) {
        return ['status' => 'error', 'message' => 'workflow_id, entity_type, entity_id required.'];
    }

    $wf = $pdo->prepare("SELECT id, entity_type, is_active FROM workflows WHERE id = ?");
    $wf->execute([$workflowId]);
    $wfRow = $wf->fetch();
    if (!$wfRow || (int)$wfRow['is_active'] !== 1) {
        return ['status' => 'error', 'message' => 'Workflow not found or inactive.'];
    }
    if ($wfRow['entity_type'] !== $entityType) {
        return ['status' => 'error', 'message' => 'Entity type mismatch.'];
    }
    $first = $pdo->prepare("SELECT id FROM workflow_steps WHERE workflow_id = ? ORDER BY step_order ASC LIMIT 1");
    $first->execute([$workflowId]);
    $firstStepId = (int)$first->fetchColumn();
    if ($firstStepId <= 0) {
        return ['status' => 'error', 'message' => 'Workflow has no steps.'];
    }

    try {
        $pdo->prepare(
            "INSERT INTO workflow_instances (workflow_id, entity_type, entity_id, current_step_id, status, started_by)
             VALUES (?, ?, ?, ?, 'in_progress', ?)"
        )->execute([$workflowId, $entityType, $entityId, $firstStepId, $user_id]);
    } catch (PDOException $e) {
        if ((int)$e->errorInfo[1] === 1062) {
            return ['status' => 'error', 'message' => 'Workflow already running for this entity.'];
        }
        throw $e;
    }
    $instanceId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO workflow_history (instance_id, step_id, action, actor_id, notes) VALUES (?, ?, 'started', ?, NULL)"
    )->execute([$instanceId, $firstStepId, $user_id]);

    log_action($pdo, $user_id, 'WORKFLOW_START', sprintf('instance=%d wf=%d entity=%s/%d', $instanceId, $workflowId, $entityType, $entityId));
    return ['status' => 'success', 'message' => 'Workflow started.', 'data' => ['instance_id' => $instanceId]];
}

function _wf_load_step(PDO $pdo, int $stepId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM workflow_steps WHERE id = ?");
    $stmt->execute([$stepId]);
    $r = $stmt->fetch();
    return $r ?: null;
}

function _wf_actor_can_act(string $role, ?array $step): bool
{
    if (!$step) return false;
    $roles = json_decode((string)$step['allowed_roles_json'], true);
    if (!is_array($roles)) return false;
    if (in_array('superadmin', $roles, true) === false) {
        $roles[] = 'superadmin'; // superadmin can always act
    }
    return in_array($role, $roles, true);
}

function handle_advance_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    $instanceId = (int)($data['instance_id'] ?? 0);
    $notes      = mb_substr(trim((string)($data['notes'] ?? '')), 0, 500);
    if ($instanceId <= 0) { return ['status' => 'error', 'message' => 'instance_id required.']; }

    $inst = $pdo->prepare("SELECT * FROM workflow_instances WHERE id = ?");
    $inst->execute([$instanceId]);
    $i = $inst->fetch();
    if (!$i) { return ['status' => 'error', 'message' => 'Instance not found.']; }
    if (!in_array($i['status'], ['pending', 'in_progress'], true)) {
        return ['status' => 'error', 'message' => 'Instance is ' . $i['status'] . '.'];
    }
    $step = _wf_load_step($pdo, (int)$i['current_step_id']);
    if (!_wf_actor_can_act($role, $step)) {
        return ['status' => 'error', 'message' => 'Role ' . $role . ' cannot act on step "' . ($step['name'] ?? '?') . '".'];
    }

    // Find next step
    $next = $pdo->prepare(
        "SELECT id FROM workflow_steps
         WHERE workflow_id = ? AND step_order > (SELECT step_order FROM workflow_steps WHERE id = ?)
         ORDER BY step_order ASC LIMIT 1"
    );
    $next->execute([$i['workflow_id'], $step['id']]);
    $nextId = (int)$next->fetchColumn();

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "INSERT INTO workflow_history (instance_id, step_id, action, actor_id, notes) VALUES (?, ?, 'advanced', ?, ?)"
        )->execute([$instanceId, $step['id'], $user_id, $notes !== '' ? $notes : null]);

        if ($nextId > 0) {
            $pdo->prepare("UPDATE workflow_instances SET current_step_id = ?, status = 'in_progress' WHERE id = ?")
                ->execute([$nextId, $instanceId]);
            $newStatus = 'in_progress';
        } else {
            $pdo->prepare("UPDATE workflow_instances SET current_step_id = NULL, status = 'approved', completed_at = NOW() WHERE id = ?")
                ->execute([$instanceId]);
            $newStatus = 'approved';
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['status' => 'error', 'message' => 'Could not advance workflow. Please try again.'];
    }

    log_action($pdo, $user_id, 'WORKFLOW_ADVANCE', sprintf('instance=%d new_status=%s', $instanceId, $newStatus));
    return ['status' => 'success', 'message' => 'Advanced.', 'data' => ['status' => $newStatus]];
}

function handle_reject_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    $instanceId = (int)($data['instance_id'] ?? 0);
    $notes      = mb_substr(trim((string)($data['notes'] ?? '')), 0, 500);
    if ($instanceId <= 0) { return ['status' => 'error', 'message' => 'instance_id required.']; }

    $inst = $pdo->prepare("SELECT * FROM workflow_instances WHERE id = ?");
    $inst->execute([$instanceId]);
    $i = $inst->fetch();
    if (!$i) { return ['status' => 'error', 'message' => 'Instance not found.']; }
    if (!in_array($i['status'], ['pending', 'in_progress'], true)) {
        return ['status' => 'error', 'message' => 'Instance is ' . $i['status'] . '.'];
    }
    $step = _wf_load_step($pdo, (int)$i['current_step_id']);
    if (!_wf_actor_can_act($role, $step)) {
        return ['status' => 'error', 'message' => 'Role ' . $role . ' cannot reject this step.'];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO workflow_history (instance_id, step_id, action, actor_id, notes) VALUES (?, ?, 'rejected', ?, ?)")
            ->execute([$instanceId, $step['id'], $user_id, $notes !== '' ? $notes : null]);
        $pdo->prepare("UPDATE workflow_instances SET status = 'rejected', completed_at = NOW() WHERE id = ?")
            ->execute([$instanceId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['status' => 'error', 'message' => 'Could not reject workflow. Please try again.'];
    }
    log_action($pdo, $user_id, 'WORKFLOW_REJECT', 'instance=' . $instanceId);
    return ['status' => 'success', 'message' => 'Rejected.'];
}

function handle_list_workflow_instances(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) { throw new Exception('Permission denied.'); }
    if ($err = _wf_require_role($role, false)) { return $err; }

    $where  = ['1=1'];
    $params = [];
    if (!empty($data['workflow_id'])) {
        $where[] = 'wi.workflow_id = ?';
        $params[] = (int)$data['workflow_id'];
    }
    if (!empty($data['status']) && in_array($data['status'], WORKFLOW_VALID_STATUSES, true)) {
        $where[] = 'wi.status = ?';
        $params[] = $data['status'];
    }
    $sql = "SELECT wi.*, w.name AS workflow_name, ws.name AS current_step_name
            FROM workflow_instances wi
            JOIN workflows w ON w.id = wi.workflow_id
            LEFT JOIN workflow_steps ws ON ws.id = wi.current_step_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY wi.started_at DESC LIMIT 200";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['status' => 'success', 'data' => $stmt->fetchAll()];
}
