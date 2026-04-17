<?php
declare(strict_types=1);

/**
 * Chart of Accounts CRUD handlers.
 *
 * Core utility functions (get_coa_account_id_by_code, compute_account_balance_*)
 * are in calculations.php (loaded at boot).
 */

/**
 * Get all COA accounts with computed balances.
 */
function handle_get_chart_of_accounts(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $accounts = $pdo->query("
        SELECT c.*,
            COALESCE((SELECT SUM(jl.debit)  FROM journal_lines jl
                      JOIN journal_entries je ON jl.journal_entry_id = je.id
                      WHERE jl.account_id = c.id AND je.status = 'posted'), 0) AS total_debits,
            COALESCE((SELECT SUM(jl.credit) FROM journal_lines jl
                      JOIN journal_entries je ON jl.journal_entry_id = je.id
                      WHERE jl.account_id = c.id AND je.status = 'posted'), 0) AS total_credits
        FROM chart_of_accounts c
        ORDER BY c.code
    ")->fetchAll(PDO::FETCH_ASSOC);

    $total_assets      = '0.00';
    $total_liabilities = '0.00';
    $total_equity      = '0.00';
    $total_revenue     = '0.00';
    $total_expenses    = '0.00';

    foreach ($accounts as &$acc) {
        $dr = (string)$acc['total_debits'];
        $cr = (string)$acc['total_credits'];
        $opening = (string)($acc['opening_balance'] ?? '0.00');
        $normal  = $acc['normal_balance'] ?? 'debit';

        if ($normal === 'debit') {
            $bal = bcadd($opening, bcsub($dr, $cr, 2), 2);
        } else {
            $bal = bcadd($opening, bcsub($cr, $dr, 2), 2);
        }
        $acc['balance'] = $bal;

        $type = strtolower($acc['account_type'] ?? '');
        if ($type === 'asset') {
            $total_assets = bcadd($total_assets, $bal, 2);
        } elseif ($type === 'liability') {
            $total_liabilities = bcadd($total_liabilities, $bal, 2);
        } elseif ($type === 'equity') {
            $total_equity = bcadd($total_equity, $bal, 2);
        } elseif ($type === 'revenue') {
            $total_revenue = bcadd($total_revenue, $bal, 2);
        } elseif ($type === 'expense') {
            $total_expenses = bcadd($total_expenses, $bal, 2);
        }
    }
    unset($acc);

    return [
        'status'  => 'success',
        'data'    => $accounts,
        'summary' => [
            'total_assets'      => $total_assets,
            'total_liabilities' => $total_liabilities,
            'total_equity'      => $total_equity,
            'total_revenue'     => $total_revenue,
            'total_expenses'    => $total_expenses,
        ],
    ];
}

/**
 * Save (insert/update) a chart of accounts entry.
 */
function handle_save_account(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id   = $data['id'] ?? null;
    $code = trim($data['code'] ?? '');
    $name = trim($data['name'] ?? '');
    $type = $data['account_type'] ?? '';
    $normal    = $data['normal_balance'] ?? 'debit';
    $parent    = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;
    $opening   = $data['opening_balance'] ?? '0.00';
    $is_header = (int)($data['is_header'] ?? 0);
    $is_system = (int)($data['is_system'] ?? 0);

    if ($code === '' || $name === '' || $type === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Code, name, and account type are required.'];
    }

    // Check code uniqueness
    $dup = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE code = ? AND id != ?");
    $dup->execute([$code, $id ?? 0]);
    if ($dup->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Account code '{$code}' already exists."];
    }

    if ($id) {
        // Cannot change type if transactions exist
        $old = $pdo->prepare("SELECT account_type FROM chart_of_accounts WHERE id = ?");
        $old->execute([$id]);
        $existing = $old->fetch(PDO::FETCH_ASSOC);

        if ($existing && $existing['account_type'] !== $type) {
            $txn = $pdo->prepare(
                "SELECT COUNT(*) FROM journal_lines jl
                 JOIN journal_entries je ON jl.journal_entry_id = je.id
                 WHERE jl.account_id = ? AND je.status = 'posted'"
            );
            $txn->execute([$id]);
            if ((int)$txn->fetchColumn() > 0) {
                http_response_code(409);
                return ['status' => 'error', 'message' => 'Cannot change account type — posted transactions exist.'];
            }
        }

        $pdo->prepare(
            "UPDATE chart_of_accounts SET code = ?, name = ?, account_type = ?,
             normal_balance = ?, parent_id = ?, opening_balance = ?, is_header = ?, is_system = ?
             WHERE id = ?"
        )->execute([$code, $name, $type, $normal, $parent, $opening, $is_header, $is_system, $id]);
    } else {
        $pdo->prepare(
            "INSERT INTO chart_of_accounts (code, name, account_type, normal_balance, parent_id,
             opening_balance, is_header, is_system)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([$code, $name, $type, $normal, $parent, $opening, $is_header, $is_system]);
        $id = (int)$pdo->lastInsertId();
    }

    log_action($pdo, $user_id, 'COA_SAVE', "Saved account: {$code} - {$name}");
    return ['status' => 'success', 'message' => 'Account saved.', 'id' => (int)$id];
}

/**
 * Delete a COA account.
 */
function handle_delete_account(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);

    $acc = $pdo->prepare("SELECT code, name, is_system FROM chart_of_accounts WHERE id = ?");
    $acc->execute([$id]);
    $account = $acc->fetch(PDO::FETCH_ASSOC);
    if (!$account) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Account not found.'];
    }
    if ((int)$account['is_system']) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'System accounts cannot be deleted.'];
    }

    // Check for child accounts
    $children = $pdo->prepare("SELECT COUNT(*) FROM chart_of_accounts WHERE parent_id = ?");
    $children->execute([$id]);
    if ((int)$children->fetchColumn() > 0) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot delete: account has child accounts.'];
    }

    // Check for transactions
    $txn = $pdo->prepare(
        "SELECT COUNT(*) FROM journal_lines jl
         JOIN journal_entries je ON jl.journal_entry_id = je.id
         WHERE jl.account_id = ? AND je.status = 'posted'"
    );
    $txn->execute([$id]);
    if ((int)$txn->fetchColumn() > 0) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot delete: account has posted transactions.'];
    }

    $pdo->prepare("DELETE FROM chart_of_accounts WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'COA_DELETE', "Deleted account: {$account['code']} - {$account['name']}");
    return ['status' => 'success', 'message' => 'Account deleted.'];
}
