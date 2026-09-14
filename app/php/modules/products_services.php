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
    'BOND_NR_INTERIOR',
    'BOND_NR_EXTERIOR',
    'CAR_STICKER',
];

// ── Get Products & Services ──────────────────────────────────────────────────

function handle_get_products_services(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query(
        "SELECT ps.*,
                (SELECT COUNT(*) FROM product_variants pv WHERE pv.product_id = ps.id) AS variants_count
         FROM products_services ps
         ORDER BY ps.sort_order ASC, ps.name ASC"
    );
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
    $unit_amount_raw = $data['unit_amount'] ?? '';
    if (!is_numeric($unit_amount_raw)) {
        $unit_amount_raw = '0';
    }
    $unit_amount = bcadd((string)$unit_amount_raw, '0', 2);
    $tax_inclusive = isset($data['tax_inclusive']) ? (int)$data['tax_inclusive'] : 1;
    $is_recurring = isset($data['is_recurring']) ? (int)$data['is_recurring'] : 0;
    $recurrence_interval = $data['recurrence_interval'] ?? null;
    $gl_account  = trim($data['gl_account'] ?? '');
    $sort_order  = isset($data['sort_order']) ? (int)$data['sort_order'] : 0;
    $has_variants = isset($data['has_variants']) ? (int)$data['has_variants'] : 0;
    $requires_good_standing = isset($data['requires_good_standing']) ? (int)$data['requires_good_standing'] : 0;
    $receipt_type = strtoupper(trim((string)($data['receipt_type'] ?? 'OR')));
    if (!in_array($receipt_type, ['OR', 'AR'], true)) {
        $receipt_type = 'OR';
    }
    // M1: optional inventory link (nullable INT FK to inventory.id)
    $inventory_item_id = isset($data['inventory_item_id']) && $data['inventory_item_id'] !== ''
        ? (int)$data['inventory_item_id']
        : null;

    if ($code === '' || $name === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Code and Name are required.'];
    }

    // Protected products cannot have zero or negative amount (skip for variant parents — price lives on variants)
    if (in_array($code, PROTECTED_PRODUCT_CODES, true) && !$has_variants && bccomp($unit_amount, '0.00', 2) <= 0) {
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

    $valid_categories = ['dues', 'fee', 'bond', 'penalty', 'product', 'service', 'other'];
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

    // Detect if requires_good_standing column exists (migration 016)
    $hasGsCol = false;
    try {
        $colCheck = $pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products_services' AND COLUMN_NAME = 'requires_good_standing' LIMIT 1");
        $hasGsCol = (bool)$colCheck->fetchColumn();
    } catch (\Throwable $e) {
        // ignore
    }

    // Detect if receipt_type column exists (migration 024)
    $hasRtCol = false;
    try {
        $rtCheck = $pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products_services' AND COLUMN_NAME = 'receipt_type' LIMIT 1");
        $hasRtCol = (bool)$rtCheck->fetchColumn();
    } catch (\Throwable $e) {
        // ignore
    }

    // Detect if inventory_item_id column exists (migration 026)
    $hasInvCol = false;
    try {
        $invCheck = $pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products_services' AND COLUMN_NAME = 'inventory_item_id' LIMIT 1");
        $hasInvCol = (bool)$invCheck->fetchColumn();
    } catch (\Throwable $e) {
        // ignore
    }
    // Validate inventory_item_id references a real inventory row
    if ($hasInvCol && $inventory_item_id !== null) {
        $invChk = $pdo->prepare("SELECT id FROM inventory WHERE id = ? LIMIT 1");
        $invChk->execute([$inventory_item_id]);
        if (!$invChk->fetchColumn()) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Linked inventory item does not exist.'];
        }
    }

    if ($id) {
        $setClauses = "code = ?, name = ?, description = ?, category = ?,
             pricing_type = ?, unit_amount = ?, tax_inclusive = ?, is_recurring = ?,
             recurrence_interval = ?, gl_account = ?, sort_order = ?, has_variants = ?";
        $params = [
            $code, $name, $description, $category, $pricing_type, $unit_amount,
            $tax_inclusive, $is_recurring, $recurrence_interval, $gl_account, $sort_order, $has_variants,
        ];
        if ($hasGsCol) {
            $setClauses .= ", requires_good_standing = ?";
            $params[] = $requires_good_standing;
        }
        if ($hasRtCol) {
            $setClauses .= ", receipt_type = ?";
            $params[] = $receipt_type;
        }
        if ($hasInvCol) {
            $setClauses .= ", inventory_item_id = ?";
            $params[] = $inventory_item_id;
        }
        $params[] = $id;
        $stmt = $pdo->prepare("UPDATE products_services SET {$setClauses} WHERE id = ?");
        $stmt->execute($params);
        log_action($pdo, $user_id, 'product_service_update', "Updated product/service: {$code} ({$name})");

        // Sync mandatory product changes back to legacy settings (bridge until MySQL event reads catalog).
        // Skip for variant parents: their unit_amount is a placeholder (price lives on variants) and the
        // zero-price guard at line 69 is bypassed for them, so syncing would zero out live billing settings.
        if (!$has_variants) {
            sync_catalog_to_settings($pdo, $code, $pricing_type, $unit_amount);
        }

        // Auto-register payment_type lookup value
        sync_product_lookup_value($pdo, $code, $name);

        return ['status' => 'success', 'message' => 'Product/service updated.'];
    }

    $cols = "code, name, description, category, pricing_type, unit_amount, tax_inclusive,
          is_recurring, recurrence_interval, gl_account, sort_order, has_variants";
    $placeholders = "?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?";
    $params = [
        $code, $name, $description, $category, $pricing_type, $unit_amount,
        $tax_inclusive, $is_recurring, $recurrence_interval, $gl_account, $sort_order, $has_variants,
    ];
    if ($hasGsCol) {
        $cols .= ", requires_good_standing";
        $placeholders .= ", ?";
        $params[] = $requires_good_standing;
    }
    if ($hasRtCol) {
        $cols .= ", receipt_type";
        $placeholders .= ", ?";
        $params[] = $receipt_type;
    }
    if ($hasInvCol) {
        $cols .= ", inventory_item_id";
        $placeholders .= ", ?";
        $params[] = $inventory_item_id;
    }
    $stmt = $pdo->prepare("INSERT INTO products_services ({$cols}) VALUES ({$placeholders})");
    $stmt->execute($params);
    $new_id = $pdo->lastInsertId();
    log_action($pdo, $user_id, 'product_service_create', "Created product/service: {$code} ({$name})");

    // Auto-register payment_type lookup value
    sync_product_lookup_value($pdo, $code, $name);

    return ['status' => 'success', 'message' => 'Product/service created.', 'id' => $new_id];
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

    $ps = $pdo->prepare("SELECT code, name, is_system FROM products_services WHERE id = ?");
    $ps->execute([$id]);
    $ps_data = $ps->fetch(PDO::FETCH_ASSOC);

    // System products cannot be deleted (is_system flag OR legacy protected-codes constant)
    $isSystem = $ps_data && ((int)($ps_data['is_system'] ?? 0) === 1 || in_array($ps_data['code'], PROTECTED_PRODUCT_CODES, true));
    if ($isSystem) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'This is a system-required product and cannot be deleted. You may only update its details.'];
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

    $stmt = $pdo->prepare("SELECT id, status, code, is_system FROM products_services WHERE id = ?");
    $stmt->execute([$id]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Not found.'];
    }

    $new_status = $item['status'] === 'active' ? 'inactive' : 'active';

    // System products cannot be deactivated
    $isSystem = (int)($item['is_system'] ?? 0) === 1 || in_array($item['code'], PROTECTED_PRODUCT_CODES, true);
    if ($new_status === 'inactive' && $isSystem) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'This is a system-required product and cannot be deactivated.'];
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
function sync_catalog_to_settings(PDO $pdo, string $code, string $pricing_type, string|float $unit_amount): void
{
    $upsert = $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );

    $amount_str = is_string($unit_amount) ? $unit_amount : number_format($unit_amount, 2, '.', '');

    if ($code === 'MONTHLY_DUES') {
        $mode = ($pricing_type === 'fixed') ? 'flat_rate' : 'per_sqm';
        $upsert->execute(['dues_billing_mode', $mode]);
        if ($mode === 'flat_rate') {
            $upsert->execute(['flat_rate_amount', $amount_str]);
        } else {
            $upsert->execute(['pesos_per_sqm', $amount_str]);
        }
    } elseif ($code === 'MEMBERSHIP_FEE') {
        $upsert->execute(['membership_fee_per_sqm', $amount_str]);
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

// ── Cross-module relationship handlers (#79) ─────────────────────────────────

/**
 * Get product usage stats: how many invoice line items reference this product,
 * total billed, last-used date. Used by the cross-module overlay.
 */
function handle_get_product_usage(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Product ID required.'];
    }

    $invStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT i.id) AS invoice_count,
                COUNT(ii.id)         AS line_item_count,
                COALESCE(SUM(ii.amount), 0) AS total_billed,
                MAX(i.issue_date)    AS last_used
         FROM invoice_items ii
         JOIN invoices i ON ii.invoice_id = i.id
         WHERE ii.product_service_id = ? AND i.status NOT IN ('void','cancelled')"
    );
    $invStmt->execute([$id]);
    $invStats = $invStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $payStmt = $pdo->prepare(
        "SELECT p.code,
                COUNT(pay.id)             AS payment_count,
                COALESCE(SUM(pay.amount), 0) AS total_collected
         FROM products_services p
         LEFT JOIN payments pay ON LOWER(pay.payment_type) = LOWER(p.code)
         WHERE p.id = ?
         GROUP BY p.id"
    );
    $payStmt->execute([$id]);
    $payStats = $payStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'status' => 'success',
        'data'   => [
            'invoice_count'   => (int)($invStats['invoice_count'] ?? 0),
            'line_item_count' => (int)($invStats['line_item_count'] ?? 0),
            'total_billed'    => (float)($invStats['total_billed'] ?? 0),
            'last_used'       => $invStats['last_used'] ?? null,
            'payment_count'   => (int)($payStats['payment_count'] ?? 0),
            'total_collected' => (float)($payStats['total_collected'] ?? 0),
        ],
    ];
}

/**
 * Get all currently-active discount rules that apply to a given product code
 * (matches when applies_to = ALL or applies_to = the product code).
 */
function handle_get_discounts_for_product(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $code = trim((string)($data['code'] ?? $_GET['code'] ?? ''));
    if ($code === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Product code required.'];
    }

    $today = date('Y-m-d');
    $stmt = $pdo->prepare(
        "SELECT id, name, description, discount_type, calculation_method, discount_value,
                applies_to, min_months_advance, valid_from, valid_until,
                requires_approval, max_uses_per_property, status
         FROM discount_rules
         WHERE (applies_to = ? OR applies_to = 'ALL')
           AND status = 'active'
           AND (valid_from IS NULL OR valid_from <= ?)
           AND (valid_until IS NULL OR valid_until >= ?)
         ORDER BY discount_type ASC, name ASC"
    );
    $stmt->execute([$code, $today, $today]);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

