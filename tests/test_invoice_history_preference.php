<?php
declare(strict_types=1);

/**
 * Invoice history preference + best-effort historical payment links.
 * Run: php tests/test_invoice_history_preference.php
 */

require_once __DIR__ . '/test_bootstrap.php';

foreach ([
    'owner_id' => 'INT DEFAULT NULL',
    'period_start' => 'DATE DEFAULT NULL',
    'period_end' => 'DATE DEFAULT NULL',
    'subtotal' => 'DECIMAL(12,2) DEFAULT 0',
    'discount_amount' => 'DECIMAL(12,2) DEFAULT 0',
    'penalty_amount' => 'DECIMAL(12,2) DEFAULT 0',
    'balance_due' => 'DECIMAL(12,2) DEFAULT 0',
    'source' => "VARCHAR(50) DEFAULT 'manual'",
    'notes' => 'TEXT DEFAULT NULL',
    'sent_at' => 'DATETIME DEFAULT NULL',
    'paid_at' => 'DATETIME DEFAULT NULL',
    'updated_by' => 'INT DEFAULT NULL',
    'voided_at' => 'DATETIME DEFAULT NULL',
    'voided_by' => 'INT DEFAULT NULL',
    'void_reason' => 'TEXT DEFAULT NULL',
] as $col => $def) {
    if (!$pdo->query("SHOW COLUMNS FROM invoices LIKE '{$col}'")->fetch()) {
        $pdo->exec("ALTER TABLE invoices ADD COLUMN {$col} {$def}");
    }
}
foreach ([
    'product_service_id' => 'INT DEFAULT NULL',
    'arrear_id' => 'INT DEFAULT NULL',
    'item_type' => "VARCHAR(50) DEFAULT 'other'",
    'sort_order' => 'INT DEFAULT 0',
] as $col => $def) {
    if (!$pdo->query("SHOW COLUMNS FROM invoice_items LIKE '{$col}'")->fetch()) {
        $pdo->exec("ALTER TABLE invoice_items ADD COLUMN {$col} {$def}");
    }
}
foreach ([
    'type' => "VARCHAR(30) NOT NULL DEFAULT 'dues'",
    'notes' => 'TEXT NULL',
] as $col => $def) {
    if (!$pdo->query("SHOW COLUMNS FROM arrears LIKE '{$col}'")->fetch()) {
        $pdo->exec("ALTER TABLE arrears ADD COLUMN {$col} {$def}");
    }
}
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('invoice_counter', '100')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('mod_invoices_due_day', '15')");

require_once dirname(__DIR__) . '/app/php/modules/invoices.php';

$pass = 0;
$fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        echo "  ✓ {$label}\n";
        $pass++;
    } else {
        echo "  ✗ {$label}\n";
        $fail++;
    }
}

$ADMIN = 1;
$PROP = 1;

echo "── 1. Default mode is from_now_on ─────────────────────────\n";
$pdo->exec("DELETE FROM settings WHERE setting_key IN ('invoice_history_mode','invoice_history_backfill_at')");
check('default mode', get_invoice_history_mode($pdo) === 'from_now_on');

echo "── 2. Save leave_as_is ─────────────────────────────────────\n";
$r = handle_save_invoice_history_preference($pdo, ['mode' => 'leave_as_is'], $ADMIN, 'admin', true);
check('save leave_as_is ok', ($r['status'] ?? '') === 'success');
check('mode persisted', get_invoice_history_mode($pdo) === 'leave_as_is');

echo "── 3. Historical backfill dry-run + apply ─────────────────\n";
// Paid arrear without invoice + a monthly_dues payment covering it
$pdo->exec("DELETE FROM invoice_payments");
$pdo->exec("DELETE FROM invoice_items");
$pdo->exec("DELETE FROM invoices");
$pdo->prepare("DELETE FROM payments WHERE property_id = ?")->execute([$PROP]);
$pdo->prepare("DELETE FROM arrears WHERE property_id = ?")->execute([$PROP]);

$pdo->prepare(
    "INSERT INTO arrears (property_id, amount, month, year, type, status)
     VALUES (?, 500.00, 1, 2025, 'dues', 'paid')"
)->execute([$PROP]);
$arrearId = (int)$pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO payments (property_id, payment_type, amount, or_number, payment_date, cashier_id, processed_by_user_id)
     VALUES (?, 'monthly_dues', 500.00, 'OR-HIST-1', '2025-01-20', ?, ?)"
)->execute([$PROP, $ADMIN, $ADMIN]);
$paymentId = (int)$pdo->lastInsertId();

$preview = handle_save_invoice_history_preference($pdo, [
    'mode' => 'backfill',
    'dry_run' => true,
    'apply_backfill' => true,
], $ADMIN, 'admin', true);
$bf = $preview['data']['backfill'] ?? [];
check('preview success', ($preview['status'] ?? '') === 'success');
check('preview dry_run', !empty($bf['dry_run']));
check('preview expects docs', (int)($bf['docs_created'] ?? 0) >= 1);
check('preview expects links', (int)($bf['links_created'] ?? 0) >= 1);

$apply = handle_save_invoice_history_preference($pdo, [
    'mode' => 'backfill',
    'dry_run' => false,
    'apply_backfill' => true,
], $ADMIN, 'admin', true);
$bf2 = $apply['data']['backfill'] ?? [];
check('apply success', ($apply['status'] ?? '') === 'success');
check('mode backfill', get_invoice_history_mode($pdo) === 'backfill');
check('apply created link', (int)($bf2['links_created'] ?? 0) >= 1);

$link = $pdo->prepare(
    "SELECT amount_applied FROM invoice_payments ip
     JOIN invoice_items ii ON ii.invoice_id = ip.invoice_id
     WHERE ii.arrear_id = ? AND ip.payment_id = ?"
);
$link->execute([$arrearId, $paymentId]);
$applied = $link->fetchColumn();
check('invoice_payments linked 500', bccomp((string)$applied, '500.00', 2) === 0);

$again = backfill_historical_dues_payment_links($pdo, $ADMIN, false, $PROP);
check('second apply idempotent links', (int)$again['links_created'] === 0);

$get = handle_get_invoice_history_preference($pdo, [], $ADMIN, 'admin', true);
check('get preference', ($get['data']['mode'] ?? '') === 'backfill');
check('backfill_at set', !empty($get['data']['backfill_at']));

echo "\n══════════════════════════════════════════════════\n";
echo "Results: {$pass} passed, {$fail} failed\n";
echo "══════════════════════════════════════════════════\n";
exit($fail > 0 ? 1 : 0);
