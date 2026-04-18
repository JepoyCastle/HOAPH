<?php
/**
 * Unit tests for app/php/modules/invoices.php
 *
 * Covers: get_invoices, get_invoice_detail, get_invoice_summary,
 *         save_invoice, delete_invoice, update_invoice_status,
 *         apply_payment_to_invoice, remove_payment_from_invoice
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: invoices ────────────────────────────────────────────────
echo "=== PATCH: invoices schema ===\n";
$inv_cols = [
    'owner_id'         => "INT DEFAULT NULL",
    'period_start'     => "DATE DEFAULT NULL",
    'period_end'       => "DATE DEFAULT NULL",
    'subtotal'         => "DECIMAL(12,2) DEFAULT 0",
    'discount_amount'  => "DECIMAL(12,2) DEFAULT 0",
    'penalty_amount'   => "DECIMAL(12,2) DEFAULT 0",
    'balance_due'      => "DECIMAL(12,2) DEFAULT 0",
    'source'           => "VARCHAR(50) DEFAULT 'manual'",
    'updated_by'       => "INT DEFAULT NULL",
    'sent_at'          => "DATETIME DEFAULT NULL",
    'voided_at'        => "DATETIME DEFAULT NULL",
    'voided_by'        => "INT DEFAULT NULL",
    'void_reason'      => "TEXT DEFAULT NULL",
    'paid_at'          => "DATETIME DEFAULT NULL",
];
foreach ($inv_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM invoices LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE invoices ADD COLUMN {$col} {$def}");
        echo "  Added invoices.{$col}\n";
    }
}

// ── Schema patches: invoice_items ───────────────────────────────────────────
echo "=== PATCH: invoice_items schema ===\n";
$ii_cols = [
    'product_service_id' => "INT DEFAULT NULL",
    'arrear_id'          => "INT DEFAULT NULL",
    'item_type'          => "VARCHAR(50) DEFAULT 'other'",
    'sort_order'         => "INT DEFAULT 0",
];
foreach ($ii_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM invoice_items LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE invoice_items ADD COLUMN {$col} {$def}");
        echo "  Added invoice_items.{$col}\n";
    }
}

// ── Schema patches: invoice_payments ────────────────────────────────────────
echo "=== PATCH: invoice_payments schema ===\n";
$ip_cols = [
    'amount_applied' => "DECIMAL(12,2) DEFAULT 0",
    'applied_by'     => "INT DEFAULT NULL",
    'applied_at'     => "DATETIME DEFAULT CURRENT_TIMESTAMP",
];
foreach ($ip_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM invoice_payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE invoice_payments ADD COLUMN {$col} {$def}");
        echo "  Added invoice_payments.{$col}\n";
    }
}

// ── Seed invoice_counter setting ────────────────────────────────────────────
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('invoice_counter', '0')");

// ── Schema patches: products_services ───────────────────────────────────────
echo "=== PATCH: products_services schema ===\n";
$ps_cols = [
    'code' => "VARCHAR(50) DEFAULT NULL",
];
foreach ($ps_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM products_services LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE products_services ADD COLUMN {$col} {$def}");
        echo "  Added products_services.{$col}\n";
    }
}

require_once __DIR__ . '/../app/php/modules/invoices.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get invoices (empty) ─────────────────────────────────────────────────
$r = handle_get_invoices($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_invoices: status');
assert_eq(0, count($r['data']), 'get_invoices: empty');

// ── 2. Save invoice (create) ───────────────────────────────────────────────
$r = handle_save_invoice($pdo, [
    'property_id' => 1,
    'issue_date' => '2025-06-01',
    'due_date' => '2025-06-30',
    'items' => [
        ['description' => 'Monthly Dues', 'quantity' => 1, 'unit_price' => 2500.00, 'item_type' => 'dues'],
        ['description' => 'Penalty', 'quantity' => 1, 'unit_price' => 250.00, 'item_type' => 'penalty'],
    ],
    'notes' => 'June billing',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_invoice: create');
assert_true(isset($r['id']), 'save_invoice: has id');
assert_true(str_starts_with($r['invoice_number'], 'INV-'), 'save_invoice: number format');
$inv_id = $r['id'];

// ── 3. Get invoices (1 result) ──────────────────────────────────────────────
$r = handle_get_invoices($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get_invoices: 1 invoice');

// ── 4. Get invoice detail ───────────────────────────────────────────────────
$r = handle_get_invoice_detail($pdo, ['id' => $inv_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_detail: status');
assert_eq(2750.00, (float)$r['data']['total_amount'], 'get_detail: total_amount');
assert_eq(2, count($r['data']['items']), 'get_detail: 2 line items');
assert_eq(0, count($r['data']['payments']), 'get_detail: 0 payments');

// ── 5. Get invoice detail — not found ───────────────────────────────────────
$r = handle_get_invoice_detail($pdo, ['id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_detail: not found');

// ── 6. Get invoice detail — missing id ──────────────────────────────────────
$r = handle_get_invoice_detail($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_detail: missing id');

// ── 7. Save invoice (update) ───────────────────────────────────────────────
$r = handle_save_invoice($pdo, [
    'id' => $inv_id,
    'property_id' => 1,
    'issue_date' => '2025-06-01',
    'due_date' => '2025-07-15',
    'items' => [
        ['description' => 'Monthly Dues', 'quantity' => 1, 'unit_price' => 2500.00],
    ],
    'discount_amount' => 100.00,
    'notes' => 'Updated',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_invoice: update');

// Verify update
$r = handle_get_invoice_detail($pdo, ['id' => $inv_id], 1, 'superadmin', true);
assert_eq(2400.00, (float)$r['data']['total_amount'], 'save_invoice: updated total (2500-100)');
assert_eq(1, count($r['data']['items']), 'save_invoice: items replaced');

// ── 8. Save invoice — missing property ──────────────────────────────────────
$r = handle_save_invoice($pdo, [
    'issue_date' => '2025-06-01',
    'due_date' => '2025-06-30',
    'items' => [['description' => 'X', 'quantity' => 1, 'unit_price' => 100]],
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_invoice: missing property');

// ── 9. Save invoice — missing due_date ──────────────────────────────────────
$r = handle_save_invoice($pdo, [
    'property_id' => 1,
    'issue_date' => '2025-06-01',
    'due_date' => '',
    'items' => [['description' => 'X', 'quantity' => 1, 'unit_price' => 100]],
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_invoice: missing due_date');

// ── 10. Save invoice — no items ─────────────────────────────────────────────
$r = handle_save_invoice($pdo, [
    'property_id' => 1,
    'issue_date' => '2025-06-01',
    'due_date' => '2025-06-30',
    'items' => [],
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_invoice: no items');

// ── 11. Get invoice summary ────────────────────────────────────────────────
$r = handle_get_invoice_summary($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_summary: status');
assert_true(isset($r['data']['total']), 'get_summary: has total');
assert_true($r['data']['total'] >= 1, 'get_summary: total >= 1');

// ── 12. Update invoice status (draft → sent) ───────────────────────────────
$r = handle_update_invoice_status($pdo, [
    'id' => $inv_id,
    'status' => 'sent',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update_status: draft→sent');

// ── 13. Update invoice status — invalid transition ──────────────────────────
$r = handle_update_invoice_status($pdo, [
    'id' => $inv_id,
    'status' => 'draft',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update_status: sent→draft invalid');

// ── 14. Update invoice status — invalid status name ─────────────────────────
$r = handle_update_invoice_status($pdo, [
    'id' => $inv_id,
    'status' => 'bogus',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'update_status: invalid status');

// ── 15. Apply payment to invoice ────────────────────────────────────────────
$pdo->exec("INSERT INTO payments (property_id, payment_date, payment_type, amount)
            VALUES (1, '2025-06-15', 'dues', 1000.00)");
$pay_id = (int)$pdo->lastInsertId();

$r = handle_apply_payment_to_invoice($pdo, [
    'invoice_id' => $inv_id,
    'payment_id' => $pay_id,
    'amount_applied' => 1000.00,
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'apply_payment: success');
assert_eq('partial', $r['new_status'], 'apply_payment: partial status');
assert_eq(1000.00, (float)$r['amount_paid'], 'apply_payment: amount_paid');

// ── 16. Apply payment — duplicate rejected ──────────────────────────────────
$r = handle_apply_payment_to_invoice($pdo, [
    'invoice_id' => $inv_id,
    'payment_id' => $pay_id,
    'amount_applied' => 500.00,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'apply_payment: duplicate rejected');

// ── 17. Apply payment — fully pay ───────────────────────────────────────────
$pdo->exec("INSERT INTO payments (property_id, payment_date, payment_type, amount)
            VALUES (1, '2025-06-20', 'dues', 1400.00)");
$pay_id2 = (int)$pdo->lastInsertId();

$r = handle_apply_payment_to_invoice($pdo, [
    'invoice_id' => $inv_id,
    'payment_id' => $pay_id2,
    'amount_applied' => 1400.00,
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'apply_payment: full pay');
assert_eq('paid', $r['new_status'], 'apply_payment: paid status');

// ── 18. Apply payment — to paid invoice rejected ────────────────────────────
$pdo->exec("INSERT INTO payments (property_id, payment_date, payment_type, amount)
            VALUES (1, '2025-06-25', 'dues', 100.00)");
$pay_id3 = (int)$pdo->lastInsertId();

$r = handle_apply_payment_to_invoice($pdo, [
    'invoice_id' => $inv_id,
    'payment_id' => $pay_id3,
    'amount_applied' => 100.00,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'apply_payment: paid invoice rejected');

// ── 19. Apply payment — zero amount ────────────────────────────────────────
$r = handle_apply_payment_to_invoice($pdo, [
    'invoice_id' => $inv_id,
    'payment_id' => $pay_id3,
    'amount_applied' => 0,
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'apply_payment: zero amount rejected');

// ── 20. Remove payment from invoice ─────────────────────────────────────────
$link = $pdo->prepare("SELECT id FROM invoice_payments WHERE invoice_id = ? AND payment_id = ?");
$link->execute([$inv_id, $pay_id2]);
$ip_id = (int)$link->fetchColumn();

$r = handle_remove_payment_from_invoice($pdo, ['invoice_payment_id' => $ip_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'remove_payment: success');

// Verify status went back to partial or sent
$st = $pdo->prepare("SELECT status FROM invoices WHERE id = ?");
$st->execute([$inv_id]);
// After removing $pay_id2, only $pay_id (1000) remains on a 2400 total → partial or sent
$current_status = $st->fetchColumn();
assert_true(in_array($current_status, ['partial', 'sent'], true), 'remove_payment: status partial or sent');

// ── 21. Remove payment — not found ──────────────────────────────────────────
$r = handle_remove_payment_from_invoice($pdo, ['invoice_payment_id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'remove_payment: not found');

// ── 22. Remove payment — missing id ─────────────────────────────────────────
$r = handle_remove_payment_from_invoice($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'remove_payment: missing id');

// ── 23. Delete invoice — only draft allowed ─────────────────────────────────
$r = handle_delete_invoice($pdo, ['id' => $inv_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_invoice: non-draft rejected');

// ── 24. Delete draft invoice ────────────────────────────────────────────────
$r2 = handle_save_invoice($pdo, [
    'property_id' => 2,
    'issue_date' => '2025-07-01',
    'due_date' => '2025-07-31',
    'items' => [['description' => 'Test item', 'quantity' => 1, 'unit_price' => 500.00]],
], 1, 'superadmin', true);
$draft_id = $r2['id'];

$r = handle_delete_invoice($pdo, ['id' => $draft_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_invoice: draft deleted');

// Verify it's gone
$chk = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE id = ?");
$chk->execute([$draft_id]);
assert_eq(0, (int)$chk->fetchColumn(), 'delete_invoice: confirmed deleted');

// ── 25. Delete invoice — not found ──────────────────────────────────────────
$r = handle_delete_invoice($pdo, ['id' => 9999], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_invoice: not found');

// ── 26. Get invoices with filters ───────────────────────────────────────────
$_GET = ['status' => 'draft'];
$r = handle_get_invoices($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_invoices: filtered');
assert_eq(0, count($r['data']), 'get_invoices: 0 drafts');
reset_get();

// ── 27. Void an invoice ─────────────────────────────────────────────────────
$pdo->prepare("UPDATE invoices SET status = 'sent' WHERE id = ?")->execute([$inv_id]);

$r = handle_update_invoice_status($pdo, [
    'id' => $inv_id,
    'status' => 'void',
    'reason' => 'Billing error',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'update_status: void');

print_results();
