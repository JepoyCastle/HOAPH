<?php
declare(strict_types=1);

/**
 * guardportal/index.php — Tenant-gated entrypoint for the Guard Portal SPA.
 */
require_once __DIR__ . '/../php/tenant_resolver.php';

$html = (string)file_get_contents(__DIR__ . '/index.html');
$jsPath = __DIR__ . '/js/guard-app.js';
$jsVer  = is_file($jsPath) ? (string)filemtime($jsPath) : (string)time();
$html = preg_replace('/(guard-app\.js\?v=)[^"\']+/', '${1}' . $jsVer, $html) ?? $html;
$html = preg_replace('/(guard\.css\?v=)[^"\']+/', '${1}' . $jsVer, $html) ?? $html;

header('Content-Type: text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; font-src 'self' data: https://cdn.jsdelivr.net https://fonts.gstatic.com; img-src 'self' data: blob:; connect-src 'self'; frame-src 'self' blob:; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
echo $html;
