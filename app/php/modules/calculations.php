<?php
declare(strict_types=1);

/**
 * Calculations module — Financial & Accounting Engine.
 *
 * Core financial functions used across the system:
 *   - Membership fee calculation
 *   - Full property details aggregation
 *   - Arrears ledger (FIFO payment application with bcmath)
 *   - Arrear status synchronization
 *   - Chart of Accounts (COA) CRUD
 *   - Journal entry management (manual + auto)
 *   - Financial reports (P&L, Balance Sheet, Cash Flow, Trial Balance, Aging)
 *   - Fund transfers & transaction history
 *
 * Loaded at boot time by api.php — all functions available globally.
 */

// ═══════════════════════════════════════════════════════════════════════════
// MEMBERSHIP FEE
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Calculate membership fee details for a property.
 *
 * Uses membership_fee_per_sqm setting (fallback: 4× pesos_per_sqm).
 * Supports partial payments — returns remaining balance.
 *
 * @param array<string, mixed> $property  Property row with lot_area, id
 * @return array{required: string, paid: string, balance: string, amount: string,
 *               description: string, payment_date: ?string}
 */
function get_membership_fee_details(PDO $pdo, array $property): array {
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) AS total_paid, MAX(payment_date) AS last_payment_date
         FROM payments WHERE property_id = ? AND payment_type = 'membership_fee'"
    );
    $stmt->execute([$property['id']]);
    $mf = $stmt->fetch(PDO::FETCH_ASSOC);

    $mem_product  = get_active_membership_product($pdo);
    $unit_amount  = $mem_product['unit_amount'];
    $mem_pricing  = $mem_product['pricing_type'] ?? 'per_sqm';

    $lot_area = (string)($property['lot_area'] ?? '0');
    // Bug fix: honor the membership product's pricing_type. A 'fixed' membership
    // fee is a flat peso amount and must NOT be multiplied by lot area. The old
    // code always multiplied (lot_area × unit_amount), so a flat fee (e.g. one
    // seeded by the flat-rate setup wizard) over-charged every lot by its area.
    $required_fee = ($mem_pricing === 'fixed')
        ? bcadd($unit_amount, '0', 2)
        : bcmul($lot_area, $unit_amount, 2);
    $paid_fee     = (string)($mf['total_paid'] ?? '0.00');
    $balance      = bcsub($required_fee, $paid_fee, 2);
    if (bccomp($balance, '0', 2) < 0) {
        $balance = '0.00';
    }

    if (bccomp($paid_fee, '0', 2) > 0 && bccomp($balance, '0.01', 2) >= 0) {
        $desc = 'Membership Fee Balance — ₱' . number_format((float)$paid_fee, 2)
              . ' already paid, ₱' . number_format((float)$balance, 2) . ' remaining';
    } elseif ($mem_pricing === 'fixed') {
        $desc = 'Membership Fee (flat ₱' . number_format((float)$unit_amount, 2) . ')';
    } else {
        $desc = 'Membership Fee (' . number_format((float)$lot_area, 2)
              . ' sqm × ₱' . number_format((float)$unit_amount, 2) . ')';
    }

    return [
        'required'     => $required_fee,
        'paid'         => $paid_fee,
        'balance'      => $balance,
        'amount'       => $balance,
        'description'  => $desc,
        'payment_date' => $mf['last_payment_date'] ?? null,
    ];
}

// ═══════════════════════════════════════════════════════════════════════════
// PROPERTY DETAIL AGGREGATION
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Full property details: property + payments + arrears ledger + balance.
 *
 * @return array<string, mixed>|null
 */
function get_full_property_details(PDO $pdo, int $prop_id): ?array {
    if ($prop_id <= 0) {
        return null;
    }

    $property = get_property_by_id($pdo, $prop_id);
    if (!$property) {
        return null;
    }

    $payments      = get_property_payments($pdo, $prop_id);
    $ledger_result = get_property_billing_balance($pdo, $prop_id);

    return [
        'property'       => $property,
        'payments'       => $payments,
        'arrears'        => $ledger_result['ledger'],
        'total_arrears'  => $ledger_result['total_due'],
        'advance_credit' => $ledger_result['advance_credit'],
        'owner_name'       => $property['owner_name'] ?? '',
        'owner_first_name' => $property['owner_first_name'] ?? '',
        'owner_last_name'  => $property['owner_last_name'] ?? '',
    ];
}

/**
 * Canonical property billing balance: arrears + payments + applied discounts
 * via FIFO ledger (build_arrears_ledger).
 *
 * Prefer this over ad-hoc SUM(arrears) − SUM(payments) so discounts and
 * partial coverage stay consistent across officer UI, portal, and standing checks.
 *
 * @return array{
 *   ledger: list<array>,
 *   total_due: string,
 *   advance_credit: string,
 *   unpaid_months: int
 * }
 */
function get_property_billing_balance(PDO $pdo, int $property_id): array {
    if ($property_id <= 0) {
        return [
            'ledger'         => [],
            'total_due'      => '0.00',
            'advance_credit' => '0.00',
            'unpaid_months'  => 0,
        ];
    }

    $arrears  = get_property_arrears($pdo, $property_id);
    $payments = get_property_payments($pdo, $property_id);

    // Only status='applied' is a real, approved credit. pending_approval and
    // rejected must not reduce the balance.
    $discounts = [];
    try {
        $dStmt = $pdo->prepare(
            "SELECT discount_amount, status
             FROM discount_applications
             WHERE property_id = ? AND status = 'applied'"
        );
        $dStmt->execute([$property_id]);
        $discounts = $dStmt->fetchAll(\PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('[get_property_billing_balance] discount fetch failed: ' . $e->getMessage());
    }

    $ledger_result = build_arrears_ledger($arrears, $payments, $discounts);

    // Count dues months with remaining balance (penalties are not "months").
    $unpaid_months = 0;
    foreach ($ledger_result['ledger'] as $row) {
        if (($row['type'] ?? 'dues') !== 'dues') {
            continue;
        }
        if (bccomp((string)$row['remaining_balance'], '0', 2) > 0) {
            $unpaid_months++;
        }
    }
    $ledger_result['unpaid_months'] = $unpaid_months;

    return $ledger_result;
}

/**
 * Net outstanding balance for a property.
 * Positive = owes money, negative = advance credit.
 */
function calculate_outstanding_balance(PDO $pdo, int $property_id): string {
    $charges  = (string)get_total_arrears_charges($pdo, $property_id);
    $payments = (string)get_total_monthly_dues_payments($pdo, $property_id);
    return bcsub($charges, $payments, 2);
}

// ═══════════════════════════════════════════════════════════════════════════
// ARREARS LEDGER (FIFO PAYMENT APPLICATION)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Build month-by-month arrears ledger applying payments FIFO.
 *
 * Pools all monthly_dues payments **and active discount credits** into a
 * single credit balance, then applies oldest-arrear-first.
 * Supports partial payments and advance credit.
 *
 * @param list<array> $arrears    Arrear rows (id, type, month, year, amount, status, notes)
 * @param list<array> $payments   Payment rows (amount, payment_type, payment_date)
 * @param list<array> $discounts  Discount application rows (discount_amount, status).
 *                                Only rows with status NOT 'reversed' are counted. (L3 fix)
 * @return array{ledger: list<array>, total_due: string, advance_credit: string}
 */
function build_arrears_ledger(array $arrears, array $payments, array $discounts = []): array {
    // Filter out voided/cancelled/waived arrears
    $arrears = array_values(array_filter($arrears, function (array $a): bool {
        $status = strtolower(trim($a['status'] ?? ''));
        return !in_array($status, ['void', 'voided', 'cancelled', 'canceled', 'waived', 'writeoff'], true);
    }));

    // Sort arrears oldest first
    usort($arrears, function (array $a, array $b): int {
        if ($a['year'] === $b['year']) {
            return $a['month'] - $b['month'];
        }
        return $a['year'] - $b['year'];
    });

    // Filter to monthly_dues payments only, sort by date
    $dues_payments = array_values(array_filter($payments, function (array $p): bool {
        $type = strtolower(trim($p['payment_type'] ?? ''));
        return in_array($type, ['monthly_dues', 'monthly dues'], true);
    }));
    usort($dues_payments, function (array $a, array $b): int {
        return strtotime($a['payment_date']) <=> strtotime($b['payment_date']);
    });

    // Pool all payments into a single credit
    $credit = '0.00';
    foreach ($dues_payments as $p) {
        $credit = bcadd($credit, (string)$p['amount'], 2);
    }

    // Bug fix: only pool APPROVED ('applied') discount credits. pending_approval
    // and rejected applications must not reduce the balance (see fetch above).
    foreach ($discounts as $d) {
        $dStatus = strtolower(trim((string)($d['status'] ?? '')));
        if ($dStatus === 'applied') {
            $credit = bcadd($credit, (string)($d['discount_amount'] ?? '0'), 2);
        }
    }

    $ledger = [];
    foreach ($arrears as $arrear) {
        $month = (int)($arrear['month'] ?? 0);
        $year  = (int)($arrear['year'] ?? 0);
        if ($month < 1 || $month > 12 || $year < 1900) {
            continue;
        }

        $due     = (string)$arrear['amount'];
        $applied = (bccomp($credit, $due, 2) >= 0) ? $due : $credit;
        $credit  = bcsub($credit, $applied, 2);
        $remaining = bcsub($due, $applied, 2);

        $arrear_type = $arrear['type'] ?? 'dues';
        $base_label  = date('F Y', mktime(0, 0, 0, $month, 1, $year));
        $period_label = ($arrear_type === 'penalty')
            ? 'Late Penalty — ' . $base_label
            : $base_label;

        if (bccomp($remaining, '0', 2) <= 0) {
            $status = 'paid';
        } elseif (bccomp($applied, '0', 2) > 0) {
            $status = 'partial';
        } else {
            $status = 'unpaid';
        }

        $ledger[] = [
            'id'                => $arrear['id'],
            'type'              => $arrear_type,
            'notes'             => $arrear['notes'] ?? null,
            'month'             => $month,
            'year'              => $year,
            'month_name'        => date('F', mktime(0, 0, 0, $month, 1)),
            'period_label'      => $period_label,
            'amount'            => $due,
            'amount_paid'       => $applied,
            'remaining_balance' => $remaining,
            'status'            => $status,
        ];
    }

    $total_due = '0.00';
    foreach ($ledger as $row) {
        $rem = (string)$row['remaining_balance'];
        if (bccomp($rem, '0', 2) > 0) {
            $total_due = bcadd($total_due, $rem, 2);
        }
    }

    return [
        'ledger'         => $ledger,
        'total_due'      => $total_due,
        'advance_credit' => $credit,
    ];
}

/**
 * Compute expected arrear statuses based on actual payment coverage.
 *
 * @return array<int, string>  Map of arrear_id => expected status
 */
function compute_expected_arrear_statuses(array $arrears, array $payments): array {
    $map    = [];
    $result = build_arrears_ledger($arrears, $payments);
    foreach ($result['ledger'] as $row) {
        if (!empty($row['id'])) {
            $map[$row['id']] = $row['status'];
        }
    }
    return $map;
}

/**
 * Synchronize arrear statuses in DB to match actual payment coverage.
 *
 * @return array{updated: int, changes: list<array>}
 */
function sync_arrear_statuses(PDO $pdo, int $property_id): array {
    if ($property_id <= 0) {
        return ['updated' => 0, 'changes' => []];
    }

    $arrears = get_property_arrears($pdo, $property_id);
    $balance = get_property_billing_balance($pdo, $property_id);
    $expected = [];
    foreach ($balance['ledger'] as $row) {
        if (!empty($row['id'])) {
            $expected[$row['id']] = $row['status'];
        }
    }

    $changes     = [];
    $update_stmt = $pdo->prepare("UPDATE arrears SET status = ? WHERE id = ?");

    foreach ($arrears as $a) {
        $normalized = strtolower(trim($a['status'] ?? ''));
        if (in_array($normalized, ['void', 'voided', 'cancelled', 'canceled', 'waived', 'writeoff'], true)) {
            continue;
        }

        $target  = $expected[$a['id']] ?? 'unpaid';
        $current = ($normalized === '') ? 'unpaid' : $normalized;

        if ($current !== $target) {
            $update_stmt->execute([$target, $a['id']]);
            $changes[] = [
                'arrear_id' => $a['id'],
                'month'     => (int)($a['month'] ?? 0),
                'year'      => (int)($a['year'] ?? 0),
                'from'      => $current,
                'to'        => $target,
            ];
        }
    }

    return ['updated' => count($changes), 'changes' => $changes];
}

// ═══════════════════════════════════════════════════════════════════════════
// SOA DATA
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Build Statement of Account data for a single property.
 *
 * Uses the SOA cutoff day/time settings to determine billing period,
 * previous balance, current bill, and payments within the payment window.
 *
 * @return array<string, mixed>|null
 */
function get_soa_data_for_property(PDO $pdo, int $property_id, ?\DateTimeInterface $now = null): ?array {
    $prop_stmt = $pdo->prepare(
        "SELECT p.*, o.first_name, o.last_name, o.email
         FROM properties p LEFT JOIN owners o ON p.owner_id = o.id WHERE p.id = ?"
    );
    $prop_stmt->execute([$property_id]);
    $property = $prop_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$property) {
        return null;
    }

    // Pasalo name override
    if ((int)($property['is_pasalo'] ?? 0) === 1 && !empty($property['assumed_by_name'])) {
        $parts = explode(' ', $property['assumed_by_name']);
        $property['last_name']  = array_pop($parts);
        $property['first_name'] = implode(' ', $parts);
    }

    // $now is only ever passed by tests; the live app always uses the real clock.
    $today      = $now !== null ? \DateTime::createFromInterface($now) : new \DateTime();
    $at         = fn (string $rel): \DateTime => (clone $today)->modify($rel);
    $cutoff_day = (int)(get_setting($pdo, 'soa_cutoff_day') ?: 17);
    $current_day = (int)$today->format('j');

    if ($current_day >= 1 && $current_day < $cutoff_day) {
        // Before cutoff: SOA is for 2 months ago
        $period_start        = $at('first day of -2 month');
        $period_end          = $at('last day of -2 month');
        $due_date            = $at('last day of last month');
        $payment_window_start = $at('first day of -2 month')
            ->modify('+' . $cutoff_day . ' days');
        $payment_window_end   = $at('first day of last month')
            ->modify('+' . ($cutoff_day - 1) . ' days');
    } else {
        $period_start        = $at('first day of last month');
        $period_end          = $at('last day of last month');
        $due_date            = $at('last day of this month');
        $payment_window_start = $at('first day of last month')
            ->modify('+' . $cutoff_day . ' days');
        $payment_window_end   = $at('first day of this month')
            ->modify('+' . ($cutoff_day - 1) . ' days');
    }

    // A lot whose first dues month comes after the month this statement covers has nothing to show yet. The statement
    // period stays what it is (it follows the cutoff day, not the lot); this note says when billing starts instead.
    $first_dues_label    = null;
    $first_billing_label = null;
    $no_charges_note     = null;
    $first = billing_first_dues_month(
        $pdo,
        (string)($property['buyers_acceptance_date'] ?? ''),
        get_default_billing_period($pdo, $today->format('Y-m-d'))['mode']
    );
    if ($first !== null && $first['ym'] > ((int)$period_start->format('Y') * 100) + (int)$period_start->format('n')) {
        $first_dues_label    = $first['label'];
        $first_billing_label = $first['billed_label'];
        $no_charges_note     = "No charges yet. The first dues, for {$first['label']}, are billed in {$first['billed_label']}.";
    }

    // Current bill (arrears for the covered period)
    $current_bill = (string)get_arrears_for_period(
        $pdo, $property_id,
        (int)$period_start->format('n'),
        (int)$period_start->format('Y')
    );

    // Previous balance (all charges before period minus all payments before window)
    $charges_before  = (string)get_charges_before_date($pdo, $property_id, $period_start->format('Y-m-d'));
    $payments_before = (string)get_payments_before_date($pdo, $property_id, $payment_window_start->format('Y-m-d'));
    $previous_balance = bcsub($charges_before, $payments_before, 2);

    // Less: payments within the payment window
    $less_payment = (string)get_payments_between_dates(
        $pdo, $property_id,
        $payment_window_start->format('Y-m-d'),
        $payment_window_end->format('Y-m-d')
    );

    // Total due
    $total_due = bcsub(
        bcadd($previous_balance, $current_bill, 2),
        $less_payment,
        2
    );

    return [
        'property'             => $property,
        'current_bill'         => $current_bill,
        'previous_balance'     => $previous_balance,
        'payments_this_month'  => $less_payment,
        'total_due'            => $total_due,
        'period_covered'       => $period_start->format('F j') . '-' . $period_end->format('j, Y'),
        'due_date'             => $due_date->format('F t, Y'),
        'statement_date'       => $today->format('F j, Y'),
        'current_bill_period'  => $period_start->format('F Y'),
        'current_bill_months'  => $period_start->format('M Y'),
        'payment_period_label' => $payment_window_start->format('M d') . ' - ' . $payment_window_end->format('M d'),
        'payment_cutoff_date'  => $payment_window_end->format('M j, Y'),
        'first_dues_label'     => $first_dues_label,
        'first_billing_label'  => $first_billing_label,
        'no_charges_note'      => $no_charges_note,
    ];
}

// ═══════════════════════════════════════════════════════════════════════════
// JOURNAL ENTRY UTILITIES
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Generate next sequential journal entry number: JE-{YYYY}-{NNNN}.
 */
function generate_journal_entry_no(PDO $pdo): string {
    $year = date('Y');
    $prefix = "JE-{$year}-";
    $stmt = $pdo->prepare(
        "SELECT entry_no FROM journal_entries WHERE entry_no LIKE ?
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();

    if ($last && preg_match('/JE-\d{4}-(\d+)$/', $last, $m)) {
        $next = (int)$m[1] + 1;
    } else {
        $next = 1;
    }
    return $prefix . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

// ═══════════════════════════════════════════════════════════════════════════
// AUTO JOURNAL ENTRIES
// ═══════════════════════════════════════════════════════════════════════════

/**
 * COA account ID by code lookup.
 */
function get_coa_account_id_by_code(PDO $pdo, string $code): ?int {
    $stmt = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE code = ? LIMIT 1");
    $stmt->execute([$code]);
    $id = $stmt->fetchColumn();
    return $id !== false ? (int)$id : null;
}

/**
 * Cash/bank account for payment method.
 * cash → 1100 (Cash on Hand), else → 1200 (Cash in Bank).
 */
function get_cash_account_id(PDO $pdo, string $payment_method): ?int {
    $code = (strtolower($payment_method) === 'cash') ? '1100' : '1200';
    return get_coa_account_id_by_code($pdo, $code);
}

/**
 * Revenue/liability COA account for a payment type.
 *
 * Priority: products_services.gl_account → hardcoded fallback map.
 * The gl_account column stores a COA code (e.g. '4100').
 */
function get_revenue_account_for_payment_type(PDO $pdo, string $payment_type): ?int {
    $type_lower = strtolower(trim($payment_type));

    // 1. Look up the product/service gl_account by matching payment_type → code
    //    payment_type values like 'monthly_dues' map to product codes 'MONTHLY_DUES'
    $stmt = $pdo->prepare(
        "SELECT ps.gl_account
         FROM products_services ps
         WHERE LOWER(ps.code) = ?
            OR LOWER(REPLACE(ps.code, '-', '_')) = ?
         LIMIT 1"
    );
    $code_match = str_replace(' ', '_', $type_lower);
    $stmt->execute([$code_match, $code_match]);
    $gl = $stmt->fetchColumn();

    if ($gl) {
        $acct_id = get_coa_account_id_by_code($pdo, $gl);
        if ($acct_id) {
            return $acct_id;
        }
    }

    // 2. Fallback: sensible defaults for common types without a product/service record
    $fallback = [
        'monthly_dues'  => '4100',
        'monthly dues'  => '4100',
        'membership_fee' => '4300',
        'penalty'       => '4200',
        'late_penalty'  => '4200',
    ];

    if (isset($fallback[$type_lower])) {
        return get_coa_account_id_by_code($pdo, $fallback[$type_lower]);
    }
    if (stripos($type_lower, 'bond') !== false) {
        return get_coa_account_id_by_code($pdo, '2200');
    }
    return get_coa_account_id_by_code($pdo, '4500');
}

/**
 * Expense COA account for a category name.
 * Looks up via expense_categories FK, falls back to 5900 (Miscellaneous Expense).
 *
 * Defensive: tenants where the expense_categories table does not yet exist
 * (legacy schema) gracefully fall through to the 5900 default instead of
 * throwing. Boy-Scout fix surfaced by maintenance autopost (M5) on demo.
 */
function get_expense_coa_account(PDO $pdo, string $category_name): ?int {
    try {
        $stmt = $pdo->prepare(
            "SELECT coa_account_id FROM expense_categories WHERE name = ? LIMIT 1"
        );
        $stmt->execute([$category_name]);
        $id = $stmt->fetchColumn();
        if ($id) {
            return (int)$id;
        }
    } catch (\PDOException $e) {
        // 1146 = table not found — fall through to default.
        if (!str_contains($e->getMessage(), '1146')) {
            throw $e;
        }
    }
    return get_coa_account_id_by_code($pdo, '5900');
}

/**
 * Create and immediately post an auto journal entry.
 *
 * Validates all account IDs are present and entry balances with bcmath.
 * Respects module_chart_of_accounts_enabled setting — returns null if disabled.
 *
 * @param list<array{account_id: int, debit: string, credit: string, description?: string}> $lines
 * @return int|null  Journal entry ID or null on failure/disabled
 */
function create_auto_journal_entry(
    PDO $pdo,
    string $source_type,
    int $source_id,
    string $date,
    string $description,
    ?string $reference,
    array $lines,
    int $user_id
): ?int {
    // Skip if COA module is not enabled
    try {
        $enabled = get_setting($pdo, 'module_chart_of_accounts_enabled');
        if ($enabled !== '1') {
            return null;
        }
    } catch (\Exception $e) {
        return null;
    }

    // Validate all account IDs
    foreach ($lines as $line) {
        if (empty($line['account_id'])) {
            error_log("Auto-JE skipped: missing account_id for {$source_type}#{$source_id}");
            return null;
        }
    }

    // Validate balance
    $total_dr = '0.00';
    $total_cr = '0.00';
    foreach ($lines as $line) {
        $total_dr = bcadd($total_dr, (string)($line['debit'] ?? '0.00'), 2);
        $total_cr = bcadd($total_cr, (string)($line['credit'] ?? '0.00'), 2);
    }
    if (bccomp($total_dr, $total_cr, 2) !== 0) {
        error_log("Auto-JE balance error: DR={$total_dr} CR={$total_cr} for {$source_type}#{$source_id}");
        return null;
    }
    if (bccomp($total_dr, '0.00', 2) === 0) {
        error_log("Auto-JE zero amount for {$source_type}#{$source_id}");
        return null;
    }

    $needs_own_tx = !$pdo->inTransaction();
    if ($needs_own_tx) {
        $pdo->beginTransaction();
    }

    try {
        $entry_no = generate_journal_entry_no($pdo);

        $pdo->prepare(
            "INSERT INTO journal_entries (entry_no, entry_date, description, reference,
             entry_type, source_type, source_id, status, posted_at, posted_by, created_by)
             VALUES (?, ?, ?, ?, 'auto', ?, ?, 'posted', NOW(), ?, ?)"
        )->execute([$entry_no, $date, $description, $reference, $source_type, $source_id, $user_id, $user_id]);
        $je_id = (int)$pdo->lastInsertId();

        $line_ins = $pdo->prepare(
            "INSERT INTO journal_lines (journal_entry_id, account_id, debit, credit, description)
             VALUES (?, ?, ?, ?, ?)"
        );
        foreach ($lines as $line) {
            $line_ins->execute([
                $je_id,
                (int)$line['account_id'],
                (string)($line['debit'] ?? '0.00'),
                (string)($line['credit'] ?? '0.00'),
                $line['description'] ?? null,
            ]);
        }

        if ($needs_own_tx) {
            $pdo->commit();
        }
        return $je_id;
    } catch (\Exception $e) {
        if ($needs_own_tx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Auto-JE creation failed for {$source_type}#{$source_id}: " . $e->getMessage());
        return null;
    }
}

/**
 * Create a reversing auto journal entry (swaps debits/credits).
 *
 * @return int|null  Reversing JE ID or null on failure
 */
function create_reversing_auto_journal_entry(PDO $pdo, int $journal_entry_id, int $user_id): ?int {
    if ($journal_entry_id <= 0) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT * FROM journal_entries WHERE id = ?");
    $stmt->execute([$journal_entry_id]);
    $original = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$original || $original['status'] !== 'posted') {
        return null;
    }
    if (!empty($original['reversed_by_id'])) {
        return null;
    }

    $lines_stmt = $pdo->prepare(
        "SELECT account_id, debit, credit, description FROM journal_lines WHERE journal_entry_id = ?"
    );
    $lines_stmt->execute([$journal_entry_id]);
    $orig_lines = $lines_stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($orig_lines)) {
        return null;
    }

    $needs_own_tx = !$pdo->inTransaction();
    if ($needs_own_tx) {
        $pdo->beginTransaction();
    }

    try {
        $rev_no   = generate_journal_entry_no($pdo);
        $rev_date = date('Y-m-d');

        $pdo->prepare(
            "INSERT INTO journal_entries (entry_no, entry_date, description, reference,
             entry_type, source_type, source_id, status, posted_at, posted_by, created_by)
             VALUES (?, ?, ?, ?, 'reversing', ?, ?, 'posted', NOW(), ?, ?)"
        )->execute([
            $rev_no, $rev_date,
            'Reversal of ' . $original['description'],
            'REV:' . $original['entry_no'],
            $original['source_type'], $original['source_id'],
            $user_id, $user_id,
        ]);
        $rev_id = (int)$pdo->lastInsertId();

        $line_ins = $pdo->prepare(
            "INSERT INTO journal_lines (journal_entry_id, account_id, debit, credit, description)
             VALUES (?, ?, ?, ?, ?)"
        );
        foreach ($orig_lines as $ol) {
            // Swap debit ↔ credit
            $line_ins->execute([$rev_id, $ol['account_id'], $ol['credit'], $ol['debit'], $ol['description']]);
        }

        // Mark original as reversed
        $pdo->prepare("UPDATE journal_entries SET status = 'reversed', reversed_by_id = ? WHERE id = ?")
            ->execute([$rev_id, $journal_entry_id]);

        if ($needs_own_tx) {
            $pdo->commit();
        }
        return $rev_id;
    } catch (\Exception $e) {
        if ($needs_own_tx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Auto-JE reversal failed for JE#{$journal_entry_id}: " . $e->getMessage());
        return null;
    }
}

/**
 * Create auto-JE for a payment (debit cash, credit revenue).
 * Links JE back to the payment record.
 */
function create_payment_journal_entry(
    PDO $pdo,
    int $payment_id,
    string $payment_type,
    string $amount,
    string $payment_method,
    string $payment_date,
    ?string $or_number,
    string $description,
    int $user_id
): ?int {
    $cash_id    = get_cash_account_id($pdo, $payment_method);
    $revenue_id = get_revenue_account_for_payment_type($pdo, $payment_type);

    $lines = [
        ['account_id' => $cash_id,    'debit' => $amount, 'credit' => '0.00', 'description' => $description],
        ['account_id' => $revenue_id, 'debit' => '0.00',  'credit' => $amount, 'description' => $description],
    ];

    $je_id = create_auto_journal_entry($pdo, 'payment', $payment_id, $payment_date, $description, $or_number, $lines, $user_id);

    if ($je_id) {
        try {
            $pdo->prepare("UPDATE payments SET journal_entry_id = ? WHERE id = ?")->execute([$je_id, $payment_id]);
        } catch (\Exception $e) {
            error_log("Failed to link JE#{$je_id} to payment#{$payment_id}: " . $e->getMessage());
        }
    }

    return $je_id;
}

/**
 * Create auto-JE for an expense (debit expense account, credit cash).
 * Links JE back to the expense record.
 */
function create_expense_journal_entry(
    PDO $pdo,
    int $expense_id,
    string $category,
    string $amount,
    string $expense_date,
    ?string $vendor,
    ?string $description_text,
    int $user_id
): ?int {
    $expense_account_id = get_expense_coa_account($pdo, $category);
    $cash_account_id    = get_coa_account_id_by_code($pdo, '1100');

    $desc = "Expense: {$category}";
    if ($vendor) {
        $desc .= " - {$vendor}";
    }
    if ($description_text) {
        $desc .= " - {$description_text}";
    }
    $reference = "EXP-{$expense_id}";

    $lines = [
        ['account_id' => $expense_account_id, 'debit' => $amount, 'credit' => '0.00', 'description' => $desc],
        ['account_id' => $cash_account_id,    'debit' => '0.00',  'credit' => $amount, 'description' => $desc],
    ];

    $je_id = create_auto_journal_entry($pdo, 'expense', $expense_id, $expense_date, $desc, $reference, $lines, $user_id);

    if ($je_id) {
        try {
            $pdo->prepare("UPDATE expenses SET journal_entry_id = ? WHERE id = ?")->execute([$je_id, $expense_id]);
        } catch (\Exception $e) {
            error_log("Failed to link JE#{$je_id} to expense#{$expense_id}: " . $e->getMessage());
        }
    }

    return $je_id;
}

// ═══════════════════════════════════════════════════════════════════════════
// ACCOUNT BALANCE HELPERS (used by accounting report handlers)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Compute signed balance for an account in a date range.
 */
function compute_account_balance_for_range(
    PDO $pdo,
    int $account_id,
    string $normal_balance,
    string $opening,
    ?string $date_from = null,
    ?string $date_to = null
): string {
    $sql = "SELECT COALESCE(SUM(jl.debit), 0) AS dr, COALESCE(SUM(jl.credit), 0) AS cr
            FROM journal_lines jl
            JOIN journal_entries je ON jl.journal_entry_id = je.id
            WHERE jl.account_id = ? AND je.status = 'posted'";
    $params = [$account_id];

    if ($date_from) {
        $sql .= ' AND je.entry_date >= ?';
        $params[] = $date_from;
    }
    if ($date_to) {
        $sql .= ' AND je.entry_date < ?';
        $params[] = $date_to;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $dr = (string)($row['dr'] ?? '0.00');
    $cr = (string)($row['cr'] ?? '0.00');

    if ($normal_balance === 'debit') {
        return bcadd($opening, bcsub($dr, $cr, 2), 2);
    }
    return bcadd($opening, bcsub($cr, $dr, 2), 2);
}

/**
 * Compute balance for an account as-of a date (inclusive).
 */
function compute_account_balance_as_of(
    PDO $pdo,
    int $account_id,
    string $normal_balance,
    string $opening,
    string $as_of_date
): string {
    $next_day = (new \DateTime($as_of_date))->modify('+1 day')->format('Y-m-d');
    return compute_account_balance_for_range($pdo, $account_id, $normal_balance, $opening, null, $next_day);
}
