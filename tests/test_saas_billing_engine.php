<?php
declare(strict_types=1);

/**
 * tests/test_saas_billing_engine.php  (HOAPH-PRICING 1/3)
 *
 * The billing engine at PHP 5.00 per property per month, run against real scratch MySQL databases:
 * one standing in for hoaph_saas_db and a few standing in for HOA databases, so the live counter
 * (own registry + linked HOAs), the checkout guards, the invoice it writes, and the webhook that
 * activates the subscription are all exercised for real. Only the PayMongo HTTP call is faked.
 *
 * Replaces tests/test_saas_pricing_revamp.php (flat base + tail tiers, discounts, SWITCH2HOAPH).
 *
 * Run:  cd c:\xampp\htdocs\hoaph && php tests\test_saas_billing_engine.php
 * Needs /etc/hoaph-saas/config.php (db_host, db_user, db_pass); NEVER run against production.
 */

error_reporting(E_ALL);
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (!(error_reporting() & $errno)) {
        return true;   // an @-suppressed warning
    }
    foreach (['http_response_code()', 'headers already sent', 'session_regenerate_id()', 'Cannot regenerate', 'setcookie()'] as $quiet) {
        if (str_contains($errstr, $quiet)) {
            return true;
        }
    }
    throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
putenv('HOAPH_PAYMONGO_STUB=1');
putenv('HOAPH_MAIL_TRANSPORT=log');

// Load every module in the order php/api.php does, so a function-name clash between modules fails here
// (as it once did in production, as a fatal in saas_wizard.php) instead of in front of a customer.
require_once __DIR__ . '/../php/db.php';
foreach (['saas_auth', 'saas_dashboard', 'saas_billing', 'saas_account', 'saas_wizard'] as $module) {
    require_once __DIR__ . '/../php/modules/' . $module . '.php';
}

// ── Harness ──────────────────────────────────────────────────────────────────
$tests_run = $tests_passed = $tests_failed = 0;
$failures = [];
function assert_eq(mixed $expected, mixed $actual, string $label): void {
    global $tests_run, $tests_passed, $tests_failed, $failures;
    $tests_run++;
    if ($expected === $actual) {
        $tests_passed++;
        echo "  ✓ $label\n";
        return;
    }
    $tests_failed++;
    $msg = "$label — expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    $failures[] = $msg;
    echo "  ✗ $msg\n";
}
function assert_true(bool $cond, string $label): void { assert_eq(true, $cond, $label); }
function assert_contains(string $needle, string $haystack, string $label): void {
    assert_true(str_contains($haystack, $needle), $label . " (looking for '$needle')");
}
function section(string $name): void { echo "\n── $name ──────────────────────────────\n"; }

// ── Scratch databases ────────────────────────────────────────────────────────
$cfg_path = '/etc/hoaph-saas/config.php';
if (!is_readable($cfg_path)) {
    echo "No $cfg_path: cannot run the database-backed billing tests here.\n";
    exit(2);
}
$cfg  = require $cfg_path;
$host = $cfg['db_host'] ?? 'localhost';
$root = new PDO("mysql:host=$host;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$platform_db = 'hoaph_billing_test_db';
$hoa_dbs     = ['a' => 'hoaph_billtest_a', 'b' => 'hoaph_billtest_b', 'c' => 'hoaph_billtest_c', 'd' => 'hoaph_billtest_d', 'e' => 'hoaph_billtest_e'];
foreach ([$platform_db, ...array_values($hoa_dbs)] as $db) {
    $root->exec("DROP DATABASE IF EXISTS `$db`");
    $root->exec("CREATE DATABASE `$db` DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
foreach ($hoa_dbs as $db) {
    $root->exec("CREATE TABLE `$db`.properties (id INT AUTO_INCREMENT PRIMARY KEY, status VARCHAR(30) NULL) ENGINE=InnoDB");
}
$pdo = new PDO("mysql:host=$host;dbname=$platform_db;charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '+00:00'");
date_default_timezone_set('Asia/Manila');

$pdo->exec("CREATE TABLE saas_tenants (
    id INT AUTO_INCREMENT PRIMARY KEY, hoa_name VARCHAR(200) NOT NULL, slug VARCHAR(100) NOT NULL,
    plan ENUM('trial','standard','professional','enterprise','community') NOT NULL DEFAULT 'trial',
    status ENUM('pending_verification','pending_provisioning','active','suspended','cancelled') NOT NULL DEFAULT 'active',
    db_name VARCHAR(100) NULL, trial_ends_at DATETIME NULL, parent_tenant_id INT NULL, is_child_hoa TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE saas_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL,
    plan ENUM('trial','standard','professional','enterprise','community') NOT NULL DEFAULT 'community',
    billing_cycle ENUM('monthly','quarterly','annual') NOT NULL DEFAULT 'monthly', property_count INT NOT NULL DEFAULT 0,
    status ENUM('trialing','active','past_due','cancelled','expired') NOT NULL DEFAULT 'trialing',
    amount DECIMAL(12,2) NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'PHP', trial_ends_at DATETIME NULL,
    current_period_start DATETIME NOT NULL, current_period_end DATETIME NOT NULL, cancelled_at DATETIME NULL,
    cancel_reason VARCHAR(500) NULL, gateway_subscription_id VARCHAR(255) NULL, payment_method_id INT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    max_linked_hoas TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE saas_invoices (
    id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL, subscription_id INT UNSIGNED NULL,
    invoice_number VARCHAR(50) NOT NULL, amount DECIMAL(12,2) NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'PHP',
    status ENUM('draft','pending','paid','overdue','cancelled','refunded','void') NOT NULL DEFAULT 'draft',
    description VARCHAR(500) NULL, billing_period_start DATE NOT NULL, billing_period_end DATE NOT NULL, due_date DATE NOT NULL,
    paid_at DATETIME NULL, gateway_invoice_id VARCHAR(255) NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, property_count INT NULL,
    UNIQUE KEY uk_invoice_number (invoice_number)
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE saas_payments (
    id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL, invoice_id INT NULL, amount DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'PHP',
    payment_method ENUM('card','gcash','maya','grab_pay','bank_transfer','over_the_counter','manual','qrph','migration_credit') NOT NULL,
    status ENUM('pending','processing','paid','failed','refunded') NOT NULL DEFAULT 'pending',
    gateway_payment_id VARCHAR(255) NULL, gateway_source_id VARCHAR(255) NULL, receipt_url VARCHAR(1000) NULL,
    failure_reason VARCHAR(500) NULL, paid_at DATETIME NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE saas_payment_methods (
    id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL, type VARCHAR(20) NULL, label VARCHAR(100) NULL,
    last4 VARCHAR(4) NULL, brand VARCHAR(30) NULL, is_default TINYINT(1) DEFAULT 0, is_locked TINYINT(1) DEFAULT 0
) ENGINE=InnoDB");

function new_tenant(PDO $pdo, string $slug, ?string $db, string $status = 'active', ?int $parent = null, string $trial_end = '2030-01-10 00:00:00'): int {
    $pdo->prepare('INSERT INTO saas_tenants (hoa_name, slug, plan, status, db_name, trial_ends_at, parent_tenant_id, is_child_hoa) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(['HOA ' . $slug, $slug, 'trial', $status, $db, $trial_end, $parent, $parent === null ? 0 : 1]);
    return (int) $pdo->lastInsertId();
}
function props(PDO $pdo, string $db, array $statuses): void {
    foreach ($statuses as $s) {
        $pdo->prepare("INSERT INTO `$db`.properties (status) VALUES (?)")->execute([$s]);
    }
}
function clear_billing(PDO $pdo): void {
    foreach (['saas_payments', 'saas_invoices', 'saas_subscriptions', 'saas_payment_methods'] as $t) {
        $pdo->exec("DELETE FROM $t");
    }
}
function rows(PDO $pdo, string $table, string $where = '1=1'): int {
    return (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn();
}

// The only thing faked: PayMongo's HTTP API
$gateway_calls = [];
$gateway_reply = ['http' => 200, 'body' => ['data' => ['id' => 'cs_test_1', 'attributes' => ['checkout_url' => 'https://pay.test/cs_test_1']]], 'raw' => '{}', 'error' => ''];
$GLOBALS['hoaph_paymongo_stub'] = function (array $payload) use (&$gateway_calls, &$gateway_reply): array {
    $gateway_calls[] = $payload;
    return $gateway_reply;
};

// ═════════════════════════════════════════════════════════════════════════════
section('1. The price: PHP 5.00 per property, flat');
assert_eq('5.00', SAAS_PRICE_PER_PROPERTY, '1.1 the rate is 5.00');
foreach ([[0, '0.00'], [1, '5.00'], [2, '10.00'], [100, '500.00'], [200, '1000.00'], [500, '2500.00'], [501, '2505.00'], [1000, '5000.00'], [1001, '5005.00'], [999999, '4999995.00'], [-3, '0.00']] as [$n, $want]) {
    assert_eq($want, compute_monthly_base_amount($n), "1.2 $n properties -> $want");
}
assert_eq('1000.00', calculate_billing_amount('community', 200, 'monthly'), '1.3 a 200-lot HOA pays 1,000.00');
assert_eq('1000.00', calculate_billing_amount('community', 200, 'annual'), '1.3 the billing cycle makes no difference (monthly only, no discounts)');
assert_eq('5.00', get_price_per_property('community', 1), '1.4 per-property price is flat (1)');
assert_eq('5.00', get_price_per_property('community', 5000), '1.4 per-property price is flat (5000)');
$bd = get_pricing_breakdown(200);
assert_eq('1000.00', $bd['monthly_total'], '1.5 breakdown total');
assert_eq('5.00', $bd['effective_per_property'], '1.5 breakdown rate');
assert_eq(1, count($bd['rows']), '1.5 breakdown has one row, no tiers');
assert_eq(200, $bd['rows'][0]['count'], '1.5 ...for 200 properties');
assert_eq('0.00', get_pricing_breakdown(0)['monthly_total'], '1.5 an empty registry is 0.00, not a minimum fee');
assert_eq('community', normalize_plan_key('enterprise'), '1.6 legacy plan keys still resolve to community');

section('2. Removed on purpose: flat base, tail tiers, discounts, SWITCH2HOAPH, card validation');
foreach (['SAAS_FLAT_BASE_FEE', 'SAAS_FLAT_BASE_PROPERTIES', 'SAAS_TAIL_TIERS', 'SAAS_BILLING_DISCOUNTS', 'SAAS_MIGRATION_CODE', 'SAAS_MIGRATION_CREDIT_MONTHS', 'SAAS_MIGRATION_CREDIT_MIN_PROPERTIES'] as $const) {
    assert_true(!defined($const), "2.1 $const no longer exists");
}
foreach (['handle_saas_apply_migration_credit', 'handle_saas_change_billing_cycle', 'handle_saas_validate_card', 'process_card_validation', 'get_plan_tiers'] as $fn) {
    assert_true(!function_exists($fn), "2.2 $fn no longer exists");
}
$api = (string) file_get_contents(__DIR__ . '/../php/api.php');
foreach (['validate_card', 'apply_migration_credit', 'change_billing_cycle'] as $route) {
    assert_true(!str_contains($api, $route), "2.3 api.php has no '$route' route");
}
assert_eq([['plan' => 'community', 'billing_cycle' => 'monthly', 'price_per_property' => '5.00', 'currency' => 'PHP', 'label' => 'Community — Monthly']], get_billing_options(), '2.4 the only billing option is monthly at 5.00');

// ═════════════════════════════════════════════════════════════════════════════
section('3. The live property count');
$t_a = new_tenant($pdo, 'alpha-hoa', $hoa_dbs['a']);
props($pdo, $hoa_dbs['a'], ['Occupied', 'Vacant', null, 'deleted', 'deleted']);
assert_eq(3, get_actual_property_count($pdo, $t_a), '3.1 counts every row but soft-deleted ones, including a NULL status');
$t_empty = new_tenant($pdo, 'empty-hoa', $hoa_dbs['b']);
assert_eq(0, get_actual_property_count($pdo, $t_empty), '3.2 an empty registry is 0, not 1');
$child = new_tenant($pdo, 'alpha-child', $hoa_dbs['c'], 'active', $t_a);
props($pdo, $hoa_dbs['c'], ['Occupied', 'Occupied', 'Vacant', 'Vacant']);
assert_eq(7, get_actual_property_count($pdo, $t_a), '3.3 a linked child HOA is added (3 + 4)');
assert_eq(4, get_actual_property_count($pdo, $child), '3.3 ...and a child alone counts only itself');
$pdo->prepare("UPDATE saas_tenants SET status = 'suspended' WHERE id = ?")->execute([$child]);
assert_eq(3, get_actual_property_count($pdo, $t_a), '3.4 a suspended child is not billed');
$pdo->prepare("UPDATE saas_tenants SET status = 'cancelled' WHERE id = ?")->execute([$child]);
assert_eq(3, get_actual_property_count($pdo, $t_a), '3.4 a cancelled child is not billed');
$pdo->prepare("UPDATE saas_tenants SET status = 'active' WHERE id = ?")->execute([$child]);

$pending_child = new_tenant($pdo, 'alpha-pending', null, 'pending_provisioning', $t_a);
assert_eq(7, get_actual_property_count($pdo, $t_a), '3.5 a child still being set up (no database yet) adds nothing');
$pdo->prepare("UPDATE saas_tenants SET status = 'active' WHERE id = ?")->execute([$pending_child]);
assert_eq(null, get_actual_property_count($pdo, $t_a), '3.5 an ACTIVE child with no database is a fault: no count rather than a wrong one');
$pdo->prepare('DELETE FROM saas_tenants WHERE id = ?')->execute([$pending_child]);

$ghost = new_tenant($pdo, 'ghost-hoa', 'hoaph_billtest_missing');
assert_eq(null, get_actual_property_count($pdo, $ghost), '3.6 an unreadable database gives null, never 0 or 1');
$bad = new_tenant($pdo, 'bad-name', 'bad name; DROP DATABASE x');
assert_eq(null, get_actual_property_count($pdo, $bad), '3.6 an unsafe database name is refused (and never interpolated)');
assert_eq(null, get_actual_property_count($pdo, 999999), '3.6 an unknown tenant gives null');
$nodb = new_tenant($pdo, 'nodb-hoa', null, 'active');
assert_eq(null, get_actual_property_count($pdo, $nodb), '3.6 an active HOA with no database gives null');

$long = new_tenant($pdo, 'a-very-long-slug-that-differs-from-the-database-name', $hoa_dbs['d']);
props($pdo, $hoa_dbs['d'], ['Occupied', 'Vacant']);
assert_eq(2, get_actual_property_count($pdo, $long), '3.7 the count follows saas_tenants.db_name, not a name guessed from the slug');

// ═════════════════════════════════════════════════════════════════════════════
section('4. Checkout guards: refused requests create nothing');
clear_billing($pdo);
$gateway_calls = [];
$r = handle_saas_create_checkout($pdo, $t_empty, []);
assert_eq('error', $r['status'], '4.1 no properties: refused');
assert_eq('no_properties', $r['code'] ?? '', '4.1 ...with the "add your properties first" code');
assert_contains('Add your properties first', $r['message'], '4.1 ...and a message a customer can act on');
assert_eq(409, http_response_code(), '4.1 HTTP 409');
$r = handle_saas_create_checkout($pdo, $ghost, []);
assert_eq('count_unavailable', $r['code'] ?? '', '4.2 an unreadable count: refused');
assert_eq(503, http_response_code(), '4.2 HTTP 503');
$block = saas_checkout_block(1, '10.00');
assert_eq('below_minimum', $block['code'] ?? '', '4.3 below the gateway minimum: refused');
assert_eq(422, $block['http'] ?? 0, '4.3 HTTP 422');
assert_contains('contact us', $block['message'] ?? '', '4.3 ...with a contact-us message');
assert_eq(null, saas_checkout_block(2, '10.00'), '4.3 exactly at the minimum is accepted');
assert_eq(null, saas_checkout_block(1), '4.3 one property (5.00) clears the real PayMongo minimum (1.00)');
assert_eq(0, rows($pdo, 'saas_subscriptions'), '4.4 no subscription row was created');
assert_eq(0, rows($pdo, 'saas_invoices'), '4.4 no invoice was created');
assert_eq(0, count($gateway_calls), '4.4 the gateway was never called');

// ═════════════════════════════════════════════════════════════════════════════
section('5. Checkout: the bill comes from the live count');
clear_billing($pdo);
$gateway_calls = [];
$r = handle_saas_create_checkout($pdo, $t_a, ['plan' => 'enterprise', 'billing_cycle' => 'annual', 'amount' => '1.00', 'property_count' => 1]);
assert_eq('success', $r['status'], '5.1 checkout succeeds');
assert_eq('https://pay.test/cs_test_1', $r['data']['checkout_url'] ?? '', '5.1 returns the gateway URL');
$inv = $pdo->query('SELECT * FROM saas_invoices ORDER BY id DESC LIMIT 1')->fetch();
assert_eq('35.00', $inv['amount'], '5.2 invoice = 7 properties x 5.00, whatever the client sent');
assert_eq(7, (int) $inv['property_count'], '5.2 ...and records the 7 it was billed for');
assert_eq('pending', $inv['status'], '5.2 ...and waits for payment');
assert_contains('7 properties', (string) $inv['description'], '5.2 ...and says so');
assert_eq(1, rows($pdo, 'saas_invoices'), '5.2 exactly one invoice');
$sub = $pdo->query('SELECT * FROM saas_subscriptions')->fetch();
assert_eq('trialing', $sub['status'], '5.3 the subscription is NOT active before payment');
assert_eq('monthly', $sub['billing_cycle'], '5.3 monthly, whatever the client sent');
assert_eq('2030-01-10 00:00:00', $sub['trial_ends_at'], '5.3 it carries the tenant\'s real trial end');
assert_eq('2030-01-25 00:00:00', $sub['current_period_end'], '5.3 ...with the 15-day grace after it (no free month)');
assert_eq(7, (int) $sub['property_count'], '5.3 stored count');
assert_eq('trial', $pdo->query("SELECT plan FROM saas_tenants WHERE id = $t_a")->fetchColumn(), '5.3 the tenant is still on its trial plan until money arrives');
assert_eq(1, count($gateway_calls), '5.4 one gateway call');
$att = $gateway_calls[0]['data']['attributes'];
assert_eq(3500, $att['line_items'][0]['amount'], '5.4 gateway amount in centavos');
assert_eq(['qrph'], $att['payment_method_types'], '5.4 QR Ph only');
assert_contains('7 properties × ₱5.00', $att['line_items'][0]['name'], '5.4 the receipt line says how the total was made');
assert_eq((int) $inv['id'], $att['metadata']['invoice_id'], '5.4 metadata links the payment to the invoice');
assert_eq($t_a, $att['metadata']['tenant_id'], '5.4 ...and the tenant');
assert_contains('/#billing?payment=success', $att['success_url'], '5.4 success URL');

// 5.5 pay the same invoice again: reused while it still matches today's bill
$first_id = (int) $inv['id'];
$r = handle_saas_create_checkout($pdo, $t_a, ['invoice_id' => $first_id]);
assert_eq('success', $r['status'], '5.5 paying an existing pending invoice works');
assert_eq($first_id, (int) $r['data']['invoice_id'], '5.5 ...and reuses it');
assert_eq(1, rows($pdo, 'saas_invoices'), '5.5 no second invoice');
// 5.6 the registry grew since: the old invoice is not reused at the old price
props($pdo, $hoa_dbs['a'], ['Occupied', 'Occupied']);
$r = handle_saas_create_checkout($pdo, $t_a, ['invoice_id' => $first_id]);
assert_eq('success', $r['status'], '5.6 checkout after the registry grew');
assert_true((int) $r['data']['invoice_id'] !== $first_id, '5.6 a new invoice is made');
assert_eq('45.00', $r['data']['amount'], '5.6 ...for 9 properties x 5.00');
assert_eq('45.00', $pdo->query('SELECT amount FROM saas_subscriptions')->fetchColumn(), '5.6 the subscription amount follows');
assert_eq('trialing', $pdo->query('SELECT status FROM saas_subscriptions')->fetchColumn(), '5.6 ...but its status does not change');
assert_eq('2030-01-25 00:00:00', $pdo->query('SELECT current_period_end FROM saas_subscriptions')->fetchColumn(), '5.6 ...and neither do its period dates');
// 5.7 invoice ownership and state
assert_eq('error', handle_saas_create_checkout($pdo, $t_a, ['invoice_id' => 987654])['status'], '5.7 an unknown invoice is refused');
$other_inv_tenant = new_tenant($pdo, 'other-hoa', $hoa_dbs['e']);
props($pdo, $hoa_dbs['e'], ['Occupied']);
$r = handle_saas_create_checkout($pdo, $other_inv_tenant, ['invoice_id' => $first_id]);
assert_eq(404, http_response_code(), '5.7 someone else\'s invoice is "not found", never reused');
$pdo->prepare("UPDATE saas_invoices SET status = 'paid' WHERE id = ?")->execute([$first_id]);
$r = handle_saas_create_checkout($pdo, $t_a, ['invoice_id' => $first_id]);
assert_eq(409, http_response_code(), '5.7 an already paid invoice is refused');

// 5.8 gateway failure leaves no pending invoice behind
clear_billing($pdo);
$gateway_reply = ['http' => 500, 'body' => null, 'raw' => 'boom', 'error' => ''];
$r = handle_saas_create_checkout($pdo, $t_a, []);
assert_eq('error', $r['status'], '5.8 a gateway error is reported');
assert_eq(502, http_response_code(), '5.8 HTTP 502');
assert_eq(0, rows($pdo, 'saas_invoices', "status = 'pending'"), '5.8 the invoice made for this attempt is voided');
assert_eq(1, rows($pdo, 'saas_invoices', "status = 'void'"), '5.8 ...kept as void for the audit trail');
$gateway_reply = ['http' => 0, 'body' => null, 'raw' => '', 'error' => 'timeout'];
$r = handle_saas_create_checkout($pdo, $t_a, []);
assert_eq(502, http_response_code(), '5.8 a network error is reported the same way');
$gateway_reply = ['http' => 200, 'body' => ['data' => ['id' => 'cs_test_1', 'attributes' => ['checkout_url' => 'https://pay.test/cs_test_1']]], 'raw' => '{}', 'error' => ''];

// 5.9 an active subscription's dates and status are never touched by checkout
clear_billing($pdo);
$pdo->prepare("INSERT INTO saas_subscriptions (tenant_id, plan, billing_cycle, status, amount, trial_ends_at, current_period_start, current_period_end, property_count) VALUES (?, 'community', 'monthly', 'active', '5.00', NULL, '2029-12-01 00:00:00', '2030-01-01 00:00:00', 1)")->execute([$t_a]);
handle_saas_create_checkout($pdo, $t_a, []);
$sub = $pdo->query('SELECT * FROM saas_subscriptions')->fetch();
assert_eq('active', $sub['status'], '5.9 an active subscription stays active');
assert_eq('2030-01-01 00:00:00', $sub['current_period_end'], '5.9 ...with its period unchanged');
assert_eq(1, rows($pdo, 'saas_subscriptions'), '5.9 ...and no second subscription row');

// 5.10 at most 5 pending checkouts an hour
clear_billing($pdo);
$gateway_calls = [];
for ($i = 0; $i < 5; $i++) {
    handle_saas_create_checkout($pdo, $t_a, []);
}
assert_eq(5, rows($pdo, 'saas_invoices', "status = 'pending'"), '5.10 five pending invoices');
$calls_before = count($gateway_calls);
$r = handle_saas_create_checkout($pdo, $t_a, []);
assert_eq(429, http_response_code(), '5.10 the sixth is rate limited');
assert_eq($calls_before, count($gateway_calls), '5.10 ...without calling the gateway');

// ═════════════════════════════════════════════════════════════════════════════
section('6. The payment webhook is what activates the subscription');
clear_billing($pdo);
$gateway_calls = [];
$r = handle_saas_create_checkout($pdo, $t_a, []);
$inv_id = (int) $r['data']['invoice_id'];
$resource = fn (int $centavos) => ['id' => 'cs_test_1', 'attributes' => [
    'metadata' => ['tenant_id' => (string) $t_a, 'invoice_id' => (string) $inv_id],
    'amount' => $centavos, 'payment_method_used' => 'qrph', 'payment_intent' => ['id' => 'pi_test_1'],
]];
$pdo->exec("UPDATE saas_tenants SET trial_ends_at = '2030-01-10 00:00:00' WHERE id = $t_a");
// 6.1 underpayment: recorded, nothing activates
$out = process_payment_success($pdo, $resource(1000));
assert_eq('success', $out['status'], '6.1 an underpayment is accepted by the webhook...');
assert_eq('pending', $pdo->query("SELECT status FROM saas_invoices WHERE id = $inv_id")->fetchColumn(), '6.1 ...but the invoice stays pending');
assert_eq('trialing', $pdo->query('SELECT status FROM saas_subscriptions')->fetchColumn(), '6.1 ...and the subscription stays trialing');
// 6.2 full payment
$out = process_payment_success($pdo, $resource(4500));
assert_eq('success', $out['status'], '6.2 the full payment is accepted');
assert_eq('paid', $pdo->query("SELECT status FROM saas_invoices WHERE id = $inv_id")->fetchColumn(), '6.2 invoice paid');
$sub = $pdo->query('SELECT * FROM saas_subscriptions')->fetch();
assert_eq('active', $sub['status'], '6.2 subscription active');
assert_eq(null, $sub['trial_ends_at'], '6.2 ...and its trial marker cleared');
assert_true(strtotime($sub['current_period_end']) > time() + 25 * 86400, '6.2 ...with a month of service from now');
assert_eq('active', $pdo->query("SELECT status FROM saas_tenants WHERE id = $t_a")->fetchColumn(), '6.2 tenant active');
assert_eq('community', $pdo->query("SELECT plan FROM saas_tenants WHERE id = $t_a")->fetchColumn(), '6.2 tenant moves to the Community plan now that it has paid');
assert_eq('2030-01-10 00:00:00', $pdo->query("SELECT trial_ends_at FROM saas_tenants WHERE id = $t_a")->fetchColumn(), '6.2 the tenant\'s trial end is untouched (no +15 days bonus)');
assert_eq(2, rows($pdo, 'saas_payments', 'invoice_id = ' . $inv_id), '6.2 both payments are on record');

// ═════════════════════════════════════════════════════════════════════════════
section('7. What the billing screen is told');
clear_billing($pdo);
$r = handle_saas_get_subscription($pdo, $t_a);        // no subscription row yet
assert_eq('success', $r['status'], '7.1 get_subscription without a subscription');
$b = $r['data']['billing'];
assert_eq('5.00', $b['price_per_property'], '7.1 rate');
assert_eq('45.00', $b['estimated_monthly'], '7.1 estimate = 9 x 5.00');
assert_eq(true, $b['can_subscribe'], '7.1 can subscribe');
assert_eq(9, $r['data']['actual_property_count'], '7.1 the true count, no floor');
assert_true(!array_key_exists('migration_credit', $r['data']), '7.1 no migration credit any more');
$r = handle_saas_get_subscription($pdo, $t_empty);
assert_eq(0, $r['data']['actual_property_count'], '7.2 an empty registry shows 0, not 1');
assert_eq(false, $r['data']['billing']['can_subscribe'], '7.2 ...and cannot subscribe yet');
assert_eq('no_properties', $r['data']['billing']['blocked_code'], '7.2 ...with a reason');
assert_eq('0.00', $r['data']['pricing_breakdown']['monthly_total'], '7.2 ...and no minimum fee');
$r = handle_saas_get_subscription($pdo, $ghost);
assert_eq(null, $r['data']['actual_property_count'], '7.3 an unreadable count is reported as unknown');
assert_eq('count_unavailable', $r['data']['billing']['blocked_code'], '7.3 ...with a reason');
assert_eq(null, $r['data']['billing']['estimated_monthly'], '7.3 ...and no invented estimate');
$pdo->prepare("INSERT INTO saas_subscriptions (tenant_id, plan, billing_cycle, status, amount, trial_ends_at, current_period_start, current_period_end, property_count, max_linked_hoas) VALUES (?, 'community', 'monthly', 'trialing', '0.00', '2030-01-10 00:00:00', '2030-01-10 00:00:00', '2030-01-25 00:00:00', 0, 5)")->execute([$t_a]);
$r = handle_saas_get_subscription($pdo, $t_a);
assert_eq('45.00', $r['data']['billing']['estimated_monthly'], '7.4 with a subscription row: same estimate');
assert_true(!array_key_exists('migration_credit', $r['data']), '7.4 no migration credit');
assert_eq(['max_linked_hoas' => 5], $r['data']['plan_limits'], '7.4 plan limits expose no property cap');
assert_eq(1, count($r['data']['linked_hoas']), '7.4 the linked HOA is listed');
foreach ($r['data']['linked_hoas'] as $l) {
    assert_true(!array_key_exists('db_name', $l), '7.4 linked HOAs do not leak the database name');
}

// ── Teardown ─────────────────────────────────────────────────────────────────
foreach ([$platform_db, ...array_values($hoa_dbs)] as $db) {
    $root->exec("DROP DATABASE IF EXISTS `$db`");
}
echo "\n══════════════════════════════════════════\n";
echo "Tests run:    $tests_run\nTests passed: $tests_passed\nTests failed: $tests_failed\n";
if ($tests_failed > 0) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo "  ✗ $f\n";
    }
    exit(1);
}
echo "\n✓ ALL TESTS PASSED\n";
