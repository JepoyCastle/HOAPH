<?php
declare(strict_types=1);

/**
 * Payments module.
 *
 * Handles payment listing, processing, editing, deletion, reconciliation,
 * bulk updates, and PDF receipt generation.
 */

/**
 * Get all payments with optional filters (month, year, search, payment_type).
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_payments(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $sql = "SELECT p.id, p.property_id, p.payment_date, p.or_number, p.receipt_type,
                   p.payment_type, p.amount, p.payment_method, p.reference_number,
                   p.processed_by_user_id, p.created_at, p.updated_at,
                   pr.block, pr.lot,
                   o.first_name AS owner_first_name, o.last_name AS owner_last_name,
                   u.first_name AS cashier_first_name, u.last_name AS cashier_last_name,
                   uc.first_name AS creator_first_name, uc.last_name AS creator_last_name,
                   ub.first_name AS updater_first_name, ub.last_name AS updater_last_name
            FROM payments p
            JOIN properties pr ON p.property_id = pr.id
            LEFT JOIN owners o ON pr.owner_id = o.id
            LEFT JOIN users u ON p.processed_by_user_id = u.id
            LEFT JOIN users uc ON p.cashier_id = uc.id
            LEFT JOIN users ub ON p.updated_by_user_id = ub.id";

    $where  = [];
    $params = [];

    if (!empty($_GET['month']) && is_numeric($_GET['month'])) {
        $where[]          = 'MONTH(p.payment_date) = :month';
        $params[':month'] = (int)$_GET['month'];
    }
    if (!empty($_GET['year']) && is_numeric($_GET['year'])) {
        $where[]         = 'YEAR(p.payment_date) = :year';
        $params[':year'] = (int)$_GET['year'];
    }
    if (!empty($_GET['search'])) {
        $where[] = '(p.or_number LIKE :search_or OR o.first_name LIKE :search_fn OR o.last_name LIKE :search_ln)';
        $term = '%' . $_GET['search'] . '%';
        $params[':search_or'] = $term;
        $params[':search_fn'] = $term;
        $params[':search_ln'] = $term;
    }
    if (!empty($_GET['payment_type']) && $_GET['payment_type'] !== 'all') {
        if ($_GET['payment_type'] === 'all_bonds') {
            $where[] = "p.payment_type IN ('construction_bond_interior', 'construction_bond_exterior')";
        } else {
            $where[]                = 'p.payment_type = :payment_type';
            $params[':payment_type'] = $_GET['payment_type'];
        }
    }

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY p.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Process a new payment (bonds, car stickers, membership fees, monthly dues).
 *
 * Handles multiple payment types in a single transaction, then defers
 * non-critical work (email, sync) to a shutdown function.
 *
 * @return array{status: string, message: string, payment_id?: int, bond_payment_id?: int, dues_payment_id?: int, payment_type?: string}
 */
function handle_process_payment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId    = (int)($data['property_id'] ?? 0);
    $orNumber      = $data['or_number'] ?? null;
    $paymentAmount = (float)($data['payment_amount'] ?? 0);
    $paymentDate   = !empty($data['payment_date']) ? $data['payment_date'] : date('Y-m-d');
    $payDues       = (bool)($data['pay_dues'] ?? false);
    $payMembership = (bool)($data['pay_membership'] ?? false);
    $sendEmail     = (bool)($data['send_email'] ?? false);

    $bondType       = $data['bond_type'] ?? null;
    $carStickerType = $data['car_sticker_type'] ?? null;
    $arNumber       = $data['ar_number'] ?? null;
    $paymentMethod  = $data['payment_method'] ?? null;
    $referenceNum   = $data['reference_number'] ?? null;

    $bondPaymentId       = null;
    $duesPaymentId       = null;
    $carStickerPaymentId = null;
    $paymentIdForReceipt = null;

    // Validate receipt numbers
    if (($payDues || $payMembership || $carStickerType) && empty($orNumber)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'OR Number is required for dues/membership/car sticker payments.'];
    }
    if ($bondType && empty($arNumber)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'AR Number is required for bond payments.'];
    }

    try {
        $pdo->beginTransaction();
        $remaining = $paymentAmount;

        $property = fetch_property_row($pdo, $propertyId);
        if (!$property) {
            throw new \Exception('Property not found.');
        }

        $chargeAmount = 0.0;
        $bondPaymentType = '';

        // ── Bond payment ─────────────────────────────────────────────
        if ($bondType && $remaining > 0) {
            $bondPaymentType = '';
            $bondAmount      = 0.0;
            $interiorTotal   = 10000.0;
            $exteriorTotal   = 20000.0;

            try {
                $btStmt = $pdo->prepare(
                    "SELECT code, display_name, total_amount FROM bond_types WHERE code = ? AND active = 1"
                );
                $btStmt->execute([$bondType]);
                $bt = $btStmt->fetch(PDO::FETCH_ASSOC);
                if ($bt) {
                    $bondPaymentType = 'construction_bond_' . $bt['code'];
                    $bondAmount      = (float)$bt['total_amount'];
                    if ($bt['code'] === 'interior') {
                        $interiorTotal = (float)$bt['total_amount'];
                    }
                    if ($bt['code'] === 'exterior') {
                        $exteriorTotal = (float)$bt['total_amount'];
                    }
                }
            } catch (\Exception $e) {
                // fall through to legacy defaults
            }

            if (!$bondPaymentType) {
                if ($bondType === 'interior') {
                    $bondPaymentType = 'construction_bond_interior';
                    $bondAmount      = 10000.0;
                } elseif ($bondType === 'exterior') {
                    $bondPaymentType = 'construction_bond_exterior';
                    $bondAmount      = 20000.0;
                }
            }

            if ($bondPaymentType) {
                $chargeAmount = $bondAmount;
                // Upgrade: exterior selected with interior already paid → charge difference
                if ($bondPaymentType === 'construction_bond_exterior') {
                    $ibStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM payments
                         WHERE property_id = ? AND payment_type = 'construction_bond_interior'"
                    );
                    $ibStmt->execute([$propertyId]);
                    if ((int)$ibStmt->fetchColumn() > 0) {
                        $chargeAmount = max(0.0, $exteriorTotal - $interiorTotal);
                    }
                }

                if ($remaining >= $chargeAmount && $chargeAmount > 0) {
                    $stmt = $pdo->prepare(
                        "INSERT INTO payments
                         (property_id, payment_type, amount, or_number, receipt_type,
                          payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                         VALUES (?, ?, ?, ?, 'AR', ?, ?, ?, ?, ?)"
                    );
                    $stmt->execute([
                        $propertyId, $bondPaymentType, $chargeAmount, $arNumber,
                        $paymentMethod, $referenceNum, $paymentDate, $user_id, $user_id,
                    ]);
                    $bondPaymentId       = (int)$pdo->lastInsertId();
                    $paymentIdForReceipt = $bondPaymentId;
                    try {
                        log_property_event(
                            $pdo, $propertyId, 'BOND_PAID',
                            'Bond (' . ucwords(str_replace('_', ' ', $bondPaymentType)) . ") paid (AR# {$arNumber})",
                            $user_id, $bondPaymentId
                        );
                    } catch (\Throwable $e) {
                        error_log('log_property_event BOND_PAID failed: ' . $e->getMessage());
                    }
                    $remaining -= $chargeAmount;
                }
            }
        }

        // ── Car sticker payment ──────────────────────────────────────
        $stickerAmount = 0.0;
        if ($carStickerType && $remaining > 0) {
            $stickerAmount = ($carStickerType === '4wheel') ? 200.0 : 150.0;
            if ($remaining >= $stickerAmount) {
                $stickerLabel = ($carStickerType === '4wheel') ? 'car_sticker_4wheel' : 'car_sticker_2wheel';
                $stmt = $pdo->prepare(
                    "INSERT INTO payments
                     (property_id, payment_type, amount, or_number, receipt_type,
                      payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                     VALUES (?, ?, ?, ?, 'OR', ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $propertyId, $stickerLabel, $stickerAmount, $orNumber,
                    $paymentMethod, $referenceNum, $paymentDate, $user_id, $user_id,
                ]);
                $carStickerPaymentId = (int)$pdo->lastInsertId();
                $paymentIdForReceipt = $carStickerPaymentId;
                try {
                    log_property_event(
                        $pdo, $propertyId, 'CAR_STICKER_PAID',
                        'Car sticker (' . str_replace('_', ' ', $stickerLabel) . ") paid (OR# {$orNumber})",
                        $user_id, $carStickerPaymentId
                    );
                } catch (\Throwable $e) {
                    error_log('log_property_event CAR_STICKER_PAID failed: ' . $e->getMessage());
                }
                $remaining -= $stickerAmount;
            }
        }

        // ── Membership fee ───────────────────────────────────────────
        $amountForMembership = 0.0;
        $memPaymentId = null;
        if ($payMembership && $remaining > 0) {
            $membershipDetails = get_membership_fee_details($pdo, $property);
            if ($membershipDetails) {
                $amountForMembership = min($remaining, (float)$membershipDetails['amount']);
                $stmt = $pdo->prepare(
                    "INSERT INTO payments
                     (property_id, payment_type, amount, or_number, receipt_type,
                      payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                     VALUES (?, ?, ?, ?, 'OR', ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $propertyId, 'membership_fee', $amountForMembership, $orNumber,
                    $paymentMethod, $referenceNum, $paymentDate, $user_id, $user_id,
                ]);
                $memPaymentId = (int)$pdo->lastInsertId();

                if ($amountForMembership >= (float)$membershipDetails['amount']) {
                    $pdo->prepare(
                        "UPDATE properties
                         SET membership_fee_paid = 1, membership_fee_paid_date = ?,
                             membership_fee_or_number = ?
                         WHERE id = ?"
                    )->execute([$paymentDate, $orNumber, $propertyId]);
                    try {
                        log_property_event(
                            $pdo, $propertyId, 'MEMBERSHIP_FEE_PAID',
                            "Membership fee paid (OR# {$orNumber})", $user_id, $memPaymentId
                        );
                    } catch (\Throwable $e) {
                        error_log('log_property_event MEMBERSHIP_FEE_PAID failed: ' . $e->getMessage());
                    }
                }
                $remaining -= $amountForMembership;
            }
        }

        // ── Monthly dues ─────────────────────────────────────────────
        if ($payDues && $remaining > 0) {
            $amountForDues = $remaining;

            // Fetch unpaid dues arrears FIFO
            $arrStmt = $pdo->prepare(
                "SELECT id, amount FROM arrears
                 WHERE property_id = ? AND type = 'dues' AND status = 'unpaid'
                 ORDER BY year ASC, month ASC"
            );
            $arrStmt->execute([$propertyId]);
            $unpaidArrears = $arrStmt->fetchAll(PDO::FETCH_ASSOC);

            // For each dues arrear: pay linked penalties first, then the arrear
            // Guard: source_arrear_id column may not exist if migration 001 hasn't been applied
            $hasSourceArrearCol = (bool) $pdo->query(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'arrears'
                   AND COLUMN_NAME = 'source_arrear_id'
                 LIMIT 1"
            )->fetchColumn();

            $penaltyStmt = null;
            if ($hasSourceArrearCol) {
                $penaltyStmt = $pdo->prepare(
                    "SELECT id, amount FROM arrears
                     WHERE source_arrear_id = ? AND type = 'penalty' AND status = 'unpaid'
                     ORDER BY year ASC, month ASC"
                );
            }
            $totalPenaltiesPaid = '0.00';
            $amountForDues = number_format((float)$amountForDues, 2, '.', '');

            foreach ($unpaidArrears as $arrear) {
                if (bccomp($amountForDues, '0.01', 2) < 0) {
                    break;
                }

                // Pay linked penalties first (if penalty tracking is available)
                $linkedPenalties = [];
                if ($penaltyStmt) {
                    $penaltyStmt->execute([$arrear['id']]);
                    $linkedPenalties = $penaltyStmt->fetchAll(PDO::FETCH_ASSOC);
                }
                foreach ($linkedPenalties as $penalty) {
                    if (bccomp($amountForDues, '0.01', 2) < 0) {
                        break;
                    }
                    $penaltyAmt = (string)$penalty['amount'];
                    $payForPenalty = bccomp($amountForDues, $penaltyAmt, 2) < 0
                        ? $amountForDues : $penaltyAmt;
                    if (bccomp($payForPenalty, $penaltyAmt, 2) >= 0) {
                        $pdo->prepare(
                            "UPDATE arrears SET status = 'paid', sync_status = 0, last_synced_at = NULL WHERE id = ?"
                        )->execute([$penalty['id']]);
                    } else {
                        // Partial payment: reduce penalty balance
                        $newPenaltyAmt = bcsub($penaltyAmt, $payForPenalty, 2);
                        $pdo->prepare(
                            "UPDATE arrears SET amount = ?, sync_status = 0, last_synced_at = NULL WHERE id = ?"
                        )->execute([$newPenaltyAmt, $penalty['id']]);
                    }
                    $totalPenaltiesPaid = bcadd($totalPenaltiesPaid, $payForPenalty, 2);
                    $amountForDues = bcsub($amountForDues, $payForPenalty, 2);
                }

                // Then pay the dues arrear itself
                if (bccomp($amountForDues, '0.01', 2) < 0) {
                    break;
                }
                $arrearAmt = (string)$arrear['amount'];
                $payForArrear = bccomp($amountForDues, $arrearAmt, 2) < 0
                    ? $amountForDues : $arrearAmt;
                if (bccomp($payForArrear, $arrearAmt, 2) >= 0) {
                    $pdo->prepare(
                        "UPDATE arrears SET status = 'paid', sync_status = 0, last_synced_at = NULL WHERE id = ?"
                    )->execute([$arrear['id']]);
                } else {
                    // Partial payment: reduce arrear balance
                    $newArrearAmt = bcsub($arrearAmt, $payForArrear, 2);
                    $pdo->prepare(
                        "UPDATE arrears SET amount = ?, sync_status = 0, last_synced_at = NULL WHERE id = ?"
                    )->execute([$newArrearAmt, $arrear['id']]);
                }
                $amountForDues = bcsub($amountForDues, $payForArrear, 2);
            }

            if ($remaining > 0) {
                $stmt = $pdo->prepare(
                    "INSERT INTO payments
                     (property_id, payment_type, amount, or_number, receipt_type,
                      payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                     VALUES (?, ?, ?, ?, 'OR', ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $propertyId, 'monthly_dues', $remaining, $orNumber,
                    $paymentMethod, $referenceNum, $paymentDate, $user_id, $user_id,
                ]);
                $duesPaymentId       = (int)$pdo->lastInsertId();
                $paymentIdForReceipt = $duesPaymentId;
                try {
                    log_property_event(
                        $pdo, $propertyId, 'PAYMENT_RECEIVED',
                        'Payment of ' . number_format($remaining, 2) . " received for dues (OR# {$orNumber})",
                        $user_id, $duesPaymentId
                    );
                } catch (\Throwable $e) {
                    error_log('log_property_event PAYMENT_RECEIVED failed: ' . $e->getMessage());
                }
            }
        }

        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        return ['status' => 'error', 'message' => $e->getMessage()];
    }

    // ── Post-commit: non-critical work ───────────────────────────────
    $response = ['status' => 'success', 'message' => 'Payment processed successfully.'];

    try {
        log_action($pdo, $user_id, 'PAYMENT_PROCESS', "Processed payment of {$paymentAmount} for property ID: {$propertyId}");
    } catch (\Throwable $e) {
        error_log('log_action PAYMENT_PROCESS failed: ' . $e->getMessage());
    }

    // Auto-journal entries
    try {
        $blk = $property['block'] ?? '?';
        $lot = $property['lot'] ?? '?';

        if ($bondPaymentId && $chargeAmount > 0) {
            $desc = 'Payment received: ' . ucwords(str_replace('_', ' ', $bondPaymentType))
                . " - Blk {$blk} Lot {$lot} (AR# {$arNumber})";
            create_payment_journal_entry(
                $pdo, $bondPaymentId, $bondPaymentType,
                number_format($chargeAmount, 2, '.', ''), $paymentMethod,
                $paymentDate, $arNumber, $desc, $user_id
            );
        }
        if ($memPaymentId && $amountForMembership > 0) {
            $desc = "Payment received: Membership Fee - Blk {$blk} Lot {$lot} (OR# {$orNumber})";
            create_payment_journal_entry(
                $pdo, $memPaymentId, 'membership_fee',
                number_format($amountForMembership, 2, '.', ''), $paymentMethod,
                $paymentDate, $orNumber, $desc, $user_id
            );
        }
        if ($duesPaymentId && $remaining > 0) {
            $penaltiesPaid = $totalPenaltiesPaid ?? '0.00';
            $duesOnly = bcsub(number_format($remaining, 2, '.', ''), $penaltiesPaid, 2);
            if (bccomp($duesOnly, '0', 2) > 0) {
                $desc = "Payment received: Monthly Dues - Blk {$blk} Lot {$lot} (OR# {$orNumber})";
                create_payment_journal_entry(
                    $pdo, $duesPaymentId, 'monthly_dues',
                    $duesOnly, $paymentMethod,
                    $paymentDate, $orNumber, $desc, $user_id
                );
            }
            if (bccomp($penaltiesPaid, '0', 2) > 0) {
                $desc = "Payment received: Late Penalties - Blk {$blk} Lot {$lot} (OR# {$orNumber})";
                create_payment_journal_entry(
                    $pdo, $duesPaymentId, 'late_penalty',
                    $penaltiesPaid, $paymentMethod,
                    $paymentDate, $orNumber, $desc, $user_id
                );
            }
        }
        if ($carStickerPaymentId && $stickerAmount > 0) {
            $label = ($carStickerType === '4wheel') ? '4-Wheel' : '2/3-Wheel';
            $desc  = "Payment received: Car Sticker ({$label}) - Blk {$blk} Lot {$lot} (OR# {$orNumber})";
            create_payment_journal_entry(
                $pdo, $carStickerPaymentId, 'car_sticker',
                number_format($stickerAmount, 2, '.', ''), $paymentMethod,
                $paymentDate, $orNumber, $desc, $user_id
            );
        }
    } catch (\Throwable $e) {
        error_log('Auto-JE (process_payment) failed: ' . $e->getMessage());
    }

    // Post-payment automation
    try {
        run_post_payment_automation($pdo, $propertyId, $user_id, 'payment_created');
    } catch (\Throwable $e) {
        error_log('post_payment_automation failed: ' . $e->getMessage());
    }

    // Attach payment IDs for the frontend
    if ($paymentIdForReceipt) {
        if ($bondPaymentId && $duesPaymentId) {
            $response['bond_payment_id'] = $bondPaymentId;
            $response['dues_payment_id'] = $duesPaymentId;
            $response['payment_id']      = $bondPaymentId;
            $response['payment_type']    = 'bond';
        } else {
            $response['payment_id']   = $paymentIdForReceipt;
            $response['payment_type'] = $bondType ? 'bond' : 'monthly_dues';
        }
    }

    // Defer email to after response
    $deferData = [
        'pdo'            => $pdo,
        'sendEmail'      => $sendEmail,
        'paymentId'      => $paymentIdForReceipt,
        'paymentAmount'  => $paymentAmount,
        'orNumber'       => $orNumber,
        'propertyId'     => $propertyId,
    ];
    register_shutdown_function(function () use ($deferData): void {
        if ($deferData['sendEmail'] && $deferData['paymentId']) {
            try {
                $msg = 'We have successfully received your payment of <strong>₱'
                    . number_format($deferData['paymentAmount'], 2) . '</strong>'
                    . (!empty($deferData['orNumber']) ? " with OR #<strong>{$deferData['orNumber']}</strong>" : '')
                    . '.<br><br>Thank you for your payment.';
                send_notification_email(
                    $deferData['pdo'], 'Payment Received', $msg,
                    ['property_id' => $deferData['propertyId']]
                );
            } catch (\Throwable $e) {
                error_log('Payment confirmation email failed: ' . $e->getMessage());
            }
        }
    });

    return $response;
}

// ── Service payment (POS "Other Services") ──────────────────────────────────

/**
 * Process a one-off service/product payment from POS.
 * Creates: payment → auto-invoice → journal entry.
 *
 * @param PDO   $pdo
 * @param array $data  Expected keys: property_id, product_id, or_number, payment_method,
 *                     payment_date, reference_number (opt), send_email (opt)
 * @param int   $user_id
 * @param string $role
 * @param bool  $granted
 * @return array{status: string, message?: string, payment_id?: int, invoice_id?: int}
 */
function handle_process_service_payment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $property_id   = (int)($data['property_id'] ?? 0);
    $product_id    = (int)($data['product_id'] ?? 0);
    $or_number     = trim($data['or_number'] ?? '');
    $payment_method = trim($data['payment_method'] ?? '');
    $payment_date  = !empty($data['payment_date']) ? trim($data['payment_date']) : date('Y-m-d');
    $reference_num = trim($data['reference_number'] ?? '');

    // ── Validate ─────────────────────────────────────────────────────────────
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property is required.'];
    }
    if ($product_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Product/Service is required.'];
    }
    if ($or_number === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'OR Number is required.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $payment_date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid payment date format.'];
    }

    // ── Fetch property ───────────────────────────────────────────────────────
    $prop_stmt = $pdo->prepare(
        "SELECT id, block, lot, owner_id FROM properties WHERE id = ?"
    );
    $prop_stmt->execute([$property_id]);
    $property = $prop_stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$property) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found.'];
    }

    // ── Fetch product ────────────────────────────────────────────────────────
    $prod_stmt = $pdo->prepare(
        "SELECT id, code, name, unit_amount, gl_account, category FROM products_services WHERE id = ?"
    );
    $prod_stmt->execute([$product_id]);
    $product = $prod_stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$product) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Product/Service not found.'];
    }

    // ── Resolve price: property override → catalog ───────────────────────────
    $override_stmt = $pdo->prepare(
        "SELECT override_amount FROM property_services
         WHERE property_id = ? AND product_id = ? AND status = 'active'"
    );
    $override_stmt->execute([$property_id, $product_id]);
    $override = $override_stmt->fetchColumn();

    $amount = ($override !== false && $override !== null)
        ? $override
        : $product['unit_amount'];
    $amount = bcadd((string)$amount, '0', 2);

    if (bccomp($amount, '0.01', 2) < 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Product amount must be greater than zero.'];
    }

    // ── Convert product code to payment_type slug ────────────────────────────
    $payment_type = strtolower($product['code']);

    $pdo->beginTransaction();
    try {
        // ── 1. Payment record ────────────────────────────────────────────────
        $pay_stmt = $pdo->prepare(
            "INSERT INTO payments
             (property_id, payment_type, amount, or_number, receipt_type,
              payment_method, reference_number, payment_date,
              cashier_id, processed_by_user_id)
             VALUES (?, ?, ?, ?, 'OR', ?, ?, ?, ?, ?)"
        );
        $pay_stmt->execute([
            $property_id, $payment_type, $amount, $or_number,
            $payment_method !== '' ? $payment_method : null,
            $reference_num !== '' ? $reference_num : null,
            $payment_date, $user_id, $user_id,
        ]);
        $payment_id = (int)$pdo->lastInsertId();

        // ── 2. Auto-invoice ──────────────────────────────────────────────────
        $invoice_number = generate_invoice_number($pdo);
        $inv_stmt = $pdo->prepare(
            "INSERT INTO invoices
             (invoice_number, property_id, owner_id, issue_date, due_date,
              subtotal, total_amount, amount_paid, balance_due,
              status, source, recurring_product_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 'paid', 'product_service', ?, ?)"
        );
        $inv_stmt->execute([
            $invoice_number, $property_id, $property['owner_id'] ?? null,
            $payment_date, $payment_date,
            $amount, $amount, $amount,
            $product_id, $user_id,
        ]);
        $invoice_id = (int)$pdo->lastInsertId();

        // Invoice line item
        $item_type = match ($product['category']) {
            'dues'    => 'dues',
            'fee'     => 'fee',
            'bond'    => 'bond',
            'penalty' => 'penalty',
            default   => 'service',
        };
        $pdo->prepare(
            "INSERT INTO invoice_items
             (invoice_id, product_service_id, description, item_type,
              quantity, unit_price, amount, sort_order)
             VALUES (?, ?, ?, ?, 1, ?, ?, 0)"
        )->execute([
            $invoice_id, $product_id, $product['name'],
            $item_type, $amount, $amount,
        ]);

        // Link payment to invoice
        $pdo->prepare(
            "INSERT INTO invoice_payments (invoice_id, payment_id, amount_applied, applied_by)
             VALUES (?, ?, ?, ?)"
        )->execute([$invoice_id, $payment_id, $amount, $user_id]);

        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('process_service_payment error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'An internal error occurred. Please try again.'];
    }

    // ── Post-commit: journal entry + logging (non-critical) ──────────────────
    $blk = $property['block'] ?? '?';
    $lot = $property['lot'] ?? '?';

    try {
        $desc = "Payment received: {$product['name']} - Blk {$blk} Lot {$lot} (OR# {$or_number})";
        create_payment_journal_entry(
            $pdo, $payment_id, $payment_type,
            $amount, $payment_method,
            $payment_date, $or_number, $desc, $user_id
        );
    } catch (\Throwable $e) {
        error_log('Auto-JE (service_payment) failed: ' . $e->getMessage());
    }

    try {
        log_action($pdo, $user_id, 'SERVICE_PAYMENT',
            "Service payment: {$product['name']} ₱{$amount} for Blk {$blk} Lot {$lot} (OR# {$or_number})");
    } catch (\Throwable $e) {
        error_log('log_action SERVICE_PAYMENT failed: ' . $e->getMessage());
    }

    try {
        log_property_event(
            $pdo, $property_id, 'SERVICE_PAYMENT',
            "Service payment: {$product['name']} ₱{$amount} (OR# {$or_number})",
            $user_id, $payment_id
        );
    } catch (\Throwable $e) {
        error_log('log_property_event SERVICE_PAYMENT failed: ' . $e->getMessage());
    }

    return [
        'status'     => 'success',
        'message'    => 'Service payment processed.',
        'payment_id' => $payment_id,
        'invoice_id' => $invoice_id,
    ];
}

/**
 * Update an existing payment record.
 *
 * @return array{status: string, message: string}
 */
function handle_save_payment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id       = (int)($data['id'] ?? 0);
    $orNumber = $data['or_number'] ?? null;
    $amount   = str_replace(',', '', (string)($data['amount'] ?? '0'));

    if (!$id || !$orNumber || !is_numeric($amount) || (float)$amount <= 0 || empty($data['processed_by_user_id'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid data provided for payment update.'];
    }

    $paymentMethodEdit  = $data['payment_method'] ?? null;
    $referenceNumEdit   = $data['reference_number'] ?? null;
    $propertyIdEdit     = $data['property_id'] ?? null;

    $params = [
        ':or_number'             => $orNumber,
        ':payment_date'          => $data['payment_date'],
        ':amount'                => $amount,
        ':payment_type'          => $data['payment_type'],
        ':processed_by_user_id'  => $data['processed_by_user_id'],
        ':id'                    => $id,
    ];

    $pdo->beginTransaction();
    try {
        // Fetch old payment for change detection
        $oldStmt = $pdo->prepare(
            "SELECT property_id, payment_type, amount, payment_method, or_number, journal_entry_id
             FROM payments WHERE id = ?"
        );
        $oldStmt->execute([$id]);
        $oldPayment = $oldStmt->fetch(PDO::FETCH_ASSOC);

        $newReceiptType = get_receipt_type_for_payment($data['payment_type']);
        $params[':receipt_type']        = $newReceiptType;
        $params[':updated_by_user_id']  = $user_id;

        $sql = "UPDATE payments SET
            or_number = :or_number, payment_date = :payment_date,
            amount = :amount, payment_type = :payment_type,
            receipt_type = :receipt_type, processed_by_user_id = :processed_by_user_id,
            updated_by_user_id = :updated_by_user_id";

        if ($paymentMethodEdit !== null) {
            $sql .= ', payment_method = :payment_method';
            $params[':payment_method'] = $paymentMethodEdit;
        }
        if ($referenceNumEdit !== null) {
            $sql .= ', reference_number = :reference_number';
            $params[':reference_number'] = $referenceNumEdit;
        }
        if ($propertyIdEdit) {
            $sql .= ', property_id = :property_id';
            $params[':property_id'] = $propertyIdEdit;
        }
        $sql .= ', sync_status = 0, last_synced_at = NULL WHERE id = :id';

        $pdo->prepare($sql)->execute($params);

        // Recalculate arrears if dues type changed
        $oldIsDues = $oldPayment && in_array(strtolower($oldPayment['payment_type']), ['monthly_dues', 'monthly dues'], true);
        $newIsDues = in_array(strtolower($data['payment_type']), ['monthly_dues', 'monthly dues'], true);
        $oldPropId = $oldPayment['property_id'] ?? null;
        $newPropId = $propertyIdEdit ?: $oldPropId;

        if ($oldIsDues || $newIsDues) {
            if ($oldPropId) {
                recalculate_property_arrears($pdo, (int)$oldPropId);
            }
            if ($newPropId && $newPropId != $oldPropId) {
                recalculate_property_arrears($pdo, (int)$newPropId);
            }
        }

        $pdo->commit();
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $logMsg = "Updated payment ID: {$id}. New OR#: {$orNumber}, Amount: {$amount}";
    if ($propertyIdEdit) {
        $logMsg .= ", Property ID changed to: {$propertyIdEdit}";
    }
    log_action($pdo, $user_id, 'PAYMENT_UPDATE', $logMsg);

    // Auto-journal: reverse old JE and create new one
    try {
        $oldJeId = $oldPayment['journal_entry_id'] ?? null;
        if ($oldJeId) {
            create_reversing_auto_journal_entry($pdo, (int)$oldJeId, $user_id);
        }
        $pm      = $paymentMethodEdit ?? ($oldPayment['payment_method'] ?? 'cash');
        $propRow = $pdo->prepare("SELECT block, lot FROM properties WHERE id = ?");
        $propRow->execute([$propertyIdEdit ?: ($oldPayment['property_id'] ?? $id)]);
        $pr   = $propRow->fetch(PDO::FETCH_ASSOC);
        $desc = 'Payment received: ' . ucwords(str_replace('_', ' ', $data['payment_type']))
            . " - Blk {$pr['block']} Lot {$pr['lot']} (OR# {$orNumber})";
        create_payment_journal_entry(
            $pdo, $id, $data['payment_type'],
            number_format((float)$amount, 2, '.', ''), $pm,
            $data['payment_date'], $orNumber, $desc, $user_id
        );
    } catch (\Throwable $e) {
        error_log('Auto-JE (save_payment) failed: ' . $e->getMessage());
    }

    // Post-payment automation
    $affectedProp = $propertyIdEdit ?: ($oldPayment['property_id'] ?? null);
    if ($affectedProp) {
        try {
            run_post_payment_automation($pdo, (int)$affectedProp, $user_id, 'payment_updated');
        } catch (\Throwable $e) {
            error_log('post_payment_automation (save) failed: ' . $e->getMessage());
        }
    }

    return ['status' => 'success', 'message' => 'Payment updated successfully.'];
}

/**
 * Delete a payment and recalculate related statuses.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_payment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment ID required.'];
    }

    // Fetch info before deletion
    $infoStmt = $pdo->prepare(
        "SELECT id, property_id, payment_type, amount, or_number, payment_date, journal_entry_id
         FROM payments WHERE id = ?"
    );
    $infoStmt->execute([$id]);
    $deleted = $infoStmt->fetch(PDO::FETCH_ASSOC);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM payments WHERE id = ?")->execute([$id]);
        log_action($pdo, $user_id, 'PAYMENT_DELETE', "Deleted payment ID: {$id}");

        if ($deleted) {
            // Deletion log for sync tracking
            try {
                $pdo->prepare(
                    "INSERT INTO payment_deletions_log
                     (payment_id, property_id, or_number, payment_type, amount, payment_date, deleted_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    (int)$deleted['id'],
                    (int)$deleted['property_id'],
                    $deleted['or_number'] ?? null,
                    $deleted['payment_type'] ?? null,
                    $deleted['amount'] ?? null,
                    $deleted['payment_date'] ?? null,
                    $user_id,
                ]);
            } catch (\Throwable $e) {
                error_log('payment_deletions_log insert failed: ' . $e->getMessage());
            }

            // Reverse linked journal entry
            try {
                $jeId = $deleted['journal_entry_id'] ?? null;
                if ($jeId) {
                    create_reversing_auto_journal_entry($pdo, (int)$jeId, $user_id);
                }
            } catch (\Throwable $e) {
                error_log('Auto-JE reversal (delete_payment) failed: ' . $e->getMessage());
            }

            $delPropId = (int)$deleted['property_id'];
            $delType   = strtolower($deleted['payment_type']);

            // Recalculate arrears for dues payments
            if (in_array($delType, ['monthly_dues', 'monthly dues'], true)) {
                recalculate_property_arrears($pdo, $delPropId);
                log_action($pdo, $user_id, 'ARREARS_RECALCULATED',
                    "Arrears recalculated for property ID: {$delPropId} after payment deletion");
            }

            // Revert membership status if no remaining membership payments
            if ($delType === 'membership_fee') {
                $remStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM payments WHERE property_id = ? AND LOWER(payment_type) = 'membership_fee'"
                );
                $remStmt->execute([$delPropId]);
                if ((int)$remStmt->fetchColumn() === 0) {
                    $pdo->prepare(
                        "UPDATE properties
                         SET membership_fee_paid = 0, membership_fee_paid_date = NULL,
                             membership_fee_or_number = NULL
                         WHERE id = ?"
                    )->execute([$delPropId]);
                    log_action($pdo, $user_id, 'MEMBERSHIP_REVERTED',
                        "Membership fee status reverted for property ID: {$delPropId} after payment deletion");
                }
            }
        }

        $pdo->commit();
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Post-payment automation
    if ($deleted) {
        try {
            run_post_payment_automation($pdo, (int)$deleted['property_id'], $user_id, 'payment_deleted');
        } catch (\Throwable $e) {
            error_log('post_payment_automation (delete) failed: ' . $e->getMessage());
        }
    }

    return ['status' => 'success', 'message' => 'Payment deleted. Arrears and statuses recalculated.'];
}

/**
 * Record a payment reconciliation.
 *
 * @return array{status: string, message: string, recorded_total?: float, physical_count?: float, variance?: float}
 */
function handle_reconcile_payments(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $paymentIds    = $data['payment_ids'] ?? [];
    $physicalCount = (float)($data['physical_count'] ?? 0);
    $notes         = $data['notes'] ?? '';

    if (empty($paymentIds) || !is_array($paymentIds)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid payment IDs provided.'];
    }

    $placeholders  = implode(',', array_fill(0, count($paymentIds), '?'));
    $stmt          = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) AS total FROM payments WHERE id IN ({$placeholders})");
    $stmt->execute($paymentIds);
    $recordedTotal = (float)$stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $variance      = abs($recordedTotal - $physicalCount);

    $reconciliationId = null;
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO payment_reconciliations
             (user_id, recorded_total, physical_count, variance, notes, reconciliation_date)
             VALUES (?, ?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$user_id, $recordedTotal, $physicalCount, $variance, $notes]);
        $reconciliationId = (int)$pdo->lastInsertId();

        $linkStmt = $pdo->prepare("INSERT INTO payment_reconciliation_details (reconciliation_id, payment_id) VALUES (?, ?)");
        foreach ($paymentIds as $pid) {
            $linkStmt->execute([$reconciliationId, $pid]);
        }
    } catch (\Exception $e) {
        error_log('Reconciliation tables not created: ' . $e->getMessage());
    }

    log_action($pdo, $user_id, 'PAYMENT_RECONCILIATION',
        'Reconciled ' . count($paymentIds) . " payments. Recorded: {$recordedTotal}, Physical: {$physicalCount}, Variance: {$variance}");

    return [
        'status'         => 'success',
        'message'        => 'Payment reconciliation recorded successfully.',
        'recorded_total' => $recordedTotal,
        'physical_count' => $physicalCount,
        'variance'       => $variance,
    ];
}

/**
 * Bulk-update whitelisted fields on multiple payment records.
 *
 * @return array{status: string, message: string}
 */
function handle_bulk_update_payments(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $ids     = $data['ids'] ?? [];
    $updates = $data['updates'] ?? [];

    if (empty($ids) || empty($updates) || !is_array($ids) || !is_array($updates)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid data for bulk update.'];
    }

    $allowedFields = ['payment_date', 'payment_type', 'processed_by_user_id'];
    $placeholders  = implode(',', array_fill(0, count($ids), '?'));

    $pdo->beginTransaction();
    try {
        foreach ($updates as $update) {
            $field = $update['field'] ?? '';
            $value = $update['value'] ?? '';

            if (in_array($field, $allowedFields, true) && $value !== '') {
                $sql    = "UPDATE payments SET `{$field}` = ?, sync_status = 0, last_synced_at = NULL WHERE id IN ({$placeholders})";
                $params = array_merge([$value], array_map('intval', $ids));
                $pdo->prepare($sql)->execute($params);

                // Auto-update receipt_type when payment_type changes
                if ($field === 'payment_type') {
                    $newRT    = get_receipt_type_for_payment($value);
                    $rtParams = array_merge([$newRT], array_map('intval', $ids));
                    $pdo->prepare("UPDATE payments SET receipt_type = ? WHERE id IN ({$placeholders})")
                        ->execute($rtParams);
                }
            }
        }
        $pdo->commit();

        log_action($pdo, $user_id, 'BULK_PAYMENT_UPDATE', 'Updated ' . count($ids) . ' payment records.');
        return ['status' => 'success', 'message' => count($ids) . ' payment records have been updated successfully.'];
    } catch (\Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()];
    }
}

/**
 * Get reconciliation status for all payments.
 *
 * @return array{status: string, data: array<int, array>}
 */
function handle_get_payment_reconciliation_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    try {
        $stmt = $pdo->query("
            SELECT prd.payment_id,
                   pr.id AS reconciliation_id, pr.reconciliation_date,
                   pr.recorded_total, pr.physical_count, pr.variance, pr.notes,
                   u.first_name, u.last_name
            FROM payment_reconciliation_details prd
            JOIN payment_reconciliations pr ON prd.reconciliation_id = pr.id
            JOIN users u ON pr.user_id = u.id
            ORDER BY pr.reconciliation_date DESC
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $rec) {
            $map[(int)$rec['payment_id']] = $rec;
        }

        return ['status' => 'success', 'data' => $map];
    } catch (\Exception $e) {
        return ['status' => 'success', 'data' => []];
    }
}

/**
 * Generate and stream a payment receipt PDF.
 *
 * @return never
 */
function handle_get_payment_receipt(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $paymentId = (int)($_GET['payment_id'] ?? 0);
    if ($paymentId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment ID required.'];
    }

    $stmt = $pdo->prepare("
        SELECT p.*, pr.block, pr.lot,
               CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
               CONCAT(u.first_name, ' ', u.last_name) AS cashier_name
        FROM payments p
        JOIN properties pr ON p.property_id = pr.id
        LEFT JOIN owners o ON pr.owner_id = o.id
        LEFT JOIN users u ON p.processed_by_user_id = u.id
        WHERE p.id = ?
    ");
    $stmt->execute([$paymentId]);
    $paymentData = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$paymentData) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment not found.'];
    }

    $settings = get_all_settings($pdo);
    $pdfPath  = generate_payment_receipt_pdf($paymentData, $settings);

    if ($pdfPath && file_exists($pdfPath)) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . basename($pdfPath) . '"');
        readfile($pdfPath);
        unlink($pdfPath);
        exit;
    }

    http_response_code(500);
    return ['status' => 'error', 'message' => 'Failed to generate PDF receipt.'];
}
