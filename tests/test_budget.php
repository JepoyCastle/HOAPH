<?php
declare(strict_types=1);

/**
 * Test suite: Budget — CRUD, Validation, Upsert logic.
 *
 * Run: cd c:\xampp\htdocs\hoaph && php tests\test_budget.php
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema Patches ───────────────────────────────────────────────────────────
// Module uses 'year' column, but bootstrap has 'fiscal_year'. Align the schema.
echo "=== PATCH: Fixing budget table schema ===\n";
$cols = $pdo->query("SHOW COLUMNS FROM budget LIKE 'year'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE budget CHANGE fiscal_year year INT NOT NULL");
}
$cols = $pdo->query("SHOW COLUMNS FROM budget LIKE 'budgeted_amount'")->fetchAll();
if (empty($cols)) {
    $pdo->exec("ALTER TABLE budget CHANGE amount budgeted_amount DECIMAL(12,2) NOT NULL DEFAULT 0");
}
// Fix unique key for upsert
try {
    $pdo->exec("ALTER TABLE budget DROP INDEX idx_budget_year_cat");
} catch (\Exception $e) { /* ignore */ }
try {
    $pdo->exec("ALTER TABLE budget ADD UNIQUE KEY idx_budget_year_cat (year, category)");
} catch (\Exception $e) { /* ignore */ }
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/budget.php';

$ADMIN = 1;
$VIEWER = 3;

function reset_budget(PDO $pdo): void {
    $pdo->exec("DELETE FROM budget");
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. NOTE: Permission gating is handled by API router (action_permission_map).
// ═══════════════════════════════════════════════════════════════════════════════

// ═══════════════════════════════════════════════════════════════════════════════
// 2. CRUD – HAPPY PATH
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 2. CRUD – Happy Path ────────────────────────────────────────\n";

reset_budget($pdo);

// Create
$r = handle_save_budget($pdo, [
    'year'            => 2026,
    'category'        => 'Security',
    'budgeted_amount' => '50000',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create budget item');

// Read
$_GET['year'] = '2026';
$r = handle_get_budgets($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get budgets');
assert_true(count($r['data']) >= 1, 'At least 1 budget item');
assert_eq('Security', $r['data'][0]['category'], 'Category matches');
$budget_id = (int)$r['data'][0]['id'];
reset_get();

// Update by ID
$r = handle_save_budget($pdo, [
    'id'              => $budget_id,
    'year'            => 2026,
    'category'        => 'Security',
    'budgeted_amount' => '60000',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Update budget item');

// Verify update
$_GET['year'] = '2026';
$r = handle_get_budgets($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('60000.00', number_format((float)$r['data'][0]['budgeted_amount'], 2, '.', ''), 'Amount updated to 60000');
reset_get();

// Delete
$r = handle_delete_budget($pdo, ['id' => $budget_id], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete budget item');

$_GET['year'] = '2026';
$r = handle_get_budgets($pdo, [], $ADMIN, 'superadmin', true);
assert_eq(0, count($r['data']), 'No budget items after delete');
reset_get();

// ═══════════════════════════════════════════════════════════════════════════════
// 3. UPSERT (INSERT ON DUPLICATE KEY)
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 3. Upsert Logic ─────────────────────────────────────────────\n";

$r = handle_save_budget($pdo, [
    'year'            => 2026,
    'category'        => 'Landscaping',
    'budgeted_amount' => '20000',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Create Landscaping budget');

// Same year+category without ID → upsert
$r = handle_save_budget($pdo, [
    'year'            => 2026,
    'category'        => 'Landscaping',
    'budgeted_amount' => '25000',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Upsert same year+category');

// ═══════════════════════════════════════════════════════════════════════════════
// 4. VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
echo "\n── 4. Validation ───────────────────────────────────────────────\n";

// Missing required fields
$r = handle_save_budget($pdo, ['year' => 2026], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Missing category fails');

// Invalid ID for delete
$r = handle_delete_budget($pdo, ['id' => 0], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Delete with id=0 fails');

// Amount with commas (should be stripped)
$r = handle_save_budget($pdo, [
    'year'            => 2026,
    'category'        => 'Maintenance',
    'budgeted_amount' => '100,000',
], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Amount with commas accepted');
