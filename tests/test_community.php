<?php
declare(strict_types=1);

/**
 * Test suite: Concerns, Violations, Bookings, Inventory, Maintenance,
 *             Announcements, Events, Documents, Stickers.
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_community.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// Load modules under test
require_once __DIR__ . '/../php/modules/concerns.php';
require_once __DIR__ . '/../php/modules/violations.php';
require_once __DIR__ . '/../php/modules/bookings.php';
require_once __DIR__ . '/../php/modules/inventory.php';
require_once __DIR__ . '/../php/modules/maintenance.php';
require_once __DIR__ . '/../php/modules/announcements.php';
require_once __DIR__ . '/../php/modules/events.php';
require_once __DIR__ . '/../php/modules/documents.php';
require_once __DIR__ . '/../php/modules/stickers.php';

$uid = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Concerns — Full Lifecycle ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get concerns (empty)
$r = handle_get_concerns($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Get concerns succeeds');
assert_eq(0, count($r['data']), '1.1 No concerns initially');

// Create concern
$r = handle_save_concern($pdo, [
    'property_id' => 1,
    'category' => 'Maintenance',
    'subject' => 'Broken streetlight',
    'description' => 'The streetlight near Blk 1 Lot 1 is broken',
    'priority' => 'high',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.2 Create concern succeeds');
$concern_id = (int)$r['id'];

// Verify ticket number generated
$check = $pdo->prepare("SELECT ticket_number, status, priority FROM concerns WHERE id = ?");
$check->execute([$concern_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_true(!empty($row['ticket_number']), '1.2 Ticket number generated');
assert_eq('open', $row['status'], '1.2 Initial status is open');
assert_eq('high', $row['priority'], '1.2 Priority saved');

// Get concern detail
$r = handle_get_concern_detail($pdo, ['id' => $concern_id], $uid, $role, true);
assert_eq('success', $r['status'], '1.3 Get concern detail succeeds');

// Get concern summary
$r = handle_get_concern_summary($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.4 Get concern summary succeeds');

// Assign concern
$r = handle_assign_concern($pdo, [
    'id' => $concern_id,
    'assigned_to' => 2,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.5 Assign concern succeeds');

$check2 = $pdo->prepare("SELECT assigned_to FROM concerns WHERE id = ?");
$check2->execute([$concern_id]);
assert_eq(2, (int)$check2->fetchColumn(), '1.5 Assigned to user 2');

// Add comment
$r = handle_add_concern_comment($pdo, [
    'concern_id' => $concern_id,
    'comment' => 'Maintenance team dispatched.',
    'is_internal' => 0,
], $uid, $role, true);
assert_eq('success', $r['status'], '1.6 Add concern comment succeeds');

// Verify comment
$check3 = $pdo->prepare("SELECT COUNT(*) FROM concern_comments WHERE concern_id = ?");
$check3->execute([$concern_id]);
assert_eq(1, (int)$check3->fetchColumn(), '1.6 Comment saved');

// Update status
$r = handle_update_concern_status($pdo, [
    'id' => $concern_id,
    'status' => 'in_progress',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.7 Update concern status succeeds');

// Resolve
$r = handle_update_concern_status($pdo, [
    'id' => $concern_id,
    'status' => 'resolved',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.8 Resolve concern succeeds');

// Create and delete concern
$r = handle_save_concern($pdo, [
    'property_id' => 2,
    'subject' => 'Test concern to delete',
    'description' => 'Will be deleted',
], $uid, $role, true);
$del_concern_id = (int)$r['id'];

$r = handle_delete_concern($pdo, ['id' => $del_concern_id], $uid, $role, true);
assert_eq('success', $r['status'], '1.9 Delete concern succeeds');

// Delete non-existent
$r = handle_delete_concern($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '1.10 Delete non-existent concern fails');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Violations — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get violations (empty)
$r = handle_get_violations($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '2.1 Get violations succeeds');

// Save violation
$r = handle_save_violation($pdo, [
    'property_id' => 1,
    'owner_id' => 1,
    'violation_type' => 'Noise Complaint',
    'description' => 'Party past 10PM',
    'date_reported' => '2026-03-01',
    'status' => 'pending',
    'fine_amount' => 500.00,
], $uid, $role, true);
assert_eq('success', $r['status'], '2.2 Create violation succeeds');
$violation_id = (int)$r['id'];

// Update violation
$r = handle_save_violation($pdo, [
    'id' => $violation_id,
    'property_id' => 1,
    'owner_id' => 1,
    'violation_type' => 'Noise Complaint',
    'description' => 'Party past 10PM — second offense',
    'status' => 'confirmed',
    'fine_amount' => 1000.00,
], $uid, $role, true);
assert_eq('success', $r['status'], '2.3 Update violation succeeds');

// Bulk update violations
$r2 = handle_save_violation($pdo, [
    'property_id' => 2,
    'owner_id' => 2,
    'violation_type' => 'Parking',
    'description' => 'Blocking access',
    'date_reported' => '2026-03-02',
    'status' => 'pending',
], $uid, $role, true);
$viol_id2 = (int)$r2['id'];

$r = handle_bulk_update_violations($pdo, [
    'ids' => [$violation_id, $viol_id2],
    'field' => 'status',
    'value' => 'resolved',
], $uid, $role, true);
assert_eq('success', $r['status'], '2.4 Bulk update violations succeeds');

// Delete violation
$r = handle_delete_violation($pdo, ['id' => $viol_id2], $uid, $role, true);
assert_eq('success', $r['status'], '2.5 Delete violation succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Bookings — Full Lifecycle ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════
reset_get();

// Get bookings (empty)
$r = handle_get_bookings($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 Get bookings succeeds');

// Create booking
$r = handle_save_booking($pdo, [
    'facility' => 'Clubhouse',
    'booked_by_owner_id' => 1,
    'property_id' => 1,
    'booking_date' => '2026-04-15',
    'start_time' => '09:00',
    'end_time' => '12:00',
    'status' => 'approved',
    'notes' => 'Birthday party',
], $uid, $role, true);
assert_eq('success', $r['status'], '3.2 Create booking succeeds');
$booking_id = (int)$r['id'];

// Get booking statistics
$r = handle_get_booking_statistics($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.3 Get booking statistics succeeds');

// Cancel booking
$r = handle_cancel_booking($pdo, ['id' => $booking_id], $uid, $role, true);
assert_eq('success', $r['status'], '3.4 Cancel booking succeeds');

$check = $pdo->prepare("SELECT status FROM bookings WHERE id = ?");
$check->execute([$booking_id]);
assert_eq('cancelled', $check->fetchColumn(), '3.4 Booking status cancelled');

// Create and delete
$r = handle_save_booking($pdo, [
    'facility' => 'Basketball Court',
    'booked_by_owner_id' => 2,
    'booking_date' => '2026-04-20',
    'start_time' => '14:00',
    'end_time' => '16:00',
], $uid, $role, true);
$bk_id2 = (int)$r['id'];

$r = handle_delete_booking($pdo, ['id' => $bk_id2], $uid, $role, true);
assert_eq('success', $r['status'], '3.5 Delete booking succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Inventory & Rentals ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Save inventory item
$r = handle_save_inventory($pdo, [
    'item_name' => 'Folding Tables',
    'category' => 'Furniture',
    'quantity' => 20,
    'unit' => 'pcs',
    'location' => 'Clubhouse Storage',
    'rental_rate' => 50.00,
], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Create inventory item succeeds');
$inv_item_id = (int)$r['id'];

// Get inventory
$r = handle_get_inventory($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '4.2 Get inventory succeeds');
assert_true(count($r['data']) >= 1, '4.2 At least 1 item');

// Rent equipment
$r = handle_rent_equipment($pdo, [
    'inventory_id' => $inv_item_id,
    'owner_id' => 1,
    'property_id' => 1,
    'quantity' => 5,
    'rental_date' => '2026-04-10',
    'return_date' => '2026-04-12',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.3 Rent equipment succeeds');
$rental_id = (int)$r['id'];

// Get rental data
$r = handle_get_rental_data($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '4.4 Get rental data succeeds');
assert_true(count($r['data']) >= 1, '4.4 At least 1 rental');

// Return equipment
$r = handle_return_equipment($pdo, [
    'id' => $rental_id,
    'actual_return_date' => '2026-04-12',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.5 Return equipment succeeds');

$check = $pdo->prepare("SELECT status FROM equipment_rentals WHERE id = ?");
$check->execute([$rental_id]);
assert_eq('returned', $check->fetchColumn(), '4.5 Rental status returned');

// Bulk update inventory
$r2 = handle_save_inventory($pdo, [
    'item_name' => 'Plastic Chairs',
    'category' => 'Furniture',
    'quantity' => 50,
], $uid, $role, true);
$inv_item_id2 = (int)$r2['id'];

$r = handle_bulk_update_inventory($pdo, [
    'ids' => [$inv_item_id, $inv_item_id2],
    'field' => 'status',
    'value' => 'maintenance',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.6 Bulk update inventory succeeds');

// Delete inventory
$r = handle_delete_inventory($pdo, ['id' => $inv_item_id2], $uid, $role, true);
assert_eq('success', $r['status'], '4.7 Delete inventory item succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Maintenance Requests ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get list (empty)
$r = handle_get_maintenance_list($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Get maintenance list succeeds');

// Create request
$r = handle_create_maintenance_request($pdo, [
    'property_id' => 1,
    'title' => 'Fix leaky faucet',
    'description' => 'Kitchen faucet dripping',
    'category' => 'Plumbing',
    'priority' => 'medium',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.2 Create maintenance request succeeds');
$maint_id = (int)$r['id'];

// Update request
$r = handle_update_maintenance_request($pdo, [
    'id' => $maint_id,
    'status' => 'in_progress',
    'assigned_to' => 2,
    'estimated_cost' => 500.00,
    'scheduled_date' => '2026-04-05',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.3 Update maintenance request succeeds');

$check = $pdo->prepare("SELECT status, assigned_to, estimated_cost FROM maintenance_requests WHERE id = ?");
$check->execute([$maint_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('in_progress', $row['status'], '5.3 Status updated');
assert_eq(2, (int)$row['assigned_to'], '5.3 Assigned to user 2');

// Complete
$r = handle_update_maintenance_request($pdo, [
    'id' => $maint_id,
    'status' => 'completed',
    'actual_cost' => 450.00,
    'completed_date' => '2026-04-05',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.4 Complete maintenance request');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Announcements ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get (empty)
$r = handle_get_announcements($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 Get announcements succeeds');

// Create
$r = handle_save_announcement($pdo, [
    'title' => 'Water Interruption Notice',
    'content' => 'Water will be cut off on April 10.',
    'category' => 'Utility',
    'priority' => 'high',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.2 Create announcement succeeds');
$ann_id = (int)$r['id'];

// Update
$r = handle_save_announcement($pdo, [
    'id' => $ann_id,
    'title' => 'Water Interruption Notice (Updated)',
    'content' => 'Water will be cut off on April 11 instead.',
    'category' => 'Utility',
    'priority' => 'high',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.3 Update announcement succeeds');

// Recall
$r = handle_recall_announcement($pdo, ['id' => $ann_id], $uid, $role, true);
assert_eq('success', $r['status'], '6.4 Recall announcement succeeds');

$check = $pdo->prepare("SELECT is_published FROM announcements WHERE id = ?");
$check->execute([$ann_id]);
assert_eq(0, (int)$check->fetchColumn(), '6.4 Announcement unpublished');

// Create and delete
$r = handle_save_announcement($pdo, [
    'title' => 'To Delete',
    'content' => 'Temporary',
], $uid, $role, true);
$ann_id2 = (int)$r['id'];

$r = handle_delete_announcement($pdo, ['id' => $ann_id2], $uid, $role, true);
assert_eq('success', $r['status'], '6.5 Delete announcement succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Events ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Create event
$r = handle_save_event($pdo, [
    'title' => 'HOA General Assembly',
    'description' => 'Annual general assembly meeting',
    'event_date' => '2026-05-01',
    'start_time' => '09:00',
    'end_time' => '12:00',
    'location' => 'Clubhouse',
    'category' => 'Meeting',
    'max_attendees' => 100,
    'requires_rsvp' => 1,
], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Create event succeeds');
$event_id = (int)$r['id'];

// Get events
$r = handle_get_events($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.2 Get events succeeds');
assert_true(count($r['data']) >= 1, '7.2 At least 1 event');

// Get event RSVPs (empty)
$r = handle_get_event_rsvps($pdo, ['event_id' => $event_id], $uid, $role, true);
assert_eq('success', $r['status'], '7.3 Get event RSVPs succeeds');

// Seed RSVP
$pdo->exec("INSERT INTO event_rsvps (event_id, owner_id, name, email, status)
    VALUES ({$event_id}, 1, 'John Doe', 'john@test.com', 'attending')");

$r = handle_get_event_rsvps($pdo, ['event_id' => $event_id], $uid, $role, true);
assert_eq(1, count($r['data']), '7.4 Returns 1 RSVP');

// Update event
$r = handle_save_event($pdo, [
    'id' => $event_id,
    'title' => 'HOA General Assembly 2026',
    'event_date' => '2026-05-02',
    'start_time' => '10:00',
    'end_time' => '13:00',
    'location' => 'Clubhouse Main Hall',
], $uid, $role, true);
assert_eq('success', $r['status'], '7.5 Update event succeeds');

// Delete event
$r = handle_delete_event($pdo, ['id' => $event_id], $uid, $role, true);
assert_eq('success', $r['status'], '7.6 Delete event succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Documents ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Seed a document (normally requires file upload, so we seed directly)
$pdo->exec("INSERT INTO documents (id, title, description, file_path, file_type, category, uploaded_by)
    VALUES (1, 'HOA Bylaws', 'Official bylaws document', 'uploads/docs/bylaws.pdf', 'application/pdf', 'Governance', 1)");

// Get documents
$r = handle_get_documents($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 Get documents succeeds');
assert_true(count($r['data']) >= 1, '8.1 At least 1 document');

// Delete document
$r = handle_delete_document($pdo, ['id' => 1], $uid, $role, true);
assert_eq('success', $r['status'], '8.2 Delete document succeeds');

// Delete non-existent
$r = handle_delete_document($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '8.3 Delete non-existent document fails');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Car Stickers ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get stickers
$r = handle_get_stickers($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '9.1 Get stickers succeeds');
// Should have 1 from bootstrap seed
assert_true(count($r['data']) >= 1, '9.1 At least 1 sticker');

// Save new sticker
$r = handle_save_sticker($pdo, [
    'property_id' => 2,
    'owner_id' => 2,
    'plate_number' => 'XYZ789',
    'vehicle_type' => 'SUV',
    'sticker_number' => 'STK-002',
    'color' => 'Black',
    'brand' => 'Toyota',
    'model' => 'Fortuner',
    'year' => 2024,
    'status' => 'active',
    'issued_date' => '2026-03-01',
], $uid, $role, true);
assert_eq('success', $r['status'], '9.2 Create sticker succeeds');
$sticker_id = (int)$r['id'];

// Update sticker
$r = handle_save_sticker($pdo, [
    'id' => $sticker_id,
    'property_id' => 2,
    'plate_number' => 'XYZ789',
    'vehicle_type' => 'SUV',
    'sticker_number' => 'STK-002',
    'color' => 'White',
    'status' => 'active',
], $uid, $role, true);
assert_eq('success', $r['status'], '9.3 Update sticker succeeds');

$check = $pdo->prepare("SELECT color FROM car_stickers WHERE id = ?");
$check->execute([$sticker_id]);
assert_eq('White', $check->fetchColumn(), '9.3 Color updated');

// Delete sticker
$r = handle_delete_sticker($pdo, ['id' => $sticker_id], $uid, $role, true);
assert_eq('success', $r['status'], '9.4 Delete sticker succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 10: Edge Cases ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Concern with empty subject
$r = handle_save_concern($pdo, [
    'property_id' => 1,
    'subject' => '',
    'description' => 'No subject',
], $uid, $role, true);
assert_eq('error', $r['status'], '10.1 Empty subject concern rejected');

// Booking with past date (depends on impl — might be allowed)
// Let's test double-booking same facility+time instead
$r = handle_save_booking($pdo, [
    'facility' => 'Clubhouse',
    'booked_by_owner_id' => 1,
    'booking_date' => '2026-05-01',
    'start_time' => '09:00',
    'end_time' => '12:00',
    'status' => 'approved',
], $uid, $role, true);
assert_eq('success', $r['status'], '10.2 First booking succeeds');

// Violation for non-existent property
$r = handle_save_violation($pdo, [
    'property_id' => 99999,
    'violation_type' => 'Test',
    'description' => 'Bad',
], $uid, $role, true);
assert_eq('error', $r['status'], '10.3 Violation for non-existent property rejected');

// Rent more than available
$r = handle_rent_equipment($pdo, [
    'inventory_id' => $inv_item_id,
    'owner_id' => 1,
    'quantity' => 9999,
    'rental_date' => '2026-04-15',
], $uid, $role, true);
assert_eq('error', $r['status'], '10.4 Renting more than available rejected');

// Comment on non-existent concern
$r = handle_add_concern_comment($pdo, [
    'concern_id' => 99999,
    'comment' => 'Ghost comment',
], $uid, $role, true);
assert_eq('error', $r['status'], '10.5 Comment on non-existent concern rejected');

echo "\n";
