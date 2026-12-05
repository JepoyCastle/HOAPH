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
 * Does this caller hold properties_edit? Linking an owner to a lot changes the lot, so adding an owner (owners_edit)
 * is not enough. Fails closed when the permission helper is not loaded.
 */
function owners_can_link_property(string $role, bool $granted): bool
{
    if ($role === 'superadmin') {
        return true;
    }
    if (!function_exists('hasPermissionWithRoleFallback')) {
        return false;
    }
    return hasPermissionWithRoleFallback('properties_edit', $_SESSION['custom_permissions'] ?? [], $role);
}

/**
 * Save (insert or update) an owner.
 *
 * When ADDING an owner the officer may also pick the lot and the buyer's acceptance date (HOAPH owner + lot picker).
 * Input: property_id (optional), buyers_acceptance_date (optional, needs a lot). The owner and the lot link are one
 * transaction: if the lot was taken in the meantime nothing is created. Dues for the acceptance date are generated
 * after the commit, exactly as saving the lot from the Properties page does.
 *
 * @return array{status: string, message: string, id?: int, property_id?: int, arrears_generated?: int}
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

    $linkLot  = (int) ($data['property_id'] ?? 0);
    $linkDate = trim((string) ($data['buyers_acceptance_date'] ?? ''));
    if ($linkLot > 0 || $linkDate !== '') {
        if ($id) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'A lot and acceptance date can only be set when adding a new owner. To change an existing owner\'s lot, edit the property.'];
        }
        if ($linkLot <= 0) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Choose a lot for the acceptance date, or clear the date.'];
        }
        if ($linkDate !== '') {
            $dt = \DateTime::createFromFormat('Y-m-d', $linkDate);
            if (!$dt || $dt->format('Y-m-d') !== $linkDate) {
                http_response_code(400);
                return ['status' => 'error', 'message' => 'Invalid acceptance date.'];
            }
        }
        if (!owners_can_link_property($role, $granted)) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'You do not have permission to assign a lot. Add the owner without a lot, or ask a superadmin.'];
        }
    }

    if ($id) {
        $sql = "UPDATE owners
                SET first_name = :first_name, last_name = :last_name,
                    email = :email, phone = :phone,
                    sync_status = 0, last_synced_at = NULL
                WHERE id = :id";
        $params[':id'] = (int)$id;
        $pdo->prepare($sql)->execute($params);
        $ownerId = (int)$id;
        log_action($pdo, $user_id, 'OWNER_SAVE', "Saved owner: {$params[':first_name']} {$params[':last_name']}");
        gsheets_queue_sync($pdo, $user_id, 'owners', (int)$id, 'update');
        return ['status' => 'success', 'message' => 'Owner saved.', 'id' => $ownerId];
    }

    $insert = "INSERT INTO owners (first_name, last_name, email, phone)
               VALUES (:first_name, :last_name, :email, :phone)";

    if ($linkLot <= 0) {
        $pdo->prepare($insert)->execute($params);
        $ownerId = (int)$pdo->lastInsertId();
        log_action($pdo, $user_id, 'OWNER_SAVE', "Saved owner: {$params[':first_name']} {$params[':last_name']}");
        gsheets_queue_sync($pdo, $user_id, 'owners', null, 'insert');
        return ['status' => 'success', 'message' => 'Owner saved.', 'id' => $ownerId];
    }

    // Owner + lot, all or nothing.
    $pdo->beginTransaction();
    try {
        $lot = $pdo->prepare('SELECT id, block, lot, owner_id, consolidated_with_id, buyers_acceptance_date FROM properties WHERE id = ? FOR UPDATE');
        $lot->execute([$linkLot]);
        $prop = $lot->fetch(PDO::FETCH_ASSOC);
        if (!$prop) {
            $pdo->rollBack();
            http_response_code(404);
            return ['status' => 'error', 'message' => 'That lot no longer exists. The owner was not added.'];
        }
        $label = 'Block ' . $prop['block'] . ' Lot ' . $prop['lot'];
        if (!empty($prop['owner_id'])) {
            $pdo->rollBack();
            http_response_code(409);
            return ['status' => 'error', 'message' => "{$label} already has an owner. The owner was not added. Pick another lot, or change that lot's owner from the Properties page."];
        }
        if (!empty($prop['consolidated_with_id'])) {
            $pdo->rollBack();
            http_response_code(409);
            return ['status' => 'error', 'message' => "{$label} was consolidated into another lot and cannot take an owner. The owner was not added."];
        }

        $pdo->prepare($insert)->execute($params);
        $ownerId = (int)$pdo->lastInsertId();

        $finalDate = $linkDate !== '' ? $linkDate : ($prop['buyers_acceptance_date'] ?: null);
        $upd = $pdo->prepare(
            'UPDATE properties SET owner_id = ?, buyers_acceptance_date = ?, sync_status = 0, last_synced_at = NULL
             WHERE id = ? AND owner_id IS NULL'
        );
        $upd->execute([$ownerId, $finalDate, $linkLot]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            return ['status' => 'error', 'message' => "{$label} was taken while saving. The owner was not added."];
        }
        $name = trim($params[':first_name'] . ' ' . $params[':last_name']);
        log_property_event($pdo, $linkLot, 'OWNER_CHANGE', "Ownership assigned to {$name}", $user_id, $ownerId);
        log_action($pdo, $user_id, 'OWNER_SAVE', "Saved owner: {$name} and assigned {$label}");
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('handle_save_owner (with lot) error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Could not save the owner. Nothing was saved.'];
    }
    gsheets_queue_sync($pdo, $user_id, 'owners', $ownerId, 'insert');
    gsheets_queue_sync($pdo, $user_id, 'properties', $linkLot, 'update');

    // Dues for the acceptance date (idempotent; same helper the Properties page uses). A failure here never undoes
    // the link: the officer is told to check the dues instead.
    $generated = 0;
    $duesNote  = '';
    if ($finalDate !== null) {
        require_once __DIR__ . '/arrears.php';
        try {
            $bf = backfill_arrears_for_property($pdo, $linkLot, $user_id);
            $generated = (int) ($bf['data']['generated'] ?? 0);
            if (($bf['status'] ?? '') !== 'success') {
                $duesNote = ' Dues could not be generated (' . ($bf['message'] ?? 'unknown reason') . '); check Billing.';
            } elseif ($generated === 0 && !empty($bf['data']['note'])) {
                // Nothing is due yet under the HOA's billing-month rule: say why rather than leave a blank.
                $duesNote = ' No dues are billed yet. ' . $bf['data']['note'];
            }
        } catch (\Throwable $e) {
            error_log('[save_owner] backfill failed for property ' . $linkLot . ': ' . $e->getMessage());
            $duesNote = ' Dues could not be generated; check Billing.';
        }
    }
    $message = "Owner saved and assigned to {$label}."
        . ($generated > 0 ? " {$generated} month(s) of dues generated." : '')
        . $duesNote;

    return ['status' => 'success', 'message' => $message, 'id' => $ownerId, 'property_id' => $linkLot, 'arrears_generated' => $generated];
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
