<?php
declare(strict_types=1);

/**
 * Maintenance module.
 *
 * Maintenance request management (create, list, update).
 */

/**
 * Get maintenance requests with optional filters.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_maintenance_list(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $sql = "SELECT mr.*, CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                   CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                   u.username AS reported_by_name
            FROM maintenance_requests mr
            LEFT JOIN properties p ON mr.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id
            LEFT JOIN users u ON mr.reported_by = u.id
            WHERE 1=1";
    $params = [];

    if (!empty($_GET['status']) && in_array($_GET['status'], MAINTENANCE_STATUSES, true)) {
        $sql .= ' AND mr.status = ?';
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['priority']) && in_array($_GET['priority'], MAINTENANCE_PRIORITIES, true)) {
        $sql .= ' AND mr.priority = ?';
        $params[] = $_GET['priority'];
    }

    // Homeowner scoping: non-staff roles see only their own property requests
    if (!in_array($role, ['superadmin', 'admin', 'staff', 'guard'], true) && !$granted) {
        $sql .= ' AND mr.reported_by = ?';
        $params[] = $user_id;
    }
    if (!empty($_GET['property_id'])) {
        $sql .= ' AND mr.property_id = ?';
        $params[] = (int)$_GET['property_id'];
    }
    if (!empty($_GET['search'])) {
        $sql .= ' AND (mr.title LIKE ? OR mr.description LIKE ?)';
        $search = str_replace(['%', '_'], ['\\%', '\\_'], $_GET['search']);
        $term = '%' . $search . '%';
        $params[] = $term;
        $params[] = $term;
    }

    $sql .= ' ORDER BY mr.created_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Create a new maintenance request.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_create_maintenance_request(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = (int)($data['property_id'] ?? 0);
    if (!$propertyId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }

    // mod_maintenance_sla_* — derive sla_hours and due_date from the
    // configured SLA for the chosen priority. Priorities map: emergency &
    // urgent → urgent SLA, normal → high/medium fallback, low → low.
    $priority = (string)($data['priority'] ?? 'medium');
    $slaMap = [
        'emergency' => (int)(get_setting($pdo, 'mod_maintenance_sla_urgent') ?: 4),
        'urgent'    => (int)(get_setting($pdo, 'mod_maintenance_sla_urgent') ?: 4),
        'high'      => (int)(get_setting($pdo, 'mod_maintenance_sla_high')   ?: 24),
        'medium'    => (int)(get_setting($pdo, 'mod_maintenance_sla_medium') ?: 72),
        'normal'    => (int)(get_setting($pdo, 'mod_maintenance_sla_medium') ?: 72),
        'low'       => (int)(get_setting($pdo, 'mod_maintenance_sla_low')    ?: 168),
    ];
    $slaHours = $slaMap[$priority] ?? 72;
    $dueDate  = date('Y-m-d', strtotime("+{$slaHours} hours"));

    $stmt = $pdo->prepare(
        "INSERT INTO maintenance_requests
            (property_id, title, description, category, priority, status,
             reported_by, sla_hours, due_date, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    $stmt->execute([
        $propertyId,
        $data['title'] ?? 'Maintenance Request',
        $data['description'] ?? '',
        $data['category'] ?? 'general',
        $priority,
        $data['status'] ?? 'pending',
        $user_id,
        $slaHours,
        $dueDate,
    ]);
    $mrId = (int)$pdo->lastInsertId();
    log_action($pdo, $user_id, 'MAINTENANCE_CREATE', "Created maintenance request {$mrId} for property {$propertyId}");

    return ['status' => 'success', 'message' => 'Maintenance request created.', 'id' => $mrId];
}

/**
 * Update an existing maintenance request.
 *
 * @return array{status: string, message: string}
 */
function handle_update_maintenance_request(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maintenance request ID required.'];
    }

    // Permission check: admin/staff may update any; others only own requests with limited fields
    // Schema fix: map client field names to real columns (assigned_to -> assigned_to_user_id, completed_at -> actual_completion_date)
    $allowed = ['title', 'description', 'category', 'priority', 'status', 'assigned_to', 'estimated_cost', 'actual_cost', 'completed_at'];
    $columnMap = ['assigned_to' => 'assigned_to_user_id', 'completed_at' => 'actual_completion_date'];
    if (!in_array($role, ['superadmin', 'admin', 'staff'], true) && !$granted) {
        $chk = $pdo->prepare("SELECT reported_by FROM maintenance_requests WHERE id = ?");
        $chk->execute([$id]);
        $mr = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$mr || (int)$mr['reported_by'] !== $user_id) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Permission denied.'];
        }
        $allowed = ['title', 'description']; // restrict homeowner editable fields
    }

    $fields = [];
    $params = [];

    foreach ($allowed as $field) {
        if (array_key_exists($field, $data)) {
            $column   = $columnMap[$field] ?? $field; // translate to actual DB column
            $fields[] = "{$column} = ?";
            $params[] = $data[$field];
        }
    }

    if (empty($fields)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No fields to update.'];
    }

    $fields[] = 'updated_at = NOW()';
    $params[] = $id;

    $pdo->prepare("UPDATE maintenance_requests SET " . implode(', ', $fields) . " WHERE id = ?")
        ->execute($params);
    log_action($pdo, $user_id, 'MAINTENANCE_UPDATE', "Updated maintenance request {$id}");

    // ─── M5: Auto-post expense + JE when status → completed/resolved ──────
    // Only fires when (a) the request was just transitioned to a terminal
    // state, (b) actual_cost > 0, and (c) we have not already linked an
    // expense (linked_expense_id audit FK on maintenance_requests).
    try {
        maintenance_autopost_expense_if_completed($pdo, $id, $user_id);
    } catch (\Throwable $e) {
        // Non-critical: log but do not fail the user-facing update.
        error_log('maintenance autopost expense failed: ' . $e->getMessage());
    }

    return ['status' => 'success', 'message' => 'Maintenance request updated.'];
}

/**
 * M5: When a maintenance request is in a completed state with a non-zero
 * actual_cost, create an expenses row + journal entry exactly once.
 * Idempotent via the linked_expense_id audit FK.
 */
function maintenance_autopost_expense_if_completed(PDO $pdo, int $request_id, int $user_id): void
{
    // Detect the audit column (migration 029) — if absent, refuse to post
    // because we cannot guarantee idempotency.
    $hasLinkCol = (bool)$pdo->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maintenance_requests'
            AND COLUMN_NAME = 'linked_expense_id' LIMIT 1"
    )->fetchColumn();
    if (!$hasLinkCol) {
        return;
    }

    $cols = "id, request_id, title, status, category, actual_cost, "
          . "actual_completion_date, linked_expense_id";
    $stmt = $pdo->prepare("SELECT {$cols} FROM maintenance_requests WHERE id = ?");
    $stmt->execute([$request_id]);
    $mr = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mr) {
        return;
    }
    if (!empty($mr['linked_expense_id'])) {
        return; // already posted
    }
    $status = strtolower((string)($mr['status'] ?? ''));
    $terminalStatuses = ['completed', 'resolved', 'closed'];
    if (!in_array($status, $terminalStatuses, true)) {
        return;
    }
    $cost = (string)($mr['actual_cost'] ?? '0');
    if ($cost === '' || bccomp($cost, '0.01', 2) < 0) {
        return;
    }

    $expenseDate = $mr['actual_completion_date'] ?: date('Y-m-d');
    $category    = (string)($mr['category'] ?: 'maintenance');
    $description = "Maintenance #{$mr['request_id']}: " . ($mr['title'] ?? '');
    $vendor      = null;

    // Insert expense (status default 'active'). Wrap in our own savepoint
    // so a JE failure later doesn't leave an orphan expense.
    $needsTx = !$pdo->inTransaction();
    if ($needsTx) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare(
            "INSERT INTO expenses
                (expense_date, category, amount, description, vendor, status, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, 'active', ?)"
        )->execute([$expenseDate, $category, bcadd($cost, '0', 2), $description, $vendor, $user_id]);
        $expenseId = (int)$pdo->lastInsertId();

        // Link the audit FK on the maintenance request.
        $pdo->prepare(
            "UPDATE maintenance_requests SET linked_expense_id = ? WHERE id = ?"
        )->execute([$expenseId, $request_id]);

        // Auto-JE: DR expense account (per category), CR cash 1100.
        // Defensive: a JE failure (missing COA accounts, missing expense_categories)
        // must NOT roll back the expense itself — the expense ledger is the
        // source of truth; the JE is a derived double-entry view.
        if (function_exists('create_expense_journal_entry')) {
            try {
                create_expense_journal_entry(
                    $pdo, $expenseId, $category, bcadd($cost, '0', 2),
                    $expenseDate, $vendor, $description, $user_id
                );
            } catch (\Throwable $jeErr) {
                error_log('maintenance autopost JE skipped: ' . $jeErr->getMessage());
            }
        }

        if ($needsTx) {
            $pdo->commit();
        }
        log_action($pdo, $user_id, 'MAINTENANCE_AUTOPOST_EXPENSE',
            "Auto-posted expense #{$expenseId} (₱{$cost}) for maintenance #{$mr['request_id']}");
    } catch (\Throwable $e) {
        if ($needsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
// MAINTENANCE DASHBOARD EXTENSIONS  (Feature #65)
// ═══════════════════════════════════════════════════════════════════════════════

// Allowed status values (single source of truth for validation)
const MAINTENANCE_STATUSES = ['pending', 'open', 'in_progress', 'on_hold', 'resolved', 'closed', 'cancelled'];
const MAINTENANCE_PRIORITIES = ['emergency', 'critical', 'urgent', 'high', 'normal', 'medium', 'low'];

// ─── Kanban Board ─────────────────────────────────────────────────────────────

/**
 * Returns requests grouped by status for a Kanban board view.
 * Excludes bulky description to keep payload light; use the detail endpoint for full data.
 *
 * @return array{status: string, data: array<string, list<array>>}
 */
function handle_get_maintenance_board(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff', 'guard'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions for maintenance board.'];
    }

    $category    = $data['category'] ?? $_GET['category'] ?? null;
    $assigned_to = isset($data['assigned_to']) ? (int)$data['assigned_to'] : null;

    $sql = "SELECT mr.id, mr.title, mr.category, mr.priority, mr.status,
                   mr.property_id, mr.assigned_to_user_id AS assigned_to, mr.due_date, mr.created_at,
                   mr.sla_hours,
                   CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                   CONCAT(u.first_name, ' ', u.last_name) AS assignee_name,
                   (SELECT COUNT(*) FROM maintenance_activities ma WHERE ma.request_id = mr.id) AS activity_count
            FROM maintenance_requests mr
            LEFT JOIN properties p ON mr.property_id = p.id
            LEFT JOIN users u ON mr.assigned_to_user_id = u.id
            WHERE mr.status NOT IN ('closed', 'cancelled')";
    $params = [];

    if ($category !== null) {
        $sql    .= ' AND mr.category = ?';
        $params[] = $category;
    }
    if ($assigned_to) {
        $sql    .= ' AND mr.assigned_to_user_id = ?';
        $params[] = $assigned_to;
    }

    $sql .= ' ORDER BY FIELD(mr.priority, "emergency","urgent","normal","low"), mr.created_at ASC LIMIT 500';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Group by status
    $board = ['open' => [], 'in_progress' => [], 'on_hold' => [], 'resolved' => []];
    foreach ($rows as $row) {
        $s = $row['status'];
        if (isset($board[$s])) {
            $board[$s][] = $row;
        }
    }

    return ['status' => 'success', 'data' => $board];
}

// ─── Dashboard Stats ──────────────────────────────────────────────────────────

/**
 * Aggregated metrics for the maintenance dashboard header.
 *
 * @return array{status: string, data: array<string, mixed>}
 */
function handle_get_maintenance_stats(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions for maintenance stats.'];
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM maintenance_requests WHERE status NOT IN ('closed','cancelled')");
    $stmt->execute();
    $total = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM maintenance_requests WHERE status = 'open'");
    $stmt->execute();
    $open = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM maintenance_requests WHERE status = 'in_progress'");
    $stmt->execute();
    $in_progress = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM maintenance_requests WHERE due_date < CURDATE() AND status NOT IN ('resolved','closed','cancelled')");
    $stmt->execute();
    $overdue = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM maintenance_requests WHERE status = 'resolved' AND resolved_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $stmt->execute();
    $resolved_30d = (int)$stmt->fetchColumn();

    // Average resolution time (hours) for resolved tickets in last 90 days
    $stmt = $pdo->prepare(
        "SELECT AVG(TIMESTAMPDIFF(HOUR, created_at, resolved_at))
         FROM maintenance_requests
         WHERE status IN ('resolved','closed')
           AND resolved_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
           AND resolved_at IS NOT NULL"
    );
    $stmt->execute();
    $avg_resolution_hours = round((float)$stmt->fetchColumn(), 1);

    // Average satisfaction rating
    $stmt = $pdo->prepare(
        "SELECT AVG(satisfaction_rating) FROM maintenance_requests WHERE satisfaction_rating IS NOT NULL"
    );
    $stmt->execute();
    $avg_rating = round((float)$stmt->fetchColumn(), 2);

    // SLA breach count
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM maintenance_requests
         WHERE due_date IS NOT NULL AND due_date < CURDATE()
           AND status NOT IN ('resolved','closed','cancelled')"
    );
    $stmt->execute();
    $sla_breaches = (int)$stmt->fetchColumn();

    // Category breakdown (open + in_progress)
    $stmt = $pdo->prepare(
        "SELECT category, COUNT(*) AS count
         FROM maintenance_requests
         WHERE status IN ('open','in_progress')
         GROUP BY category ORDER BY count DESC"
    );
    $stmt->execute();
    $by_category = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'status' => 'success',
        'data'   => [
            'total_active'          => $total,
            'open'                  => $open,
            'in_progress'           => $in_progress,
            'overdue'               => $overdue,
            'resolved_last_30_days' => $resolved_30d,
            'avg_resolution_hours'  => $avg_resolution_hours,
            'avg_satisfaction'      => $avg_rating,
            'sla_breaches'          => $sla_breaches,
            'by_category'           => $by_category,
        ],
    ];
}

// ─── Assign Maintenance ───────────────────────────────────────────────────────

/**
 * Assign or reassign a maintenance request to a staff user.
 *
 * @return array{status: string, message: string}
 */
function handle_assign_maintenance(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'staff'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions to assign maintenance.'];
    }

    $id          = (int)($data['id'] ?? 0);
    $assignee_id = (int)($data['assigned_to'] ?? 0);
    $note        = trim($data['note'] ?? '');

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maintenance request ID required.'];
    }

    // Schema fix: real column is assigned_to_user_id; alias to assigned_to so existing reads below work
    $stmt = $pdo->prepare("SELECT id, assigned_to_user_id AS assigned_to FROM maintenance_requests WHERE id = ?");
    $stmt->execute([$id]);
    $mr = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mr) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Maintenance request not found.'];
    }

    // Verify assignee exists if provided
    if ($assignee_id) {
        $asgn = $pdo->prepare("SELECT id FROM users WHERE id = ?");
        $asgn->execute([$assignee_id]);
        if (!$asgn->fetchColumn()) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Assignee user not found.'];
        }
    }

    $old_assignee = (int)($mr['assigned_to'] ?? 0);

    $pdo->prepare(
        // Schema fix: write to real column assigned_to_user_id (not non-existent assigned_to)
        "UPDATE maintenance_requests
         SET assigned_to_user_id = ?, status = IF(status = 'open', 'in_progress', status), updated_at = NOW()
         WHERE id = ?"
    )->execute([$assignee_id ?: null, $id]);

    // Record activity
    $pdo->prepare(
        "INSERT INTO maintenance_activities
             (request_id, activity_type, description, old_value, new_value, performed_by)
         VALUES (?, 'assignment', ?, ?, ?, ?)"
    )->execute([
        $id,
        $note !== '' ? $note : 'Ticket assigned',
        $old_assignee ?: null,
        $assignee_id ?: null,
        $user_id,
    ]);

    log_action($pdo, $user_id, 'MAINTENANCE_ASSIGN',
        "Assigned maintenance request #{$id} to user #{$assignee_id}");

    return ['status' => 'success', 'message' => 'Maintenance request assigned.'];
}

// ─── Update Maintenance Status ────────────────────────────────────────────────

/**
 * Move a ticket between Kanban columns.
 * Automatically sets resolved_at when status → resolved.
 *
 * @return array{status: string, message: string}
 */
function handle_update_maintenance_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions to update maintenance status.'];
    }

    $id         = (int)($data['id'] ?? 0);
    $new_status = trim($data['status'] ?? '');
    $note       = trim($data['note'] ?? '');

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maintenance request ID required.'];
    }

    if (!in_array($new_status, MAINTENANCE_STATUSES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid status value.'];
    }

    $stmt = $pdo->prepare("SELECT id, status FROM maintenance_requests WHERE id = ?");
    $stmt->execute([$id]);
    $mr = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mr) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Maintenance request not found.'];
    }

    $old_status = $mr['status'];
    if ($old_status === $new_status) {
        return ['status' => 'success', 'message' => 'Status unchanged.'];
    }

    // resolved_at is set when transitioning INTO resolved
    $resolved_at_sql = ($new_status === 'resolved') ? ', resolved_at = NOW()' : '';

    $pdo->prepare(
        "UPDATE maintenance_requests
         SET status = ?, updated_at = NOW() {$resolved_at_sql}
         WHERE id = ?"
    )->execute([$new_status, $id]);

    // Activity record
    $pdo->prepare(
        "INSERT INTO maintenance_activities
             (request_id, activity_type, description, old_value, new_value, performed_by)
         VALUES (?, 'status_change', ?, ?, ?, ?)"
    )->execute([
        $id,
        $note !== '' ? $note : "Status changed to {$new_status}",
        $old_status,
        $new_status,
        $user_id,
    ]);

    log_action($pdo, $user_id, 'MAINTENANCE_STATUS_CHANGE',
        "Maintenance request #{$id}: {$old_status} → {$new_status}");

    return ['status' => 'success', 'message' => "Status updated to '{$new_status}'."];
}

// ─── Add Activity / Comment ───────────────────────────────────────────────────

/**
 * Append a comment, cost update, or photo log entry to a maintenance request timeline.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_add_maintenance_activity(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'staff'], true) && !$granted) {
        // Homeowner: can only add comments to their own requests
        $own_chk = $pdo->prepare("SELECT reported_by FROM maintenance_requests WHERE id = ?");
        $own_chk->execute([(int)($data['request_id'] ?? 0)]);
        $own_mr = $own_chk->fetch(PDO::FETCH_ASSOC);
        if (!$own_mr || (int)$own_mr['reported_by'] !== $user_id) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Permission denied.'];
        }
    }

    $id            = (int)($data['request_id'] ?? 0);
    $activity_type = trim($data['activity_type'] ?? 'comment');
    $description   = trim($data['description'] ?? '');
    $old_value     = trim($data['old_value'] ?? '');
    $new_value     = trim($data['new_value'] ?? '');
    $photo_path    = trim($data['photo_path'] ?? '');

    $allowed_types = ['status_change','assignment','comment','cost_update','escalation','photo_upload'];

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'request_id is required.'];
    }

    if (!in_array($activity_type, $allowed_types, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid activity_type.'];
    }

    if ($description === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'description is required.'];
    }

    // Verify request exists
    $stmt = $pdo->prepare("SELECT id FROM maintenance_requests WHERE id = ?");
    $stmt->execute([$id]);
    if (!$stmt->fetchColumn()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Maintenance request not found.'];
    }

    // photo_path safety: must be a relative path without traversal
    if ($photo_path !== '' && (
        str_contains($photo_path, '..') ||
        str_starts_with($photo_path, '/') ||
        str_starts_with($photo_path, '\\') ||
        preg_match('/^[a-zA-Z]:/', $photo_path)
    )) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid photo_path.'];
    }

    $pdo->prepare(
        "INSERT INTO maintenance_activities
             (request_id, activity_type, description, old_value, new_value, performed_by, photo_path)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $id,
        $activity_type,
        $description,
        $old_value !== '' ? $old_value : null,
        $new_value !== '' ? $new_value : null,
        $user_id,
        $photo_path !== '' ? $photo_path : null,
    ]);
    $activity_id = (int)$pdo->lastInsertId();

    log_action($pdo, $user_id, 'MAINTENANCE_ACTIVITY',
        "Added {$activity_type} to maintenance request #{$id}");

    return ['status' => 'success', 'message' => 'Activity recorded.', 'id' => $activity_id];
}

// ─── Rate Maintenance ─────────────────────────────────────────────────────────

/**
 * Homeowner (or staff on behalf) submits a satisfaction rating after resolution.
 *
 * @return array{status: string, message: string}
 */
function handle_rate_maintenance(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id      = (int)($data['id'] ?? 0);
    $rating  = (int)($data['rating'] ?? 0);
    $comment = trim($data['comment'] ?? '');

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maintenance request ID required.'];
    }

    if ($rating < 1 || $rating > 5) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Rating must be between 1 and 5.'];
    }

    $stmt = $pdo->prepare("SELECT id, status, satisfaction_rating, reported_by FROM maintenance_requests WHERE id = ?");
    $stmt->execute([$id]);
    $mr = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mr) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Maintenance request not found.'];
    }

    // Only the reporter (or admin) can rate
    if (!in_array($role, ['superadmin', 'admin'], true) && (int)$mr['reported_by'] !== $user_id) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only the request submitter can rate.'];
    }

    if (!in_array($mr['status'], ['resolved', 'closed'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Rating can only be submitted for resolved or closed requests.'];
    }

    if ($mr['satisfaction_rating'] !== null) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This request has already been rated.'];
    }

    $pdo->prepare(
        "UPDATE maintenance_requests
         SET satisfaction_rating = ?, satisfaction_comment = ?, updated_at = NOW()
         WHERE id = ?"
    )->execute([$rating, $comment !== '' ? $comment : null, $id]);

    // Activity log
    $pdo->prepare(
        "INSERT INTO maintenance_activities
             (request_id, activity_type, description, new_value, performed_by)
         VALUES (?, 'rating_submitted', ?, ?, ?)"
    )->execute([
        $id,
        "Satisfaction rating {$rating}/5 submitted" . ($comment !== '' ? ": {$comment}" : ''),
        (string)$rating,
        $user_id,
    ]);

    log_action($pdo, $user_id, 'MAINTENANCE_RATED',
        "Maintenance request #{$id} rated {$rating}/5");

    return ['status' => 'success', 'message' => 'Rating submitted. Thank you!'];
}

// ─── Activity Timeline ────────────────────────────────────────────────────────

/**
 * Returns the full activity timeline for a single maintenance request.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_maintenance_timeline(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maintenance request ID required.'];
    }

    // Verify request exists and enforce ownership for non-admin roles
    $stmt = $pdo->prepare("SELECT id, reported_by FROM maintenance_requests WHERE id = ?");
    $stmt->execute([$id]);
    $mr = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mr) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Maintenance request not found.'];
    }

    // Non-staff roles can only view timeline for their own requests
    if (!in_array($role, ['superadmin', 'admin', 'staff', 'guard'], true) && !$granted
        && (int)$mr['reported_by'] !== $user_id) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $stmt2 = $pdo->prepare(
        "SELECT ma.*, CONCAT(u.first_name, ' ', u.last_name) AS performer_name
         FROM maintenance_activities ma
         JOIN users u ON ma.performed_by = u.id
         WHERE ma.request_id = ?
         ORDER BY ma.created_at ASC"
    );
    $stmt2->execute([$id]);

    return ['status' => 'success', 'data' => $stmt2->fetchAll(PDO::FETCH_ASSOC)];
}

// ─── Escalate Maintenance ─────────────────────────────────────────────────────

/**
 * Escalate a maintenance request to admin/management attention.
 * Sets priority to 'emergency' and records an escalation activity.
 *
 * @return array{status: string, message: string}
 */
function handle_escalate_maintenance(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'staff'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions to escalate.'];
    }

    $id     = (int)($data['id'] ?? 0);
    $reason = trim($data['reason'] ?? '');

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maintenance request ID required.'];
    }

    if ($reason === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Escalation reason is required.'];
    }

    $stmt = $pdo->prepare("SELECT id, priority FROM maintenance_requests WHERE id = ?");
    $stmt->execute([$id]);
    $mr = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mr) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Maintenance request not found.'];
    }

    $old_priority = $mr['priority'];

    $pdo->prepare(
        "UPDATE maintenance_requests
         SET priority = 'emergency', updated_at = NOW()
         WHERE id = ?"
    )->execute([$id]);

    $pdo->prepare(
        "INSERT INTO maintenance_activities
             (request_id, activity_type, description, old_value, new_value, performed_by)
         VALUES (?, 'escalation', ?, ?, 'emergency', ?)"
    )->execute([$id, "Escalated: {$reason}", $old_priority, $user_id]);

    log_action($pdo, $user_id, 'MAINTENANCE_ESCALATE',
        "Escalated maintenance request #{$id}: {$reason}");

    return ['status' => 'success', 'message' => 'Maintenance request escalated to emergency priority.'];
}

// ─── SLA Report ───────────────────────────────────────────────────────────────

/**
 * Returns SLA compliance summary by category and priority for a date range.
 *
 * @return array{status: string, data: array<string, mixed>}
 */
function handle_get_maintenance_sla_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions for SLA report.'];
    }

    $start = trim($data['start'] ?? $_GET['start'] ?? date('Y-m-01'));
    $end   = trim($data['end']   ?? $_GET['end']   ?? date('Y-m-t'));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'start and end must be YYYY-MM-DD.'];
    }

    // Overall stats
    $stmt = $pdo->prepare(
        "SELECT priority,
                COUNT(*) AS total,
                SUM(CASE WHEN due_date IS NOT NULL AND resolved_at IS NOT NULL
                         AND resolved_at <= due_date THEN 1 ELSE 0 END) AS on_time,
                SUM(CASE WHEN due_date IS NOT NULL
                         AND (resolved_at IS NULL OR resolved_at > due_date) THEN 1 ELSE 0 END) AS breached,
                ROUND(AVG(TIMESTAMPDIFF(HOUR, created_at, COALESCE(resolved_at, NOW()))), 1) AS avg_resolution_hours
         FROM maintenance_requests
         WHERE created_at BETWEEN ? AND ?
           AND status NOT IN ('cancelled')
         GROUP BY priority
         ORDER BY FIELD(priority, 'emergency','urgent','normal','low')"
    );
    $stmt->execute([$start, $end . ' 23:59:59']);
    $by_priority = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Category breakdown
    $stmt2 = $pdo->prepare(
        "SELECT category, COUNT(*) AS total,
                SUM(CASE WHEN status IN ('resolved','closed') THEN 1 ELSE 0 END) AS resolved,
                ROUND(AVG(TIMESTAMPDIFF(HOUR, created_at, COALESCE(resolved_at, NOW()))), 1) AS avg_hours
         FROM maintenance_requests
         WHERE created_at BETWEEN ? AND ?
           AND status NOT IN ('cancelled')
         GROUP BY category ORDER BY total DESC"
    );
    $stmt2->execute([$start, $end . ' 23:59:59']);
    $by_category = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    // Worst offenders (open + overdue)
    $stmt3 = $pdo->prepare(
        "SELECT mr.id, mr.title, mr.priority, mr.created_at, mr.due_date,
                DATEDIFF(CURDATE(), mr.due_date) AS days_overdue,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label
         FROM maintenance_requests mr
         JOIN properties p ON mr.property_id = p.id
         WHERE mr.due_date < CURDATE()
           AND mr.status NOT IN ('resolved','closed','cancelled')
         ORDER BY days_overdue DESC LIMIT 20"
    );
    $stmt3->execute();
    $overdue_tickets = $stmt3->fetchAll(PDO::FETCH_ASSOC);

    return [
        'status' => 'success',
        'data'   => [
            'period_start'    => $start,
            'period_end'      => $end,
            'by_priority'     => $by_priority,
            'by_category'     => $by_category,
            'overdue_tickets' => $overdue_tickets,
        ],
    ];
}
