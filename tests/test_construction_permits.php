<?php
declare(strict_types=1);

/**
 * Construction Permits – regression tests.
 *
 * Covers the upload-path bug where files were saved to the shared codebase
 * directory instead of the tenant-specific uploads directory.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Load the module (only the helper functions are tested here) ──────────────

// Define TENANT_UPLOADS_DIR before loading the module so the helpers
// pick up the tenant-aware path (mirrors production bootstrap order).
if (!defined('TENANT_UPLOADS_DIR')) {
    define('TENANT_UPLOADS_DIR', '/var/www/hoaph-data/test-tenant/uploads');
}

require_once __DIR__ . '/../app/php/modules/construction_permits.php';

// ═════════════════════════════════════════════════════════════════════════════
echo "\n=== Construction Permits – Upload Path Regression ===\n\n";

// ── cp_uploads_root() must use TENANT_UPLOADS_DIR when defined ───────────────

assert_eq(
    '/var/www/hoaph-data/test-tenant/uploads',
    cp_uploads_root(),
    'cp_uploads_root() returns TENANT_UPLOADS_DIR when defined'
);

// Ensure it does NOT resolve to the codebase directory (the old bug).
assert_false(
    str_contains(cp_uploads_root(), '/var/www/hoaph-app') || str_contains(cp_uploads_root(), '/var/www/hoaph-demo'),
    'cp_uploads_root() must NOT point to the shared codebase directory'
);

// ── cp_resolve_file_path() strips the leading "uploads/" prefix ──────────────

assert_eq(
    '/var/www/hoaph-data/test-tenant/uploads/construction/4/doc.pdf',
    cp_resolve_file_path('uploads/construction/4/doc.pdf'),
    'cp_resolve_file_path strips uploads/ prefix from DB-stored path'
);

// Path without the uploads/ prefix should pass through unchanged.
assert_eq(
    '/var/www/hoaph-data/test-tenant/uploads/construction/4/doc.pdf',
    cp_resolve_file_path('construction/4/doc.pdf'),
    'cp_resolve_file_path handles path already without uploads/ prefix'
);

// Back-slash variant (Windows-style DB entry edge case).
assert_eq(
    '/var/www/hoaph-data/test-tenant/uploads/construction/4/doc.pdf',
    cp_resolve_file_path('uploads\\construction/4/doc.pdf'),
    'cp_resolve_file_path strips uploads\\ prefix (backslash variant)'
);

// ── Trailing-slash resilience ────────────────────────────────────────────────

// TENANT_UPLOADS_DIR may or may not have a trailing slash; cp_uploads_root()
// must normalise it so we never get double slashes in resolved paths.
$resolved = cp_resolve_file_path('uploads/construction/1/file.pdf');
assert_false(
    str_contains($resolved, '//'),
    'Resolved path contains no double slashes'
);

// ═════════════════════════════════════════════════════════════════════════════

print_results();
exit($tests_failed > 0 ? 1 : 0);
