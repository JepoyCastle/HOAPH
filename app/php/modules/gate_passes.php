<?php
declare(strict_types=1);

/**
 * QR Gate Pass Module
 *
 * Handles: gate pass lifecycle (create → approve → active → used/expired/revoked)
 * and scan logging via the guard officer portal or admin panel.
 *
 * Pass codes are cryptographically random (bin2hex(random_bytes(32))).
 * QR image rendering is handled client-side using the pass_code as payload.
 *
 * Permitted roles (unless noted per handler):
 *   create/view:  any authenticated user with gate_log permission
 *   approve:      admin, superadmin
 *   revoke:       admin, superadmin
 *   scan:         guard, admin, superadmin (gate_log permission)
 */

// ─── Constants ────────────────────────────────────────────────────────────────

const GATE_PASS_TYPES = ['visitor', 'delivery', 'contractor', 'move_in', 'move_out', 'other'];

/** Types that require manual admin approval before activation. */
const GATE_PASS_MANUAL_APPROVE_TYPES = ['contractor', 'move_in', 'move_out'];

/** Default pass types whose use is restricted when the host property is delinquent (M2). */
const GATE_PASS_DEFAULT_RESTRICTED_TYPES = ['contractor', 'move_in', 'move_out'];

/**
 * Resolve the configured set of restrictable pass types from settings (CSV whitelist).
 * Falls back to {@see GATE_PASS_DEFAULT_RESTRICTED_TYPES}.
 *
 * @return list<string>
 */
function gatepass_restricted_types(PDO $pdo): array
{
    $csv = (string)(get_setting($pdo, 'mod_gatepass_restrict_types') ?: '');
    if ($csv === '') {
        return GATE_PASS_DEFAULT_RESTRICTED_TYPES;
    }
    $list = array_filter(array_map('trim', explode(',', strtolower($csv))));
    return $list ?: GATE_PASS_DEFAULT_RESTRICTED_TYPES;
}

/**
 * M2: Reject if the host property exceeds the good-standing arrears threshold
 * AND the pass type is in the restrictable whitelist.
 *
 * @return array{ok:bool,message?:string}
 */
function gatepass_enforce_standing(PDO $pdo, int $property_id, string $pass_type): array
{
    $restricted = gatepass_restricted_types($pdo);
    if (!in_array($pass_type, $restricted, true)) {
        return ['ok' => true];
    }

    $threshold = (int)(get_setting($pdo, 'mod_good_standing_max_arrears_months') ?: 0);
    if ($threshold <= 0) {
        $threshold = (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
    }

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS unpaid_months, COALESCE(SUM(amount), 0) AS balance
           FROM arrears
          WHERE property_id = ?
            AND status = 'unpaid'
            AND type IN ('dues','penalty','fine')"
    );
    $stmt->execute([$property_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $unpaid  = (int)($row['unpaid_months'] ?? 0);
    $balance = (string)($row['balance'] ?? '0');

    if ($unpaid >= $threshold && bccomp($balance, '0.01', 2) >= 0) {
        return [
            'ok'      => false,
            'message' => "Property is delinquent ({$unpaid} unpaid months, threshold {$threshold}). "
                       . "Restricted pass type '{$pass_type}' is blocked until arrears are settled.",
        ];
    }
    return ['ok' => true];
}

// ─── 1. Create Gate Pass ──────────────────────────────────────────────────────

/**
 * Create a new gate pass.
 * Pass type determines initial status: visitors auto-activate, others require approval.
 *
 * @return array{status: string, message: string, id?: int, pass_code?: string}
 */
function handle_create_gate_pass(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff', 'cashier'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions to create a gate pass.'];
    }

    // ── Required fields ───────────────────────────────────────────────────────
    $property_id   = (int)($data['property_id'] ?? 0);
    $pass_type     = trim($data['pass_type'] ?? '');
    $visitor_name  = trim($data['visitor_name'] ?? '');
    $valid_from    = trim($data['valid_from'] ?? '');
    $valid_until   = trim($data['valid_until'] ?? '');
    $max_entries   = (int)($data['max_entries'] ?? 1);

    // ── Optional fields ───────────────────────────────────────────────────────
    $visitor_id_type = trim($data['visitor_id_type'] ?? '');
    $visitor_id_ref  = trim($data['visitor_id_ref'] ?? '');
    $vehicle_plate   = strtoupper(trim($data['vehicle_plate'] ?? ''));
    $purpose         = trim($data['purpose'] ?? '');
    $notes           = trim($data['notes'] ?? '');

    // ── Validation ────────────────────────────────────────────────────────────
    if (!$property_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'property_id is required.'];
    }

    if (!in_array($pass_type, GATE_PASS_TYPES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid pass_type.'];
    }

    if ($visitor_name === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'visitor_name is required.'];
    }

    if (strlen($visitor_name) > 200) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'visitor_name exceeds 200 characters.'];
    }

    $allowed_id_types = ['id_card', 'drivers_license', 'passport', 'other', ''];
    if (!in_array($visitor_id_type, $allowed_id_types, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid visitor_id_type.'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $valid_from) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $valid_until)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'valid_from and valid_until must be YYYY-MM-DD HH:MM or YYYY-MM-DDTHH:MM.'];
    }

    // Normalise T → space
    $valid_from  = str_replace('T', ' ', $valid_from);
    $valid_until = str_replace('T', ' ', $valid_until);

    if ($valid_until <= $valid_from) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'valid_until must be after valid_from.'];
    }

    // ── Behavior: enforce mod_gatepass_validity_hours cap ────────────────────
    $maxHours = (int)(get_setting($pdo, 'mod_gatepass_validity_hours') ?: 0);
    if ($maxHours > 0) {
        $diffSec = strtotime($valid_until) - strtotime($valid_from);
        if ($diffSec > $maxHours * 3600) {
            http_response_code(400);
            return ['status' => 'error', 'message' => "Gate pass duration cannot exceed {$maxHours} hours."];
        }
    }

    if ($max_entries < 0) {
        $max_entries = 0; // 0 = unlimited
    }

    // ── Verify property exists (prevents lateral injection of arbitrary IDs) ──
    $prop_chk = $pdo->prepare("SELECT id FROM properties WHERE id = ?");
    $prop_chk->execute([$property_id]);
    if (!$prop_chk->fetchColumn()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found.'];
    }

    // ── M2: Block restrictable pass types when host property is delinquent ──
    $standing = gatepass_enforce_standing($pdo, $property_id, $pass_type);
    if (!$standing['ok']) {
        http_response_code(403);
        return ['status' => 'error', 'message' => $standing['message']];
    }

    // ── Behavior: enforce mod_gatepass_max_per_day per requester/property ────
    // Counts passes whose valid_from falls on the same calendar day. Requested
    // by the same user OR for the same property — prevents both flooding by a
    // single user and "round-tripping" by spreading requests across users.
    $maxPerDay = (int)(get_setting($pdo, 'mod_gatepass_max_per_day') ?: 0);
    if ($maxPerDay > 0) {
        $dayKey = substr($valid_from, 0, 10);
        $cnt = $pdo->prepare(
            "SELECT COUNT(*) FROM gate_passes
             WHERE DATE(valid_from) = ?
               AND status NOT IN ('revoked','expired')
               AND (requested_by = ? OR property_id = ?)"
        );
        $cnt->execute([$dayKey, $user_id, $property_id]);
        if ((int)$cnt->fetchColumn() >= $maxPerDay) {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => "Daily gate-pass limit reached ({$maxPerDay} per homeowner per day).",
            ];
        }
    }

    // ── Determine initial status ──────────────────────────────────────────────
    // Respect per-tenant setting overrides for auto-approve types
    $settings = get_all_settings($pdo);
    $auto_approve_csv = $settings['gate_pass_auto_approve_types'] ?? 'visitor';
    $auto_approve_types = array_map('trim', explode(',', $auto_approve_csv));

    $initial_status = in_array($pass_type, $auto_approve_types, true) ? 'active' : 'pending';

    // mod_gatepass_require_homeowner_approval — when ON, force every visitor
    // pass into "pending" regardless of the auto_approve_types list, so the
    // homeowner must explicitly approve from the portal.
    $requireApproval = get_setting($pdo, 'mod_gatepass_require_homeowner_approval') === '1';
    if ($requireApproval && $pass_type === 'visitor') {
        $initial_status = 'pending';
    }

    // ── Generate unique pass code ─────────────────────────────────────────────
    $pass_code = bin2hex(random_bytes(32));

    // ── Persist ───────────────────────────────────────────────────────────────
    $pdo->prepare(
        "INSERT INTO gate_passes
             (pass_code, pass_type, property_id, requested_by, visitor_name,
              visitor_id_type, visitor_id_ref, vehicle_plate, purpose,
              valid_from, valid_until, max_entries, status, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $pass_code,
        $pass_type,
        $property_id,
        $user_id,
        $visitor_name,
        $visitor_id_type !== '' ? $visitor_id_type : null,
        $visitor_id_ref !== '' ? $visitor_id_ref : null,
        $vehicle_plate !== '' ? $vehicle_plate : null,
        $purpose !== '' ? $purpose : null,
        $valid_from,
        $valid_until,
        $max_entries,
        $initial_status,
        $notes !== '' ? $notes : null,
    ]);
    $pass_id = (int)$pdo->lastInsertId();

    log_action($pdo, $user_id, 'GATE_PASS_CREATE',
        "Created {$pass_type} gate pass #{$pass_id} for property #{$property_id} – {$visitor_name} (status: {$initial_status})");

    // Workflow Engine bridge: if a workflow is mapped for gate_pass and the
    // pass requires approval (i.e. starts as 'pending'), kick off an instance.
    // No-op when engine is disabled, no mapping exists, or pass auto-activated.
    if ($initial_status === 'pending') {
        require_once dirname(__DIR__) . '/workflow_bridge.php';
        wf_bridge_start($pdo, 'gate_pass', $pass_id, $user_id);
    }

    return [
        'status'    => 'success',
        'message'   => 'Gate pass created.',
        'id'        => $pass_id,
        'pass_code' => $pass_code,
        'pass_status' => $initial_status,
    ];
}

// ─── 2. List Gate Passes ──────────────────────────────────────────────────────

/**
 * @return array{status: string, data: list<array>}
 */
function handle_get_gate_passes(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff', 'cashier', 'guard'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions.'];
    }

    $property_id    = isset($data['property_id']) ? (int)$data['property_id'] : null;
    $status_filter  = $data['status'] ?? $_GET['status'] ?? null;
    $type_filter    = $data['pass_type'] ?? $_GET['pass_type'] ?? null;
    $date_filter    = $data['date'] ?? $_GET['date'] ?? null; // YYYY-MM-DD

    $sql = "SELECT gp.*,
                   p.block, p.lot,
                   CONCAT(o.last_name, ', ', o.first_name) AS owner_name,
                   CONCAT(u.first_name, ' ', u.last_name)  AS requested_by_name,
                   CONCAT(a.first_name, ' ', a.last_name)  AS approved_by_name
            FROM gate_passes gp
            JOIN properties p ON gp.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id
            JOIN users u ON gp.requested_by = u.id
            LEFT JOIN users a ON gp.approved_by = a.id";

    $params = [];
    $where  = [];

    // Auto-expire passes whose valid_until has passed (mark expired on read)
    // (background job alternative; done via WHERE for display; actual UPDATE handled by a cron in Phase 3)

    if ($property_id) {
        $where[]  = 'gp.property_id = ?';
        $params[] = $property_id;
    }

    if ($status_filter !== null &&
        in_array($status_filter, ['pending','active','used','expired','revoked'], true)) {
        $where[]  = 'gp.status = ?';
        $params[] = $status_filter;
    }

    if ($type_filter !== null && in_array($type_filter, GATE_PASS_TYPES, true)) {
        $where[]  = 'gp.pass_type = ?';
        $params[] = $type_filter;
    }

    if ($date_filter !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_filter)) {
        $where[] = 'DATE(gp.valid_from) <= ? AND DATE(gp.valid_until) >= ?';
        $params[] = $date_filter;
        $params[] = $date_filter;
    }

    // Homeowner scoping: non-staff roles see only passes for their own properties
    if (!in_array($role, ['superadmin', 'admin', 'staff', 'guard'], true) && !$granted) {
        $where[]  = 'gp.requested_by = ?';
        $params[] = $user_id;
    }

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY gp.created_at DESC LIMIT 300';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ─── 3. Gate Pass Detail ──────────────────────────────────────────────────────

/**
 * @return array{status: string, data: array}
 */
function handle_get_gate_pass_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff', 'cashier', 'guard'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions.'];
    }

    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Gate pass ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT gp.*,
                p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name,
                CONCAT(u.first_name, ' ', u.last_name)  AS requested_by_name,
                CONCAT(a.first_name, ' ', a.last_name)  AS approved_by_name
         FROM gate_passes gp
         JOIN properties p ON gp.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         JOIN users u ON gp.requested_by = u.id
         LEFT JOIN users a ON gp.approved_by = a.id
         WHERE gp.id = ?"
    );
    $stmt->execute([$id]);
    $pass = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pass) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Gate pass not found.'];
    }

    // Attach scan history
    $stmt2 = $pdo->prepare(
        "SELECT gps.*,
                CONCAT(u.first_name, ' ', u.last_name) AS guard_name
         FROM gate_pass_scans gps
         LEFT JOIN users u ON gps.scanned_by = u.id
         WHERE gps.gate_pass_id = ?
         ORDER BY gps.scanned_at DESC"
    );
    $stmt2->execute([$id]);
    $pass['scans'] = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $pass];
}

// ─── 4. Approve Gate Pass ─────────────────────────────────────────────────────

/**
 * Admin/superadmin approves a pending gate pass, activating it.
 *
 * @return array{status: string, message: string}
 */
function handle_approve_gate_pass(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may approve gate passes.'];
    }

    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Gate pass ID required.'];
    }

    $stmt = $pdo->prepare("SELECT id, status, pass_type FROM gate_passes WHERE id = ?");
    $stmt->execute([$id]);
    $pass = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pass) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Gate pass not found.'];
    }

    if ($pass['status'] !== 'pending') {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Only pending passes can be approved. Current status: '{$pass['status']}'."];
    }

    // Workflow Engine bridge: if a managed instance exists, advance it. The
    // legacy 'active' status is only mirrored once the workflow completes.
    require_once dirname(__DIR__) . '/workflow_bridge.php';
    $wf = wf_bridge_advance($pdo, 'gate_pass', $id, $user_id, $role, (string)($data['notes'] ?? ''));
    if (!empty($wf['error'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => $wf['error']];
    }
    if ($wf['handled'] && empty($wf['completed'])) {
        // Intermediate step approved — legacy status stays 'pending'.
        log_action($pdo, $user_id, 'GATE_PASS_APPROVE_STEP', "Workflow step advanced for gate pass #{$id}");
        return ['status' => 'success', 'message' => 'Workflow step approved. Pass remains pending until final step.'];
    }

    $pdo->prepare(
        "UPDATE gate_passes SET status = 'active', approved_by = ?, updated_at = NOW() WHERE id = ?"
    )->execute([$user_id, $id]);

    log_action($pdo, $user_id, 'GATE_PASS_APPROVE', "Approved gate pass #{$id}");

    return ['status' => 'success', 'message' => 'Gate pass approved and activated.'];
}

// ─── 5. Revoke Gate Pass ──────────────────────────────────────────────────────

/**
 * Admin/superadmin revokes an active or pending gate pass.
 *
 * @return array{status: string, message: string}
 */
function handle_revoke_gate_pass(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may revoke gate passes.'];
    }

    $id     = (int)($data['id'] ?? 0);
    $reason = trim($data['reason'] ?? '');

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Gate pass ID required.'];
    }

    $stmt = $pdo->prepare("SELECT id, status FROM gate_passes WHERE id = ?");
    $stmt->execute([$id]);
    $pass = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pass) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Gate pass not found.'];
    }

    if (in_array($pass['status'], ['revoked', 'expired', 'used'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Gate pass is already '{$pass['status']}'."];
    }

    // Workflow Engine bridge: reject any open instance before mirroring
    // the legacy revoked status. Engine off / no mapping is a no-op.
    require_once dirname(__DIR__) . '/workflow_bridge.php';
    $wf = wf_bridge_reject($pdo, 'gate_pass', $id, $user_id, $role, $reason !== '' ? $reason : null);
    if (!empty($wf['error'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => $wf['error']];
    }

    $pdo->prepare(
        "UPDATE gate_passes
         SET status = 'revoked', revoked_by = ?, revoked_reason = ?, updated_at = NOW()
         WHERE id = ?"
    )->execute([$user_id, $reason !== '' ? $reason : null, $id]);

    log_action($pdo, $user_id, 'GATE_PASS_REVOKE',
        "Revoked gate pass #{$id}" . ($reason !== '' ? " – {$reason}" : ''));

    return ['status' => 'success', 'message' => 'Gate pass revoked.'];
}

// ─── 6. Scan Gate Pass ────────────────────────────────────────────────────────

/**
 * Guard or admin scans a gate pass QR code.
 * Validates pass, records entry/exit, increments entry_count.
 *
 * @return array{status: string, message: string, pass?: array}
 */
function handle_scan_gate_pass(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff', 'guard'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions to scan passes.'];
    }

    $pass_code     = trim($data['pass_code'] ?? '');
    $scan_type     = trim($data['scan_type'] ?? 'entry');
    $scan_location = trim($data['scan_location'] ?? '');
    $scan_method   = trim($data['scan_method'] ?? 'qr_scan');
    $notes         = trim($data['notes'] ?? '');

    if ($pass_code === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'pass_code is required.'];
    }

    // Validate pass_code format (64 hex chars) to prevent injection patterns
    if (!preg_match('/^[0-9a-f]{64}$/', $pass_code)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid pass_code format.'];
    }

    if (!in_array($scan_type, ['entry', 'exit'], true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'scan_type must be entry or exit.'];
    }

    if (!in_array($scan_method, ['qr_scan', 'manual', 'api'], true)) {
        $scan_method = 'qr_scan';
    }

    // ── Fetch pass by code ────────────────────────────────────────────────────
    $stmt = $pdo->prepare(
        "SELECT gp.*,
                p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name
         FROM gate_passes gp
         JOIN properties p ON gp.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE gp.pass_code = ?"
    );
    $stmt->execute([$pass_code]);
    $pass = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pass) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Gate pass not found.', 'scan_result' => 'not_found'];
    }

    // ── State checks ──────────────────────────────────────────────────────────
    $now = date('Y-m-d H:i:s');

    if ($pass['status'] === 'revoked') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'This pass has been revoked.', 'scan_result' => 'revoked'];
    }

    if ($pass['status'] === 'pending') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'This pass has not been approved yet.', 'scan_result' => 'pending'];
    }

    // A 'used' pass has exhausted its entry allowance, but a legitimate exit
    // scan must still be recorded so occupancy tracking stays correct (mirrors
    // the entry-only cap check below). Only block further entry scans here.
    if ($pass['status'] === 'used' && $scan_type === 'entry') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'This pass has already been fully used.', 'scan_result' => 'used'];
    }

    if ($pass['status'] === 'expired') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'This pass has expired.', 'scan_result' => 'expired'];
    }

    if ($now < $pass['valid_from']) {
        http_response_code(403);
        return [
            'status'      => 'error',
            'message'     => 'This pass is not valid yet (valid from ' . $pass['valid_from'] . ').',
            'scan_result' => 'not_yet_valid',
        ];
    }

    if ($now > $pass['valid_until']) {
        // Mark as expired
        $pdo->prepare("UPDATE gate_passes SET status = 'expired', updated_at = NOW() WHERE id = ?")
            ->execute([(int)$pass['id']]);
        http_response_code(403);
        return ['status' => 'error', 'message' => 'This pass has expired.', 'scan_result' => 'expired'];
    }

    // Check entry count only for entry scans
    $max = (int)$pass['max_entries'];
    $cnt = (int)$pass['entry_count'];
    if ($scan_type === 'entry' && $max > 0 && $cnt >= $max) {
        http_response_code(403);
        return [
            'status'      => 'error',
            'message'     => "Maximum entries ({$max}) reached for this pass.",
            'scan_result' => 'max_entries_reached',
        ];
    }

    // ── M2: Block restrictable pass scans when host property is delinquent ──
    if ($scan_type === 'entry') {
        $standing = gatepass_enforce_standing($pdo, (int)$pass['property_id'], (string)$pass['pass_type']);
        if (!$standing['ok']) {
            http_response_code(403);
            return [
                'status'      => 'error',
                'message'     => $standing['message'],
                'scan_result' => 'delinquent',
            ];
        }
    }

    // ── Record scan ───────────────────────────────────────────────────────────
    $pdo->prepare(
        "INSERT INTO gate_pass_scans
             (gate_pass_id, scan_type, scanned_by, scanned_at, scan_location, scan_method, notes)
         VALUES (?, ?, ?, NOW(), ?, ?, ?)"
    )->execute([
        (int)$pass['id'],
        $scan_type,
        $user_id,
        $scan_location !== '' ? $scan_location : null,
        $scan_method,
        $notes !== '' ? $notes : null,
    ]);

    // ── Update entry_count and possibly mark as used ──────────────────────────
    $new_count = $scan_type === 'entry' ? $cnt + 1 : $cnt;
    $new_status = ($max > 0 && $new_count >= $max) ? 'used' : $pass['status'];

    $pdo->prepare(
        "UPDATE gate_passes SET entry_count = ?, status = ?, updated_at = NOW() WHERE id = ?"
    )->execute([$new_count, $new_status, (int)$pass['id']]);

    log_action($pdo, $user_id, 'GATE_PASS_SCAN',
        "Scanned gate pass #{$pass['id']} ({$scan_type}) for {$pass['visitor_name']} – Blk {$pass['block']} Lot {$pass['lot']}");

    return [
        'status'      => 'success',
        'message'     => ucfirst($scan_type) . ' recorded for ' . $pass['visitor_name'] . '.',
        'scan_result' => 'allowed',
        'pass'        => [
            'id'           => (int)$pass['id'],
            'visitor_name' => $pass['visitor_name'],
            'pass_type'    => $pass['pass_type'],
            'property'     => 'Blk ' . $pass['block'] . ' Lot ' . $pass['lot'],
            'owner_name'   => $pass['owner_name'],
            'valid_until'  => $pass['valid_until'],
            'entry_count'  => $new_count,
            'max_entries'  => $max,
            'new_status'   => $new_status,
        ],
    ];
}

// ─── 7. Gate Pass Scan Log ────────────────────────────────────────────────────

/**
 * Returns paginated scan history for all gate passes or a specific pass.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_gate_pass_log(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff', 'guard'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions.'];
    }

    $pass_id     = isset($data['pass_id']) ? (int)$data['pass_id'] : null;
    $date_filter = $data['date'] ?? $_GET['date'] ?? null;
    // Clamp limit to a sane 1..500 range: a negative value would produce an
    // invalid MySQL "LIMIT -1" and crash the endpoint with a 500.
    $limit       = max(1, min((int)($data['limit'] ?? $_GET['limit'] ?? 100), 500));

    $sql = "SELECT gps.*,
                   gp.visitor_name, gp.pass_type,
                   p.block, p.lot,
                   CONCAT(u.first_name, ' ', u.last_name) AS guard_name
            FROM gate_pass_scans gps
            JOIN gate_passes gp ON gps.gate_pass_id = gp.id
            JOIN properties p ON gp.property_id = p.id
            LEFT JOIN users u ON gps.scanned_by = u.id";

    $params = [];
    $where  = [];

    if ($pass_id) {
        $where[]  = 'gps.gate_pass_id = ?';
        $params[] = $pass_id;
    }

    if ($date_filter !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_filter)) {
        $where[]  = 'DATE(gps.scanned_at) = ?';
        $params[] = $date_filter;
    }

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY gps.scanned_at DESC LIMIT ?';
    $params[] = $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ─── 8. Get Gate Pass QR Payload ─────────────────────────────────────────────

/**
 * Returns the pass_code and metadata needed for the client-side QR renderer.
 * The frontend passes pass_code as QR content via a JS QR library (e.g. qrcode.js).
 *
 * @return array{status: string, data: array}
 */
function handle_get_gate_pass_qr(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff', 'cashier', 'guard'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions.'];
    }

    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Gate pass ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT gp.id, gp.pass_code, gp.pass_type, gp.visitor_name,
                gp.valid_from, gp.valid_until, gp.max_entries, gp.status,
                p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name
         FROM gate_passes gp
         JOIN properties p ON gp.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE gp.id = ?"
    );
    $stmt->execute([$id]);
    $pass = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pass) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Gate pass not found.'];
    }

    return ['status' => 'success', 'data' => $pass];
}

// ─── L1 Helper: batch-revoke gate passes on delinquency ──────────────────────

/**
 * Revoke all active/pending contractor and move_in gate passes for a
 * delinquent property.  Called by the delinquency snapshot generator.
 *
 * Only pass types that represent ongoing access risk ('contractor','move_in')
 * are revoked; visitor passes expire naturally within hours and are left alone.
 *
 * @param  int $property_id  The delinquent property.
 * @param  int $revoked_by   User ID that triggered the delinquency snapshot.
 * @return int               Number of passes revoked.
 */
function revoke_gate_passes_for_delinquent_property(PDO $pdo, int $property_id, int $revoked_by): int
{
    $stmt = $pdo->prepare(
        "UPDATE gate_passes
         SET status        = 'revoked',
             revoked_by    = ?,
             revoked_reason = 'standing_change',
             updated_at    = NOW()
         WHERE property_id = ?
           AND pass_type   IN ('contractor', 'move_in')
           AND status      IN ('active', 'pending')"
    );
    $stmt->execute([$revoked_by, $property_id]);

    return $stmt->rowCount();
}
