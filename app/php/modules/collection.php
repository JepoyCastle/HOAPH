<?php
declare(strict_types=1);

/**
 * Collection module.
 *
 * Tracks collection attempts/logs for delinquent properties.
 */

/**
 * Get collection logs with history and statistics.
 *
 * @return array{status: string, data: array}
 */
function handle_get_collection_logs(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = isset($data['property_id']) ? (int)$data['property_id'] : null;

    // Collection history
    $sql = "SELECT cl.*, p.block, p.lot,
                   CONCAT(o.last_name, ', ', o.first_name) AS owner_name,
                   u.first_name AS agent_first, u.last_name AS agent_last
            FROM collection_logs cl
            JOIN properties p ON cl.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id
            LEFT JOIN users u ON cl.user_id = u.id";
    $params = [];
    if ($propertyId) {
        $sql .= " WHERE cl.property_id = ?";
        $params[] = $propertyId;
    }
    $sql .= " ORDER BY cl.contact_date DESC, cl.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Collection stats
    $stats = [];
    $statsStmt = $pdo->query(
        "SELECT status, COUNT(*) AS cnt, SUM(amount_promised) AS total_promised
         FROM collection_logs GROUP BY status"
    );
    foreach ($statsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stats[$row['status']] = [
            'count'          => (int)$row['cnt'],
            'total_promised' => $row['total_promised'] ?? '0.00',
        ];
    }

    return ['status' => 'success', 'data' => ['history' => $history, 'stats' => $stats]];
}

/**
 * Log a collection attempt.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_log_collection_attempt(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId   = (int)($data['property_id'] ?? 0);
    $contactDate  = $data['contact_date'] ?? date('Y-m-d');
    $contactType  = $data['contact_type'] ?? 'phone';   // phone, email, visit, letter
    $collStatus   = $data['status'] ?? 'contacted';      // contacted, promised, no_response, refused
    $notes        = $data['notes'] ?? '';
    $amtPromised  = $data['amount_promised'] ?? null;
    $promisedDate = $data['promised_date'] ?? null;

    if (!$propertyId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    $pdo->prepare(
        "INSERT INTO collection_logs (property_id, user_id, contact_date, contact_type, status, notes, amount_promised, promised_date)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    )->execute([$propertyId, $user_id, $contactDate, $contactType, $collStatus, $notes, $amtPromised, $promisedDate]);

    $id = (int)$pdo->lastInsertId();
    log_property_event($pdo, $propertyId, 'COLLECTION_LOG', "Collection attempt ({$contactType}): {$collStatus}", $user_id, $id);
    log_action($pdo, $user_id, 'COLLECTION_LOG', "Logged collection attempt for property #{$propertyId}");

    return ['status' => 'success', 'message' => 'Collection attempt logged.', 'id' => $id];
}

/**
 * Delete a collection log (superadmin only).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_collection_log(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $logId = (int)($data['id'] ?? 0);
    $pdo->prepare("DELETE FROM collection_logs WHERE id = ?")->execute([$logId]);
    log_action($pdo, $user_id, 'COLLECTION_LOG_DELETE', "Deleted collection log #{$logId}");

    return ['status' => 'success', 'message' => 'Collection log deleted.'];
}
