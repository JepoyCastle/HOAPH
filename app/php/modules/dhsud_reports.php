<?php
declare(strict_types=1);

/**
 * DHSUD Financial Reports Module
 *
 * Handles government-mandated DHSUD transparency reports:
 *   - Receipts & Disbursements
 *   - Balance Sheet
 *   - Aging Receivables
 *   - Budget vs Actuals
 *   - Annual Audit / Quarterly Summary
 *
 * All report computation is done server-side; results are stored as a
 * point-in-time JSON snapshot in dhsud_reports.report_data.
 *
 * Permitted roles: superadmin, admin, auditor (via $granted or role check).
 */

// ─── Shared permission gate ───────────────────────────────────────────────────

function _dhsud_check_access(bool $granted, string $role): ?array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'auditor'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions for DHSUD reports.'];
    }
    return null;
}

// ─── Constants ────────────────────────────────────────────────────────────────

const DHSUD_REPORT_TYPES = [
    'receipts_disbursements',
    'balance_sheet',
    'aging_receivables',
    'budget_vs_actuals',
    'annual_audit',
    'quarterly_summary',
];

const DHSUD_STATUS_TRANSITIONS = [
    'draft'     => ['generated'],
    'generated' => ['reviewed', 'draft'],
    'reviewed'  => ['submitted', 'generated'],
    'submitted' => ['archived'],
    'archived'  => [],
];

// ─── 1. Generate Report ───────────────────────────────────────────────────────

/**
 * Compute and persist a DHSUD report snapshot.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_generate_dhsud_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = _dhsud_check_access($granted, $role)) {
        return $err;
    }

    $report_type   = trim($data['report_type'] ?? '');
    $period_start  = trim($data['period_start'] ?? '');
    $period_end    = trim($data['period_end'] ?? '');
    $fiscal_year   = (int)($data['fiscal_year'] ?? 0);
    $fiscal_quarter = isset($data['fiscal_quarter']) ? (int)$data['fiscal_quarter'] : null;
    $notes         = trim($data['notes'] ?? '');

    // ── Input validation ──────────────────────────────────────────────────────
    if (!in_array($report_type, DHSUD_REPORT_TYPES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid report_type.'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $period_start) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $period_end)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'period_start and period_end must be YYYY-MM-DD.'];
    }

    if ($period_end < $period_start) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'period_end must be on or after period_start.'];
    }

    if ($fiscal_year < 2000 || $fiscal_year > 2099) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'fiscal_year must be between 2000 and 2099.'];
    }

    if ($fiscal_quarter !== null && ($fiscal_quarter < 1 || $fiscal_quarter > 4)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'fiscal_quarter must be 1–4.'];
    }

    // ── Compute report data ───────────────────────────────────────────────────
    $report_data = _dhsud_compute_report($pdo, $report_type, $period_start, $period_end, $fiscal_year);

    // ── Persist report row ────────────────────────────────────────────────────
    $pdo->prepare(
        "INSERT INTO dhsud_reports
             (report_type, period_start, period_end, fiscal_year, fiscal_quarter,
              status, generated_by, report_data, notes)
         VALUES (?, ?, ?, ?, ?, 'generated', ?, ?, ?)"
    )->execute([
        $report_type,
        $period_start,
        $period_end,
        $fiscal_year,
        $fiscal_quarter,
        $user_id,
        json_encode($report_data, JSON_UNESCAPED_UNICODE),
        $notes !== '' ? $notes : null,
    ]);
    $report_id = (int)$pdo->lastInsertId();

    // ── Persist aging snapshots for aging_receivables type ────────────────────
    if ($report_type === 'aging_receivables' && !empty($report_data['aging_rows'])) {
        $ins = $pdo->prepare(
            "INSERT INTO receivables_aging_snapshots
                 (report_id, property_id, current_amount, days_31_60, days_61_90, days_91_120, days_120_plus, total)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($report_data['aging_rows'] as $row) {
            $ins->execute([
                $report_id,
                (int)$row['property_id'],
                $row['current_amount'],
                $row['days_31_60'],
                $row['days_61_90'],
                $row['days_91_120'],
                $row['days_120_plus'],
                $row['total'],
            ]);
        }
    }

    log_action($pdo, $user_id, 'DHSUD_REPORT_GENERATE',
        "Generated {$report_type} DHSUD report #{$report_id} for {$period_start} – {$period_end}");

    return ['status' => 'success', 'message' => 'Report generated.', 'id' => $report_id];
}

// ─── 2. List Reports ──────────────────────────────────────────────────────────

/**
 * @return array{status: string, data: list<array>}
 */
function handle_get_dhsud_reports(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = _dhsud_check_access($granted, $role)) {
        return $err;
    }

    $type_filter   = $data['report_type'] ?? $_GET['report_type'] ?? null;
    $status_filter = $data['status'] ?? $_GET['status'] ?? null;
    $year_filter   = isset($data['fiscal_year']) ? (int)$data['fiscal_year']
                   : (isset($_GET['fiscal_year']) ? (int)$_GET['fiscal_year'] : null);

    $sql    = "SELECT r.*,
                      CONCAT(u.first_name, ' ', u.last_name) AS generated_by_name,
                      CONCAT(rv.first_name, ' ', rv.last_name) AS reviewed_by_name
               FROM dhsud_reports r
               JOIN users u  ON r.generated_by = u.id
               LEFT JOIN users rv ON r.reviewed_by = rv.id";
    $params = [];
    $where  = [];

    if ($type_filter !== null && in_array($type_filter, DHSUD_REPORT_TYPES, true)) {
        $where[]  = 'r.report_type = ?';
        $params[] = $type_filter;
    }

    if ($status_filter !== null &&
        in_array($status_filter, ['draft','generated','reviewed','submitted','archived'], true)) {
        $where[]  = 'r.status = ?';
        $params[] = $status_filter;
    }

    if ($year_filter !== null && $year_filter >= 2000) {
        $where[]  = 'r.fiscal_year = ?';
        $params[] = $year_filter;
    }

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY r.created_at DESC LIMIT 200';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Strip the bulky report_data from the list view; detail endpoint returns it.
    foreach ($rows as &$row) {
        unset($row['report_data']);
    }
    unset($row);

    return ['status' => 'success', 'data' => $rows];
}

// ─── 3. Report Detail ─────────────────────────────────────────────────────────

/**
 * @return array{status: string, data: array}
 */
function handle_get_dhsud_report_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = _dhsud_check_access($granted, $role)) {
        return $err;
    }

    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Report ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT r.*,
                CONCAT(u.first_name, ' ', u.last_name)   AS generated_by_name,
                CONCAT(rv.first_name, ' ', rv.last_name) AS reviewed_by_name
         FROM dhsud_reports r
         JOIN users u  ON r.generated_by = u.id
         LEFT JOIN users rv ON r.reviewed_by = rv.id
         WHERE r.id = ?"
    );
    $stmt->execute([$id]);
    $report = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$report) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Report not found.'];
    }

    // Decode stored JSON snapshot
    $report['report_data'] = json_decode($report['report_data'] ?? '{}', true) ?? [];

    // Fetch aging snapshot rows (only relevant for aging_receivables type)
    $stmt2 = $pdo->prepare(
        "SELECT ras.*, p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name
         FROM receivables_aging_snapshots ras
         JOIN properties p ON ras.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE ras.report_id = ?
         ORDER BY ras.total DESC"
    );
    $stmt2->execute([$id]);
    $report['aging_snapshots'] = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $report];
}

// ─── 4. Review Report ─────────────────────────────────────────────────────────

/**
 * Auditor/superadmin marks a generated report as reviewed.
 *
 * @return array{status: string, message: string}
 */
function handle_review_dhsud_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'auditor'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only auditors and superadmins may review reports.'];
    }

    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Report ID required.'];
    }

    $stmt = $pdo->prepare("SELECT status FROM dhsud_reports WHERE id = ?");
    $stmt->execute([$id]);
    $report = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$report) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Report not found.'];
    }

    if ($report['status'] !== 'generated') {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Cannot review a report with status '{$report['status']}'."];
    }

    $pdo->prepare(
        "UPDATE dhsud_reports SET status = 'reviewed', reviewed_by = ?, updated_at = NOW() WHERE id = ?"
    )->execute([$user_id, $id]);

    log_action($pdo, $user_id, 'DHSUD_REPORT_REVIEW', "Reviewed DHSUD report #{$id}");

    return ['status' => 'success', 'message' => 'Report marked as reviewed.'];
}

// ─── 5. Submit Report ─────────────────────────────────────────────────────────

/**
 * Admin/superadmin marks a reviewed report as formally submitted to DHSUD.
 *
 * @return array{status: string, message: string}
 */
function handle_submit_dhsud_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may submit reports to DHSUD.'];
    }

    $id    = (int)($data['id'] ?? 0);
    $notes = trim($data['notes'] ?? '');

    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Report ID required.'];
    }

    $stmt = $pdo->prepare("SELECT status FROM dhsud_reports WHERE id = ?");
    $stmt->execute([$id]);
    $report = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$report) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Report not found.'];
    }

    if ($report['status'] !== 'reviewed') {
        http_response_code(409);
        return ['status' => 'error', 'message' => "Report must be reviewed before submission. Current status: '{$report['status']}'."];
    }

    $pdo->prepare(
        "UPDATE dhsud_reports
         SET status = 'submitted', submitted_at = NOW(), notes = COALESCE(?, notes), updated_at = NOW()
         WHERE id = ?"
    )->execute([$notes !== '' ? $notes : null, $id]);

    log_action($pdo, $user_id, 'DHSUD_REPORT_SUBMIT', "Submitted DHSUD report #{$id} to DHSUD");

    return ['status' => 'success', 'message' => 'Report marked as submitted.'];
}

// ─── 6. Archive / Download Report ────────────────────────────────────────────

/**
 * Returns the file_path of a submitted report, or triggers archival.
 * PDF file generation happens client-side via the report_data JSON snapshot;
 * this endpoint provides the authoritative data for that render.
 *
 * @return array{status: string, data: array}
 */
function handle_download_dhsud_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = _dhsud_check_access($granted, $role)) {
        return $err;
    }

    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Report ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT id, report_type, fiscal_year, fiscal_quarter, period_start, period_end,
                status, report_data, file_path
         FROM dhsud_reports WHERE id = ?"
    );
    $stmt->execute([$id]);
    $report = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$report) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Report not found.'];
    }

    if (!in_array($report['status'], ['reviewed', 'submitted', 'archived'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Only reviewed or submitted reports may be downloaded.'];
    }

    $report['report_data'] = json_decode($report['report_data'] ?? '{}', true) ?? [];

    log_action($pdo, $user_id, 'DHSUD_REPORT_DOWNLOAD', "Downloaded DHSUD report #{$id}");

    return ['status' => 'success', 'data' => $report];
}

// ─── 7. Get COA → DHSUD Mapping ──────────────────────────────────────────────

/**
 * Return all COA accounts that have a dhsud_category assigned,
 * plus unmapped accounts (dhsud_category IS NULL) so the UI can map them.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_dhsud_coa_mapping(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = _dhsud_check_access($granted, $role)) {
        return $err;
    }

    $stmt = $pdo->query(
        "SELECT id, code, name, account_type, dhsud_category, dhsud_line_item
         FROM chart_of_accounts
         ORDER BY code"
    );
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $rows];
}

// ─── 8. Update COA → DHSUD Mapping ───────────────────────────────────────────

/**
 * Set dhsud_category / dhsud_line_item for one or more COA accounts.
 *
 * Expects: $data['mappings'] = [['id' => int, 'dhsud_category' => string, 'dhsud_line_item' => string], ...]
 *
 * @return array{status: string, message: string}
 */
function handle_update_dhsud_coa_mapping(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may update COA DHSUD mappings.'];
    }

    $mappings = $data['mappings'] ?? [];
    if (!is_array($mappings) || empty($mappings)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'mappings array is required.'];
    }

    $allowed_categories = [
        // Revenue
        'association_dues', 'penalties_interest', 'facility_income', 'other_income',
        // Expense
        'salaries_wages', 'utilities', 'maintenance_repairs', 'security', 'insurance',
        'administrative', 'depreciation', 'other_expenses', 'capital_expenditure',
        // Assets
        'cash_and_equivalents', 'receivables', 'other_assets',
        // Liabilities
        'current_liabilities', 'long_term_liabilities',
        // Equity
        'members_equity', 'reserves',
        '', // allow clearing
    ];

    $stmt = $pdo->prepare(
        "UPDATE chart_of_accounts
         SET dhsud_category = ?, dhsud_line_item = ?, updated_at = NOW()
         WHERE id = ?"
    );

    $updated = 0;
    foreach ($mappings as $map) {
        $coa_id   = (int)($map['id'] ?? 0);
        $category = trim((string)($map['dhsud_category'] ?? ''));
        $line     = trim((string)($map['dhsud_line_item'] ?? ''));

        if (!$coa_id) {
            continue;
        }
        if ($category !== '' && !in_array($category, $allowed_categories, true)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => "Invalid dhsud_category: '{$category}'."];
        }

        $stmt->execute([
            $category !== '' ? $category : null,
            $line !== '' ? $line : null,
            $coa_id,
        ]);
        $updated += $stmt->rowCount();
    }

    log_action($pdo, $user_id, 'DHSUD_COA_MAPPING_UPDATE',
        "Updated DHSUD COA mappings for {$updated} account(s)");

    return ['status' => 'success', 'message' => "{$updated} account(s) updated."];
}

// ═══════════════════════════════════════════════════════════════════════════════
// INTERNAL COMPUTATION HELPERS
// ═══════════════════════════════════════════════════════════════════════════════

/**
 * Route to the appropriate computation function based on report_type.
 *
 * @return array<string, mixed>
 */
function _dhsud_compute_report(
    PDO    $pdo,
    string $report_type,
    string $period_start,
    string $period_end,
    int    $fiscal_year
): array {
    return match ($report_type) {
        'receipts_disbursements' => _dhsud_compute_receipts_disbursements($pdo, $period_start, $period_end),
        'balance_sheet'          => _dhsud_compute_balance_sheet($pdo, $period_end),
        'aging_receivables'      => _dhsud_compute_aging_receivables($pdo, $period_end),
        'budget_vs_actuals'      => _dhsud_compute_budget_vs_actuals($pdo, $fiscal_year),
        'annual_audit',
        'quarterly_summary'      => _dhsud_compute_receipts_disbursements($pdo, $period_start, $period_end),
        default                  => [],
    };
}

/**
 * Receipts & Disbursements summary for a date range.
 *
 * @return array<string, mixed>
 */
function _dhsud_compute_receipts_disbursements(PDO $pdo, string $start, string $end): array
{
    // Receipts by payment_type
    $stmt = $pdo->prepare(
        "SELECT payment_type, SUM(amount) AS total
         FROM payments
         WHERE payment_date BETWEEN ? AND ?
         GROUP BY payment_type
         ORDER BY total DESC"
    );
    $stmt->execute([$start, $end]);
    $receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_receipts = '0.00';
    foreach ($receipts as $r) {
        $total_receipts = bcadd($total_receipts, (string)$r['total'], 2);
    }

    // Disbursements by category
    $stmt2 = $pdo->prepare(
        "SELECT category, SUM(amount) AS total
         FROM expenses
         WHERE expense_date BETWEEN ? AND ?
           AND COALESCE(status, '') NOT IN ('void', 'voided')
         GROUP BY category
         ORDER BY total DESC"
    );
    $stmt2->execute([$start, $end]);
    $disbursements = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    $total_disbursements = '0.00';
    foreach ($disbursements as $d) {
        $total_disbursements = bcadd($total_disbursements, (string)$d['total'], 2);
    }

    $net = bcsub($total_receipts, $total_disbursements, 2);

    // Outstanding receivables at period_end
    $stmt3 = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE status = 'unpaid' AND CONCAT(year,'-',LPAD(month,2,'0'),'-01') <= ?"
    );
    $stmt3->execute([$end]);
    $outstanding = (string)$stmt3->fetchColumn();

    return [
        'period_start'        => $start,
        'period_end'          => $end,
        'receipts'            => $receipts,
        'total_receipts'      => $total_receipts,
        'disbursements'       => $disbursements,
        'total_disbursements' => $total_disbursements,
        'net'                 => $net,
        'outstanding_receivables' => $outstanding,
    ];
}

/**
 * Simplified balance-sheet snapshot as of a given date.
 *
 * @return array<string, mixed>
 */
function _dhsud_compute_balance_sheet(PDO $pdo, string $as_of_date): array
{
    // Total cash collected (proxy for cash assets)
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date <= ?"
    );
    $stmt->execute([$as_of_date]);
    $total_collections = (string)$stmt->fetchColumn();

    $stmt2 = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM expenses
         WHERE expense_date <= ? AND COALESCE(status, '') NOT IN ('void', 'voided')"
    );
    $stmt2->execute([$as_of_date]);
    $total_expenses = (string)$stmt2->fetchColumn();

    $net_assets = bcsub($total_collections, $total_expenses, 2);

    // Receivables (unpaid arrears)
    $stmt3 = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE status = 'unpaid' AND CONCAT(year,'-',LPAD(month,2,'0'),'-01') <= ?"
    );
    $stmt3->execute([$as_of_date]);
    $receivables = (string)$stmt3->fetchColumn();

    // COA-based balances grouped by DHSUD category
    $stmt4 = $pdo->query(
        "SELECT c.dhsud_category, c.account_type,
                COALESCE(SUM(jl.debit), 0)  AS total_debits,
                COALESCE(SUM(jl.credit), 0) AS total_credits
         FROM chart_of_accounts c
         LEFT JOIN journal_lines jl ON jl.account_id = c.id
         LEFT JOIN journal_entries je ON jl.journal_entry_id = je.id AND je.status = 'posted'
         WHERE c.dhsud_category IS NOT NULL
         GROUP BY c.dhsud_category, c.account_type"
    );
    $coa_summary = $stmt4->fetchAll(PDO::FETCH_ASSOC);

    return [
        'as_of_date'       => $as_of_date,
        'total_collections' => $total_collections,
        'total_expenses'    => $total_expenses,
        'net_assets'        => $net_assets,
        'receivables'       => $receivables,
        'coa_summary'       => $coa_summary,
    ];
}

/**
 * Aging receivables bucketed by year/month relative to the report's period_end.
 *
 * @return array<string, mixed>
 */
function _dhsud_compute_aging_receivables(PDO $pdo, string $as_of_date): array
{
    // Age each arrear as of the report's period_end (point-in-time snapshot),
    // not the generation date, so historical filings are reproducible.
    $stmt = $pdo->prepare(
        "SELECT a.property_id, p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name,
                CONCAT(a.year,'-',LPAD(a.month,2,'0'),'-01') AS billing_period,
                a.amount,
                DATEDIFF(?, CONCAT(a.year,'-',LPAD(a.month,2,'0'),'-01')) AS days_overdue
         FROM arrears a
         JOIN properties p ON a.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE a.status = 'unpaid'
           AND CONCAT(a.year,'-',LPAD(a.month,2,'0'),'-01') <= ?
         ORDER BY a.property_id, a.year, a.month"
    );
    $stmt->execute([$as_of_date, $as_of_date]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Bucket by property
    $by_property = [];
    foreach ($rows as $row) {
        $pid  = (int)$row['property_id'];
        $days = (int)$row['days_overdue'];
        $amt  = (string)$row['amount'];

        if (!isset($by_property[$pid])) {
            $by_property[$pid] = [
                'property_id'  => $pid,
                'block'        => $row['block'],
                'lot'          => $row['lot'],
                'owner_name'   => $row['owner_name'],
                'current_amount' => '0.00',
                'days_31_60'   => '0.00',
                'days_61_90'   => '0.00',
                'days_91_120'  => '0.00',
                'days_120_plus' => '0.00',
                'total'        => '0.00',
            ];
        }

        if ($days <= 30) {
            $by_property[$pid]['current_amount'] = bcadd($by_property[$pid]['current_amount'], $amt, 2);
        } elseif ($days <= 60) {
            $by_property[$pid]['days_31_60'] = bcadd($by_property[$pid]['days_31_60'], $amt, 2);
        } elseif ($days <= 90) {
            $by_property[$pid]['days_61_90'] = bcadd($by_property[$pid]['days_61_90'], $amt, 2);
        } elseif ($days <= 120) {
            $by_property[$pid]['days_91_120'] = bcadd($by_property[$pid]['days_91_120'], $amt, 2);
        } else {
            $by_property[$pid]['days_120_plus'] = bcadd($by_property[$pid]['days_120_plus'], $amt, 2);
        }
        $by_property[$pid]['total'] = bcadd($by_property[$pid]['total'], $amt, 2);
    }

    $aging_rows = array_values($by_property);

    // Grand totals
    $grand = [
        'current_amount' => '0.00',
        'days_31_60'    => '0.00',
        'days_61_90'    => '0.00',
        'days_91_120'   => '0.00',
        'days_120_plus' => '0.00',
        'total'         => '0.00',
    ];
    foreach ($aging_rows as $row) {
        foreach (array_keys($grand) as $k) {
            $grand[$k] = bcadd($grand[$k], $row[$k], 2);
        }
    }

    return [
        'as_of_date'  => $as_of_date,
        'aging_rows'  => $aging_rows,
        'grand_total' => $grand,
    ];
}

/**
 * Budget vs actuals for a fiscal year.
 *
 * @return array<string, mixed>
 */
function _dhsud_compute_budget_vs_actuals(PDO $pdo, int $fiscal_year): array
{
    // Anchor on the full set of categories (budgeted OR actually spent) so that
    // expenses in categories with no budget row still count toward total_actual.
    [$fyStart, $fyEnd] = hoa_year_range((int)$fiscal_year);
    $stmt = $pdo->prepare(
        "SELECT cat.category,
                COALESCE(b.budgeted_amount, 0) AS budgeted_amount,
                COALESCE((
                    SELECT SUM(e.amount) FROM expenses e
                    WHERE e.category = cat.category
                      AND e.expense_date >= ?
                      AND e.expense_date < ?
                      AND COALESCE(e.status, '') NOT IN ('void', 'voided')
                ), 0) AS actual_amount
         FROM (
                SELECT category FROM budget WHERE year = ?
                UNION
                SELECT category FROM expenses
                WHERE expense_date >= ? AND expense_date < ?
                  AND COALESCE(status, '') NOT IN ('void', 'voided')
              ) cat
         LEFT JOIN budget b ON b.category = cat.category AND b.year = ?
         ORDER BY cat.category"
    );
    $stmt->execute([$fyStart, $fyEnd, $fiscal_year, $fyStart, $fyEnd, $fiscal_year]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_budget  = '0.00';
    $total_actual  = '0.00';

    foreach ($rows as &$row) {
        $budgeted = (string)$row['budgeted_amount'];
        $actual   = (string)$row['actual_amount'];
        $variance = bcsub($budgeted, $actual, 2);
        $row['variance'] = $variance;
        $row['utilization_pct'] = bccomp($budgeted, '0.00', 2) > 0
            ? bcdiv(bcmul($actual, '100', 4), $budgeted, 2)
            : '0.00';
        $total_budget = bcadd($total_budget, $budgeted, 2);
        $total_actual = bcadd($total_actual, $actual, 2);
    }
    unset($row);

    // Income side (collections for the fiscal year)
    $stmt2 = $pdo->prepare(
        "SELECT payment_type, SUM(amount) AS total
         FROM payments WHERE payment_date >= ? AND payment_date < ?
         GROUP BY payment_type"
    );
    $stmt2->execute([$fyStart, $fyEnd]);
    $income_rows = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    $total_income = '0.00';
    foreach ($income_rows as $ir) {
        $total_income = bcadd($total_income, (string)$ir['total'], 2);
    }

    return [
        'fiscal_year'   => $fiscal_year,
        'budget_rows'   => $rows,
        'total_budget'  => $total_budget,
        'total_actual'  => $total_actual,
        'total_variance' => bcsub($total_budget, $total_actual, 2),
        'income_rows'   => $income_rows,
        'total_income'  => $total_income,
        'surplus_deficit' => bcsub($total_income, $total_actual, 2),
    ];
}
