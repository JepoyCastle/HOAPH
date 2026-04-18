<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/stickers.php
 *
 * Covers: CRUD, validation.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ───────────────────────────────────────────────
echo "=== PATCH: car_stickers schema ===\n";
foreach ([
    'vehicle_make_model' => "VARCHAR(200) DEFAULT NULL",
    'vehicle_color'      => "VARCHAR(50) DEFAULT NULL",
    'year_issued'        => "INT DEFAULT NULL",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM car_stickers LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE car_stickers ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/stickers.php';

$ADMIN = 1;
$PROP1 = 1; // seeded property

// ── 1. Get stickers (empty) ─────────────────────────────────────
$r = handle_get_stickers($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get stickers');

// ── 2. Create sticker ───────────────────────────────────────────
$r = handle_save_sticker($pdo, [
    'property_id'        => $PROP1,
    'sticker_number'     => '1001',
    'plate_number'       => 'ABC-1234',
    'vehicle_make_model' => 'Toyota Vios',
    'vehicle_color'      => 'Silver',
    'year_issued'        => 2025,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create sticker');

$stkId = (int)$pdo->query("SELECT id FROM car_stickers ORDER BY id DESC LIMIT 1")->fetchColumn();

// ── 3. Get stickers with data ────────────────────────────────────
$r = handle_get_stickers($pdo, [], $ADMIN, 'superadmin', true);
assert_true(count($r['data']) >= 1, 'At least one sticker');
// Verify JOIN brings block/lot
assert_true(isset($r['data'][0]['block']), 'Has block from property join');

// ── 4. Update sticker ───────────────────────────────────────────
$r = handle_save_sticker($pdo, [
    'id'                 => $stkId,
    'property_id'        => $PROP1,
    'sticker_number'     => '1001',
    'plate_number'       => 'XYZ-5678',
    'vehicle_make_model' => 'Honda Civic',
    'vehicle_color'      => 'White',
    'year_issued'        => 2026,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update sticker');

$row = $pdo->query("SELECT plate_number, vehicle_make_model FROM car_stickers WHERE id = {$stkId}")->fetch();
assert_eq('XYZ-5678', $row['plate_number'], 'Plate updated');
assert_eq('Honda Civic', $row['vehicle_make_model'], 'Make/model updated');

// ── 5. Validation: non-numeric sticker number ───────────────────
$r = handle_save_sticker($pdo, [
    'property_id'    => $PROP1,
    'sticker_number' => 'ABC',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Non-numeric sticker rejected');

// ── 6. Validation: empty sticker number ─────────────────────────
$r = handle_save_sticker($pdo, [
    'property_id'    => $PROP1,
    'sticker_number' => '',
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Empty sticker number rejected');

// ── 7. Delete sticker ───────────────────────────────────────────
$r = handle_delete_sticker($pdo, ['id' => $stkId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete sticker');

$count = (int)$pdo->query("SELECT COUNT(*) FROM car_stickers WHERE id = {$stkId}")->fetchColumn();
assert_eq(0, $count, 'Sticker removed from DB');

// ── 8. Default year_issued ──────────────────────────────────────
$r = handle_save_sticker($pdo, [
    'property_id'    => $PROP1,
    'sticker_number' => '2002',
    'plate_number'   => 'DEF-9999',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create without year_issued');

$yr = $pdo->query("SELECT year_issued FROM car_stickers ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_eq((int)date('Y'), (int)$yr, 'Defaults to current year');

// ── 9. Audit trail ──────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'STICKER%'")->fetchColumn();
assert_true((int)$log >= 3, 'Sticker audit trail exists');

print_results();
