<?php
declare(strict_types=1);

/**
 * Fund Transfer handlers.
 *
 * Uses create_auto_journal_entry() from calculations.php (loaded at boot).
 */

/**
 * List fund transfers (journal entries with source_type = 'transfer').
 */
function handle_get_fund_transfers(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query("
        SELECT je.*, u.first_name AS created_by_first, u.last_name AS created_by_last
        FROM journal_entries je
        LEFT JOIN users u ON je.created_by = u.id
        WHERE je.source_type = 'transfer' AND je.status = 'posted'
        ORDER BY je.entry_date DESC, je.id DESC
    ");
    $transfers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $line_stmt = $pdo->prepare(
        "SELECT jl.*, c.code AS account_code, c.name AS account_name
         FROM journal_lines jl
         LEFT JOIN chart_of_accounts c ON jl.account_id = c.id
         WHERE jl.journal_entry_id = ? ORDER BY jl.id"
    );
    foreach ($transfers as &$t) {
        $line_stmt->execute([$t['id']]);
        $t['lines'] = $line_stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    unset($t);

    return ['status' => 'success', 'data' => $transfers];
}

/**
 * Create a fund transfer between two COA accounts.
 */
function handle_save_fund_transfer(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $from_id = (int)($data['from_account_id'] ?? 0);
    $to_id   = (int)($data['to_account_id'] ?? 0);
    $amount  = (string)($data['amount'] ?? '0');
    $date    = $data['transfer_date'] ?? date('Y-m-d');
    $desc    = trim($data['description'] ?? '');

    if (!$from_id || !$to_id || $from_id === $to_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Two different accounts are required.'];
    }
    if (bccomp($amount, '0.01', 2) < 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Amount must be greater than zero.'];
    }

    $from_acc = $pdo->prepare("SELECT code, name FROM chart_of_accounts WHERE id = ?");
    $from_acc->execute([$from_id]);
    $from = $from_acc->fetch(PDO::FETCH_ASSOC);
    $to_acc = $pdo->prepare("SELECT code, name FROM chart_of_accounts WHERE id = ?");
    $to_acc->execute([$to_id]);
    $to = $to_acc->fetch(PDO::FETCH_ASSOC);

    if (!$from || !$to) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'One or both accounts not found.'];
    }

    if (empty($desc)) {
        $desc = "Fund Transfer: {$from['name']} → {$to['name']}";
    }

    $lines = [
        ['account_id' => $to_id,   'debit' => $amount, 'credit' => '0.00', 'description' => $desc],
        ['account_id' => $from_id, 'debit' => '0.00',  'credit' => $amount, 'description' => $desc],
    ];

    $je_id = create_auto_journal_entry($pdo, 'transfer', 0, $date, $desc, null, $lines, $user_id);
    if (!$je_id) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to create transfer journal entry.'];
    }

    log_action($pdo, $user_id, 'FUND_TRANSFER', "Transfer ₱{$amount} from {$from['code']} to {$to['code']}");
    return ['status' => 'success', 'message' => 'Fund transfer recorded.', 'je_id' => $je_id];
}
