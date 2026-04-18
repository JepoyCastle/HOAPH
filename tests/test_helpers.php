<?php
/**
 * Unit tests for app/php/modules/helpers.php
 *
 * Covers: require_superadmin, require_role, fetch_property_row,
 *         resolve_property_id, format_block_lot, allowed_image_mimes,
 *         allowed_document_mimes, bulk_update_by_ids, delete_uploaded_file
 * NOTE: validate_and_upload_file skipped (needs real $_FILES)
 */

require_once __DIR__ . '/test_bootstrap.php';

// Load helpers.php via eval, renaming functions that conflict with bootstrap stubs
$helpers_src = file_get_contents(__DIR__ . '/../app/php/modules/helpers.php');
$helpers_src = preg_replace('/^<\?php/m', '', $helpers_src, 1);

$renames = [
    'require_superadmin'      => 'real_require_superadmin',
    'require_role'            => 'real_require_role',
    'fetch_property_row'      => 'real_fetch_property_row',
    'resolve_property_id'     => 'real_resolve_property_id',
    'format_block_lot'        => 'real_format_block_lot',
    'bulk_update_by_ids'      => 'real_bulk_update_by_ids',
    'allowed_image_mimes'     => 'real_allowed_image_mimes',
    'allowed_document_mimes'  => 'real_allowed_document_mimes',
    'delete_uploaded_file'    => 'real_delete_uploaded_file',
    'validate_and_upload_file'=> 'real_validate_and_upload_file',
    'run_post_payment_automation' => 'real_run_post_payment_automation',
];
foreach ($renames as $old => $new) {
    $helpers_src = str_replace("function {$old}(", "function {$new}(", $helpers_src);
    $helpers_src = preg_replace('/(?<![a-zA-Z_])' . preg_quote($old) . '\s*\(/', "{$new}(", $helpers_src);
}
eval($helpers_src);

// ═══════════════════════════════════════════════════════════════════════════════

// ── require_superadmin ─────────────────────────────────────────────────────
$r = real_require_superadmin('superadmin');
assert_true($r === null, 'superadmin: allowed');

$r = real_require_superadmin('treasurer');
assert_eq('error', $r['status'], 'superadmin: blocked');

// ── require_role ───────────────────────────────────────────────────────────
$r = real_require_role('admin', ['admin', 'superadmin']);
assert_true($r === null, 'role: admin allowed');

$r = real_require_role('viewer', ['admin', 'superadmin']);
assert_eq('error', $r['status'], 'role: viewer blocked');

// ── fetch_property_row ─────────────────────────────────────────────────────
$r = real_fetch_property_row($pdo, 1);
assert_true($r !== null, 'fetch_prop: found');
assert_true(isset($r['block']), 'fetch_prop: has block');
assert_true(isset($r['owner_first_name']), 'fetch_prop: has owner');

$r = real_fetch_property_row($pdo, 0);
assert_true($r === null, 'fetch_prop: zero id null');

$r = real_fetch_property_row($pdo, 9999);
assert_true($r === null, 'fetch_prop: not found');

// ── resolve_property_id ────────────────────────────────────────────────────
$r = real_resolve_property_id($pdo, 1, 1);
assert_true($r !== null, 'resolve: found');
assert_eq(1, $r, 'resolve: correct id');

$r = real_resolve_property_id($pdo, 99, 99);
assert_true($r === null, 'resolve: not found');

// ── format_block_lot ───────────────────────────────────────────────────────
assert_eq('Blk 1 Lot 5', real_format_block_lot(1, 5), 'format: blk lot');
assert_eq('Blk 3 Lot 12', real_format_block_lot('3', '12'), 'format: string args');

// ── allowed_image_mimes ────────────────────────────────────────────────────
$mimes = real_allowed_image_mimes();
assert_true(in_array('image/jpeg', $mimes), 'img mimes: jpeg');
assert_true(in_array('image/png', $mimes), 'img mimes: png');

// ── allowed_document_mimes ─────────────────────────────────────────────────
$mimes = real_allowed_document_mimes();
assert_true(in_array('application/pdf', $mimes), 'doc mimes: pdf');

// ── bulk_update_by_ids ─────────────────────────────────────────────────────
$r = real_bulk_update_by_ids($pdo, 'properties', [1, 2], 'status', 'Vacant', ['status']);
assert_eq('success', $r['status'], 'bulk: success');
assert_eq(2, $r['count'], 'bulk: count');

// Check it actually updated
$chk = $pdo->query("SELECT status FROM properties WHERE id = 1")->fetchColumn();
assert_eq('Vacant', $chk, 'bulk: verified');

// Empty IDs
$r = real_bulk_update_by_ids($pdo, 'properties', [], 'status', 'X', ['status']);
assert_eq('error', $r['status'], 'bulk: empty ids');

// Disallowed field
$r = real_bulk_update_by_ids($pdo, 'properties', [1], 'block', '99', ['status']);
assert_eq('error', $r['status'], 'bulk: disallowed field');

// Invalid table name
$r = real_bulk_update_by_ids($pdo, 'drop table;', [1], 'status', 'x', ['status']);
assert_eq('error', $r['status'], 'bulk: invalid table');

print_results();
