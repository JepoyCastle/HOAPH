<?php
declare(strict_types=1);

/**
 * Audit Center module.
 *
 * Provides all audit_* handlers: dashboard data, collections detail,
 * expenses detail, budget variance, reconciliation history,
 * bond refunds detail, delinquency analysis, and CRUD for audit reports.
 */

function handle_audit_dashboard_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $year  = (int)($data['year']  ?? ($_GET['year']  ?? date('Y')));
    $monthRaw = $data['month'] ?? ($_GET['month'] ?? null);
    $month = ($monthRaw !== null && $monthRaw !== '' && $monthRaw !== 'null') ? (int)$monthRaw : 0;
    if ($month > 0) {
        [$rangeStart, $rangeEnd] = hoa_month_range($year, $month);
    } else {
        [$rangeStart, $rangeEnd] = hoa_year_range($year);
    }
    [$yearStart, $yearEnd] = hoa_year_range($year);

    $s = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_date >= ? AND payment_date < ?");
    $s->execute([$rangeStart, $rangeEnd]);
    $total_collections = (float)$s->fetchColumn();

    $s = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE COALESCE(status,'')!='void' AND expense_date >= ? AND expense_date < ?");
    $s->execute([$rangeStart, $rangeEnd]);
    $total_expenses = (float)$s->fetchColumn();

    $net_income = $total_collections - $total_expenses;
    $total_outstanding = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM arrears WHERE status='unpaid'")->fetchColumn();

    $total_active = (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE owner_id IS NOT NULL AND owner_id!=1 AND (model IS NULL OR model NOT LIKE '%CONSOLIDATED%') AND consolidated_with_id IS NULL")->fetchColumn();
    $target_month = $month ?: (int)date('n');
    [$paidStart, $paidEnd] = hoa_month_range($year, $target_month);
    $s = $pdo->prepare("SELECT COUNT(DISTINCT property_id) FROM payments WHERE payment_date >= ? AND payment_date < ? AND LOWER(payment_type) IN ('monthly_dues','monthly dues')");
    $s->execute([$paidStart, $paidEnd]);
    $paid_this_month = (int)$s->fetchColumn();
    $collection_rate = $total_active > 0 ? round(($paid_this_month / $total_active) * 100, 1) : 0;

    $s = $pdo->prepare("SELECT DATE_FORMAT(payment_date,'%Y-%m') as month_key, SUM(amount) as total FROM payments WHERE payment_date>=DATE_SUB(CURDATE(),INTERVAL 12 MONTH) GROUP BY month_key ORDER BY month_key");
    $s->execute(); $collection_trend = $s->fetchAll(PDO::FETCH_ASSOC);

    $s = $pdo->prepare("SELECT DATE_FORMAT(expense_date,'%Y-%m') as month_key, SUM(amount) as total FROM expenses WHERE expense_date>=DATE_SUB(CURDATE(),INTERVAL 12 MONTH) AND COALESCE(status,'')!='void' GROUP BY month_key ORDER BY month_key");
    $s->execute(); $expense_trend = $s->fetchAll(PDO::FETCH_ASSOC);

    $s = $pdo->prepare("SELECT COALESCE(SUM(budgeted_amount),0) FROM budget WHERE year=?"); $s->execute([$year]); $total_budget = (float)$s->fetchColumn();
    $budget_utilization = $total_budget > 0 ? round(($total_expenses / $total_budget) * 100, 1) : 0;

    $s = $pdo->prepare("SELECT category, SUM(amount) as total FROM expenses WHERE expense_date >= ? AND expense_date < ? AND COALESCE(status,'')!='void' GROUP BY category ORDER BY total DESC"); $s->execute([$yearStart, $yearEnd]);
    $expense_breakdown = $s->fetchAll(PDO::FETCH_ASSOC);

    $s = $pdo->prepare("SELECT payment_type, SUM(amount) as total, COUNT(*) as count FROM payments WHERE payment_date >= ? AND payment_date < ? GROUP BY payment_type ORDER BY total DESC"); $s->execute([$yearStart, $yearEnd]);
    $payment_type_breakdown = $s->fetchAll(PDO::FETCH_ASSOC);

    $recon_count = 0;
    try { $s = $pdo->prepare("SELECT COUNT(*) FROM payment_reconciliations WHERE reconciliation_date >= ? AND reconciliation_date < ?"); $s->execute([$yearStart, $yearEnd]); $recon_count = (int)$s->fetchColumn(); } catch (\Throwable $e) {}

    $unreconciled_count = 0;
    try {
        $s = $pdo->prepare("SELECT COUNT(*) FROM payments p WHERE p.payment_date >= ? AND p.payment_date < ? AND NOT EXISTS (SELECT 1 FROM payment_reconciliation_details prd WHERE prd.payment_id=p.id)");
        $s->execute([$yearStart, $yearEnd]); $unreconciled_count = (int)$s->fetchColumn();
    } catch (\Throwable $e) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE payment_date >= ? AND payment_date < ?"); $s->execute([$yearStart, $yearEnd]); $unreconciled_count = (int)$s->fetchColumn();
    }

    $delinquent_count = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT p.id FROM properties p JOIN arrears a ON a.property_id=p.id WHERE a.status='unpaid' AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL GROUP BY p.id HAVING COUNT(*)>=4) d")->fetchColumn();

    $saved_reports_count = 0;
    try { $saved_reports_count = (int)$pdo->query("SELECT COUNT(*) FROM audit_reports")->fetchColumn(); } catch (\Throwable $e) {}

    $total_bonds_collected = 0.0; $total_bonds_refunded = 0.0; $total_bonds_forfeited = 0.0;
    try {
        $total_bonds_collected = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE LOWER(payment_type) LIKE '%bond%'")->fetchColumn();
        $br = $pdo->query("SELECT COALESCE(SUM(CASE WHEN type='refund' THEN refund_amount ELSE 0 END),0) as refunded, COALESCE(SUM(CASE WHEN type='forfeiture' THEN refund_amount ELSE 0 END),0) as forfeited FROM refunds")->fetch(PDO::FETCH_ASSOC);
        $total_bonds_refunded = (float)$br['refunded']; $total_bonds_forfeited = (float)$br['forfeited'];
    } catch (\Throwable $e) {}
    $bonds_held = $total_bonds_collected - $total_bonds_refunded - $total_bonds_forfeited;

    return ['status' => 'success', 'data' => compact(
        'total_collections','total_expenses','net_income','total_outstanding','collection_rate','paid_this_month',
        'total_active_properties','total_budget','budget_utilization','collection_trend','expense_trend',
        'expense_breakdown','payment_type_breakdown','recon_count','unreconciled_count','delinquent_count',
        'saved_reports_count','total_bonds_collected','total_bonds_refunded','total_bonds_forfeited','bonds_held','year','month'
    ) + ['total_active_properties' => $total_active]];
}

function handle_audit_collections_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $start = $data['start_date'] ?? date('Y-01-01');
    $end   = $data['end_date']   ?? date('Y-m-d');
    $ptype = $data['payment_type'] ?? '';
    $group_by = $data['group_by'] ?? 'daily';

    $sql = "SELECT p.id, p.payment_date, p.or_number, p.payment_type, p.amount,
                pr.block, pr.lot, CONCAT(o.first_name,' ',o.last_name) as owner_name,
                CONCAT(u.first_name,' ',u.last_name) as processed_by, p.created_at
            FROM payments p JOIN properties pr ON p.property_id=pr.id LEFT JOIN owners o ON pr.owner_id=o.id JOIN users u ON p.processed_by_user_id=u.id
            WHERE p.payment_date BETWEEN :start AND :end";
    $params = [':start' => $start, ':end' => $end];
    if ($ptype) { $sql .= " AND p.payment_type=:ptype"; $params[':ptype'] = $ptype; }
    $sql .= " ORDER BY p.payment_date DESC, p.id DESC";
    $s = $pdo->prepare($sql); $s->execute($params); $collections = $s->fetchAll(PDO::FETCH_ASSOC);

    $gfmt = $group_by === 'monthly' ? '%Y-%m' : ($group_by === 'weekly' ? '%x-W%v' : '%Y-%m-%d');
    $sql_g = "SELECT DATE_FORMAT(payment_date,'$gfmt') as period, SUM(amount) as total, COUNT(*) as count, payment_type FROM payments WHERE payment_date BETWEEN :start AND :end";
    $pg = [':start' => $start, ':end' => $end];
    if ($ptype) { $sql_g .= " AND payment_type=:ptype"; $pg[':ptype'] = $ptype; }
    $sql_g .= " GROUP BY period, payment_type ORDER BY period DESC";
    $s = $pdo->prepare($sql_g); $s->execute($pg); $grouped = $s->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => [
        'collections' => $collections, 'grouped' => $grouped,
        'grand_total' => array_sum(array_column($collections, 'amount')),
        'total_transactions' => count($collections),
        'payment_types' => array_values(array_unique(array_column($collections, 'payment_type'))),
    ]];
}

function handle_audit_expenses_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $start = $data['start_date'] ?? date('Y-01-01');
    $end   = $data['end_date']   ?? date('Y-m-d');
    $cat   = $data['category']   ?? '';

    $sql = "SELECT e.id, e.expense_date, e.category, e.description, e.vendor, e.amount, e.receipt_number, e.status, e.created_at, CONCAT(u.first_name,' ',u.last_name) as created_by_name FROM expenses e LEFT JOIN users u ON e.created_by_user_id=u.id WHERE COALESCE(e.status,'')!='void' AND e.expense_date BETWEEN :start AND :end";
    $params = [':start' => $start, ':end' => $end];
    if ($cat) { $sql .= " AND e.category=:cat"; $params[':cat'] = $cat; }
    $sql .= " ORDER BY e.expense_date DESC";
    $s = $pdo->prepare($sql); $s->execute($params); $expenses = $s->fetchAll(PDO::FETCH_ASSOC);

    $s = $pdo->prepare("SELECT category, SUM(amount) as total, COUNT(*) as count FROM expenses WHERE COALESCE(status,'')!='void' AND expense_date BETWEEN :start AND :end GROUP BY category ORDER BY total DESC");
    $s->execute([':start' => $start, ':end' => $end]); $categories = $s->fetchAll(PDO::FETCH_ASSOC);

    $s = $pdo->prepare("SELECT DATE_FORMAT(expense_date,'%Y-%m') as month_key, SUM(amount) as total, COUNT(*) as count FROM expenses WHERE COALESCE(status,'')!='void' AND expense_date BETWEEN :start AND :end GROUP BY month_key ORDER BY month_key");
    $s->execute([':start' => $start, ':end' => $end]); $monthly = $s->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => ['expenses' => $expenses, 'categories' => $categories, 'monthly' => $monthly, 'grand_total' => array_sum(array_column($expenses, 'amount')), 'total_transactions' => count($expenses)]];
}

function handle_audit_budget_variance(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $year = (int)($data['year'] ?? ($_GET['year'] ?? date('Y')));
    [$yearStart, $yearEnd] = hoa_year_range($year);
    $s = $pdo->prepare("SELECT b.id, b.category, b.budgeted_amount, COALESCE(e.actual_amount,0) as actual_amount, (COALESCE(e.actual_amount,0)-b.budgeted_amount) as variance_amount, CASE WHEN b.budgeted_amount>0 THEN ROUND(((COALESCE(e.actual_amount,0)-b.budgeted_amount)/b.budgeted_amount)*100,2) ELSE 0 END as variance_pct, COALESCE(e.tx_count,0) as transaction_count FROM budget b LEFT JOIN (SELECT LOWER(TRIM(category)) as cat_key, SUM(amount) as actual_amount, COUNT(*) as tx_count FROM expenses WHERE expense_date >= :from1 AND expense_date < :to1 AND COALESCE(status,'')!='void' GROUP BY cat_key) e ON LOWER(TRIM(b.category))=e.cat_key WHERE b.year=:y2 ORDER BY ABS(COALESCE(e.actual_amount,0)-b.budgeted_amount) DESC");
    $s->execute([':from1' => $yearStart, ':to1' => $yearEnd, ':y2' => $year]); $items = $s->fetchAll(PDO::FETCH_ASSOC);

    $s = $pdo->prepare("SELECT category, SUM(amount) as total, COUNT(*) as count FROM expenses WHERE expense_date >= :from1 AND expense_date < :to1 AND COALESCE(status,'')!='void' AND LOWER(TRIM(category)) NOT IN (SELECT LOWER(TRIM(category)) FROM budget WHERE year=:y2) GROUP BY category ORDER BY total DESC");
    $s->execute([':from1' => $yearStart, ':to1' => $yearEnd, ':y2' => $year]); $unbudgeted = $s->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => [
        'budget_items' => $items, 'unbudgeted_expenses' => $unbudgeted,
        'total_budgeted' => array_sum(array_column($items, 'budgeted_amount')),
        'total_actual' => array_sum(array_column($items, 'actual_amount')),
        'total_variance' => array_sum(array_column($items, 'variance_amount')),
        'total_unbudgeted' => array_sum(array_column($unbudgeted, 'total')),
        'year' => $year,
    ]];
}

function handle_audit_reconciliation_history(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    try {
        $s = $pdo->query("SELECT pr.id, pr.reconciliation_date, pr.recorded_total, pr.physical_count, pr.variance, pr.notes, CONCAT(u.first_name,' ',u.last_name) as reconciled_by, (SELECT COUNT(*) FROM payment_reconciliation_details WHERE reconciliation_id=pr.id) as payment_count FROM payment_reconciliations pr JOIN users u ON pr.user_id=u.id ORDER BY pr.reconciliation_date DESC");
        $recs = $s->fetchAll(PDO::FETCH_ASSOC);
        return ['status' => 'success', 'data' => ['reconciliations' => $recs, 'total_reconciliations' => count($recs), 'total_variance' => array_sum(array_column($recs, 'variance'))]];
    } catch (\Throwable $e) {
        return ['status' => 'success', 'data' => ['reconciliations' => [], 'total_reconciliations' => 0, 'total_variance' => 0, 'note' => 'Run the reconciliation migration first.']];
    }
}

function handle_audit_bond_refunds_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $start = $data['start_date'] ?? date('Y-01-01');
    $end   = $data['end_date']   ?? date('Y-m-d');

    $s = $pdo->prepare("SELECT r.id, r.refund_date, r.refund_amount, r.type as disposition, r.notes, p.payment_type as bond_type, p.amount as bond_paid, p.payment_date as bond_payment_date, pr.block, pr.lot, CONCAT(o.first_name,' ',o.last_name) as owner_name, CONCAT(u.first_name,' ',u.last_name) as processed_by FROM refunds r JOIN payments p ON r.payment_id=p.id JOIN properties pr ON r.property_id=pr.id LEFT JOIN owners o ON pr.owner_id=o.id LEFT JOIN users u ON r.processed_by_user_id=u.id WHERE r.refund_date BETWEEN :start AND :end ORDER BY r.refund_date DESC");
    $s->execute([':start' => $start, ':end' => $end]); $records = $s->fetchAll(PDO::FETCH_ASSOC);

    $total_refunded = 0.0; $total_forfeited = 0.0;
    foreach ($records as $rec) {
        if ($rec['disposition'] === 'forfeiture') { $total_forfeited += (float)$rec['refund_amount']; }
        else { $total_refunded += (float)$rec['refund_amount']; }
    }

    $total_bonds_all = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE LOWER(payment_type) LIKE '%bond%'")->fetchColumn();
    $alltime = $pdo->query("SELECT COALESCE(SUM(CASE WHEN type='refund' THEN refund_amount ELSE 0 END),0) as all_refunded, COALESCE(SUM(CASE WHEN type='forfeiture' THEN refund_amount ELSE 0 END),0) as all_forfeited FROM refunds")->fetch(PDO::FETCH_ASSOC);
    $bonds_held = $total_bonds_all - (float)$alltime['all_refunded'] - (float)$alltime['all_forfeited'];

    $s = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE LOWER(payment_type) LIKE '%bond%' AND payment_date BETWEEN :start AND :end");
    $s->execute([':start' => $start, ':end' => $end]); $bonds_collected_period = (float)$s->fetchColumn();

    return ['status' => 'success', 'data' => ['refunds' => $records, 'total_refunded' => $total_refunded, 'total_forfeited' => $total_forfeited, 'total_transactions' => count($records), 'bonds_collected_period' => $bonds_collected_period, 'total_bonds_collected' => $total_bonds_all, 'bonds_held' => $bonds_held]];
}

function handle_audit_delinquency_analysis(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $s = $pdo->query("SELECT p.id, p.block, p.lot, p.model, CONCAT(o.first_name,' ',o.last_name) as owner_name, o.email, o.phone, COUNT(CASE WHEN a.status='unpaid' THEN 1 END) as unpaid_months, COALESCE(SUM(CASE WHEN a.status='unpaid' THEN a.amount ELSE 0 END),0) as total_arrears, MIN(CASE WHEN a.status='unpaid' THEN CONCAT(a.year,'-',LPAD(a.month,2,'0'),'-01') END) as oldest_unpaid, (SELECT MAX(payment_date) FROM payments WHERE property_id=p.id) as last_payment_date, (SELECT SUM(amount) FROM payments WHERE property_id=p.id AND LOWER(payment_type) IN ('monthly_dues','monthly dues')) as total_paid FROM properties p JOIN owners o ON p.owner_id=o.id LEFT JOIN arrears a ON a.property_id=p.id AND a.status!='voided' WHERE p.owner_id IS NOT NULL AND p.owner_id!=1 AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL GROUP BY p.id HAVING unpaid_months>0 ORDER BY unpaid_months DESC, total_arrears DESC");
    $delinquents = $s->fetchAll(PDO::FETCH_ASSOC);

    $aging = ['1-3 months' => 0, '4-6 months' => 0, '7-12 months' => 0, '12+ months' => 0];
    foreach ($delinquents as $d) {
        $m = (int)$d['unpaid_months'];
        if ($m <= 3) $aging['1-3 months']++;
        elseif ($m <= 6) $aging['4-6 months']++;
        elseif ($m <= 12) $aging['7-12 months']++;
        else $aging['12+ months']++;
    }

    return ['status' => 'success', 'data' => ['delinquents' => $delinquents, 'total_delinquent_properties' => count($delinquents), 'total_arrears_amount' => array_sum(array_column($delinquents, 'total_arrears')), 'aging_distribution' => $aging]];
}

function handle_audit_save_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    try {
        $id = $data['id'] ?? null;
        $params = [':title' => $data['report_title'] ?? 'Audit Report ' . date('Y-m-d'), ':type' => $data['report_type'] ?? 'comprehensive', ':period_start' => $data['period_start'] ?: null, ':period_end' => $data['period_end'] ?: null, ':fiscal_year' => $data['fiscal_year'] ?: date('Y'), ':summary_data' => json_encode($data['summary_data'] ?? []), ':detail_data' => json_encode($data['detail_data'] ?? []), ':findings' => $data['findings'] ?? null, ':recommendations' => $data['recommendations'] ?? null, ':status' => $data['status'] ?? 'draft'];
        if ($id) {
            $sql = "UPDATE audit_reports SET report_title=:title,report_type=:type,period_start=:period_start,period_end=:period_end,fiscal_year=:fiscal_year,summary_data=:summary_data,detail_data=:detail_data,findings=:findings,recommendations=:recommendations,status=:status WHERE id=:id";
            $params[':id'] = $id;
            if (($data['status'] ?? '') === 'finalized') { $sql = str_replace('WHERE id=:id', ',finalized_by=:fb,finalized_at=NOW() WHERE id=:id', $sql); $params[':fb'] = $user_id; }
        } else {
            $sql = "INSERT INTO audit_reports (report_title,report_type,period_start,period_end,fiscal_year,summary_data,detail_data,findings,recommendations,status,created_by) VALUES (:title,:type,:period_start,:period_end,:fiscal_year,:summary_data,:detail_data,:findings,:recommendations,:status,:created_by)";
            $params[':created_by'] = $user_id;
        }
        $pdo->prepare($sql)->execute($params);
        $new_id = $id ?: $pdo->lastInsertId();
        log_action($pdo, $user_id, 'AUDIT_REPORT_SAVE', 'Saved audit report: ' . ($data['report_title'] ?? 'Untitled'));
        return ['status' => 'success', 'message' => 'Audit report saved.', 'id' => $new_id];
    } catch (\Throwable $e) {
        error_log('audit_center failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Could not complete that audit request.'];
    }
}

function handle_audit_get_reports(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    try {
        $s = $pdo->query("SELECT ar.*, CONCAT(u.first_name,' ',u.last_name) as created_by_name, CONCAT(uf.first_name,' ',uf.last_name) as finalized_by_name FROM audit_reports ar JOIN users u ON ar.created_by=u.id LEFT JOIN users uf ON ar.finalized_by=uf.id ORDER BY ar.updated_at DESC");
        return ['status' => 'success', 'data' => $s->fetchAll(PDO::FETCH_ASSOC)];
    } catch (\Throwable $e) {
        return ['status' => 'success', 'data' => [], 'note' => 'Run the audit module migration first.'];
    }
}

function handle_audit_get_report_detail(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $report_id = (int)($data['id'] ?? 0);
    try {
        $s = $pdo->prepare("SELECT ar.*, CONCAT(u.first_name,' ',u.last_name) as created_by_name FROM audit_reports ar JOIN users u ON ar.created_by=u.id WHERE ar.id=?"); $s->execute([$report_id]);
        $report = $s->fetch(PDO::FETCH_ASSOC);
        if (!$report) { return ['status' => 'error', 'message' => 'Report not found.']; }
        $report['summary_data'] = json_decode($report['summary_data'], true);
        $report['detail_data']  = json_decode($report['detail_data'],  true);

        $s = $pdo->prepare("SELECT af.*, CONCAT(u.first_name,' ',u.last_name) as resolved_by_name FROM audit_findings af LEFT JOIN users u ON af.resolved_by=u.id WHERE af.audit_report_id=? ORDER BY FIELD(af.severity,'critical','high','medium','low','info')"); $s->execute([$report_id]); $findings = $s->fetchAll(PDO::FETCH_ASSOC);
        $s = $pdo->prepare("SELECT an.*, CONCAT(u.first_name,' ',u.last_name) as author_name FROM audit_notes an JOIN users u ON an.created_by=u.id WHERE an.audit_report_id=? ORDER BY an.created_at DESC"); $s->execute([$report_id]); $notes = $s->fetchAll(PDO::FETCH_ASSOC);

        return ['status' => 'success', 'data' => ['report' => $report, 'findings' => $findings, 'notes' => $notes]];
    } catch (\Throwable $e) {
        error_log('audit_center failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Could not complete that audit request.'];
    }
}

function handle_audit_delete_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $report_id = (int)($data['id'] ?? 0);
    try {
        $pdo->prepare("DELETE FROM audit_reports WHERE id=?")->execute([$report_id]);
        log_action($pdo, $user_id, 'AUDIT_REPORT_DELETE', "Deleted audit report ID: {$report_id}");
        return ['status' => 'success', 'message' => 'Audit report deleted.'];
    } catch (\Throwable $e) {
        error_log('audit_center failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Could not complete that audit request.'];
    }
}

function handle_audit_save_finding(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    try {
        $id = $data['id'] ?? null;
        $params = [':report_id' => $data['audit_report_id'], ':severity' => $data['severity'] ?? 'medium', ':category' => $data['category'] ?? 'General', ':title' => $data['title'], ':description' => $data['description'] ?? null, ':amount_impact' => $data['amount_impact'] ?: null, ':status' => $data['status'] ?? 'open'];
        if ($id) {
            $sql = "UPDATE audit_findings SET severity=:severity,category=:category,title=:title,description=:description,amount_impact=:amount_impact,status=:status WHERE id=:id AND audit_report_id=:report_id";
            $params[':id'] = $id;
            if (($data['status'] ?? '') === 'resolved') { $sql = str_replace('WHERE id=:id', ',resolved_by=:rb,resolved_at=NOW(),resolution_notes=:rn WHERE id=:id', $sql); $params[':rb'] = $user_id; $params[':rn'] = $data['resolution_notes'] ?? ''; }
        } else {
            $sql = "INSERT INTO audit_findings (audit_report_id,severity,category,title,description,amount_impact,status) VALUES (:report_id,:severity,:category,:title,:description,:amount_impact,:status)";
        }
        $pdo->prepare($sql)->execute($params);
        return ['status' => 'success', 'message' => 'Finding saved.'];
    } catch (\Throwable $e) {
        error_log('audit_center failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Could not complete that audit request.'];
    }
}

function handle_audit_save_note(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'auditor']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    try {
        $pdo->prepare("INSERT INTO audit_notes (audit_report_id, note_text, created_by) VALUES (?,?,?)")
            ->execute([$data['audit_report_id'] ?? null, $data['note_text'], $user_id]);
        return ['status' => 'success', 'message' => 'Note saved.'];
    } catch (\Throwable $e) {
        error_log('audit_center failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Could not complete that audit request.'];
    }
}
