<?php
/**
 * Unit tests for app/php/modules/soa_templates.php
 *
 * Covers: get_soa_templates, save_soa_template, delete_soa_template,
 *         resolve_soa_template
 * NOTE: preview_soa_template skipped (uses TCPDF + exit)
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema ──────────────────────────────────────────────────────────────────
echo "=== CREATE: soa_templates table ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS soa_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    standing_type VARCHAR(50) NOT NULL UNIQUE,
    payment_note_line1 VARCHAR(100) DEFAULT '',
    payment_note_line2 VARCHAR(100) DEFAULT '',
    reminder_1 TEXT DEFAULT NULL,
    reminder_2 TEXT DEFAULT NULL,
    reminder_3 TEXT DEFAULT NULL,
    reminder_4 TEXT DEFAULT NULL,
    reminder_5 TEXT DEFAULT NULL,
    reminder_6 TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$prop_cols = [
    'consolidated_with_id'   => "INT DEFAULT NULL",
    'model'                  => "VARCHAR(100) DEFAULT NULL",
    'buyers_acceptance_date' => "DATE DEFAULT NULL",
    'membership_fee_paid'    => "TINYINT(1) DEFAULT 0",
    'has_payment_terms'      => "TINYINT(1) DEFAULT 0",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}"); }
}

if (!function_exists('generate_soa_pdf')) {
    function generate_soa_pdf(array $soa_data, array $settings, ?array $template = null): ?string { return null; }
}

require_once __DIR__ . '/../app/php/modules/soa_templates.php';

// ═══════════════════════════════════════════════════════════════════════════════

$r = handle_get_soa_templates($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get: empty');
assert_eq(0, count($r['data']), 'get: no templates');

$r = handle_save_soa_template($pdo, [
    'standing_type' => 'default',
    'payment_note_line1' => 'Pay at any BDO branch',
    'payment_note_line2' => 'Account: 1234567890',
    'reminder_1' => 'Please pay on time.',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save: default');

$r = handle_save_soa_template($pdo, [
    'standing_type' => 'delinquent',
    'payment_note_line1' => 'URGENT: Settle immediately',
    'reminder_1' => 'You are 4+ months overdue.',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save: delinquent');

$r = handle_get_soa_templates($pdo, [], 1, 'superadmin', true);
assert_eq(2, count($r['data']), 'get: 2 templates');

$r = handle_save_soa_template($pdo, ['standing_type' => 'invalid'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save: invalid standing');

$r = handle_save_soa_template($pdo, [
    'standing_type' => 'on_terms',
    'payment_note_line1' => str_repeat('x', 81),
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save: too long');

$r = handle_save_soa_template($pdo, [
    'standing_type' => 'default',
    'payment_note_line1' => 'Updated payment note',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save: upsert');

$chk = $pdo->query("SELECT payment_note_line1 FROM soa_templates WHERE standing_type = 'default'")->fetchColumn();
assert_eq('Updated payment note', $chk, 'save: upsert verified');

$r = handle_delete_soa_template($pdo, ['standing_type' => 'delinquent'], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete: delinquent');

$r = handle_delete_soa_template($pdo, ['standing_type' => 'default'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete: default blocked');

$r = handle_delete_soa_template($pdo, ['standing_type' => 'bogus'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete: invalid standing');

// Resolve
$property = ['id' => 1, 'block' => '1', 'lot' => '1', 'has_payment_terms' => 0];
$t = resolve_soa_template($pdo, $property);
assert_true($t !== null, 'resolve: default found');
assert_eq('default', $t['standing_type'], 'resolve: is default');

print_results();
