<?php
declare(strict_types=1);

/**
 * Bonds module.
 *
 * Bond type management, bond receipts, and bond forfeiture processing.
 */

/**
 * List active bond types.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_list_bond_types(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $showAll = !empty($data['include_inactive']);
    $sql = "SELECT * FROM bond_types";
    if (!$showAll) {
        $sql .= " WHERE active = 1";
    }
    $sql .= " ORDER BY display_name ASC";
    $stmt = $pdo->query($sql);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert/update) a bond type.
 *
 * @return array{status: string, message: string}
 */
function handle_save_bond_type(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $id   = $data['id'] ?? null;
    $code = strtoupper(trim($data['code'] ?? ''));
    $name = trim($data['name'] ?? '');

    if (empty($code) || empty($name)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Code and name are required.'];
    }

    // Code uniqueness check
    $check = $pdo->prepare("SELECT id FROM bond_types WHERE code = ? AND id != ?");
    $check->execute([$code, $id ?: 0]);
    if ($check->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Bond type code already exists.'];
    }

    $amount        = $data['amount'] ?? '0.00';
    $nonRefundable = $data['non_refundable_fee'] ?? '0.00';
    $description   = $data['description'] ?? '';

    if (!is_numeric($amount) || !is_numeric($nonRefundable)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Amount and non-refundable fee must be numeric.'];
    }
    if (bccomp($nonRefundable, $amount, 2) > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Non-refundable fee cannot exceed the bond amount.'];
    }

    $params = [
        ':code'               => $code,
        ':name'               => $name,
        ':amount'             => $amount,
        ':non_refundable_fee' => $nonRefundable,
        ':description'        => $description,
    ];

    if ($id) {
        $params[':id'] = (int)$id;
        $pdo->prepare(
            "UPDATE bond_types SET code=:code, name=:name, amount=:amount,
             non_refundable_fee=:non_refundable_fee, description=:description WHERE id=:id"
        )->execute($params);
    } else {
        $pdo->prepare(
            "INSERT INTO bond_types (code, name, amount, non_refundable_fee, description)
             VALUES (:code, :name, :amount, :non_refundable_fee, :description)"
        )->execute($params);
    }

    log_action($pdo, $user_id, 'BOND_TYPE_SAVE', "Saved bond type: {$name} ({$code})");
    return ['status' => 'success', 'message' => 'Bond type saved.'];
}

/**
 * Delete a bond type (only if not in use).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_bond_type(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $id = (int)($data['id'] ?? 0);

    // Check if in use via payments
    $chk = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE bond_type_code = (SELECT code FROM bond_types WHERE id = ?)");
    $chk->execute([$id]);
    if ((int)$chk->fetchColumn() > 0) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot delete: bond type is referenced by existing payments. Deactivate it instead.'];
    }

    $pdo->prepare("DELETE FROM bond_types WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'BOND_TYPE_DELETE', "Deleted bond type ID: {$id}");
    return ['status' => 'success', 'message' => 'Bond type deleted.'];
}

/**
 * Toggle bond type active/inactive status.
 *
 * @return array{status: string, message: string}
 */
function handle_toggle_bond_type_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id     = (int)($data['id'] ?? 0);
    $active = !empty($data['is_active']) ? 1 : 0;
    $pdo->prepare("UPDATE bond_types SET active = ? WHERE id = ?")->execute([$active, $id]);
    log_action($pdo, $user_id, 'BOND_TYPE_TOGGLE', ($active ? 'Activated' : 'Deactivated') . " bond type ID: {$id}");
    return ['status' => 'success', 'message' => 'Bond type ' . ($active ? 'activated' : 'deactivated') . '.'];
}

/**
 * Get a bond receipt PDF.
 *
 * @return array{status: string, message: string}
 */
function handle_get_bond_receipt(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $paymentId = (int)($_GET['payment_id'] ?? $data['payment_id'] ?? 0);
    if (!$paymentId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment ID is required.'];
    }

    if (!function_exists('generate_bond_receipt_pdf')) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'PDF generator not available.'];
    }

    $stmt = $pdo->prepare("
        SELECT p.*, pr.block, pr.lot,
               CONCAT(o.first_name, ' ', o.last_name) AS owner_name
        FROM payments p
        JOIN properties pr ON p.property_id = pr.id
        LEFT JOIN owners o ON pr.owner_id = o.id
        WHERE p.id = ?
    ");
    $stmt->execute([$paymentId]);
    $paymentData = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$paymentData) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment not found.'];
    }

    $settings = get_all_settings($pdo);
    $pdfPath  = generate_bond_receipt_pdf($paymentData, $settings);

    if ($pdfPath && file_exists($pdfPath)) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . basename($pdfPath) . '"');
        readfile($pdfPath);
        unlink($pdfPath);
        exit;
    }

    http_response_code(500);
    return ['status' => 'error', 'message' => 'Failed to generate bond receipt PDF.'];
}

/**
 * Forfeit a bond with journal entry.
 *
 * Calculates non-refundable fee from bond_types, creates forfeiture refund record,
 * and auto-JE: DR Bonds Payable, CR Other Revenue.
 *
 * @return array{status: string, message: string, forfeiture_id?: int}
 */
function handle_forfeit_bond(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $paymentId = (int)($data['payment_id'] ?? 0);
    $reason    = $data['reason'] ?? 'Bond forfeiture';
    $forfDate  = $data['forfeiture_date'] ?? date('Y-m-d');

    if (!$paymentId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment ID is required.'];
    }

    // Get payment details
    $payStmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND category = 'bond'");
    $payStmt->execute([$paymentId]);
    $payment = $payStmt->fetch(PDO::FETCH_ASSOC);
    if (!$payment) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Bond payment not found.'];
    }

    // Calculate forfeiture amount from bond_types non_refundable_fee
    $bondAmount = (float)$payment['amount'];
    $nonRefFee  = 0;
    $btCode     = $payment['bond_type_code'] ?? '';

    if (!empty($btCode)) {
        $bt = $pdo->prepare("SELECT non_refundable_fee FROM bond_types WHERE code = ?");
        $bt->execute([$btCode]);
        $nonRefFee = (float)($bt->fetchColumn() ?: 0);
    }

    // Check already forfeited/refunded
    $existing = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE payment_id = ?"
    );
    $existing->execute([$paymentId]);
    $existingDispositions = (float)$existing->fetchColumn();

    $forfeitureAmount = max(0, $bondAmount - $existingDispositions);
    if ($forfeitureAmount <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No forfeitable amount remaining for this bond.'];
    }

    $pdo->beginTransaction();
    try {
        // Insert forfeiture record
        $pdo->prepare(
            "INSERT INTO refunds (payment_id, property_id, amount, type, reason, refund_date, processed_by)
             VALUES (?, ?, ?, 'forfeiture', ?, ?, ?)"
        )->execute([$paymentId, $payment['property_id'], $forfeitureAmount, $reason, $forfDate, $user_id]);
        $forfId = (int)$pdo->lastInsertId();

        // Auto JE: DR Bonds Payable, CR Other Revenue
        if (function_exists('create_auto_journal_entry')) {
            $forfAmountStr = number_format($forfeitureAmount, 2, '.', '');
            create_auto_journal_entry($pdo, [
                'date'        => $forfDate,
                'description' => "Bond forfeiture for payment #{$paymentId}",
                'entries'     => [
                    ['account_code' => '2100', 'debit' => $forfAmountStr, 'credit' => '0.00'],  // Bonds Payable
                    ['account_code' => '4900', 'debit' => '0.00', 'credit' => $forfAmountStr],  // Other Revenue
                ],
            ], $user_id);
        }

        $pdo->commit();
        log_action($pdo, $user_id, 'BOND_FORFEIT', "Forfeited bond PHP {$forfeitureAmount} for payment #{$paymentId}");

        return ['status' => 'success', 'message' => 'Bond forfeited.', 'forfeiture_id' => $forfId];
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log("Bond forfeiture error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to process forfeiture.'];
    }
}
