<?php
declare(strict_types=1);

/**
 * CSRF Guard Middleware
 *
 * Validates the CSRF token on all non-GET requests. Compares the session
 * token against the X-CSRF-Token request header using constant-time
 * comparison to prevent timing attacks.
 *
 * Must be called after enforce_auth_gate() (session must be active).
 *
 * Used by: app/php/api.php
 */
function enforce_csrf_guard(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        return;
    }

    $csrf_token  = $_SESSION['csrf_token'] ?? '';
    $csrf_header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    if (!$csrf_token || !hash_equals($csrf_token, $csrf_header)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'CSRF token validation failed.']);
        exit;
    }
}
