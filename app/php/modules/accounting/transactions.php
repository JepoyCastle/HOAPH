<?php
declare(strict_types=1);

/**
 * Transaction History, Account Ledger & Trial Balance handlers.
 *
 * Balance helpers (compute_account_balance_for_range, compute_account_balance_as_of)
 * are in calculations.php (loaded at boot).
 */

/**
 * Paginated transaction history with filtering.
 */
function handle_get_transaction_history(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $page     = max(1, (int)($data['page'] ?? $_GET['page'] ?? 1));
    $per_page = 50;
    $offset   = ($page - 1) * $per_page;

    $sql = "SELECT jl.*, je.entry_no, je.entry_date, je.description AS je_description,
                   je.reference, je.entry_type, je.source_type, je.status AS je_status,
                   c.code AS account_code, c.name AS account_name
            FROM journal_lines jl
            JOIN journal_entries je ON jl.journal_entry_id = je.id
            LEFT JOIN chart_of_accounts c ON jl.account_id = c.id
            WHERE je.status = 'posted'";

    $params = [];
    if (!empty($data['account_id'])) {
        $sql .= ' AND jl.account_id = :account_id';
        $params[':account_id'] = (int)$data['account_id'];
    }
    if (!empty($data['date_from'])) {
        $sql .= ' AND je.entry_date >= :date_from';
        $params[':date_from'] = $data['date_from'];
    }
    if (!empty($data['date_to'])) {
        $sql .= ' AND je.entry_date <= :date_to';
        $params[':date_to'] = $data['date_to'];
    }
    if (!empty($data['source_type']) && $data['source_type'] !== 'all') {
        $sql .= ' AND je.source_type = :source_type';
        $params[':source_type'] = $data['source_type'];
    }

    // Total count
    $count_sql  = preg_replace('/^SELECT .+ FROM/', 'SELECT COUNT(*) FROM', $sql);
    $count_stmt = $pdo->prepare($count_sql);
    $count_stmt->execute($params);
    $total = (int)$count_stmt->fetchColumn();

    $sql .= " ORDER BY je.entry_date DESC, je.id DESC, jl.id LIMIT {$per_page} OFFSET {$offset}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_dr = '0.00';
    $total_cr = '0.00';
    foreach ($rows as $r) {
        $total_dr = bcadd($total_dr, (string)$r['debit'], 2);
        $total_cr = bcadd($total_cr, (string)$r['credit'], 2);
    }

    return [
        'status'   => 'success',
        'data'     => $rows,
        'total'    => $total,
        'page'     => $page,
        'per_page' => $per_page,
        'totals'   => ['total_debits' => $total_dr, 'total_credits' => $total_cr],
    ];
}

/**
 * Account ledger with running balance for a date range.
 */
function handle_get_account_ledger(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $account_id = (int)($data['account_id'] ?? $_GET['account_id'] ?? 0);
    if (!$account_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Account ID is required.'];
    }

    $acc = $pdo->prepare("SELECT * FROM chart_of_accounts WHERE id = ?");
    $acc->execute([$account_id]);
    $account = $acc->fetch(PDO::FETCH_ASSOC);
    if (!$account) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Account not found.'];
    }

    $date_from = $data['date_from'] ?? $_GET['date_from'] ?? date('Y-01-01');
    $date_to   = $data['date_to']   ?? $_GET['date_to']   ?? date('Y-m-d');
    $normal    = $account['normal_balance'] ?? 'debit';
    $opening   = (string)($account['opening_balance'] ?? '0.00');

    $pre_balance = compute_account_balance_for_range($pdo, $account_id, $normal, $opening, null, $date_from);

    $stmt = $pdo->prepare("
        SELECT jl.*, je.entry_no, je.entry_date, je.description AS je_description, je.reference
        FROM journal_lines jl
        JOIN journal_entries je ON jl.journal_entry_id = je.id
        WHERE jl.account_id = ? AND je.status = 'posted'
          AND je.entry_date BETWEEN ? AND ?
        ORDER BY je.entry_date, je.id, jl.id
    ");
    $stmt->execute([$account_id, $date_from, $date_to]);
    $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $running = $pre_balance;
    foreach ($lines as &$line) {
        $dr = (string)$line['debit'];
        $cr = (string)$line['credit'];
        if ($normal === 'debit') {
            $running = bcadd($running, bcsub($dr, $cr, 2), 2);
        } else {
            $running = bcadd($running, bcsub($cr, $dr, 2), 2);
        }
        $line['running_balance'] = $running;
    }
    unset($line);

    return [
        'status'          => 'success',
        'account'         => $account,
        'opening_balance' => $pre_balance,
        'data'            => $lines,
        'closing_balance' => $running,
    ];
}

/**
 * Trial Balance as-of a date.
 */
function handle_get_trial_balance(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $as_of = $data['as_of_date'] ?? $_GET['as_of_date'] ?? date('Y-m-d');

    $accounts = $pdo->query(
        "SELECT * FROM chart_of_accounts WHERE is_header = 0 ORDER BY code"
    )->fetchAll(PDO::FETCH_ASSOC);

    $total_dr = '0.00';
    $total_cr = '0.00';
    $rows     = [];

    foreach ($accounts as $acc) {
        $normal  = $acc['normal_balance'] ?? 'debit';
        $opening = (string)($acc['opening_balance'] ?? '0.00');
        $balance = compute_account_balance_as_of($pdo, (int)$acc['id'], $normal, $opening, $as_of);

        $dr_col = '0.00';
        $cr_col = '0.00';
        if (bccomp($balance, '0', 2) > 0) {
            if ($normal === 'debit') {
                $dr_col = $balance;
            } else {
                $cr_col = $balance;
            }
        } elseif (bccomp($balance, '0', 2) < 0) {
            $abs = bcmul($balance, '-1', 2);
            if ($normal === 'debit') {
                $cr_col = $abs;
            } else {
                $dr_col = $abs;
            }
        }

        $total_dr = bcadd($total_dr, $dr_col, 2);
        $total_cr = bcadd($total_cr, $cr_col, 2);

        $rows[] = [
            'account_id'   => $acc['id'],
            'code'         => $acc['code'],
            'name'         => $acc['name'],
            'account_type' => $acc['account_type'],
            'debit'        => $dr_col,
            'credit'       => $cr_col,
            'balance'      => $balance,
        ];
    }

    return [
        'status'        => 'success',
        'data'          => $rows,
        'total_debits'  => $total_dr,
        'total_credits' => $total_cr,
        'is_balanced'   => bccomp($total_dr, $total_cr, 2) === 0,
        'as_of_date'    => $as_of,
    ];
}
