<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/lookup.php
 *
 * Covers: CRUD, reorder, seed, reference summary, superadmin gating.
 */

require_once __DIR__ . '/test_bootstrap.php';

/* ── Schema patches: module expects additional columns ────────── */
echo "=== PATCH: lookup_values schema ===\n";
foreach ([
    'lookup_key'  => "VARCHAR(100) DEFAULT NULL",
    'badge_color' => "VARCHAR(20) DEFAULT NULL",
    'icon'        => "VARCHAR(100) DEFAULT NULL",
    'metadata'    => "JSON DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM lookup_values LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE lookup_values ADD COLUMN {$col} {$def}");
    }
}
try { $pdo->exec("ALTER TABLE lookup_values ADD UNIQUE KEY uq_lv_cat_key (category, lookup_key)"); } catch (\Throwable $e) {}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/lookup.php';

$ADMIN = 1;

// ── 1. Get lookup values (empty) ──────────────────────────────────
$r = handle_get_lookup_values($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get lookup values (empty)');

// ── 2. Save lookup value ──────────────────────────────────────────
$r = handle_save_lookup_value($pdo, [
    'category'   => 'property_status',
    'lookup_key' => 'occupied',
    'label'      => 'Occupied',
    'sort_order' => 1,
    'badge_color' => '#28a745',
    'is_default' => 1,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create lookup value');
$lv1 = $r['id'];

$r = handle_save_lookup_value($pdo, [
    'category'   => 'property_status',
    'lookup_key' => 'vacant',
    'label'      => 'Vacant',
    'sort_order' => 2,
    'badge_color' => '#dc3545',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create second lookup');
$lv2 = $r['id'];

// ── 3. Get filtered by category ───────────────────────────────────
$_GET['category'] = 'property_status';
$r = handle_get_lookup_values($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get by category');
assert_count(2, $r['data']['property_status'] ?? [], 'Two values in category');
reset_get();

// ── 4. Update lookup value ────────────────────────────────────────
$r = handle_save_lookup_value($pdo, [
    'id'         => $lv1,
    'category'   => 'property_status',
    'lookup_key' => 'occupied',
    'label'      => 'Occupied / In-Use',
    'sort_order' => 1,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update lookup value');

// ── 5. Delete (soft) ──────────────────────────────────────────────
$r = handle_delete_lookup_value($pdo, ['id' => $lv2], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Soft-delete lookup');

$_GET['category'] = 'property_status';
$r = handle_get_lookup_values($pdo, [], $ADMIN, 'superadmin', true);
assert_count(1, $r['data']['property_status'] ?? [], 'Only active shown after delete');
reset_get();

// ── 6. Get ALL includes inactive ──────────────────────────────────
$r = handle_get_all_lookup_values($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get all includes inactive');
assert_true(count($r['data']) >= 2, 'All values include deactivated');

// ── 7. Reorder ────────────────────────────────────────────────────
$r = handle_reorder_lookup_values($pdo, [
    'items' => [
        ['id' => $lv1, 'sort_order' => 10],
    ],
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Reorder lookup values');

$row = $pdo->query("SELECT sort_order FROM lookup_values WHERE id = {$lv1}")->fetchColumn();
assert_eq(10, (int)$row, 'Sort order updated');

// ── 8. Seed category ─────────────────────────────────────────────
$r = handle_seed_lookup_category($pdo, [
    'category' => 'concern_status',
    'values'   => [
        ['key' => 'open',     'label' => 'Open'],
        ['key' => 'closed',   'label' => 'Closed'],
        ['key' => 'pending',  'label' => 'Pending'],
    ],
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Seed category');
assert_eq(3, $r['count'], 'Seeded 3 values');

// ── 9. Reference data summary ─────────────────────────────────────
// Patch bond_types for the summary query
foreach ([
    'code'                  => "VARCHAR(50) DEFAULT NULL",
    'display_name'          => "VARCHAR(200) DEFAULT NULL",
    'total_amount'          => "DECIMAL(12,2) DEFAULT 0",
    'non_refundable_amount' => "DECIMAL(12,2) DEFAULT 0",
    'active'                => "TINYINT(1) DEFAULT 1",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM bond_types LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE bond_types ADD COLUMN {$col} {$def}");
    }
}
$r = handle_get_reference_data_summary($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Reference data summary');
assert_true(isset($r['bond_types']), 'Summary has bond_types');
assert_true(isset($r['categories']), 'Summary has categories');

// ── 10. Validation ────────────────────────────────────────────────
$r = handle_save_lookup_value($pdo, [
    'category'   => '',
    'lookup_key' => 'x',
    'label'      => 'X',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Empty category rejected');

$r = handle_delete_lookup_value($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Delete without ID rejected');

$r = handle_reorder_lookup_values($pdo, ['items' => []], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Reorder empty items rejected');

// ── 11. Superadmin gating ─────────────────────────────────────────
$r = handle_save_lookup_value($pdo, [
    'category' => 'x', 'lookup_key' => 'y', 'label' => 'Z',
], $ADMIN, 'viewer', true);
assert_eq('error', $r['status'], 'Non-superadmin cannot save');

$r = handle_get_all_lookup_values($pdo, [], $ADMIN, 'viewer', true);
assert_eq('error', $r['status'], 'Non-superadmin cannot get all');

// ── 12. Seed validation ──────────────────────────────────────────
$r = handle_seed_lookup_category($pdo, ['category' => '', 'values' => []], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Seed empty category rejected');

print_results();
