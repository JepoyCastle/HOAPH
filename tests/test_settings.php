<?php
declare(strict_types=1);

/**
 * Test suite: Settings — Save, Module Config, Validation.
 * Note: handle_save_settings checks $granted; handle_import_data skipped (requires CSV file).
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_settings.php
 */

require_once __DIR__ . '/test_bootstrap.php';
require_once __DIR__ . '/../app/php/modules/settings.php';

$ADMIN = 1;
$VIEWER = 3;

// ═══════════════════════════════════════════════════════════════════════════════
// 1. PERMISSION CHECKS (settings DOES check $granted)
// ═══════════════════════════════════════════════════════════════════════════════
echo "── 1. Permission Checks ─────────────────────────────────────────\n";

$r = handle_save_settings($pdo, ['company_name' => 'Hacked'], $VIEWER, 'viewer', false);
assert_eq('error', $r['status'], 'Save denied when not granted');

// ═══════════════════════════════════════════════════════════════════════════════
// 2. SAVE SETTINGS
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. Save Settings ────────────────────────────────────────────\n";

$r = handle_save_settings($pdo, [
    'company_name'  => 'Test HOA Updated',
    'penalty_rate'  => '3.00',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Save settings');

// Verify
$val = get_setting($pdo, 'company_name');
assert_eq('Test HOA Updated', $val, 'Company name updated');

$val = get_setting($pdo, 'penalty_rate');
assert_eq('3.00', $val, 'Penalty rate updated');

// ═══════════════════════════════════════════════════════════════════════════════
// 3. MODULE CONFIG
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Module Config ────────────────────────────────────────────\n";

$r = handle_save_module_config($pdo, [
    'module_violations_enabled' => '1',
    'module_invoices_enabled'   => '0',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Save module config');

$val = get_setting($pdo, 'module_violations_enabled');
assert_eq('1', $val, 'Violations module enabled');

$val = get_setting($pdo, 'module_invoices_enabled');
assert_eq('0', $val, 'Invoices module disabled');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. PORTAL SETTINGS
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Portal Settings ──────────────────────────────────────────\n";

$r = handle_save_portal_settings($pdo, [
    'portal_login_enabled' => '1',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Save portal settings');

// ═══════════════════════════════════════════════════════════════════════════════
// 5. APPLY ARREARS EVENT
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 5. Apply Arrears Event ──────────────────────────────────────\n";

$r = handle_apply_arrears_event($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Apply arrears event');

// ═══════════════════════════════════════════════════════════════════════════════
// 6. AUDIT TRAIL
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 6. Audit Trail ──────────────────────────────────────────────\n";

$logs = $pdo->query("SELECT * FROM audit_log WHERE action LIKE '%SETTINGS%' OR action LIKE '%settings%'")->fetchAll();
assert_true(count($logs) >= 1, 'Audit entries for settings changes');
