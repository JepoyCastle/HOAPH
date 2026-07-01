<?php
declare(strict_types=1);

/**
 * tests/test_pwa.php
 *
 * Static validation for PWA assets:
 *   - manifest.json parses, has required fields and tenant-safe scope.
 *   - sw.js exists, declares strategies for static + API + SSE bypass.
 *   - app.js declares the IndexedDB offline queue + replay hooks.
 */

require_once __DIR__ . '/test_bootstrap.php';

$root = dirname(__DIR__);

echo "── PWA: manifest.json ──────────────────────────────────────────────\n";

$manifestPath = $root . '/app/manifest.json';
assert_true(is_file($manifestPath), 'manifest.json exists');
$manifest = json_decode((string)file_get_contents($manifestPath), true);
assert_true(is_array($manifest), 'manifest.json parses as JSON');
assert_eq('La Belle HOA Management', $manifest['name'] ?? null, 'manifest name set');
assert_eq('standalone', $manifest['display'] ?? null, 'display=standalone');
assert_eq('/app/', $manifest['start_url'] ?? null, 'start_url scoped to /app/');
assert_eq('/app/', $manifest['scope'] ?? null, 'scope locked to /app/');
assert_true(!empty($manifest['theme_color']), 'theme_color set');
assert_true(is_array($manifest['icons'] ?? null) && count($manifest['icons']) >= 1, 'icons declared');

echo "\n── PWA: sw.js ──────────────────────────────────────────────────────\n";

$swPath = $root . '/app/sw.js';
assert_true(is_file($swPath), 'sw.js exists');
$sw = (string)file_get_contents($swPath);
assert_true(str_contains($sw, "addEventListener('install'"), 'install handler declared');
assert_true(str_contains($sw, "addEventListener('activate'"), 'activate handler declared');
assert_true(str_contains($sw, "addEventListener('fetch'"), 'fetch handler declared');
assert_true(str_contains($sw, 'self.skipWaiting'), 'sw calls skipWaiting on install');
assert_true(str_contains($sw, 'clients.claim'), 'sw calls clients.claim on activate');
assert_true(str_contains($sw, "/sse.php"), 'sw bypasses SSE stream');
assert_true(str_contains($sw, "isApiRequest") && str_contains($sw, 'network-first') !== str_contains($sw, '__never__'),
    'sw distinguishes API requests');
assert_true(str_contains($sw, "STATIC_CACHE") && str_contains($sw, 'RUNTIME_CACHE'),
    'sw separates static and runtime caches');

echo "\n── PWA: app.js offline queue ───────────────────────────────────────\n";

$appJs = (string)file_get_contents($root . '/app/js/app.js');
assert_true(str_contains($appJs, '_openOfflineDb'), 'IndexedDB helper present');
assert_true(str_contains($appJs, "indexedDB.open('hoaph_offline_queue'"), 'queue DB opened');
assert_true(str_contains($appJs, "_enqueueOffline"), 'enqueue helper present');
assert_true(str_contains($appJs, "_replayOfflineQueue"), 'replay helper present');
assert_true(str_contains($appJs, "_registerServiceWorker"), 'sw registration helper present');
assert_true(str_contains($appJs, "navigator.onLine === false"), 'api() guards on offline state');
assert_true(str_contains($appJs, "queued: true"), 'api() returns queued sentinel');

echo "\n── PWA: index.html wiring ──────────────────────────────────────────\n";

$idx = (string)file_get_contents($root . '/app/index.html');
assert_true(str_contains($idx, 'rel="manifest"'), 'manifest link injected');
assert_true(str_contains($idx, 'theme-color'), 'theme-color meta present');

print_results();
