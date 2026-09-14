<?php
declare(strict_types=1);
/**
 * tenant_resolver.php — Multi-tenant configuration resolver.
 *
 * Detects the current tenant from the HTTP_HOST subdomain, loads the
 * tenant-specific config from /etc/hoaph-saas/tenants/, and sets up
 * tenant-scoped upload paths.
 *
 * Usage (replaces direct config.php loading):
 *   $cfg = require __DIR__ . '/tenant_resolver.php';
 *   // $cfg['db_host'], $cfg['db_name'], etc. — same keys as config.php
 *   // TENANT_SLUG constant set globally
 *   // TENANT_UPLOADS_DIR constant set globally
 *
 * Caching: the resolved config is cached in a static variable so
 * multiple requires/calls within the same request return the same result.
 */

require_once __DIR__ . '/reserved_slugs.php';

(function () {
    // Prevent double-resolution in the same request
    if (defined('TENANT_SLUG')) {
        return;
    }

    $host   = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '';
    $host   = strtolower(preg_replace('/:\d+$/', '', $host)); // strip port
    $slug   = '';
    $suffix = '.hoaph.site';

    // Extract slug from subdomain: {slug}.hoaph.site
    if (str_ends_with($host, $suffix) && $host !== 'hoaph.site' && $host !== 'www.hoaph.site') {
        $slug = substr($host, 0, -strlen($suffix));
        // Validate: slug must be lowercase alphanumeric + hyphens only
        if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,58}[a-z0-9])?$/', $slug)) {
            $slug = '';
        }
        if ($slug !== '' && hoaph_is_reserved_tenant_slug($slug)) {
            header('Location: https://hoaph.site', true, 302);
            exit;
        }
    }

    if ($slug !== '') {
        // Tenant mode: load tenant-specific config
        // DB name uses underscores (slug uses hyphens)
        $db_slug     = str_replace('-', '_', $slug);
        $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';

        if (file_exists($config_file)) {
            define('TENANT_SLUG', $slug);
            define('TENANT_UPLOADS_DIR', '/var/www/hoaph-data/' . $slug . '/uploads');
        } else {
            // Config file not found — tenant deleted or not provisioned yet.
            // For API/XHR requests, return a JSON error (same-origin, avoids CORS failure).
            // For browser navigation, do a 302 redirect to the marketing site.
            $is_api_request = (
                isset($_SERVER['HTTP_X_REQUESTED_WITH']) ||
                (isset($_GET['action']) && $_GET['action'] !== '') ||
                str_contains($_SERVER['REQUEST_URI'] ?? '', '/php/api.php') ||
                str_contains($_SERVER['REQUEST_URI'] ?? '', '/php/portal_api.php') ||
                str_contains($_SERVER['REQUEST_URI'] ?? '', '/php/guard_api.php')
            );
            if ($is_api_request) {
                http_response_code(410);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success'  => false,
                    'error'    => 'This HOA account no longer exists.',
                    'redirect' => 'https://hoaph.site',
                ]);
                exit;
            }
            header('Location: https://hoaph.site', true, 302);
            exit;
        }
    } else {
        // Not a tenant subdomain (main site or localhost)
        define('TENANT_SLUG', '');
        define('TENANT_UPLOADS_DIR', __DIR__ . '/../uploads');
    }
})();

// Return the config array (same format as the old config.php)
return (function (): array {
    if (TENANT_SLUG !== '') {
        $db_slug = str_replace('-', '_', TENANT_SLUG);
        $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';
        return require $config_file;
    }

    // Fallback: original config.php for non-tenant access
    $local = __DIR__ . '/config.local.php';
    if (file_exists($local)) {
        return require $local;
    }
    // Development fallback
    return [
        'db_host'    => 'localhost',
        'db_name'    => 'hoaph_demo_db',
        'db_user'    => 'root',
        'db_pass'    => '',
        'db_charset' => 'utf8mb4',
    ];
})();
