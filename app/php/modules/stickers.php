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
    if (empty(trim($data['sticker_number'] ?? ''))) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Sticker Number is required.'];
    }

    if (!ctype_digit(trim((string)($data['sticker_number'] ?? '')))) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Sticker Number must be numeric.'];
    }

    $id          = $data['id'] ?? null;
    $property_id = (int)$data['property_id'];

    // ── Uniqueness guard: sticker_number must be globally unique ──────────
    // car_stickers has no UNIQUE index on sticker_number, so enforce it at
    // the application level to prevent two vehicles sharing a number (which
    // would let a second car pass as the first at the guard gate).
    $dupSql    = "SELECT COUNT(*) FROM car_stickers WHERE sticker_number = ?";
    $dupParams = [$data['sticker_number']];
    if ($id) {
        $dupSql      .= " AND id != ?";
        $dupParams[]  = (int)$id;
    }
    $ds = $pdo->prepare($dupSql);
    $ds->execute($dupParams);
    if ((int)$ds->fetchColumn() > 0) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => "Sticker Number {$data['sticker_number']} is already assigned to another vehicle.",
        ];
    }

    // ── Module setting: max stickers per property ─────────────────────────
    // mod_stickers_max_per_property (default 3, 0 = unlimited)
    $maxPerProp = (int)(get_setting($pdo, 'mod_stickers_max_per_property') ?: '3');
    if ($maxPerProp > 0) {
        $countSql    = "SELECT COUNT(*) FROM car_stickers WHERE property_id = ?";
        $countParams = [$property_id];
        if ($id) {
            $countSql      .= " AND id != ?";
            $countParams[]  = (int)$id;
        }
        $cs = $pdo->prepare($countSql);
        $cs->execute($countParams);
        $existing = (int)$cs->fetchColumn();
        if ($existing >= $maxPerProp) {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => "This property already has {$existing} sticker(s); the per-property limit is {$maxPerProp}. Adjust the limit in Settings → Modules → Car Stickers.",
            ];
        }
    }

    // ── Module setting: sticker validity window (years) ───────────────────
    // mod_stickers_validity_months — server rejects year_issued older than
    // this window so admins cannot accidentally back-date a sticker beyond
    // its expiry policy. 0 keeps the legacy unbounded behavior.
    $validMonths = (int)(get_setting($pdo, 'mod_stickers_validity_months') ?: '12');
    $yearIssued  = (int)($data['year_issued'] ?? date('Y'));
    if ($validMonths > 0 && $yearIssued > 0) {
        $earliestAllowedYear = (int)date('Y') - (int)ceil($validMonths / 12);
        if ($yearIssued < $earliestAllowedYear) {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => "Year Issued ({$yearIssued}) is older than the configured sticker validity window ({$validMonths} months).",
            ];
        }
    }

    $params = [
        ':property_id'       => $property_id,
        ':sticker_number'    => $data['sticker_number'],
        ':plate_number'      => $data['plate_number'] ?? '',
        ':vehicle_make_model' => $data['vehicle_make_model'] ?? '',
        ':vehicle_color'     => $data['vehicle_color'] ?? null,
        ':year_issued'       => $yearIssued,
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
