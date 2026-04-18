<?php
/**
 * Unit tests for app/php/modules/letter_templates.php
 *
 * Covers: get_letter_templates, save_letter_template, delete_letter_template,
 *         get_letter_homeowners, get_recipients_for_announcement,
 *         get_portal_migration_recipients,
 *         send_single_letter_email (validation only),
 *         send_single_announcement_email (validation only),
 *         send_single_portal_migration_email (validation only)
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: properties schema ===\n";
$p_cols = [
    'is_pasalo'       => "TINYINT(1) DEFAULT 0",
    'assumed_by_name' => "VARCHAR(200) DEFAULT NULL",
];
foreach ($p_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
        echo "  Added properties.{$col}\n";
    }
}

// Stub PHPMailer — class doesn't exist in test env
if (!class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
    // define namespace alias
    eval('namespace PHPMailer\PHPMailer; class PHPMailer { public $Subject; public $Body; public function __construct($e = false){} public function setFrom($a,$b=""){} public function addAddress($a,$b=""){} public function isHTML($b){} }');
}

require_once __DIR__ . '/../app/php/modules/letter_templates.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get templates (empty) ────────────────────────────────────────────────
$r = handle_get_letter_templates($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_templates: status');
assert_eq(0, count($r['data']), 'get_templates: empty');

// ── 2. Permission check (non-admin, not granted) ───────────────────────────
$r = handle_get_letter_templates($pdo, [], 3, 'viewer', false);
assert_eq('error', $r['status'], 'get_templates: forbidden viewer');

// ── 3. Save template (create) ──────────────────────────────────────────────
$r = handle_save_letter_template($pdo, [
    'name'       => 'Welcome Letter',
    'subject'    => 'Welcome to the Community',
    'body'       => '<p>Dear Homeowner,</p><p>Welcome!</p>',
    'sign_name'  => 'Admin User',
    'sign_title' => 'HOA Administrator',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_template: create');
assert_true(!empty($r['id']), 'save_template: returns id');
$tpl_id = $r['id'];

// ── 4. Save template (update) ──────────────────────────────────────────────
$r = handle_save_letter_template($pdo, [
    'id'      => $tpl_id,
    'name'    => 'Welcome Letter v2',
    'subject' => 'Updated Welcome',
    'body'    => '<p>Updated body</p>',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_template: update');

// Verify update
$r = handle_get_letter_templates($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get_templates: 1 after update');
assert_eq('Welcome Letter v2', $r['data'][0]['name'], 'get_templates: name updated');

// ── 5. Save template — missing name ────────────────────────────────────────
$r = handle_save_letter_template($pdo, [
    'name' => '',
    'body' => 'No name here',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_template: missing name');

// ── 6. Save template — permission denied ───────────────────────────────────
$r = handle_save_letter_template($pdo, [
    'name' => 'Blocked',
    'body' => 'Should fail',
], 3, 'viewer', false);
assert_eq('error', $r['status'], 'save_template: forbidden');

// ── 7. Create a second template ────────────────────────────────────────────
$r = handle_save_letter_template($pdo, [
    'name' => 'Delinquency Notice',
    'body' => '<p>Please settle your balance.</p>',
], 1, 'superadmin', true);
$tpl2_id = $r['id'];

// ── 8. Delete template ─────────────────────────────────────────────────────
$r = handle_delete_letter_template($pdo, ['id' => $tpl2_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_template: success');

// Verify only 1 remains
$r = handle_get_letter_templates($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'delete_template: verified');

// ── 9. Delete template — missing ID ────────────────────────────────────────
$r = handle_delete_letter_template($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_template: missing id');

// ── 10. Delete template — permission denied ────────────────────────────────
$r = handle_delete_letter_template($pdo, ['id' => $tpl_id], 3, 'viewer', false);
assert_eq('error', $r['status'], 'delete_template: forbidden');

// ── 11. Get letter homeowners ──────────────────────────────────────────────
$r = handle_get_letter_homeowners($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_homeowners: status');
assert_true(count($r['data']) > 0, 'get_homeowners: has data');

// ── 12. Get letter homeowners — forbidden ──────────────────────────────────
$r = handle_get_letter_homeowners($pdo, [], 3, 'viewer', false);
assert_eq('error', $r['status'], 'get_homeowners: forbidden');

// ── 13. Get recipients for announcement ────────────────────────────────────
$r = handle_get_recipients_for_announcement($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_recipients: status');

// ── 14. Send letter email — invalid email ──────────────────────────────────
$r = handle_send_single_letter_email($pdo, [
    'email' => 'not-an-email',
    'body'  => 'Test',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_letter: invalid email');

// ── 15. Send letter email — SMTP not configured ────────────────────────────
$r = handle_send_single_letter_email($pdo, [
    'email'   => 'test@example.com',
    'body'    => 'Test body',
    'subject' => 'Test Subject',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_letter: smtp not configured');
assert_contains('SMTP', $r['message'], 'send_letter: smtp msg');

// ── 16. Send announcement email — invalid email ────────────────────────────
$r = handle_send_single_announcement_email($pdo, [
    'email' => '',
    'body'  => 'Test',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_announcement: invalid email');

// ── 17. Send announcement — SMTP not configured ───────────────────────────
$r = handle_send_single_announcement_email($pdo, [
    'email'   => 'test@example.com',
    'body'    => 'Hello!',
    'subject' => 'Announcement',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_announcement: smtp not configured');

// ── 18. Portal migration recipients — test mode, invalid email ─────────────
$r = handle_get_portal_migration_recipients($pdo, [
    'mode'       => 'test',
    'test_email' => 'bad',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'portal_recipients: invalid test email');

// ── 19. Portal migration recipients — test mode, valid ─────────────────────
$r = handle_get_portal_migration_recipients($pdo, [
    'mode'       => 'test',
    'test_email' => 'test@example.com',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'portal_recipients: test mode');
assert_eq(1, $r['total'], 'portal_recipients: 1 test recipient');

// ── 20. Portal migration — non-superadmin blocked ──────────────────────────
$r = handle_get_portal_migration_recipients($pdo, [
    'mode' => 'test',
    'test_email' => 'test@example.com',
], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'portal_recipients: non-superadmin');

// ── 21. Send portal email — invalid email ──────────────────────────────────
$r = handle_send_single_portal_migration_email($pdo, [
    'email' => '',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_portal: invalid email');

// ── 22. Send portal email — non-superadmin ─────────────────────────────────
$r = handle_send_single_portal_migration_email($pdo, [
    'email' => 'test@example.com',
], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'send_portal: non-superadmin');

// ── 23. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'LETTER_TEMPLATE%'")->fetchColumn();
assert_true((int)$audit >= 3, 'templates: audit entries recorded');

print_results();
