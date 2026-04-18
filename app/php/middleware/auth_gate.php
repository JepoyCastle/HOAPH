<?php
declare(strict_types=1);

/**
 * Authentication Gate Middleware
 *
 * Enforces that a valid session exists before processing the request.
 * Exits with HTTP 403 if the session is not authenticated.
 *
 * Must be called after session_start().
 *
 * Used by: app/php/api.php
 */
function enforce_auth_gate(): void
{
    if (!isset($_SESSION['user_id'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Authentication required.']);
        exit;
    }
}
