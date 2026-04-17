<?php
declare(strict_types=1);

/**
 * Property Transfers module.
 *
 * Handles ownership transfer workflow: recording transfers,
 * listing transfer history, and deleting transfer records.
 */

/**
 * Transfer property ownership to a new owner.
 *
 * Creates a transfer record, updates the property's owner/pasalo status,
 * and optionally resets membership fee.
 *
 * @return array{status: string, message: string}
 */
function handle_transfer_property(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId   = (int)($data['property_id'] ?? 0);
    $toOwnerId    = (int)($data['to_owner_id'] ?? 0);
    $transferDate = $data['transfer_date'] ?? date('Y-m-d');
    $remarks      = trim($data['remarks'] ?? '');

    if (!$propertyId || !$toOwnerId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property and new owner are required.'];
    }

    $pdo->beginTransaction();
    try {
        // Get current owner
        $stmt = $pdo->prepare("SELECT owner_id FROM properties WHERE id = ?");
        $stmt->execute([$propertyId]);
        $prop = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$prop) {
            throw new \Exception('Property not found.');
        }

        $fromOwnerId = (int)$prop['owner_id'];
        if ($fromOwnerId === $toOwnerId) {
            throw new \Exception('New owner is the same as current owner.');
        }

        // Record transfer
        $pdo->prepare(
            "INSERT INTO property_transfers
             (property_id, from_owner_id, to_owner_id, transfer_date, remarks, created_by)
             VALUES (?, ?, ?, ?, ?, ?)"
        )->execute([$propertyId, $fromOwnerId, $toOwnerId, $transferDate, $remarks ?: null, $user_id]);

        // Update property
        $pdo->prepare(
            "UPDATE properties
             SET previous_owner_id = owner_id, owner_id = ?, is_pasalo = 1,
                 sync_status = 0, last_synced_at = NULL
             WHERE id = ?"
        )->execute([$toOwnerId, $propertyId]);

        // Update assumed_by_name
        $nameStmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM owners WHERE id = ?");
        $nameStmt->execute([$toOwnerId]);
        $newName = $nameStmt->fetchColumn() ?: 'Unknown';
        $pdo->prepare("UPDATE properties SET assumed_by_name = ? WHERE id = ?")->execute([$newName, $propertyId]);

        // Get old owner name for logging
        $nameStmt->execute([$fromOwnerId]);
        $oldName = $nameStmt->fetchColumn() ?: 'Unknown';

        log_property_event(
            $pdo, $propertyId, 'OWNERSHIP_TRANSFER',
            "Ownership transferred from {$oldName} to {$newName}. Remarks: {$remarks}",
            $user_id, $toOwnerId
        );
        log_action($pdo, $user_id, 'PROPERTY_TRANSFER',
            "Transferred property #{$propertyId} from owner #{$fromOwnerId} to #{$toOwnerId}");

        // Reset membership fee if setting enabled
        if (get_setting($pdo, 'reset_membership_on_owner_change') === '1') {
            $pdo->prepare(
                "UPDATE properties
                 SET membership_fee_paid = 0, membership_fee_paid_date = NULL,
                     membership_fee_or_number = NULL
                 WHERE id = ?"
            )->execute([$propertyId]);
        }

        $pdo->commit();
        gsheets_queue_sync($pdo, $user_id, 'properties', $propertyId, 'update');

        return ['status' => 'success', 'message' => "Property transferred to {$newName} successfully."];
    } catch (\Exception $e) {
        $pdo->rollBack();
        http_response_code(400);
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}

/**
 * Get transfer history, optionally filtered by property_id.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_transfers(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = $_GET['property_id'] ?? null;

    $sql = "SELECT t.*,
                   p.block, p.lot,
                   fo.first_name AS from_first, fo.last_name AS from_last,
                   tn.first_name AS to_first, tn.last_name AS to_last,
                   u.first_name AS created_first, u.last_name AS created_last
            FROM property_transfers t
            LEFT JOIN properties p ON t.property_id = p.id
            LEFT JOIN owners fo ON t.from_owner_id = fo.id
            LEFT JOIN owners tn ON t.to_owner_id = tn.id
            LEFT JOIN users u ON t.created_by = u.id";

    $params = [];
    if ($propertyId) {
        $sql    .= ' WHERE t.property_id = ?';
        $params[] = (int)$propertyId;
    }
    $sql .= ' ORDER BY t.transfer_date DESC, t.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Delete a transfer record (superadmin only).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_transfer(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Transfer ID required.'];
    }

    $pdo->prepare("DELETE FROM property_transfers WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'TRANSFER_DELETE', "Deleted transfer record #{$id}");

    return ['status' => 'success', 'message' => 'Transfer record deleted.'];
}
