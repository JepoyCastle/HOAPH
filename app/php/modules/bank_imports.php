<?php
declare(strict_types=1);

/**
 * Bank Reconciliation — CSV Import & Auto-Match
 *
 * Tenant-scoped only. Stores raw CSVs under TENANT_UPLOADS_DIR/bank/ and
 * a normalized line-by-line ledger in `bank_import_lines`.
 *
 * Auto-match algorithm (run on upload):
 *   For every credit line L:
 *     candidates = payments WHERE
 *         status <> 'voided' AND payment_date BETWEEN L.txn_date - 3d AND L.txn_date + 3d
 *         AND ABS(amount - L.amount) < 0.01
 *         AND id NOT IN (SELECT matched_payment_id FROM bank_import_lines WHERE matched_payment_id IS NOT NULL)
 *     count==0  → unmatched
 *     count==1  → suggested  (operator one-clicks confirm)
 *     count>=2  → ambiguous  (operator picks)
 *
 * Endpoints (all CSRF-checked via api.php middleware):
 *   upload_bank_csv         (POST, multipart)  — file + bank_label
 *   list_bank_imports       (GET)              — recent imports w/ counts
 *   get_bank_import         (GET, id)          — single import + lines
 *   confirm_bank_match      (POST, line_id, payment_id)
 *   ignore_bank_line        (POST, line_id, note?)
 *   reverse_bank_match      (POST, line_id)
 *   delete_bank_import      (POST, id)         — superadmin only
 *
 * Permission key: 'bank_reconciliation' / 'bank_reconciliation_edit'.
 */

const BANK_MATCH_DATE_WINDOW_DAYS = 3;
const BANK_MAX_UPLOAD_BYTES       = 5 * 1024 * 1024; // 5 MiB
const BANK_MAX_LINES              = 5000;

function _bank_require_role(string $role): ?array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor', 'cashier'], true)) {
        return ['status' => 'error', 'message' => 'Forbidden for role: ' . $role];
    }
    return null;
}

function _bank_uploads_dir(): string
{
    if (!defined('TENANT_UPLOADS_DIR')) {
        throw new Exception('TENANT_UPLOADS_DIR is not defined.');
    }
    $dir = rtrim((string)TENANT_UPLOADS_DIR, '/\\') . '/bank';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new Exception('Bank uploads directory cannot be created.');
    }
    return $dir;
}

/**
 * Normalize one CSV row into the canonical line shape.
 * Accepts a permissive header set: date, description, reference|ref, amount,
 * direction|type|dr_cr.
 */
function _bank_normalize_line(array $row): ?array
{
    $lower = [];
    foreach ($row as $k => $v) {
        if (!is_string($k)) {
            continue;
        }
        $lower[strtolower(trim($k))] = is_string($v) ? trim($v) : $v;
    }
    $rawDate = (string)($lower['date'] ?? $lower['txn_date'] ?? $lower['transaction date'] ?? '');
    // FIX(logic): blank CSV cells are '' (not null), so ?? never falls through for
    // two-column credit/debit layouts and silently dropped every debit row. Pick the
    // first NON-EMPTY of amount/credit/debit, and remember which column supplied it so
    // the direction can be inferred when no explicit direction column is present.
    $rawAmt = (string)($lower['amount'] ?? '');
    $amtCol = ($rawAmt !== '') ? 'amount' : '';
    if ($amtCol === '' && isset($lower['credit']) && (string)$lower['credit'] !== '') {
        $rawAmt = (string)$lower['credit'];
        $amtCol = 'credit';
    }
    if ($amtCol === '' && isset($lower['debit']) && (string)$lower['debit'] !== '') {
        $rawAmt = (string)$lower['debit'];
        $amtCol = 'debit';
    }
    $desc    = (string)($lower['description'] ?? $lower['memo'] ?? $lower['details'] ?? '');
    $ref     = (string)($lower['reference'] ?? $lower['ref'] ?? $lower['check no'] ?? '');
    $dirRaw  = strtolower((string)($lower['direction'] ?? $lower['type'] ?? $lower['dr_cr'] ?? ''));

    if ($rawDate === '' || $rawAmt === '') {
        return null;
    }

    $ts = strtotime($rawDate);
    if ($ts === false) {
        return null;
    }
    $date = date('Y-m-d', $ts);

    // Strip currency formatting and parens-as-negative.
    $cleaned = preg_replace('/[^0-9.\-()]/', '', $rawAmt) ?? '';
    $isParenNeg = (str_starts_with($cleaned, '(') && str_ends_with($cleaned, ')'));
    $cleaned = trim($cleaned, '()');
    if ($cleaned === '' || !is_numeric($cleaned)) {
        return null;
    }
    $signed = (string)$cleaned;
    if ($isParenNeg) {
        $signed = bcmul($signed, '-1', 2);
    }
    $abs = (bccomp($signed, '0', 2) < 0) ? bcmul($signed, '-1', 2) : $signed;
    $abs = bcadd($abs, '0', 2);

    if ($dirRaw === '') {
        // Infer from the source column for two-column layouts; else fall back to sign.
        if ($amtCol === 'credit') {
            $dir = 'credit';
        } elseif ($amtCol === 'debit') {
            $dir = 'debit';
        } else {
            $dir = (bccomp($signed, '0', 2) < 0) ? 'debit' : 'credit';
        }
    } elseif (in_array($dirRaw, ['credit', 'cr', 'in', 'deposit'], true)) {
        $dir = 'credit';
    } else {
        $dir = 'debit';
    }

    return [
        'txn_date'    => $date,
        'description' => mb_substr($desc, 0, 500),
        'reference'   => mb_substr($ref, 0, 150),
        'amount'      => $abs,
        'direction'   => $dir,
    ];
}

/**
 * Find candidate payment IDs for a single normalized credit line.
 * Excludes payments already matched by some other line.
 */
function _bank_find_candidates(PDO $pdo, string $date, string $amount): array
{
    $sql = "SELECT id FROM payments
            WHERE COALESCE(status, 'completed') <> 'voided'
              AND payment_date BETWEEN DATE_SUB(?, INTERVAL ? DAY) AND DATE_ADD(?, INTERVAL ? DAY)
              AND ABS(CAST(amount AS DECIMAL(12,2)) - CAST(? AS DECIMAL(12,2))) < 0.01
              AND id NOT IN (
                  SELECT matched_payment_id FROM bank_import_lines
                  WHERE matched_payment_id IS NOT NULL
              )
            LIMIT 5";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$date, BANK_MATCH_DATE_WINDOW_DAYS, $date, BANK_MATCH_DATE_WINDOW_DAYS, $amount]);
    return array_map('intval', array_column($stmt->fetchAll(), 'id'));
}

function handle_upload_bank_csv(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _bank_require_role($role)) {
        return $err;
    }

    $bankLabel = trim((string)($data['bank_label'] ?? ''));
    if ($bankLabel === '') {
        return ['status' => 'error', 'message' => 'bank_label is required.'];
    }

    if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
        return ['status' => 'error', 'message' => 'No file uploaded.'];
    }
    $f = $_FILES['file'];
    if (!isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) {
        return ['status' => 'error', 'message' => 'Upload failed (code ' . (int)($f['error'] ?? -1) . ').'];
    }
    if (($f['size'] ?? 0) > BANK_MAX_UPLOAD_BYTES) {
        return ['status' => 'error', 'message' => 'File exceeds 5 MiB limit.'];
    }
    $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext !== 'csv') {
        return ['status' => 'error', 'message' => 'Only CSV files are accepted.'];
    }

    $sha = hash_file('sha256', $f['tmp_name']);
    $existing = $pdo->prepare("SELECT id FROM bank_imports WHERE sha256 = ? LIMIT 1");
    $existing->execute([$sha]);
    if ($dup = $existing->fetchColumn()) {
        return ['status' => 'error', 'message' => 'This file was already imported (id=' . (int)$dup . ').'];
    }

    $dir       = _bank_uploads_dir();
    $stored    = bin2hex(random_bytes(16)) . '.csv';
    $storedAbs = $dir . DIRECTORY_SEPARATOR . $stored;
    if (!move_uploaded_file($f['tmp_name'], $storedAbs)) {
        return ['status' => 'error', 'message' => 'Could not store uploaded file.'];
    }
    @chmod($storedAbs, 0640);

    $rows = [];
    if (($fp = fopen($storedAbs, 'rb')) !== false) {
        $headers = fgetcsv($fp);
        if ($headers !== false) {
            $count = 0;
            while (($r = fgetcsv($fp)) !== false) {
                if ($count++ >= BANK_MAX_LINES) {
                    break;
                }
                if (count($r) !== count($headers)) {
                    continue;
                }
                $assoc = @array_combine($headers, $r);
                if ($assoc === false) {
                    continue;
                }
                $norm = _bank_normalize_line($assoc);
                if ($norm !== null) {
                    $rows[] = $norm;
                }
            }
        }
        fclose($fp);
    }

    if (empty($rows)) {
        @unlink($storedAbs);
        return ['status' => 'error', 'message' => 'No valid rows parsed from CSV.'];
    }

    $pdo->beginTransaction();
    try {
        $totalCredit = '0.00';
        $totalDebit  = '0.00';
        $minDate     = $rows[0]['txn_date'];
        $maxDate     = $rows[0]['txn_date'];
        foreach ($rows as $r) {
            if ($r['direction'] === 'credit') {
                $totalCredit = bcadd($totalCredit, $r['amount'], 2);
            } else {
                $totalDebit = bcadd($totalDebit, $r['amount'], 2);
            }
            if ($r['txn_date'] < $minDate) {
                $minDate = $r['txn_date'];
            }
            if ($r['txn_date'] > $maxDate) {
                $maxDate = $r['txn_date'];
            }
        }

        $ins = $pdo->prepare(
            "INSERT INTO bank_imports
                (bank_label, file_name, stored_path, sha256, line_count,
                 total_credit, total_debit, period_start, period_end, status, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?)"
        );
        $ins->execute([
            $bankLabel,
            mb_substr((string)$f['name'], 0, 255),
            'bank/' . $stored,
            $sha,
            count($rows),
            $totalCredit,
            $totalDebit,
            $minDate,
            $maxDate,
            $user_id,
        ]);
        $importId = (int)$pdo->lastInsertId();

        $insLine = $pdo->prepare(
            "INSERT INTO bank_import_lines
                (bank_import_id, txn_date, description, reference, amount, direction,
                 match_status, candidate_ids)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $matched = 0;
        foreach ($rows as $r) {
            $candidates = ($r['direction'] === 'credit')
                ? _bank_find_candidates($pdo, $r['txn_date'], $r['amount'])
                : [];
            $status = 'unmatched';
            if (count($candidates) === 1) {
                $status = 'suggested';
            } elseif (count($candidates) > 1) {
                $status = 'ambiguous';
            }
            $insLine->execute([
                $importId,
                $r['txn_date'],
                $r['description'],
                $r['reference'] !== '' ? $r['reference'] : null,
                $r['amount'],
                $r['direction'],
                $status,
                $candidates ? json_encode($candidates) : null,
            ]);
            if ($status === 'suggested') {
                $matched++;
            }
        }

        $pdo->prepare("UPDATE bank_imports SET matched_count = ? WHERE id = ?")
            ->execute([$matched, $importId]);
        $pdo->commit();

        log_action(
            $pdo, $user_id, 'BANK_IMPORT_UPLOAD',
            sprintf('id=%d label=%s lines=%d suggested=%d sha=%s',
                $importId, $bankLabel, count($rows), $matched, substr($sha, 0, 8))
        );

        return [
            'status'  => 'success',
            'message' => 'Imported ' . count($rows) . ' lines (' . $matched . ' auto-suggested).',
            'data'    => ['id' => $importId, 'lines' => count($rows), 'suggested' => $matched],
        ];
    } catch (Throwable $e) {
        $pdo->rollBack();
        @unlink($storedAbs);
        error_log('[bank_imports] upload failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Import failed. Please check the file and try again.'];
    }
}

function handle_list_bank_imports(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _bank_require_role($role)) {
        return $err;
    }
    $stmt = $pdo->query(
        "SELECT bi.id, bi.bank_label, bi.file_name, bi.line_count, bi.matched_count,
                bi.total_credit, bi.total_debit, bi.period_start, bi.period_end,
                bi.status, bi.uploaded_at,
                u.username AS uploaded_by_username
         FROM bank_imports bi
         LEFT JOIN users u ON u.id = bi.uploaded_by
         ORDER BY bi.uploaded_at DESC
         LIMIT 100"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll()];
}

function handle_get_bank_import(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _bank_require_role($role)) {
        return $err;
    }
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        return ['status' => 'error', 'message' => 'id is required.'];
    }

    $hdr = $pdo->prepare("SELECT * FROM bank_imports WHERE id = ?");
    $hdr->execute([$id]);
    $import = $hdr->fetch();
    if (!$import) {
        return ['status' => 'error', 'message' => 'Import not found.'];
    }

    $rows = $pdo->prepare(
        "SELECT bil.*, p.amount AS payment_amount, p.payment_date, p.or_number, p.property_id
         FROM bank_import_lines bil
         LEFT JOIN payments p ON p.id = bil.matched_payment_id
         WHERE bil.bank_import_id = ?
         ORDER BY bil.txn_date ASC, bil.id ASC"
    );
    $rows->execute([$id]);
    $lines = $rows->fetchAll();

    // Hydrate candidate payment summaries for ambiguous/suggested lines.
    $allCandidateIds = [];
    foreach ($lines as $l) {
        if (!empty($l['candidate_ids'])) {
            $ids = json_decode((string)$l['candidate_ids'], true) ?: [];
            foreach ($ids as $cid) {
                $allCandidateIds[(int)$cid] = true;
            }
        }
    }
    $candidates = [];
    if ($allCandidateIds) {
        $ids = array_keys($allCandidateIds);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $cs  = $pdo->prepare(
            "SELECT id, amount, payment_date, or_number, property_id, payer_name
             FROM payments WHERE id IN ($ph)"
        );
        $cs->execute($ids);
        foreach ($cs->fetchAll() as $row) {
            $candidates[(int)$row['id']] = $row;
        }
    }

    return [
        'status' => 'success',
        'data'   => [
            'import'     => $import,
            'lines'      => $lines,
            'candidates' => $candidates,
        ],
    ];
}

function handle_confirm_bank_match(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _bank_require_role($role)) {
        return $err;
    }
    $lineId    = (int)($data['line_id'] ?? 0);
    $paymentId = (int)($data['payment_id'] ?? 0);
    if ($lineId <= 0 || $paymentId <= 0) {
        return ['status' => 'error', 'message' => 'line_id and payment_id are required.'];
    }

    // Refuse if payment is already linked to some other line.
    $taken = $pdo->prepare(
        "SELECT id FROM bank_import_lines WHERE matched_payment_id = ? AND id <> ? LIMIT 1"
    );
    $taken->execute([$paymentId, $lineId]);
    if ($otherLine = $taken->fetchColumn()) {
        return ['status' => 'error', 'message' => 'Payment already matched to line #' . (int)$otherLine . '.'];
    }

    $pdo->prepare(
        "UPDATE bank_import_lines
         SET match_status = 'matched', matched_payment_id = ?,
             matched_by = ?, matched_at = NOW()
         WHERE id = ?"
    )->execute([$paymentId, $user_id, $lineId]);

    // Recompute matched_count for this import.
    $imp = $pdo->prepare(
        "UPDATE bank_imports bi
         SET matched_count = (
             SELECT COUNT(*) FROM bank_import_lines
             WHERE bank_import_id = bi.id AND match_status = 'matched'
         )
         WHERE bi.id = (SELECT bank_import_id FROM bank_import_lines WHERE id = ?)"
    );
    $imp->execute([$lineId]);

    log_action($pdo, $user_id, 'BANK_MATCH_CONFIRM', sprintf('line=%d payment=%d', $lineId, $paymentId));
    return ['status' => 'success', 'message' => 'Match confirmed.'];
}

function handle_ignore_bank_line(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _bank_require_role($role)) {
        return $err;
    }
    $lineId = (int)($data['line_id'] ?? 0);
    $note   = mb_substr(trim((string)($data['note'] ?? '')), 0, 500);
    if ($lineId <= 0) {
        return ['status' => 'error', 'message' => 'line_id is required.'];
    }
    $pdo->prepare(
        "UPDATE bank_import_lines
         SET match_status = 'ignored', notes = ?, matched_by = ?, matched_at = NOW()
         WHERE id = ?"
    )->execute([$note !== '' ? $note : null, $user_id, $lineId]);
    log_action($pdo, $user_id, 'BANK_LINE_IGNORE', 'line=' . $lineId);
    return ['status' => 'success', 'message' => 'Line ignored.'];
}

function handle_reverse_bank_match(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($err = _bank_require_role($role)) {
        return $err;
    }
    $lineId = (int)($data['line_id'] ?? 0);
    if ($lineId <= 0) {
        return ['status' => 'error', 'message' => 'line_id is required.'];
    }
    $pdo->prepare(
        "UPDATE bank_import_lines
         SET match_status = 'reversed', matched_payment_id = NULL,
             matched_by = ?, matched_at = NOW()
         WHERE id = ?"
    )->execute([$user_id, $lineId]);
    log_action($pdo, $user_id, 'BANK_MATCH_REVERSE', 'line=' . $lineId);
    return ['status' => 'success', 'message' => 'Match reversed.'];
}

function handle_delete_bank_import(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    if ($role !== 'superadmin') {
        return ['status' => 'error', 'message' => 'Only superadmin may delete imports.'];
    }
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        return ['status' => 'error', 'message' => 'id is required.'];
    }

    $hdr = $pdo->prepare("SELECT stored_path FROM bank_imports WHERE id = ?");
    $hdr->execute([$id]);
    $row = $hdr->fetch();
    if (!$row) {
        return ['status' => 'error', 'message' => 'Not found.'];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM bank_import_lines WHERE bank_import_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM bank_imports WHERE id = ?")->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    if (defined('TENANT_UPLOADS_DIR')) {
        $abs = rtrim((string)TENANT_UPLOADS_DIR, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string)$row['stored_path']);
        if (is_file($abs) && str_starts_with(realpath($abs) ?: '', realpath((string)TENANT_UPLOADS_DIR) ?: '')) {
            @unlink($abs);
        }
    }
    log_action($pdo, $user_id, 'BANK_IMPORT_DELETE', 'id=' . $id);
    return ['status' => 'success', 'message' => 'Import deleted.'];
}
