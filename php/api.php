<?php
declare(strict_types=1);
/**
 * SaaS API entry point — hoaph.site/php/api.php
 *
 * Routes all SaaS actions (register, login, verify_email, billing, etc.).
 * Session-based auth for protected actions; CSRF via X-CSRF-Token header.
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
header('Cache-Control: no-store');

// ── Session (secure cookie settings) ────────────────────────────────────────
// Only trust X-Forwarded-Proto from known local/proxy IPs
$trusted_proxies = ['127.0.0.1', '::1'];
$forwarded_https = in_array($_SERVER['REMOTE_ADDR'] ?? '', $trusted_proxies, true)
    && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
    && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https';
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwarded_https;

// Webhook endpoint is sessionless — skip session for it
$action_peek = trim($_GET['action'] ?? '');
if ($action_peek !== 'webhook') {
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
}

// ── Includes ─────────────────────────────────────────────────────────────────
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/modules/saas_auth.php';
require_once __DIR__ . '/modules/saas_dashboard.php';
require_once __DIR__ . '/modules/saas_billing.php';
require_once __DIR__ . '/modules/saas_account.php';
require_once __DIR__ . '/modules/saas_wizard.php';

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
$public_actions = ['register', 'login', 'verify_email', 'resend_verification', 'forgot_password', 'validate_reset_token', 'reset_password', 'webhook', 'confirm_email_change'];

// ── Cross-site guard for public state-changing POSTs (HOAPH-12) ──────────────
// register / login / verify_email / resend_verification / forgot_password / reset_password
// carry no CSRF token (there is no session to protect yet), so a hostile page could still forge
// them: sign a victim in to an attacker's account, or register accounts in their name. Browsers
// always send Origin on cross-site POSTs and Sec-Fetch-Site on every fetch, and a plain HTML form
// cannot send application/json. Refuse anything that is not clearly from this site's own pages.
// (The PayMongo webhook is server-to-server and is exempt; GET verify links still work.)
if ($method === 'POST' && $action !== 'webhook' && in_array($action, $public_actions, true)) {
    $own_host   = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    $origin     = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $fetch_site = (string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    $origin_ok  = $origin === '' || strtolower((string) parse_url($origin, PHP_URL_HOST)) === $own_host;
    $site_ok    = $fetch_site === '' || in_array($fetch_site, ['same-origin', 'none'], true);
    if (!$origin_ok || !$site_ok) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Cross-site request blocked.']);
        exit;
    }
    if (!str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
        http_response_code(415);
        echo json_encode(['status' => 'error', 'message' => 'Expected a JSON request.']);
        exit;
    }
}

// -- Auth guard for protected actions ----------------------------------------
$user_id   = 0;
$tenant_id = 0;
if (!in_array($action, $public_actions, true)) {
    // Try to restore session from "Remember me" cookie before rejecting.
    if (empty($_SESSION['saas_user_id']) && function_exists('saas_try_remember_login')) {
        try { saas_try_remember_login(get_saas_db_connection()); } catch (\Throwable $e) {}
    }
    if (empty($_SESSION['saas_user_id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Not authenticated.']);
        exit;
    }
    $user_id   = (int) $_SESSION['saas_user_id'];
    $tenant_id = (int) $_SESSION['saas_tenant_id'];
}

// ── CSRF guard for protected state-changing POST actions ─────────────────────
$csrf_exempt = ['login', 'register', 'verify_email', 'resend_verification', 'forgot_password',
                'validate_reset_token', 'reset_password', 'get_dashboard',
                'get_subscription', 'get_invoices', 'get_payments', 'get_payment_methods',
                'get_portal_status', 'get_provision_status', 'get_wizard', 'get_wizard_officers',
                'get_wizard_team', 'get_wizard_properties_summary', 'webhook'];
if ($method === 'POST' && !in_array($action, $csrf_exempt, true)) {
    $token = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string) $token)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token.']);
        exit;
    }
}

// ── Enforce POST for state-changing actions ──────────────────────────────────
$post_only_actions = ['delete_account', 'toggle_portal', 'cancel_subscription',
                      'change_plan', 'change_billing_cycle', 'create_checkout',
                      'validate_card', 'request_refund', 'cancel_pending_checkout',
                      'remove_payment_method', 'set_default_payment_method',
                      'save_wizard', 'test_wizard_smtp',
                      'save_wizard_officer', 'delete_wizard_officer',
                      'save_wizard_team', 'delete_wizard_team',
                      'save_wizard_properties', 'launch_hoa',
                      'request_linked_hoa', 'apply_migration_credit',
                      'change_password', 'update_profile', 'request_email_change'];
if (in_array($action, $post_only_actions, true) && $method !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
    exit;
}

if ($method === 'GET' && $user_id > 0 && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// ── Route ────────────────────────────────────────────────────────────────────
try {
    $pdo      = get_saas_db_connection();
    $response = [];

    switch ($action) {
        // ── Auth ─────────────────────────────────────────────────────────────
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

        case 'forgot_password':
            $response = handle_saas_forgot_password($pdo, $input);
            break;

        case 'validate_reset_token':
            $response = handle_saas_validate_reset_token($pdo, $input);
            break;

        case 'reset_password':
            $response = handle_saas_reset_password($pdo, $input);
            break;

        // ── Dashboard ────────────────────────────────────────────────────────
        case 'get_dashboard':
            $response = handle_saas_get_dashboard($pdo, $user_id, $tenant_id);
            break;

        // Light status poll while a new HOA is being provisioned (HOAPH-23).
        case 'get_provision_status':
            $response = handle_saas_get_provision_status($pdo, $user_id, $tenant_id);
            break;

        // ── Billing ──────────────────────────────────────────────────────────
        case 'get_subscription':
            $response = handle_saas_get_subscription($pdo, $tenant_id);
            break;

        case 'get_invoices':
            $response = handle_saas_get_invoices($pdo, $tenant_id, $input);
            break;

        case 'get_payments':
            $response = handle_saas_get_payments($pdo, $tenant_id, $input);
            break;

        case 'get_payment_methods':
            $response = handle_saas_get_payment_methods($pdo, $tenant_id);
            break;

        case 'remove_payment_method':
            $response = handle_saas_remove_payment_method($pdo, $tenant_id, $input);
            break;

        case 'set_default_payment_method':
            $response = handle_saas_set_default_payment_method($pdo, $tenant_id, $input);
            break;

        case 'change_plan':
            $response = handle_saas_change_plan($pdo, $tenant_id, $input);
            break;

        case 'apply_migration_credit':
            $response = handle_saas_apply_migration_credit($pdo, $tenant_id, $input);
            break;

        case 'change_billing_cycle':
            $response = handle_saas_change_billing_cycle($pdo, $tenant_id, $input);
            break;

        case 'get_linked_hoas':
            $response = ['status' => 'success', 'data' => [
                'linked_hoas'     => get_linked_hoas($pdo, $tenant_id),
                'max_linked_hoas' => (function() use ($pdo, $tenant_id) {
                    $s = $pdo->prepare('SELECT max_linked_hoas FROM saas_subscriptions WHERE tenant_id = ? ORDER BY id DESC LIMIT 1');
                    $s->execute([$tenant_id]);
                    $row = $s->fetch();
                    return $row ? (int) $row['max_linked_hoas'] : 0;
                })(),
            ]];
            break;

        case 'request_linked_hoa':
            $response = handle_saas_request_linked_hoa($pdo, $tenant_id, $input);
            break;

        case 'cancel_subscription':
            $response = handle_saas_cancel_subscription($pdo, $tenant_id, $input);
            break;

        case 'create_checkout':
            $response = handle_saas_create_checkout($pdo, $tenant_id, $input);
            break;

        case 'validate_card':
            $response = handle_saas_validate_card($pdo, $tenant_id, $input);
            break;

        case 'cancel_pending_checkout':
            $response = handle_saas_cancel_pending_checkout($pdo, $tenant_id);
            break;

        case 'get_refund_estimate':
            $response = handle_saas_get_refund_estimate($pdo, $tenant_id, $input);
            break;

        case 'request_refund':
            $response = handle_saas_request_refund($pdo, $tenant_id, $input);
            break;

        case 'webhook':
            $response = handle_saas_webhook($pdo, $input, $raw ?? '');
            break;

        // ── Setup Wizard ──────────────────────────────────────────────────
        case 'get_wizard':
            $response = handle_saas_get_wizard($pdo, $tenant_id);
            break;

        case 'save_wizard':
            $response = handle_saas_save_wizard($pdo, $tenant_id, $input);
            break;

        case 'test_wizard_smtp':
            $response = handle_saas_test_wizard_smtp($pdo, $tenant_id, $input);
            break;

        // ── Setup Wizard — Officers (Step 7) ──────────────────────────────
        case 'get_wizard_officers':
            $response = handle_saas_get_wizard_officers($pdo, $tenant_id);
            break;

        case 'save_wizard_officer':
            $response = handle_saas_save_wizard_officer($pdo, $tenant_id, $input);
            break;

        case 'delete_wizard_officer':
            $response = handle_saas_delete_wizard_officer($pdo, $tenant_id, $input);
            break;

        // ── Setup Wizard — Properties bulk import (Step 8) ────────────────
        case 'save_wizard_properties':
            $response = handle_saas_save_wizard_properties($pdo, $tenant_id, $input);
            break;

        case 'get_wizard_properties_summary':
            $response = handle_saas_get_wizard_properties_summary($pdo, $tenant_id);
            break;
        // ── Setup Wizard — Team & Permissions (Step 8 in 10-step layout) ────
        case 'get_wizard_team':
            $response = handle_saas_get_wizard_team($pdo, $tenant_id);
            break;

        case 'save_wizard_team':
            $response = handle_saas_save_wizard_team($pdo, $tenant_id, $input);
            break;

        case 'delete_wizard_team':
            $response = handle_saas_delete_wizard_team($pdo, $tenant_id, $input);
            break;
        // ── Setup Wizard — Atomic Launch (Step 9 → live) ──────────────────
        case 'launch_hoa':
            $response = handle_saas_launch_hoa($pdo, $tenant_id, $user_id, $input);
            break;

        // ── Account Management ────────────────────────────────────────────
        case 'delete_account':
            $response = handle_saas_delete_account($pdo, $user_id, $tenant_id, $input);
            break;

        case 'get_portal_status':
            $response = handle_saas_get_portal_status($pdo, $tenant_id);
            break;

        case 'toggle_portal':
            $response = handle_saas_toggle_portal($pdo, $tenant_id, $input);
            break;

        case 'change_password':
            $response = handle_saas_change_password($pdo, $user_id, $input);
            break;

        case 'update_profile':
            $response = handle_saas_update_profile($pdo, $user_id, $tenant_id, $input);
            break;

        case 'request_email_change':
            $response = handle_saas_request_email_change($pdo, $user_id, $tenant_id, $input);
            break;

        case 'confirm_email_change':
            $response = handle_saas_confirm_email_change($pdo, $input);
            break;

        // ── Billing downloads (stream + exit on success; JSON error otherwise) ──
        case 'download_invoice':
            require_once __DIR__ . '/modules/saas_invoice_pdf.php';
            $response = handle_saas_download_invoice($pdo, $tenant_id, $input);
            break;

        case 'export_payments':
            require_once __DIR__ . '/modules/saas_invoice_pdf.php';
            $response = handle_saas_export_payments($pdo, $tenant_id);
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
