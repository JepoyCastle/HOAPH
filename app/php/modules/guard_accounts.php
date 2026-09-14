<?php
declare(strict_types=1);

/**
 * Guard Accounts Module
 *
 * Handles: Guard user CRUD and unified gate log retrieval.
 */

// ── Get Guard Accounts ───────────────────────────────────────────────────────

function handle_get_guard_accounts(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->prepare(
        "SELECT id, username, full_name, is_online, last_active, created_at
         FROM users WHERE role = 'guard' ORDER BY full_name"
    );
    $stmt->execute();
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $accounts = array_map(fn($u) => [
        'uuid'        => (string)$u['id'],
        'username'    => $u['username'],
        'full_name'   => $u['full_name'] ?? $u['username'],
        'is_online'   => (bool)$u['is_online'],
        'last_active' => $u['last_active'],
        'created_at'  => $u['created_at'],
    ], $accounts);

    return ['status' => 'success', 'data' => $accounts];
}

// ── Save Guard Account ───────────────────────────────────────────────────────

function handle_save_guard_account(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    // Defense-in-depth: refuse the privileged write unless the central gate granted
    // access (or the caller is superadmin). Prevents unauthorized guard create/reset.
    if (!$granted && $role !== 'superadmin') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to perform this action.'];
    }

    $reset_only = !empty($data['_reset_only']);

    if ($reset_only) {
        $uuid = (int)($data['uuid'] ?? 0);
        $new_password = $data['password'] ?? '';
        if (empty($uuid)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Guard ID is required.'];
        }
        if (strlen($new_password) < 6) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Password must be at least 6 characters.'];
        }
        $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ? AND role = 'guard'");
        $stmt->execute([password_hash($new_password, PASSWORD_BCRYPT), $uuid]);
        return ['status' => 'success', 'message' => 'Guard password updated.'];
    }

    // Create new guard
    $username  = trim($data['username'] ?? '');
    $full_name = trim($data['full_name'] ?? '');
    $password  = $data['password'] ?? '';

    if (empty($username)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Username is required.'];
    }
    if (empty($full_name)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Full name is required.'];
    }
    if (strlen($password) < 6) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Password must be at least 6 characters.'];
    }
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Username can only contain letters, numbers, and underscores.'];
    }

    $name_parts = explode(' ', $full_name, 2);
    $first_name = $name_parts[0];
    $last_name  = $name_parts[1] ?? '';

    $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
    $chk->execute([$username]);
    if ((int)$chk->fetchColumn() > 0) {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Username '{$username}' already exists."];
    }

    $stmt = $pdo->prepare(
        "INSERT INTO users (username, first_name, last_name, password, role, created_at)
         VALUES (?, ?, ?, ?, 'guard', NOW())"
    );
    $stmt->execute([$username, $first_name, $last_name, password_hash($password, PASSWORD_BCRYPT)]);

    log_action($pdo, $user_id, 'GUARD_CREATE', "Created guard account: {$username}");
    return ['status' => 'success', 'message' => "Guard account '{$username}' created."];
}

// ── Delete Guard Account ─────────────────────────────────────────────────────

function handle_delete_guard_account(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    // Defense-in-depth: refuse deletion unless the central gate granted access
    // (or the caller is superadmin). Prevents unauthorized guard-account removal.
    if (!$granted && $role !== 'superadmin') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to perform this action.'];
    }

    $guard_id = (int)($data['uuid'] ?? 0);
    if (empty($guard_id)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Guard ID is required.'];
    }

    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'guard'");
    $stmt->execute([$guard_id]);

    log_action($pdo, $user_id, 'GUARD_DELETE', "Deleted guard account ID: {$guard_id}");
    return ['status' => 'success', 'message' => 'Guard account deleted.'];
}

// ── Get Gate Log ─────────────────────────────────────────────────────────────

/**
 * Unified gate data retrieval. Returns different gate log types based on `type` param.
 * Supported types: vehicle_logs, visitors, incidents, warnings, shift_notes, watchlist, messages
 */
function handle_get_gate_log(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $type   = $_GET['type'] ?? 'vehicle_logs';
    $limit  = min((int)($_GET['limit'] ?? 100), 500);
    $offset = max((int)($_GET['offset'] ?? 0), 0);

    switch ($type) {
        case 'vehicle_logs':
            $stmt = $pdo->prepare(
                "SELECT v.*, p.block, p.lot,
                        CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                        u.username AS guard_username
                 FROM gate_vehicle_logs v
                 LEFT JOIN properties p ON v.property_id = p.id
                 LEFT JOIN owners o ON p.owner_id = o.id
                 LEFT JOIN users u ON v.logged_by_user_id = u.id
                 ORDER BY v.logged_at DESC LIMIT ? OFFSET ?"
            );
            $stmt->execute([$limit, $offset]);
            $count_stmt = $pdo->query("SELECT COUNT(*) FROM gate_vehicle_logs");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count_stmt->fetchColumn()];

        case 'visitors':
            $stmt = $pdo->prepare(
                "SELECT gv.*, p.block, p.lot,
                        CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                        u.username AS guard_username
                 FROM gate_visitors gv
                 LEFT JOIN properties p ON gv.property_id = p.id
                 LEFT JOIN owners o ON p.owner_id = o.id
                 LEFT JOIN users u ON gv.guard_user_id = u.id
                 ORDER BY gv.created_at DESC LIMIT ? OFFSET ?"
            );
            $stmt->execute([$limit, $offset]);
            $count_stmt = $pdo->query("SELECT COUNT(*) FROM gate_visitors");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count_stmt->fetchColumn()];

        case 'incidents':
            $stmt = $pdo->prepare(
                "SELECT gi.*, p.block, p.lot,
                        CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                        u.username AS guard_username
                 FROM gate_incidents gi
                 LEFT JOIN properties p ON gi.property_id = p.id
                 LEFT JOIN owners o ON p.owner_id = o.id
                 LEFT JOIN users u ON gi.reported_by_user_id = u.id
                 ORDER BY gi.created_at DESC LIMIT ? OFFSET ?"
            );
            $stmt->execute([$limit, $offset]);
            $count_stmt = $pdo->query("SELECT COUNT(*) FROM gate_incidents");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count_stmt->fetchColumn()];

        case 'warnings':
            $stmt = $pdo->prepare(
                "SELECT gw.*, p.block, p.lot,
                        CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                        u.username AS guard_username
                 FROM gate_delinquent_warnings gw
                 LEFT JOIN properties p ON gw.property_id = p.id
                 LEFT JOIN owners o ON p.owner_id = o.id
                 LEFT JOIN users u ON gw.issued_by_user_id = u.id
                 ORDER BY gw.warning_date DESC LIMIT ? OFFSET ?"
            );
            $stmt->execute([$limit, $offset]);
            $count_stmt = $pdo->query("SELECT COUNT(*) FROM gate_delinquent_warnings");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count_stmt->fetchColumn()];

        case 'shift_notes':
            $stmt = $pdo->prepare(
                "SELECT gs.*, u.username AS guard_username,
                        CONCAT(u.first_name, ' ', u.last_name) AS guard_name
                 FROM gate_shift_notes gs
                 LEFT JOIN users u ON gs.guard_user_id = u.id
                 ORDER BY gs.shift_date DESC, gs.created_at DESC LIMIT ? OFFSET ?"
            );
            $stmt->execute([$limit, $offset]);
            $count_stmt = $pdo->query("SELECT COUNT(*) FROM gate_shift_notes");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count_stmt->fetchColumn()];

        case 'watchlist':
            $stmt = $pdo->prepare(
                "SELECT gw.*, u.username AS guard_username
                 FROM gate_watchlist gw
                 LEFT JOIN users u ON gw.added_by_user_id = u.id
                 ORDER BY gw.created_at DESC LIMIT ? OFFSET ?"
            );
            $stmt->execute([$limit, $offset]);
            $count_stmt = $pdo->query("SELECT COUNT(*) FROM gate_watchlist");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count_stmt->fetchColumn()];

        case 'messages':
            $property_id = (int)($_GET['property_id'] ?? 0);
            if ($property_id > 0) {
                $stmt = $pdo->prepare(
                    "SELECT gm.*, p.block, p.lot,
                            CONCAT(o.first_name, ' ', o.last_name) AS owner_name
                     FROM gate_messages gm
                     LEFT JOIN properties p ON gm.property_id = p.id
                     LEFT JOIN owners o ON p.owner_id = o.id
                     WHERE gm.property_id = ? ORDER BY gm.created_at ASC"
                );
                $stmt->execute([$property_id]);
            } else {
                $stmt = $pdo->prepare(
                    "SELECT gm.property_id, p.block, p.lot,
                            CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                            COUNT(*) AS message_count,
                            MAX(gm.created_at) AS last_message_at,
                            SUM(CASE WHEN gm.is_read = 0 AND gm.sender_type = 'homeowner' THEN 1 ELSE 0 END) AS unread_count
                     FROM gate_messages gm
                     LEFT JOIN properties p ON gm.property_id = p.id
                     LEFT JOIN owners o ON p.owner_id = o.id
                     GROUP BY gm.property_id, p.block, p.lot, owner_name
                     ORDER BY last_message_at DESC LIMIT 100"
                );
                $stmt->execute();
            }
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        default:
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid gate log type.'];
    }
}

/**
 * Legacy alias used by the deployed guard admin page.
 */
function handle_get_gate_vehicle_logs(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $_GET['type'] = 'vehicle_logs';
    return handle_get_gate_log($pdo, $data, $user_id, $role, $granted);
}

/**
 * Legacy alias used by the deployed guard admin page.
 */
function handle_get_gate_visitors(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $_GET['type'] = 'visitors';
    return handle_get_gate_log($pdo, $data, $user_id, $role, $granted);
}

/**
 * Legacy alias used by the deployed guard admin page.
 */
function handle_get_gate_incidents(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $_GET['type'] = 'incidents';
    return handle_get_gate_log($pdo, $data, $user_id, $role, $granted);
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_gate_warnings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $limit  = min((int)($_GET['limit'] ?? 100), 500);
    $offset = max((int)($_GET['offset'] ?? 0), 0);
    $stmt = $pdo->prepare(
        "SELECT gw.*, p.block, p.lot,
                CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                u.username AS guard_username
         FROM gate_delinquent_warnings gw
         LEFT JOIN properties p ON gw.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         LEFT JOIN users u ON gw.issued_by_user_id = u.id
         ORDER BY gw.warning_date DESC LIMIT ? OFFSET ?"
    );
    $stmt->execute([$limit, $offset]);
    $countStmt = $pdo->query("SELECT COUNT(*) FROM gate_delinquent_warnings");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$countStmt->fetchColumn()];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_gate_shift_notes(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $limit  = min((int)($_GET['limit'] ?? 100), 500);
    $offset = max((int)($_GET['offset'] ?? 0), 0);
    $stmt = $pdo->prepare(
        "SELECT gs.*, u.username AS guard_username,
                CONCAT(u.first_name, ' ', u.last_name) AS guard_name
         FROM gate_shift_notes gs
         LEFT JOIN users u ON gs.guard_user_id = u.id
         ORDER BY gs.shift_date DESC, gs.created_at DESC LIMIT ? OFFSET ?"
    );
    $stmt->execute([$limit, $offset]);
    $countStmt = $pdo->query("SELECT COUNT(*) FROM gate_shift_notes");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$countStmt->fetchColumn()];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_gate_watchlist(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $limit  = min((int)($_GET['limit'] ?? 100), 500);
    $offset = max((int)($_GET['offset'] ?? 0), 0);
    $stmt = $pdo->prepare(
        "SELECT gw.*, u.username AS guard_username
         FROM gate_watchlist gw
         LEFT JOIN users u ON gw.added_by_user_id = u.id
         ORDER BY gw.created_at DESC LIMIT ? OFFSET ?"
    );
    $stmt->execute([$limit, $offset]);
    $countStmt = $pdo->query("SELECT COUNT(*) FROM gate_watchlist");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$countStmt->fetchColumn()];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_gate_messages(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = (int)($_GET['property_id'] ?? 0);
    if ($property_id > 0) {
        $stmt = $pdo->prepare(
            "SELECT gm.*, p.block, p.lot,
                    CONCAT(o.first_name, ' ', o.last_name) AS owner_name
             FROM gate_messages gm
             LEFT JOIN properties p ON gm.property_id = p.id
             LEFT JOIN owners o ON p.owner_id = o.id
             WHERE gm.property_id = ? ORDER BY gm.created_at ASC"
        );
        $stmt->execute([$property_id]);
    } else {
        $stmt = $pdo->prepare(
            "SELECT gm.property_id, p.block, p.lot,
                    CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                    COUNT(*) AS message_count,
                    MAX(gm.created_at) AS last_message_at,
                    SUM(CASE WHEN gm.is_read = 0 AND gm.sender_type = 'homeowner' THEN 1 ELSE 0 END) AS unread_count
             FROM gate_messages gm
             LEFT JOIN properties p ON gm.property_id = p.id
             LEFT JOIN owners o ON p.owner_id = o.id
             GROUP BY gm.property_id, p.block, p.lot, owner_name
             ORDER BY last_message_at DESC LIMIT 100"
        );
        $stmt->execute();
    }
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}
