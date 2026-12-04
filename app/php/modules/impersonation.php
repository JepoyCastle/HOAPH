<?php
declare(strict_types=1);

/**
 * Homeowner Impersonation Module — G4
 *
 * Lets a privileged officer (superadmin / admin) start a *read-only* portal
 * session as a specific homeowner_account. Used for support triage:
 * "show me what the homeowner is seeing" without resetting their password.
 *
 * Security model:
 *   • A short-lived random token (32 bytes raw → 64 hex chars) is minted.
 *   • The SHA-256 of the token is stored in `portal_impersonation_sessions`.
 *   • The raw token is returned to the officer ONCE. The officer SPA POSTs it
 *     to claim_impersonation.php, which writes sessionStorage in the new tab
 *     and redirects to /portal/ — the token never appears in a query string.
 *     portal_api.php validates it and flags the session as read-only.
 *   • Token TTL is hard-capped at 60 minutes; officer can end early.
 *   • Every start/end is written to audit_log via the chained log_action().
 *
 * This file does NOT touch homeowner_accounts.session_token — the homeowner's
 * own session continues uninterrupted in parallel.
 *
 * Endpoints (all require permission 'impersonate_homeowner', mapped in api.php):
 *   start_homeowner_impersonation
 *   end_homeowner_impersonation
 *   list_active_impersonations
 */

const IMPERSONATION_TTL_MINUTES = 60;

function _impersonation_check_role(string $role): ?array
{
    // Tenant role superadmin is the HOA owner. Platform operators are a
    // separate saas_users flag, which this officer session does not carry.
    if (empty($_SESSION['is_platform_admin'])) {
        return ['status' => 'error', 'message' => 'Impersonation is limited to platform administrators.'];
    }
    return null;
}

function _impersonation_feature_enabled(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1");
        $stmt->execute(['mod_impersonation_enabled']);
        $val = $stmt->fetchColumn();
        return $val === false ? true : ((string)$val !== '0');
    } catch (PDOException $e) {
        return true;
    }
}

function handle_start_homeowner_impersonation(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _impersonation_check_role($role)) {
        return $err;
    }
    if (!_impersonation_feature_enabled($pdo)) {
        return ['status' => 'error', 'message' => 'Impersonation is disabled for this tenant.'];
    }

    $accountId = (int)($data['homeowner_account_id'] ?? 0);
    $reason    = trim((string)($data['reason'] ?? ''));
    if ($accountId <= 0) {
        return ['status' => 'error', 'message' => 'homeowner_account_id is required.'];
    }
    if (mb_strlen($reason) > 255) {
        $reason = mb_substr($reason, 0, 255);
    }

    // Verify the target account exists and is active.
    $stmt = $pdo->prepare(
        "SELECT ha.id, ha.username, ha.status, ha.property_id,
                p.block, p.lot,
                CONCAT(COALESCE(o.first_name,''),' ',COALESCE(o.last_name,'')) AS owner_name
         FROM homeowner_accounts ha
         LEFT JOIN properties p ON p.id  = ha.property_id
         LEFT JOIN owners     o ON o.id  = p.owner_id
         WHERE ha.id = ? LIMIT 1"
    );
    $stmt->execute([$accountId]);
    $target = $stmt->fetch();
    if (!$target) {
        return ['status' => 'error', 'message' => 'Homeowner account not found.'];
    }
    if ($target['status'] !== 'active') {
        return ['status' => 'error', 'message' => 'Cannot impersonate a non-active account.'];
    }

    // Mint token and store hash.
    $rawToken = bin2hex(random_bytes(32));
    $hash     = hash('sha256', $rawToken);
    // Compute expiry server-side via SQL so it always matches MySQL's NOW()
    // when validate_token() compares (NULL == "use NOW() + interval").

    // End any prior active sessions by this officer for this target.
    $pdo->prepare(
        "UPDATE portal_impersonation_sessions
         SET ended_at = NOW()
         WHERE homeowner_account_id = ? AND started_by_user_id = ? AND ended_at IS NULL"
    )->execute([$accountId, $user_id]);

    $ins = $pdo->prepare(
        "INSERT INTO portal_impersonation_sessions
            (token_hash, homeowner_account_id, started_by_user_id, started_at, expires_at, reason)
         VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? MINUTE), ?)"
    );
    $ins->execute([$hash, $accountId, $user_id, IMPERSONATION_TTL_MINUTES, $reason ?: null]);
    $sessionId = (int)$pdo->lastInsertId();

    // Read back the actual expiry for the response.
    $exp = $pdo->prepare("SELECT expires_at FROM portal_impersonation_sessions WHERE id = ?");
    $exp->execute([$sessionId]);
    $expires = (string)$exp->fetchColumn();

    log_action(
        $pdo, $user_id, 'IMPERSONATION_START',
        sprintf(
            'Started read-only homeowner impersonation. account_id=%d (Blk %s Lot %s, %s) session_id=%d ttl=%dmin reason=%s',
            $accountId,
            (string)($target['block'] ?? '?'),
            (string)($target['lot']   ?? '?'),
            trim((string)$target['owner_name']),
            $sessionId,
            IMPERSONATION_TTL_MINUTES,
            $reason !== '' ? $reason : '(none)'
        )
    );

    return [
        'status' => 'success',
        'data'   => [
            'session_id'  => $sessionId,
            'token'       => $rawToken,
            'expires_at'  => $expires,
            'ttl_minutes' => IMPERSONATION_TTL_MINUTES,
            'portal_url'  => '/portal/',
            'target'      => [
                'account_id' => $accountId,
                'username'   => (string)$target['username'],
                'block'      => $target['block'] ?? null,
                'lot'        => $target['lot']   ?? null,
                'owner_name' => trim((string)$target['owner_name']),
            ],
        ],
    ];
}

function handle_end_homeowner_impersonation(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _impersonation_check_role($role)) {
        return $err;
    }

    $sessionId = (int)($data['session_id'] ?? 0);
    if ($sessionId <= 0) {
        return ['status' => 'error', 'message' => 'session_id is required.'];
    }

    // Officers can end their own; superadmin can end any.
    $sql = "UPDATE portal_impersonation_sessions
            SET ended_at = NOW()
            WHERE id = ? AND ended_at IS NULL";
    $params = [$sessionId];
    if ($role !== 'superadmin') {
        $sql .= ' AND started_by_user_id = ?';
        $params[] = $user_id;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $closed = $stmt->rowCount();

    if ($closed > 0) {
        log_action(
            $pdo, $user_id, 'IMPERSONATION_END',
            sprintf('Ended impersonation session_id=%d', $sessionId)
        );
    }

    return [
        'status'  => 'success',
        'message' => $closed > 0 ? 'Impersonation ended.' : 'No active session to close.',
    ];
}

function handle_list_active_impersonations(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _impersonation_check_role($role)) {
        return $err;
    }

    $sql = "SELECT pis.id, pis.homeowner_account_id, pis.started_at, pis.expires_at, pis.reason,
                   ha.username AS target_username,
                   p.block, p.lot,
                   u.username AS started_by_username
            FROM portal_impersonation_sessions pis
            LEFT JOIN homeowner_accounts ha ON ha.id = pis.homeowner_account_id
            LEFT JOIN properties         p  ON p.id  = ha.property_id
            LEFT JOIN users              u  ON u.id  = pis.started_by_user_id
            WHERE pis.ended_at IS NULL AND pis.expires_at > NOW()";
    $params = [];
    if ($role !== 'superadmin') {
        $sql .= ' AND pis.started_by_user_id = ?';
        $params[] = $user_id;
    }
    $sql .= ' ORDER BY pis.started_at DESC LIMIT 50';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['status' => 'success', 'data' => $stmt->fetchAll()];
}

/**
 * Lightweight homeowner account picker for the Impersonation page.
 * Returns up to 50 active accounts, optionally filtered by `q`
 * (matches username / first_name / last_name / block-lot).
 */
function handle_list_impersonation_targets(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _impersonation_check_role($role)) {
        return $err;
    }

    $q = trim((string)($data['q'] ?? ''));
    $params = [];
    $where  = "ha.status = 'active'";

    if ($q !== '') {
        $like = '%' . $q . '%';
        $where .= " AND (ha.username LIKE ? OR o.first_name LIKE ? OR o.last_name LIKE ?
                        OR CONCAT(IFNULL(p.block,''), '-', IFNULL(p.lot,'')) LIKE ?)";
        array_push($params, $like, $like, $like, $like);
    }

    $sql = "SELECT ha.id, ha.username, ha.account_type, ha.email,
                   p.block, p.lot, o.first_name, o.last_name
            FROM homeowner_accounts ha
            LEFT JOIN properties p ON p.id = ha.property_id
            LEFT JOIN owners     o ON o.id = p.owner_id
            WHERE $where
            ORDER BY ha.username ASC
            LIMIT 50";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['status' => 'success', 'data' => $stmt->fetchAll()];
}
