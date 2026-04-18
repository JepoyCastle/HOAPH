<?php
/**
 * Unit tests for app/php/modules/generic_data.php
 *
 * Covers: get_data (16 data types), get_property_details, global_search,
 *         get_distinct_blocks, get_users_list, bulk_delete, get_all_bond_types,
 *         get_all_bookings, get_payment_years, get_data_health_report,
 *         get_system_overview
 *
 * NOTE: get_pos_data skipped (requires get_membership_fee_details + complex
 *       helpers not stubbed).
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Stubs ───────────────────────────────────────────────────────────────────
if (!function_exists('get_full_property_details')) {
    function get_full_property_details(PDO $pdo, int $property_id): ?array {
        $stmt = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
        $stmt->execute([$property_id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: properties schema ===\n";
$prop_cols = [
    'consolidated_with_id'     => "INT DEFAULT NULL",
    'model'                    => "VARCHAR(100) DEFAULT NULL",
    'lot_area'                 => "DECIMAL(10,2) DEFAULT 0",
    'buyers_acceptance_date'   => "DATE DEFAULT NULL",
    'move_in_date'             => "DATE DEFAULT NULL",
    'membership_fee_paid'      => "TINYINT(1) DEFAULT 0",
    'acquired_by_developer'    => "TINYINT(1) DEFAULT 0",
];
foreach ($prop_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM properties LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE properties ADD COLUMN {$col} {$def}");
        echo "  Added properties.{$col}\n";
    }
}

echo "=== PATCH: expenses schema ===\n";
$exp_cols = [
    'expense_date' => "DATE DEFAULT NULL",
    'status'       => "VARCHAR(20) DEFAULT 'active'",
];
foreach ($exp_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM expenses LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE expenses ADD COLUMN {$col} {$def}");
        echo "  Added expenses.{$col}\n";
    }
}

echo "=== PATCH: bookings schema ===\n";
$bk_cols = [
    'amenity'            => "VARCHAR(100) DEFAULT NULL",
    'title'              => "VARCHAR(255) DEFAULT NULL",
    'remarks'            => "TEXT DEFAULT NULL",
    'payment_amount'     => "DECIMAL(12,2) DEFAULT 0",
    'is_recurring'       => "TINYINT(1) DEFAULT 0",
    'recurring_pattern'  => "VARCHAR(50) DEFAULT NULL",
    'parent_booking_id'  => "INT DEFAULT NULL",
];
foreach ($bk_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM bookings LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE bookings ADD COLUMN {$col} {$def}");
        echo "  Added bookings.{$col}\n";
    }
}

echo "=== PATCH: bond_types schema ===\n";
$bt_cols = [
    'code'                  => "VARCHAR(50) DEFAULT NULL",
    'display_name'          => "VARCHAR(200) DEFAULT NULL",
    'total_amount'          => "DECIMAL(12,2) DEFAULT 0",
    'non_refundable_amount' => "DECIMAL(12,2) DEFAULT 0",
    'active'                => "TINYINT(1) DEFAULT 1",
];
foreach ($bt_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM bond_types LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE bond_types ADD COLUMN {$col} {$def}");
        echo "  Added bond_types.{$col}\n";
    }
}

echo "=== PATCH: auxiliary tables ===\n";
$pdo->exec("CREATE TABLE IF NOT EXISTS tenant_tracking (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    tenant_name VARCHAR(255) DEFAULT NULL,
    move_in_date DATE DEFAULT NULL,
    move_out_date DATE DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

echo "=== PATCH: property_events schema ===\n";
$pe_cols = [
    'user_id'    => "INT DEFAULT NULL",
    'event_date' => "DATETIME DEFAULT CURRENT_TIMESTAMP",
];
foreach ($pe_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM property_events LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE property_events ADD COLUMN {$col} {$def}");
        echo "  Added property_events.{$col}\n";
    }
}

// Patch system_log
$sl_cols = ['log_key' => "VARCHAR(100) DEFAULT NULL", 'log_value' => "TEXT DEFAULT NULL"];
foreach ($sl_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM system_log LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE system_log ADD COLUMN {$col} {$def}"); }
}

// Seed a booking for the bookings test
$pdo->exec("INSERT INTO bookings (facility, property_id, booking_date, start_time, end_time, status, amenity)
            VALUES ('Clubhouse', 1, '2025-06-15', '10:00:00', '12:00:00', 'confirmed', 'clubhouse')");

// Seed budget
$budget_cols = ['year' => "INT DEFAULT NULL", 'budgeted_amount' => "DECIMAL(12,2) DEFAULT 0"];
foreach ($budget_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM budget LIKE '{$col}'")->fetchAll();
    if (empty($chk)) { $pdo->exec("ALTER TABLE budget ADD COLUMN {$col} {$def}"); }
}
$pdo->exec("INSERT INTO budget (category, amount, year, budgeted_amount) VALUES ('Security', 50000, 2025, 50000)");

// Seed property event
$pdo->exec("INSERT INTO property_events (property_id, event_type, details, user_id) VALUES (1, 'PROPERTY_CREATED', 'Created', 1)");

echo "=== PATCH: violations schema ===\n";
$chk = $pdo->query("SHOW COLUMNS FROM violations LIKE 'violation_date'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE violations ADD COLUMN violation_date DATE DEFAULT NULL");
    echo "  Added violations.violation_date\n";
}

echo "=== PATCH: users schema ===\n";
$chk = $pdo->query("SHOW COLUMNS FROM users LIKE 'status'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE users ADD COLUMN status VARCHAR(20) DEFAULT 'active'");
    echo "  Added users.status\n";
}

echo "=== PATCH: inventory schema ===\n";
$chk = $pdo->query("SHOW COLUMNS FROM inventory LIKE 'equipment_name'")->fetchAll();
if (empty($chk)) {
    $pdo->exec("ALTER TABLE inventory ADD COLUMN equipment_name VARCHAR(200) DEFAULT NULL");
    echo "  Added inventory.equipment_name\n";
}

echo "=== PATCH: events schema ===\n";
$ev_cols2 = [
    'event_time'           => "TIME DEFAULT NULL",
    'status'               => "VARCHAR(30) DEFAULT 'upcoming'",
    'recurrence_parent_id' => "INT DEFAULT NULL",
];
foreach ($ev_cols2 as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM events LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE events ADD COLUMN {$col} {$def}");
        echo "  Added events.{$col}\n";
    }
}

require_once __DIR__ . '/../app/php/modules/generic_data.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS — get_data dispatcher
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. get_data: properties ────────────────────────────────────────────────
$_GET = ['type' => 'properties'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: properties');
assert_true(count($r['data']) >= 5, 'get_data: properties count');
reset_get();

// ── 2. get_data: properties_for_forms ──────────────────────────────────────
$_GET = ['type' => 'properties_for_forms'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: properties_for_forms');
reset_get();

// ── 3. get_data: owners ────────────────────────────────────────────────────
$_GET = ['type' => 'owners'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: owners');
assert_true(count($r['data']) >= 4, 'get_data: owners count');
reset_get();

// ── 4. get_data: tenants ───────────────────────────────────────────────────
$_GET = ['type' => 'tenants'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: tenants');
reset_get();

// ── 5. get_data: users ─────────────────────────────────────────────────────
$_GET = ['type' => 'users'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: users');
assert_true(count($r['data']) >= 3, 'get_data: users count');
reset_get();

// ── 6. get_data: inventory ─────────────────────────────────────────────────
$_GET = ['type' => 'inventory'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: inventory');
reset_get();

// ── 7. get_data: payments (with filters) ───────────────────────────────────
$_GET = ['type' => 'payments', 'month' => '1', 'year' => '2025'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: payments');
reset_get();

// ── 8. get_data: expenses ──────────────────────────────────────────────────
$_GET = ['type' => 'expenses'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: expenses');
reset_get();

// ── 9. get_data: announcements (with limit) ────────────────────────────────
$_GET = ['type' => 'announcements', 'limit' => '5'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: announcements');
reset_get();

// ── 10. get_data: events ───────────────────────────────────────────────────
$_GET = ['type' => 'events'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: events');
reset_get();

// ── 11. get_data: violations ───────────────────────────────────────────────
$_GET = ['type' => 'violations'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: violations');
reset_get();

// ── 12. get_data: documents ────────────────────────────────────────────────
$_GET = ['type' => 'documents'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: documents');
reset_get();

// ── 13. get_data: stickers ─────────────────────────────────────────────────
$_GET = ['type' => 'stickers'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: stickers');
reset_get();

// ── 14. get_data: audit_log ────────────────────────────────────────────────
$_GET = ['type' => 'audit_log'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: audit_log');
reset_get();

// ── 15. get_data: budget ───────────────────────────────────────────────────
$_GET = ['type' => 'budget', 'year' => '2025'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: budget');
assert_true(count($r['data']) >= 1, 'get_data: budget has data');
reset_get();

// ── 16. get_data: property_history ─────────────────────────────────────────
$_GET = ['type' => 'property_history', 'id' => '1'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: property_history');
reset_get();

// ── 17. get_data: property_history missing id ──────────────────────────────
$_GET = ['type' => 'property_history'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_data: history missing id');
reset_get();

// ── 18. get_data: unknown type ─────────────────────────────────────────────
$_GET = ['type' => 'nonexistent'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'get_data: unknown type');
reset_get();

// ── 19. get_data: payments search ──────────────────────────────────────────
$_GET = ['type' => 'payments', 'search' => 'OR-001'];
$r = handle_get_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_data: payments search');
reset_get();

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS — other handlers
// ═══════════════════════════════════════════════════════════════════════════════

// ── 20. Get property details ───────────────────────────────────────────────
$_GET = ['id' => '1'];
$r = handle_get_property_details($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'property_details: success');
reset_get();

// ── 21. Property details — missing id ──────────────────────────────────────
$_GET = [];
$r = handle_get_property_details($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'property_details: missing id');
reset_get();

// ── 22. Global search ──────────────────────────────────────────────────────
$_GET = ['q' => 'DOE'];
$r = handle_global_search($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'global_search: success');
assert_true(count($r['data']) >= 1, 'global_search: has results');
reset_get();

// ── 23. Global search — too short ──────────────────────────────────────────
$_GET = ['q' => 'A'];
$r = handle_global_search($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'global_search: short query');
assert_eq(0, count($r['data']), 'global_search: empty for short');
reset_get();

// ── 24. Get distinct blocks ────────────────────────────────────────────────
$r = handle_get_distinct_blocks($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'distinct_blocks: success');
assert_true(count($r['data']) >= 1, 'distinct_blocks: has blocks');

// ── 25. Get users list ─────────────────────────────────────────────────────
$r = handle_get_users_list($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'users_list: success');
assert_true(count($r['data']) >= 1, 'users_list: has users');

// ── 26. Bulk delete ────────────────────────────────────────────────────────
// Seed an announcement to delete
$pdo->exec("INSERT INTO announcements (title, content) VALUES ('Test delete', 'Will be deleted')");
$ann_id = (int)$pdo->lastInsertId();

$r = handle_bulk_delete($pdo, [
    'ids'  => [$ann_id],
    'type' => 'announcements',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'bulk_delete: success');
assert_contains('1 items', $r['message'], 'bulk_delete: message');

// ── 27. Bulk delete — permission denied ────────────────────────────────────
$r = handle_bulk_delete($pdo, ['ids' => [1], 'type' => 'announcements'], 3, 'viewer', false);
assert_eq('error', $r['status'], 'bulk_delete: viewer denied');

// ── 28. Bulk delete — invalid type ─────────────────────────────────────────
$r = handle_bulk_delete($pdo, ['ids' => [1], 'type' => 'properties'], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'bulk_delete: invalid type');

// ── 29. Get all bond types ─────────────────────────────────────────────────
$r = handle_get_all_bond_types($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'bond_types: success');
assert_true(count($r['data']) >= 2, 'bond_types: has types');

// ── 30. Get all bookings ───────────────────────────────────────────────────
$_GET = ['amenity' => 'clubhouse'];
$r = handle_get_all_bookings($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'all_bookings: success');
assert_true(count($r['data']) >= 1, 'all_bookings: has data');
reset_get();

// ── 31. Get payment years ──────────────────────────────────────────────────
$r = handle_get_payment_years($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'payment_years: success');
assert_true(count($r['data']) >= 1, 'payment_years: has years');

// ── 32. Data health report ─────────────────────────────────────────────────
$r = handle_get_data_health_report($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'health_report: success');
assert_true(isset($r['data']['total_active_properties']), 'health_report: has property count');
assert_true(isset($r['data']['total_owners']), 'health_report: has owner count');

// ── 33. Health report — non-superadmin denied ──────────────────────────────
$r = handle_get_data_health_report($pdo, [], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'health_report: non-superadmin denied');

// ── 34. System overview ────────────────────────────────────────────────────
$r = handle_get_system_overview($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'system_overview: success');
assert_true(isset($r['data']['tables']), 'system_overview: has tables');
assert_true(isset($r['data']['users_by_role']), 'system_overview: has user roles');

// ── 35. System overview — non-superadmin denied ────────────────────────────
$r = handle_get_system_overview($pdo, [], 2, 'treasurer', true);
assert_eq('error', $r['status'], 'system_overview: non-superadmin denied');

print_results();
