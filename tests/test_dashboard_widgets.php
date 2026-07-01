<?php
declare(strict_types=1);

/**
 * tests/test_dashboard_widgets.php
 *
 * Covers the dashboard layout persistence handler.
 */

require_once __DIR__ . '/test_bootstrap.php';

$pdo->exec("CREATE TABLE IF NOT EXISTS user_dashboard_layouts (
    user_id INT NOT NULL PRIMARY KEY,
    layout_json TEXT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

require_once dirname(__DIR__) . '/app/php/modules/dashboard_widgets.php';

echo "── Dashboard Designer: catalog ─────────────────────────────────────\n";

$res = handle_list_dashboard_widgets($pdo, [], 1, 'admin', true);
assert_eq('success', $res['status'], 'list catalog success');
assert_true(in_array('kpi_collections', $res['data']['widgets'], true), 'catalog includes kpi_collections');
assert_true(in_array('col-md-6', $res['data']['sizes'], true), 'sizes include col-md-6');

echo "\n── Dashboard Designer: empty layout ────────────────────────────────\n";

$res = handle_get_dashboard_layout($pdo, [], 1, 'admin', true);
assert_eq('success', $res['status'], 'get empty layout success');
assert_eq([], $res['data']['layout'], 'empty layout returns []');

echo "\n── Dashboard Designer: save + reload ───────────────────────────────\n";

$layout = [
    ['key' => 'kpi_collections', 'size' => 'col-md-6'],
    ['key' => 'recent_payments', 'size' => 'col-md-6'],
    ['key' => 'cashflow_chart',  'size' => 'col-12'],
];
$res = handle_save_dashboard_layout($pdo, ['layout' => $layout], 1, 'admin', true);
assert_eq('success', $res['status'], 'save layout success');
assert_eq(3, count($res['data']['layout']), 'returns 3 widgets');

$res = handle_get_dashboard_layout($pdo, [], 1, 'admin', true);
assert_eq(3, count($res['data']['layout']), 'persisted 3 widgets');
assert_eq('kpi_collections', $res['data']['layout'][0]['key'], 'order preserved');

echo "\n── Dashboard Designer: validation ──────────────────────────────────\n";

$res = handle_save_dashboard_layout($pdo, ['layout' => 'not-an-array'], 1, 'admin', true);
assert_eq('error', $res['status'], 'non-array layout rejected');

$res = handle_save_dashboard_layout($pdo, ['layout' => [['key' => 'evil_widget']]], 1, 'admin', true);
assert_eq('error', $res['status'], 'unknown widget rejected');

$res = handle_save_dashboard_layout($pdo, ['layout' => [['key' => 'BAD KEY!']]], 1, 'admin', true);
assert_eq('error', $res['status'], 'invalid key chars rejected');

// Invalid size silently coerces to default — verify
$res = handle_save_dashboard_layout($pdo, ['layout' => [['key' => 'kpi_arrears', 'size' => 'col-bogus']]], 1, 'admin', true);
assert_eq('success', $res['status'], 'invalid size coerced ok');
assert_eq('col-md-6', $res['data']['layout'][0]['size'], 'invalid size → col-md-6');

// Cap test
$tooMany = [];
for ($i = 0; $i < 30; $i++) { $tooMany[] = ['key' => 'kpi_collections']; }
$res = handle_save_dashboard_layout($pdo, ['layout' => $tooMany], 1, 'admin', true);
assert_eq('error', $res['status'], 'over 24 widgets rejected');

echo "\n── Dashboard Designer: reset + permission ──────────────────────────\n";

$res = handle_reset_dashboard_layout($pdo, [], 1, 'admin', true);
assert_eq('success', $res['status'], 'reset success');
$res = handle_get_dashboard_layout($pdo, [], 1, 'admin', true);
assert_eq([], $res['data']['layout'], 'layout empty after reset');

try {
    handle_save_dashboard_layout($pdo, ['layout' => []], 1, 'admin', false);
    assert_true(false, 'expected exception when granted=false');
} catch (Throwable $e) {
    assert_true(str_contains($e->getMessage(), 'Permission'), 'permission throw');
}

print_results();
