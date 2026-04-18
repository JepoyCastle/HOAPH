<?php
declare(strict_types=1);

/**
 * Construction Permits Module
 *
 * Handles: Permits CRUD, workflow transitions, approval/rejection/revision,
 * document upload, comments, workers, assignment, workflow management & validation.
 */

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

function validate_permit_transition(PDO $pdo, string $current_status, string $new_status): array
{
    $stmt = $pdo->prepare(
        "SELECT step_key, allowed_next_steps, is_terminal, is_enabled
         FROM permit_workflow_steps WHERE step_key = ? AND is_enabled = 1"
    );
    $stmt->execute([$current_status]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
        return ['valid' => false, 'error' => 'Current status not found in workflow'];
    }
    if ($current['is_terminal']) {
        return ['valid' => false, 'error' => 'Cannot transition from a terminal status'];
    }

    $allowed = json_decode($current['allowed_next_steps'] ?? '[]', true);
    if (!empty($allowed) && !in_array($new_status, $allowed, true)) {
        return ['valid' => false, 'error' => "Cannot move from '{$current_status}' to '{$new_status}'"];
    }

    $stmt2 = $pdo->prepare("SELECT step_key, is_enabled FROM permit_workflow_steps WHERE step_key = ?");
    $stmt2->execute([$new_status]);
    $target = $stmt2->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        return ['valid' => false, 'error' => 'Target status does not exist'];
    }
    if (!$target['is_enabled']) {
        return ['valid' => false, 'error' => 'Target step is currently disabled'];
    }

    return ['valid' => true];
}

function add_system_comment(PDO $pdo, int $permit_id, string $message, ?int $user_id = null, string $user_name = 'System'): void
{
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

function handle_get_construction_permits(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $status      = $_GET['status'] ?? '';
    $bond_type   = $_GET['bond_type'] ?? '';
    $search      = trim($_GET['search'] ?? '');
    $property_id = $_GET['property_id'] ?? '';

    $sql = "SELECT cp.*, p.block, p.lot,
                   CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                   u_assigned.username AS assigned_to_name,
                   u_approved.username AS approved_by_name,
                   bt.display_name AS bond_type_name, bt.total_amount AS bond_type_amount
            FROM construction_permits cp
            LEFT JOIN properties p ON cp.property_id = p.id
            LEFT JOIN users u_assigned ON cp.assigned_to = u_assigned.id
            LEFT JOIN users u_approved ON cp.approved_by = u_approved.id
            LEFT JOIN bond_types bt
                ON cp.bond_type_code COLLATE utf8mb4_unicode_ci = bt.code COLLATE utf8mb4_unicode_ci
            WHERE 1=1";
    $params = [];

    if ($status) {
        $sql .= " AND cp.status = ?";
        $params[] = $status;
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
    $permits = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $counts_stmt = $pdo->query("SELECT status, COUNT(*) AS cnt FROM construction_permits GROUP BY status");
    $counts = [];
    while ($row = $counts_stmt->fetch(PDO::FETCH_ASSOC)) {
        $counts[$row['status']] = (int)$row['cnt'];
    }

    return ['status' => 'success', 'data' => $permits, 'counts' => $counts];
}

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
                bt.display_name AS bond_type_name, bt.total_amount AS bond_type_amount,
                bt.non_refundable_amount
         FROM construction_permits cp
         LEFT JOIN properties p ON cp.property_id = p.id
         LEFT JOIN users u_assigned ON cp.assigned_to = u_assigned.id
         LEFT JOIN users u_approved ON cp.approved_by = u_approved.id
         LEFT JOIN users u_inspected ON cp.inspected_by = u_inspected.id
         LEFT JOIN users u_created ON cp.created_by = u_created.id
         LEFT JOIN bond_types bt
             ON cp.bond_type_code COLLATE utf8mb4_unicode_ci = bt.code COLLATE utf8mb4_unicode_ci
         WHERE cp.id = ?"
    );
    $stmt->execute([$id]);
    $permit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$permit) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Permit not found'];
    }

    $doc_stmt = $pdo->prepare("SELECT * FROM construction_documents WHERE permit_id = ? ORDER BY created_at ASC");
    $doc_stmt->execute([$id]);
    $permit['documents'] = $doc_stmt->fetchAll(PDO::FETCH_ASSOC);

    $com_stmt = $pdo->prepare("SELECT * FROM construction_comments WHERE permit_id = ? ORDER BY created_at ASC");
    $com_stmt->execute([$id]);
    $permit['comments'] = $com_stmt->fetchAll(PDO::FETCH_ASSOC);

    $wrk_stmt = $pdo->prepare("SELECT * FROM construction_workers WHERE permit_id = ? ORDER BY created_at ASC");
    $wrk_stmt->execute([$id]);
    $permit['workers'] = $wrk_stmt->fetchAll(PDO::FETCH_ASSOC);

    $wf_stmt = $pdo->query("SELECT * FROM permit_workflow_steps WHERE is_enabled = 1 ORDER BY sort_order ASC");
    $permit['workflow_steps'] = $wf_stmt->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $permit];
}

function handle_save_construction_permit(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id                  = !empty($data['id']) ? (int)$data['id'] : 0;
    $property_id         = (int)($data['property_id'] ?? 0);
    $bond_type_code      = trim($data['bond_type_code'] ?? '');
    $project_description = trim($data['project_description'] ?? '');
    $contractor_name     = trim($data['contractor_name'] ?? '');
    $contractor_contact  = trim($data['contractor_contact'] ?? '');
    $estimated_start     = $data['estimated_start_date'] ?? null;
    $estimated_end       = $data['estimated_end_date'] ?? null;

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

    $bt = $pdo->prepare("SELECT code, total_amount FROM bond_types WHERE code = ? AND active = 1");
    $bt->execute([$bond_type_code]);
    $bond_type = $bt->fetch(PDO::FETCH_ASSOC);
    if (!$bond_type) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid bond type'];
    }

    if ($id > 0) {
        $stmt = $pdo->prepare(
            "UPDATE construction_permits SET
             property_id = ?, bond_type_code = ?, project_description = ?,
             contractor_name = ?, contractor_contact = ?,
             estimated_start_date = ?, estimated_end_date = ?, bond_amount = ?
             WHERE id = ?"
        );
        $stmt->execute([
            $property_id, $bond_type_code, $project_description,
            $contractor_name ?: null, $contractor_contact ?: null,
            $estimated_start ?: null, $estimated_end ?: null,
            $bond_type['total_amount'], $id,
        ]);
        log_action($pdo, $user_id, 'PERMIT_UPDATE', "Updated construction permit #{$id}");
        return ['status' => 'success', 'message' => 'Permit updated.', 'id' => $id];
    }

    // Rate limit: max 3 per property per month
    $month_start = date('Y-m-01');
    $rate_stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM construction_permits WHERE property_id = ? AND created_at >= ?"
    );
    $rate_stmt->execute([$property_id, $month_start]);
    if ((int)$rate_stmt->fetchColumn() >= 3) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Maximum 3 applications per property per month.'];
    }

    $permit_number = generate_permit_number($pdo);
    $stmt = $pdo->prepare(
        "INSERT INTO construction_permits
         (permit_number, property_id, bond_type_code, project_description,
          contractor_name, contractor_contact, estimated_start_date, estimated_end_date,
          bond_amount, status, created_by, submitted_via)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'submitted', ?, 'admin')"
    );
    $stmt->execute([
        $permit_number, $property_id, $bond_type_code, $project_description,
        $contractor_name ?: null, $contractor_contact ?: null,
        $estimated_start ?: null, $estimated_end ?: null,
        $bond_type['total_amount'], $user_id,
    ]);
    $new_id = (int)$pdo->lastInsertId();

    add_system_comment($pdo, $new_id, "Permit application submitted (via admin).", $user_id, get_username($pdo, $user_id));
    log_action($pdo, $user_id, 'PERMIT_CREATE', "Created construction permit {$permit_number}");

    return ['status' => 'success', 'message' => 'Permit created.', 'id' => $new_id, 'permit_number' => $permit_number];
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

    // Delete associated files from disk
    $docs = $pdo->prepare("SELECT file_path FROM construction_documents WHERE permit_id = ?");
    $docs->execute([$id]);
    while ($doc = $docs->fetch(PDO::FETCH_ASSOC)) {
        $full_path = cp_resolve_file_path($doc['file_path']);
        if (file_exists($full_path)) {
            @unlink($full_path);
        }
    }
    $upload_dir = cp_uploads_root() . '/construction/' . $id;
    if (is_dir($upload_dir)) {
        @rmdir($upload_dir);
    }

    // CASCADE handles child tables
    $pdo->prepare("DELETE FROM construction_permits WHERE id = ?")->execute([$id]);

    log_action($pdo, $user_id, 'PERMIT_DELETE', "Deleted construction permit {$permit['permit_number']}");
    return ['status' => 'success', 'message' => 'Permit deleted.'];
}

// ── Status Engine ────────────────────────────────────────────────────────────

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

    $stmt = $pdo->prepare("SELECT id, permit_number, status FROM construction_permits WHERE id = ?");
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

    $step_stmt = $pdo->prepare("SELECT label FROM permit_workflow_steps WHERE step_key = ?");
    $step_stmt->execute([$new_status]);
    $step_label = $step_stmt->fetchColumn() ?: $new_status;

    $pdo->prepare("UPDATE construction_permits SET status = ? WHERE id = ?")->execute([$new_status, $id]);

    $username = get_username($pdo, $user_id);
    add_system_comment($pdo, $id, "Status changed to \"{$step_label}\" by {$username}.", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_STATUS', "Changed permit {$permit['permit_number']} status: {$permit['status']} → {$new_status}");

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

    $validation = validate_permit_transition($pdo, $permit['status'], 'approved');
    if (!$validation['valid']) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $validation['error']];
    }

    $username = get_username($pdo, $user_id);

    $upd = $pdo->prepare(
        "UPDATE construction_permits SET
         status = 'approved', approved_by = ?, approved_at = NOW(),
         signature_data = ?, signer_title = ?
         WHERE id = ?"
    );
    $upd->execute([$user_id, $signature_data, $signer_title, $id]);

    add_system_comment($pdo, $id, "Approved and digitally signed by {$username} ({$signer_title}).", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_APPROVE', "Approved permit {$permit['permit_number']}");

    // Auto-transition to awaiting_payment if valid
    $auto = validate_permit_transition($pdo, 'approved', 'awaiting_payment');
    if ($auto['valid']) {
        $pdo->prepare("UPDATE construction_permits SET status = 'awaiting_payment' WHERE id = ?")->execute([$id]);
        add_system_comment($pdo, $id, "Automatically moved to Awaiting Payment.", null, 'System');
    }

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

    $username = get_username($pdo, $user_id);
    $pdo->prepare("UPDATE construction_permits SET status = 'rejected', rejection_reason = ? WHERE id = ?")
        ->execute([$reason, $id]);

    add_system_comment($pdo, $id, "Rejected by {$username}. Reason: {$reason}", $user_id, $username);
    log_action($pdo, $user_id, 'PERMIT_REJECT', "Rejected permit {$permit['permit_number']}");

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

    return ['status' => 'success', 'message' => 'Revision requested.'];
}

// ── Documents ────────────────────────────────────────────────────────────────

function handle_upload_construction_doc(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $permit_id     = (int)($data['permit_id'] ?? ($_POST['permit_id'] ?? 0));
    $document_type = trim($data['document_type'] ?? ($_POST['document_type'] ?? 'additional'));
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

    $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
    $safe_ext = preg_replace('/[^a-zA-Z0-9]/', '', $ext);
    $filename = $document_type . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $safe_ext;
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

    log_action($pdo, $user_id, 'PERMIT_DOC_DELETE', "Deleted document from permit {$doc['permit_number']}: {$doc['original_filename']}");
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

    log_action($pdo, $user_id, 'PERMIT_WORKER_DELETE', "Removed worker '{$worker['worker_name']}' from permit {$worker['permit_number']}");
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

        $pdo->prepare("UPDATE construction_permits SET assigned_to = ? WHERE id = ?")->execute([$assigned_to, $permit_id]);
        add_system_comment($pdo, $permit_id, "Assigned to {$assignee['username']} by {$assigner}.", $user_id, $assigner);
        log_action($pdo, $user_id, 'PERMIT_ASSIGN', "Assigned permit {$permit['permit_number']} to {$assignee['username']}");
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

    $allowed_actors = ['homeowner', 'staff', 'officer', 'system', 'cashier', 'any'];
    $allowed_step_types = ['manual', 'approval', 'terminal', 'auto', 'payment'];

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
            $data['color'] ?? '#6c757d',
            $data['icon'] ?? 'bi-circle',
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
        $data['color'] ?? '#6c757d',
        $data['icon'] ?? 'bi-circle',
        (int)($data['is_terminal'] ?? 0),
        (int)($data['is_branch'] ?? 0),
        (int)($data['requires_signature'] ?? 0),
        (int)($data['triggers_pdf'] ?? 0),
        (int)($data['notify_homeowner'] ?? 1),
        (int)($data['notify_admin'] ?? 0),
        json_encode($allowed_next_steps),
    ]);

    log_action($pdo, $user_id, 'WORKFLOW_CREATE', "Created workflow step: {$label} ({$step_key})");
    return ['status' => 'success', 'message' => 'Workflow step created.', 'id' => (int)$pdo->lastInsertId()];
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
        ['submitted', 'Submitted', 'Application filed by homeowner', 'homeowner', 'manual', 10, '#0d6efd', 'bi-send', 1, 0, 0, 0, 0, 0, 1, '["under_review","cancelled"]', 1],
        ['approved', 'Approved', 'Digitally signed by HOA officer', 'officer', 'approval', 30, '#198754', 'bi-patch-check', 0, 0, 0, 1, 0, 1, 0, '["awaiting_payment","cancelled"]', 1],
        ['rejected', 'Rejected', 'Application denied', 'officer', 'terminal', 35, '#dc3545', 'bi-x-circle', 0, 1, 0, 0, 0, 1, 0, null, 1],
        ['awaiting_payment', 'Awaiting Payment', 'Bond payment required at HOA office', 'system', 'auto', 40, '#6f42c1', 'bi-credit-card', 0, 0, 0, 0, 0, 1, 0, '["paid","cancelled"]', 1],
        ['paid', 'Bond Paid', 'Payment confirmed, workers permit issued', 'cashier', 'payment', 50, '#20c997', 'bi-receipt', 0, 0, 0, 0, 1, 1, 0, '["in_construction"]', 1],
        ['bond_released', 'Bond Released', 'Refund or forfeiture processed', 'staff', 'terminal', 80, '#6c757d', 'bi-unlock', 0, 1, 0, 0, 0, 1, 0, null, 1],
        ['cancelled', 'Cancelled', 'Withdrawn by homeowner or admin', 'any', 'terminal', 90, '#adb5bd', 'bi-dash-circle', 0, 1, 0, 0, 0, 1, 0, null, 1],
        ['under_review', 'Under Review', 'Staff verifying documents', 'staff', 'manual', 20, '#ffc107', 'bi-search', 0, 0, 0, 0, 0, 1, 0, '["approved","revision_requested","rejected","cancelled"]', 0],
        ['revision_requested', 'Revision Requested', 'Additional documents needed from homeowner', 'homeowner', 'manual', 25, '#fd7e14', 'bi-exclamation-triangle', 0, 0, 1, 0, 0, 1, 0, '["under_review","cancelled"]', 0],
        ['in_construction', 'In Construction', 'Work actively underway', 'staff', 'manual', 60, '#0dcaf0', 'bi-hammer', 0, 0, 0, 0, 0, 1, 0, '["completed"]', 0],
        ['completed', 'Completed', 'Passed inspection, ready for bond release', 'staff', 'manual', 70, '#198754', 'bi-check-circle', 0, 0, 0, 0, 0, 1, 0, '["bond_released"]', 0],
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
