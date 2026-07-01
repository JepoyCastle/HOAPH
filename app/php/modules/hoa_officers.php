<?php
declare(strict_types=1);

/**
 * HOA Officers / Board of Directors module.
 *
 * Manages the elected board officers stored in the `hoa_officers` table
 * (created by migration 022). Used by the redesigned setup wizard
 * (Step 2: "Who runs your HOA?"), DHSUD reports, SOA signature blocks,
 * and the public portal "Board" page.
 *
 * RBAC: All write handlers require superadmin OR an explicit
 * `settings_edit` / `settings_delete` permission, mirroring the rest of
 * the settings cluster. Read access is gated by `settings`.
 *
 * Tenant isolation: enforced at the connection layer — each tenant
 * subdomain receives its own PDO bound to its own DB. No tenant_id
 * column is required.
 */

const HOA_OFFICER_POSITIONS = [
    'president',
    'vice_president',
    'treasurer',
    'secretary',
    'auditor',
    'board_member',
    'other',
];

const HOA_OFFICER_DEFAULT_SORT = [
    'president'      => 10,
    'vice_president' => 20,
    'treasurer'      => 30,
    'secretary'      => 40,
    'auditor'        => 50,
    'board_member'   => 60,
    'other'          => 70,
];

/** Sanitise a value before embedding it in an audit-log message. */
function _hoa_officers_audit_safe(string $value, int $max = 80): string
{
    $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '';
    $value = str_replace(['<', '>'], ['‹', '›'], $value);
    return mb_substr($value, 0, $max, 'UTF-8');
}

/**
 * Validate a stored signature image path. Empty string is allowed (no signature).
 *
 * Hardened 2026-04 (M-2): only single-segment filenames under `uploads/officers/`
 * are accepted — no nested directories, no `..`, no double slashes — and when
 * the directory exists on disk we additionally require the file to exist there
 * to prevent dangling/cross-officer references in rendered SOAs and PDFs.
 */
function _hoa_officers_validate_signature_path(string $path): bool
{
    if ($path === '') return true;
    if (mb_strlen($path) > 255) return false;
    if (str_contains($path, '..') || str_contains($path, '//')) return false;
    if (!preg_match('#^uploads/officers/[A-Za-z0-9_\-]+\.(?:png|jpe?g|webp)$#', $path)) {
        return false;
    }
    // Filesystem existence check — only applied when the canonical upload dir
    // is present (skipped in unit tests that build an ephemeral tenant).
    $base = realpath(__DIR__ . '/../../uploads/officers');
    if ($base === false) return true;
    $abs = realpath(__DIR__ . '/../../' . $path);
    return $abs !== false
        && str_starts_with($abs, $base . DIRECTORY_SEPARATOR);
}

// ── Read ────────────────────────────────────────────────────────────────────

/**
 * List HOA officers, ordered by sort_order then position.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_hoa_officers(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // I-1 fix (2026-04): when the api.php gate finds `$_SESSION['custom_permissions']`
    // is null it skips the explicit 403 and forwards $granted=false. Read handlers
    // must therefore consult the role template directly so users with the
    // built-in `settings` role permission are not denied.
    if (!$granted
        && $role !== 'superadmin'
        && !hasPermissionWithRoleFallback('settings',
            $_SESSION['custom_permissions'] ?? null, $role)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $only_active = isset($data['only_active']) ? (string)$data['only_active'] === '1' : false;
    // PII (email/phone) is gated on the broader settings_edit permission; the
    // default read returns roster info safe for the public-facing Board page.
    $include_pii = !empty($data['include_pii'])
        && ($role === 'superadmin'
            || hasPermissionWithRoleFallback('settings_edit',
                $_SESSION['custom_permissions'] ?? null, $role));

    try {
        $cols = 'id, position, position_label, full_name, term_start, term_end,
                 signature_path, linked_user_id, is_active, sort_order,
                 created_at, updated_at';
        if ($include_pii) {
            $cols .= ', email, phone, notes';
        }
        $sql = "SELECT {$cols} FROM hoa_officers";
        if ($only_active) {
            $sql .= ' WHERE is_active = 1';
        }
        $sql .= " ORDER BY sort_order ASC, FIELD(position,
                    'president','vice_president','treasurer','secretary',
                    'auditor','board_member','other'), full_name ASC";

        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        return ['status' => 'success', 'data' => $rows];
    } catch (\Throwable $e) {
        error_log('[hoa_officers] get failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to load officers.'];
    }
}

// ── Write ───────────────────────────────────────────────────────────────────

/**
 * Create or update a single officer record.
 *
 * Accepts $data['id'] for updates; absent or 0 inserts a new row.
 * All writes are wrapped in a transaction so a failed UPDATE never
 * leaves the row half-modified, and the audit log is written
 * inside the same transaction for consistency.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_save_hoa_officer(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // M-1 fix: explicit superadmin OR explicit-perm gate.
    if ($role !== 'superadmin' && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    // ── Validate input ──────────────────────────────────────────────────
    $id              = (int)($data['id'] ?? 0);
    $position        = strtolower(trim((string)($data['position'] ?? '')));
    $position_label  = trim((string)($data['position_label'] ?? ''));
    $full_name       = trim((string)($data['full_name'] ?? ''));
    $email           = trim((string)($data['email'] ?? ''));
    $phone           = trim((string)($data['phone'] ?? ''));
    $term_start      = trim((string)($data['term_start'] ?? ''));
    $term_end        = trim((string)($data['term_end'] ?? ''));
    $signature_path  = trim((string)($data['signature_path'] ?? ''));
    $linked_user_id  = isset($data['linked_user_id']) && $data['linked_user_id'] !== ''
                       ? (int)$data['linked_user_id'] : null;
    $notes           = trim((string)($data['notes'] ?? ''));
    $is_active       = !empty($data['is_active']) ? 1 : 0;
    $sort_order      = isset($data['sort_order']) && $data['sort_order'] !== ''
                       ? (int)$data['sort_order']
                       : (HOA_OFFICER_DEFAULT_SORT[$position] ?? 100);

    if ($full_name === '' || mb_strlen($full_name) > 150) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Full name is required (max 150 characters).'];
    }
    if (!in_array($position, HOA_OFFICER_POSITIONS, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid officer position.'];
    }
    if ($position === 'other' && $position_label === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A custom label is required when position = "other".'];
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Email address is not valid.'];
    }
    if ($email !== '' && mb_strlen($email) > 255) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Email is too long.'];
    }
    if ($phone !== '' && mb_strlen($phone) > 50) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Phone number is too long.'];
    }
    if (mb_strlen($position_label) > 100) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Position label is too long.'];
    }
    if (!_hoa_officers_validate_signature_path($signature_path)) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Signature path must live under uploads/officers/ and end in .png, .jpg, or .webp.',
        ];
    }
    if ($notes !== '' && mb_strlen($notes) > 2000) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Notes are too long (max 2000 characters).'];
    }
    foreach (['term_start' => $term_start, 'term_end' => $term_end] as $label => $val) {
        if ($val !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $val);
            if (!$d || $d->format('Y-m-d') !== $val) {
                http_response_code(400);
                return ['status' => 'error', 'message' => "Invalid date for {$label} (expected YYYY-MM-DD)."];
            }
        }
    }
    if ($term_start !== '' && $term_end !== '' && $term_end < $term_start) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Term end must be on or after term start.'];
    }
    if ($linked_user_id !== null && $linked_user_id > 0) {
        $check = $pdo->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
        $check->execute([$linked_user_id]);
        if (!$check->fetchColumn()) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Linked user does not exist.'];
        }
    }

    // ── Persist inside a transaction ────────────────────────────────────
    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $stmt = $pdo->prepare(
                "UPDATE hoa_officers
                 SET position = ?, position_label = ?, full_name = ?, email = ?,
                     phone = ?, term_start = ?, term_end = ?, signature_path = ?,
                     linked_user_id = ?, notes = ?, is_active = ?, sort_order = ?
                 WHERE id = ?"
            );
            $stmt->execute([
                $position,
                $position_label !== '' ? $position_label : null,
                $full_name,
                $email !== '' ? $email : null,
                $phone !== '' ? $phone : null,
                $term_start !== '' ? $term_start : null,
                $term_end !== '' ? $term_end : null,
                $signature_path !== '' ? $signature_path : null,
                $linked_user_id,
                $notes !== '' ? $notes : null,
                $is_active,
                $sort_order,
                $id,
            ]);
            if ($stmt->rowCount() === 0) {
                // Either the row was missing or no fields actually changed.
                $exists = $pdo->prepare("SELECT id FROM hoa_officers WHERE id = ?");
                $exists->execute([$id]);
                if (!$exists->fetchColumn()) {
                    $pdo->rollBack();
                    http_response_code(404);
                    return ['status' => 'error', 'message' => 'Officer not found.'];
                }
            }
            log_action(
                $pdo,
                $user_id,
                'HOA_OFFICER_UPDATE',
                "Updated officer #{$id} ({$position}) — " . _hoa_officers_audit_safe($full_name)
            );
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO hoa_officers
                    (position, position_label, full_name, email, phone,
                     term_start, term_end, signature_path, linked_user_id,
                     notes, is_active, sort_order, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $position,
                $position_label !== '' ? $position_label : null,
                $full_name,
                $email !== '' ? $email : null,
                $phone !== '' ? $phone : null,
                $term_start !== '' ? $term_start : null,
                $term_end !== '' ? $term_end : null,
                $signature_path !== '' ? $signature_path : null,
                $linked_user_id,
                $notes !== '' ? $notes : null,
                $is_active,
                $sort_order,
                $user_id,
            ]);
            $id = (int)$pdo->lastInsertId();
            log_action(
                $pdo,
                $user_id,
                'HOA_OFFICER_CREATE',
                "Added officer #{$id} ({$position}) — " . _hoa_officers_audit_safe($full_name)
            );
        }

        $pdo->commit();
        return [
            'status'  => 'success',
            'message' => 'Officer saved.',
            'id'      => $id,
        ];
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[hoa_officers] save failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save officer. Please try again.'];
    }
}

// ── Delete ──────────────────────────────────────────────────────────────────

/**
 * Hard-delete an officer record. Audited.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_hoa_officer(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin' && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Officer ID required.'];
    }

    $pdo->beginTransaction();
    try {
        $row = $pdo->prepare("SELECT position, full_name FROM hoa_officers WHERE id = ? LIMIT 1");
        $row->execute([$id]);
        $officer = $row->fetch(PDO::FETCH_ASSOC);
        if (!$officer) {
            $pdo->rollBack();
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Officer not found.'];
        }

        $del = $pdo->prepare("DELETE FROM hoa_officers WHERE id = ?");
        $del->execute([$id]);

        log_action(
            $pdo,
            $user_id,
            'HOA_OFFICER_DELETE',
            "Deleted officer #{$id} ({$officer['position']}) — " . _hoa_officers_audit_safe((string)$officer['full_name'])
        );
        $pdo->commit();

        return ['status' => 'success', 'message' => 'Officer removed.'];
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[hoa_officers] delete failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to delete officer.'];
    }
}

/**
 * Bulk-update sort_order for re-ordering the board roster from the UI.
 * Expects $data['order'] = [['id'=>1,'sort_order'=>10], ...].
 *
 * @return array{status: string, message: string}
 */
function handle_reorder_hoa_officers(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin' && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $order = $data['order'] ?? null;
    if (!is_array($order) || empty($order)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Order list is required.'];
    }

    // Validate all entries before touching the DB.
    $clean = [];
    foreach ($order as $entry) {
        if (!is_array($entry)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Malformed order entry.'];
        }
        $oid = (int)($entry['id'] ?? 0);
        $so  = (int)($entry['sort_order'] ?? 0);
        if ($oid <= 0) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid officer id in order list.'];
        }
        $clean[] = [$so, $oid];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE hoa_officers SET sort_order = ? WHERE id = ?");
        foreach ($clean as $row) {
            $stmt->execute($row);
        }
        log_action(
            $pdo,
            $user_id,
            'HOA_OFFICER_REORDER',
            'Re-ordered ' . count($clean) . ' officer(s).'
        );
        $pdo->commit();
        return ['status' => 'success', 'message' => 'Order saved.'];
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[hoa_officers] reorder failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save officer order.'];
    }
}
