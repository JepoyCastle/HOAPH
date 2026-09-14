<?php
declare(strict_types=1);

/**
 * Budget module.
 *
 * CRUD for annual budget items by category.
 */

/**
 * Get budget items for a specific year.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_budgets(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $year = (int)($_GET['year'] ?? date('Y'));

    $stmt = $pdo->prepare("SELECT * FROM budget WHERE year = ? ORDER BY category ASC");
    $stmt->execute([$year]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert/upsert) a budget item.
 *
 * @return array{status: string, message: string}
 */
function handle_save_budget(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $amount = str_replace(',', '', (string)($data['budgeted_amount'] ?? '0'));

    if (empty($data['year']) || empty($data['category']) || $amount === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Year, Category, and Budgeted Amount are required.'];
    }
    if (!is_numeric($amount) || (float)$amount <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Budgeted Amount must be a positive number.'];
    }

    $id = $data['id'] ?? null;

    $params = [
        ':year'             => (int)$data['year'],
        ':category'         => $data['category'],
        ':budgeted_amount'  => $amount,
    ];

    if ($id) {
        $sql = "UPDATE budget SET year = :year, category = :category, budgeted_amount = :budgeted_amount WHERE id = :id";
        $params[':id'] = (int)$id;
        try {
            $pdo->prepare($sql)->execute($params);
        } catch (PDOException $e) {
            // UNIQUE KEY year_category(year, category) collision -> clean validation error instead of a 500
            if ((int)$e->errorInfo[1] === 1062) {
                http_response_code(400);
                return ['status' => 'error', 'message' => 'That category already exists for this year.'];
            }
            throw $e;
        }
        $budgetId = (int)$id;
    } else {
        // Upsert: if year+category already exists, update the amount
        $sql = "INSERT INTO budget (year, category, budgeted_amount) VALUES (:year, :category, :budgeted_amount)
                ON DUPLICATE KEY UPDATE budgeted_amount = VALUES(budgeted_amount)";
        $pdo->prepare($sql)->execute($params);
        $inserted = (int)$pdo->lastInsertId();
        if ($inserted === 0) {
            $existing = $pdo->prepare("SELECT id FROM budget WHERE year = ? AND category = ?");
            $existing->execute([(int)$data['year'], $data['category']]);
            $inserted = (int)$existing->fetchColumn();
        }
        $budgetId = $inserted;
    }

    log_action($pdo, $user_id, 'BUDGET_SAVE', "Saved budget item for {$data['category']} ({$data['year']})");

    return ['status' => 'success', 'message' => 'Budget item saved.'];
}

/**
 * Delete a budget item.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_budget(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Budget ID required.'];
    }

    $pdo->prepare("DELETE FROM budget WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'BUDGET_DELETE', "Deleted budget item ID: {$id}");

    return ['status' => 'success', 'message' => 'Budget item deleted.'];
}
