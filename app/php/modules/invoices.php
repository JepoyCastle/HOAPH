<?php
declare(strict_types=1);

/**
 * Invoices Module
 *
 * Handles: Invoice CRUD, status transitions, payment application/removal, summary.
 */

// ── Helpers ──────────────────────────────────────────────────────────────────

/**
 * Generate next invoice number: INV-{YEAR}-{NNNN}
 *
 * Atomic via INSERT ... ON DUPLICATE KEY UPDATE so concurrent callers always
 * get a unique counter and a missing settings row is auto-created instead of
 * silently no-op'ing (which previously made every invoice reuse INV-YEAR-0001).
 */
function generate_invoice_number(PDO $pdo): string {
    $year = date('Y');

    // Seed counter from MAX existing invoice number for this year so we never
    // collide with rows already in the table (legacy data + any test runs).
    $maxStmt = $pdo->prepare(
        "SELECT MAX(CAST(SUBSTRING_INDEX(invoice_number, '-', -1) AS UNSIGNED))
           FROM invoices WHERE invoice_number LIKE ?"
    );
    $maxStmt->execute(["INV-{$year}-%"]);
    $maxExisting = (int)$maxStmt->fetchColumn();

    // Atomic upsert: bump by 1 OR seed to (max+1) if larger than current.
    $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value)
         VALUES ('invoice_counter', ?)
         ON DUPLICATE KEY UPDATE setting_value = GREATEST(
             CAST(setting_value AS UNSIGNED) + 1,
             CAST(VALUES(setting_value) AS UNSIGNED)
         )"
    )->execute([(string)($maxExisting + 1)]);

    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'invoice_counter'");
    $stmt->execute();
    $counter = (int)$stmt->fetchColumn();
    if ($counter < 1) {
        $counter = $maxExisting + 1;
    }
    return 'INV-' . $year . '-' . str_pad((string)$counter, 4, '0', STR_PAD_LEFT);
}

/**
 * Wave 5 Phase 1 dual-write: ensure an invoice document exists for an arrear.
 *
 * Creates invoices + invoice_items linked via invoice_items.arrear_id.
 * Idempotent — if an invoice_item already exists for that arrear_id, returns
 * the existing invoice id without creating duplicates.
 *
 * Transaction policy:
 *   - If the caller already has an open transaction, participate (no nested tx).
 *     On failure: log and return null — do NOT roll back the outer transaction.
 *   - Otherwise: best-effort own short transaction (invoice + item atomic).
 *
 * Invoice failure must never undo a successfully inserted arrear.
 *
 * @param array $arrearRow Keys: id, property_id, amount, month, year;
 *                         optional: type, notes, status
 * @return int|null Invoice id, or null on skip/failure
 */
function ensure_invoice_for_arrear(PDO $pdo, array $arrearRow, int $user_id = 0): ?int
{
    $arrear_id   = (int)($arrearRow['id'] ?? 0);
    $property_id = (int)($arrearRow['property_id'] ?? 0);
    if ($arrear_id <= 0 || $property_id <= 0) {
        return null;
    }

    $amount = bcadd(str_replace(',', '', (string)($arrearRow['amount'] ?? '0')), '0', 2);
    if (bccomp($amount, '0.01', 2) < 0) {
        return null;
    }

    $month = (int)($arrearRow['month'] ?? 0);
    $year  = (int)($arrearRow['year'] ?? 0);
    if ($month < 1 || $month > 12 || $year < 1900) {
        return null;
    }

    $type = strtolower(trim((string)($arrearRow['type'] ?? 'dues')));
    if ($type === '') {
        $type = 'dues';
    }

    $item_type = match ($type) {
        'dues'    => 'dues',
        'penalty' => 'penalty',
        'fine'    => 'fee',
        default   => 'other',
    };
    // source enum: auto_dues|manual|product_service|auto_recurring — system generators use auto_dues
    $source = 'auto_dues';

    $period_start = sprintf('%04d-%02d-01', $year, $month);
    $period_end   = date('Y-m-t', mktime(12, 0, 0, $month, 1, $year));
    $issue_date   = date('Y-m-d');

    $due_day = 15;
    try {
        if (function_exists('get_setting')) {
            $due_day = (int)(get_setting($pdo, 'mod_invoices_due_day') ?: '15');
        }
    } catch (\Throwable $e) {
        $due_day = 15;
    }
    $due_day = max(1, min(31, $due_day));
    $lastDay = (int)date('t', mktime(12, 0, 0, $month, 1, $year));
    $due_date = sprintf('%04d-%02d-%02d', $year, $month, min($due_day, $lastDay));

    $monthLabel = date('F Y', mktime(12, 0, 0, $month, 1, $year));
    $notes = trim((string)($arrearRow['notes'] ?? ''));
    $description = match ($type) {
        'dues'    => "Monthly Dues - {$monthLabel}",
        'penalty' => $notes !== '' ? $notes : "Late fee - {$monthLabel}",
        'fine'    => $notes !== '' ? $notes : "Violation fine - {$monthLabel}",
        default   => $notes !== '' ? $notes : "Charge - {$monthLabel}",
    };

    $needs_own_tx = !$pdo->inTransaction();
    if ($needs_own_tx) {
        $pdo->beginTransaction();
    }

    try {
        // Idempotency: one invoice line per arrear
        $existStmt = $pdo->prepare(
            "SELECT invoice_id FROM invoice_items WHERE arrear_id = ? LIMIT 1"
        );
        $existStmt->execute([$arrear_id]);
        $existingInv = $existStmt->fetchColumn();
        if ($existingInv !== false && (int)$existingInv > 0) {
            if ($needs_own_tx) {
                $pdo->commit();
            }
            return (int)$existingInv;
        }

        $prop_stmt = $pdo->prepare("SELECT owner_id FROM properties WHERE id = ?");
        $prop_stmt->execute([$property_id]);
        $owner_id = $prop_stmt->fetchColumn();
        $owner_id = ($owner_id !== false && $owner_id !== null) ? (int)$owner_id : null;

        $product_service_id = null;
        if ($type === 'dues' && function_exists('get_active_dues_product')) {
            try {
                $duesProduct = get_active_dues_product($pdo);
                $product_service_id = !empty($duesProduct['id']) ? (int)$duesProduct['id'] : null;
            } catch (\Throwable $e) {
                // Catalog optional for dual-write — invoice still created
            }
        }

        $invoice_number = generate_invoice_number($pdo);
        $created_by = $user_id > 0 ? $user_id : null;

        $invStmt = $pdo->prepare(
            "INSERT INTO invoices
             (invoice_number, property_id, owner_id, issue_date, due_date,
              period_start, period_end,
              subtotal, discount_amount, penalty_amount,
              total_amount, amount_paid, balance_due,
              status, source, notes, created_by, sent_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, 0, ?, 'sent', ?, ?, ?, NOW())"
        );
        $invStmt->execute([
            $invoice_number,
            $property_id,
            $owner_id,
            $issue_date,
            $due_date,
            $period_start,
            $period_end,
            $amount,
            $amount,
            $amount,
            $source,
            $notes !== '' ? $notes : null,
            $created_by,
        ]);
        $invoice_id = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO invoice_items
             (invoice_id, product_service_id, arrear_id, description, item_type,
              quantity, unit_price, amount, sort_order)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?, 0)"
        )->execute([
            $invoice_id,
            $product_service_id,
            $arrear_id,
            $description,
            $item_type,
            $amount,
            $amount,
        ]);

        if ($needs_own_tx) {
            $pdo->commit();
        }
        return $invoice_id;
    } catch (\Throwable $e) {
        if ($needs_own_tx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Participating in an outer tx: do not roll back — arrear must survive.
        error_log(
            '[ensure_invoice_for_arrear] failed for arrear_id=' . $arrear_id
            . ': ' . $e->getMessage()
        );
        return null;
    }
}

/**
 * Wave 5 phase 3 — ensure every open (unpaid/partial) arrear has an invoice doc.
 * Idempotent via ensure_invoice_for_arrear. Does not flip SOA/portal readers.
 *
 * @return array{created:int,skipped:int,failed:int,details:list<array>}
 */
function backfill_invoices_for_open_arrears(PDO $pdo, ?int $property_id = null, int $user_id = 0): array
{
    $sql = "SELECT a.id, a.property_id, a.amount, a.month, a.year, a.type, a.notes, a.status
            FROM arrears a
            LEFT JOIN invoice_items ii ON ii.arrear_id = a.id
            WHERE a.status IN ('unpaid', 'partial')
              AND ii.id IS NULL";
    $params = [];
    if ($property_id !== null && $property_id > 0) {
        $sql .= " AND a.property_id = ?";
        $params[] = $property_id;
    }
    $sql .= " ORDER BY a.property_id ASC, a.year ASC, a.month ASC, a.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $created = 0;
    $skipped = 0;
    $failed  = 0;
    $details = [];

    foreach ($rows as $row) {
        $invId = ensure_invoice_for_arrear($pdo, $row, $user_id);
        if ($invId !== null && $invId > 0) {
            $created++;
            $details[] = ['arrear_id' => (int)$row['id'], 'invoice_id' => $invId, 'ok' => true];
        } elseif (bccomp(bcadd((string)($row['amount'] ?? '0'), '0', 2), '0.01', 2) < 0) {
            $skipped++;
        } else {
            // ensure returned null — either already linked (race) or hard fail
            $exists = $pdo->prepare("SELECT invoice_id FROM invoice_items WHERE arrear_id = ? LIMIT 1");
            $exists->execute([(int)$row['id']]);
            if ((int)$exists->fetchColumn() > 0) {
                $skipped++;
            } else {
                $failed++;
                $details[] = ['arrear_id' => (int)$row['id'], 'ok' => false];
            }
        }
    }

    return [
        'created' => $created,
        'skipped' => $skipped,
        'failed'  => $failed,
        'details' => $details,
    ];
}

function handle_backfill_invoices_for_open_arrears(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id = isset($data['property_id']) ? (int)$data['property_id'] : null;
    if ($property_id !== null && $property_id <= 0) {
        $property_id = null;
    }
    $result = backfill_invoices_for_open_arrears($pdo, $property_id, $user_id);
    return [
        'status'  => 'success',
        'message' => sprintf(
            'Invoice backfill: %d created, %d skipped, %d failed.',
            $result['created'],
            $result['skipped'],
            $result['failed']
        ),
        'data'    => $result,
    ];
}

/** @return list<string> */
function invoice_history_mode_values(): array
{
    return ['from_now_on', 'leave_as_is', 'backfill'];
}

function get_invoice_history_mode(PDO $pdo): string
{
    $raw = '';
    try {
        $val = get_setting($pdo, 'invoice_history_mode');
        $raw = is_string($val) ? $val : '';
    } catch (\Throwable $e) {
        $raw = '';
    }
    $raw = strtolower(trim($raw));
    return in_array($raw, invoice_history_mode_values(), true) ? $raw : 'from_now_on';
}

function set_invoice_history_mode(PDO $pdo, string $mode): void
{
    $mode = strtolower(trim($mode));
    if (!in_array($mode, invoice_history_mode_values(), true)) {
        throw new \InvalidArgumentException('Invalid invoice history mode.');
    }
    $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('invoice_history_mode', ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    )->execute([$mode]);
}

/**
 * Best-effort: ensure invoice docs for arrears missing them (any status), then
 * FIFO-map historical monthly_dues payments onto those invoices.
 * Does not change arrears amounts/status. Arrears+FIFO remain source of truth.
 *
 * @return array{
 *   dry_run:bool,
 *   docs_created:int,
 *   links_created:int,
 *   amount_linked:string,
 *   properties:int,
 *   skipped_payments:int,
 *   details:list<array>
 * }
 */
function backfill_historical_dues_payment_links(
    PDO $pdo,
    int $user_id = 0,
    bool $dry_run = true,
    ?int $property_id = null
): array {
    // 1) Ensure invoice docs for any arrear (open or paid) missing a line
    $docSql = "SELECT a.id, a.property_id, a.amount, a.month, a.year, a.type, a.notes, a.status
               FROM arrears a
               LEFT JOIN invoice_items ii ON ii.arrear_id = a.id
               WHERE ii.id IS NULL
                 AND a.type IN ('dues', 'penalty', 'fine')
                 AND a.amount >= 0.01";
    $docParams = [];
    if ($property_id !== null && $property_id > 0) {
        $docSql .= " AND a.property_id = ?";
        $docParams[] = $property_id;
    }
    $docStmt = $pdo->prepare($docSql);
    $docStmt->execute($docParams);
    $missingDocs = $docStmt->fetchAll(PDO::FETCH_ASSOC);

    $docsCreated = 0;
    if (!$dry_run) {
        foreach ($missingDocs as $row) {
            if (ensure_invoice_for_arrear($pdo, $row, $user_id)) {
                $docsCreated++;
            }
        }
    } else {
        $docsCreated = count($missingDocs);
    }

    // 2) Properties with dues history
    $propSql = "SELECT DISTINCT property_id FROM payments WHERE payment_type = 'monthly_dues'";
    $propParams = [];
    if ($property_id !== null && $property_id > 0) {
        $propSql .= " AND property_id = ?";
        $propParams[] = $property_id;
    }
    $propSql .= " ORDER BY property_id ASC";
    $propStmt = $pdo->prepare($propSql);
    $propStmt->execute($propParams);
    $propertyIds = array_map('intval', $propStmt->fetchAll(PDO::FETCH_COLUMN));

    $linksCreated = 0;
    $amountLinked = '0.00';
    $skippedPayments = 0;
    $details = [];
    $maxDetails = 100;

    $arrearStmt = $pdo->prepare(
        "SELECT a.id, a.amount, a.month, a.year, a.type, a.notes, a.status,
                ii.invoice_id
         FROM arrears a
         LEFT JOIN invoice_items ii ON ii.arrear_id = a.id
         WHERE a.property_id = ?
           AND a.type IN ('dues', 'penalty')
         ORDER BY a.year ASC, a.month ASC,
                  FIELD(a.type, 'penalty', 'dues') ASC, a.id ASC"
    );
    $payStmt = $pdo->prepare(
        "SELECT id, amount, payment_date
         FROM payments
         WHERE property_id = ? AND payment_type = 'monthly_dues'
         ORDER BY payment_date ASC, id ASC"
    );
    $appliedOnInv = $pdo->prepare(
        "SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE invoice_id = ?"
    );
    $appliedOnPay = $pdo->prepare(
        "SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE payment_id = ?"
    );

    foreach ($propertyIds as $pid) {
        $arrearStmt->execute([$pid]);
        $arrears = $arrearStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($arrears === []) {
            continue;
        }

        // Remaining charge per arrear after existing invoice_payments
        $remaining = [];
        $invoiceByArrear = [];
        foreach ($arrears as $a) {
            $aid = (int)$a['id'];
            $invId = (int)($a['invoice_id'] ?? 0);
            $charge = bcadd(str_replace(',', '', (string)($a['amount'] ?? '0')), '0', 2);
            if ($invId <= 0 && !$dry_run) {
                $invId = (int)(ensure_invoice_for_arrear($pdo, $a, $user_id) ?: 0);
            }
            if ($invId <= 0 && $dry_run && $charge >= 0.01) {
                // Doc would be created in apply pass — treat full charge as open for preview
                $remaining[$aid] = $charge;
                $invoiceByArrear[$aid] = 0;
                continue;
            }
            if ($invId <= 0) {
                continue;
            }
            $invoiceByArrear[$aid] = $invId;
            $appliedOnInv->execute([$invId]);
            $already = bcadd((string)$appliedOnInv->fetchColumn(), '0', 2);
            $rem = bcsub($charge, $already, 2);
            if (bccomp($rem, '0.01', 2) >= 0) {
                $remaining[$aid] = $rem;
            }
        }

        $payStmt->execute([$pid]);
        $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);
        $attemptedPairs = [];

        foreach ($payments as $pay) {
            $paymentId = (int)$pay['id'];
            $payAmt = bcadd(str_replace(',', '', (string)$pay['amount']), '0', 2);
            $appliedOnPay->execute([$paymentId]);
            $alreadyPay = bcadd((string)$appliedOnPay->fetchColumn(), '0', 2);
            $payLeft = bcsub($payAmt, $alreadyPay, 2);
            if (bccomp($payLeft, '0.01', 2) < 0) {
                $skippedPayments++;
                continue;
            }

            foreach ($remaining as $aid => $rem) {
                if (bccomp($payLeft, '0.01', 2) < 0) {
                    break;
                }
                if (bccomp($rem, '0.01', 2) < 0) {
                    continue;
                }
                $applyAmt = bccomp($payLeft, $rem, 2) < 0 ? $payLeft : $rem;
                $invId = (int)($invoiceByArrear[$aid] ?? 0);
                $pairKey = $paymentId . ':' . $invId . ':' . $aid;
                if (isset($attemptedPairs[$pairKey])) {
                    continue;
                }
                $attemptedPairs[$pairKey] = true;

                if ($dry_run) {
                    $linksCreated++;
                    $amountLinked = bcadd($amountLinked, $applyAmt, 2);
                    if (count($details) < $maxDetails) {
                        $details[] = [
                            'property_id' => $pid,
                            'payment_id'  => $paymentId,
                            'arrear_id'   => $aid,
                            'invoice_id'  => $invId,
                            'amount'      => $applyAmt,
                        ];
                    }
                    $remaining[$aid] = bcsub($rem, $applyAmt, 2);
                    $payLeft = bcsub($payLeft, $applyAmt, 2);
                    continue;
                }

                if ($invId <= 0) {
                    continue;
                }
                $core = apply_payment_to_invoice_core($pdo, $invId, $paymentId, $applyAmt, $user_id);
                if ($core === null || !empty($core['skipped'])) {
                    continue;
                }
                $linksCreated++;
                $amountLinked = bcadd($amountLinked, $applyAmt, 2);
                if (count($details) < $maxDetails) {
                    $details[] = [
                        'property_id' => $pid,
                        'payment_id'  => $paymentId,
                        'arrear_id'   => $aid,
                        'invoice_id'  => $invId,
                        'amount'      => $applyAmt,
                    ];
                }
                $remaining[$aid] = bcsub($rem, $applyAmt, 2);
                $payLeft = bcsub($payLeft, $applyAmt, 2);
            }
        }
    }

    return [
        'dry_run'          => $dry_run,
        'docs_created'     => $docsCreated,
        'links_created'    => $linksCreated,
        'amount_linked'    => $amountLinked,
        'properties'       => count($propertyIds),
        'skipped_payments' => $skippedPayments,
        'details'          => $details,
    ];
}

function handle_get_invoice_history_preference(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $mode = get_invoice_history_mode($pdo);
    $appliedAt = '';
    try {
        $v = get_setting($pdo, 'invoice_history_backfill_at');
        $appliedAt = is_string($v) ? $v : '';
    } catch (\Throwable $e) {
        $appliedAt = '';
    }
    return [
        'status' => 'success',
        'data'   => [
            'mode'        => $mode,
            'default'     => 'from_now_on',
            'options'     => invoice_history_mode_values(),
            'backfill_at' => $appliedAt !== '' && $appliedAt !== false ? $appliedAt : null,
        ],
    ];
}

function handle_save_invoice_history_preference(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $mode = strtolower(trim((string)($data['mode'] ?? '')));
    if (!in_array($mode, invoice_history_mode_values(), true)) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Choose from_now_on, leave_as_is, or backfill.',
        ];
    }

    set_invoice_history_mode($pdo, $mode);

    $dryRun = !empty($data['dry_run']);
    $apply  = !empty($data['apply_backfill']);
    $propertyId = isset($data['property_id']) ? (int)$data['property_id'] : null;
    if ($propertyId !== null && $propertyId <= 0) {
        $propertyId = null;
    }

    $backfill = null;
    if ($mode === 'backfill' && ($apply || $dryRun)) {
        $backfill = backfill_historical_dues_payment_links(
            $pdo,
            $user_id,
            $dryRun || !$apply,
            $propertyId
        );
        if ($apply && !$dryRun) {
            $pdo->prepare(
                "INSERT INTO settings (setting_key, setting_value) VALUES ('invoice_history_backfill_at', ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            )->execute([date('Y-m-d H:i:s')]);
        }
    }

    $msg = 'Invoice history preference saved: ' . $mode . '.';
    if ($backfill !== null) {
        $msg .= $backfill['dry_run']
            ? sprintf(
                ' Preview: ~%d invoice docs, ~%d payment links (₱%s).',
                $backfill['docs_created'],
                $backfill['links_created'],
                $backfill['amount_linked']
            )
            : sprintf(
                ' Applied: %d invoice docs, %d payment links (₱%s).',
                $backfill['docs_created'],
                $backfill['links_created'],
                $backfill['amount_linked']
            );
    }

    return [
        'status'  => 'success',
        'message' => $msg,
        'data'    => [
            'mode'     => $mode,
            'backfill' => $backfill,
        ],
    ];
}

// ── Get Invoices ─────────────────────────────────────────────────────────────

function handle_get_invoices(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $sql = "SELECT i.*,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                p.block, p.lot,
                o.first_name AS owner_first_name, o.last_name AS owner_last_name, o.email AS owner_email,
                uc.first_name AS creator_first_name, uc.last_name AS creator_last_name
            FROM invoices i
            JOIN properties p ON i.property_id = p.id
            LEFT JOIN owners o ON i.owner_id = o.id
            LEFT JOIN users uc ON i.created_by = uc.id";

    $where = [];
    $params = [];

    $filters = array_merge($_GET, $data);

    if (!empty($filters['status']) && $filters['status'] !== 'all') {
        $where[] = "i.status = ?";
        $params[] = $filters['status'];
    }
    if (!empty($filters['source']) && $filters['source'] !== 'all') {
        $where[] = "i.source = ?";
        $params[] = $filters['source'];
    }
    if (!empty($filters['property_id'])) {
        $where[] = "i.property_id = ?";
        $params[] = (int)$filters['property_id'];
    }
    $filterYear  = (!empty($filters['year']) && is_numeric($filters['year'])) ? (int)$filters['year'] : 0;
    $filterMonth = (!empty($filters['month']) && is_numeric($filters['month'])) ? (int)$filters['month'] : 0;
    if ($filterYear && $filterMonth) {
        [$issueFrom, $issueTo] = hoa_month_range($filterYear, $filterMonth);
        $where[] = "i.issue_date >= ? AND i.issue_date < ?";
        $params[] = $issueFrom;
        $params[] = $issueTo;
    } elseif ($filterYear) {
        [$issueFrom, $issueTo] = hoa_year_range($filterYear);
        $where[] = "i.issue_date >= ? AND i.issue_date < ?";
        $params[] = $issueFrom;
        $params[] = $issueTo;
    } elseif ($filterMonth) {
        $where[] = "MONTH(i.issue_date) = ?";
        $params[] = $filterMonth;
    }
    if (!empty($filters['search'])) {
        $where[] = "(i.invoice_number LIKE ? OR o.first_name LIKE ? OR o.last_name LIKE ? OR p.block LIKE ?)";
        $term = '%' . $filters['search'] . '%';
        array_push($params, $term, $term, $term, $term);
    }

    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }
    $sql .= " ORDER BY i.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Get Invoice Detail ───────────────────────────────────────────────────────

function handle_get_invoice_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $invoice_id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if ($invoice_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invoice ID is required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT i.*,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                p.block, p.lot, p.lot_area,
                o.first_name AS owner_first_name, o.last_name AS owner_last_name,
                o.email AS owner_email, o.phone AS owner_phone,
                uc.first_name AS creator_first_name, uc.last_name AS creator_last_name
         FROM invoices i
         JOIN properties p ON i.property_id = p.id
         LEFT JOIN owners o ON i.owner_id = o.id
         LEFT JOIN users uc ON i.created_by = uc.id
         WHERE i.id = ?"
    );
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invoice not found.'];
    }

    // Line items
    $item_stmt = $pdo->prepare(
        "SELECT ii.*, ps.name AS product_name, ps.code AS product_code
         FROM invoice_items ii
         LEFT JOIN products_services ps ON ii.product_service_id = ps.id
         WHERE ii.invoice_id = ?
         ORDER BY ii.sort_order, ii.id"
    );
    $item_stmt->execute([$invoice_id]);
    $invoice['items'] = $item_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Linked payments
    $pay_stmt = $pdo->prepare(
        "SELECT ip.*, pay.or_number, pay.payment_date, pay.payment_type,
                pay.amount AS payment_amount, pay.receipt_type
         FROM invoice_payments ip
         JOIN payments pay ON ip.payment_id = pay.id
         WHERE ip.invoice_id = ?
         ORDER BY ip.applied_at"
    );
    $pay_stmt->execute([$invoice_id]);
    $invoice['payments'] = $pay_stmt->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $invoice];
}

// ── Get Invoice Summary ──────────────────────────────────────────────────────

function handle_get_invoice_summary(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->prepare(
        "SELECT status, COUNT(*) AS cnt,
                COALESCE(SUM(balance_due), 0) AS total_balance,
                COALESCE(SUM(amount_paid), 0) AS total_paid
         FROM invoices GROUP BY status"
    );
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stats = [
        'total' => 0, 'draft' => 0, 'sent' => 0, 'overdue' => 0,
        'partial' => 0, 'paid' => 0, 'total_outstanding' => 0.0, 'total_collected' => 0.0,
    ];
    $outstanding_statuses = ['sent', 'overdue', 'partial', 'viewed'];

    foreach ($rows as $r) {
        $s = $r['status'];
        if (!in_array($s, ['void', 'cancelled'], true)) {
            $stats['total'] += (int)$r['cnt'];
        }
        if (isset($stats[$s])) {
            $stats[$s] = (int)$r['cnt'];
        }
        if (in_array($s, $outstanding_statuses, true)) {
            $stats['total_outstanding'] += (float)$r['total_balance'];
        }
        // Collected total must include money received on partial (and any other)
        // invoices, not just fully-paid ones; accumulate every group's amount_paid.
        if (!in_array($s, ['void', 'cancelled'], true)) {
            $stats['total_collected'] += (float)$r['total_paid'];
        }
    }

    return ['status' => 'success', 'data' => $stats];
}

// ── Save Invoice ─────────────────────────────────────────────────────────────

function handle_save_invoice(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = !empty($data['id']) ? (int)$data['id'] : 0;
    $property_id = (int)($data['property_id'] ?? 0);
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property is required.'];
    }

    $issue_date = trim($data['issue_date'] ?? date('Y-m-d'));
    $due_date   = trim($data['due_date'] ?? '');
    if (empty($due_date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Due date is required.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $issue_date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid issue date format.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due_date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid due date format.'];
    }
    if (!empty($data['period_start']) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['period_start'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid period start date format.'];
    }
    if (!empty($data['period_end']) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['period_end'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid period end date format.'];
    }

    $source = $data['source'] ?? 'manual';
    $notes  = trim($data['notes'] ?? '');
    $status = $data['status'] ?? 'draft';

    $prop_stmt = $pdo->prepare("SELECT owner_id FROM properties WHERE id = ?");
    $prop_stmt->execute([$property_id]);
    $owner_id = $prop_stmt->fetchColumn() ?: null;

    $items = $data['items'] ?? [];
    if (empty($items)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'At least one line item is required.'];
    }

    $subtotal = 0.0;
    foreach ($items as &$item) {
        $qty   = (float)($item['quantity'] ?? 1);
        $price = (float)($item['unit_price'] ?? 0);
        $item['amount'] = round($qty * $price, 2);
        $subtotal += $item['amount'];
    }
    unset($item);

    $discount_amount = (float)($data['discount_amount'] ?? 0);
    $penalty_amount  = (float)($data['penalty_amount'] ?? 0);
    $total_amount    = round($subtotal - $discount_amount + $penalty_amount, 2);

    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $check_stmt = $pdo->prepare("SELECT status FROM invoices WHERE id = ?");
            $check_stmt->execute([$id]);
            $existing_status = $check_stmt->fetchColumn();
            if (!in_array($existing_status, ['draft', 'sent', 'overdue'], true)) {
                throw new \Exception("Cannot edit invoice with status '{$existing_status}'.");
            }

            $paid_stmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE invoice_id = ?"
            );
            $paid_stmt->execute([$id]);
            $amount_paid = (float)$paid_stmt->fetchColumn();
            $balance_due = round($total_amount - $amount_paid, 2);

            // Editing an already-issued invoice must not silently un-issue it. When
            // the request omits a status (or the UI, which lacks an 'overdue' option,
            // sends 'draft'), preserve the existing sent/overdue state instead of
            // downgrading to draft — which would drop sent_at semantics and make the
            // collectible invoice deletable.
            if ($status === 'draft' && in_array($existing_status, ['sent', 'overdue'], true)) {
                $status = $existing_status;
            }

            if ($status !== 'void' && $status !== 'cancelled') {
                if ($amount_paid >= $total_amount && $total_amount > 0) {
                    $status = 'paid';
                } elseif ($amount_paid > 0 && $amount_paid < $total_amount) {
                    $status = 'partial';
                }
            }

            $stmt = $pdo->prepare(
                "UPDATE invoices SET
                 property_id = ?, owner_id = ?, issue_date = ?, due_date = ?,
                 period_start = ?, period_end = ?,
                 subtotal = ?, discount_amount = ?, penalty_amount = ?,
                 total_amount = ?, amount_paid = ?, balance_due = ?,
                 status = ?, source = ?, notes = ?, updated_by = ?
                 WHERE id = ?"
            );
            $stmt->execute([
                $property_id, $owner_id, $issue_date, $due_date,
                $data['period_start'] ?? null, $data['period_end'] ?? null,
                $subtotal, $discount_amount, $penalty_amount,
                $total_amount, $amount_paid, $balance_due,
                $status, $source, $notes, $user_id, $id,
            ]);

            $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$id]);
        } else {
            $invoice_number = generate_invoice_number($pdo);
            $balance_due = $total_amount;

            $stmt = $pdo->prepare(
                "INSERT INTO invoices
                 (invoice_number, property_id, owner_id, issue_date, due_date,
                  period_start, period_end,
                  subtotal, discount_amount, penalty_amount,
                  total_amount, amount_paid, balance_due,
                  status, source, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $invoice_number, $property_id, $owner_id, $issue_date, $due_date,
                $data['period_start'] ?? null, $data['period_end'] ?? null,
                $subtotal, $discount_amount, $penalty_amount,
                $total_amount, $balance_due,
                $status, $source, $notes, $user_id,
            ]);
            $id = (int)$pdo->lastInsertId();
        }

        // Insert line items
        $item_stmt = $pdo->prepare(
            "INSERT INTO invoice_items
             (invoice_id, product_service_id, arrear_id, description, item_type,
              quantity, unit_price, amount, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $sort = 0;
        foreach ($items as $item) {
            $item_stmt->execute([
                $id,
                !empty($item['product_service_id']) ? (int)$item['product_service_id'] : null,
                !empty($item['arrear_id']) ? (int)$item['arrear_id'] : null,
                trim($item['description'] ?? 'Item'),
                $item['item_type'] ?? 'other',
                (float)($item['quantity'] ?? 1),
                (float)($item['unit_price'] ?? 0),
                (float)($item['amount'] ?? 0),
                $sort++,
            ]);
        }

        $num_stmt = $pdo->prepare("SELECT invoice_number FROM invoices WHERE id = ?");
        $num_stmt->execute([$id]);
        $actual_number = $num_stmt->fetchColumn();

        $pdo->commit();
        return ['status' => 'success', 'id' => $id, 'invoice_number' => $actual_number];
    } catch (\Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ── Delete Invoice ───────────────────────────────────────────────────────────

function handle_delete_invoice(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $invoice_id = (int)($data['id'] ?? 0);
    if ($invoice_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invoice ID is required.'];
    }

    $stmt = $pdo->prepare("SELECT status FROM invoices WHERE id = ?");
    $stmt->execute([$invoice_id]);
    $status = $stmt->fetchColumn();
    if (!$status) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invoice not found.'];
    }
    if ($status !== 'draft') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Only draft invoices can be deleted. Void the invoice instead.'];
    }

    $pay_check = $pdo->prepare("SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = ?");
    $pay_check->execute([$invoice_id]);
    if ($pay_check->fetchColumn() > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot delete invoice with linked payments.'];
    }

    $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$invoice_id]);
    $pdo->prepare("DELETE FROM invoices WHERE id = ?")->execute([$invoice_id]);

    return ['status' => 'success', 'message' => 'Invoice deleted.'];
}

// ── Update Invoice Status ────────────────────────────────────────────────────

function handle_update_invoice_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $invoice_id = (int)($data['id'] ?? 0);
    $new_status = $data['status'] ?? '';
    $reason     = trim($data['reason'] ?? '');

    $allowed = ['draft', 'sent', 'void', 'cancelled'];
    if (!in_array($new_status, $allowed, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => "Invalid status: {$new_status}"];
    }

    $stmt = $pdo->prepare("SELECT status FROM invoices WHERE id = ?");
    $stmt->execute([$invoice_id]);
    $current = $stmt->fetchColumn();
    if (!$current) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invoice not found.'];
    }

    $valid_transitions = [
        'draft'   => ['sent', 'void', 'cancelled'],
        'sent'    => ['void', 'cancelled'],
        'overdue' => ['void', 'cancelled'],
        'partial' => ['void'],
        'viewed'  => ['void', 'cancelled'],
    ];
    if (!isset($valid_transitions[$current]) || !in_array($new_status, $valid_transitions[$current], true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => "Cannot change status from '{$current}' to '{$new_status}'."];
    }

    $updates = ["status = ?", "updated_by = ?"];
    $params  = [$new_status, $user_id];

    if ($new_status === 'sent') {
        $updates[] = "sent_at = NOW()";
    } elseif ($new_status === 'void') {
        $updates[] = "voided_at = NOW()";
        $updates[] = "voided_by = ?";
        $updates[] = "void_reason = ?";
        $params[] = $user_id;
        $params[] = $reason;
    }
    $params[] = $invoice_id;

    $sql = "UPDATE invoices SET " . implode(', ', $updates) . " WHERE id = ?";
    $pdo->prepare($sql)->execute($params);

    return ['status' => 'success', 'message' => 'Invoice status updated.'];
}

// ── Apply Payment to Invoice ─────────────────────────────────────────────────

/**
 * Core H6 apply — no HTTP status codes, no forced outer transaction.
 * When $pdo is already in a transaction (POS), participate; otherwise own a short tx.
 *
 * Idempotent on (invoice_id, payment_id): returns existing link without adding.
 * Caps amount with bcmath: min(requested, invoice remaining, payment unallocated).
 *
 * @return array{status:string,new_status?:string,amount_paid?:float,balance_due?:float,skipped?:bool,message?:string}|null
 *         null on hard failure (logged by caller); array always on soft skip/success
 */
function apply_payment_to_invoice_core(
    PDO $pdo,
    int $invoice_id,
    int $payment_id,
    string $amount,
    int $user_id
): ?array {
    $amount = bcadd(str_replace(',', '', $amount), '0', 2);
    if (bccomp($amount, '0.01', 2) < 0) {
        return ['status' => 'error', 'message' => 'Payment amount must be positive.'];
    }
    if ($invoice_id <= 0 || $payment_id <= 0) {
        return ['status' => 'error', 'message' => 'Invoice and payment ids are required.'];
    }

    $inv = $pdo->prepare("SELECT total_amount, amount_paid, status FROM invoices WHERE id = ?");
    $inv->execute([$invoice_id]);
    $invoice = $inv->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        return ['status' => 'error', 'message' => 'Invoice not found.'];
    }
    if (in_array($invoice['status'], ['void', 'cancelled', 'paid'], true)) {
        return ['status' => 'error', 'message' => "Cannot apply payment to a {$invoice['status']} invoice.", 'skipped' => true];
    }

    $pay_check = $pdo->prepare("SELECT amount FROM payments WHERE id = ?");
    $pay_check->execute([$payment_id]);
    $paymentAmountRaw = $pay_check->fetchColumn();
    if ($paymentAmountRaw === false) {
        return ['status' => 'error', 'message' => 'Payment not found.'];
    }
    $paymentAmount = bcadd(str_replace(',', '', (string)$paymentAmountRaw), '0', 2);

    $dup_check = $pdo->prepare("SELECT id FROM invoice_payments WHERE invoice_id = ? AND payment_id = ?");
    $dup_check->execute([$invoice_id, $payment_id]);
    if ($dup_check->fetchColumn()) {
        return [
            'status'  => 'success',
            'skipped' => true,
            'message' => 'Already linked.',
        ];
    }

    $invoiceRemaining = bcsub(
        bcadd((string)$invoice['total_amount'], '0', 2),
        bcadd((string)$invoice['amount_paid'], '0', 2),
        2
    );
    $allocStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE payment_id = ?");
    $allocStmt->execute([$payment_id]);
    $alreadyAllocated = bcadd((string)$allocStmt->fetchColumn(), '0', 2);
    $paymentRemaining = bcsub($paymentAmount, $alreadyAllocated, 2);
    $maxApplicable = $invoiceRemaining;
    if (bccomp($paymentRemaining, $maxApplicable, 2) < 0) {
        $maxApplicable = $paymentRemaining;
    }
    if (bccomp($maxApplicable, '0.01', 2) < 0) {
        return ['status' => 'error', 'message' => 'Nothing to apply.', 'skipped' => true];
    }
    if (bccomp($amount, $maxApplicable, 2) > 0) {
        $amount = $maxApplicable;
    }

    $needs_own_tx = !$pdo->inTransaction();
    if ($needs_own_tx) {
        $pdo->beginTransaction();
    }

    try {
        $lock = $pdo->prepare("SELECT total_amount, amount_paid, status FROM invoices WHERE id = ? FOR UPDATE");
        $lock->execute([$invoice_id]);
        $lockedInvoice = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$lockedInvoice) {
            if ($needs_own_tx) {
                $pdo->rollBack();
            }
            return ['status' => 'error', 'message' => 'Invoice not found.'];
        }
        if (in_array($lockedInvoice['status'], ['void', 'cancelled', 'paid'], true)) {
            if ($needs_own_tx) {
                $pdo->rollBack();
            }
            return ['status' => 'error', 'message' => "Cannot apply payment to a {$lockedInvoice['status']} invoice.", 'skipped' => true];
        }

        $dup_recheck = $pdo->prepare("SELECT id FROM invoice_payments WHERE invoice_id = ? AND payment_id = ?");
        $dup_recheck->execute([$invoice_id, $payment_id]);
        if ($dup_recheck->fetchColumn()) {
            if ($needs_own_tx) {
                $pdo->rollBack();
            }
            return ['status' => 'success', 'skipped' => true, 'message' => 'Already linked.'];
        }

        $invoiceRemaining = bcsub(
            bcadd((string)$lockedInvoice['total_amount'], '0', 2),
            bcadd((string)$lockedInvoice['amount_paid'], '0', 2),
            2
        );
        $allocRecheck = $pdo->prepare("SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE payment_id = ?");
        $allocRecheck->execute([$payment_id]);
        $paymentRemaining = bcsub($paymentAmount, bcadd((string)$allocRecheck->fetchColumn(), '0', 2), 2);
        $maxApplicable = $invoiceRemaining;
        if (bccomp($paymentRemaining, $maxApplicable, 2) < 0) {
            $maxApplicable = $paymentRemaining;
        }
        if (bccomp($maxApplicable, '0.01', 2) < 0) {
            if ($needs_own_tx) {
                $pdo->rollBack();
            }
            return ['status' => 'error', 'message' => 'Nothing to apply.', 'skipped' => true];
        }
        if (bccomp($amount, $maxApplicable, 2) > 0) {
            $amount = $maxApplicable;
        }

        $stmt = $pdo->prepare(
            "INSERT INTO invoice_payments (invoice_id, payment_id, amount_applied, applied_by)
             VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$invoice_id, $payment_id, $amount, $user_id]);

        $total_paid_stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE invoice_id = ?"
        );
        $total_paid_stmt->execute([$invoice_id]);
        $new_amount_paid = bcadd((string)$total_paid_stmt->fetchColumn(), '0', 2);
        $new_balance = bcsub(bcadd((string)$lockedInvoice['total_amount'], '0', 2), $new_amount_paid, 2);
        if (bccomp($new_balance, '0', 2) < 0) {
            $new_balance = '0.00';
        }
        $new_status = (bccomp($new_balance, '0.01', 2) <= 0) ? 'paid' : 'partial';

        $paid_at_sql = ($new_status === 'paid') ? 'NOW()' : 'paid_at';
        $upd = $pdo->prepare(
            "UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ?, paid_at = {$paid_at_sql}
             WHERE id = ?"
        );
        $upd->execute([(float)$new_amount_paid, (float)$new_balance, $new_status, $invoice_id]);

        if ($needs_own_tx) {
            $pdo->commit();
        }

        return [
            'status'      => 'success',
            'new_status'  => $new_status,
            'amount_paid' => (float)$new_amount_paid,
            'balance_due' => (float)$new_balance,
        ];
    } catch (\Throwable $e) {
        if ($needs_own_tx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[apply_payment_to_invoice_core] ' . $e->getMessage());
        return null;
    }
}

/**
 * Wave 5 phase 2 — allocate a monthly_dues payment across invoices linked by arrear_id.
 * Lazy-creates missing invoice docs via ensure_invoice_for_arrear.
 *
 * @param list<array{arrear_id:int,amount:string}> $allocations
 */
function allocate_dues_payment_to_invoices(PDO $pdo, int $payment_id, array $allocations, int $user_id): void
{
    if ($payment_id <= 0 || $allocations === []) {
        return;
    }

    foreach ($allocations as $alloc) {
        $arrear_id = (int)($alloc['arrear_id'] ?? 0);
        $amount    = bcadd(str_replace(',', '', (string)($alloc['amount'] ?? '0')), '0', 2);
        if ($arrear_id <= 0 || bccomp($amount, '0.01', 2) < 0) {
            continue;
        }

        try {
            $linkStmt = $pdo->prepare(
                "SELECT invoice_id FROM invoice_items WHERE arrear_id = ? LIMIT 1"
            );
            $linkStmt->execute([$arrear_id]);
            $invoice_id = (int)($linkStmt->fetchColumn() ?: 0);

            if ($invoice_id <= 0) {
                $aStmt = $pdo->prepare(
                    "SELECT id, property_id, amount, month, year, type, notes, status
                     FROM arrears WHERE id = ?"
                );
                $aStmt->execute([$arrear_id]);
                $arrear = $aStmt->fetch(PDO::FETCH_ASSOC);
                if ($arrear) {
                    $invoice_id = (int)(ensure_invoice_for_arrear($pdo, $arrear, $user_id) ?: 0);
                }
            }

            if ($invoice_id <= 0) {
                continue;
            }

            apply_payment_to_invoice_core($pdo, $invoice_id, $payment_id, $amount, $user_id);
        } catch (\Throwable $e) {
            error_log('[allocate_dues_payment_to_invoices] arrear ' . $arrear_id . ': ' . $e->getMessage());
        }
    }
}

function handle_apply_payment_to_invoice(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $invoice_id     = (int)($data['invoice_id'] ?? 0);
    $payment_id     = (int)($data['payment_id'] ?? 0);
    $amount_applied = bcadd(str_replace(',', '', (string)($data['amount_applied'] ?? '0')), '0', 2);

    if (bccomp($amount_applied, '0.01', 2) < 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment amount must be positive.'];
    }

    // Pre-check for HTTP-friendly messages (core also re-validates under lock)
    $inv = $pdo->prepare("SELECT total_amount, amount_paid, status FROM invoices WHERE id = ?");
    $inv->execute([$invoice_id]);
    $invoice = $inv->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invoice not found.'];
    }
    if (in_array($invoice['status'], ['void', 'cancelled', 'paid'], true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => "Cannot apply payment to a {$invoice['status']} invoice."];
    }

    $pay_check = $pdo->prepare("SELECT amount FROM payments WHERE id = ?");
    $pay_check->execute([$payment_id]);
    $paymentAmount = $pay_check->fetchColumn();
    if ($paymentAmount === false) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment not found.'];
    }

    $dup_check = $pdo->prepare("SELECT id FROM invoice_payments WHERE invoice_id = ? AND payment_id = ?");
    $dup_check->execute([$invoice_id, $payment_id]);
    if ($dup_check->fetchColumn()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This payment is already linked to this invoice.'];
    }

    $invoiceRemaining = round((float)$invoice['total_amount'] - (float)$invoice['amount_paid'], 2);
    $allocStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE payment_id = ?");
    $allocStmt->execute([$payment_id]);
    $paymentRemaining = round((float)$paymentAmount - (float)$allocStmt->fetchColumn(), 2);
    $maxApplicable = min($invoiceRemaining, $paymentRemaining);
    if ($maxApplicable <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Nothing to apply — the invoice is already settled or this payment is fully allocated.'];
    }
    if ((float)$amount_applied > $maxApplicable + 0.001) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Amount exceeds the applicable maximum of PHP '
            . number_format($maxApplicable, 2) . ' (invoice balance PHP ' . number_format($invoiceRemaining, 2)
            . ', unallocated payment PHP ' . number_format($paymentRemaining, 2) . ').'];
    }

    $result = apply_payment_to_invoice_core($pdo, $invoice_id, $payment_id, $amount_applied, $user_id);
    if ($result === null) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to apply payment to invoice.'];
    }
    if (($result['status'] ?? '') !== 'success') {
        if (!empty($result['skipped']) && str_contains((string)($result['message'] ?? ''), 'Already')) {
            http_response_code(409);
        } else {
            http_response_code(400);
        }
        return ['status' => 'error', 'message' => $result['message'] ?? 'Apply failed.'];
    }
    if (!empty($result['skipped'])) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This payment is already linked to this invoice.'];
    }

    return [
        'status'      => 'success',
        'new_status'  => $result['new_status'] ?? null,
        'amount_paid' => $result['amount_paid'] ?? null,
        'balance_due' => $result['balance_due'] ?? null,
    ];
}

// ── Remove Payment from Invoice ──────────────────────────────────────────────

function handle_remove_payment_from_invoice(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $invoice_payment_id = (int)($data['invoice_payment_id'] ?? 0);
    if ($invoice_payment_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invoice payment ID is required.'];
    }

    $link = $pdo->prepare("SELECT invoice_id, amount_applied FROM invoice_payments WHERE id = ?");
    $link->execute([$invoice_payment_id]);
    $row = $link->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment link not found.'];
    }

    $invoice_id = (int)$row['invoice_id'];

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM invoice_payments WHERE id = ?")->execute([$invoice_payment_id]);

        $total_paid_stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE invoice_id = ?"
        );
        $total_paid_stmt->execute([$invoice_id]);
        $new_amount_paid = (float)$total_paid_stmt->fetchColumn();

        $inv = $pdo->prepare("SELECT total_amount FROM invoices WHERE id = ?");
        $inv->execute([$invoice_id]);
        $total = (float)$inv->fetchColumn();
        $new_balance = round($total - $new_amount_paid, 2);

        $new_status = 'sent';
        if ($new_amount_paid > 0 && $new_balance > 0.01) {
            $new_status = 'partial';
        } elseif ($new_balance <= 0.01 && $total > 0) {
            $new_status = 'paid';
        }

        $paid_at_sql = ($new_status === 'paid') ? 'paid_at' : 'NULL';
        $pdo->prepare(
            "UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ?, paid_at = {$paid_at_sql}
             WHERE id = ?"
        )->execute([$new_amount_paid, max(0, $new_balance), $new_status, $invoice_id]);

        $pdo->commit();
        return ['status' => 'success', 'message' => 'Payment removed from invoice.'];
    } catch (\Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}
