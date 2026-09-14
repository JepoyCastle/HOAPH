<?php
declare(strict_types=1);

/**
 * Expenses module.
 *
 * CRUD for HOA operating expenses with auto-journal entry integration.
 */

/**
 * Get expenses filtered by year and optionally month.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_expenses(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $year  = (int)($_GET['year'] ?? date('Y'));
    $month = $_GET['month'] ?? null;

    $sql    = "SELECT e.*, u.username AS created_by
               FROM expenses e
               LEFT JOIN users u ON e.created_by_user_id = u.id
               WHERE e.expense_date >= ? AND e.expense_date < ?";
    if (!empty($month) && $month !== 'all') {
        [$rangeStart, $rangeEnd] = hoa_month_range($year, (int)$month);
    } else {
        [$rangeStart, $rangeEnd] = hoa_year_range($year);
    }
    $params = [$rangeStart, $rangeEnd];

    $sql .= ' ORDER BY e.expense_date DESC LIMIT 1000';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert or update) an expense.
 *
 * Validates date is not in the future. Integrates with the
 * auto-journal system (reverses old JE on edit, creates new).
 *
 * @return array{status: string, message: string}
 */
function handle_save_expense(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $amount = str_replace(',', '', (string)($data['amount'] ?? '0'));

    if (empty($data['expense_date']) || empty($data['category']) || $amount === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Date, Category, and Amount are required fields.'];
    }
    if (!is_numeric($amount) || (float)$amount <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Amount must be a positive number.'];
    }
    try {
        if (new \DateTime($data['expense_date']) > new \DateTime('now')) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Expense date cannot be in the future.'];
        }
    } catch (\Exception $e) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid date format.'];
    }

    // mod_expenses_require_receipt — server enforces a non-empty receipt
    // number (or attached receipt file reference) on new expense entries.
    if (get_setting($pdo, 'mod_expenses_require_receipt') === '1') {
        $rcptNum = trim((string)($data['receipt_number'] ?? ''));
        $rcptAtt = trim((string)($data['receipt_attached'] ?? ''));
        if ($rcptNum === '' && $rcptAtt === '') {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => 'Receipt is required by HOA policy. Provide a receipt number or attach a scanned receipt before saving.',
            ];
        }
    }

    $id = $data['id'] ?? null;

    $params = [
        ':expense_date'   => $data['expense_date'],
        ':category'       => $data['category'],
        ':amount'         => $amount,
        ':description'    => !empty($data['description']) ? $data['description'] : null,
        ':vendor'         => !empty($data['vendor']) ? $data['vendor'] : null,
        ':receipt_number' => !empty($data['receipt_number']) ? $data['receipt_number'] : null,
    ];

    // Fetch old JE for reversal on edit
    $oldJeId = null;
    if ($id) {
        try {
            $stmt = $pdo->prepare("SELECT journal_entry_id FROM expenses WHERE id = ?");
            $stmt->execute([$id]);
            $oldJeId = $stmt->fetchColumn() ?: null;
        } catch (\Throwable $e) {
            // Column may not exist yet
        }
    }

    if ($id) {
        $params[':id'] = (int)$id;
        $sql = "UPDATE expenses SET
            expense_date = :expense_date, category = :category, amount = :amount,
            description = :description, vendor = :vendor, receipt_number = :receipt_number
            WHERE id = :id";
    } else {
        $params[':created_by_user_id'] = $user_id;
        $sql = "INSERT INTO expenses
            (expense_date, category, amount, description, vendor, receipt_number, created_by_user_id)
            VALUES (:expense_date, :category, :amount, :description, :vendor, :receipt_number, :created_by_user_id)";
    }

    $pdo->prepare($sql)->execute($params);
    $expenseId = $id ? (int)$id : (int)$pdo->lastInsertId();
    log_action($pdo, $user_id, 'EXPENSE_SAVE', "Saved expense of {$amount} for {$data['category']}");

    // Auto-journal bridge
    try {
        if ($oldJeId) {
            create_reversing_auto_journal_entry($pdo, (int)$oldJeId, $user_id);
        }
        create_expense_journal_entry(
            $pdo, $expenseId, $data['category'],
            number_format((float)$amount, 2, '.', ''),
            $data['expense_date'],
            $data['vendor'] ?? null,
            $data['description'] ?? null,
            $user_id
        );
    } catch (\Throwable $e) {
        error_log('Auto-JE (save_expense) failed: ' . $e->getMessage());
    }

    return ['status' => 'success', 'message' => 'Expense saved successfully.'];
}

/**
 * Void an expense (soft-delete) and reverse its journal entry.
 *
 * @return array{status: string, message: string}
 */
function handle_void_expense(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id     = (int)($data['id'] ?? 0);
    $reason = $data['reason'] ?? 'No reason provided.';

    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Expense ID is required.'];
    }

    // Fetch JE for reversal
    $jeId = null;
    try {
        $stmt = $pdo->prepare("SELECT journal_entry_id FROM expenses WHERE id = ?");
        $stmt->execute([$id]);
        $jeId = $stmt->fetchColumn() ?: null;
    } catch (\Throwable $e) {
        // Column may not exist yet
    }

    $pdo->prepare("UPDATE expenses SET status = 'void', notes = ? WHERE id = ?")
        ->execute([$reason, $id]);
    log_action($pdo, $user_id, 'EXPENSE_VOID', "Voided expense ID: {$id}. Reason: {$reason}");

    // Reverse linked journal entry
    try {
        if ($jeId) {
            create_reversing_auto_journal_entry($pdo, (int)$jeId, $user_id);
        }
    } catch (\Throwable $e) {
        error_log('Auto-JE reversal (void_expense) failed: ' . $e->getMessage());
    }

    return ['status' => 'success', 'message' => 'Expense has been voided.'];
}
