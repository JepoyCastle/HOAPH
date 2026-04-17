<?php
declare(strict_types=1);

/**
 * Products & Services Module
 *
 * Handles: CRUD for the products/services catalog used by invoicing.
 */

// ── Get Products & Services ──────────────────────────────────────────────────

function handle_get_products_services(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query("SELECT * FROM products_services ORDER BY sort_order ASC, name ASC");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Save Product/Service ─────────────────────────────────────────────────────

function handle_save_product_service(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id          = isset($data['id']) ? (int)$data['id'] : 0;
    $code        = trim($data['code'] ?? '');
    $name        = trim($data['name'] ?? '');
    $description = trim($data['description'] ?? '');
    $category    = $data['category'] ?? 'other';
    $pricing_type = $data['pricing_type'] ?? 'fixed';
    $unit_amount = (float)($data['unit_amount'] ?? 0);
    $tax_inclusive = isset($data['tax_inclusive']) ? (int)$data['tax_inclusive'] : 1;
    $is_recurring = isset($data['is_recurring']) ? (int)$data['is_recurring'] : 0;
    $recurrence_interval = $data['recurrence_interval'] ?? null;
    $gl_account  = trim($data['gl_account'] ?? '');
    $sort_order  = isset($data['sort_order']) ? (int)$data['sort_order'] : 0;

    if ($code === '' || $name === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Code and Name are required.'];
    }

    $valid_categories = ['dues', 'fee', 'bond', 'penalty', 'service', 'other'];
    $valid_pricing    = ['per_sqm', 'fixed', 'variable'];
    if (!in_array($category, $valid_categories, true)) {
        $category = 'other';
    }
    if (!in_array($pricing_type, $valid_pricing, true)) {
        $pricing_type = 'fixed';
    }
    if (!$is_recurring) {
        $recurrence_interval = null;
    }

    // Check code uniqueness
    $dup_sql = "SELECT id FROM products_services WHERE code = ?" . ($id ? " AND id != ?" : "");
    $dup_stmt = $pdo->prepare($dup_sql);
    $dup_params = [$code];
    if ($id) {
        $dup_params[] = $id;
    }
    $dup_stmt->execute($dup_params);
    if ($dup_stmt->fetch()) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A product/service with this code already exists.'];
    }

    if ($id) {
        $stmt = $pdo->prepare(
            "UPDATE products_services SET code = ?, name = ?, description = ?, category = ?,
             pricing_type = ?, unit_amount = ?, tax_inclusive = ?, is_recurring = ?,
             recurrence_interval = ?, gl_account = ?, sort_order = ?
             WHERE id = ?"
        );
        $stmt->execute([
            $code, $name, $description, $category, $pricing_type, $unit_amount,
            $tax_inclusive, $is_recurring, $recurrence_interval, $gl_account, $sort_order, $id,
        ]);
        log_action($pdo, $user_id, 'product_service_update', "Updated product/service: {$code} ({$name})");
        return ['status' => 'success', 'message' => 'Product/service updated.'];
    }

    $stmt = $pdo->prepare(
        "INSERT INTO products_services
         (code, name, description, category, pricing_type, unit_amount, tax_inclusive,
          is_recurring, recurrence_interval, gl_account, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        $code, $name, $description, $category, $pricing_type, $unit_amount,
        $tax_inclusive, $is_recurring, $recurrence_interval, $gl_account, $sort_order,
    ]);
    log_action($pdo, $user_id, 'product_service_create', "Created product/service: {$code} ({$name})");
    return ['status' => 'success', 'message' => 'Product/service created.', 'id' => $pdo->lastInsertId()];
}

// ── Delete Product/Service ───────────────────────────────────────────────────

function handle_delete_product_service(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'ID required.'];
    }

    // Check if referenced in discount_applications
    $usage_stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM discount_applications da
         JOIN discount_rules dr ON da.discount_rule_id = dr.id
         WHERE dr.applies_to = (SELECT code FROM products_services WHERE id = ?)"
    );
    $usage_stmt->execute([$id]);
    if ((int)$usage_stmt->fetchColumn() > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot delete — this product has associated discount applications. Deactivate it instead.'];
    }

    $ps = $pdo->prepare("SELECT code, name FROM products_services WHERE id = ?");
    $ps->execute([$id]);
    $ps_data = $ps->fetch(PDO::FETCH_ASSOC);

    $pdo->prepare("DELETE FROM products_services WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'product_service_delete', 'Deleted product/service: ' . ($ps_data['code'] ?? $id));
    return ['status' => 'success', 'message' => 'Product/service deleted.'];
}

// ── Toggle Product/Service Status ────────────────────────────────────────────

function handle_toggle_product_service_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'ID required.'];
    }

    $stmt = $pdo->prepare("SELECT id, status, code FROM products_services WHERE id = ?");
    $stmt->execute([$id]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Not found.'];
    }

    $new_status = $item['status'] === 'active' ? 'inactive' : 'active';
    $pdo->prepare("UPDATE products_services SET status = ? WHERE id = ?")->execute([$new_status, $id]);

    log_action($pdo, $user_id, 'product_service_toggle', "Toggled {$item['code']} to {$new_status}");
    return ['status' => 'success', 'message' => 'Status updated.', 'new_status' => $new_status];
}
