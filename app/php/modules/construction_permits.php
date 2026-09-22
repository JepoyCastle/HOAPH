<?php
declare(strict_types=1);

/**
 * Construction Permits Module
 *
 * Handles: Permits CRUD, workflow transitions, approval/rejection/revision,
 * document upload, comments, workers, assignment, workflow management & validation.
 */

if (!function_exists('notify_homeowner')) {
    require_once __DIR__ . '/portal_notifier.php';
}

/**
 * Step-by-step homeowner instructions keyed by permit status.
 */
function _permit_status_instructions(string $status): string
{
    $map = [
        'submitted'           => 'Your application has been received. The HOA office is reviewing the documents you submitted. No action is needed from you yet.',
        'under_review'        => 'Your application is being reviewed. You may be contacted for clarifications. Please monitor your email and the homeowner portal.',
        'docs_verified'       => 'Your documents have been verified. Please wait for the next approval step.',
        'revision_requested'  => 'Revisions are required. Please review the comments from the HOA office, update your documents, and re-submit through the portal.',
        'awaiting_payment'    => 'Please settle your construction bond and any required fees at the HOA office or via the portal. Construction may begin once payment is confirmed.',
        'final_approval'      => 'Bond payment is confirmed. Your permit is awaiting final digital approval before construction may begin.',
        'approved'            => 'Congratulations, your permit has been approved and digitally signed. Please proceed to settle the construction bond and any applicable fees.',
        'active'              => 'Your permit is active. You may proceed with construction. Ensure workers carry their permits and observe community rules.',
        'completed'           => 'Your construction project is marked complete. You may now request release of your construction bond, less any applicable non-refundable fees.',
        'bond_released'       => 'Your construction bond has been released. Thank you for following community rules during the construction period.',
        'rejected'            => 'Your application was not approved. Please review the rejection reason from the HOA office and re-submit a corrected application if you wish.',
        'cancelled'           => 'This permit has been cancelled. Contact the HOA office if this was done in error.',
    ];
    return $map[$status] ?? 'Please log in to your homeowner portal for the next steps and details.';
}

/**
 * Send a construction-permit progress notification (opt-out aware, best-effort).
 */
function _notify_permit_progress(
    PDO $pdo,
    int $permitId,
    string $statusKey,
    string $statusLabel,
    string $extraNote = ''
): void {
    try {
        if (!function_exists('notify_homeowner')) {
            return;
        }
        $stmt = $pdo->prepare(
            'SELECT id, permit_number, property_id, project_description FROM construction_permits WHERE id = ?'
        );
        $stmt->execute([$permitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $propId = (int)$row['property_id'];
        if ($propId <= 0) {
            return;
        }

        $permitNum = htmlspecialchars((string)$row['permit_number'], ENT_QUOTES);
        $proj      = htmlspecialchars((string)($row['project_description'] ?? ''), ENT_QUOTES);
        $instr     = _permit_status_instructions($statusKey);
        $extra     = $extraNote !== ''
            ? "<div style='background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:.75rem 1rem;margin:.75rem 0;'><strong>Note from HOA:</strong><br>"
              . nl2br(htmlspecialchars($extraNote, ENT_QUOTES)) . '</div>'
            : '';
        $portalUrl = function_exists('tenant_portal_url')
            ? htmlspecialchars(rtrim(tenant_portal_url($pdo), '/') . '/', ENT_QUOTES)
            : '#';
        $labelSafe = htmlspecialchars($statusLabel, ENT_QUOTES);
        $body = "<h3 style='color:#0d6efd;margin:0 0 .75rem;'>Construction Permit Update</h3>"
              . "<table style='border-collapse:collapse;width:100%;max-width:480px;margin:.75rem 0;font-size:.875rem;'>"
              . "<tr><td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;width:35%;'>Permit #</td>"
              . "<td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'><strong>{$permitNum}</strong></td></tr>"
              . ($proj !== ''
                  ? "<tr><td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;'>Project</td>"
                    . "<td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'>{$proj}</td></tr>"
                  : '')
              . "<tr><td style='padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;'>New Status</td>"
              . "<td style='padding:.4rem .75rem;border:1px solid #e2e8f0;'>"
              . "<span style='display:inline-block;background:#e7f1ff;color:#0a58ca;padding:.2rem .6rem;border-radius:999px;font-weight:600;'>{$labelSafe}</span></td></tr>"
              . '</table>'
              . $extra
              . "<h4 style='color:#0d6efd;margin:1rem 0 .35rem;'>What happens next</h4>"
              . "<p style='margin:.25rem 0;'>" . htmlspecialchars($instr, ENT_QUOTES) . '</p>'
              . "<p style='margin-top:1rem;'>View full permit details via your "
              . "<a href='{$portalUrl}' style='color:#0d6efd;font-weight:600;'>Homeowner Portal</a>.</p>";
        notify_homeowner(
            $pdo,
            $propId,
            'notify_construction',
            "Construction Permit {$row['permit_number']} - {$statusLabel}",
            $body
        );
    } catch (\Throwable $e) {
        error_log('notify permit progress failed: ' . $e->getMessage());
    }
}

// ── Helpers ──────────────────────────────────────────────────────────────────

/**
 * Resolve the uploads root directory, tenant-aware.
 */
function cp_uploads_root(): string
{
    return defined('TENANT_UPLOADS_DIR')
        ? rtrim(TENANT_UPLOADS_DIR, '/\\')
        : rtrim(dirname(__DIR__, 2) . '/uploads', '/\\');
}

/**
 * Convert a DB-stored relative path (e.g. 'uploads/construction/4/file.pdf')
 * to an absolute filesystem path, stripping the 'uploads/' prefix since
 * cp_uploads_root() already points to the uploads directory.
 */
function cp_resolve_file_path(string $relative_path): string
{
    $stripped = preg_replace('#^uploads[/\\\\]#', '', $relative_path);
    return cp_uploads_root() . '/' . $stripped;
}

function generate_permit_number(PDO $pdo): string
{
    $year = date('Y');
    $stmt = $pdo->prepare(
        "SELECT permit_number FROM construction_permits
         WHERE permit_number LIKE ? ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute(["CP-{$year}-%"]);
    $last = $stmt->fetchColumn();
    $next = 1;
    if ($last && preg_match('/CP-\d{4}-(\d+)$/', $last, $m)) {
        $next = (int)$m[1] + 1;
    }
    return sprintf("CP-%s-%04d", $year, $next);
}

function cp_legacy_status_map(): array
{
    return [
        'submitted' => 'awaiting_docs',
        'under_review' => 'awaiting_docs',
        'approved' => 'awaiting_payment',
        'paid' => 'active',
        'in_construction' => 'active',
        'inspection' => 'completed',
    ];
}

function cp_normalize_status(?string $status): string
{
    $status_key = strtolower(trim((string)$status));
    $legacy_map = cp_legacy_status_map();

    return $legacy_map[$status_key] ?? $status_key;
}

function cp_expand_status_filter(string $status): array
{
    $normalized_status = cp_normalize_status($status);
    if ($normalized_status === '') {
        return [];
    }

    $statuses = [$normalized_status];
    foreach (cp_legacy_status_map() as $legacy_status => $current_status) {
        if ($current_status === $normalized_status) {
            $statuses[] = $legacy_status;
        }
    }

    return array_values(array_unique($statuses));
}

function cp_apply_normalized_status(array $permit): array
{
    $raw_status = (string)($permit['status'] ?? '');
    $permit['raw_status'] = $raw_status;
    $permit['status'] = cp_normalize_status($raw_status);

    return $permit;
}

function cp_get_workflow_step(PDO $pdo, string $status): ?array
{
    $step_key = cp_normalize_status($status);
    if ($step_key === '') {
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT step_key, label, allowed_next_steps, is_terminal, is_enabled
         FROM permit_workflow_steps WHERE step_key = ? LIMIT 1"
    );
    $stmt->execute([$step_key]);
    $step = $stmt->fetch(PDO::FETCH_ASSOC);

    return $step ?: null;
}

function cp_is_non_terminal_status(PDO $pdo, string $status): bool
{
    $step = cp_get_workflow_step($pdo, $status);

    if ($step === null) {
        return true;
    }

    return !(bool)$step['is_terminal'];
}

function cp_reserved_status_update_targets(): array
{
    return [
        'draft',
        'pre_clearance',
        'awaiting_docs',
        'technical_review',
        'revision_requested',
        'awaiting_payment',
        'final_approval',
        'active',
        'completed',
        'bond_released',
        'rejected',
    ];
}

function validate_permit_transition(PDO $pdo, string $current_status, string $new_status): array
{
    $current = cp_get_workflow_step($pdo, $current_status);
    if (!$current) {
        return ['valid' => false, 'error' => 'Current status not found in workflow'];
    }
    if ($current['is_terminal']) {
        return ['valid' => false, 'error' => 'Cannot transition from a terminal status'];
    }

    $target = cp_get_workflow_step($pdo, $new_status);
    if (!$target) {
        return ['valid' => false, 'error' => 'Target status does not exist'];
    }
    if (!$target['is_enabled']) {
        return ['valid' => false, 'error' => 'Target step is currently disabled'];
    }

    if ($new_status === 'cancelled') {
        return ['valid' => true];
    }

    $allowed = json_decode($current['allowed_next_steps'] ?? '[]', true);
    if (!empty($allowed) && !in_array($new_status, $allowed, true)) {
        return ['valid' => false, 'error' => "Cannot move from '{$current['step_key']}' to '{$new_status}'"];
    }

    return ['valid' => true];
}

function add_system_comment(
    PDO $pdo,
    int $permit_id,
    string $message,
    ?int $user_id = null,
    string $user_name = 'System'
): void {
    $stmt = $pdo->prepare(
        "INSERT INTO construction_comments
         (permit_id, author_type, author_id, author_name, comment, is_system)
         VALUES (?, 'admin', ?, ?, ?, 1)"
    );
    $stmt->execute([$permit_id, $user_id ?? 0, $user_name, $message]);
}

function get_username(PDO $pdo, int $user_id): string
{
    $stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    return $stmt->fetchColumn() ?: 'Unknown';
}

// ── Permits CRUD ─────────────────────────────────────────────────────────────

/**
 * @return array{status: string, data: list<array<string, mixed>>, counts: array<string, int>}
 */
function handle_get_construction_permits(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $status      = trim((string)($_GET['status'] ?? ''));
    $bond_type   = $_GET['bond_type'] ?? '';
    $search      = trim($_GET['search'] ?? '');
    $property_id = $_GET['property_id'] ?? '';

    $sql = "SELECT cp.*, p.block, p.lot,
                   CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                   u_assigned.username AS assigned_to_name,
                   u_approved.username AS approved_by_name,
                   ps.name AS bond_type_name, ps.unit_amount AS bond_type_amount
            FROM construction_permits cp
            LEFT JOIN properties p ON cp.property_id = p.id
            LEFT JOIN users u_assigned ON cp.assigned_to = u_assigned.id
            LEFT JOIN users u_approved ON cp.approved_by = u_approved.id
            LEFT JOIN products_services ps
                ON CONCAT('BOND_', UPPER(cp.bond_type_code)) COLLATE utf8mb4_unicode_ci
                    = ps.code COLLATE utf8mb4_unicode_ci
            WHERE 1=1";
    $params = [];

    if ($status) {
        $status_filters = cp_expand_status_filter($status);
        if (count($status_filters) === 1) {
            $sql .= " AND cp.status = ?";
            $params[] = $status_filters[0];
        } elseif (!empty($status_filters)) {
            $placeholders = implode(', ', array_fill(0, count($status_filters), '?'));
            $sql .= " AND cp.status IN ({$placeholders})";
            array_push($params, ...$status_filters);
        }
    }
    if ($bond_type) {
        $sql .= " AND cp.bond_type_code = ?";
        $params[] = $bond_type;
    }
    if ($property_id) {
        $sql .= " AND cp.property_id = ?";
        $params[] = (int)$property_id;
    }
    if ($search) {
        $sql .= " AND (cp.permit_number LIKE ? OR cp.project_description LIKE ?
                   OR cp.contractor_name LIKE ?
                   OR CONCAT('Blk ', p.block, ' Lot ', p.lot) COLLATE utf8mb4_unicode_ci LIKE ?)";
        $like = "%{$search}%";
        $params = array_merge($params, [$like, $like, $like, $like]);
    }

    $sql .= " ORDER BY cp.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $permits = [];
    while ($permit = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $permits[] = cp_apply_normalized_status($permit);
    }

    $counts_stmt = $pdo->query("SELECT status FROM construction_permits");
    $counts = [];
    while ($row = $counts_stmt->fetch(PDO::FETCH_ASSOC)) {
        $normalized_status = cp_normalize_status((string)$row['status']);
        $counts[$normalized_status] = ($counts[$normalized_status] ?? 0) + 1;
    }

    return ['status' => 'success', 'data' => $permits, 'counts' => $counts];
}

/**
 * @return array{status: string, data?: array<string, mixed>, message?: string}
 */
function handle_get_construction_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare(
        "SELECT cp.*, p.block, p.lot,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                u_assigned.username AS assigned_to_name,
                u_approved.username AS approved_by_name,
                u_inspected.username AS inspected_by_name,
                u_created.username AS created_by_name,
                ps.name AS bond_type_name, ps.unit_amount AS bond_type_amount,
                COALESCE(ps_nr.unit_amount, 0.00) AS non_refundable_amount
         FROM construction_permits cp
         LEFT JOIN properties p ON cp.property_id = p.id
         LEFT JOIN users u_assigned ON cp.assigned_to = u_assigned.id
         LEFT JOIN users u_approved ON cp.approved_by = u_approved.id
         LEFT JOIN users u_inspected ON cp.inspected_by = u_inspected.id
         LEFT JOIN users u_created ON cp.created_by = u_created.id
         LEFT JOIN products_services ps
             ON CONCAT('BOND_', UPPER(cp.bond_type_code)) COLLATE utf8mb4_unicode_ci
                 = ps.code COLLATE utf8mb4_unicode_ci
         LEFT JOIN products_services ps_nr
             ON CONCAT('BOND_NR_', UPPER(cp.bond_type_code)) COLLATE utf8mb4_unicode_ci
                 = ps_nr.code COLLATE utf8mb4_unicode_ci
         WHERE cp.id = ?"
    );
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $permit = cp_apply_normalized_status($permit);

    $doc_stmt = $pdo->prepare("SELECT * FROM construction_documents WHERE permit_id = ? ORDER BY created_at ASC");
    $doc_stmt->execute([$id]);
    $permit['documents'] = $doc_stmt->fetchAll(PDO::FETCH_ASSOC);

    $com_stmt = $pdo->prepare("SELECT * FROM construction_comments WHERE permit_id = ? ORDER BY created_at ASC");
    $com_stmt->execute([$id]);
    $permit['comments'] = $com_stmt->fetchAll(PDO::FETCH_ASSOC);

    $wrk_stmt = $pdo->prepare("SELECT * FROM construction_workers WHERE permit_id = ? ORDER BY created_at ASC");
    $wrk_stmt->execute([$id]);
    $permit['workers'] = $wrk_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Stage clearances
    $clr_stmt = $pdo->prepare(
        "SELECT psc.*, u.username AS cleared_by_name
         FROM permit_stage_clearances psc
         LEFT JOIN users u ON psc.cleared_by = u.id
         WHERE psc.permit_id = ? ORDER BY psc.cleared_at ASC"
    );
    $clr_stmt->execute([$id]);
    $permit['stage_clearances'] = $clr_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Damage tickets
    $dmg_stmt = $pdo->prepare(
        "SELECT pdt.*, u.username AS reported_by_name
         FROM permit_damage_tickets pdt
         LEFT JOIN users u ON pdt.reported_by = u.id
         WHERE pdt.permit_id = ? ORDER BY pdt.created_at ASC"
    );
    $dmg_stmt->execute([$id]);
    $permit['damage_tickets'] = $dmg_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Document requirements for this permit type
    $req_stmt = $pdo->prepare(
        "SELECT * FROM permit_document_requirements
         WHERE is_active = 1 AND FIND_IN_SET(?, required_for) > 0
         ORDER BY sort_order ASC"
    );
    $req_stmt->execute([$permit['permit_type'] ?? 'minor_renovation']);
    $permit['document_requirements'] = $req_stmt->fetchAll(PDO::FETCH_ASSOC);

    $wf_stmt = $pdo->query("SELECT * FROM permit_workflow_steps WHERE is_enabled = 1 ORDER BY sort_order ASC");
    $permit['workflow_steps'] = $wf_stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($permit['workflow_steps'] as &$ws) {
        $ws['allowed_next_steps'] = json_decode($ws['allowed_next_steps'] ?? '[]', true);
    }
    unset($ws);

    // Bond payment status (auto-detect from payments table)
    $permit['bond_payment_status'] = cp_find_matching_bond_payment(
        $pdo,
        (int)$permit['property_id'],
        $permit['bond_type_code'] ?? ''
    );

    return ['status' => 'success', 'data' => $permit];
}

/**
 * @return array{status: string, message: string, id?: int, permit_number?: string}
 */
function handle_save_construction_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id                  = !empty($data['id']) ? (int)$data['id'] : 0;
    $property_id         = (int)($data['property_id'] ?? 0);
    // Normalize bond_type_code to lowercase so it matches the canonical rank keys
    // ('interior'/'exterior') used by cp_find_matching_bond_payment (fixes mixed-case bypass).
    $bond_type_code      = strtolower(trim($data['bond_type_code'] ?? ''));
    $project_description = trim($data['project_description'] ?? '');
    $contractor_name     = trim($data['contractor_name'] ?? '');
    $contractor_contact  = trim($data['contractor_contact'] ?? '');
    $estimated_start     = $data['estimated_start_date'] ?? null;
    $estimated_end       = $data['estimated_end_date'] ?? null;
    $permit_type         = trim($data['permit_type'] ?? 'minor_renovation');

    $valid_permit_types = ['minor_renovation', 'major_renovation', 'new_construction'];
    if (!in_array($permit_type, $valid_permit_types, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid permit type'];
    }

    if (!$property_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property is required'];
    }
    if (!$bond_type_code) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Bond type is required'];
    }
    if (!$project_description) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Project description is required'];
    }

    $psCode = 'BOND_' . strtoupper($bond_type_code);
    $bt = $pdo->prepare(
        "SELECT code, unit_amount AS total_amount
         FROM products_services WHERE code = ? AND status = 'active'"
    );
    $bt->execute([$psCode]);
    $bond_type = $bt->fetch(PDO::FETCH_ASSOC);
    if (!$bond_type) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid bond type'];
    }

    // ── Module-setting enforcement ────────────────────────────────────────────
    // mod_permits_max_duration_days — server caps end_date - start_date.
    if ($estimated_start && $estimated_end) {
        $maxDays = (int)(get_setting($pdo, 'mod_permits_max_duration_days') ?: 180);
        if ($maxDays > 0) {
            $startTs = strtotime((string)$estimated_start);
            $endTs   = strtotime((string)$estimated_end);
            if ($startTs && $endTs && $endTs >= $startTs) {
                $diffDays = (int)floor(($endTs - $startTs) / 86400);
                if ($diffDays > $maxDays) {
                    http_response_code(400);
                    return [
                        'status'  => 'error',
                        'message' => "Permit duration ({$diffDays} days) exceeds "
                                   . "the configured maximum of {$maxDays} days.",
                    ];
                }
            }
        }
    }

    // mod_permits_require_neighbor_consent — if ON, the permit must have at
    // least one uploaded document tagged neighbor_consent before it can be
    // created (we only block on initial create; updates may modify documents
    // separately).
    if (!$id && get_setting($pdo, 'mod_permits_require_neighbor_consent') === '1') {
        // No documents have been attached yet on a brand-new permit, so the
        // policy can only be enforced when the caller submits a flag asserting
        // that consent was provided. We require an explicit
        // `neighbor_consent_attached=1` field from the client; this lets the
        // UI guard the upload UX and the server still enforce the rule.
        $consentAcked = (string)($data['neighbor_consent_attached'] ?? '') === '1';
        if (!$consentAcked) {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => 'This HOA requires neighbor consent. '
                           . 'Upload signed consent letter(s) and confirm '
                           . 'before creating the permit.',
            ];
        }
    }

    if ($id > 0) {
        try {
            $pdo->beginTransaction();

            $existing_stmt = $pdo->prepare(
                "SELECT id, permit_number, property_id, status
                 FROM construction_permits
                 WHERE id = ?
                 FOR UPDATE"
            );
            $existing_stmt->execute([$id]);
            $existing_permit = $existing_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing_permit) {
                $pdo->rollBack();
                http_response_code(404);
                return ['status' => 'error', 'message' => 'Permit not found'];
            }

            $property_changed = (int)$existing_permit['property_id'] !== $property_id;

            if ($property_changed) {
                if (cp_normalize_status((string)$existing_permit['status']) !== 'draft') {
                    $pdo->rollBack();
                    http_response_code(409);
                    return [
                        'status'  => 'error',
                        'message' => 'Property cannot be changed once the permit leaves draft.',
                    ];
                }

                $property_stmt = $pdo->prepare(
                    "SELECT id, permit_number, status
                     FROM construction_permits
                     WHERE property_id = ? AND id <> ?
                     FOR UPDATE"
                );
                $property_stmt->execute([$property_id, $id]);
                $target_property_permits = $property_stmt->fetchAll(PDO::FETCH_ASSOC);

                $active_permit = null;
                foreach ($target_property_permits as $target_property_permit) {
                    if (cp_is_non_terminal_status($pdo, (string)$target_property_permit['status'])) {
                        $active_permit = cp_apply_normalized_status($target_property_permit);
                        break;
                    }
                }

                if ($active_permit) {
                    $pdo->rollBack();
                    http_response_code(409);
                    return [
                        'status'  => 'error',
                        'message' => "This property already has an active permit"
                            . " ({$active_permit['permit_number']} — {$active_permit['status']})."
                            . ' Only one active construction permit per property is allowed.',
                    ];
                }
            }

            $stmt = $pdo->prepare(
                "UPDATE construction_permits SET
                 property_id = ?, bond_type_code = ?, project_description = ?,
                 contractor_name = ?, contractor_contact = ?,
                 estimated_start_date = ?, estimated_end_date = ?, bond_amount = ?,
                 permit_type = ?
                 WHERE id = ?"
            );
            $stmt->execute([
                $property_id, $bond_type_code, $project_description,
                $contractor_name ?: null, $contractor_contact ?: null,
                $estimated_start ?: null, $estimated_end ?: null,
                $bond_type['total_amount'], $permit_type, $id,
            ]);

            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            log_action($pdo, $user_id, 'PERMIT_UPDATE', "Updated construction permit #{$id}");
            return ['status' => 'success', 'message' => 'Permit updated.', 'id' => $id];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Error updating construction permit: ' . $e->getMessage());
            http_response_code(500);

            return ['status' => 'error', 'message' => 'Unable to update permit at this time.'];
        }
    }

    $month_start = date('Y-m-01');

    try {
        $pdo->beginTransaction();

        $existing_stmt = $pdo->prepare(
            "SELECT id, permit_number, status, created_at
             FROM construction_permits
             WHERE property_id = ?
             FOR UPDATE"
        );
        $existing_stmt->execute([$property_id]);
        $existing_permits = $existing_stmt->fetchAll(PDO::FETCH_ASSOC);

        $rate_count = 0;
        $active_permit = null;
        foreach ($existing_permits as $existing_permit) {
            if (($existing_permit['created_at'] ?? '') >= $month_start) {
                $rate_count++;
            }

            if ($active_permit === null && cp_is_non_terminal_status($pdo, (string)$existing_permit['status'])) {
                $active_permit = cp_apply_normalized_status($existing_permit);
            }
        }

        if ($rate_count >= 3) {
            $pdo->rollBack();
            http_response_code(429);
            return ['status' => 'error', 'message' => 'Maximum 3 applications per property per month.'];
        }

        if ($active_permit) {
            $pdo->rollBack();
            http_response_code(409);
            return [
                'status'  => 'error',
                'message' => "This property already has an active permit"
                    . " ({$active_permit['permit_number']} — {$active_permit['status']})."
                    . ' Only one active construction permit per property is allowed.',
            ];
        }

        $permit_number = generate_permit_number($pdo);
        $stmt = $pdo->prepare(
            "INSERT INTO construction_permits
             (permit_number, property_id, bond_type_code, project_description,
              contractor_name, contractor_contact, estimated_start_date, estimated_end_date,
              bond_amount, permit_type, status, created_by, submitted_via)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, 'admin')"
        );
        $stmt->execute([
            $permit_number, $property_id, $bond_type_code, $project_description,
            $contractor_name ?: null, $contractor_contact ?: null,
            $estimated_start ?: null, $estimated_end ?: null,
            $bond_type['total_amount'], $permit_type, $user_id,
        ]);
        $new_id = (int)$pdo->lastInsertId();

        add_system_comment(
            $pdo,
            $new_id,
            "Permit application created as draft.",
            $user_id,
            get_username($pdo, $user_id)
        );
        log_action($pdo, $user_id, 'PERMIT_CREATE', "Created construction permit {$permit_number}");

        $pdo->commit();

        return [
            'status' => 'success', 'message' => 'Permit created.',
            'id' => $new_id, 'permit_number' => $permit_number,
        ];
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Error creating construction permit: ' . $e->getMessage());
        http_response_code(500);

        return ['status' => 'error', 'message' => 'Unable to create permit at this time.'];
    }
}

function handle_delete_construction_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare("SELECT permit_number, status FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $normalized_status = cp_normalize_status((string)$permit['status']);
    if ($normalized_status !== 'draft' && cp_is_non_terminal_status($pdo, (string)$permit['status'])) {
        http_response_code(409);
        return [
            'status' => 'error',
            'message' => 'Only draft or terminal permits can be deleted.'
                . ' Cancel or complete the permit first.',
        ];
    }

    // Delete associated files from disk after the database delete succeeds.
    $doc_paths = [];
    $docs = $pdo->prepare("SELECT file_path FROM construction_documents WHERE permit_id = ?");
    $docs->execute([$id]);
    while ($doc = $docs->fetch(PDO::FETCH_ASSOC)) {
        $doc_paths[] = cp_resolve_file_path($doc['file_path']);
    }

    try {
        $pdo->beginTransaction();

        $pdo->prepare(
            "UPDATE gate_passes
             SET status = 'expired', updated_at = NOW()
             WHERE pass_code IN (
                 SELECT pass_code FROM construction_workers WHERE permit_id = ?
             )
             AND status = 'active'"
        )->execute([$id]);

        $pdo->prepare(
            "UPDATE construction_workers
             SET status = 'revoked'
             WHERE permit_id = ? AND status = 'active'"
        )->execute([$id]);

        // CASCADE handles child tables.
        $pdo->prepare("DELETE FROM construction_permits WHERE id = ?")->execute([$id]);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Error deleting construction permit: ' . $e->getMessage());
        http_response_code(500);

        return ['status' => 'error', 'message' => 'Unable to delete permit at this time.'];
    }

    foreach ($doc_paths as $full_path) {
        if (file_exists($full_path)) {
            @unlink($full_path);
        }
    }

    $upload_dir = cp_uploads_root() . '/construction/' . $id;
    if (is_dir($upload_dir)) {
        @rmdir($upload_dir);
    }

    log_action($pdo, $user_id, 'PERMIT_DELETE', "Deleted construction permit {$permit['permit_number']}");
    return ['status' => 'success', 'message' => 'Permit deleted.'];
}

// ── Status Engine ────────────────────────────────────────────────────────────

/**
 * @return array{status: string, message: string}
 */
function handle_update_permit_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id         = (int)($data['id'] ?? 0);
    $new_status = trim($data['status'] ?? '');
    if (!$id || !$new_status) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID and status are required'];
    }
    if (!preg_match('/^[a-z0-9_]+$/', $new_status)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid status format'];
    }

    $normalized_new_status = cp_normalize_status($new_status);
    if (
        $normalized_new_status !== 'cancelled'
        && in_array($normalized_new_status, cp_reserved_status_update_targets(), true)
    ) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Use the dedicated action for this status change.'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number, property_id, bond_type_code, status FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $validation = validate_permit_transition($pdo, $permit['status'], $new_status);
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    // L6 fix: gate awaiting_payment → active on proof of bond payment
    $current_normalized = cp_normalize_status((string)$permit['status']);
    if ($normalized_new_status === 'active' && $current_normalized === 'awaiting_payment') {
        $bond_status = cp_get_bond_payment_status($pdo, (int)$permit['property_id']);
        if (!$bond_status['has_active_bond']) {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => 'Cannot activate permit: no approved bond payment found for this property. '
                    . 'The homeowner must pay the construction bond at the HOA office first.',
            ];
        }
    }

    $step_stmt = $pdo->prepare(
        'SELECT label, COALESCE(notify_homeowner, 1) AS notify_homeowner
         FROM permit_workflow_steps WHERE step_key = ?'
    );
    $step_stmt->execute([$new_status]);
    $step_row = $step_stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $step_label = (string)($step_row['label'] ?? $new_status);
    $should_notify = (int)($step_row['notify_homeowner'] ?? 1) === 1;

    try {
        $pdo->beginTransaction();

        $pdo->prepare("UPDATE construction_permits SET status = ? WHERE id = ?")
            ->execute([$new_status, $id]);

        if ($normalized_new_status === 'cancelled') {
            $pdo->prepare(
                "UPDATE construction_workers
                 SET status = 'revoked'
                 WHERE permit_id = ? AND status = 'active'"
            )->execute([$id]);

            $pdo->prepare(
                "UPDATE gate_passes
                 SET status = 'expired', updated_at = NOW()
                 WHERE pass_code IN (
                     SELECT pass_code FROM construction_workers WHERE permit_id = ?
                 )
                 AND status = 'active'"
            )->execute([$id]);
        }

        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Error updating permit status: ' . $e->getMessage());
        http_response_code(500);

        return ['status' => 'error', 'message' => 'Unable to update permit status at this time.'];
    }

    $username = get_username($pdo, $user_id);
    add_system_comment($pdo, $id, "Status changed to \"{$step_label}\" by {$username}.", $user_id, $username);
    log_action(
        $pdo,
        $user_id,
        'PERMIT_STATUS',
        "Changed permit {$permit['permit_number']} status: {$permit['status']} → {$new_status}"
    );

    if ($should_notify) {
        _notify_permit_progress($pdo, $id, $normalized_new_status, $step_label);
    }

    return ['status' => 'success', 'message' => "Status updated to {$step_label}."];
}

// ── Approval / Rejection ─────────────────────────────────────────────────────

function handle_approve_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id             = (int)($data['id'] ?? 0);
    $signature_data = $data['signature_data'] ?? '';
    $signer_title   = trim($data['signer_title'] ?? '');

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }
    if (!$signature_data) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Digital signature is required'];
    }
    if (!$signer_title) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Signer title is required'];
    }
    if (!preg_match('/^data:image\/png;base64,/', $signature_data)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid signature format. Must be a PNG image.'];
    }
    if (strlen($signature_data) > 700000) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Signature data too large.'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number, status FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $validation = validate_permit_transition($pdo, $permit['status'], 'active');
    if (!$validation['valid']) {
        // Fallback: try legacy 'approved' transition for backward compat
        $validation = validate_permit_transition($pdo, $permit['status'], 'approved');
        if (!$validation['valid']) {
            http_response_code(400);
            return ['status' => 'error', 'message' => $validation['error']];
        }
    }

    $username = get_username($pdo, $user_id);
    $new_status = 'active';

    // Check if 'active' is a valid next step; if not fall back to what's valid
    $val_active = validate_permit_transition($pdo, $permit['status'], 'active');
    if (!$val_active['valid']) {
        $new_status = 'approved';
    }

    // Workflow Engine bridge: if a managed instance exists, advance it.
    // The legacy 'active'/'approved' status is only mirrored once the
    // workflow completes its terminal step.
    require_once dirname(__DIR__) . '/workflow_bridge.php';
    $wf = wf_bridge_advance($pdo, 'construction_permit', $id, $user_id, $role,
        "Signed by {$username} ({$signer_title})");
    if (!empty($wf['error'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => $wf['error']];
    }
    if ($wf['handled'] && empty($wf['completed'])) {
        // Intermediate step — record signature/clearance but do NOT mirror final status.
        add_system_comment(
            $pdo,
            $id,
            "Workflow step approved by {$username} ({$signer_title}). Awaiting next step.",
            $user_id,
            $username
        );
        log_action($pdo, $user_id, 'PERMIT_APPROVE_STEP',
            "Workflow step advanced for permit {$permit['permit_number']}");
        return ['status' => 'success', 'message' => 'Workflow step approved. Permit remains pending until final step.'];
    }

    $upd = $pdo->prepare(
        "UPDATE construction_permits SET
         status = ?, approved_by = ?, approved_at = NOW(),
         signature_data = ?, signer_title = ?
         WHERE id = ?"
    );
    $upd->execute([$new_status, $user_id, $signature_data, $signer_title, $id]);

    add_system_comment(
        $pdo,
        $id,
        "Final approval granted and digitally signed by {$username} ({$signer_title}).",
        $user_id,
        $username
    );
    log_action($pdo, $user_id, 'PERMIT_APPROVE', "Approved permit {$permit['permit_number']}");

    // Record stage clearance
    $pdo->prepare(
        "INSERT INTO permit_stage_clearances (permit_id, stage_key, cleared_by, notes)
         VALUES (?, 'final_approval', ?, 'Digitally signed approval')"
    )->execute([$id, $user_id]);

    // Generate worker permits and gate passes if moving to active
    if ($new_status === 'active') {
        try {
            cp_generate_worker_permits($pdo, $id, $user_id);
        } catch (\Throwable $e) {
            error_log("Gate pass generation failed for permit #{$id}: " . $e->getMessage());
            // Non-fatal: approval still succeeds, gate passes can be retried
        }
    }

    $statusLabel = $new_status === 'active' ? 'Active' : 'Approved';
    _notify_permit_progress($pdo, $id, $new_status, $statusLabel);

    return ['status' => 'success', 'message' => 'Permit approved and signed.'];
}

function handle_reject_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id     = (int)($data['id'] ?? 0);
    $reason = trim($data['reason'] ?? '');
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }
    if (!$reason) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Rejection reason is required'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number, status FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $validation = validate_permit_transition($pdo, $permit['status'], 'rejected');
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    // Workflow Engine bridge: reject any open instance before mirroring legacy status.
    require_once dirname(__DIR__) . '/workflow_bridge.php';
    $wf = wf_bridge_reject($pdo, 'construction_permit', $id, $user_id, $role, $reason);
    if (!empty($wf['error'])) {
        http_response_code(403);
        return ['status' => 'error', 'message' => $wf['error']];
    }

    $username = get_username($pdo, $user_id);
    $pdo->prepare("UPDATE construction_permits SET status = 'rejected', rejection_reason = ? WHERE id = ?")
        ->execute([$reason, $id]);

    add_system_comment($pdo, $id, "Rejected by {$username}. Reason: {$reason}", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_REJECT', "Rejected permit {$permit['permit_number']}");

    _notify_permit_progress($pdo, $id, 'rejected', 'Rejected', $reason);

    return ['status' => 'success', 'message' => 'Permit rejected.'];
}

function handle_request_permit_revision(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id      = (int)($data['id'] ?? 0);
    $comment = trim($data['comment'] ?? '');
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }
    if (!$comment) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please specify what revisions are needed'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number, status FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $validation = validate_permit_transition($pdo, $permit['status'], 'revision_requested');
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    $username = get_username($pdo, $user_id);
    $pdo->prepare("UPDATE construction_permits SET status = 'revision_requested' WHERE id = ?")->execute([$id]);

    // Add as regular comment (visible as message)
    $pdo->prepare(
        "INSERT INTO construction_comments
         (permit_id, author_type, author_id, author_name, comment, is_system)
         VALUES (?, 'admin', ?, ?, ?, 0)"
    )->execute([$id, $user_id, $username, $comment]);

    add_system_comment($pdo, $id, "Revision requested by {$username}.", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_REVISION', "Requested revision for permit {$permit['permit_number']}");

    _notify_permit_progress($pdo, $id, 'revision_requested', 'Revision Requested', $comment);

    return ['status' => 'success', 'message' => 'Revision requested.'];
}

// ── Documents ────────────────────────────────────────────────────────────────

function handle_upload_construction_doc(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $permit_id     = (int)($data['permit_id'] ?? ($_POST['permit_id'] ?? 0));
    $document_type = trim($data['document_type'] ?? ($_POST['document_type'] ?? 'additional'));
    $document_type = preg_replace('/[^a-zA-Z0-9_-]/', '', $document_type);
    if ($document_type === '') {
        $document_type = 'additional';
    }
    $label         = trim($data['label'] ?? ($_POST['label'] ?? ''));

    if (!$permit_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number FROM construction_permits WHERE id = ?");
    $stmt->execute([$permit_id]);
    if (!$stmt->fetch()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    // Max 20 files per permit
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM construction_documents WHERE permit_id = ?");
    $cnt->execute([$permit_id]);
    if ((int)$cnt->fetchColumn() >= 20) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maximum 20 files per permit reached.'];
    }

    if (empty($_FILES['file'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No file uploaded'];
    }

    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'File upload error: ' . $file['error']];
    }
    if ($file['size'] > 10 * 1024 * 1024) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'File too large. Maximum 10MB.'];
    }

    // MIME validation via finfo (server-side)
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    $allowed_mimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
    if (!in_array($mime, $allowed_mimes, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid file type. Allowed: JPG, PNG, GIF, WEBP, PDF.'];
    }

    $upload_dir = cp_uploads_root() . '/construction/' . $permit_id;
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'];
    if (!in_array($ext, $allowed_extensions, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid file extension. Allowed: JPG, JPEG, PNG, GIF, WEBP, PDF.'];
    }
    $filename = $document_type . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest     = $upload_dir . '/' . $filename;
    $relative = 'uploads/construction/' . $permit_id . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save file'];
    }

    $ins = $pdo->prepare(
        "INSERT INTO construction_documents
         (permit_id, document_type, label, file_path, original_filename,
          file_size, mime_type, uploaded_by_type, uploaded_by_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'admin', ?)"
    );
    $ins->execute([
        $permit_id, $document_type, $label ?: $file['name'],
        $relative, $file['name'], $file['size'], $mime, $user_id,
    ]);
    $doc_id = (int)$pdo->lastInsertId();

    log_action($pdo, $user_id, 'PERMIT_DOC_UPLOAD', "Uploaded document to permit #{$permit_id}: {$file['name']}");
    return ['status' => 'success', 'message' => 'Document uploaded.', 'id' => $doc_id, 'file_path' => $relative];
}

function handle_delete_construction_doc(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $doc_id = (int)($data['id'] ?? 0);
    if (!$doc_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Document ID is required'];
    }

    $stmt = $pdo->prepare(
        "SELECT cd.*, cp.permit_number FROM construction_documents cd
         JOIN construction_permits cp ON cd.permit_id = cp.id WHERE cd.id = ?"
    );
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$doc) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Document not found'];
    }

    $full_path = cp_resolve_file_path($doc['file_path']);
    if (file_exists($full_path)) {
        @unlink($full_path);
    }

    $pdo->prepare("DELETE FROM construction_documents WHERE id = ?")->execute([$doc_id]);

    log_action(
        $pdo,
        $user_id,
        'PERMIT_DOC_DELETE',
        "Deleted document from permit {$doc['permit_number']}: {$doc['original_filename']}"
    );
    return ['status' => 'success', 'message' => 'Document deleted.'];
}

// ── Comments ─────────────────────────────────────────────────────────────────

function handle_add_permit_comment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $permit_id = (int)($data['permit_id'] ?? 0);
    $comment   = trim($data['comment'] ?? '');
    if (!$permit_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }
    if (!$comment) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Comment cannot be empty'];
    }

    $stmt = $pdo->prepare("SELECT id FROM construction_permits WHERE id = ?");
    $stmt->execute([$permit_id]);
    if (!$stmt->fetch()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $username = get_username($pdo, $user_id);
    $ins = $pdo->prepare(
        "INSERT INTO construction_comments
         (permit_id, author_type, author_id, author_name, comment, is_system)
         VALUES (?, 'admin', ?, ?, ?, 0)"
    );
    $ins->execute([$permit_id, $user_id, $username, $comment]);

    return ['status' => 'success', 'message' => 'Comment added.', 'id' => (int)$pdo->lastInsertId()];
}

// ── Workers ──────────────────────────────────────────────────────────────────

function handle_save_construction_worker(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id          = !empty($data['id']) ? (int)$data['id'] : 0;
    $permit_id   = (int)($data['permit_id'] ?? 0);
    $worker_name = trim($data['worker_name'] ?? '');
    $id_number   = trim($data['id_number'] ?? '');
    $worker_role = trim($data['role'] ?? '');

    if (!$permit_id && !$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }
    if (!$worker_name) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Worker name is required'];
    }

    if ($id > 0) {
        $chk = $pdo->prepare("SELECT id FROM construction_workers WHERE id = ?");
        $chk->execute([$id]);
        if (!$chk->fetch()) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Worker not found'];
        }
        $pdo->prepare("UPDATE construction_workers SET worker_name = ?, id_number = ?, role = ? WHERE id = ?")
            ->execute([$worker_name, $id_number ?: null, $worker_role ?: null, $id]);
        return ['status' => 'success', 'message' => 'Worker updated.', 'id' => $id];
    }

    $stmt = $pdo->prepare("SELECT id FROM construction_permits WHERE id = ?");
    $stmt->execute([$permit_id]);
    if (!$stmt->fetch()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $ins = $pdo->prepare(
        "INSERT INTO construction_workers (permit_id, worker_name, id_number, role)
         VALUES (?, ?, ?, ?)"
    );
    $ins->execute([$permit_id, $worker_name, $id_number ?: null, $worker_role ?: null]);
    $new_id = (int)$pdo->lastInsertId();

    log_action($pdo, $user_id, 'PERMIT_WORKER_ADD', "Added worker '{$worker_name}' to permit #{$permit_id}");
    return ['status' => 'success', 'message' => 'Worker added.', 'id' => $new_id];
}

function handle_delete_construction_worker(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Worker ID is required'];
    }

    $stmt = $pdo->prepare(
        "SELECT cw.worker_name, cp.permit_number FROM construction_workers cw
         JOIN construction_permits cp ON cw.permit_id = cp.id WHERE cw.id = ?"
    );
    $stmt->execute([$id]);
    $worker = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$worker) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Worker not found'];
    }

    $pdo->prepare("DELETE FROM construction_workers WHERE id = ?")->execute([$id]);

    log_action(
        $pdo,
        $user_id,
        'PERMIT_WORKER_DELETE',
        "Removed worker '{$worker['worker_name']}' from permit {$worker['permit_number']}"
    );
    return ['status' => 'success', 'message' => 'Worker removed.'];
}

// ── Assignment ───────────────────────────────────────────────────────────────

function handle_assign_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $permit_id   = (int)($data['id'] ?? 0);
    $assigned_to = (int)($data['assigned_to'] ?? 0);
    if (!$permit_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number FROM construction_permits WHERE id = ?");
    $stmt->execute([$permit_id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $assigner = get_username($pdo, $user_id);

    if ($assigned_to > 0) {
        $u = $pdo->prepare("SELECT id, username FROM users WHERE id = ?");
        $u->execute([$assigned_to]);
        $assignee = $u->fetch(PDO::FETCH_ASSOC);
        if (!$assignee) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Assignee not found'];
        }

        $pdo->prepare(
            "UPDATE construction_permits SET assigned_to = ? WHERE id = ?"
        )->execute([$assigned_to, $permit_id]);
        add_system_comment(
            $pdo,
            $permit_id,
            "Assigned to {$assignee['username']} by {$assigner}.",
            $user_id,
            $assigner
        );
        log_action(
            $pdo,
            $user_id,
            'PERMIT_ASSIGN',
            "Assigned permit {$permit['permit_number']} to {$assignee['username']}"
        );
        return ['status' => 'success', 'message' => "Assigned to {$assignee['username']}."];
    }

    // Unassign
    $pdo->prepare("UPDATE construction_permits SET assigned_to = NULL WHERE id = ?")->execute([$permit_id]);
    add_system_comment($pdo, $permit_id, "Unassigned by {$assigner}.", $user_id, $assigner);
    log_action($pdo, $user_id, 'PERMIT_UNASSIGN', "Unassigned permit {$permit['permit_number']}");
    return ['status' => 'success', 'message' => 'Permit unassigned.'];
}

// ── Workflow Management ──────────────────────────────────────────────────────

function handle_get_permit_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt  = $pdo->query("SELECT * FROM permit_workflow_steps ORDER BY sort_order ASC");
    $steps = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($steps as &$s) {
        $s['allowed_next_steps'] = json_decode($s['allowed_next_steps'] ?? '[]', true);
    }
    unset($s);
    return ['status' => 'success', 'data' => $steps];
}

function handle_save_permit_workflow_step(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id       = !empty($data['id']) ? (int)$data['id'] : 0;
    $step_key = trim($data['step_key'] ?? '');
    $label    = trim($data['label'] ?? '');
    $actor    = trim((string)($data['actor'] ?? 'staff'));
    $step_type = trim((string)($data['step_type'] ?? 'manual'));
    $allowed_next_steps = $data['allowed_next_steps'] ?? [];

    $color = $data['color'] ?? '#6c757d';
    if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)) {
        $color = '#6c757d';
    }
    $icon = $data['icon'] ?? 'bi-circle';
    if (!preg_match('/^bi-[a-z0-9-]+$/', $icon)) {
        $icon = 'bi-circle';
    }

    $allowed_actors = ['homeowner', 'staff', 'officer', 'system', 'cashier', 'any', 'admin', 'engineering', 'treasury'];
    $allowed_step_types = ['manual', 'approval', 'terminal', 'auto', 'payment', 'status', 'review', 'checkpoint'];

    if (!$label) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Step label is required'];
    }

    if (!in_array($actor, $allowed_actors, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid actor value'];
    }

    if (!in_array($step_type, $allowed_step_types, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid step type value'];
    }

    if (!is_array($allowed_next_steps)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'allowed_next_steps must be an array'];
    }

    if ($id > 0) {
        $existing = $pdo->prepare("SELECT id, is_system, step_key FROM permit_workflow_steps WHERE id = ?");
        $existing->execute([$id]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Step not found'];
        }

        $upd = $pdo->prepare(
            "UPDATE permit_workflow_steps SET
             label = ?, description = ?, actor = ?, step_type = ?,
             sort_order = ?, color = ?, icon = ?,
             is_branch = ?, requires_signature = ?, triggers_pdf = ?,
             notify_homeowner = ?, notify_admin = ?,
             allowed_next_steps = ?, is_enabled = ?
             WHERE id = ?"
        );
        $upd->execute([
            $label,
            trim($data['description'] ?? ''),
            $actor,
            $step_type,
            (int)($data['sort_order'] ?? 0),
            $color,
            $icon,
            (int)($data['is_branch'] ?? 0),
            (int)($data['requires_signature'] ?? 0),
            (int)($data['triggers_pdf'] ?? 0),
            (int)($data['notify_homeowner'] ?? 1),
            (int)($data['notify_admin'] ?? 0),
            json_encode($allowed_next_steps),
            (int)($data['is_enabled'] ?? 1),
            $id,
        ]);
        log_action($pdo, $user_id, 'WORKFLOW_UPDATE', "Updated workflow step: {$label}");
        return ['status' => 'success', 'message' => 'Workflow step updated.'];
    }

    // Create new custom step
    if (!$step_key) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Step key is required'];
    }
    if (!preg_match('/^[a-z0-9_]+$/', $step_key)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Step key must be lowercase alphanumeric with underscores only'];
    }

    $dup = $pdo->prepare("SELECT id FROM permit_workflow_steps WHERE step_key = ?");
    $dup->execute([$step_key]);
    if ($dup->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Step key already exists'];
    }

    $ins = $pdo->prepare(
        "INSERT INTO permit_workflow_steps
         (step_key, label, description, actor, step_type, sort_order, color, icon,
          is_start, is_terminal, is_branch, requires_signature, triggers_pdf,
          notify_homeowner, notify_admin, allowed_next_steps, is_system, is_enabled)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, 0, 1)"
    );
    $ins->execute([
        $step_key, $label,
        trim($data['description'] ?? ''),
        $actor,
        $step_type,
        (int)($data['sort_order'] ?? 0),
        $color,
        $icon,
        (int)($data['is_terminal'] ?? 0),
        (int)($data['is_branch'] ?? 0),
        (int)($data['requires_signature'] ?? 0),
        (int)($data['triggers_pdf'] ?? 0),
        (int)($data['notify_homeowner'] ?? 1),
        (int)($data['notify_admin'] ?? 0),
        json_encode($allowed_next_steps),
    ]);

    $new_id = (int)$pdo->lastInsertId();
    log_action($pdo, $user_id, 'WORKFLOW_CREATE', "Created workflow step: {$label} ({$step_key})");
    return ['status' => 'success', 'message' => 'Workflow step created.', 'id' => $new_id];
}

function handle_delete_permit_workflow_step(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Step ID is required'];
    }

    $stmt = $pdo->prepare("SELECT id, step_key, label, is_system FROM permit_workflow_steps WHERE id = ?");
    $stmt->execute([$id]);
    $step = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$step) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Step not found'];
    }
    if ($step['is_system']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot delete a system-protected step. You can disable it instead.'];
    }

    $used = $pdo->prepare("SELECT COUNT(*) FROM construction_permits WHERE status = ?");
    $used->execute([$step['step_key']]);
    if ((int)$used->fetchColumn() > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot delete step — it is currently used by active permits.'];
    }

    // Remove step_key from other steps' allowed_next_steps
    $all_steps = $pdo->prepare("SELECT id, allowed_next_steps FROM permit_workflow_steps WHERE id != ?");
    $all_steps->execute([$id]);
    foreach ($all_steps->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $allowed = json_decode($s['allowed_next_steps'] ?? '[]', true);
        if (is_array($allowed) && in_array($step['step_key'], $allowed, true)) {
            $allowed = array_values(array_diff($allowed, [$step['step_key']]));
            $pdo->prepare("UPDATE permit_workflow_steps SET allowed_next_steps = ? WHERE id = ?")
                ->execute([json_encode($allowed), $s['id']]);
        }
    }

    $pdo->prepare("DELETE FROM permit_workflow_steps WHERE id = ?")->execute([$id]);

    log_action($pdo, $user_id, 'WORKFLOW_DELETE', "Deleted workflow step: {$step['label']} ({$step['step_key']})");
    return ['status' => 'success', 'message' => 'Workflow step deleted.'];
}

function handle_reorder_permit_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $order = $data['order'] ?? [];
    if (!is_array($order) || empty($order)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Order array is required'];
    }

    $stmt = $pdo->prepare("UPDATE permit_workflow_steps SET sort_order = ? WHERE id = ?");
    foreach ($order as $idx => $step_id) {
        $stmt->execute([($idx + 1) * 10, (int)$step_id]);
    }

    log_action($pdo, $user_id, 'WORKFLOW_REORDER', "Reordered workflow steps");
    return ['status' => 'success', 'message' => 'Workflow reordered.'];
}

function handle_reset_permit_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $pdo->exec("DELETE FROM permit_workflow_steps WHERE is_system = 0");

    $defaults = [
        // [step_key, label, description, actor, step_type, sort_order, color, icon,
        //  is_start, is_terminal, is_branch, requires_signature, triggers_pdf,
        //  notify_homeowner, notify_admin, allowed_next_steps, is_system]
        [
            'draft', 'Draft', 'Application saved but not yet submitted.',
            'homeowner', 'status', 10, '#6c757d', 'bi-pencil-square',
            1, 0, 0, 0, 0, 0, 0, '["pre_clearance"]', 1,
        ],
        [
            'pre_clearance', 'Pre-Clearance',
            'System automatically checks property standing.',
            'system', 'checkpoint', 20, '#0dcaf0', 'bi-shield-check',
            0, 0, 0, 0, 0, 0, 1, '["awaiting_docs","rejected"]', 1,
        ],
        [
            'awaiting_docs', 'Document & Consent Verification',
            'Admin verifies all required documents are uploaded and complete.',
            'admin', 'review', 30, '#fd7e14', 'bi-folder-check',
            0, 0, 0, 0, 0, 1, 0,
            '["technical_review","awaiting_payment","rejected","revision_requested"]', 1,
        ],
        [
            'technical_review', 'Technical Review',
            'HOA engineer reviews setbacks, aesthetics, and structural safety.',
            'engineering', 'review', 40, '#6f42c1', 'bi-rulers',
            0, 0, 0, 0, 0, 0, 1,
            '["awaiting_payment","rejected","revision_requested"]', 1,
        ],
        [
            'revision_requested', 'Revision Requested',
            'Homeowner must address review feedback and resubmit.',
            'homeowner', 'status', 50, '#ffc107', 'bi-exclamation-triangle',
            0, 0, 1, 0, 0, 1, 0, '["awaiting_docs"]', 1,
        ],
        [
            'awaiting_payment', 'Financial Clearance',
            'Processing fee and construction bond must be paid before final approval.',
            'treasury', 'checkpoint', 60, '#0d6efd', 'bi-credit-card',
            0, 0, 0, 0, 1, 1, 1, '["final_approval"]', 1,
        ],
        [
            'final_approval', 'Final Board Approval',
            'HOA President or authorized admin gives final approval and signs.',
            'admin', 'approval', 70, '#198754', 'bi-patch-check',
            0, 0, 0, 1, 1, 1, 1, '["active","rejected"]', 1,
        ],
        [
            'active', 'Active (Under Construction)',
            'Construction is underway. Gate passes and worker permits are active.',
            'system', 'status', 80, '#20c997', 'bi-hammer',
            0, 0, 0, 0, 0, 0, 0, '["completed"]', 1,
        ],
        [
            'completed', 'Completed',
            'Construction finished. Awaiting final inspection for bond release.',
            'engineering', 'status', 90, '#198754', 'bi-check-circle',
            0, 0, 0, 0, 1, 1, 1, '["bond_released"]', 1,
        ],
        [
            'bond_released', 'Bond Released',
            'Construction bond refunded or settled. Permit closed.',
            'treasury', 'status', 100, '#0d6efd', 'bi-wallet2',
            0, 1, 0, 0, 1, 1, 0, null, 1,
        ],
        [
            'rejected', 'Rejected',
            'Application rejected at any review stage.',
            'admin', 'status', 110, '#dc3545', 'bi-x-octagon',
            0, 1, 0, 0, 0, 1, 1, null, 1,
        ],
        [
            'cancelled', 'Cancelled',
            'Application cancelled by homeowner or admin.',
            'system', 'status', 120, '#6c757d', 'bi-dash-circle',
            0, 1, 0, 0, 0, 1, 0, null, 1,
        ],
    ];

    $upsert = $pdo->prepare(
        "INSERT INTO permit_workflow_steps
         (step_key, label, description, actor, step_type, sort_order, color, icon,
          is_start, is_terminal, is_branch, requires_signature, triggers_pdf,
          notify_homeowner, notify_admin, allowed_next_steps, is_system, is_enabled)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE
         label = VALUES(label),
         description = VALUES(description),
         actor = VALUES(actor),
         step_type = VALUES(step_type),
         sort_order = VALUES(sort_order),
         color = VALUES(color),
         icon = VALUES(icon),
         is_start = VALUES(is_start),
         is_terminal = VALUES(is_terminal),
         is_branch = VALUES(is_branch),
         requires_signature = VALUES(requires_signature),
         triggers_pdf = VALUES(triggers_pdf),
         notify_homeowner = VALUES(notify_homeowner),
         notify_admin = VALUES(notify_admin),
         allowed_next_steps = VALUES(allowed_next_steps),
         is_system = VALUES(is_system),
         is_enabled = 1"
    );

    foreach ($defaults as $d) {
        $upsert->execute($d);
    }

    log_action($pdo, $user_id, 'WORKFLOW_RESET', "Reset workflow to factory defaults");
    return ['status' => 'success', 'message' => 'Workflow reset to defaults.'];
}

function handle_validate_permit_workflow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $steps    = $pdo->query("SELECT * FROM permit_workflow_steps ORDER BY sort_order ASC")->fetchAll(PDO::FETCH_ASSOC);
    $errors   = [];
    $warnings = [];

    $enabled      = array_filter($steps, fn($s) => (bool)$s['is_enabled']);
    $enabled_keys = array_column($enabled, 'step_key');

    // 1. Exactly one start step
    $starts = array_filter($enabled, fn($s) => (bool)$s['is_start']);
    if (count($starts) === 0) {
        $errors[] = 'No start step defined';
    }
    if (count($starts) > 1) {
        $errors[] = 'Multiple start steps defined — only one allowed';
    }

    // 2. At least one terminal step
    $terminals = array_filter($enabled, fn($s) => (bool)$s['is_terminal']);
    if (count($terminals) === 0) {
        $errors[] = 'No terminal (end) step defined';
    }

    // 3. Payment step required
    $payment = array_filter($enabled, fn($s) => ($s['step_type'] ?? '') === 'payment');
    if (count($payment) === 0) {
        $errors[] = 'No payment step defined — bonds require a payment step';
    }

    // 4. No orphan steps
    $reachable = [];
    foreach ($enabled as $s) {
        $nexts = json_decode($s['allowed_next_steps'] ?? '[]', true);
        if (is_array($nexts)) {
            foreach ($nexts as $n) {
                $reachable[$n] = true;
            }
        }
    }
    foreach ($enabled as $s) {
        if (!$s['is_start'] && !isset($reachable[$s['step_key']])) {
            $errors[] = "Step \"{$s['label']}\" ({$s['step_key']}) is not reachable from any other step";
        }
    }

    // 5. No dead ends
    foreach ($enabled as $s) {
        if ($s['is_terminal']) {
            continue;
        }
        $nexts = json_decode($s['allowed_next_steps'] ?? '[]', true);
        if (!is_array($nexts) || empty($nexts)) {
            $errors[] = "Step \"{$s['label']}\" ({$s['step_key']}) has no allowed next steps (dead end)";
        }
    }

    // 6. References to non-existent/disabled steps
    foreach ($enabled as $s) {
        $nexts = json_decode($s['allowed_next_steps'] ?? '[]', true);
        if (is_array($nexts)) {
            foreach ($nexts as $n) {
                if (!in_array($n, $enabled_keys, true)) {
                    $warnings[] = "Step \"{$s['label']}\" references \"{$n}\" which is disabled or missing";
                }
            }
        }
    }

    // 7. Cycle detection via DFS
    if (count($starts) === 1) {
        $start_key = array_values($starts)[0]['step_key'];
        $visited   = [];
        $stack     = [$start_key];
        $has_cycle = false;
        $step_map  = [];
        foreach ($enabled as $s) {
            $step_map[$s['step_key']] = $s;
        }
        while (!empty($stack) && !$has_cycle) {
            $current = array_pop($stack);
            if (isset($visited[$current])) {
                $has_cycle = true;
                break;
            }
            $visited[$current] = true;
            if (isset($step_map[$current])) {
                $nexts = json_decode($step_map[$current]['allowed_next_steps'] ?? '[]', true);
                if (is_array($nexts)) {
                    foreach ($nexts as $n) {
                        if (!isset($visited[$n]) && in_array($n, $enabled_keys, true)) {
                            $stack[] = $n;
                        }
                    }
                }
            }
        }
        if ($has_cycle) {
            $warnings[] = 'Workflow contains a cycle (loop). This may be intentional (e.g., revision → review loop).';
        }
    }

    return [
        'status' => 'success',
        'data'   => [
            'valid'       => empty($errors),
            'errors'      => $errors,
            'warnings'    => $warnings,
            'step_count'  => count($enabled),
            'total_steps' => count($steps),
        ],
    ];
}

// ── Bond Payment Helpers ─────────────────────────────────────────────────────

/**
 * Check if a property has an active (unreturned) construction bond payment.
 *
 * @return array{
 *     has_active_bond: bool,
 *     payment: ?array{id: int, payment_type: string, amount: string, or_number: string, payment_date: string},
 *     bond_level: ?string
 * }
 */
function cp_get_bond_payment_status(PDO $pdo, int $property_id): array
{
    // Find construction bond payments that have NOT been fully refunded/forfeited
    $stmt = $pdo->prepare(
        "SELECT p.id, p.payment_type, p.amount, p.or_number, p.payment_date
         FROM payments p
         LEFT JOIN refunds r ON r.payment_id = p.id
         WHERE p.property_id = ?
           AND p.payment_type LIKE 'construction_bond%'
           AND r.id IS NULL
         ORDER BY p.payment_date DESC
         LIMIT 1"
    );
    $stmt->execute([$property_id]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        return ['has_active_bond' => false, 'payment' => null, 'bond_level' => null];
    }

    // Determine bond level from payment_type (construction_bond_interior → interior)
    $bond_level = str_replace('construction_bond_', '', $payment['payment_type']);

    return [
        'has_active_bond' => true,
        'payment'         => $payment,
        'bond_level'      => $bond_level,
    ];
}

/**
 * Find a matching bond payment for a permit (same property, matching or higher bond type).
 *
 * @return array{found: bool, payment: ?array, upgrade_needed: bool, message: string}
 */
function cp_find_matching_bond_payment(PDO $pdo, int $property_id, string $bond_type_code): array
{
    $status = cp_get_bond_payment_status($pdo, $property_id);

    if (!$status['has_active_bond']) {
        return [
            'found'          => false,
            'payment'        => null,
            'upgrade_needed' => false,
            'message'        => 'No construction bond payment found for this property.'
                . ' The homeowner must pay the bond at the HOA office first.',
        ];
    }

    $payment = $status['payment'];
    $paid_level = $status['bond_level'];

    // Bond hierarchy: interior < exterior
    $bond_rank = ['interior' => 1, 'exterior' => 2];
    $paid_rank = $bond_rank[$paid_level] ?? 0;
    // Normalize the required code so a non-lowercase bond_type_code (e.g. legacy rows)
    // cannot silently degrade to rank 0 and accept a cheaper bond.
    $required_rank = $bond_rank[strtolower($bond_type_code)] ?? 0;

    if ($paid_rank >= $required_rank) {
        return [
            'found'          => true,
            'payment'        => $payment,
            'upgrade_needed' => false,
            'message'        => "Bond payment found: OR #{$payment['or_number']} — ₱"
                . number_format((float)$payment['amount'], 2)
                . " ({$paid_level}) paid on {$payment['payment_date']}.",
        ];
    }

    // Paid interior but needs exterior — upgrade needed
    return [
        'found'          => true,
        'payment'        => $payment,
        'upgrade_needed' => true,
        'message'        => 'Property has an interior bond (₱'
            . number_format((float)$payment['amount'], 2)
            . ') but this permit requires an exterior bond.'
            . ' An upgrade payment is needed.',
    ];
}

// ── Pipeline Helpers ─────────────────────────────────────────────────────────

/**
 * Generate worker permits (pass codes + permit card numbers) and gate passes
 * for all workers on a permit when it moves to 'active'.
 */
function cp_generate_worker_permits(PDO $pdo, int $permit_id, int $user_id): void
{
    $permit = $pdo->prepare(
        "SELECT cp.id, cp.property_id, cp.estimated_start_date, cp.estimated_end_date
         FROM construction_permits cp WHERE cp.id = ?"
    );
    $permit->execute([$permit_id]);
    $p = $permit->fetch(PDO::FETCH_ASSOC);
    if (!$p) {
        return;
    }

    $valid_from  = $p['estimated_start_date'] ?: date('Y-m-d');
    $valid_until = $p['estimated_end_date'] ?: date('Y-m-d', strtotime('+6 months'));

    // Get next permit card sequence
    $seq_stmt = $pdo->query(
        "SELECT permit_card_number FROM construction_workers
         WHERE permit_card_number IS NOT NULL
         ORDER BY id DESC LIMIT 1"
    );
    $last_card = $seq_stmt->fetchColumn();
    $next_seq = 1;
    if ($last_card && preg_match('/WP-\d{4}-(\d+)$/', $last_card, $m)) {
        $next_seq = (int)$m[1] + 1;
    }

    $workers = $pdo->prepare("SELECT id, worker_name FROM construction_workers WHERE permit_id = ?");
    $workers->execute([$permit_id]);
    $worker_list = $workers->fetchAll(PDO::FETCH_ASSOC);

    $upd_worker = $pdo->prepare(
        "UPDATE construction_workers SET
         pass_code = ?, permit_card_number = ?,
         valid_from = ?, valid_until = ?, status = 'active'
         WHERE id = ?"
    );

    $ins_gate = $pdo->prepare(
        "INSERT INTO gate_passes
         (pass_code, pass_type, property_id, requested_by, visitor_name,
          valid_from, valid_until, max_entries, status, notes)
         VALUES (?, 'contractor', ?, ?, ?, ?, ?, 0, 'active', ?)"
    );

    foreach ($worker_list as $w) {
        $pass_code = bin2hex(random_bytes(32));
        $card_number = sprintf("WP-%s-%04d", date('Y'), $next_seq++);

        $upd_worker->execute([$pass_code, $card_number, $valid_from, $valid_until, $w['id']]);

        // Create gate pass for this worker
        $ins_gate->execute([
            $pass_code,
            $p['property_id'],
            $user_id,
            $w['worker_name'],
            $valid_from,
            $valid_until,
            "Construction worker for permit #{$permit_id}",
        ]);
    }

    // Mark permit as gate passes generated
    $pdo->prepare("UPDATE construction_permits SET gate_passes_generated = 1 WHERE id = ?")
        ->execute([$permit_id]);

    $count = count($worker_list);
    add_system_comment(
        $pdo,
        $permit_id,
        "Generated {$count} worker permit(s) and gate passes.",
        null,
        'System'
    );
}

/**
 * Generate a unique worker permit card number.
 */
function cp_generate_card_number(PDO $pdo): string
{
    $year = date('Y');
    $stmt = $pdo->prepare(
        "SELECT permit_card_number FROM construction_workers
         WHERE permit_card_number LIKE ? ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute(["WP-{$year}-%"]);
    $last = $stmt->fetchColumn();
    $next = 1;
    if ($last && preg_match('/WP-\d{4}-(\d+)$/', $last, $m)) {
        $next = (int)$m[1] + 1;
    }
    return sprintf("WP-%s-%04d", $year, $next);
}

// ── Pipeline Handlers ────────────────────────────────────────────────────────

/**
 * Submit a draft permit — triggers pre-clearance (delinquency check).
 *
 * @param array{id: int} $data
 * @return array{status: string, message: string}
 */
function handle_submit_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare(
        "SELECT cp.id, cp.permit_number, cp.status, cp.property_id, cp.permit_type
         FROM construction_permits cp WHERE cp.id = ?"
    );
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $validation = validate_permit_transition($pdo, $permit['status'], 'pre_clearance');
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    $username = get_username($pdo, $user_id);

    // Move to pre_clearance
    $pdo->prepare("UPDATE construction_permits SET status = 'pre_clearance' WHERE id = ?")
        ->execute([$id]);
    add_system_comment(
        $pdo,
        $id,
        "Permit submitted by {$username}. Running pre-clearance checks...",
        $user_id,
        $username
    );

    // Workflow Engine bridge: start a workflow_instance on submission.
    // No-op when engine off, no mapping, or instance already exists.
    require_once dirname(__DIR__) . '/workflow_bridge.php';
    wf_bridge_start($pdo, 'construction_permit', $id, $user_id);

    // Auto delinquency check
    $standing = calculate_standing_as_of($pdo, date('Y-m-d'));
    $prop_standing = null;
    foreach ($standing as $s) {
        if ((int)$s['property_id'] === (int)$permit['property_id']) {
            $prop_standing = $s;
            break;
        }
    }

    $is_clear = true;
    $reason = '';
    if ($prop_standing && $prop_standing['standing'] === 'delinquent') {
        $is_clear = false;
        $reason = "Property is delinquent ({$prop_standing['unpaid_months']} unpaid months, ₱" .
                  number_format((float)$prop_standing['total_arrears'], 2) . " outstanding).";
    }

    // Record delinquency check
    $pdo->prepare(
        "UPDATE construction_permits SET delinquency_checked_at = NOW(), delinquency_clear = ? WHERE id = ?"
    )->execute([$is_clear ? 1 : 0, $id]);

    // Record stage clearance
    $pdo->prepare(
        "INSERT INTO permit_stage_clearances (permit_id, stage_key, cleared_by, notes)
         VALUES (?, 'pre_clearance', ?, ?)"
    )->execute([$id, $user_id, $is_clear ? 'Property in good standing' : $reason]);

    if (!$is_clear) {
        // Auto-reject
        $pdo->prepare(
            "UPDATE construction_permits SET status = 'rejected', rejection_reason = ? WHERE id = ?"
        )->execute([$reason, $id]);
        add_system_comment($pdo, $id, "Pre-clearance FAILED: {$reason}", null, 'System');
        log_action(
            $pdo,
            $user_id,
            'PERMIT_PRECLEARANCE_FAIL',
            "Permit {$permit['permit_number']} failed pre-clearance"
        );

        return ['status' => 'success', 'message' => "Pre-clearance failed: {$reason}", 'cleared' => false];
    }

    // Passed — move to awaiting_docs
    $pdo->prepare("UPDATE construction_permits SET status = 'awaiting_docs' WHERE id = ?")
        ->execute([$id]);
    add_system_comment(
        $pdo,
        $id,
        'Pre-clearance PASSED. Property is in good standing.'
            . ' Awaiting document verification.',
        null,
        'System'
    );
    log_action($pdo, $user_id, 'PERMIT_SUBMIT', "Submitted permit {$permit['permit_number']} — pre-clearance passed");

    return ['status' => 'success', 'message' => 'Permit submitted. Pre-clearance passed.', 'cleared' => true];
}

/**
 * Verify required documents are uploaded for the permit type.
 * Moves to technical_review (or awaiting_payment for minor renovations).
 *
 * @param array{id: int} $data
 * @return array{status: string, message: string, missing?: list<string>}
 */
function handle_verify_permit_docs(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare(
        "SELECT id, permit_number, status, permit_type, neighbor_consent_required, neighbor_consent_received
         FROM construction_permits WHERE id = ?"
    );
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $current_status = cp_normalize_status((string)$permit['status']);
    if ($current_status !== 'awaiting_docs') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit is not in document verification stage'];
    }

    // Check required documents
    $req_stmt = $pdo->prepare(
        "SELECT document_type, label FROM permit_document_requirements
         WHERE is_active = 1 AND is_required = 1
         AND upload_source = 'homeowner'
         AND FIND_IN_SET(?, required_for) > 0
         ORDER BY sort_order"
    );
    $req_stmt->execute([$permit['permit_type']]);
    $required = $req_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get uploaded document types
    $doc_stmt = $pdo->prepare(
        "SELECT DISTINCT document_type FROM construction_documents WHERE permit_id = ?"
    );
    $doc_stmt->execute([$id]);
    $uploaded_types = $doc_stmt->fetchAll(PDO::FETCH_COLUMN);

    $missing = [];
    foreach ($required as $r) {
        if (!in_array($r['document_type'], $uploaded_types, true)) {
            $missing[] = $r['label'];
        }
    }

    // Check neighbor consent if required
    if ($permit['neighbor_consent_required'] && !$permit['neighbor_consent_received']) {
        $missing[] = 'Neighbor Consent Form';
    }

    if (!empty($missing)) {
        return [
            'status' => 'error',
            'message' => 'Missing required documents: ' . implode(', ', $missing),
            'missing' => $missing,
        ];
    }

    // Determine next step
    $username = get_username($pdo, $user_id);
    $next_status = ($permit['permit_type'] === 'minor_renovation') ? 'awaiting_payment' : 'technical_review';

    $validation = validate_permit_transition($pdo, $permit['status'], $next_status);
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    $pdo->prepare("UPDATE construction_permits SET status = ? WHERE id = ?")
        ->execute([$next_status, $id]);

    $pdo->prepare(
        "INSERT INTO permit_stage_clearances (permit_id, stage_key, cleared_by, notes)
         VALUES (?, 'awaiting_docs', ?, ?)"
    )->execute([$id, $user_id, "All required documents verified by {$username}"]);

    $step_label = ($next_status === 'awaiting_payment') ? 'Financial Clearance' : 'Technical Review';
    add_system_comment($pdo, $id, "Documents verified by {$username}. Moving to {$step_label}.", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_DOCS_VERIFIED', "Verified documents for permit {$permit['permit_number']}");

    return ['status' => 'success', 'message' => "Documents verified. Moving to {$step_label}."];
}

/**
 * Confirm payment for a permit — auto-validates against payments table.
 * Checks that the property has an active (unreturned) construction bond payment
 * matching or exceeding the required bond type.
 *
 * @param array{id: int, payment_reference?: string} $data
 * @return array{status: string, message: string, bond_payment?: array}
 */
function handle_confirm_permit_payment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id        = (int)($data['id'] ?? 0);
    $reference = trim($data['payment_reference'] ?? '');
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare(
        "SELECT id, permit_number, status, property_id, bond_type_code
         FROM construction_permits WHERE id = ?"
    );
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $current_status = cp_normalize_status((string)$permit['status']);
    if ($current_status !== 'awaiting_payment') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit is not in awaiting payment stage'];
    }

    // Auto-check: verify actual bond payment exists in payments table
    $bond_check = cp_find_matching_bond_payment(
        $pdo,
        (int)$permit['property_id'],
        $permit['bond_type_code'] ?? ''
    );

    if (!$bond_check['found']) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => $bond_check['message'],
        ];
    }

    if ($bond_check['upgrade_needed']) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => $bond_check['message'],
        ];
    }

    $validation = validate_permit_transition($pdo, 'awaiting_payment', 'final_approval');
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    $username = get_username($pdo, $user_id);
    $payment = $bond_check['payment'];

    $pdo->prepare("UPDATE construction_permits SET status = 'final_approval' WHERE id = ?")
        ->execute([$id]);

    $note = "Payment verified by {$username} — OR #{$payment['or_number']}, ₱"
          . number_format((float)$payment['amount'], 2)
          . " ({$bond_check['payment']['payment_type']}), paid {$payment['payment_date']}";
    if ($reference) {
        $note .= " (Ref: {$reference})";
    }

    $pdo->prepare(
        "INSERT INTO permit_stage_clearances (permit_id, stage_key, cleared_by, notes)
         VALUES (?, 'awaiting_payment', ?, ?)"
    )->execute([$id, $user_id, $note]);

    add_system_comment($pdo, $id, $note . ". Ready for final approval.", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_PAYMENT_CONFIRMED', "Payment confirmed for permit {$permit['permit_number']}");

    _notify_permit_progress($pdo, $id, 'final_approval', 'Payment Confirmed');

    return [
        'status'       => 'success',
        'message'      => 'Bond payment verified and confirmed. Ready for final approval.',
        'bond_payment' => $payment,
    ];
}

/**
 * Mark construction as completed — request final inspection.
 *
 * @param array{id: int} $data
 * @return array{status: string, message: string}
 */
function handle_complete_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number, status FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $validation = validate_permit_transition($pdo, $permit['status'], 'completed');
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    $username = get_username($pdo, $user_id);
    $pdo->prepare(
        "UPDATE construction_permits SET
         status = 'completed', completion_inspected = 1,
         completion_inspected_at = NOW(), inspected_by = ?
         WHERE id = ?"
    )->execute([$user_id, $id]);

    // Expire all worker permits
    $pdo->prepare(
        "UPDATE construction_workers SET status = 'expired' WHERE permit_id = ?"
    )->execute([$id]);

    // Expire related gate passes
    $pdo->prepare(
        "UPDATE gate_passes SET status = 'expired', updated_at = NOW()
         WHERE pass_code IN (SELECT pass_code FROM construction_workers WHERE permit_id = ?)
         AND status = 'active'"
    )->execute([$id]);

    $pdo->prepare(
        "INSERT INTO permit_stage_clearances (permit_id, stage_key, cleared_by, notes)
         VALUES (?, 'completed', ?, 'Final inspection passed')"
    )->execute([$id, $user_id]);

    add_system_comment(
        $pdo,
        $id,
        "Construction completed. Final inspection passed by {$username}."
            . ' Worker permits expired.',
        $user_id,
        $username
    );
    log_action($pdo, $user_id, 'PERMIT_COMPLETE', "Completed permit {$permit['permit_number']}");

    _notify_permit_progress($pdo, $id, 'completed', 'Completed');

    return ['status' => 'success', 'message' => 'Construction completed. Worker permits expired.'];
}

/**
 * Release construction bond — final step.
 *
 * @param array{id: int, deduction_amount?: string, deduction_reason?: string} $data
 * @return array{status: string, message: string}
 */
function handle_release_permit_bond(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id               = (int)($data['id'] ?? 0);
    $deduction_amount = $data['deduction_amount'] ?? '0.00';
    $deduction_reason = trim($data['deduction_reason'] ?? '');
    if (!is_numeric($deduction_amount) || (float)$deduction_amount < 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Deduction amount must be a non-negative number'];
    }
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number, status, bond_amount, property_id FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $validation = validate_permit_transition($pdo, $permit['status'], 'bond_released');
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    // Calculate refund using bcmath
    $deduction = bccomp($deduction_amount, '0', 2) > 0 ? $deduction_amount : '0.00';
    $bond = (string)$permit['bond_amount'];
    if (bccomp($deduction, $bond, 2) > 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Deduction cannot exceed bond amount'];
    }
    $refund = bcsub($bond, $deduction, 2);

    $username = get_username($pdo, $user_id);
    $pdo->prepare("UPDATE construction_permits SET status = 'bond_released' WHERE id = ?")
        ->execute([$id]);

    $note = "Bond released by {$username}. Refund: ₱" . number_format((float)$refund, 2);
    if (bccomp($deduction, '0', 2) > 0) {
        $note .= " (Deduction: ₱" . number_format((float)$deduction, 2) . " — {$deduction_reason})";
    }

    // Record the release against the underlying bond payment so it stops counting as an
    // "active bond" (cp_get_bond_payment_status keys off the absence of a refunds row).
    // Without this a released bond would still satisfy the payment gate for a later permit.
    $bond_status = cp_get_bond_payment_status($pdo, (int)$permit['property_id']);
    if ($bond_status['has_active_bond'] && !empty($bond_status['payment']['id'])) {
        $pdo->prepare(
            "INSERT INTO refunds (payment_id, property_id, refund_amount, type, notes, refund_date, processed_by_user_id)
             VALUES (?, ?, ?, 'refund', ?, ?, ?)"
        )->execute([
            (int)$bond_status['payment']['id'],
            (int)$permit['property_id'],
            $refund,
            $note,
            date('Y-m-d'),
            $user_id,
        ]);
    }

    $pdo->prepare(
        "INSERT INTO permit_stage_clearances (permit_id, stage_key, cleared_by, notes)
         VALUES (?, 'bond_released', ?, ?)"
    )->execute([$id, $user_id, $note]);

    add_system_comment($pdo, $id, $note, $user_id, $username);
    log_action(
        $pdo,
        $user_id,
        'PERMIT_BOND_RELEASE',
        "Released bond for permit {$permit['permit_number']}: refund ₱{$refund}"
    );

    _notify_permit_progress($pdo, $id, 'bond_released', 'Bond Released');

    return ['status' => 'success', 'message' => $note, 'refund_amount' => $refund];
}

/**
 * Guard scans a worker permit QR code.
 *
 * @param array{pass_code: string, violation_flag?: bool} $data
 * @return array{status: string, message?: string, data?: array}
 */
function handle_scan_worker_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // Defensive gate: this handler performs writes (scan log) and can auto-revoke a
    // worker + expire their gate pass, so require the edit permission (not view-only).
    if (!$granted && $role !== 'superadmin') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to scan worker permits.'];
    }

    $pass_code      = trim($data['pass_code'] ?? '');
    $violation_flag = !empty($data['violation_flag']);
    if (!$pass_code || !preg_match('/^[0-9a-f]{64}$/', $pass_code)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid pass code'];
    }

    $stmt = $pdo->prepare(
        "SELECT cw.*, cp.permit_number, cp.property_id, cp.status AS permit_status,
                cp.working_hours_start, cp.working_hours_end, cp.working_days,
                p.block, p.lot
         FROM construction_workers cw
         JOIN construction_permits cp ON cw.permit_id = cp.id
         LEFT JOIN properties p ON cp.property_id = p.id
         WHERE cw.pass_code = ?"
    );
    $stmt->execute([$pass_code]);
    $worker = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$worker) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Worker permit not found'];
    }

    // Check worker status
    if ($worker['status'] !== 'active') {
        return ['status' => 'error', 'message' => "Worker permit is {$worker['status']}"];
    }

    // Check validity dates
    $today = date('Y-m-d');
    if ($worker['valid_from'] && $today < $worker['valid_from']) {
        return ['status' => 'error', 'message' => 'Worker permit not yet valid'];
    }
    if ($worker['valid_until'] && $today > $worker['valid_until']) {
        return ['status' => 'error', 'message' => 'Worker permit has expired'];
    }

    // Check permit is active
    if ($worker['permit_status'] !== 'active') {
        return [
            'status' => 'error',
            'message' => "Construction permit is not active (status: {$worker['permit_status']})",
        ];
    }

    // Check working hours
    $now_time = date('H:i:s');
    $is_within_hours = true;
    if ($worker['working_hours_start'] && $worker['working_hours_end']) {
        $is_within_hours = ($now_time >= $worker['working_hours_start'] && $now_time <= $worker['working_hours_end']);
    }

    // Check working day
    $day_abbr = date('D'); // Mon, Tue, etc.
    $allowed_days = array_map('trim', explode(',', $worker['working_days'] ?? 'Mon,Tue,Wed,Thu,Fri,Sat'));
    $is_working_day = in_array($day_abbr, $allowed_days, true);

    // Log the scan
    $pdo->prepare(
        "INSERT INTO worker_permit_scans
         (worker_id, scanned_by, violation_flag, is_within_hours, notes)
         VALUES (?, ?, ?, ?, ?)"
    )->execute([
        $worker['id'],
        $user_id,
        $violation_flag ? 1 : 0,
        ($is_within_hours && $is_working_day) ? 1 : 0,
        (!$is_within_hours ? 'Outside working hours. ' : '') .
        (!$is_working_day ? 'Not a working day. ' : '') .
        ($violation_flag ? 'Violation flagged by guard.' : ''),
    ]);

    // Check violation count for auto-revoke
    if ($violation_flag) {
        $threshold = (int)(get_setting($pdo, 'construction_auto_revoke_on_violation_count') ?: 3);
        $viol_cnt = $pdo->prepare(
            "SELECT COUNT(*) FROM worker_permit_scans WHERE worker_id = ? AND violation_flag = 1"
        );
        $viol_cnt->execute([$worker['id']]);
        $count = (int)$viol_cnt->fetchColumn();

        if ($count >= $threshold) {
            $pdo->prepare("UPDATE construction_workers SET status = 'revoked' WHERE id = ?")
                ->execute([$worker['id']]);
            // Also expire gate pass
            $pdo->prepare(
                "UPDATE gate_passes SET status = 'expired', updated_at = NOW()
                 WHERE pass_code = ? AND status = 'active'"
            )->execute([$pass_code]);

            add_system_comment(
                $pdo,
                $worker['permit_id'],
                "Worker \"{$worker['worker_name']}\" permit REVOKED after {$count} violations.",
                $user_id,
                get_username($pdo, $user_id)
            );
        }
    }

    return [
        'status' => 'success',
        'message' => 'Scan recorded',
        'data' => [
            'worker_name'    => $worker['worker_name'],
            'role'           => $worker['role'],
            'permit_number'  => $worker['permit_number'],
            'property'       => "Blk {$worker['block']} Lot {$worker['lot']}",
            'card_number'    => $worker['permit_card_number'],
            'is_within_hours' => $is_within_hours && $is_working_day,
            'violation_flag' => $violation_flag,
            'worker_status'  => $worker['status'],
        ],
    ];
}

// ── Damage Tickets ───────────────────────────────────────────────────────────

/**
 * Save (create/update) a damage ticket.
 *
 * @param array{permit_id: int, description: string, estimated_cost?: string, id?: int} $data
 * @return array{status: string, message: string, id?: int}
 */
function handle_save_damage_ticket(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id             = !empty($data['id']) ? (int)$data['id'] : 0;
    $permit_id      = (int)($data['permit_id'] ?? 0);
    $description    = trim($data['description'] ?? '');
    $estimated_cost = $data['estimated_cost'] ?? '0.00';
    if (!is_numeric($estimated_cost) || (float)$estimated_cost < 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Estimated cost must be a non-negative number'];
    }
    $ticket_status  = trim($data['ticket_status'] ?? 'open');

    $valid_statuses = ['open', 'assessed', 'deducted', 'resolved', 'disputed'];
    if (!in_array($ticket_status, $valid_statuses, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid ticket status'];
    }

    if (!$description) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Damage description is required'];
    }

    if ($id > 0) {
        $chk = $pdo->prepare("SELECT id FROM permit_damage_tickets WHERE id = ?");
        $chk->execute([$id]);
        if (!$chk->fetch()) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Damage ticket not found'];
        }
        $pdo->prepare(
            "UPDATE permit_damage_tickets SET
             description = ?, estimated_cost = ?, status = ?
             WHERE id = ?"
        )->execute([$description, $estimated_cost, $ticket_status, $id]);
        log_action(
            $pdo,
            $user_id,
            'PERMIT_DAMAGE_UPDATE',
            "Updated damage ticket #{$id}: cost={$estimated_cost}, status={$ticket_status}"
        );
        return ['status' => 'success', 'message' => 'Damage ticket updated.', 'id' => $id];
    }

    if (!$permit_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $chk = $pdo->prepare("SELECT id, permit_number FROM construction_permits WHERE id = ?");
    $chk->execute([$permit_id]);
    $permit = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $pdo->prepare(
        "INSERT INTO permit_damage_tickets (permit_id, description, estimated_cost, reported_by, status)
         VALUES (?, ?, ?, ?, ?)"
    )->execute([$permit_id, $description, $estimated_cost, $user_id, $ticket_status]);
    $new_id = (int)$pdo->lastInsertId();

    $username = get_username($pdo, $user_id);
    add_system_comment($pdo, $permit_id, "Damage ticket created by {$username}: {$description}", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_DAMAGE_TICKET', "Created damage ticket for permit {$permit['permit_number']}");

    return ['status' => 'success', 'message' => 'Damage ticket created.', 'id' => $new_id];
}

/**
 * Delete a damage ticket.
 *
 * @param array{id: int} $data
 * @return array{status: string, message: string}
 */
function handle_delete_damage_ticket(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Ticket ID is required'];
    }

    $stmt = $pdo->prepare(
        "SELECT pdt.id, pdt.permit_id, cp.permit_number
         FROM permit_damage_tickets pdt
         JOIN construction_permits cp ON pdt.permit_id = cp.id
         WHERE pdt.id = ?"
    );
    $stmt->execute([$id]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ticket) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Ticket not found'];
    }

    $pdo->prepare("DELETE FROM permit_damage_tickets WHERE id = ?")->execute([$id]);

    log_action($pdo, $user_id, 'PERMIT_DAMAGE_DELETE', "Deleted damage ticket from permit {$ticket['permit_number']}");
    return ['status' => 'success', 'message' => 'Damage ticket deleted.'];
}

/**
 * Get document requirements for a specific permit type.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_document_requirements(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $permit_type = trim($_GET['permit_type'] ?? 'minor_renovation');
    $valid_types = ['minor_renovation', 'major_renovation', 'new_construction'];
    if (!in_array($permit_type, $valid_types, true)) {
        $permit_type = 'minor_renovation';
    }

    $stmt = $pdo->prepare(
        "SELECT * FROM permit_document_requirements
         WHERE is_active = 1 AND FIND_IN_SET(?, required_for) > 0
         ORDER BY sort_order ASC"
    );
    $stmt->execute([$permit_type]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Update neighbor consent received flag.
 *
 * @param array{id: int, received: bool} $data
 * @return array{status: string, message: string}
 */
function handle_update_neighbor_consent(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id       = (int)($data['id'] ?? 0);
    $received = !empty($data['received']);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID is required'];
    }

    $stmt = $pdo->prepare("SELECT id, permit_number FROM construction_permits WHERE id = ?");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $pdo->prepare(
        "UPDATE construction_permits SET neighbor_consent_received = ? WHERE id = ?"
    )->execute([$received ? 1 : 0, $id]);

    $username = get_username($pdo, $user_id);
    $action = $received ? 'confirmed' : 'revoked';
    add_system_comment($pdo, $id, "Neighbor consent {$action} by {$username}.", $user_id, $username);

    return ['status' => 'success', 'message' => "Neighbor consent {$action}."];
}

/**
 * Stream a Workers Permit PDF for authorized construction personnel.
 * Allowed when permit status is active, completed, or bond_released.
 *
 * @return array{status: string, message: string}|never
 */
function handle_generate_workers_permit_pdf(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $permitId = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if (!$permitId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Permit ID required'];
    }

    $stmt = $pdo->prepare(
        "SELECT cp.*,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                p.block, p.lot,
                CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                ps.name AS bond_type_name, ps.unit_amount AS bond_total,
                cp.signature_data, cp.signer_title, cp.approved_by, cp.approved_at
         FROM construction_permits cp
         LEFT JOIN properties p ON cp.property_id = p.id
         LEFT JOIN owners o ON o.id = p.owner_id
         LEFT JOIN products_services ps
             ON CONCAT('BOND_', UPPER(cp.bond_type_code)) COLLATE utf8mb4_unicode_ci
                 = ps.code COLLATE utf8mb4_unicode_ci
         WHERE cp.id = ?"
    );
    $stmt->execute([$permitId]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $normalized = function_exists('cp_normalize_status')
        ? cp_normalize_status((string)$permit['status'])
        : (string)$permit['status'];
    $allowedStatuses = ['active', 'completed', 'bond_released'];
    if (!in_array($normalized, $allowedStatuses, true)) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Workers permit can only be generated for active, completed, or bond-released permits.',
        ];
    }

    $wStmt = $pdo->prepare(
        "SELECT worker_name, role, id_number, pass_code, permit_card_number, status
         FROM construction_workers
         WHERE permit_id = ? AND status = 'active'
         ORDER BY id"
    );
    $wStmt->execute([$permitId]);
    $workers = $wStmt->fetchAll(PDO::FETCH_ASSOC);

    $approverName = 'HOA Officer';
    if (!empty($permit['approved_by'])) {
        $aStmt = $pdo->prepare(
            "SELECT CONCAT(first_name, ' ', last_name) AS name FROM users WHERE id = ?"
        );
        $aStmt->execute([(int)$permit['approved_by']]);
        $approverName = (string)($aStmt->fetchColumn() ?: 'HOA Officer');
    }

    $settings = function_exists('get_all_settings') ? get_all_settings($pdo) : [];

    if (!function_exists('ensure_tcpdf') || !ensure_tcpdf()) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'PDF library not available.'];
    }

    $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle("Workers Permit - {$permit['permit_number']}");
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->AddPage();

    $logo_path = '';
    if (!empty($settings['logo'])) {
        $logo_path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo'];
        if (!file_exists($logo_path) && defined('TENANT_UPLOADS_DIR')) {
            $stripped = preg_replace('#^uploads[/\\\\]#', '', (string)$settings['logo']);
            $alt = rtrim(TENANT_UPLOADS_DIR, '/\\') . DIRECTORY_SEPARATOR . $stripped;
            if (file_exists($alt)) {
                $logo_path = $alt;
            }
        }
    }
    $startY = 15;
    if ($logo_path !== '' && file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, 15, 15, 20, 0);
            $startY = 15;
        } catch (\Exception $e) {
            // ignore logo failures
        }
    }

    $pdf->SetXY(40, $startY);
    $pdf->SetFont('helvetica', 'B', 14);
    $pdf->Cell(0, 7, strtoupper((string)($settings['company_name'] ?? 'HOA')), 0, 1);
    $pdf->SetX(40);
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(0, 5, (string)($settings['hoa_address'] ?? ''), 0, 1);
    $pdf->Ln(5);

    $pdf->SetFont('helvetica', 'B', 16);
    $pdf->SetTextColor(13, 110, 253);
    $pdf->Cell(0, 10, 'CONSTRUCTION WORKERS PERMIT', 0, 1, 'C');
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 5, 'Authorized Entry Pass for Construction Personnel', 0, 1, 'C');
    $pdf->Ln(3);

    $pdf->SetDrawColor(13, 110, 253);
    $pdf->SetLineWidth(0.8);
    $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
    $pdf->Ln(5);

    $bondAmt = $permit['bond_total'] ?: $permit['bond_amount'] ?: 0;
    $infoData = [
        ['Permit Number', (string)$permit['permit_number']],
        ['Property', "Block {$permit['block']} Lot {$permit['lot']}"],
        ['Property Owner', $permit['owner_name'] ?: 'N/A'],
        [
            'Bond Type',
            ($permit['bond_type_name'] ?: $permit['bond_type_code'])
                . ' - PHP ' . number_format((float)$bondAmt, 2),
        ],
        [
            'Contractor',
            ($permit['contractor_name'] ?: 'N/A')
                . ($permit['contractor_contact'] ? ' (' . $permit['contractor_contact'] . ')' : ''),
        ],
        [
            'Project',
            mb_substr((string)$permit['project_description'], 0, 80)
                . (mb_strlen((string)$permit['project_description']) > 80 ? '...' : ''),
        ],
        [
            'Validity',
            ($permit['estimated_start_date']
                ? date('M j, Y', strtotime((string)$permit['estimated_start_date']))
                : 'TBD')
            . ' - '
            . ($permit['estimated_end_date']
                ? date('M j, Y', strtotime((string)$permit['estimated_end_date']))
                : 'TBD'),
        ],
        ['Status', ucwords(str_replace('_', ' ', $normalized))],
    ];

    foreach ($infoData as $row) {
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell(45, 6, $row[0], 0, 0);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell(0, 6, (string)$row[1], 0, 1);
    }
    $pdf->Ln(5);

    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->Cell(0, 8, 'Authorized Workers', 0, 1);
    $pdf->SetDrawColor(200, 200, 200);
    $pdf->SetLineWidth(0.3);

    $pdf->SetFillColor(240, 240, 240);
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell(10, 7, '#', 1, 0, 'C', 1);
    $pdf->Cell(55, 7, 'Worker Name', 1, 0, 'L', 1);
    $pdf->Cell(40, 7, 'Role', 1, 0, 'L', 1);
    $pdf->Cell(35, 7, 'ID Number', 1, 0, 'L', 1);
    $pdf->Cell(30, 7, 'Card #', 1, 0, 'L', 1);
    $pdf->Ln();

    $pdf->SetFont('helvetica', '', 9);
    if (count($workers) > 0) {
        foreach ($workers as $i => $w) {
            $pdf->Cell(10, 7, (string)($i + 1), 1, 0, 'C');
            $pdf->Cell(55, 7, (string)$w['worker_name'], 1, 0);
            $pdf->Cell(40, 7, (string)($w['role'] ?: '-'), 1, 0);
            $pdf->Cell(35, 7, (string)($w['id_number'] ?: '-'), 1, 0);
            $pdf->Cell(30, 7, (string)($w['permit_card_number'] ?: '-'), 1, 0);
            $pdf->Ln();
        }
    } else {
        $pdf->Cell(170, 7, 'No active workers registered. Add workers before printing.', 1, 1, 'C');
    }
    $pdf->Ln(8);

    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 6, 'Approved By:', 0, 1);
    $pdf->Ln(2);

    if (!empty($permit['signature_data'])) {
        $sigData = (string)$permit['signature_data'];
        if (preg_match('/^data:image\/(png|jpeg);base64,(.+)$/', $sigData, $sigMatch)) {
            $sigBin = base64_decode($sigMatch[2]);
            $sigTmpPath = sys_get_temp_dir() . '/sig_' . $permitId . '.png';
            file_put_contents($sigTmpPath, $sigBin);
            try {
                $pdf->Image($sigTmpPath, $pdf->GetX(), $pdf->GetY(), 50, 0);
                $pdf->SetY($pdf->getImageRBY() + 2);
            } catch (\Exception $e) {
                $pdf->Ln(15);
            }
            @unlink($sigTmpPath);
        } else {
            $pdf->Ln(15);
        }
    } else {
        $pdf->Ln(15);
        $pdf->Line($pdf->GetX(), $pdf->GetY(), $pdf->GetX() + 60, $pdf->GetY());
        $pdf->Ln(2);
    }

    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell(0, 5, $approverName, 0, 1);
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(0, 4, (string)($permit['signer_title'] ?: 'HOA Officer'), 0, 1);
    if (!empty($permit['approved_at'])) {
        $pdf->Cell(0, 4, 'Date: ' . date('F j, Y', strtotime((string)$permit['approved_at'])), 0, 1);
    }
    $pdf->Ln(5);

    // Prefer first worker pass_code for guard scan; fall back to permit id
    $verifyToken = (string)$permitId;
    foreach ($workers as $w) {
        $code = trim((string)($w['pass_code'] ?? ''));
        if ($code !== '' && preg_match('/^[0-9a-f]{64}$/i', $code)) {
            $verifyToken = strtolower($code);
            break;
        }
    }
    $verifyUrl = rtrim(tenant_public_origin(), '/') . '/guardportal/?verify=' . rawurlencode($verifyToken);

    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->Cell(0, 5, 'Scan to Verify at Guard Gate:', 0, 1);
    $pdf->Ln(1);
    $qrY = $pdf->GetY();
    $pdf->write2DBarcode($verifyUrl, 'QRCODE,M', 15, $qrY, 28, 28, ['position' => ''], 'N');
    $pdf->SetXY(48, $qrY + 5);
    $pdf->SetFont('helvetica', '', 7);
    $pdf->SetTextColor(100, 100, 100);
    $pdf->MultiCell(
        100,
        3.5,
        "Guard: scan this QR code or search by permit number\n{$permit['permit_number']} to verify authorized workers.",
        0,
        'L'
    );
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetY($qrY + 30);

    $pdf->SetDrawColor(13, 110, 253);
    $pdf->SetLineWidth(0.8);
    $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
    $pdf->Ln(3);
    $pdf->SetFont('helvetica', 'I', 7);
    $pdf->SetTextColor(100, 100, 100);
    $pdf->MultiCell(
        0,
        4,
        'This permit authorizes the listed workers to enter the community for the approved construction project only. '
        . 'Workers must present this document at the guard gate. Valid only for the dates and property specified above. '
        . 'Generated on ' . date('F j, Y g:i A') . '.',
        0,
        'C'
    );

    try {
        log_action($pdo, $user_id, 'PERMIT_WORKERS_PDF', "Generated workers permit PDF for {$permit['permit_number']}");
    } catch (\Throwable $e) {
        // non-fatal
    }

    $filename = 'Workers_Permit_' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$permit['permit_number']) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    $pdf->Output($filename, 'I');
    exit;
}
