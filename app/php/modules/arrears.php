<?php
declare(strict_types=1);

/**
 * Arrears module.
 *
 * Manages monthly dues arrears: save, delete, mark paid/unpaid,
 * and bulk arrears generation for selected properties.
 */

/**
 * Get arrears for a specific property.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_arrears(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = (int)($_GET['property_id'] ?? 0);
    if ($propertyId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT * FROM arrears WHERE property_id = ? ORDER BY year DESC, month DESC"
    );
    $stmt->execute([$propertyId]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert or update) an arrear record.
 *
 * @return array{status: string, message: string}
 */
function handle_save_arrear(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id         = $data['id'] ?? null;
    $propertyId = $data['property_id'] ?? null;
    $amount     = str_replace(',', '', (string)($data['amount'] ?? '0'));

    if (empty($propertyId) || empty($data['month']) || empty($data['year'])
        || !is_numeric($amount) || (float)$amount <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'All fields are required and amount must be a positive number.'];
    }

    $params = [
        ':property_id' => (int)$propertyId,
        ':month'       => (int)$data['month'],
        ':year'        => (int)$data['year'],
        ':amount'      => $amount,
    ];

    if ($id) {
        $sql = "UPDATE arrears SET property_id = :property_id, month = :month, year = :year,
                amount = :amount, sync_status = 0, last_synced_at = NULL WHERE id = :id";
        $params[':id'] = (int)$id;
        $logMsg = "Updated arrear ID: {$id}";
    } else {
        $sql = "INSERT INTO arrears (property_id, month, year, amount) VALUES (:property_id, :month, :year, :amount)";
        $logMsg = "Added new arrear of {$amount} to property ID {$propertyId}";
    }

    $pdo->prepare($sql)->execute($params);
    log_action($pdo, $user_id, 'ARREAR_SAVE', $logMsg);
    gsheets_queue_sync($pdo, $user_id, 'arrears', $id ? (int)$id : null, $id ? 'update' : 'insert');

    return ['status' => 'success', 'message' => 'Arrear saved successfully.'];
}

/**
 * Delete an arrear record permanently.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_arrear(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Arrear ID required.'];
    }

    $pdo->prepare("DELETE FROM arrears WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'ARREAR_DELETE', "Deleted arrear ID: {$id}.");
    gsheets_queue_sync($pdo, $user_id, 'arrears', $id, 'delete');

    return ['status' => 'success', 'message' => 'Arrear has been permanently deleted.'];
}

/**
 * Mark an arrear as paid.
 *
 * @return array{status: string, message: string}
 */
function handle_mark_arrear_paid(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Arrear ID required.'];
    }

    $pdo->prepare("UPDATE arrears SET status = 'paid', sync_status = 0, last_synced_at = NULL WHERE id = ?")
        ->execute([$id]);
    log_action($pdo, $user_id, 'ARREAR_PAID', "Marked arrear ID: {$id} as paid.");
    gsheets_queue_sync($pdo, $user_id, 'arrears', $id, 'update');

    return ['status' => 'success', 'message' => 'Arrear has been marked as paid.'];
}

/**
 * Mark an arrear as unpaid.
 *
 * @return array{status: string, message: string}
 */
function handle_mark_arrear_unpaid(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Arrear ID required.'];
    }

    $pdo->prepare("UPDATE arrears SET status = 'unpaid', sync_status = 0, last_synced_at = NULL WHERE id = ?")
        ->execute([$id]);
    log_action($pdo, $user_id, 'ARREAR_UNPAID', "Marked arrear ID: {$id} as unpaid.");
    gsheets_queue_sync($pdo, $user_id, 'arrears', $id, 'update');

    return ['status' => 'success', 'message' => 'Arrear status has been changed to Unpaid.'];
}

/**
 * Generate arrears for specific properties for a given month/year.
 *
 * Supports flat_rate and per_sqm billing modes. Skips properties
 * that already have an arrear for the period, consolidated secondaries,
 * or properties without a buyers acceptance date.
 *
 * @return array{status: string, message: string}
 */
function handle_generate_arrears_for_properties(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $propIds  = $data['property_ids'] ?? [];
    if (!is_array($propIds)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'property_ids must be an array.'];
    }
    $propIds  = array_map('intval', $propIds);
    $propIds  = array_filter($propIds, fn(int $id) => $id > 0);
    $genMonth = (int)($data['month'] ?? 0);
    $genYear  = (int)($data['year']  ?? 0);

    if (empty($propIds) || $genMonth < 1 || $genMonth > 12 || $genYear < 2000) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid parameters.'];
    }

    try {
        $duesProduct = get_active_dues_product($pdo);
    } catch (\RuntimeException $e) {
        error_log('[arrears] Dues product unavailable: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Billing rate is not configured. Please contact the administrator.'];
    }
    $pricingType = $duesProduct['pricing_type'];
    $unitAmount  = $duesProduct['unit_amount'];
    $isFlat      = ($pricingType === 'fixed');

    $generated = 0;
    $skipped   = 0;
    $targetEnd = date('Y-m-t', mktime(0, 0, 0, $genMonth, 1, $genYear));

    $chkStmt  = $pdo->prepare("SELECT COUNT(*) FROM arrears WHERE property_id = ? AND month = ? AND year = ?");
    $propStmt = $pdo->prepare("SELECT lot_area, buyers_acceptance_date, consolidated_with_id FROM properties WHERE id = ?");
    $insStmt  = $pdo->prepare("INSERT INTO arrears (property_id, month, year, amount, status) VALUES (?, ?, ?, ?, 'unpaid')");

    foreach ($propIds as $pid) {
        $pid = (int)$pid;

        $chkStmt->execute([$pid, $genMonth, $genYear]);
        if ((int)$chkStmt->fetchColumn() > 0) {
            $skipped++;
            continue;
        }

        $propStmt->execute([$pid]);
        $prop = $propStmt->fetch(PDO::FETCH_ASSOC);
        if (!$prop) {
            $skipped++;
            continue;
        }

        // Skip consolidated secondary lots
        if (!empty($prop['consolidated_with_id']) && (int)$prop['consolidated_with_id'] > 0) {
            $skipped++;
            continue;
        }
        if (!$isFlat && (float)($prop['lot_area'] ?? 0) <= 0) {
            $skipped++;
            continue;
        }

        $bad = $prop['buyers_acceptance_date'] ?? '';
        if (empty($bad) || $bad === '0000-00-00' || $bad > $targetEnd) {
            $skipped++;
            continue;
        }

        $amount = calculate_dues_amount($pricingType, $unitAmount, (string)($prop['lot_area'] ?? '0'));
        $insStmt->execute([$pid, $genMonth, $genYear, $amount]);
        $generated++;
    }

    log_action(
        $pdo, $user_id, 'SELECTIVE_ARREARS_GENERATE',
        "Generated arrears for {$generated} properties for {$genMonth}/{$genYear}. Skipped: {$skipped}"
    );
    gsheets_queue_sync($pdo, $user_id, 'arrears', null, 'bulk');

    return [
        'status'  => 'success',
        'message' => "Generated arrears for {$generated} properties. Skipped {$skipped} (already exist or ineligible).",
    ];
}
