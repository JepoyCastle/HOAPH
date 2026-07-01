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
    if (!empty($filters['month']) && is_numeric($filters['month'])) {
        $where[] = "MONTH(i.issue_date) = ?";
        $params[] = (int)$filters['month'];
    }
    if (!empty($filters['year']) && is_numeric($filters['year'])) {
        $where[] = "YEAR(i.issue_date) = ?";
        $params[] = (int)$filters['year'];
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
        if ($s === 'paid') {
            $stats['total_collected'] = (float)$r['total_paid'];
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

function handle_apply_payment_to_invoice(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $invoice_id     = (int)($data['invoice_id'] ?? 0);
    $payment_id     = (int)($data['payment_id'] ?? 0);
    $amount_applied = round((float)($data['amount_applied'] ?? 0), 2);

    if ($amount_applied <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Payment amount must be positive.'];
    }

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
    $paymentAmount = (float)$paymentAmount;

    $dup_check = $pdo->prepare("SELECT id FROM invoice_payments WHERE invoice_id = ? AND payment_id = ?");
    $dup_check->execute([$invoice_id, $payment_id]);
    if ($dup_check->fetchColumn()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This payment is already linked to this invoice.'];
    }

    // H6: never apply more than the invoice's remaining balance OR the payment's
    // still-unallocated amount. Prevents over-application (amount_paid > total) and
    // double-crediting one payment across multiple invoices.
    $invoiceRemaining = round((float)$invoice['total_amount'] - (float)$invoice['amount_paid'], 2);
    $allocStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE payment_id = ?");
    $allocStmt->execute([$payment_id]);
    $paymentRemaining = round($paymentAmount - (float)$allocStmt->fetchColumn(), 2);
    $maxApplicable = min($invoiceRemaining, $paymentRemaining);
    if ($maxApplicable <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Nothing to apply — the invoice is already settled or this payment is fully allocated.'];
    }
    if ($amount_applied > $maxApplicable + 0.001) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Amount exceeds the applicable maximum of PHP '
            . number_format($maxApplicable, 2) . ' (invoice balance PHP ' . number_format($invoiceRemaining, 2)
            . ', unallocated payment PHP ' . number_format($paymentRemaining, 2) . ').'];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO invoice_payments (invoice_id, payment_id, amount_applied, applied_by)
             VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$invoice_id, $payment_id, $amount_applied, $user_id]);

        $total_paid_stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount_applied), 0) FROM invoice_payments WHERE invoice_id = ?"
        );
        $total_paid_stmt->execute([$invoice_id]);
        $new_amount_paid = (float)$total_paid_stmt->fetchColumn();
        $new_balance = round((float)$invoice['total_amount'] - $new_amount_paid, 2);
        $new_status = ($new_balance <= 0.01) ? 'paid' : 'partial';

        $paid_at_sql = ($new_status === 'paid') ? 'NOW()' : 'paid_at';
        $upd = $pdo->prepare(
            "UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ?, paid_at = {$paid_at_sql}
             WHERE id = ?"
        );
        $upd->execute([$new_amount_paid, max(0, $new_balance), $new_status, $invoice_id]);

        $pdo->commit();
        return [
            'status'      => 'success',
            'new_status'  => $new_status,
            'amount_paid' => $new_amount_paid,
            'balance_due' => max(0, $new_balance),
        ];
    } catch (\Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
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
