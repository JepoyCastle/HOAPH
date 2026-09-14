<?php
declare(strict_types=1);

/**
 * Hostnames that must never become a tenant slug on *.hoaph.site.
 * Keep in sync with app/php/reserved_slugs.php and deploy/apache/hoaph-wildcard*.conf.
 */
function hoaph_reserved_tenant_slugs(): array
{
    return [
        'www', 'admin', 'demo', 'mail', 'email', 'smtp',
        'api', 'app', 'ftp', 'ns', 'ns1', 'ns2',
        'cdn', 'static', 'assets', 'status',
        'portal', 'guard', 'guardportal', 'dev', 'beta',
        'wildcard', 'catchall',
    ];
}

function hoaph_is_reserved_tenant_slug(string $slug): bool
{
    return in_array(strtolower($slug), hoaph_reserved_tenant_slugs(), true);
}
