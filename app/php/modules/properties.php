<?php
declare(strict_types=1);

function property_status_fallback_keys(): array
{
    return ['Vacant', 'Occupied', 'For Sale'];
}

function property_status_is_allowed(PDO $pdo, string $status): bool
{
    $status = trim($status);
    if ($status === '') {
        return false;
    }
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM lookup_values
         WHERE category = 'property_status' AND is_active = 1 AND lookup_key = ?"
    );
    $stmt->execute([$status]);
    if ((int) $stmt->fetchColumn() > 0) {
        return true;
    }
    $any = (int) $pdo->query(
        "SELECT COUNT(*) FROM lookup_values WHERE category = 'property_status' AND is_active = 1"
    )->fetchColumn();
    return $any === 0 && in_array($status, property_status_fallback_keys(), true);
}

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
            -- Restrict to dues-type arrears so charges match the dues-only
            -- payments below; penalty arrears must not inflate the dues balance.
            SELECT property_id, SUM(amount) AS total_charges
            FROM arrears WHERE status != 'voided' AND (type IS NULL OR type = 'dues')
            GROUP BY property_id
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
        $stmt = $pdo->prepare("SELECT owner_id, status, is_pasalo, assumed_by_name, acquired_by_developer FROM properties WHERE id = ?");
        $stmt->execute([$id]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            $pdo->rollBack();
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Property not found.'];
        }

        $newOwnerId   = !empty($data['owner_id']) ? (int)$data['owner_id'] : null;
        $newStatus    = $data['status'] ?? $old['status'];
        // Only overwrite pasalo / assumed-buyer / developer-acquired when the
        // key is actually present in the request; otherwise preserve the stored
        // value so partial updates don't silently clobber these fields.
        $newIsPasalo  = array_key_exists('is_pasalo', $data)
            ? (($data['is_pasalo'] === true || $data['is_pasalo'] === 'true' || $data['is_pasalo'] === '1') ? 1 : 0)
            : (int)$old['is_pasalo'];
        $newAssumed   = array_key_exists('assumed_by_name', $data)
            ? (!empty($data['assumed_by_name']) ? mb_strtoupper(trim($data['assumed_by_name']), 'UTF-8') : null)
            : ($old['assumed_by_name'] ?? null);
        $newDevAcq    = array_key_exists('acquired_by_developer', $data)
            ? (($data['acquired_by_developer'] === true
                || $data['acquired_by_developer'] === 'true'
                || $data['acquired_by_developer'] === '1') ? 1 : 0)
            : (int)($old['acquired_by_developer'] ?? 0);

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
                $pdo,
                $id,
                'STATUS_CHANGE',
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
            log_property_event(
                $pdo,
                $id,
                'DEVELOPER_ACQUIRED_CHANGE',
                "Acquired by Developer changed to: {$devText}",
                $user_id
            );
        }

        $pdo->commit();
        log_action($pdo, $user_id, 'PROPERTY_UPDATE', "Updated property ID: {$id}");
        gsheets_queue_sync($pdo, $user_id, 'properties', $id, 'update');

        // Auto-backfill missing monthly arrears whenever the property has a
        // valid owner + buyers_acceptance_date.  Idempotent — already-existing
        // arrear rows are skipped by the helper.
        if ($newOwnerId !== null && !empty($data['buyers_acceptance_date'])) {
            require_once __DIR__ . '/arrears.php';
            if (function_exists('backfill_arrears_for_property')) {
                try {
                    backfill_arrears_for_property($pdo, $id, $user_id);
                } catch (\Throwable $e) {
                    error_log('[save_property] backfill failed for property ' . $id . ': ' . $e->getMessage());
                }
            }
        }

        return ['status' => 'success', 'message' => 'Property updated successfully.'];
    } catch (\Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Could not update property. Please try again.'];
    }
}

/**
 * Tables whose rows belong to the lot itself and go with it (its own bookkeeping, nothing an officer entered).
 * Everything else that carries a property_id blocks a delete.
 */
const PROPERTY_DELETE_OWN_TABLES = ['property_events', 'property_activities'];

/**
 * What is attached to a property, as [label => count]. Empty means it is safe to delete.
 *
 * Reads the schema for EVERY table with a property_id column, so a table added later is protected without
 * anyone remembering to list it here. (The tenant database has no foreign keys, so the database itself would
 * happily orphan payments, dues and tickets.)
 *
 * @return array<string, int>
 */
function property_delete_blockers(PDO $pdo, int $id, array $row): array
{
    $blockers = [];
    if (!empty($row['owner_id'])) {
        $blockers['owner'] = 1;
    }
    if (!empty($row['previous_owner_id'])) {
        $blockers['previous owner'] = 1;
    }
    if (!empty($row['consolidated_with_id'])) {
        $blockers['consolidated into another lot'] = 1;
    }
    $c = $pdo->prepare('SELECT COUNT(*) FROM properties WHERE consolidated_with_id = ? AND id <> ?');
    $c->execute([$id, $id]);
    if (($n = (int) $c->fetchColumn()) > 0) {
        $blockers['lots consolidated into it'] = $n;
    }

    $tables = $pdo->query(
        "SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND LOWER(COLUMN_NAME) = 'property_id' AND TABLE_NAME <> 'properties'
         ORDER BY TABLE_NAME"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        if (in_array($table, PROPERTY_DELETE_OWN_TABLES, true)) {
            continue;
        }
        // Table names come from information_schema, never from the request; still quote them.
        $q = $pdo->prepare('SELECT COUNT(*) FROM `' . str_replace('`', '``', (string) $table) . '` WHERE property_id = ?');
        $q->execute([$id]);
        if (($n = (int) $q->fetchColumn()) > 0) {
            $blockers[(string) $table] = $n;
        }
    }
    return $blockers;
}

/**
 * Delete a property that has nothing attached. Superadmin only.
 *
 * @return array{status: string, message: string, attached?: array<string, int>}
 */
function handle_delete_property(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // The permission map already gates this action, but a custom permission grant must not be able to widen it:
    // deleting a lot is a superadmin decision.
    if ($role !== 'superadmin') {
        http_response_code(403);
        // Keep the word "permission": the app client signs a user out on any 403 whose message lacks it.
        return ['status' => 'error', 'message' => 'You do not have permission to delete a property. Only a superadmin can.'];
    }
    $id = (int) ($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }

    $pdo->beginTransaction();
    try {
        $sel = $pdo->prepare('SELECT * FROM properties WHERE id = ? FOR UPDATE');
        $sel->execute([$id]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            http_response_code(404);
            return ['status' => 'error', 'message' => 'That property no longer exists.'];
        }
        $label = 'Block ' . $row['block'] . ' Lot ' . $row['lot'];

        $blockers = property_delete_blockers($pdo, $id, $row);
        if ($blockers) {
            $pdo->rollBack();
            $flags = ['owner', 'previous owner', 'consolidated into another lot'];   // yes/no facts, not row counts
            $parts = [];
            foreach ($blockers as $what => $n) {
                $name = str_replace('_', ' ', (string) $what);
                $parts[] = in_array($what, $flags, true) ? $name : "{$n} {$name}";
            }
            http_response_code(409);
            return [
                'status'   => 'error',
                'message'  => "{$label} cannot be deleted because it still has: " . implode(', ', $parts)
                            . '. Remove or move those first. Nothing was deleted.',
                'attached' => $blockers,
            ];
        }

        foreach (PROPERTY_DELETE_OWN_TABLES as $own) {
            $pdo->prepare("DELETE FROM `{$own}` WHERE property_id = ?")->execute([$id]);
        }
        // Sample-data registry (HOAPH-16): the registry row would otherwise point at a lot that no longer exists.
        try {
            $pdo->prepare("DELETE FROM sample_data_rows WHERE table_name = 'properties' AND row_id = ?")->execute([$id]);
        } catch (\PDOException $e) {
            // No registry on this tenant (sample data never loaded): nothing to clean.
        }
        $del = $pdo->prepare('DELETE FROM properties WHERE id = ? AND owner_id IS NULL AND previous_owner_id IS NULL AND consolidated_with_id IS NULL');
        $del->execute([$id]);
        if ($del->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            return ['status' => 'error', 'message' => "{$label} changed while it was being deleted. Nothing was deleted; check it and try again."];
        }
        log_action($pdo, $user_id, 'PROPERTY_DELETE', "Deleted property {$label} (ID: {$id}), nothing attached");
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('handle_delete_property error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to delete the property. Nothing was deleted.'];
    }
    gsheets_queue_sync($pdo, $user_id, 'properties', $id, 'delete');
    return ['status' => 'success', 'message' => "{$label} was deleted."];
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

    // Validate the status value against lookup_values, mirroring
    // handle_add_property, so bulk update can't persist an invalid status.
    if ($field === 'status') {
        $status = trim((string)$value);
        if (!property_status_is_allowed($pdo, $status)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid property status.'];
        }
        $value = $status;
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
function handle_add_property(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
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

    if ($lot_area <= 0) {
        http_response_code(422);
        return ['status' => 'error', 'message' => 'Lot area must be greater than zero.'];
    }


    $owner_id    = !empty($data['owner_id']) ? (int)$data['owner_id'] : null;
    $status      = trim($data['status'] ?? '');
    if ($status === '' || $status === 'Active') {
        $status = 'Vacant';
    }

    if (!property_status_is_allowed($pdo, $status)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid property status.'];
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
            return [
                'status' => 'error',
                'message' => "Property limit reached ({$limit['max']})."
                    . ' Please contact support to raise the limit.',
            ];
        }

        $stmt = $pdo->prepare(
            "INSERT INTO properties (block, lot, lot_area, model, owner_id, status,
                buyers_acceptance_date, move_in_date, is_pasalo, assumed_by_name,
                acquired_by_developer, sync_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)"
        );
        $stmt->execute([
            $block, $lot, $lot_area, $model, $owner_id, $status,
            $bad, $move_in, $is_pasalo, $assumed_by, $dev_acq,
        ]);
        $property_id = (int)$pdo->lastInsertId();

        log_property_event(
            $pdo,
            $property_id,
            'PROPERTY_CREATED',
            "Property Block {$block} Lot {$lot} created",
            $user_id
        );
        log_action(
            $pdo,
            $user_id,
            'PROPERTY_CREATE',
            "Created property Block {$block} Lot {$lot} (ID: {$property_id})"
        );

        // Auto-generate arrears if acceptance date is set
        $arrears_generated = 0;
        $arrears_total     = '0.00';
        $arrears_note      = null;
        if ($bad !== null) {
            $arrears = generate_arrears_for_single_property($pdo, $property_id);
            $arrears_generated = $arrears['generated'];
            $arrears_total     = $arrears['total_amount'];
            $arrears_note      = $arrears['note'] ?? null;
        }

        $pdo->commit();
        gsheets_queue_sync($pdo, $user_id, 'properties', $property_id, 'insert');

        $msg = "Property Block {$block} Lot {$lot} created successfully.";
        if ($arrears_generated > 0) {
            $msg .= " {$arrears_generated} month(s) of arrears generated (₱"
                . number_format((float)$arrears_total, 2) . ').';
        } elseif ($arrears_note) {
            // Nothing is due yet under the HOA's billing-month rule: say why rather than leave a blank.
            $msg .= ' No dues are billed yet. ' . $arrears_note;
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
 * @return array{
 *     status: string,
 *     data: array{month_count: int, total_amount: string, monthly_amount: string, first_month_amount: string|null, range_label: ?string, message: ?string}
 * }
 */
function handle_preview_property_arrears(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $lot_area = (float)($data['lot_area'] ?? 0);
    $bad      = trim($data['buyers_acceptance_date'] ?? '');

    if (empty($bad) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bad)) {
        return [
            'status' => 'success',
            'data' => [
                'month_count' => 0, 'total_amount' => '0.00',
                'monthly_amount' => '0.00', 'first_month_amount' => null,
                'range_label' => null, 'message' => null,
            ],
        ];
    }

    try {
        $preview = preview_arrears_for_property($pdo, $lot_area, $bad);
    } catch (\RuntimeException $e) {
        return [
            'status' => 'success',
            'data' => [
                'month_count' => 0, 'total_amount' => '0.00',
                'monthly_amount' => '0.00', 'first_month_amount' => null,
                'range_label' => null, 'message' => null,
                'notice' => $e->getMessage(),
            ],
        ];
    }

    return ['status' => 'success', 'data' => $preview];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_property_history(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = (int)($data['property_id'] ?? $data['id'] ?? $_GET['property_id'] ?? $_GET['id'] ?? 0);
    if (!$property_id) {
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }
    $s = $pdo->prepare(
        "SELECT pe.*, u.username
         FROM property_events pe
         LEFT JOIN users u ON pe.user_id = u.id
         WHERE pe.property_id = ?
         ORDER BY event_date DESC"
    );
    $s->execute([$property_id]);
    return ['status' => 'success', 'data' => $s->fetchAll(PDO::FETCH_ASSOC)];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_payment_behavior(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = isset($data['property_id']) ? (int)$data['property_id'] : null;

    $sql_a = "SELECT a.property_id, a.year, a.month, a.status"
        . " FROM arrears a JOIN properties p ON a.property_id=p.id"
        . " WHERE a.status != 'voided'"
        . " AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')"
        . " AND p.consolidated_with_id IS NULL";
    $sql_p = "SELECT property_id, payment_date FROM payments"
        . " WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues')";
    if ($property_id) {
        $sql_a .= " AND a.property_id=?";
        $sql_p .= " AND property_id=?";
    }
    $sql_a .= " ORDER BY a.property_id, a.year, a.month";

    $sa = $pdo->prepare($sql_a);
    $sa->execute($property_id ? [$property_id] : []);
    $sp = $pdo->prepare($sql_p);
    $sp->execute($property_id ? [$property_id] : []);

    $arrears_by_prop = [];
    foreach ($sa->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $arrears_by_prop[$row['property_id']][] = $row;
    }
    $payments_by_prop = [];
    foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $payments_by_prop[$row['property_id']][] = $row['payment_date'];
    }

    $result = [];
    foreach ($arrears_by_prop as $pid => $arr_rows) {
        $totalBilled = count($arr_rows);
        if ($totalBilled < 1) {
            continue;
        }
        $paidDates = $payments_by_prop[$pid] ?? [];
        $paidCount = 0;
        $unpaidCount = 0;
        $paidOnTime = 0;
        foreach ($arr_rows as $ar) {
            if ($ar['status'] === 'paid') {
                $paidCount++;
            } else {
                $unpaidCount++;
            }
        }
        // Calculate on-time: paid before 17th of billed month
        foreach ($paidDates as $pd) {
            if (date('j', strtotime($pd)) <= 17) {
                $paidOnTime++;
            }
        }
        $onTimeRate = $totalBilled > 0 ? round(($paidOnTime / $totalBilled) * 100, 1) : 0;

        // Streak and episodes
        $statuses = array_column($arr_rows, 'status');
        $currentStreak = 0;
        $longestUnpaidStreak = 0;
        $runStreak = 0;
        $delinqEpisodes = 0;
        $inEpisode = false;
        $episodeLen = 0;
        foreach (array_reverse($statuses) as $i => $st) {
            if ($i === 0 && $st === 'unpaid') {
                $currentStreak++;
            } elseif ($currentStreak > 0 && $st === 'unpaid') {
                $currentStreak++;
            } else {
                if ($i > 0 && $currentStreak > 0) {
                    break;
                }
            }
        }
        foreach ($statuses as $st) {
            if ($st === 'unpaid') {
                $runStreak++;
                $episodeLen++;
                if ($runStreak > $longestUnpaidStreak) {
                    $longestUnpaidStreak = $runStreak;
                }
            } else {
                if ($episodeLen >= 4) {
                    $delinqEpisodes++;
                    $inEpisode = false;
                } $episodeLen = 0;
                $runStreak = 0;
            }
        }
        if ($episodeLen >= 4) {
            $delinqEpisodes++;
        }

        if ($totalBilled < 3) {
            $behavior = 'New';
        } elseif ($delinqEpisodes >= 3) {
            $behavior = 'Chronic';
        } elseif ($delinqEpisodes >= 2) {
            $behavior = 'Habitual';
        } elseif ($delinqEpisodes >= 1 || $longestUnpaidStreak >= 3) {
            $behavior = 'At Risk';
        } elseif ($onTimeRate >= 90) {
            $behavior = 'Excellent';
        } else {
            $behavior = 'Good';
        }

        $result[$pid] = [
            'delinqEpisodes' => $delinqEpisodes,
            'behavior' => $behavior,
            'totalBilled' => $totalBilled,
            'paidCount' => $paidCount,
            'unpaidCount' => $unpaidCount,
            'currentStreak' => $currentStreak,
            'longestUnpaidStreak' => $longestUnpaidStreak,
            'onTimeRate' => $onTimeRate,
            'paidOnTime' => $paidOnTime,
        ];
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
        $s = $pdo->query(
            "SELECT pt.*, p.block, p.lot,"
            . " CONCAT(o.first_name,' ',o.last_name) as owner_name"
            . " FROM payment_terms pt"
            . " JOIN properties p ON pt.property_id=p.id"
            . " LEFT JOIN owners o ON p.owner_id=o.id"
            . " ORDER BY pt.created_at DESC"
        );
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
    if (!in_array($term_type, $allowed_types)) {
        return ['status' => 'error', 'message' => 'Invalid term type.'];
    }
    if (!in_array($status, $allowed_statuses)) {
        return ['status' => 'error', 'message' => 'Invalid status.'];
    }

    $id = !empty($data['id']) ? (int)$data['id'] : null;
    $fields = [
        'property_id'       => (int)($data['property_id'] ?? 0),
        'term_type'         => $term_type,
        'custom_months'     => !empty($data['custom_months']) ? (int)$data['custom_months'] : null,
        'start_date'        => preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['start_date'] ?? '')
            ? $data['start_date'] : null,
        'end_date'          => preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['end_date'] ?? '')
            ? $data['end_date'] : null,
        'amount_per_period' => (float)($data['amount_per_period'] ?? 0),
        'status'            => $status,
        'notes'             => $data['notes'] ?? null,
    ];
    if (!$fields['property_id']) {
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }

    // Enforce 1 payment term per property (new inserts only)
    if (!$id) {
        $existing = $pdo->prepare("SELECT COUNT(*) FROM payment_terms WHERE property_id = ?");
        $existing->execute([$fields['property_id']]);
        if ((int)$existing->fetchColumn() > 0) {
            return [
                'status' => 'error',
                'message' => 'This property already has a payment term.'
                    . ' Edit or delete the existing one first.',
            ];
        }
    }

    if ($id) {
        $sets = implode(',', array_map(fn($k) => "{$k}=?", array_keys($fields)));
        $pdo->prepare("UPDATE payment_terms SET {$sets} WHERE id=?")->execute([...array_values($fields), $id]);
    } else {
        $cols = implode(',', array_keys($fields));
        $phs  = implode(',', array_fill(0, count($fields), '?'));
        $pdo->prepare("INSERT INTO payment_terms ({$cols}) VALUES ({$phs})")->execute(array_values($fields));
        $id = (int)$pdo->lastInsertId();

        // Fire email notification to homeowner about the new payment term
        try {
            send_payment_term_created_email($pdo, $id, $fields, $user_id);
        } catch (\Throwable $e) {
            error_log('Payment term created email failed: ' . $e->getMessage());
        }
    }
    log_action(
        $pdo,
        $user_id,
        'PAYMENT_TERM_SAVE',
        "Saved payment term ID {$id} for property {$fields['property_id']}"
    );
    return ['status' => 'success', 'message' => 'Payment term saved.', 'id' => $id];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_delete_payment_term(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['admin', 'superadmin'])) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        return ['status' => 'error', 'message' => 'ID required.'];
    }
    $pdo->prepare("DELETE FROM payment_terms WHERE id=?")->execute([$id]);
    log_action($pdo, $user_id, 'PAYMENT_TERM_DELETE', "Deleted payment term ID {$id}");
    return ['status' => 'success', 'message' => 'Payment term deleted.'];
}

// ─────────────────────────────────────────────────────────────────────────────
// PAYMENT TERM EMAIL HELPERS
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Send "term created" notification email to the homeowner.
 *
 * Called after a new payment term is inserted. Records the send in
 * payment_term_reminders for audit trail. Non-fatal — caller wraps in
 * try/catch so email failure never blocks the save.
 */
function send_payment_term_created_email(PDO $pdo, int $term_id, array $fields, int $user_id): void
{
    if (!ensure_phpmailer()) {
        return;
    }

    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host']) || empty($settings['smtp_user']) || empty($settings['smtp_pass'])) {
        return;
    }

    $stmt = $pdo->prepare(
        "SELECT o.email, o.first_name, o.last_name, p.block, p.lot
         FROM properties p
         JOIN owners o ON p.owner_id = o.id
         WHERE p.id = ?"
    );
    $stmt->execute([$fields['property_id']]);
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$row || empty($row['email'])) {
        return;
    }

    $term_type_map = [
        'quarterly'   => 'Quarterly (every 3 months)',
        'semi_annual' => 'Semi-Annual (every 6 months)',
        'annual'      => 'Annual (every 12 months)',
        'custom'      => 'Custom (' . ($fields['custom_months'] ?? '?') . ' months)',
    ];
    $type_label = $term_type_map[$fields['term_type']] ?? htmlspecialchars($fields['term_type'], ENT_QUOTES, 'UTF-8');
    $owner_name = htmlspecialchars(trim($row['first_name'] . ' ' . $row['last_name']), ENT_QUOTES, 'UTF-8');
    $block      = htmlspecialchars((string)$row['block'], ENT_QUOTES, 'UTF-8');
    $lot        = htmlspecialchars((string)$row['lot'], ENT_QUOTES, 'UTF-8');
    $company    = htmlspecialchars($settings['company_name'] ?? 'HOA Management', ENT_QUOTES);
    $amount     = number_format((float)$fields['amount_per_period'], 2);
    $start      = $fields['start_date'] ?? 'TBD';
    $end        = $fields['end_date'] ?? 'Ongoing';

    $tdh = "padding:8px 12px;border:1px solid #ddd;font-weight:bold;background:#f8f9fa";
    $tdd = "padding:8px 12px;border:1px solid #ddd";

    $body = "
        <p>Dear <strong>{$owner_name}</strong>,</p>
        <p>This is to inform you that a <strong>Payment Arrangement</strong> has been set up
           for your property at <strong>Block {$block}, Lot {$lot}</strong>.</p>
        <table style='border-collapse:collapse;width:100%;
            max-width:450px;margin:15px 0;'>
            <tr><td style='{$tdh}'>Type</td>
                <td style='{$tdd}'>{$type_label}</td></tr>
            <tr><td style='{$tdh}'>Amount per Period</td>
                <td style='{$tdd}'>₱{$amount}</td></tr>
            <tr><td style='{$tdh}'>Start Date</td>
                <td style='{$tdd}'>{$start}</td></tr>
            <tr><td style='{$tdh}'>End Date</td>
                <td style='{$tdd}'>{$end}</td></tr>
        </table>
        <p>You will receive a reminder email before each payment period is due.
           Please ensure timely payments to maintain good standing.</p>
        <p>If you have questions about this arrangement, please contact the {$company} office.</p>
        <p>Thank you for your cooperation.</p>
    ";

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->setFrom($settings['smtp_user'], $company);
    $mail->addAddress($row['email'], $owner_name);
    $mail->isHTML(true);
    $mail->Subject = "Payment Arrangement Notice – Blk {$block} Lot {$lot}";
    $mail->Body    = get_email_template($mail->Subject, $body, $settings);
    send_mail_with_fallback($mail, $settings);

    // Record in audit table
    $pdo->prepare(
        "INSERT INTO payment_term_reminders (payment_term_id, property_id, reminder_type, sent_by)
         VALUES (?, ?, 'term_created', ?)"
    )->execute([$term_id, $fields['property_id'], $user_id]);

    log_action($pdo, $user_id, 'PAYMENT_TERM_EMAIL', "Sent term-created email for property #{$fields['property_id']}");
}

// ─────────────────────────────────────────────────────────────────────────────

/**
 * Check all active payment terms and send reminder emails for upcoming due dates.
 *
 * For each active term, calculates the next payment due date based on term_type
 * and start_date, then sends a reminder if that date is within the configured
 * look-ahead window (payment_term_reminder_days setting, default 7).
 *
 * Deduplication: skips if a 'payment_due' reminder already exists for the same
 * term + due_date combination.
 *
 * @return array{status: string, message: string, sent: int, skipped: int, errors: string[]}
 */
function handle_check_payment_term_reminders(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host']) || empty($settings['smtp_user']) || empty($settings['smtp_pass'])) {
        return ['status' => 'error', 'message' => 'SMTP not configured. Set up email in Settings first.'];
    }

    // Rate limit: at most once per 5 minutes per user (compared in DB to avoid PHP/DB timezone drift)
    $last_run = $pdo->prepare(
        "SELECT 1 FROM payment_term_reminders
         WHERE reminder_type = 'payment_due' AND sent_by = ?
           AND sent_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)
         LIMIT 1"
    );
    $last_run->execute([$user_id]);
    if ($last_run->fetchColumn()) {
        return ['status' => 'error', 'message' => 'Reminder check was run recently. Please wait a few minutes.'];
    }

    $remind_days = max(1, (int)($settings['payment_term_reminder_days'] ?? 7));
    $today       = new \DateTimeImmutable('today');
    $horizon     = $today->modify("+{$remind_days} days");

    // Fetch all active payment terms with owner info in a single query
    $stmt = $pdo->prepare(
        "SELECT pt.id AS term_id, pt.property_id, pt.term_type, pt.custom_months,
                pt.start_date, pt.end_date, pt.amount_per_period,
                p.block, p.lot,
                o.email, o.first_name, o.last_name
         FROM payment_terms pt
         JOIN properties p ON pt.property_id = p.id
         JOIN owners o ON p.owner_id = o.id
         WHERE pt.status = 'active'
           AND o.email IS NOT NULL AND o.email != ''
         ORDER BY pt.start_date"
    );
    $stmt->execute();
    $terms = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    $sent = 0;
    $skipped = 0;
    $errors = [];

    $term_type_months = [
        'quarterly'   => 3,
        'semi_annual' => 6,
        'annual'      => 12,
    ];

    $company = htmlspecialchars($settings['company_name'] ?? 'HOA Management', ENT_QUOTES);

    foreach ($terms as $t) {
        $interval_months = $t['term_type'] === 'custom'
            ? max(1, (int)$t['custom_months'])
            : ($term_type_months[$t['term_type']] ?? 3);

        $start = new \DateTimeImmutable($t['start_date']);
        $end   = !empty($t['end_date']) ? new \DateTimeImmutable($t['end_date']) : null;

        // Walk from start forward in interval steps to find the next due date
        $due = $start;
        while ($due < $today) {
            $due = $due->modify("+{$interval_months} months");
        }

        // If end_date is set and due date exceeds it, skip this term
        if ($end !== null && $due > $end) {
            continue;
        }

        // Only send if due date is within the look-ahead window
        if ($due > $horizon) {
            continue;
        }

        $due_str = $due->format('Y-m-d');

        // Deduplication: check if reminder already sent for this term + due date
        $chk = $pdo->prepare(
            "SELECT id FROM payment_term_reminders
             WHERE payment_term_id = ? AND reminder_type = 'payment_due' AND due_date = ?"
        );
        $chk->execute([(int)$t['term_id'], $due_str]);
        if ($chk->fetchColumn()) {
            $skipped++;
            continue;
        }

        $owner_name = htmlspecialchars(trim($t['first_name'] . ' ' . $t['last_name']), ENT_QUOTES, 'UTF-8');
        $block      = htmlspecialchars((string)$t['block'], ENT_QUOTES, 'UTF-8');
        $lot        = htmlspecialchars((string)$t['lot'], ENT_QUOTES, 'UTF-8');
        $amount     = number_format((float)$t['amount_per_period'], 2);
        $days_until = (int)$today->diff($due)->days;
        $days_text  = $days_until === 0 ? '<strong>today</strong>' : "in <strong>{$days_until} day(s)</strong>";

        $tdh = 'padding:8px 12px;border:1px solid #ddd;'
            . 'font-weight:bold;background:#f8f9fa';
        $tdd = 'padding:8px 12px;border:1px solid #ddd';

        $body = "
            <p>Dear <strong>{$owner_name}</strong>,</p>
            <p>This is a friendly reminder that your next payment under your
               <strong>Payment Arrangement</strong> for property
               <strong>Block {$block}, Lot {$lot}</strong>
               is due {$days_text} on <strong>{$due_str}</strong>.</p>
            <table style='border-collapse:collapse;width:100%;
                max-width:400px;margin:15px 0;'>
                <tr><td style='{$tdh}'>Due Date</td>
                    <td style='{$tdd}'>{$due_str}</td></tr>
                <tr><td style='{$tdh}'>Amount Due</td>
                    <td style='{$tdd}'>₱{$amount}</td></tr>
            </table>
            <p>Please arrange your payment before the due date to stay in good standing.</p>
            <p>If you have already made this payment, please disregard this notice.</p>
            <p>Thank you,<br>{$company}</p>
        ";

        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->setFrom($settings['smtp_user'], $company);
            $mail->addAddress($t['email'], $owner_name);
            $mail->isHTML(true);
            $mail->Subject = "Payment Reminder – Blk {$block} Lot {$lot} – Due {$due_str}";
            $mail->Body    = get_email_template($mail->Subject, $body, $settings);
            send_mail_with_fallback($mail, $settings);

            $pdo->prepare(
                "INSERT INTO payment_term_reminders (payment_term_id, property_id, reminder_type, due_date, sent_by)
                 VALUES (?, ?, 'payment_due', ?, ?)"
            )->execute([(int)$t['term_id'], (int)$t['property_id'], $due_str, $user_id]);

            $sent++;
        } catch (\Throwable $e) {
            error_log("Payment term reminder failed for term #{$t['term_id']}: " . $e->getMessage());
            $errors[] = "Blk {$t['block']} Lot {$t['lot']}: Email delivery failed.";
        }
    }

    log_action(
        $pdo,
        $user_id,
        'PAYMENT_TERM_REMINDERS',
        "Checked term reminders: sent={$sent}, skipped={$skipped}"
    );
    return [
        'status'  => 'success',
        'message' => "Reminders sent: {$sent}, already sent: {$skipped}"
            . (count($errors) ? ', errors: ' . count($errors) : ''),
        'sent'    => $sent,
        'skipped' => $skipped,
        'errors'  => $errors,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────

/**
 * Get payment term reminder history, optionally filtered by property_id.
 *
 * @return array{status: string, data: array}
 */
function handle_get_payment_term_reminders(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['admin', 'superadmin'], true)) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $property_id = isset($data['property_id']) ? (int)$data['property_id'] : null;

    if ($property_id) {
        $stmt = $pdo->prepare(
            "SELECT ptr.*, p.block, p.lot
             FROM payment_term_reminders ptr
             JOIN properties p ON ptr.property_id = p.id
             WHERE ptr.property_id = ?
             ORDER BY ptr.sent_at DESC
             LIMIT 50"
        );
        $stmt->execute([$property_id]);
    } else {
        $stmt = $pdo->query(
            "SELECT ptr.*, p.block, p.lot,
                    CONCAT(o.first_name, ' ', o.last_name) AS owner_name
             FROM payment_term_reminders ptr
             JOIN properties p ON ptr.property_id = p.id
             LEFT JOIN owners o ON p.owner_id = o.id
             ORDER BY ptr.sent_at DESC
             LIMIT 100"
        );
    }

    return ['status' => 'success', 'data' => $stmt->fetchAll(\PDO::FETCH_ASSOC)];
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

/**
 * Bulk-import new property (lot) records from a CSV parsed client-side.
 *
 * Recovered 2026-07-23: this used to live in the deleted in-app setup wizard
 * (setup_wizard_ext.php), but the "Import from CSV" button on the regular
 * Properties page (toolbar + empty-state card) calls this same action any
 * time, independent of onboarding — removing the wizard would have silently
 * broken that standalone button, so the handler moved here instead.
 *
 * Expects $data['rows'] as an array of associative rows, e.g.:
 * [
 *   ['block'=>1,'lot'=>2,'lot_area'=>120.50,'model'=>'STD','status'=>'occupied'],
 *   ...
 * ]
 *
 * Hard cap: 2000 rows per request to bound memory / lock duration.
 *
 * @return array{status: string, message: string, inserted: int, skipped: int, errors: array}
 */
function handle_import_properties_csv(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted
        && $role !== 'superadmin'
        && !hasPermissionWithRoleFallback('properties_edit',
            $_SESSION['custom_permissions'] ?? null, $role)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $rows = $data['rows'] ?? null;
    if (!is_array($rows) || empty($rows)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No rows provided.'];
    }
    if (count($rows) > 2000) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maximum 2000 rows per import. Split your file and retry.'];
    }

    $inserted = 0;
    $skipped  = 0;
    $errors   = [];

    $pdo->beginTransaction();
    try {
        // Pull existing block/lot pairs once to skip duplicates without an extra
        // SELECT per row (avoids N+1).
        $existing = $pdo->query("SELECT CONCAT(block, '/', lot) FROM properties")
                        ->fetchAll(PDO::FETCH_COLUMN, 0);
        $existing_set = array_flip($existing);

        $stmt = $pdo->prepare(
            "INSERT INTO properties
                (block, lot, lot_area, model, owner_id, status,
                 buyers_acceptance_date, move_in_date, is_pasalo,
                 assumed_by_name, acquired_by_developer, sync_status)
             VALUES (?, ?, ?, ?, NULL, ?, ?, ?, 0, NULL, 0, 0)"
        );

        // Validate/default status against the tenant's actual property_status
        // lookup values instead of a hardcoded vocabulary — a previous hardcoded
        // whitelist here (occupied/unoccupied/for_sale/foreclosed/turnover_pending)
        // never matched the seeded lookup values (Vacant/Occupied/For Sale/...),
        // so imported lots got an unrecognized status that never rendered a
        // correct badge or counted in the Vacant/Occupied dashboard totals.
        $status_lookup = $pdo->query(
            "SELECT lookup_key, is_default FROM lookup_values
             WHERE category = 'property_status' AND is_active = 1
             ORDER BY sort_order"
        )->fetchAll(PDO::FETCH_ASSOC);
        $valid_statuses = array_column($status_lookup, 'lookup_key');
        if (empty($valid_statuses)) {
            $valid_statuses = ['Vacant'];
        }
        $default_status = null;
        foreach ($status_lookup as $sl) {
            if ((int)$sl['is_default'] === 1) { $default_status = $sl['lookup_key']; break; }
        }
        if ($default_status === null) {
            $default_status = in_array('Vacant', $valid_statuses, true) ? 'Vacant' : $valid_statuses[0];
        }

        foreach ($rows as $idx => $row) {
            $line = $idx + 2; // header is row 1 in the user's CSV

            if (!is_array($row)) {
                $errors[] = "Row {$line}: malformed row.";
                continue;
            }

            $block = isset($row['block']) ? (int)$row['block'] : 0;
            $lot   = isset($row['lot'])   ? (int)$row['lot']   : 0;
            $area  = isset($row['lot_area']) ? (float)$row['lot_area'] : 0.0;
            // Strip control chars / RTL overrides / zero-width joiners from
            // `model` and prefix with `'` if it begins with a CSV formula
            // trigger (`= + - @`). Protects DHSUD CSV exports and
            // Google-Sheets sync from formula-injection attacks.
            $model = preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}]/u', '',
                trim((string)($row['model'] ?? ''))) ?? '';
            if ($model !== '' && preg_match('/^[=+\-@]/', $model)) {
                $model = "'" . $model;
            }
            $status_in = trim((string)($row['status'] ?? '')) ?: $default_status;
            $bad   = trim((string)($row['buyers_acceptance_date'] ?? ''));
            $movein = trim((string)($row['move_in_date'] ?? ''));

            if ($block <= 0 || $lot <= 0) {
                $errors[] = "Row {$line}: block and lot are required positive integers.";
                continue;
            }
            if ($area <= 0 || $area > 100000) {
                $errors[] = "Row {$line}: lot_area must be between 0 and 100,000 sqm.";
                continue;
            }
            if ($model === '' || mb_strlen($model) > 100) {
                $errors[] = "Row {$line}: model is required (max 100 chars).";
                continue;
            }
            $key = $block . '/' . $lot;
            if (isset($existing_set[$key])) {
                $skipped++;
                continue;
            }
            // Validate dates if provided.
            foreach (['buyers_acceptance_date' => $bad, 'move_in_date' => $movein] as $field => $val) {
                if ($val !== '') {
                    $d = DateTime::createFromFormat('Y-m-d', $val);
                    if (!$d || $d->format('Y-m-d') !== $val) {
                        $errors[] = "Row {$line}: {$field} must be YYYY-MM-DD.";
                        continue 2;
                    }
                }
            }
            // Conservative status whitelist (reject instead of silently coercing).
            if (!in_array($status_in, $valid_statuses, true)) {
                $errors[] = "Row {$line}: status '{$status_in}' is invalid. Use one of: "
                    . implode(', ', $valid_statuses) . '.';
                continue;
            }

            try {
                $stmt->execute([
                    $block,
                    $lot,
                    $area,
                    $model,
                    $status_in,
                    $bad !== '' ? $bad : null,
                    $movein !== '' ? $movein : null,
                ]);
                $inserted++;
                $existing_set[$key] = true;
            } catch (\Throwable $e) {
                $errors[] = "Row {$line}: insert failed.";
                error_log('[properties] csv row insert: ' . $e->getMessage());
            }
        }

        log_action(
            $pdo,
            $user_id,
            'IMPORT_PROPERTIES_CSV',
            "Imported {$inserted} new property/properties; skipped {$skipped}; errors " . count($errors)
        );
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[properties] import_properties failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Bulk import failed.'];
    }

    return [
        'status'   => 'success',
        'message'  => "Imported {$inserted}; skipped {$skipped} duplicate(s); "
                      . count($errors) . ' error(s).',
        'inserted' => $inserted,
        'skipped'  => $skipped,
        'errors'   => array_slice($errors, 0, 100), // cap response payload
    ];
}
