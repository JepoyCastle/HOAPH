<?php
declare(strict_types=1);

/**
 * Product Variants Module
 *
 * Handles: CRUD for product variants (sub-items of a product/service).
 * Example: CAR_STICKER → CAR_STICKER_4WHEEL, CAR_STICKER_2WHEEL
 */

// ── Get Variants for a Product ───────────────────────────────────────────────

function handle_get_product_variants(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $product_id = (int)($data['product_id'] ?? 0);
    if ($product_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Valid product_id is required.'];
    }

    // Verify parent product exists
    $parent_stmt = $pdo->prepare("SELECT id, code, name FROM products_services WHERE id = ?");
    $parent_stmt->execute([$product_id]);
    $parent = $parent_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$parent) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Product not found.'];
    }

    $stmt = $pdo->prepare(
        "SELECT id, product_id, code, name, description, unit_amount, sort_order, status,
                requires_good_standing, created_at, updated_at
         FROM product_variants
         WHERE product_id = ?
         ORDER BY sort_order ASC, name ASC"
    );
    $stmt->execute([$product_id]);

    return [
        'status'  => 'success',
        'product' => $parent,
        'data'    => $stmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

// ── Save (Create or Update) a Product Variant ────────────────────────────────

function handle_save_product_variant(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $id          = (int)($data['id'] ?? 0);
    $product_id  = (int)($data['product_id'] ?? 0);
    $code        = strtoupper(trim($data['code'] ?? ''));
    $name        = trim($data['name'] ?? '');
    $description = trim($data['description'] ?? '');
    $unit_amount = $data['unit_amount'] ?? '';
    $sort_order  = (int)($data['sort_order'] ?? 0);

    // Three-state: null = inherit from parent, 0 = anyone, 1 = restricted
    $requires_good_standing = null;
    if (isset($data['requires_good_standing']) && $data['requires_good_standing'] !== '' && $data['requires_good_standing'] !== 'inherit') {
        $requires_good_standing = (int)$data['requires_good_standing'];
    }

    // ── Validate required fields ──
    if ($product_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Valid product_id is required.'];
    }
    if ($code === '' || $name === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Code and Name are required.'];
    }
    if (strlen($code) > 50) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Variant code must not exceed 50 characters.'];
    }
    if (strlen($name) > 150) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Variant name must not exceed 150 characters.'];
    }
    if (!is_numeric($unit_amount)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Unit amount must be a valid number.'];
    }
    $unit_amount_str = bcadd((string)$unit_amount, '0', 2);
    if (bccomp($unit_amount_str, '0.00', 2) < 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Unit amount cannot be negative.'];
    }

    // Code must start with parent product code
    $parent_stmt = $pdo->prepare("SELECT id, code, has_variants FROM products_services WHERE id = ?");
    $parent_stmt->execute([$product_id]);
    $parent = $parent_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$parent) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Parent product not found.'];
    }
    if (strpos($code, $parent['code'] . '_') !== 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => "Variant code must start with '{$parent['code']}_'."];
    }

    // ── Code uniqueness ──
    $dup_sql    = "SELECT id FROM product_variants WHERE code = ?" . ($id ? " AND id != ?" : "");
    $dup_stmt   = $pdo->prepare($dup_sql);
    $dup_params = [$code];
    if ($id) {
        $dup_params[] = $id;
    }
    $dup_stmt->execute($dup_params);
    if ($dup_stmt->fetch()) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A variant with this code already exists.'];
    }

    try {
        $pdo->beginTransaction();

        if ($id) {
            // ── Update existing ──
            // Verify variant belongs to this product
            $own_stmt = $pdo->prepare("SELECT product_id FROM product_variants WHERE id = ?");
            $own_stmt->execute([$id]);
            $own = $own_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$own || (int)$own['product_id'] !== $product_id) {
                $pdo->rollBack();
                http_response_code(400);
                return ['status' => 'error', 'message' => 'Variant does not belong to this product.'];
            }

            $stmt = $pdo->prepare(
                "UPDATE product_variants
                 SET code = ?, name = ?, description = ?, unit_amount = ?, sort_order = ?,
                     requires_good_standing = ?
                 WHERE id = ? AND product_id = ?"
            );
            $stmt->execute([$code, $name, $description, $unit_amount_str, $sort_order,
                $requires_good_standing, $id, $product_id]);

            log_action($pdo, $user_id, 'product_variant_update', "Updated variant: {$code} ({$name})");
            $pdo->commit();
            return ['status' => 'success', 'message' => 'Variant updated.'];
        }

        // ── Insert new ──
        $stmt = $pdo->prepare(
            "INSERT INTO product_variants (product_id, code, name, description, unit_amount, sort_order, requires_good_standing)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$product_id, $code, $name, $description, $unit_amount_str, $sort_order, $requires_good_standing]);
        $new_id = $pdo->lastInsertId();

        // Auto-enable has_variants flag on parent if not already set
        if (!(int)$parent['has_variants']) {
            $pdo->prepare("UPDATE products_services SET has_variants = 1 WHERE id = ?")->execute([$product_id]);
        }

        log_action($pdo, $user_id, 'product_variant_create', "Created variant: {$code} ({$name}) for product {$parent['code']}");
        $pdo->commit();
        return ['status' => 'success', 'message' => 'Variant created.', 'id' => $new_id];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("DB error in save_product_variant: " . $e->getMessage());
        return ['status' => 'error', 'message' => 'Database error occurred.'];
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error in save_product_variant: " . $e->getMessage());
        return ['status' => 'error', 'message' => 'An unexpected error occurred.'];
    }
}

// ── Delete a Product Variant ─────────────────────────────────────────────────

function handle_delete_product_variant(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $id         = (int)($data['id'] ?? 0);
    $product_id = (int)($data['product_id'] ?? 0);
    if ($id <= 0 || $product_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Both id and product_id are required.'];
    }

    // Verify variant exists and belongs to this product
    $stmt = $pdo->prepare("SELECT id, code, name, product_id FROM product_variants WHERE id = ?");
    $stmt->execute([$id]);
    $variant = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$variant) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Variant not found.'];
    }
    if ((int)$variant['product_id'] !== $product_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Variant does not belong to this product.'];
    }

    // Check if variant has been used in payments
    $usage_stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM payments WHERE payment_type = ?"
    );
    // Map variant code to legacy payment_type format (e.g. CAR_STICKER_4WHEEL → car_sticker_4wheel)
    $usage_stmt->execute([strtolower($variant['code'])]);
    if ((int)$usage_stmt->fetchColumn() > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot delete — this variant has associated payments. Deactivate it instead.'];
    }

    try {
        $pdo->beginTransaction();

        $pdo->prepare("DELETE FROM product_variants WHERE id = ? AND product_id = ?")
            ->execute([$id, $product_id]);

        // If no variants remain, clear has_variants flag
        $remaining_stmt = $pdo->prepare("SELECT COUNT(*) FROM product_variants WHERE product_id = ?");
        $remaining_stmt->execute([$product_id]);
        if ((int)$remaining_stmt->fetchColumn() === 0) {
            $pdo->prepare("UPDATE products_services SET has_variants = 0 WHERE id = ?")
                ->execute([$product_id]);
        }

        log_action($pdo, $user_id, 'product_variant_delete', "Deleted variant: {$variant['code']} ({$variant['name']})");
        $pdo->commit();
        return ['status' => 'success', 'message' => 'Variant deleted.'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("DB error in delete_product_variant: " . $e->getMessage());
        return ['status' => 'error', 'message' => 'Database error occurred.'];
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error in delete_product_variant: " . $e->getMessage());
        return ['status' => 'error', 'message' => 'An unexpected error occurred.'];
    }
}

// ── Toggle Variant Status ────────────────────────────────────────────────────

function handle_toggle_product_variant_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $id         = (int)($data['id'] ?? 0);
    $product_id = (int)($data['product_id'] ?? 0);
    if ($id <= 0 || $product_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Both id and product_id are required.'];
    }

    $stmt = $pdo->prepare("SELECT id, code, status, product_id FROM product_variants WHERE id = ?");
    $stmt->execute([$id]);
    $variant = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$variant) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Variant not found.'];
    }
    if ((int)$variant['product_id'] !== $product_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Variant does not belong to this product.'];
    }

    $new_status = $variant['status'] === 'active' ? 'inactive' : 'active';
    $pdo->prepare("UPDATE product_variants SET status = ? WHERE id = ? AND product_id = ?")->execute([$new_status, $id, $product_id]);

    log_action($pdo, $user_id, 'product_variant_toggle', "Toggled variant {$variant['code']} to {$new_status}");
    return ['status' => 'success', 'message' => 'Variant status updated.', 'new_status' => $new_status];
}
