<?php
declare(strict_types=1);

/**
 * Admin Console module.
 *
 * Superadmin tools for operational oversight:
 *   - Active users / presence (derived from the users table — the admin app
 *     uses PHP server sessions, so there is no separate session registry).
 *   - Recent security / admin activity feed (from audit_log).
 *   - Force-logout: bumps users.session_epoch; api.php ends any session whose
 *     stamped epoch is now stale.
 *
 * The session-epoch helpers themselves live in helpers.php so that auth.php
 * (login) and api.php (per-request check) can reach them without loading this
 * module.
 */

/**
 * List users with presence / login metadata (read-only).
 *
 * @return array{status: string, data: list<array<string,mixed>>}
 */
function handle_get_active_sessions(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $rows = $pdo->query(
        "SELECT id, username,
                COALESCE(NULLIF(TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))),''), username) AS full_name,
                role, status,
                COALESCE(is_online, 0) AS is_online,
                last_active, last_login_at,
                COALESCE(login_count, 0) AS login_count,
                COALESCE(failed_login_attempts, 0) AS failed_login_attempts,
                locked_until
         FROM users
         ORDER BY (last_active IS NULL), last_active DESC, id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    // Presence heuristic: online flag AND active within the last 15 minutes.
    foreach ($rows as &$r) {
        $r['id']           = (int)$r['id'];
        $r['is_online']    = (int)$r['is_online'];
        $r['login_count']  = (int)$r['login_count'];
        $recentlyActive    = $r['last_active'] && (strtotime((string)$r['last_active']) > time() - 900);
        $r['online_now']   = ($r['is_online'] === 1 && $recentlyActive) ? 1 : 0;
        $r['is_locked']    = ($r['locked_until'] && strtotime((string)$r['locked_until']) > time()) ? 1 : 0;
        $r['is_self']      = ($r['id'] === $user_id) ? 1 : 0;
    }
    unset($r);

    return ['status' => 'success', 'data' => $rows];
}

/**
 * Recent security / admin activity from the audit log.
 *
 * @return array{status: string, data: list<array<string,mixed>>}
 */
function handle_get_admin_activity(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $limit  = (int)($data['limit'] ?? $_GET['limit'] ?? 50);
    $limit  = max(1, min($limit, 200));
    $filter = trim((string)($data['filter'] ?? $_GET['filter'] ?? ''));

    $sql = "SELECT al.id, al.user_id, al.action, al.details,
                   DATE_FORMAT(al.created_at, '%Y-%m-%d %H:%i:%s') AS created_at,
                   COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), u.username, 'System') AS actor
            FROM audit_log al
            LEFT JOIN users u ON u.id = al.user_id";
    $params = [];
    if ($filter !== '') {
        $sql .= " WHERE al.action LIKE ? OR al.details LIKE ?";
        $params[] = '%' . $filter . '%';
        $params[] = '%' . $filter . '%';
    }
    $sql .= " ORDER BY al.id DESC LIMIT " . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $data_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $data_rows];
}

/**
 * Force a user's active session(s) to end on their next request.
 *
 * @return array{status: string, message: string}
 */
function handle_force_logout_user(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $target = (int)($data['user_id'] ?? 0);
    if ($target <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A valid user is required.'];
    }

    $stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $stmt->execute([$target]);
    $username = $stmt->fetchColumn();
    if ($username === false) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'User not found.'];
    }

    ensure_session_epoch_column($pdo);
    $pdo->prepare("UPDATE users SET session_epoch = session_epoch + 1, is_online = 0 WHERE id = ?")->execute([$target]);

    // Also drop any Officer-Portal token sessions for this user, if present.
    try {
        $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$target]);
    } catch (\Throwable $e) {
        // user_sessions may not exist in this tenant — ignore.
    }

    log_action($pdo, $user_id, 'FORCE_LOGOUT', "Forced logout of user #{$target} ({$username}).");

    return ['status' => 'success', 'message' => "Signed out {$username}. They will be logged out on their next request."];
}
