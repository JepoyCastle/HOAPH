<?php
declare(strict_types=1);

/**
 * Fines module.
 *
 * HOA property fines: CRUD and status management.
 */

/**
 * Get outstanding fines with property/owner info.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_fines_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT f.*, p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name
         FROM fines f
         JOIN properties p ON f.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE f.status IN ('pending', 'disputed')
         ORDER BY f.fine_date DESC"
    );
    $outstanding = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Also get all fines for overview
    $allStmt = $pdo->query(
        "SELECT f.*, p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name
         FROM fines f
         JOIN properties p ON f.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         ORDER BY f.fine_date DESC"
    );
    $allFines = $allStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'status'           => 'success',
        'outstanding_fines' => $outstanding,
        'all_fines'        => $allFines,
    ];
}

/**
 * Create a new fine.
 *
 * @return array{status: string, message: string, fine_id?: int}
 */
function handle_create_fine(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId  = (int)($data['property_id'] ?? 0);
    $fineType    = $data['fine_type'] ?? '';
    $description = $data['description'] ?? '';
    $amount      = $data['amount'] ?? '0.00';
    $fineDate    = $data['fine_date'] ?? date('Y-m-d');
    $dueDate     = $data['due_date'] ?? null;
    $violationId = !empty($data['violation_id']) ? (int)$data['violation_id'] : null;

    if (!$propertyId || empty($fineType) || !is_numeric($amount)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property, fine type, and amount are required.'];
    }

    $stmt = $pdo->prepare(
        "INSERT INTO fines (property_id, fine_type, description, amount, fine_date, due_date, violation_id, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$propertyId, $fineType, $description, $amount, $fineDate, $dueDate, $violationId, $user_id]);
    $fineId = (int)$pdo->lastInsertId();

    log_property_event($pdo, $propertyId, 'FINE_CREATED', "Fine created: {$fineType} - PHP {$amount}", $user_id, $fineId);
    log_action($pdo, $user_id, 'FINE_CREATE', "Fine #{$fineId} for property #{$propertyId}: PHP {$amount}");

    return ['status' => 'success', 'message' => 'Fine created.', 'fine_id' => $fineId];
}

/**
 * Update fine status.
 *
 * @return array{status: string, message: string}
 */
function handle_update_fine_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $fineId   = (int)($data['fine_id'] ?? 0);
    $status   = $data['status'] ?? '';
    $allowed  = ['pending', 'paid', 'waived', 'disputed', 'cancelled'];

    if (!in_array($status, $allowed, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid fine status.'];
    }

    $update = "UPDATE fines SET status = ?";
    $params = [$status];
    if ($status === 'paid') {
        $update .= ", paid_date = ?";
        $params[] = $data['paid_date'] ?? date('Y-m-d');
    }
    if ($status === 'waived') {
        $update .= ", waived_reason = ?";
        $params[] = $data['waived_reason'] ?? null;
    }
    $update .= " WHERE id = ?";
    $params[] = $fineId;

    $pdo->prepare($update)->execute($params);
    log_action($pdo, $user_id, 'FINE_STATUS_UPDATE', "Fine #{$fineId} → {$status}");

    return ['status' => 'success', 'message' => "Fine marked as {$status}."];
}

/**
 * Delete a fine (superadmin only).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_fine(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $fineId = (int)($data['fine_id'] ?? $data['id'] ?? 0);
    $pdo->prepare("DELETE FROM fines WHERE id = ?")->execute([$fineId]);
    log_action($pdo, $user_id, 'FINE_DELETE', "Deleted fine #{$fineId}");

    return ['status' => 'success', 'message' => 'Fine deleted.'];
}
