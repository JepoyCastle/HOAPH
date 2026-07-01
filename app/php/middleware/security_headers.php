<?php
declare(strict_types=1);

/**
 * Security Headers Middleware
 *
 * Emits all required HTTP security response headers.
 * Must be called before any output is sent.
 *
 * Used by: app/php/api.php, saas/php/api.php, admin/php/api.php
 */
function apply_security_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');

    // HSTS — only over HTTPS (sending it over plain HTTP is invalid and ignored).
    // Tells browsers to use HTTPS for this host + subdomains for 1 year.
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    header_remove('X-Powered-By');
}
