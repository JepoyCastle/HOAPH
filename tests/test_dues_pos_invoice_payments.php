<?php
declare(strict_types=1);

/**
 * Wave 5 Phase 2 — dues POS → invoice_payments dual-write
 *
 * Run: php tests/test_dues_pos_invoice_payments.php
 */

require_once __DIR__ . '/test_bootstrap.php';

echo "=== PATCH: invoices / invoice_items / arrears schema ===\n";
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
$pay_cols = [
    'receipt_type'         => "VARCHAR(50) DEFAULT NULL",
    'reference_number'     => "VARCHAR(100) DEFAULT NULL",
    'cashier_id'           => "INT DEFAULT NULL",
    'processed_by_user_id' => "INT DEFAULT NULL",
];
foreach ($pay_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM payments LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN {$col} {$def}");
    }
}
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('invoice_counter', '0')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('mod_invoices_due_day', '15')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('mod_payments_require_reference', '0')");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('mod_payments_allow_backdate', '1')");
// Bootstrap unique is (property_id, month, year) — allow dues+penalty same period for this suite
try {
    $pdo->exec("ALTER TABLE arrears DROP INDEX idx_arr_unique");
    $pdo->exec("ALTER TABLE arrears ADD UNIQUE KEY idx_arr_unique (property_id, month, year, type)");
} catch (\Throwable $e) {
    // already patched or different schema
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/helpers.php';
require_once __DIR__ . '/../app/php/modules/invoices.php';
require_once __DIR__ . '/../app/php/modules/payments.php';
require_once __DIR__ . '/../app/php/modules/settings.php';

// Bootstrap stubs build_arrears_ledger as empty — provide a real balance helper
// so POS remaining_balance logic is actually tested.
if (!function_exists('get_property_billing_balance')) {
    function get_property_billing_balance(PDO $pdo, int $property_id): array {
        $arrears = $pdo->prepare(
            "SELECT id, type, month, year, amount, status, notes FROM arrears
             WHERE property_id = ? AND status NOT IN ('void','voided','cancelled','canceled','waived','writeoff')"
        );
        $arrears->execute([$property_id]);
        $arr = $arrears->fetchAll(PDO::FETCH_ASSOC);
        $pays = $pdo->prepare(
            "SELECT amount, payment_type, payment_date FROM payments
             WHERE property_id = ? AND payment_type IN ('monthly_dues','monthly dues')"
        );
        $pays->execute([$property_id]);
        $payments = $pays->fetchAll(PDO::FETCH_ASSOC);
        $credit = '0.00';
        foreach ($payments as $p) {
            $credit = bcadd($credit, (string)$p['amount'], 2);
        }
        usort($arr, static function ($a, $b) {
            return [$a['year'], $a['month'], $a['id']] <=> [$b['year'], $b['month'], $b['id']];
        });
        $ledger = [];
        foreach ($arr as $a) {
            $due = bcadd((string)$a['amount'], '0', 2);
            $applied = bccomp($credit, $due, 2) >= 0 ? $due : $credit;
            $credit = bcsub($credit, $applied, 2);
            $remaining = bcsub($due, $applied, 2);
            $status = bccomp($remaining, '0', 2) <= 0 ? 'paid'
                : (bccomp($applied, '0', 2) > 0 ? 'partial' : 'unpaid');
            $ledger[] = [
                'id' => (int)$a['id'],
                'remaining_balance' => $remaining,
                'status' => $status,
                'amount' => $due,
            ];
        }
        return ['ledger' => $ledger, 'total_due' => '0.00', 'advance_credit' => $credit, 'unpaid_months' => 0];
    }
}
if (!function_exists('sync_arrear_statuses')) {
    function sync_arrear_statuses(PDO $pdo, int $property_id): array {
        $bal = get_property_billing_balance($pdo, $property_id);
        $upd = $pdo->prepare("UPDATE arrears SET status = ? WHERE id = ?");
        $n = 0;
        foreach ($bal['ledger'] as $row) {
            $upd->execute([$row['status'], $row['id']]);
            $n++;
        }
        return ['updated' => $n, 'changes' => []];
    }
}

$ADMIN = 1;
$PROP  = 1;

// Isolate suite data — wipe property 1 billing so FIFO only hits our rows
$pdo->exec("DELETE ip FROM invoice_payments ip
            INNER JOIN payments p ON p.id = ip.payment_id
            WHERE p.property_id = {$PROP}");
$pdo->exec("DELETE ii FROM invoice_items ii
            INNER JOIN invoices i ON i.id = ii.invoice_id
            WHERE i.property_id = {$PROP}");
$pdo->exec("DELETE FROM invoices WHERE property_id = {$PROP}");
$pdo->exec("DELETE FROM payments WHERE property_id = {$PROP}");
$pdo->exec("DELETE FROM arrears WHERE property_id = {$PROP}");

function w5_assert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        echo "  ✓ {$label}\n";
        $passed++;
    } else {
        echo "  ✗ {$label}\n";
        $failed++;
    }
}

$passed = 0;
$failed = 0;

echo "── 1. Full pay links invoice_payments ──────────────────────────\n";

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9101, ?, 1, 2027, 1000.00, 'unpaid', 'dues')"
)->execute([$PROP]);
$invId = ensure_invoice_for_arrear($pdo, [
    'id' => 9101, 'property_id' => $PROP, 'amount' => '1000.00',
    'month' => 1, 'year' => 2027, 'type' => 'dues',
], $ADMIN);
w5_assert($invId !== null && $invId > 0, 'pre-create invoice for arrear');

$r = handle_process_payment($pdo, [
    'property_id'     => $PROP,
    'payment_amount'  => 1000,
    'payment_date'    => date('Y-m-d'),
    'payment_method'  => 'Cash',
    'or_number'       => 'OR-W5-FULL',
    'pay_dues'        => true,
], $ADMIN, 'superadmin', true);
w5_assert(($r['status'] ?? '') === 'success', 'POS full pay success');

$payId = (int)$pdo->query("SELECT id FROM payments WHERE or_number = 'OR-W5-FULL'")->fetchColumn();
w5_assert($payId > 0, 'payment row created');

$ip = $pdo->prepare(
    "SELECT ip.amount_applied, i.status, i.amount_paid, i.balance_due
     FROM invoice_payments ip
     JOIN invoices i ON i.id = ip.invoice_id
     WHERE ip.payment_id = ?"
);
$ip->execute([$payId]);
$row = $ip->fetch(PDO::FETCH_ASSOC);
w5_assert($row !== false, 'invoice_payments row exists');
w5_assert(bccomp((string)($row['amount_applied'] ?? '0'), '1000.00', 2) === 0, 'amount_applied=1000');
w5_assert(($row['status'] ?? '') === 'paid', 'invoice status=paid');
w5_assert(bccomp((string)($row['balance_due'] ?? '1'), '0.01', 2) <= 0, 'balance_due ~0');

$amtUnchanged = $pdo->query("SELECT amount FROM arrears WHERE id = 9101")->fetchColumn();
w5_assert(bccomp((string)$amtUnchanged, '1000.00', 2) === 0, 'arrears.amount unchanged');

echo "\n── 2. Partial pay → invoice partial ─────────────────────────────\n";

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9102, ?, 2, 2027, 800.00, 'unpaid', 'dues')"
)->execute([$PROP]);
ensure_invoice_for_arrear($pdo, [
    'id' => 9102, 'property_id' => $PROP, 'amount' => '800.00',
    'month' => 2, 'year' => 2027, 'type' => 'dues',
], $ADMIN);

$r = handle_process_payment($pdo, [
    'property_id'     => $PROP,
    'payment_amount'  => 300,
    'payment_date'    => date('Y-m-d'),
    'payment_method'  => 'Cash',
    'or_number'       => 'OR-W5-PARTIAL',
    'pay_dues'        => true,
], $ADMIN, 'superadmin', true);
w5_assert(($r['status'] ?? '') === 'success', 'POS partial success');

$payPartial = (int)$pdo->query("SELECT id FROM payments WHERE or_number = 'OR-W5-PARTIAL'")->fetchColumn();
$ip->execute([$payPartial]);
$prow = $ip->fetch(PDO::FETCH_ASSOC);
w5_assert($prow !== false, 'partial invoice_payments exists');
w5_assert(bccomp((string)($prow['amount_applied'] ?? '0'), '300.00', 2) === 0, 'partial applied=300');
w5_assert(($prow['status'] ?? '') === 'partial', 'invoice status=partial');
w5_assert(bccomp((string)$pdo->query("SELECT amount FROM arrears WHERE id = 9102")->fetchColumn(), '800.00', 2) === 0, 'partial arrears.amount intact');

echo "\n── 3. Penalty-first allocation order ────────────────────────────\n";

// Clear leftover unpaid dues so FIFO only sees this case
$pdo->exec("UPDATE arrears SET status = 'paid' WHERE property_id = {$PROP} AND status = 'unpaid'");

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9103, ?, 3, 2027, 500.00, 'unpaid', 'dues')"
)->execute([$PROP]);
$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type, source_arrear_id, notes)
     VALUES (9104, ?, 3, 2027, 50.00, 'unpaid', 'penalty', 9103, 'Late fee March')"
)->execute([$PROP]);
ensure_invoice_for_arrear($pdo, [
    'id' => 9103, 'property_id' => $PROP, 'amount' => '500.00',
    'month' => 3, 'year' => 2027, 'type' => 'dues',
], $ADMIN);
ensure_invoice_for_arrear($pdo, [
    'id' => 9104, 'property_id' => $PROP, 'amount' => '50.00',
    'month' => 3, 'year' => 2027, 'type' => 'penalty', 'notes' => 'Late fee March',
], $ADMIN);

$r = handle_process_payment($pdo, [
    'property_id'     => $PROP,
    'payment_amount'  => 550,
    'payment_date'    => date('Y-m-d'),
    'payment_method'  => 'Cash',
    'or_number'       => 'OR-W5-PEN',
    'pay_dues'        => true,
], $ADMIN, 'superadmin', true);
w5_assert(($r['status'] ?? '') === 'success', 'POS penalty+dues success');

$payPen = (int)$pdo->query("SELECT id FROM payments WHERE or_number = 'OR-W5-PEN'")->fetchColumn();
$links = $pdo->prepare(
    "SELECT ii.arrear_id, ii.item_type, ip.amount_applied
     FROM invoice_payments ip
     JOIN invoice_items ii ON ii.invoice_id = ip.invoice_id
     WHERE ip.payment_id = ?
     ORDER BY ii.arrear_id ASC"
);
$links->execute([$payPen]);
$linkRows = $links->fetchAll(PDO::FETCH_ASSOC);
w5_assert(count($linkRows) === 2, 'two invoice links (penalty+dues)');
$byArrear = [];
foreach ($linkRows as $lr) {
    $byArrear[(int)$lr['arrear_id']] = $lr;
}
w5_assert(isset($byArrear[9104]) && bccomp((string)$byArrear[9104]['amount_applied'], '50.00', 2) === 0, 'penalty allocated 50');
w5_assert(isset($byArrear[9103]) && bccomp((string)$byArrear[9103]['amount_applied'], '500.00', 2) === 0, 'dues allocated 500');

echo "\n── 4. Overpay leaves unallocated remainder ──────────────────────\n";

$pdo->exec("UPDATE arrears SET status = 'paid' WHERE property_id = {$PROP} AND status = 'unpaid'");

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9105, ?, 4, 2027, 200.00, 'unpaid', 'dues')"
)->execute([$PROP]);
ensure_invoice_for_arrear($pdo, [
    'id' => 9105, 'property_id' => $PROP, 'amount' => '200.00',
    'month' => 4, 'year' => 2027, 'type' => 'dues',
], $ADMIN);

$r = handle_process_payment($pdo, [
    'property_id'     => $PROP,
    'payment_amount'  => 500,
    'payment_date'    => date('Y-m-d'),
    'payment_method'  => 'Cash',
    'or_number'       => 'OR-W5-OVER',
    'pay_dues'        => true,
], $ADMIN, 'superadmin', true);
w5_assert(($r['status'] ?? '') === 'success', 'POS overpay success');

$payOver = (int)$pdo->query("SELECT id FROM payments WHERE or_number = 'OR-W5-OVER'")->fetchColumn();
$sumApplied = (string)$pdo->query(
    "SELECT COALESCE(SUM(amount_applied),0) FROM invoice_payments WHERE payment_id = {$payOver}"
)->fetchColumn();
$payAmt = (string)$pdo->query("SELECT amount FROM payments WHERE id = {$payOver}")->fetchColumn();
w5_assert(bccomp($sumApplied, '200.00', 2) === 0, 'only 200 applied to invoices');
w5_assert(bccomp(bcsub($payAmt, $sumApplied, 2), '300.00', 2) === 0, '300 remains unallocated (advance)');
$linkCount = (int)$pdo->query("SELECT COUNT(*) FROM invoice_payments WHERE payment_id = {$payOver}")->fetchColumn();
w5_assert($linkCount === 1, 'no phantom invoice for overpay');

echo "\n── 5. Lazy ensure for legacy arrear without invoice ─────────────\n";

$pdo->exec("UPDATE arrears SET status = 'paid' WHERE property_id = {$PROP} AND status = 'unpaid'");

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9106, ?, 5, 2027, 150.00, 'unpaid', 'dues')"
)->execute([$PROP]);
// deliberately no ensure_invoice_for_arrear

$r = handle_process_payment($pdo, [
    'property_id'     => $PROP,
    'payment_amount'  => 150,
    'payment_date'    => date('Y-m-d'),
    'payment_method'  => 'Cash',
    'or_number'       => 'OR-W5-LAZY',
    'pay_dues'        => true,
], $ADMIN, 'superadmin', true);
w5_assert(($r['status'] ?? '') === 'success', 'POS legacy arrear still succeeds');
$payLazy = (int)$pdo->query("SELECT id FROM payments WHERE or_number = 'OR-W5-LAZY'")->fetchColumn();
$lazyInv = (int)$pdo->query(
    "SELECT invoice_id FROM invoice_items WHERE arrear_id = 9106 LIMIT 1"
)->fetchColumn();
w5_assert($lazyInv > 0, 'lazy invoice created');
$lazyLink = (int)$pdo->query(
    "SELECT COUNT(*) FROM invoice_payments WHERE payment_id = {$payLazy} AND invoice_id = {$lazyInv}"
)->fetchColumn();
w5_assert($lazyLink === 1, 'lazy invoice_payments linked');

echo "\n── 6. Idempotent re-allocate ────────────────────────────────────\n";

$before = (string)$pdo->query(
    "SELECT COALESCE(SUM(amount_applied),0) FROM invoice_payments WHERE payment_id = {$payId}"
)->fetchColumn();
allocate_dues_payment_to_invoices($pdo, $payId, [
    ['arrear_id' => 9101, 'amount' => '1000.00'],
], $ADMIN);
$after = (string)$pdo->query(
    "SELECT COALESCE(SUM(amount_applied),0) FROM invoice_payments WHERE payment_id = {$payId}"
)->fetchColumn();
w5_assert(bccomp($before, $after, 2) === 0, 're-allocate does not increase applied');

echo "\n── 7. Balance helper still arrears-based ────────────────────────\n";

if (function_exists('get_property_billing_balance')) {
    $bal = get_property_billing_balance($pdo, $PROP);
    w5_assert(isset($bal['total_due'], $bal['ledger']), 'get_property_billing_balance still works');
} else {
    w5_assert(function_exists('build_arrears_ledger'), 'arrears FIFO ledger helper still available');
}

echo "\n── 8. Second payment covers prior partial remaining ─────────────\n";

$pdo->exec("UPDATE arrears SET status = 'paid' WHERE property_id = {$PROP} AND status IN ('unpaid','partial')");

$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9107, ?, 6, 2027, 900.00, 'unpaid', 'dues')"
)->execute([$PROP]);
ensure_invoice_for_arrear($pdo, [
    'id' => 9107, 'property_id' => $PROP, 'amount' => '900.00',
    'month' => 6, 'year' => 2027, 'type' => 'dues',
], $ADMIN);

$r = handle_process_payment($pdo, [
    'property_id'     => $PROP,
    'payment_amount'  => 400,
    'payment_date'    => date('Y-m-d'),
    'payment_method'  => 'Cash',
    'or_number'       => 'OR-W5-P1',
    'pay_dues'        => true,
], $ADMIN, 'superadmin', true);
w5_assert(($r['status'] ?? '') === 'success', 'first partial payment ok');

// Simulate post-payment sync so status becomes partial
if (function_exists('sync_arrear_statuses')) {
    sync_arrear_statuses($pdo, $PROP);
} else {
    $pdo->exec("UPDATE arrears SET status = 'partial' WHERE id = 9107");
}
$st = (string)$pdo->query("SELECT status FROM arrears WHERE id = 9107")->fetchColumn();
w5_assert(in_array($st, ['partial', 'unpaid'], true), 'arrear open after partial (status=' . $st . ')');

$r = handle_process_payment($pdo, [
    'property_id'     => $PROP,
    'payment_amount'  => 500,
    'payment_date'    => date('Y-m-d'),
    'payment_method'  => 'Cash',
    'or_number'       => 'OR-W5-P2',
    'pay_dues'        => true,
], $ADMIN, 'superadmin', true);
w5_assert(($r['status'] ?? '') === 'success', 'second payment covers remainder');

$pay2 = (int)$pdo->query("SELECT id FROM payments WHERE or_number = 'OR-W5-P2'")->fetchColumn();
$applied2 = (string)$pdo->query(
    "SELECT COALESCE(SUM(amount_applied),0) FROM invoice_payments WHERE payment_id = {$pay2}"
)->fetchColumn();
w5_assert(bccomp($applied2, '500.00', 2) === 0, 'second payment applied remaining 500 (not full 900)');

$invPaid = (string)$pdo->query(
    "SELECT i.status FROM invoices i
     JOIN invoice_items ii ON ii.invoice_id = i.id
     WHERE ii.arrear_id = 9107 LIMIT 1"
)->fetchColumn();
w5_assert($invPaid === 'paid', 'invoice fully paid after two payments');

$sumAll = (string)$pdo->query(
    "SELECT COALESCE(SUM(ip.amount_applied),0)
     FROM invoice_payments ip
     JOIN invoice_items ii ON ii.invoice_id = ip.invoice_id
     WHERE ii.arrear_id = 9107"
)->fetchColumn();
w5_assert(bccomp($sumAll, '900.00', 2) === 0, 'total applied across payments = 900');

echo "\n── 9. Backfill open arrears missing invoices ────────────────────\n";

$pdo->exec("UPDATE arrears SET status = 'paid' WHERE property_id = {$PROP} AND status IN ('unpaid','partial')");
$pdo->prepare(
    "INSERT INTO arrears (id, property_id, month, year, amount, status, type)
     VALUES (9108, ?, 7, 2027, 120.00, 'unpaid', 'dues')"
)->execute([$PROP]);
// no ensure yet
$bf = backfill_invoices_for_open_arrears($pdo, $PROP, $ADMIN);
w5_assert(($bf['created'] ?? 0) >= 1, 'backfill created >=1');
$linked = (int)$pdo->query("SELECT COUNT(*) FROM invoice_items WHERE arrear_id = 9108")->fetchColumn();
w5_assert($linked === 1, '9108 now has invoice_item');
$bf2 = backfill_invoices_for_open_arrears($pdo, $PROP, $ADMIN);
w5_assert(($bf2['created'] ?? 0) === 0, 'second backfill creates nothing');

echo "\n══════════════════════════════════════════════════\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "══════════════════════════════════════════════════\n";
exit($failed > 0 ? 1 : 0);
