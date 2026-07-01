<?php
declare(strict_types=1);

/**
 * sse.php — Server-Sent Events stream for real-time UI notifications.
 *
 * Tenant-scoped (uses get_db_connection() which honors the tenant resolver).
 * Authenticates via the standard session before opening the stream — no
 * unauthenticated client can subscribe.
 *
 * Protocol:
 *   GET /app/php/sse.php?last_id=N
 *   → text/event-stream; one event per new event_log row
 *
 * Each emitted message is `id: <event_log.id>\ndata: {json}\n\n`.
 * Browsers automatically resume from `Last-Event-ID` after a disconnect,
 * which we honor via the `last_id` query param.
 *
 * Falls back to a polling loop (sleep N seconds) — no Redis dependency.
 * If the underlying tenant has no `event_log` table (migration 024 not
 * applied), the stream emits a single 'unsupported' event and closes,
 * letting the client revert to its standard polling.
 */

// Disable output buffering / compression so each chunk flushes immediately.
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', 'off');
@ini_set('implicit_flush', '1');
@ob_implicit_flush(true);
while (ob_get_level() > 0) { @ob_end_flush(); }

require_once __DIR__ . '/middleware/security_headers.php';
require_once __DIR__ . '/middleware/session_hardening.php';
require_once __DIR__ . '/database.php';

apply_security_headers();
start_hardened_session();

// ── AuthN: require an active operator session ───────────────────────────────
// tenant_slug may be absent on sessions created before the fix — fall back to
// the TENANT_SLUG constant resolved from the HTTP Host header.
$_sseSlug = $_SESSION['tenant_slug'] ?? (defined('TENANT_SLUG') ? TENANT_SLUG : '');
if (empty($_SESSION['user_id']) || empty($_sseSlug)) {
    http_response_code(401);
    header('Content-Type: text/plain');
    echo "Unauthorized\n";
    exit;
}

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');                 // nginx
header('X-Content-Type-Options: nosniff');

// Drop session lock so other tabs aren't blocked while we hold this stream.
session_write_close();

$pdo = null;
try {
    $pdo = get_db_connection();
} catch (Throwable $e) {
    error_log('[sse] cannot open tenant DB: ' . $e->getMessage());
    echo "event: error\ndata: " . json_encode(['message' => 'db_unavailable']) . "\n\n";
    @flush();
    exit;
}

// ── Resume from Last-Event-ID header or ?last_id query param ────────────────
$lastSeen = 0;
if (!empty($_SERVER['HTTP_LAST_EVENT_ID'])) {
    $lastSeen = (int)$_SERVER['HTTP_LAST_EVENT_ID'];
} elseif (isset($_GET['last_id'])) {
    $lastSeen = max(0, (int)$_GET['last_id']);
}

// ── Probe schema; if event_log isn't provisioned, signal and exit ───────────
try {
    $exists = (bool)$pdo->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'event_log' LIMIT 1"
    )->fetchColumn();
    if (!$exists) {
        echo "event: unsupported\ndata: " . json_encode(['message' => 'event_log not provisioned']) . "\n\n";
        @flush();
        exit;
    }
    if ($lastSeen === 0) {
        $lastSeen = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM event_log")->fetchColumn();
    }
} catch (Throwable $e) {
    error_log('[sse] schema probe failed: ' . $e->getMessage());
    echo "event: error\ndata: " . json_encode(['message' => 'probe_failed']) . "\n\n";
    @flush();
    exit;
}

// ── Stream loop ─────────────────────────────────────────────────────────────
// Limits: at most SSE_MAX_DURATION seconds, then client auto-reconnects.
const SSE_MAX_DURATION_S = 90;
const SSE_POLL_INTERVAL_S = 2;

@set_time_limit(SSE_MAX_DURATION_S + 10);
$start = time();

// Helper: send a comment-only line as keep-alive every loop.
function sse_send_keepalive(): void {
    echo ": keep-alive " . time() . "\n\n";
    @flush();
}

$stmt = $pdo->prepare(
    "SELECT id, event_name, correlation_id, emitted_at
     FROM event_log
     WHERE id > ?
     ORDER BY id ASC
     LIMIT 50"
);

while ((time() - $start) < SSE_MAX_DURATION_S) {
    if (connection_aborted()) {
        break;
    }
    try {
        $stmt->execute([$lastSeen]);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('[sse] poll failed: ' . $e->getMessage());
        echo "event: error\ndata: " . json_encode(['message' => 'poll_failed']) . "\n\n";
        @flush();
        break;
    }
    if ($rows) {
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $payload = json_encode([
                'id'             => $id,
                'event_name'     => $row['event_name'],
                'correlation_id' => $row['correlation_id'],
                'created_at'     => $row['emitted_at'],
            ]);
            echo "id: {$id}\n";
            echo "event: change\n";
            echo "data: {$payload}\n\n";
            $lastSeen = $id;
        }
        @flush();
    } else {
        sse_send_keepalive();
    }
    sleep(SSE_POLL_INTERVAL_S);
}

// Tell client to reconnect immediately for a fresh stream window.
echo "event: cycle\ndata: " . json_encode(['last_id' => $lastSeen]) . "\n\n";
@flush();
exit;
