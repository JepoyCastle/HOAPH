<?php
declare(strict_types=1);

/**
 * Reports Module
 *
 * Handles: Various report types (collections, expenses, delinquents, good_standing,
 * delinquency_aging, budget_vs_actual, monthly_income, daily_income) and audit log.
 */

// ── Get Reports ──────────────────────────────────────────────────────────────

function handle_get_reports(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $report_type = $data['report_type'] ?? '';
    $start_date  = $data['start_date'] ?? null;
    $end_date    = $data['end_date'] ?? null;
    $params      = [];
    $sql         = '';
    $date_column = '';

    if ($report_type === 'collections') {
        $sql = "SELECT p.payment_date, p.or_number, p.receipt_type, p.payment_type, p.amount,
                       pr.block, pr.lot, o.first_name, o.last_name,
                       CONCAT(u.first_name, ' ', u.last_name) AS processed_by
                FROM payments p
                JOIN properties pr ON p.property_id = pr.id
                LEFT JOIN owners o ON pr.owner_id = o.id
                JOIN users u ON p.processed_by_user_id = u.id";
        $date_column = 'p.payment_date';

    } elseif ($report_type === 'expenses') {
        $sql = "SELECT e.expense_date, e.category, e.description, e.vendor, e.amount
                FROM expenses e WHERE e.status = 'active'";
        $date_column = 'e.expense_date';

    } elseif ($report_type === 'delinquents') {
        $sql = "SELECT p.block, p.lot, o.first_name, o.last_name,
                       (SELECT COUNT(*) FROM arrears WHERE property_id = p.id AND status = 'unpaid') AS unpaid_months
                FROM properties p
                JOIN owners o ON p.owner_id = o.id
                WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
                  AND p.consolidated_with_id IS NULL
                GROUP BY p.id, p.block, p.lot, o.first_name, o.last_name
                HAVING unpaid_months >= 4
                  AND ((SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                      - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = p.id
                         AND LOWER(payment_type) IN ('monthly_dues','monthly dues'))) > 0.01
                ORDER BY p.block, p.lot";

    } elseif ($report_type === 'good_standing') {
        $sql = "SELECT p.block, p.lot, o.first_name, o.last_name
                FROM properties p
                JOIN owners o ON p.owner_id = o.id
                WHERE p.owner_id IS NOT NULL AND p.owner_id != 1
                  AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
                  AND p.consolidated_with_id IS NULL
                  AND p.buyers_acceptance_date IS NOT NULL
                  AND p.buyers_acceptance_date != '0000-00-00'
                  AND p.membership_fee_paid = 1
                GROUP BY p.id, p.block, p.lot, o.first_name, o.last_name
                HAVING (SELECT COUNT(*) FROM arrears WHERE property_id = p.id AND status = 'unpaid') < 4
                    OR ((SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                       - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = p.id
                          AND LOWER(payment_type) IN ('monthly_dues','monthly dues'))) <= 0.01
                ORDER BY p.block, p.lot";

    } elseif ($report_type === 'delinquency_aging') {
        $sql = "SELECT
                    p.block, p.lot, o.first_name, o.last_name,
                    SUM(CASE WHEN DATEDIFF(CURDATE(), CONCAT(a.year, '-', a.month, '-01')) BETWEEN 1 AND 30
                             AND a.status = 'unpaid' THEN a.amount ELSE 0 END) AS `1-30 Days`,
                    SUM(CASE WHEN DATEDIFF(CURDATE(), CONCAT(a.year, '-', a.month, '-01')) BETWEEN 31 AND 60
                             AND a.status = 'unpaid' THEN a.amount ELSE 0 END) AS `31-60 Days`,
                    SUM(CASE WHEN DATEDIFF(CURDATE(), CONCAT(a.year, '-', a.month, '-01')) BETWEEN 61 AND 90
                             AND a.status = 'unpaid' THEN a.amount ELSE 0 END) AS `61-90 Days`,
                    SUM(CASE WHEN DATEDIFF(CURDATE(), CONCAT(a.year, '-', a.month, '-01')) > 90
                             AND a.status = 'unpaid' THEN a.amount ELSE 0 END) AS `90+ Days`,
                    (SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                    - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = p.id
                       AND LOWER(payment_type) IN ('monthly_dues','monthly dues')) AS total_due
                FROM arrears a
                JOIN properties p ON a.property_id = p.id
                LEFT JOIN owners o ON p.owner_id = o.id
                WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
                  AND p.consolidated_with_id IS NULL
                GROUP BY p.id, p.block, p.lot, o.first_name, o.last_name
                HAVING total_due > 0
                ORDER BY total_due DESC";

    } elseif ($report_type === 'budget_vs_actual') {
        $year = $data['year'] ?? date('Y');
        $params[] = $year;
        $params[] = $year;
        $sql = "SELECT b.category, b.budgeted_amount,
                       COALESCE(e.actual_amount, 0) AS actual_amount
                FROM budget b
                LEFT JOIN (
                    SELECT category, SUM(amount) AS actual_amount
                    FROM expenses WHERE YEAR(expense_date) = ? AND status = 'active'
                    GROUP BY category
                ) e ON b.category = e.category
                WHERE b.year = ?";

    } elseif ($report_type === 'monthly_income') {
        $year = (int)($data['year'] ?? date('Y'));
        $stmt = $pdo->prepare(
            "SELECT MONTH(p.payment_date) AS month_num,
                    MONTHNAME(p.payment_date) AS month_name,
                    p.payment_type,
                    COUNT(*) AS transaction_count,
                    SUM(p.amount) AS total_amount
             FROM payments p
             WHERE YEAR(p.payment_date) = ?
             GROUP BY MONTH(p.payment_date), MONTHNAME(p.payment_date), p.payment_type
             ORDER BY month_num, p.payment_type"
        );
        $stmt->execute([$year]);
        $raw = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = [
                'month_num'         => $m,
                'month_name'        => date('F', mktime(0, 0, 0, $m, 1)),
                'total_amount'      => 0.0,
                'transaction_count' => 0,
                'breakdown'         => [],
            ];
        }
        foreach ($raw as $r) {
            $m = (int)$r['month_num'];
            $months[$m]['total_amount']      += (float)$r['total_amount'];
            $months[$m]['transaction_count'] += (int)$r['transaction_count'];
            $months[$m]['breakdown'][] = [
                'payment_type' => $r['payment_type'],
                'count'        => (int)$r['transaction_count'],
                'amount'       => (float)$r['total_amount'],
            ];
        }

        $grand_total = array_sum(array_column($months, 'total_amount'));
        return ['status' => 'success', 'data' => array_values($months), 'summary' => [
            'year'        => $year,
            'grand_total' => $grand_total,
            'avg_monthly' => round($grand_total / 12, 2),
        ]];

    } elseif ($report_type === 'daily_income') {
        $start = $data['start_date'] ?? date('Y-m-01');
        $end   = $data['end_date'] ?? date('Y-m-d');
        $stmt = $pdo->prepare(
            "SELECT p.payment_date, p.payment_type,
                    COUNT(*) AS transaction_count,
                    SUM(p.amount) AS total_amount
             FROM payments p
             WHERE p.payment_date BETWEEN ? AND ?
             GROUP BY p.payment_date, p.payment_type
             ORDER BY p.payment_date DESC, p.payment_type"
        );
        $stmt->execute([$start, $end]);
        $raw = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $days = [];
        foreach ($raw as $r) {
            $d = $r['payment_date'];
            if (!isset($days[$d])) {
                $days[$d] = [
                    'payment_date'      => $d,
                    'day_name'          => date('l', strtotime($d)),
                    'total_amount'      => 0.0,
                    'transaction_count' => 0,
                    'breakdown'         => [],
                ];
            }
            $days[$d]['total_amount']      += (float)$r['total_amount'];
            $days[$d]['transaction_count'] += (int)$r['transaction_count'];
            $days[$d]['breakdown'][] = [
                'payment_type' => $r['payment_type'],
                'count'        => (int)$r['transaction_count'],
                'amount'       => (float)$r['total_amount'],
            ];
        }

        $grand_total = array_sum(array_column($days, 'total_amount'));
        $total_txns  = array_sum(array_column($days, 'transaction_count'));
        return ['status' => 'success', 'data' => array_values($days), 'summary' => [
            'grand_total'        => $grand_total,
            'total_transactions' => $total_txns,
            'days_with_income'   => count($days),
            'avg_daily'          => count($days) > 0 ? round($grand_total / count($days), 2) : 0,
        ]];

    } else {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid report type specified.'];
    }

    // Date filtering for collections / expenses
    if (!empty($date_column)) {
        $base_condition = ($report_type === 'expenses') ? "e.status = 'active'" : '1=1';
        $where_clauses = [$base_condition];
        if ($start_date) {
            $where_clauses[] = "{$date_column} >= ?";
            $params[] = $start_date;
        }
        if ($end_date) {
            $where_clauses[] = "{$date_column} <= ?";
            $params[] = $end_date;
        }
        $sql = str_replace(" WHERE {$base_condition}", '', $sql);
        $sql .= " WHERE " . implode(' AND ', $where_clauses);
        $sql .= " ORDER BY {$date_column} DESC";
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Get Audit Log ────────────────────────────────────────────────────────────

function handle_get_audit_log(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $sql = "SELECT a.*, u.username FROM audit_log a JOIN users u ON a.user_id = u.id ORDER BY a.created_at DESC";

    $limit = min((int)($_GET['limit'] ?? 500), 2000);
    $offset = max((int)($_GET['offset'] ?? 0), 0);
    $sql .= " LIMIT ? OFFSET ?";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$limit, $offset]);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}
