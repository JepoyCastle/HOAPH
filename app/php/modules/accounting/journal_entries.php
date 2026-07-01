<?php
declare(strict_types=1);

/**
 * Journal Entries CRUD handlers.
 *
 * Core utilities (generate_journal_entry_no, create_auto_journal_entry,
 * create_reversing_auto_journal_entry) are in calculations.php (loaded at boot).
 */

/**
 * List journal entries with filtering.
 */
function handle_get_journal_entries(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $sql = "SELECT je.*,
                   COALESCE(SUM(jl.debit), 0) AS total_debit,
                   COALESCE(SUM(jl.credit), 0) AS total_credit,
                   u.first_name AS created_by_first, u.last_name AS created_by_last
            FROM journal_entries je
            LEFT JOIN journal_lines jl ON je.id = jl.journal_entry_id
            LEFT JOIN users u ON je.created_by = u.id";

    $where  = [];
    $params = [];

    if (!empty($data['status']) && $data['status'] !== 'all') {
        $where[]           = 'je.status = :status';
        $params[':status'] = $data['status'];
    }
    if (!empty($data['entry_type']) && $data['entry_type'] !== 'all') {
        $where[]               = 'je.entry_type = :entry_type';
        $params[':entry_type'] = $data['entry_type'];
    }
    if (!empty($data['date_from'])) {
        $where[]              = 'je.entry_date >= :date_from';
        $params[':date_from'] = $data['date_from'];
    }
    if (!empty($data['date_to'])) {
        $where[]            = 'je.entry_date <= :date_to';
        $params[':date_to'] = $data['date_to'];
    }
    if (!empty($data['search'])) {
        $where[] = '(je.entry_no LIKE :search OR je.description LIKE :search2 OR je.reference LIKE :search3)';
        $term = '%' . $data['search'] . '%';
        $params[':search']  = $term;
        $params[':search2'] = $term;
        $params[':search3'] = $term;
    }

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' GROUP BY je.id ORDER BY je.entry_date DESC, je.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_dr = '0.00';
    $total_cr = '0.00';
    foreach ($entries as $e) {
        if ($e['status'] === 'posted') {
            $total_dr = bcadd($total_dr, (string)$e['total_debit'], 2);
            $total_cr = bcadd($total_cr, (string)$e['total_credit'], 2);
        }
    }

    return [
        'status'  => 'success',
        'data'    => $entries,
        'summary' => [
            'total_entries' => count($entries),
            'total_debits'  => $total_dr,
            'total_credits' => $total_cr,
        ],
    ];
}

/**
 * Get single journal entry with lines and reversal info.
 */
function handle_get_journal_entry_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Journal entry ID required.'];
    }

    $stmt = $pdo->prepare("SELECT * FROM journal_entries WHERE id = ?");
    $stmt->execute([$id]);
    $entry = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Journal entry not found.'];
    }

    $lines = $pdo->prepare(
        "SELECT jl.*, c.code AS account_code, c.name AS account_name
         FROM journal_lines jl
         LEFT JOIN chart_of_accounts c ON jl.account_id = c.id
         WHERE jl.journal_entry_id = ? ORDER BY jl.id"
    );
    $lines->execute([$id]);
    $entry['lines'] = $lines->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($entry['reversed_by_id'])) {
        $rev = $pdo->prepare("SELECT entry_no, entry_date FROM journal_entries WHERE id = ?");
        $rev->execute([$entry['reversed_by_id']]);
        $entry['reversed_by'] = $rev->fetch(PDO::FETCH_ASSOC);
    }

    return ['status' => 'success', 'data' => $entry];
}

/**
 * Save (create/update) a draft journal entry.
 */
function handle_save_journal_entry(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id          = $data['id'] ?? null;
    $entry_date  = $data['entry_date'] ?? date('Y-m-d');
    $description = trim($data['description'] ?? '');
    $reference   = $data['reference'] ?? null;
    $lines       = $data['lines'] ?? [];

    if (empty($description)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Description is required.'];
    }
    if (count($lines) < 2) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'At least 2 journal lines are required.'];
    }

    $total_dr = '0.00';
    $total_cr = '0.00';
    foreach ($lines as $line) {
        $total_dr = bcadd($total_dr, (string)($line['debit'] ?? '0'), 2);
        $total_cr = bcadd($total_cr, (string)($line['credit'] ?? '0'), 2);
    }
    if (bccomp($total_dr, $total_cr, 2) !== 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => "Entry does not balance. Debits: {$total_dr}, Credits: {$total_cr}"];
    }
    if (bccomp($total_dr, '0', 2) === 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Total amount cannot be zero.'];
    }

    $pdo->beginTransaction();
    try {
        if ($id) {
            $chk = $pdo->prepare("SELECT status FROM journal_entries WHERE id = ?");
            $chk->execute([$id]);
            $existing = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$existing || $existing['status'] !== 'draft') {
                $pdo->rollBack();
                http_response_code(409);
                return ['status' => 'error', 'message' => 'Only draft entries can be edited.'];
            }

            $pdo->prepare(
                "UPDATE journal_entries SET entry_date = ?, description = ?, reference = ? WHERE id = ?"
            )->execute([$entry_date, $description, $reference, $id]);

            $pdo->prepare("DELETE FROM journal_lines WHERE journal_entry_id = ?")->execute([$id]);
        } else {
            $entry_no = generate_journal_entry_no($pdo);
            $pdo->prepare(
                "INSERT INTO journal_entries (entry_no, entry_date, description, reference,
                 entry_type, status, created_by) VALUES (?, ?, ?, ?, 'manual', 'draft', ?)"
            )->execute([$entry_no, $entry_date, $description, $reference, $user_id]);
            $id = (int)$pdo->lastInsertId();
        }

        $line_ins = $pdo->prepare(
            "INSERT INTO journal_lines (journal_entry_id, account_id, debit, credit, description)
             VALUES (?, ?, ?, ?, ?)"
        );
        foreach ($lines as $line) {
            $line_ins->execute([
                $id,
                (int)$line['account_id'],
                (string)($line['debit'] ?? '0.00'),
                (string)($line['credit'] ?? '0.00'),
                $line['description'] ?? null,
            ]);
        }

        $pdo->commit();
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save journal entry.'];
    }

    log_action($pdo, $user_id, 'JOURNAL_SAVE', "Saved journal entry ID: {$id}");
    return ['status' => 'success', 'message' => 'Journal entry saved.', 'id' => (int)$id];
}

/**
 * Post a draft journal entry (makes it immutable).
 */
function handle_post_journal_entry(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT status FROM journal_entries WHERE id = ?");
    $stmt->execute([$id]);
    $entry = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry || $entry['status'] !== 'draft') {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Only draft entries can be posted.'];
    }

    $lines = $pdo->prepare("SELECT debit, credit FROM journal_lines WHERE journal_entry_id = ?");
    $lines->execute([$id]);
    $total_dr = '0.00';
    $total_cr = '0.00';
    foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $total_dr = bcadd($total_dr, (string)$l['debit'], 2);
        $total_cr = bcadd($total_cr, (string)$l['credit'], 2);
    }
    if (bccomp($total_dr, $total_cr, 2) !== 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Entry does not balance. Cannot post.'];
    }

    $pdo->prepare("UPDATE journal_entries SET status = 'posted', posted_at = NOW(), posted_by = ? WHERE id = ?")
        ->execute([$user_id, $id]);

    log_action($pdo, $user_id, 'JOURNAL_POST', "Posted journal entry ID: {$id}");
    return ['status' => 'success', 'message' => 'Journal entry posted.'];
}

/**
 * Reverse a posted journal entry.
 */
function handle_reverse_journal_entry(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);

    $rev_id = create_reversing_auto_journal_entry($pdo, $id, $user_id);
    if (!$rev_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Cannot reverse this entry. It may already be reversed or not posted.'];
    }

    log_action($pdo, $user_id, 'JOURNAL_REVERSE', "Reversed journal entry ID: {$id} → reversing JE: {$rev_id}");

    if (class_exists('EventBus')) {
        EventBus::emit($pdo, 'journal_entry.reversed', [
            'original_je_id' => $id,
            'reversal_je_id' => $rev_id,
        ], 'journal_entries', 'reverse_journal_entry', $user_id);
        try { EventBus::dispatch_pending($pdo); }
        catch (\Throwable $e) { error_log('[EventBus] reverse_journal_entry: ' . $e->getMessage()); }
    }

    return ['status' => 'success', 'message' => 'Journal entry reversed.', 'reversal_id' => $rev_id];
}

/**
 * Delete a journal entry (draft only, or any if superadmin).
 */
function handle_delete_journal_entry(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT status, entry_type FROM journal_entries WHERE id = ?");
    $stmt->execute([$id]);
    $entry = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Journal entry not found.'];
    }

    if ($entry['status'] !== 'draft' && $role !== 'superadmin') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only draft entries can be deleted. Superadmin can delete any.'];
    }
    if ($entry['entry_type'] === 'auto' && $role !== 'superadmin') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Auto-generated entries can only be deleted by superadmin.'];
    }

    $pdo->prepare("DELETE FROM journal_lines WHERE journal_entry_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM journal_entries WHERE id = ?")->execute([$id]);

    log_action($pdo, $user_id, 'JOURNAL_DELETE', "Deleted journal entry ID: {$id}");
    return ['status' => 'success', 'message' => 'Journal entry deleted.'];
}
