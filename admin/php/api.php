<?php
declare(strict_types=1);
/**
 * Platform Admin API — admin.hoaph.site/php/api.php
 *
 * Routes all platform admin actions: tenant management, file browsing, stats.
 * Auth: saas_users with is_platform_admin=1.
 */

// ── Security headers ────────────────────────────────────────────────────────
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('X-Powered-By: ');
header_remove('X-Powered-By');

// ── Session ──────────────────────────────────────────────────────────────────
$trusted_proxies = ['127.0.0.1', '::1'];
$forwarded_https = in_array($_SERVER['REMOTE_ADDR'] ?? '', $trusted_proxies, true)
    && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
    && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https';
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwarded_https;

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $is_https,
    'httponly'  => true,
    'samesite' => 'Strict',
]);
session_start();

// ── Includes ─────────────────────────────────────────────────────────────────
// DB connection — reuse the SaaS db.php (same hoaph_saas_db)
$db_path = __DIR__ . '/../../php/db.php';
if (!file_exists($db_path)) {
    // Fallback: on VPS, the path may differ
    $db_path = '/var/www/hoaph/php/db.php';
}
try {
    require_once $db_path;
    // Shared platform mailer (HOAPH-11). Optional so an older tree cannot 500 the admin API.
    $saas_mail_path = dirname($db_path) . '/modules/saas_mail.php';
    if (is_file($saas_mail_path)) {
        require_once $saas_mail_path;
    }
    require_once __DIR__ . '/modules/platform_auth.php';
    require_once __DIR__ . '/modules/platform_password.php';
    require_once __DIR__ . '/modules/platform_tenants.php';
    require_once __DIR__ . '/modules/platform_files.php';
    require_once __DIR__ . '/modules/platform_stats.php';
    require_once __DIR__ . '/modules/platform_admins.php';
    require_once __DIR__ . '/modules/platform_tenant_actions.php';
} catch (\Throwable $e) {
    error_log('Platform Admin API bootstrap error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'An unexpected error occurred.']);
    exit;
}

// ── Request parsing ──────────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$action = trim($_GET['action'] ?? '');

$input = [];
if ($method === 'POST') {
    $raw   = file_get_contents('php://input');
    $input = (array) (json_decode($raw, true) ?? []);
} elseif ($method === 'GET') {
    $input = array_map('trim', $_GET);
}

// ── CORS (same-origin only, but allow preflight if needed) ───────────────────
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Public actions (no session) ──────────────────────────────────────────────
$public_actions = ['login', 'forgot_password', 'validate_reset_token', 'reset_password'];

// ── Auth guard ───────────────────────────────────────────────────────────────
if (!in_array($action, $public_actions, true)) {
    if (empty($_SESSION['platform_admin_id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Not authenticated.']);
        exit;
    }
}

// ── CSRF for state-changing POST actions ─────────────────────────────────────
$csrf_exempt = ['login', 'forgot_password', 'validate_reset_token', 'reset_password'];
if ($method === 'POST' && !in_array($action, $csrf_exempt, true)) {
    $token = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string) $token)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token.']);
        exit;
    }
}

// ── Route ────────────────────────────────────────────────────────────────────
try {
    $pdo      = get_saas_db_connection();
    $response = [];

    switch ($action) {
        // ── Auth ─────────────────────────────────────────────────────────
        case 'login':
            $response = handle_platform_login($pdo, $input);
            break;

        case 'logout':
            $response = handle_platform_logout();
            break;

        case 'forgot_password':
            $response = handle_platform_forgot_password($pdo, $input);
            break;

        case 'validate_reset_token':
            $response = handle_platform_validate_reset_token($pdo, $input);
            break;

        case 'reset_password':
            $response = handle_platform_reset_password($pdo, $input);
            break;

        case 'change_password':
            $response = handle_platform_change_password($pdo, $input, (int) $_SESSION['platform_admin_id']);
            break;

        case 'get_session':
            $response = [
                'status'     => 'success',
                'user'       => [
                    'id'        => $_SESSION['platform_admin_id'],
                    'full_name' => $_SESSION['platform_admin_name'] ?? '',
                ],
                'csrf_token' => $_SESSION['csrf_token'] ?? '',
            ];
            break;

        // ── Tenants ──────────────────────────────────────────────────────
        case 'get_tenants':
            $response = handle_get_tenants($pdo, $input);
            break;

        case 'get_tenant_detail':
            $response = handle_get_tenant_detail($pdo, $input);
            break;

        case 'update_tenant':
            $response = handle_update_tenant($pdo, $input);
            break;

        case 'tenant_action':
            $response = handle_tenant_action($pdo, $input);
            break;

        case 'get_tenant_stats':
            $response = handle_get_tenant_stats($pdo);
            break;

        // ── File Browser ─────────────────────────────────────────────────
        case 'browse_files':
            $response = handle_browse_files($input);
            break;

        case 'read_file':
            $response = handle_read_file($input);
            break;

        // ── Platform Stats ───────────────────────────────────────────────
        case 'get_platform_stats':
            $response = handle_get_platform_stats($pdo);
            break;

        // ── Platform Admins ──────────────────────────────────────────────
        case 'list_platform_admins':
            $response = handle_list_platform_admins($pdo);
            break;

        case 'create_platform_admin':
            $response = handle_create_platform_admin($pdo, $input);
            break;

        case 'revoke_platform_admin':
            $response = handle_revoke_platform_admin($pdo, $input);
            break;

        case 'reset_platform_admin_password':
            $response = handle_reset_platform_admin_password($pdo, $input);
            break;

        // ── Audit Log ────────────────────────────────────────────────────
        case 'get_audit_log':
            $response = handle_get_audit_log($pdo, $input);
            break;

        default:
            http_response_code(404);
            $response = ['status' => 'error', 'message' => 'Unknown action.'];
    }
} catch (\Throwable $e) {
    $safe_action = preg_replace('/[^a-z0-9_]/', '', $action);
    error_log('Platform Admin API error [' . $safe_action . ']: ' . $e->getMessage());
    http_response_code(500);
    $response = ['status' => 'error', 'message' => 'An unexpected error occurred.'];
}

echo json_encode($response);
