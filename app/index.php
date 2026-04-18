<?php
declare(strict_types=1);

/**
 * index.php — Tenant-gated entrypoint for the HOA SPA.
 *
 * Runs the tenant resolver before serving the SPA HTML. If the subdomain
 * belongs to a deleted or non-existent tenant, tenant_resolver.php will
 * issue a 302 redirect to hoaph.site and exit — the HTML is never served.
 */
require_once __DIR__ . '/php/tenant_resolver.php';

// Tenant is valid (or we're on the main site). Serve the app shell.
readfile(__DIR__ . '/index.html');
