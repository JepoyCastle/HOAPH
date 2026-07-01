<?php
/**
 * new_features.php — Portal-side concern helpers.
 *
 * Restores the functions portal_api.php requires for homeowner concern
 * submission and commenting (the original file was never committed, which caused
 * a fatal `require` error on those endpoints — audit finding H4).
 *
 * These write with portal/homeowner semantics (submitted_via='portal',
 * concern_comments.author_type='homeowner') against the live schema:
 *   concerns(ticket_number, property_id, title, description, category, priority,
 *            status, submitted_via, created_by NULLABLE, ...)
 *   concern_comments(concern_id, author_type, author_id NULLABLE, author_name, comment)
 */

if (!function_exists('save_concern')) {
    /**
     * Create a concern (ticket) from the homeowner portal.
     *
     * @param array{property_id:int,title:string,description:string,category?:string,priority?:string} $data
     * @return array{ticket_number:string, concern_id:int}
     */
    function save_concern(PDO $pdo, array $data, $accountId = null, string $via = 'portal'): array
    {
        // Unique ticket number TKT-YYYYMM-NNNN (retry once on the rare race).
        $attempt = 0;
        do {
            $prefix = 'TKT-' . date('Ym') . '-';
            $stmt = $pdo->prepare(
                "SELECT ticket_number FROM concerns WHERE ticket_number LIKE ? ORDER BY id DESC LIMIT 1"
            );
            $stmt->execute([$prefix . '%']);
            $last = $stmt->fetchColumn();
            $seq  = $last ? ((int)substr($last, strlen($prefix)) + 1) : 1;
            $ticketNumber = $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);

            $priority = in_array($data['priority'] ?? 'medium', ['low', 'medium', 'high', 'urgent'], true)
                ? $data['priority'] : 'medium';

            try {
                $ins = $pdo->prepare(
                    "INSERT INTO concerns
                        (ticket_number, property_id, title, description, category, priority, status, submitted_via, created_by)
                     VALUES
                        (:ticket_number, :property_id, :title, :description, :category, :priority, 'open', :via, NULL)"
                );
                $ins->execute([
                    ':ticket_number' => $ticketNumber,
                    ':property_id'   => (int)($data['property_id'] ?? 0),
                    ':title'         => (string)($data['title'] ?? ''),
                    ':description'   => (string)($data['description'] ?? ''),
                    ':category'      => (string)($data['category'] ?? 'general'),
                    ':priority'      => $priority,
                    ':via'           => ($via === 'portal' ? 'portal' : 'admin'),
                ]);
                return ['ticket_number' => $ticketNumber, 'concern_id' => (int)$pdo->lastInsertId()];
            } catch (PDOException $e) {
                // 23000 = integrity constraint (duplicate ticket_number under concurrency): retry once.
                if ($e->getCode() === '23000' && $attempt === 0) {
                    $attempt++;
                    continue;
                }
                throw $e;
            }
        } while ($attempt <= 1);

        throw new RuntimeException('Could not allocate a ticket number.');
    }
}

if (!function_exists('add_concern_comment')) {
    /**
     * Add a homeowner comment to an existing concern.
     *
     * @param array{comment:string} $data
     * @return int  New comment id
     */
    function add_concern_comment(PDO $pdo, int $concernId, array $data, $accountId = null, string $authorType = 'homeowner'): int
    {
        $authorType = ($authorType === 'admin') ? 'admin' : 'homeowner';

        $authorName = null;
        if ($accountId) {
            $s = $pdo->prepare(
                "SELECT COALESCE(NULLIF(display_name, ''), username) FROM homeowner_accounts WHERE id = ? LIMIT 1"
            );
            $s->execute([(int)$accountId]);
            $authorName = $s->fetchColumn() ?: null;
        }

        $ins = $pdo->prepare(
            "INSERT INTO concern_comments (concern_id, author_type, author_id, author_name, comment)
             VALUES (?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $concernId,
            $authorType,
            $accountId ? (int)$accountId : null,
            $authorName,
            (string)($data['comment'] ?? ''),
        ]);
        return (int)$pdo->lastInsertId();
    }
}
