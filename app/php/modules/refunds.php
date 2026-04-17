<?php
declare(strict_types=1);

/**
 * Refunds module.
 *
 * Bond refund processing with journal entry integration.
 */

/**
 * Get all refunds.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_all_refunds(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT r.*, p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name
         FROM refunds r
         JOIN properties p ON r.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         ORDER BY r.created_at DESC"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Get refund data grouped by property with refundable calculations.
 *
 * Groups bond payments by property, calculates refundable amounts using bond_types table,
 * and tracks refund/forfeiture dispositions.
 *
 * @return array{status: string, data: array}
 */
function handle_get_refund_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = isset($data['property_id']) ? (int)$data['property_id'] : null;

    // Get bond types for fee calculations
    $btStmt = $pdo->query("SELECT * FROM bond_types WHERE is_active = 1");
    $bondTypes = [];
    foreach ($btStmt->fetchAll(PDO::FETCH_ASSOC) as $bt) {
        $bondTypes[$bt['code']] = $bt;
    }

    // Get bond payments with refund/forfeiture status
    $sql = "SELECT pay.id, pay.property_id, pay.amount, pay.payment_date, pay.description,
                   pay.bond_type_code, p.block, p.lot,
                   CONCAT(o.last_name, ', ', o.first_name) AS owner_name,
                   (SELECT COALESCE(SUM(r2.amount), 0)
                    FROM refunds r2 WHERE r2.payment_id = pay.id AND r2.type = 'refund') AS total_refunded,
                   (SELECT COALESCE(SUM(r3.amount), 0)
                    FROM refunds r3 WHERE r3.payment_id = pay.id AND r3.type = 'forfeiture') AS total_forfeited
            FROM payments pay
            JOIN properties p ON pay.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id
            WHERE pay.category = 'bond'";
    $params = [];
    if ($propertyId) {
        $sql .= " AND pay.property_id = ?";
        $params[] = $propertyId;
    }
    $sql .= " ORDER BY p.block, p.lot, pay.payment_date";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $bondPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Group by property and calculate refundable amounts
    $grouped = [];
    foreach ($bondPayments as $bp) {
        $pid = $bp['property_id'];
        if (!isset($grouped[$pid])) {
            $grouped[$pid] = [
                'property_id' => $pid,
                'block'       => $bp['block'],
                'lot'         => $bp['lot'],
                'owner_name'  => $bp['owner_name'],
                'bonds'       => [],
            ];
        }

        $paid     = (float)$bp['amount'];
        $refunded = (float)$bp['total_refunded'];
        $forfeited = (float)$bp['total_forfeited'];
        $nonRefFee = 0;

        $btCode = $bp['bond_type_code'] ?? '';
        if (isset($bondTypes[$btCode]) && !empty($bondTypes[$btCode]['non_refundable_fee'])) {
            $nonRefFee = (float)$bondTypes[$btCode]['non_refundable_fee'];
        }

        $refundable = max(0, $paid - $nonRefFee - $refunded - $forfeited);

        $grouped[$pid]['bonds'][] = [
            'payment_id'      => $bp['id'],
            'amount_paid'     => $bp['amount'],
            'payment_date'    => $bp['payment_date'],
            'bond_type_code'  => $btCode,
            'description'     => $bp['description'],
            'non_refundable'  => number_format($nonRefFee, 2, '.', ''),
            'total_refunded'  => $bp['total_refunded'],
            'total_forfeited' => $bp['total_forfeited'],
            'refundable'      => number_format($refundable, 2, '.', ''),
        ];
    }

    return ['status' => 'success', 'data' => array_values($grouped)];
}

/**
 * Process a refund with journal entry.
 *
 * @return array{status: string, message: string, refund_id?: int}
 */
function handle_process_refund(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $paymentId = (int)($data['payment_id'] ?? 0);
    $amount    = $data['amount'] ?? '0.00';
    $reason    = $data['reason'] ?? '';
    $refDate   = $data['refund_date'] ?? date('Y-m-d');

    if (!$paymentId || !is_numeric($amount) || bccomp($amount, '0', 2) <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment ID and valid amount are required.'];
    }

    // Get payment details
    $payStmt = $pdo->prepare("SELECT * FROM payments WHERE id = ?");
    $payStmt->execute([$paymentId]);
    $payment = $payStmt->fetch(PDO::FETCH_ASSOC);
    if (!$payment) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment not found.'];
    }

    // Calculate max refundable
    $alreadyRefunded = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE payment_id = ? AND type = 'refund'"
    );
    $alreadyRefunded->execute([$paymentId]);
    $totalRefunded = $alreadyRefunded->fetchColumn();

    $paid        = (float)$payment['amount'];
    $nonRefFee   = 0;
    $btCode      = $payment['bond_type_code'] ?? '';
    if (!empty($btCode)) {
        $bt = $pdo->prepare("SELECT non_refundable_fee FROM bond_types WHERE code = ?");
        $bt->execute([$btCode]);
        $nonRefFee = (float)($bt->fetchColumn() ?: 0);
    }

    $maxRefundable = $paid - $nonRefFee - (float)$totalRefunded;
    if (bccomp($amount, (string)$maxRefundable, 2) > 0) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => "Amount exceeds refundable balance of PHP " . number_format($maxRefundable, 2) . ".",
        ];
    }

    $pdo->beginTransaction();
    try {
        // Insert refund record
        $pdo->prepare(
            "INSERT INTO refunds (payment_id, property_id, amount, type, reason, refund_date, processed_by)
             VALUES (?, ?, ?, 'refund', ?, ?, ?)"
        )->execute([$paymentId, $payment['property_id'], $amount, $reason, $refDate, $user_id]);
        $refundId = (int)$pdo->lastInsertId();

        // Auto journal entry: DR Bonds Payable, CR Cash
        if (function_exists('create_auto_journal_entry')) {
            create_auto_journal_entry($pdo, [
                'date'        => $refDate,
                'description' => "Bond refund for payment #{$paymentId}",
                'entries'     => [
                    ['account_code' => '2100', 'debit' => $amount, 'credit' => '0.00'],  // Bonds Payable
                    ['account_code' => '1000', 'debit' => '0.00', 'credit' => $amount],  // Cash
                ],
            ], $user_id);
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
 * Update a refund record.
 *
 * @return array{status: string, message: string}
 */
function handle_update_refund(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $refundId = (int)($data['id'] ?? 0);
    $status   = $data['status'] ?? null;
    $notes    = $data['notes'] ?? null;

    $setClauses = [];
    $params     = [];
    if ($status !== null) {
        $setClauses[] = "status = ?";
        $params[]     = $status;
    }
    if ($notes !== null) {
        $setClauses[] = "notes = ?";
        $params[]     = $notes;
    }

    if (empty($setClauses)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Nothing to update.'];
    }

    $params[] = $refundId;
    $pdo->prepare("UPDATE refunds SET " . implode(', ', $setClauses) . " WHERE id = ?")->execute($params);
    log_action($pdo, $user_id, 'REFUND_UPDATE', "Updated refund #{$refundId}");

    return ['status' => 'success', 'message' => 'Refund updated.'];
}
