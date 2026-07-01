<?php
declare(strict_types=1);

/**
 * Owners module.
 *
 * CRUD for property owners: list, save, delete, plus related
 * properties and vehicles lookups.
 */

/**
 * Get all owners with their linked property info.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_owners(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query("
        SELECT o.*,
               COUNT(p.id) AS property_count,
               GROUP_CONCAT(DISTINCT CONCAT('Blk ', p.block, ' Lot ', p.lot)
                   ORDER BY p.block, p.lot SEPARATOR ', ') AS linked_properties,
               GROUP_CONCAT(DISTINCT p.id ORDER BY p.block, p.lot) AS linked_property_ids
        FROM owners o
        LEFT JOIN properties p ON o.id = p.owner_id
        GROUP BY o.id
        ORDER BY o.last_name, o.first_name
    ");

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert or update) an owner.
 *
 * @return array{status: string, message: string, id: int}
 */
function handle_save_owner(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = $data['id'] ?? null;

    $params = [
        ':first_name' => mb_strtoupper(trim($data['first_name'] ?? ''), 'UTF-8'),
        ':last_name'  => mb_strtoupper(trim($data['last_name']  ?? ''), 'UTF-8'),
        ':email'      => !empty($data['email']) ? $data['email'] : null,
        ':phone'      => !empty($data['phone']) ? $data['phone'] : null,
    ];

    if ($params[':first_name'] === '' && $params[':last_name'] === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'First name or last name is required.'];
    }

    if ($id) {
        $sql = "UPDATE owners
                SET first_name = :first_name, last_name = :last_name,
                    email = :email, phone = :phone,
                    sync_status = 0, last_synced_at = NULL
                WHERE id = :id";
        $params[':id'] = (int)$id;
    } else {
        $sql = "INSERT INTO owners (first_name, last_name, email, phone)
                VALUES (:first_name, :last_name, :email, :phone)";
    }

    $pdo->prepare($sql)->execute($params);
    $ownerId = $id ? (int)$id : (int)$pdo->lastInsertId();

    log_action($pdo, $user_id, 'OWNER_SAVE', "Saved owner: {$params[':first_name']} {$params[':last_name']}");
    gsheets_queue_sync($pdo, $user_id, 'owners', $id ? (int)$id : null, $id ? 'update' : 'insert');

    return ['status' => 'success', 'message' => 'Owner saved.', 'id' => $ownerId];
}

/**
 * Delete an owner (only if not linked to any property).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_owner(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Owner ID is required.'];
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM properties WHERE owner_id = ?");
    $stmt->execute([$id]);
    if ((int)$stmt->fetchColumn() > 0) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot delete owner. They are still assigned to one or more properties.'];
    }

    $pdo->prepare("DELETE FROM owners WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'OWNER_DELETE', "Deleted owner ID: {$id}");
    gsheets_queue_sync($pdo, $user_id, 'owners', $id, 'delete');

    return ['status' => 'success', 'message' => 'Owner deleted successfully.'];
}

/**
 * Get properties owned by a specific owner.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_owner_properties(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $ownerId = (int)($_GET['owner_id'] ?? 0);
    if ($ownerId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Owner ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT p.id, p.block, p.lot, p.status, p.is_pasalo, p.model
         FROM properties p WHERE p.owner_id = ? ORDER BY p.block, p.lot"
    );
    $stmt->execute([$ownerId]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Get vehicles (car stickers) for all properties of a specific owner.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_owner_vehicles(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $ownerId = (int)($_GET['owner_id'] ?? 0);
    if ($ownerId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Owner ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT cs.*, p.block, p.lot
         FROM car_stickers cs
         JOIN properties p ON cs.property_id = p.id
         WHERE p.owner_id = ?
         ORDER BY cs.sticker_number"
    );
    $stmt->execute([$ownerId]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}
