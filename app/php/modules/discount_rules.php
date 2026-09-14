<?php
declare(strict_types=1);

/**
 * Discount Rules Module
 *
 * Handles: CRUD for discount rules, status toggling, and application history.
 */

// ── Get Discount Rules ───────────────────────────────────────────────────────

function handle_get_discount_rules(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query("SELECT * FROM discount_rules ORDER BY discount_type ASC, name ASC");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Save Discount Rule ───────────────────────────────────────────────────────

function handle_save_discount_rule(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id                    = isset($data['id']) ? (int)$data['id'] : 0;
    $name                  = trim($data['name'] ?? '');
    $description           = trim($data['description'] ?? '');
    $discount_type         = $data['discount_type'] ?? 'custom';
    $calculation_method    = $data['calculation_method'] ?? 'percentage';
    $discount_value        = (float)($data['discount_value'] ?? 0);
    $applies_to            = trim($data['applies_to'] ?? 'MONTHLY_DUES');
    $min_months_advance    = isset($data['min_months_advance']) && $data['min_months_advance'] !== ''
        ? (int)$data['min_months_advance'] : null;
    $valid_from            = $data['valid_from'] ?? null;
    $valid_until           = $data['valid_until'] ?? null;
    $requires_approval     = isset($data['requires_approval']) ? (int)$data['requires_approval'] : 1;
    $max_uses_per_property = isset($data['max_uses_per_property']) && $data['max_uses_per_property'] !== ''
        ? (int)$data['max_uses_per_property'] : null;

    if ($name === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Name is required.'];
    }
    if ($discount_value <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Discount value must be greater than zero.'];
    }
    if ($calculation_method === 'percentage' && $discount_value > 100) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Percentage discount cannot exceed 100%.'];
    }

    $valid_types   = ['early_payment', 'advance_payment', 'senior_citizen', 'pwd', 'loyalty', 'promo', 'custom'];
    $valid_methods = ['percentage', 'fixed_amount'];
    if (!in_array($discount_type, $valid_types, true)) {
        $discount_type = 'custom';
    }
    if (!in_array($calculation_method, $valid_methods, true)) {
        $calculation_method = 'percentage';
    }

    if ($valid_from && $valid_until && $valid_from > $valid_until) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Valid From date must be before Valid Until date.'];
    }

    $params = [
        $name, $description, $discount_type, $calculation_method, $discount_value,
        $applies_to, $min_months_advance, ($valid_from ?: null), ($valid_until ?: null),
        $requires_approval, $max_uses_per_property,
    ];

    if ($id) {
        $params[] = $id;
        $stmt = $pdo->prepare(
            "UPDATE discount_rules SET
             name = ?, description = ?, discount_type = ?, calculation_method = ?,
             discount_value = ?, applies_to = ?, min_months_advance = ?,
             valid_from = ?, valid_until = ?, requires_approval = ?, max_uses_per_property = ?
             WHERE id = ?"
        );
        $stmt->execute($params);
        log_action($pdo, $user_id, 'discount_rule_update', "Updated discount rule: {$name}");
        return ['status' => 'success', 'message' => 'Discount rule updated.'];
    }

    $stmt = $pdo->prepare(
        "INSERT INTO discount_rules
         (name, description, discount_type, calculation_method, discount_value,
          applies_to, min_months_advance, valid_from, valid_until,
          requires_approval, max_uses_per_property)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute($params);
    log_action($pdo, $user_id, 'discount_rule_create', "Created discount rule: {$name}");
    return ['status' => 'success', 'message' => 'Discount rule created.', 'id' => $pdo->lastInsertId()];
}

// ── Delete Discount Rule ─────────────────────────────────────────────────────

function handle_delete_discount_rule(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'ID required.'];
    }

    $usage_stmt = $pdo->prepare("SELECT COUNT(*) FROM discount_applications WHERE discount_rule_id = ?");
    $usage_stmt->execute([$id]);
    if ((int)$usage_stmt->fetchColumn() > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot delete — this rule has been applied to payments. Deactivate it instead.'];
    }

    $dr = $pdo->prepare("SELECT name FROM discount_rules WHERE id = ?");
    $dr->execute([$id]);
    $dr_data = $dr->fetch(PDO::FETCH_ASSOC);

    $pdo->prepare("DELETE FROM discount_rules WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'discount_rule_delete', 'Deleted discount rule: ' . ($dr_data['name'] ?? $id));
    return ['status' => 'success', 'message' => 'Discount rule deleted.'];
}

// ── Toggle Discount Rule Status ──────────────────────────────────────────────

function handle_toggle_discount_rule_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'ID required.'];
    }

    $stmt = $pdo->prepare("SELECT id, status, name FROM discount_rules WHERE id = ?");
    $stmt->execute([$id]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Not found.'];
    }

    $new_status = $item['status'] === 'active' ? 'inactive' : 'active';
    $pdo->prepare("UPDATE discount_rules SET status = ? WHERE id = ?")->execute([$new_status, $id]);

    log_action($pdo, $user_id, 'discount_rule_toggle', "Toggled discount rule '{$item['name']}' to {$new_status}");
    return ['status' => 'success', 'message' => 'Status updated.', 'new_status' => $new_status];
}

// ── Get Discount Applications ────────────────────────────────────────────────

function handle_get_discount_applications(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = isset($_GET['property_id']) ? (int)$_GET['property_id'] : 0;

    $sql = "SELECT da.*, dr.name AS rule_name, dr.discount_type, p.block, p.lot,
                   u1.first_name AS applied_first, u1.last_name AS applied_last,
                   u2.first_name AS approved_first, u2.last_name AS approved_last
            FROM discount_applications da
            JOIN discount_rules dr ON da.discount_rule_id = dr.id
            LEFT JOIN properties p ON da.property_id = p.id
            LEFT JOIN users u1 ON da.applied_by = u1.id
            LEFT JOIN users u2 ON da.approved_by = u2.id";

    if ($property_id) {
        $sql .= " WHERE da.property_id = ?";
        $stmt = $pdo->prepare($sql . " ORDER BY da.created_at DESC");
        $stmt->execute([$property_id]);
    } else {
        $stmt = $pdo->query($sql . " ORDER BY da.created_at DESC LIMIT 500");
    }

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Cross-module wiring (#79): apply a discount to a payment ─────────────────

/**
 * List discount rules eligible for a specific payment.
 * Match criteria: rule active, today within valid_from/valid_until,
 * applies_to = ALL or applies_to matches the payment's payment_type code,
 * max_uses_per_property not exceeded for the payment's property.
 */
function handle_get_eligible_discounts_for_payment(
    PDO $pdo,
    array $data,
    int $user_id,
    string $role,
    bool $granted
): array
{
    $payment_id = (int)($data['payment_id'] ?? $_GET['payment_id'] ?? 0);
    if (!$payment_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'payment_id required.'];
    }

    $payStmt = $pdo->prepare(
        "SELECT id, property_id, payment_type, amount FROM payments WHERE id = ?"
    );
    $payStmt->execute([$payment_id]);
    $payment = $payStmt->fetch(PDO::FETCH_ASSOC);
    if (!$payment) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment not found.'];
    }

    $payCode = strtoupper((string)$payment['payment_type']);
    $today   = date('Y-m-d');
    // Qualification inputs (mirror handle_apply_discount_to_payment): months this
    // payment covers in advance, and staff confirmation for restricted types.
    $months_advance = (int)($data['months_advance'] ?? $_GET['months_advance'] ?? 0);
    $eligibility_confirmed = !empty($data['eligibility_confirmed'] ?? $_GET['eligibility_confirmed'] ?? null);

    $rulesStmt = $pdo->prepare(
        "SELECT * FROM discount_rules
         WHERE status = 'active'
           AND (UPPER(applies_to) = ? OR applies_to = 'ALL')
           AND (valid_from IS NULL OR valid_from <= ?)
           AND (valid_until IS NULL OR valid_until >= ?)
         ORDER BY discount_type ASC, name ASC"
    );
    $rulesStmt->execute([$payCode, $today, $today]);
    $rules = $rulesStmt->fetchAll(PDO::FETCH_ASSOC);

    // Filter by max_uses_per_property
    $usageStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM discount_applications
         WHERE discount_rule_id = ? AND property_id = ? AND status IN ('applied','pending_approval')"
    );
    $eligible = [];
    foreach ($rules as $rule) {
        // Skip restricted types unless the resident's eligibility is confirmed,
        // and advance-payment rules whose min_months_advance is not met.
        if (in_array($rule['discount_type'], ['senior_citizen', 'pwd'], true) && !$eligibility_confirmed) {
            continue;
        }
        if ($rule['min_months_advance'] !== null && $rule['min_months_advance'] !== ''
            && $months_advance < (int)$rule['min_months_advance']) {
            continue;
        }
        $maxUses = $rule['max_uses_per_property'];
        if ($maxUses !== null && $maxUses !== '') {
            $usageStmt->execute([$rule['id'], $payment['property_id']]);
            $used = (int)$usageStmt->fetchColumn();
            if ($used >= (int)$maxUses) {
                continue;
            }
        }
        // Compute preview discount amount
        $original = (float)$payment['amount'];
        $value    = (float)$rule['discount_value'];
        $disc     = $rule['calculation_method'] === 'percentage'
            ? round($original * $value / 100, 2)
            : round(min($value, $original), 2);
        $rule['preview_discount_amount'] = $disc;
        $rule['preview_final_amount']    = round($original - $disc, 2);
        $eligible[] = $rule;
    }

    return [
        'status'  => 'success',
        'payment' => $payment,
        'data'    => $eligible,
    ];
}

/**
 * Apply a discount rule to a payment by inserting a discount_applications row.
 * Does NOT mutate the payment amount — discount is tracked as a separate
 * record so accounting and audit history are preserved.
 */
function handle_apply_discount_to_payment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $payment_id      = (int)($data['payment_id'] ?? 0);
    $discount_rule_id = (int)($data['discount_rule_id'] ?? 0);
    $notes           = trim((string)($data['notes'] ?? ''));
    // Months this payment covers in advance (caller-supplied, mirrors the POS
    // advance_months concept) — used to enforce a rule's min_months_advance.
    $months_advance  = isset($data['months_advance']) ? (int)$data['months_advance'] : 0;
    // Staff acknowledgement that the resident qualifies for a restricted
    // (senior_citizen/pwd) discount. No resident senior/PWD flag exists in the
    // schema, so we require an explicit confirmation instead of silently granting.
    $eligibility_confirmed = !empty($data['eligibility_confirmed']);

    if (!$payment_id || !$discount_rule_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'payment_id and discount_rule_id are required.'];
    }

    $pdo->beginTransaction();
    try {
        $payStmt = $pdo->prepare(
            "SELECT id, property_id, payment_type, amount FROM payments WHERE id = ? FOR UPDATE"
        );
        $payStmt->execute([$payment_id]);
        $payment = $payStmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            $pdo->rollBack();
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Payment not found.'];
        }

        $ruleStmt = $pdo->prepare("SELECT * FROM discount_rules WHERE id = ?");
        $ruleStmt->execute([$discount_rule_id]);
        $rule = $ruleStmt->fetch(PDO::FETCH_ASSOC);
        if (!$rule) {
            $pdo->rollBack();
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Discount rule not found.'];
        }
        if ($rule['status'] !== 'active') {
            $pdo->rollBack();
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Discount rule is not active.'];
        }

        $today = date('Y-m-d');
        if ($rule['valid_from'] && $rule['valid_from'] > $today) {
            $pdo->rollBack();
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Discount rule is not yet valid.'];
        }
        if ($rule['valid_until'] && $rule['valid_until'] < $today) {
            $pdo->rollBack();
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Discount rule has expired.'];
        }

        // Applicability: ALL, or matches payment_type code
        $payCode = strtoupper((string)$payment['payment_type']);
        $applies = strtoupper((string)$rule['applies_to']);
        if ($applies !== 'ALL' && $applies !== $payCode) {
            $pdo->rollBack();
            http_response_code(400);
            $msg = "This discount only applies to '{$rule['applies_to']}', not '{$payment['payment_type']}'.";
            return ['status' => 'error', 'message' => $msg];
        }

        // Qualification: restricted discount types require explicit staff
        // confirmation that the resident qualifies (no resident senior/PWD flag
        // exists to validate against automatically).
        if (in_array($rule['discount_type'], ['senior_citizen', 'pwd'], true) && !$eligibility_confirmed) {
            $pdo->rollBack();
            http_response_code(400);
            return ['status' => 'error', 'message' => "This '{$rule['discount_type']}' discount requires confirmation that the resident qualifies."];
        }

        // Qualification: enforce the rule's minimum months paid in advance.
        if ($rule['min_months_advance'] !== null && $rule['min_months_advance'] !== ''
            && $months_advance < (int)$rule['min_months_advance']) {
            $pdo->rollBack();
            http_response_code(400);
            return ['status' => 'error', 'message' => "This discount requires paying at least {$rule['min_months_advance']} months in advance."];
        }

        // Max uses per property
        if ($rule['max_uses_per_property'] !== null && $rule['max_uses_per_property'] !== '') {
            $u = $pdo->prepare(
                "SELECT COUNT(*) FROM discount_applications
                 WHERE discount_rule_id = ? AND property_id = ? AND status IN ('applied','pending_approval')"
            );
            $u->execute([$discount_rule_id, $payment['property_id']]);
            if ((int)$u->fetchColumn() >= (int)$rule['max_uses_per_property']) {
                $pdo->rollBack();
                http_response_code(400);
                return ['status' => 'error', 'message' => 'Maximum uses of this discount for this property reached.'];
            }
        }

        // Disallow duplicate application of same rule to same payment
        $dup = $pdo->prepare(
            "SELECT id FROM discount_applications
             WHERE payment_id = ? AND discount_rule_id = ? AND status IN ('applied','pending_approval')"
        );
        $dup->execute([$payment_id, $discount_rule_id]);
        if ($dup->fetchColumn()) {
            $pdo->rollBack();
            http_response_code(400);
            return ['status' => 'error', 'message' => 'This discount is already applied to this payment.'];
        }

        $original = (float)$payment['amount'];
        $value    = (float)$rule['discount_value'];
        $discount = $rule['calculation_method'] === 'percentage'
            ? round($original * $value / 100, 2)
            : round(min($value, $original), 2);
        $final    = round($original - $discount, 2);

        // Cumulative cap: the sum of all live discounts on this payment must not
        // exceed the payment amount (prevents stacking distinct rules past 100%).
        $sumStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(discount_amount), 0) FROM discount_applications
             WHERE payment_id = ? AND status IN ('applied','pending_approval')"
        );
        $sumStmt->execute([$payment_id]);
        $priorDiscount = (float)$sumStmt->fetchColumn();
        if (round($priorDiscount + $discount, 2) > $original) {
            $pdo->rollBack();
            http_response_code(400);
            $remaining = round(max(0, $original - $priorDiscount), 2);
            return ['status' => 'error', 'message' => "Total discounts would exceed the payment amount. At most P{$remaining} of additional discount can be applied."];
        }

        $needsApproval = ((int)$rule['requires_approval']) === 1;
        $status = $needsApproval ? 'pending_approval' : 'applied';

        $ins = $pdo->prepare(
            "INSERT INTO discount_applications
             (discount_rule_id, property_id, payment_id, original_amount, discount_amount, final_amount,
              applied_by, approved_by, status, notes, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $ins->execute([
            $discount_rule_id,
            $payment['property_id'],
            $payment_id,
            $original,
            $discount,
            $final,
            $user_id,
            $needsApproval ? null : $user_id,
            $status,
            $notes !== '' ? $notes : null,
        ]);
        $appId = (int)$pdo->lastInsertId();

        $msg = "Applied discount '{$rule['name']}' (-P{$discount}) to payment #{$payment_id}";
        log_action($pdo, $user_id, 'discount_apply', $msg);

        $pdo->commit();

        // Workflow Engine bridge: kick off an approval workflow when the
        // discount requires approval AND a workflow is mapped. Done OUTSIDE
        // the transaction so engine failures cannot orphan the application.
        if ($needsApproval) {
            require_once dirname(__DIR__) . '/workflow_bridge.php';
            wf_bridge_start($pdo, 'discount_application', $appId, $user_id);
        }

        return [
            'status'  => 'success',
            'message' => $needsApproval
                ? 'Discount submitted for approval.'
                : 'Discount applied successfully.',
            'application_id'   => $appId,
            'discount_amount'  => $discount,
            'final_amount'     => $final,
            'requires_approval' => $needsApproval,
        ];
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Approve a pending_approval discount application.
 *
 * If the workflow engine is mapped for 'discount_application', the legacy
 * status is only mirrored to 'applied' once the workflow's terminal step
 * completes; intermediate steps return early without changing the row.
 *
 * @param array{id:int, notes?:string} $data
 */
function handle_approve_discount_application(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may approve discount applications.'];
    }
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Application ID required.'];
    }
    $notes = trim((string)($data['notes'] ?? ''));

    $stmt = $pdo->prepare("SELECT id, status FROM discount_applications WHERE id = ?");
    $stmt->execute([$id]);
    $app = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$app) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Application not found.'];
    }
    if ($app['status'] !== 'pending_approval') {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Cannot approve from status '{$app['status']}'."];
    }

    require_once dirname(__DIR__) . '/workflow_bridge.php';
    $wf = wf_bridge_advance($pdo, 'discount_application', $id, $user_id, $role, $notes);
    if (!empty($wf['error'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => $wf['error']];
    }
    if ($wf['handled'] && empty($wf['completed'])) {
        log_action($pdo, $user_id, 'discount_approve_step', "Workflow step advanced for discount application #{$id}");
        return ['status' => 'success', 'message' => 'Workflow step approved. Application remains pending until final step.'];
    }

    $pdo->prepare(
        "UPDATE discount_applications SET status = 'applied', approved_by = ? WHERE id = ?"
    )->execute([$user_id, $id]);

    log_action($pdo, $user_id, 'discount_approve', "Approved discount application #{$id}");
    return ['status' => 'success', 'message' => 'Discount application approved.'];
}

/**
 * Reject a pending_approval discount application.
 *
 * @param array{id:int, reason?:string} $data
 */
function handle_reject_discount_application(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may reject discount applications.'];
    }
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Application ID required.'];
    }
    $reason = trim((string)($data['reason'] ?? ''));

    $stmt = $pdo->prepare("SELECT id, status, notes FROM discount_applications WHERE id = ?");
    $stmt->execute([$id]);
    $app = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$app) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Application not found.'];
    }
    if ($app['status'] !== 'pending_approval') {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Cannot reject from status '{$app['status']}'."];
    }

    require_once dirname(__DIR__) . '/workflow_bridge.php';
    $wf = wf_bridge_reject($pdo, 'discount_application', $id, $user_id, $role, $reason);
    if (!empty($wf['error'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => $wf['error']];
    }

    $note = trim(($app['notes'] ?? '') . "\n[REJECTED by user {$user_id}: {$reason}]");
    $pdo->prepare("UPDATE discount_applications SET status = 'rejected', notes = ? WHERE id = ?")
        ->execute([$note, $id]);

    log_action($pdo, $user_id, 'discount_reject', "Rejected discount application #{$id}");
    return ['status' => 'success', 'message' => 'Discount application rejected.'];
}

/**
 * Reverse a discount application (rolls back the discount, marks status=reversed).
 */
function handle_reverse_discount_application(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    $reason = trim((string)($data['reason'] ?? ''));
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Application ID required.'];
    }
    $stmt = $pdo->prepare("SELECT * FROM discount_applications WHERE id = ?");
    $stmt->execute([$id]);
    $app = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$app) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Application not found.'];
    }
    if ($app['status'] === 'reversed') {
        return ['status' => 'success', 'message' => 'Already reversed.'];
    }
    $note = trim(($app['notes'] ?? '') . "\n[REVERSED by user {$user_id}: {$reason}]");
    $pdo->prepare("UPDATE discount_applications SET status = 'reversed', notes = ? WHERE id = ?")
        ->execute([$note, $id]);
    log_action($pdo, $user_id, 'discount_reverse', "Reversed discount application #{$id}");
    return ['status' => 'success', 'message' => 'Discount reversed.'];
}
