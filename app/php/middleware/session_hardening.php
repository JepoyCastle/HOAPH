<?php
declare(strict_types=1);

/**
 * Session Hardening Middleware
 *
 * Configures all PHP session security settings and starts the session.
 * Must be called after security headers are sent, before session data is read.
 *
 * Used by: app/php/api.php
 */
function start_hardened_session(): void
{
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Strict');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        ini_set('session.cookie_secure', '1');
    }

    session_start();
}
