<?php
declare(strict_types=1);

/**
 * Event Log module — read-only viewer for the EventBus outbox.
 *
 * Tenant-scoped: every query relies on the connection passed by the
 * tenant resolver. No cross-tenant code paths.
 *
 * Authorization: callers MUST pass the action through `audit_log` permission
 * (see api.php $action_permission_map). This module never bypasses it.
 */

const EVENT_LOG_MAX_LIMIT  = 200;
const EVENT_LOG_MAX_DAYS   = 90;
const EVENT_LOG_KNOWN_NAMES = [
    'payment.approved', 'payment.voided', 'payment.deleted',
    'arrear.created', 'arrear.status_changed', 'penalty.generated',
    'journal_entry.reversed',
];
const EVENT_LOG_KNOWN_STATUSES = ['pending', 'dispatched', 'partial', 'failed'];

/**
 * Confirm the event_log table exists. Avoids 500s on tenants where
 * migration 024 has not yet been applied.
 */
function event_log_table_exists(PDO $pdo): bool
{
    try {
        $stmt = $pdo->query(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'event_log'
             LIMIT 1"
        );
        return (bool) $stmt->fetchColumn();
    } catch (\Throwable $e) {
        error_log('[event_log] table check failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * GET /api.php?action=get_event_log
 *
 * Filters (all optional, all whitelisted):
 *   - event_name : one of EVENT_LOG_KNOWN_NAMES
 *   - status     : one of EVENT_LOG_KNOWN_STATUSES
 *   - days       : 1..90 (default 7)
 *   - search     : substring match against correlation_id (16-byte hex)
 *   - page       : 1..N (default 1)
 *   - limit      : 1..200 (default 50)
 *
 * @return array{status:string, data?:array, message?:string}
 */
function handle_get_event_log(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }

    if (!event_log_table_exists($pdo)) {
        return [
            'status' => 'success',
            'data'   => [
                'enabled'    => false,
                'rows'       => [],
                'pagination' => ['page' => 1, 'limit' => 0, 'total' => 0, 'total_pages' => 0],
                'summary'    => ['pending' => 0, 'dispatched' => 0, 'partial' => 0, 'failed' => 0],
                'message'    => 'Event Bus has not been provisioned for this HOA yet.',
            ],
        ];
    }

    // ── Validate + normalize filters ───────────────────────────────────
    $eventName = isset($_GET['event_name']) ? (string)$_GET['event_name'] : '';
    if ($eventName !== '' && !in_array($eventName, EVENT_LOG_KNOWN_NAMES, true)) {
        $eventName = '';
    }
    $status = isset($_GET['status']) ? (string)$_GET['status'] : '';
    if ($status !== '' && !in_array($status, EVENT_LOG_KNOWN_STATUSES, true)) {
        $status = '';
    }
    $days = isset($_GET['days']) ? (int)$_GET['days'] : 7;
    if ($days < 1 || $days > EVENT_LOG_MAX_DAYS) {
        $days = 7;
    }
    $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
    // correlation_id is hex; restrict to safe charset to keep LIKE injection-proof
    if ($search !== '' && !preg_match('/^[a-f0-9]{4,32}$/i', $search)) {
        $search = '';
    }
    $page  = max(1, (int)($_GET['page']  ?? 1));
    $limit = (int)($_GET['limit'] ?? 50);
    if ($limit < 1 || $limit > EVENT_LOG_MAX_LIMIT) {
        $limit = 50;
    }
    $offset = ($page - 1) * $limit;

    $where  = ['e.emitted_at >= (NOW() - INTERVAL ? DAY)'];
    $params = [$days];
    if ($eventName !== '') {
        $where[]  = 'e.event_name = ?';
        $params[] = $eventName;
    }
    if ($status !== '') {
        $where[]  = 'e.dispatch_status = ?';
        $params[] = $status;
    }
    if ($search !== '') {
        $where[]  = 'e.correlation_id LIKE ?';
        $params[] = $search . '%';
    }
    $whereSql = implode(' AND ', $where);

    try {
        // Total count for pagination
        $countSql = "SELECT COUNT(*) FROM event_log e WHERE {$whereSql}";
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        // Rows
        $sql = "SELECT e.id, e.event_name, e.source_module, e.source_action,
                       e.actor_user_id, e.correlation_id, e.emitted_at,
                       e.dispatch_status, e.dispatched_at,
                       u.username AS actor_username,
                       u.first_name AS actor_first_name, u.last_name AS actor_last_name,
                       (SELECT COUNT(*) FROM event_subscriber_runs r
                        WHERE r.event_log_id = e.id) AS subscriber_count,
                       (SELECT COUNT(*) FROM event_subscriber_runs r
                        WHERE r.event_log_id = e.id AND r.status = 'failed') AS failed_count
                FROM event_log e
                LEFT JOIN users u ON u.id = e.actor_user_id
                WHERE {$whereSql}
                ORDER BY e.id DESC
                LIMIT {$limit} OFFSET {$offset}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Window summary (independent of page)
        $sumStmt = $pdo->prepare(
            "SELECT dispatch_status, COUNT(*) AS cnt
             FROM event_log e
             WHERE e.emitted_at >= (NOW() - INTERVAL ? DAY)
             GROUP BY dispatch_status"
        );
        $sumStmt->execute([$days]);
        $summary = ['pending' => 0, 'dispatched' => 0, 'partial' => 0, 'failed' => 0];
        foreach ($sumStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = (string)$r['dispatch_status'];
            if (isset($summary[$key])) {
                $summary[$key] = (int)$r['cnt'];
            }
        }

        // Feature flag state
        $flagStmt = $pdo->prepare(
            "SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1"
        );
        $flagStmt->execute(['mod_event_bus_enabled']);
        $enabled = ((string)$flagStmt->fetchColumn()) === '1';

        return [
            'status' => 'success',
            'data'   => [
                'enabled'    => $enabled,
                'rows'       => $rows,
                'pagination' => [
                    'page'        => $page,
                    'limit'       => $limit,
                    'total'       => $total,
                    'total_pages' => $limit > 0 ? (int) ceil($total / $limit) : 0,
                ],
                'summary'    => $summary,
                'filters'    => [
                    'event_name' => $eventName,
                    'status'     => $status,
                    'days'       => $days,
                    'search'     => $search,
                ],
            ],
        ];
    } catch (\Throwable $e) {
        error_log('[event_log] get_event_log failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Unable to load event log.'];
    }
}

/**
 * GET /api.php?action=get_event_log_detail&id=N
 *
 * Returns the full event row + payload + every subscriber run.
 *
 * @return array{status:string, data?:array, message?:string}
 */
function handle_get_event_log_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    if (!event_log_table_exists($pdo)) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Event Bus is not provisioned.'];
    }

    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Event ID is required.'];
    }

    try {
        $eventStmt = $pdo->prepare(
            "SELECT e.id, e.event_name, e.payload_json, e.source_module, e.source_action,
                    e.actor_user_id, e.correlation_id, e.emitted_at,
                    e.dispatch_status, e.dispatched_at,
                    u.username AS actor_username,
                    u.first_name AS actor_first_name, u.last_name AS actor_last_name
             FROM event_log e
             LEFT JOIN users u ON u.id = e.actor_user_id
             WHERE e.id = ?
             LIMIT 1"
        );
        $eventStmt->execute([$id]);
        $event = $eventStmt->fetch(PDO::FETCH_ASSOC);

        if (!$event) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Event not found.'];
        }

        // Decode payload server-side so the client never has to re-parse a string.
        $payload = json_decode((string)$event['payload_json'], true);
        if (!is_array($payload)) {
            $payload = [];
        }
        unset($event['payload_json']);
        $event['payload'] = $payload;

        $subStmt = $pdo->prepare(
            "SELECT id, subscriber_key, status, error_message,
                    duration_ms, started_at
             FROM event_subscriber_runs
             WHERE event_log_id = ?
             ORDER BY id ASC"
        );
        $subStmt->execute([$id]);
        $event['subscribers'] = $subStmt->fetchAll(PDO::FETCH_ASSOC);

        return ['status' => 'success', 'data' => $event];
    } catch (\Throwable $e) {
        error_log('[event_log] get_event_log_detail failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Unable to load event detail.'];
    }
}
