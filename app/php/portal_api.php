<?php
/**
 * HOA Homeowner Portal API
 * Serves the portal SPA at /portal/index.html
 *
 * Auth: session token stored in homeowner_accounts.session_token (hashed).
 *       Raw token sent to browser via JSON; hash stored in DB.
 *
 * Security headers, input validation, parameterized queries throughout.
 */

declare(strict_types=1);
date_default_timezone_set('Asia/Manila');

// H5: never leak errors/stack traces to clients; log them server-side instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// ── Security headers ───────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate');
// Content-Security-Policy (enforcing) — mirrors the SPA soak policy.
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data: blob: https://cdn.jsdelivr.net; font-src 'self' data: https://cdn.jsdelivr.net; connect-src 'self'; frame-src 'self' blob:; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// Read raw body BEFORE session_start() — some PHP-FPM configs consume php://input after sessions
$rawBody = file_get_contents('php://input') ?: '';

// Use a separate session namespace from the admin system
session_name('portal_session');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
]);
session_start();

// ── CORS: same-origin only ─────────────────────────────────────────────────
$origin    = $_SERVER['HTTP_ORIGIN'] ?? '';
$currentHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
$allowedHosts = [$currentHost, 'www.' . $currentHost, 'localhost'];
$parsedOriginHost = parse_url($origin, PHP_URL_HOST) ?: '';
if ($parsedOriginHost && in_array($parsedOriginHost, $allowedHosts, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Portal-Token');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── DB connection ──────────────────────────────────────────────────────────
$cfg = require __DIR__ . '/tenant_resolver.php';
try {
    $pdo = new PDO(
        "mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset={$cfg['db_charset']}",
        $cfg['db_user'],
        $cfg['db_pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
    exit;
}

// ── Helper: respond ────────────────────────────────────────────────────────
function resp(array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── Helper: normalize name for comparison (handles ñ/Ñ mojibake) ──────────
function normalize_name(string $s): string {
    // Replace common mojibake sequences for ñ/Ñ
    $s = str_replace(["\xC3\x83\xE2\x80\x98", "\xC3\x83\xC2\xB1", 'Ã±', "Ã\xE2\x80\x98"], ['Ñ', 'ñ', 'ñ', 'Ñ'], $s);
    // Normalize ñ/Ñ → n for lenient matching (accept "n" for "ñ")
    $s = str_replace(['ñ', 'Ñ'], ['n', 'n'], mb_strtolower(trim($s), 'UTF-8'));
    return $s;
}

// ── Helper: token management ───────────────────────────────────────────────
const SESSION_LIFETIME = 3600 * 4; // 4 hours

require_once __DIR__ . '/modules/helpers.php';
require_once __DIR__ . '/modules/calculations.php';
require_once __DIR__ . '/modules/pdf_generators.php';
require_once __DIR__ . '/modules/soa_templates.php';
require_once __DIR__ . '/modules/email.php';
require_once __DIR__ . '/modules/portal_notifier.php';
// H3: audit hash chain helper (provides audit_chain_insert).
require_once __DIR__ . '/audit_chain.php';

function generate_token(): string {
    return bin2hex(random_bytes(32));
}

function hash_token(string $token): string {
    return hash('sha256', $token);
}

function create_session(PDO $pdo, int $accountId): string {
    $token   = generate_token();
    $hash    = hash_token($token);
    $expires = date('Y-m-d H:i:s', time() + SESSION_LIFETIME);
    $pdo->prepare("UPDATE homeowner_accounts SET session_token=?, session_expires_at=?, last_login_at=NOW(), failed_attempts=0 WHERE id=?")
        ->execute([$hash, $expires, $accountId]);
    return $token;
}

function validate_token(PDO $pdo, string $token): ?array {
    if (strlen($token) !== 64) return null;
    $hash = hash_token($token);
    // ── G4: Impersonation token check (officer "View as Homeowner") ──
    // We look up an active impersonation row by token hash. If found, we
    // resolve the *target* homeowner_account row and tag the result as
    // read-only so the action dispatcher rejects writes.
    try {
        $impStmt = $pdo->prepare(
            "SELECT homeowner_account_id, started_by_user_id, expires_at
             FROM portal_impersonation_sessions
             WHERE token_hash = ? AND ended_at IS NULL AND expires_at > NOW()
             LIMIT 1"
        );
        $impStmt->execute([$hash]);
        $imp = $impStmt->fetch();
    } catch (PDOException $e) {
        $imp = false; // table not deployed yet — fall through silently
    }
    if ($imp) {
        $stmt = $pdo->prepare("
            SELECT ha.*, p.block, p.lot, p.lot_area, p.model, p.owner_id, p.consolidated_with_id,
                   o.first_name, o.last_name, o.email AS owner_email, o.phone AS owner_phone
            FROM homeowner_accounts ha
            JOIN properties p ON p.id = ha.property_id
            LEFT JOIN owners o ON o.id = p.owner_id
            WHERE ha.id = ? AND ha.status = 'active'
            LIMIT 1
        ");
        $stmt->execute([(int)$imp['homeowner_account_id']]);
        $row = $stmt->fetch();
        if ($row) {
            $row['__impersonated']         = true;
            $row['__impersonated_by']      = (int)$imp['started_by_user_id'];
            $row['__impersonation_expires']= (string)$imp['expires_at'];
            if (($row['account_type'] ?? 'owner') === 'renter' && $row['visible_modules']) {
                $row['visible_modules_arr'] = json_decode($row['visible_modules'], true) ?: [];
            }
            // Do NOT extend the homeowner_accounts session expiry — the
            // homeowner's real session is independent.
            return $row;
        }
        return null;
    }
    $stmt = $pdo->prepare("
        SELECT ha.*, p.block, p.lot, p.lot_area, p.model, p.owner_id, p.consolidated_with_id,
               o.first_name, o.last_name, o.email AS owner_email, o.phone AS owner_phone
        FROM homeowner_accounts ha
        JOIN properties p ON p.id = ha.property_id
        LEFT JOIN owners o ON o.id = p.owner_id
        WHERE ha.session_token = ? AND ha.session_expires_at > NOW() AND ha.status = 'active'
    ");
    $stmt->execute([$hash]);
    $row = $stmt->fetch();
    if (!$row) return null;
    // Decode visible_modules JSON for renters
    if (($row['account_type'] ?? 'owner') === 'renter' && $row['visible_modules']) {
        $row['visible_modules_arr'] = json_decode($row['visible_modules'], true) ?: [];
    }
    // Extend session on use (sliding expiry) + update activity timestamp
    $pdo->prepare("UPDATE homeowner_accounts SET session_expires_at=?, last_activity_at=NOW() WHERE id=?")
        ->execute([date('Y-m-d H:i:s', time() + SESSION_LIFETIME), $row['id']]);
    return $row;
}

function require_auth(PDO $pdo): array {
    $token = $_SERVER['HTTP_X_PORTAL_TOKEN'] ?? ($_COOKIE['portal_token'] ?? '');
    if (!$token) {
        // Also allow Bearer header
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($auth, 'Bearer ')) {
            $token = substr($auth, 7);
        }
    }
    $account = $token ? validate_token($pdo, $token) : null;
    if (!$account) {
        resp(['status' => 'error', 'message' => 'Session expired. Please log in again.', 'auth_error' => true], 401);
    }
    // G4: Read-only guard for impersonation sessions. Reject any action that
    // is not on the allow-list. Allow-list is intentionally tight: only the
    // read endpoints needed to navigate the portal as a viewer.
    if (!empty($account['__impersonated'])) {
        $action = $GLOBALS['action'] ?? '';
        $readOnly = [
            'session_check', 'logout',
            'get_dashboard', 'get_account', 'get_portal_settings',
            'get_payments', 'get_arrears', 'get_soa', 'get_soa_pdf',
            'get_announcements', 'get_announcement_detail',
            'get_events', 'get_event_detail',
            'get_documents', 'get_document_file',
            'get_concerns', 'get_concern_detail',
            'get_bookings', 'get_facilities',
            'get_violations', 'get_fines',
            'get_gate_passes', 'get_gate_pass_detail',
            'get_construction_permits', 'get_permit_detail', 'get_permit_form_options',
            'get_directory', 'get_property_summary',
            'get_notifications', 'mark_notifications_seen', // toggling badge counters is harmless
        ];
        if (!in_array($action, $readOnly, true)) {
            resp([
                'status'         => 'error',
                'message'        => 'Read-only impersonation session: this action is disabled.',
                'impersonated'   => true,
                'readonly_block' => $action,
            ], 403);
        }
    }
    return $account;
}

// ── Helper: server-side enforcement of a renter's visible_modules allow-list.
// The owner-set module list was previously only advisory (client-side), so a
// renter could call financial endpoints the owner deliberately hid. This maps
// each module-scoped action to the module key it requires and denies renters
// (403) that lack it. Owners (account_type !== 'renter') are unaffected.
function renter_module_for_action(string $action): ?string {
    static $map = [
        'request_soa'            => 'soa',
        'get_my_invoices'        => 'invoices',
        'get_my_invoice_detail'  => 'invoices',
        'submit_payment_proof'   => 'payment_proofs',
        'get_my_payment_proofs'  => 'payment_proofs',
        'delete_payment_proof'   => 'payment_proofs',
        'get_construction_permits'   => 'construction_permits',
        'get_permit_detail'          => 'construction_permits',
        'get_permit_form_options'    => 'construction_permits',
        'submit_permit_application'  => 'construction_permits',
        'upload_permit_document'     => 'construction_permits',
        'delete_permit_document'     => 'construction_permits',
        'add_permit_comment_portal'  => 'construction_permits',
        'cancel_permit'              => 'construction_permits',
        'resubmit_permit'            => 'construction_permits',
    ];
    return $map[$action] ?? null;
}

function enforce_renter_modules(array $account, string $action): void {
    if (($account['account_type'] ?? 'owner') !== 'renter') return;
    $required = renter_module_for_action($action);
    if ($required === null) return; // action is not module-scoped
    $allowed = $account['visible_modules_arr'] ?? [];
    if (!is_array($allowed) || !in_array($required, $allowed, true)) {
        resp(['status' => 'error', 'message' => 'This section is not available for your account.'], 403);
    }
}

// L7 parity: app/php/api.php gates these same features tenant-wide via
// get_action_module_map() + a 423 response when module_*_enabled='0'. That
// gate never applied to the homeowner portal, so a tenant-disabled module
// (e.g. Concerns) stayed reachable for homeowners even while staff saw it as
// off. Only modules with an unambiguous portal action are listed here.
function portal_action_module_map(): array {
    static $map = [
        // Announcements
        'get_announcements'   => 'module_announcements_enabled',
        // Events
        'get_events'          => 'module_events_enabled',
        'submit_rsvp'         => 'module_events_enabled',
        // Bookings / Facilities
        'get_my_bookings'     => 'module_bookings_enabled',
        'submit_booking'      => 'module_bookings_enabled',
        'cancel_booking'      => 'module_bookings_enabled',
        // Concerns
        'get_my_concerns'     => 'module_concerns_enabled',
        'get_concern_detail'  => 'module_concerns_enabled',
        'submit_concern'      => 'module_concerns_enabled',
        'add_concern_comment' => 'module_concerns_enabled',
        // Construction permits
        'get_construction_permits'  => 'module_construction_permits_enabled',
        'get_permit_detail'         => 'module_construction_permits_enabled',
        'get_permit_form_options'   => 'module_construction_permits_enabled',
        'submit_permit_application' => 'module_construction_permits_enabled',
        'upload_permit_document'    => 'module_construction_permits_enabled',
        'delete_permit_document'    => 'module_construction_permits_enabled',
        'add_permit_comment_portal' => 'module_construction_permits_enabled',
        'cancel_permit'             => 'module_construction_permits_enabled',
        'resubmit_permit'           => 'module_construction_permits_enabled',
    ];
    return $map;
}

function enforce_module_enabled(PDO $pdo, string $action): void {
    $flag = portal_action_module_map()[$action] ?? null;
    if ($flag === null) return; // core / always-available action
    if (get_setting($pdo, $flag, '1') === '0') {
        resp(['status' => 'error', 'message' => 'This module is currently disabled. Contact your HOA administrator.', 'module' => $flag], 423);
    }
}

// ── Helper: Build login/session account response ──────────────────────────
function build_login_response(array $account, ?array $prop, string $token): array {
    return [
        'status'             => 'success',
        'token'              => $token,
        'must_change_password'=> (bool)($account['must_change_password'] ?? false),
        'account' => build_account_payload($account, $prop),
    ];
}

function build_account_payload(array $account, ?array $prop = null): array {
    return [
        'id'         => $account['id'],
        'username'   => $account['username'],
        'email'      => $account['email'],
        'avatar'     => $account['avatar'] ?? null,
        'property_id'=> $account['property_id'],
        'block'      => $prop['block'] ?? $account['block'] ?? null,
        'lot'        => $prop['lot'] ?? $account['lot'] ?? null,
        'owner_name' => trim(($prop['first_name'] ?? $account['first_name'] ?? '') . ' ' . ($prop['last_name'] ?? $account['last_name'] ?? '')),
        'account_type'        => $account['account_type'] ?? 'owner',
        'display_name'        => $account['display_name'] ?? null,
        'visible_modules'     => isset($account['visible_modules']) && $account['visible_modules'] ? json_decode($account['visible_modules'], true) : null,
        'soa_email_opt_in'    => (int)($account['soa_email_opt_in'] ?? 1),
        'otp_login_enabled'   => (int)($account['otp_login_enabled'] ?? 0),
        'notify_login'        => (int)($account['notify_login'] ?? 1),
        'notify_announcements'=> (int)($account['notify_announcements'] ?? 1),
        'notify_events'       => (int)($account['notify_events'] ?? 1),
        'notify_payments'     => (int)($account['notify_payments'] ?? 1),
        'notify_bookings'     => (int)($account['notify_bookings'] ?? 1),
        'notify_stickers'           => (int)($account['notify_stickers'] ?? 1),
        'notify_concerns'           => (int)($account['notify_concerns'] ?? 1),
        'notify_invoices'           => (int)($account['notify_invoices'] ?? 1),
        'notify_construction'       => (int)($account['notify_construction'] ?? 1),
        'notify_bond_refunds'       => (int)($account['notify_bond_refunds'] ?? 1),
        'notify_discounts'          => (int)($account['notify_discounts'] ?? 1),
        'notify_property_transfer'  => (int)($account['notify_property_transfer'] ?? 1),
        // G4: Surface impersonation flags so the SPA can render a banner
        // and hide write controls. Always present; false when not shadowed.
        'impersonated'           => !empty($account['__impersonated']),
        'impersonation_expires'  => $account['__impersonation_expires'] ?? null,
    ];
}

// ── Helper: IP-based rate limiting ────────────────────────────────────────
// Limits login and register to 10 attempts per IP per 15-minute window.
// Uses SHA-256 of the IP so raw addresses are never stored.
const RATE_LIMIT_MAX      = 10;
const RATE_LIMIT_WINDOW   = 900;  // 15 minutes in seconds
const RATE_LIMIT_BLOCK    = 900;  // block duration = 15 minutes

function ip_rate_check(PDO $pdo, string $action): void {
    $ip     = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    // Trust only the first IP in X-Forwarded-For (leftmost = client)
    $ip     = trim(explode(',', $ip)[0]);
    $ipHash = hash('sha256', $ip);

    $now    = date('Y-m-d H:i:s');
    $action = substr($action, 0, 20);

    $stmt = $pdo->prepare("SELECT * FROM portal_rate_limits WHERE ip_hash=? AND action=? LIMIT 1");
    $stmt->execute([$ipHash, $action]);
    $row = $stmt->fetch();

    if ($row) {
        // Still in block period?
        if ($row['blocked_until'] && strtotime($row['blocked_until']) > time()) {
            $wait = ceil((strtotime($row['blocked_until']) - time()) / 60);
            resp(['status' => 'error', 'message' => "Too many attempts. Try again in $wait minute(s)."], 429);
        }

        // Window expired — reset
        if ((time() - strtotime($row['window_start'])) > RATE_LIMIT_WINDOW) {
            $pdo->prepare("UPDATE portal_rate_limits SET attempts=1, window_start=?, blocked_until=NULL WHERE id=?")
                ->execute([$now, $row['id']]);
            return;
        }

        // Increment; block if over limit
        $attempts = (int)$row['attempts'] + 1;
        $blocked  = $attempts >= RATE_LIMIT_MAX
            ? date('Y-m-d H:i:s', time() + RATE_LIMIT_BLOCK)
            : null;
        $pdo->prepare("UPDATE portal_rate_limits SET attempts=?, blocked_until=? WHERE id=?")
            ->execute([$attempts, $blocked, $row['id']]);

        if ($blocked) {
            resp(['status' => 'error', 'message' => 'Too many attempts. This IP is blocked for 15 minutes.'], 429);
        }
    } else {
        $pdo->prepare("INSERT INTO portal_rate_limits (ip_hash, action, attempts, window_start) VALUES (?,?,1,?)")
            ->execute([$ipHash, $action, $now]);
    }
}

// ── Helper: clear IP rate limit on success ────────────────────────────────
function ip_rate_clear(PDO $pdo, string $action): void {
    $ip     = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $ip     = trim(explode(',', $ip)[0]);
    $ipHash = hash('sha256', $ip);
    $pdo->prepare("DELETE FROM portal_rate_limits WHERE ip_hash=? AND action=?")
        ->execute([$ipHash, $action]);
}

// ── Helper: settings ───────────────────────────────────────────────────────
function get_setting(PDO $pdo, string $key, string $default = ''): string {
    $s = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key=? LIMIT 1");
    $s->execute([$key]);
    return (string)($s->fetchColumn() ?: $default);
}

// ── Helper: send portal email via SMTP (best-effort, errors logged only) ──
function portal_send_email(PDO $pdo, string $toEmail, string $toName, string $subject, string $htmlBody): bool {
    if (!ensure_phpmailer()) return false;
    // Falls back to the platform's shared SMTP account when the tenant hasn't
    // configured their own, so portal OTP/registration/password-reset email
    // keeps working instead of silently failing.
    $smtp = get_effective_smtp_settings($pdo);
    $host = $smtp['smtp_host'];
    $user = $smtp['smtp_user'];
    $pass = $smtp['smtp_pass'];
    if (!$host || !$user || !$pass) return false;
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $hoaName = get_setting($pdo, 'company_name', 'HOA');
        $mail->isSMTP();
        $mail->Host       = $host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $user;
        $mail->Password   = $pass;
        $mail->SMTPSecure = $smtp['smtp_secure'];
        $mail->Port       = (int)$smtp['smtp_port'];
        $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($user, $hoaName);
        $mail->addAddress($toEmail, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->send();
        return true;
    } catch (\Exception $e) {
        error_log('portal_send_email failed: ' . $e->getMessage());
        return false;
    }
}

// ── Helper: generate & send OTP ────────────────────────────────────────────
function generate_otp(): string {
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function send_otp(PDO $pdo, string $email, string $purpose, ?int $accountId = null): bool {
    $otp = generate_otp();
    $hash = password_hash($otp, PASSWORD_BCRYPT);
    $expires = date('Y-m-d H:i:s', time() + 600); // 10 minutes

    // Invalidate any previous unused OTPs for same email+purpose
    $pdo->prepare("UPDATE portal_otp SET used=1 WHERE email=? AND purpose=? AND used=0")
        ->execute([$email, $purpose]);

    $pdo->prepare("INSERT INTO portal_otp (account_id, email, otp_hash, purpose, expires_at) VALUES (?,?,?,?,?)")
        ->execute([$accountId, $email, $hash, $purpose, $expires]);

    $purposeLabel = $purpose === 'registration' ? 'Registration Verification' : 'Login Verification';
    $hoaName = get_setting($pdo, 'company_name', 'HOA');
    $body = "
    <div style='font-family:Inter,system-ui,sans-serif;max-width:480px;margin:0 auto;'>
        <div style='background:linear-gradient(135deg,#4f46e5,#6366f1);padding:1.5rem;border-radius:1rem 1rem 0 0;text-align:center;'>
            <h2 style='color:#fff;margin:0;font-size:1.25rem;'>🔐 {$purposeLabel}</h2>
        </div>
        <div style='background:#fff;padding:2rem;border:1px solid #e2e8f0;'>
            <p style='color:#374151;margin:0 0 1rem;font-size:.9rem;'>Your one-time verification code is:</p>
            <div style='text-align:center;padding:1.25rem;background:#f8fafc;border-radius:.75rem;margin-bottom:1.25rem;'>
                <span style='font-size:2rem;font-weight:800;letter-spacing:.5rem;color:#4f46e5;font-family:monospace;'>{$otp}</span>
            </div>
            <p style='color:#64748b;font-size:.8rem;margin:0 0 .5rem;'>This code expires in <strong>10 minutes</strong>.</p>
            <p style='color:#64748b;font-size:.8rem;margin:0;'>If you did not request this, you can safely ignore this email.</p>
        </div>
        <div style='background:#f8fafc;padding:1rem;border-radius:0 0 1rem 1rem;border:1px solid #e2e8f0;border-top:none;text-align:center;'>
            <p style='color:#94a3b8;font-size:.7rem;margin:0;'>{$hoaName} Portal · Secured with email verification</p>
        </div>
    </div>";

    return portal_send_email($pdo, $email, '', "{$hoaName} — Your Verification Code: {$otp}", $body);
}

function verify_otp(PDO $pdo, string $email, string $code, string $purpose): bool {
    $stmt = $pdo->prepare("SELECT id, otp_hash FROM portal_otp WHERE email=? AND purpose=? AND used=0 AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
    $stmt->execute([$email, $purpose]);
    $row = $stmt->fetch();
    if (!$row) return false;
    if (!password_hash_verify_otp($code, $row['otp_hash'])) return false;
    $pdo->prepare("UPDATE portal_otp SET used=1 WHERE id=?")->execute([$row['id']]);
    return true;
}

function password_hash_verify_otp(string $code, string $hash): bool {
    return password_verify($code, $hash);
}

// ── Helper: send login notification email ──────────────────────────────────
function send_login_notification(PDO $pdo, array $account): void {
    $email = $account['email'] ?? '';
    if (!$email) return;
    $hoaName = get_setting($pdo, 'company_name', 'HOA');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
    $browser = 'Unknown Browser';
    if (str_contains($ua, 'Chrome')) $browser = 'Chrome';
    elseif (str_contains($ua, 'Firefox')) $browser = 'Firefox';
    elseif (str_contains($ua, 'Safari')) $browser = 'Safari';
    elseif (str_contains($ua, 'Edge')) $browser = 'Edge';
    $time = date('M j, Y g:i A');

    $body = "
    <div style='font-family:Inter,system-ui,sans-serif;max-width:480px;margin:0 auto;'>
        <div style='background:linear-gradient(135deg,#4f46e5,#6366f1);padding:1.5rem;border-radius:1rem 1rem 0 0;text-align:center;'>
            <h2 style='color:#fff;margin:0;font-size:1.25rem;'>🔔 New Login Detected</h2>
        </div>
        <div style='background:#fff;padding:2rem;border:1px solid #e2e8f0;'>
            <p style='color:#374151;margin:0 0 1rem;font-size:.9rem;'>Your HOA Portal account was just signed into.</p>
            <div style='background:#f8fafc;border-radius:.75rem;padding:1rem;margin-bottom:1rem;'>
                <table style='width:100%;font-size:.85rem;color:#374151;'>" .
                    "<tr><td style='padding:.3rem 0;font-weight:700;width:100px;'>Account</td><td>{$account['username']}</td></tr>" .
                    "<tr><td style='padding:.3rem 0;font-weight:700;'>Time</td><td>{$time}</td></tr>" .
                    "<tr><td style='padding:.3rem 0;font-weight:700;'>Browser</td><td>{$browser}</td></tr>" .
                    "<tr><td style='padding:.3rem 0;font-weight:700;'>IP Address</td><td>{$ip}</td></tr>" .
                "</table>
            </div>
            <p style='color:#dc2626;font-size:.8rem;margin:0;'>⚠️ If this wasn't you, change your password immediately in Settings → Change Password.</p>
        </div>
        <div style='background:#f8fafc;padding:1rem;border-radius:0 0 1rem 1rem;border:1px solid #e2e8f0;border-top:none;text-align:center;'>
            <p style='color:#94a3b8;font-size:.7rem;margin:0;'>{$hoaName} Portal · Security notification</p>
        </div>
    </div>";

    portal_send_email($pdo, $email, $account['username'], "{$hoaName} — New login to your account", $body);
}

const REMEMBER_LIFETIME = 3600 * 24 * 7; // 7 days

// ── Helper: billing property ───────────────────────────────────────────────
function billing_property_id(PDO $pdo, int $propertyId): int {
    $s = $pdo->prepare("SELECT consolidated_with_id FROM properties WHERE id=? LIMIT 1");
    $s->execute([$propertyId]);
    $row = $s->fetch();
    return ($row && $row['consolidated_with_id']) ? (int)$row['consolidated_with_id'] : $propertyId;
}

// ── Helper: balance summary ────────────────────────────────────────────────
function get_balance(PDO $pdo, int $billingPid): array {
    if (!function_exists('get_property_billing_balance')) {
        require_once __DIR__ . '/modules/calculations.php';
    }
    $bal = get_property_billing_balance($pdo, $billingPid);

    $totalCharges = '0.00';
    $totalPaid    = '0.00';
    foreach ($bal['ledger'] as $row) {
        $totalCharges = bcadd($totalCharges, (string)$row['amount'], 2);
        $totalPaid    = bcadd($totalPaid, (string)$row['amount_paid'], 2);
    }
    // Advance credit is prepaid beyond charged months — count as paid for display.
    if (bccomp((string)$bal['advance_credit'], '0', 2) > 0) {
        $totalPaid = bcadd($totalPaid, (string)$bal['advance_credit'], 2);
    }

    $outstanding  = (float)$bal['total_due'];
    $unpaidMonths = (int)$bal['unpaid_months'];
    $threshold    = (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
    $isDelinquent = $unpaidMonths >= $threshold && $outstanding > 0.01;

    return [
        'total_charges'   => (float)$totalCharges,
        'total_paid'      => (float)$totalPaid,
        'outstanding'     => $outstanding,
        'advance_credit'  => (float)$bal['advance_credit'],
        'unpaid_months'   => $unpaidMonths,
        'is_delinquent'   => $isDelinquent,
        'standing'        => $isDelinquent ? 'Delinquent' : 'Good Standing',
    ];
}

// ── Route dispatch ─────────────────────────────────────────────────────────
$input  = [];
if ($rawBody) {
    $input = json_decode($rawBody, true) ?? [];
}
// Also allow form-encoded for file uploads
foreach ($_POST as $k => $v) {
    $input[$k] ??= $v;
}

$action = trim($input['action'] ?? $_GET['action'] ?? '');

if (!preg_match('/^[a-z_]{1,60}$/', $action)) {
    resp(['status' => 'error', 'message' => 'Invalid action.'], 400);
}

// ── Portal enabled gate ────────────────────────────────────────────────────
// Allow get_portal_settings (frontend needs it to render maintenance page)
// Block everything else if portal is disabled
if ($action !== 'get_portal_settings') {
    $pe_stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'portal_enabled' LIMIT 1");
    $pe_stmt->execute();
    $pe_row = $pe_stmt->fetch();
    if ($pe_row && $pe_row['setting_value'] === '0') {
        resp(['status' => 'error', 'message' => 'This portal is currently unavailable.', 'portal_disabled' => true], 503);
    }
}

// ── PUBLIC ROUTES ──────────────────────────────────────────────────────────

switch ($action) {

// ── Register — Step 1: validate + send OTP ─────────────────────────────────
case 'register':
    ip_rate_check($pdo, 'register');
    $username  = trim($input['username'] ?? '');
    $password  = $input['password'] ?? '';
    $block     = (int)($input['block'] ?? 0);
    $lot       = (int)($input['lot'] ?? 0);
    $lastName  = trim($input['last_name'] ?? '');
    $email     = trim($input['email'] ?? '');

    if (!$username || !$password || !$block || !$lot || !$lastName) {
        resp(['status' => 'error', 'message' => 'All fields are required.'], 400);
    }
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        resp(['status' => 'error', 'message' => 'A valid email address is required for account verification.'], 400);
    }
    if (strlen($username) < 4 || strlen($username) > 50) {
        resp(['status' => 'error', 'message' => 'Username must be 4–50 characters.'], 400);
    }
    if (!preg_match('/^[a-zA-Z0-9_.]+$/', $username)) {
        resp(['status' => 'error', 'message' => 'Username may only contain letters, numbers, underscores, and dots.'], 400);
    }
    if (strlen($password) < 8) {
        resp(['status' => 'error', 'message' => 'Password must be at least 8 characters.'], 400);
    }

    // Verify property exists with matching last name
    $propQ = $pdo->prepare("
        SELECT p.id, o.last_name FROM properties p
        JOIN owners o ON o.id = p.owner_id
        WHERE p.block=? AND p.lot=? AND p.consolidated_with_id IS NULL
        LIMIT 1
    ");
    $propQ->execute([$block, $lot]);
    $prop = $propQ->fetch();
    if (!$prop || normalize_name($prop['last_name']) !== normalize_name($lastName)) {
        resp(['status' => 'error', 'message' => 'No matching property found. Please check Block, Lot, and Last Name.'], 404);
    }
    $propertyId = (int)$prop['id'];

    // Check if property already has an OWNER account
    $existingProp = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE property_id=? AND account_type='owner' LIMIT 1");
    $existingProp->execute([$propertyId]);
    if ($existingProp->fetch()) {
        resp(['status' => 'error', 'message' => 'An account already exists for this property. Please log in or contact the HOA office.'], 409);
    }

    // Check username uniqueness
    $existingUser = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE LOWER(username)=LOWER(?) LIMIT 1");
    $existingUser->execute([$username]);
    if ($existingUser->fetch()) {
        resp(['status' => 'error', 'message' => 'Username is already taken. Please choose another.'], 409);
    }

    // Send OTP email
    $sent = send_otp($pdo, $email, 'registration');
    if (!$sent) {
        resp(['status' => 'error', 'message' => 'Failed to send verification email. Please check your email address and try again.'], 500);
    }

    resp(['status' => 'otp_required', 'message' => 'A 6-digit verification code has been sent to your email.']);

// ── Register — Step 2: verify OTP + create account ─────────────────────────
case 'register_verify':
    ip_rate_check($pdo, 'register');
    $username  = trim($input['username'] ?? '');
    $password  = $input['password'] ?? '';
    $block     = (int)($input['block'] ?? 0);
    $lot       = (int)($input['lot'] ?? 0);
    $lastName  = trim($input['last_name'] ?? '');
    $email     = trim($input['email'] ?? '');
    $otp       = trim($input['otp'] ?? '');

    if (!$username || !$password || !$block || !$lot || !$lastName || !$email || !$otp) {
        resp(['status' => 'error', 'message' => 'All fields including OTP are required.'], 400);
    }

    // Verify OTP
    if (!verify_otp($pdo, $email, $otp, 'registration')) {
        resp(['status' => 'error', 'message' => 'Invalid or expired verification code. Please request a new one.'], 400);
    }

    // Re-validate everything (security: don't trust client state)
    if (strlen($username) < 4 || strlen($username) > 50 || !preg_match('/^[a-zA-Z0-9_.]+$/', $username) || strlen($password) < 8) {
        resp(['status' => 'error', 'message' => 'Invalid input.'], 400);
    }

    $propQ = $pdo->prepare("SELECT p.id, o.last_name FROM properties p JOIN owners o ON o.id = p.owner_id WHERE p.block=? AND p.lot=? AND p.consolidated_with_id IS NULL LIMIT 1");
    $propQ->execute([$block, $lot]);
    $prop = $propQ->fetch();
    if (!$prop || normalize_name($prop['last_name']) !== normalize_name($lastName)) resp(['status' => 'error', 'message' => 'Property not found.'], 404);
    $propertyId = (int)$prop['id'];

    $existingProp = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE property_id=? AND account_type='owner' LIMIT 1");
    $existingProp->execute([$propertyId]);
    if ($existingProp->fetch()) resp(['status' => 'error', 'message' => 'An account already exists for this property.'], 409);

    $existingUser = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE LOWER(username)=LOWER(?) LIMIT 1");
    $existingUser->execute([$username]);
    if ($existingUser->fetch()) resp(['status' => 'error', 'message' => 'Username is already taken.'], 409);

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO homeowner_accounts (property_id, username, password_hash, email, status, account_type) VALUES (?,?,?,?,'active','owner')")
        ->execute([$propertyId, $username, $hash, $email]);

    resp(['status' => 'success', 'message' => 'Account created! You can now log in.']);

// ── Login ──────────────────────────────────────────────────────────────────
case 'login':
    ip_rate_check($pdo, 'login');
    $username   = trim($input['username'] ?? '');
    $password   = $input['password'] ?? '';
    $rememberMe = !empty($input['remember_me']);

    if (!$username || !$password) {
        resp(['status' => 'error', 'message' => 'Username and password are required.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM homeowner_accounts WHERE LOWER(username)=LOWER(?) LIMIT 1");
    $stmt->execute([$username]);
    $account = $stmt->fetch();

    if (!$account) {
        resp(['status' => 'error', 'message' => 'Invalid username or password.'], 401);
    }

    // Lockout check
    if ($account['locked_until'] && strtotime($account['locked_until']) > time()) {
        $min = ceil((strtotime($account['locked_until']) - time()) / 60);
        resp(['status' => 'error', 'message' => "Account is temporarily locked. Try again in $min minute(s)."], 429);
    }

    if ($account['status'] !== 'active') {
        resp(['status' => 'error', 'message' => 'This account is suspended. Please contact the HOA office.'], 403);
    }

    if (!password_verify($password, $account['password_hash'])) {
        // Try legacy GAS salted-SHA256 format
        $legacyHash = $account['legacy_password_hash'] ?? '';
        $legacyOk   = false;
        if ($legacyHash !== '') {
            if (str_contains($legacyHash, ':')) {
                $idx      = strpos($legacyHash, ':');
                $salt     = substr($legacyHash, 0, $idx);
                $expected = substr($legacyHash, $idx + 1);
                $legacyOk = hash('sha256', $salt . '|' . $password) === $expected;
            } else {
                $legacyOk = hash('sha256', $password) === $legacyHash;
            }
        }
        if (!$legacyOk) {
            $attempts  = $account['failed_attempts'] + 1;
            if ($attempts >= 10) {
                $lockUntil = date('Y-m-d H:i:s', time() + 3600);
                $msg = 'Too many failed attempts. Account locked for 60 minutes.';
            } elseif ($attempts >= 7) {
                $lockUntil = date('Y-m-d H:i:s', time() + 1800);
                $msg = 'Too many failed attempts. Account locked for 30 minutes.';
            } elseif ($attempts >= 5) {
                $lockUntil = date('Y-m-d H:i:s', time() + 300);
                $msg = 'Too many failed attempts. Account locked for 5 minutes.';
            } else {
                $lockUntil = null;
                $remaining = 5 - $attempts;
                $msg = "Invalid username or password. $remaining attempt(s) remaining before temporary lockout.";
            }
            $pdo->prepare("UPDATE homeowner_accounts SET failed_attempts=?, locked_until=? WHERE id=?")
                ->execute([$attempts, $lockUntil, $account['id']]);
            resp(['status' => 'error', 'message' => $msg], $lockUntil ? 429 : 401);
        }
        // Legacy matched — upgrade to bcrypt
        $upgradedHash = password_hash($password, PASSWORD_BCRYPT);
        $pdo->prepare("UPDATE homeowner_accounts SET password_hash=?, legacy_password_hash=NULL, must_change_password=1, failed_attempts=0, locked_until=NULL WHERE id=?")
            ->execute([$upgradedHash, $account['id']]);
        $account['must_change_password'] = 1;
    }

    // Password verified — check if login OTP is enabled
    if ($account['otp_login_enabled'] && $account['email']) {
        $sent = send_otp($pdo, $account['email'], 'login', (int)$account['id']);
        if ($sent) {
            // Store the pending login state temporarily in session
            $_SESSION['pending_login_id'] = $account['id'];
            $_SESSION['pending_login_remember'] = $rememberMe;
            $maskedEmail = preg_replace('/(?<=.{2}).(?=.*@)/', '*', $account['email']);
            resp(['status' => 'otp_required', 'message' => "Verification code sent to {$maskedEmail}", 'otp_type' => 'login']);
        }
        // If OTP email fails, skip OTP and proceed (best-effort)
    }

    // Reset lockout counters
    if ($account['failed_attempts'] > 0 || $account['locked_until']) {
        $pdo->prepare("UPDATE homeowner_accounts SET failed_attempts=0, locked_until=NULL WHERE id=?")
            ->execute([$account['id']]);
    }

    $token = create_session($pdo, (int)$account['id']);
    ip_rate_clear($pdo, 'login');

    // Remember-me token — store with client IP
    $rememberToken = null;
    if ($rememberMe) {
        $rememberToken = bin2hex(random_bytes(32));
        $rememberHash  = hash('sha256', $rememberToken);
        $rememberExp   = date('Y-m-d H:i:s', time() + REMEMBER_LIFETIME);
        $clientIp      = $_SERVER['REMOTE_ADDR'] ?? '';
        $pdo->prepare("UPDATE homeowner_accounts SET remember_token=?, remember_expires_at=?, remember_ip=? WHERE id=?")
            ->execute([$rememberHash, $rememberExp, $clientIp, $account['id']]);
    }

    // Send login notification email (async best-effort)
    if ($account['notify_login'] && $account['email']) {
        send_login_notification($pdo, $account);
    }

    // Fetch property + owner info
    $propQ = $pdo->prepare("SELECT p.*, o.first_name, o.last_name, o.email AS owner_email, o.phone FROM properties p LEFT JOIN owners o ON o.id=p.owner_id WHERE p.id=? LIMIT 1");
    $propQ->execute([$account['property_id']]);
    $prop = $propQ->fetch();

    $responseData = build_login_response($account, $prop, $token);
    if ($rememberToken) $responseData['remember_token'] = $rememberToken;
    resp($responseData);

// ── Login OTP verify ───────────────────────────────────────────────────────
case 'login_verify_otp':
    ip_rate_check($pdo, 'login');
    $otp = trim($input['otp'] ?? '');
    $pendingId = $_SESSION['pending_login_id'] ?? null;
    $rememberMe = $_SESSION['pending_login_remember'] ?? false;

    if (!$pendingId || !$otp) {
        resp(['status' => 'error', 'message' => 'Invalid session. Please try logging in again.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM homeowner_accounts WHERE id=? AND status='active' LIMIT 1");
    $stmt->execute([$pendingId]);
    $account = $stmt->fetch();
    if (!$account) resp(['status' => 'error', 'message' => 'Account not found.'], 404);

    if (!verify_otp($pdo, $account['email'], $otp, 'login')) {
        resp(['status' => 'error', 'message' => 'Invalid or expired verification code.'], 400);
    }

    // Clear pending state
    unset($_SESSION['pending_login_id'], $_SESSION['pending_login_remember']);

    // Reset lockout
    $pdo->prepare("UPDATE homeowner_accounts SET failed_attempts=0, locked_until=NULL WHERE id=?")->execute([$account['id']]);

    $token = create_session($pdo, (int)$account['id']);
    ip_rate_clear($pdo, 'login');

    $rememberToken = null;
    if ($rememberMe) {
        $rememberToken = bin2hex(random_bytes(32));
        $clientIp      = $_SERVER['REMOTE_ADDR'] ?? '';
        $pdo->prepare("UPDATE homeowner_accounts SET remember_token=?, remember_expires_at=?, remember_ip=? WHERE id=?")
            ->execute([hash('sha256', $rememberToken), date('Y-m-d H:i:s', time() + REMEMBER_LIFETIME), $clientIp, $account['id']]);
    }

    if ($account['notify_login'] && $account['email']) {
        send_login_notification($pdo, $account);
    }

    $propQ = $pdo->prepare("SELECT p.*, o.first_name, o.last_name FROM properties p LEFT JOIN owners o ON o.id=p.owner_id WHERE p.id=? LIMIT 1");
    $propQ->execute([$account['property_id']]);
    $prop = $propQ->fetch();

    $responseData = build_login_response($account, $prop, $token);
    if ($rememberToken) $responseData['remember_token'] = $rememberToken;
    resp($responseData);

// ── Remember-me session restore ────────────────────────────────────────────
case 'restore_remember':
    $rToken = trim($input['remember_token'] ?? '');
    if (!$rToken) resp(['status' => 'error', 'message' => 'No token.'], 400);
    $rHash = hash('sha256', $rToken);
    $stmt = $pdo->prepare("SELECT * FROM homeowner_accounts WHERE remember_token=? AND remember_expires_at > NOW() AND status='active' LIMIT 1");
    $stmt->execute([$rHash]);
    $account = $stmt->fetch();
    if (!$account) resp(['status' => 'error', 'message' => 'Remember token expired.', 'auth_error' => true]);

    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
    $storedIp = $account['remember_ip'] ?? '';

    // For homeowners: IP mismatch is a soft warning — still restore but flag it
    // (homeowners may switch between WiFi and mobile data)
    $ipMismatch = ($storedIp !== '' && $storedIp !== $clientIp);

    $token = create_session($pdo, (int)$account['id']);

    // Rotate remember token, update IP to current
    $newRemember = bin2hex(random_bytes(32));
    $pdo->prepare("UPDATE homeowner_accounts SET remember_token=?, remember_expires_at=?, remember_ip=? WHERE id=?")
        ->execute([hash('sha256', $newRemember), date('Y-m-d H:i:s', time() + REMEMBER_LIFETIME), $clientIp, $account['id']]);

    $propQ = $pdo->prepare("SELECT p.*, o.first_name, o.last_name FROM properties p LEFT JOIN owners o ON o.id=p.owner_id WHERE p.id=? LIMIT 1");
    $propQ->execute([$account['property_id']]);
    $prop = $propQ->fetch();

    $responseData = build_login_response($account, $prop, $token);
    $responseData['remember_token'] = $newRemember;
    if ($ipMismatch) $responseData['ip_changed'] = true;
    resp($responseData);

// ── Check session ──────────────────────────────────────────────────────────
case 'check_session':
    $token = trim($input['token'] ?? $_SERVER['HTTP_X_PORTAL_TOKEN'] ?? '');
    if (!$token) resp(['status' => 'error', 'message' => 'No token.'], 200);
    $account = validate_token($pdo, $token);
    if (!$account) resp(['status' => 'error', 'message' => 'Session expired.', 'auth_error' => true], 200);
    resp([
        'status'  => 'success',
        'account' => build_account_payload($account),
        'token'   => !empty($account['__impersonated']) ? $token : null,
    ]);

// ── Portal settings (public — branding only) ───────────────────────────────
case 'get_portal_settings':
    $keys = ['hoa_name', 'subdivision_name', 'logo', 'hoa_address', 'hoa_phone', 'pesos_per_sqm',
             'dues_billing_mode', 'flat_rate_amount',
             'portal_primary_color', 'portal_accent_color', 'portal_gradient_start', 'portal_gradient_end',
             'portal_banner_text', 'portal_welcome_message', 'portal_footer_text',
             'portal_sidebar_bg', 'portal_sidebar_text', 'portal_body_bg', 'portal_card_bg',
             'portal_text_color', 'portal_login_title', 'portal_btn_radius', 'portal_font',
             'portal_enabled', 'portal_feature_cards',
             'module_violations_enabled', 'module_stickers_enabled', 'module_events_enabled',
             'module_bookings_enabled', 'module_communications_enabled', 'module_announcements_enabled',
             'module_payment_proofs_enabled', 'module_concerns_enabled', 'module_invoices_enabled',
             'module_construction_permits_enabled', 'company_name', 'hoa_name'];
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $s = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ($placeholders)");
    $s->execute($keys);
    $rows = $s->fetchAll();
    $out = [];
    foreach ($rows as $r) $out[$r['setting_key']] = $r['setting_value'];
    // Canonical display name for SPAs (prefer hoa_name, fall back to company_name)
    if (empty($out['hoa_name']) && !empty($out['company_name'])) {
        $out['hoa_name'] = $out['company_name'];
    }
    resp(['status' => 'success', 'data' => $out]);

// ── Forgot Password — Step 1: send OTP ─────────────────────────────────────
case 'forgot_password':
    ip_rate_check($pdo, 'forgot_pw');
    $email = strtolower(trim($input['email'] ?? ''));
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        resp(['status' => 'error', 'message' => 'Please enter a valid email address.'], 400);
    }
    $stmt = $pdo->prepare("SELECT id, email, status FROM homeowner_accounts WHERE LOWER(email)=? LIMIT 1");
    $stmt->execute([$email]);
    $account = $stmt->fetch();
    // Always respond with success to prevent email enumeration
    if (!$account || $account['status'] !== 'active') {
        resp(['status' => 'success', 'message' => 'If an account with that email exists, a verification code has been sent.']);
    }
    send_otp($pdo, $account['email'], 'password_reset', (int)$account['id']);
    resp(['status' => 'success', 'message' => 'If an account with that email exists, a verification code has been sent.']);

// ── Forgot Password — Step 2: verify OTP + set new password ────────────────
case 'forgot_password_reset':
    ip_rate_check($pdo, 'forgot_pw');
    $email   = strtolower(trim($input['email'] ?? ''));
    $otp     = trim($input['otp'] ?? '');
    $newPass = $input['new_password'] ?? '';
    if (!$email || !$otp || !$newPass) {
        resp(['status' => 'error', 'message' => 'All fields are required.'], 400);
    }
    if (strlen($newPass) < 8) {
        resp(['status' => 'error', 'message' => 'Password must be at least 8 characters.'], 400);
    }
    if (!verify_otp($pdo, $email, $otp, 'password_reset')) {
        resp(['status' => 'error', 'message' => 'Invalid or expired verification code.'], 400);
    }
    $stmt = $pdo->prepare("SELECT id, status FROM homeowner_accounts WHERE LOWER(email)=? LIMIT 1");
    $stmt->execute([$email]);
    $account = $stmt->fetch();
    if (!$account || $account['status'] !== 'active') {
        resp(['status' => 'error', 'message' => 'Account not found or suspended.'], 404);
    }
    $hash = password_hash($newPass, PASSWORD_BCRYPT);
    $pdo->prepare("UPDATE homeowner_accounts SET password_hash=?, must_change_password=0, failed_attempts=0, locked_until=NULL, legacy_password_hash=NULL WHERE id=?")
        ->execute([$hash, $account['id']]);
    ip_rate_clear($pdo, 'forgot_pw');
    resp(['status' => 'success', 'message' => 'Password reset successfully! You can now sign in with your new password.']);

// ── Forgot Username — look up by property + email result ───────────────────
case 'forgot_username':
    ip_rate_check($pdo, 'forgot_un');
    $block    = (int)($input['block'] ?? 0);
    $lot      = (int)($input['lot'] ?? 0);
    $lastName = trim($input['last_name'] ?? '');
    if (!$block || !$lot || !$lastName) {
        resp(['status' => 'error', 'message' => 'Block, Lot, and Last Name are required.'], 400);
    }
    // Find property
    $propQ = $pdo->prepare("
        SELECT p.id FROM properties p
        JOIN owners o ON o.id = p.owner_id
        WHERE p.block=? AND p.lot=? AND LOWER(o.last_name)=LOWER(?) AND p.consolidated_with_id IS NULL
        LIMIT 1
    ");
    $propQ->execute([$block, $lot, $lastName]);
    $prop = $propQ->fetch();
    // Always respond with success to prevent enumeration
    if (!$prop) {
        resp(['status' => 'success', 'message' => 'If a matching account exists, the username has been sent to the registered email address.']);
    }
    $acctQ = $pdo->prepare("SELECT username, email FROM homeowner_accounts WHERE property_id=? AND status='active' LIMIT 1");
    $acctQ->execute([$prop['id']]);
    $acct = $acctQ->fetch();
    if (!$acct || !$acct['email']) {
        resp(['status' => 'success', 'message' => 'If a matching account exists, the username has been sent to the registered email address.']);
    }
    $hoaName = get_setting($pdo, 'company_name', 'HOA');
    $maskedUser = substr($acct['username'], 0, 2) . str_repeat('*', max(strlen($acct['username']) - 2, 3));
    $body = "
    <div style='font-family:Inter,system-ui,sans-serif;max-width:480px;margin:0 auto;'>
        <div style='background:linear-gradient(135deg,#4f46e5,#6366f1);padding:1.5rem;border-radius:1rem 1rem 0 0;text-align:center;'>
            <h2 style='color:#fff;margin:0;font-size:1.25rem;'>👤 Username Recovery</h2>
        </div>
        <div style='background:#fff;padding:2rem;border:1px solid #e2e8f0;'>
            <p style='color:#374151;margin:0 0 1rem;font-size:.9rem;'>You requested your username for the HOA Homeowner Portal.</p>
            <div style='text-align:center;padding:1.25rem;background:#f8fafc;border-radius:.75rem;margin-bottom:1.25rem;'>
                <p style='color:#64748b;font-size:.8rem;margin:0 0 .5rem;'>Your username is:</p>
                <span style='font-size:1.5rem;font-weight:800;color:#4f46e5;font-family:monospace;'>{$acct['username']}</span>
            </div>
            <p style='color:#64748b;font-size:.8rem;margin:0;'>If you did not request this, you can safely ignore this email.</p>
        </div>
        <div style='background:#f8fafc;padding:1rem;border-radius:0 0 1rem 1rem;border:1px solid #e2e8f0;border-top:none;text-align:center;'>
            <p style='color:#94a3b8;font-size:.7rem;margin:0;'>{$hoaName} Portal · Secured with email verification</p>
        </div>
    </div>";
    portal_send_email($pdo, $acct['email'], '', "{$hoaName} — Your Username", $body);
    ip_rate_clear($pdo, 'forgot_un');
    resp(['status' => 'success', 'message' => 'If a matching account exists, the username has been sent to the registered email address.']);

// ── PROTECTED ROUTES — require valid token ─────────────────────────────────
default:
    $account    = require_auth($pdo);
    $accountId  = (int)$account['id'];
    $propertyId = (int)$account['property_id'];
    $billingPid = billing_property_id($pdo, $propertyId);

    // Enforce the owner-set renter module allow-list server-side (was client-only)
    enforce_renter_modules($account, $action);

    // Enforce tenant-wide module-disabled state (L7 parity with app/php/api.php)
    enforce_module_enabled($pdo, $action);

    switch ($action) {

    // ── Logout ─────────────────────────────────────────────────────────────
    case 'logout':
        $pdo->prepare("UPDATE homeowner_accounts SET session_token=NULL, session_expires_at=NULL, last_activity_at=NULL, remember_token=NULL, remember_expires_at=NULL WHERE id=?")
            ->execute([$accountId]);
        resp(['status' => 'success', 'message' => 'Logged out.']);

    // ── Change password ────────────────────────────────────────────────────
    case 'change_password':
        $current = $input['current_password'] ?? '';
        $new     = $input['new_password'] ?? '';
        if (!$current || !$new) resp(['status' => 'error', 'message' => 'Both passwords are required.'], 400);
        if (strlen($new) < 8) resp(['status' => 'error', 'message' => 'New password must be at least 8 characters.'], 400);
        $row = $pdo->prepare("SELECT password_hash FROM homeowner_accounts WHERE id=? LIMIT 1");
        $row->execute([$accountId]);
        $stored = $row->fetchColumn();
        if (!password_verify($current, $stored)) {
            resp(['status' => 'error', 'message' => 'Current password is incorrect.'], 401);
        }
        $newHash = password_hash($new, PASSWORD_BCRYPT);
        $pdo->prepare("UPDATE homeowner_accounts SET password_hash=?, must_change_password=0 WHERE id=?")
            ->execute([$newHash, $accountId]);
        resp(['status' => 'success', 'message' => 'Password changed successfully.']);

    // ── Get member data ────────────────────────────────────────────────────
    case 'get_member_data':
        // Property + owner
        $propQ = $pdo->prepare("
            SELECT p.*, o.first_name, o.last_name, o.email AS owner_email, o.phone AS owner_phone
            FROM properties p LEFT JOIN owners o ON o.id=p.owner_id
            WHERE p.id=? LIMIT 1
        ");
        $propQ->execute([$propertyId]);
        $property = $propQ->fetch();

        // Check if consolidated secondary, fetch primary for display
        $primaryProp = null;
        if ($property['consolidated_with_id']) {
            $primaryQ = $pdo->prepare("SELECT p.*, o.first_name, o.last_name FROM properties p LEFT JOIN owners o ON o.id=p.owner_id WHERE p.id=? LIMIT 1");
            $primaryQ->execute([$property['consolidated_with_id']]);
            $primaryProp = $primaryQ->fetch();
        }

        // Balance
        $balance = get_balance($pdo, $billingPid);

        // Last 12 payments
        $paymentsQ = $pdo->prepare("SELECT id, payment_type, amount, or_number, receipt_type, payment_date, due_date_month, due_date_year FROM payments WHERE property_id=? ORDER BY payment_date DESC, id DESC LIMIT 24");
        $paymentsQ->execute([$billingPid]);
        $payments = $paymentsQ->fetchAll();

        // Last 24 arrears
        $arrearsQ = $pdo->prepare("SELECT id, month, year, amount, status FROM arrears WHERE property_id=? ORDER BY year DESC, month DESC LIMIT 24");
        $arrearsQ->execute([$billingPid]);
        $arrears = $arrearsQ->fetchAll();

        // Violations (own property)
        $vioQ = $pdo->prepare("SELECT id, violation_type, description, status, violation_date, resolved_date FROM violations WHERE property_id=? ORDER BY violation_date DESC LIMIT 20");
        $vioQ->execute([$propertyId]);
        $violations = $vioQ->fetchAll();

        // Car stickers
        $stickerQ = $pdo->prepare("SELECT id, sticker_number, plate_number, vehicle_make_model, year_issued FROM car_stickers WHERE property_id=? ORDER BY id DESC");
        $stickerQ->execute([$propertyId]);
        $stickers = $stickerQ->fetchAll();

        // For renters, honor the owner-set module allow-list so hidden
        // financial/delinquency data is not returned (was client-only).
        $isRenter = (($account['account_type'] ?? 'owner') === 'renter');
        $renterMods = $account['visible_modules_arr'] ?? [];
        $renterCan = static function (string $mod) use ($isRenter, $renterMods): bool {
            return !$isRenter || (is_array($renterMods) && in_array($mod, $renterMods, true));
        };

        resp(['status' => 'success', 'data' => [
            'property'      => $property,
            'primary_property' => $primaryProp,
            'balance'       => (!$renterCan('soa') || get_setting($pdo, 'mod_portal_show_balance') === '0') ? null : $balance,
            'allow_online_payment' => (get_setting($pdo, 'mod_portal_allow_online_payment') === '1'),
            'payments'      => $renterCan('soa') ? $payments : [],
            'arrears'       => $renterCan('soa') ? $arrears : [],
            'violations'    => $renterCan('violations') ? $violations : [],
            'stickers'      => $renterCan('stickers') ? $stickers : [],
        ]]);

    // ── Announcements ──────────────────────────────────────────────────────
    case 'get_announcements':
        // Drafts are officers-only: never shown to a homeowner.
        $q = $pdo->query("
            SELECT id, title, content, priority, category, expires_at, created_at, is_pinned, is_recalled
            FROM announcements
            WHERE is_recalled=0 AND (expires_at IS NULL OR expires_at >= CURDATE())" . announcements_published_only_sql($pdo) . "
            ORDER BY is_pinned DESC, created_at DESC
            LIMIT 40
        ");
        resp(['status' => 'success', 'data' => $q->fetchAll()]);

    // ── Events ─────────────────────────────────────────────────────────────
    case 'get_events':
        $q = $pdo->query("
            SELECT e.*, r.status AS my_rsvp, r.name AS my_rsvp_name
            FROM events e
            LEFT JOIN event_rsvps r ON r.event_id=e.id AND r.property_id={$propertyId}
            WHERE e.event_date >= CURDATE() - INTERVAL 7 DAY
            ORDER BY e.event_date ASC
            LIMIT 30
        ");
        resp(['status' => 'success', 'data' => $q->fetchAll()]);

    // ── Submit/update RSVP ─────────────────────────────────────────────────
    case 'submit_rsvp':
        $eventId = (int)($input['event_id'] ?? 0);
        $name    = trim($input['name'] ?? ($account['first_name'] . ' ' . $account['last_name']));
        $status  = $input['status'] ?? 'going';
        if (!$eventId) resp(['status' => 'error', 'message' => 'event_id required.'], 400);
        if (!in_array($status, ['going', 'maybe', 'not_going'], true))
            resp(['status' => 'error', 'message' => 'Invalid RSVP status.'], 400);

        // Verify event exists and is in the future
        $evQ = $pdo->prepare("SELECT id, max_rsvp FROM events WHERE id=? LIMIT 1");
        $evQ->execute([$eventId]);
        $ev = $evQ->fetch();
        if (!$ev) resp(['status' => 'error', 'message' => 'Event not found.'], 404);

        // Check max_rsvp
        if ($ev['max_rsvp'] && $status === 'going') {
            $goingCount = $pdo->prepare("SELECT COUNT(*) FROM event_rsvps WHERE event_id=? AND status='going' AND property_id!=?");
            $goingCount->execute([$eventId, $propertyId]);
            if ((int)$goingCount->fetchColumn() >= $ev['max_rsvp']) {
                resp(['status' => 'error', 'message' => 'This event is fully booked.'], 409);
            }
        }

        // Upsert
        $existing = $pdo->prepare("SELECT id FROM event_rsvps WHERE event_id=? AND property_id=? LIMIT 1");
        $existing->execute([$eventId, $propertyId]);
        if ($existing->fetch()) {
            $pdo->prepare("UPDATE event_rsvps SET status=?, name=? WHERE event_id=? AND property_id=?")
                ->execute([$status, $name, $eventId, $propertyId]);
        } else {
            $pdo->prepare("INSERT INTO event_rsvps (event_id, property_id, name, status) VALUES (?,?,?,?)")
                ->execute([$eventId, $propertyId, $name, $status]);
        }
        resp(['status' => 'success', 'message' => 'RSVP saved.']);

    // ── Communications (Admin ↔ Homeowner) ────────────────────────────────
    case 'get_messages':
        // Auto-cleanup: delete messages older than 7 days
        $pdo->exec("DELETE FROM communications WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");

        $channel = $_GET['channel'] ?? $input['channel'] ?? 'all';

        if ($channel === 'guard') {
            // Guard channel only — from gate_messages (both guard and homeowner messages)
            $q = $pdo->prepare("
                SELECT id, sender_name COLLATE utf8mb4_unicode_ci AS sender, message COLLATE utf8mb4_unicode_ci AS message,
                    CASE WHEN sender_type='guard' THEN 1 ELSE 0 END AS is_admin,
                    is_read, created_at, 'guard' AS source, sender_type
                FROM gate_messages
                WHERE property_id=?
                ORDER BY created_at ASC
                LIMIT 200
            ");
            $q->execute([$propertyId]);
            $messages = $q->fetchAll();
            $pdo->prepare("UPDATE gate_messages SET is_read=1, read_at=NOW() WHERE property_id=? AND sender_type='guard' AND is_read=0")
                ->execute([$propertyId]);
        } elseif ($channel === 'admin') {
            // Admin channel only — from communications table
            $q = $pdo->prepare("
                SELECT id, sender COLLATE utf8mb4_unicode_ci AS sender, message COLLATE utf8mb4_unicode_ci AS message, is_admin, is_read, created_at, 'admin' AS source
                FROM communications
                WHERE property_id=?
                ORDER BY created_at ASC
                LIMIT 200
            ");
            $q->execute([$propertyId]);
            $messages = $q->fetchAll();
            $pdo->prepare("UPDATE communications SET is_read=1 WHERE property_id=? AND is_admin=1 AND is_read=0")
                ->execute([$propertyId]);
        } else {
            // Legacy: merge both
            $q = $pdo->prepare("
                SELECT id, sender COLLATE utf8mb4_unicode_ci AS sender, message COLLATE utf8mb4_unicode_ci AS message, is_admin, is_read, created_at, 'admin' AS source
                FROM communications
                WHERE property_id=?
                UNION ALL
                SELECT id, sender_name COLLATE utf8mb4_unicode_ci AS sender, message COLLATE utf8mb4_unicode_ci AS message, 1 AS is_admin, is_read, created_at, 'guard' AS source
                FROM gate_messages
                WHERE property_id=? AND sender_type='guard'
                ORDER BY created_at ASC
                LIMIT 200
            ");
            $q->execute([$propertyId, $propertyId]);
            $messages = $q->fetchAll();
            $pdo->prepare("UPDATE communications SET is_read=1 WHERE property_id=? AND is_admin=1 AND is_read=0")->execute([$propertyId]);
            $pdo->prepare("UPDATE gate_messages SET is_read=1, read_at=NOW() WHERE property_id=? AND sender_type='guard' AND is_read=0")->execute([$propertyId]);
        }

        resp(['status' => 'success', 'data' => $messages]);

    // ── Get unread count ───────────────────────────────────────────────────
    case 'get_unread_count':
        $q = $pdo->prepare("SELECT COUNT(*) FROM communications WHERE property_id=? AND is_admin=1 AND is_read=0");
        $q->execute([$propertyId]);
        $adminUnread = (int)$q->fetchColumn();
        $gq = $pdo->prepare("SELECT COUNT(*) FROM gate_messages WHERE property_id=? AND sender_type='guard' AND is_read=0");
        $gq->execute([$propertyId]);
        $guardUnread = (int)$gq->fetchColumn();
        resp(['status' => 'success', 'unread' => $adminUnread + $guardUnread, 'admin_unread' => $adminUnread, 'guard_unread' => $guardUnread]);

    // ── Poll new messages (returns messages since a given ID) ──────────────
    case 'poll_messages':
        $sinceId = (int)($input['since_id'] ?? 0);
        $sinceTime = $input['since_time'] ?? null;
        $channel = $_GET['channel'] ?? $input['channel'] ?? 'all';

        $adminMsgs = [];
        $guardMsgs = [];

        if ($channel !== 'guard') {
            $q = $pdo->prepare("
                SELECT id, sender COLLATE utf8mb4_unicode_ci AS sender, message COLLATE utf8mb4_unicode_ci AS message, is_admin, is_read, created_at, 'admin' AS source
                FROM communications
                WHERE property_id=? AND id > ?
                ORDER BY created_at ASC LIMIT 50
            ");
            $q->execute([$propertyId, $sinceId]);
            $adminMsgs = $q->fetchAll();
        }

        if ($channel !== 'admin' && $sinceTime) {
            $gq = $pdo->prepare("
                SELECT id, sender_name COLLATE utf8mb4_unicode_ci AS sender, message COLLATE utf8mb4_unicode_ci AS message,
                    CASE WHEN sender_type='guard' THEN 1 ELSE 0 END AS is_admin,
                    is_read, created_at, 'guard' AS source, sender_type
                FROM gate_messages
                WHERE property_id=? AND created_at > ?
                ORDER BY created_at ASC LIMIT 50
            ");
            $gq->execute([$propertyId, $sinceTime]);
            $guardMsgs = $gq->fetchAll();
        }

        $newMsgs = array_merge($adminMsgs, $guardMsgs);
        usort($newMsgs, fn($a, $b) => strcmp($a['created_at'], $b['created_at']));

        if ($adminMsgs) {
            $pdo->prepare("UPDATE communications SET is_read=1 WHERE property_id=? AND is_admin=1 AND is_read=0")->execute([$propertyId]);
        }
        if ($guardMsgs) {
            $pdo->prepare("UPDATE gate_messages SET is_read=1, read_at=NOW() WHERE property_id=? AND sender_type='guard' AND is_read=0")->execute([$propertyId]);
        }

        resp(['status' => 'success', 'data' => $newMsgs]);

    // ── Send message ───────────────────────────────────────────────────────
    case 'send_message':
        $message = trim($input['message'] ?? '');
        if (!$message) resp(['status' => 'error', 'message' => 'Message cannot be empty.'], 400);
        if (strlen($message) > 5000) resp(['status' => 'error', 'message' => 'Message is too long (max 5000 chars).'], 400);

        $pdo->exec("DELETE FROM communications WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");

        $ownerName = trim(($account['first_name'] ?? '') . ' ' . ($account['last_name'] ?? ''));
        $sender    = $account['username'] . ($ownerName ? " ($ownerName)" : '');
        $channel   = $input['channel'] ?? 'admin';

        if ($channel === 'guard') {
            // Send only to gate_messages
            $pdo->prepare("INSERT INTO gate_messages (property_id, sender_type, sender_name, message, message_type, is_read, created_at)
                           VALUES (?, 'homeowner', ?, ?, 'general', 0, NOW())")
                ->execute([$propertyId, $ownerName ?: $account['username'], $message]);
            $newId = (int)$pdo->lastInsertId();
        } else {
            // Send to communications (for admin)
            $pdo->prepare("INSERT INTO communications (sheet_id, property_id, sender, message, is_admin, is_read, created_at)
                           VALUES (UUID(), ?, ?, ?, 0, 0, NOW())")
                ->execute([$propertyId, $sender, $message]);
            $newId = (int)$pdo->lastInsertId();
        }

        resp(['status' => 'success', 'message' => 'Message sent.', 'new_id' => $newId]);

    // ── Visitors ───────────────────────────────────────────────────────────
    case 'get_my_visitors':
        $date = $input['date'] ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');

        // Check if visitors table exists
        $tables = $pdo->query("SHOW TABLES LIKE 'visitors'")->fetchAll();
        if (!$tables) {
            resp(['status' => 'success', 'data' => [], 'note' => 'Visitor management not yet configured.']);
        }

        $q = $pdo->prepare("SELECT * FROM visitors WHERE property_id=? AND visit_date=? ORDER BY created_at DESC LIMIT 50");
        $q->execute([$propertyId, $date]);
        resp(['status' => 'success', 'data' => $q->fetchAll()]);

    case 'register_visitor':
        $visitorName  = trim($input['visitor_name'] ?? '');
        $purpose      = trim($input['purpose'] ?? '');
        $visitDate    = $input['visit_date'] ?? date('Y-m-d');
        $vehiclePlate = trim($input['vehicle_plate'] ?? '');

        if (!$visitorName) resp(['status' => 'error', 'message' => 'Visitor name is required.'], 400);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $visitDate)) $visitDate = date('Y-m-d');

        // Check if visitors table exists
        $tables = $pdo->query("SHOW TABLES LIKE 'visitors'")->fetchAll();
        if (!$tables) {
            resp(['status' => 'error', 'message' => 'Visitor management is not yet fully configured. Please contact the HOA office.']);
        }

        $ownerName = trim(($account['first_name'] ?? '') . ' ' . ($account['last_name'] ?? ''));
        $pdo->prepare("INSERT INTO visitors (property_id, visitor_name, purpose, visit_date, vehicle_plate, status, registered_by, created_at)
                       VALUES (?,?,?,?,?,'expected',?,NOW())")
            ->execute([$propertyId, $visitorName, $purpose, $visitDate, $vehiclePlate ?: null, $account['username']]);

        resp(['status' => 'success', 'message' => 'Visitor registered successfully.']);

    // ── Facility Bookings ──────────────────────────────────────────────────
    case 'get_my_bookings':
        $q = $pdo->prepare("
            SELECT id, amenity, title, start_time, end_time, status, payment_amount, remarks, created_at
            FROM bookings
            WHERE property_id=?
            ORDER BY start_time DESC
            LIMIT 20
        ");
        $q->execute([$propertyId]);
        resp(['status' => 'success', 'data' => $q->fetchAll()]);

    case 'submit_booking':
        $amenity   = trim($input['amenity'] ?? '');
        $title     = trim($input['title'] ?? '');
        $startTime = trim($input['start_time'] ?? '');
        $endTime   = trim($input['end_time'] ?? '');
        $remarks   = trim($input['remarks'] ?? '');

        if (!$amenity || !$startTime || !$endTime) {
            resp(['status' => 'error', 'message' => 'Amenity, start time, and end time are required.'], 400);
        }
        // Validate datetime format
        foreach ([$startTime, $endTime] as $dt) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $dt) && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $dt)) {
                resp(['status' => 'error', 'message' => 'Invalid date/time format.'], 400);
            }
        }
        if (strtotime($startTime) >= strtotime($endTime)) {
            resp(['status' => 'error', 'message' => 'End time must be after start time.'], 400);
        }
        if (strtotime($startTime) < time()) {
            resp(['status' => 'error', 'message' => 'Cannot book a time in the past.'], 400);
        }

        // H9: serialize check+insert per amenity to prevent the TOCTOU race
        // that let two residents book the same slot concurrently.
        $bookingLock = 'hoa_booking_' . substr(md5($amenity), 0, 24);
        $pdo->prepare("SELECT GET_LOCK(?, 5)")->execute([$bookingLock]);

        // Check for conflicts
        $conflict = $pdo->prepare("
            SELECT id FROM bookings
            WHERE amenity=? AND status NOT IN ('cancelled')
              AND start_time < ? AND end_time > ?
            LIMIT 1
        ");
        $conflict->execute([$amenity, $endTime, $startTime]);
        if ($conflict->fetch()) {
            $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$bookingLock]);
            resp(['status' => 'error', 'message' => 'This time slot is already booked. Please choose another time.'], 409);
        }

        $adminId = 1; // System-created booking on behalf of homeowner
        $pdo->prepare("INSERT INTO bookings (property_id, user_id, amenity, title, remarks, start_time, end_time, status, payment_amount) VALUES (?,?,?,?,?,?,?,'confirmed',0)")
            ->execute([$propertyId, $adminId, $amenity, $title ?: $amenity . ' booking', $remarks, str_replace('T', ' ', $startTime), str_replace('T', ' ', $endTime)]);

        $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$bookingLock]);
        resp(['status' => 'success', 'message' => 'Booking confirmed.']);

    case 'cancel_booking':
        $bookingId = (int)($input['booking_id'] ?? 0);
        if (!$bookingId) resp(['status' => 'error', 'message' => 'booking_id required.'], 400);

        $b = $pdo->prepare("SELECT id, status, start_time, property_id FROM bookings WHERE id=? LIMIT 1");
        $b->execute([$bookingId]);
        $booking = $b->fetch();
        if (!$booking || (int)$booking['property_id'] !== $propertyId) {
            resp(['status' => 'error', 'message' => 'Booking not found.'], 404);
        }
        if ($booking['status'] === 'cancelled') resp(['status' => 'error', 'message' => 'Already cancelled.'], 400);
        if (strtotime($booking['start_time']) <= time()) {
            resp(['status' => 'error', 'message' => 'Cannot cancel a booking that has already started.'], 400);
        }

        $pdo->prepare("UPDATE bookings SET status='cancelled' WHERE id=?")->execute([$bookingId]);
        resp(['status' => 'success', 'message' => 'Booking cancelled.']);

    // ── Documents ──────────────────────────────────────────────────────────
    case 'get_documents':
        $q = $pdo->query("SELECT id, title, category, description, file_path, original_filename, uploaded_at AS created_at FROM documents WHERE is_public=1 ORDER BY uploaded_at DESC LIMIT 50");
        resp(['status' => 'success', 'data' => $q->fetchAll()]);

    // ── SOA Request (auto-generate PDF & email) ─────────────────────────────
    case 'request_soa':
        $ownerName  = trim(($account['first_name'] ?? '') . ' ' . ($account['last_name'] ?? ''));
        $blockLot   = 'Block ' . ($account['block'] ?? '?') . ' Lot ' . ($account['lot'] ?? '?');
        $senderText = $account['username'] . " ($ownerName)";
        $homeEmail  = $account['owner_email'] ?: ($account['email'] ?? '');
        $hoaName    = get_setting($pdo, 'company_name', 'HOA');

        // Log SOA request in audit_log (not in chat) — H3: chained insert.
        audit_chain_insert(
            $pdo,
            (int)($account['id'] ?? 0),
            'SOA_REQUESTED',
            "Homeowner $blockLot ($ownerName) requested SOA via Portal"
        );

        // Attempt auto-generate SOA PDF and email it
        $pdfSent = false;
        $pdfPath = null;
        try {
            $billingPid = billing_property_id($pdo, $propertyId);
            $soaData = get_soa_data_for_property($pdo, $billingPid);
            if ($soaData && $homeEmail) {
                // Build settings array for PDF/email
                $stmtS = $pdo->query("SELECT setting_key, setting_value FROM settings");
                $settings = $stmtS->fetchAll(PDO::FETCH_KEY_PAIR);
                // Merge the effective (possibly platform-fallback) SMTP values so the
                // email template's "Contact us" footer shows a real address instead of
                // a blank mailto: link when this tenant has no SMTP of their own.
                $settings = array_merge($settings, get_effective_smtp_settings($pdo));

                // Apply the admin-configured SOA template (same lookup used by the
                // staff-side generator), so portal self-service SOAs stay in sync
                // with whatever custom wording is configured, instead of silently
                // falling back to the generic hardcoded layout.
                $soaTemplate = null;
                if (function_exists('resolve_soa_template')) {
                    $soaTemplate = resolve_soa_template($pdo, $soaData['property']);
                }

                $pdfPath = generate_soa_pdf($soaData, $settings, $soaTemplate);
                if ($pdfPath && file_exists($pdfPath)) {
                    // Build branded email body
                    $salutation = !empty($ownerName) ? "Dear " . htmlspecialchars($ownerName) . "," : "Dear Homeowner,";
                    $bodyContent = $salutation . "<br>"
                        . "<p>Please find your <strong>Statement of Account</strong> attached for your reference.</p>"
                        . "<div style='background:#fff8e1;border-left:4px solid #f59e0b;padding:12px 16px;margin:16px 0;border-radius:4px;font-size:14px;color:#333;'>"
                        . "<strong>&#9888; Important Payment Reminder</strong><br><br>"
                        . "Please make all payments <strong>only</strong> through the official HOA channels:<br>"
                        . "<ul style='margin:8px 0 8px 20px;'>"
                        . "<li><strong>Your HOA office</strong> and the official accounts your association publishes</li>"
                        . "</ul>"
                        . "<strong style='color:#b91c1c;'>Do NOT give payments to anyone who is not an authorized HOA officer or who approaches you outside of official HOA channels.</strong> "
                        . "The HOA will never send anyone to collect payments at your doorstep.<br><br>"
                        . "For inquiries, contact your homeowners association through its published office channels."
                        . "</div>"
                        . "Thank you.<br><br>Best regards,<br><strong>" . htmlspecialchars($hoaName) . "</strong>";

                    $subject = "Statement of Account — " . ($soaData['current_bill_period'] ?? date('F Y')) . " — $blockLot";
                    $htmlEmail = get_email_template($subject, $bodyContent, $settings);

                    // Send with PHPMailer + attachment
                    if (ensure_phpmailer()) {
                        $smtp = get_effective_smtp_settings($pdo);
                        $host = $smtp['smtp_host'];
                        $user = $smtp['smtp_user'];
                        $pass = $smtp['smtp_pass'];
                        if ($host && $user && $pass) {
                            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
                            $mail->isSMTP();
                            $mail->Host       = $host;
                            $mail->SMTPAuth   = true;
                            $mail->Username   = $user;
                            $mail->Password   = $pass;
                            $mail->SMTPSecure = $smtp['smtp_secure'];
                            $mail->Port       = (int)$smtp['smtp_port'];
                            $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
                            $mail->CharSet = 'UTF-8';
                            $mail->setFrom($user, $hoaName);
                            $mail->addAddress($homeEmail, $ownerName);
                            $mail->isHTML(true);
                            $mail->Subject = $subject;
                            $mail->Body    = $htmlEmail;
                            $mail->addAttachment($pdfPath);
                            $mail->send();
                            $pdfSent = true;
                        }
                    }

                    // Log SOA auto-delivery in audit_log (not in chat) — H3: chained insert.
                    audit_chain_insert(
                        $pdo,
                        (int)($account['id'] ?? 0),
                        'AUTO_SOA_SENT',
                        "Auto-SOA sent for property #{$propertyId} ($blockLot) to $homeEmail — period: " . ($soaData['current_bill_period'] ?? date('F Y'))
                    );
                }
            }
        } catch (\Exception $e) {
            error_log('Auto SOA generation failed: ' . $e->getMessage());
        } finally {
            if ($pdfPath && file_exists($pdfPath)) @unlink($pdfPath);
        }

        // Fallback: if PDF send failed, send confirmation email + notify admin
        if (!$pdfSent && $homeEmail) {
            $subject = 'SOA Request Received — ' . $blockLot;
            $html = '<p>Dear ' . htmlspecialchars($ownerName ?: 'Homeowner') . ',</p>'
                  . '<p>Your <strong>Statement of Account (SOA) request</strong> has been received.</p>'
                  . '<p>The HOA office will process your SOA and send it to this email address once ready.</p>'
                  . '<br><p>Thank you,<br><strong>' . htmlspecialchars($hoaName) . '</strong></p>';
            portal_send_email($pdo, $homeEmail, $ownerName, $subject, $html);
        }
        if (!$pdfSent) {
            $adminEmail = get_setting($pdo, 'hoa_email');
            if ($adminEmail) {
                $subject = '[Portal] SOA Requested — ' . $blockLot;
                $html = '<p>A homeowner requested a Statement of Account via the Portal.</p>'
                      . '<ul><li><strong>Property:</strong> ' . htmlspecialchars($blockLot) . '</li>'
                      . '<li><strong>Owner:</strong> ' . htmlspecialchars($ownerName) . '</li>'
                      . '<li><strong>Email:</strong> ' . htmlspecialchars($homeEmail ?: 'Not set') . '</li></ul>'
                      . '<p>Auto-generation failed. Please generate and send the SOA manually.</p>';
                portal_send_email($pdo, $adminEmail, $hoaName . ' Admin', $subject, $html);
            }
        }

        $msg = $pdfSent
            ? 'Your Statement of Account has been generated and sent to your email (' . htmlspecialchars($homeEmail) . '). Please check your inbox.'
            : 'SOA request submitted. The HOA office will process it and email it to you during office hours.';
        resp(['status' => 'success', 'message' => $msg, 'pdf_sent' => $pdfSent]);

    // ── Update account email ────────────────────────────────────────────────
    case 'update_email':
        $email = trim($input['email'] ?? '');
        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            resp(['status' => 'error', 'message' => 'Invalid email address.'], 400);
        }
        $pdo->prepare("UPDATE homeowner_accounts SET email=? WHERE id=?")->execute([$email ?: null, $accountId]);
        resp(['status' => 'success', 'message' => 'Email updated.']);

    // ── Toggle SOA email opt-in ─────────────────────────────────────────────
    case 'toggle_soa_email':
        $optIn = (int)($input['opt_in'] ?? 1);
        $pdo->prepare("UPDATE homeowner_accounts SET soa_email_opt_in=? WHERE id=?")->execute([$optIn ? 1 : 0, $accountId]);
        resp(['status' => 'success', 'message' => $optIn ? 'You will receive SOA emails.' : 'SOA email delivery has been turned off.']);

    // ── Upload profile picture ──────────────────────────────────────────────
    case 'upload_avatar':
        if (!isset($_FILES['avatar'])) resp(['status' => 'error', 'message' => 'No file uploaded.'], 400);
        $file = $_FILES['avatar'];
        $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed)) resp(['status' => 'error', 'message' => 'Invalid file type. Allowed: JPG, PNG, GIF, WEBP.'], 400);
        if ($file['size'] > 2 * 1024 * 1024) resp(['status' => 'error', 'message' => 'File too large. Maximum 2MB.'], 400);
        $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
        $filename = 'portal_avatar_' . $accountId . '_' . time() . '.' . $ext;
        $uploadDir = TENANT_UPLOADS_DIR . '/avatars/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        // Delete old avatar
        $old = $pdo->prepare("SELECT avatar FROM homeowner_accounts WHERE id=?"); $old->execute([$accountId]);
        $oldAvatar = $old->fetchColumn();
        if ($oldAvatar && file_exists(__DIR__ . '/../' . $oldAvatar)) @unlink(__DIR__ . '/../' . $oldAvatar);
        if (move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
            $avatarPath = 'uploads/avatars/' . $filename;
            $pdo->prepare("UPDATE homeowner_accounts SET avatar=? WHERE id=?")->execute([$avatarPath, $accountId]);
            resp(['status' => 'success', 'message' => 'Profile picture updated.', 'avatar' => $avatarPath]);
        }
        resp(['status' => 'error', 'message' => 'Failed to save file.'], 500);

    // ── Remove profile picture ──────────────────────────────────────────────
    case 'remove_avatar':
        $old = $pdo->prepare("SELECT avatar FROM homeowner_accounts WHERE id=?"); $old->execute([$accountId]);
        $oldAvatar = $old->fetchColumn();
        if ($oldAvatar && file_exists(__DIR__ . '/../' . $oldAvatar)) @unlink(__DIR__ . '/../' . $oldAvatar);
        $pdo->prepare("UPDATE homeowner_accounts SET avatar=NULL WHERE id=?")->execute([$accountId]);
        resp(['status' => 'success', 'message' => 'Profile picture removed.']);

    // ── Community stats (public-ish, requires auth just to prevent scraping) ─
    case 'get_community_stats':
        $baseCond = "(p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL";

        // Total properties
        $totalProps = $pdo->query("SELECT COUNT(*) FROM properties p WHERE $baseCond")->fetchColumn();

        // Occupancy
        $occupied = $pdo->query("SELECT COUNT(*) FROM properties p WHERE p.status='Occupied' AND p.move_in_date > '1970-01-01' AND $baseCond")->fetchColumn();
        $vacant = (int)$totalProps - (int)$occupied;

        // Billable (has acceptance date)
        $billable = $pdo->query("SELECT COUNT(*) FROM properties p WHERE p.buyers_acceptance_date IS NOT NULL AND p.buyers_acceptance_date != '0000-00-00' AND $baseCond")->fetchColumn();

        // Standing breakdown (Delinquent vs Good Standing vs N/A)
        $standingSQL = "
            SELECT
                CASE
                    WHEN p.buyers_acceptance_date IS NULL OR p.buyers_acceptance_date = '0000-00-00' THEN 'NA'
                    WHEN ((SELECT COUNT(*) FROM arrears WHERE property_id = p.id AND status = 'unpaid') >= 4
                          AND ((SELECT COALESCE(SUM(amount),0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                              - (SELECT COALESCE(SUM(amount),0) FROM payments WHERE property_id = p.id AND LOWER(payment_type) IN ('monthly_dues','monthly dues'))) > 0.01)
                         OR (p.membership_fee_paid = 0 OR p.membership_fee_paid IS NULL) THEN 'Delinquent'
                    ELSE 'Good Standing'
                END as standing,
                COUNT(*) as cnt
            FROM properties p WHERE $baseCond GROUP BY standing";
        $standingRows = $pdo->query($standingSQL)->fetchAll(PDO::FETCH_KEY_PAIR);
        $goodStanding = (int)($standingRows['Good Standing'] ?? 0);
        $delinquent = (int)($standingRows['Delinquent'] ?? 0);
        $naStanding = (int)($standingRows['NA'] ?? 0);

        // On Terms (delinquent but has active payment_terms)
        $onTerms = (int)$pdo->query("SELECT COUNT(DISTINCT pt.property_id) FROM payment_terms pt JOIN properties p ON pt.property_id = p.id WHERE pt.status = 'active' AND $baseCond")->fetchColumn();

        // Advance payers (balance < 0 means overpaid)
        $advanceSQL = "
            SELECT COUNT(*) FROM (
                SELECT p.id,
                    (SELECT COALESCE(SUM(amount),0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                    - (SELECT COALESCE(SUM(amount),0) FROM payments WHERE property_id = p.id AND LOWER(payment_type) IN ('monthly_dues','monthly dues')) as balance
                FROM properties p
                WHERE p.buyers_acceptance_date IS NOT NULL AND p.buyers_acceptance_date != '0000-00-00' AND $baseCond
            ) sub WHERE balance < -0.01";
        $advancePayers = (int)$pdo->query($advanceSQL)->fetchColumn();

        // Paid this month
        $curMonth = (int)date('n');
        $curYear = (int)date('Y');
        $paidStmt = $pdo->prepare("SELECT COUNT(DISTINCT p.property_id) FROM payments p JOIN properties pr ON p.property_id = pr.id WHERE MONTH(p.payment_date) = ? AND YEAR(p.payment_date) = ? AND LOWER(p.payment_type) IN ('monthly_dues','monthly dues') AND (pr.model IS NULL OR pr.model NOT LIKE '%CONSOLIDATED%') AND pr.consolidated_with_id IS NULL");
        $paidStmt->execute([$curMonth, $curYear]);
        $paidThisMonth = (int)$paidStmt->fetchColumn();

        // Upcoming events & announcements
        $openEvents = $pdo->query("SELECT COUNT(*) FROM events WHERE event_date >= CURDATE()")->fetchColumn();
        $announcements = $pdo->query("SELECT COUNT(*) FROM announcements WHERE is_recalled=0 AND (expires_at IS NULL OR expires_at >= CURDATE())" . announcements_published_only_sql($pdo))->fetchColumn();
        $totalDocs = $pdo->query("SELECT COUNT(*) FROM documents WHERE is_public=1")->fetchColumn();

        resp(['status' => 'success', 'data' => [
            'total_properties'     => (int)$totalProps,
            'occupied'             => (int)$occupied,
            'vacant'               => $vacant,
            'billable'             => (int)$billable,
            'good_standing'        => $goodStanding,
            'delinquent'           => $delinquent,
            'on_terms'             => $onTerms,
            'na_standing'          => $naStanding,
            'advance_payers'       => $advancePayers,
            'paid_this_month'      => $paidThisMonth,
            'current_month_label'  => date('F Y'),
            'upcoming_events'      => (int)$openEvents,
            'active_announcements' => (int)$announcements,
            'public_documents'     => (int)$totalDocs,
        ]]);

    // ── Heartbeat ──────────────────────────────────────────────────────────
    case 'heartbeat':
        // Update last_activity_at for real-time presence tracking
        $pdo->prepare("UPDATE homeowner_accounts SET last_activity_at = NOW() WHERE id = ?")
            ->execute([$accountId]);
        resp(['status' => 'ok', 'time' => date('c')]);

    // ── Toggle OTP login ───────────────────────────────────────────────────
    case 'toggle_otp_login':
        $enabled = !empty($input['enabled']) ? 1 : 0;
        // Require email to enable OTP
        if ($enabled) {
            $emailCheck = $pdo->prepare("SELECT email FROM homeowner_accounts WHERE id=?");
            $emailCheck->execute([$accountId]);
            $email = $emailCheck->fetchColumn();
            if (!$email) resp(['status' => 'error', 'message' => 'You must have an email address set before enabling login OTP.'], 400);
        }
        $pdo->prepare("UPDATE homeowner_accounts SET otp_login_enabled=? WHERE id=?")
            ->execute([$enabled, $accountId]);
        resp(['status' => 'success', 'message' => $enabled ? 'Login OTP enabled.' : 'Login OTP disabled.']);

    // ── Update notification preferences ────────────────────────────────────
    case 'update_notifications':
        $allowed = [
            'notify_login', 'notify_announcements', 'notify_events', 'notify_payments', 'notify_bookings',
            'notify_stickers', 'notify_concerns', 'notify_invoices', 'notify_construction',
            'notify_bond_refunds', 'notify_discounts', 'notify_property_transfer',
        ];
        $sets = [];
        $vals = [];
        foreach ($allowed as $col) {
            if (isset($input[$col])) {
                $sets[] = "{$col}=?";
                $vals[] = (int)!empty($input[$col]);
            }
        }
        if (empty($sets)) resp(['status' => 'error', 'message' => 'No preferences provided.'], 400);
        $vals[] = $accountId;
        $pdo->prepare("UPDATE homeowner_accounts SET " . implode(',', $sets) . " WHERE id=?")
            ->execute($vals);
        resp(['status' => 'success', 'message' => 'Notification preferences updated.']);

    // ── Payment Proofs — submit ─────────────────────────────────────────────
    case 'submit_payment_proof':
        if (!isset($_FILES['proof_image'])) resp(['status' => 'error', 'message' => 'No image uploaded.'], 400);
        $file = $_FILES['proof_image'];
        $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed)) resp(['status' => 'error', 'message' => 'Invalid file type. Allowed: JPG, PNG, GIF, WEBP.'], 400);
        if ($file['size'] > 5 * 1024 * 1024) resp(['status' => 'error', 'message' => 'File too large. Maximum 5 MB.'], 400);
        $amount = isset($_POST['amount']) ? floatval($_POST['amount']) : 0;
        if ($amount <= 0) resp(['status' => 'error', 'message' => 'Please enter a valid amount.'], 400);
        $referenceNo = trim($_POST['reference_no'] ?? '');
        $paymentMethod = trim($_POST['payment_method'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        if (strlen($notes) > 500) $notes = substr($notes, 0, 500);
        // Rate limit: max 5 proofs per day per account
        $dailyCount = $pdo->prepare("SELECT COUNT(*) FROM payment_proofs WHERE account_id = ? AND DATE(submitted_at) = CURDATE()");
        $dailyCount->execute([$accountId]);
        if ((int)$dailyCount->fetchColumn() >= 5) resp(['status' => 'error', 'message' => 'Daily submission limit reached (5 per day).'], 429);
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) $ext = 'jpg';
        $filename = 'proof_' . $propertyId . '_' . $accountId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $uploadDir = TENANT_UPLOADS_DIR . '/proofs/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        if (!move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
            resp(['status' => 'error', 'message' => 'Failed to save file.'], 500);
        }
        $imagePath = 'uploads/proofs/' . $filename;
        $pdo->prepare("INSERT INTO payment_proofs (property_id, account_id, amount, reference_no, payment_method, notes, image_path, submitted_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
            ->execute([$propertyId, $accountId, $amount, $referenceNo ?: null, $paymentMethod ?: null, $notes ?: null, $imagePath]);
        resp(['status' => 'success', 'message' => 'Payment proof submitted. The HOA office will review it shortly.']);

    // ── Payment Proofs — list my proofs ─────────────────────────────────────
    case 'get_my_payment_proofs':
        $stmt = $pdo->prepare("SELECT id, amount, reference_no, payment_method, notes, image_path, status, review_note, submitted_at, reviewed_at FROM payment_proofs WHERE account_id = ? ORDER BY submitted_at DESC LIMIT 50");
        $stmt->execute([$accountId]);
        resp(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

    // ── Payment Proofs — delete (only Pending allowed) ──────────────────────
    case 'delete_payment_proof':
        $proofId = isset($input['proof_id']) ? intval($input['proof_id']) : 0;
        if ($proofId <= 0) resp(['status' => 'error', 'message' => 'Invalid proof ID.'], 400);

        $stmt = $pdo->prepare("SELECT id, image_path, status FROM payment_proofs WHERE id = ? AND account_id = ?");
        $stmt->execute([$proofId, $accountId]);
        $proof = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$proof) resp(['status' => 'error', 'message' => 'Payment proof not found.'], 404);
        if ($proof['status'] !== 'Pending') resp(['status' => 'error', 'message' => 'Only pending proofs can be deleted. This proof has already been reviewed.'], 403);

        // Delete the uploaded file
        $filePath = __DIR__ . '/../' . $proof['image_path'];
        if (file_exists($filePath)) @unlink($filePath);

        $pdo->prepare("DELETE FROM payment_proofs WHERE id = ? AND account_id = ?")->execute([$proofId, $accountId]);
        resp(['status' => 'success', 'message' => 'Payment proof deleted.']);

    // ── Concerns — My Concerns ────────────────────────────────────────────
    case 'get_my_concerns':
        $stmt = $pdo->prepare("SELECT c.id, c.ticket_number, c.title, c.description, c.category, c.priority, c.status, c.resolution_notes, c.created_at, c.updated_at, c.resolved_at, c.closed_at,
                    (SELECT COUNT(*) FROM concern_comments cc WHERE cc.concern_id = c.id) AS comment_count
                FROM concerns c
                WHERE c.property_id = ?
                ORDER BY c.created_at DESC
                LIMIT 100");
        $stmt->execute([$propertyId]);
        resp(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

    // ── Concerns — Get Detail with Comments ───────────────────────────────
    case 'get_concern_detail':
        $cid = isset($input['id']) ? intval($input['id']) : 0;
        if ($cid <= 0) resp(['status' => 'error', 'message' => 'Invalid concern ID.'], 400);
        // Verify ownership
        $stmt = $pdo->prepare("SELECT * FROM concerns WHERE id = ? AND property_id = ?");
        $stmt->execute([$cid, $propertyId]);
        $concern = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$concern) resp(['status' => 'error', 'message' => 'Concern not found.'], 404);
        // Get comments
        $cmts = $pdo->prepare("SELECT id, author_type, author_name, comment, created_at FROM concern_comments WHERE concern_id = ? ORDER BY created_at ASC");
        $cmts->execute([$cid]);
        $concern['comments'] = $cmts->fetchAll(PDO::FETCH_ASSOC);
        resp(['status' => 'success', 'data' => $concern]);

    // ── Concerns — Submit New Concern ─────────────────────────────────────
    case 'submit_concern':
        $title = trim($input['title'] ?? '');
        $description = trim($input['description'] ?? '');
        $category = trim($input['category'] ?? 'general');
        $priority = $input['priority'] ?? 'medium';
        if ($title === '') resp(['status' => 'error', 'message' => 'Title is required.'], 400);
        if (strlen($title) > 255) resp(['status' => 'error', 'message' => 'Title is too long (max 255 characters).'], 400);
        if ($description === '') resp(['status' => 'error', 'message' => 'Description is required.'], 400);
        if (strlen($description) > 5000) resp(['status' => 'error', 'message' => 'Description is too long (max 5000 characters).'], 400);
        if (!in_array($priority, ['low', 'medium', 'high'])) $priority = 'medium'; // portal can't set urgent
        $allowedCats = ['general', 'billing', 'maintenance', 'security', 'noise', 'parking', 'common_area', 'suggestion', 'other'];
        if (!in_array($category, $allowedCats)) $category = 'general';

        require_once __DIR__ . '/new_features.php';
        try {
            $result = save_concern($pdo, [
                'property_id' => $propertyId,
                'title' => $title,
                'description' => $description,
                'category' => $category,
                'priority' => $priority,
            ], $accountId, 'portal');

            // Send submission confirmation email (best-effort)
            try {
                $accStmt = $pdo->prepare("SELECT email, display_name, username FROM homeowner_accounts WHERE id = ? LIMIT 1");
                $accStmt->execute([$accountId]);
                $acc = $accStmt->fetch(PDO::FETCH_ASSOC);
                if ($acc && !empty($acc['email'])) {
                    $hoaName     = get_setting($pdo, 'company_name', 'HOA');
                    $toName      = $acc['display_name'] ?: $acc['username'] ?: 'Homeowner';
                    $ticketNum   = htmlspecialchars($result['ticket_number']);
                    $ticketTitle = htmlspecialchars($title);
                    $catLabel    = ucwords(str_replace('_', ' ', $category));
                    $priLabel    = ucfirst($priority);
                    $portalUrl   = tenant_portal_url($pdo);
                    $body = "
                        <p>Dear <strong>" . htmlspecialchars($toName) . "</strong>,</p>
                        <p>Your concern has been received and a ticket has been created. Our team will review it shortly.</p>
                        <table style='border-collapse:collapse;width:100%;max-width:420px;margin:.75rem 0;font-size:.875rem;'>
                            <tr>
                                <td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;width:35%;'>Ticket #</td>
                                <td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'><strong>{$ticketNum}</strong></td>
                            </tr>
                            <tr>
                                <td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;'>Subject</td>
                                <td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'>{$ticketTitle}</td>
                            </tr>
                            <tr>
                                <td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;'>Category</td>
                                <td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'>{$catLabel}</td>
                            </tr>
                            <tr>
                                <td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;'>Priority</td>
                                <td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'>{$priLabel}</td>
                            </tr>
                            <tr>
                                <td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;'>Status</td>
                                <td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'><strong style='color:#1a7f64;'>Open</strong></td>
                            </tr>
                        </table>
                        <p>You will receive an email whenever your ticket status changes or the HOA replies.</p>
                        <p>You may also track your ticket anytime from the <a href='{$portalUrl}' style='color:#6366f1;font-weight:600;'>Homeowner Portal</a>.</p>
                    ";
                    portal_send_email($pdo, $acc['email'], $toName,
                        "[{$hoaName}] Ticket Confirmed: {$ticketNum}", $body);
                }
            } catch (Exception $mailEx) {
                error_log('concern submit email failed: ' . $mailEx->getMessage());
            }

            resp(['status' => 'success', 'message' => 'Concern submitted successfully.', 'data' => $result]);
        } catch (Exception $e) {
            error_log('portal submit_concern failed: ' . $e->getMessage());
            resp(['status' => 'error', 'message' => 'Could not submit concern. Please try again.'], 400);
        }

    // ── Concerns — Add Comment (Homeowner) ────────────────────────────────
    case 'add_concern_comment':
        $cid = isset($input['concern_id']) ? intval($input['concern_id']) : 0;
        $comment = trim($input['comment'] ?? '');
        if ($cid <= 0) resp(['status' => 'error', 'message' => 'Concern ID is required.'], 400);
        if ($comment === '') resp(['status' => 'error', 'message' => 'Comment cannot be empty.'], 400);
        if (strlen($comment) > 2000) resp(['status' => 'error', 'message' => 'Comment is too long (max 2000 characters).'], 400);
        // Verify ownership
        $chk = $pdo->prepare("SELECT id, status FROM concerns WHERE id = ? AND property_id = ?");
        $chk->execute([$cid, $propertyId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) resp(['status' => 'error', 'message' => 'Concern not found.'], 404);
        if (in_array($row['status'], ['closed'])) resp(['status' => 'error', 'message' => 'Cannot comment on a closed concern.'], 403);

        require_once __DIR__ . '/new_features.php';
        try {
            $commentId = add_concern_comment($pdo, $cid, ['comment' => $comment], $accountId, 'homeowner');
            resp(['status' => 'success', 'message' => 'Comment added.', 'data' => ['id' => $commentId]]);
        } catch (Exception $e) {
            error_log('portal add_concern_comment failed: ' . $e->getMessage());
            resp(['status' => 'error', 'message' => 'Could not add comment. Please try again.'], 400);
        }

    // ── Invoices — My Invoices ──────────────────────────────────────────────
    case 'get_my_invoices':
        $billingPid = billing_property_id($pdo, $propertyId);
        $stmt = $pdo->prepare("
            SELECT i.id, i.invoice_number, i.issue_date, i.due_date, i.period_start, i.period_end,
                   i.subtotal, i.discount_amount, i.penalty_amount, i.total_amount, i.amount_paid, i.balance_due,
                   i.status, i.source, i.notes, i.created_at
            FROM invoices i
            WHERE i.property_id = ?
              AND i.status NOT IN ('draft', 'void', 'cancelled')
            ORDER BY i.issue_date DESC, i.id DESC
            LIMIT 200
        ");
        $stmt->execute([$billingPid]);
        resp(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

    // ── Invoices — Detail with Line Items ─────────────────────────────────
    case 'get_my_invoice_detail':
        $invId = isset($input['id']) ? intval($input['id']) : 0;
        if ($invId <= 0) resp(['status' => 'error', 'message' => 'Invalid invoice ID.'], 400);
        $billingPid = billing_property_id($pdo, $propertyId);
        // Verify ownership
        $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? AND property_id = ?");
        $stmt->execute([$invId, $billingPid]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) resp(['status' => 'error', 'message' => 'Invoice not found.'], 404);
        // Get line items
        $items = $pdo->prepare("SELECT description, item_type, quantity, unit_price, amount FROM invoice_items WHERE invoice_id = ? ORDER BY sort_order ASC");
        $items->execute([$invId]);
        $invoice['items'] = $items->fetchAll(PDO::FETCH_ASSOC);
        // Get linked payments
        $pays = $pdo->prepare("
            SELECT ip.amount_applied, ip.applied_at, p.or_number, p.payment_date, p.payment_type
            FROM invoice_payments ip
            JOIN payments p ON ip.payment_id = p.id
            WHERE ip.invoice_id = ?
            ORDER BY ip.applied_at DESC
        ");
        $pays->execute([$invId]);
        $invoice['payments'] = $pays->fetchAll(PDO::FETCH_ASSOC);
        resp(['status' => 'success', 'data' => $invoice]);

    // ── Renter Access Management (owner only) ──────────────────────────────

    // List renter accounts created by the current owner
    case 'get_renter_accounts':
        if (($account['account_type'] ?? 'owner') !== 'owner') {
            resp(['status' => 'error', 'message' => 'Only the property owner can manage renter access.'], 403);
        }
        $stmt = $pdo->prepare("
            SELECT id, username, email, display_name, status, account_type, visible_modules,
                   last_login_at, last_activity_at, created_at
            FROM homeowner_accounts
            WHERE parent_account_id = ? AND account_type = 'renter'
            ORDER BY created_at DESC
        ");
        $stmt->execute([$accountId]);
        $renters = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($renters as &$r) {
            $r['visible_modules'] = $r['visible_modules'] ? json_decode($r['visible_modules'], true) : null;
        }
        resp(['status' => 'success', 'data' => $renters]);

    // Owner creates a renter login for their property
    case 'create_renter_account':
        if (($account['account_type'] ?? 'owner') !== 'owner') {
            resp(['status' => 'error', 'message' => 'Only the property owner can create renter accounts.'], 403);
        }

        $username    = trim($input['username'] ?? '');
        $password    = $input['password'] ?? '';
        $email       = trim($input['email'] ?? '');
        $displayName = trim($input['display_name'] ?? '');

        if (!$username || !$password) {
            resp(['status' => 'error', 'message' => 'Username and password are required.'], 400);
        }
        if (strlen($username) < 4 || strlen($username) > 50 || !preg_match('/^[a-zA-Z0-9_.]+$/', $username)) {
            resp(['status' => 'error', 'message' => 'Username must be 4–50 characters (letters, numbers, underscores, dots).'], 400);
        }
        if (strlen($password) < 8) {
            resp(['status' => 'error', 'message' => 'Password must be at least 8 characters.'], 400);
        }
        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            resp(['status' => 'error', 'message' => 'Invalid email address.'], 400);
        }

        // Limit renters per property (max 5)
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM homeowner_accounts WHERE parent_account_id = ? AND account_type = 'renter'");
        $countStmt->execute([$accountId]);
        if ($countStmt->fetchColumn() >= 5) {
            resp(['status' => 'error', 'message' => 'Maximum 5 renter accounts per property.'], 400);
        }

        // Username uniqueness (global)
        $existingUser = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE LOWER(username) = LOWER(?) LIMIT 1");
        $existingUser->execute([$username]);
        if ($existingUser->fetch()) {
            resp(['status' => 'error', 'message' => 'Username is already taken.'], 409);
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);

        // Default visible modules for renters (non-financial)
        $defaultModules = ['announcements','messages','concerns','events','community','visitors','bookings','documents'];
        $visibleModules = json_encode($defaultModules);

        $pdo->prepare("
            INSERT INTO homeowner_accounts
                (property_id, username, password_hash, email, display_name, status, account_type, parent_account_id, visible_modules)
            VALUES (?, ?, ?, ?, ?, 'active', 'renter', ?, ?)
        ")->execute([
            $account['property_id'],
            $username,
            $hash,
            $email ?: null,
            $displayName ?: null,
            $accountId,
            $visibleModules
        ]);

        resp(['status' => 'success', 'message' => 'Renter account created successfully.']);

    // Owner updates which modules a renter can see
    case 'update_renter_modules':
        if (($account['account_type'] ?? 'owner') !== 'owner') {
            resp(['status' => 'error', 'message' => 'Only the property owner can manage renter access.'], 403);
        }

        $renterId = intval($input['renter_id'] ?? 0);
        $modules  = $input['visible_modules'] ?? [];

        if (!$renterId || !is_array($modules)) {
            resp(['status' => 'error', 'message' => 'Invalid input.'], 400);
        }

        // Verify the renter belongs to this owner
        $check = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE id = ? AND parent_account_id = ? AND account_type = 'renter'");
        $check->execute([$renterId, $accountId]);
        if (!$check->fetch()) {
            resp(['status' => 'error', 'message' => 'Renter account not found.'], 404);
        }

        // Whitelist valid module keys
        $validModules = ['announcements','messages','soa','invoices','payment_proofs','calculator','violations','stickers','concerns','events','community','visitors','bookings','documents'];
        $modules = array_values(array_intersect($modules, $validModules));

        $pdo->prepare("UPDATE homeowner_accounts SET visible_modules = ? WHERE id = ?")
            ->execute([json_encode($modules), $renterId]);

        resp(['status' => 'success', 'message' => 'Renter access updated.']);

    // Owner toggles renter account status (active/suspended)
    case 'toggle_renter_status':
        if (($account['account_type'] ?? 'owner') !== 'owner') {
            resp(['status' => 'error', 'message' => 'Only the property owner can manage renter access.'], 403);
        }

        $renterId  = intval($input['renter_id'] ?? 0);
        $newStatus = trim($input['status'] ?? '');

        if (!$renterId || !in_array($newStatus, ['active', 'suspended'])) {
            resp(['status' => 'error', 'message' => 'Invalid input.'], 400);
        }

        $check = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE id = ? AND parent_account_id = ? AND account_type = 'renter'");
        $check->execute([$renterId, $accountId]);
        if (!$check->fetch()) {
            resp(['status' => 'error', 'message' => 'Renter account not found.'], 404);
        }

        // If suspending, kill their active session
        if ($newStatus === 'suspended') {
            $pdo->prepare("UPDATE homeowner_accounts SET status = 'suspended', session_token = NULL, session_expires_at = NULL WHERE id = ?")
                ->execute([$renterId]);
        } else {
            $pdo->prepare("UPDATE homeowner_accounts SET status = 'active' WHERE id = ?")
                ->execute([$renterId]);
        }

        resp(['status' => 'success', 'message' => 'Renter account ' . $newStatus . '.']);

    // Owner deletes a renter account
    case 'delete_renter_account':
        if (($account['account_type'] ?? 'owner') !== 'owner') {
            resp(['status' => 'error', 'message' => 'Only the property owner can manage renter access.'], 403);
        }

        $renterId = intval($input['renter_id'] ?? 0);
        if (!$renterId) {
            resp(['status' => 'error', 'message' => 'Renter ID is required.'], 400);
        }

        $check = $pdo->prepare("SELECT id FROM homeowner_accounts WHERE id = ? AND parent_account_id = ? AND account_type = 'renter'");
        $check->execute([$renterId, $accountId]);
        if (!$check->fetch()) {
            resp(['status' => 'error', 'message' => 'Renter account not found.'], 404);
        }

        $pdo->prepare("DELETE FROM homeowner_accounts WHERE id = ? AND account_type = 'renter'")
            ->execute([$renterId]);

        resp(['status' => 'success', 'message' => 'Renter account deleted.']);

    // ── Neighborhood Map (sanitized) ──────────────────────────────────────
    case 'get_portal_map_data':
        $stmt = $pdo->query("
            SELECT
                p.id,
                p.block,
                p.lot,
                p.lot_area,
                p.model,
                p.status AS db_status,
                o.first_name,
                o.last_name,
                p.buyers_acceptance_date,
                COALESCE(p.membership_fee_paid, 0) AS membership_fee_paid,
                COALESCE(charges.total_charges, 0) - COALESCE(pmts.total_dues_payments, 0) AS balance,
                COALESCE(unpaid.unpaid_months, 0) AS unpaid_months,
                COALESCE(concerns.open_concerns, 0) AS open_concerns
            FROM properties p
            LEFT JOIN owners o ON p.owner_id = o.id
            LEFT JOIN (
                SELECT property_id, SUM(amount) AS total_charges
                FROM arrears WHERE status != 'voided' GROUP BY property_id
            ) charges ON p.id = charges.property_id
            LEFT JOIN (
                SELECT property_id, SUM(amount) AS total_dues_payments
                FROM payments WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues') GROUP BY property_id
            ) pmts ON p.id = pmts.property_id
            LEFT JOIN (
                SELECT property_id, COUNT(*) AS unpaid_months
                FROM arrears WHERE status = 'unpaid' GROUP BY property_id
            ) unpaid ON p.id = unpaid.property_id
            LEFT JOIN (
                SELECT property_id, COUNT(*) AS open_concerns
                FROM maintenance_requests WHERE status IN ('open','in_progress') GROUP BY property_id
            ) concerns ON p.id = concerns.property_id
            WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
              AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
            ORDER BY p.block + 0, p.lot + 0
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $pt_good_standing = get_setting($pdo, 'payment_terms_good_standing') === '1';
        // mod_good_standing_max_arrears_months overrides the legacy 4-month rule.
        $delThreshold = (int)(get_setting($pdo, 'mod_good_standing_max_arrears_months') ?: 0);
        if ($delThreshold <= 0) {
            $delThreshold = (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
        }
        $activeTermsRes = $pdo->query("SELECT DISTINCT property_id FROM payment_terms WHERE status = 'active'");
        $activeTermsSet = array_flip(array_column($activeTermsRes->fetchAll(PDO::FETCH_ASSOC), 'property_id'));

        // Determine own property IDs (handles consolidated lots)
        $ownPropIds = [$propertyId => true, $billingPid => true];
        if (!empty($account['consolidated_with_id'])) {
            $ownPropIds[(int)$account['consolidated_with_id']] = true;
        }

        $map_result = [];
        foreach ($rows as $row) {
            $pid     = (int)$row['id'];
            $block   = (int)$row['block'];
            $lot_val = $row['lot'];
            $key     = 'b' . $block . '-l' . $lot_val;
            $balance = (float)$row['balance'];
            $unpaid  = (int)$row['unpaid_months'];
            $db_status = strtolower(trim($row['db_status'] ?? ''));
            $is_na   = empty($row['buyers_acceptance_date']) || $row['buyers_acceptance_date'] === '0000-00-00';
            $is_no_owner = empty($row['first_name']) && empty($row['last_name']);
            // DB status is authoritative. Empty status falls back to owner/acceptance heuristic.
            if ($db_status === 'occupied') {
                $effectively_vacant = false;
            } elseif (in_array($db_status, ['vacant','for sale','lot only'])) {
                $effectively_vacant = true;
            } else {
                $effectively_vacant = ($is_na || $is_no_owner);
            }
            $is_membership_unpaid = !$effectively_vacant && (empty($row['membership_fee_paid']) || $row['membership_fee_paid'] == 0);
            $is_delinquent = !$effectively_vacant && (($unpaid >= $delThreshold && $balance > 0.01) || $is_membership_unpaid);
            $has_terms = isset($activeTermsSet[$pid]);
            $is_on_terms = $is_delinquent && $has_terms;
            if ($is_on_terms && $pt_good_standing) $is_delinquent = false;

            if ($effectively_vacant) {
                $map_status = 'vacant';
            } elseif ($is_on_terms) {
                $map_status = 'on-terms';
            } elseif ($is_delinquent) {
                $map_status = 'delinquent';
            } else {
                $map_status = 'good';
            }

            $is_own = isset($ownPropIds[$pid]);
            if ($is_own) {
                $owner_name = null;
                if (!empty($row['last_name']) || !empty($row['first_name'])) {
                    $owner_name = strtoupper(trim(($row['last_name'] ?? '') . ', ' . ($row['first_name'] ?? '')));
                }
                $map_result[$key] = [
                    'property_id' => $pid,
                    'block'       => $block,
                    'lot'         => $lot_val,
                    'owner'       => $owner_name,
                    'status'      => $map_status,
                    'lot_area'    => $row['lot_area'] ?? null,
                    'model'       => $row['model'] ?? null,
                    'balance'     => max(0.0, round($balance, 2)),
                    'unpaid'      => $unpaid,
                    'concerns'    => (int)$row['open_concerns'],
                    'is_own'      => true,
                ];
            } else {
                // Privacy: expose status + property info — no names or financial data
                $map_result[$key] = [
                    'property_id' => $pid,
                    'block'       => $block,
                    'lot'         => $lot_val,
                    'status'      => $map_status,
                    'lot_area'    => $row['lot_area'] ?? null,
                    'model'       => $row['model'] ?? null,
                    'has_owner'   => !$is_no_owner,
                    'is_own'      => false,
                ];
            }
        }

        // Build alias keys for consolidated lots (same as officer map)
        $consStmt = $pdo->query("
            SELECT p1.block, p1.lot AS secondary_lot, p2.lot AS primary_lot
            FROM properties p1
            JOIN properties p2 ON p1.consolidated_with_id = p2.id
            WHERE p1.consolidated_with_id IS NOT NULL AND p1.consolidated_with_id != 0
        ");
        foreach ($consStmt->fetchAll(PDO::FETCH_ASSOC) as $pair) {
            $b = (int)$pair['block'];
            $secLot = $pair['secondary_lot'];
            $priLot = $pair['primary_lot'];
            $primaryKey = 'b' . $b . '-l' . $priLot;
            if (!isset($map_result[$primaryKey])) continue;

            $lots = [(int)$secLot, (int)$priLot];
            sort($lots);
            $aliasKey = 'b' . $b . '-l' . $lots[0] . '-' . $lots[1];
            $map_result[$aliasKey] = $map_result[$primaryKey];
            $map_result[$aliasKey]['lot'] = $lots[0] . '-' . $lots[1];

            $secKey = 'b' . $b . '-l' . $secLot;
            if (!isset($map_result[$secKey])) {
                $map_result[$secKey] = $map_result[$primaryKey];
                $map_result[$secKey]['lot'] = $secLot;
            }
        }

        // Upcoming events with location (for map pins)
        $evStmt = $pdo->query("
            SELECT id, title, event_date, event_time, location
            FROM events
            WHERE event_date >= CURDATE() AND location IS NOT NULL AND location != ''
            ORDER BY event_date ASC LIMIT 5
        ");
        $upcoming_events = $evStmt->fetchAll(PDO::FETCH_ASSOC);

        // Occupancy stats (deduplicate by property_id to avoid counting consolidated aliases)
        $seenPids = [];
        $occupiedCount = 0;
        $vacantCount = 0;
        foreach ($map_result as $entry) {
            $pid = $entry['property_id'];
            if (isset($seenPids[$pid])) continue;
            $seenPids[$pid] = true;
            if (!$entry['status'] || $entry['status'] === 'vacant') $vacantCount++;
            else $occupiedCount++;
        }
        $totalLots = count($seenPids);

        resp(['status' => 'success', 'data' => $map_result, 'stats' => [
            'total' => $totalLots,
            'occupied' => $occupiedCount,
            'vacant' => $vacantCount,
        ], 'events' => $upcoming_events]);

    // ── Construction Permits (homeowner self-service) ──────────────────────
    // Schema aligned with app/php/modules/construction_permits.php
    case 'get_permit_form_options':
        $bondRows = $pdo->query(
            "SELECT REPLACE(code, 'BOND_', '') AS code, name, unit_amount AS total_amount
             FROM products_services
             WHERE code LIKE 'BOND_%' AND status = 'active'
             ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($bondRows as &$br) {
            $br['code'] = strtolower((string)$br['code']);
        }
        unset($br);
        resp([
            'status' => 'success',
            'data' => [
                'bond_types' => $bondRows,
                'permit_types' => [
                    ['code' => 'minor_renovation', 'label' => 'Minor Renovation'],
                    ['code' => 'major_renovation', 'label' => 'Major Renovation'],
                    ['code' => 'new_construction', 'label' => 'New Construction'],
                ],
                'statuses' => [
                    'draft', 'pre_clearance', 'awaiting_docs', 'technical_review',
                    'revision_requested', 'awaiting_payment', 'final_approval',
                    'active', 'completed', 'bond_released', 'rejected', 'cancelled',
                ],
            ],
        ]);

    case 'get_construction_permits':
        $stmt = $pdo->prepare(
            "SELECT cp.id, cp.permit_number, cp.bond_type_code, cp.project_description,
                    cp.permit_type, cp.status, cp.bond_amount, cp.estimated_start_date,
                    cp.estimated_end_date, cp.created_at, cp.updated_at, cp.submitted_via,
                    ps.name AS bond_type_name
             FROM construction_permits cp
             LEFT JOIN products_services ps ON ps.code = CONCAT('BOND_', UPPER(cp.bond_type_code))
             WHERE cp.property_id = ?
             ORDER BY cp.created_at DESC
             LIMIT 50"
        );
        $stmt->execute([$propertyId]);
        resp(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

    case 'get_permit_detail':
        $pid = (int)($input['id'] ?? 0);
        if (!$pid) resp(['status' => 'error', 'message' => 'Permit ID is required.'], 400);
        $stmt = $pdo->prepare(
            "SELECT cp.*, ps.name AS bond_type_name, ps.unit_amount AS bond_type_amount,
                    CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label
             FROM construction_permits cp
             LEFT JOIN products_services ps ON ps.code = CONCAT('BOND_', UPPER(cp.bond_type_code))
             LEFT JOIN properties p ON p.id = cp.property_id
             WHERE cp.id = ? AND cp.property_id = ?"
        );
        $stmt->execute([$pid, $propertyId]);
        $permit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$permit) resp(['status' => 'error', 'message' => 'Permit not found.'], 404);

        $docs = $pdo->prepare(
            "SELECT id, document_type, label, file_path, original_filename, file_size, mime_type,
                    uploaded_by_type, uploaded_by_id, created_at
             FROM construction_documents WHERE permit_id = ? ORDER BY created_at DESC"
        );
        $docs->execute([$pid]);
        $permit['documents'] = $docs->fetchAll(PDO::FETCH_ASSOC);

        $cmts = $pdo->prepare(
            "SELECT id, author_type, author_name, comment, is_system, created_at
             FROM construction_comments WHERE permit_id = ? ORDER BY created_at ASC"
        );
        $cmts->execute([$pid]);
        $permit['comments'] = $cmts->fetchAll(PDO::FETCH_ASSOC);

        $wkrs = $pdo->prepare(
            "SELECT * FROM construction_workers WHERE permit_id = ? ORDER BY id"
        );
        $wkrs->execute([$pid]);
        $permit['workers'] = $wkrs->fetchAll(PDO::FETCH_ASSOC);

        resp(['status' => 'success', 'data' => $permit]);

    case 'submit_permit_application':
        $bond_type_code = strtolower(trim((string)($input['bond_type_code'] ?? '')));
        $project_desc   = trim((string)($input['project_description'] ?? ''));
        $contractor     = trim((string)($input['contractor_name'] ?? ''));
        $contact        = trim((string)($input['contractor_contact'] ?? ''));
        $est_start      = trim((string)($input['estimated_start_date'] ?? '')) ?: null;
        $est_end        = trim((string)($input['estimated_end_date'] ?? '')) ?: null;
        $permit_type    = trim((string)($input['permit_type'] ?? 'minor_renovation'));

        $valid_types = ['minor_renovation', 'major_renovation', 'new_construction'];
        if (!in_array($permit_type, $valid_types, true)) {
            resp(['status' => 'error', 'message' => 'Invalid permit type.'], 400);
        }
        if ($bond_type_code === '') resp(['status' => 'error', 'message' => 'Bond type is required.'], 400);
        if ($project_desc === '') resp(['status' => 'error', 'message' => 'Project description is required.'], 400);
        if (strlen($project_desc) > 2000) resp(['status' => 'error', 'message' => 'Description is too long.'], 400);

        $bt = $pdo->prepare(
            "SELECT code, unit_amount AS total_amount FROM products_services
             WHERE code = ? AND status = 'active' LIMIT 1"
        );
        $bt->execute(['BOND_' . strtoupper($bond_type_code)]);
        $bondType = $bt->fetch(PDO::FETCH_ASSOC);
        if (!$bondType) resp(['status' => 'error', 'message' => 'Invalid bond type.'], 400);

        $activeChk = $pdo->prepare(
            "SELECT id, permit_number, status FROM construction_permits
             WHERE property_id = ? AND status NOT IN ('cancelled','rejected','completed','bond_released')
             LIMIT 1"
        );
        $activeChk->execute([$propertyId]);
        $existing = $activeChk->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            resp([
                'status' => 'error',
                'message' => "You already have an active permit ({$existing['permit_number']} — {$existing['status']}).",
            ], 409);
        }

        $year = date('Y');
        $lastStmt = $pdo->prepare(
            "SELECT permit_number FROM construction_permits
             WHERE permit_number LIKE ? ORDER BY id DESC LIMIT 1"
        );
        $lastStmt->execute(["CP-{$year}-%"]);
        $last = $lastStmt->fetchColumn();
        $next = 1;
        if ($last && preg_match('/CP-\d{4}-(\d+)$/', (string)$last, $m)) {
            $next = (int)$m[1] + 1;
        }
        $permit_number = sprintf('CP-%s-%04d', $year, $next);

        $displayName = trim((string)($account['display_name'] ?? $account['username'] ?? 'Homeowner'));

        try {
            $pdo->beginTransaction();
            $ins = $pdo->prepare(
                "INSERT INTO construction_permits
                 (permit_number, property_id, bond_type_code, project_description,
                  contractor_name, contractor_contact, estimated_start_date, estimated_end_date,
                  bond_amount, permit_type, status, created_by, submitted_via)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pre_clearance', NULL, 'portal')"
            );
            $ins->execute([
                $permit_number, $propertyId, $bond_type_code, $project_desc,
                $contractor ?: null, $contact ?: null, $est_start, $est_end,
                $bondType['total_amount'], $permit_type,
            ]);
            $newId = (int)$pdo->lastInsertId();

            $pdo->prepare(
                "INSERT INTO construction_comments
                 (permit_id, author_type, author_id, author_name, comment, is_system)
                 VALUES (?, 'homeowner', ?, ?, ?, 1)"
            )->execute([
                $newId,
                $accountId,
                $displayName,
                "Application submitted via Homeowner Portal by {$displayName}.",
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('portal submit_permit_application: ' . $e->getMessage());
            resp(['status' => 'error', 'message' => 'Unable to submit application right now.'], 500);
        }

        resp([
            'status' => 'success',
            'message' => 'Application submitted successfully.',
            'id' => $newId,
            'permit_number' => $permit_number,
        ]);

    case 'resubmit_permit':
        $pid = (int)($input['id'] ?? 0);
        $note = trim((string)($input['note'] ?? ''));
        if (!$pid) resp(['status' => 'error', 'message' => 'Permit ID is required.'], 400);
        $chk = $pdo->prepare("SELECT id, status FROM construction_permits WHERE id = ? AND property_id = ?");
        $chk->execute([$pid, $propertyId]);
        $pmt = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$pmt) resp(['status' => 'error', 'message' => 'Permit not found.'], 404);
        if ($pmt['status'] !== 'revision_requested') {
            resp(['status' => 'error', 'message' => 'Only permits with revision requested can be resubmitted.'], 400);
        }
        $displayName = trim((string)($account['display_name'] ?? $account['username'] ?? 'Homeowner'));
        $pdo->prepare("UPDATE construction_permits SET status = 'awaiting_docs', updated_at = NOW() WHERE id = ?")
            ->execute([$pid]);
        $pdo->prepare(
            "INSERT INTO construction_comments
             (permit_id, author_type, author_id, author_name, comment, is_system)
             VALUES (?, 'system', 0, 'System', ?, 1)"
        )->execute([$pid, "Resubmitted by homeowner {$displayName}." . ($note !== '' ? " Note: {$note}" : '')]);
        if ($note !== '') {
            $pdo->prepare(
                "INSERT INTO construction_comments
                 (permit_id, author_type, author_id, author_name, comment, is_system)
                 VALUES (?, 'homeowner', ?, ?, ?, 0)"
            )->execute([$pid, $accountId, $displayName, $note]);
        }
        resp(['status' => 'success', 'message' => 'Application resubmitted for review.']);

    case 'upload_permit_document':
        $pid = (int)($input['permit_id'] ?? $_POST['permit_id'] ?? 0);
        if (!$pid) resp(['status' => 'error', 'message' => 'Permit ID is required.'], 400);
        $chk = $pdo->prepare("SELECT id, status FROM construction_permits WHERE id = ? AND property_id = ?");
        $chk->execute([$pid, $propertyId]);
        $pmt = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$pmt) resp(['status' => 'error', 'message' => 'Permit not found.'], 404);
        $blocked = ['active', 'completed', 'bond_released', 'cancelled', 'rejected'];
        if (in_array($pmt['status'], $blocked, true)) {
            resp(['status' => 'error', 'message' => 'Cannot upload documents for this permit status.'], 400);
        }
        if (empty($_FILES['file'])) resp(['status' => 'error', 'message' => 'No file uploaded.'], 400);
        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            resp(['status' => 'error', 'message' => 'Upload error.'], 400);
        }
        if (($file['size'] ?? 0) > 10 * 1024 * 1024) {
            resp(['status' => 'error', 'message' => 'File exceeds 10MB limit.'], 400);
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
        if (!in_array($mime, $allowed, true)) {
            resp(['status' => 'error', 'message' => 'Invalid file type. JPG, PNG, GIF, WEBP, PDF only.'], 400);
        }
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM construction_documents WHERE permit_id = ?");
        $cnt->execute([$pid]);
        if ((int)$cnt->fetchColumn() >= 20) {
            resp(['status' => 'error', 'message' => 'Maximum 20 files per permit reached.'], 400);
        }

        $docType = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['document_type'] ?? $input['document_type'] ?? 'additional'));
        if ($docType === '') $docType = 'additional';
        $label = substr(trim((string)($_POST['label'] ?? $input['label'] ?? '')), 0, 200);

        $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'];
        if (!in_array($ext, $allowedExt, true)) {
            resp(['status' => 'error', 'message' => 'Invalid file extension.'], 400);
        }

        $uploadRoot = defined('TENANT_UPLOADS_DIR')
            ? rtrim((string)TENANT_UPLOADS_DIR, '/\\')
            : (__DIR__ . '/../uploads');
        $uploadDir = $uploadRoot . '/construction/' . $pid;
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            resp(['status' => 'error', 'message' => 'Failed to prepare upload directory.'], 500);
        }
        $filename = $docType . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $dest = $uploadDir . '/' . $filename;
        $relative = 'uploads/construction/' . $pid . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            resp(['status' => 'error', 'message' => 'Failed to save file.'], 500);
        }

        $ins = $pdo->prepare(
            "INSERT INTO construction_documents
             (permit_id, document_type, label, file_path, original_filename,
              file_size, mime_type, uploaded_by_type, uploaded_by_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'homeowner', ?)"
        );
        $ins->execute([
            $pid, $docType, $label !== '' ? $label : $file['name'],
            $relative, $file['name'], (int)$file['size'], $mime, $accountId,
        ]);
        resp(['status' => 'success', 'message' => 'Document uploaded.', 'id' => (int)$pdo->lastInsertId()]);

    case 'delete_permit_document':
        $docId = (int)($input['id'] ?? 0);
        if (!$docId) resp(['status' => 'error', 'message' => 'Document ID is required.'], 400);
        $chk = $pdo->prepare(
            "SELECT cd.*, cp.status FROM construction_documents cd
             JOIN construction_permits cp ON cd.permit_id = cp.id
             WHERE cd.id = ? AND cp.property_id = ?"
        );
        $chk->execute([$docId, $propertyId]);
        $doc = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$doc) resp(['status' => 'error', 'message' => 'Document not found.'], 404);
        if (in_array($doc['status'], ['active', 'completed', 'bond_released', 'cancelled', 'rejected'], true)) {
            resp(['status' => 'error', 'message' => 'Cannot delete documents for this permit status.'], 400);
        }
        if (($doc['uploaded_by_type'] ?? '') !== 'homeowner') {
            resp(['status' => 'error', 'message' => 'You can only delete documents you uploaded.'], 403);
        }
        $uploadRoot = defined('TENANT_UPLOADS_DIR')
            ? rtrim((string)TENANT_UPLOADS_DIR, '/\\')
            : (__DIR__ . '/../uploads');
        $rel = preg_replace('#^uploads[/\\\\]#', '', (string)$doc['file_path']);
        $abs = $uploadRoot . '/' . $rel;
        if (is_file($abs)) @unlink($abs);
        $pdo->prepare("DELETE FROM construction_documents WHERE id = ?")->execute([$docId]);
        resp(['status' => 'success', 'message' => 'Document deleted.']);

    case 'add_permit_comment_portal':
        $pid  = (int)($input['permit_id'] ?? 0);
        $cmnt = trim((string)($input['comment'] ?? ''));
        if (!$pid) resp(['status' => 'error', 'message' => 'Permit ID is required.'], 400);
        if ($cmnt === '') resp(['status' => 'error', 'message' => 'Comment cannot be empty.'], 400);
        if (strlen($cmnt) > 2000) resp(['status' => 'error', 'message' => 'Comment is too long.'], 400);
        $chk = $pdo->prepare("SELECT id FROM construction_permits WHERE id = ? AND property_id = ?");
        $chk->execute([$pid, $propertyId]);
        if (!$chk->fetch()) resp(['status' => 'error', 'message' => 'Permit not found.'], 404);
        $displayName = trim((string)($account['display_name'] ?? $account['username'] ?? 'Homeowner'));
        $pdo->prepare(
            "INSERT INTO construction_comments
             (permit_id, author_type, author_id, author_name, comment, is_system)
             VALUES (?, 'homeowner', ?, ?, ?, 0)"
        )->execute([$pid, $accountId, $displayName, $cmnt]);
        resp(['status' => 'success', 'message' => 'Comment added.']);

    case 'cancel_permit':
        $pid = (int)($input['id'] ?? 0);
        if (!$pid) resp(['status' => 'error', 'message' => 'Permit ID is required.'], 400);
        $chk = $pdo->prepare("SELECT id, status FROM construction_permits WHERE id = ? AND property_id = ?");
        $chk->execute([$pid, $propertyId]);
        $pmt = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$pmt) resp(['status' => 'error', 'message' => 'Permit not found.'], 404);
        $cancellable = ['draft', 'pre_clearance', 'awaiting_docs', 'revision_requested'];
        if (!in_array($pmt['status'], $cancellable, true)) {
            resp(['status' => 'error', 'message' => 'This permit cannot be cancelled at its current stage.'], 400);
        }
        $displayName = trim((string)($account['display_name'] ?? $account['username'] ?? 'Homeowner'));
        $pdo->prepare("UPDATE construction_permits SET status = 'cancelled', updated_at = NOW() WHERE id = ?")
            ->execute([$pid]);
        $pdo->prepare(
            "INSERT INTO construction_comments
             (permit_id, author_type, author_id, author_name, comment, is_system)
             VALUES (?, 'system', 0, 'System', ?, 1)"
        )->execute([$pid, "Application cancelled by homeowner {$displayName}."]);
        resp(['status' => 'success', 'message' => 'Application cancelled.']);

    default:
        resp(['status' => 'error', 'message' => 'Unknown action.'], 400);

    } // end protected switch
} // end outer switch
