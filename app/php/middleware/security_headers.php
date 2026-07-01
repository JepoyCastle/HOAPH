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

    // Content-Security-Policy (Report-Only) — OBSERVE ONLY, does not block.
    // Reflects the SPA's current runtime: CDN libs (Chart.js/xlsx on cdnjs;
    // TinyMCE/signature_pad/qrcode-generator on jsdelivr), heavy inline styles
    // and inline onclick handlers, data:/blob: images, and same-origin XHR.
    // Violations log to the browser console; nothing is enforced. When the
    // console stays clean, promote this to `Content-Security-Policy`.
    header("Content-Security-Policy-Report-Only: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data: blob: https://cdn.jsdelivr.net; font-src 'self' data: https://cdn.jsdelivr.net; connect-src 'self'; frame-src 'self' blob:; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
    header('Cache-Control: no-store, no-cache, must-revalidate, private');

    // HSTS — only over HTTPS (sending it over plain HTTP is invalid and ignored).
    // Tells browsers to use HTTPS for this host + subdomains for 1 year.
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    header_remove('X-Powered-By');
}
