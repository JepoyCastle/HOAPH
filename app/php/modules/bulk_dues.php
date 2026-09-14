<?php
declare(strict_types=1);

/**
 * Bulk Dues Generation Console — G5
 *
 * Officer-facing operations console for generating monthly dues across the
 * entire community. Replaces the per-cron / per-login generation pattern with
 * an explicit "show me what's missing → preview → generate" workflow.
 *
 * Two endpoints:
 *
 *   1. get_bulk_dues_status
 *      Input : { year: int }
 *      Output: per-month grid for the requested year:
 *              [{ month, label, eligible, generated, missing, status }]
 *
 *   2. bulk_generate_dues
 *      Input : { month: int (1-12), year: int (2000+), dry_run: bool }
 *      Output: { generated, skipped, late_fees_added, properties_touched, dry_run }
 *
 * Permission: 'property-arrears_edit' (existing).
 *
 * Multi-tenant: queries against $pdo only.
 * No floating-point math: all amounts stay strings via bcmath in arrears.php.
 */

function _bulk_dues_eligible_property_ids(PDO $pdo, int $year, int $month): array
{
    // A property is "eligible for billing in (year-month)" when:
    //   - not soft-deleted via consolidation
    //   - has a valid buyers_acceptance_date that is on/before the END of the period
    //   - is not the developer placeholder (owner_id = 1 is conventional)
    $endOfPeriod = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

    $sql = "SELECT id FROM properties
            WHERE (model IS NULL OR model NOT LIKE '%CONSOLIDATED%')
              AND (consolidated_with_id IS NULL OR consolidated_with_id = 0)
              AND buyers_acceptance_date IS NOT NULL
              AND buyers_acceptance_date <> '0000-00-00'
              AND buyers_acceptance_date <= ?
              AND COALESCE(owner_id, 0) <> 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$endOfPeriod]);
    return array_map('intval', array_column($stmt->fetchAll(), 'id'));
}

function handle_get_bulk_dues_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }

    $year = (int)($data['year'] ?? date('Y'));
    if ($year < 2000 || $year > 2100) {
        return ['status' => 'error', 'message' => 'Invalid year.'];
    }

    $today = new DateTimeImmutable('today');
    $rows  = [];

    // Pre-fetch generated counts per month for this year (single query).
    $countStmt = $pdo->prepare(
        "SELECT month, COUNT(DISTINCT property_id) AS cnt
         FROM arrears
         WHERE year = ?
           AND (type IS NULL OR type = 'dues')
           AND status <> 'voided'
         GROUP BY month"
    );
    $countStmt->execute([$year]);
    $generatedByMonth = [];
    foreach ($countStmt->fetchAll() as $r) {
        $generatedByMonth[(int)$r['month']] = (int)$r['cnt'];
    }

    for ($m = 1; $m <= 12; $m++) {
        $eligible  = _bulk_dues_eligible_property_ids($pdo, $year, $m);
        $generated = $generatedByMonth[$m] ?? 0;
        $missing   = max(0, count($eligible) - $generated);

        // Period status: future / current / past
        $periodStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $m));
        if ($periodStart > $today) {
            $status = 'future';
        } elseif ($missing === 0) {
            $status = 'complete';
        } elseif ($generated === 0) {
            $status = 'pending';
        } else {
            $status = 'partial';
        }

        $rows[] = [
            'month'     => $m,
            'label'     => date('F', mktime(0, 0, 0, $m, 1)),
            'eligible'  => count($eligible),
            'generated' => $generated,
            'missing'   => $missing,
            'status'    => $status,
        ];
    }

    return [
        'status' => 'success',
        'data'   => $rows,
        'meta'   => [
            'year' => $year,
            'as_of'=> date('c'),
        ],
    ];
}

function handle_bulk_generate_dues(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    // The underlying arrears generator is superadmin-only by policy; mirror
    // that here so the bulk console cannot be used to escalate privilege.
    if ($role !== 'superadmin') {
        return ['status' => 'error', 'message' => 'Bulk dues generation is restricted to superadmin.'];
    }

    $month  = (int)($data['month'] ?? 0);
    $year   = (int)($data['year']  ?? 0);
    $dryRun = !empty($data['dry_run']);

    if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
        return ['status' => 'error', 'message' => 'Invalid month/year.'];
    }

    // Don't allow generating for periods that haven't started — operators
    // sometimes typo the year. Guard at the boundary.
    $today = new DateTimeImmutable('today');
    $periodStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    if ($periodStart > $today) {
        return ['status' => 'error', 'message' => 'Cannot generate dues for a future period.'];
    }

    $eligible = _bulk_dues_eligible_property_ids($pdo, $year, $month);
    if (empty($eligible)) {
        return [
            'status' => 'success',
            'data'   => [
                'dry_run'           => $dryRun,
                'eligible'          => 0,
                'already_generated' => 0,
                'will_generate'     => 0,
                'generated'         => 0,
                'skipped'           => 0,
                'message'           => 'No eligible properties for this period.',
            ],
        ];
    }

    // Build the "missing" subset — properties that still don't have an
    // arrears row for this exact period.
    $placeholders = implode(',', array_fill(0, count($eligible), '?'));
    // Only DUES rows count as "already generated" — a 'fine' or 'penalty'
    // arrears row stamped with this month/year must NOT mask a missing dues
    // row, otherwise the property is permanently under-billed. Mirror the
    // type filter used by the status query above.
    $existsStmt = $pdo->prepare(
        "SELECT DISTINCT property_id FROM arrears
         WHERE month = ? AND year = ? AND status <> 'voided'
           AND (type IS NULL OR type = 'dues')
           AND property_id IN ($placeholders)"
    );
    $existsStmt->execute(array_merge([$month, $year], $eligible));
    $alreadyGenerated = array_map('intval', array_column($existsStmt->fetchAll(), 'property_id'));
    $needGeneration   = array_values(array_diff($eligible, $alreadyGenerated));

    if ($dryRun) {
        return [
            'status' => 'success',
            'data'   => [
                'dry_run'           => true,
                'eligible'          => count($eligible),
                'already_generated' => count($alreadyGenerated),
                'will_generate'     => count($needGeneration),
                'generated'         => 0,
                'skipped'           => 0,
            ],
        ];
    }

    // Live run — delegate to the canonical generator in arrears.php so we
    // share its skip/late-fee/log_action behaviour 1-for-1.
    require_once __DIR__ . '/arrears.php';

    // Bypass arrears.require_superadmin() — this handler enforces its own
    // permission via $granted. We simulate the same call using the data shape
    // that handle_generate_arrears_for_properties expects.
    $delegated = handle_generate_arrears_for_properties(
        $pdo,
        [
            'property_ids' => $needGeneration,
            'month'        => $month,
            'year'         => $year,
        ],
        $user_id,
        $role,
        $granted
    );

    if (($delegated['status'] ?? '') !== 'success') {
        return $delegated;
    }

    log_action(
        $pdo,
        $user_id,
        'BULK_DUES_GENERATE',
        sprintf(
            'Bulk dues generated for %04d-%02d. Targeted %d properties (eligible=%d, already=%d).',
            $year, $month, count($needGeneration), count($eligible), count($alreadyGenerated)
        )
    );

    return [
        'status' => 'success',
        'data'   => [
            'dry_run'           => false,
            'eligible'          => count($eligible),
            'already_generated' => count($alreadyGenerated),
            'will_generate'     => count($needGeneration),
            'message'           => $delegated['message'] ?? 'Generation complete.',
        ],
    ];
}
