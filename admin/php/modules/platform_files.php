<?php
declare(strict_types=1);
/**
 * Platform Admin — File Browser
 *
 * Safely browse whitelisted VPS directories and read text file contents.
 */

/** Whitelisted base paths for browsing. */
define('PLATFORM_BROWSE_PATHS', [
    '/var/www/hoaph/',
    '/var/www/hoaph-demo/',
    '/var/www/hoaph-data/',
    '/etc/hoaph-saas/',
    '/opt/hoaph-saas/',
]);

/** Max file size for reading (500 KB). */
define('PLATFORM_MAX_READ_SIZE', 512000);

/** File extensions considered safe to read as text. */
define('PLATFORM_TEXT_EXTENSIONS', [
    'js', 'css', 'html', 'htm', 'json', 'xml', 'yaml', 'yml', 'md', 'txt',
    'sql', 'csv', 'tpl', 'twig',
    // NOTE: .sh/.bash intentionally excluded — may contain credentials
]);

/** Filenames blocked from reading regardless of extension. */
define('PLATFORM_BLOCKED_FILENAMES', [
    '.env', '.env.local', '.env.production', '.env.staging', '.htpasswd',
    'config.php', '.my.cnf', 'id_rsa', 'id_ed25519',
]);

/**
 * Validate that a requested path is within whitelisted directories.
 *
 * @param string $path The requested path
 * @return string|null Resolved real path, or null if disallowed
 */
function validate_browse_path(string $path): ?string
{
    // Normalize: resolve relative segments
    $real = realpath($path);
    if ($real === false) {
        return null;
    }

    // Append trailing slash for directory comparison
    $check = $real;
    if (is_dir($real)) {
        $check = rtrim($real, '/') . '/';
    }

    foreach (PLATFORM_BROWSE_PATHS as $allowed) {
        $allowed_real = realpath(rtrim($allowed, '/'));
        if ($allowed_real === false) {
            continue;
        }
        $allowed_prefix = rtrim($allowed_real, '/') . '/';
        // Allow exact match to base dir or anything under it
        if ($check === $allowed_prefix || strpos($check, $allowed_prefix) === 0
            || $real === rtrim($allowed_real, '/')) {
            return $real;
        }
    }

    return null;
}

/**
 * List directory contents.
 *
 * @param array $data {path: string}
 * @return array{status: string, data?: array, message?: string}
 */
function handle_browse_files(array $data): array
{
    $path = trim($data['path'] ?? '');
    if ($path === '') {
        // Return list of whitelisted base directories
        $roots = [];
        foreach (PLATFORM_BROWSE_PATHS as $base) {
            $real = realpath(rtrim($base, '/'));
            if ($real !== false && is_dir($real)) {
                // Use parent/basename so paths with the same basename are distinguishable
                // e.g. /etc/hoaph-saas → "etc/hoaph-saas", /opt/hoaph-saas → "opt/hoaph-saas"
                $parent = basename(dirname($real));
                $label  = $parent . '/' . basename($real);
                $roots[] = [
                    'name' => $label,
                    'path' => $real,
                    'type' => 'dir',
                ];
            }
        }
        return ['status' => 'success', 'data' => ['path' => '/', 'items' => $roots]];
    }

    $real = validate_browse_path($path);
    if ($real === null) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Access denied to this path.'];
    }

    if (!is_dir($real)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Path is not a directory.'];
    }

    $items = [];
    $entries = @scandir($real);
    if ($entries === false) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Cannot read directory.'];
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $real . DIRECTORY_SEPARATOR . $entry;
        $is_dir = is_dir($full);
        $item = [
            'name' => $entry,
            'path' => $full,
            'type' => $is_dir ? 'dir' : 'file',
        ];
        if (!$is_dir) {
            $item['size']     = filesize($full) ?: 0;
            $item['modified'] = date('Y-m-d H:i:s', filemtime($full) ?: 0);
            $item['ext']      = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        }
        $items[] = $item;
    }

    // Sort: dirs first, then files, alphabetical
    usort($items, function ($a, $b) {
        if ($a['type'] !== $b['type']) {
            return $a['type'] === 'dir' ? -1 : 1;
        }
        return strcasecmp($a['name'], $b['name']);
    });

    return [
        'status' => 'success',
        'data'   => [
            'path'   => $real,
            'parent' => dirname($real),
            'items'  => $items,
        ],
    ];
}

/**
 * Read a text file's contents.
 *
 * @param array $data {path: string}
 * @return array{status: string, data?: array, message?: string}
 */
function handle_read_file(array $data): array
{
    $path = trim($data['path'] ?? '');
    if ($path === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Path is required.'];
    }

    $real = validate_browse_path($path);
    if ($real === null) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Access denied to this path.'];
    }

    if (!is_file($real)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Path is not a file.'];
    }

    // Block known sensitive filenames
    if (in_array(basename($real), PLATFORM_BLOCKED_FILENAMES, true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'This file contains sensitive data and cannot be read.'];
    }

    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    if (!in_array($ext, PLATFORM_TEXT_EXTENSIONS, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot read binary files. Allowed: ' . implode(', ', PLATFORM_TEXT_EXTENSIONS)];
    }

    $size = filesize($real);
    if ($size > PLATFORM_MAX_READ_SIZE) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'File too large (' . round($size / 1024) . ' KB). Max: ' . round(PLATFORM_MAX_READ_SIZE / 1024) . ' KB.'];
    }

    $content = file_get_contents($real);
    if ($content === false) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to read file.'];
    }

    return [
        'status' => 'success',
        'data'   => [
            'path'     => $real,
            'name'     => basename($real),
            'ext'      => $ext,
            'size'     => $size,
            'modified' => date('Y-m-d H:i:s', filemtime($real) ?: 0),
            'content'  => $content,
        ],
    ];
}
