<?php
/**
 * Unit tests for app/php/modules/neighborhood_map.php
 *
 * Covers: get_map_data, get_lot_annotations, save_lot_annotation, delete_lot_annotation
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: lot_annotations ─────────────────────────────────────────
echo "=== PATCH: lot_annotations schema ===\n";
$la_cols = [
    'lot_key'    => "VARCHAR(50) DEFAULT NULL",
    'note'       => "TEXT DEFAULT NULL",
    'pin_type'   => "VARCHAR(20) DEFAULT 'note'",
    'is_active'  => "TINYINT(1) DEFAULT 1",
];
foreach ($la_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM lot_annotations LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE lot_annotations ADD COLUMN {$col} {$def}");
        echo "  Added lot_annotations.{$col}\n";
    }
}

require_once __DIR__ . '/../app/php/modules/neighborhood_map.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get map data ─────────────────────────────────────────────────────────
$r = handle_get_map_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_map: status');
assert_true(is_array($r['data']), 'get_map: data is array');
// Bootstrap seeds 5 properties
assert_true(count($r['data']) >= 5, 'get_map: has properties');

// ── 2. Map data structure ───────────────────────────────────────────────────
$first_key = array_key_first($r['data']);
$first = $r['data'][$first_key];
assert_true(isset($first['property_id']), 'get_map: has property_id');
assert_true(isset($first['block']), 'get_map: has block');
assert_true(isset($first['lot']), 'get_map: has lot');
assert_true(isset($first['status']), 'get_map: has status');
assert_true(in_array($first['status'], ['good', 'vacant', 'delinquent', 'on-terms']), 'get_map: valid status');

// ── 3. Get lot annotations (empty) ──────────────────────────────────────────
$r = handle_get_lot_annotations($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_annotations: status');
assert_eq(0, count($r['data']), 'get_annotations: empty');

// ── 4. Save annotation (create) ────────────────────────────────────────────
$r = handle_save_lot_annotation($pdo, [
    'lot_key'  => 'b1-l1',
    'note'     => 'Owner travels frequently',
    'pin_type' => 'note',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_annotation: create');

// ── 5. Verify annotation ───────────────────────────────────────────────────
$r = handle_get_lot_annotations($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get_annotations: 1 annotation');
$ann = $r['data'][0];
assert_eq('b1-l1', $ann['lot_key'], 'get_annotations: lot_key');
assert_eq('Owner travels frequently', $ann['note'], 'get_annotations: note');
assert_eq('note', $ann['pin_type'], 'get_annotations: pin_type');
$ann_id = (int)$ann['id'];

// ── 6. Save annotation (update) ────────────────────────────────────────────
$r = handle_save_lot_annotation($pdo, [
    'id'       => $ann_id,
    'lot_key'  => 'b1-l1',
    'note'     => 'Updated: owner has tenant',
    'pin_type' => 'flag',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_annotation: update');

// Verify
$r = handle_get_lot_annotations($pdo, [], 1, 'superadmin', true);
assert_eq('Updated: owner has tenant', $r['data'][0]['note'], 'save_annotation: updated note');
assert_eq('flag', $r['data'][0]['pin_type'], 'save_annotation: updated pin_type');

// ── 7. Save annotation — warning type ──────────────────────────────────────
$r = handle_save_lot_annotation($pdo, [
    'lot_key'  => 'b2-l3',
    'note'     => 'Construction activity without permit',
    'pin_type' => 'warning',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_annotation: warning type');

// ── 8. Save annotation — invalid pin_type defaults to note ─────────────────
$r = handle_save_lot_annotation($pdo, [
    'lot_key'  => 'b3-l5',
    'note'     => 'Some note',
    'pin_type' => 'bogus',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_annotation: invalid pin_type accepted');

// ── 9. Save annotation — missing lot_key ────────────────────────────────────
$r = handle_save_lot_annotation($pdo, [
    'lot_key' => '',
    'note'    => 'No lot',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_annotation: missing lot_key');

// ── 10. Save annotation — missing note ──────────────────────────────────────
$r = handle_save_lot_annotation($pdo, [
    'lot_key' => 'b1-l2',
    'note'    => '',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_annotation: missing note');

// ── 11. Delete annotation (soft delete) ─────────────────────────────────────
$r = handle_delete_lot_annotation($pdo, ['id' => $ann_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_annotation: success');

// Verify soft deleted (is_active=0, so not returned)
$r = handle_get_lot_annotations($pdo, [], 1, 'superadmin', true);
$found = false;
foreach ($r['data'] as $a) {
    if ((int)$a['id'] === $ann_id) { $found = true; break; }
}
assert_false($found, 'delete_annotation: soft deleted');

// ── 12. Delete annotation — missing ID ──────────────────────────────────────
$r = handle_delete_lot_annotation($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_annotation: missing id');

print_results();
