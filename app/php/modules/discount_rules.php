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
