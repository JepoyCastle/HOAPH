<?php
/**
 * Unit tests for app/php/modules/properties.php
 *
 * Covers: _get_property_limit, get_properties, get_property, save_property,
 *         bulk_update_properties, get_property_vehicles, add_property,
 *         preview_property_arrears, get_property_history, get_payment_behavior,
 *         payment_terms CRUD, get_property_tenant
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Stubs needed by properties.php ──────────────────────────────────────────
if (!function_exists('generate_arrears_for_single_property')) {
    function generate_arrears_for_single_property(PDO $pdo, int $property_id): array {
        return ['generated' => 0, 'total_amount' => '0.00'];
    }
}
if (!function_exists('preview_arrears_for_property')) {
    function preview_arrears_for_property(PDO $pdo, float $lot_area, string $bad): array {
        return ['month_count' => 2, 'total_amount' => '1280.00', 'monthly_amount' => '640.00', 'first_month_amount' => null];
    }
}
if (!function_exists('get_full_property_details')) {
    function get_full_property_details(PDO $pdo, int $property_id): ?array {
        $stmt = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
        $stmt->execute([$property_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: properties schema ===\n";
$prop_cols = [
    'membership_fee_paid'      => "TINYINT(1) DEFAULT 0",
    'membership_fee_paid_date' => "DATE DEFAULT NULL",
    'membership_fee_or_number' => "VARCHAR(50) DEFAULT NULL",
    'sms_notifications'        => "TINYINT(1) DEFAULT 0",
    'sync_status'              => "TINYINT DEFAULT 0",
    'last_synced_at'           => "DATETIME DEFAULT NULL",
    'buyers_acceptance_date'   => "DATE DEFAULT NULL",
    'is_pasalo'                => "TINYINT(1) DEFAULT 0",
    'assumed_by_name'          => "VARCHAR(255) DEFAULT NULL",
    'acquired_by_developer'    => "TINYINT(1) DEFAULT 0",
    'model'                    => "VARCHAR(100) DEFAULT NULL",
    'lot_area'                 => "DECIMAL(10,2) DEFAULT 0",
    'move_in_date'             => "DATE DEFAULT NULL",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
        echo "  Added properties.{$col}\n";
    }
}

echo "=== PATCH: property_events schema ===\n";
$pe_cols = [
    'user_id'    => "INT DEFAULT NULL",
    'event_date' => "DATETIME DEFAULT CURRENT_TIMESTAMP",
];
foreach ($pe_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM property_events LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE property_events ADD COLUMN {$col} {$def}");
        echo "  Added property_events.{$col}\n";
    }
}

echo "=== PATCH: payment_terms schema ===\n";
$pt_cols = [
    'term_type'         => "VARCHAR(50) DEFAULT 'quarterly'",
    'custom_months'     => "INT DEFAULT NULL",
    'start_date'        => "DATE DEFAULT NULL",
    'end_date'          => "DATE DEFAULT NULL",
    'amount_per_period' => "DECIMAL(12,2) DEFAULT 0",
    'status'            => "VARCHAR(20) DEFAULT 'active'",
];
foreach ($pt_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payment_terms LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payment_terms ADD COLUMN {$col} {$def}");
        echo "  Added payment_terms.{$col}\n";
    }
}

// Patch lookup_values for lookup_key
$chk = $pdo->query("SHOW COLUMNS FROM lookup_values LIKE 'lookup_key'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE lookup_values ADD COLUMN lookup_key VARCHAR(100) DEFAULT NULL");
}

// Create tenant_tracking if missing
$pdo->exec("CREATE TABLE IF NOT EXISTS tenant_tracking (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    tenant_name VARCHAR(255) DEFAULT NULL,
    move_in_date DATE DEFAULT NULL,
    move_out_date DATE DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Seed lookup for property_status
$pdo->exec("INSERT IGNORE INTO lookup_values (category, `value`, label, lookup_key) VALUES ('property_status', 'Active', 'Active', 'Active')");

// Add max_properties setting
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('max_properties', '100')");

require_once __DIR__ . '/../app/php/modules/properties.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. _get_property_limit ──────────────────────────────────────────────────
$limit = _get_property_limit($pdo);
assert_eq(100, $limit['max'], 'property_limit: max');
assert_true($limit['current'] >= 5, 'property_limit: current >= 5 seeded');
assert_true($limit['remaining'] > 0, 'property_limit: remaining');

// ── 2. Get properties (no filters) ─────────────────────────────────────────
$_GET = [];
$r = handle_get_properties($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_properties: status');
assert_true(count($r['data']) >= 1, 'get_properties: has data');
reset_get();

// ── 3. Get properties — status filter ───────────────────────────────────────
$_GET = ['status' => 'Active'];
$r = handle_get_properties($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_properties: status filter');
reset_get();

// ── 4. Get single property ──────────────────────────────────────────────────
$_GET = ['id' => '1'];
$r = handle_get_property($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_property: success');
assert_true(!empty($r['data']), 'get_property: has data');
reset_get();

// ── 5. Get property — missing id ────────────────────────────────────────────
$_GET = [];
$r = handle_get_property($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_property: missing id');
reset_get();

// ── 6. Get property — not found ─────────────────────────────────────────────
$_GET = ['id' => '99999'];
$r = handle_get_property($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_property: not found');
reset_get();

// ── 7. Save property ────────────────────────────────────────────────────────
$r = handle_save_property($pdo, [
    'id'                    => 1,
    'owner_id'              => 1,
    'status'                => 'Active',
    'is_pasalo'             => false,
    'acquired_by_developer' => false,
    'move_in_date'          => '2025-01-15',
    'buyers_acceptance_date' => '2024-06-01',
    'assumed_by_name'       => '',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_property: success');

// ── 8. Save property — missing id ───────────────────────────────────────────
$r = handle_save_property($pdo, ['id' => 0], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_property: missing id');

// ── 9. Bulk update properties ───────────────────────────────────────────────
$r = handle_bulk_update_properties($pdo, [
    'ids'   => [1, 2],
    'field' => 'status',
    'value' => 'Active',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'bulk_update: success');

// ── 10. Bulk update — invalid field ─────────────────────────────────────────
$r = handle_bulk_update_properties($pdo, [
    'ids'   => [1],
    'field' => 'block',
    'value' => '99',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'bulk_update: disallowed field');

// ── 11. Get property vehicles ───────────────────────────────────────────────
$_GET = ['property_id' => '1'];
$r = handle_get_property_vehicles($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_vehicles: success');
assert_true(is_array($r['data']), 'get_vehicles: data is array');
reset_get();

// ── 12. Add property — granted ──────────────────────────────────────────────
$r = handle_add_property($pdo, [
    'block'    => 99,
    'lot'      => 99,
    'lot_area' => 100.5,
    'model'    => 'Townhouse',
    'status'   => 'Active',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'add_property: success');
assert_true(!empty($r['property_id']), 'add_property: has id');

// ── 13. Add property — denied ───────────────────────────────────────────────
$r = handle_add_property($pdo, [
    'block' => 98, 'lot' => 98, 'lot_area' => 50,
], 1, 'superadmin', false);
assert_eq('error', $r['status'], 'add_property: denied');

// ── 14. Add property — duplicate block/lot ──────────────────────────────────
$r = handle_add_property($pdo, [
    'block' => 99, 'lot' => 99, 'lot_area' => 50,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'add_property: duplicate');
assert_contains('already exists', $r['message'], 'add_property: dup msg');

// ── 15. Add property — missing block/lot ────────────────────────────────────
$r = handle_add_property($pdo, [
    'block' => 0, 'lot' => 0,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'add_property: missing block/lot');

// ── 16. Preview arrears — granted ───────────────────────────────────────────
$r = handle_preview_property_arrears($pdo, [
    'lot_area'               => 100.5,
    'buyers_acceptance_date' => '2024-06-01',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'preview_arrears: success');
assert_true(isset($r['data']['month_count']), 'preview_arrears: has month_count');

// ── 17. Preview arrears — denied ────────────────────────────────────────────
$r = handle_preview_property_arrears($pdo, [
    'lot_area' => 100, 'buyers_acceptance_date' => '2024-06-01',
], 1, 'superadmin', false);
assert_eq('error', $r['status'], 'preview_arrears: denied');

// ── 18. Get property history ────────────────────────────────────────────────
$_GET = ['property_id' => '1'];
$r = handle_get_property_history($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'history: success');
assert_true(is_array($r['data']), 'history: data');
reset_get();

// ── 19. Get payment behavior ────────────────────────────────────────────────
$r = handle_get_payment_behavior($pdo, ['property_id' => 1], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'payment_behavior: status');

// ── 20. Save payment term ───────────────────────────────────────────────────
$r = handle_save_payment_term($pdo, [
    'property_id'       => 1,
    'term_type'         => 'quarterly',
    'start_date'        => '2025-01-01',
    'end_date'          => '2025-12-31',
    'amount_per_period' => 1920.00,
    'status'            => 'active',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_term: create');
$term_id = $r['id'];

// ── 21. Get payment terms ───────────────────────────────────────────────────
$r = handle_get_payment_terms($pdo, ['property_id' => 1], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_terms: success');
assert_true(count($r['data']) >= 1, 'get_terms: has data');

// ── 22. Get all payment terms ───────────────────────────────────────────────
$r = handle_get_payment_terms($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_terms_all: success');

// ── 23. Update payment term ────────────────────────────────────────────────
$r = handle_save_payment_term($pdo, [
    'id'                => $term_id,
    'property_id'       => 1,
    'term_type'         => 'semi_annual',
    'start_date'        => '2025-01-01',
    'end_date'          => '2025-12-31',
    'amount_per_period' => 3840.00,
    'status'            => 'active',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_term: update');

// ── 24. Save term — invalid type ────────────────────────────────────────────
$r = handle_save_payment_term($pdo, [
    'property_id' => 1,
    'term_type'   => 'invalid_type',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_term: invalid type');

// ── 25. Delete payment term ────────────────────────────────────────────────
$r = handle_delete_payment_term($pdo, ['id' => $term_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_term: success');

// ── 26. Delete term — missing id ────────────────────────────────────────────
$r = handle_delete_payment_term($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_term: missing id');

// ── 27. Get property tenant ─────────────────────────────────────────────────
$_GET = ['property_id' => '1'];
$r = handle_get_property_tenant($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_tenant: success');
reset_get();

// ── 28. Save term — permission denied (viewer) ─────────────────────────────
$r = handle_save_payment_term($pdo, [
    'property_id' => 1,
    'term_type'   => 'quarterly',
], 3, 'viewer', false);
assert_eq('error', $r['status'], 'save_term: viewer denied');

print_results();
