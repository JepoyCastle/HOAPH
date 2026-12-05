<?php
declare(strict_types=1);

/**
 * Payments module.
 *
 * Handles payment listing, processing, editing, deletion, reconciliation,
 * bulk updates, and PDF receipt generation.
 */

/**
 * Check whether a property is in good standing (not delinquent).
 *
 * Uses the canonical FIFO ledger (incl. applied discounts): unpaid_months >=
 * threshold AND remaining due > 0.01 = delinquent.
 *
 * @return bool true if the property is in good standing
 */
function check_property_good_standing(PDO $pdo, int $property_id): bool
{
    $threshold = (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
    if (!function_exists('get_property_billing_balance')) {
        require_once __DIR__ . '/calculations.php';
    }
    $bal     = get_property_billing_balance($pdo, $property_id);
    $unpaid  = (int)($bal['unpaid_months'] ?? 0);
    $balance = (float)($bal['total_due'] ?? 0);
    return !($unpaid >= $threshold && $balance > 0.01);
}

/**
 * Resolve the effective good-standing requirement for a product or variant.
 *
 * For variants: if requires_good_standing is NULL, inherit from parent product.
 * For products without variants: use the product's own flag directly.
 *
 * @return bool true if good standing is required
 */
function resolve_good_standing_requirement(PDO $pdo, ?int $variant_id, int $product_id): bool
{
    if ($variant_id) {
        $stmt = $pdo->prepare("SELECT requires_good_standing FROM product_variants WHERE id = ?");
        $stmt->execute([$variant_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['requires_good_standing'] !== null) {
            return (bool)(int)$row['requires_good_standing'];
        }
        // NULL → inherit from parent
    }
    $stmt = $pdo->prepare("SELECT requires_good_standing FROM products_services WHERE id = ?");
    $stmt->execute([$product_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return (bool)(int)($row['requires_good_standing'] ?? 0);
}

/**
 * Get all payments with optional filters (month, year, search, payment_type).
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_payments(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        return ['status' => 'error', 'message' => 'You do not have permission to perform this action.'];
    }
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

    if (!empty($_GET['year']) && is_numeric($_GET['year'])) {
        $filterYear  = (int)$_GET['year'];
        $filterMonth = (!empty($_GET['month']) && is_numeric($_GET['month'])) ? (int)$_GET['month'] : 0;
        if ($filterMonth) {
            [$rangeStart, $rangeEnd] = hoa_month_range($filterYear, $filterMonth);
        } else {
            [$rangeStart, $rangeEnd] = hoa_year_range($filterYear);
        }
        $where[] = 'p.payment_date >= :pay_from AND p.payment_date < :pay_to';
        $params[':pay_from'] = $rangeStart;
        $params[':pay_to']   = $rangeEnd;
    } elseif (!empty($_GET['month']) && is_numeric($_GET['month'])) {
        $where[]          = 'MONTH(p.payment_date) = :month';
        $params[':month'] = (int)$_GET['month'];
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
    $sql .= ' ORDER BY p.id DESC LIMIT 1000';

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

    // ─── Behavior settings (mod_payments_*) ───────────────────────────────
    // mod_payments_require_reference: force reference number for non-cash methods
    $electronicMethods = ['GCash', 'Bank Transfer', 'Online Banking', 'PayMaya', 'Cheque', 'Check', 'Card'];
    if (get_setting($pdo, 'mod_payments_require_reference') === '1'
        && $paymentMethod && in_array($paymentMethod, $electronicMethods, true)
        && empty(trim((string)$referenceNum))) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Reference number is required for ' . $paymentMethod . ' payments.'];
    }
    // mod_payments_allow_backdate / mod_payments_max_backdate_days
    $allowBackdate    = get_setting($pdo, 'mod_payments_allow_backdate') !== '0'; // default ON
    $maxBackdateDays  = (int)(get_setting($pdo, 'mod_payments_max_backdate_days') ?: 90);
    if ($paymentDate < date('Y-m-d')) {
        if (!$allowBackdate) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Backdated payments are disabled. Use today\'s date.'];
        }
        if ($maxBackdateDays > 0) {
            $earliest = date('Y-m-d', strtotime("-{$maxBackdateDays} days"));
            if ($paymentDate < $earliest) {
                http_response_code(400);
                return ['status' => 'error', 'message' => "Payment date is too far in the past (max {$maxBackdateDays} days)."];
            }
        }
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
            $interiorTotal   = 0.0;
            $exteriorTotal   = 0.0;

            $psCode = 'BOND_' . strtoupper($bondType);
            $btStmt = $pdo->prepare(
                "SELECT code, name AS display_name, unit_amount AS total_amount
                 FROM products_services WHERE code = ? AND status = 'active'"
            );
            $btStmt->execute([$psCode]);
            $bt = $btStmt->fetch(PDO::FETCH_ASSOC);
            if (!$bt) {
                throw new \Exception('Bond type not found in product catalog. Please set up the bond in Products & Services.');
            }

            $shortCode = strtolower(str_replace('BOND_', '', $bt['code']));
            $bondPaymentType = 'construction_bond_' . $shortCode;
            $bondAmount      = (float)$bt['total_amount'];

            // Look up both bond prices for upgrade calculation
            $bothStmt = $pdo->prepare(
                "SELECT code, unit_amount FROM products_services
                 WHERE code IN ('BOND_INTERIOR', 'BOND_EXTERIOR') AND status = 'active'"
            );
            $bothStmt->execute();
            foreach ($bothStmt->fetchAll(PDO::FETCH_ASSOC) as $brow) {
                if ($brow['code'] === 'BOND_INTERIOR') {
                    $interiorTotal = (float)$brow['unit_amount'];
                }
                if ($brow['code'] === 'BOND_EXTERIOR') {
                    $exteriorTotal = (float)$brow['unit_amount'];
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
                    $bondReceiptType = get_receipt_type_for_payment($bondPaymentType, $pdo);
                    $stmt = $pdo->prepare(
                        "INSERT INTO payments
                         (property_id, payment_type, amount, or_number, receipt_type,
                          payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $stmt->execute([
                        $propertyId, $bondPaymentType, $chargeAmount, $arNumber, $bondReceiptType,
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
        $stickerLabel  = null; // must be resolved by a variant or legacy branch below
        if ($carStickerType && $remaining > 0) {
            // Sanitize: only alphanumeric + underscore allowed
            if (!preg_match('/^[a-z0-9_]+$/i', $carStickerType)) {
                throw new \Exception('Invalid car sticker type.');
            }
            $variantCode = 'CAR_STICKER_' . strtoupper($carStickerType);
            $varStmt = $pdo->prepare(
                "SELECT pv.code, pv.unit_amount
                 FROM product_variants pv
                 JOIN products_services ps ON pv.product_id = ps.id
                 WHERE pv.code = ? AND pv.status = 'active' AND ps.status = 'active'"
            );
            $varStmt->execute([$variantCode]);
            $varRow = $varStmt->fetch(PDO::FETCH_ASSOC);

            if ($varRow) {
                $stickerAmount = $varRow['unit_amount'];
                $stickerLabel  = strtolower($varRow['code']);

                // Check good-standing restriction on variant → parent
                $csProduct = $pdo->prepare("SELECT id FROM products_services WHERE code = 'CAR_STICKER' AND status = 'active'");
                $csProduct->execute();
                $csRow = $csProduct->fetch(PDO::FETCH_ASSOC);
                $csVariant = $pdo->prepare("SELECT id FROM product_variants WHERE code = ?");
                $csVariant->execute([$variantCode]);
                $csVarRow = $csVariant->fetch(PDO::FETCH_ASSOC);
                if ($csRow && resolve_good_standing_requirement($pdo, $csVarRow ? (int)$csVarRow['id'] : null, (int)$csRow['id'])) {
                    if (!check_property_good_standing($pdo, $propertyId)) {
                        throw new \Exception('This product requires good standing. The property has overdue dues — please settle them first.');
                    }
                }
            } elseif ($carStickerType === '4wheel' || $carStickerType === '2wheel') {
                // Legacy fallback: allow payment for 4wheel/2wheel if variant/product lookup fails, but enforce good standing
                if (!check_property_good_standing($pdo, $propertyId)) {
                    throw new \Exception('Car sticker payment requires good standing. The property has overdue dues — please settle them first.');
                }
                // Fallback sticker amount and label
                $stickerAmount = ($carStickerType === '4wheel') ? 200.00 : 150.00;
                $stickerLabel = 'car_sticker_' . $carStickerType;
            }

            // Guard: reject a valid-but-unconfigured sticker type (no variant, not legacy) —
            // $stickerLabel stays null and $stickerAmount 0.0, which would otherwise crash
            // get_receipt_type_for_payment() and insert a zero-amount row consuming the OR number.
            if ($stickerLabel === null || $stickerAmount <= 0) {
                throw new \Exception('Car sticker type is not configured. Please set it up in Products & Services.');
            }

            if (bccomp((string)$remaining, (string)$stickerAmount, 2) >= 0) {
                $stickerReceiptType = get_receipt_type_for_payment($stickerLabel, $pdo);
                $stmt = $pdo->prepare(
                    "INSERT INTO payments
                     (property_id, payment_type, amount, or_number, receipt_type,
                      payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $propertyId, $stickerLabel, $stickerAmount, $orNumber, $stickerReceiptType,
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
                $remaining = bcsub((string)$remaining, (string)$stickerAmount, 2);
            }
        }

        // ── Membership fee ───────────────────────────────────────────
        $amountForMembership = 0.0;
        $memPaymentId = null;
        if ($payMembership && $remaining > 0) {
            $membershipDetails = get_membership_fee_details($pdo, $property);
            $membershipDue     = $membershipDetails ? (float)$membershipDetails['amount'] : 0.0;

            // Optional officer choice: how much of this payment settles the membership fee when dues are paid in the
            // same transaction (the rest goes to dues). Without it the membership fee is settled first.
            $membershipChoice = null;
            if ($payDues && $membershipDue > 0 && is_array($data['allocation'] ?? null)
                && array_key_exists('membership', $data['allocation'])) {
                $requested = $data['allocation']['membership'];
                if (!is_numeric($requested)
                    || round((float)$requested, 2) < 0
                    || round((float)$requested, 2) > round($membershipDue, 2)
                    || round((float)$requested, 2) > round((float)$remaining, 2)) {
                    $pdo->rollBack();
                    http_response_code(422);
                    return ['status' => 'error', 'message' => 'The membership share must be between 0 and the membership fee due, and cannot be more than the amount paid.'];
                }
                $membershipChoice = round((float)$requested, 2);
            }

            // Guard: skip when nothing is owed (balance already fully paid → amount 0.0),
            // otherwise a bogus zero-amount row is inserted and the OR number is consumed/duplicated.
            // A chosen share of 0 means dues are settled first and no membership row is written.
            if ($membershipDetails && $membershipDue > 0 && ($membershipChoice === null || $membershipChoice > 0)) {
                $amountForMembership = $membershipChoice ?? min($remaining, $membershipDue);
                $membershipReceiptType = get_receipt_type_for_payment('membership_fee', $pdo);
                $stmt = $pdo->prepare(
                    "INSERT INTO payments
                     (property_id, payment_type, amount, or_number, receipt_type,
                      payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $propertyId, 'membership_fee', $amountForMembership, $orNumber, $membershipReceiptType,
                    $paymentMethod, $referenceNum, $paymentDate, $user_id, $user_id,
                ]);
                $memPaymentId = (int)$pdo->lastInsertId();
                $paymentIdForReceipt = $memPaymentId;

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

            // Remaining due per arrear from FIFO ledger (includes discounts).
            // Critical: after a prior partial, status may be 'partial' and the
            // open balance is remaining_balance — not the original charge amount.
            if (!function_exists('get_property_billing_balance') && !function_exists('build_arrears_ledger')) {
                require_once __DIR__ . '/calculations.php';
            }
            $remainingByArrearId = [];
            try {
                if (function_exists('get_property_billing_balance')) {
                    $bal = get_property_billing_balance($pdo, $propertyId);
                } elseif (function_exists('build_arrears_ledger') && function_exists('get_property_arrears') && function_exists('get_property_payments')) {
                    $discounts = [];
                    try {
                        $dStmt = $pdo->prepare(
                            "SELECT discount_amount, status FROM discount_applications
                             WHERE property_id = ? AND status = 'applied'"
                        );
                        $dStmt->execute([$propertyId]);
                        $discounts = $dStmt->fetchAll(PDO::FETCH_ASSOC);
                    } catch (\Throwable $e) {
                        $discounts = [];
                    }
                    $bal = build_arrears_ledger(
                        get_property_arrears($pdo, $propertyId),
                        get_property_payments($pdo, $propertyId),
                        $discounts
                    );
                } else {
                    $bal = ['ledger' => []];
                }
                foreach ($bal['ledger'] as $row) {
                    $aid = (int)($row['id'] ?? 0);
                    $rem = bcadd((string)($row['remaining_balance'] ?? '0'), '0', 2);
                    if ($aid > 0 && bccomp($rem, '0.01', 2) >= 0) {
                        $remainingByArrearId[$aid] = $rem;
                    }
                }
            } catch (\Throwable $e) {
                error_log('[process_payment] billing balance for FIFO failed: ' . $e->getMessage());
            }

            // Fetch open dues arrears FIFO (unpaid + partial)
            $arrStmt = $pdo->prepare(
                "SELECT id, amount, status FROM arrears
                 WHERE property_id = ? AND type = 'dues'
                   AND status IN ('unpaid', 'partial')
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
                    "SELECT id, amount, status FROM arrears
                     WHERE source_arrear_id = ? AND type = 'penalty'
                       AND status IN ('unpaid', 'partial')
                     ORDER BY year ASC, month ASC"
                );
            }
            $totalPenaltiesPaid = '0.00';
            $amountForDues = number_format((float)$amountForDues, 2, '.', '');
            $invoiceAllocations = []; // Wave 5 phase 2 — FIFO → invoice_payments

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
                    $penaltyId = (int)$penalty['id'];
                    $penaltyAmt = $remainingByArrearId[$penaltyId]
                        ?? bcadd((string)$penalty['amount'], '0', 2);
                    if (bccomp($penaltyAmt, '0.01', 2) < 0) {
                        continue;
                    }
                    $payForPenalty = bccomp($amountForDues, $penaltyAmt, 2) < 0
                        ? $amountForDues : $penaltyAmt;
                    if (bccomp($payForPenalty, $penaltyAmt, 2) >= 0) {
                        $pdo->prepare(
                            "UPDATE arrears SET status = 'paid', sync_status = 0, last_synced_at = NULL WHERE id = ?"
                        )->execute([$penaltyId]);
                    }
                    // Partial: leave original charge amount; FIFO ledger +
                    // sync_arrear_statuses derive remaining due / status.
                    if (bccomp($payForPenalty, '0.01', 2) >= 0) {
                        $invoiceAllocations[] = [
                            'arrear_id' => $penaltyId,
                            'amount'    => $payForPenalty,
                        ];
                    }
                    $totalPenaltiesPaid = bcadd($totalPenaltiesPaid, $payForPenalty, 2);
                    $amountForDues = bcsub($amountForDues, $payForPenalty, 2);
                }

                // Then pay the dues arrear itself
                if (bccomp($amountForDues, '0.01', 2) < 0) {
                    break;
                }
                $arrearId = (int)$arrear['id'];
                $arrearAmt = $remainingByArrearId[$arrearId]
                    ?? bcadd((string)$arrear['amount'], '0', 2);
                if (bccomp($arrearAmt, '0.01', 2) < 0) {
                    continue;
                }
                $payForArrear = bccomp($amountForDues, $arrearAmt, 2) < 0
                    ? $amountForDues : $arrearAmt;
                if (bccomp($payForArrear, $arrearAmt, 2) >= 0) {
                    $pdo->prepare(
                        "UPDATE arrears SET status = 'paid', sync_status = 0, last_synced_at = NULL WHERE id = ?"
                    )->execute([$arrearId]);
                }
                // Partial: do not mutate arrears.amount — original charge stays;
                // remaining due comes from FIFO + sync_arrear_statuses post-commit.
                if (bccomp($payForArrear, '0.01', 2) >= 0) {
                    $invoiceAllocations[] = [
                        'arrear_id' => $arrearId,
                        'amount'    => $payForArrear,
                    ];
                }
                $amountForDues = bcsub($amountForDues, $payForArrear, 2);
            }

            if ($remaining > 0) {
                $duesReceiptType = get_receipt_type_for_payment('monthly_dues', $pdo);
                $stmt = $pdo->prepare(
                    "INSERT INTO payments
                     (property_id, payment_type, amount, or_number, receipt_type,
                      payment_method, reference_number, payment_date, cashier_id, processed_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $propertyId, 'monthly_dues', $remaining, $orNumber, $duesReceiptType,
                    $paymentMethod, $referenceNum, $paymentDate, $user_id, $user_id,
                ]);
                $duesPaymentId       = (int)$pdo->lastInsertId();
                $paymentIdForReceipt = $duesPaymentId;

                // Wave 5 phase 2: dual-write invoice_payments for FIFO-covered charges.
                // Overpay remainder is intentionally not invoiced (advance credit).
                if ($duesPaymentId > 0 && $invoiceAllocations !== []) {
                    try {
                        if (!function_exists('allocate_dues_payment_to_invoices')) {
                            require_once __DIR__ . '/invoices.php';
                        }
                        allocate_dues_payment_to_invoices($pdo, $duesPaymentId, $invoiceAllocations, $user_id);
                    } catch (\Throwable $e) {
                        error_log('[wave5] invoice_payments allocate failed: ' . $e->getMessage());
                    }
                }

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

        // Event bus (H1) — emit payment.approved before commit so it's atomic.
        // Multiple sub-payments may have been created in this transaction
        // (bond, membership, dues). Emit one event per created payment id.
        if (class_exists('EventBus')) {
            foreach ([
                ['id' => $bondPaymentId ?? 0, 'type' => $bondPaymentType ?? 'bond', 'amount' => isset($chargeAmount) ? (string)$chargeAmount : '0', 'or_number' => $arNumber ?? null],
                ['id' => $memPaymentId  ?? 0, 'type' => 'membership_fee',         'amount' => isset($amountForMembership) ? (string)$amountForMembership : '0', 'or_number' => $orNumber ?? null],
                ['id' => $duesPaymentId ?? 0, 'type' => 'monthly_dues',           'amount' => isset($remaining) ? (string)$remaining : '0',           'or_number' => $orNumber ?? null],
            ] as $evt) {
                if ((int)$evt['id'] > 0) {
                    EventBus::emit($pdo, 'payment.approved', [
                        'payment_id'     => (int)$evt['id'],
                        'property_id'    => (int)$propertyId,
                        'payment_type'   => (string)$evt['type'],
                        'amount'         => (string)$evt['amount'],
                        'or_number'      => $evt['or_number'],
                        'payment_method' => $paymentMethod,
                        'payment_date'   => $paymentDate,
                    ], 'payments', 'process_payment', $user_id);
                }
            }
        }

        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        error_log('process_payment failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Payment processing failed. Please try again.'];
    }

    // Event bus dispatch — post-commit, isolated; never throws.
    if (class_exists('EventBus')) {
        try { EventBus::dispatch_pending($pdo); }
        catch (\Throwable $e) { error_log('[EventBus] dispatch after process_payment: ' . $e->getMessage()); }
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
            $duesOnly = bcsub(number_format((float)$remaining, 2, '.', ''), $penaltiesPaid, 2);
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
        if ($carStickerPaymentId && bccomp((string)$stickerAmount, '0', 2) > 0) {
            $label = ucwords(str_replace('_', ' ', str_replace('car_sticker_', '', $stickerLabel)));
            $desc  = "Payment received: Car Sticker ({$label}) - Blk {$blk} Lot {$lot} (OR# {$orNumber})";
            create_payment_journal_entry(
                $pdo, $carStickerPaymentId, 'car_sticker',
                number_format((float)$stickerAmount, 2, '.', ''), $paymentMethod,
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

    // ── Fetch product (M1: include inventory_item_id when column exists) ────
    $hasInvCol = (bool) $pdo->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'products_services'
           AND COLUMN_NAME = 'inventory_item_id' LIMIT 1"
    )->fetchColumn();
    $prodCols = "id, code, name, unit_amount, gl_account, category"
              . ($hasInvCol ? ", inventory_item_id" : "");
    $prod_stmt = $pdo->prepare(
        "SELECT {$prodCols} FROM products_services WHERE id = ? AND status = 'active'"
    );
    $prod_stmt->execute([$product_id]);
    $product = $prod_stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$product) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Product/Service not found or is inactive.'];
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

    // ── Good standing enforcement ────────────────────────────────────────────
    if (resolve_good_standing_requirement($pdo, null, $product_id)) {
        if (!check_property_good_standing($pdo, $property_id)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'This product requires good standing. The property has overdue dues — please settle them first.'];
        }
    }

    // ── Convert product code to payment_type slug ────────────────────────────
    $payment_type = strtolower($product['code']);

    $pdo->beginTransaction();
    try {
        // ── 1. Payment record ────────────────────────────────────────────────
        $adhocReceiptType = get_receipt_type_for_payment($payment_type, $pdo);
        $pay_stmt = $pdo->prepare(
            "INSERT INTO payments
             (property_id, payment_type, amount, or_number, receipt_type,
              payment_method, reference_number, payment_date,
              cashier_id, processed_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $pay_stmt->execute([
            $property_id, $payment_type, $amount, $or_number, $adhocReceiptType,
            $payment_method !== '' ? $payment_method : null,
            $reference_num !== '' ? $reference_num : null,
            $payment_date, $user_id, $user_id,
        ]);
        $payment_id = (int)$pdo->lastInsertId();

        // ── 1a. Inventory deduction (M1) ─────────────────────────────────────
        // If this product is linked to an inventory item, atomically decrement
        // stock inside the same transaction. Rollback (insufficient stock)
        // bubbles up via exception → entire payment is rolled back.
        $invItemId = $hasInvCol ? (int)($product['inventory_item_id'] ?? 0) : 0;
        if ($invItemId > 0) {
            // Quantity sold per service-payment line is always 1 (catalog-driven POS).
            $qtySold = 1;
            $upd = $pdo->prepare(
                "UPDATE inventory
                    SET quantity = quantity - ?
                  WHERE id = ? AND quantity >= ?"
            );
            $upd->execute([$qtySold, $invItemId, $qtySold]);
            if ($upd->rowCount() === 0) {
                throw new \Exception('Insufficient stock for this product. Sale cancelled.');
            }
        }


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

        // Event bus (H1) — emit payment.approved before commit so it's atomic.
        if (class_exists('EventBus')) {
            EventBus::emit($pdo, 'payment.approved', [
                'payment_id'     => (int)$payment_id,
                'property_id'    => (int)$property_id,
                'payment_type'   => (string)$payment_type,
                'amount'         => (string)$amount,
                'or_number'      => $or_number,
                'payment_method' => $payment_method,
                'payment_date'   => $payment_date,
                'invoice_id'     => (int)$invoice_id,
            ], 'payments', 'process_service_payment', $user_id);
        }

        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('process_service_payment error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'An internal error occurred. Please try again.'];
    }

    // Event bus dispatch — post-commit, isolated; never throws.
    if (class_exists('EventBus')) {
        try { EventBus::dispatch_pending($pdo); }
        catch (\Throwable $e) { error_log('[EventBus] dispatch after process_service_payment: ' . $e->getMessage()); }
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

        $newReceiptType = get_receipt_type_for_payment($data['payment_type'], $pdo);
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
        // H8: reverse this payment's invoice applications and recompute the
        // affected invoices, then drop the links. invoice_payments has no FK on
        // payment_id, so without this the rows orphan and the invoice stays
        // "paid" after its payment is deleted.
        $ipStmt = $pdo->prepare("SELECT invoice_id, amount_applied FROM invoice_payments WHERE payment_id = ?");
        $ipStmt->execute([$id]);
        foreach ($ipStmt->fetchAll(PDO::FETCH_ASSOC) as $ap) {
            $invId = (int)$ap['invoice_id'];
            $iv = $pdo->prepare("SELECT total_amount, amount_paid, status FROM invoices WHERE id = ?");
            $iv->execute([$invId]);
            $inv = $iv->fetch(PDO::FETCH_ASSOC);
            if (!$inv || in_array($inv['status'], ['void', 'cancelled'], true)) {
                continue;
            }
            $total   = (float)$inv['total_amount'];
            $newPaid = round(max(0, (float)$inv['amount_paid'] - (float)$ap['amount_applied']), 2);
            $newBal  = round($total - $newPaid, 2);
            $newStat = ($newPaid <= 0) ? 'sent' : (($newPaid >= $total) ? 'paid' : 'partial');
            $pdo->prepare(
                "UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ? WHERE id = ?"
            )->execute([$newPaid, $newBal, $newStat, $invId]);
        }
        $pdo->prepare("DELETE FROM invoice_payments WHERE payment_id = ?")->execute([$id]);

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

            // Reverse linked journal entry — with fallback lookup (L2 fix)
            try {
                $jeId = $deleted['journal_entry_id'] ?? null;
                if (!$jeId) {
                    // Fallback: locate any non-reversing JE sourced from this payment
                    $fbStmt = $pdo->prepare(
                        "SELECT id FROM journal_entries
                         WHERE source_type = 'payment' AND source_id = ? AND entry_type != 'reversing'
                         ORDER BY id DESC LIMIT 1"
                    );
                    $fbStmt->execute([(int)$deleted['id']]);
                    $jeId = $fbStmt->fetchColumn() ?: null;
                }
                if ($jeId) {
                    create_reversing_auto_journal_entry($pdo, (int)$jeId, $user_id);
                }
            } catch (\Throwable $e) {
                error_log('Auto-JE reversal (delete_payment) failed: ' . $e->getMessage());
            }

            // L5: record the voided OR/AR number in the BIR audit gap log
            $orNum = $deleted['or_number'] ?? '';
            if ($orNum !== '' && $orNum !== null && function_exists('log_voided_or_number')) {
                log_voided_or_number($pdo, (string)$orNum, (int)$deleted['id'], $user_id, 'payment_deleted');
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

        // Event bus (H1) — emit before commit so it's atomic with the DELETE.
        if (class_exists('EventBus') && $deleted) {
            EventBus::emit($pdo, 'payment.deleted', [
                'payment_id'        => (int)$deleted['id'],
                'property_id'       => (int)$deleted['property_id'],
                'payment_type'      => $deleted['payment_type'] ?? null,
                'amount'            => (string)($deleted['amount'] ?? '0'),
                'or_number'         => $deleted['or_number'] ?? null,
                'journal_entry_id'  => isset($deleted['journal_entry_id']) ? (int)$deleted['journal_entry_id'] : null,
            ], 'payments', 'delete_payment', $user_id);
        }

        $pdo->commit();
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Event bus dispatch — post-commit, isolated; never throws.
    if (class_exists('EventBus')) {
        try { EventBus::dispatch_pending($pdo); }
        catch (\Throwable $e) { error_log('[EventBus] dispatch after delete_payment: ' . $e->getMessage()); }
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

    $intIds = array_map('intval', $ids);
    // Track properties whose dues classification may change so we can recalc arrears (parity with handle_save_payment).
    $propsToRecalc = [];

    $pdo->beginTransaction();
    try {
        foreach ($updates as $update) {
            $field = $update['field'] ?? '';
            $value = $update['value'] ?? '';

            if (in_array($field, $allowedFields, true) && $value !== '') {
                // Validate the VALUE, not just the field name.
                if ($field === 'processed_by_user_id') {
                    // Must reference an existing user (avoid dangling FK / bogus attribution).
                    $uStmt = $pdo->prepare("SELECT 1 FROM users WHERE id = ?");
                    $uStmt->execute([(int)$value]);
                    if (!$uStmt->fetchColumn()) {
                        throw new \Exception('Invalid processed_by_user_id: user does not exist.');
                    }
                    $value = (int)$value;
                }

                // Capture properties tied to dues payments (old classification) before the change,
                // so stale arrears can be recalculated when payment_type changes dues status.
                if ($field === 'payment_type') {
                    $affStmt = $pdo->prepare(
                        "SELECT DISTINCT property_id FROM payments
                         WHERE id IN ({$placeholders})
                           AND LOWER(payment_type) IN ('monthly_dues','monthly dues')"
                    );
                    $affStmt->execute($intIds);
                    foreach ($affStmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                        $propsToRecalc[(int)$pid] = true;
                    }
                }

                $sql    = "UPDATE payments SET `{$field}` = ?, sync_status = 0, last_synced_at = NULL WHERE id IN ({$placeholders})";
                $params = array_merge([$value], $intIds);
                $pdo->prepare($sql)->execute($params);

                // Auto-update receipt_type when payment_type changes
                if ($field === 'payment_type') {
                    $newRT    = get_receipt_type_for_payment($value, $pdo);
                    $rtParams = array_merge([$newRT], $intIds);
                    $pdo->prepare("UPDATE payments SET receipt_type = ? WHERE id IN ({$placeholders})")
                        ->execute($rtParams);

                    // Capture properties tied to the NEW dues classification as well.
                    if (in_array(strtolower((string)$value), ['monthly_dues', 'monthly dues'], true)) {
                        $newAff = $pdo->prepare(
                            "SELECT DISTINCT property_id FROM payments WHERE id IN ({$placeholders})"
                        );
                        $newAff->execute($intIds);
                        foreach ($newAff->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                            $propsToRecalc[(int)$pid] = true;
                        }
                    }
                }
            }
        }

        // Recalculate arrears for every property whose dues payments were affected.
        foreach (array_keys($propsToRecalc) as $pid) {
            recalculate_property_arrears($pdo, $pid);
        }

        $pdo->commit();

        log_action($pdo, $user_id, 'BULK_PAYMENT_UPDATE', 'Updated ' . count($ids) . ' payment records.');
        return ['status' => 'success', 'message' => count($ids) . ' payment records have been updated successfully.'];
    } catch (\Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Could not update payments. Please try again.'];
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
