<?php
declare(strict_types=1);

/**
 * Products & Services Module
 *
 * Handles: CRUD for the products/services catalog used by invoicing.
 */

/** Product codes that are mandatory for every HOA — cannot be deleted, deactivated, or set to zero. */
const PROTECTED_PRODUCT_CODES = [
    'MONTHLY_DUES',
    'MEMBERSHIP_FEE',
    'BOND_INTERIOR',
    'BOND_EXTERIOR',
];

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

    // Protected products cannot have zero or negative amount
    if (in_array($code, PROTECTED_PRODUCT_CODES, true) && $unit_amount <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'This is a mandatory product — amount must be greater than zero.'];
    }

    // Protected products cannot have their code changed on update
    if ($id) {
        $existing = $pdo->prepare("SELECT code FROM products_services WHERE id = ?");
        $existing->execute([$id]);
        $oldCode = $existing->fetchColumn();
        if ($oldCode && in_array($oldCode, PROTECTED_PRODUCT_CODES, true) && $oldCode !== $code) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Cannot change the code of a mandatory product.'];
        }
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

    // Validate gl_account references a real COA code
    if ($gl_account !== '') {
        $coa_check = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE code = ? LIMIT 1");
        $coa_check->execute([$gl_account]);
        if (!$coa_check->fetchColumn()) {
            http_response_code(400);
            return ['status' => 'error', 'message' => "GL Account code '{$gl_account}' does not exist in the Chart of Accounts."];
        }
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

        // Sync mandatory product changes back to legacy settings (bridge until MySQL event reads catalog)
        sync_catalog_to_settings($pdo, $code, $pricing_type, $unit_amount);

        // Auto-register payment_type lookup value
        sync_product_lookup_value($pdo, $code, $name);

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

    // Auto-register payment_type lookup value
    sync_product_lookup_value($pdo, $code, $name);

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

    // Protected products cannot be deleted
    if ($ps_data && in_array($ps_data['code'], PROTECTED_PRODUCT_CODES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'This is a mandatory product and cannot be deleted. You may only update its details.'];
    }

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

    // Protected products cannot be deactivated
    if ($new_status === 'inactive' && in_array($item['code'], PROTECTED_PRODUCT_CODES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'This is a mandatory product and cannot be deactivated.'];
    }

    $pdo->prepare("UPDATE products_services SET status = ? WHERE id = ?")->execute([$new_status, $id]);

    log_action($pdo, $user_id, 'product_service_toggle', "Toggled {$item['code']} to {$new_status}");
    return ['status' => 'success', 'message' => 'Status updated.', 'new_status' => $new_status];
}

// ── Catalog → Settings Sync (bridge) ─────────────────────────────────────────

/**
 * Sync mandatory catalog product changes back to legacy settings.
 *
 * Keeps settings.pesos_per_sqm / membership_fee_per_sqm in sync until the
 * MySQL event is migrated to read directly from products_services.
 */
function sync_catalog_to_settings(PDO $pdo, string $code, string $pricing_type, float $unit_amount): void
{
    $upsert = $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );

    if ($code === 'MONTHLY_DUES') {
        $mode = ($pricing_type === 'fixed') ? 'flat_rate' : 'per_sqm';
        $upsert->execute(['dues_billing_mode', $mode]);
        if ($mode === 'flat_rate') {
            $upsert->execute(['flat_rate_amount', number_format($unit_amount, 2, '.', '')]);
        } else {
            $upsert->execute(['pesos_per_sqm', number_format($unit_amount, 2, '.', '')]);
        }
    } elseif ($code === 'MEMBERSHIP_FEE') {
        $upsert->execute(['membership_fee_per_sqm', number_format($unit_amount, 2, '.', '')]);
    }
}

// ── Auto-register lookup_values for payment_type ─────────────────────────────

/**
 * Ensure a lookup_values row exists for this product code as a payment_type.
 * Uses INSERT IGNORE so existing manual overrides are never clobbered.
 */
function sync_product_lookup_value(PDO $pdo, string $code, string $name): void
{
    $value = strtolower($code);
    $label = $name;

    $pdo->prepare(
        "INSERT IGNORE INTO lookup_values (category, lookup_key, label, sort_order, is_active)
         VALUES ('payment_type', ?, ?, 999, 1)"
    )->execute([$value, $label]);
}
