<?php
declare(strict_types=1);

/**
 * Property Services Module
 *
 * Handles: CRUD for per-property service subscriptions.
 * Links a property to a catalog product/service with optional price override.
 */

// ── List services for a property ─────────────────────────────────────────────

/**
 * Get all service assignments for a specific property.
 *
 * @param PDO   $pdo
 * @param array $data    Expected: property_id (int, required)
 * @param int   $user_id
 * @param string $role
 * @param bool  $granted
 * @return array{status: string, data?: list<array>}
 */
function handle_get_property_services(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = (int)($_GET['property_id'] ?? $data['property_id'] ?? 0);
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    // Verify property exists (prevents probing non-existent IDs)
    $exists = $pdo->prepare("SELECT 1 FROM properties WHERE id = ?");
    $exists->execute([$property_id]);
    if (!$exists->fetchColumn()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found.'];
    }

    $stmt = $pdo->prepare(
        "SELECT ps.id, ps.property_id, ps.product_id, ps.status,
                ps.started_at, ps.ended_at, ps.override_amount,
                ps.notes, ps.created_at, ps.updated_at,
                p.code   AS product_code,
                p.name   AS product_name,
                p.category AS product_category,
                p.unit_amount AS catalog_price,
                p.is_recurring,
                p.recurrence_interval,
                p.gl_account,
                u.full_name AS created_by_name
         FROM property_services ps
         JOIN products_services p ON p.id = ps.product_id
         LEFT JOIN users u ON u.id = ps.created_by
         WHERE ps.property_id = ?
         ORDER BY ps.status ASC, p.name ASC"
    );
    $stmt->execute([$property_id]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(\PDO::FETCH_ASSOC)];
}

// ── Assign a service to a property ───────────────────────────────────────────

/**
 * Create a new property ↔ service assignment.
 *
 * @param PDO   $pdo
 * @param array $data  Expected: property_id, product_id, started_at, override_amount (opt), notes (opt)
 * @param int   $user_id
 * @param string $role
 * @param bool  $granted
 * @return array{status: string, id?: int, message?: string}
 */
function handle_assign_property_service(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id     = (int)($data['property_id'] ?? 0);
    $product_id      = (int)($data['product_id'] ?? 0);
    $started_at      = trim($data['started_at'] ?? date('Y-m-d'));
    $override_amount = isset($data['override_amount']) && $data['override_amount'] !== ''
        ? (string)$data['override_amount']
        : null;
    $notes           = trim($data['notes'] ?? '');

    // ── Input validation ─────────────────────────────────────────────────────
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }
    if ($product_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Product/Service is required.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $started_at)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid start date format (YYYY-MM-DD).'];
    }
    if ($override_amount !== null) {
        if (!is_numeric($data['override_amount']) || bccomp($override_amount, '0', 2) < 0) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Override amount must be a non-negative number.'];
        }
    }

    // ── Verify FK references ─────────────────────────────────────────────────
    $prop_check = $pdo->prepare("SELECT 1 FROM properties WHERE id = ?");
    $prop_check->execute([$property_id]);
    if (!$prop_check->fetchColumn()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found.'];
    }

    $prod_check = $pdo->prepare("SELECT 1 FROM products_services WHERE id = ?");
    $prod_check->execute([$product_id]);
    if (!$prod_check->fetchColumn()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Product/Service not found.'];
    }

    // ── Check for duplicate (UNIQUE constraint would catch it, but nicer error) ─
    $dup = $pdo->prepare(
        "SELECT id FROM property_services WHERE property_id = ? AND product_id = ?"
    );
    $dup->execute([$property_id, $product_id]);
    if ($dup->fetchColumn()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This service is already assigned to this property.'];
    }

    // ── Insert ───────────────────────────────────────────────────────────────
    $stmt = $pdo->prepare(
        "INSERT INTO property_services
         (property_id, product_id, status, started_at, override_amount, notes, created_by)
         VALUES (?, ?, 'active', ?, ?, ?, ?)"
    );
    $stmt->execute([
        $property_id,
        $product_id,
        $started_at,
        $override_amount,
        $notes !== '' ? $notes : null,
        $user_id,
    ]);

    $id = (int)$pdo->lastInsertId();
    return ['status' => 'success', 'id' => $id, 'message' => 'Service assigned successfully.'];
}

// ── Update a property service assignment ─────────────────────────────────────

/**
 * Update status, override amount, or notes on an existing assignment.
 *
 * @param PDO   $pdo
 * @param array $data  Expected: id (int), status (opt), override_amount (opt), notes (opt), ended_at (opt)
 * @param int   $user_id
 * @param string $role
 * @param bool  $granted
 * @return array{status: string, message?: string}
 */
function handle_update_property_service(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Assignment ID is required.'];
    }

    // Fetch current record
    $current = $pdo->prepare("SELECT * FROM property_services WHERE id = ?");
    $current->execute([$id]);
    $row = $current->fetch(\PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Assignment not found.'];
    }

    // Allowed fields
    $allowed_statuses = ['active', 'paused', 'cancelled'];
    $status = $data['status'] ?? $row['status'];
    if (!in_array($status, $allowed_statuses, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid status. Allowed: active, paused, cancelled.'];
    }

    $override_amount = array_key_exists('override_amount', $data)
        ? ($data['override_amount'] !== '' && $data['override_amount'] !== null
            ? (string)$data['override_amount']
            : null)
        : $row['override_amount'];

    if ($override_amount !== null) {
        $raw_override = $data['override_amount'] ?? $row['override_amount'];
        if (!is_numeric($raw_override) || bccomp($override_amount, '0', 2) < 0) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Override amount must be a non-negative number.'];
        }
    }

    $notes = array_key_exists('notes', $data) ? trim($data['notes']) : $row['notes'];

    // Auto-set ended_at when paused/cancelled; clear on re-activate
    $ended_at = $row['ended_at'];
    if (in_array($status, ['paused', 'cancelled'], true) && $ended_at === null) {
        $ended_at = date('Y-m-d');
    } elseif ($status === 'active' && $row['status'] !== 'active') {
        $ended_at = null;
    }

    $stmt = $pdo->prepare(
        "UPDATE property_services
         SET status = ?, override_amount = ?, notes = ?, ended_at = ?
         WHERE id = ?"
    );
    $stmt->execute([$status, $override_amount, $notes, $ended_at, $id]);

    return ['status' => 'success', 'message' => 'Assignment updated.'];
}

// ── Remove a property service assignment ─────────────────────────────────────

/**
 * Hard-delete an assignment. Only allowed if the service has never been invoiced.
 *
 * @param PDO   $pdo
 * @param array $data  Expected: id (int)
 * @param int   $user_id
 * @param string $role
 * @param bool  $granted
 * @return array{status: string, message?: string}
 */
function handle_remove_property_service(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Assignment ID is required.'];
    }

    // Verify the assignment exists
    $check = $pdo->prepare("SELECT product_id, property_id FROM property_services WHERE id = ?");
    $check->execute([$id]);
    $row = $check->fetch(\PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Assignment not found.'];
    }

    // Safety: block deletion if the service has been invoiced for this property
    $inv_check = $pdo->prepare(
        "SELECT COUNT(*) FROM invoice_items ii
         JOIN invoices inv ON inv.id = ii.invoice_id
         WHERE ii.product_service_id = ? AND inv.property_id = ?"
    );
    $inv_check->execute([$row['product_id'], $row['property_id']]);
    if ((int)$inv_check->fetchColumn() > 0) {
        http_response_code(409);
        return [
            'status'  => 'error',
            'message' => 'Cannot delete — this service has associated invoices. Cancel it instead.',
        ];
    }

    $pdo->prepare("DELETE FROM property_services WHERE id = ?")->execute([$id]);
    return ['status' => 'success', 'message' => 'Assignment removed.'];
}
