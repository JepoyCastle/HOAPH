<?php
declare(strict_types=1);

/**
 * Workflow Bridge — adapter between the opt-in workflow engine and the
 * three legacy approval modules (discount_applications, construction_permits,
 * gate_passes).
 *
 * Strategy
 * ────────
 * The legacy hardcoded transitions remain the source of truth for the
 * `status` columns on each entity. The workflow engine, when active and
 * mapped to the entity type, drives WHEN the legacy transition fires and
 * WHO is allowed to fire it.
 *
 * Cutover model:
 *   1. Engine OFF (default)    → bridge no-ops, legacy flows unchanged.
 *   2. Engine ON, no mapping   → bridge no-ops for that entity_type only.
 *   3. Engine ON, mapped       → bridge intercepts approve/reject:
 *        - on entity creation: starts a workflow_instance
 *        - on approve: advances the instance; only mirrors the legacy
 *          status to "approved/active" when the final step completes
 *        - on reject : rejects the instance and mirrors the legacy status
 *        - role gating: only members of the current step's allowed_roles
 *          (superadmin always allowed) may act
 *
 * All helpers tolerate missing tables (engine never installed on tenant)
 * and missing settings (default disabled). Multi-tenant safe — only ever
 * touches the supplied $pdo.
 */

require_once __DIR__ . '/modules/workflows.php';

// database.php provides get_setting() / log_action(). In production these are
// already loaded by api.php; in test bootstraps they may be redeclared as
// stubs — guard against double-include either way.
if (!function_exists('get_setting')) {
    require_once __DIR__ . '/database.php';
}

/** Per-request memoization to avoid repeat SELECTs on hot paths. */
$GLOBALS['__wf_bridge_cache'] = ['enabled' => null, 'mappings' => []];

function wf_bridge_enabled(PDO $pdo): bool
{
    if ($GLOBALS['__wf_bridge_cache']['enabled'] !== null) {
        return $GLOBALS['__wf_bridge_cache']['enabled'];
    }
    try {
        $v = get_setting($pdo, 'mod_workflow_engine_enabled');
        $on = ($v === '1' || $v === 1 || $v === true);
    } catch (Throwable $e) {
        $on = false;
    }
    $GLOBALS['__wf_bridge_cache']['enabled'] = $on;
    return $on;
}

/**
 * Resolve the active workflow_id mapped to a given entity_type, if any.
 * Returns the lowest-id active workflow for that entity (deterministic).
 */
function wf_bridge_resolve_workflow(PDO $pdo, string $entityType): ?int
{
    if (!wf_bridge_enabled($pdo)) {
        return null;
    }
    if (array_key_exists($entityType, $GLOBALS['__wf_bridge_cache']['mappings'])) {
        return $GLOBALS['__wf_bridge_cache']['mappings'][$entityType];
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT id FROM workflows
             WHERE entity_type = ? AND is_active = 1
             ORDER BY id ASC LIMIT 1"
        );
        $stmt->execute([$entityType]);
        $id = $stmt->fetchColumn();
        $wfId = $id ? (int)$id : null;
    } catch (PDOException $e) {
        // Engine tables not provisioned on this tenant — treat as no mapping.
        $wfId = null;
    }
    $GLOBALS['__wf_bridge_cache']['mappings'][$entityType] = $wfId;
    return $wfId;
}

/**
 * Start a workflow instance for a freshly created entity. Safe to call
 * unconditionally — returns null if the engine is off, no mapping exists,
 * the workflow has no steps, or an instance already exists for this entity.
 */
function wf_bridge_start(PDO $pdo, string $entityType, int $entityId, int $userId): ?int
{
    if ($entityId <= 0) return null;
    $workflowId = wf_bridge_resolve_workflow($pdo, $entityType);
    if ($workflowId === null) return null;

    try {
        $first = $pdo->prepare(
            "SELECT id FROM workflow_steps WHERE workflow_id = ? ORDER BY step_order ASC LIMIT 1"
        );
        $first->execute([$workflowId]);
        $firstStepId = (int)$first->fetchColumn();
        if ($firstStepId <= 0) return null;

        $pdo->prepare(
            "INSERT INTO workflow_instances
                 (workflow_id, entity_type, entity_id, current_step_id, status, started_by)
             VALUES (?, ?, ?, ?, 'in_progress', ?)"
        )->execute([$workflowId, $entityType, $entityId, $firstStepId, $userId]);
        $instanceId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO workflow_history (instance_id, step_id, action, actor_id, notes)
             VALUES (?, ?, 'started', ?, NULL)"
        )->execute([$instanceId, $firstStepId, $userId]);

        try {
            log_action($pdo, $userId, 'WF_BRIDGE_START',
                sprintf('instance=%d wf=%d entity=%s/%d', $instanceId, $workflowId, $entityType, $entityId));
        } catch (Throwable $e) { /* audit failures must never block creation */ }

        return $instanceId;
    } catch (PDOException $e) {
        // Duplicate (1062) or table missing — leave caller to legacy flow.
        return null;
    }
}

/**
 * Return the open workflow_instance row for an entity, or null if none.
 * Open = status IN ('pending','in_progress').
 */
function wf_bridge_get_instance(PDO $pdo, string $entityType, int $entityId): ?array
{
    if (!wf_bridge_enabled($pdo)) return null;
    try {
        $stmt = $pdo->prepare(
            "SELECT * FROM workflow_instances
             WHERE entity_type = ? AND entity_id = ? AND status IN ('pending','in_progress')
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$entityType, $entityId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * True if this role may act on the current step of the given entity, OR
 * if no workflow instance is in play (legacy mode, no gating).
 */
function wf_bridge_can_act(PDO $pdo, string $entityType, int $entityId, string $role): bool
{
    $inst = wf_bridge_get_instance($pdo, $entityType, $entityId);
    if (!$inst) return true; // legacy mode — caller's own RBAC governs
    try {
        $step = _wf_load_step($pdo, (int)$inst['current_step_id']);
        return _wf_actor_can_act($role, $step);
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * Advance the workflow instance for this entity by one step.
 *
 * Return contract:
 *   ['handled' => false]                    — engine off / no mapping; caller proceeds with legacy
 *   ['handled' => true,  'completed'=>bool, 'status'=>'in_progress'|'approved']
 *   ['handled' => true,  'error' => string] — role denied or workflow error; caller MUST abort
 */
function wf_bridge_advance(PDO $pdo, string $entityType, int $entityId, int $userId, string $role, ?string $notes = null): array
{
    $inst = wf_bridge_get_instance($pdo, $entityType, $entityId);
    if (!$inst) return ['handled' => false];

    $res = handle_advance_workflow(
        $pdo,
        ['instance_id' => (int)$inst['id'], 'notes' => (string)($notes ?? '')],
        $userId,
        $role,
        true
    );
    if (($res['status'] ?? '') !== 'success') {
        return ['handled' => true, 'error' => (string)($res['message'] ?? 'Workflow advance failed.')];
    }
    $newStatus = (string)($res['data']['status'] ?? 'in_progress');
    return [
        'handled'   => true,
        'completed' => $newStatus === 'approved',
        'status'    => $newStatus,
    ];
}

/**
 * Reject the workflow instance for this entity.
 *
 * Return contract:
 *   ['handled' => false]                  — engine off / no mapping
 *   ['handled' => true]                   — workflow rejected, caller mirrors legacy status
 *   ['handled' => true, 'error' => str]   — caller MUST abort
 */
function wf_bridge_reject(PDO $pdo, string $entityType, int $entityId, int $userId, string $role, ?string $notes = null): array
{
    $inst = wf_bridge_get_instance($pdo, $entityType, $entityId);
    if (!$inst) return ['handled' => false];

    $res = handle_reject_workflow(
        $pdo,
        ['instance_id' => (int)$inst['id'], 'notes' => (string)($notes ?? '')],
        $userId,
        $role,
        true
    );
    if (($res['status'] ?? '') !== 'success') {
        return ['handled' => true, 'error' => (string)($res['message'] ?? 'Workflow reject failed.')];
    }
    return ['handled' => true];
}

/**
 * Test-only: clear the per-request cache. Production code should never call this.
 */
function wf_bridge_reset_cache(): void
{
    $GLOBALS['__wf_bridge_cache'] = ['enabled' => null, 'mappings' => []];
}
