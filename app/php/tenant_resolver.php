<?php
declare(strict_types=1);

/**
 * tenant_resolver.php — Multi-tenant configuration resolver.
 *
 * Detects the current tenant from the HTTP_HOST subdomain, loads the
 * tenant-specific config from /etc/hoaph-saas/tenants/, and defines
 * tenant-scoped constants (TENANT_SLUG, TENANT_UPLOADS_DIR).
 *
 * Usage (replaces direct config.php loading):
 *   $cfg = require __DIR__ . '/tenant_resolver.php';
 *   // $cfg keys: db_host, db_name, db_user, db_pass, db_charset
 *
 * Caching: Uses define() constants to prevent double-resolution within
 * the same request. Multiple requires return the same result.
 */

// ─── Phase 1: Detect and validate tenant slug ──────────────────────────────
(function (): void {
    if (defined('TENANT_SLUG')) {
        return;
    }

    $host   = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '';
    $host   = strtolower(preg_replace('/:\d+$/', '', $host)); // strip port
    $slug   = '';
    $suffix = '.hoaph.site';

    // Extract slug from subdomain: {slug}.hoaph.site
    if (str_ends_with($host, $suffix)
        && $host !== 'hoaph.site'
        && $host !== 'www.hoaph.site'
    ) {
        $slug = substr($host, 0, -strlen($suffix));

        // Validate: slug must be lowercase alphanumeric + hyphens, 1-60 chars
        if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,58}[a-z0-9])?$/', $slug)) {
            $slug = '';
        }
    }

    if ($slug !== '') {
        // Tenant mode — config file uses underscores (slug uses hyphens)
        $db_slug     = str_replace('-', '_', $slug);
        $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';

        if (file_exists($config_file)) {
            define('TENANT_SLUG', $slug);
            define('TENANT_UPLOADS_DIR', '/var/www/hoaph-data/' . $slug . '/uploads');
        } else {
            // Config file not found — tenant deleted or not provisioned yet.
            // For API/AJAX requests (fetch with JSON Accept or CSRF header), a cross-origin
            // 302 redirect is blocked by CORS and surfaces as "Failed to fetch".
            // Return a machine-readable JSON response instead; the JS api() method
            // will perform a client-side redirect to the marketing site.
            $is_api_request = (
                (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
                || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
            );
            if ($is_api_request) {
                http_response_code(410);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'status'      => 'error',
                    'message'     => 'This account no longer exists.',
                    'redirect_to' => 'https://hoaph.site',
                ]);
                exit;
            }
            header('Location: https://hoaph.site', true, 302);
            exit;
        }
    } else {
        // Non-tenant access (main site, localhost, or direct IP)
        define('TENANT_SLUG', '');
        define('TENANT_UPLOADS_DIR', __DIR__ . '/../uploads');
    }
})();

// ─── Phase 2: Return the config array ──────────────────────────────────────
return (function (): array {
    if (TENANT_SLUG !== '') {
        $db_slug     = str_replace('-', '_', TENANT_SLUG);
        $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';
        return require $config_file;
    }

    // Fallback chain: config.local.php → config.php → dev defaults
    $local = __DIR__ . '/config.local.php';
    if (file_exists($local)) {
        return require $local;
    }

    $default = __DIR__ . '/config.php';
    if (file_exists($default)) {
        return require $default;
    }

    // Last resort — local development
    return [
        'db_host'    => 'localhost',
        'db_name'    => 'hoaph_demo_db',
        'db_user'    => 'root',
        'db_pass'    => '',
        'db_charset' => 'utf8mb4',
    ];
})();
