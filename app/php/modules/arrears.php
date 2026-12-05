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

    // Range-check month/year so out-of-range rows can't become phantom charges
    // that the SOA ledger excludes (month 1-12 / year >= 1900) yet balances still sum.
    $monthInt = (int)$data['month'];
    $yearInt  = (int)$data['year'];
    if ($monthInt < 1 || $monthInt > 12 || $yearInt < 1900) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Month must be 1-12 and year must be valid.'];
    }

    $params = [
        ':property_id' => (int)$propertyId,
        ':month'       => $monthInt,
        ':year'        => $yearInt,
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

    // Wave 5 Phase 1: dual-write invoice for new arrears only (not updates)
    if (!$id) {
        $newArrearId = (int)$pdo->lastInsertId();
        if ($newArrearId > 0) {
            if (!function_exists('ensure_invoice_for_arrear')) {
                require_once __DIR__ . '/invoices.php';
            }
            ensure_invoice_for_arrear($pdo, [
                'id'          => $newArrearId,
                'property_id' => (int)$propertyId,
                'month'       => $monthInt,
                'year'        => $yearInt,
                'amount'      => $amount,
                'type'        => 'dues',
                'status'      => 'unpaid',
            ], $user_id);
        }
    }

    log_action($pdo, $user_id, 'ARREAR_SAVE', $logMsg);
    gsheets_queue_sync($pdo, $user_id, 'arrears', $id ? (int)$id : null, $id ? 'update' : 'insert');

    // Manually adding/editing an arrear (e.g. backfilling a missed month) can shift
    // which rows the existing payment history now covers under FIFO — resync so the
    // cached status column (read by the POS/New Payment modal) doesn't go stale.
    if (function_exists('sync_arrear_statuses')) {
        sync_arrear_statuses($pdo, (int)$propertyId);
    }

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

    $propRow = $pdo->prepare("SELECT property_id FROM arrears WHERE id = ?");
    $propRow->execute([$id]);
    $deletedPropertyId = (int)($propRow->fetchColumn() ?: 0);

    $pdo->prepare("DELETE FROM arrears WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'ARREAR_DELETE', "Deleted arrear ID: {$id}.");
    gsheets_queue_sync($pdo, $user_id, 'arrears', $id, 'delete');

    // Deleting a charge frees up whatever payment credit was tied to it — resync
    // so remaining arrears reflect the FIFO shift (same reasoning as void_arrear).
    if ($deletedPropertyId > 0 && function_exists('sync_arrear_statuses')) {
        sync_arrear_statuses($pdo, $deletedPropertyId);
    }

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

    if (class_exists('EventBus')) {
        $row = $pdo->prepare("SELECT type FROM arrears WHERE id = ? LIMIT 1");
        $row->execute([$id]);
        EventBus::emit($pdo, 'arrear.status_changed', [
            'arrear_id'  => $id,
            'type'       => (string)($row->fetchColumn() ?: 'dues'),
            'new_status' => 'paid',
        ], 'arrears', 'mark_arrear_paid', $user_id);
        try { EventBus::dispatch_pending($pdo); }
        catch (\Throwable $e) { error_log('[EventBus] mark_arrear_paid: ' . $e->getMessage()); }
    }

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

    if (class_exists('EventBus')) {
        $row = $pdo->prepare("SELECT type FROM arrears WHERE id = ? LIMIT 1");
        $row->execute([$id]);
        EventBus::emit($pdo, 'arrear.status_changed', [
            'arrear_id'  => $id,
            'type'       => (string)($row->fetchColumn() ?: 'dues'),
            'new_status' => 'unpaid',
        ], 'arrears', 'mark_arrear_unpaid', $user_id);
        try { EventBus::dispatch_pending($pdo); }
        catch (\Throwable $e) { error_log('[EventBus] mark_arrear_unpaid: ' . $e->getMessage()); }
    }

    return ['status' => 'success', 'message' => 'Arrear status has been changed to Unpaid.'];
}

/**
 * Void a dues arrear and cascade-void all linked penalty children.
 *
 * Penalty rows linked via source_arrear_id that are still 'unpaid' are
 * set to 'voided' in the same transaction so they stop accruing.
 *
 * @return array{status: string, message: string}
 */
function handle_void_arrear(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $id     = (int)($data['id'] ?? 0);
    $reason = trim((string)($data['reason'] ?? ''));

    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Arrear ID required.'];
    }

    $stmt = $pdo->prepare("SELECT id, type, status, property_id FROM arrears WHERE id = ?");
    $stmt->execute([$id]);
    $arrear = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$arrear) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Arrear not found.'];
    }

    if (in_array($arrear['status'], ['voided', 'cancelled', 'waived'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Arrear is already '{$arrear['status']}'."];
    }

    $notes_val = $reason !== '' ? $reason : 'Voided by admin';

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "UPDATE arrears
             SET status = 'voided', notes = ?, sync_status = 0, last_synced_at = NULL
             WHERE id = ?"
        )->execute([$notes_val, $id]);

        // Cascade: void unpaid child penalties linked to this arrear (L4 fix)
        $cascaded = $pdo->prepare(
            "UPDATE arrears
             SET status = 'voided', notes = 'Voided — parent arrear voided', sync_status = 0, last_synced_at = NULL
             WHERE source_arrear_id = ? AND status = 'unpaid'"
        );
        $cascaded->execute([$id]);
        $cascade_count = $cascaded->rowCount();

        $pdo->commit();

        // Voiding removes this charge from the ledger entirely, which frees up
        // whatever payment credit was tied to it — that credit must now flow to
        // the next-oldest arrear under FIFO. Resync so siblings reflect that.
        if (function_exists('sync_arrear_statuses')) {
            sync_arrear_statuses($pdo, (int)$arrear['property_id']);
        }
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('handle_void_arrear failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to void arrear.'];
    }

    $logMsg = "Voided arrear ID: {$id}" . ($reason !== '' ? " – {$reason}" : '');
    if ($cascade_count > 0) {
        $logMsg .= " (cascaded void to {$cascade_count} linked penalty row(s))";
    }
    log_action($pdo, $user_id, 'ARREAR_VOID', $logMsg);
    gsheets_queue_sync($pdo, $user_id, 'arrears', $id, 'update');

    if (class_exists('EventBus')) {
        EventBus::emit($pdo, 'arrear.status_changed', [
            'arrear_id'  => $id,
            'type'       => (string)($arrear['type'] ?? 'dues'),
            'new_status' => 'voided',
        ], 'arrears', 'void_arrear', $user_id);
        try { EventBus::dispatch_pending($pdo); }
        catch (\Throwable $e) { error_log('[EventBus] void_arrear: ' . $e->getMessage()); }
    }

    return [
        'status'  => 'success',
        'message' => 'Arrear voided.' . ($cascade_count > 0 ? " {$cascade_count} linked penalty row(s) also voided." : ''),
    ];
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

    // If the caller didn't pass an explicit month/year, fall back to the
    // tenant's `mod_billing_period_offset` default (prior|current|advance).
    if ($genMonth < 1 || $genYear < 2000) {
        $defaults = get_default_billing_period($pdo);
        $genMonth = $defaults['month'];
        $genYear  = $defaults['year'];
    }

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

    // Only a pre-existing DUES row should suppress dues generation; fine/penalty
    // rows for the same (month,year) must not skip legitimate dues billing.
    $chkStmt  = $pdo->prepare("SELECT COUNT(*) FROM arrears WHERE property_id = ? AND month = ? AND year = ? AND type = 'dues'");
    $propStmt = $pdo->prepare("SELECT lot_area, buyers_acceptance_date, consolidated_with_id FROM properties WHERE id = ?");
    $insStmt  = $pdo->prepare("INSERT INTO arrears (property_id, month, year, amount, status, type, notes) VALUES (?, ?, ?, ?, 'unpaid', 'dues', ?)");
    $prorate  = get_setting($pdo, 'prorate_first_month') === '1';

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
        $notes  = null;
        // The acceptance month is pro-rated when the Settings toggle is on, the same as when the lot is saved.
        $acc = strtotime((string)$bad);
        if ($prorate && $acc !== false && (int)date('n', $acc) === $genMonth && (int)date('Y', $acc) === $genYear && (int)date('j', $acc) > 1) {
            $daysInMonth   = (int)date('t', mktime(0, 0, 0, $genMonth, 1, $genYear));
            $remainingDays = $daysInMonth - (int)date('j', $acc) + 1;
            $amount        = bcdiv(bcmul($amount, (string)$remainingDays, 4), (string)$daysInMonth, 2);
            $notes         = "Pro-rated: {$remainingDays}/{$daysInMonth} days";
        }
        $insStmt->execute([$pid, $genMonth, $genYear, $amount, $notes]);
        $newArrearId = (int)$pdo->lastInsertId();
        if ($newArrearId > 0) {
            if (!function_exists('ensure_invoice_for_arrear')) {
                require_once __DIR__ . '/invoices.php';
            }
            ensure_invoice_for_arrear($pdo, [
                'id'          => $newArrearId,
                'property_id' => $pid,
                'month'       => $genMonth,
                'year'        => $genYear,
                'amount'      => $amount,
                'type'        => 'dues',
                'status'      => 'unpaid',
            ], $user_id);
        }
        $generated++;
    }

    log_action(
        $pdo, $user_id, 'SELECTIVE_ARREARS_GENERATE',
        "Generated arrears for {$generated} properties for {$genMonth}/{$genYear}. Skipped: {$skipped}"
    );
    gsheets_queue_sync($pdo, $user_id, 'arrears', null, 'bulk');

    // Auto-apply late fees to every property we touched (and to skipped ones
    // too — they may still have stale unpaid arrears past grace).
    $lateFeeTotal = '0.00';
    $lateFeeCount = 0;
    foreach ($propIds as $pid) {
        $r = apply_late_fees_for_property($pdo, (int)$pid);
        $lateFeeCount += $r['added'];
        $lateFeeTotal  = bcadd($lateFeeTotal, $r['fee_total'], 2);
    }

    // Newly-generated (or newly-penalized) charges can retroactively shift FIFO
    // application of existing payments — resync so the cached status column
    // (read by the POS/New Payment modal) stays consistent with the ledger.
    if (function_exists('sync_arrear_statuses')) {
        foreach ($propIds as $pid) {
            sync_arrear_statuses($pdo, (int)$pid);
        }
    }

    $msg = "Generated arrears for {$generated} properties. Skipped {$skipped} (already exist or ineligible).";
    if ($lateFeeCount > 0) {
        $msg .= " Auto-applied {$lateFeeCount} late fee(s) totalling PHP {$lateFeeTotal}.";
    }

    return [
        'status'  => 'success',
        'message' => $msg,
    ];
}

/**
 * Return the default billing coverage period for the SOA / arrears UI
 * based on `mod_billing_period_offset`, plus a short generation history
 * so the frontend can render a transition advisory.
 *
 * @return array{status:string,data:array}
 */
function handle_get_billing_period_default(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $defaults = get_default_billing_period($pdo);

    // Last 6 distinct (month,year) coverage periods that already have arrears.
    $stmt = $pdo->query(
        "SELECT year, month, COUNT(*) AS cnt
         FROM arrears
         GROUP BY year, month
         ORDER BY year DESC, month DESC
         LIMIT 6"
    );
    $history = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $month = (int)$row['month'];
        $year  = (int)$row['year'];
        $history[] = [
            'month' => $month,
            'year'  => $year,
            'label' => date('F Y', mktime(12, 0, 0, $month, 1, $year)),
            'count' => (int)$row['cnt'],
        ];
    }

    // Suggest the next missing month after the most recently generated one.
    $next_missing = null;
    if (!empty($history)) {
        $latest    = $history[0];
        $next_ts   = strtotime('+1 month', mktime(12, 0, 0, $latest['month'], 1, $latest['year']));
        $next_missing = [
            'month' => (int)date('n', $next_ts),
            'year'  => (int)date('Y', $next_ts),
            'label' => date('F Y', $next_ts),
        ];
    }

    return [
        'status' => 'success',
        'data'   => [
            'default'      => $defaults,
            'history'      => $history,
            'next_missing' => $next_missing,
        ],
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// LATE FEE ENGINE (#85 — wires PH-specific arrears behavior settings from #82)
// ─────────────────────────────────────────────────────────────────────────────
//
// Reads these settings (all seeded by migration 018):
//   mod_arrears_grace_period_days   (int,    default 7)
//   mod_arrears_late_fee_mode       (string, percentage|flat|none, default percentage)
//   mod_arrears_late_fee_pct        (decimal,default 2.00 — % of principal per period)
//   mod_arrears_late_fee_flat       (decimal,default 0.00 — flat PHP per period)
//   mod_arrears_compounding         (bool,   default 0)
//   mod_invoices_due_day            (int,    default 15 — day of month dues are due)
//
// Rows inserted are `type='penalty'` linked to the parent dues row via
// `source_arrear_id`. The Payments module already pays linked penalties
// FIFO before the parent dues row, so no payment-flow changes are needed.
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Compute the per-period late-fee amount.
 *
 * @param numeric-string|float|int $principal Original dues amount.
 * @return string                              Decimal string with 2 fractional digits.
 */
function compute_late_fee_amount($principal, string $mode, $pct, $flat): string
{
    if ($mode === 'none') return '0.00';
    if ($mode === 'flat') {
        $f = (float)$flat;
        return number_format(max(0.0, $f), 2, '.', '');
    }
    // percentage
    $p = (float)$principal;
    $r = (float)$pct;
    return number_format(max(0.0, $p * $r / 100.0), 2, '.', '');
}

/**
 * Resolve the *due date* for a dues arrears row using `mod_invoices_due_day`.
 * If the configured day exceeds the month length, the last day of the month
 * is used (e.g. 31 in February → 28/29).
 */
function resolve_arrears_due_date(int $month, int $year, int $due_day): string
{
    $month = max(1, min(12, $month));
    $year  = max(2000, $year);
    $due_day = max(1, min(31, $due_day));
    $lastDay = (int)date('t', mktime(12, 0, 0, $month, 1, $year));
    $effective = min($due_day, $lastDay);
    return sprintf('%04d-%02d-%02d', $year, $month, $effective);
}

/**
 * Apply late fees to all unpaid dues arrears for a single property.
 * Idempotent — running twice on the same day inserts no duplicates.
 *
 * @param  string|null $today_iso  Override "today" (YYYY-MM-DD) for tests.
 * @return array{added:int,skipped:int,fee_total:string,property_id:int}
 */
function apply_late_fees_for_property(PDO $pdo, int $property_id, ?string $today_iso = null): array
{
    $mode = (string)(get_setting($pdo, 'mod_arrears_late_fee_mode') ?: 'percentage');
    if ($mode === 'none') {
        return ['added' => 0, 'skipped' => 0, 'fee_total' => '0.00', 'property_id' => $property_id];
    }
    $grace        = (int)   (get_setting($pdo, 'mod_arrears_grace_period_days') ?: '7');
    $pct          =          get_setting($pdo, 'mod_arrears_late_fee_pct')      ?: '2.00';
    $flat         =          get_setting($pdo, 'mod_arrears_late_fee_flat')     ?: '0.00';
    $compounding  = (int)   (get_setting($pdo, 'mod_arrears_compounding')       ?: '0');
    $dueDay       = (int)   (get_setting($pdo, 'mod_invoices_due_day')          ?: '15');

    $today = $today_iso ?: date('Y-m-d');
    $todayTs = strtotime($today . ' 12:00:00');
    if ($todayTs === false) {
        return ['added' => 0, 'skipped' => 0, 'fee_total' => '0.00', 'property_id' => $property_id];
    }

    $duesStmt = $pdo->prepare(
        "SELECT id, month, year, amount
         FROM arrears
         WHERE property_id = ? AND type = 'dues' AND status = 'unpaid'
         ORDER BY year ASC, month ASC"
    );
    $duesStmt->execute([$property_id]);
    $dues = $duesStmt->fetchAll(PDO::FETCH_ASSOC);

    $cntStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM arrears
         WHERE source_arrear_id = ? AND type = 'penalty'"
    );
    $insStmt = $pdo->prepare(
        "INSERT INTO arrears (type, property_id, month, year, amount, status, source_arrear_id, notes)
         VALUES ('penalty', ?, ?, ?, ?, 'unpaid', ?, ?)"
    );

    $added     = 0;
    $skipped   = 0;
    $feeTotal  = '0.00';
    $secondsPerDay = 86400;

    foreach ($dues as $row) {
        $duesId   = (int)$row['id'];
        $duesMo   = (int)$row['month'];
        $duesYr   = (int)$row['year'];
        $principal= (string)$row['amount'];

        $dueDate  = resolve_arrears_due_date($duesMo, $duesYr, $dueDay);
        $dueTs    = strtotime($dueDate . ' 12:00:00');
        if ($dueTs === false) { $skipped++; continue; }

        $graceEndsTs = $dueTs + ($grace * $secondsPerDay);
        if ($todayTs <= $graceEndsTs) {
            // Still within grace period.
            $skipped++;
            continue;
        }

        // How many late-fee periods are due?
        // - non-compounding: exactly 1
        // - compounding:     1 + months elapsed since grace ended
        $expectedCount = 1;
        if ($compounding === 1) {
            $monthsOverdue = 0;
            $cursorTs = $graceEndsTs;
            while ($cursorTs <= $todayTs) {
                $monthsOverdue++;
                $cursorTs = strtotime('+1 month', $cursorTs);
            }
            $expectedCount = max(1, $monthsOverdue);
        }

        $cntStmt->execute([$duesId]);
        $existing = (int)$cntStmt->fetchColumn();
        $toAdd    = $expectedCount - $existing;
        if ($toAdd <= 0) { $skipped++; continue; }

        // Each compounding iteration is stamped with the *accrual* month/year
        // (the month the fee was actually charged), satisfying the production
        // UNIQUE KEY (source_arrear_id, type, month, year).
        // Iteration 1 = month grace ends; iteration N = +N-1 months.
        $iterStartTs = $graceEndsTs;
        for ($i = 0; $i < $toAdd; $i++) {
            $iterIndex = $existing + $i; // 0-based across all iterations
            $accrualTs = $iterIndex === 0
                ? $iterStartTs
                : strtotime("+{$iterIndex} month", $iterStartTs);
            if ($accrualTs === false) { break; }
            $accrualMo = (int)date('n', $accrualTs);
            $accrualYr = (int)date('Y', $accrualTs);

            $feeAmount = compute_late_fee_amount($principal, $mode, $pct, $flat);
            if (bccomp($feeAmount, '0.01', 2) < 0) { break; }
            $note = sprintf(
                'Auto-applied late fee (%s%s) for dues %04d-%02d',
                $mode,
                $compounding ? ', compounding' : '',
                $duesYr, $duesMo
            );
            $insStmt->execute([$property_id, $accrualMo, $accrualYr, $feeAmount, $duesId, $note]);
            $penaltyArrearId = (int)$pdo->lastInsertId();
            if ($penaltyArrearId > 0) {
                if (!function_exists('ensure_invoice_for_arrear')) {
                    require_once __DIR__ . '/invoices.php';
                }
                ensure_invoice_for_arrear($pdo, [
                    'id'          => $penaltyArrearId,
                    'property_id' => $property_id,
                    'month'       => $accrualMo,
                    'year'        => $accrualYr,
                    'amount'      => $feeAmount,
                    'type'        => 'penalty',
                    'status'      => 'unpaid',
                    'notes'       => $note,
                ], 0);
            }
            $added++;
            $feeTotal = bcadd($feeTotal, $feeAmount, 2);
        }
    }

    return [
        'added'       => $added,
        'skipped'     => $skipped,
        'fee_total'   => $feeTotal,
        'property_id' => $property_id,
    ];
}

/**
 * API handler: apply late fees to a list of properties (or all).
 * Returns aggregate counts plus per-property breakdown.
 */
function handle_apply_late_fees_for_properties(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $propIds = $data['property_ids'] ?? [];
    if (!is_array($propIds)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'property_ids must be an array.'];
    }
    $propIds = array_filter(array_map('intval', $propIds), fn(int $id) => $id > 0);

    // Empty list = sweep every property that currently has unpaid dues.
    if (empty($propIds)) {
        $stmt = $pdo->query(
            "SELECT DISTINCT property_id FROM arrears
             WHERE type = 'dues' AND status = 'unpaid'"
        );
        $propIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $totalAdded   = 0;
    $totalSkipped = 0;
    $grandTotal   = '0.00';
    $perProperty  = [];

    foreach ($propIds as $pid) {
        $r = apply_late_fees_for_property($pdo, (int)$pid);
        $totalAdded   += $r['added'];
        $totalSkipped += $r['skipped'];
        $grandTotal    = bcadd($grandTotal, $r['fee_total'], 2);
        if ($r['added'] > 0) {
            $perProperty[] = $r;
        }
    }

    log_action(
        $pdo, $user_id, 'APPLY_LATE_FEES',
        "Applied {$totalAdded} late fee row(s) totalling PHP {$grandTotal} across " . count($propIds) . " properties."
    );

    return [
        'status'  => 'success',
        'message' => "Applied {$totalAdded} late fee(s) totalling PHP {$grandTotal}.",
        'data'    => [
            'added'         => $totalAdded,
            'skipped'       => $totalSkipped,
            'fee_total'     => $grandTotal,
            'property_count'=> count($propIds),
            'per_property'  => $perProperty,
        ],
    ];
}

/**
 * Backfill all missing monthly arrears for a single property from its
 * buyers_acceptance_date up to (and including) the current billing period.
 *
 * Called automatically after a homeowner is registered via the wizard so
 * arrears appear immediately without a manual "Generate Arrears" step.
 *
 * @return array{status: string, message: string, data: array}
 */
function handle_backfill_arrears_for_property(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $propertyId = (int)($data['property_id'] ?? 0);
    if ($propertyId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'property_id is required.'];
    }

    $result = backfill_arrears_for_property($pdo, $propertyId, $user_id);
    return $result;
}

/**
 * Internal helper: backfill arrears for one property.  Idempotent — already
 * existing rows are skipped.  Safe to call from anywhere (no auth check).
 *
 * @return array{status: string, message: string, data: array{generated:int, skipped:int, note?:?string}}
 */
function backfill_arrears_for_property(PDO $pdo, int $propertyId, int $user_id = 0, ?string $today_iso = null): array
{
    // Load property
    $propStmt = $pdo->prepare(
        "SELECT lot_area, buyers_acceptance_date, consolidated_with_id FROM properties WHERE id = ?"
    );
    $propStmt->execute([$propertyId]);
    $prop = $propStmt->fetch(PDO::FETCH_ASSOC);
    if (!$prop) {
        return ['status' => 'error', 'message' => 'Property not found.', 'data' => ['generated' => 0, 'skipped' => 0]];
    }

    // Skip consolidated secondary lots
    if (!empty($prop['consolidated_with_id']) && (int)$prop['consolidated_with_id'] > 0) {
        return ['status' => 'success', 'message' => 'Skipped: consolidated secondary lot.', 'data' => ['generated' => 0, 'skipped' => 0]];
    }

    $bad = $prop['buyers_acceptance_date'] ?? '';
    if (empty($bad) || $bad === '0000-00-00') {
        return ['status' => 'success', 'message' => 'No acceptance date — nothing to backfill.', 'data' => ['generated' => 0, 'skipped' => 0]];
    }

    try {
        $duesProduct = get_active_dues_product($pdo);
    } catch (\RuntimeException $e) {
        return ['status' => 'error', 'message' => 'Billing rate is not configured.', 'data' => ['generated' => 0, 'skipped' => 0]];
    }
    $isFlat = ($duesProduct['pricing_type'] === 'fixed');

    if (!$isFlat && (float)($prop['lot_area'] ?? 0) <= 0) {
        return ['status' => 'success', 'message' => 'Skipped: per-sqm pricing but lot_area is 0.', 'data' => ['generated' => 0, 'skipped' => 0]];
    }

    // Which months are owed today comes from the same planner the add-lot generator and the preview use:
    // first month = the acceptance month (never before the HOA's billing start), last month = the month the
    // HOA's billing rule says is being billed now. Pro-rating of the first month follows the Settings toggle.
    $plan = plan_dues_months($pdo, $duesProduct, (float)($prop['lot_area'] ?? 0), (string)$bad, $today_iso);

    // Only an existing DUES row counts: a fine or penalty row for the same month must not hide the dues.
    $chkStmt = $pdo->prepare("SELECT COUNT(*) FROM arrears WHERE property_id = ? AND month = ? AND year = ? AND type = 'dues'");
    $insStmt = $pdo->prepare("INSERT INTO arrears (property_id, month, year, amount, status, type, notes) VALUES (?, ?, ?, ?, 'unpaid', 'dues', ?)");

    $generated = 0;
    $skipped   = 0;
    foreach ($plan['rows'] as $row) {
        $chkStmt->execute([$propertyId, $row['month'], $row['year']]);
        if ((int)$chkStmt->fetchColumn() > 0) {
            $skipped++;
        } else {
            $insStmt->execute([$propertyId, $row['month'], $row['year'], $row['amount'], $row['notes']]);
            $generated++;
        }
    }

    if ($generated > 0 && $user_id > 0) {
        log_action(
            $pdo, $user_id, 'BACKFILL_ARREARS',
            "Backfilled arrears for property {$propertyId}: {$generated} generated, {$skipped} skipped."
        );
        gsheets_queue_sync($pdo, $user_id, 'arrears', null, 'bulk');
    }

    // Apply any applicable late fees on the newly created arrears
    if ($generated > 0) {
        apply_late_fees_for_property($pdo, $propertyId);
    }

    // Newly-backfilled months can be earlier than arrears already marked 'paid',
    // shifting FIFO application of existing payments — resync so the cached
    // status column (read by the POS/New Payment modal) stays consistent.
    if ($generated > 0 && function_exists('sync_arrear_statuses')) {
        sync_arrear_statuses($pdo, $propertyId);
    }

    $note = null;
    if ($plan['rows'] === []) {
        // Nothing is due yet under the HOA's billing rule: say so, and why.
        $note = billing_rule_not_yet_message($plan);
        $msg  = 'No dues are billed yet.' . ($note ? ' ' . $note : '');
    } elseif ($generated > 0) {
        $msg = "Backfilled {$generated} month(s) of arrears.";
    } else {
        $msg = "All arrears already up to date ({$skipped} month(s) already existed).";
    }

    return [
        'status'  => 'success',
        'message' => $msg,
        'data'    => ['generated' => $generated, 'skipped' => $skipped, 'note' => $note],
    ];
}
