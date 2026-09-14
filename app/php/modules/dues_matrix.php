<?php
declare(strict_types=1);

/**
 * Dues Matrix Module
 *
 * Handles: Month-by-month payment matrix for all properties in a given year.
 * Uses the same FIFO + applied-discount algorithm as get_property_billing_balance()
 * (build_arrears_ledger), bulk-loaded for matrix performance.
 */

function handle_get_dues_matrix(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
    $block_filter = isset($_GET['block']) ? trim($_GET['block']) : '';

    // All non-consolidated properties
    $prop_sql = "SELECT p.id, p.block, p.lot, p.lot_area, p.status,
                        p.buyers_acceptance_date, p.consolidated_with_id,
                        CONCAT(COALESCE(o.first_name,''), ' ', COALESCE(o.last_name,'')) AS owner_name
                 FROM properties p
                 LEFT JOIN owners o ON p.owner_id = o.id
                 WHERE (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)";
    $prop_params = [];
    if ($block_filter !== '') {
        $prop_sql .= " AND p.block = ?";
        $prop_params[] = $block_filter;
    }
    $prop_sql .= " ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)";

    $prop_stmt = $pdo->prepare($prop_sql);
    $prop_stmt->execute($prop_params);
    $properties = $prop_stmt->fetchAll(PDO::FETCH_ASSOC);
    $prop_ids = array_column($properties, 'id');

    if (empty($prop_ids)) {
        return ['status' => 'success', 'data' => [
            'matrix' => [], 'year' => $year, 'blocks' => [], 'years' => [],
            'summary' => ['charged' => 0, 'paid' => 0, 'outstanding' => 0],
            'month_summary' => [],
        ]];
    }

    $placeholders = implode(',', array_fill(0, count($prop_ids), '?'));

    // Year arrears (for voided detection)
    $year_arr_stmt = $pdo->prepare(
        "SELECT id, property_id, month, year, amount, status
         FROM arrears WHERE property_id IN ({$placeholders}) AND year = ?
         ORDER BY property_id, month"
    );
    $year_arr_stmt->execute(array_merge($prop_ids, [$year]));
    $year_arr_by_prop = [];
    foreach ($year_arr_stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $year_arr_by_prop[$a['property_id']][] = $a;
    }

    // Full arrears history (for FIFO ledger)
    $full_arr_stmt = $pdo->prepare(
        "SELECT id, property_id, month, year, amount, status
         FROM arrears WHERE property_id IN ({$placeholders})
         ORDER BY property_id, year, month"
    );
    $full_arr_stmt->execute($prop_ids);
    $full_arr_by_prop = [];
    foreach ($full_arr_stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $full_arr_by_prop[$a['property_id']][] = $a;
    }

    // All payments
    $pay_stmt = $pdo->prepare(
        "SELECT property_id, amount, payment_date, payment_type
         FROM payments WHERE property_id IN ({$placeholders})
         ORDER BY property_id, payment_date"
    );
    $pay_stmt->execute($prop_ids);
    $pay_by_prop = [];
    foreach ($pay_stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $pay_by_prop[$p['property_id']][] = $p;
    }

    // L3 fix: bulk-fetch granted discount credits per property.
    // Only status='applied' is a real, approved credit. pending_approval (awaiting
    // an approver) and rejected (denied) must NOT reduce arrears — the old
    // "status != 'reversed'" filter wrongly pooled both as live credits.
    $disc_by_prop = [];
    try {
        $disc_stmt = $pdo->prepare(
            "SELECT property_id, discount_amount, status
             FROM discount_applications
             WHERE property_id IN ({$placeholders}) AND status = 'applied'"
        );
        $disc_stmt->execute($prop_ids);
        foreach ($disc_stmt->fetchAll(\PDO::FETCH_ASSOC) as $d) {
            $disc_by_prop[$d['property_id']][] = $d;
        }
    } catch (\Throwable $e) {
        error_log('[dues_matrix] discount_applications fetch failed: ' . $e->getMessage());
    }

    // Build matrix
    $summary_totals = ['charged' => 0.0, 'paid' => 0.0, 'outstanding' => 0.0];
    $month_summary = [];
    for ($i = 1; $i <= 12; $i++) {
        $month_summary[$i] = [
            'charged' => 0.0, 'paid' => 0.0, 'outstanding' => 0.0,
            'count_paid' => 0, 'count_partial' => 0, 'count_unpaid' => 0,
        ];
    }

    $matrix = [];
    foreach ($properties as $prop) {
        $pid = (int)$prop['id'];
        $prop_arrears   = $full_arr_by_prop[$pid] ?? [];
        $prop_payments  = $pay_by_prop[$pid] ?? [];
        $prop_discounts = $disc_by_prop[$pid] ?? [];

        // Build FIFO ledger (L3: discounts passed as credits)
        $ledger_result = build_arrears_ledger($prop_arrears, $prop_payments, $prop_discounts);

        // Index ledger rows by year-month
        $ledger_idx = [];
        foreach ($ledger_result['ledger'] as $row) {
            $ledger_idx[$row['year'] . '-' . $row['month']] = $row;
        }

        // Year-level arrears by month
        $year_arr_idx = [];
        foreach (($year_arr_by_prop[$pid] ?? []) as $ya) {
            $year_arr_idx[(int)$ya['month']] = $ya;
        }

        $months = [];
        $row_charged = 0.0;
        $row_paid = 0.0;
        $row_remaining = 0.0;

        for ($m = 1; $m <= 12; $m++) {
            $key = $year . '-' . $m;
            if (isset($ledger_idx[$key])) {
                $lr = $ledger_idx[$key];
                $months[$m] = [
                    'amount'    => round((float)$lr['amount'], 2),
                    'paid'      => round((float)$lr['amount_paid'], 2),
                    'remaining' => round((float)$lr['remaining_balance'], 2),
                    'status'    => $lr['status'],
                ];
                $summary_totals['charged']     += (float)$lr['amount'];
                $summary_totals['paid']        += (float)$lr['amount_paid'];
                $summary_totals['outstanding'] += (float)$lr['remaining_balance'];
                $month_summary[$m]['charged']     += (float)$lr['amount'];
                $month_summary[$m]['paid']        += (float)$lr['amount_paid'];
                $month_summary[$m]['outstanding'] += (float)$lr['remaining_balance'];
                if (isset($month_summary[$m]['count_' . $lr['status']])) {
                    $month_summary[$m]['count_' . $lr['status']]++;
                }
                $row_charged   += (float)$lr['amount'];
                $row_paid      += (float)$lr['amount_paid'];
                $row_remaining += (float)$lr['remaining_balance'];
            } elseif (isset($year_arr_idx[$m])) {
                $months[$m] = [
                    'amount' => 0, 'paid' => 0, 'remaining' => 0,
                    'status' => strtolower($year_arr_idx[$m]['status']),
                ];
            } else {
                $months[$m] = ['amount' => 0, 'paid' => 0, 'remaining' => 0, 'status' => 'none'];
            }
        }

        $ba = trim($prop['buyers_acceptance_date'] ?? '');
        $is_billable = ($ba !== '' && $ba !== '0000-00-00');

        $matrix[] = [
            'property_id'     => $pid,
            'block'           => $prop['block'],
            'lot'             => $prop['lot'],
            'lot_area'        => (float)$prop['lot_area'],
            'owner_name'      => trim($prop['owner_name']) ?: '(Vacant)',
            'prop_status'     => $prop['status'],
            'is_billable'     => $is_billable,
            'months'          => $months,
            'total_charged'   => round($row_charged, 2),
            'total_paid'      => round($row_paid, 2),
            'total_remaining' => round($row_remaining, 2),
            'advance_credit'  => round((float)$ledger_result['advance_credit'], 2),
        ];
    }

    $summary_totals['charged']     = round($summary_totals['charged'], 2);
    $summary_totals['paid']        = round($summary_totals['paid'], 2);
    $summary_totals['outstanding'] = round($summary_totals['outstanding'], 2);

    // Distinct blocks and available years for filters
    $blocks = $pdo->query(
        "SELECT DISTINCT block FROM properties
         WHERE (consolidated_with_id IS NULL OR consolidated_with_id = 0)
         ORDER BY CAST(block AS UNSIGNED)"
    )->fetchAll(PDO::FETCH_COLUMN);

    $years = $pdo->query("SELECT DISTINCT year FROM arrears ORDER BY year DESC")->fetchAll(PDO::FETCH_COLUMN);

    return ['status' => 'success', 'data' => [
        'matrix'        => $matrix,
        'year'          => $year,
        'blocks'        => $blocks,
        'years'         => $years,
        'summary'       => $summary_totals,
        'month_summary' => $month_summary,
    ]];
}
