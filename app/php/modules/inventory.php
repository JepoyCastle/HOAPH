<?php
declare(strict_types=1);

/**
 * Inventory module.
 *
 * Equipment CRUD, bulk updates, rental workflow.
 */

/**
 * Get all inventory items with rented-out quantities.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_inventory(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT i.*,
                COALESCE((SELECT SUM(er.quantity)
                          FROM equipment_rentals er
                          WHERE er.inventory_id = i.id AND er.return_date IS NULL), 0) AS rented_out
         FROM inventory i
         ORDER BY i.equipment_name"
    );
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // mod_inventory_low_stock_threshold — annotate each row with a server-
    // computed `is_low_stock` flag so the UI can highlight items below the
    // configured threshold without each client re-implementing the rule.
    $threshold = max(1, (int)(get_setting($pdo, 'mod_inventory_low_stock_threshold') ?: 5));
    foreach ($items as &$row) {
        $available = max(0, (int)($row['quantity'] ?? 0) - (int)($row['rented_out'] ?? 0));
        $row['available_quantity'] = $available;
        $row['is_low_stock']       = ($available > 0 && $available <= $threshold) ? 1 : 0;
        $row['is_out_of_stock']    = ($available === 0) ? 1 : 0;
    }
    unset($row);

    return [
        'status'              => 'success',
        'data'                => $items,
        'low_stock_threshold' => $threshold,
    ];
}

/**
 * Save (insert/update) an inventory item.
 *
 * @return array{status: string, message: string}
 */
function handle_save_inventory(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id       = $data['id'] ?? null;
    $quantity = max(1, (int)($data['quantity'] ?? 1));

    $params = [
        ':equipment_name'          => $data['equipment_name'] ?? '',
        ':serial_number'           => !empty($data['serial_number']) ? $data['serial_number'] : null,
        ':description'             => !empty($data['description']) ? $data['description'] : null,
        ':acquisition_date'        => !empty($data['acquisition_date']) ? $data['acquisition_date'] : null,
        ':purchase_price'          => !empty($data['purchase_price']) ? str_replace(',', '', $data['purchase_price']) : null,
        ':vendor'                  => !empty($data['vendor']) ? $data['vendor'] : null,
        ':location'                => !empty($data['location']) ? $data['location'] : null,
        ':assigned_to'             => !empty($data['assigned_to']) ? $data['assigned_to'] : null,
        ':warranty_expiration_date' => !empty($data['warranty_expiration_date']) ? $data['warranty_expiration_date'] : null,
        ':notes'                   => !empty($data['notes']) ? $data['notes'] : null,
        ':is_rentable'             => !empty($data['is_rentable']) ? 1 : 0,
        ':status'                  => $data['status'] ?? 'Available',
        ':quantity'                => $quantity,
    ];

    if ($id) {
        $params[':id'] = (int)$id;
        $sql = "UPDATE inventory SET equipment_name=:equipment_name, serial_number=:serial_number,
                description=:description, acquisition_date=:acquisition_date, purchase_price=:purchase_price,
                vendor=:vendor, location=:location, assigned_to=:assigned_to,
                warranty_expiration_date=:warranty_expiration_date, notes=:notes,
                is_rentable=:is_rentable, status=:status, quantity=:quantity WHERE id=:id";
    } else {
        $sql = "INSERT INTO inventory (equipment_name, serial_number, description, acquisition_date,
                purchase_price, vendor, location, assigned_to, warranty_expiration_date, notes,
                is_rentable, status, quantity)
                VALUES (:equipment_name, :serial_number, :description, :acquisition_date,
                :purchase_price, :vendor, :location, :assigned_to, :warranty_expiration_date,
                :notes, :is_rentable, :status, :quantity)";
    }

    $pdo->prepare($sql)->execute($params);
    log_action($pdo, $user_id, 'INVENTORY_SAVE', "Saved inventory item: {$params[':equipment_name']} (qty: {$quantity})");

    return ['status' => 'success', 'message' => 'Inventory item saved.'];
}

/**
 * Delete an inventory item (only if not currently rented).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_inventory(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Inventory item ID is required.'];
    }

    $check = $pdo->prepare("SELECT id FROM equipment_rentals WHERE inventory_id = ? AND return_date IS NULL");
    $check->execute([$id]);
    if ($check->fetchColumn()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot delete item. It is currently rented out.'];
    }

    $stmt = $pdo->prepare("DELETE FROM inventory WHERE id = ?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() > 0) {
        log_action($pdo, $user_id, 'INVENTORY_DELETE', "Deleted inventory ID: {$id}");
        return ['status' => 'success', 'message' => 'Inventory item deleted successfully.'];
    }

    http_response_code(404);
    return ['status' => 'error', 'message' => 'Inventory item not found.'];
}

/**
 * Bulk update inventory items (status or location only).
 *
 * @return array{status: string, message: string}
 */
function handle_bulk_update_inventory(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $ids   = $data['ids'] ?? [];
    $field = $data['field'] ?? '';
    $value = $data['value'] ?? '';

    $result = bulk_update_by_ids($pdo, 'inventory', $ids, $field, $value, ['status', 'location']);
    if ($result['status'] === 'success') {
        log_action($pdo, $user_id, 'BULK_INVENTORY_UPDATE', "Updated {$field} for " . count($ids) . " items.");
    }
    return $result;
}

/**
 * Rent equipment to a homeowner.
 *
 * @return array{status: string, message: string}
 */
function handle_rent_equipment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $inventoryId = (int)($data['inventory_id'] ?? 0);
    $ownerId     = (int)($data['owner_id'] ?? 0);
    $rentQty     = max(1, (int)($data['quantity'] ?? 1));

    if (!$inventoryId || !$ownerId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Inventory item and owner are required.'];
    }

    $pdo->beginTransaction();
    try {
        // FIX (TOCTOU): lock the inventory row and recompute availability inside the
        // transaction so concurrent rent requests cannot both pass the check and oversell.
        $avail = $pdo->prepare(
            "SELECT i.quantity - COALESCE((SELECT SUM(er.quantity) FROM equipment_rentals er
              WHERE er.inventory_id = i.id AND er.return_date IS NULL), 0) AS available_qty
             FROM inventory i WHERE i.id = ? FOR UPDATE"
        );
        $avail->execute([$inventoryId]);
        $availableQty = (int)$avail->fetchColumn();

        if ($rentQty > $availableQty) {
            $pdo->rollBack();
            http_response_code(400);
            return ['status' => 'error', 'message' => "Only {$availableQty} available. Cannot rent {$rentQty}."];
        }

        $pdo->prepare("INSERT INTO equipment_rentals (inventory_id, owner_id, quantity, rent_date) VALUES (?, ?, ?, ?)")
            ->execute([$inventoryId, $ownerId, $rentQty, date('Y-m-d')]);

        if ($availableQty - $rentQty <= 0) {
            $pdo->prepare("UPDATE inventory SET status = 'Rented' WHERE id = ?")->execute([$inventoryId]);
        }
        $pdo->commit();

        log_action($pdo, $user_id, 'EQUIPMENT_RENT', "Rented {$rentQty}x inventory ID: {$inventoryId} to owner ID: {$ownerId}");

        // Email notification
        $item = $pdo->prepare("SELECT equipment_name FROM inventory WHERE id = ?");
        $item->execute([$inventoryId]);
        $itemName = $item->fetchColumn() ?: 'Equipment';
        $qtyLabel = $rentQty > 1 ? " ({$rentQty} pcs)" : '';
        $message  = "This is to confirm that you have rented the following item: <strong>{$itemName}{$qtyLabel}</strong> on "
                  . date('F j, Y') . '.<br><br>Thank you.';
        send_notification_email($pdo, 'Equipment Rental Confirmation', $message, ['owner_id' => $ownerId]);

        return ['status' => 'success', 'message' => "Equipment rented successfully ({$rentQty} pc" . ($rentQty > 1 ? 's' : '') . ').'];
    } catch (\Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to rent equipment.'];
    }
}

/**
 * Return rented equipment.
 *
 * @return array{status: string, message: string}
 */
function handle_return_equipment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $rentalId = (int)($data['rental_id'] ?? 0);
    if (!$rentalId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Rental ID is required.'];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT inventory_id, owner_id, quantity FROM equipment_rentals WHERE id = ?");
        $stmt->execute([$rentalId]);
        $rental = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$rental) {
            throw new \Exception('Rental record not found.');
        }

        $pdo->prepare("UPDATE equipment_rentals SET return_date = ? WHERE id = ?")
            ->execute([date('Y-m-d'), $rentalId]);

        // FIX: only reset status to the default when the item was flagged 'Rented' by the
        // rent handler AND no other active rentals remain. This preserves manual states such
        // as 'Under Repair'/'Decommissioned' and avoids marking a still-rented multi-qty item Available.
        $activeStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM equipment_rentals WHERE inventory_id = ? AND return_date IS NULL"
        );
        $activeStmt->execute([$rental['inventory_id']]);
        $remainingActive = (int)$activeStmt->fetchColumn();

        if ($remainingActive === 0) {
            $defaultStatus = get_lookup_default($pdo, 'inventory_status', 'Available');
            $pdo->prepare("UPDATE inventory SET status = ? WHERE id = ? AND status = 'Rented'")
                ->execute([$defaultStatus, $rental['inventory_id']]);
        }
        $pdo->commit();

        log_action($pdo, $user_id, 'EQUIPMENT_RETURN', "Returned rental ID: {$rentalId} ({$rental['quantity']} pcs)");

        // Email notification
        $item = $pdo->prepare("SELECT equipment_name FROM inventory WHERE id = ?");
        $item->execute([$rental['inventory_id']]);
        $itemName = $item->fetchColumn() ?: 'Equipment';
        $qtyLabel = (int)$rental['quantity'] > 1 ? " ({$rental['quantity']} pcs)" : '';
        $message  = "This is to confirm that you have returned the following item: <strong>{$itemName}{$qtyLabel}</strong> on "
                  . date('F j, Y') . '.<br><br>Thank you.';
        send_notification_email($pdo, 'Equipment Return Confirmation', $message, ['owner_id' => $rental['owner_id']]);

        return ['status' => 'success', 'message' => 'Equipment returned successfully.'];
    } catch (\Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to return equipment.'];
    }
}

/**
 * Get rental data: available items, owners list, active rentals, rental history.
 *
 * @return array{status: string, data: array}
 */
function handle_get_rental_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $available = $pdo->query(
        "SELECT i.id, i.equipment_name, i.serial_number, i.quantity,
                i.quantity - COALESCE((SELECT SUM(er.quantity) FROM equipment_rentals er
                WHERE er.inventory_id = i.id AND er.return_date IS NULL), 0) AS available_qty
         FROM inventory i
         WHERE i.is_rentable = 1 AND i.status != 'Decommissioned'
         ORDER BY i.equipment_name"
    )->fetchAll(PDO::FETCH_ASSOC);

    $owners = $pdo->query(
        "SELECT id, first_name, last_name FROM owners ORDER BY last_name, first_name"
    )->fetchAll(PDO::FETCH_ASSOC);

    $active = $pdo->query(
        "SELECT r.id AS rental_id, r.quantity AS rent_qty, i.equipment_name, i.serial_number,
                o.first_name, o.last_name, r.rent_date
         FROM equipment_rentals r
         JOIN inventory i ON r.inventory_id = i.id
         JOIN owners o ON r.owner_id = o.id
         WHERE r.return_date IS NULL
         ORDER BY r.rent_date ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $history = $pdo->query(
        "SELECT r.id AS rental_id, r.quantity AS rent_qty, i.equipment_name, i.serial_number,
                o.first_name, o.last_name, r.rent_date, r.return_date
         FROM equipment_rentals r
         JOIN inventory i ON r.inventory_id = i.id
         JOIN owners o ON r.owner_id = o.id
         WHERE r.return_date IS NOT NULL
         ORDER BY r.return_date DESC, r.rent_date DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    return [
        'status' => 'success',
        'data'   => [
            'available_items' => $available,
            'owners'          => $owners,
            'active_rentals'  => $active,
            'rental_history'  => $history,
        ],
    ];
}
