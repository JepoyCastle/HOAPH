<?php
declare(strict_types=1);

/**
 * Bonds module.
 *
 * Bond type management via products_services catalog, bond receipts,
 * and bond forfeiture processing.
 */

/**
 * List active bond types from products_services.
 *
 * Response shape preserved: {id, code, display_name, total_amount, non_refundable_amount, active}
 *
 * @return array{status: string, data: list<array>}
 */
function handle_list_bond_types(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $showAll = !empty($data['include_inactive']);
    $sql = "SELECT ps.id,
                   LOWER(REPLACE(ps.code, 'BOND_', '')) AS code,
                   ps.name AS display_name,
                   ps.unit_amount AS total_amount,
                   COALESCE(nr.unit_amount, 0.00) AS non_refundable_amount,
                   CASE ps.status WHEN 'active' THEN 1 ELSE 0 END AS active
            FROM products_services ps
            LEFT JOIN products_services nr
                ON nr.code = CONCAT('BOND_NR_', REPLACE(ps.code, 'BOND_', ''))
            WHERE ps.code IN ('BOND_INTERIOR', 'BOND_EXTERIOR')";
    if (!$showAll) {
        $sql .= " AND ps.status = 'active'";
    }
    $sql .= " ORDER BY ps.name ASC";
    $stmt = $pdo->query($sql);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (update) a bond type's pricing in products_services.
 *
 * Accepts code as 'interior'/'exterior' (legacy) or 'BOND_INTERIOR'/'BOND_EXTERIOR'.
 * Updates both the bond product and its companion NR fee product.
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
    $name = trim($data['name'] ?? $data['display_name'] ?? '');

    // Map legacy codes to product codes
    $codeMap = ['INTERIOR' => 'BOND_INTERIOR', 'EXTERIOR' => 'BOND_EXTERIOR'];
    $psCode = $codeMap[$code] ?? (str_starts_with($code, 'BOND_') ? $code : 'BOND_' . $code);

    if (empty($code) || empty($name)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Code and name are required.'];
    }

    $amount        = $data['amount'] ?? $data['total_amount'] ?? '0.00';
    $nonRefundable = $data['non_refundable_fee'] ?? $data['non_refundable_amount'] ?? '0.00';

    if (!is_numeric($amount) || !is_numeric($nonRefundable)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Amount and non-refundable fee must be numeric.'];
    }
    if (bccomp($nonRefundable, $amount, 2) > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Non-refundable fee cannot exceed the bond amount.'];
    }

    $pdo->beginTransaction();
    try {
        if ($id) {
            // Verify the ID is a bond product (category=bond excludes NR fees)
            $lookup = $pdo->prepare(
                "SELECT code FROM products_services WHERE id = ? AND category = 'bond'"
            );
            $lookup->execute([(int)$id]);
            $actualCode = $lookup->fetchColumn();
            if (!$actualCode) {
                $pdo->rollBack();
                http_response_code(404);
                return ['status' => 'error', 'message' => 'Bond type not found.'];
            }
            $pdo->prepare(
                "UPDATE products_services SET name = ?, unit_amount = ? WHERE id = ? AND category = 'bond'"
            )->execute([$name, $amount, (int)$id]);
            $psCode = $actualCode; // Derive NR code from actual DB record, not user input
        } else {
            // Update by code — category guard prevents NR fee manipulation
            $pdo->prepare(
                "UPDATE products_services SET name = ?, unit_amount = ? WHERE code = ? AND category = 'bond'"
            )->execute([$name, $amount, $psCode]);
        }

        // Also update the companion NR fee product (derived from verified code)
        $nrCode = str_replace('BOND_', 'BOND_NR_', $psCode);
        $pdo->prepare(
            "UPDATE products_services SET unit_amount = ? WHERE code = ?"
        )->execute([$nonRefundable, $nrCode]);

        $pdo->commit();
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log("Bond type save error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save bond type.'];
    }

    log_action($pdo, $user_id, 'BOND_TYPE_SAVE', "Saved bond type: {$name} ({$psCode})");
    return ['status' => 'success', 'message' => 'Bond type saved.'];
}

/**
 * Delete a bond type product (only if not in use).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_bond_type(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $id = (int)($data['id'] ?? 0);

    // Look up the product code (category=bond excludes NR fee products)
    $ps = $pdo->prepare("SELECT code FROM products_services WHERE id = ? AND category = 'bond'");
    $ps->execute([$id]);
    $psCode = $ps->fetchColumn();
    if (!$psCode) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Bond type not found.'];
    }

    // Derive the short code (e.g. 'interior') for payment_type lookup
    $shortCode = strtolower(str_replace('BOND_', '', $psCode));

    // Check if in use via payments
    $chk = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE payment_type LIKE ?");
    $chk->execute(['construction_bond_' . $shortCode . '%']);
    if ((int)$chk->fetchColumn() > 0) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot delete: bond type is referenced by existing payments. Deactivate it instead.'];
    }

    $pdo->beginTransaction();
    try {
        // Delete the NR fee companion first
        $nrCode = str_replace('BOND_', 'BOND_NR_', $psCode);
        $pdo->prepare("DELETE FROM products_services WHERE code = ?")->execute([$nrCode]);

        // Delete the bond product
        $pdo->prepare("DELETE FROM products_services WHERE id = ?")->execute([$id]);

        $pdo->commit();
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log("Bond type delete error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to delete bond type.'];
    }

    log_action($pdo, $user_id, 'BOND_TYPE_DELETE', "Deleted bond type ID: {$id} ({$psCode})");
    return ['status' => 'success', 'message' => 'Bond type deleted.'];
}

/**
 * Toggle bond type active/inactive status in products_services.
 *
 * @return array{status: string, message: string}
 */
function handle_toggle_bond_type_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id     = (int)($data['id'] ?? 0);
    $active = !empty($data['is_active']) ? 'active' : 'inactive';

    // Verify the product is a bond type (category=bond excludes NR fees and other products)
    $ps = $pdo->prepare("SELECT code FROM products_services WHERE id = ? AND category = 'bond'");
    $ps->execute([$id]);
    $psCode = $ps->fetchColumn();

    $pdo->beginTransaction();
    try {
        // category guard prevents toggling non-bond products
        $pdo->prepare("UPDATE products_services SET status = ? WHERE id = ? AND category = 'bond'")->execute([$active, $id]);

        if ($psCode) {
            $nrCode = str_replace('BOND_', 'BOND_NR_', $psCode);
            $pdo->prepare("UPDATE products_services SET status = ? WHERE code = ?")->execute([$active, $nrCode]);
        }

        $pdo->commit();
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log("Bond type toggle error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to toggle bond type status.'];
    }

    $label = $active === 'active' ? 'Activated' : 'Deactivated';
    log_action($pdo, $user_id, 'BOND_TYPE_TOGGLE', "{$label} bond type ID: {$id}");
    return ['status' => 'success', 'message' => 'Bond type ' . strtolower($label) . '.'];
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
        WHERE p.id = ? AND p.payment_type LIKE 'construction_bond%'
    ");
    $stmt->execute([$paymentId]);
    $paymentData = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$paymentData) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Bond payment not found.'];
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
 * Calculates non-refundable fee from products_services, creates forfeiture refund record,
 * and auto-JE: DR Bonds Payable, CR Other Revenue.
 *
 * @return array{status: string, message: string, forfeiture_id?: int}
 */
function handle_forfeit_bond(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $paymentId = (int)($data['payment_id'] ?? 0);
    $reason    = trim((string)($data['reason'] ?? 'Bond forfeiture'));
    $forfDate  = $data['forfeiture_date'] ?? date('Y-m-d');

    if (!$paymentId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment ID is required.'];
    }

    // Validate date format (Y-m-d)
    $dateObj = \DateTimeImmutable::createFromFormat('Y-m-d', $forfDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $forfDate) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid forfeiture date format. Expected YYYY-MM-DD.'];
    }

    // Get payment details
    $payStmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND payment_type LIKE 'construction_bond%'");
    $payStmt->execute([$paymentId]);
    $payment = $payStmt->fetch(PDO::FETCH_ASSOC);
    if (!$payment) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Bond payment not found.'];
    }

    // Calculate forfeiture amount using bcmath
    $bondAmount = (string)$payment['amount'];

    // Look up non-refundable fee from products_services
    $bondTypeCode = 'interior';
    if (stripos($payment['payment_type'] ?? '', 'exterior') !== false) {
        $bondTypeCode = 'exterior';
    }
    $nrProductCode = $bondTypeCode === 'exterior' ? 'BOND_NR_EXTERIOR' : 'BOND_NR_INTERIOR';
    $bt = $pdo->prepare("SELECT unit_amount FROM products_services WHERE code = ?");
    $bt->execute([$nrProductCode]);
    $nonRefFeeResult = $bt->fetchColumn();
    $nonRefFee = $nonRefFeeResult !== false ? (string)$nonRefFeeResult : '0.00';

    // Check already forfeited/refunded
    $existing = $pdo->prepare(
        "SELECT COALESCE(SUM(refund_amount), 0) FROM refunds WHERE payment_id = ?"
    );
    $existing->execute([$paymentId]);
    $existingDispositions = (string)$existing->fetchColumn();

    $forfeitureAmount = bcsub($bondAmount, $existingDispositions, 2);
    if (bccomp($forfeitureAmount, '0.00', 2) <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No forfeitable amount remaining for this bond.'];
    }

    $pdo->beginTransaction();
    try {
        // Insert forfeiture record using correct column names
        $pdo->prepare(
            "INSERT INTO refunds (payment_id, property_id, refund_amount, type, notes, refund_date, processed_by_user_id)
             VALUES (?, ?, ?, 'forfeiture', ?, ?, ?)"
        )->execute([$paymentId, $payment['property_id'], $forfeitureAmount, $reason, $forfDate, $user_id]);
        $forfId = (int)$pdo->lastInsertId();

        // Auto JE: DR Bonds Payable, CR Other Revenue
        if (function_exists('create_auto_journal_entry')) {
            try {
                $bondsAcct = $pdo->query("SELECT id FROM chart_of_accounts WHERE code = '2100' LIMIT 1")->fetchColumn();
                $revenueAcct = $pdo->query("SELECT id FROM chart_of_accounts WHERE code = '4900' LIMIT 1")->fetchColumn();
                if ($bondsAcct && $revenueAcct) {
                    create_auto_journal_entry(
                        $pdo,
                        'forfeiture',
                        $forfId,
                        $forfDate,
                        "Bond forfeiture for payment #{$paymentId}",
                        null,
                        [
                            ['account_id' => (int)$bondsAcct, 'debit' => $forfeitureAmount, 'credit' => '0.00', 'description' => 'Bonds Payable - forfeiture'],
                            ['account_id' => (int)$revenueAcct, 'debit' => '0.00', 'credit' => $forfeitureAmount, 'description' => 'Other Revenue - bond forfeiture'],
                        ],
                        $user_id
                    );
                }
            } catch (\Exception $e) {
                error_log("Auto-JE skipped for forfeiture #{$forfId}: " . $e->getMessage());
            }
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
