<?php
declare(strict_types=1);
/**
 * Platform Admin — Aggregate Statistics
 *
 * System-wide stats: tenant counts, total properties, revenue summaries.
 */

/**
 * Get platform-wide stats from the SaaS database.
 *
 * @param PDO $pdo SaaS DB connection
 * @return array{status: string, data: array}
 */
function handle_get_platform_stats(PDO $pdo): array
{
    $stats = [];

    // Tenant counts by status
    $stmt = $pdo->query(
        "SELECT status, COUNT(*) AS cnt FROM saas_tenants GROUP BY status ORDER BY status"
    );
    $stats['tenants_by_status'] = $stmt->fetchAll();
    $stats['total_tenants'] = array_sum(array_column($stats['tenants_by_status'], 'cnt'));

    // Tenant counts by plan
    $stmt = $pdo->query(
        "SELECT plan, COUNT(*) AS cnt FROM saas_tenants GROUP BY plan ORDER BY plan"
    );
    $stats['tenants_by_plan'] = $stmt->fetchAll();

    // Active subscriptions summary
    $stmt = $pdo->query(
        "SELECT s.plan, s.billing_cycle, COUNT(*) AS cnt, SUM(s.amount) AS total_amount
         FROM saas_subscriptions s
         WHERE s.status IN ('active', 'trialing')
         GROUP BY s.plan, s.billing_cycle
         ORDER BY s.plan, s.billing_cycle"
    );
    $stats['active_subscriptions'] = $stmt->fetchAll();

    // Revenue this month
    $month_start = date('Y-m-01');
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) AS total
         FROM saas_payments
         WHERE status = 'paid' AND paid_at >= ?"
    );
    $stmt->execute([$month_start]);
    $stats['revenue_this_month'] = $stmt->fetchColumn();

    // Revenue last 12 months (monthly breakdown)
    $stmt = $pdo->query(
        "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS month, SUM(amount) AS total
         FROM saas_payments
         WHERE status = 'paid' AND paid_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
         GROUP BY DATE_FORMAT(paid_at, '%Y-%m')
         ORDER BY month"
    );
    $stats['monthly_revenue'] = $stmt->fetchAll();

    // Recent registrations (last 30 days)
    $stmt = $pdo->query(
        "SELECT COUNT(*) FROM saas_tenants WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
    );
    $stats['new_tenants_30d'] = (int) $stmt->fetchColumn();

    // Tenants with trial ending in 7 days
    $stmt = $pdo->query(
        "SELECT t.id, t.hoa_name, t.slug, s.trial_ends_at
         FROM saas_tenants t
         JOIN saas_subscriptions s ON s.tenant_id = t.id AND s.status = 'trialing'
         WHERE s.trial_ends_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 7 DAY)
         ORDER BY s.trial_ends_at"
    );
    $stats['trials_expiring_soon'] = $stmt->fetchAll();

    // phpMyAdmin link
    $stats['phpmyadmin_url'] = 'https://159.198.41.23/phpmyadmin';

    return ['status' => 'success', 'data' => $stats];
}
