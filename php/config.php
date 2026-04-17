<?php
declare(strict_types=1);
/**
 * SaaS config loader.
 * Reads credentials from /etc/hoaph-saas/config.php (outside webroot).
 */
$cfg_path = '/etc/hoaph-saas/config.php';
if (!file_exists($cfg_path)) {
    http_response_code(500);
    error_log('SaaS config file not found: ' . $cfg_path);
    exit(json_encode(['status' => 'error', 'message' => 'Server configuration error.']));
}
return require $cfg_path;
