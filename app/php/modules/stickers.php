<?php
declare(strict_types=1);

/**
 * Stickers module.
 *
 * Car sticker CRUD for vehicle registration management.
 */

/**
 * Get all car stickers with property info.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_stickers(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT s.*, p.block, p.lot
         FROM car_stickers s
         JOIN properties p ON s.property_id = p.id
         ORDER BY s.id DESC"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert/update) a car sticker.
 *
 * @return array{status: string, message: string}
 */
function handle_save_sticker(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (empty($data['sticker_number']) || !is_numeric($data['sticker_number'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Sticker Number is required and must be numeric.'];
    }

    $id = $data['id'] ?? null;
    $params = [
        ':property_id'       => (int)$data['property_id'],
        ':sticker_number'    => $data['sticker_number'],
        ':plate_number'      => $data['plate_number'] ?? '',
        ':vehicle_make_model' => $data['vehicle_make_model'] ?? '',
        ':vehicle_color'     => $data['vehicle_color'] ?? null,
        ':year_issued'       => $data['year_issued'] ?? date('Y'),
    ];

    if ($id) {
        $params[':id'] = (int)$id;
        $sql = "UPDATE car_stickers SET property_id=:property_id, sticker_number=:sticker_number,
                plate_number=:plate_number, vehicle_make_model=:vehicle_make_model,
                vehicle_color=:vehicle_color, year_issued=:year_issued WHERE id=:id";
    } else {
        $sql = "INSERT INTO car_stickers (property_id, sticker_number, plate_number, vehicle_make_model, vehicle_color, year_issued)
                VALUES (:property_id, :sticker_number, :plate_number, :vehicle_make_model, :vehicle_color, :year_issued)";
    }

    $pdo->prepare($sql)->execute($params);
    log_action($pdo, $user_id, 'STICKER_SAVE', "Saved sticker #{$data['sticker_number']}");
    return ['status' => 'success', 'message' => 'Sticker saved.'];
}

/**
 * Delete a car sticker.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_sticker(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    $pdo->prepare("DELETE FROM car_stickers WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'STICKER_DELETE', "Deleted sticker ID: {$id}");
    return ['status' => 'success', 'message' => 'Sticker deleted.'];
}
