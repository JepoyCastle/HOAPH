<?php
/**
 * Unit tests for app/php/modules/soa.php
 *
 * Covers: get_recipients_for_bulk_soa, get_recipients_for_bulk_soa_by_month,
 *         send_soa_email (validation paths only)
 * NOTE: generate_soa_pdf and bulk_soa_pdf_filtered skipped (TCPDF + exit)
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: properties schema ===\n";
$prop_cols = [
    'consolidated_with_id'     => "INT DEFAULT NULL",
    'model'                    => "VARCHAR(100) DEFAULT NULL",
    'buyers_acceptance_date'   => "DATE DEFAULT NULL",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
        echo "  Added properties.{$col}\n";
    }
}

echo "=== PATCH: homeowner_accounts schema ===\n";
$chk = $pdo->query("SHOW COLUMNS FROM homeowner_accounts LIKE 'soa_email_opt_in'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE homeowner_accounts ADD COLUMN soa_email_opt_in TINYINT(1) DEFAULT 1");
    echo "  Added homeowner_accounts.soa_email_opt_in\n";
}

// Set buyers_acceptance_date on seeded properties so they qualify
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2020-01-15' WHERE id IN (1,2,3)");

// ── Stubs for soa_templates.php functions (required by soa.php) ─────────────
if (!function_exists('resolve_soa_template')) {
    function resolve_soa_template(PDO $pdo, array $property): ?array { return null; }
}
if (!function_exists('determine_property_standing_for_soa')) {
    function determine_property_standing_for_soa(PDO $pdo, array $property): string { return 'current'; }
}

// We need soa_templates.php's tables even if not testing those functions
$pdo->exec("CREATE TABLE IF NOT EXISTS soa_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    standing VARCHAR(50) DEFAULT 'all',
    header_html TEXT DEFAULT NULL,
    footer_html TEXT DEFAULT NULL,
    is_default TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Stub for get_soa_data_for_property
if (!function_exists('get_soa_data_for_property')) {
    function get_soa_data_for_property(PDO $pdo, int $property_id): ?array {
        $stmt = $pdo->prepare("SELECT p.*, o.first_name, o.last_name, o.email
                               FROM properties p LEFT JOIN owners o ON p.owner_id = o.id WHERE p.id = ?");
        $stmt->execute([$property_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        return ['property' => $row, 'arrears' => [], 'payments' => []];
    }
}

// Stub for generate_soa_pdf — creates a temp file
if (!function_exists('generate_soa_pdf')) {
    function generate_soa_pdf(array $soa_data, array $settings, ?array $template = null): ?string {
        $path = sys_get_temp_dir() . '/test_soa_' . uniqid() . '.pdf';
        file_put_contents($path, 'FAKE_PDF');
        return $path;
    }
}

// soa.php requires soa_templates.php — but we stubbed its functions above
// so we need to prevent re-declaration. Check if file defines functions already.
// We'll include soa.php directly but skip the require of soa_templates.php
// by checking if the file was already loaded.
// Actually soa.php has `require_once` so if soa_templates functions exist, it might
// try to include the file. Let's just load soa.php — soa_templates.php will define
// its own functions but resolve_soa_template was already defined above so it'll skip.

// Actually require_once soa_templates.php will re-declare resolve_soa_template causing fatal.
// We need to avoid loading it. Let's wrap:

// Read soa.php, strip the require line, eval it
$soa_code = file_get_contents(__DIR__ . '/../app/php/modules/soa.php');
$soa_code = str_replace("require_once __DIR__ . '/soa_templates.php';", "// soa_templates stubbed", $soa_code);
$soa_code = preg_replace('/^<\?php/', '', $soa_code);
eval($soa_code);

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get recipients for bulk SOA ─────────────────────────────────────────
$r = handle_get_recipients_for_bulk_soa($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'bulk_recipients: success');
// Properties 1-3 have buyers_acceptance_date set and owners with email
assert_true(count($r['data']) >= 1, 'bulk_recipients: has recipients');

// ── 2. Verify recipient data shape ─────────────────────────────────────────
$first = $r['data'][0];
assert_true(isset($first['block']), 'bulk_recipients: has block');
assert_true(isset($first['email']), 'bulk_recipients: has email');

// ── 3. Get recipients by month — valid ─────────────────────────────────────
$_GET = ['month' => '1', 'year' => '2025'];
$r = handle_get_recipients_for_bulk_soa_by_month($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'by_month: success');
// Seeded arrears may or may not match — just check structure
reset_get();

// ── 4. Get recipients by month — invalid params ────────────────────────────
$_GET = ['month' => '0', 'year' => '2025'];
$r = handle_get_recipients_for_bulk_soa_by_month($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'by_month: invalid month');
reset_get();

// ── 5. Get recipients by month — missing year ──────────────────────────────
$_GET = ['month' => '3', 'year' => '0'];
$r = handle_get_recipients_for_bulk_soa_by_month($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'by_month: invalid year');
reset_get();

// ── 6. Send SOA email — missing property_id ────────────────────────────────
$r = handle_send_soa_email($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_email: missing property_id');

// ── 7. Send SOA email — invalid test_email ─────────────────────────────────
$r = handle_send_soa_email($pdo, [
    'property_id' => 1,
    'test_email'  => 'not-an-email',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_email: invalid test_email');

// ── 8. Send SOA email — property with no owner email ───────────────────────
// Create a property with no owner
$pdo->exec("INSERT INTO properties (block, lot, status) VALUES ('99', '99', 'vacant')");
$no_owner_id = (int)$pdo->lastInsertId();
$r = handle_send_soa_email($pdo, ['property_id' => $no_owner_id], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'send_email: no owner email');

// ── 9. Opt-out filtering ───────────────────────────────────────────────────
// Add homeowner account with opt_in = 0 for property 1
$pdo->exec("INSERT INTO homeowner_accounts (property_id, owner_id, username, password_hash, soa_email_opt_in) VALUES (1, 1, 'ha_optout', 'hash', 0)");
$r = handle_get_recipients_for_bulk_soa($pdo, [], 1, 'superadmin', true);
// Property 1 should be excluded now
$prop1_found = false;
foreach ($r['data'] as $row) {
    if ((int)$row['id'] === 1) { $prop1_found = true; break; }
}
assert_false($prop1_found, 'bulk_recipients: opt-out excluded');

print_results();
