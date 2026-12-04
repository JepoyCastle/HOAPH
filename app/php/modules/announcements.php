<?php
declare(strict_types=1);

/**
 * Announcements module.
 *
 * CRUD for HOA announcements with recall (soft-hide) support and a Draft state (migration 050).
 *
 * Draft rules (HOAPH announcements):
 *   - A draft is visible to officers only: never in the homeowner portal, the dashboard or any email.
 *   - Publishing is the only moment homeowners are emailed, and it happens exactly once: the draft->published
 *     switch is one guarded UPDATE, so two clicks cannot send two blasts.
 *   - A published announcement cannot go back to draft (people have already seen it). Use Recall to hide it.
 *   - The auto-expiry window ("expire after N days") counts from the day it is published, not the day it was drafted.
 *   - Fail closed: if the database has no is_draft column yet, "save as draft" is refused. It never publishes
 *     something the officer meant to keep private.
 */

/**
 * Get all non-recalled announcements. Officers may ask for drafts too (include_drafts=1).
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_announcements(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : null;
    $withDrafts = (string)($_GET['include_drafts'] ?? ($data['include_drafts'] ?? '')) === '1';
    $sql = "SELECT a.*, u.first_name, u.last_name
            FROM announcements a
            JOIN users u ON a.user_id = u.id
            WHERE COALESCE(a.is_recalled, 0) = 0"
            . ($withDrafts ? '' : announcements_published_only_sql($pdo, 'a')) . "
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
 * Today + N days as Y-m-d when the HOA has an auto-expiry window, else null.
 */
function announcements_auto_expiry(PDO $pdo): ?string
{
    $autoDays = (int)(get_setting($pdo, 'mod_announcements_auto_expire_days') ?: 0);
    return $autoDays > 0 ? date('Y-m-d', strtotime("+{$autoDays} days")) : null;
}

/**
 * Email every homeowner who opted in to announcement emails. Best effort: a mail problem never undoes the publish.
 *
 * @return int emails dispatched
 */
function announcements_notify_homeowners(PDO $pdo, string $title, string $contentHtml): int
{
    if (!function_exists('notify_all_homeowners')) {
        return 0;
    }
    try {
        $portalUrl = function_exists('tenant_portal_url')
            ? htmlspecialchars(rtrim(tenant_portal_url($pdo), '/') . '/', ENT_QUOTES)
            : '#';
        $titleSafe = htmlspecialchars($title, ENT_QUOTES);
        $body = "<h3 style='margin:0 0 .75rem;'>{$titleSafe}</h3>"
              . '<div>' . $contentHtml . '</div>'
              . "<p style='margin-top:1rem;'><a href='{$portalUrl}' style='font-weight:600;'>View in Homeowner Portal</a></p>";
        return (int) notify_all_homeowners($pdo, 'notify_announcements', $title, $body);
    } catch (\Throwable $e) {
        error_log('Announcement notify blast failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Save (insert/update) an announcement, as a draft or published.
 *
 * Input `status` is 'draft' or 'published' (default 'published', which is what older clients meant).
 *
 * @return array{status: string, message: string, announcement_id?: int, published?: bool, is_draft?: bool, emails_sent?: int}
 */
function handle_save_announcement(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!function_exists('hoa_sanitize_rich_html')) {
        require_once __DIR__ . '/helpers.php';
    }
    $fail = static function (int $code, string $message): array {
        http_response_code($code);
        return ['status' => 'error', 'message' => $message];
    };

    $id       = (int)($data['id'] ?? 0);
    $isInsert = $id === 0;
    $wantDraft = ((string)($data['status'] ?? 'published')) === 'draft';
    $hasDraftCol = announcements_drafts_available($pdo);

    $title = trim(strip_tags((string)($data['title'] ?? '')));
    if ($title === '') {
        return $fail(400, 'Give the announcement a title before saving.');
    }
    if ($wantDraft && !$hasDraftCol) {
        // Fail closed: never publish what the officer meant to keep private.
        return $fail(409, 'Drafts are not available on this HOA yet (a database update is pending). Nothing was saved or sent; publish it instead, or try again later.');
    }

    $existing = null;
    if (!$isInsert) {
        $sel = $pdo->prepare('SELECT * FROM announcements WHERE id = ?');
        $sel->execute([$id]);
        $existing = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return $fail(404, 'That announcement no longer exists.');
        }
        if ($wantDraft && (int)($existing['is_draft'] ?? 0) === 0) {   // ($hasDraftCol is true here: a draft was refused above without it)
            return $fail(409, 'A published announcement cannot go back to draft: homeowners have already seen it. Use Recall to hide it instead.');
        }
    }

    // mod_announcements_require_category: when ON, publishing needs a category. A draft may be unfinished.
    $category = substr(trim(strip_tags((string)($data['category'] ?? ''))), 0, 50);
    if (!$wantDraft && get_setting($pdo, 'mod_announcements_require_category') === '1' && $category === '') {
        return $fail(400, 'Category is required by HOA policy. Pick a category before publishing.');
    }
    $priority = substr(trim(strip_tags((string)($data['priority'] ?? ''))), 0, 50);

    $expires = null;
    if (!empty($data['expires_at'])) {
        $d = \DateTime::createFromFormat('Y-m-d', (string)$data['expires_at']);
        if (!$d || $d->format('Y-m-d') !== (string)$data['expires_at']) {
            return $fail(400, 'The expiry date is not a valid date.');
        }
        $expires = $d->format('Y-m-d');
    }

    $content = hoa_sanitize_rich_html((string)($data['content'] ?? ''));
    $wasDraft = $existing !== null && $hasDraftCol && (int)($existing['is_draft'] ?? 0) === 1;
    $publishing = !$wantDraft && ($isInsert || $wasDraft);   // the moment homeowners learn of it

    // The auto-expiry window counts from publication, so a draft keeps only an explicit date.
    if ($expires === null && $publishing) {
        $expires = announcements_auto_expiry($pdo);
    }

    $base = [
        ':title'      => $title,
        ':content'    => $content,
        ':priority'   => $priority !== '' ? $priority : 'normal',
        ':category'   => $category !== '' ? $category : 'general',
        ':expires_at' => $expires,
    ];
    $emails = 0;

    if ($isInsert) {
        $cols = 'user_id, title, content, priority, category, expires_at';
        $vals = ':user_id, :title, :content, :priority, :category, :expires_at';
        $params = $base + [':user_id' => $user_id];
        if ($hasDraftCol) {
            $cols .= ', is_draft';
            $vals .= ', :is_draft';
            $params[':is_draft'] = $wantDraft ? 1 : 0;
        }
        $pdo->prepare("INSERT INTO announcements ({$cols}) VALUES ({$vals})")->execute($params);
        $id = (int)$pdo->lastInsertId();
        log_action($pdo, $user_id, $wantDraft ? 'ANNOUNCEMENT_DRAFT_CREATE' : 'ANNOUNCEMENT_CREATE', ($wantDraft ? 'Saved draft announcement: ' : 'Created announcement: ') . $title);
        $message = $wantDraft ? 'Draft saved. Homeowners cannot see it and no email was sent.' : 'Announcement published.';
        if ($publishing) {
            $emails = announcements_notify_homeowners($pdo, $title, $content);
        }
    } elseif ($wasDraft && !$wantDraft) {
        // Publish: one guarded UPDATE, so a double click or a second officer cannot send the email twice.
        $params = $base + [':id' => $id];
        $upd = $pdo->prepare(
            "UPDATE announcements SET title=:title, content=:content, priority=:priority, category=:category,
                    expires_at=:expires_at, is_draft=0, created_at=NOW()
             WHERE id=:id AND is_draft=1"
        );
        $upd->execute($params);
        if ($upd->rowCount() === 1) {
            log_action($pdo, $user_id, 'ANNOUNCEMENT_PUBLISH', "Published announcement: {$title}");
            $message = 'Announcement published.';
            $emails = announcements_notify_homeowners($pdo, $title, $content);
        } else {
            // Someone else published it a moment ago: nothing more to do, and no second email.
            $message = 'That announcement was already published.';
            $publishing = false;
        }
    } else {
        $params = $base + [':id' => $id];
        $pdo->prepare(
            "UPDATE announcements SET title=:title, content=:content, priority=:priority,
                    category=:category, expires_at=:expires_at WHERE id=:id"
        )->execute($params);
        log_action($pdo, $user_id, 'ANNOUNCEMENT_UPDATE', "Updated announcement: {$title}");
        $message = $wantDraft ? 'Draft updated. Homeowners cannot see it and no email was sent.' : 'Announcement updated.';
    }

    if ($emails > 0) {
        $message .= " Emailed {$emails} homeowner" . ($emails === 1 ? '' : 's') . '.';
    }
    return [
        'status'          => 'success',
        'message'         => $message,
        'announcement_id' => $id,
        'published'       => $publishing,
        'is_draft'        => $wantDraft,
        'emails_sent'     => $emails,
    ];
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
