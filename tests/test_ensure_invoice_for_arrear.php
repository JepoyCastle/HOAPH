<?php
declare(strict_types=1);

/**
 * Wave 5 Phase 1 — dual-write: ensure_invoice_for_arrear
 *
 * Covers: create invoice+item linked by arrear_id, idempotency,
 * and handle_save_arrear insert path dual-write.
 *
 * Run: php tests/test_ensure_invoice_for_arrear.php
 */

require_once __DIR__ . '/test_bootstrap.php';

echo "=== PATCH: invoices / invoice_items schema ===\n";
$inv_cols = [
    'owner_id'         => "INT DEFAULT NULL",
    'period_start'     => "DATE DEFAULT NULL",
    'period_end'       => "DATE DEFAULT NULL",
    'subtotal'         => "DECIMAL(12,2) DEFAULT 0",
    'discount_amount'  => "DECIMAL(12,2) DEFAULT 0",
    'penalty_amount'   => "DECIMAL(12,2) DEFAULT 0",
    'balance_due'      => "DECIMAL(12,2) DEFAULT 0",
    'source'           => "VARCHAR(50) DEFAULT 'manual'",
    'notes'            => "TEXT DEFAULT NULL",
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
    }
}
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
    }
}
$arrear_cols = [
    'type'             => "VARCHAR(30) NOT NULL DEFAULT 'dues'",
    'notes'            => "TEXT NULL",
    'source_arrear_id' => "INT NULL",
    'sync_status'      => "TINYINT(1) NULL DEFAULT NULL",
    'last_synced_at'   => "DATETIME NULL DEFAULT NULL",
];
foreach ($arrear_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM arrears LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE arrears ADD COLUMN {$col} {$def}");
    }
}
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('invoice_counter', '0')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('mod_invoices_due_day', '15')");
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/invoices.php';
require_once __DIR__ . '/../app/php/modules/arrears.php';

$ADMIN = 1;

// Clean slate for this suite's IDs
$pdo->exec("DELETE FROM invoice_items WHERE arrear_id >= 9000");
$pdo->exec("DELETE FROM invoices WHERE id >= 9000");
$pdo->exec("DELETE FROM arrears WHERE id >= 9000 OR (property_id = 2 AND month = 11 AND year = 2026)");

echo "── 1. ensure_invoice_for_arrear creates invoice + item ──────────\n";

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9001, 1, 9, 2026, '1500.00', 'unpaid', 'dues')"
)->execute();

$invId = ensure_invoice_for_arrear($pdo, [
    'id'          => 9001,
    'property_id' => 1,
    'month'       => 9,
    'year'        => 2026,
    'amount'      => '1500.00',
    'type'        => 'dues',
    'status'      => 'unpaid',
], $ADMIN);

assert_true($invId !== null && $invId > 0, 'ensure: returns invoice id');

$inv = $pdo->prepare("SELECT * FROM invoices WHERE id = ?");
$inv->execute([$invId]);
$invRow = $inv->fetch(PDO::FETCH_ASSOC);
assert_true($invRow !== false, 'ensure: invoice row exists');
assert_eq('1500.00', bcadd((string)$invRow['total_amount'], '0', 2), 'ensure: total_amount');
assert_eq('1500.00', bcadd((string)$invRow['balance_due'], '0', 2), 'ensure: balance_due');
assert_eq('sent', $invRow['status'], 'ensure: status=sent');
assert_eq('auto_dues', $invRow['source'], 'ensure: source=auto_dues');
assert_eq('2026-09-01', $invRow['period_start'], 'ensure: period_start');
assert_eq('2026-09-30', $invRow['period_end'], 'ensure: period_end');
assert_eq('2026-09-15', $invRow['due_date'], 'ensure: due_date day=15');

$item = $pdo->prepare("SELECT * FROM invoice_items WHERE arrear_id = 9001");
$item->execute();
$itemRow = $item->fetch(PDO::FETCH_ASSOC);
assert_true($itemRow !== false, 'ensure: invoice_item linked by arrear_id');
assert_eq((int)$invId, (int)$itemRow['invoice_id'], 'ensure: item.invoice_id matches');
assert_eq('dues', $itemRow['item_type'], 'ensure: item_type=dues');
assert_eq('1500.00', bcadd((string)$itemRow['amount'], '0', 2), 'ensure: item amount');

echo "\n── 2. Idempotent — second call returns same invoice ─────────────\n";

$invId2 = ensure_invoice_for_arrear($pdo, [
    'id'          => 9001,
    'property_id' => 1,
    'month'       => 9,
    'year'        => 2026,
    'amount'      => '1500.00',
    'type'        => 'dues',
], $ADMIN);
assert_eq($invId, $invId2, 'ensure: idempotent same invoice id');

$cnt = (int)$pdo->query("SELECT COUNT(*) FROM invoice_items WHERE arrear_id = 9001")->fetchColumn();
assert_eq(1, $cnt, 'ensure: still one invoice_item');

$invCnt = (int)$pdo->query(
    "SELECT COUNT(*) FROM invoices i
     JOIN invoice_items ii ON ii.invoice_id = i.id
     WHERE ii.arrear_id = 9001"
)->fetchColumn();
assert_eq(1, $invCnt, 'ensure: still one invoice for arrear');

echo "\n── 3. Penalty arrear maps item_type=penalty ─────────────────────\n";

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type, notes, source_arrear_id)
     VALUES (9002, 1, 10, 2026, '30.00', 'unpaid', 'penalty', 'Late fee test', 9001)"
)->execute();

$penInv = ensure_invoice_for_arrear($pdo, [
    'id'          => 9002,
    'property_id' => 1,
    'month'       => 10,
    'year'        => 2026,
    'amount'      => '30.00',
    'type'        => 'penalty',
    'notes'       => 'Late fee test',
], $ADMIN);
assert_true($penInv !== null && $penInv > 0, 'penalty: invoice created');
$penItem = $pdo->query("SELECT item_type, description FROM invoice_items WHERE arrear_id = 9002")->fetch(PDO::FETCH_ASSOC);
assert_eq('penalty', $penItem['item_type'] ?? null, 'penalty: item_type');
assert_contains('Late fee', (string)($penItem['description'] ?? ''), 'penalty: description from notes');

echo "\n── 4. handle_save_arrear dual-writes on INSERT ──────────────────\n";

$r = handle_save_arrear($pdo, [
    'property_id' => 2,
    'month'       => 11,
    'year'        => 2026,
    'amount'      => '640.50',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'save_arrear: create ok');

$arr = $pdo->query(
    "SELECT id, amount FROM arrears
     WHERE property_id = 2 AND month = 11 AND year = 2026
     ORDER BY id DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
assert_true($arr !== false, 'save_arrear: arrear row exists');
$savedId = (int)$arr['id'];

$link = $pdo->prepare("SELECT invoice_id, amount FROM invoice_items WHERE arrear_id = ?");
$link->execute([$savedId]);
$linkRow = $link->fetch(PDO::FETCH_ASSOC);
assert_true($linkRow !== false, 'save_arrear: dual-write invoice_item exists');
assert_eq('640.50', bcadd((string)$linkRow['amount'], '0', 2), 'save_arrear: invoice amount matches');

echo "\n── 5. Skip paths return null without throwing ───────────────────\n";

// Zero amount should skip cleanly (no insert needed)
$skip = ensure_invoice_for_arrear($pdo, [
    'id'          => 999001,
    'property_id' => 1,
    'month'       => 12,
    'year'        => 2026,
    'amount'      => '0.00',
    'type'        => 'dues',
], $ADMIN);
assert_eq(null, $skip, 'ensure: zero amount returns null');

// Missing id returns null
$skip2 = ensure_invoice_for_arrear($pdo, [
    'id'          => 0,
    'property_id' => 1,
    'month'       => 12,
    'year'        => 2026,
    'amount'      => '100.00',
], $ADMIN);
assert_eq(null, $skip2, 'ensure: missing id returns null');

print_results();
