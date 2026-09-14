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

    // ─── Behavior: mod_violations_require_photo enforces photo on new violations ───
    if (!$id && get_setting($pdo, 'mod_violations_require_photo') === '1' && !$photoPath) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Photo evidence is required for new violations.'];
    }

    $params = [
        ':property_id'    => (int)$postData['property_id'],
        ':violation_date'  => $postData['violation_date'],
        ':violation_type'  => $postData['violation_type'],
        ':status'          => $postData['status'],
        ':description'     => !empty($postData['description']) ? $postData['description'] : null,
    ];

    // ─── M4: Optional fine amount (auto-posts to fines + arrears below) ──
    $fineAmountRaw = $postData['fine_amount'] ?? '';
    $fineAmount    = is_numeric($fineAmountRaw) ? bcadd((string)$fineAmountRaw, '0', 2) : '0.00';
    $isFinedStatus = in_array(strtolower((string)$params[':status']), ['fined', 'fine', 'fines'], true);
    $defaultFine   = (string)(get_setting($pdo, 'mod_violations_default_fine_amount') ?: '0');
    if ($isFinedStatus && bccomp($fineAmount, '0.01', 2) < 0 && bccomp($defaultFine, '0.01', 2) >= 0) {
        $fineAmount = bcadd($defaultFine, '0', 2);
    }

    $pdo->beginTransaction();
    try {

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
        $violationId = (int)$id;
    } else {
        $params[':user_id']    = $user_id;
        $params[':photo_path'] = $photoPath;
        $sql = "INSERT INTO violations (property_id, user_id, violation_date, violation_type, status, description, photo_path)
                VALUES (:property_id, :user_id, :violation_date, :violation_type, :status, :description, :photo_path)";
        $pdo->prepare($sql)->execute($params);
        $newId = (int)$pdo->lastInsertId();
        $violationId = $newId;
        log_property_event($pdo, (int)$postData['property_id'], 'VIOLATION_LOGGED',
            "Violation logged: {$postData['violation_type']}", $user_id, $newId);
    }

    // ─── M4: When status='Fined', auto-create fine + arrears row ─────────
    if ($isFinedStatus && bccomp($fineAmount, '0.01', 2) >= 0) {
        // Avoid duplicates — only insert a fine for this violation if none exists yet.
        $dupChk = $pdo->prepare("SELECT id FROM fines WHERE violation_id = ? LIMIT 1");
        $dupChk->execute([$violationId]);
        $existingFineId = (int)($dupChk->fetchColumn() ?: 0);
        if ($existingFineId === 0) {
            $issuedDate = $postData['violation_date'] ?? date('Y-m-d');
            $dueDate    = date('Y-m-d', strtotime($issuedDate . ' +30 days'));
            $pdo->prepare(
                "INSERT INTO fines (violation_id, property_id, fine_type, description, amount,
                                    status, issued_date, due_date, created_by)
                 VALUES (?, ?, 'violation', ?, ?, 'pending', ?, ?, ?)"
            )->execute([
                $violationId,
                (int)$postData['property_id'],
                substr('Fine for: ' . ($postData['violation_type'] ?? 'violation'), 0, 255),
                $fineAmount,
                $issuedDate,
                $dueDate,
                $user_id,
            ]);
            $fineId = (int)$pdo->lastInsertId();

            // Auto-post to arrears (FIFO ledger applies, like penalty rows)
            $hasFineCol = (bool)$pdo->query(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'arrears'
                    AND COLUMN_NAME = 'source_fine_id' LIMIT 1"
            )->fetchColumn();
            $month = (int)date('n', strtotime($issuedDate));
            $year  = (int)date('Y', strtotime($issuedDate));
            $note  = "Auto-posted from violation #{$violationId} (fine #{$fineId})";
            if ($hasFineCol) {
                $pdo->prepare(
                    "INSERT INTO arrears (type, property_id, month, year, amount, status, source_fine_id, notes)
                     VALUES ('fine', ?, ?, ?, ?, 'unpaid', ?, ?)"
                )->execute([
                    (int)$postData['property_id'], $month, $year, $fineAmount, $fineId, $note,
                ]);
            } else {
                $pdo->prepare(
                    "INSERT INTO arrears (type, property_id, month, year, amount, status, notes)
                     VALUES ('fine', ?, ?, ?, ?, 'unpaid', ?)"
                )->execute([
                    (int)$postData['property_id'], $month, $year, $fineAmount, $note,
                ]);
            }
            // Wave 5 Phase 1: dual-write invoice (participates in outer transaction)
            $fineArrearId = (int)$pdo->lastInsertId();
            if ($fineArrearId > 0) {
                if (!function_exists('ensure_invoice_for_arrear')) {
                    require_once __DIR__ . '/invoices.php';
                }
                ensure_invoice_for_arrear($pdo, [
                    'id'          => $fineArrearId,
                    'property_id' => (int)$postData['property_id'],
                    'month'       => $month,
                    'year'        => $year,
                    'amount'      => $fineAmount,
                    'type'        => 'fine',
                    'status'      => 'unpaid',
                    'notes'       => $note,
                ], $user_id);
            }
            log_property_event($pdo, (int)$postData['property_id'], 'FINE_POSTED',
                "Fine of ₱{$fineAmount} posted from violation #{$violationId}", $user_id, $fineId);
        }
    }

    $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('save_violation error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save violation. Please try again.'];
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
