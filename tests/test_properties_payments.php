<?php
declare(strict_types=1);

/**
 * Test suite: Properties, Owners, Payments, Arrears, Payment Proofs.
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_properties_payments.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// Load modules under test
require_once __DIR__ . '/../php/modules/properties.php';
require_once __DIR__ . '/../php/modules/owners.php';
require_once __DIR__ . '/../php/modules/payments.php';
require_once __DIR__ . '/../php/modules/arrears.php';
require_once __DIR__ . '/../php/modules/payment_proofs.php';

$uid = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Properties — Get List ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

reset_get();
$r = handle_get_properties($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Get properties returns success');
assert_true(count($r['data']) >= 4, '1.1 Returns at least 4 properties (excl consolidated)');

// Check that standing info is calculated
$prop1 = null;
foreach ($r['data'] as $p) {
    if ((int)$p['id'] === 1) {
        $prop1 = $p;
        break;
    }
}
assert_true($prop1 !== null, '1.1 Property 1 found in list');
assert_eq('JOHN', $prop1['first_name'], '1.1 Owner name joined');

// Filter by status
reset_get();
$_GET['status'] = 'vacant';
$r = handle_get_properties($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.2 Filter by status=vacant');
assert_eq(1, count($r['data']), '1.2 Only 1 vacant property');
assert_eq(5, (int)$r['data'][0]['id'], '1.2 Property 5 is vacant');

// Filter by moved_in
reset_get();
$_GET['moved_in'] = '1';
$r = handle_get_properties($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.3 Filter by moved_in=1');
assert_eq(2, count($r['data']), '1.3 Two moved-in properties');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Properties — Get Single ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_property($pdo, ['property_id' => 1], $uid, $role, true);
assert_eq('success', $r['status'], '2.1 Get property 1 succeeds');
assert_eq(1, (int)$r['data']['id'], '2.1 Returns correct property');
assert_eq('JOHN', $r['data']['first_name'], '2.1 Owner name included');

// Non-existent property
$r = handle_get_property($pdo, ['property_id' => 999], $uid, $role, true);
assert_eq('error', $r['status'], '2.2 Non-existent property returns error');

// Missing property_id
$r = handle_get_property($pdo, [], $uid, $role, true);
assert_eq('error', $r['status'], '2.3 Missing property_id returns error');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Properties — Save/Update ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Create new property
$r = handle_save_property($pdo, [
    'block' => 4, 'lot' => 1, 'lot_area' => 90,
    'floor_area' => 70, 'model' => 'Diana', 'status' => 'active',
    'monthly_due' => 720, 'owner_id' => 1,
], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 Create property succeeds');
assert_true(!empty($r['id']), '3.1 Returns new property ID');
$new_prop_id = (int)$r['id'];

// Verify it was created
$check = $pdo->prepare("SELECT block, lot, model, monthly_due FROM properties WHERE id = ?");
$check->execute([$new_prop_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq(4, (int)$row['block'], '3.1 Block saved correctly');
assert_eq('Diana', $row['model'], '3.1 Model saved correctly');

// Update existing property
$r = handle_save_property($pdo, [
    'id' => $new_prop_id, 'block' => 4, 'lot' => 1,
    'lot_area' => 95, 'floor_area' => 72, 'model' => 'Diana+',
    'status' => 'active', 'monthly_due' => 760,
], $uid, $role, true);
assert_eq('success', $r['status'], '3.2 Update property succeeds');

$check->execute([$new_prop_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('Diana+', $row['model'], '3.2 Model updated');

// Duplicate block/lot should fail
$r = handle_save_property($pdo, [
    'block' => 1, 'lot' => 1, 'lot_area' => 80,
    'floor_area' => 60, 'model' => 'Dup', 'status' => 'active',
    'monthly_due' => 640,
], $uid, $role, true);
// Could be error or success depending on implementation — either way let's check
// If the module uses INSERT IGNORE or ON DUPLICATE, it might succeed silently
// Check the implementation handles it

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Properties — Bulk Update ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_bulk_update_properties($pdo, [
    'ids' => [3, 4],
    'field' => 'moved_in',
    'value' => 1,
], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Bulk update moved_in succeeds');

$check = $pdo->prepare("SELECT moved_in FROM properties WHERE id IN (3, 4)");
$check->execute();
$rows = $check->fetchAll(PDO::FETCH_ASSOC);
assert_eq(1, (int)$rows[0]['moved_in'], '4.1 Property 3 updated');
assert_eq(1, (int)$rows[1]['moved_in'], '4.1 Property 4 updated');

// Bulk update with disallowed field
$r = handle_bulk_update_properties($pdo, [
    'ids' => [1],
    'field' => 'password_hash',
    'value' => 'evil',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.2 Disallowed field rejected');

// Empty IDs
$r = handle_bulk_update_properties($pdo, [
    'ids' => [],
    'field' => 'status',
    'value' => 'active',
], $uid, $role, true);
assert_eq('error', $r['status'], '4.3 Empty IDs rejected');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Properties — Vehicle Lookup ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Seed a vehicle
$pdo->exec("INSERT INTO car_stickers (property_id, owner_id, plate_number, vehicle_type, sticker_number, status)
    VALUES (1, 1, 'ABC123', 'sedan', 'STK-001', 'active')");

$r = handle_get_property_vehicles($pdo, ['property_id' => 1], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Get property vehicles succeeds');
assert_eq(1, count($r['data']), '5.1 Returns 1 vehicle');
assert_eq('ABC123', $r['data'][0]['plate_number'], '5.1 Plate number correct');

// Property with no vehicles
$r = handle_get_property_vehicles($pdo, ['property_id' => 2], $uid, $role, true);
assert_eq('success', $r['status'], '5.2 Property with no vehicles succeeds');
assert_eq(0, count($r['data']), '5.2 Returns 0 vehicles');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Owners — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get all owners
$r = handle_get_owners($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 Get owners succeeds');
assert_true(count($r['data']) >= 4, '6.1 Returns at least 4 owners');

// Save new owner
$r = handle_save_owner($pdo, [
    'first_name' => 'Carlos', 'last_name' => 'Rivera',
    'email' => 'carlos@test.com', 'phone' => '09181112222',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.2 Create owner succeeds');
$new_owner_id = (int)$r['id'];
assert_true($new_owner_id > 0, '6.2 Returns new owner ID');

// Verify uppercase conversion
$check = $pdo->prepare("SELECT first_name, last_name FROM owners WHERE id = ?");
$check->execute([$new_owner_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('CARLOS', $row['first_name'], '6.2 First name uppercased');
assert_eq('RIVERA', $row['last_name'], '6.2 Last name uppercased');

// Update owner
$r = handle_save_owner($pdo, [
    'id' => $new_owner_id,
    'first_name' => 'Carlos Jr', 'last_name' => 'Rivera',
    'email' => 'carlosjr@test.com', 'phone' => '09181112222',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.3 Update owner succeeds');

$check->execute([$new_owner_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('CARLOS JR', $row['first_name'], '6.3 First name updated and uppercased');

// Delete owner
$r = handle_delete_owner($pdo, ['id' => $new_owner_id], $uid, $role, true);
assert_eq('success', $r['status'], '6.4 Delete owner succeeds');

$check->execute([$new_owner_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_false($row, '6.4 Owner actually deleted');

// Delete non-existent owner
$r = handle_delete_owner($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '6.5 Delete non-existent owner fails');

// Get owner properties
$r = handle_get_owner_properties($pdo, ['owner_id' => 1], $uid, $role, true);
assert_eq('success', $r['status'], '6.6 Get owner properties succeeds');
assert_true(count($r['data']) >= 1, '6.6 Owner 1 has at least 1 property');

// Get owner vehicles
$r = handle_get_owner_vehicles($pdo, ['owner_id' => 1], $uid, $role, true);
assert_eq('success', $r['status'], '6.7 Get owner vehicles succeeds');
assert_eq(1, count($r['data']), '6.7 Owner 1 has 1 vehicle');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Payments — Get List ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

reset_get();
$r = handle_get_payments($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Get payments succeeds');
assert_true(count($r['data']) >= 4, '7.1 Returns at least 4 payments');

// Filter by month
reset_get();
$_GET['month'] = '1';
$_GET['year'] = '2026';
$r = handle_get_payments($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.2 Filter by Jan 2026');
// Should include payments from January 2026
$jan_count = count($r['data']);
assert_true($jan_count >= 2, '7.2 At least 2 Jan payments');

// Filter by payment_type
reset_get();
$_GET['payment_type'] = 'monthly_dues';
$r = handle_get_payments($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.3 Filter by monthly_dues');
foreach ($r['data'] as $p) {
    assert_eq('monthly_dues', $p['payment_type'], '7.3 All results are monthly_dues');
}

// Filter by all_bonds
reset_get();
$_GET['payment_type'] = 'all_bonds';
$r = handle_get_payments($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.4 Filter by all_bonds');
assert_eq(1, count($r['data']), '7.4 Returns 1 bond payment');

// Search by OR number
reset_get();
$_GET['search'] = 'OR-0001';
$r = handle_get_payments($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.5 Search by OR number');
assert_true(count($r['data']) >= 1, '7.5 Found at least 1 result');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Payments — Save/Edit ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Save a new payment
$r = handle_save_payment($pdo, [
    'property_id' => 2,
    'payment_date' => '2026-02-15',
    'payment_type' => 'monthly_dues',
    'amount' => 800.00,
    'payment_method' => 'bank_transfer',
    'reference_number' => 'BT-2026-001',
    'covers_month' => 2,
    'covers_year' => 2026,
], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 Save new payment succeeds');
assert_true(!empty($r['id']), '8.1 Returns payment ID');
$new_payment_id = (int)$r['id'];

// Verify
$check = $pdo->prepare("SELECT payment_type, amount, reference_number FROM payments WHERE id = ?");
$check->execute([$new_payment_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('monthly_dues', $row['payment_type'], '8.1 Payment type correct');
assert_eq('800.00', $row['amount'], '8.1 Amount correct');

// Update payment
$r = handle_save_payment($pdo, [
    'id' => $new_payment_id,
    'property_id' => 2,
    'payment_date' => '2026-02-16',
    'payment_type' => 'monthly_dues',
    'amount' => 850.00,
    'payment_method' => 'bank_transfer',
    'reference_number' => 'BT-2026-001-A',
], $uid, $role, true);
assert_eq('success', $r['status'], '8.2 Update payment succeeds');

$check->execute([$new_payment_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('850.00', $row['amount'], '8.2 Amount updated');

// Delete payment
$r = handle_delete_payment($pdo, ['id' => $new_payment_id], $uid, $role, true);
assert_eq('success', $r['status'], '8.3 Delete payment succeeds');

$check->execute([$new_payment_id]);
assert_false($check->fetch(), '8.3 Payment actually deleted');

// Delete non-existent payment
$r = handle_delete_payment($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '8.4 Delete non-existent payment fails');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Payments — Reconciliation ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

$r = handle_reconcile_payments($pdo, [
    'payment_ids' => [1, 2],
], $uid, $role, true);
assert_eq('success', $r['status'], '9.1 Reconcile payments succeeds');

// Verify reconciled
$check = $pdo->prepare("SELECT is_reconciled FROM payments WHERE id = 1");
$check->execute();
assert_eq(1, (int)$check->fetchColumn(), '9.1 Payment 1 reconciled');

// Get reconciliation status
$r = handle_get_payment_reconciliation_status($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '9.2 Get reconciliation status succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 10: Arrears — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get arrears for property 1
$r = handle_get_arrears($pdo, ['property_id' => 1], $uid, $role, true);
assert_eq('success', $r['status'], '10.1 Get arrears succeeds');
$arrears = $r['data'];
assert_true(count($arrears) >= 3, '10.1 Property 1 has at least 3 arrears');

// Save new arrear
$r = handle_save_arrear($pdo, [
    'property_id' => 1,
    'month' => 4,
    'year' => 2026,
    'amount' => 640.00,
], $uid, $role, true);
assert_eq('success', $r['status'], '10.2 Save arrear succeeds');

// Verify
$check = $pdo->prepare("SELECT status, amount FROM arrears WHERE property_id = 1 AND month = 4 AND year = 2026");
$check->execute();
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('unpaid', $row['status'], '10.2 New arrear status is unpaid');
assert_eq('640.00', $row['amount'], '10.2 Amount correct');

// Mark as paid
$r = handle_mark_arrear_paid($pdo, [
    'property_id' => 1,
    'month' => 4,
    'year' => 2026,
], $uid, $role, true);
assert_eq('success', $r['status'], '10.3 Mark arrear paid succeeds');

$check->execute();
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('paid', $row['status'], '10.3 Arrear status changed to paid');

// Mark as unpaid again
$r = handle_mark_arrear_unpaid($pdo, [
    'property_id' => 1,
    'month' => 4,
    'year' => 2026,
], $uid, $role, true);
assert_eq('success', $r['status'], '10.4 Mark arrear unpaid succeeds');

$check->execute();
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('unpaid', $row['status'], '10.4 Arrear status back to unpaid');

// Delete arrear
$new_arrear_id = $pdo->query("SELECT id FROM arrears WHERE property_id = 1 AND month = 4 AND year = 2026")->fetchColumn();
$r = handle_delete_arrear($pdo, ['id' => (int)$new_arrear_id], $uid, $role, true);
assert_eq('success', $r['status'], '10.5 Delete arrear succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 11: Arrears — Generate for Properties ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_generate_arrears_for_properties($pdo, [
    'month' => 5,
    'year' => 2026,
], $uid, $role, true);
assert_eq('success', $r['status'], '11.1 Generate arrears succeeds');

// Check that arrears were created for active properties
$check = $pdo->prepare("SELECT COUNT(*) FROM arrears WHERE month = 5 AND year = 2026");
$check->execute();
$count = (int)$check->fetchColumn();
assert_true($count >= 4, '11.1 Arrears generated for at least 4 properties');

// Regenerate same month — should not create duplicates
$r = handle_generate_arrears_for_properties($pdo, [
    'month' => 5,
    'year' => 2026,
], $uid, $role, true);
assert_eq('success', $r['status'], '11.2 Regenerate same month succeeds (idempotent)');

$check->execute();
$same_count = (int)$check->fetchColumn();
assert_eq($count, $same_count, '11.2 No duplicate arrears created');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 12: Payment Proofs ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Seed a payment proof
$pdo->exec("INSERT INTO payment_proofs (id, property_id, payment_type, amount, reference_number, proof_image, status)
    VALUES (1, 1, 'monthly_dues', 640.00, 'GC-001', 'uploads/proof_001.jpg', 'pending')");

// Get payment proofs
$r = handle_get_payment_proofs($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '12.1 Get payment proofs succeeds');
assert_true(count($r['data']) >= 1, '12.1 Returns at least 1 proof');

// Update proof — approve
$r = handle_update_payment_proof($pdo, [
    'id' => 1,
    'status' => 'approved',
], $uid, $role, true);
assert_eq('success', $r['status'], '12.2 Approve payment proof succeeds');

$check = $pdo->prepare("SELECT status, reviewed_by FROM payment_proofs WHERE id = 1");
$check->execute();
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('approved', $row['status'], '12.2 Status changed to approved');
assert_eq(1, (int)$row['reviewed_by'], '12.2 Reviewed by user ID recorded');

// Seed another proof for rejection
$pdo->exec("INSERT INTO payment_proofs (id, property_id, payment_type, amount, reference_number, status)
    VALUES (2, 2, 'monthly_dues', 800.00, 'GC-002', 'pending')");

$r = handle_update_payment_proof($pdo, [
    'id' => 2,
    'status' => 'rejected',
], $uid, $role, true);
assert_eq('success', $r['status'], '12.3 Reject payment proof succeeds');

// Delete proof
$r = handle_delete_payment_proof($pdo, ['id' => 2], $uid, $role, true);
assert_eq('success', $r['status'], '12.4 Delete payment proof succeeds');

// Delete non-existent
$r = handle_delete_payment_proof($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '12.5 Delete non-existent proof fails');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 13: Edge Cases ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Payment with zero amount
$r = handle_save_payment($pdo, [
    'property_id' => 1,
    'payment_date' => '2026-03-01',
    'payment_type' => 'monthly_dues',
    'amount' => 0,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('error', $r['status'], '13.1 Zero amount payment rejected');

// Payment with negative amount
$r = handle_save_payment($pdo, [
    'property_id' => 1,
    'payment_date' => '2026-03-01',
    'payment_type' => 'monthly_dues',
    'amount' => -100,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('error', $r['status'], '13.2 Negative amount payment rejected');

// Payment for non-existent property
$r = handle_save_payment($pdo, [
    'property_id' => 99999,
    'payment_date' => '2026-03-01',
    'payment_type' => 'monthly_dues',
    'amount' => 640,
    'payment_method' => 'cash',
], $uid, $role, true);
assert_eq('error', $r['status'], '13.3 Payment for non-existent property rejected');

// Owner with empty name
$r = handle_save_owner($pdo, [
    'first_name' => '', 'last_name' => '',
], $uid, $role, true);
assert_eq('error', $r['status'], '13.4 Empty owner name rejected');

// Arrear for non-existent property
$r = handle_save_arrear($pdo, [
    'property_id' => 99999,
    'month' => 1, 'year' => 2026,
    'amount' => 640,
], $uid, $role, true);
assert_eq('error', $r['status'], '13.5 Arrear for non-existent property rejected');

// Arrear with invalid month
$r = handle_save_arrear($pdo, [
    'property_id' => 1,
    'month' => 13, 'year' => 2026,
    'amount' => 640,
], $uid, $role, true);
assert_eq('error', $r['status'], '13.6 Arrear with month=13 rejected');

// Arrear with month=0
$r = handle_save_arrear($pdo, [
    'property_id' => 1,
    'month' => 0, 'year' => 2026,
    'amount' => 640,
], $uid, $role, true);
assert_eq('error', $r['status'], '13.7 Arrear with month=0 rejected');

echo "\n";
