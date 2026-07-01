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
// Inject a deterministic cache-bust token derived from the mtime of
// `js/app.js` so every deploy invalidates the SPA bundle automatically
// without needing a manual version bump in index.html.
$html = (string)file_get_contents(__DIR__ . '/index.html');
$appJsPath = __DIR__ . '/js/app.js';
$appJsVer  = is_file($appJsPath) ? (string)filemtime($appJsPath) : (string)time();
$html = str_replace('__APP_JS_VER__', $appJsVer, $html);
header('Content-Type: text/html; charset=UTF-8');

// Content-Security-Policy (Report-Only) — OBSERVE ONLY on the SPA document.
// This is the header that actually governs script/style/CDN loading for the
// app shell; the JSON API controllers carry the same baseline for parity.
// It only reports (logs to the browser console) — nothing is blocked. Sources
// reflect real usage: Chart.js/xlsx (cdnjs), TinyMCE/signature_pad/qrcode
// (jsdelivr), inline styles + inline onclick handlers, data:/blob: images,
// same-origin XHR. Promote to `Content-Security-Policy` once reports are clean.
header("Content-Security-Policy-Report-Only: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data: blob: https://cdn.jsdelivr.net; font-src 'self' data: https://cdn.jsdelivr.net; connect-src 'self'; frame-src 'self' blob:; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");

echo $html;
