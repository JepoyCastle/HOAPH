<?php
declare(strict_types=1);

/**
 * Dashboard module.
 *
 * Provides aggregated data for the admin dashboard: collections,
 * expenses, delinquency, property standing, trends, and billing/cron status.
 */

/**
 * Get comprehensive dashboard data for a given month/year.
 *
 * @return array{status: string, data: array}
 */
function handle_get_dashboard_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $month = (int)($_GET['month'] ?? date('m'));
    $year  = (int)($_GET['year']  ?? date('Y'));
    $endOfMonth      = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    $isCurrentMonth  = ($month === (int)date('m') && $year === (int)date('Y'));
    [$monthStart, $monthEnd] = hoa_month_range($year, $month);

    // ── Collections ──────────────────────────────────────────────
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM payments
         WHERE payment_date >= ? AND payment_date < ?"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $totalCollection = (float)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT payment_type, SUM(amount) AS total, COUNT(*) AS cnt
         FROM payments WHERE payment_date >= ? AND payment_date < ?
         GROUP BY payment_type"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $collectionsByType = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        "SELECT COUNT(id) FROM payments
         WHERE payment_date >= ? AND payment_date < ?"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $paymentsCount = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT DAY(payment_date) AS day, SUM(amount) AS total
         FROM payments WHERE payment_date >= ? AND payment_date < ?
         GROUP BY DAY(payment_date) ORDER BY day"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $dailyCollections = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalToday = (float)$pdo->query(
        "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date = CURDATE()"
    )->fetchColumn();

    // ── Expenses ─────────────────────────────────────────────────
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM expenses
         WHERE expense_date >= ? AND expense_date < ? AND status = 'active'"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $totalExpenses = (float)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COUNT(id) FROM expenses
         WHERE expense_date >= ? AND expense_date < ? AND status = 'active'"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $expensesCount = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT category, SUM(amount) AS total FROM expenses
         WHERE expense_date >= ? AND expense_date < ? AND status = 'active'
         GROUP BY category ORDER BY total DESC"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $expensesByCategory = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ── Previous month comparison ────────────────────────────────
    $prevMonth = $month - 1;
    $prevYear  = $year;
    if ($prevMonth < 1) {
        $prevMonth = 12;
        $prevYear--;
    }
    [$prevStart, $prevEnd] = hoa_month_range($prevYear, $prevMonth);

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM payments
         WHERE payment_date >= ? AND payment_date < ?"
    );
    $stmt->execute([$prevStart, $prevEnd]);
    $prevCollection = (float)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM expenses
         WHERE expense_date >= ? AND expense_date < ? AND status = 'active'"
    );
    $stmt->execute([$prevStart, $prevEnd]);
    $prevExpenses = (float)$stmt->fetchColumn();

    // ── Delinquency ──────────────────────────────────────────────
    $delinquencySql = "
        SELECT
            COUNT(CASE WHEN d.is_delinquent = 1 THEN 1 ELSE NULL END) AS delinquent_count,
            SUM(CASE WHEN d.is_delinquent = 1 THEN d.current_balance ELSE 0 END) AS delinquent_amount
        FROM (
            SELECT
                p.id,
                (
                    (SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                  - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = p.id
                     AND LOWER(payment_type) IN ('monthly_dues','monthly dues'))
                ) AS current_balance,
                (
                    (SELECT COUNT(*) FROM arrears WHERE property_id = p.id AND status = 'unpaid') >= 4
                    AND (
                        (SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                      - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = p.id
                         AND LOWER(payment_type) IN ('monthly_dues','monthly dues'))
                    ) > 0.01
                    OR (p.membership_fee_paid = 0 OR p.membership_fee_paid IS NULL)
                ) AS is_delinquent
            FROM properties p
            WHERE p.buyers_acceptance_date IS NOT NULL
              AND p.buyers_acceptance_date <= :end_date
              AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
              AND p.consolidated_with_id IS NULL
        ) d";
    $stmt = $pdo->prepare($delinquencySql);
    $stmt->execute([':end_date' => $endOfMonth]);
    $delData = $stmt->fetch(PDO::FETCH_ASSOC);
    $delinquentCount  = (int)($delData['delinquent_count'] ?? 0);
    $delinquentAmount = (float)($delData['delinquent_amount'] ?? 0);

    // ── Properties ───────────────────────────────────────────────
    $notConsolidated = "AND (model IS NULL OR model NOT LIKE '%CONSOLIDATED%') AND consolidated_with_id IS NULL";

    $totalProperties = (int)$pdo->query(
        "SELECT COUNT(id) FROM properties WHERE 1=1 {$notConsolidated}"
    )->fetchColumn();

    $occupiedProperties = (int)$pdo->query(
        "SELECT COUNT(*) FROM properties
         WHERE status = 'Occupied' AND move_in_date > '1970-01-01' {$notConsolidated}"
    )->fetchColumn();

    $billableProperties = (int)$pdo->query(
        "SELECT COUNT(*) FROM properties
         WHERE buyers_acceptance_date IS NOT NULL AND buyers_acceptance_date != '0000-00-00'
         {$notConsolidated}"
    )->fetchColumn();

    // Standing breakdown
    $standingSql = "
        SELECT
            CASE
                WHEN p.buyers_acceptance_date IS NULL OR p.buyers_acceptance_date = '0000-00-00' THEN 'N/A'
                WHEN (
                    (SELECT COUNT(*) FROM arrears WHERE property_id = p.id AND status = 'unpaid') >= 4
                    AND (
                        (SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = p.id AND status != 'voided')
                      - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE property_id = p.id
                         AND LOWER(payment_type) IN ('monthly_dues','monthly dues'))
                    ) > 0.01
                ) OR (p.membership_fee_paid = 0 OR p.membership_fee_paid IS NULL) THEN 'Delinquent'
                ELSE 'Good Standing'
            END AS standing_status,
            COUNT(p.id) AS count
        FROM properties p
        WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
          AND p.consolidated_with_id IS NULL
        GROUP BY standing_status";
    $standingCounts = $pdo->query($standingSql)->fetchAll(PDO::FETCH_ASSOC);

    // ── Collection rate ──────────────────────────────────────────
    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT p.property_id)
         FROM payments p
         JOIN properties pr ON p.property_id = pr.id
         WHERE p.payment_date >= ? AND p.payment_date < ?
           AND LOWER(p.payment_type) IN ('monthly_dues','monthly dues')
           AND (pr.model IS NULL OR pr.model NOT LIKE '%CONSOLIDATED%')
           AND pr.consolidated_with_id IS NULL"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $paidThisMonth = (int)$stmt->fetchColumn();

    // ── Recent payments ──────────────────────────────────────────
    $stmt = $pdo->prepare(
        "SELECT p.amount, p.payment_date, p.payment_type,
                pr.block, pr.lot, o.first_name, o.last_name
         FROM payments p
         JOIN properties pr ON p.property_id = pr.id
         LEFT JOIN owners o ON pr.owner_id = o.id
         WHERE p.payment_date >= ? AND p.payment_date < ?
         ORDER BY p.id DESC LIMIT 10"
    );
    $stmt->execute([$monthStart, $monthEnd]);
    $recentPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ── 6-month trend ────────────────────────────────────────────
    $trend = [];
    for ($i = 5; $i >= 0; $i--) {
        $tMonth = $month - $i;
        $tYear  = $year;
        while ($tMonth < 1) {
            $tMonth += 12;
            $tYear--;
        }
        $label = date('M Y', strtotime("{$tYear}-{$tMonth}-01"));
        [$tStart, $tEnd] = hoa_month_range($tYear, $tMonth);

        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM payments
             WHERE payment_date >= ? AND payment_date < ?"
        );
        $stmt->execute([$tStart, $tEnd]);
        $tColl = (float)$stmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM expenses
             WHERE expense_date >= ? AND expense_date < ? AND status = 'active'"
        );
        $stmt->execute([$tStart, $tEnd]);
        $tExp = (float)$stmt->fetchColumn();

        $trend[] = ['label' => $label, 'collections' => $tColl, 'expenses' => $tExp];
    }

    return [
        'status' => 'success',
        'data'   => [
            'selected_month'              => date('F Y', strtotime("{$year}-{$month}-01")),
            'is_current_month'            => $isCurrentMonth,
            'total_monthly_collection'    => $totalCollection,
            'total_today_collection'      => $totalToday,
            'total_monthly_expenses'      => $totalExpenses,
            'net_income'                  => $totalCollection - $totalExpenses,
            'total_delinquents'           => $delinquentAmount,
            'delinquent_properties_count' => $delinquentCount,
            'occupied_properties'         => $occupiedProperties,
            'total_properties'            => $totalProperties,
            'billable_properties'         => $billableProperties,
            'properties_paid_this_month'  => $paidThisMonth,
            'payments_count'              => $paymentsCount,
            'expenses_count'              => $expensesCount,
            'daily_collections'           => $dailyCollections,
            'collections_by_type'         => $collectionsByType,
            'expenses_by_category'        => $expensesByCategory,
            'property_standing_counts'    => $standingCounts,
            'recent_payments'             => $recentPayments,
            'prev_monthly_collection'     => $prevCollection,
            'prev_monthly_expenses'       => $prevExpenses,
            'trend_data'                  => $trend,
        ],
    ];
}

/**
 * Get overdue flags (unflagged delinquent properties).
 *
 * @return array{status: string, data: array}
 */
function handle_get_overdue_summary(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $flags = $pdo->query("
        SELECT f.*, p.block, p.lot, o.first_name, o.last_name, o.email
        FROM overdue_flags f
        JOIN properties p ON f.property_id = p.id
        LEFT JOIN owners o ON p.owner_id = o.id
        WHERE f.cleared_at IS NULL
        ORDER BY f.unpaid_months DESC, f.balance DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $flags];
}

/**
 * Get billing cron status and related settings.
 *
 * @return array{status: string, data: array}
 */
function handle_get_billing_cron_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $lastRun = $pdo->query(
        "SELECT * FROM cron_log WHERE job_name = 'billing_cron' ORDER BY started_at DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    $lastGen = $pdo->query(
        "SELECT log_value AS last_date FROM system_log
         WHERE log_key = 'last_arrears_generation' ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    $activeFlags = (int)$pdo->query(
        "SELECT COUNT(*) FROM overdue_flags WHERE cleared_at IS NULL"
    )->fetchColumn();

    [$nowStart, $nowEnd] = hoa_month_range((int)date('Y'), (int)date('n'));
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM overdue_reminders
         WHERE sent_at >= ? AND sent_at < ?"
    );
    $stmt->execute([$nowStart, $nowEnd]);
    $remindersThisMonth = (int)$stmt->fetchColumn();

    return [
        'status' => 'success',
        'data'   => [
            'last_cron_run'            => $lastRun ?: null,
            'last_arrears_generation'  => $lastGen['last_date'] ?? null,
            'active_overdue_flags'     => $activeFlags,
            'reminders_sent_this_month' => $remindersThisMonth,
            'settings'                 => [
                'overdue_reminder_day'     => get_setting($pdo, 'overdue_reminder_day') ?: '1',
                'overdue_reminder_enabled' => get_setting($pdo, 'overdue_reminder_enabled') ?: '1',
                'cron_billing_enabled'     => get_setting($pdo, 'cron_billing_enabled') ?: '1',
            ],
        ],
    ];
}

/**
 * Get paginated overdue reminder history.
 *
 * @return array{status: string, data: array, total: int, page: int, per_page: int}
 */
function handle_get_reminder_history(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 50;
    $offset  = ($page - 1) * $perPage;

    $total = (int)$pdo->query("SELECT COUNT(*) FROM overdue_reminders")->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT r.*, p.block, p.lot, o.first_name, o.last_name
        FROM overdue_reminders r
        JOIN properties p ON r.property_id = p.id
        LEFT JOIN owners o ON p.owner_id = o.id
        ORDER BY r.sent_at DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([$perPage, $offset]);

    return [
        'status'   => 'success',
        'data'     => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
    ];
}

/**
 * Get contextual notifications for the officer dashboard bell icon.
 *
 * Checks overdue maintenance, pending fines, upcoming bookings, unresolved
 * violations, unread messages, SOA reminders, arrears, car sticker renewals,
 * payment proofs, guard incidents, visitor log, gate messages, portal
 * registrations, active announcements, collection follow-ups, and recent
 * property transfers. Each category respects per-user notification preferences
 * stored in settings as "notif_prefs_{user_id}".
 *
 * @return array{status: string, data: list<array>, unread_messages: int}
 */
function handle_get_notifications(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $notifications   = [];
    $todayDay        = (int) date('j');
    $currentMonth    = (int) date('n');
    $currentYear     = (int) date('Y');

    // Load per-user preferences; missing key → category enabled
    $rawPrefs = get_setting($pdo, "notif_prefs_{$user_id}");
    $prefs    = $rawPrefs ? (json_decode($rawPrefs, true) ?: []) : [];
    $want     = static fn(string $cat): bool => !isset($prefs[$cat]) || (bool) $prefs[$cat];

    // ── 1. Overdue maintenance (urgent / high priority) ────────────────────
    if ($want('maintenance')) {
        try {
            $stmt = $pdo->query("
                SELECT mr.request_id, mr.title, mr.priority, mr.target_completion_date,
                       CONCAT('Blk ', pr.block, ' Lot ', pr.lot) AS property_label
                FROM maintenance_requests mr
                JOIN properties pr ON mr.property_id = pr.id
                WHERE mr.status IN ('open','in_progress')
                  AND mr.priority IN ('urgent','high')
                ORDER BY FIELD(mr.priority,'urgent','high'), mr.created_at DESC
                LIMIT 5
            ");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $notifications[] = [
                    'type'   => 'maintenance',
                    'icon'   => 'tools',
                    'color'  => $row['priority'] === 'urgent' ? 'danger' : 'warning',
                    'title'  => $row['request_id'] . ': ' . $row['title'],
                    'detail' => $row['property_label'] . ' • ' . ucfirst($row['priority']),
                    'time'   => $row['target_completion_date'] ? 'Due: ' . $row['target_completion_date'] : 'No deadline',
                    'url'    => '#/maintenance',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 2. Pending fines ───────────────────────────────────────────────────
    if ($want('fines')) {
        try {
            $stmt = $pdo->query("
                SELECT f.id, f.fine_type, f.amount, f.issued_date,
                       CONCAT('Blk ', pr.block, ' Lot ', pr.lot) AS property_label
                FROM fines f
                JOIN properties pr ON f.property_id = pr.id
                WHERE f.status = 'pending'
                ORDER BY f.issued_date DESC LIMIT 5
            ");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $notifications[] = [
                    'type'   => 'fine',
                    'icon'   => 'exclamation-triangle',
                    'color'  => 'warning',
                    'title'  => 'Pending Fine: ' . $row['fine_type'],
                    'detail' => $row['property_label'] . ' • ₱' . number_format((float) $row['amount'], 2),
                    'time'   => $row['issued_date'],
                    'url'    => '#/violations',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 3. Upcoming bookings (next 3 days) ─────────────────────────────────
    if ($want('bookings')) {
        try {
            $stmt = $pdo->query("
                SELECT b.id, b.amenity, b.start_time, b.status,
                       CONCAT('Blk ', pr.block, ' Lot ', pr.lot) AS property_label,
                       CONCAT(o.first_name, ' ', o.last_name) AS booker
                FROM bookings b
                JOIN properties pr ON b.property_id = pr.id
                LEFT JOIN owners o ON pr.owner_id = o.id
                WHERE b.start_time BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 3 DAY)
                  AND b.status IN ('confirmed','pending')
                ORDER BY b.start_time ASC LIMIT 5
            ");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $notifications[] = [
                    'type'   => 'booking',
                    'icon'   => 'calendar-check',
                    'color'  => 'info',
                    'title'  => ucfirst($row['amenity']) . ' Booking',
                    'detail' => $row['booker'] . ' (' . $row['property_label'] . ')',
                    'time'   => date('M j, g:iA', strtotime($row['start_time'])),
                    'url'    => '#/bookings',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 4. Unresolved violations ───────────────────────────────────────────
    if ($want('violations')) {
        try {
            $stmt = $pdo->query("
                SELECT v.id, v.violation_type, v.violation_date, v.status,
                       CONCAT('Blk ', pr.block, ' Lot ', pr.lot) AS property_label
                FROM violations v
                JOIN properties pr ON v.property_id = pr.id
                WHERE v.status IN ('pending','under_review')
                ORDER BY v.violation_date DESC LIMIT 3
            ");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $notifications[] = [
                    'type'   => 'violation',
                    'icon'   => 'exclamation-octagon',
                    'color'  => 'danger',
                    'title'  => 'Violation: ' . $row['violation_type'],
                    'detail' => $row['property_label'] . ' • ' . ucfirst(str_replace('_', ' ', $row['status'])),
                    'time'   => $row['violation_date'],
                    'url'    => '#/violations',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 5. Unread homeowner messages ───────────────────────────────────────
    if ($want('messages')) {
        try {
            $sysFilter = "AND c.message NOT LIKE '[AUTO-%' AND c.message NOT LIKE '[SOA REQUEST]%'";
            $msgStmt   = $pdo->query("
                SELECT COUNT(*) AS total_unread, COUNT(DISTINCT property_id) AS prop_count
                FROM communications c
                WHERE c.is_admin = 0 AND c.is_read = 0 {$sysFilter}
            ");
            $msgSummary  = $msgStmt->fetch(PDO::FETCH_ASSOC);
            $totalUnread = (int) $msgSummary['total_unread'];

            if ($totalUnread > 0) {
                $notifications[] = [
                    'type'   => 'message',
                    'icon'   => 'envelope-fill',
                    'color'  => 'danger',
                    'title'  => $totalUnread . ' Unread Message' . ($totalUnread > 1 ? 's' : '') . ' from Homeowners',
                    'detail' => 'From ' . $msgSummary['prop_count'] . ' propert' . ($msgSummary['prop_count'] > 1 ? 'ies' : 'y') . ' — tap to reply',
                    'time'   => 'Needs response',
                    'url'    => '#/communications',
                ];
                $recentStmt = $pdo->query("
                    SELECT c.id, c.sender, c.message, c.created_at,
                           CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label
                    FROM communications c
                    LEFT JOIN properties p ON c.property_id = p.id
                    WHERE c.is_admin = 0 AND c.is_read = 0 {$sysFilter}
                    ORDER BY c.created_at DESC LIMIT 3
                ");
                foreach ($recentStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $preview         = mb_substr($row['message'], 0, 80) . (mb_strlen($row['message']) > 80 ? '…' : '');
                    $notifications[] = [
                        'type'   => 'message',
                        'icon'   => 'chat-dots-fill',
                        'color'  => 'primary',
                        'title'  => $row['sender'],
                        'detail' => ($row['property_label'] ? $row['property_label'] . ' • ' : '') . $preview,
                        'time'   => $row['created_at'],
                        'url'    => '#/communications',
                    ];
                }
            }
        } catch (\Throwable $e) {}
    }

    // ── 6. SOA / arrears reminders ─────────────────────────────────────────
    if ($want('soa_reminders')) {
        $soaCutoff = (int) (get_setting($pdo, 'soa_cutoff_day') ?: 17);
        $daysLeft  = $soaCutoff - $todayDay;

        if ($daysLeft >= 1 && $daysLeft <= 3) {
            $notifications[] = [
                'type'   => 'soa',
                'icon'   => 'calendar2-event',
                'color'  => 'warning',
                'title'  => 'SOA Generation in ' . $daysLeft . ' Day' . ($daysLeft > 1 ? 's' : ''),
                'detail' => 'Monthly dues/arrears generated on the ' . $soaCutoff . 'th — prepare billing records now',
                'time'   => date('F') . ' ' . $todayDay,
                'url'    => '#/reports',
            ];
        }

        if ($todayDay === $soaCutoff) {
            $notifications[] = [
                'type'   => 'soa',
                'icon'   => 'calendar2-check',
                'color'  => 'danger',
                'title'  => 'Today is SOA Generation Day!',
                'detail' => 'Generate this month\'s arrears and dues for all properties',
                'time'   => 'Action required today',
                'url'    => '#/dues_matrix',
            ];
        }

        if ($todayDay >= $soaCutoff) {
            try {
                $billingDt    = new \DateTime('first day of last month');
                $billingMonth = (int) $billingDt->format('n');
                $billingYear  = (int) $billingDt->format('Y');
                $billingLabel = $billingDt->format('F Y');
                $genChk       = $pdo->prepare(
                    "SELECT COUNT(*) FROM arrears WHERE month = ? AND year = ?
                       AND LOWER(COALESCE(status,'')) NOT IN ('void','voided','cancelled','canceled','waived','writeoff')"
                );
                $genChk->execute([$billingMonth, $billingYear]);
                $startMonth = (int) (get_setting($pdo, 'hoa_billing_start_month') ?: 0);
                $startYear  = (int) (get_setting($pdo, 'hoa_billing_start_year') ?: 0);
                $beforeStart = $startYear > 0 && $startMonth >= 1 && $startMonth <= 12
                    && (($billingYear * 12 + $billingMonth) < ($startYear * 12 + $startMonth));
                if (!$beforeStart && (int) $genChk->fetchColumn() === 0) {
                    $notifications[] = [
                        'type'   => 'soa',
                        'icon'   => 'exclamation-circle-fill',
                        'color'  => 'danger',
                        'title'  => $billingLabel . ' arrears not generated',
                        'detail' => 'Run the dues matrix to post ' . $billingLabel . ' charges to all properties.',
                        'time'   => 'Open dues matrix',
                        'url'    => '#/dues_matrix',
                    ];
                }
            } catch (\Throwable $e) {}
        }
    }

    // ── 7. Unpaid arrears summary (current month) ──────────────────────────
    if ($want('arrears_unpaid')) {
        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
                 FROM arrears WHERE month = ? AND year = ? AND status = 'unpaid'"
            );
            $stmt->execute([$currentMonth, $currentYear]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ((int) $row['cnt'] > 0) {
                $notifications[] = [
                    'type'   => 'arrears',
                    'icon'   => 'cash-stack',
                    'color'  => 'warning',
                    'title'  => $row['cnt'] . ' Unpaid Due' . ($row['cnt'] > 1 ? 's' : '') . ' This Month',
                    'detail' => '₱' . number_format((float) $row['total'], 2) . ' outstanding for ' . date('F Y', mktime(0, 0, 0, $currentMonth, 1, $currentYear)),
                    'time'   => date('F Y', mktime(0, 0, 0, $currentMonth, 1, $currentYear)),
                    'url'    => '#/dues_matrix',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 8. Delinquent properties (3+ months unpaid) ────────────────────────
    if ($want('delinquent')) {
        try {
            $cnt = (int) $pdo->query("
                SELECT COUNT(DISTINCT property_id)
                FROM (SELECT property_id FROM arrears WHERE status = 'unpaid'
                      GROUP BY property_id HAVING COUNT(*) >= 3) sub
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'arrears',
                    'icon'   => 'person-x-fill',
                    'color'  => 'danger',
                    'title'  => $cnt . ' Delinquent Propert' . ($cnt > 1 ? 'ies' : 'y'),
                    'detail' => $cnt . ' propert' . ($cnt > 1 ? 'ies' : 'y') . ' with 3+ unpaid months — follow up needed',
                    'time'   => 'Requires attention',
                    'url'    => '#/properties?standing=delinquent',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 9. Car stickers due for renewal (3+ years old) ────────────────────
    if ($want('car_stickers')) {
        try {
            $renewalYear = $currentYear - 3;
            $s           = $pdo->prepare("SELECT COUNT(*) FROM car_stickers WHERE year_issued <= ?");
            $s->execute([$renewalYear]);
            $cnt = (int) $s->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'sticker',
                    'icon'   => 'car-front-fill',
                    'color'  => 'info',
                    'title'  => $cnt . ' Car Sticker' . ($cnt > 1 ? 's' : '') . ' Due for Renewal',
                    'detail' => 'Issued in ' . $renewalYear . ' or earlier — consider issuing new stickers',
                    'time'   => 'Review needed',
                    'url'    => '#/stickers',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 10. Payment proofs pending review ─────────────────────────────────
    if ($want('payment_proofs')) {
        try {
            $cnt = (int) $pdo->query("SELECT COUNT(*) FROM payment_proofs WHERE status = 'pending'")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'payment_proof',
                    'icon'   => 'receipt-cutoff',
                    'color'  => 'warning',
                    'title'  => $cnt . ' Payment Proof' . ($cnt > 1 ? 's' : '') . ' Awaiting Review',
                    'detail' => 'Homeowners submitted payment proofs — verify and record',
                    'time'   => 'Action needed',
                    'url'    => '#/payment_proofs',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 11. Guard incidents (last 24 h) ────────────────────────────────────
    if ($want('guard_incidents')) {
        try {
            $cnt = (int) $pdo->query("
                SELECT COUNT(*) FROM gate_incidents
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'guard_incident',
                    'icon'   => 'shield-exclamation',
                    'color'  => 'danger',
                    'title'  => $cnt . ' Guard Incident' . ($cnt > 1 ? 's' : '') . ' (24h)',
                    'detail' => 'New incident report' . ($cnt > 1 ? 's' : '') . ' filed by security',
                    'time'   => 'Last 24 hours',
                    'url'    => '#/guard_dashboard',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 12. Visitors currently inside ──────────────────────────────────────
    if ($want('guard_visitors')) {
        try {
            $cnt = (int) $pdo->query("
                SELECT COUNT(*) FROM gate_visitors
                WHERE DATE(check_in_time) = CURDATE() AND check_out_time IS NULL
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'guard_visitor',
                    'icon'   => 'person-badge',
                    'color'  => 'info',
                    'title'  => $cnt . ' Visitor' . ($cnt > 1 ? 's' : '') . ' Currently Inside',
                    'detail' => 'Checked in today, not yet checked out',
                    'time'   => 'Live count',
                    'url'    => '#/guard_dashboard',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 13. Unread gate messages ───────────────────────────────────────────
    if ($want('gate_messages')) {
        try {
            $cnt = (int) $pdo->query("
                SELECT COUNT(*) FROM gate_messages WHERE is_read = 0 AND sender_type = 'homeowner'
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'gate_message',
                    'icon'   => 'chat-left-text',
                    'color'  => 'primary',
                    'title'  => $cnt . ' Unread Gate Message' . ($cnt > 1 ? 's' : ''),
                    'detail' => 'Homeowner messages to security guards',
                    'time'   => 'Needs attention',
                    'url'    => '#/guard_dashboard',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 14. New portal registrations (pending / last 48 h) ────────────────
    if ($want('portal_registrations')) {
        try {
            $cnt = (int) $pdo->query("
                SELECT COUNT(*) FROM homeowner_accounts
                WHERE status = 'pending'
                   OR (status = 'active' AND created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR))
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'portal_reg',
                    'icon'   => 'person-plus-fill',
                    'color'  => 'success',
                    'title'  => $cnt . ' New Portal Registration' . ($cnt > 1 ? 's' : ''),
                    'detail' => 'Homeowners recently registered on the portal',
                    'time'   => 'Last 48 hours',
                    'url'    => '#/portal_users',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 15. Active announcements posted this week ──────────────────────────
    if ($want('announcements')) {
        try {
            // (This used to test is_active / expiry_date, which the table does not have, so the
            // count threw and was swallowed: the notification never appeared. Drafts stay out of it.)
            $cnt = (int) $pdo->query("
                SELECT COUNT(*) FROM announcements
                WHERE COALESCE(is_recalled, 0) = 0
                  AND (expires_at IS NULL OR expires_at >= CURDATE())
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)" . announcements_published_only_sql($pdo) . "
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'announcement',
                    'icon'   => 'megaphone',
                    'color'  => 'info',
                    'title'  => $cnt . ' Active Announcement' . ($cnt > 1 ? 's' : ''),
                    'detail' => 'Published in the last 7 days',
                    'time'   => 'This week',
                    'url'    => '#/announcements',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 16. Collection follow-ups due ──────────────────────────────────────
    if ($want('collection_agents')) {
        try {
            $cnt = (int) $pdo->query("
                SELECT COUNT(*) FROM collection_logs
                WHERE follow_up_date IS NOT NULL AND follow_up_date <= CURDATE()
                  AND status NOT IN ('resolved','cancelled')
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'collection',
                    'icon'   => 'telephone-forward',
                    'color'  => 'warning',
                    'title'  => $cnt . ' Collection Follow-Up' . ($cnt > 1 ? 's' : '') . ' Due',
                    'detail' => 'Scheduled follow-ups due today or overdue',
                    'time'   => 'Action needed',
                    'url'    => '#/collections',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // ── 17. Recent property transfers (last 7 days) ────────────────────────
    // Module retired — keep block disabled to avoid querying missing tables.
    if (false && $want('property_transfers')) {
        try {
            $cnt = (int) $pdo->query("
                SELECT COUNT(*) FROM property_transfers
                WHERE transfer_date >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            ")->fetchColumn();
            if ($cnt > 0) {
                $notifications[] = [
                    'type'   => 'transfer',
                    'icon'   => 'arrow-left-right',
                    'color'  => 'info',
                    'title'  => $cnt . ' Property Transfer' . ($cnt > 1 ? 's' : '') . ' This Week',
                    'detail' => 'Ownership transfers recorded in the last 7 days',
                    'time'   => 'This week',
                    'url'    => '#/properties',
                ];
            }
        } catch (\Throwable $e) {}
    }

    // Sort: danger → warning → primary → info → success
    usort($notifications, static function (array $a, array $b): int {
        static $order = ['danger' => 0, 'warning' => 1, 'primary' => 2, 'info' => 3, 'success' => 4];
        return ($order[$a['color']] ?? 9) - ($order[$b['color']] ?? 9);
    });

    // Unread message count for sidebar badge
    $unreadMsgCount = 0;
    try {
        $unreadMsgCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM communications WHERE is_admin = 0 AND is_read = 0"
        )->fetchColumn();
    } catch (\Throwable $e) {}

    return [
        'status'          => 'success',
        'data'            => array_slice($notifications, 0, 20),
        'unread_messages' => $unreadMsgCount,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_onboarding_progress(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $dismissed = get_setting($pdo, 'onboarding_dismissed') === '1';

    // Check if MONTHLY_DUES has a non-zero amount in the catalog (canonical source)
    $dues_stmt = $pdo->prepare("SELECT unit_amount FROM products_services WHERE code = 'MONTHLY_DUES' LIMIT 1");
    $dues_stmt->execute();
    $catalog_dues = (float)($dues_stmt->fetchColumn() ?: 0);
    $billing_done  = $catalog_dues > 0;
    // Sample data (HOAPH-16) must not tick these off: only the officer's own records count.
    require_once __DIR__ . '/sample_data.php';
    $no_sample_owners = sample_data_exclusion_sql($pdo, 'owners', 'o');
    $no_sample_props  = sample_data_exclusion_sql($pdo, 'properties', 'p');
    $no_sample_pays   = sample_data_exclusion_sql($pdo, 'payments', 'pay');
    $owner_count_sql  = "SELECT COUNT(*) FROM owners o WHERE o.id > 1{$no_sample_owners}";
    $prop_count_sql   = "SELECT COUNT(*) FROM properties p WHERE p.owner_id IS NOT NULL AND p.owner_id > 1{$no_sample_props}";
    $has_owners    = (int)$pdo->query($owner_count_sql)->fetchColumn() > 0;
    $has_properties = (int)$pdo->query($prop_count_sql)->fetchColumn() > 0;
    $has_payments  = (int)$pdo->query("SELECT COUNT(*) FROM payments pay WHERE 1=1{$no_sample_pays}")->fetchColumn() > 0;
    $email_done    = (bool)get_setting($pdo, 'smtp_host')
        && !(function_exists('hoaph_smtp_is_placeholder') && hoaph_smtp_is_placeholder([
            'smtp_host' => (string) get_setting($pdo, 'smtp_host'),
            'smtp_user' => (string) get_setting($pdo, 'smtp_user'),
            'smtp_pass' => (string) get_setting($pdo, 'smtp_pass'),
        ]));
    $logo_url      = get_setting($pdo, 'logo_url') ?: get_setting($pdo, 'logo_path');
    $logo_done     = !empty($logo_url);

    $prop_count  = (int)$pdo->query($prop_count_sql)->fetchColumn();
    $owner_count = (int)$pdo->query($owner_count_sql)->fetchColumn();
    $dues_display = $catalog_dues > 0 ? number_format($catalog_dues, 2) : '0';

    // Team may already be populated by the SaaS-level onboarding wizard
    // (php/modules/saas_wizard.php) before the tenant ever logs in here, but
    // this still surfaces as a checklist item so an admin who adds staff
    // later sees it reflected, and so a tenant provisioned without going
    // through that wizard isn't left guessing. (HOA Officers roster has no
    // in-app management screen yet — only the one-time wizard step writes to
    // it — so it's intentionally not a checklist item here; a "Go" link with
    // nowhere to go would be exactly the kind of misleading UI this system
    // has too much of already.)
    // More than 1 = at least one account beyond the original owner/registrant.
    $team_count = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $has_team   = $team_count > 1;

    $steps = [
        [
            'key'   => 'billing',
            'label' => 'Set Monthly Dues',
            'done'  => $billing_done,
            'url'   => '#/settings/billing',
            'hint'  => $billing_done ? "₱{$dues_display}/sqm configured — go to Settings › Billing & SOA" : 'Go to Settings › Billing & SOA to set the monthly dues amount',
        ],
        [
            'key'   => 'owners',
            'label' => 'Add Homeowners',
            'done'  => $has_owners,
            'url'   => '#/owners',
            'hint'  => $has_owners ? "{$owner_count} homeowner(s) added" : 'Register homeowners with their name and contact info',
        ],
        [
            'key'   => 'properties',
            'label' => 'Add Properties',
            'done'  => $has_properties,
            'url'   => '#/properties',
            'hint'  => $has_properties ? "{$prop_count} propert" . ($prop_count === 1 ? 'y' : 'ies') . " linked to owner(s)" : 'Create property records (block/lot) and link each to an owner',
        ],
        [
            'key'   => 'payments',
            'label' => 'Record First Payment',
            'done'  => $has_payments,
            'url'   => '#/payments',
            'hint'  => $has_payments ? 'Payments are being tracked' : 'Go to Payments and log a monthly dues or other payment',
        ],
        [
            'key'   => 'email',
            'label' => 'Set Up Your Own Email (SMTP)',
            'done'  => $email_done,
            'url'   => '#/settings/email',
            'hint'  => $email_done ? 'Your own SMTP is configured — go to Settings › Email to review' : "Invoices, reminders, and password resets already work via HOAPH's shared email — go to Settings › Email to use your own for better branding and deliverability",
        ],
        [
            'key'   => 'logo',
            'label' => 'Upload HOA Logo',
            'done'  => $logo_done,
            'url'   => '#/settings/general',
            'hint'  => $logo_done ? 'Logo uploaded — go to Settings › General to change it' : 'Go to Settings › General to upload your logo for PDFs and branding',
        ],
        [
            'key'   => 'team',
            'label' => 'Invite Your Team',
            'done'  => $has_team,
            'url'   => '#/users',
            'hint'  => $has_team ? "{$team_count} staff account(s) set up" : 'Go to Users to invite property managers, treasurers, or other staff',
        ],
    ];

    // Filter out steps for disabled modules
    $module_step_map = [
        'payments' => 'module_payments_enabled',
        'billing'  => 'module_payments_enabled',
    ];
    $steps = array_values(array_filter($steps, function ($s) use ($pdo, $module_step_map) {
        $flag_key = $module_step_map[$s['key']] ?? null;
        if ($flag_key === null) {
            return true;
        }
        return get_setting($pdo, $flag_key) !== '0';
    }));

    $completed = count(array_filter($steps, fn($s) => $s['done']));
    $total     = count($steps);

    return ['status' => 'success', 'data' => ['steps' => $steps, 'completed' => $completed, 'total' => $total, 'dismissed' => $dismissed, 'all_done' => $completed === $total]];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_dismiss_onboarding(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('onboarding_dismissed', '1') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
    return ['status' => 'success'];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_dashboard_widgets(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $widgets = [];

    // Maintenance
    try {
        $s = $pdo->query("SELECT status, COUNT(*) as count FROM maintenance_requests WHERE status IN ('open','in_progress') GROUP BY status");
        $mc = ['open' => 0, 'in_progress' => 0];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { $mc[$r['status']] = (int)$r['count']; }
        $widgets['maintenance'] = ['open' => $mc['open'], 'in_progress' => $mc['in_progress'], 'total' => $mc['open'] + $mc['in_progress']];
    } catch (\Throwable $e) { $widgets['maintenance'] = ['open' => 0, 'in_progress' => 0, 'total' => 0]; }

    // Upcoming bookings (next 7 days)
    try {
        $s = $pdo->query("SELECT COUNT(*) FROM bookings WHERE start_time BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 7 DAY) AND status IN ('confirmed','pending')");
        $widgets['upcoming_bookings'] = ['count' => (int)$s->fetchColumn()];
    } catch (\Throwable $e) { $widgets['upcoming_bookings'] = ['count' => 0]; }

    // Pending fines
    try {
        $s = $pdo->query("SELECT COUNT(*) as cnt, COALESCE(SUM(amount),0) as total FROM fines WHERE status='pending'");
        $r = $s->fetch(PDO::FETCH_ASSOC);
        $widgets['pending_fines'] = ['count' => (int)$r['cnt'], 'total' => (float)$r['total']];
    } catch (\Throwable $e) { $widgets['pending_fines'] = ['count' => 0, 'total' => 0]; }

    // Followups due (collection tracking)
    try {
        $s = $pdo->query("SELECT COUNT(*) FROM collection_tracking WHERE next_follow_up_date <= CURDATE() AND status NOT IN ('resolved','cancelled')");
        $widgets['followups_due'] = ['count' => (int)$s->fetchColumn()];
    } catch (\Throwable $e) { $widgets['followups_due'] = ['count' => 0]; }

    // Unresolved violations
    try {
        $s = $pdo->query("SELECT COUNT(*) FROM violations WHERE status IN ('pending','under_review')");
        $widgets['unresolved_violations'] = ['count' => (int)$s->fetchColumn()];
    } catch (\Throwable $e) { $widgets['unresolved_violations'] = ['count' => 0]; }

    // Active tenants
    try {
        $s = $pdo->query("SELECT COUNT(*) FROM tenant_tracking WHERE move_out_date IS NULL OR move_out_date >= CURDATE()");
        $widgets['active_tenants'] = ['count' => (int)$s->fetchColumn()];
    } catch (\Throwable $e) { $widgets['active_tenants'] = ['count' => 0]; }

    return ['status' => 'success', 'data' => $widgets];
}
