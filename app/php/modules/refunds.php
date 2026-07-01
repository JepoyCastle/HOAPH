<?php
declare(strict_types=1);

/**
 * Refunds module.
 *
 * Bond refund processing with journal entry integration.
 */

/**
 * Get all individual refund records (admin view).
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_all_refunds(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT r.id, r.payment_id, r.property_id, r.refund_amount, r.type,
                r.refund_date, r.notes,
                p.block, p.lot,
                o.first_name, o.last_name,
                pay.payment_type, pay.amount AS original_amount,
                u.username AS processed_by_username
         FROM refunds r
         JOIN properties p ON r.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         LEFT JOIN payments pay ON r.payment_id = pay.id
         LEFT JOIN users u ON r.processed_by_user_id = u.id
         ORDER BY r.refund_date DESC"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Get refund data grouped by property with refundable calculations.
 *
 * Returns flat array of bond summaries per property for the refunds page.
 *
 * @return array{status: string, data: array}
 */
function handle_get_refund_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = isset($data['property_id']) ? (int)$data['property_id'] : null;

    // Get bond NR fees from products_services for non-refundable fee lookup
    $btStmt = $pdo->query(
        "SELECT LOWER(REPLACE(code, 'BOND_NR_', '')) AS bond_code, unit_amount AS non_refundable_amount
         FROM products_services WHERE code IN ('BOND_NR_INTERIOR', 'BOND_NR_EXTERIOR') AND status = 'active'"
    );
    $bondTypes = [];
    foreach ($btStmt->fetchAll(PDO::FETCH_ASSOC) as $bt) {
        $bondTypes[$bt['bond_code']] = (string)$bt['non_refundable_amount'];
    }

    // Get bond payments grouped by property
    $sql = "SELECT pay.id, pay.property_id, pay.amount, pay.payment_date,
                   pay.payment_type, p.block, p.lot,
                   o.first_name, o.last_name,
                   (SELECT COALESCE(SUM(r2.refund_amount), 0)
                    FROM refunds r2 WHERE r2.payment_id = pay.id AND r2.type = 'refund') AS total_refunded,
                   (SELECT COALESCE(SUM(r3.refund_amount), 0)
                    FROM refunds r3 WHERE r3.payment_id = pay.id AND r3.type = 'forfeiture') AS total_forfeited
            FROM payments pay
            JOIN properties p ON pay.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id
            WHERE pay.payment_type LIKE 'construction_bond%'";
    $params = [];
    if ($propertyId) {
        $sql .= " AND pay.property_id = ?";
        $params[] = $propertyId;
    }
    $sql .= " ORDER BY p.block, p.lot, pay.payment_date";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $bondPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Group by property and aggregate
    $grouped = [];
    foreach ($bondPayments as $bp) {
        $pid = $bp['property_id'];
        if (!isset($grouped[$pid])) {
            // Derive bond type from payment_type
            $bondType = 'Interior';
            if (stripos($bp['payment_type'], 'exterior') !== false) {
                $bondType = 'Exterior';
            }

            // Look up non-refundable fee
            $nonRefFee = $bondTypes['interior'] ?? '0.00';
            if ($bondType === 'Exterior') {
                $nonRefFee = $bondTypes['exterior'] ?? '0.00';
            }

            $grouped[$pid] = [
                'property_id'        => (int)$pid,
                'block'              => $bp['block'],
                'lot'                => $bp['lot'],
                'first_name'         => $bp['first_name'] ?? '',
                'last_name'          => $bp['last_name'] ?? '',
                'bond_type'          => $bondType,
                'original_amount'    => '0.00',
                'non_refundable_fee' => $nonRefFee,
                'total_refunded'     => '0.00',
                'total_forfeited'    => '0.00',
                'first_payment_date' => $bp['payment_date'],
                'primary_payment_id' => (int)$bp['id'],
            ];
        }

        $grouped[$pid]['original_amount'] = bcadd($grouped[$pid]['original_amount'], (string)$bp['amount'], 2);
        $grouped[$pid]['total_refunded']  = bcadd($grouped[$pid]['total_refunded'], (string)$bp['total_refunded'], 2);
        $grouped[$pid]['total_forfeited'] = bcadd($grouped[$pid]['total_forfeited'], (string)$bp['total_forfeited'], 2);
    }

    // Calculate balance and disposition
    $result = [];
    foreach ($grouped as $item) {
        $balance = bcsub(
            bcsub(
                bcsub($item['original_amount'], $item['non_refundable_fee'], 2),
                $item['total_refunded'],
                2
            ),
            $item['total_forfeited'],
            2
        );
        $item['balance'] = bccomp($balance, '0.00', 2) < 0 ? '0.00' : $balance;

        // Determine disposition
        if (bccomp($item['total_forfeited'], '0.00', 2) > 0) {
            $item['disposition'] = 'forfeited';
        } elseif (bccomp($item['total_refunded'], '0.00', 2) > 0 && bccomp($item['balance'], '0.01', 2) < 0) {
            $item['disposition'] = 'refunded';
        } elseif (bccomp($item['total_refunded'], '0.00', 2) > 0) {
            $item['disposition'] = 'partial';
        } else {
            $item['disposition'] = 'pending';
        }

        // Format currency values (already strings from bcmath)
        unset($item['total_forfeited']);

        $result[] = $item;
    }

    return ['status' => 'success', 'data' => $result];
}

/**
 * Process a refund with journal entry.
 *
 * @return array{status: string, message: string, refund_id?: int}
 */
function handle_process_refund(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $paymentId = (int)($data['payment_id'] ?? $data['primary_payment_id'] ?? 0);
    $amount    = $data['amount'] ?? $data['refund_amount'] ?? '0.00';
    $reason    = trim((string)($data['reason'] ?? $data['notes'] ?? ''));
    $refDate   = $data['refund_date'] ?? date('Y-m-d');

    if (!$paymentId || !is_numeric($amount) || bccomp($amount, '0', 2) <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment ID and valid amount are required.'];
    }

    // Validate date format (Y-m-d)
    $dateObj = \DateTimeImmutable::createFromFormat('Y-m-d', $refDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $refDate) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid refund date format. Expected YYYY-MM-DD.'];
    }

    // Get payment details
    $payStmt = $pdo->prepare("SELECT * FROM payments WHERE id = ?");
    $payStmt->execute([$paymentId]);
    $payment = $payStmt->fetch(PDO::FETCH_ASSOC);
    if (!$payment) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment not found.'];
    }

    // ── Module-setting enforcement (bond refunds only) ───────────────────────
    $isBondPayment = stripos((string)($payment['payment_type'] ?? ''), 'bond') !== false;
    if ($isBondPayment) {
        // Look up the most recent permit for this property to check inspection
        // status and completion date.
        $permitStmt = $pdo->prepare(
            "SELECT id, status, completion_inspected, completion_inspected_at,
                    actual_end_date, estimated_end_date
             FROM construction_permits
             WHERE property_id = ?
             ORDER BY id DESC LIMIT 1"
        );
        $permitStmt->execute([(int)$payment['property_id']]);
        $permit = $permitStmt->fetch(PDO::FETCH_ASSOC);

        // mod_bonds_inspection_required — refuse refund unless final
        // inspection has been logged for the permit.
        $inspectionRequired = get_setting($pdo, 'mod_bonds_inspection_required') === '1';
        if ($inspectionRequired) {
            $passed = $permit && (int)($permit['completion_inspected'] ?? 0) === 1;
            if (!$passed) {
                http_response_code(400);
                return [
                    'status'  => 'error',
                    'message' => 'Final inspection has not been logged for this property\'s construction permit. Refunds require inspection per the configured policy.',
                ];
            }
        }

        // mod_bonds_refund_after_days — enforce a cooling-off window after
        // permit completion before bond may be refunded.
        $waitDays = (int)(get_setting($pdo, 'mod_bonds_refund_after_days') ?: 0);
        if ($waitDays > 0 && $permit) {
            $completedOn = $permit['actual_end_date']
                        ?? $permit['completion_inspected_at']
                        ?? null;
            if ($completedOn) {
                $completedTs   = strtotime((string)$completedOn);
                $eligibleTs    = $completedTs + ($waitDays * 86400);
                $refundTs      = strtotime($refDate);
                if ($refundTs && $refundTs < $eligibleTs) {
                    $eligibleDate = date('Y-m-d', $eligibleTs);
                    http_response_code(400);
                    return [
                        'status'  => 'error',
                        'message' => "Bond refund is not yet eligible. The configured cooling-off window is {$waitDays} day(s); refundable on or after {$eligibleDate}.",
                    ];
                }
            }
        }
    }

    // Calculate max refundable using bcmath
    $alreadyRefunded = $pdo->prepare(
        "SELECT COALESCE(SUM(refund_amount), 0) FROM refunds WHERE payment_id = ? AND type = 'refund'"
    );
    $alreadyRefunded->execute([$paymentId]);
    $totalRefunded = (string)$alreadyRefunded->fetchColumn();

    // H7: forfeitures also draw down the same bond and MUST reduce the refundable
    // balance — otherwise forfeited funds get paid out a second time as a refund.
    $forfeitStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(refund_amount), 0) FROM refunds WHERE payment_id = ? AND type = 'forfeiture'"
    );
    $forfeitStmt->execute([$paymentId]);
    $totalForfeited = (string)$forfeitStmt->fetchColumn();

    $paid      = (string)$payment['amount'];
    $nonRefFee = '0.00';

    // Look up non-refundable fee based on bond type from products_services
    $bondTypeCode = 'interior';
    if (stripos($payment['payment_type'] ?? '', 'exterior') !== false) {
        $bondTypeCode = 'exterior';
    }
    $nrProductCode = $bondTypeCode === 'exterior' ? 'BOND_NR_EXTERIOR' : 'BOND_NR_INTERIOR';
    $bt = $pdo->prepare("SELECT unit_amount FROM products_services WHERE code = ? AND status = 'active'");
    $bt->execute([$nrProductCode]);
    $nonRefFeeResult = $bt->fetchColumn();
    if ($nonRefFeeResult !== false) {
        $nonRefFee = (string)$nonRefFeeResult;
    }

    $maxRefundable = bcsub(bcsub(bcsub($paid, $nonRefFee, 2), $totalRefunded, 2), $totalForfeited, 2);
    if (bccomp((string)$amount, $maxRefundable, 2) > 0) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => "Amount exceeds refundable balance of PHP " . number_format((float)$maxRefundable, 2) . ".",
        ];
    }

    $pdo->beginTransaction();
    try {
        // Insert refund record
        $pdo->prepare(
            "INSERT INTO refunds (payment_id, property_id, refund_amount, type, notes, refund_date, processed_by_user_id)
             VALUES (?, ?, ?, 'refund', ?, ?, ?)"
        )->execute([$paymentId, $payment['property_id'], $amount, $reason, $refDate, $user_id]);
        $refundId = (int)$pdo->lastInsertId();

        // Auto journal entry: DR Bonds Payable, CR Cash
        if (function_exists('create_auto_journal_entry')) {
            try {
                // Look up account IDs for Refundable Bonds Payable and Cash
                $bondsAcct = $pdo->query("SELECT id FROM chart_of_accounts WHERE code = '2200' LIMIT 1")->fetchColumn();
                $cashAcct  = $pdo->query("SELECT id FROM chart_of_accounts WHERE code = '1100' LIMIT 1")->fetchColumn();
                if ($bondsAcct && $cashAcct) {
                    create_auto_journal_entry(
                        $pdo,
                        'refund',
                        $refundId,
                        $refDate,
                        "Bond refund for payment #{$paymentId}",
                        null,
                        [
                            ['account_id' => (int)$bondsAcct, 'debit' => $amount, 'credit' => '0.00', 'description' => 'Bonds Payable - refund'],
                            ['account_id' => (int)$cashAcct,  'debit' => '0.00', 'credit' => $amount, 'description' => 'Cash - bond refund'],
                        ],
                        $user_id
                    );
                }
            } catch (\Exception $e) {
                error_log("Auto-JE skipped for refund #{$refundId}: " . $e->getMessage());
            }
        }

        $pdo->commit();
        log_action($pdo, $user_id, 'REFUND_PROCESS', "Processed refund of PHP {$amount} for payment #{$paymentId}");

        return ['status' => 'success', 'message' => 'Refund processed.', 'refund_id' => $refundId];
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log("Refund processing error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to process refund.'];
    }
}

/**
 * Update a refund record (notes or type/disposition).
 *
 * @return array{status: string, message: string}
 */
function handle_update_refund(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $refundId = (int)($data['id'] ?? 0);
    if ($refundId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Valid refund ID is required.'];
    }

    $type  = isset($data['type']) ? trim((string)$data['type']) : null;
    $notes = isset($data['notes']) ? trim((string)$data['notes']) : null;

    // Validate type against allowed enum values
    $allowedTypes = ['refund', 'forfeiture'];
    if ($type !== null && !in_array($type, $allowedTypes, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid refund type. Allowed: refund, forfeiture.'];
    }

    $setClauses = [];
    $params     = [];
    if ($type !== null) {
        $setClauses[] = "type = ?";
        $params[]     = $type;
    }
    if ($notes !== null) {
        $setClauses[] = "notes = ?";
        $params[]     = $notes;
    }

    if (empty($setClauses)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Nothing to update.'];
    }

    // Verify refund exists before updating
    $exists = $pdo->prepare("SELECT id FROM refunds WHERE id = ?");
    $exists->execute([$refundId]);
    if (!$exists->fetch()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Refund record not found.'];
    }

    $params[] = $refundId;
    $pdo->prepare("UPDATE refunds SET " . implode(', ', $setClauses) . " WHERE id = ?")->execute($params);
    log_action($pdo, $user_id, 'REFUND_UPDATE', "Updated refund #{$refundId}");

    return ['status' => 'success', 'message' => 'Refund updated.'];
}
