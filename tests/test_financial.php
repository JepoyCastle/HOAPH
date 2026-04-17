<?php
declare(strict_types=1);

/**
 * Test suite: Expenses, Budget, Invoices, Fines, Collection, Bonds, Refunds, Transfers.
 *
 * Run: cd /var/www/hoaph-demo && php tests/test_financial.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// Load modules under test
require_once __DIR__ . '/../php/modules/expenses.php';
require_once __DIR__ . '/../php/modules/budget.php';
require_once __DIR__ . '/../php/modules/invoices.php';
require_once __DIR__ . '/../php/modules/fines.php';
require_once __DIR__ . '/../php/modules/collection.php';
require_once __DIR__ . '/../php/modules/bonds.php';
require_once __DIR__ . '/../php/modules/refunds.php';
require_once __DIR__ . '/../php/modules/transfers.php';

$uid = 1;
$role = 'superadmin';

// ═══════════════════════════════════════════════════════════════════════════════
echo "═══ GROUP 1: Expenses — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get expenses (empty initially — seed data only has payments)
$r = handle_get_expenses($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '1.1 Get expenses succeeds');
assert_eq(0, count($r['data']), '1.1 No expenses initially');

// Save new expense
$r = handle_save_expense($pdo, [
    'expense_date' => '2026-03-01',
    'category' => 'Utilities',
    'description' => 'Electric bill for clubhouse',
    'amount' => 3500.00,
    'receipt_no' => 'REC-001',
    'vendor' => 'MERALCO',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.2 Create expense succeeds');
assert_true(!empty($r['id']), '1.2 Returns expense ID');
$exp_id = (int)$r['id'];

// Verify
$check = $pdo->prepare("SELECT category, amount, vendor FROM expenses WHERE id = ?");
$check->execute([$exp_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('Utilities', $row['category'], '1.2 Category saved');
assert_eq('3500.00', $row['amount'], '1.2 Amount saved');
assert_eq('MERALCO', $row['vendor'], '1.2 Vendor saved');

// Update expense
$r = handle_save_expense($pdo, [
    'id' => $exp_id,
    'expense_date' => '2026-03-01',
    'category' => 'Utilities',
    'description' => 'Electric bill for clubhouse (March)',
    'amount' => 3800.00,
    'receipt_no' => 'REC-001-A',
    'vendor' => 'MERALCO',
], $uid, $role, true);
assert_eq('success', $r['status'], '1.3 Update expense succeeds');

$check->execute([$exp_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('3800.00', $row['amount'], '1.3 Amount updated');

// Create second expense for voiding
$r = handle_save_expense($pdo, [
    'expense_date' => '2026-03-02',
    'category' => 'Repairs',
    'description' => 'Gate repair',
    'amount' => 1500.00,
], $uid, $role, true);
$exp_id2 = (int)$r['id'];

// Void expense
$r = handle_void_expense($pdo, ['id' => $exp_id2], $uid, $role, true);
assert_eq('success', $r['status'], '1.4 Void expense succeeds');

$check2 = $pdo->prepare("SELECT status FROM expenses WHERE id = ?");
$check2->execute([$exp_id2]);
assert_eq('voided', $check2->fetchColumn(), '1.4 Status changed to voided');

// Void non-existent
$r = handle_void_expense($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '1.5 Void non-existent expense fails');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 2: Budget — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get budgets (empty initially)
$r = handle_get_budgets($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '2.1 Get budgets succeeds');

// Create budget
$r = handle_save_budget($pdo, [
    'fiscal_year' => 2026,
    'category' => 'Utilities',
    'amount' => 50000.00,
    'description' => 'Annual electric budget',
], $uid, $role, true);
assert_eq('success', $r['status'], '2.2 Create budget succeeds');
assert_true(!empty($r['id']), '2.2 Returns budget ID');
$budget_id = (int)$r['id'];

// Create second budget
$r = handle_save_budget($pdo, [
    'fiscal_year' => 2026,
    'category' => 'Repairs',
    'amount' => 30000.00,
], $uid, $role, true);
assert_eq('success', $r['status'], '2.3 Create second budget succeeds');
$budget_id2 = (int)$r['id'];

// Get budgets — should have 2
$r = handle_get_budgets($pdo, ['fiscal_year' => 2026], $uid, $role, true);
assert_eq('success', $r['status'], '2.4 Get budgets for 2026');
assert_eq(2, count($r['data']), '2.4 Returns 2 budget items');

// Update budget
$r = handle_save_budget($pdo, [
    'id' => $budget_id,
    'fiscal_year' => 2026,
    'category' => 'Utilities',
    'amount' => 55000.00,
    'description' => 'Updated electric budget',
], $uid, $role, true);
assert_eq('success', $r['status'], '2.5 Update budget succeeds');

// Delete budget
$r = handle_delete_budget($pdo, ['id' => $budget_id2], $uid, $role, true);
assert_eq('success', $r['status'], '2.6 Delete budget succeeds');

$check = $pdo->prepare("SELECT COUNT(*) FROM budget WHERE fiscal_year = 2026");
$check->execute();
assert_eq(1, (int)$check->fetchColumn(), '2.6 Only 1 budget remaining');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 3: Invoices — Full Lifecycle ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Create invoice
$r = handle_save_invoice($pdo, [
    'property_id' => 1,
    'issue_date' => '2026-03-01',
    'due_date' => '2026-03-31',
    'notes' => 'March dues',
    'items' => [
        ['description' => 'Monthly Dues - March 2026', 'quantity' => 1, 'unit_price' => 640.00],
        ['description' => 'Late Fee', 'quantity' => 1, 'unit_price' => 50.00],
    ],
], $uid, $role, true);
assert_eq('success', $r['status'], '3.1 Create invoice succeeds');
$inv_id = (int)$r['id'];

// Verify total
$check = $pdo->prepare("SELECT invoice_number, total_amount, status FROM invoices WHERE id = ?");
$check->execute([$inv_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('690.00', $row['total_amount'], '3.1 Total calculated (640+50)');
assert_eq('draft', $row['status'], '3.1 Initial status is draft');
assert_true(str_starts_with($row['invoice_number'], 'INV-'), '3.1 Invoice number generated');

// Get invoices
$r = handle_get_invoices($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.2 Get invoices succeeds');
assert_true(count($r['data']) >= 1, '3.2 At least 1 invoice');

// Get invoice detail
$r = handle_get_invoice_detail($pdo, ['id' => $inv_id], $uid, $role, true);
assert_eq('success', $r['status'], '3.3 Get invoice detail succeeds');
assert_eq(2, count($r['data']['items']), '3.3 Has 2 line items');

// Get invoice summary
$r = handle_get_invoice_summary($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '3.4 Get invoice summary succeeds');

// Update status: draft → sent
$r = handle_update_invoice_status($pdo, [
    'id' => $inv_id,
    'status' => 'sent',
], $uid, $role, true);
assert_eq('success', $r['status'], '3.5 Update status draft→sent succeeds');

// Update status: sent → overdue
$r = handle_update_invoice_status($pdo, [
    'id' => $inv_id,
    'status' => 'overdue',
], $uid, $role, true);
assert_eq('success', $r['status'], '3.6 Update status sent→overdue succeeds');

// Invalid transition: overdue → draft (should fail)
$r = handle_update_invoice_status($pdo, [
    'id' => $inv_id,
    'status' => 'draft',
], $uid, $role, true);
assert_eq('error', $r['status'], '3.7 Invalid transition overdue→draft rejected');

// Apply payment to invoice
// First create a matching payment
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method)
    VALUES (100, 1, '2026-03-15', 'OR-0100', 'OR', 'monthly_dues', 690.00, 'cash')");

$r = handle_apply_payment_to_invoice($pdo, [
    'invoice_id' => $inv_id,
    'payment_id' => 100,
    'amount' => 690.00,
], $uid, $role, true);
assert_eq('success', $r['status'], '3.8 Apply payment to invoice succeeds');

// Verify amount_paid updated
$check->execute([$inv_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('690.00', $row['amount_paid'] ?? $pdo->query("SELECT amount_paid FROM invoices WHERE id = {$inv_id}")->fetchColumn(), '3.8 amount_paid updated');

// Remove payment from invoice
$r = handle_remove_payment_from_invoice($pdo, [
    'invoice_id' => $inv_id,
    'payment_id' => 100,
], $uid, $role, true);
assert_eq('success', $r['status'], '3.9 Remove payment from invoice succeeds');

// Delete invoice (must change back to draft first)
$pdo->prepare("UPDATE invoices SET status = 'draft' WHERE id = ?")->execute([$inv_id]);
$r = handle_delete_invoice($pdo, ['id' => $inv_id], $uid, $role, true);
assert_eq('success', $r['status'], '3.10 Delete draft invoice succeeds');

// Create and try to delete non-draft
$r = handle_save_invoice($pdo, [
    'property_id' => 2,
    'issue_date' => '2026-03-01',
    'due_date' => '2026-03-31',
    'items' => [['description' => 'Test', 'quantity' => 1, 'unit_price' => 100.00]],
], $uid, $role, true);
$inv_id2 = (int)$r['id'];
$pdo->prepare("UPDATE invoices SET status = 'sent' WHERE id = ?")->execute([$inv_id2]);

$r = handle_delete_invoice($pdo, ['id' => $inv_id2], $uid, $role, true);
assert_eq('error', $r['status'], '3.11 Cannot delete non-draft invoice');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 4: Fines — CRUD ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Seed a violation for fine linking
$pdo->exec("INSERT INTO violations (id, property_id, owner_id, violation_type, description, date_reported, status, created_by)
    VALUES (1, 1, 1, 'Noise', 'Loud party', '2026-02-15', 'pending', 1)");

// Get fines (empty)
$r = handle_get_fines_data($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '4.1 Get fines succeeds');

// Create fine
$r = handle_create_fine($pdo, [
    'violation_id' => 1,
    'property_id' => 1,
    'owner_id' => 1,
    'fine_type' => 'Noise Violation',
    'amount' => 500.00,
    'due_date' => '2026-04-01',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.2 Create fine succeeds');
$fine_id = (int)$r['id'];

// Update fine status
$r = handle_update_fine_status($pdo, [
    'id' => $fine_id,
    'status' => 'paid',
    'paid_date' => '2026-03-15',
], $uid, $role, true);
assert_eq('success', $r['status'], '4.3 Update fine status to paid');

$check = $pdo->prepare("SELECT status, paid_date FROM fines WHERE id = ?");
$check->execute([$fine_id]);
$row = $check->fetch(PDO::FETCH_ASSOC);
assert_eq('paid', $row['status'], '4.3 Status changed to paid');

// Create and delete fine
$r = handle_create_fine($pdo, [
    'property_id' => 2,
    'owner_id' => 2,
    'fine_type' => 'Parking Violation',
    'amount' => 300.00,
], $uid, $role, true);
$fine_id2 = (int)$r['id'];

$r = handle_delete_fine($pdo, ['id' => $fine_id2], $uid, $role, true);
assert_eq('success', $r['status'], '4.4 Delete fine succeeds');

// Delete non-existent fine
$r = handle_delete_fine($pdo, ['id' => 99999], $uid, $role, true);
assert_eq('error', $r['status'], '4.5 Delete non-existent fine fails');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 5: Collection Logs ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Log collection attempt
$r = handle_log_collection_attempt($pdo, [
    'property_id' => 3,
    'method' => 'phone_call',
    'notes' => 'Called owner, no answer',
    'attempt_date' => '2026-03-10',
    'result' => 'no_answer',
], $uid, $role, true);
assert_eq('success', $r['status'], '5.1 Log collection attempt succeeds');
$coll_id = (int)$r['id'];

// Get collection logs
$r = handle_get_collection_logs($pdo, ['property_id' => 3], $uid, $role, true);
assert_eq('success', $r['status'], '5.2 Get collection logs succeeds');
assert_true(count($r['data']) >= 1, '5.2 At least 1 log');

// Delete collection log
$r = handle_delete_collection_log($pdo, ['id' => $coll_id], $uid, $role, true);
assert_eq('success', $r['status'], '5.3 Delete collection log succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 6: Bond Types ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// List bond types
$r = handle_list_bond_types($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '6.1 List bond types succeeds');
assert_eq(2, count($r['data']), '6.1 Returns 2 bond types');

// Save new bond type
$r = handle_save_bond_type($pdo, [
    'name' => 'Swimming Pool Bond',
    'amount' => 2000.00,
    'category' => 'facility',
    'description' => 'Bond for pool construction',
], $uid, $role, true);
assert_eq('success', $r['status'], '6.2 Create bond type succeeds');
$bond_type_id = (int)$r['id'];

// Toggle bond type status
$r = handle_toggle_bond_type_status($pdo, ['id' => $bond_type_id], $uid, $role, true);
assert_eq('success', $r['status'], '6.3 Toggle bond type status');

$check = $pdo->prepare("SELECT is_active FROM bond_types WHERE id = ?");
$check->execute([$bond_type_id]);
assert_eq(0, (int)$check->fetchColumn(), '6.3 Bond type deactivated');

// Toggle back
$r = handle_toggle_bond_type_status($pdo, ['id' => $bond_type_id], $uid, $role, true);
$check->execute([$bond_type_id]);
assert_eq(1, (int)$check->fetchColumn(), '6.4 Bond type reactivated');

// Delete bond type
$r = handle_delete_bond_type($pdo, ['id' => $bond_type_id], $uid, $role, true);
assert_eq('success', $r['status'], '6.5 Delete bond type succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 7: Refunds ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get refunds (empty)
$r = handle_get_all_refunds($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '7.1 Get all refunds succeeds');

// Seed a refund
$pdo->exec("INSERT INTO refunds (id, payment_id, property_id, amount, reason, status, created_by)
    VALUES (1, 4, 1, 5000.00, 'Bond returned', 'pending', 1)");

// Get refund data
$r = handle_get_refund_data($pdo, ['id' => 1], $uid, $role, true);
assert_eq('success', $r['status'], '7.2 Get refund data succeeds');

// Process refund (approve)
$r = handle_process_refund($pdo, [
    'payment_id' => 4,
    'amount' => 5000.00,
    'reason' => 'Bond deposit returned',
], $uid, $role, true);
assert_eq('success', $r['status'], '7.3 Process refund succeeds');

// Update refund
$r = handle_update_refund($pdo, [
    'id' => 1,
    'status' => 'approved',
], $uid, $role, true);
assert_eq('success', $r['status'], '7.4 Update refund status succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 8: Property Transfers ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Get transfers (empty)
$r = handle_get_transfers($pdo, [], $uid, $role, true);
assert_eq('success', $r['status'], '8.1 Get transfers succeeds');

// Transfer property
$r = handle_transfer_property($pdo, [
    'property_id' => 4,
    'to_owner_id' => 1,
    'transfer_date' => '2026-03-01',
    'notes' => 'Sold to John Doe',
], $uid, $role, true);
assert_eq('success', $r['status'], '8.2 Transfer property succeeds');

// Verify owner changed
$check = $pdo->prepare("SELECT owner_id FROM properties WHERE id = 4");
$check->execute();
assert_eq(1, (int)$check->fetchColumn(), '8.2 Property owner updated');

// Get transfers — should have 1
$r = handle_get_transfers($pdo, [], $uid, $role, true);
assert_true(count($r['data']) >= 1, '8.3 At least 1 transfer record');

// Delete transfer
$transfer_id = $pdo->query("SELECT id FROM property_transfers ORDER BY id DESC LIMIT 1")->fetchColumn();
$r = handle_delete_transfer($pdo, ['id' => (int)$transfer_id], $uid, $role, true);
assert_eq('success', $r['status'], '8.4 Delete transfer succeeds');

// ═══════════════════════════════════════════════════════════════════════════════
echo "\n═══ GROUP 9: Edge Cases ═══\n";
// ═══════════════════════════════════════════════════════════════════════════════

// Expense with zero amount
$r = handle_save_expense($pdo, [
    'expense_date' => '2026-03-01',
    'category' => 'Test',
    'amount' => 0,
], $uid, $role, true);
assert_eq('error', $r['status'], '9.1 Zero amount expense rejected');

// Expense with negative amount
$r = handle_save_expense($pdo, [
    'expense_date' => '2026-03-01',
    'category' => 'Test',
    'amount' => -500,
], $uid, $role, true);
assert_eq('error', $r['status'], '9.2 Negative expense rejected');

// Budget with missing year
$r = handle_save_budget($pdo, [
    'category' => 'Test',
    'amount' => 1000,
], $uid, $role, true);
assert_eq('error', $r['status'], '9.3 Budget without fiscal_year rejected');

// Invoice with no items
$r = handle_save_invoice($pdo, [
    'property_id' => 1,
    'issue_date' => '2026-03-01',
    'due_date' => '2026-03-31',
    'items' => [],
], $uid, $role, true);
assert_eq('error', $r['status'], '9.4 Invoice with no items rejected');

// Invoice for non-existent property
$r = handle_save_invoice($pdo, [
    'property_id' => 99999,
    'issue_date' => '2026-03-01',
    'due_date' => '2026-03-31',
    'items' => [['description' => 'Test', 'quantity' => 1, 'unit_price' => 100]],
], $uid, $role, true);
assert_eq('error', $r['status'], '9.5 Invoice for non-existent property rejected');

// Fine with zero amount
$r = handle_create_fine($pdo, [
    'property_id' => 1,
    'fine_type' => 'Test',
    'amount' => 0,
], $uid, $role, true);
assert_eq('error', $r['status'], '9.6 Zero amount fine rejected');

// Transfer to non-existent owner
$r = handle_transfer_property($pdo, [
    'property_id' => 1,
    'to_owner_id' => 99999,
    'transfer_date' => '2026-03-01',
], $uid, $role, true);
assert_eq('error', $r['status'], '9.7 Transfer to non-existent owner rejected');

echo "\n";
