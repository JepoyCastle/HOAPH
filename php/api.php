<?php
declare(strict_types=1);
/**
 * SaaS API entry point — hoaph.site/php/api.php
 *
 * Routes all SaaS actions (register, login, verify_email, etc.).
 * Session-based auth for protected actions; CSRF via X-CSRF-Token header.
 */

// ── Security headers ────────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('X-Powered-By: ');

// ── Session (secure cookie settings) ────────────────────────────────────────
// Only trust X-Forwarded-Proto from known local/proxy IPs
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
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

// ── Includes ─────────────────────────────────────────────────────────────────
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/modules/saas_auth.php';
require_once __DIR__ . '/modules/saas_dashboard.php';

// ── Request parsing ──────────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$action = trim($_GET['action'] ?? '');

$input = [];
if ($method === 'POST') {
    $raw   = file_get_contents('php://input');
    $input = (array) (json_decode($raw, true) ?? []);
} elseif ($method === 'GET') {
    // Safe GET params (verify_email token comes via query string)
    $input = array_map('trim', $_GET);
}

// ── Public actions (no session required) ────────────────────────────────────
$public_actions = ['register', 'login', 'verify_email', 'resend_verification'];

// ── Auth guard for protected actions ────────────────────────────────────────
$user_id   = 0;
$tenant_id = 0;
if (!in_array($action, $public_actions, true)) {
    if (empty($_SESSION['saas_user_id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Not authenticated.']);
        exit;
    }
    $user_id   = (int) $_SESSION['saas_user_id'];
    $tenant_id = (int) $_SESSION['saas_tenant_id'];
}

// ── CSRF guard for protected state-changing POST actions ─────────────────────
$csrf_exempt = ['login', 'register', 'verify_email', 'resend_verification', 'get_dashboard'];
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
        case 'register':
            $response = handle_saas_register($pdo, $input);
            break;

        case 'login':
            $response = handle_saas_login($pdo, $input);
            break;

        case 'verify_email':
            $response = handle_saas_verify_email($pdo, $input);
            break;

        case 'resend_verification':
            $response = handle_saas_resend_verification($pdo, $input);
            break;

        case 'logout':
            $response = handle_saas_logout();
            break;

        case 'get_dashboard':
            $response = handle_saas_get_dashboard($pdo, $user_id, $tenant_id);
            break;

        default:
            http_response_code(404);
            $response = ['status' => 'error', 'message' => 'Unknown action.'];
    }
} catch (\Throwable $e) {
    $safe_action = preg_replace('/[^a-z0-9_]/', '', $action);
    error_log('SaaS API error [' . $safe_action . ']: ' . $e->getMessage());
    http_response_code(500);
    $response = ['status' => 'error', 'message' => 'An unexpected error occurred.'];
}

echo json_encode($response);
