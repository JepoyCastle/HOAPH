<?php
declare(strict_types=1);

/**
 * Announcements module.
 *
 * CRUD for HOA announcements with recall (soft-hide) support.
 */

/**
 * Get all non-recalled announcements.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_announcements(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : null;
    $sql = "SELECT a.*, u.first_name, u.last_name
            FROM announcements a
            JOIN users u ON a.user_id = u.id
            WHERE COALESCE(a.is_recalled, 0) = 0
            ORDER BY a.is_pinned DESC, a.created_at DESC";
    if ($limit) {
        $sql .= " LIMIT ?";
    }
    $stmt = $pdo->prepare($sql);
    if ($limit) {
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    }
    $stmt->execute();
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert/update) an announcement.
 *
 * @return array{status: string, message: string, announcement_id?: int}
 */
function handle_save_announcement(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!function_exists('hoa_sanitize_rich_html')) {
        require_once __DIR__ . '/helpers.php';
    }
    $id = $data['id'] ?? null;

    // mod_announcements_require_category — when ON, server rejects an empty
    // or missing category so admins must classify each announcement.
    $category = trim((string)($data['category'] ?? ''));
    if (get_setting($pdo, 'mod_announcements_require_category') === '1' && $category === '') {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Category is required by HOA policy. Pick a category before saving.',
        ];
    }

    $params = [
        ':title'      => trim(strip_tags((string)($data['title'] ?? ''))),
        ':content'    => hoa_sanitize_rich_html((string)($data['content'] ?? '')),
        ':priority'   => $data['priority'] ?? 'normal',
        ':category'   => $category !== '' ? $category : 'general',
        ':expires_at' => !empty($data['expires_at']) ? $data['expires_at'] : null,
    ];

    // mod_announcements_auto_expire_days — when no explicit expiry is given,
    // auto-set expires_at to N days from today so old notices roll off.
    if ($params[':expires_at'] === null) {
        $autoDays = (int)(get_setting($pdo, 'mod_announcements_auto_expire_days') ?: 0);
        if ($autoDays > 0) {
            $params[':expires_at'] = date('Y-m-d', strtotime("+{$autoDays} days"));
        }
    }

    $isInsert = empty($id);

    if (!$isInsert) {
        $sql = "UPDATE announcements SET title=:title, content=:content, priority=:priority,
                category=:category, expires_at=:expires_at WHERE id=:id";
        $params[':id'] = (int)$id;
        $pdo->prepare($sql)->execute($params);
        log_action($pdo, $user_id, 'ANNOUNCEMENT_UPDATE', "Updated announcement: {$params[':title']}");
        $message = 'Announcement updated successfully.';
    } else {
        $params[':user_id'] = $user_id;
        $sql = "INSERT INTO announcements (user_id, title, content, priority, category, expires_at)
                VALUES (:user_id, :title, :content, :priority, :category, :expires_at)";
        $pdo->prepare($sql)->execute($params);
        $id = (int)$pdo->lastInsertId();
        log_action($pdo, $user_id, 'ANNOUNCEMENT_CREATE', "Created announcement: {$params[':title']}");
        $message = 'Announcement saved successfully.';

        // Best-effort blast to homeowners who opted into announcement emails (INSERT only).
        try {
            if (function_exists('notify_all_homeowners')) {
                $portalUrl = function_exists('tenant_portal_url')
                    ? htmlspecialchars(rtrim(tenant_portal_url($pdo), '/') . '/', ENT_QUOTES)
                    : '#';
                $titleSafe = htmlspecialchars((string)$params[':title'], ENT_QUOTES);
                $body = "<h3 style='margin:0 0 .75rem;'>{$titleSafe}</h3>"
                      . '<div>' . (string)$params[':content'] . '</div>'
                      . "<p style='margin-top:1rem;'><a href='{$portalUrl}' style='font-weight:600;'>View in Homeowner Portal</a></p>";
                notify_all_homeowners(
                    $pdo,
                    'notify_announcements',
                    (string)$params[':title'],
                    $body
                );
            }
        } catch (\Throwable $e) {
            error_log('Announcement notify blast failed: ' . $e->getMessage());
        }
    }

    return ['status' => 'success', 'message' => $message, 'announcement_id' => (int)$id];
}

/**
 * Delete an announcement permanently.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_announcement(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    $pdo->prepare("DELETE FROM announcements WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'ANNOUNCEMENT_DELETE', "Deleted announcement ID: {$id}");
    return ['status' => 'success', 'message' => 'Announcement deleted.'];
}

/**
 * Recall (soft-hide) an announcement.
 *
 * @return array{status: string, message: string}
 */
function handle_recall_announcement(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    try {
        $pdo->prepare("UPDATE announcements SET is_recalled = 1 WHERE id = ?")->execute([$id]);
    } catch (\PDOException $e) {
        // Fallback: delete if is_recalled column doesn't exist
        $pdo->prepare("DELETE FROM announcements WHERE id = ?")->execute([$id]);
    }
    log_action($pdo, $user_id, 'ANNOUNCEMENT_RECALL', "Recalled announcement ID: {$id}");
    return ['status' => 'success', 'message' => 'Announcement recalled.'];
}
