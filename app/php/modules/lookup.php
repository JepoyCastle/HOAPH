<?php
declare(strict_types=1);

/**
 * Lookup Values module.
 *
 * Manages the centralized reference data system (categories, statuses,
 * dropdown values, etc.) used across the entire application.
 */

/**
 * Get active lookup values, optionally filtered by category.
 *
 * @return array{status: string, data: array}
 */
function handle_get_lookup_values(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $cat = $_GET['category'] ?? '';

    if ($cat !== '') {
        $stmt = $pdo->prepare(
            "SELECT id, category, lookup_key, label, sort_order, badge_color, icon, is_default, metadata
             FROM lookup_values WHERE category = ? AND is_active = 1 ORDER BY sort_order"
        );
        $stmt->execute([$cat]);
    } else {
        $stmt = $pdo->query(
            "SELECT id, category, lookup_key, label, sort_order, badge_color, icon, is_default, metadata
             FROM lookup_values WHERE is_active = 1 ORDER BY category, sort_order"
        );
    }

    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
    $grouped = [];
    foreach ($rows as $r) {
        $r['metadata'] = $r['metadata'] ? json_decode($r['metadata'], true) : null;
        $grouped[$r['category']][] = $r;
    }

    if (($cat === '' || $cat === 'property_status') && empty($grouped['property_status'])) {
        $grouped['property_status'] = [
            ['id' => 0, 'category' => 'property_status', 'lookup_key' => 'Vacant', 'label' => 'Vacant', 'sort_order' => 1, 'badge_color' => 'secondary', 'icon' => null, 'is_default' => 1, 'metadata' => null],
            ['id' => 0, 'category' => 'property_status', 'lookup_key' => 'Occupied', 'label' => 'Occupied', 'sort_order' => 2, 'badge_color' => 'success', 'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'property_status', 'lookup_key' => 'For Sale', 'label' => 'For Sale', 'sort_order' => 3, 'badge_color' => 'warning', 'icon' => null, 'is_default' => 0, 'metadata' => null],
        ];
    }
    if (($cat === '' || $cat === 'payment_method') && empty($grouped['payment_method'])) {
        $grouped['payment_method'] = [
            ['id' => 0, 'category' => 'payment_method', 'lookup_key' => 'Cash', 'label' => 'Cash', 'sort_order' => 1, 'badge_color' => 'secondary', 'icon' => null, 'is_default' => 1, 'metadata' => null],
            ['id' => 0, 'category' => 'payment_method', 'lookup_key' => 'GCash', 'label' => 'GCash', 'sort_order' => 2, 'badge_color' => 'primary', 'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'payment_method', 'lookup_key' => 'Bank Transfer', 'label' => 'Bank Transfer', 'sort_order' => 3, 'badge_color' => 'info', 'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'payment_method', 'lookup_key' => 'Check', 'label' => 'Check', 'sort_order' => 4, 'badge_color' => 'dark', 'icon' => null, 'is_default' => 0, 'metadata' => null],
        ];
    }

    // A tenant that never opened the Lookup manager has no rows for these two lists, which left the
    // Priority and Category boxes on the announcement form empty (HOAPH announcements).
    if (($cat === '' || $cat === 'announcement_priority') && empty($grouped['announcement_priority'])) {
        $grouped['announcement_priority'] = [
            ['id' => 0, 'category' => 'announcement_priority', 'lookup_key' => 'low',    'label' => 'Low',    'sort_order' => 1, 'badge_color' => 'secondary', 'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'announcement_priority', 'lookup_key' => 'normal', 'label' => 'Normal', 'sort_order' => 2, 'badge_color' => 'info',      'icon' => null, 'is_default' => 1, 'metadata' => null],
            ['id' => 0, 'category' => 'announcement_priority', 'lookup_key' => 'high',   'label' => 'High',   'sort_order' => 3, 'badge_color' => 'warning',   'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'announcement_priority', 'lookup_key' => 'urgent', 'label' => 'Urgent', 'sort_order' => 4, 'badge_color' => 'danger',    'icon' => null, 'is_default' => 0, 'metadata' => null],
        ];
    }
    if (($cat === '' || $cat === 'announcement_category') && empty($grouped['announcement_category'])) {
        $grouped['announcement_category'] = [
            ['id' => 0, 'category' => 'announcement_category', 'lookup_key' => 'general',     'label' => 'General',     'sort_order' => 1, 'badge_color' => 'secondary', 'icon' => null, 'is_default' => 1, 'metadata' => null],
            ['id' => 0, 'category' => 'announcement_category', 'lookup_key' => 'maintenance', 'label' => 'Maintenance', 'sort_order' => 2, 'badge_color' => 'warning',   'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'announcement_category', 'lookup_key' => 'security',    'label' => 'Security',    'sort_order' => 3, 'badge_color' => 'danger',    'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'announcement_category', 'lookup_key' => 'events',      'label' => 'Events',      'sort_order' => 4, 'badge_color' => 'primary',   'icon' => null, 'is_default' => 0, 'metadata' => null],
            ['id' => 0, 'category' => 'announcement_category', 'lookup_key' => 'dues',        'label' => 'Dues & Billing', 'sort_order' => 5, 'badge_color' => 'success', 'icon' => null, 'is_default' => 0, 'metadata' => null],
        ];
    }

    return ['status' => 'success', 'data' => $grouped];
}

/**
 * Get ALL lookup values including inactive (superadmin only).
 *
 * @return array{status: string, data: array, categories: list<string>}
 */
function handle_get_all_lookup_values(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $stmt = $pdo->query("SELECT * FROM lookup_values ORDER BY category, sort_order");
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['metadata'] = $r['metadata'] ? json_decode($r['metadata'], true) : null;
    }

    $categories = array_values(array_unique(array_column($rows, 'category')));
    return ['status' => 'success', 'data' => $rows, 'categories' => $categories];
}

/**
 * Save (insert or update) a lookup value.
 */
function handle_save_lookup_value(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $lv_id      = $data['id'] ?? null;
    $lv_cat     = trim($data['category'] ?? '');
    $lv_key     = trim($data['lookup_key'] ?? '');
    $lv_label   = trim($data['label'] ?? '');
    $lv_sort    = (int)($data['sort_order'] ?? 0);
    $lv_color   = $data['badge_color'] ?? null;
    $lv_icon    = $data['icon'] ?? null;
    $lv_active  = isset($data['is_active']) ? (int)$data['is_active'] : 1;
    $lv_default = isset($data['is_default']) ? (int)$data['is_default'] : 0;
    $lv_meta    = !empty($data['metadata']) ? json_encode($data['metadata']) : null;

    if ($lv_cat === '' || $lv_key === '' || $lv_label === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Category, key, and label are required.'];
    }

    if ($lv_id) {
        $stmt = $pdo->prepare(
            "UPDATE lookup_values
             SET category=?, lookup_key=?, label=?, sort_order=?, badge_color=?,
                 icon=?, is_active=?, is_default=?, metadata=?
             WHERE id=?"
        );
        $stmt->execute([$lv_cat, $lv_key, $lv_label, $lv_sort, $lv_color, $lv_icon, $lv_active, $lv_default, $lv_meta, $lv_id]);
    } else {
        $stmt = $pdo->prepare(
            "INSERT INTO lookup_values (category, lookup_key, label, sort_order, badge_color, icon, is_active, is_default, metadata)
             VALUES (?,?,?,?,?,?,?,?,?)"
        );
        $stmt->execute([$lv_cat, $lv_key, $lv_label, $lv_sort, $lv_color, $lv_icon, $lv_active, $lv_default, $lv_meta]);
        $lv_id = $pdo->lastInsertId();
    }

    // If setting as default, clear others in same category
    if ($lv_default) {
        $pdo->prepare("UPDATE lookup_values SET is_default = 0 WHERE category = ? AND id != ?")
            ->execute([$lv_cat, $lv_id]);
    }

    log_action($pdo, $user_id, 'LOOKUP_SAVE', "Saved lookup: {$lv_cat}/{$lv_key}");
    return ['status' => 'success', 'message' => 'Lookup value saved.', 'id' => $lv_id];
}

/**
 * Soft-delete a lookup value (deactivate).
 */
function handle_delete_lookup_value(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $lv_id = (int)($data['id'] ?? 0);
    if ($lv_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'ID required.'];
    }

    $pdo->prepare("UPDATE lookup_values SET is_active = 0 WHERE id = ?")->execute([$lv_id]);
    log_action($pdo, $user_id, 'LOOKUP_DELETE', "Deactivated lookup ID: {$lv_id}");
    return ['status' => 'success', 'message' => 'Lookup value deactivated.'];
}

/**
 * Reorder lookup values within a category.
 */
function handle_reorder_lookup_values(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $items = $data['items'] ?? [];
    if (empty($items)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Items required.'];
    }

    $stmt = $pdo->prepare("UPDATE lookup_values SET sort_order = ? WHERE id = ?");
    foreach ($items as $item) {
        $stmt->execute([(int)$item['sort_order'], (int)$item['id']]);
    }

    return ['status' => 'success', 'message' => 'Sort order updated.'];
}

/**
 * Get reference data summary (all lookup values + bond types + house models).
 */
function handle_get_reference_data_summary(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_role($role, ['admin', 'superadmin'])) {
        return $err;
    }

    $stmt = $pdo->query("SELECT * FROM lookup_values ORDER BY category, sort_order, label");
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['metadata'] = $r['metadata'] ? json_decode($r['metadata'], true) : null;
    }

    $grouped = [];
    foreach ($rows as $r) {
        $grouped[$r['category']][] = $r;
    }

    $bond_types   = $pdo->query(
        "SELECT ps.id,
                LOWER(REPLACE(ps.code, 'BOND_', '')) AS code,
                ps.name AS display_name,
                ps.unit_amount AS total_amount,
                COALESCE(nr.unit_amount, 0.00) AS non_refundable_amount,
                CASE ps.status WHEN 'active' THEN 1 ELSE 0 END AS active
         FROM products_services ps
         LEFT JOIN products_services nr
             ON nr.code = CONCAT('BOND_NR_', REPLACE(ps.code, 'BOND_', ''))
         WHERE ps.code IN ('BOND_INTERIOR', 'BOND_EXTERIOR')
         ORDER BY ps.code"
    )->fetchAll(\PDO::FETCH_ASSOC);

    $house_models = $pdo->query(
        "SELECT DISTINCT model FROM properties WHERE model IS NOT NULL AND model != '' ORDER BY model"
    )->fetchAll(\PDO::FETCH_COLUMN);

    return [
        'status'              => 'success',
        'data'                => $grouped,
        'bond_types'          => $bond_types,
        'house_models_in_use' => $house_models,
        'categories'          => array_keys($grouped),
    ];
}

/**
 * Seed a lookup category with initial values.
 */
function handle_seed_lookup_category(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $cat    = trim($data['category'] ?? '');
    $values = $data['values'] ?? [];

    if ($cat === '' || empty($values)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Category and values required.'];
    }

    $stmt  = $pdo->prepare(
        "INSERT IGNORE INTO lookup_values (category, lookup_key, label, sort_order, badge_color, icon, is_active, is_default)
         VALUES (?,?,?,?,?,?,?,?)"
    );
    $count = 0;
    foreach ($values as $i => $v) {
        $stmt->execute([
            $cat,
            $v['key'],
            $v['label'],
            $v['sort_order'] ?? ($i + 1),
            $v['badge_color'] ?? null,
            $v['icon'] ?? null,
            1,
            $v['is_default'] ?? 0,
        ]);
        $count += $stmt->rowCount();
    }

    log_action($pdo, $user_id, 'LOOKUP_SEED', "Seeded {$count} values into category: {$cat}");
    return ['status' => 'success', 'message' => "Seeded {$count} new values.", 'count' => $count];
}
