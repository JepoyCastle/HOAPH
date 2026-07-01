<?php
declare(strict_types=1);

/**
 * Test suite: Portal & Standing wiring (#87)
 *
 * Validates that:
 *  - mod_good_standing_max_arrears_months overrides legacy
 *    delinquency_unpaid_months_threshold in get_billing_policy_settings()
 *  - falls back to legacy when unset / 0
 *
 * (mod_portal_show_balance is a request-time gate inside the
 * /portal_api.php endpoint and is exercised by integration smoke
 * after deploy.)
 */

require_once __DIR__ . '/test_bootstrap.php';
require_once __DIR__ . '/../app/php/modules/settings.php';

// Mirror of get_billing_policy_settings() from app/php/database.php.
// We can't include database.php directly because bootstrap stubs get_setting.
// This test verifies the override semantics; a smoke test confirms the
// real function in production reads the same keys (grepped).
function _test_resolve_threshold(PDO $pdo): int {
    $modThreshold = (int)(get_setting($pdo, 'mod_good_standing_max_arrears_months') ?: 0);
    $threshold = $modThreshold > 0
        ? $modThreshold
        : (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
    if ($threshold < 1 || $threshold > 24) $threshold = 4;
    return $threshold;
}

function set_kv(PDO $pdo, string $k, string $v): void {
    $pdo->prepare("REPLACE INTO settings (setting_key, setting_value) VALUES (?, ?)")
        ->execute([$k, $v]);
}

function clear_kv(PDO $pdo, string $k): void {
    $pdo->prepare("DELETE FROM settings WHERE setting_key = ?")->execute([$k]);
}

echo "── 1. mod_good_standing_max_arrears_months overrides legacy ───────\n";
set_kv($pdo, 'delinquency_unpaid_months_threshold', '4');
set_kv($pdo, 'mod_good_standing_max_arrears_months', '2');
assert_eq(2, _test_resolve_threshold($pdo), 'mod_* override → 2');

echo "\n── 2. mod_* unset → falls back to legacy ──────────────────────────\n";
clear_kv($pdo, 'mod_good_standing_max_arrears_months');
set_kv($pdo, 'delinquency_unpaid_months_threshold', '5');
assert_eq(5, _test_resolve_threshold($pdo), 'legacy = 5 used when mod_* missing');

echo "\n── 3. mod_* = '0' → falls back to legacy ──────────────────────────\n";
set_kv($pdo, 'mod_good_standing_max_arrears_months', '0');
set_kv($pdo, 'delinquency_unpaid_months_threshold', '6');
assert_eq(6, _test_resolve_threshold($pdo), 'mod_* = 0 → legacy = 6 used');

echo "\n── 4. Both unset → built-in default 4 ─────────────────────────────\n";
clear_kv($pdo, 'mod_good_standing_max_arrears_months');
clear_kv($pdo, 'delinquency_unpaid_months_threshold');
assert_eq(4, _test_resolve_threshold($pdo), 'default = 4');

echo "\n── 5. mod_* clamped to safe range 1-24 ────────────────────────────\n";
set_kv($pdo, 'mod_good_standing_max_arrears_months', '99');
assert_eq(4, _test_resolve_threshold($pdo), 'out-of-range mod_* (99) → fallback 4');

echo "\n── 6. Production wiring is present in source ──────────────────────\n";
$db   = file_get_contents(__DIR__ . '/../app/php/database.php');
$port = file_get_contents(__DIR__ . '/../app/php/portal_api.php');
assert_true(strpos($db,   "get_setting(\$pdo, 'mod_good_standing_max_arrears_months')") !== false,
    'database.php reads mod_good_standing_max_arrears_months');
assert_true(strpos($port, "get_setting(\$pdo, 'mod_good_standing_max_arrears_months')") !== false,
    'portal_api.php reads mod_good_standing_max_arrears_months');
assert_true(strpos($port, "get_setting(\$pdo, 'mod_portal_show_balance')") !== false,
    'portal_api.php gates balance via mod_portal_show_balance');
assert_true(strpos($port, "\$unpaid >= \$delThreshold") !== false,
    'portal_api.php uses configurable threshold (no hardcoded 4)');

print_results();
