<?php
declare(strict_types=1);

/**
 * Financial Reports: P&L, Balance Sheet, Cash Flow, Aging, Daily Expenses.
 *
 * Balance helpers and COA lookups are in calculations.php (loaded at boot).
 */

/**
 * Profit & Loss statement for a date range.
 */
function handle_get_profit_loss(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $date_from = $data['date_from'] ?? $_GET['date_from'] ?? date('Y-01-01');
    $date_to   = $data['date_to']   ?? $_GET['date_to']   ?? date('Y-m-d');

    $accounts = $pdo->query(
        "SELECT * FROM chart_of_accounts
         WHERE account_type IN ('revenue', 'expense') AND is_header = 0
         ORDER BY code"
    )->fetchAll(PDO::FETCH_ASSOC);

    $revenue_items  = [];
    $expense_items  = [];
    $total_revenue  = '0.00';
    $total_expenses = '0.00';

    foreach ($accounts as $acc) {
        $normal = $acc['normal_balance'] ?? 'debit';
        $balance = compute_account_balance_for_range(
            $pdo, (int)$acc['id'], $normal, '0.00', $date_from,
            (new \DateTime($date_to))->modify('+1 day')->format('Y-m-d')
        );

        $item = [
            'account_id' => $acc['id'],
            'code'       => $acc['code'],
            'name'       => $acc['name'],
            'balance'    => $balance,
        ];

        if ($acc['account_type'] === 'revenue') {
            $revenue_items[] = $item;
            $total_revenue = bcadd($total_revenue, $balance, 2);
        } else {
            $expense_items[] = $item;
            $total_expenses = bcadd($total_expenses, $balance, 2);
        }
    }

    $net_income = bcsub($total_revenue, $total_expenses, 2);

    return [
        'status'         => 'success',
        'revenue'        => $revenue_items,
        'expenses'       => $expense_items,
        'total_revenue'  => $total_revenue,
        'total_expenses' => $total_expenses,
        'net_income'     => $net_income,
        'date_from'      => $date_from,
        'date_to'        => $date_to,
    ];
}

/**
 * Balance Sheet as-of a date.
 */
function handle_get_balance_sheet(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $as_of = $data['as_of_date'] ?? $_GET['as_of_date'] ?? date('Y-m-d');

    $accounts = $pdo->query(
        "SELECT * FROM chart_of_accounts WHERE is_header = 0 ORDER BY code"
    )->fetchAll(PDO::FETCH_ASSOC);

    $assets      = [];
    $liabilities = [];
    $equity      = [];
    $total_a = '0.00';
    $total_l = '0.00';
    $total_e = '0.00';

    $revenue_total = '0.00';
    $expense_total = '0.00';

    foreach ($accounts as $acc) {
        $normal  = $acc['normal_balance'] ?? 'debit';
        $opening = (string)($acc['opening_balance'] ?? '0.00');
        $type    = strtolower($acc['account_type'] ?? '');

        if (in_array($type, ['revenue', 'expense'], true)) {
            $fy_start = date('Y-01-01');
            $balance = compute_account_balance_for_range(
                $pdo, (int)$acc['id'], $normal, '0.00', $fy_start,
                (new \DateTime($as_of))->modify('+1 day')->format('Y-m-d')
            );
            if ($type === 'revenue') {
                $revenue_total = bcadd($revenue_total, $balance, 2);
            } else {
                $expense_total = bcadd($expense_total, $balance, 2);
            }
            continue;
        }

        $balance = compute_account_balance_as_of($pdo, (int)$acc['id'], $normal, $opening, $as_of);

        $item = [
            'account_id' => $acc['id'],
            'code'       => $acc['code'],
            'name'       => $acc['name'],
            'balance'    => $balance,
        ];

        if ($type === 'asset') {
            $assets[] = $item;
            $total_a = bcadd($total_a, $balance, 2);
        } elseif ($type === 'liability') {
            $liabilities[] = $item;
            $total_l = bcadd($total_l, $balance, 2);
        } elseif ($type === 'equity') {
            $equity[] = $item;
            $total_e = bcadd($total_e, $balance, 2);
        }
    }

    $net_income       = bcsub($revenue_total, $expense_total, 2);
    $total_equity_inc = bcadd($total_e, $net_income, 2);
    $total_l_and_e    = bcadd($total_l, $total_equity_inc, 2);

    return [
        'status'                       => 'success',
        'assets'                       => $assets,
        'liabilities'                  => $liabilities,
        'equity'                       => $equity,
        'total_assets'                 => $total_a,
        'total_liabilities'            => $total_l,
        'total_equity'                 => $total_e,
        'net_income'                   => $net_income,
        'total_equity_with_income'     => $total_equity_inc,
        'total_liabilities_and_equity' => $total_l_and_e,
        'is_balanced'                  => bccomp($total_a, $total_l_and_e, 2) === 0,
        'as_of_date'                   => $as_of,
    ];
}

/**
 * Cash Flow statement for a date range.
 */
function handle_get_cash_flow(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $date_from = $data['date_from'] ?? $_GET['date_from'] ?? date('Y-01-01');
    $date_to   = $data['date_to']   ?? $_GET['date_to']   ?? date('Y-m-d');
    $next_day  = (new \DateTime($date_to))->modify('+1 day')->format('Y-m-d');

    $cash_codes = ['1100', '1200'];
    $cash_ids   = [];
    foreach ($cash_codes as $cc) {
        $cid = get_coa_account_id_by_code($pdo, $cc);
        if ($cid) {
            $cash_ids[] = $cid;
        }
    }

    if (empty($cash_ids)) {
        return ['status' => 'success', 'data' => [], 'message' => 'No cash accounts found.'];
    }

    $placeholders = implode(',', array_fill(0, count($cash_ids), '?'));

    // Beginning cash balance
    $beginning = '0.00';
    foreach ($cash_ids as $cid) {
        $acc = $pdo->prepare("SELECT normal_balance, opening_balance FROM chart_of_accounts WHERE id = ?");
        $acc->execute([$cid]);
        $a = $acc->fetch(PDO::FETCH_ASSOC);
        if ($a) {
            $bal = compute_account_balance_for_range(
                $pdo, $cid, $a['normal_balance'], (string)($a['opening_balance'] ?? '0.00'), null, $date_from
            );
            $beginning = bcadd($beginning, $bal, 2);
        }
    }

    $stmt = $pdo->prepare("
        SELECT je.source_type,
               SUM(jl.debit) AS total_in,
               SUM(jl.credit) AS total_out
        FROM journal_lines jl
        JOIN journal_entries je ON jl.journal_entry_id = je.id
        WHERE jl.account_id IN ({$placeholders})
          AND je.status = 'posted'
          AND je.entry_date >= ? AND je.entry_date < ?
        GROUP BY je.source_type
    ");
    $stmt->execute(array_merge($cash_ids, [$date_from, $next_day]));
    $flows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $operating = '0.00';
    $investing = '0.00';
    $financing = '0.00';
    $details   = [];

    $investing_types = ['asset_purchase', 'asset_sale'];
    $financing_types = ['loan', 'equity', 'dividend'];

    foreach ($flows as $f) {
        $net    = bcsub((string)$f['total_in'], (string)$f['total_out'], 2);
        $source = $f['source_type'] ?? 'other';

        $details[] = [
            'source_type' => $source,
            'inflow'      => (string)$f['total_in'],
            'outflow'     => (string)$f['total_out'],
            'net'         => $net,
        ];

        if (in_array($source, $investing_types, true)) {
            $investing = bcadd($investing, $net, 2);
        } elseif (in_array($source, $financing_types, true)) {
            $financing = bcadd($financing, $net, 2);
        } else {
            $operating = bcadd($operating, $net, 2);
        }
    }

    $net_change  = bcadd(bcadd($operating, $investing, 2), $financing, 2);
    $ending_cash = bcadd($beginning, $net_change, 2);

    return [
        'status'         => 'success',
        'beginning_cash' => $beginning,
        'operating'      => $operating,
        'investing'      => $investing,
        'financing'      => $financing,
        'net_change'     => $net_change,
        'ending_cash'    => $ending_cash,
        'details'        => $details,
        'date_from'      => $date_from,
        'date_to'        => $date_to,
    ];
}

/**
 * A/R Aging report with 30/60/90/120+ day buckets per property.
 */
function handle_get_aging_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $as_of    = $data['as_of_date'] ?? $_GET['as_of_date'] ?? date('Y-m-d');
    $as_of_dt = new \DateTime($as_of);

    $props = $pdo->query("
        SELECT p.id, p.block, p.lot, o.first_name, o.last_name
        FROM properties p
        LEFT JOIN owners o ON p.owner_id = o.id
        WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
          AND p.consolidated_with_id IS NULL
        ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
    ")->fetchAll(PDO::FETCH_ASSOC);

    $arrears_stmt = $pdo->prepare("
        SELECT month, year, amount FROM arrears
        WHERE property_id = ? AND status != 'voided'
          AND (year < ? OR (year = ? AND month <= ?))
        ORDER BY year, month
    ");
    $pay_stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0) FROM payments
        WHERE property_id = ? AND LOWER(payment_type) IN ('monthly_dues','monthly dues')
          AND payment_date <= ?
    ");

    $rows    = [];
    $summary = [
        'current' => '0.00', 'd30' => '0.00', 'd60' => '0.00',
        'd90' => '0.00', 'd120' => '0.00', 'total' => '0.00',
    ];

    foreach ($props as $p) {
        $pid = (int)$p['id'];

        $arrears_stmt->execute([$pid, $as_of_dt->format('Y'), $as_of_dt->format('Y'), $as_of_dt->format('n')]);
        $prop_arrears = $arrears_stmt->fetchAll(PDO::FETCH_ASSOC);

        $pay_stmt->execute([$pid, $as_of]);
        $total_paid = (string)$pay_stmt->fetchColumn();

        $credit  = $total_paid;
        $buckets = [
            'current' => '0.00', 'd30' => '0.00', 'd60' => '0.00',
            'd90' => '0.00', 'd120' => '0.00',
        ];

        foreach ($prop_arrears as $a) {
            $amt = (string)$a['amount'];
            if (bccomp($credit, $amt, 2) >= 0) {
                $credit = bcsub($credit, $amt, 2);
                continue;
            }
            $unpaid = bcsub($amt, $credit, 2);
            $credit = '0.00';

            $arrear_date = new \DateTime("{$a['year']}-{$a['month']}-01");
            $arrear_date->modify('last day of this month');
            $age = (int)$as_of_dt->diff($arrear_date)->days;

            if ($age <= 30) {
                $buckets['current'] = bcadd($buckets['current'], $unpaid, 2);
            } elseif ($age <= 60) {
                $buckets['d30'] = bcadd($buckets['d30'], $unpaid, 2);
            } elseif ($age <= 90) {
                $buckets['d60'] = bcadd($buckets['d60'], $unpaid, 2);
            } elseif ($age <= 120) {
                $buckets['d90'] = bcadd($buckets['d90'], $unpaid, 2);
            } else {
                $buckets['d120'] = bcadd($buckets['d120'], $unpaid, 2);
            }
        }

        $row_total = bcadd(
            bcadd(bcadd(bcadd($buckets['current'], $buckets['d30'], 2), $buckets['d60'], 2), $buckets['d90'], 2),
            $buckets['d120'],
            2
        );

        if (bccomp($row_total, '0', 2) > 0) {
            $rows[] = array_merge([
                'property_id' => $pid,
                'block'       => $p['block'],
                'lot'         => $p['lot'],
                'owner_name'  => trim($p['first_name'] . ' ' . $p['last_name']),
                'total'       => $row_total,
            ], $buckets);

            foreach ($buckets as $k => $v) {
                $summary[$k] = bcadd($summary[$k], $v, 2);
            }
            $summary['total'] = bcadd($summary['total'], $row_total, 2);
        }
    }

    return [
        'status'     => 'success',
        'data'       => $rows,
        'summary'    => $summary,
        'as_of_date' => $as_of,
    ];
}

/**
 * Daily expense aggregation for a month.
 */
function handle_get_daily_expenses(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $month = (int)($data['month'] ?? $_GET['month'] ?? date('n'));
    $year  = (int)($data['year']  ?? $_GET['year']  ?? date('Y'));

    $stmt = $pdo->prepare("
        SELECT e.*, ec.name AS category_name
        FROM expenses e
        LEFT JOIN expense_categories ec ON e.category_id = ec.id
        WHERE MONTH(e.expense_date) = ? AND YEAR(e.expense_date) = ?
          AND (e.status IS NULL OR e.status != 'voided')
        ORDER BY e.expense_date, e.id
    ");
    $stmt->execute([$month, $year]);
    $expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $by_date     = [];
    $by_category = [];
    $total       = '0.00';

    foreach ($expenses as $e) {
        $date = $e['expense_date'];
        $cat  = $e['category_name'] ?? 'Uncategorized';
        $amt  = (string)$e['amount'];

        $by_date[$date]    = bcadd($by_date[$date] ?? '0.00', $amt, 2);
        $by_category[$cat] = bcadd($by_category[$cat] ?? '0.00', $amt, 2);
        $total             = bcadd($total, $amt, 2);
    }

    return [
        'status'          => 'success',
        'data'            => $expenses,
        'daily_totals'    => $by_date,
        'category_totals' => $by_category,
        'grand_total'     => $total,
        'month'           => $month,
        'year'            => $year,
    ];
}
