<?php
declare(strict_types=1);

/**
 * Concerns module.
 *
 * Homeowner concerns/tickets: CRUD, assignment, status updates, comments.
 */

/**
 * Generate a unique ticket number.
 */
function generate_ticket_number(PDO $pdo): string
{
    $prefix = 'TKT-' . date('Ym') . '-';
    $stmt = $pdo->prepare(
        "SELECT ticket_number FROM concerns WHERE ticket_number LIKE ? ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();

    if ($last) {
        $seq = (int)substr($last, strlen($prefix)) + 1;
    } else {
        $seq = 1;
    }
    return $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
}

/**
 * Get concerns with comment counts, filtered by optional params.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_concerns(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $status = $data['status'] ?? null;

    $sql = "SELECT c.*, p.block, p.lot,
                   CONCAT(o.last_name, ', ', o.first_name) AS owner_name,
                   u.first_name AS assigned_first, u.last_name AS assigned_last,
                   (SELECT COUNT(*) FROM concern_comments cc WHERE cc.concern_id = c.id) AS comment_count
            FROM concerns c
            LEFT JOIN properties p ON c.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id
            LEFT JOIN users u ON c.assigned_to = u.id";
    $params = [];

    if ($status) {
        $sql .= " WHERE c.status = ?";
        $params[] = $status;
    }
    $sql .= " ORDER BY c.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Get concern detail with comments.
 *
 * @return array{status: string, concern: array, comments: list<array>}
 */
function handle_get_concern_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);

    $stmt = $pdo->prepare(
        "SELECT c.*, p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name, o.email AS owner_email,
                u.first_name AS assigned_first, u.last_name AS assigned_last
         FROM concerns c
         LEFT JOIN properties p ON c.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         LEFT JOIN users u ON c.assigned_to = u.id
         WHERE c.id = ?"
    );
    $stmt->execute([$id]);
    $concern = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$concern) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Concern not found.'];
    }

    // concern_comments stores authorship in author_id/author_name (no user_id column).
    $cmtStmt = $pdo->prepare(
        "SELECT cc.*, u2.first_name, u2.last_name
         FROM concern_comments cc
         LEFT JOIN users u2 ON cc.author_id = u2.id
         WHERE cc.concern_id = ?
         ORDER BY cc.created_at ASC"
    );
    $cmtStmt->execute([$id]);

    return [
        'status'   => 'success',
        'concern'  => $concern,
        'comments' => $cmtStmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

/**
 * Get concern summary (status counts).
 *
 * @return array{status: string, data: array}
 */
function handle_get_concern_summary(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query("SELECT status, COUNT(*) AS cnt FROM concerns GROUP BY status");
    $summary = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $summary[$row['status']] = (int)$row['cnt'];
    }
    $summary['total'] = array_sum($summary);
    return ['status' => 'success', 'data' => $summary];
}

/**
 * Save (insert/update) a concern.
 *
 * @return array{status: string, message: string, concern_id?: int}
 */
function handle_save_concern(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = $data['id'] ?? null;
    $params = [
        ':property_id' => !empty($data['property_id']) ? (int)$data['property_id'] : null,
        ':title'       => $data['title'] ?? '',
        ':description' => $data['description'] ?? '',
        ':category'    => $data['category'] ?? 'general',
        ':priority'    => $data['priority'] ?? 'normal',
        ':status'      => $data['status'] ?? 'open',
    ];

    if ($id) {
        $params[':id'] = (int)$id;
        $pdo->prepare(
            "UPDATE concerns SET property_id=:property_id, title=:title, description=:description,
             category=:category, priority=:priority, status=:status WHERE id=:id"
        )->execute($params);
        log_action($pdo, $user_id, 'CONCERN_UPDATE', "Updated concern #{$id}");
        $concernId = (int)$id;
    } else {
        $params[':created_by'] = $user_id;
        // ticket_number generation is non-atomic; retry once on the UNIQUE-key
        // race (SQLSTATE 23000), matching the portal twin in new_features.php.
        $attempt = 0;
        do {
            $ticketNumber = generate_ticket_number($pdo);
            $params[':ticket_number'] = $ticketNumber;
            try {
                $pdo->prepare(
                    "INSERT INTO concerns (ticket_number, property_id, title, description, category, priority, status, created_by)
                     VALUES (:ticket_number, :property_id, :title, :description, :category, :priority, :status, :created_by)"
                )->execute($params);
                break;
            } catch (PDOException $e) {
                if ($e->getCode() === '23000' && $attempt === 0) {
                    $attempt++;
                    continue;
                }
                throw $e;
            }
        } while ($attempt <= 1);
        $concernId = (int)$pdo->lastInsertId();
        log_action($pdo, $user_id, 'CONCERN_CREATE', "Created concern {$ticketNumber}: {$data['title']}");
    }

    return ['status' => 'success', 'message' => 'Concern saved.', 'concern_id' => $concernId];
}

/**
 * Update concern status with auto-comment.
 *
 * @return array{status: string, message: string}
 */
function handle_update_concern_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id     = (int)($data['id'] ?? 0);
    $status = $data['status'] ?? '';

    $allowed = ['open', 'in_progress', 'resolved', 'closed', 'escalated'];
    if (!in_array($status, $allowed, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid status.'];
    }

    $pdo->prepare("UPDATE concerns SET status = ? WHERE id = ?")->execute([$status, $id]);

    // Auto-comment for status change
    $stmt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $userName = $user ? "{$user['first_name']} {$user['last_name']}" : 'System';

    // concern_comments has author_type/author_id/author_name/comment (no user_id/comment_type).
    $pdo->prepare(
        "INSERT INTO concern_comments (concern_id, author_type, author_id, author_name, comment)
         VALUES (?, 'admin', ?, ?, ?)"
    )->execute([$id, $user_id, $userName, "Status changed to '{$status}' by {$userName}."]);

    // Send notification email
    if (function_exists('notify_concern_update')) {
        notify_concern_update($pdo, $id, 'status_change', "Status updated to: {$status}");
    }

    log_action($pdo, $user_id, 'CONCERN_STATUS', "Concern #{$id} → {$status}");
    return ['status' => 'success', 'message' => "Concern status updated to {$status}."];
}

/**
 * Assign concern to a user with auto-comment.
 *
 * @return array{status: string, message: string}
 */
function handle_assign_concern(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id         = (int)($data['id'] ?? 0);
    $assignedTo = (int)($data['assigned_to'] ?? 0);

    $pdo->prepare("UPDATE concerns SET assigned_to = ? WHERE id = ?")->execute([$assignedTo ?: null, $id]);

    if ($assignedTo) {
        $assignee = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = ?");
        $assignee->execute([$assignedTo]);
        $a = $assignee->fetch(PDO::FETCH_ASSOC);
        $assigneeName = $a ? "{$a['first_name']} {$a['last_name']}" : 'Unknown';

        // concern_comments has author_type/author_id/author_name/comment (no user_id/comment_type).
        $pdo->prepare(
            "INSERT INTO concern_comments (concern_id, author_type, author_id, author_name, comment)
             VALUES (?, 'admin', ?, ?, ?)"
        )->execute([$id, $user_id, $assigneeName, "Assigned to {$assigneeName}."]);
    }

    log_action($pdo, $user_id, 'CONCERN_ASSIGN', "Concern #{$id} assigned to user #{$assignedTo}");
    return ['status' => 'success', 'message' => 'Concern assigned.'];
}

/**
 * Add a comment to a concern.
 *
 * @return array{status: string, message: string, comment_id?: int}
 */
function handle_add_concern_comment(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $concernId   = (int)($data['concern_id'] ?? 0);
    $comment     = trim($data['comment'] ?? '');
    $commentType = $data['comment_type'] ?? 'admin'; // admin, homeowner, system

    if (!$concernId || empty($comment)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Concern ID and comment are required.'];
    }

    // concern_comments has author_type (enum admin|homeowner)/author_id/author_name/comment.
    $authorType = ($commentType === 'homeowner') ? 'homeowner' : 'admin';
    $u = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = ?");
    $u->execute([$user_id]);
    $ur = $u->fetch(PDO::FETCH_ASSOC);
    $authorName = $ur ? "{$ur['first_name']} {$ur['last_name']}" : 'System';

    $pdo->prepare(
        "INSERT INTO concern_comments (concern_id, author_type, author_id, author_name, comment)
         VALUES (?, ?, ?, ?, ?)"
    )->execute([$concernId, $authorType, $user_id, $authorName, $comment]);
    $commentId = (int)$pdo->lastInsertId();

    // Notify via email
    if (function_exists('notify_concern_update')) {
        notify_concern_update($pdo, $concernId, 'new_comment', $comment);
    }

    log_action($pdo, $user_id, 'CONCERN_COMMENT', "Comment on concern #{$concernId}");
    return ['status' => 'success', 'message' => 'Comment added.', 'comment_id' => $commentId];
}

/**
 * Delete a concern.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_concern(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);

    // Delete comments first
    $pdo->prepare("DELETE FROM concern_comments WHERE concern_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM concerns WHERE id = ?")->execute([$id]);

    log_action($pdo, $user_id, 'CONCERN_DELETE', "Deleted concern #{$id}");
    return ['status' => 'success', 'message' => 'Concern deleted.'];
}
