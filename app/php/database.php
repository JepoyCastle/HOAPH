<?php
declare(strict_types=1);

/**
 * HOA Management System — Database Layer
 *
 * Provides PDO connection, settings access, audit logging, and shared
 * data-access functions used across all modules.
 *
 * All queries use PDO prepared statements with positional placeholders.
 */

// ═══════════════════════════════════════════════════════════════════════════
// DATABASE CONNECTION
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Create and return a PDO database connection.
 *
 * Loads credentials via tenant_resolver.php (multi-tenant aware).
 * Retries up to 3 times on transient connection failures.
 *
 * @return PDO
 * @throws \PDOException when all connection attempts are exhausted
 */
function get_db_connection(): PDO {
    date_default_timezone_set('Asia/Manila');

    $cfg     = require __DIR__ . '/tenant_resolver.php';
    $host    = $cfg['db_host']    ?? 'localhost';
    $db      = $cfg['db_name']    ?? 'hoaph_demo_db';
    $user    = $cfg['db_user']    ?? 'root';
    $pass    = $cfg['db_pass']    ?? '';
    $charset = $cfg['db_charset'] ?? 'utf8mb4';

    $dsn     = "mysql:host={$host};dbname={$db};charset={$charset}";
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    $max_attempts   = 3;
    $last_exception = null;

    for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            $pdo->exec("SET time_zone = '+08:00'");
            return $pdo;
        } catch (\PDOException $e) {
            $last_exception = $e;
            if ($attempt < $max_attempts) {
                usleep($attempt * 300_000); // 300ms, 600ms
            }
        }
    }

    throw $last_exception;
}

// ═══════════════════════════════════════════════════════════════════════════
// SETTINGS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Retrieve a single setting value by key.
 *
 * @return string|false  The setting value or false if not found
 */
function get_setting(PDO $pdo, string $key): string|false {
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    return $stmt->fetchColumn();
}

/**
 * Retrieve all settings as a key => value associative array.
 *
 * @return array<string, string>
 */
function get_all_settings(PDO $pdo): array {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * True when a settings key must never be sent to the browser.
 */
function is_client_secret_setting_key(string $key): bool {
    static $exact = [
        'smtp_pass' => true,
        'smtp_password' => true,
    ];
    if (isset($exact[$key])) {
        return true;
    }
    return str_contains($key, 'webhook_secret')
        || str_contains($key, 'secret_key')
        || str_ends_with($key, '_secret');
}

/**
 * Strip secrets from a settings dump before JSON-encoding for the SPA.
 * Adds `{key}_configured` = '1'|'0' so the UI can show "password saved".
 *
 * @param array<string, mixed> $settings
 * @return array<string, mixed>
 */
function redact_settings_for_client(array $settings): array {
    $out = $settings;
    foreach (['logo', 'logo_url', 'logo_path'] as $logoKey) {
        $logoVal = strtolower((string) ($out[$logoKey] ?? ''));
        $logoPath = strtok($logoVal, '?') ?: '';
        if ($logoPath === '' || str_ends_with($logoPath, 'uploads/logo.png') || str_contains($logoPath, 'demo.hoaph.site/uploads/logo.png')) {
            $out[$logoKey] = '';
        }
    }
    foreach ($settings as $key => $value) {
        if (!is_client_secret_setting_key((string)$key)) {
            continue;
        }
        $configured = is_string($value) ? $value !== '' : !empty($value);
        unset($out[$key]);
        $out[$key . '_configured'] = $configured ? '1' : '0';
    }
    return $out;
}

/**
 * Resolve the *default* billing coverage period the admin should be
 * generating right now, based on `mod_billing_period_offset`.
 *
 * Modes:
 *   - `prior`   (default for PH HOAs) — bill in arrears: in March, default to FEB.
 *   - `current` — bill in the same month: in March, default to MARCH.
 *   - `advance` — bill ahead of time: in March, default to APRIL.
 *
 * @param PDO         $pdo
 * @param string|null $today_iso  Optional override for testing (YYYY-MM-DD).
 * @return array{month:int,year:int,mode:string,label:string,description:string}
 */
function get_default_billing_period(PDO $pdo, ?string $today_iso = null): array {
    $mode = (string)(get_setting($pdo, 'mod_billing_period_offset') ?: 'prior');
    if (!in_array($mode, ['prior', 'current', 'advance'], true)) {
        $mode = 'prior';
    }

    $today_ts = $today_iso ? strtotime($today_iso . ' 12:00:00') : time();
    $offset = match ($mode) {
        'prior'   => -1,
        'advance' => +1,
        default   =>  0,
    };
    $ts = strtotime(sprintf('%+d months', $offset), strtotime(date('Y-m-01 12:00:00', $today_ts)));
    $month = (int)date('n', $ts);
    $year  = (int)date('Y', $ts);
    $label = date('F Y', $ts);

    $today_label = $today_iso ? date('F Y', $today_ts) : date('F Y');
    $description = match ($mode) {
        'prior'   => "Bills the previous month's dues this month — generating arrears in {$today_label} covers {$label}.",
        'current' => "Bills the same month's dues this month — generating arrears in {$today_label} covers {$label}.",
        'advance' => "Bills next month's dues now — generating arrears in {$today_label} covers {$label}.",
    };

    return [
        'month'       => $month,
        'year'        => $year,
        'mode'        => $mode,
        'label'       => $label,
        'description' => $description,
    ];
}

/**
 * The HOA's billing-month rule, as the number of months between a dues month and the month it is billed:
 * +1 = the month after (November dues are billed in December), 0 = the same month, -1 = the month before.
 */
function billing_rule_shift(string $mode): int {
    return match ($mode) {
        'prior'   => 1,
        'advance' => -1,
        default   => 0,
    };
}

/** The billing-month rule in plain words, for messages ("...bills a month's dues <phrase>"). */
function billing_rule_phrase(string $mode): string {
    return match ($mode) {
        'prior'   => 'the month after it',
        'advance' => 'the month before it',
        default   => 'during that month',
    };
}

/**
 * The first month a lot has dues for: the acceptance month, but never before the HOA's own billing start.
 * Also says in which month the HOA's billing rule bills it (the month after, the same month, or the month before).
 *
 * @return array{month:int, year:int, ym:int, label:string, billed_label:string}|null  null when there is no usable date
 */
function billing_first_dues_month(PDO $pdo, string $acceptance_date, string $mode): ?array {
    $acceptance_date = trim($acceptance_date);
    if ($acceptance_date === '' || $acceptance_date === '0000-00-00') {
        return null;
    }
    $ts = strtotime($acceptance_date);
    if ($ts === false) {
        return null;
    }
    $policy       = get_billing_policy_settings($pdo);
    $hoa_start_ym = ($policy['hoa_start_year'] * 100) + $policy['hoa_start_month'];
    $first_ym     = max(((int)date('Y', $ts) * 100) + (int)date('n', $ts), $hoa_start_ym);
    $m = $first_ym % 100;
    $y = intdiv($first_ym, 100);
    $first_ts = mktime(12, 0, 0, $m, 1, $y);
    return [
        'month'        => $m,
        'year'         => $y,
        'ym'           => $first_ym,
        'label'        => date('F Y', $first_ts),
        'billed_label' => date('F Y', strtotime(sprintf('%+d months', billing_rule_shift($mode)), $first_ts)),
    ];
}

/**
 * Which months of dues does a lot owe right now?  The single answer shared by saving a lot, the "will generate"
 * preview, and the backfill that runs when an owner or acceptance date is saved, so they can never disagree.
 *
 * The span is: first month with dues (the acceptance month, but never before the HOA's own billing start)
 * through the month the HOA's billing rule says is being billed today (get_default_billing_period).
 * With the default rule, a lot accepted in November owes nothing until December, because November dues are
 * billed in December. Nothing is written here.
 *
 * @param array{pricing_type:string, unit_amount:string} $dues_product
 * @param string|null $today_iso  Override "today" for tests (YYYY-MM-DD).
 * @return array{monthly:string, rows:list<array{month:int,year:int,amount:string,notes:?string}>, mode:string,
 *               through_label:string, first_dues_label:?string, first_billed_label:?string}
 */
function plan_dues_months(PDO $pdo, array $dues_product, float $lot_area, string $acceptance_date, ?string $today_iso = null): array {
    $period = get_default_billing_period($pdo, $today_iso);
    $plan = [
        'monthly'            => '0.00',
        'rows'               => [],
        'mode'               => $period['mode'],
        'through_label'      => $period['label'],
        'first_dues_label'   => null,
        'first_billed_label' => null,
    ];

    $acceptance_date = trim($acceptance_date);
    if ($acceptance_date === '' || $acceptance_date === '0000-00-00') {
        return $plan;
    }
    $ts = strtotime($acceptance_date);
    if ($ts === false) {
        return $plan;
    }
    $is_flat = ($dues_product['pricing_type'] === 'fixed');
    if (!$is_flat && $lot_area <= 0) {
        return $plan;
    }

    $monthly = calculate_dues_amount($dues_product['pricing_type'], $dues_product['unit_amount'], number_format($lot_area, 2, '.', ''));
    $plan['monthly'] = $monthly;

    $start_month = (int)date('n', $ts);
    $start_year  = (int)date('Y', $ts);
    $start_day   = (int)date('j', $ts);

    $first   = billing_first_dues_month($pdo, $acceptance_date, $period['mode']);
    $end_ym  = ($period['year'] * 100) + $period['month'];
    $prorate = get_setting($pdo, 'prorate_first_month') === '1';

    $m = $first['month'];
    $y = $first['year'];
    $plan['first_dues_label']   = $first['label'];
    $plan['first_billed_label'] = $first['billed_label'];

    while (($y * 100) + $m <= $end_ym) {
        $amount = $monthly;
        $notes  = null;
        if ($prorate && $m === $start_month && $y === $start_year && $start_day > 1) {
            $days_in_month  = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
            $remaining_days = $days_in_month - $start_day + 1;
            $amount         = bcdiv(bcmul($monthly, (string)$remaining_days, 4), (string)$days_in_month, 2);
            $notes          = "Pro-rated: {$remaining_days}/{$days_in_month} days";
        }
        $plan['rows'][] = ['month' => $m, 'year' => $y, 'amount' => $amount, 'notes' => $notes];
        $m++;
        if ($m > 12) { $m = 1; $y++; }
    }
    return $plan;
}

/**
 * One plain sentence for "why is nothing being billed yet?", or null when the plan has no first month to talk about.
 * Example: "Your HOA bills a month's dues the month after it, so November 2026 dues are billed in December 2026."
 *
 * @param array{mode:string, first_dues_label:?string, first_billed_label:?string} $plan
 */
function billing_rule_not_yet_message(array $plan): ?string {
    if (empty($plan['first_dues_label']) || empty($plan['first_billed_label'])) {
        return null;
    }
    return "Your HOA bills a month's dues " . billing_rule_phrase($plan['mode'])
        . ", so {$plan['first_dues_label']} dues are billed in {$plan['first_billed_label']}.";
}

// ═══════════════════════════════════════════════════════════════════════════
// AUDIT LOGGING
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Write an entry to the audit log.
 *
 * @param string $action   Short identifier (e.g. 'PAYMENT_PROCESS')
 * @param string $details  Human-readable description
 */
function log_action(PDO $pdo, int $user_id, string $action, string $details): void {
    // H3: route through hash-chain helper when available; fall back to a
    // plain insert if the helper is unloaded (e.g. CLI scripts that don't
    // bootstrap the full API).
    if (function_exists('audit_chain_insert')) {
        audit_chain_insert($pdo, $user_id, $action, $details);
        return;
    }
    $stmt = $pdo->prepare(
        "INSERT INTO audit_log (user_id, action, details, created_at)
         VALUES (?, ?, ?, NOW())"
    );
    $stmt->execute([$user_id, $action, $details]);
}

/**
 * Record a property-level event (ownership change, payment, violation, etc.).
 */
function log_property_event(
    PDO $pdo,
    int $property_id,
    string $event_type,
    string $description,
    int $user_id,
    ?int $reference_id = null
): void {
    $stmt = $pdo->prepare(
        "INSERT INTO property_events
             (property_id, event_date, event_type, description, user_id, reference_id)
         VALUES (?, NOW(), ?, ?, ?, ?)"
    );
    $stmt->execute([$property_id, $event_type, $description, $user_id, $reference_id]);
}

// ═══════════════════════════════════════════════════════════════════════════
// PROPERTY DATA ACCESS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Fetch a single property with owner info.
 *
 * Handles consolidated lots (transparent redirect to primary) and
 * pasalo name override.
 *
 * @return array<string, mixed>|null
 */
function get_property_by_id(PDO $pdo, int $property_id): ?array {
    if ($property_id <= 0) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT p.*, o.first_name, o.last_name, o.email, o.phone
        FROM properties p
        LEFT JOIN owners o ON p.owner_id = o.id
        WHERE p.id = ?
    ");
    $stmt->execute([$property_id]);
    $property = $stmt->fetch();

    if (!$property) {
        return null;
    }

    // Consolidated lot: redirect to primary property
    if (!empty($property['consolidated_with_id'])
        && (int)$property['consolidated_with_id'] > 0
    ) {
        $secondary_lot   = $property['lot'];
        $secondary_block = $property['block'];

        $stmt2 = $pdo->prepare("
            SELECT p.*, o.first_name, o.last_name, o.email, o.phone
            FROM properties p
            LEFT JOIN owners o ON p.owner_id = o.id
            WHERE p.id = ?
        ");
        $stmt2->execute([(int)$property['consolidated_with_id']]);
        $primary = $stmt2->fetch();

        if ($primary) {
            $property = $primary;
            $property['consolidated_secondary_lot']   = $secondary_lot;
            $property['consolidated_secondary_block'] = $secondary_block;
        }
    }

    // Pasalo (assumed ownership) name override
    if ((int)($property['is_pasalo'] ?? 0) === 1
        && !empty($property['assumed_by_name'])
    ) {
        $property['owner_name'] = $property['assumed_by_name'];
        $names = explode(' ', $property['assumed_by_name']);
        $property['owner_last_name']  = array_pop($names);
        $property['owner_first_name'] = implode(' ', $names);
    } else {
        $property['owner_name']       = trim($property['first_name'] . ' ' . $property['last_name']);
        $property['owner_first_name'] = $property['first_name'];
        $property['owner_last_name']  = $property['last_name'];
    }

    return $property;
}

/**
 * Get all payments for a property, newest first.
 *
 * @return array<int, array<string, mixed>>
 */
function get_property_payments(PDO $pdo, int $property_id): array {
    $stmt = $pdo->prepare("
        SELECT id, amount, payment_type, or_number, payment_date, receipt_type
        FROM payments
        WHERE property_id = ?
        ORDER BY payment_date DESC
    ");
    $stmt->execute([$property_id]);
    return $stmt->fetchAll();
}

/**
 * Get all arrear records for a property, newest first.
 *
 * @return array<int, array<string, mixed>>
 */
function get_property_arrears(PDO $pdo, int $property_id): array {
    $stmt = $pdo->prepare("
        SELECT id, type, month, year, amount, status, notes
        FROM arrears
        WHERE property_id = ?
        ORDER BY year DESC, month DESC
    ");
    $stmt->execute([$property_id]);
    return $stmt->fetchAll();
}

/**
 * Get only unpaid arrear records for a property, oldest first.
 *
 * @return array<int, array<string, mixed>>
 */
function get_unpaid_arrears(PDO $pdo, int $property_id): array {
    $stmt = $pdo->prepare("
        SELECT month, year, amount
        FROM arrears
        WHERE property_id = ? AND status = 'unpaid'
        ORDER BY year ASC, month ASC
    ");
    $stmt->execute([$property_id]);
    return $stmt->fetchAll();
}

// ═══════════════════════════════════════════════════════════════════════════
// ARREARS GENERATION
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Generate monthly arrears for all eligible properties for a given month/year.
 *
 * Eligibility:
 *  - lot_area > 0 (per_sqm mode) or any (flat_rate mode)
 *  - Not consolidated
 *  - Has a buyers_acceptance_date on or before the target month
 *  - Does not already have an arrear record for the target month
 *
 * New arrears are auto-marked 'paid' if the property has enough advance credit.
 *
 * @return int  Number of arrear records inserted
 * @throws \Exception on invalid input or missing rate setting
 */
function generate_monthly_arrears(PDO $pdo, int $month, int $year): int {
    if ($month < 1 || $month > 12 || $year < 2000) {
        throw new \Exception('Invalid month or year provided for arrears generation.');
    }

    $policy = get_billing_policy_settings($pdo);
    $target_ym = ($year * 100) + $month;
    $hoa_start_ym = ($policy['hoa_start_year'] * 100) + $policy['hoa_start_month'];
    if ($target_ym < $hoa_start_ym) {
        return 0;
    }

    $dues_product = get_active_dues_product($pdo);
    $pricing_type = $dues_product['pricing_type'];
    $unit_amount  = $dues_product['unit_amount'];
    $is_flat      = ($pricing_type === 'fixed');

    // Temporary table for eligible properties with current net balance
    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS temp_eligible_properties");
    $pdo->exec("
        CREATE TEMPORARY TABLE temp_eligible_properties (
            property_id INT PRIMARY KEY,
            lot_area DECIMAL(10,2),
            current_net_balance DECIMAL(10,2),
            buyers_acceptance_date DATE DEFAULT NULL
        )
    ");

    // SECURITY: $lot_area_filter is a hardcoded SQL fragment — never derive from user input
    $lot_area_filter = $is_flat ? '' : 'AND p.lot_area > 0';
    $sql_temp = "
        INSERT INTO temp_eligible_properties (property_id, lot_area, current_net_balance, buyers_acceptance_date)
        SELECT
            p.id, p.lot_area,
            -- FIX(financial): pre-aggregate arrears and payments in separate
            -- subqueries so neither SUM is multiplied by the other table's row
            -- count (Cartesian fan-out corrupted current_net_balance).
            (COALESCE(ar.arr_total, 0) - COALESCE(pa.pay_total, 0)),
            p.buyers_acceptance_date
        FROM properties p
        LEFT JOIN (
            SELECT a.property_id, SUM(a.amount) AS arr_total
            FROM arrears a
            WHERE LOWER(COALESCE(a.status,''))
                  NOT IN ('void','voided','cancelled','canceled','waived','writeoff')
            GROUP BY a.property_id
        ) ar ON ar.property_id = p.id
        LEFT JOIN (
            SELECT pay.property_id, SUM(pay.amount) AS pay_total
            FROM payments pay
            WHERE LOWER(pay.payment_type) IN ('monthly_dues','monthly dues')
            GROUP BY pay.property_id
        ) pa ON pa.property_id = p.id
        WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
          AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
          AND p.buyers_acceptance_date IS NOT NULL
          AND p.buyers_acceptance_date != '0000-00-00'
          AND p.buyers_acceptance_date <= LAST_DAY(CONCAT(?, '-', ?, '-01'))
          {$lot_area_filter}
          AND NOT EXISTS (
              SELECT 1 FROM arrears ea
              WHERE ea.property_id = p.id AND ea.month = ? AND ea.year = ? AND ea.type = 'dues'
          )
    ";
    $stmt = $pdo->prepare($sql_temp);
    $stmt->execute([$year, $month, $month, $year]);

    // Insert arrears, marking as 'paid' when sufficient advance credit exists
    if ($is_flat) {
        $sql_insert = "
            INSERT INTO arrears (property_id, month, year, amount, status)
            SELECT tep.property_id, ?, ?, ?,
                CASE WHEN tep.current_net_balance < 0
                          AND ABS(tep.current_net_balance) >= ?
                     THEN 'paid' ELSE 'unpaid' END
            FROM temp_eligible_properties tep
        ";
        $stmt = $pdo->prepare($sql_insert);
        $stmt->execute([$month, $year, $unit_amount, $unit_amount]);
    } else {
        $sql_insert = "
            INSERT INTO arrears (property_id, month, year, amount, status)
            SELECT tep.property_id, ?, ?, tep.lot_area * ?,
                CASE WHEN tep.current_net_balance < 0
                          AND ABS(tep.current_net_balance) >= (tep.lot_area * ?)
                     THEN 'paid' ELSE 'unpaid' END
            FROM temp_eligible_properties tep
        ";
        $stmt = $pdo->prepare($sql_insert);
        $stmt->execute([$month, $year, $unit_amount, $unit_amount]);
    }

    $rows_inserted = $stmt->rowCount();

    // Pro-rate first-month arrears when acceptance date is mid-month
    $prorate_enabled = get_setting($pdo, 'prorate_first_month') === '1';
    if ($prorate_enabled && $rows_inserted > 0) {
        $days_in_month = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
        // Update arrears where the property's acceptance month/year matches the billing month/year
        // Pro-rated amount = full_amount * (remaining_days / total_days)
        // remaining_days = total_days - (acceptance_day - 1)
        $pdo->prepare("
            UPDATE arrears ar
            INNER JOIN temp_eligible_properties tep ON ar.property_id = tep.property_id
            SET ar.amount = ROUND(ar.amount * (? - DAY(tep.buyers_acceptance_date) + 1) / ?, 2),
                ar.notes  = CONCAT('Pro-rated: ', (? - DAY(tep.buyers_acceptance_date) + 1), '/', ?, ' days')
            WHERE ar.month = ?
              AND ar.year = ?
              AND ar.type = 'dues'
              AND MONTH(tep.buyers_acceptance_date) = ?
              AND YEAR(tep.buyers_acceptance_date) = ?
              AND DAY(tep.buyers_acceptance_date) > 1
        ")->execute([
            $days_in_month, $days_in_month,
            $days_in_month, $days_in_month,
            $month, $year,
            $month, $year,
        ]);
    }

    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS temp_eligible_properties");

    return $rows_inserted;
}

/**
 * Generate all missing arrears for a single property from its acceptance date through the month the HOA's
 * billing rule says is being billed today (mod_billing_period_offset: prior, current or advance).
 *
 * Used when manually adding a property with a buyers_acceptance_date already set.
 * Applies billing mode, pro-rating, and advance-credit auto-pay.
 *
 * @param PDO $pdo
 * @param int $property_id
 * @return array{generated: int, total_amount: string, months: list<array{month: int, year: int, amount: string}>, note?: ?string}
 */
function generate_arrears_for_single_property(PDO $pdo, int $property_id, ?string $today_iso = null): array {
    $stmt = $pdo->prepare(
        "SELECT id, lot_area, buyers_acceptance_date, consolidated_with_id, model
         FROM properties WHERE id = ? LIMIT 1"
    );
    $stmt->execute([$property_id]);
    $prop = $stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$prop) {
        return ['generated' => 0, 'total_amount' => '0.00', 'months' => []];
    }

    $bad = $prop['buyers_acceptance_date'] ?? '';
    if (empty($bad) || $bad === '0000-00-00') {
        return ['generated' => 0, 'total_amount' => '0.00', 'months' => []];
    }
    // Skip consolidated secondary lots
    if (!empty($prop['consolidated_with_id']) && (int)$prop['consolidated_with_id'] > 0) {
        return ['generated' => 0, 'total_amount' => '0.00', 'months' => []];
    }
    if (stripos($prop['model'] ?? '', 'CONSOLIDATED') !== false) {
        return ['generated' => 0, 'total_amount' => '0.00', 'months' => []];
    }

    $dues_product = get_active_dues_product($pdo);
    $lot_area     = (float)($prop['lot_area'] ?? 0);
    $is_flat      = ($dues_product['pricing_type'] === 'fixed');

    if (!$is_flat && $lot_area <= 0) {
        return ['generated' => 0, 'total_amount' => '0.00', 'months' => []];
    }

    // Which months are owed today comes from the shared planner (the HOA's billing-month rule decides the last one).
    $plan = plan_dues_months($pdo, $dues_product, $lot_area, (string)$bad, $today_iso);

    // Only an existing DUES row counts: a fine or penalty row for the same month must not hide the dues.
    $chk_stmt = $pdo->prepare("SELECT COUNT(*) FROM arrears WHERE property_id = ? AND month = ? AND year = ? AND type = 'dues'");
    $ins_stmt = $pdo->prepare(
        "INSERT INTO arrears (property_id, month, year, amount, status, type, notes) VALUES (?, ?, ?, ?, 'unpaid', 'dues', ?)"
    );

    $generated    = 0;
    $total_amount = '0.00';
    $months       = [];
    foreach ($plan['rows'] as $row) {
        $chk_stmt->execute([$property_id, $row['month'], $row['year']]);
        if ((int)$chk_stmt->fetchColumn() > 0) {
            continue;
        }
        $ins_stmt->execute([$property_id, $row['month'], $row['year'], $row['amount'], $row['notes']]);
        $generated++;
        $total_amount = bcadd($total_amount, $row['amount'], 2);
        $months[]     = ['month' => $row['month'], 'year' => $row['year'], 'amount' => $row['amount']];
    }

    $result = ['generated' => $generated, 'total_amount' => $total_amount, 'months' => $months];
    if ($generated === 0 && $plan['rows'] === []) {
        // Nothing is due yet under the HOA's billing rule: say why instead of leaving the officer guessing.
        $result['note'] = billing_rule_not_yet_message($plan);
    }
    return $result;
}

/**
 * Preview arrears that would be generated for a property based on lot area and acceptance date.
 *
 * Does NOT insert anything — read-only preview for the Add Property form.
 *
 * @return array{month_count: int, total_amount: string, monthly_amount: string, first_month_amount: string|null, range_label: ?string, message: ?string}
 */
function preview_arrears_for_property(PDO $pdo, float $lot_area, string $acceptance_date, ?string $today_iso = null): array {
    $result = [
        'month_count' => 0, 'total_amount' => '0.00', 'monthly_amount' => '0.00', 'first_month_amount' => null,
        'range_label' => null, 'message' => null,
    ];

    if (empty($acceptance_date) || $acceptance_date === '0000-00-00') {
        return $result;
    }

    $plan = plan_dues_months($pdo, get_active_dues_product($pdo), $lot_area, $acceptance_date, $today_iso);
    $result['monthly_amount'] = $plan['monthly'];

    $rows = $plan['rows'];
    if ($rows === []) {
        // Either nothing is owed yet under the billing rule, or the lot cannot be priced (no area on a per-sqm rate).
        $result['message'] = bccomp($plan['monthly'], '0', 2) > 0 ? billing_rule_not_yet_message($plan) : null;
        return $result;
    }

    $total = '0.00';
    foreach ($rows as $row) {
        $total = bcadd($total, $row['amount'], 2);
    }
    $first = $rows[0];
    $last  = $rows[count($rows) - 1];
    $first_label = date('F Y', mktime(12, 0, 0, $first['month'], 1, $first['year']));
    $last_label  = date('F Y', mktime(12, 0, 0, $last['month'], 1, $last['year']));

    $result['month_count']        = count($rows);
    $result['total_amount']       = $total;
    $result['first_month_amount'] = $first['amount'];
    $result['range_label']        = $first_label === $last_label ? $first_label : "{$first_label} to {$last_label}";

    return $result;
}

/**
 * Create/update the MySQL event that generates arrears daily at the cutoff time.
 *
 * @return bool  True on success, false if DB user lacks EVENT privilege
 */
function apply_arrears_event(PDO $pdo): bool {
    try {
        $cutoff_time = get_setting($pdo, 'soa_cutoff_time') ?: '00:00';
        if (!preg_match('/^\d{1,2}:\d{2}$/', $cutoff_time)) {
            $cutoff_time = '00:00';
        }
        [$eh, $em] = array_map('intval', explode(':', $cutoff_time));

        $next = new \DateTime('today');
        $next->setTime($eh, $em, 0);
        if ($next <= new \DateTime()) {
            $next->modify('+1 day');
        }
        $starts = $next->format('Y-m-d H:i:s');

        $event_sql = "
            CREATE EVENT IF NOT EXISTS `generate_monthly_arrears_event`
              ON SCHEDULE EVERY 1 DAY STARTS '{$starts}'
              ON COMPLETION PRESERVE ENABLE
            DO
            main_block: BEGIN
                DECLARE v_pricing_type     VARCHAR(20);
                DECLARE v_unit_amount      DECIMAL(10,2);
                DECLARE v_current_date     DATE;
                DECLARE v_cutoff_day       INT;
                DECLARE v_bill_month       INT;
                DECLARE v_bill_year        INT;
                DECLARE v_hoa_start_month  INT;
                DECLARE v_hoa_start_year   INT;
                DECLARE v_rule             VARCHAR(20);
                DECLARE v_shift            INT;

                SET v_current_date = CURDATE();

                SELECT CAST(setting_value AS UNSIGNED) INTO v_cutoff_day
                  FROM settings WHERE setting_key = 'soa_cutoff_day';
                IF v_cutoff_day IS NULL OR v_cutoff_day < 1 OR v_cutoff_day > 31 THEN
                    SET v_cutoff_day = 17;
                END IF;

                IF DAY(v_current_date) <> LEAST(v_cutoff_day, DAY(LAST_DAY(v_current_date))) THEN
                    LEAVE main_block;
                END IF;

                /* The month billed follows the HOA's billing-month rule (same as get_default_billing_period):
                   prior = last month (default), current = this month, advance = next month. */
                SELECT setting_value INTO v_rule FROM settings WHERE setting_key = 'mod_billing_period_offset';
                SET v_shift = CASE v_rule WHEN 'current' THEN 0 WHEN 'advance' THEN 1 ELSE -1 END;
                SET v_bill_month = MONTH(DATE_ADD(v_current_date, INTERVAL v_shift MONTH));
                SET v_bill_year  = YEAR(DATE_ADD(v_current_date, INTERVAL v_shift MONTH));

                                SELECT CAST(setting_value AS UNSIGNED) INTO v_hoa_start_month
                                    FROM settings WHERE setting_key = 'hoa_billing_start_month';
                                SELECT CAST(setting_value AS UNSIGNED) INTO v_hoa_start_year
                                    FROM settings WHERE setting_key = 'hoa_billing_start_year';
                                IF v_hoa_start_month IS NULL OR v_hoa_start_month < 1 OR v_hoa_start_month > 12 THEN
                                        SET v_hoa_start_month = 1;
                                END IF;
                                IF v_hoa_start_year IS NULL OR v_hoa_start_year < 2000 OR v_hoa_start_year > 2100 THEN
                                        SET v_hoa_start_year = 2000;
                                END IF;

                                IF (v_bill_year * 100 + v_bill_month) < (v_hoa_start_year * 100 + v_hoa_start_month) THEN
                                        LEAVE main_block;
                                END IF;

                /* Read pricing from products_services catalog (single source of truth) */
                SELECT pricing_type, unit_amount INTO v_pricing_type, v_unit_amount
                  FROM products_services
                  WHERE code = 'MONTHLY_DUES' AND status = 'active'
                  LIMIT 1;

                IF v_pricing_type IS NULL OR v_unit_amount IS NULL OR v_unit_amount <= 0 THEN
                    /* No valid catalog product — cannot generate arrears */
                    LEAVE main_block;
                END IF;

                CREATE TEMPORARY TABLE IF NOT EXISTS temp_eligible_properties (
                    property_id         INT PRIMARY KEY,
                    lot_area            DECIMAL(10,2),
                    current_net_balance DECIMAL(10,2)
                );
                TRUNCATE TABLE temp_eligible_properties;

                INSERT INTO temp_eligible_properties (property_id, lot_area, current_net_balance)
                SELECT p.id, p.lot_area,
                    /* FIX(financial): pre-aggregate arrears and payments separately
                       so neither SUM is multiplied by the other table's row count
                       (Cartesian fan-out corrupted current_net_balance). */
                    (COALESCE(ar.arr_total, 0) - COALESCE(pa.pay_total, 0))
                FROM properties p
                LEFT JOIN (
                    SELECT a.property_id, SUM(a.amount) AS arr_total
                    FROM arrears a
                    WHERE a.status != 'voided'
                    GROUP BY a.property_id
                ) ar ON ar.property_id = p.id
                LEFT JOIN (
                    SELECT pay.property_id, SUM(pay.amount) AS pay_total
                    FROM payments pay
                    WHERE pay.payment_type = 'monthly_dues'
                    GROUP BY pay.property_id
                ) pa ON pa.property_id = p.id
                WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
                  AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
                  AND p.buyers_acceptance_date IS NOT NULL
                  AND p.buyers_acceptance_date != '0000-00-00'
                  AND p.buyers_acceptance_date <= LAST_DAY(CONCAT(v_bill_year, '-', LPAD(v_bill_month, 2, '0'), '-01'))
                  AND (v_pricing_type = 'fixed' OR p.lot_area > 0)
                  AND NOT EXISTS (
                      SELECT 1 FROM arrears ea
                      WHERE ea.property_id = p.id
                        AND ea.month = v_bill_month AND ea.year = v_bill_year
                        AND ea.type = 'dues'
                  );

                IF v_pricing_type = 'fixed' THEN
                    INSERT INTO arrears (property_id, month, year, amount, status)
                    SELECT tep.property_id, v_bill_month, v_bill_year, v_unit_amount,
                        CASE WHEN tep.current_net_balance < 0
                                  AND ABS(tep.current_net_balance) >= v_unit_amount
                             THEN 'paid' ELSE 'unpaid' END
                    FROM temp_eligible_properties tep;
                ELSE
                    INSERT INTO arrears (property_id, month, year, amount, status)
                    SELECT tep.property_id, v_bill_month, v_bill_year, tep.lot_area * v_unit_amount,
                        CASE WHEN tep.current_net_balance < 0
                                  AND ABS(tep.current_net_balance) >= (tep.lot_area * v_unit_amount)
                             THEN 'paid' ELSE 'unpaid' END
                    FROM temp_eligible_properties tep;
                END IF;

                DROP TEMPORARY TABLE IF EXISTS temp_eligible_properties;
            END main_block
        ";

        try {
            $pdo->exec("SET GLOBAL event_scheduler = ON");
        } catch (\Throwable $ignore) {
        }

        $pdo->exec("DROP EVENT IF EXISTS `generate_monthly_arrears_event`");
        $pdo->exec($event_sql);
        return true;
    } catch (\Throwable $e) {
        error_log('apply_arrears_event failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Auto-generate arrears for the billing month if not yet present.
 *
 * Called on every admin/superadmin page load. Completely replaces the
 * old JS-based timing logic.
 *
 * @return array{generated: int, months: list<string>, skipped: bool}
 */
function auto_generate_arrears_if_needed(PDO $pdo, int $user_id, ?string $today_iso = null): array {
    $result = ['generated' => 0, 'months' => [], 'skipped' => true];

    $now        = $today_iso ? strtotime($today_iso . ' 12:00:00') : time();
    $cutoff_day = (int)(get_setting($pdo, 'soa_cutoff_day') ?: 17);
    $today_day  = (int)date('j', $now);

    // Clamp cutoff to last day of month for short months
    $last_day_of_month = (int)date('t', $now);
    $effective_cutoff  = min($cutoff_day, $last_day_of_month);

    if ($today_day < $effective_cutoff) {
        return $result;
    }

    // On the exact cutoff day, respect the configured time
    if ($today_day === $effective_cutoff) {
        $cutoff_time = get_setting($pdo, 'soa_cutoff_time') ?: '00:00';
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $cutoff_time, $tm)) {
            $cutoff_minutes  = (int)$tm[1] * 60 + (int)$tm[2];
            $current_minutes = (int)date('G', $now) * 60 + (int)date('i', $now);
            if ($current_minutes < $cutoff_minutes) {
                return $result;
            }
        }
    }

    // The month being billed follows the HOA's billing-month rule (Settings > Billing and Fees): the month after,
    // the same month, or the month before. It used to be hard-wired to "previous month", whatever the HOA chose.
    $billing       = get_default_billing_period($pdo, $today_iso);
    $billing_month = (int)$billing['month'];
    $billing_year  = (int)$billing['year'];

    // Check if billing month already has dues. A fine or penalty row for that month is not dues and must not stop
    // the month from being billed.
    $chk = $pdo->prepare(
        "SELECT COUNT(*) FROM arrears
         WHERE month = ? AND year = ? AND type = 'dues'
           AND LOWER(COALESCE(status,''))
               NOT IN ('void','voided','cancelled','canceled','waived','writeoff')"
    );
    $chk->execute([$billing_month, $billing_year]);

    if ((int)$chk->fetchColumn() > 0) {
        return $result;
    }

    $count       = generate_monthly_arrears($pdo, $billing_month, $billing_year);
    $month_label = \DateTime::createFromFormat('!m', (string)$billing_month)->format('F')
                 . ' ' . $billing_year;

    if ($count > 0) {
        $pdo->prepare(
            "INSERT INTO system_log (log_key, log_value, created_at) VALUES ('last_arrears_generation', NOW(), NOW())"
        )->execute();
        log_action($pdo, $user_id, 'ARREARS_GENERATE',
            "Auto-generated arrears on login for: {$month_label}. Properties: {$count}");

        $result['generated'] = $count;
        $result['months']    = [$month_label];
        $result['skipped']   = false;
    }

    return $result;
}

// ═══════════════════════════════════════════════════════════════════════════
// PENALTY ENGINE
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Read penalty-related settings with safe defaults.
 *
 * @return array{enabled:bool, type:string, rate:string, grace_days:int, cap_pct:string, trigger_day:int, compounding:string}
 */
function get_penalty_settings(PDO $pdo): array {
    $enabled     = get_setting($pdo, 'penalty_enabled') === '1';
    $type        = get_setting($pdo, 'penalty_type') ?: 'percentage';
    $rate        = get_setting($pdo, 'penalty_rate') ?: '2.00';
    $grace_days  = (int)(get_setting($pdo, 'penalty_grace_days') ?: 30);
    $cap_pct     = get_setting($pdo, 'penalty_cap_pct') ?: '0';
    $trigger_day = (int)(get_setting($pdo, 'penalty_trigger_day') ?: 1);
    $compounding = get_setting($pdo, 'penalty_compounding') ?: 'simple';

    if (!is_numeric($rate) || bccomp($rate, '0', 2) < 0) {
        $rate = '2.00';
    }
    if (!is_numeric($cap_pct) || bccomp($cap_pct, '0', 2) < 0) {
        $cap_pct = '0';
    }
    if ($grace_days < 0) {
        $grace_days = 0;
    }
    if ($trigger_day < 1 || $trigger_day > 28) {
        $trigger_day = 1;
    }
    if (!in_array($type, ['percentage', 'fixed'], true)) {
        $type = 'percentage';
    }
    if (!in_array($compounding, ['simple', 'compound'], true)) {
        $compounding = 'simple';
    }

    return [
        'enabled'     => $enabled,
        'type'        => $type,
        'rate'        => $rate,
        'grace_days'  => $grace_days,
        'cap_pct'     => $cap_pct,
        'trigger_day' => $trigger_day,
        'compounding' => $compounding,
    ];
}

/**
 * Generate penalty arrear rows for all overdue unpaid dues.
 *
 * Runs monthly (on penalty_trigger_day). For each unpaid dues arrear that
 * has exceeded the grace period, inserts a penalty arrear row with
 * type='penalty' and source_arrear_id pointing to the original dues.
 *
 * Penalty is calculated as:
 * - Simple:   rate % of original dues amount (or fixed amount)
 * - Compound: rate % of (original dues + sum of existing unpaid penalties)
 *
 * Capped at penalty_cap_pct % of the original dues (0 = no cap).
 *
 * @param PDO $pdo
 * @param int $target_month Month to generate penalties for (current month)
 * @param int $target_year  Year to generate penalties for (current year)
 * @return int Number of penalty rows inserted
 */
function generate_penalty_arrears(PDO $pdo, int $target_month, int $target_year): int {
    $ps = get_penalty_settings($pdo);
    if (!$ps['enabled']) {
        return 0;
    }

    $rate        = $ps['rate'];
    $type        = $ps['type'];
    $grace_days  = $ps['grace_days'];
    $cap_pct     = $ps['cap_pct'];
    $compounding = $ps['compounding'];

    // Find all unpaid dues arrears that have exceeded the grace period
    // and don't already have a penalty for this target month/year.
    //
    // Grace period: arrear billing date + grace_days < today.
    // We approximate the billing date as the last day of the arrear's month/year.
    $stmt = $pdo->prepare("
        SELECT a.id, a.property_id, a.amount, a.month, a.year
        FROM arrears a
        WHERE a.type = 'dues'
          AND a.status = 'unpaid'
          AND DATEDIFF(CURDATE(), LAST_DAY(CONCAT(a.year, '-', LPAD(a.month, 2, '0'), '-01'))) > ?
          AND NOT EXISTS (
              SELECT 1 FROM arrears p
              WHERE p.source_arrear_id = a.id
                AND p.type = 'penalty'
                AND p.month = ?
                AND p.year = ?
          )
        ORDER BY a.year ASC, a.month ASC
    ");
    $stmt->execute([$grace_days, $target_month, $target_year]);
    $qualifying = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    if (empty($qualifying)) {
        return 0;
    }

    // For compound mode, pre-fetch existing penalty totals per source arrear
    $existing_penalties = [];
    if ($compounding === 'compound') {
        $source_ids = array_column($qualifying, 'id');
        $placeholders = implode(',', array_fill(0, count($source_ids), '?'));
        $ep_stmt = $pdo->prepare("
            SELECT source_arrear_id, COALESCE(SUM(amount), 0) AS total_penalties
            FROM arrears
            WHERE type = 'penalty'
              AND status = 'unpaid'
              AND source_arrear_id IN ({$placeholders})
            GROUP BY source_arrear_id
        ");
        $ep_stmt->execute($source_ids);
        foreach ($ep_stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $existing_penalties[(int)$row['source_arrear_id']] = $row['total_penalties'];
        }
    }

    // Also pre-fetch total penalties (paid + unpaid) for cap calculation
    $total_penalties_all = [];
    if (bccomp($cap_pct, '0', 2) > 0) {
        $source_ids = array_column($qualifying, 'id');
        $placeholders = implode(',', array_fill(0, count($source_ids), '?'));
        $tp_stmt = $pdo->prepare("
            SELECT source_arrear_id, COALESCE(SUM(amount), 0) AS total_penalties
            FROM arrears
            WHERE type = 'penalty'
              AND source_arrear_id IN ({$placeholders})
            GROUP BY source_arrear_id
        ");
        $tp_stmt->execute($source_ids);
        foreach ($tp_stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $total_penalties_all[(int)$row['source_arrear_id']] = $row['total_penalties'];
        }
    }

    $insert_stmt = $pdo->prepare("
        INSERT IGNORE INTO arrears (type, property_id, month, year, amount, status, source_arrear_id, notes)
        VALUES ('penalty', ?, ?, ?, ?, 'unpaid', ?, ?)
    ");

    $count = 0;
    $pdo->beginTransaction();
    try {
        foreach ($qualifying as $arrear) {
            $arrear_id      = (int)$arrear['id'];
            $property_id    = (int)$arrear['property_id'];
            $original_amount = $arrear['amount'];

            // Calculate penalty amount
            if ($type === 'fixed') {
                $penalty_amount = $rate;
            } elseif ($compounding === 'compound') {
                // Compound: rate % of (original + existing unpaid penalties)
                $existing = $existing_penalties[$arrear_id] ?? '0.00';
                $base = bcadd($original_amount, $existing, 2);
                $penalty_amount = bcdiv(bcmul($base, $rate, 4), '100', 2);
            } else {
                // Simple: rate % of original amount
                $penalty_amount = bcdiv(bcmul($original_amount, $rate, 4), '100', 2);
            }

            // Apply cap if configured
            if (bccomp($cap_pct, '0', 2) > 0) {
                $max_total = bcdiv(bcmul($original_amount, $cap_pct, 4), '100', 2);
                $already_penalized = $total_penalties_all[$arrear_id] ?? '0.00';
                $remaining_cap = bcsub($max_total, $already_penalized, 2);

                if (bccomp($remaining_cap, '0', 2) <= 0) {
                    // Already at cap — skip this arrear
                    continue;
                }
                if (bccomp($penalty_amount, $remaining_cap, 2) > 0) {
                    $penalty_amount = $remaining_cap;
                }
            }

            // Don't insert zero or negative penalties
            if (bccomp($penalty_amount, '0.01', 2) < 0) {
                continue;
            }

            $arrear_label = date('F Y', mktime(0, 0, 0, (int)$arrear['month'], 1, (int)$arrear['year']));
            $note = "Late penalty for {$arrear_label} dues";

            $insert_stmt->execute([
                $property_id,
                $target_month,
                $target_year,
                $penalty_amount,
                $arrear_id,
                $note,
            ]);
            $count++;
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('generate_penalty_arrears failed: ' . $e->getMessage());
        return 0;
    }

    return $count;
}

/**
 * Auto-generate penalty arrears if today is the penalty trigger day.
 *
 * Called from auto_check_arrears API after arrears generation.
 *
 * @return array{generated: int, skipped: bool}
 */
function auto_generate_penalties_if_needed(PDO $pdo, int $user_id): array {
    $result = ['generated' => 0, 'skipped' => true];

    // Note: penalties are available on every plan in the unified Community
    // model; the previous Standard-plan block has been removed.

    $ps = get_penalty_settings($pdo);
    if (!$ps['enabled']) {
        return $result;
    }

    $today_day = (int)date('j');
    if ($today_day !== $ps['trigger_day']) {
        return $result;
    }

    // Check if already run this month
    $now_month = (int)date('n');
    $now_year  = (int)date('Y');

    $chk = $pdo->prepare(
        "SELECT COUNT(*) FROM arrears
         WHERE type = 'penalty' AND month = ? AND year = ?"
    );
    $chk->execute([$now_month, $now_year]);
    if ((int)$chk->fetchColumn() > 0) {
        return $result;
    }

    $count = generate_penalty_arrears($pdo, $now_month, $now_year);

    if ($count > 0) {
        $month_label = date('F Y');
        log_action($pdo, $user_id, 'PENALTY_GENERATE',
            "Auto-generated {$count} penalty arrears for {$month_label}.");
        $result['generated'] = $count;
        $result['skipped']   = false;
    }

    return $result;
}

// ═══════════════════════════════════════════════════════════════════════════
// DELINQUENCY STANDING
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Resolve billing-policy settings with safe defaults.
 *
 * @return array{hoa_start_month:int, hoa_start_year:int, delinquency_threshold:int, membership_affects_standing:bool}
 */
function get_billing_policy_settings(PDO $pdo): array {
    $hoa_start_month = (int)(get_setting($pdo, 'hoa_billing_start_month') ?: 1);
    $hoa_start_year = (int)(get_setting($pdo, 'hoa_billing_start_year') ?: 2000);
    // mod_good_standing_max_arrears_months (Module Mgmt) overrides
    // delinquency_unpaid_months_threshold (legacy setting) when present.
    $modThreshold = (int)(get_setting($pdo, 'mod_good_standing_max_arrears_months') ?: 0);
    $delinquency_threshold = $modThreshold > 0
        ? $modThreshold
        : (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
    $membership_affects = get_setting($pdo, 'membership_fee_affects_standing') === '1';

    if ($hoa_start_month < 1 || $hoa_start_month > 12) {
        $hoa_start_month = 1;
    }
    if ($hoa_start_year < 2000 || $hoa_start_year > 2100) {
        $hoa_start_year = 2000;
    }
    if ($delinquency_threshold < 1 || $delinquency_threshold > 24) {
        $delinquency_threshold = 4;
    }

    return [
        'hoa_start_month' => $hoa_start_month,
        'hoa_start_year' => $hoa_start_year,
        'delinquency_threshold' => $delinquency_threshold,
        'membership_affects_standing' => $membership_affects,
    ];
}

/**
 * Inclusive start / exclusive end for a calendar month (index-friendly).
 *
 * @return array{0: string, 1: string} [start Y-m-d, endExclusive Y-m-d]
 */
function hoa_month_range(int $year, int $month): array {
    $month = max(1, min(12, $month));
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end   = (new \DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
    return [$start, $end];
}

/**
 * Inclusive start / exclusive end for a calendar year.
 *
 * @return array{0: string, 1: string}
 */
function hoa_year_range(int $year): array {
    return [sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)];
}

/**
 * Canonical standing for one property from an already-filtered ledger slice.
 *
 * @param array<string, mixed> $prop
 * @param list<array<string, mixed>> $prop_arrears arrears billed through as-of (hoa-start already applied)
 * @param array<string, mixed> $policy
 * @return array<string, mixed>
 */
function hoa_compute_standing_row(
    array $prop,
    array $prop_arrears,
    float $total_paid,
    bool $has_terms,
    bool $pt_good_standing,
    array $policy,
    int $as_of_ym,
    int $hoa_start_ym,
    string $as_of_date
): array {
    $pid        = (int)$prop['id'];
    $acceptance = (string)($prop['buyers_acceptance_date'] ?? '');
    $is_na      = $acceptance === '' || $acceptance === '0000-00-00';

    if (!$is_na && $as_of_ym < $hoa_start_ym) {
        $is_na = true;
    }
    if (!$is_na && $acceptance > $as_of_date) {
        $is_na = true;
    }

    $total_charges = 0.0;
    foreach ($prop_arrears as $a) {
        $total_charges += (float)$a['amount'];
    }

    $balance = round($total_charges - $total_paid, 2);
    if ($balance < 0) {
        $balance = 0.0;
    }

    $remaining     = $total_paid;
    $unpaid_months = 0;
    foreach ($prop_arrears as $a) {
        if (($a['type'] ?? 'dues') !== 'dues') {
            continue;
        }
        $amt = (float)$a['amount'];
        if ($remaining >= $amt) {
            $remaining -= $amt;
        } else {
            $unpaid_months++;
        }
    }

    $is_membership_unpaid = $policy['membership_affects_standing']
        && (empty($prop['membership_fee_paid']) || (int)$prop['membership_fee_paid'] === 0);

    $is_delinquent = !$is_na
        && (($unpaid_months >= $policy['delinquency_threshold'] && $balance > 0.01) || $is_membership_unpaid);

    $is_on_terms = $is_delinquent && $has_terms;
    if ($is_on_terms && $pt_good_standing) {
        $is_delinquent = false;
    }

    if ($is_na) {
        $standing = 'na';
    } elseif ($is_on_terms) {
        $standing = 'on_terms';
    } elseif ($is_delinquent) {
        $standing = 'delinquent';
    } else {
        $standing = 'good_standing';
    }

    $owner_name = trim(($prop['last_name'] ?? '') . ', ' . ($prop['first_name'] ?? ''));

    return [
        'property_id'         => $pid,
        'block'               => $prop['block'] ?? '',
        'lot'                 => $prop['lot'] ?? '',
        'owner_name'          => $owner_name,
        'unpaid_months'       => $unpaid_months,
        'total_arrears'       => $balance,
        'standing'            => $standing,
        'membership_fee_paid' => $is_membership_unpaid ? 0 : 1,
        'has_payment_terms'   => $has_terms ? 1 : 0,
    ];
}

/**
 * Load one property's standing inputs once (for history walks).
 *
 * @return array<string, mixed>|null
 */
function hoa_load_property_standing_ledger(PDO $pdo, int $property_id): ?array {
    $stmt = $pdo->prepare(
        "SELECT p.id, p.block, p.lot, p.buyers_acceptance_date, p.membership_fee_paid,
                o.first_name, o.last_name
         FROM properties p
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE p.id = ?
         LIMIT 1"
    );
    $stmt->execute([$property_id]);
    $prop = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prop) {
        return null;
    }

    $policy       = get_billing_policy_settings($pdo);
    $hoa_start_ym = ($policy['hoa_start_year'] * 100) + $policy['hoa_start_month'];

    $arrears_stmt = $pdo->prepare(
        "SELECT month, year, amount, type
         FROM arrears
         WHERE property_id = ?
           AND status != 'voided'
           AND (year > ? OR (year = ? AND month >= ?))
         ORDER BY year, month"
    );
    $arrears_stmt->execute([
        $property_id,
        $policy['hoa_start_year'],
        $policy['hoa_start_year'],
        $policy['hoa_start_month'],
    ]);

    $pay_stmt = $pdo->prepare(
        "SELECT amount, payment_date
         FROM payments
         WHERE property_id = ?
           AND LOWER(payment_type) IN ('monthly_dues','monthly dues')
         ORDER BY payment_date, id"
    );
    $pay_stmt->execute([$property_id]);

    $terms_stmt = $pdo->prepare("SELECT 1 FROM payment_terms WHERE property_id = ? AND status = 'active' LIMIT 1");
    $terms_stmt->execute([$property_id]);

    return [
        'prop'             => $prop,
        'arrears'          => $arrears_stmt->fetchAll(PDO::FETCH_ASSOC),
        'payments'         => $pay_stmt->fetchAll(PDO::FETCH_ASSOC),
        'has_terms'        => (bool)$terms_stmt->fetchColumn(),
        'pt_good_standing' => get_setting($pdo, 'payment_terms_good_standing') === '1',
        'policy'           => $policy,
        'hoa_start_ym'     => $hoa_start_ym,
    ];
}

/**
 * Standing for one property as of a date, without scanning the rest of the estate.
 *
 * @return array<string, mixed>|null
 */
function calculate_standing_for_property(PDO $pdo, int $property_id, string $date, ?array $ledger = null): ?array {
    $ledger = $ledger ?? hoa_load_property_standing_ledger($pdo, $property_id);
    if ($ledger === null) {
        return null;
    }

    $dt          = new \DateTime($date);
    $as_of_year  = (int)$dt->format('Y');
    $as_of_month = (int)$dt->format('n');
    $as_of_ym    = ($as_of_year * 100) + $as_of_month;

    $prop_arrears = [];
    foreach ($ledger['arrears'] as $a) {
        if ((int)$a['year'] < $as_of_year
            || ((int)$a['year'] === $as_of_year && (int)$a['month'] <= $as_of_month)
        ) {
            $prop_arrears[] = $a;
        }
    }

    $total_paid = 0.0;
    foreach ($ledger['payments'] as $pay) {
        if (($pay['payment_date'] ?? '') <= $date) {
            $total_paid += (float)$pay['amount'];
        }
    }

    return hoa_compute_standing_row(
        $ledger['prop'],
        $prop_arrears,
        $total_paid,
        (bool)$ledger['has_terms'],
        (bool)$ledger['pt_good_standing'],
        $ledger['policy'],
        $as_of_ym,
        (int)$ledger['hoa_start_ym'],
        $date
    );
}

/**
 * Calculate standing for ALL properties as of a specific date.
 *
 * @return array<int, array<string, mixed>>
 */
function calculate_standing_as_of(PDO $pdo, string $date): array {
    $dt           = new \DateTime($date);
    $as_of_year   = (int)$dt->format('Y');
    $as_of_month  = (int)$dt->format('n');
    $as_of_ym     = ($as_of_year * 100) + $as_of_month;
    $policy       = get_billing_policy_settings($pdo);
    $hoa_start_ym = ($policy['hoa_start_year'] * 100) + $policy['hoa_start_month'];

    // All non-consolidated properties
    $props = $pdo->query("
        SELECT p.id, p.block, p.lot, p.buyers_acceptance_date, p.membership_fee_paid,
               o.first_name, o.last_name
        FROM properties p
        LEFT JOIN owners o ON p.owner_id = o.id
        WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
          -- FIX(logic): treat consolidated_with_id = 0 as non-consolidated,
          -- matching the arrears generators, so billed 0-valued properties are
          -- not silently dropped from standing/delinquency reports.
          AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
        ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
    ")->fetchAll(PDO::FETCH_ASSOC);

    // All non-voided arrears billed up to the date
    $arrears_stmt = $pdo->prepare("
        SELECT property_id, month, year, amount, type
        FROM arrears
        WHERE status != 'voided'
                    AND (year > ? OR (year = ? AND month >= ?))
          AND (year < ? OR (year = ? AND month <= ?))
        ORDER BY property_id, year, month
    ");
        $arrears_stmt->execute([
                $policy['hoa_start_year'], $policy['hoa_start_year'], $policy['hoa_start_month'],
                $as_of_year, $as_of_year, $as_of_month,
        ]);

    $arrears_by_prop = [];
    foreach ($arrears_stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $arrears_by_prop[(int)$a['property_id']][] = $a;
    }

    // All dues payments made on or before the date
    $pay_stmt = $pdo->prepare("
        SELECT property_id, SUM(amount) as total_paid
        FROM payments
        WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues')
          AND payment_date <= ?
        GROUP BY property_id
    ");
    $pay_stmt->execute([$date]);

    $payments_by_prop = [];
    foreach ($pay_stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $payments_by_prop[(int)$p['property_id']] = (float)$p['total_paid'];
    }

    // Active payment terms
    $terms_map = [];
    foreach ($pdo->query("SELECT property_id FROM payment_terms WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $terms_map[(int)$t['property_id']] = true;
    }
    $pt_good_standing = get_setting($pdo, 'payment_terms_good_standing') === '1';

    $results = [];
    foreach ($props as $prop) {
        $pid = (int)$prop['id'];
        $results[] = hoa_compute_standing_row(
            $prop,
            $arrears_by_prop[$pid] ?? [],
            (float)($payments_by_prop[$pid] ?? 0.0),
            isset($terms_map[$pid]),
            $pt_good_standing,
            $policy,
            $as_of_ym,
            $hoa_start_ym,
            $date
        );
    }

    return $results;
}

/**
 * Calculate delinquency standing trend over N months.
 *
 * @return array<int, array{label: string, month: int, year: int, delinquent: int,
 *                          good_standing: int, on_terms: int, na: int, billable: int}>
 */
function calculate_standing_trend(PDO $pdo, int $months = 12, ?string $end_date = null): array {
    $end_date = $end_date ?? date('Y-m-d');
    $end_dt   = new \DateTime($end_date);
    $policy   = get_billing_policy_settings($pdo);
    $hoa_start_ym = ($policy['hoa_start_year'] * 100) + $policy['hoa_start_month'];

    // Build month list (last day of each)
    $month_list = [];
    $dt = clone $end_dt;
    $dt->modify('last day of this month');
    for ($i = 0; $i < $months; $i++) {
        $month_list[] = [
            'label'    => $dt->format('M Y'),
            'year'     => (int)$dt->format('Y'),
            'month'    => (int)$dt->format('n'),
            'end_date' => $dt->format('Y-m-d'),
        ];
        $dt->modify('first day of this month');
        $dt->modify('-1 day');
    }
    $month_list = array_reverse($month_list);

    // Load properties
    $props = $pdo->query("
        SELECT p.id, p.buyers_acceptance_date, p.membership_fee_paid
        FROM properties p
        WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
          -- FIX(logic): treat consolidated_with_id = 0 as non-consolidated,
          -- matching the arrears generators, so billed 0-valued properties are
          -- not silently dropped from standing/delinquency reports.
          AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Load arrears
    $arrears_by_prop = [];
    foreach ($pdo->query("
        SELECT property_id, month, year, amount, type
        FROM arrears
        WHERE status != 'voided'
          AND (year > {$policy['hoa_start_year']} OR (year = {$policy['hoa_start_year']} AND month >= {$policy['hoa_start_month']}))
        ORDER BY property_id, year, month
    ")->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $arrears_by_prop[(int)$a['property_id']][] = $a;
    }

    // Load payments with dates
    $payments_by_prop = [];
    foreach ($pdo->query("
        SELECT property_id, amount, payment_date
        FROM payments
        WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues')
        ORDER BY property_id, payment_date
    ")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $payments_by_prop[(int)$p['property_id']][] = $p;
    }

    // Payment terms
    $terms_map = [];
    foreach ($pdo->query("SELECT property_id FROM payment_terms WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $terms_map[(int)$t['property_id']] = true;
    }
    $pt_good_standing = get_setting($pdo, 'payment_terms_good_standing') === '1';

    $results = [];
    foreach ($month_list as $m) {
        $as_of_year   = $m['year'];
        $as_of_month  = $m['month'];
        $end_date_str = $m['end_date'];

        $counts = [
            'delinquent'   => 0,
            'good_standing' => 0,
            'on_terms'     => 0,
            'na'           => 0,
            'billable'     => 0,
        ];

        foreach ($props as $prop) {
            $pid        = (int)$prop['id'];
            $acceptance = $prop['buyers_acceptance_date'] ?? '';
            $is_na      = empty($acceptance) || $acceptance === '0000-00-00';
            $as_of_ym   = ($as_of_year * 100) + $as_of_month;

            if (!$is_na && $as_of_ym < $hoa_start_ym) {
                $is_na = true;
            }

            if (!$is_na && $acceptance > $end_date_str) {
                $is_na = true;
            }

            if ($is_na) {
                $counts['na']++;
                continue;
            }
            $counts['billable']++;

            // Filter arrears up to this month
            $prop_arrears  = $arrears_by_prop[$pid] ?? [];
            $filtered      = [];
            $total_charges = 0.0;
            foreach ($prop_arrears as $a) {
                if ((int)$a['year'] < $as_of_year
                    || ((int)$a['year'] === $as_of_year && (int)$a['month'] <= $as_of_month)
                ) {
                    $filtered[]     = $a;
                    $total_charges += (float)$a['amount'];
                }
            }

            // Sum payments up to end of month
            $total_paid = 0.0;
            foreach ($payments_by_prop[$pid] ?? [] as $pay) {
                if ($pay['payment_date'] <= $end_date_str) {
                    $total_paid += (float)$pay['amount'];
                }
            }

            $balance = round($total_charges - $total_paid, 2);
            if ($balance < 0) {
                $balance = 0.0;
            }

            // FIFO walk
            // FIX(financial): $total_paid is dues-only, so only dues arrears may
            // consume it. Skip penalty/other rows entirely — otherwise a penalty
            // would eat dues-payment money and inflate unpaid_months.
            $remaining     = $total_paid;
            $unpaid_months = 0;
            foreach ($filtered as $a) {
                if (($a['type'] ?? 'dues') !== 'dues') {
                    continue;
                }
                $amt = (float)$a['amount'];
                if ($remaining >= $amt) {
                    $remaining -= $amt;
                } else {
                    $unpaid_months++;
                }
            }

            $is_membership_unpaid = $policy['membership_affects_standing']
                                 && (empty($prop['membership_fee_paid']) || (int)$prop['membership_fee_paid'] === 0);
            $is_delinquent = ($unpaid_months >= $policy['delinquency_threshold'] && $balance > 0.01)
                          || $is_membership_unpaid;
            $has_terms     = isset($terms_map[$pid]);
            $is_on_terms   = $is_delinquent && $has_terms;
            if ($is_on_terms && $pt_good_standing) {
                $is_delinquent = false;
            }

            if ($is_on_terms) {
                $counts['on_terms']++;
            } elseif ($is_delinquent) {
                $counts['delinquent']++;
            } else {
                $counts['good_standing']++;
            }
        }

        $results[] = [
            'label'         => $m['label'],
            'month'         => $m['month'],
            'year'          => $m['year'],
            'delinquent'    => $counts['delinquent'],
            'good_standing' => $counts['good_standing'],
            'on_terms'      => $counts['on_terms'],
            'na'            => $counts['na'],
            'billable'      => $counts['billable'],
        ];
    }

    return $results;
}

// ═══════════════════════════════════════════════════════════════════════════
// FINANCIAL QUERY HELPERS
// ═══════════════════════════════════════════════════════════════════════════

/** Total arrears charges for a property (excludes voided/cancelled/waived). */
function get_total_arrears_charges(PDO $pdo, int $property_id): float {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM arrears
        WHERE property_id = ?
          AND COALESCE(LOWER(status),'')
              NOT IN ('void','voided','cancelled','canceled','waived','writeoff')
    ");
    $stmt->execute([$property_id]);
    return (float)$stmt->fetchColumn();
}

/** Total monthly dues payments for a property. */
function get_total_monthly_dues_payments(PDO $pdo, int $property_id): float {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM payments
        WHERE property_id = ?
          AND LOWER(payment_type) IN ('monthly_dues','monthly dues')
    ");
    $stmt->execute([$property_id]);
    return (float)$stmt->fetchColumn();
}

/** Arrears charges for a specific month/year period. */
function get_arrears_for_period(PDO $pdo, int $property_id, int $month, int $year): float {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM arrears
        WHERE property_id = ? AND month = ? AND year = ?
          AND COALESCE(LOWER(status),'')
              NOT IN ('void','voided','cancelled','canceled','waived','writeoff')
    ");
    $stmt->execute([$property_id, $month, $year]);
    return (float)$stmt->fetchColumn();
}

/** Total arrears charges before a given date. */
function get_charges_before_date(PDO $pdo, int $property_id, string $date_string): float {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM arrears
        WHERE property_id = ?
          AND COALESCE(LOWER(status),'')
              NOT IN ('void','voided','cancelled','canceled','waived','writeoff')
          AND STR_TO_DATE(CONCAT(year,'-',month,'-01'), '%Y-%m-%d') < ?
    ");
    $stmt->execute([$property_id, $date_string]);
    return (float)$stmt->fetchColumn();
}

/** Total monthly dues payments before a given date. */
function get_payments_before_date(PDO $pdo, int $property_id, string $date_string): float {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM payments
        WHERE property_id = ?
          AND LOWER(payment_type) IN ('monthly_dues','monthly dues')
          AND payment_date < ?
    ");
    $stmt->execute([$property_id, $date_string]);
    return (float)$stmt->fetchColumn();
}

/** Total monthly dues payments between two dates (inclusive). */
function get_payments_between_dates(
    PDO $pdo,
    int $property_id,
    string $start_date,
    string $end_date
): float {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM payments
        WHERE property_id = ?
          AND LOWER(payment_type) IN ('monthly_dues','monthly dues')
          AND payment_date BETWEEN ? AND ?
    ");
    $stmt->execute([$property_id, $start_date, $end_date]);
    return (float)$stmt->fetchColumn();
}

// ═══════════════════════════════════════════════════════════════════════════
// LOOKUP VALUES
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Return all active lookup values for a category, ordered by sort_order.
 *
 * Results are cached per-request via static variable.
 *
 * @return array<int, array{lookup_key: string, label: string, badge_color: string,
 *                          icon: string, is_default: int, metadata: string}>
 */
function get_lookup_values(PDO $pdo, string $category): array {
    static $cache = [];

    if (isset($cache[$category])) {
        return $cache[$category];
    }

    $stmt = $pdo->prepare(
        "SELECT lookup_key, label, badge_color, icon, is_default, metadata
         FROM lookup_values
         WHERE category = ? AND is_active = 1
         ORDER BY sort_order"
    );
    $stmt->execute([$category]);
    $cache[$category] = $stmt->fetchAll();
    return $cache[$category];
}

/**
 * Return the default lookup_key for a category.
 *
 * Falls back to the first active row if no row is marked default.
 */
function get_lookup_default(PDO $pdo, string $category, string $fallback = ''): string {
    $rows = get_lookup_values($pdo, $category);
    foreach ($rows as $row) {
        if ($row['is_default']) {
            return $row['lookup_key'];
        }
    }
    return $rows[0]['lookup_key'] ?? $fallback;
}

// ═══════════════════════════════════════════════════════════════════════════
// RECEIPT HELPERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Determine receipt type for a payment type.
 *
 * Resolution order:
 *   1. If a $pdo handle is supplied AND the products_services row whose
 *      `code` (case-insensitive) matches $payment_type has a non-empty
 *      `receipt_type`, use that. This is the new product-driven path
 *      introduced by migration 024.
 *   2. Otherwise fall back to the legacy substring rule:
 *      anything containing "bond" → AR, everything else → OR.
 *
 * Callers that have a tenant PDO available SHOULD pass it so the per-product
 * configuration takes effect (e.g. Car Stickers → AR, Non-refundable Bond
 * fees → OR). The PDO is optional to keep call sites that have no DB handle
 * (CLI scripts, tests) working unchanged.
 */
function get_receipt_type_for_payment(string $payment_type, ?PDO $pdo = null): string {
    if ($pdo !== null && $payment_type !== '') {
        try {
            $stmt = $pdo->prepare(
                "SELECT receipt_type FROM products_services
                 WHERE LOWER(code) = LOWER(?) LIMIT 1"
            );
            $stmt->execute([$payment_type]);
            $rt = $stmt->fetchColumn();
            if ($rt === 'OR' || $rt === 'AR') {
                return $rt;
            }
        } catch (\Throwable $e) {
            // Migration 024 may not have run yet, or column missing on this
            // tenant. Silently fall through to the legacy rule.
        }
    }
    return (stripos($payment_type, 'bond') !== false) ? 'AR' : 'OR';
}

/**
 * Get the next suggested receipt number for a given type (OR or AR).
 *
 * A receipt number that was already printed and later deleted is never suggested again: the suggestion
 * runs past the highest number in use AND past the highest number of any deleted payment of the same type
 * and year (payment_deletions_log). A cashier can still type a deleted number by hand if they have to.
 */
function get_next_receipt_number(PDO $pdo, string $receipt_type = 'OR'): int {
    $current_year = date('Y');
    $stmt = $pdo->prepare("
        SELECT MAX(CAST(or_number AS UNSIGNED)) as max_num
        FROM payments
        WHERE receipt_type = ?
          AND YEAR(payment_date) = ?
          AND or_number REGEXP '^[0-9]+$'
    ");
    $stmt->execute([$receipt_type, $current_year]);
    $highest = (int)$stmt->fetchColumn();

    // Numbers that belonged to deleted payments. The log has the payment type, not the receipt type, so group by
    // payment type and resolve each type the same way the original receipt was issued.
    try {
        $del = $pdo->prepare("
            SELECT payment_type, MAX(CAST(or_number AS UNSIGNED)) AS max_num
            FROM payment_deletions_log
            WHERE YEAR(payment_date) = ?
              AND or_number REGEXP '^[0-9]+$'
            GROUP BY payment_type
        ");
        $del->execute([$current_year]);
        foreach ($del->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (get_receipt_type_for_payment((string)($row['payment_type'] ?? ''), $pdo) === $receipt_type) {
                $highest = max($highest, (int)$row['max_num']);
            }
        }
    } catch (\Throwable $e) {
        // Older tenants may not have the log (or its payment_date column yet): fall back to payments only.
    }

    return $highest + 1;
}

/**
 * Get recent payments for a property (POS preview).
 *
 * @return array<int, array<string, mixed>>
 */
function get_recent_property_payments(PDO $pdo, int $property_id, int $limit = 5): array {
    $limit = max(1, min($limit, 50));
    $stmt = $pdo->prepare(
        "SELECT p.id, p.payment_date, p.or_number, p.receipt_type, p.payment_type, p.amount,
                CONCAT(u.first_name, ' ', u.last_name) as cashier_name
         FROM payments p
         LEFT JOIN users u ON p.processed_by_user_id = u.id
         WHERE p.property_id = ?
         ORDER BY p.payment_date DESC, p.id DESC
         LIMIT ?"
    );
    $stmt->execute([$property_id, $limit]);
    return $stmt->fetchAll();
}

/**
 * Recalculate arrears status for a property (e.g. after payment deletion).
 *
 * Resets all non-voided arrears to 'unpaid', then walks oldest-first
 * applying total remaining dues payments to mark them 'paid'.
 */
function recalculate_property_arrears(PDO $pdo, int $property_id): void {
    $reset = $pdo->prepare("
        UPDATE arrears
        SET status = 'unpaid', sync_status = 0, last_synced_at = NULL
        WHERE property_id = ?
          AND COALESCE(LOWER(status),'')
              NOT IN ('void','voided','cancelled','canceled','waived','writeoff')
    ");
    $reset->execute([$property_id]);

    $total_paid = get_total_monthly_dues_payments($pdo, $property_id);

    $arrears_stmt = $pdo->prepare("
        SELECT id, amount FROM arrears
        WHERE property_id = ?
          AND COALESCE(LOWER(status),'')
              NOT IN ('void','voided','cancelled','canceled','waived','writeoff')
        ORDER BY year ASC, month ASC
    ");
    $arrears_stmt->execute([$property_id]);

    $remaining = $total_paid;
    $update    = $pdo->prepare("UPDATE arrears SET status = 'paid' WHERE id = ?");

    foreach ($arrears_stmt->fetchAll() as $arrear) {
        $amt = (float)$arrear['amount'];
        if ($remaining >= $amt) {
            $remaining -= $amt;
            $update->execute([$arrear['id']]);
        }
    }
}
