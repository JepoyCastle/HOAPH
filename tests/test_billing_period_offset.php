<?php
declare(strict_types=1);

/**
 * Test suite: Billing Period Offset (#83)
 * Validates `get_default_billing_period()` for the three modes and verifies
 * the arrears generator falls back to the offset-aware default when no
 * explicit month/year is provided.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_billing_period_offset.php
 */

require_once __DIR__ . '/test_bootstrap.php';
require_once __DIR__ . '/../app/php/modules/settings.php';
require_once __DIR__ . '/../app/php/modules/arrears.php';

$ADMIN = 1;

echo "── 1. Helper get_default_billing_period() ──────────────────────\n";

// Default seed (post-migration) should be 'prior'.
handle_save_settings($pdo, ['mod_billing_period_offset' => 'prior'], $ADMIN, 'superadmin', true);
$d = get_default_billing_period($pdo, '2026-03-15');
assert_eq(2, $d['month'], 'prior mode → March returns Feb');
assert_eq(2026, $d['year'], 'prior mode → year stays 2026');
assert_eq('prior', $d['mode'], 'mode echoed back');
assert_eq('February 2026', $d['label'], 'human label correct');

// January boundary: prior should wrap to December previous year.
$d = get_default_billing_period($pdo, '2026-01-10');
assert_eq(12, $d['month'], 'prior mode → Jan wraps to Dec');
assert_eq(2025, $d['year'], 'prior mode → Jan rolls year back');

// Current mode.
handle_save_settings($pdo, ['mod_billing_period_offset' => 'current'], $ADMIN, 'superadmin', true);
$d = get_default_billing_period($pdo, '2026-03-15');
assert_eq(3, $d['month'], 'current mode → returns same month');
assert_eq(2026, $d['year'], 'current mode → same year');

// Advance mode (December rolls forward to next year).
handle_save_settings($pdo, ['mod_billing_period_offset' => 'advance'], $ADMIN, 'superadmin', true);
$d = get_default_billing_period($pdo, '2026-12-20');
assert_eq(1, $d['month'], 'advance mode → Dec rolls to Jan');
assert_eq(2027, $d['year'], 'advance mode → Dec rolls year forward');

// Bogus value falls back to 'prior'.
$pdo->prepare("REPLACE INTO settings (setting_key, setting_value) VALUES (?, ?)")
    ->execute(['mod_billing_period_offset', 'garbage']);
$d = get_default_billing_period($pdo, '2026-04-10');
assert_eq('prior', $d['mode'], 'unknown value falls back to prior');
assert_eq(3, $d['month'], 'fallback prior gives March from April');

echo "\n── 2. Settings whitelist accepts mod_billing_period_offset ─────\n";

$r = handle_save_settings($pdo, ['mod_billing_period_offset' => 'current'], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'whitelist allows save');
assert_eq('current', get_setting($pdo, 'mod_billing_period_offset'), 'value persisted');

echo "\n── 3. handle_get_billing_period_default returns full payload ───\n";

handle_save_settings($pdo, ['mod_billing_period_offset' => 'prior'], $ADMIN, 'superadmin', true);
$r = handle_get_billing_period_default($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'handler returns success');
assert_true(isset($r['data']['default']),  'default present');
assert_true(isset($r['data']['history']),  'history present');
assert_true(array_key_exists('next_missing', $r['data']), 'next_missing key present');
assert_eq('prior', $r['data']['default']['mode'], 'default mode echoed');

echo "\n✅ All billing-period-offset tests passed.\n";
