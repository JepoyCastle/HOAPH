<?php
/**
 * Guard Gate Portal API
 * Serves the guard portal SPA at /guardportal/index.html
 *
 * Auth: session-based. Guards log in with username/password (users table, role='guard').
 * All guard_* endpoints from api.php are proxied here with guard session context.
 */

declare(strict_types=1);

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

$rawBody = file_get_contents('php://input') ?: '';

session_name('guard_session');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
]);
session_start();

// ── CORS ───────────────────────────────────────────────────────────────────
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$currentHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
$allowedHosts = [$currentHost, 'www.' . $currentHost, 'localhost'];
$parsedHost   = parse_url($origin, PHP_URL_HOST) ?: '';
if ($parsedHost && in_array($parsedHost, $allowedHosts, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// ── DB ─────────────────────────────────────────────────────────────────────
$cfg = require __DIR__ . '/tenant_resolver.php';
try {
    $pdo = new PDO(
        "mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset={$cfg['db_charset']}",
        $cfg['db_user'], $cfg['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
    exit;
}

require_once __DIR__ . '/modules/email.php';

function resp(array $d, int $c = 200): never { http_response_code($c); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

// ── Rate limiting helper ───────────────────────────────────────────────────
function guard_rate_check(PDO $pdo, string $action): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $limits = ['login' => ['max' => 8, 'window' => 900]]; // 8 attempts per 15 min
    if (!isset($limits[$action])) return;
    $l = $limits[$action];
    // Table is provisioned by migration 042 — no runtime DDL (least-privilege DB user).
    try {
        $pdo->prepare("DELETE FROM guard_rate_limits WHERE created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)")->execute([$l['window']]);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM guard_rate_limits WHERE ip=? AND action=?");
        $stmt->execute([$ip, $action]);
        if ((int)$stmt->fetchColumn() >= $l['max']) {
            resp(['status' => 'error', 'message' => 'Too many attempts. Please wait 15 minutes.'], 429);
        }
        $pdo->prepare("INSERT INTO guard_rate_limits (ip, action) VALUES (?, ?)")->execute([$ip, $action]);
    } catch (\PDOException $e) {
        error_log('guard_rate_check: ' . $e->getMessage() . ' (apply migrations/042_runtime_ddl_tables.sql)');
    }
}

// ── Routing ────────────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';
$input  = json_decode($rawBody, true) ?: [];

// ── Pre-auth actions ───────────────────────────────────────────────────────
if ($action === 'login') {
    guard_rate_check($pdo, 'login');
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';
    if (!$username || !$password) resp(['status' => 'error', 'message' => 'Username and password required.'], 400);

    $stmt = $pdo->prepare("SELECT id, username, full_name, first_name, last_name, email, avatar, password, role, status, failed_login_attempts, locked_until FROM users WHERE LOWER(username)=LOWER(?) LIMIT 1");
    $stmt->execute([$username]);
    $guard = $stmt->fetch();

    if (!$guard || $guard['role'] !== 'guard') {
        resp(['status' => 'error', 'message' => 'Invalid credentials.'], 401);
    }

    // Lockout check
    if ($guard['locked_until'] && strtotime($guard['locked_until']) > time()) {
        $min = ceil((strtotime($guard['locked_until']) - time()) / 60);
        resp(['status' => 'error', 'message' => "Account locked. Try again in {$min} minute(s)."], 429);
    }

    if ($guard['status'] === 'inactive' || $guard['status'] === 'suspended') {
        resp(['status' => 'error', 'message' => 'This account has been deactivated. Contact admin.'], 403);
    }

    if (!password_verify($password, $guard['password'])) {
        $attempts = ($guard['failed_login_attempts'] ?? 0) + 1;
        $lockUntil = null;
        if ($attempts >= 8) {
            $lockUntil = date('Y-m-d H:i:s', time() + 1800);
            $msg = 'Too many failed attempts. Account locked for 30 minutes.';
        } elseif ($attempts >= 5) {
            $lockUntil = date('Y-m-d H:i:s', time() + 300);
            $msg = 'Too many attempts. Account locked for 5 minutes.';
        } else {
            $remaining = 5 - $attempts;
            $msg = "Invalid credentials. {$remaining} attempt(s) remaining.";
        }
        $pdo->prepare("UPDATE users SET failed_login_attempts=?, locked_until=? WHERE id=?")->execute([$attempts, $lockUntil, $guard['id']]);
        resp(['status' => 'error', 'message' => $msg], $lockUntil ? 429 : 401);
    }

    // Success — reset lockout, update tracking
    $pdo->prepare("UPDATE users SET failed_login_attempts=0, locked_until=NULL, is_online=1, last_login_at=NOW(), last_active=NOW(), login_count=COALESCE(login_count,0)+1 WHERE id=?")
        ->execute([$guard['id']]);

    $_SESSION['guard_id']   = $guard['id'];
    $_SESSION['guard_user'] = $guard['username'];
    $_SESSION['guard_name'] = $guard['full_name'] ?: (($guard['first_name'] ?? '') . ' ' . ($guard['last_name'] ?? ''));
    $_SESSION['guard_avatar'] = $guard['avatar'] ?? '';
    session_regenerate_id(true);

    resp(['status' => 'success', 'guard' => [
        'id'        => $guard['id'],
        'username'  => $guard['username'],
        'full_name' => $_SESSION['guard_name'],
        'avatar'    => $guard['avatar'] ?? '',
        'email'     => $guard['email'] ?? '',
    ]]);
}

if ($action === 'logout') {
    if (!empty($_SESSION['guard_id'])) {
        $pdo->prepare("UPDATE users SET is_online=0 WHERE id=?")->execute([$_SESSION['guard_id']]);
    }
    session_destroy();
    resp(['status' => 'success']);
}

if ($action === 'check_session') {
    if (empty($_SESSION['guard_id'])) resp(['status' => 'error', 'message' => 'Not authenticated.'], 401);
    // Touch last_active
    $pdo->prepare("UPDATE users SET last_active=NOW(), is_online=1 WHERE id=?")->execute([$_SESSION['guard_id']]);
    // Refresh avatar from DB
    $avStmt = $pdo->prepare("SELECT avatar, email FROM users WHERE id=? LIMIT 1");
    $avStmt->execute([$_SESSION['guard_id']]);
    $avRow = $avStmt->fetch();
    resp(['status' => 'success', 'guard' => [
        'id'        => $_SESSION['guard_id'],
        'username'  => $_SESSION['guard_user'],
        'full_name' => $_SESSION['guard_name'],
        'avatar'    => $avRow['avatar'] ?? '',
        'email'     => $avRow['email'] ?? '',
    ]]);
}

// Public branding endpoint (no auth) — used by guard SPA boot
if ($action === 'get_guard_settings') {
    $keys = [
        'hoa_name', 'company_name', 'subdivision_name', 'logo',
        'hoa_address', 'hoa_phone',
        'portal_primary_color', 'portal_accent_color',
        'module_construction_permits_enabled',
    ];
    $ph = implode(',', array_fill(0, count($keys), '?'));
    $s = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ($ph)");
    $s->execute($keys);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['setting_key']] = $r['setting_value'];
    }
    if (empty($out['hoa_name']) && !empty($out['company_name'])) {
        $out['hoa_name'] = $out['company_name'];
    }
    if (empty($out['hoa_name'])) {
        $out['hoa_name'] = 'HOA';
    }
    resp(['status' => 'success', 'data' => $out]);
}

// ── Auth wall ──────────────────────────────────────────────────────────────
if (empty($_SESSION['guard_id'])) resp(['status' => 'error', 'message' => 'Not authenticated.'], 401);

$guard_id   = (int)$_SESSION['guard_id'];
$guard_name = $_SESSION['guard_name'];

// Touch last_active on every authenticated request
$pdo->prepare("UPDATE users SET last_active=NOW() WHERE id=?")->execute([$guard_id]);

// ── Helper: settings ───────────────────────────────────────────────────────
function get_setting(PDO $pdo, string $key, string $default = ''): string {
    static $cache = [];
    if (isset($cache[$key])) return $cache[$key];
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key=? LIMIT 1");
    $stmt->execute([$key]);
    $cache[$key] = $stmt->fetchColumn() ?: $default;
    return $cache[$key];
}

// ── Authenticated endpoints ────────────────────────────────────────────────
switch ($action) {

// ── STICKER / PLATE / NAME LOOKUP ──────────────────────────────────────────
case 'lookup':
    $q = trim($_GET['q'] ?? $input['q'] ?? '');
    if (strlen($q) < 2) resp(['status' => 'error', 'message' => 'Enter at least 2 characters.'], 400);

    // Try sticker number first
    $stmt = $pdo->prepare("
        SELECT s.id AS sticker_id, s.sticker_number, s.plate_number, s.vehicle_make_model, s.year_issued,
               p.id AS property_id, p.block, p.lot,
               CONCAT(o.first_name,' ',o.last_name) AS owner_name, o.phone AS owner_phone, o.email AS owner_email,
               p.membership_fee_paid
        FROM car_stickers s
        JOIN properties p ON s.property_id = p.id
        LEFT JOIN owners o ON p.owner_id = o.id
        WHERE s.sticker_number LIKE ? OR s.plate_number LIKE ?
              OR CONCAT(o.first_name,' ',o.last_name) LIKE ? OR CONCAT('Blk ', p.block, ' Lot ', p.lot) LIKE ?
        LIMIT 10
    ");
    $like = "%{$q}%";
    $stmt->execute([$like, $like, $like, $like]);
    $results = $stmt->fetchAll();

    if (empty($results)) resp(['status' => 'success', 'results' => [], 'message' => 'No matches found.']);

    // Enrich first result with financial data, warnings, visitors, messages
    $enriched = [];
    $seenProperties = [];
    foreach ($results as $r) {
        $pid = $r['property_id'];
        $item = $r;

        if (!isset($seenProperties[$pid])) {
            $seenProperties[$pid] = true;

            // Arrears summary
            $ar = $pdo->prepare("SELECT COUNT(*) AS unpaid_months, COALESCE(SUM(amount),0) AS total_arrears FROM arrears WHERE property_id=? AND status='unpaid'");
            $ar->execute([$pid]);
            $arrData = $ar->fetch();
            $item['unpaid_months'] = (int)$arrData['unpaid_months'];
            $item['total_arrears'] = round((float)$arrData['total_arrears'], 2);

            // Determine standing dynamically
            $item['computed_standing'] = ($item['unpaid_months'] >= 4 && $item['total_arrears'] > 0.01) || !$r['membership_fee_paid'] ? 'Delinquent' : 'Good Standing';

            // Warning history
            $wStmt = $pdo->prepare("SELECT w.*, u.full_name AS issued_by_name FROM gate_delinquent_warnings w LEFT JOIN users u ON w.issued_by_user_id=u.id WHERE w.property_id=? ORDER BY w.warning_date DESC LIMIT 10");
            $wStmt->execute([$pid]);
            $item['warnings'] = $wStmt->fetchAll();

            // Today's visitors
            $vStmt = $pdo->prepare("SELECT * FROM gate_visitors WHERE property_id=? AND expected_date=CURDATE() ORDER BY expected_time");
            $vStmt->execute([$pid]);
            $item['visitors_today'] = $vStmt->fetchAll();

            // Unread messages from homeowner
            $mStmt = $pdo->prepare("SELECT COUNT(*) FROM gate_messages WHERE property_id=? AND sender_type='homeowner' AND is_read=0");
            $mStmt->execute([$pid]);
            $item['unread_messages'] = (int)$mStmt->fetchColumn();

            // Other stickers for same property
            $oStmt = $pdo->prepare("SELECT sticker_number, plate_number, vehicle_make_model FROM car_stickers WHERE property_id=? AND id!=? LIMIT 5");
            $oStmt->execute([$pid, $r['sticker_id']]);
            $item['other_stickers'] = $oStmt->fetchAll();
        }

        $enriched[] = $item;
    }

    resp(['status' => 'success', 'results' => $enriched]);

// ── LOG VEHICLE ────────────────────────────────────────────────────────────
case 'log_vehicle':
    $pid       = (int)($input['property_id'] ?? 0);
    $sticker   = trim($input['sticker_number'] ?? '');
    $plate     = trim($input['plate_number'] ?? '');
    $direction = strtoupper(trim($input['direction'] ?? 'IN'));
    $logType   = trim($input['log_type'] ?? 'resident');
    $driver    = trim($input['driver_name'] ?? '');
    $remarks   = trim($input['remarks'] ?? '');
    $vehDesc   = trim($input['vehicle_description'] ?? '');

    if (!in_array($direction, ['IN','OUT'])) resp(['status' => 'error', 'message' => 'Direction must be IN or OUT.'], 400);

    $stmt = $pdo->prepare("INSERT INTO gate_vehicle_logs (property_id, sticker_number, plate_number, vehicle_description, direction, log_type, driver_name, remarks, logged_by_user_id, logged_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())");
    $stmt->execute([$pid ?: null, $sticker, $plate, $vehDesc, $direction, $logType, $driver, $remarks, $guard_id]);
    resp(['status' => 'success', 'message' => "Vehicle logged: {$direction}"]);

// ── VEHICLE LOGS ───────────────────────────────────────────────────────────
case 'get_vehicle_logs':
    $date      = $_GET['date'] ?? date('Y-m-d');
    $direction = strtoupper($_GET['direction'] ?? '');

    $sql = "SELECT l.*, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) AS owner_name FROM gate_vehicle_logs l LEFT JOIN properties p ON l.property_id=p.id LEFT JOIN owners o ON p.owner_id=o.id WHERE DATE(l.logged_at)=?";
    $params = [$date];
    if ($direction && in_array($direction, ['IN','OUT'])) { $sql .= " AND l.direction=?"; $params[] = $direction; }
    $sql .= " ORDER BY l.logged_at DESC LIMIT 200";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

// ── ISSUE WARNING ──────────────────────────────────────────────────────────
case 'issue_warning':
    $pid     = (int)($input['property_id'] ?? 0);
    $level   = (int)($input['warning_level'] ?? 1);
    $sticker = trim($input['sticker_number'] ?? '');
    $notes   = trim($input['notes'] ?? '');

    if (!$pid) resp(['status' => 'error', 'message' => 'Property ID required.'], 400);
    if ($level < 1 || $level > 3) resp(['status' => 'error', 'message' => 'Warning level must be 1-3.'], 400);

    $labels = [1 => '1st Oral Warning', 2 => '2nd Oral Warning', 3 => 'Sticker Stripping'];
    $stmt = $pdo->prepare("INSERT INTO gate_delinquent_warnings (property_id, sticker_number, warning_level, issued_by_user_id, warning_date, notes) VALUES (?,?,?,?,CURDATE(),?)");
    $stmt->execute([$pid, $sticker, $level, $guard_id, $notes]);
    resp(['status' => 'success', 'message' => "Warning issued: {$labels[$level]}"]);

// ── GET WARNINGS ───────────────────────────────────────────────────────────
case 'get_warnings':
    $pid = (int)($_GET['property_id'] ?? 0);
    $sql = "SELECT w.*, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) AS owner_name, u.full_name AS issued_by_name
            FROM gate_delinquent_warnings w
            LEFT JOIN properties p ON w.property_id=p.id
            LEFT JOIN owners o ON p.owner_id=o.id
            LEFT JOIN users u ON w.issued_by_user_id=u.id";
    $params = [];
    if ($pid) { $sql .= " WHERE w.property_id=?"; $params[] = $pid; }
    $sql .= " ORDER BY w.warning_date DESC, w.id DESC LIMIT 100";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

// ── VISITOR MANAGEMENT ─────────────────────────────────────────────────────
case 'get_visitors':
    $date = $_GET['date'] ?? date('Y-m-d');
    $pid  = (int)($_GET['property_id'] ?? 0);
    $sql  = "SELECT v.*, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) AS owner_name FROM gate_visitors v LEFT JOIN properties p ON v.property_id=p.id LEFT JOIN owners o ON p.owner_id=o.id WHERE v.expected_date=?";
    $params = [$date];
    if ($pid) { $sql .= " AND v.property_id=?"; $params[] = $pid; }
    $sql .= " ORDER BY v.expected_time";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

case 'register_visitor':
    $pid   = (int)($input['property_id'] ?? 0);
    $name  = trim($input['visitor_name'] ?? '');
    $plate = trim($input['visitor_plate'] ?? '');
    $phone = trim($input['visitor_contact'] ?? '');
    $purp  = trim($input['purpose'] ?? '');
    $date  = $input['expected_date'] ?? date('Y-m-d');
    $time  = $input['expected_time'] ?? null;
    $notes = trim($input['notes'] ?? '');

    if (!$pid || !$name) resp(['status' => 'error', 'message' => 'Property and visitor name required.'], 400);

    $stmt = $pdo->prepare("INSERT INTO gate_visitors (property_id, visitor_name, visitor_plate, visitor_contact, purpose, expected_date, expected_time, notes, status, registered_by) VALUES (?,?,?,?,?,?,?,?,'expected','guard')");
    $stmt->execute([$pid, $name, $plate, $phone, $purp, $date, $time, $notes]);
    resp(['status' => 'success', 'message' => 'Visitor registered.']);

case 'update_visitor':
    $id     = (int)($input['id'] ?? 0);
    $status = trim($input['status'] ?? '');
    if (!$id) resp(['status' => 'error', 'message' => 'Visitor ID required.'], 400);
    if (!in_array($status, ['expected','checked_in','checked_out','cancelled'])) resp(['status' => 'error', 'message' => 'Invalid status.'], 400);

    $extra = '';
    $params = [$status];
    if ($status === 'checked_in')  { $extra = ', checked_in_at=NOW(), guard_user_id=?'; $params[] = $guard_id; }
    if ($status === 'checked_out') { $extra = ', checked_out_at=NOW()'; }
    $params[] = $id;

    $pdo->prepare("UPDATE gate_visitors SET status=?{$extra} WHERE id=?")->execute($params);
    resp(['status' => 'success', 'message' => "Visitor {$status}."]);

// ── MESSAGING ──────────────────────────────────────────────────────────────
case 'get_recent_chats':
    // Return recent conversations grouped by property, with last message + unread count
    $stmt = $pdo->prepare("
        SELECT gm.property_id,
               p.block, p.lot,
               CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
               MAX(gm.created_at) AS last_message_at,
               SUM(CASE WHEN gm.sender_type='homeowner' AND gm.is_read=0 THEN 1 ELSE 0 END) AS unread_count,
               COUNT(*) AS message_count
        FROM gate_messages gm
        LEFT JOIN properties p ON p.id = gm.property_id
        LEFT JOIN owners o ON o.id = p.owner_id
        GROUP BY gm.property_id, p.block, p.lot, owner_name
        ORDER BY last_message_at DESC
        LIMIT 50
    ");
    $stmt->execute();
    $threads = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get the last message text for each thread
    foreach ($threads as &$t) {
        $lm = $pdo->prepare("SELECT message, sender_type, sender_name FROM gate_messages WHERE property_id=? ORDER BY created_at DESC LIMIT 1");
        $lm->execute([$t['property_id']]);
        $last = $lm->fetch(PDO::FETCH_ASSOC);
        $t['last_message'] = $last ? $last['message'] : '';
        $t['last_sender_type'] = $last ? $last['sender_type'] : '';
        $t['last_sender_name'] = $last ? $last['sender_name'] : '';
    }
    unset($t);
    resp(['status' => 'success', 'data' => $threads]);

case 'get_messages':
    $pid = (int)($_GET['property_id'] ?? 0);
    if (!$pid) resp(['status' => 'error', 'message' => 'Property ID required.'], 400);
    $stmt = $pdo->prepare("SELECT * FROM gate_messages WHERE property_id=? ORDER BY created_at DESC LIMIT 50");
    $stmt->execute([$pid]);
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

case 'send_message':
    $pid  = (int)($input['property_id'] ?? 0);
    $msg  = trim($input['message'] ?? '');
    $type = trim($input['message_type'] ?? 'general');
    if (!$pid || !$msg) resp(['status' => 'error', 'message' => 'Property and message required.'], 400);
    if (!in_array($type, ['general','visitor_notice','package','emergency'])) $type = 'general';

    $stmt = $pdo->prepare("INSERT INTO gate_messages (property_id, sender_type, sender_name, message, message_type, created_at) VALUES (?,'guard',?,?,?,NOW())");
    $stmt->execute([$pid, $guard_name, $msg, $type]);
    resp(['status' => 'success', 'message' => 'Message sent.']);

case 'mark_message_read':
    $id = (int)($input['id'] ?? 0);
    if (!$id) resp(['status' => 'error', 'message' => 'Message ID required.'], 400);
    $pdo->prepare("UPDATE gate_messages SET is_read=1, read_at=NOW() WHERE id=?")->execute([$id]);
    resp(['status' => 'success']);

// ── INCIDENTS ──────────────────────────────────────────────────────────────
case 'report_incident':
    $type     = trim($input['incident_type'] ?? '');
    $pid      = (int)($input['property_id'] ?? 0);
    $desc     = trim($input['description'] ?? '');
    $actionT  = trim($input['action_taken'] ?? '');
    $severity = trim($input['severity'] ?? 'low');
    if (!$type || !$desc) resp(['status' => 'error', 'message' => 'Incident type and description required.'], 400);
    if (!in_array($severity, ['low','medium','high'])) $severity = 'low';

    $stmt = $pdo->prepare("INSERT INTO gate_incidents (incident_type, property_id, description, action_taken, severity, status, reported_by_user_id, created_at) VALUES (?,?,?,?,?,'open',?,NOW())");
    $stmt->execute([$type, $pid ?: null, $desc, $actionT, $severity, $guard_id]);
    resp(['status' => 'success', 'message' => 'Incident reported.']);

case 'get_incidents':
    $status = trim($_GET['status'] ?? '');
    $sql = "SELECT i.*, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) AS owner_name, u.full_name AS reported_by_name
            FROM gate_incidents i LEFT JOIN properties p ON i.property_id=p.id LEFT JOIN owners o ON p.owner_id=o.id LEFT JOIN users u ON i.reported_by_user_id=u.id";
    $params = [];
    if ($status && in_array($status, ['open','investigating','resolved'])) { $sql .= " WHERE i.status=?"; $params[] = $status; }
    $sql .= " ORDER BY i.created_at DESC LIMIT 100";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

case 'update_incident':
    $id      = (int)($input['id'] ?? 0);
    $status  = trim($input['status'] ?? '');
    $actionT = trim($input['action_taken'] ?? '');
    if (!$id) resp(['status' => 'error', 'message' => 'Incident ID required.'], 400);
    $extra = '';
    $params = [];
    if ($status) { $params[] = $status; $extra .= "status=?"; if ($status === 'resolved') $extra .= ", resolved_at=NOW()"; }
    if ($actionT) { if ($extra) $extra .= ', '; $extra .= "action_taken=?"; $params[] = $actionT; }
    if (!$extra) resp(['status' => 'error', 'message' => 'Nothing to update.'], 400);
    $params[] = $id;
    $pdo->prepare("UPDATE gate_incidents SET {$extra} WHERE id=?")->execute($params);
    resp(['status' => 'success', 'message' => 'Incident updated.']);

// ── SHIFT NOTES ────────────────────────────────────────────────────────────
case 'save_shift_note':
    $shiftDate = $input['shift_date'] ?? date('Y-m-d');
    $shiftType = trim($input['shift_type'] ?? 'day');
    $notes     = trim($input['notes'] ?? '');
    $important = (int)($input['important_flag'] ?? 0);
    if (!$notes) resp(['status' => 'error', 'message' => 'Notes required.'], 400);
    if (!in_array($shiftType, ['day','night'])) $shiftType = 'day';

    $stmt = $pdo->prepare("INSERT INTO gate_shift_notes (guard_user_id, shift_date, shift_type, notes, important_flag) VALUES (?,?,?,?,?)");
    $stmt->execute([$guard_id, $shiftDate, $shiftType, $notes, $important]);
    resp(['status' => 'success', 'message' => 'Shift note saved.']);

case 'edit_shift_note':
    $id    = (int)($input['id'] ?? 0);
    $notes = trim($input['notes'] ?? '');
    $important = (int)($input['important_flag'] ?? 0);
    if (!$id || !$notes) resp(['status' => 'error', 'message' => 'Note ID and notes required.'], 400);
    $stmt = $pdo->prepare("UPDATE gate_shift_notes SET notes=?, important_flag=? WHERE id=? AND guard_user_id=?");
    $stmt->execute([$notes, $important, $id, $guard_id]);
    resp(['status' => 'success', 'message' => 'Shift note updated.']);

case 'delete_shift_note':
    $id = (int)($input['id'] ?? 0);
    if (!$id) resp(['status' => 'error', 'message' => 'Note ID required.'], 400);
    $stmt = $pdo->prepare("DELETE FROM gate_shift_notes WHERE id=? AND guard_user_id=?");
    $stmt->execute([$id, $guard_id]);
    resp(['status' => 'success', 'message' => 'Shift note deleted.']);

case 'delete_incident':
    $id = (int)($input['id'] ?? 0);
    if (!$id) resp(['status' => 'error', 'message' => 'Incident ID required.'], 400);
    $stmt = $pdo->prepare("DELETE FROM gate_incidents WHERE id=? AND reported_by_user_id=?");
    $stmt->execute([$id, $guard_id]);
    resp(['status' => 'success', 'message' => 'Incident deleted.']);

case 'delete_vehicle_log':
    $id = (int)($input['id'] ?? 0);
    if (!$id) resp(['status' => 'error', 'message' => 'Log ID required.'], 400);
    $stmt = $pdo->prepare("DELETE FROM gate_vehicle_logs WHERE id=? AND guard_user_id=?");
    $stmt->execute([$id, $guard_id]);
    resp(['status' => 'success', 'message' => 'Vehicle log deleted.']);

case 'delete_watchlist':
    $id = (int)($input['id'] ?? 0);
    if (!$id) resp(['status' => 'error', 'message' => 'Watchlist ID required.'], 400);
    $stmt = $pdo->prepare("DELETE FROM gate_watchlist WHERE id=? AND added_by_user_id=?");
    $stmt->execute([$id, $guard_id]);
    resp(['status' => 'success', 'message' => 'Watchlist entry removed.']);

case 'get_shift_notes':
    $date = $_GET['date'] ?? '';
    $sql  = "SELECT n.*, u.full_name AS guard_name FROM gate_shift_notes n LEFT JOIN users u ON n.guard_user_id=u.id";
    $params = [];
    if ($date) { $sql .= " WHERE n.shift_date=?"; $params[] = $date; }
    else       { $sql .= " WHERE n.shift_date >= DATE_SUB(CURDATE(), INTERVAL 3 DAY)"; }
    $sql .= " ORDER BY n.shift_date DESC, n.id DESC LIMIT 30";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

// ── WATCHLIST ──────────────────────────────────────────────────────────────
case 'get_watchlist':
    $stmt = $pdo->prepare("SELECT w.*, u.full_name AS added_by_name FROM gate_watchlist w LEFT JOIN users u ON w.added_by_user_id=u.id WHERE w.status='active' ORDER BY w.id DESC LIMIT 50");
    $stmt->execute();
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

case 'save_watchlist':
    $id          = (int)($input['id'] ?? 0);
    $personName  = trim($input['person_name'] ?? '');
    $plateNum    = trim($input['plate_number'] ?? '');
    $description = trim($input['description'] ?? '');
    $reason      = trim($input['reason'] ?? '');
    $expires     = $input['expires_at'] ?? null;
    $status      = trim($input['status'] ?? 'active');

    if (!$personName && !$plateNum) resp(['status' => 'error', 'message' => 'Person name or plate number required.'], 400);

    if ($id) {
        $stmt = $pdo->prepare("UPDATE gate_watchlist SET person_name=?, plate_number=?, description=?, reason=?, expires_at=?, status=? WHERE id=?");
        $stmt->execute([$personName, $plateNum, $description, $reason, $expires, $status, $id]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO gate_watchlist (person_name, plate_number, description, reason, expires_at, status, added_by_user_id) VALUES (?,?,?,?,?,?,?)");
        $stmt->execute([$personName, $plateNum, $description, $reason, $expires, 'active', $guard_id]);
    }
    resp(['status' => 'success', 'message' => 'Watchlist updated.']);

// ── DASHBOARD ──────────────────────────────────────────────────────────────
case 'dashboard':
    $today = date('Y-m-d');

    $vIn   = $pdo->query("SELECT COUNT(*) FROM gate_vehicle_logs WHERE DATE(logged_at)=CURDATE() AND direction='IN'")->fetchColumn();
    $vOut  = $pdo->query("SELECT COUNT(*) FROM gate_vehicle_logs WHERE DATE(logged_at)=CURDATE() AND direction='OUT'")->fetchColumn();
    $vis   = $pdo->query("SELECT COUNT(*) FROM gate_visitors WHERE expected_date=CURDATE()")->fetchColumn();
    $visIn = $pdo->query("SELECT COUNT(*) FROM gate_visitors WHERE expected_date=CURDATE() AND status='checked_in'")->fetchColumn();
    $inc   = $pdo->query("SELECT COUNT(*) FROM gate_incidents WHERE status IN ('open','investigating')")->fetchColumn();
    $unread= $pdo->query("SELECT COUNT(*) FROM gate_messages WHERE sender_type='homeowner' AND is_read=0")->fetchColumn();
    $watch = $pdo->query("SELECT COUNT(*) FROM gate_watchlist WHERE status='active'")->fetchColumn();

    $activePermits = 0;
    try {
        $activePermits = (int)$pdo->query(
            "SELECT COUNT(*) FROM construction_permits WHERE status = 'active'"
        )->fetchColumn();
    } catch (Throwable $e) {
        $activePermits = 0;
    }

    // Important notes (last 3 days)
    $nStmt = $pdo->query("SELECT n.*, u.full_name AS guard_name FROM gate_shift_notes n LEFT JOIN users u ON n.guard_user_id=u.id WHERE n.important_flag=1 AND n.shift_date >= DATE_SUB(CURDATE(), INTERVAL 3 DAY) ORDER BY n.shift_date DESC LIMIT 5");
    $importantNotes = $nStmt->fetchAll();

    // Today's warnings
    $twStmt = $pdo->prepare("SELECT w.*, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) AS owner_name FROM gate_delinquent_warnings w LEFT JOIN properties p ON w.property_id=p.id LEFT JOIN owners o ON p.owner_id=o.id WHERE w.warning_date=? ORDER BY w.id DESC LIMIT 10");
    $twStmt->execute([$today]);
    $todayWarnings = $twStmt->fetchAll();

    // Visitors still inside (checked_in but not checked_out)
    $stillIn = $pdo->query("SELECT v.*, p.block, p.lot FROM gate_visitors v LEFT JOIN properties p ON v.property_id=p.id WHERE v.status='checked_in' AND v.checked_out_at IS NULL ORDER BY v.checked_in_at DESC LIMIT 20")->fetchAll();

    resp(['status' => 'success', 'data' => [
        'vehicles_in'      => (int)$vIn,
        'vehicles_out'     => (int)$vOut,
        'visitors_today'   => (int)$vis,
        'visitors_checked_in' => (int)$visIn,
        'open_incidents'   => (int)$inc,
        'unread_messages'  => (int)$unread,
        'active_watchlist' => (int)$watch,
        'active_permits'   => $activePermits,
        'important_notes'  => $importantNotes,
        'warnings_today'   => $todayWarnings,
        'visitors_still_in'=> $stillIn,
    ]]);

// ── PROPERTY SEARCH (for forms) ────────────────────────────────────────────
case 'property_search':
    $q = trim($_GET['q'] ?? '');
    if (strlen($q) < 2) resp(['status' => 'success', 'data' => []]);
    $like = "%{$q}%";
    $stmt = $pdo->prepare("SELECT p.id, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) AS owner_name FROM properties p LEFT JOIN owners o ON p.owner_id=o.id WHERE CONCAT(o.first_name,' ',o.last_name) LIKE ? OR CONCAT('Blk ', p.block, ' Lot ', p.lot) LIKE ? OR CONCAT(p.block, p.lot) LIKE ? OR CONCAT(p.block, ' ', p.lot) LIKE ? OR (p.block = ? AND p.lot = ?) ORDER BY p.block, p.lot LIMIT 20");
    $parts = preg_split('/[\s,\-\/]+/', trim($q));
    $blk = $parts[0] ?? '';
    $lot = $parts[1] ?? '';
    $stmt->execute([$like, $like, $like, $like, $blk, $lot]);
    resp(['status' => 'success', 'data' => $stmt->fetchAll()]);

// ── PROFILE ────────────────────────────────────────────────────────────────
case 'get_profile':
    $stmt = $pdo->prepare("SELECT id, username, first_name, last_name, email, phone, avatar, otp_enabled, created_at FROM users WHERE id=? LIMIT 1");
    $stmt->execute([$guard_id]);
    $profile = $stmt->fetch();
    if (!$profile) resp(['status' => 'error', 'message' => 'Profile not found.'], 404);
    resp(['status' => 'success', 'data' => $profile]);

case 'update_profile':
    $username  = trim($input['username'] ?? '');
    $firstName = trim($input['first_name'] ?? '');
    $lastName  = trim($input['last_name'] ?? '');
    $email     = trim($input['email'] ?? '');
    $phone     = trim($input['phone'] ?? '');

    if (!$username || strlen($username) < 3) resp(['status' => 'error', 'message' => 'Username must be at least 3 characters.'], 400);
    if (!$firstName) resp(['status' => 'error', 'message' => 'First name is required.'], 400);
    if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) resp(['status' => 'error', 'message' => 'Invalid email address.'], 400);

    // Check username uniqueness (excluding self)
    $dup = $pdo->prepare("SELECT id FROM users WHERE LOWER(username)=LOWER(?) AND id!=? LIMIT 1");
    $dup->execute([$username, $guard_id]);
    if ($dup->fetch()) resp(['status' => 'error', 'message' => 'Username already taken.'], 409);

    $pdo->prepare("UPDATE users SET username=?, first_name=?, last_name=?, email=?, phone=? WHERE id=?")
        ->execute([$username, $firstName, $lastName, $email, $phone, $guard_id]);

    // Update session
    $_SESSION['guard_user'] = $username;
    $_SESSION['guard_name'] = trim("$firstName $lastName");

    resp(['status' => 'success', 'message' => 'Profile updated.']);

case 'change_password':
    $current = $input['current_password'] ?? '';
    $newPw   = $input['new_password'] ?? '';
    $confirm = $input['confirm_password'] ?? '';

    if (!$current || !$newPw) resp(['status' => 'error', 'message' => 'All fields required.'], 400);
    if (strlen($newPw) < 8) resp(['status' => 'error', 'message' => 'Password must be at least 8 characters.'], 400);
    if ($newPw !== $confirm) resp(['status' => 'error', 'message' => 'Passwords do not match.'], 400);

    $stmt = $pdo->prepare("SELECT password FROM users WHERE id=? LIMIT 1");
    $stmt->execute([$guard_id]);
    $row = $stmt->fetch();
    if (!password_verify($current, $row['password'])) resp(['status' => 'error', 'message' => 'Current password is incorrect.'], 401);

    $hash = password_hash($newPw, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE users SET password=?, password_changed_at=NOW(), must_change_password=0 WHERE id=?")
        ->execute([$hash, $guard_id]);
    resp(['status' => 'success', 'message' => 'Password changed successfully.']);

case 'upload_avatar':
    if (empty($_FILES['avatar'])) resp(['status' => 'error', 'message' => 'No file uploaded.'], 400);
    $file = $_FILES['avatar'];
    $maxSize = 2 * 1024 * 1024; // 2MB
    if ($file['size'] > $maxSize) resp(['status' => 'error', 'message' => 'File too large (max 2MB).'], 400);

    $allowed = ['image/jpeg', 'image/png', 'image/webp'];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if (!in_array($mime, $allowed)) resp(['status' => 'error', 'message' => 'Only JPG, PNG, or WebP allowed.'], 400);

    $ext = match($mime) { 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg' };
    $filename = "guard_{$guard_id}_" . time() . ".{$ext}";
    $uploadDir = TENANT_UPLOADS_DIR . '/avatars/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
    $dest = $uploadDir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) resp(['status' => 'error', 'message' => 'Upload failed.'], 500);

    // Delete old avatar
    $old = $pdo->prepare("SELECT avatar FROM users WHERE id=?");
    $old->execute([$guard_id]);
    $oldAvatar = $old->fetchColumn();
    if ($oldAvatar && file_exists($uploadDir . basename($oldAvatar))) {
        @unlink($uploadDir . basename($oldAvatar));
    }

    $avatarPath = "uploads/avatars/{$filename}";
    $pdo->prepare("UPDATE users SET avatar=? WHERE id=?")->execute([$avatarPath, $guard_id]);
    resp(['status' => 'success', 'avatar' => $avatarPath, 'message' => 'Avatar updated.']);

case 'request_otp':
    $stmt = $pdo->prepare("SELECT email FROM users WHERE id=? LIMIT 1");
    $stmt->execute([$guard_id]);
    $email = $stmt->fetchColumn();
    if (!$email) resp(['status' => 'error', 'message' => 'Set an email address first in your profile.'], 400);

    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expires = date('Y-m-d H:i:s', time() + 600); // 10 min
    $pdo->prepare("UPDATE users SET otp_code=?, otp_expires_at=? WHERE id=?")->execute([$otp, $expires, $guard_id]);

    // Send OTP via PHPMailer
    require_once __DIR__ . '/../PHPMailer/PHPMailer.php';
    require_once __DIR__ . '/../PHPMailer/SMTP.php';
    require_once __DIR__ . '/../PHPMailer/Exception.php';
    // Was reading tenant_resolver.php's DB-credential return value (never has
    // smtp_* keys, so this always silently fell back to blank creds against
    // smtp.gmail.com). Use the real settings-backed helper instead, which also
    // falls back to the platform's shared SMTP account when the tenant hasn't
    // configured their own.
    $cfg_mail = get_effective_smtp_settings($pdo);
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $cfg_mail['smtp_host'] ?: 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $cfg_mail['smtp_user'] ?? '';
        $mail->Password   = $cfg_mail['smtp_pass'] ?? '';
        $mail->SMTPSecure = $cfg_mail['smtp_secure'] ?? 'tls';
        $mail->Port       = (int)($cfg_mail['smtp_port'] ?? 587);
        $hoaName = get_setting($pdo, 'company_name', 'HOA');
        $mail->setFrom($cfg_mail['smtp_user'], $hoaName . ' - Guard Portal');
        $mail->addAddress($email);
        $mail->Subject = 'Your OTP Code — ' . $hoaName . ' Guard Portal';
        $mail->isHTML(true);
        $mail->Body = "<div style='font-family:sans-serif;max-width:400px;margin:0 auto;text-align:center'>
            <h2 style='color:#7B4F2E'>" . htmlspecialchars($hoaName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</h2>
            <p>Your one-time password is:</p>
            <div style='font-size:2rem;font-weight:bold;letter-spacing:8px;color:#e67e22;padding:1rem;background:#f8f9fa;border-radius:8px'>{$otp}</div>
            <p style='color:#999;font-size:.85rem'>Valid for 10 minutes. Do not share this code.</p>
        </div>";
        $mail->send();
        resp(['status' => 'success', 'message' => 'OTP sent to your email.']);
    } catch (\Exception $e) {
        error_log("OTP email failed for guard {$guard_id}: " . $e->getMessage());
        resp(['status' => 'error', 'message' => 'Failed to send OTP email. Contact admin.'], 500);
    }

case 'verify_otp':
    $otp = trim($input['otp'] ?? '');
    if (!$otp || strlen($otp) !== 6) resp(['status' => 'error', 'message' => 'Enter your 6-digit OTP.'], 400);

    $stmt = $pdo->prepare("SELECT otp_code, otp_expires_at FROM users WHERE id=? LIMIT 1");
    $stmt->execute([$guard_id]);
    $row = $stmt->fetch();
    if (!$row['otp_code'] || $otp !== $row['otp_code']) resp(['status' => 'error', 'message' => 'Invalid OTP.'], 400);
    if (strtotime($row['otp_expires_at']) < time()) resp(['status' => 'error', 'message' => 'OTP expired. Request a new one.'], 400);

    $pdo->prepare("UPDATE users SET otp_enabled=1, otp_code=NULL, otp_expires_at=NULL WHERE id=?")->execute([$guard_id]);
    resp(['status' => 'success', 'message' => 'Email verified and OTP enabled.']);

case 'disable_otp':
    $pdo->prepare("UPDATE users SET otp_enabled=0 WHERE id=?")->execute([$guard_id]);
    resp(['status' => 'success', 'message' => 'OTP disabled.']);

// ── Construction permits (gate verify) ─────────────────────────────────────
case 'get_active_permits':
    if (get_setting($pdo, 'module_construction_permits_enabled', '1') === '0') {
        resp(['status' => 'error', 'message' => 'Construction permits module is disabled.'], 423);
    }
    $stmt = $pdo->query(
        "SELECT cp.id, cp.permit_number, cp.status, cp.bond_type_code, cp.permit_type,
                cp.project_description, cp.contractor_name, cp.contractor_contact,
                cp.estimated_start_date, cp.estimated_end_date,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                p.block, p.lot,
                CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                (SELECT COUNT(*) FROM construction_workers cw
                  WHERE cw.permit_id = cp.id AND cw.status = 'active') AS worker_count
         FROM construction_permits cp
         LEFT JOIN properties p ON cp.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE cp.status = 'active'
         ORDER BY p.block, p.lot, cp.created_at DESC"
    );
    resp(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

case 'get_permit_workers':
    if (get_setting($pdo, 'module_construction_permits_enabled', '1') === '0') {
        resp(['status' => 'error', 'message' => 'Construction permits module is disabled.'], 423);
    }
    $permit_id = (int)($_GET['permit_id'] ?? $input['permit_id'] ?? 0);
    if (!$permit_id) resp(['status' => 'error', 'message' => 'Permit ID required.'], 400);

    $stmt = $pdo->prepare(
        "SELECT cp.id, cp.permit_number, cp.status, cp.bond_type_code, cp.permit_type,
                cp.project_description, cp.contractor_name, cp.contractor_contact,
                cp.estimated_start_date, cp.estimated_end_date,
                cp.working_hours_start, cp.working_hours_end, cp.working_days,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                CONCAT(o.first_name, ' ', o.last_name) AS owner_name
         FROM construction_permits cp
         LEFT JOIN properties p ON cp.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE cp.id = ?"
    );
    $stmt->execute([$permit_id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) resp(['status' => 'error', 'message' => 'Permit not found.'], 404);

    $wStmt = $pdo->prepare(
        "SELECT id, worker_name, role, id_number, status, permit_card_number,
                valid_from, valid_until, pass_code
         FROM construction_workers
         WHERE permit_id = ?
         ORDER BY worker_name"
    );
    $wStmt->execute([$permit_id]);
    $workers = $wStmt->fetchAll(PDO::FETCH_ASSOC);
    // Never expose full pass_code to the list UI — only a short hint for matching
    foreach ($workers as &$w) {
        $code = (string)($w['pass_code'] ?? '');
        $w['pass_code_hint'] = $code !== '' ? (substr($code, 0, 6) . '…') : null;
        unset($w['pass_code']);
    }
    unset($w);

    resp(['status' => 'success', 'data' => [
        'permit' => $permit,
        'workers' => $workers,
        'is_valid' => ($permit['status'] === 'active'),
        'message' => $permit['status'] === 'active'
            ? 'Active construction permit — workers authorized when within hours.'
            : 'Permit is NOT active (status: ' . $permit['status'] . ').',
    ]]);

case 'scan_worker_permit':
    if (get_setting($pdo, 'module_construction_permits_enabled', '1') === '0') {
        resp(['status' => 'error', 'message' => 'Construction permits module is disabled.'], 423);
    }
    require_once __DIR__ . '/modules/construction_permits.php';
    $pass_code = trim((string)($input['pass_code'] ?? $_GET['pass_code'] ?? $_GET['code'] ?? ''));
    $violation = !empty($input['violation_flag']) || !empty($_GET['violation_flag']);
    $result = handle_scan_worker_permit(
        $pdo,
        ['pass_code' => $pass_code, 'violation_flag' => $violation],
        $guard_id,
        'guard',
        true
    );
    $code = ($result['status'] ?? '') === 'success' ? 200 : 400;
    resp($result, $code);

default:
    resp(['status' => 'error', 'message' => 'Unknown action.'], 400);
}
