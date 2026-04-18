<?php
declare(strict_types=1);

/**
 * Properties module.
 *
 * Handles property listing (with filters), single-property detail,
 * property save/update, bulk updates, and vehicle lookup.
 */

/**
 * Return property limit info from tenant settings.
 */
function _get_property_limit(PDO $pdo): array
{
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'max_properties' LIMIT 1");
    $stmt->execute();
    $max = (int) ($stmt->fetchColumn() ?: 0);
    $count = (int) $pdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
    return [
        'max'       => $max,        // 0 = unlimited
        'current'   => $count,
        'remaining' => $max > 0 ? max(0, $max - $count) : -1,
    ];
}

/**
 * Get filtered property listing with standing calculations.
 *
 * Filters: standing, status, pasalo, moved_in, membership, developer, advance, balance
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_properties(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $standingFilter    = $_GET['standing']   ?? 'all';
    $statusFilter      = $_GET['status']     ?? 'all';
    $pasaloFilter      = $_GET['pasalo']     ?? 'all';
    $movedInFilter     = $_GET['moved_in']   ?? 'all';
    $membershipFilter  = $_GET['membership'] ?? 'all';
    $developerFilter   = $_GET['developer']  ?? 'all';
    $advanceFilter     = $_GET['advance']    ?? 'all';
    $balanceFilter     = $_GET['balance']    ?? 'all';

    $sql = "
        SELECT
            p.*,
            o.first_name,
            o.last_name,
            COALESCE(charges.total_charges, 0)       AS total_charges,
            COALESCE(pmts.total_dues_payments, 0)    AS total_dues_payments,
            COALESCE(unpaid.unpaid_arrear_months, 0)  AS unpaid_arrear_months,
            sec.lot AS consolidated_secondary_lot
        FROM properties p
        LEFT JOIN owners o ON p.owner_id = o.id
        LEFT JOIN (
            SELECT property_id, SUM(amount) AS total_charges
            FROM arrears WHERE status != 'voided' GROUP BY property_id
        ) charges ON p.id = charges.property_id
        LEFT JOIN (
            SELECT property_id, SUM(amount) AS total_dues_payments
            FROM payments WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues')
            GROUP BY property_id
        ) pmts ON p.id = pmts.property_id
        LEFT JOIN (
            SELECT property_id, COUNT(*) AS unpaid_arrear_months
            FROM arrears WHERE status = 'unpaid' GROUP BY property_id
        ) unpaid ON p.id = unpaid.property_id
        LEFT JOIN properties sec ON sec.consolidated_with_id = p.id
    ";

    $where  = ["(p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL"];
    $params = [];

    if ($statusFilter !== 'all') {
        $where[]            = 'p.status = :status';
        $params[':status']  = $statusFilter;
    }
    if ($pasaloFilter !== 'all') {
        $where[]              = 'p.is_pasalo = :is_pasalo';
        $params[':is_pasalo'] = ($pasaloFilter === 'yes') ? 1 : 0;
    }
    if ($movedInFilter === 'yes') {
        $where[] = "p.move_in_date IS NOT NULL AND p.move_in_date != '0000-00-00'";
    } elseif ($movedInFilter === 'no') {
        $where[] = "(p.move_in_date IS NULL OR p.move_in_date = '0000-00-00')";
    }
    if ($membershipFilter === 'paid') {
        $where[] = 'p.membership_fee_paid = 1';
    } elseif ($membershipFilter === 'unpaid') {
        $where[] = '(p.membership_fee_paid = 0 OR p.membership_fee_paid IS NULL)';
    }
    if ($developerFilter === 'yes') {
        $where[] = 'p.acquired_by_developer = 1';
    } elseif ($developerFilter === 'no') {
        $where[] = '(p.acquired_by_developer = 0 OR p.acquired_by_developer IS NULL)';
    }

    $sql .= ' WHERE ' . implode(' AND ', $where) . ' ORDER BY p.block, p.lot';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rawProps = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Pre-load active payment terms
    $termsStmt = $pdo->query(
        "SELECT property_id, term_type, custom_months, start_date, end_date,
                amount_per_period, status
         FROM payment_terms WHERE status = 'active'"
    );
    $termsMap = [];
    foreach ($termsStmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $termsMap[(int)$t['property_id']] = $t;
    }
    $ptGoodStanding = (get_setting($pdo, 'payment_terms_good_standing') === '1');

    $standingMap = [];
    foreach (calculate_standing_as_of($pdo, date('Y-m-d')) as $standing) {
        $standingMap[(int)$standing['property_id']] = $standing;
    }

    $result = [];
    foreach ($rawProps as $prop) {
        $currentBalance = (float)$prop['total_charges'] - (float)$prop['total_dues_payments'];
        $standing = $standingMap[(int)$prop['id']] ?? null;
        $prop['total_arrears']   = isset($standing['total_arrears'])
            ? (float)$standing['total_arrears']
            : ($currentBalance > 0 ? $currentBalance : 0);
        $prop['advance_payment'] = $currentBalance < 0 ? abs($currentBalance) : 0;
        $unpaidMonths = isset($standing['unpaid_months'])
            ? (int)$standing['unpaid_months']
            : (int)$prop['unpaid_arrear_months'];

        $standingKey  = $standing['standing'] ?? null;
        $isNa         = $standingKey === 'na';
        $isDelinquent = $standingKey === 'delinquent';

        $hasActiveTerms          = isset($termsMap[(int)$prop['id']]);
        $prop['has_payment_terms'] = $hasActiveTerms ? 1 : 0;
        $prop['payment_term_type'] = $hasActiveTerms ? $termsMap[(int)$prop['id']]['term_type'] : null;
        $isOnTerms = $standingKey === 'on_terms' || ($hasActiveTerms && $isDelinquent);
        $isGoodStanding = $standingKey === 'good_standing' || ($isOnTerms && $ptGoodStanding);

        // Apply standing filter
        if (
            ($standingFilter === 'billable'   && $isNa) ||
            ($standingFilter === 'na'         && !$isNa) ||
            ($standingFilter === 'delinquent' && !$isDelinquent) ||
            ($standingFilter === 'good'       && !$isGoodStanding && !($isOnTerms && $ptGoodStanding)) ||
            ($standingFilter === 'on_terms'   && !$isOnTerms)
        ) {
            continue;
        }

        // Apply advance payment filter
        if ($advanceFilter === 'yes' && $prop['advance_payment'] <= 0) {
            continue;
        }
        if ($advanceFilter === 'no' && $prop['advance_payment'] > 0) {
            continue;
        }

        // Apply outstanding balance filter
        if ($balanceFilter === 'with_balance' && $prop['total_arrears'] <= 0) {
            continue;
        }
        if ($balanceFilter === 'no_balance' && $prop['total_arrears'] > 0) {
            continue;
        }

        // Standing label
        if ($isNa) {
            $prop['standing'] = 'N/A';
        } elseif ($isOnTerms) {
            $termLabels = [
                'quarterly'   => 'Quarterly',
                'semi_annual' => 'Semi-Annual',
                'annual'      => 'Annual',
                'custom'      => 'Custom',
            ];
            $termLabel = $termLabels[$prop['payment_term_type']] ?? 'Custom';
            $prop['standing'] = "On Terms ({$termLabel})";
        } elseif ($isDelinquent) {
            $prop['standing'] = "Delinquent ({$unpaidMonths})";
        } else {
            $prop['standing'] = 'Good Standing';
        }

        $result[] = $prop;
    }

    return ['status' => 'success', 'data' => $result, 'property_limit' => _get_property_limit($pdo)];
}

/**
 * Get full property details (property + payments + arrears ledger).
 *
 * @return array{status: string, data?: array, message?: string}
 */
function handle_get_property(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propId = (int)($_GET['id'] ?? 0);
    if ($propId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }

    $details = get_full_property_details($pdo, $propId);
    if (!$details) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found.'];
    }

    return ['status' => 'success', 'data' => $details];
}

/**
 * Save (update) property data.
 *
 * Admin/superadmin may update base fields; only superadmin may update
 * structural fields (block, lot, lot_area, model, membership, etc.).
 *
 * @return array{status: string, message: string}
 */
function handle_save_property(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No property ID was specified for the update.'];
    }

    $pdo->beginTransaction();
    try {
        // Fetch old state for change detection
        $stmt = $pdo->prepare("SELECT owner_id, status, is_pasalo, acquired_by_developer FROM properties WHERE id = ?");
        $stmt->execute([$id]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            $pdo->rollBack();
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Property not found.'];
        }

        $newOwnerId   = !empty($data['owner_id']) ? (int)$data['owner_id'] : null;
        $newStatus    = $data['status'] ?? $old['status'];
        $newIsPasalo  = ($data['is_pasalo'] === true || $data['is_pasalo'] === 'true') ? 1 : 0;
        $newAssumed   = !empty($data['assumed_by_name'])
            ? mb_strtoupper(trim($data['assumed_by_name']), 'UTF-8')
            : null;
        $newDevAcq    = ($data['acquired_by_developer'] === true
            || $data['acquired_by_developer'] === 'true'
            || $data['acquired_by_developer'] === '1') ? 1 : 0;

        // Base columns (admin + superadmin)
        $params = [
            ':owner_id'              => $newOwnerId,
            ':move_in_date'          => $data['move_in_date'] ?: null,
            ':buyers_acceptance_date' => $data['buyers_acceptance_date'] ?: null,
            ':status'                => $newStatus,
            ':is_pasalo'             => $newIsPasalo,
            ':assumed_by_name'       => $newAssumed,
            ':acquired_by_developer' => $newDevAcq,
            ':id'                    => $id,
        ];

        $sql = "UPDATE properties SET
            owner_id = :owner_id,
            move_in_date = :move_in_date,
            buyers_acceptance_date = :buyers_acceptance_date,
            status = :status,
            is_pasalo = :is_pasalo,
            assumed_by_name = :assumed_by_name,
            acquired_by_developer = :acquired_by_developer,
            sync_status = 0,
            last_synced_at = NULL";

        // Superadmin-only structural fields
        if ($role === 'superadmin') {
            if (isset($data['block']) && $data['block'] !== '') {
                $params[':block'] = (int)$data['block'];
                $sql .= ', block = :block';
            }
            if (isset($data['lot']) && $data['lot'] !== '') {
                $params[':lot'] = (int)$data['lot'];
                $sql .= ', lot = :lot';
            }
            if (isset($data['lot_area']) && $data['lot_area'] !== '') {
                $params[':lot_area'] = (float)$data['lot_area'];
                $sql .= ', lot_area = :lot_area';
            }
            if (isset($data['model'])) {
                $params[':model'] = trim($data['model']);
                $sql .= ', model = :model';
            }
            if (isset($data['sms_notifications'])) {
                $params[':sms_notifications'] = ($data['sms_notifications'] === true
                    || $data['sms_notifications'] === 'true'
                    || $data['sms_notifications'] === '1') ? 1 : 0;
                $sql .= ', sms_notifications = :sms_notifications';
            }
            if (isset($data['membership_fee_paid'])) {
                $params[':membership_fee_paid'] = ($data['membership_fee_paid'] === true
                    || $data['membership_fee_paid'] === 'true'
                    || $data['membership_fee_paid'] === '1') ? 1 : 0;
                $sql .= ', membership_fee_paid = :membership_fee_paid';
            }
            if (isset($data['membership_fee_paid_date'])) {
                $params[':membership_fee_paid_date'] = $data['membership_fee_paid_date'] ?: null;
                $sql .= ', membership_fee_paid_date = :membership_fee_paid_date';
            }
            if (isset($data['membership_fee_or_number'])) {
                $params[':membership_fee_or_number'] = $data['membership_fee_or_number'] ?: null;
                $sql .= ', membership_fee_or_number = :membership_fee_or_number';
            }
        }

        $sql .= ' WHERE id = :id';
        $pdo->prepare($sql)->execute($params);

        // Change-event logging
        if ($old['status'] !== $newStatus) {
            log_property_event(
                $pdo, $id, 'STATUS_CHANGE',
                "Status changed from '{$old['status']}' to '{$newStatus}'",
                $user_id
            );
        }
        if ((int)$old['owner_id'] !== $newOwnerId && $newOwnerId !== null) {
            $ownerStmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM owners WHERE id = ?");
            $ownerStmt->execute([$newOwnerId]);
            $ownerName = $ownerStmt->fetchColumn() ?: 'Unknown';
            log_property_event($pdo, $id, 'OWNER_CHANGE', "Ownership assigned to {$ownerName}", $user_id, $newOwnerId);
        }
        if ((int)$old['is_pasalo'] !== $newIsPasalo) {
            $pasaloText = $newIsPasalo ? "Yes (Assumed by: {$newAssumed})" : 'No';
            log_property_event($pdo, $id, 'PASALO_STATUS_CHANGE', "Pasalo status changed to: {$pasaloText}", $user_id);
        }
        if (((int)($old['acquired_by_developer'] ?? 0)) !== $newDevAcq) {
            $devText = $newDevAcq ? 'Yes' : 'No';
            log_property_event($pdo, $id, 'DEVELOPER_ACQUIRED_CHANGE', "Acquired by Developer changed to: {$devText}", $user_id);
        }

        $pdo->commit();
        log_action($pdo, $user_id, 'PROPERTY_UPDATE', "Updated property ID: {$id}");
        gsheets_queue_sync($pdo, $user_id, 'properties', $id, 'update');

        return ['status' => 'success', 'message' => 'Property updated successfully.'];
    } catch (\Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()];
    }
}

/**
 * Bulk-update a whitelisted field on multiple properties.
 *
 * @return array{status: string, message: string}
 */
function handle_bulk_update_properties(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $ids   = $data['ids']   ?? [];
    $field = $data['field'] ?? '';
    $value = $data['value'] ?? '';

    $allowedFields = ['status'];
    if (empty($ids) || $field === '' || !in_array($field, $allowedFields, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid data for bulk update.'];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $sql = "UPDATE properties SET {$field} = ?, sync_status = 0, last_synced_at = NULL
            WHERE id IN ({$placeholders})";
    $params = array_merge([$value], array_map('intval', $ids));

    $pdo->prepare($sql)->execute($params);

    log_action($pdo, $user_id, 'BULK_PROPERTY_UPDATE', 'Updated status for ' . count($ids) . ' properties.');
    gsheets_queue_sync($pdo, $user_id, 'properties', null, 'bulk');

    return ['status' => 'success', 'message' => count($ids) . ' properties have been updated.'];
}

/**
 * Get vehicles (car stickers) for a specific property.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_property_vehicles(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = (int)($_GET['property_id'] ?? 0);
    if ($propertyId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT cs.* FROM car_stickers cs WHERE cs.property_id = ? ORDER BY cs.sticker_number"
    );
    $stmt->execute([$propertyId]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Add a new property with optional owner and auto-arrears generation.
 *
 * @param array{block: int, lot: int, lot_area: float, model?: string, owner_id?: int,
 *              status?: string, buyers_acceptance_date?: string, move_in_date?: string,
 *              is_pasalo?: bool, assumed_by_name?: string, acquired_by_developer?: bool} $data
 * @return array{status: string, message: string, property_id?: int, arrears_generated?: int, arrears_total?: string}
 */
function handle_add_property(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $block    = (int)($data['block'] ?? 0);
    $lot      = (int)($data['lot'] ?? 0);
    $lot_area = (float)($data['lot_area'] ?? 0);
    $model    = trim($data['model'] ?? '');

    if ($block <= 0 || $lot <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Block and Lot are required and must be positive numbers.'];
    }

    // Check billing mode — if per_sqm, lot_area is required
    $dues_product = get_active_dues_product($pdo);
    if ($dues_product['pricing_type'] === 'per_sqm' && $lot_area <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Lot Area is required when billing mode is Per Square Meter.'];
    }


    $owner_id    = !empty($data['owner_id']) ? (int)$data['owner_id'] : null;
    $status      = trim($data['status'] ?? 'Active');

    // Validate status against lookup values
    $status_stmt = $pdo->prepare("SELECT COUNT(*) FROM lookup_values WHERE category = 'property_status' AND lookup_key = ?");
    $status_stmt->execute([$status]);
    if ((int)$status_stmt->fetchColumn() === 0) {
        // Fallback: allow 'Active' as default even if lookup not seeded
        if ($status !== 'Active') {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid property status.'];
        }
    }

    // Validate owner exists if specified
    if ($owner_id !== null) {
        $owner_chk = $pdo->prepare("SELECT COUNT(*) FROM owners WHERE id = ?");
        $owner_chk->execute([$owner_id]);
        if ((int)$owner_chk->fetchColumn() === 0) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid owner selected.'];
        }
    }

    $bad         = !empty($data['buyers_acceptance_date']) ? trim($data['buyers_acceptance_date']) : null;
    $move_in     = !empty($data['move_in_date']) ? trim($data['move_in_date']) : null;
    $is_pasalo   = ($data['is_pasalo'] ?? false) === true
                 || ($data['is_pasalo'] ?? '') === 'true'
                 || ($data['is_pasalo'] ?? '') === '1' ? 1 : 0;
    $assumed_by  = $is_pasalo && !empty($data['assumed_by_name'])
                 ? mb_strtoupper(trim($data['assumed_by_name']), 'UTF-8')
                 : null;
    $dev_acq     = ($data['acquired_by_developer'] ?? false) === true
                 || ($data['acquired_by_developer'] ?? '') === 'true'
                 || ($data['acquired_by_developer'] ?? '') === '1' ? 1 : 0;

    // Validate model length
    if (mb_strlen($model, 'UTF-8') > 100) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Model name too long (max 100 characters).'];
    }

    // Validate dates if provided (strict: must be real calendar date)
    if ($bad !== null) {
        $bad_dt = \DateTime::createFromFormat('Y-m-d', $bad);
        if (!$bad_dt || $bad_dt->format('Y-m-d') !== $bad) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid acceptance date.'];
        }
    }
    if ($move_in !== null) {
        $mi_dt = \DateTime::createFromFormat('Y-m-d', $move_in);
        if (!$mi_dt || $mi_dt->format('Y-m-d') !== $move_in) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid move-in date.'];
        }
    }

    $pdo->beginTransaction();
    try {
        // Duplicate check inside transaction to prevent TOCTOU
        $dup = $pdo->prepare("SELECT id FROM properties WHERE block = ? AND lot = ? LIMIT 1 FOR UPDATE");
        $dup->execute([$block, $lot]);
        if ($dup->fetchColumn()) {
            $pdo->rollBack();
            http_response_code(409);
            return ['status' => 'error', 'message' => "Block {$block} Lot {$lot} already exists."];
        }

        // Property limit check inside transaction
        $limit = _get_property_limit($pdo);
        if ($limit['max'] > 0 && $limit['remaining'] <= 0) {
            $pdo->rollBack();
            http_response_code(409);
            return ['status' => 'error', 'message' => "Property limit reached ({$limit['max']}). Upgrade your plan to add more."];
        }

        $stmt = $pdo->prepare(
            "INSERT INTO properties (block, lot, lot_area, model, owner_id, status,
                buyers_acceptance_date, move_in_date, is_pasalo, assumed_by_name,
                acquired_by_developer, sync_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)"
        );
        $stmt->execute([
            $block, $lot, $lot_area, $model ?: null, $owner_id, $status,
            $bad, $move_in, $is_pasalo, $assumed_by, $dev_acq,
        ]);
        $property_id = (int)$pdo->lastInsertId();

        log_property_event($pdo, $property_id, 'PROPERTY_CREATED', "Property Block {$block} Lot {$lot} created", $user_id);
        log_action($pdo, $user_id, 'PROPERTY_CREATE', "Created property Block {$block} Lot {$lot} (ID: {$property_id})");

        // Auto-generate arrears if acceptance date is set
        $arrears_generated = 0;
        $arrears_total     = '0.00';
        if ($bad !== null) {
            $arrears = generate_arrears_for_single_property($pdo, $property_id);
            $arrears_generated = $arrears['generated'];
            $arrears_total     = $arrears['total_amount'];
        }

        $pdo->commit();
        gsheets_queue_sync($pdo, $user_id, 'properties', $property_id, 'insert');

        $msg = "Property Block {$block} Lot {$lot} created successfully.";
        if ($arrears_generated > 0) {
            $msg .= " {$arrears_generated} month(s) of arrears generated (₱" . number_format((float)$arrears_total, 2) . ").";
        }

        return [
            'status'           => 'success',
            'message'          => $msg,
            'property_id'      => $property_id,
            'arrears_generated' => $arrears_generated,
            'arrears_total'    => $arrears_total,
        ];
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log('handle_add_property error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to create property. Please try again.'];
    }
}

/**
 * Preview arrears that would be generated for a new property (read-only, no INSERT).
 *
 * @param array{lot_area: float, buyers_acceptance_date: string} $data
 * @return array{status: string, data: array{month_count: int, total_amount: string, monthly_amount: string, first_month_amount: string|null}}
 */
function handle_preview_property_arrears(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $lot_area = (float)($data['lot_area'] ?? 0);
    $bad      = trim($data['buyers_acceptance_date'] ?? '');

    if (empty($bad) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bad)) {
        return ['status' => 'success', 'data' => ['month_count' => 0, 'total_amount' => '0.00', 'monthly_amount' => '0.00', 'first_month_amount' => null]];
    }

    $preview = preview_arrears_for_property($pdo, $lot_area, $bad);

    return ['status' => 'success', 'data' => $preview];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_property_history(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = (int)($data['property_id'] ?? $data['id'] ?? $_GET['property_id'] ?? $_GET['id'] ?? 0);
    if (!$property_id) {
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }
    $s = $pdo->prepare("SELECT pe.*, u.username FROM property_events pe LEFT JOIN users u ON pe.user_id = u.id WHERE pe.property_id = ? ORDER BY event_date DESC");
    $s->execute([$property_id]);
    return ['status' => 'success', 'data' => $s->fetchAll(PDO::FETCH_ASSOC)];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_payment_behavior(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = isset($data['property_id']) ? (int)$data['property_id'] : null;

    $sql_a = "SELECT a.property_id, a.year, a.month, a.status FROM arrears a JOIN properties p ON a.property_id=p.id WHERE a.status != 'voided' AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL";
    $sql_p = "SELECT property_id, payment_date FROM payments WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues')";
    if ($property_id) { $sql_a .= " AND a.property_id=?"; $sql_p .= " AND property_id=?"; }
    $sql_a .= " ORDER BY a.property_id, a.year, a.month";

    $sa = $pdo->prepare($sql_a); $sa->execute($property_id ? [$property_id] : []);
    $sp = $pdo->prepare($sql_p); $sp->execute($property_id ? [$property_id] : []);

    $arrears_by_prop = [];
    foreach ($sa->fetchAll(PDO::FETCH_ASSOC) as $row) { $arrears_by_prop[$row['property_id']][] = $row; }
    $payments_by_prop = [];
    foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $row) { $payments_by_prop[$row['property_id']][] = $row['payment_date']; }

    $result = [];
    foreach ($arrears_by_prop as $pid => $arr_rows) {
        $totalBilled = count($arr_rows);
        if ($totalBilled < 1) { continue; }
        $paidDates = $payments_by_prop[$pid] ?? [];
        $paidCount = 0; $unpaidCount = 0; $paidOnTime = 0;
        foreach ($arr_rows as $ar) {
            if ($ar['status'] === 'paid') { $paidCount++; } else { $unpaidCount++; }
        }
        // Calculate on-time: paid before 17th of billed month
        foreach ($paidDates as $pd) {
            if (date('j', strtotime($pd)) <= 17) { $paidOnTime++; }
        }
        $onTimeRate = $totalBilled > 0 ? round(($paidOnTime / $totalBilled) * 100, 1) : 0;

        // Streak and episodes
        $statuses = array_column($arr_rows, 'status');
        $currentStreak = 0; $longestUnpaidStreak = 0; $runStreak = 0; $delinqEpisodes = 0;
        $inEpisode = false; $episodeLen = 0;
        foreach (array_reverse($statuses) as $i => $st) {
            if ($i === 0 && $st === 'unpaid') { $currentStreak++; } elseif ($currentStreak > 0 && $st === 'unpaid') { $currentStreak++; } else { if ($i > 0 && $currentStreak > 0) break; }
        }
        foreach ($statuses as $st) {
            if ($st === 'unpaid') { $runStreak++; $episodeLen++; if ($runStreak > $longestUnpaidStreak) $longestUnpaidStreak = $runStreak; }
            else { if ($episodeLen >= 4) { $delinqEpisodes++; $inEpisode = false; } $episodeLen = 0; $runStreak = 0; }
        }
        if ($episodeLen >= 4) $delinqEpisodes++;

        if ($totalBilled < 3) $behavior = 'New';
        elseif ($delinqEpisodes >= 3) $behavior = 'Chronic';
        elseif ($delinqEpisodes >= 2) $behavior = 'Habitual';
        elseif ($delinqEpisodes >= 1 || $longestUnpaidStreak >= 3) $behavior = 'At Risk';
        elseif ($onTimeRate >= 90) $behavior = 'Excellent';
        else $behavior = 'Good';

        $result[$pid] = ['delinqEpisodes' => $delinqEpisodes, 'behavior' => $behavior, 'totalBilled' => $totalBilled, 'paidCount' => $paidCount, 'unpaidCount' => $unpaidCount, 'currentStreak' => $currentStreak, 'longestUnpaidStreak' => $longestUnpaidStreak, 'onTimeRate' => $onTimeRate, 'paidOnTime' => $paidOnTime];
    }

    if ($property_id) {
        return ['status' => 'success', 'data' => $result[$property_id] ?? null];
    }
    return ['status' => 'success', 'data' => $result];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_payment_terms(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = isset($data['property_id']) ? (int)$data['property_id'] : null;
    if ($property_id) {
        $s = $pdo->prepare("SELECT * FROM payment_terms WHERE property_id=? ORDER BY start_date DESC");
        $s->execute([$property_id]);
    } else {
        $s = $pdo->query("SELECT pt.*, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) as owner_name FROM payment_terms pt JOIN properties p ON pt.property_id=p.id LEFT JOIN owners o ON p.owner_id=o.id ORDER BY pt.created_at DESC");
    }
    return ['status' => 'success', 'data' => $s->fetchAll(PDO::FETCH_ASSOC)];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_save_payment_term(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['admin', 'superadmin'])) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $allowed_types    = ['quarterly', 'semi_annual', 'annual', 'custom'];
    $allowed_statuses = ['active', 'completed', 'cancelled', 'defaulted'];
    $term_type = $data['term_type'] ?? '';
    $status    = $data['status'] ?? 'active';
    if (!in_array($term_type, $allowed_types))    { return ['status' => 'error', 'message' => 'Invalid term type.']; }
    if (!in_array($status, $allowed_statuses))     { return ['status' => 'error', 'message' => 'Invalid status.']; }

    $id = !empty($data['id']) ? (int)$data['id'] : null;
    $fields = [
        'property_id'       => (int)($data['property_id'] ?? 0),
        'term_type'         => $term_type,
        'custom_months'     => !empty($data['custom_months']) ? (int)$data['custom_months'] : null,
        'start_date'        => $data['start_date'] ?: null,
        'end_date'          => $data['end_date'] ?: null,
        'amount_per_period' => (float)($data['amount_per_period'] ?? 0),
        'status'            => $status,
        'notes'             => $data['notes'] ?? null,
    ];
    if (!$fields['property_id']) { return ['status' => 'error', 'message' => 'Property ID required.']; }

    if ($id) {
        $sets = implode(',', array_map(fn($k) => "{$k}=?", array_keys($fields)));
        $pdo->prepare("UPDATE payment_terms SET {$sets} WHERE id=?")->execute([...array_values($fields), $id]);
    } else {
        $cols = implode(',', array_keys($fields));
        $phs  = implode(',', array_fill(0, count($fields), '?'));
        $pdo->prepare("INSERT INTO payment_terms ({$cols}) VALUES ({$phs})")->execute(array_values($fields));
        $id = (int)$pdo->lastInsertId();
    }
    log_action($pdo, $user_id, 'PAYMENT_TERM_SAVE', "Saved payment term ID {$id} for property {$fields['property_id']}");
    return ['status' => 'success', 'message' => 'Payment term saved.', 'id' => $id];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_delete_payment_term(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['admin', 'superadmin'])) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $id = (int)($data['id'] ?? 0);
    if (!$id) { return ['status' => 'error', 'message' => 'ID required.']; }
    $pdo->prepare("DELETE FROM payment_terms WHERE id=?")->execute([$id]);
    log_action($pdo, $user_id, 'PAYMENT_TERM_DELETE', "Deleted payment term ID {$id}");
    return ['status' => 'success', 'message' => 'Payment term deleted.'];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_property_tenant(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = (int)($data['property_id'] ?? $_GET['property_id'] ?? 0);
    if (!$property_id) {
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }
    $s = $pdo->prepare("SELECT * FROM tenant_tracking WHERE property_id = ? ORDER BY move_in_date DESC LIMIT 1");
    $s->execute([$property_id]);
    $tenant = $s->fetch(PDO::FETCH_ASSOC);
    return ['status' => 'success', 'data' => $tenant ?: null];
}
