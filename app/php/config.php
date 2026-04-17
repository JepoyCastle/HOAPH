<?php
declare(strict_types=1);

/**
 * Default database configuration.
 *
 * This file is the fallback for local development and non-tenant (direct)
 * access. In multi-tenant mode, tenant_resolver.php loads credentials from
 * /etc/hoaph-saas/tenants/{slug}.php instead.
 *
 * SECURITY:
 *  - Block direct HTTP access via .htaccess
 *  - Never commit credentials to version control
 *  - In production, use a dedicated MySQL user with least-privilege grants
 */

return [
    'db_host'    => 'localhost',
    'db_name'    => 'hoaph_demo_db',
    'db_user'    => 'root',
    'db_pass'    => '',
    'db_charset' => 'utf8mb4',
];
