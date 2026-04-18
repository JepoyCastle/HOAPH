<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/inventory.php
 *
 * Covers: CRUD, bulk update, rent/return workflow, validation.
 */

require_once __DIR__ . '/test_bootstrap.php';

/* ── Schema patches: module uses different column names ────────── */
echo "=== PATCH: inventory/equipment_rentals schema ===\n";
foreach ([
    'equipment_name'            => "VARCHAR(200) NOT NULL DEFAULT ''",
    'serial_number'             => "VARCHAR(100) DEFAULT NULL",
    'description'               => "TEXT DEFAULT NULL",
    'acquisition_date'          => "DATE DEFAULT NULL",
    'purchase_price'            => "DECIMAL(12,2) DEFAULT NULL",
    'vendor'                    => "VARCHAR(200) DEFAULT NULL",
    'assigned_to'               => "VARCHAR(200) DEFAULT NULL",
    'warranty_expiration_date'  => "DATE DEFAULT NULL",
    'notes'                     => "TEXT DEFAULT NULL",
    'is_rentable'               => "TINYINT DEFAULT 0",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM inventory LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE inventory ADD COLUMN {$col} {$def}");
    }
}
$chk = $pdo->query("SHOW COLUMNS FROM equipment_rentals LIKE 'rent_date'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE equipment_rentals ADD COLUMN rent_date DATE DEFAULT NULL");
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/inventory.php';

$ADMIN = 1;

// ── 1. Get inventory (empty) ─────────────────────────────────────
$r = handle_get_inventory($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get inventory empty');

// ── 2. Create inventory item ─────────────────────────────────────
$r = handle_save_inventory($pdo, [
    'equipment_name' => 'Pressure Washer',
    'serial_number'  => 'PW-12345',
    'quantity'       => 3,
    'status'         => 'Available',
    'is_rentable'    => 1,
    'location'       => 'Storage Room A',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create inventory item');

// Get the ID
$invId = (int)$pdo->query("SELECT id FROM inventory ORDER BY id DESC LIMIT 1")->fetchColumn();

// ── 3. Update inventory item ─────────────────────────────────────
$r = handle_save_inventory($pdo, [
    'id'             => $invId,
    'equipment_name' => 'Pressure Washer XL',
    'quantity'       => 5,
    'status'         => 'Available',
    'is_rentable'    => 1,
    'location'       => 'Storage Room B',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update inventory item');

$row = $pdo->query("SELECT equipment_name, quantity FROM inventory WHERE id = {$invId}")->fetch();
assert_eq('Pressure Washer XL', $row['equipment_name'], 'Name updated');
assert_eq(5, (int)$row['quantity'], 'Quantity updated');

// ── 4. Rent equipment ────────────────────────────────────────────
$r = handle_rent_equipment($pdo, [
    'inventory_id' => $invId,
    'owner_id'     => 1,
    'quantity'     => 2,
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Rent equipment');

// Verify rented_out count
$r = handle_get_inventory($pdo, [], $ADMIN, 'superadmin', true);
$item = null;
foreach ($r['data'] as $d) {
    if ((int)$d['id'] === $invId) { $item = $d; break; }
}
assert_eq(2, (int)$item['rented_out'], 'Rented out count = 2');

// ── 5. Rent exceeding available ──────────────────────────────────
$r = handle_rent_equipment($pdo, [
    'inventory_id' => $invId,
    'owner_id'     => 1,
    'quantity'     => 10,
], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Over-rent rejected');

// ── 6. Return equipment ─────────────────────────────────────────
$rentalId = (int)$pdo->query("SELECT id FROM equipment_rentals ORDER BY id DESC LIMIT 1")->fetchColumn();
$r = handle_return_equipment($pdo, ['rental_id' => $rentalId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Return equipment');

// ── 7. Delete inventory item ─────────────────────────────────────
// First clean up any remaining rentals
$pdo->exec("UPDATE equipment_rentals SET return_date = CURDATE() WHERE inventory_id = {$invId} AND return_date IS NULL");
$r = handle_delete_inventory($pdo, ['id' => $invId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete inventory item');

// ── 8. Delete non-existent ───────────────────────────────────────
$r = handle_delete_inventory($pdo, ['id' => 9999], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Delete non-existent rejected');

// ── 9. Delete without ID ─────────────────────────────────────────
$r = handle_delete_inventory($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Delete without ID rejected');

// ── 10. Rent validation: missing fields ──────────────────────────
$r = handle_rent_equipment($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Rent missing fields rejected');

// ── 11. Return validation ────────────────────────────────────────
$r = handle_return_equipment($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Return without rental ID rejected');

// ── 12. Bulk update ──────────────────────────────────────────────
// Create two items for bulk
handle_save_inventory($pdo, ['equipment_name' => 'Ladder', 'quantity' => 1, 'status' => 'Available'], $ADMIN, 'superadmin', true);
handle_save_inventory($pdo, ['equipment_name' => 'Drill',  'quantity' => 1, 'status' => 'Available'], $ADMIN, 'superadmin', true);
$ids = $pdo->query("SELECT id FROM inventory ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);

$r = handle_bulk_update_inventory($pdo, [
    'ids'   => $ids,
    'field' => 'status',
    'value' => 'Under Maintenance',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Bulk update status');

// ── 13. Audit trail ──────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'INVENTORY%' OR action LIKE 'EQUIPMENT%'")->fetchColumn();
assert_true((int)$log >= 3, 'Inventory audit trail exists');

print_results();
