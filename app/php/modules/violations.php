<?php
declare(strict_types=1);

/**
 * Violations module.
 *
 * CRUD for property violations with photo uploads and bulk updates.
 */

/**
 * Get all violations with property/owner info.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_violations(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT v.*, p.block, p.lot, o.first_name, o.last_name
         FROM violations v
         JOIN properties p ON v.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         ORDER BY v.violation_date DESC"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert/update) a violation with optional photo upload.
 *
 * @return array{status: string, message: string}
 */
function handle_save_violation(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // Use $_POST for form-data submissions
    $postData = !empty($_POST) ? $_POST : $data;
    $id = $postData['id'] ?? null;
    $photoPath = null;

    // Handle photo upload
    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $upload = validate_and_upload_file('photo', allowed_image_mimes(), 'violations', 'violation_');
        if ($upload['status'] !== 'success') {
            http_response_code(400);
            return $upload;
        }
        $photoPath = $upload['path'];
    }

    $params = [
        ':property_id'    => (int)$postData['property_id'],
        ':violation_date'  => $postData['violation_date'],
        ':violation_type'  => $postData['violation_type'],
        ':status'          => $postData['status'],
        ':description'     => !empty($postData['description']) ? $postData['description'] : null,
    ];

    if ($id) {
        $sql = "UPDATE violations SET property_id=:property_id, violation_date=:violation_date,
                violation_type=:violation_type, status=:status, description=:description";
        if ($photoPath) {
            $sql .= ", photo_path=:photo_path";
            $params[':photo_path'] = $photoPath;
        }
        $sql .= " WHERE id=:id";
        $params[':id'] = (int)$id;
        $pdo->prepare($sql)->execute($params);
    } else {
        $params[':user_id']    = $user_id;
        $params[':photo_path'] = $photoPath;
        $sql = "INSERT INTO violations (property_id, user_id, violation_date, violation_type, status, description, photo_path)
                VALUES (:property_id, :user_id, :violation_date, :violation_type, :status, :description, :photo_path)";
        $pdo->prepare($sql)->execute($params);
        $newId = (int)$pdo->lastInsertId();
        log_property_event($pdo, (int)$postData['property_id'], 'VIOLATION_LOGGED',
            "Violation logged: {$postData['violation_type']}", $user_id, $newId);
    }

    log_action($pdo, $user_id, 'VIOLATION_SAVE', "Saved violation for property ID: {$postData['property_id']}");
    return ['status' => 'success', 'message' => 'Violation saved.'];
}

/**
 * Delete a violation and its photo file.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_violation(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT photo_path FROM violations WHERE id = ?");
    $stmt->execute([$id]);
    $photoPath = $stmt->fetchColumn();
    if ($photoPath) {
        delete_uploaded_file($photoPath);
    }

    $pdo->prepare("DELETE FROM violations WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'VIOLATION_DELETE', "Deleted violation ID: {$id}");
    return ['status' => 'success', 'message' => 'Violation deleted.'];
}

/**
 * Bulk update violations (status only).
 *
 * @return array{status: string, message: string}
 */
function handle_bulk_update_violations(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $ids   = $data['ids'] ?? [];
    $field = $data['field'] ?? '';
    $value = $data['value'] ?? '';

    $result = bulk_update_by_ids($pdo, 'violations', $ids, $field, $value, ['status']);
    if ($result['status'] === 'success') {
        log_action($pdo, $user_id, 'BULK_VIOLATION_UPDATE', "Updated {$field} for " . count($ids) . " violations.");
    }
    return $result;
}
