<?php
/**
 * Unit tests for app/php/modules/dashboard.php
 *
 * Covers: get_dashboard_data, get_overdue_summary, get_billing_cron_status,
 *         get_reminder_history, get_onboarding_progress, dismiss_onboarding,
 *         get_dashboard_widgets
 *
 * NOTE: handle_get_notifications is skipped because it queries 15+ tables
 *       with very complex try-catch blocks — would require massive schema
 *       patching for minimal regression value.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ──────────────────────────────────────────────────────────
echo "=== PATCH: properties schema ===\n";
$prop_cols = [
    'membership_fee_paid'      => "TINYINT(1) DEFAULT 0",
    'membership_fee_paid_date' => "DATE DEFAULT NULL",
    'consolidated_with_id'     => "INT DEFAULT NULL",
    'buyers_acceptance_date'   => "DATE DEFAULT NULL",
    'model'                    => "VARCHAR(100) DEFAULT NULL",
    'move_in_date'             => "DATE DEFAULT NULL",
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

echo "=== PATCH: maintenance_requests schema ===\n";
$mr_cols = [
    'reported_by'         => "INT DEFAULT NULL",
    'resolved_at'         => "DATETIME DEFAULT NULL",
    'due_date'            => "DATE DEFAULT NULL",
    'satisfaction_rating' => "TINYINT DEFAULT NULL",
];
foreach ($mr_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM maintenance_requests LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE maintenance_requests ADD COLUMN {$col} {$def}");
        echo "  Added maintenance_requests.{$col}\n";
    }
}

echo "=== PATCH: auxiliary tables ===\n";
// collection_tracking table (needed by widgets)
$pdo->exec("CREATE TABLE IF NOT EXISTS collection_tracking (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    next_follow_up_date DATE DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// tenant_tracking table (needed by widgets)
$pdo->exec("CREATE TABLE IF NOT EXISTS tenant_tracking (
    id INT AUTO_INCREMENT PRIMARY KEY,
    property_id INT NOT NULL,
    tenant_name VARCHAR(255) DEFAULT NULL,
    move_in_date DATE DEFAULT NULL,
    move_out_date DATE DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Patch overdue_flags for missing columns
$of_cols = [
    'unpaid_months' => "INT DEFAULT 0",
    'balance'       => "DECIMAL(12,2) DEFAULT 0",
    'cleared_at'    => "DATETIME DEFAULT NULL",
];
foreach ($of_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM overdue_flags LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE overdue_flags ADD COLUMN {$col} {$def}");
        echo "  Added overdue_flags.{$col}\n";
    }
}

// Patch overdue_reminders for missing columns
$or_cols = [
    'reminder_type' => "VARCHAR(50) DEFAULT 'email'",
];
foreach ($or_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM overdue_reminders LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE overdue_reminders ADD COLUMN {$col} {$def}");
        echo "  Added overdue_reminders.{$col}\n";
    }
}

// Patch cron_log for missing columns
$cl_cols = [
    'started_at'  => "DATETIME DEFAULT NULL",
    'finished_at' => "DATETIME DEFAULT NULL",
];
foreach ($cl_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM cron_log LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE cron_log ADD COLUMN {$col} {$def}");
        echo "  Added cron_log.{$col}\n";
    }
}

// Patch system_log for missing columns
$sl_cols = [
    'log_key'   => "VARCHAR(100) DEFAULT NULL",
    'log_value' => "TEXT DEFAULT NULL",
];
foreach ($sl_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM system_log LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE system_log ADD COLUMN {$col} {$def}");
        echo "  Added system_log.{$col}\n";
    }
}

// products_services patches
echo "=== PATCH: products_services schema ===\n";
$ps_cols = [
    'code'         => "VARCHAR(50) DEFAULT NULL",
    'unit_amount'  => "DECIMAL(12,2) DEFAULT 0",
];
foreach ($ps_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM products_services LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE products_services ADD COLUMN {$col} {$def}");
        echo "  Added products_services.{$col}\n";
    }
}

// Seed some expenses for dashboard data
$pdo->exec("INSERT INTO expenses (description, amount, category, expense_date, status)
            VALUES ('Office supplies', 500, 'Admin', '2025-01-15', 'active'),
                   ('Guard salary', 15000, 'Security', '2025-01-20', 'active')");

// Seed overdue_flags
$pdo->exec("INSERT INTO overdue_flags (property_id, unpaid_months, balance)
            VALUES (1, 5, 3200.00), (2, 3, 1920.00)");

// Seed cron_log
$pdo->exec("INSERT INTO cron_log (job_name, started_at, finished_at, status)
            VALUES ('billing_cron', '2025-01-01 00:05:00', '2025-01-01 00:05:30', 'success')");

// Seed system_log
$pdo->exec("INSERT INTO system_log (log_key, log_value) VALUES ('last_arrears_generation', '2025-01-01')");

// Seed overdue_reminders
$pdo->exec("INSERT INTO overdue_reminders (property_id, sent_at, reminder_type)
            VALUES (1, NOW(), 'email'), (2, NOW(), 'email')");

// Set buyer acceptance for property 1
$pdo->exec("UPDATE properties SET buyers_acceptance_date = '2024-01-01' WHERE id = 1");

require_once __DIR__ . '/../app/php/modules/dashboard.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get dashboard data ──────────────────────────────────────────────────
$_GET = ['month' => '1', 'year' => '2025'];
$r = handle_get_dashboard_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'dashboard_data: status');
assert_true(isset($r['data']['total_monthly_collection']), 'dashboard_data: has collection');
assert_true(isset($r['data']['total_monthly_expenses']), 'dashboard_data: has expenses');
assert_true(isset($r['data']['total_properties']), 'dashboard_data: has properties');
assert_true(isset($r['data']['trend_data']), 'dashboard_data: has trend');
assert_eq(6, count($r['data']['trend_data']), 'dashboard_data: 6-month trend');
reset_get();

// ── 2. Dashboard data — default month (current) ────────────────────────────
$_GET = [];
$r = handle_get_dashboard_data($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'dashboard_data: default month');
reset_get();

// ── 3. Dashboard data — contains standing counts ───────────────────────────
$_GET = ['month' => '1', 'year' => '2025'];
$r = handle_get_dashboard_data($pdo, [], 1, 'superadmin', true);
assert_true(isset($r['data']['property_standing_counts']), 'dashboard_data: standing counts');
assert_true(is_array($r['data']['property_standing_counts']), 'dashboard_data: standing is array');
reset_get();

// ── 4. Dashboard data — collection breakdown ───────────────────────────────
$_GET = ['month' => '1', 'year' => '2025'];
$r = handle_get_dashboard_data($pdo, [], 1, 'superadmin', true);
assert_true(is_array($r['data']['collections_by_type']), 'dashboard_data: collections_by_type');
assert_true(is_array($r['data']['daily_collections']), 'dashboard_data: daily_collections');
reset_get();

// ── 5. Get overdue summary ─────────────────────────────────────────────────
$r = handle_get_overdue_summary($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'overdue_summary: status');
assert_true(count($r['data']) >= 2, 'overdue_summary: has flags');

// ── 6. Get billing cron status ─────────────────────────────────────────────
$r = handle_get_billing_cron_status($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'cron_status: status');
assert_true(!empty($r['data']['last_cron_run']), 'cron_status: has last_cron_run');
assert_eq('2025-01-01', $r['data']['last_arrears_generation'], 'cron_status: arrears gen date');
assert_eq(2, $r['data']['active_overdue_flags'], 'cron_status: active flags');
assert_true(isset($r['data']['settings']), 'cron_status: has settings');

// ── 7. Get reminder history ────────────────────────────────────────────────
$_GET = [];
$r = handle_get_reminder_history($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'reminders: status');
assert_true($r['total'] >= 2, 'reminders: has records');
assert_eq(1, $r['page'], 'reminders: page 1');
assert_eq(50, $r['per_page'], 'reminders: per_page');
reset_get();

// ── 8. Reminder history — pagination ───────────────────────────────────────
$_GET = ['page' => '2'];
$r = handle_get_reminder_history($pdo, [], 1, 'superadmin', true);
assert_eq(2, $r['page'], 'reminders: page 2');
assert_eq(0, count($r['data']), 'reminders: page 2 empty');
reset_get();

// ── 9. Get onboarding progress ─────────────────────────────────────────────
$r = handle_get_onboarding_progress($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'onboarding: status');
assert_true(isset($r['data']['steps']), 'onboarding: has steps');
assert_true(count($r['data']['steps']) >= 5, 'onboarding: >= 5 steps');
assert_true(isset($r['data']['completed']), 'onboarding: has completed');
assert_true(isset($r['data']['total']), 'onboarding: has total');
assert_false($r['data']['dismissed'], 'onboarding: not dismissed');

// ── 10. Onboarding — payments step done ─────────────────────────────────────
// We have seeded payments, so payments step should be done
$steps = array_column($r['data']['steps'], 'done', 'key');
assert_true($steps['payments'] ?? false, 'onboarding: payments step done');

// ── 11. Dismiss onboarding ─────────────────────────────────────────────────
$r = handle_dismiss_onboarding($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'dismiss: success');

// Verify dismissed
$r2 = handle_get_onboarding_progress($pdo, [], 1, 'superadmin', true);
assert_true($r2['data']['dismissed'], 'dismiss: verified');

// ── 12. Get dashboard widgets ──────────────────────────────────────────────
// Seed some data for widgets
$pdo->exec("INSERT INTO maintenance_requests (property_id, title, status) VALUES (1, 'Widget test', 'open')");
$pdo->exec("INSERT INTO fines (property_id, amount, status) VALUES (1, 500, 'pending')");

$r = handle_get_dashboard_widgets($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'widgets: status');
assert_true(isset($r['data']['maintenance']), 'widgets: has maintenance');
assert_true($r['data']['maintenance']['open'] >= 1, 'widgets: maintenance open');
assert_true(isset($r['data']['upcoming_bookings']), 'widgets: has bookings');
assert_true(isset($r['data']['pending_fines']), 'widgets: has fines');
assert_true($r['data']['pending_fines']['count'] >= 1, 'widgets: fines count');
assert_true(isset($r['data']['followups_due']), 'widgets: has followups');
assert_true(isset($r['data']['unresolved_violations']), 'widgets: has violations');
assert_true(isset($r['data']['active_tenants']), 'widgets: has tenants');

print_results();
