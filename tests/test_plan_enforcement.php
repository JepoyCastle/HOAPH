<?php
declare(strict_types=1);

/**
 * Plan-gate honesty tests.
 *
 * HOA PH sells one Community plan. The old Starter / Professional / Enterprise
 * action matrix was a no-op (every known plan was unrestricted). These tests
 * lock that gate out of the runtime so marketing and code stay aligned.
 */

require_once __DIR__ . '/test_bootstrap.php';

$apiSrc     = file_get_contents(__DIR__ . '/../app/php/api.php');
$portalSrc  = file_get_contents(__DIR__ . '/../app/php/portal_api.php');
$guardSrc   = file_get_contents(__DIR__ . '/../app/php/guard_api.php');
$pricingSrc = file_get_contents(__DIR__ . '/../pricing.html');

assert_true(is_string($apiSrc) && $apiSrc !== '', 'api.php readable');
assert_false(str_contains($apiSrc, 'function get_action_plan_gate'), 'officer API has no plan-gate table');
assert_false(str_contains($apiSrc, '$unrestricted'), 'officer API has no unrestricted-plan no-op');
assert_false(str_contains($portalSrc, '$plan_levels'), 'portal API has no plan-level 403');
assert_false(str_contains($guardSrc, '$plan_levels'), 'guard API has no plan-level 403');

assert_contains('Community Plan', $pricingSrc, 'pricing page still sells Community');
assert_contains('Guard Gate Portal', $pricingSrc, 'Community copy includes Guard');
assert_contains('DHSUD', $pricingSrc, 'Community copy includes DHSUD');

echo "Plan-gate honesty checks passed.\n";
