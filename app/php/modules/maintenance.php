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

    if (!empty($_GET['status'])) {
        $sql .= ' AND mr.status = ?';
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['priority'])) {
        $sql .= ' AND mr.priority = ?';
        $params[] = $_GET['priority'];
    }
    if (!empty($_GET['property_id'])) {
        $sql .= ' AND mr.property_id = ?';
        $params[] = (int)$_GET['property_id'];
    }
    if (!empty($_GET['search'])) {
        $sql .= ' AND (mr.title LIKE ? OR mr.description LIKE ?)';
        $term = '%' . $_GET['search'] . '%';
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

    $stmt = $pdo->prepare(
        "INSERT INTO maintenance_requests (property_id, title, description, category, priority, status, reported_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    $stmt->execute([
        $propertyId,
        $data['title'] ?? 'Maintenance Request',
        $data['description'] ?? '',
        $data['category'] ?? 'general',
        $data['priority'] ?? 'medium',
        $data['status'] ?? 'pending',
        $user_id,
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

    $fields = [];
    $params = [];
    $allowed = ['title', 'description', 'category', 'priority', 'status', 'assigned_to', 'estimated_cost', 'actual_cost', 'completed_at'];

    foreach ($allowed as $field) {
        if (array_key_exists($field, $data)) {
            $fields[] = "{$field} = ?";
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

    return ['status' => 'success', 'message' => 'Maintenance request updated.'];
}
