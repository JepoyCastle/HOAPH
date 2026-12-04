<?php
declare(strict_types=1);

/**
 * tests/helpers/resolver_probe.php: runs the REAL tenant resolver the way one web request would and
 * reports what it did. Used by tests/test_tenant_resolver_lock.php, one process per request, because
 * the resolver calls exit() when it locks a tenant out.
 *
 * Environment: PROBE_HOST, PROBE_SCRIPT (SCRIPT_NAME), PROBE_ACCEPT (optional).
 * Output: either "OPEN" or the page/JSON the resolver printed, then "[HTTP <code>]".
 */

$_SERVER['HTTP_HOST']   = (string) getenv('PROBE_HOST');
$_SERVER['SCRIPT_NAME'] = (string) getenv('PROBE_SCRIPT');
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
if ((string) getenv('PROBE_ACCEPT') !== '') {
    $_SERVER['HTTP_ACCEPT'] = (string) getenv('PROBE_ACCEPT');
}
date_default_timezone_set('Asia/Manila');

register_shutdown_function(static function (): void {
    $code = http_response_code();
    echo "\n[HTTP " . ($code === false ? 200 : $code) . ']';
});

$cfg = require __DIR__ . '/../../app/php/tenant_resolver.php';
echo 'OPEN slug=' . TENANT_SLUG;
