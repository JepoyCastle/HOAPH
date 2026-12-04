<?php
declare(strict_types=1);
/**
 * saas_billing.php — Subscription management, invoicing, and payment processing.
 *
 * Handlers:
 *   handle_saas_get_subscription     — Current subscription + billing info
 *   handle_saas_get_invoices         — Invoice history with pagination
 *   handle_saas_get_payments         — Payment history with pagination
 *   handle_saas_get_payment_methods  — Saved payment methods (incl. lock status)
 *   handle_saas_remove_payment_method — Remove an unlocked payment method
 *   handle_saas_set_default_payment_method — Set default payment method
 *   handle_saas_change_plan          — Upgrade/downgrade plan
 *   handle_saas_change_billing_cycle — Switch monthly/quarterly/annual
 *   handle_saas_cancel_subscription  — Cancel (end-of-period)
 *   handle_saas_create_checkout      — Create PayMongo checkout (payment required)
 *   handle_saas_get_refund_estimate  — Calculate prorated refund amount
 *   handle_saas_request_refund       — Process refund via PayMongo
 *   handle_saas_webhook              — PayMongo webhook receiver
 */

// ── Pricing constants ────────────────────────────────────────────────────────
// Unified Community plan: every feature included. Flat base + tail tiers.
// Legacy plan keys (standard/professional/enterprise) are silently aliased to
// 'community' by `normalize_plan_key()` so any in-flight subscription rows or
// PayMongo metadata from before migration 021 still resolve correctly.
define('SAAS_PLANS', [
    'community' => [
        'label'       => 'Community',
        'description' => 'Every feature included. One simple plan.',
    ],
]);

// Flat base + tail pricing (single tariff for the Community plan).
define('SAAS_FLAT_BASE_FEE', '349.00');         // PHP/month for first 500 props
define('SAAS_FLAT_BASE_PROPERTIES', 500);
define('SAAS_TAIL_TIERS', [
    ['min' => 501,  'max' => 1000,   'price_per_property' => '4.00'],
    ['min' => 1001, 'max' => 999999, 'price_per_property' => '3.00'],
]);

define('SAAS_BILLING_DISCOUNTS', [
    'monthly'   => '0.00',   // No discount
    'quarterly' => '0.10',   // 10% off
    'annual'    => '0.20',   // 20% off
]);

// All limits unified under the Community plan.
define('SAAS_PLAN_LIMITS', [
    'community' => ['max_properties' => 999999, 'max_linked_hoas' => 5],
]);

// One-time migration promo: free months when switching from a competitor
// (requires >= 100 properties; granted via apply_migration_credit handler).
define('SAAS_MIGRATION_CODE', 'SWITCH2HOAPH');
define('SAAS_MIGRATION_CREDIT_MONTHS', 3);
define('SAAS_MIGRATION_CREDIT_MIN_PROPERTIES', 100);

define('SAAS_TRIAL_DAYS', 14);
define('SAAS_SETUP_GRACE_DAYS', 15);
define('SAAS_MAX_PROPERTIES', 999999);

/**
 * Coerce any legacy plan key into the canonical 'community' value.
 * Used everywhere a plan string crosses module boundaries (DB rows, webhook
 * metadata, request payloads) so the rest of the code can assume a single plan.
 *
 * @param string|null $plan
 * @return string Always 'community'.
 */
function normalize_plan_key(?string $plan): string {
    return 'community';
}

// ─────────────────────────────────────────────────────────────────────────────
// Internal helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Resolve PayMongo credentials based on the configured mode (test/live).
 *
 * @return array{secret_key: string, public_key: string, webhook_secret: string, mode: string}
 */
function get_paymongo_keys(): array {
    $cfg  = require '/etc/hoaph-saas/config.php';
    $mode = $cfg['paymongo_mode'] ?? 'test';
    return [
        'secret_key'     => $cfg["paymongo_{$mode}_secret_key"]     ?? '',
        'public_key'     => $cfg["paymongo_{$mode}_public_key"]     ?? '',
        'webhook_secret' => $cfg["paymongo_{$mode}_webhook_secret"] ?? '',
        'mode'           => $mode,
    ];
}

/**
 * Effective per-property rate for the given property count.
 * For ≤ 500 properties this is base_fee / property_count; above 500 it is the
 * weighted average across the flat base and the tail tiers.
 *
 * @param string $plan          Ignored (kept for backward-compat call sites).
 * @param int    $property_count Actual number of properties (>= 1).
 * @return string               Effective price per property as bcmath string.
 */
function get_price_per_property(string $plan, int $property_count): string {
    if ($property_count <= 0) {
        return '0.00';
    }
    $monthly = compute_monthly_base_amount($property_count);
    return bcdiv($monthly, (string) $property_count, 2);
}

/**
 * Return the public tier definitions used by marketing UIs.
 * Format mirrors the legacy structure so existing renderers keep working.
 *
 * @param string $plan Ignored (single-plan model).
 * @return array       Tier rows: [min, max, price_per_property].
 */
function get_plan_tiers(string $plan): array {
    return array_merge(
        [['min' => 1, 'max' => SAAS_FLAT_BASE_PROPERTIES, 'price_per_property' => 'flat']],
        SAAS_TAIL_TIERS
    );
}

/**
 * Compute the monthly subscription amount (no cycle discount applied) for a
 * given property count under the unified Community pricing model.
 *
 * @param int $property_count
 * @return string  Monthly amount as bcmath string with 2 decimals.
 */
function compute_monthly_base_amount(int $property_count): string {
    // Defensive floor: callers should already pass a positive count, but the
    // helper must never produce a wrong total (or worse, a negative) if a
    // future call site forgets to clamp.
    $property_count = max(1, $property_count);
    $monthly = SAAS_FLAT_BASE_FEE;
    if ($property_count <= SAAS_FLAT_BASE_PROPERTIES) {
        return $monthly;
    }
    $remaining = $property_count - SAAS_FLAT_BASE_PROPERTIES;
    foreach (SAAS_TAIL_TIERS as $tier) {
        if ($remaining <= 0) {
            break;
        }
        $tier_size = $tier['max'] - $tier['min'] + 1;
        $in_tier   = min($remaining, $tier_size);
        $monthly   = bcadd($monthly, bcmul((string) $in_tier, $tier['price_per_property'], 2), 2);
        $remaining -= $in_tier;
    }
    return $monthly;
}

/**
 * Build a human-readable price breakdown for the billing UI.
 *
 * @param int $property_count
 * @return array{rows: array<int,array<string,string|int>>, monthly_total: string, effective_per_property: string}
 */
function get_pricing_breakdown(int $property_count): array {
    $rows = [[
        'label'  => 'Base — first ' . SAAS_FLAT_BASE_PROPERTIES . ' properties',
        'count'  => min($property_count, SAAS_FLAT_BASE_PROPERTIES),
        'amount' => SAAS_FLAT_BASE_FEE,
        'rate'   => 'flat',
    ]];
    $monthly = SAAS_FLAT_BASE_FEE;
    if ($property_count > SAAS_FLAT_BASE_PROPERTIES) {
        $remaining = $property_count - SAAS_FLAT_BASE_PROPERTIES;
        foreach (SAAS_TAIL_TIERS as $tier) {
            if ($remaining <= 0) {
                break;
            }
            $tier_size = $tier['max'] - $tier['min'] + 1;
            $in_tier   = min($remaining, $tier_size);
            $cost      = bcmul((string) $in_tier, $tier['price_per_property'], 2);
            $rows[] = [
                'label'  => 'Properties ' . $tier['min'] . '–' . $tier['max'],
                'count'  => $in_tier,
                'amount' => $cost,
                'rate'   => $tier['price_per_property'],
            ];
            $monthly   = bcadd($monthly, $cost, 2);
            $remaining -= $in_tier;
        }
    }
    $effective = $property_count > 0 ? bcdiv($monthly, (string) $property_count, 2) : '0.00';
    return [
        'rows'                  => $rows,
        'monthly_total'         => $monthly,
        'effective_per_property' => $effective,
    ];
}

/**
 * Resolve setup grace end date using trial end + grace days.
 * Keeps backward compatibility for older rows where current_period_end was set to trial end.
 *
 * @param string|null $trial_ends_at
 * @param string|null $stored_period_end
 * @return string|null Y-m-d H:i:s
 */
function resolve_setup_grace_end(?string $trial_ends_at, ?string $stored_period_end): ?string {
    if (empty($trial_ends_at)) {
        return $stored_period_end;
    }

    $trial_end = new \DateTime($trial_ends_at);
    $default_setup_end = clone $trial_end;
    $default_setup_end->add(new \DateInterval('P' . SAAS_SETUP_GRACE_DAYS . 'D'));

    if (empty($stored_period_end)) {
        return $default_setup_end->format('Y-m-d H:i:s');
    }

    try {
        $stored_end = new \DateTime($stored_period_end);
        if ($stored_end <= $trial_end) {
            return $default_setup_end->format('Y-m-d H:i:s');
        }
        return $stored_end->format('Y-m-d H:i:s');
    } catch (\Exception $e) {
        return $default_setup_end->format('Y-m-d H:i:s');
    }
}

/**
 * Calculate the billing amount for a plan + property count + cycle.
 *
 * @param string $plan          Plan key (standard|professional|enterprise)
 * @param int    $property_count Actual number of properties
 * @param string $billing_cycle Cycle key (monthly|quarterly|annual)
 * @return string               Total amount for the cycle period (bcmath string)
 */
function calculate_billing_amount(string $plan, int $property_count, string $billing_cycle): string {
    $months = match ($billing_cycle) {
        'quarterly' => '3',
        'annual'    => '12',
        default     => '1',
    };
    $property_count = max(1, $property_count);
    $monthly = compute_monthly_base_amount($property_count);
    $gross   = bcmul($monthly, $months, 2);

    // Apply cycle discount
    $discount        = SAAS_BILLING_DISCOUNTS[$billing_cycle] ?? '0.00';
    $discount_amount = bcmul($gross, $discount, 2);
    return bcsub($gross, $discount_amount, 2);
}

/**
 * Get the actual property count for a tenant from their instance database.
 *
 * @param PDO    $pdo          Connection to hoaph_saas_db
 * @param int    $tenant_id    Tenant ID
 * @return int                 Number of properties (0 if query fails)
 */
function get_actual_property_count(PDO $pdo, int $tenant_id): int {
    try {
        // Collect this tenant + any child HOAs under it
        $tenant_ids = [$tenant_id];
        $child_stmt = $pdo->prepare(
            'SELECT id FROM saas_tenants WHERE parent_tenant_id = ? AND is_child_hoa = 1'
        );
        $child_stmt->execute([$tenant_id]);
        foreach ($child_stmt->fetchAll() as $child) {
            $tenant_ids[] = (int) $child['id'];
        }

        $total = 0;
        foreach ($tenant_ids as $tid) {
            $stmt = $pdo->prepare('SELECT slug FROM saas_tenants WHERE id = ? LIMIT 1');
            $stmt->execute([$tid]);
            $tenant = $stmt->fetch();
            if (!$tenant) continue;

            $slug = $tenant['slug'];
            $db_slug = preg_replace('/[^a-z0-9]/', '_', $slug);
            $tenant_db = "hoaph_{$db_slug}";

            if (!preg_match('/^hoaph_[a-z0-9_]+$/', $tenant_db)) continue;

            $query = "SELECT COUNT(*) FROM `{$tenant_db}`.properties WHERE status != 'deleted'";
            $count_stmt = $pdo->prepare($query);
            $count_stmt->execute();
            $total += (int) $count_stmt->fetchColumn();
        }

        return max(1, $total);
    } catch (\Exception $e) {
        error_log("Failed to get actual property count for tenant {$tenant_id}: " . $e->getMessage());
        return 0;
    }
}

/**
 * Compute the period end date from a start date and billing cycle.
 *
 * @param string $start_date Y-m-d H:i:s
 * @param string $billing_cycle monthly|quarterly|annual
 * @return string Y-m-d H:i:s
 */
function calculate_period_end(string $start_date, string $billing_cycle): string {
    $dt = new \DateTime($start_date);
    $interval = match ($billing_cycle) {
        'quarterly' => new \DateInterval('P3M'),
        'annual'    => new \DateInterval('P1Y'),
        default     => new \DateInterval('P1M'),
    };
    $dt->add($interval);
    return $dt->format('Y-m-d H:i:s');
}

/**
 * Generate the next sequential invoice number.
 *
 * @param PDO $pdo
 * @return string e.g. INV-2026-0001
 */
function generate_invoice_number(PDO $pdo): string {
    $year = date('Y');
    // FOR UPDATE to prevent TOCTOU race on concurrent checkouts
    $stmt = $pdo->prepare(
        "SELECT invoice_number FROM saas_invoices
         WHERE invoice_number LIKE ? ORDER BY id DESC LIMIT 1 FOR UPDATE"
    );
    $stmt->execute(["INV-{$year}-%"]);
    $last = $stmt->fetchColumn();

    if ($last && preg_match('/INV-\d{4}-(\d+)$/', $last, $m)) {
        $next = (int) $m[1] + 1;
    } else {
        $next = 1;
    }
    return sprintf('INV-%s-%04d', $year, $next);
}

/**
 * Void all pending/draft invoices for a subscription.
 * Called when plan or billing cycle changes to prevent stale invoices.
 *
 * @param PDO $pdo
 * @param int $tenant_id
 * @param int $subscription_id
 * @return int Number of invoices voided
 */
function void_pending_invoices(PDO $pdo, int $tenant_id, int $subscription_id): int {
    $stmt = $pdo->prepare(
        "UPDATE saas_invoices
         SET status = 'void', updated_at = NOW()
         WHERE tenant_id = ? AND subscription_id = ? AND status IN ('pending', 'draft')"
    );
    $stmt->execute([$tenant_id, $subscription_id]);
    return $stmt->rowCount();
}

/**
 * Create a trial subscription for a newly provisioned tenant.
 * Called from saas_auth.php after provisioning.
 *
 * @param PDO $pdo  Connection to hoaph_saas_db
 * @param int $tenant_id
 * @param string $plan  standard|professional (default: standard)
 * @return int  The new subscription ID
 */
function create_trial_subscription(PDO $pdo, int $tenant_id, string $plan = 'community'): int {
    $plan = normalize_plan_key($plan);

    $now       = date('Y-m-d H:i:s');
    $trial_end = date('Y-m-d H:i:s', strtotime('+' . SAAS_TRIAL_DAYS . ' days'));
    $setup_end = date('Y-m-d H:i:s', strtotime($trial_end . ' +' . SAAS_SETUP_GRACE_DAYS . ' days'));
    // During trial, we don't charge yet - amount is placeholder
    $amount    = '0.00';

    $stmt = $pdo->prepare(
        'INSERT INTO saas_subscriptions
         (tenant_id, plan, billing_cycle, status, amount, currency, trial_ends_at,
          current_period_start, current_period_end, property_count)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $tenant_id, $plan, 'monthly', 'trialing', $amount, 'PHP',
        $trial_end, $trial_end, $setup_end, 0,
    ]);

    return (int) $pdo->lastInsertId();
}

// ─────────────────────────────────────────────────────────────────────────────
// Public handlers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Get the current subscription details for the tenant.
 *
 * @param PDO $pdo
 * @param int $tenant_id
 * @return array{status: string, data?: array}
 */
function handle_saas_get_subscription(PDO $pdo, int $tenant_id): array {
    $stmt = $pdo->prepare(
        'SELECT s.*, t.plan AS tenant_plan, t.status AS tenant_status, t.hoa_name
         FROM saas_subscriptions s
         JOIN saas_tenants t ON t.id = s.tenant_id
         WHERE s.tenant_id = ?
         ORDER BY s.id DESC LIMIT 1'
    );
    $stmt->execute([$tenant_id]);
    $sub = $stmt->fetch();

    // If no subscription exists yet (legacy tenant or freshly provisioned)
    if (!$sub) {
        $stmt = $pdo->prepare('SELECT plan, status, hoa_name, trial_ends_at, migration_credit_months, migration_credit_used_at FROM saas_tenants WHERE id = ? LIMIT 1');
        $stmt->execute([$tenant_id]);
        $tenant = $stmt->fetch();
        if (!$tenant) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Tenant not found.'];
        }

        // Calculate trial days remaining from tenant record
        $trial_days_left = 0;
        if (!empty($tenant['trial_ends_at'])) {
            $now = new \DateTime();
            $trial_end = new \DateTime($tenant['trial_ends_at']);
            if ($now < $trial_end) {
                $trial_days_left = max(0, (int) $now->diff($trial_end)->days);
            }
        }

        // Check if tenant has a validated payment method
        $pm_stmt = $pdo->prepare(
            'SELECT id, label, last4, brand FROM saas_payment_methods WHERE tenant_id = ? AND is_locked = 1 LIMIT 1'
        );
        $pm_stmt->execute([$tenant_id]);
        $locked_card = $pm_stmt->fetch();

        $actual_count = get_actual_property_count($pdo, $tenant_id);
        $breakdown    = get_pricing_breakdown(max(1, $actual_count));

        return [
            'status' => 'success',
            'data'   => [
                'subscription'   => null,
                'plan_details'   => SAAS_PLANS['community'],
                'tenant_plan'    => $tenant['plan'],
                'tenant_status'  => $tenant['status'],
                'trial_ends_at'  => $tenant['trial_ends_at'],
                'trial_days_left' => $trial_days_left,
                'has_payment_method' => $locked_card !== false,
                'payment_method' => $locked_card ?: null,
                'billing_options' => get_billing_options(),
                'actual_property_count' => $actual_count,
                'pricing_breakdown' => $breakdown,
                'migration_credit' => [
                    'months_available' => (int) ($tenant['migration_credit_months'] ?? 0),
                    'redeemed_at'      => $tenant['migration_credit_used_at'] ?? null,
                    'min_properties'   => SAAS_MIGRATION_CREDIT_MIN_PROPERTIES,
                    'eligible'         => $tenant['migration_credit_used_at'] === null
                                          && (int) ($tenant['migration_credit_months'] ?? 0) === 0
                                          && $actual_count >= SAAS_MIGRATION_CREDIT_MIN_PROPERTIES,
                ],
            ],
        ];
    }

    // Calculate days remaining in trial or period
    $now = new \DateTime();
    $period_end = new \DateTime($sub['current_period_end']);
    $days_remaining = max(0, (int) $now->diff($period_end)->days);

    $is_trial = $sub['status'] === 'trialing';
    $trial_days_left = 0;
    $setup_grace_days_left = 0;
    $free_days_left = 0;
    $setup_grace_ends_at = null;
    if ($is_trial && $sub['trial_ends_at']) {
        $trial_end = new \DateTime($sub['trial_ends_at']);
        $setup_grace_ends_at = resolve_setup_grace_end($sub['trial_ends_at'], $sub['current_period_end']);
        $setup_end = $setup_grace_ends_at ? new \DateTime($setup_grace_ends_at) : null;

        if ($now < $trial_end) {
            $trial_days_left = max(0, (int) $now->diff($trial_end)->days);
        }
        if ($setup_end !== null && $now >= $trial_end && $now < $setup_end) {
            $setup_grace_days_left = max(0, (int) $now->diff($setup_end)->days);
        }
        if ($setup_end !== null && $now < $setup_end) {
            $free_days_left = max(0, (int) $now->diff($setup_end)->days);
        }
    }

    // Pull migration-credit fields for the active-subscription response too.
    $credit_stmt = $pdo->prepare(
        'SELECT migration_credit_months, migration_credit_used_at
         FROM saas_tenants WHERE id = ? LIMIT 1'
    );
    $credit_stmt->execute([$tenant_id]);
    $credit_row = $credit_stmt->fetch() ?: ['migration_credit_months' => 0, 'migration_credit_used_at' => null];
    $actual_count = get_actual_property_count($pdo, $tenant_id);
    $breakdown    = get_pricing_breakdown(max(1, $actual_count));

    return [
        'status' => 'success',
        'data'   => [
            'subscription' => [
                'id'                   => (int) $sub['id'],
                'plan'                 => $sub['plan'],
                'billing_cycle'        => $sub['billing_cycle'],
                'status'               => $sub['status'],
                'amount'               => $sub['amount'],
                'currency'             => $sub['currency'],
                'trial_ends_at'        => $sub['trial_ends_at'],
                'setup_grace_ends_at'  => $setup_grace_ends_at,
                'current_period_start' => $sub['current_period_start'],
                'current_period_end'   => $sub['current_period_end'],
                'cancelled_at'         => $sub['cancelled_at'],
                'days_remaining'       => $days_remaining,
                'trial_days_left'      => $trial_days_left,
                'setup_grace_days_left' => $setup_grace_days_left,
                'free_days_left'       => $free_days_left,
                'is_trial'             => $is_trial,
                'max_linked_hoas'      => (int) ($sub['max_linked_hoas'] ?? 0),
            ],
            'plan_details'    => SAAS_PLANS['community'],
            'plan_limits'     => SAAS_PLAN_LIMITS['community'],
            'tenant_plan'     => $sub['tenant_plan'],
            'tenant_status'   => $sub['tenant_status'],
            'billing_options' => get_billing_options(),
            'linked_hoas'     => get_linked_hoas($pdo, $tenant_id),
            'actual_property_count' => $actual_count,
            'pricing_breakdown'     => $breakdown,
            'migration_credit'      => [
                'months_available' => (int) ($credit_row['migration_credit_months'] ?? 0),
                'redeemed_at'      => $credit_row['migration_credit_used_at'] ?? null,
                'min_properties'   => SAAS_MIGRATION_CREDIT_MIN_PROPERTIES,
                'eligible'         => $credit_row['migration_credit_used_at'] === null
                                      && (int) ($credit_row['migration_credit_months'] ?? 0) === 0
                                      && $actual_count >= SAAS_MIGRATION_CREDIT_MIN_PROPERTIES,
            ],
        ],
    ];
}

/**
 * Return available plan/cycle options with computed prices.
 *
 * @return array
 */
/**
 * Get billing options for all plans and cycles.
 * Returns tier info and pricing for the slider UI.
 *
 * @return array Array of plan/cycle options with tier definitions
 */
function get_billing_options(): array {
    $options = [];
    // Single Community plan; expose pricing across the three billing cycles.
    $example_count = 100;
    foreach (['monthly', 'quarterly', 'annual'] as $cycle) {
        $amount         = calculate_billing_amount('community', $example_count, $cycle);
        $price_per_prop = get_price_per_property('community', $example_count);
        $options[] = [
            'plan'                   => 'community',
            'billing_cycle'          => $cycle,
            'amount'                 => $amount,
            'example_property_count' => $example_count,
            'price_per_property'     => $price_per_prop,
            'currency'               => 'PHP',
            'label'                  => 'Community — ' . ucfirst($cycle),
            'tiers'                  => get_plan_tiers('community'),
            'flat_base_fee'          => SAAS_FLAT_BASE_FEE,
            'flat_base_properties'   => SAAS_FLAT_BASE_PROPERTIES,
            'tail_tiers'             => SAAS_TAIL_TIERS,
            'cycle_discount'         => SAAS_BILLING_DISCOUNTS[$cycle] ?? '0.00',
        ];
    }
    return $options;
}

/**
 * Get all child HOAs linked under an Enterprise parent tenant.
 *
 * @param PDO $pdo
 * @param int $tenant_id  Parent tenant ID
 * @return array          List of linked HOA summaries
 */
function get_linked_hoas(PDO $pdo, int $tenant_id): array {
    try {
        $stmt = $pdo->prepare(
            'SELECT id, hoa_name, slug, status, created_at
             FROM saas_tenants
             WHERE parent_tenant_id = ? AND is_child_hoa = 1
             ORDER BY created_at ASC'
        );
        $stmt->execute([$tenant_id]);
        $hoas = $stmt->fetchAll();

        // Enrich with property counts
        foreach ($hoas as &$hoa) {
            $tid = (int) $hoa['id'];
            $db_s = preg_replace('/[^a-z0-9]/', '_', $hoa['slug']);
            $db = "hoaph_{$db_s}";
            $hoa['property_count'] = 0;
            if (preg_match('/^hoaph_[a-z0-9_]+$/', $db)) {
                try {
                    $pc = $pdo->query("SELECT COUNT(*) FROM `{$db}`.properties WHERE status != 'deleted'");
                    $hoa['property_count'] = $pc ? (int) $pc->fetchColumn() : 0;
                } catch (\Exception $e) {
                    $hoa['property_count'] = 0;
                }
            }
            $hoa['id'] = (int) $hoa['id'];
        }
        unset($hoa);

        return $hoas;
    } catch (\Exception $e) {
        error_log("get_linked_hoas failed for tenant {$tenant_id}: " . $e->getMessage());
        return [];
    }
}

/**
 * Request provisioning of a new linked HOA under an Enterprise account.
 * Sends an internal notification email — actual provisioning is handled manually.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {hoa_name: string, contact_name?: string, contact_email?: string}
 * @return array{status: string, message: string}
 */
function handle_saas_request_linked_hoa(PDO $pdo, int $tenant_id, array $data): array {
    // Load subscription + limits
    $sub_stmt = $pdo->prepare(
        'SELECT s.plan, s.max_linked_hoas, s.status, t.hoa_name AS parent_name
         FROM saas_subscriptions s
         JOIN saas_tenants t ON t.id = s.tenant_id
         WHERE s.tenant_id = ? ORDER BY s.id DESC LIMIT 1'
    );
    $sub_stmt->execute([$tenant_id]);
    $sub = $sub_stmt->fetch();

    if (!$sub) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Subscription not found.'];
    }
    if (!in_array($sub['status'], ['trialing', 'active'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Subscription must be active to request a linked HOA.'];
    }

    $max_allowed = (int) $sub['max_linked_hoas'];
    $current_count_stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM saas_tenants WHERE parent_tenant_id = ? AND is_child_hoa = 1'
    );
    $current_count_stmt->execute([$tenant_id]);
    $current_linked = (int) $current_count_stmt->fetchColumn();

    if ($current_linked >= $max_allowed) {
        http_response_code(409);
        return [
            'status'  => 'error',
            'message' => "You have reached the maximum of {$max_allowed} linked HOA(s) on your Community plan.",
        ];
    }

    // Validate input
    $hoa_name = trim($data['hoa_name'] ?? '');
    $contact_name_raw = trim((string) ($data['contact_name'] ?? ''));
    $contact_name     = htmlspecialchars($contact_name_raw, ENT_QUOTES, 'UTF-8');
    $contact_email    = filter_var(trim($data['contact_email'] ?? ''), FILTER_VALIDATE_EMAIL);

    if (strlen($hoa_name) < 2 || strlen($hoa_name) > 200) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'HOA name must be between 2 and 200 characters.'];
    }

    // Send notification to the platform team. The old code used PHP mail(), which
    // silently failed because the VPS has no sendmail; the shared mailer reports
    // failures in the log. Still non-fatal for the requester.
    try {
        if (function_exists('saas_send_mail') && function_exists('saas_mail_config')) {
            $conf = saas_mail_config();
            if ($conf['admin_email'] === '') {
                error_log('Linked HOA request: no admin_email / support address configured; notice not sent');
            } else {
                $msg = saas_mail_tpl_notice(
                    'New Linked HOA Request — ' . (string) $sub['parent_name'],
                    'New linked HOA request',
                    [
                        'Parent account: ' . (string) $sub['parent_name'] . ' (tenant ID ' . $tenant_id . ')',
                        'Requested HOA name: ' . $hoa_name,
                        'Contact: ' . $contact_name_raw . ' <' . (string) ($contact_email ?: 'no valid email given') . '>',
                        'Slots used: ' . $current_linked . '/' . $max_allowed,
                        'Please provision the new HOA instance and link it to tenant ID ' . $tenant_id . '.',
                    ],
                    $conf
                );
                $opts = ['conf' => $conf];
                if ($contact_email) {
                    $opts['reply_to'] = [(string) $contact_email, $contact_name_raw];
                }
                if (!saas_send_mail($conf['admin_email'], 'HOA PH team', $msg, $opts)) {
                    error_log('Linked HOA request: notice email could not be sent for tenant ' . $tenant_id);
                }
            }
        } else {
            error_log('Linked HOA request: shared mailer not loaded; notice not sent for tenant ' . $tenant_id);
        }
    } catch (\Throwable $e) {
        error_log('Linked HOA request email failed: ' . $e->getMessage());
        // Non-fatal — still return success to client
    }

    return [
        'status'  => 'success',
        'message' => "Your request for a new linked HOA \"{$hoa_name}\" has been submitted. "
            . "Our team will reach out within 1–2 business days to complete provisioning.",
    ];
}

/**
 * Get paginated invoice history.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {page?: int, per_page?: int}
 * @return array{status: string, data?: array}
 */
function handle_saas_get_invoices(PDO $pdo, int $tenant_id, array $data): array {
    $page     = max(1, (int) ($data['page'] ?? 1));
    $per_page = min(50, max(1, (int) ($data['per_page'] ?? 20)));
    $offset   = ($page - 1) * $per_page;

    $count_stmt = $pdo->prepare('SELECT COUNT(*) FROM saas_invoices WHERE tenant_id = ?');
    $count_stmt->execute([$tenant_id]);
    $total = (int) $count_stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT id, invoice_number, amount, currency, status, description,
                billing_period_start, billing_period_end, due_date, paid_at, created_at
         FROM saas_invoices
         WHERE tenant_id = ?
         ORDER BY created_at DESC
         LIMIT ? OFFSET ?'
    );
    $stmt->execute([$tenant_id, $per_page, $offset]);
    $invoices = $stmt->fetchAll();

    return [
        'status' => 'success',
        'data'   => [
            'invoices'   => $invoices,
            'pagination' => [
                'page'       => $page,
                'per_page'   => $per_page,
                'total'      => $total,
                'total_pages' => (int) ceil($total / $per_page),
            ],
        ],
    ];
}

/**
 * Get paginated payment history.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {page?: int, per_page?: int}
 * @return array{status: string, data?: array}
 */
function handle_saas_get_payments(PDO $pdo, int $tenant_id, array $data): array {
    $page     = max(1, (int) ($data['page'] ?? 1));
    $per_page = min(50, max(1, (int) ($data['per_page'] ?? 20)));
    $offset   = ($page - 1) * $per_page;

    $count_stmt = $pdo->prepare('SELECT COUNT(*) FROM saas_payments WHERE tenant_id = ?');
    $count_stmt->execute([$tenant_id]);
    $total = (int) $count_stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT p.id, p.amount, p.currency, p.payment_method, p.status, p.receipt_url,
                p.gateway_payment_id, p.paid_at, p.created_at,
                i.id AS invoice_id, i.invoice_number, i.description AS invoice_description,
                i.property_count, i.billing_period_start, i.billing_period_end
         FROM saas_payments p
         LEFT JOIN saas_invoices i ON i.id = p.invoice_id
         WHERE p.tenant_id = ?
         ORDER BY p.created_at DESC
         LIMIT ? OFFSET ?'
    );
    $stmt->execute([$tenant_id, $per_page, $offset]);
    $payments = $stmt->fetchAll();

    // Expose a short, tenant-friendly reference number derived from the gateway id.
    foreach ($payments as &$p) {
        $ref = $p['gateway_payment_id'] ?? '';
        $p['reference_no'] = $ref !== '' ? $ref : ('PAY-' . str_pad((string) $p['id'], 6, '0', STR_PAD_LEFT));
    }
    unset($p);

    return [
        'status' => 'success',
        'data'   => [
            'payments'   => $payments,
            'pagination' => [
                'page'       => $page,
                'per_page'   => $per_page,
                'total'      => $total,
                'total_pages' => (int) ceil($total / $per_page),
            ],
        ],
    ];
}

/**
 * Get saved payment methods for the tenant.
 *
 * @param PDO $pdo
 * @param int $tenant_id
 * @return array{status: string, data?: array}
 */
function handle_saas_get_payment_methods(PDO $pdo, int $tenant_id): array {
    $stmt = $pdo->prepare(
        'SELECT id, type, label, last4, brand, exp_month, exp_year, is_default, is_locked, created_at
         FROM saas_payment_methods
         WHERE tenant_id = ?
         ORDER BY is_default DESC, created_at DESC'
    );
    $stmt->execute([$tenant_id]);
    $methods = $stmt->fetchAll();

    return [
        'status' => 'success',
        'data'   => ['payment_methods' => $methods],
    ];
}

/**
 * Remove a saved payment method.
 * Cannot remove locked methods (tied to active subscription) or the sole default.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {payment_method_id: int}
 * @return array{status: string, message?: string}
 */
function handle_saas_remove_payment_method(PDO $pdo, int $tenant_id, array $data): array {
    $pm_id = (int) ($data['payment_method_id'] ?? 0);
    if ($pm_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid payment method ID.'];
    }

    $stmt = $pdo->prepare(
        'SELECT id, is_locked, is_default FROM saas_payment_methods WHERE id = ? AND tenant_id = ?'
    );
    $stmt->execute([$pm_id, $tenant_id]);
    $method = $stmt->fetch();

    if (!$method) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment method not found.'];
    }

    if ((int) $method['is_locked'] === 1) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot remove a payment method tied to an active subscription.'];
    }

    try {
        $pdo->beginTransaction();

        $pdo->prepare('DELETE FROM saas_payment_methods WHERE id = ? AND tenant_id = ?')
            ->execute([$pm_id, $tenant_id]);

        // If we removed the default, promote the most recent remaining one
        if ((int) $method['is_default'] === 1) {
            $pdo->prepare(
                'UPDATE saas_payment_methods SET is_default = 1
                 WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 1'
            )->execute([$tenant_id]);
        }

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS remove_payment_method failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to remove payment method.'];
    }

    return ['status' => 'success', 'message' => 'Payment method removed.'];
}

/**
 * Set a payment method as the default for future billing.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {payment_method_id: int}
 * @return array{status: string, message?: string}
 */
function handle_saas_set_default_payment_method(PDO $pdo, int $tenant_id, array $data): array {
    $pm_id = (int) ($data['payment_method_id'] ?? 0);
    if ($pm_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid payment method ID.'];
    }

    $stmt = $pdo->prepare('SELECT id FROM saas_payment_methods WHERE id = ? AND tenant_id = ?');
    $stmt->execute([$pm_id, $tenant_id]);
    if (!$stmt->fetch()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment method not found.'];
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE saas_payment_methods SET is_default = 0 WHERE tenant_id = ?')
            ->execute([$tenant_id]);
        $pdo->prepare('UPDATE saas_payment_methods SET is_default = 1, updated_at = NOW() WHERE id = ? AND tenant_id = ?')
            ->execute([$pm_id, $tenant_id]);
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS set_default_payment_method failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to update default payment method.'];
    }

    return ['status' => 'success', 'message' => 'Default payment method updated.'];
}

/**
 * Change subscription plan (upgrade/downgrade).
 * Takes effect at next billing period, or immediately for upgrades during trial.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {plan: string, csrf_token: string}
 * @return array{status: string, message?: string}
 */
function handle_saas_change_plan(PDO $pdo, int $tenant_id, array $data): array {
    // Single-plan model: requests are accepted as a no-op for forward compat
    // (so older SaaS UI builds that still send 'plan' don't error out).
    $new_plan = normalize_plan_key($data['plan'] ?? 'community');

    // Get current subscription
    $stmt = $pdo->prepare(
        'SELECT id, plan, billing_cycle, status, current_period_end, trial_ends_at
         FROM saas_subscriptions WHERE tenant_id = ? ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$tenant_id]);
    $sub = $stmt->fetch();

    if (!$sub) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'No active subscription found.'];
    }
    if (in_array($sub['status'], ['cancelled', 'expired'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot change plan on a cancelled subscription.'];
    }

    // Lookup tenant DB config for settings sync.
    $t_stmt = $pdo->prepare('SELECT db_name FROM saas_tenants WHERE id = ?');
    $t_stmt->execute([$tenant_id]);
    $t_row = $t_stmt->fetch();
    $plan_limits = SAAS_PLAN_LIMITS['community'];
    $new_max = $plan_limits['max_properties'];
    $new_max_linked_hoas = $plan_limits['max_linked_hoas'];

    // Get actual property count
    $property_count = get_actual_property_count($pdo, $tenant_id);
    if ($property_count === 0) {
        $property_count = 1;
    }

    $new_amount = calculate_billing_amount($new_plan, $property_count, $sub['billing_cycle']);

    try {
        $pdo->beginTransaction();

        // Void any pending invoices from the old plan/cycle
        void_pending_invoices($pdo, $tenant_id, (int) $sub['id']);

        // Update subscription including max_linked_hoas (tenant_id in WHERE for defense-in-depth)
        $pdo->prepare(
            'UPDATE saas_subscriptions SET plan = ?, amount = ?, property_count = ?, max_linked_hoas = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?'
        )->execute([$new_plan, $new_amount, $property_count, $new_max_linked_hoas, $sub['id'], $tenant_id]);

        // Update tenant plan
        $pdo->prepare('UPDATE saas_tenants SET plan = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$new_plan, $tenant_id]);

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS change_plan failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to change plan. Please try again.'];
    }

    // Sync max_properties + saas_plan into tenant's own settings table
    if ($t_row && $t_row['db_name']) {
        try {
            $tenant_cfg = '/etc/hoaph-saas/tenants/' . $t_row['db_name'] . '.php';
            $real_cfg = realpath($tenant_cfg);
            if ($real_cfg !== false && str_starts_with($real_cfg, '/etc/hoaph-saas/tenants/')) {
                $cfg = require $real_cfg;
                $t_pdo = new PDO(
                    sprintf('mysql:host=%s;dbname=%s;charset=%s',
                        $cfg['db_host'] ?? 'localhost',
                        $cfg['db_name'],
                        $cfg['db_charset'] ?? 'utf8mb4'),
                    $cfg['db_user'],
                    $cfg['db_pass'],
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                );
                $t_pdo->prepare(
                    "INSERT INTO settings (setting_key, setting_value) VALUES ('max_properties', ?) ON DUPLICATE KEY UPDATE setting_value = ?"
                )->execute([(string) $new_max, (string) $new_max]);
                $t_pdo->prepare(
                    "INSERT INTO settings (setting_key, setting_value) VALUES ('saas_plan', ?) ON DUPLICATE KEY UPDATE setting_value = ?"
                )->execute([$new_plan, $new_plan]);

                // Single-plan model: every module is allowed; nothing to disable on plan change.
                unset($t_pdo);
            }
        } catch (\Throwable $e) {
            error_log('SaaS change_plan tenant sync failed: ' . $e->getMessage());
        }
    }

    return [
        'status'  => 'success',
        'message' => 'Plan changed to ' . ucfirst($new_plan) . '.',
        'data'    => [
            'plan'   => $new_plan,
            'amount' => $new_amount,
            'cycle'  => $sub['billing_cycle'],
        ],
    ];
}

/**
 * Switch billing cycle (monthly/quarterly/annual).
 * New pricing takes effect at next renewal.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {billing_cycle: string, csrf_token: string}
 * @return array{status: string, message?: string}
 */
function handle_saas_change_billing_cycle(PDO $pdo, int $tenant_id, array $data): array {
    $new_cycle = trim($data['billing_cycle'] ?? '');
    $allowed   = ['monthly', 'quarterly', 'annual'];
    if (!in_array($new_cycle, $allowed, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid billing cycle.'];
    }

    $stmt = $pdo->prepare(
        'SELECT id, plan, billing_cycle, status
         FROM saas_subscriptions WHERE tenant_id = ? ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$tenant_id]);
    $sub = $stmt->fetch();

    if (!$sub) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'No active subscription found.'];
    }
    if ($sub['billing_cycle'] === $new_cycle) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Already on ' . $new_cycle . ' billing.'];
    }
    if (in_array($sub['status'], ['cancelled', 'expired'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Cannot change billing on a cancelled subscription.'];
    }

    // Get actual property count
    $property_count = get_actual_property_count($pdo, $tenant_id);
    if ($property_count === 0) {
        $property_count = 1;
    }

    $new_amount = calculate_billing_amount($sub['plan'], $property_count, $new_cycle);

    try {
        $pdo->beginTransaction();

        // Void any pending invoices from the old cycle
        void_pending_invoices($pdo, $tenant_id, (int) $sub['id']);

        $pdo->prepare(
            'UPDATE saas_subscriptions SET billing_cycle = ?, amount = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?'
        )->execute([$new_cycle, $new_amount, $sub['id'], $tenant_id]);
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS change_billing_cycle failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to change billing cycle.'];
    }

    return [
        'status'  => 'success',
        'message' => 'Billing cycle changed to ' . $new_cycle . '. New rate: PHP '
                     . number_format((float) $new_amount, 2) . '.',
        'data'    => [
            'billing_cycle' => $new_cycle,
            'amount'        => $new_amount,
            'plan'          => $sub['plan'],
        ],
    ];
}

/**
 * Cancel subscription. Remains active until current_period_end.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {reason?: string, csrf_token: string}
 * @return array{status: string, message?: string}
 */
function handle_saas_cancel_subscription(PDO $pdo, int $tenant_id, array $data): array {
    $reason = trim($data['reason'] ?? '');
    if (strlen($reason) > 500) {
        $reason = substr($reason, 0, 500);
    }

    $stmt = $pdo->prepare(
        'SELECT id, status, current_period_end
         FROM saas_subscriptions WHERE tenant_id = ? ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$tenant_id]);
    $sub = $stmt->fetch();

    if (!$sub) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'No subscription found.'];
    }
    if (in_array($sub['status'], ['cancelled', 'expired'], true)) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Subscription is already cancelled.'];
    }

    $pdo->prepare(
        'UPDATE saas_subscriptions
         SET status = ?, cancelled_at = NOW(), cancel_reason = ?, updated_at = NOW()
         WHERE id = ? AND tenant_id = ?'
    )->execute(['cancelled', $reason ?: null, $sub['id'], $tenant_id]);

    return [
        'status'  => 'success',
        'message' => 'Subscription cancelled. Access continues until '
                     . date('M j, Y', strtotime($sub['current_period_end'])) . '.',
        'data'    => [
            'active_until' => $sub['current_period_end'],
        ],
    ];
}

/**
 * Create a ₱1 PayMongo checkout session to validate and save a card.
 * On successful payment (webhook), the card is saved, locked, and a trialing
 * subscription is created with the selected plan and billing cycle.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {plan: string, billing_cycle: string}
 * @return array{status: string, data?: array, message?: string}
 */
function handle_saas_validate_card(PDO $pdo, int $tenant_id, array $data): array {
    $pm = get_paymongo_keys();
    $secret_key = $pm['secret_key'];

    if ($secret_key === '') {
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Payment processing is not yet configured. Please contact support.'];
    }

    // Validate plan and cycle
    $plan  = normalize_plan_key($data['plan'] ?? 'community');
    $cycle = trim($data['billing_cycle'] ?? 'monthly');
    $allowed_cycles = ['monthly', 'quarterly', 'annual'];
    if (!in_array($cycle, $allowed_cycles, true)) {
        $cycle = 'monthly';
    }

    // Check tenant doesn't already have a subscription
    $sub_stmt = $pdo->prepare(
        "SELECT id FROM saas_subscriptions WHERE tenant_id = ? AND status NOT IN ('cancelled','expired') LIMIT 1"
    );
    $sub_stmt->execute([$tenant_id]);
    if ($sub_stmt->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'You already have an active subscription.'];
    }

    // Check tenant already has a validated card
    $card_stmt = $pdo->prepare(
        'SELECT id FROM saas_payment_methods WHERE tenant_id = ? AND is_locked = 1 LIMIT 1'
    );
    $card_stmt->execute([$tenant_id]);
    if ($card_stmt->fetch()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'You already have a validated payment method. Please choose a plan to subscribe.'];
    }

    // Rate limit: max 5 validation attempts per tenant per hour
    $rate_stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM saas_invoices
         WHERE tenant_id = ? AND description = 'Card validation' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
    );
    $rate_stmt->execute([$tenant_id]);
    if ((int) $rate_stmt->fetchColumn() >= 5) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many validation attempts. Please try again later.'];
    }

    $cfg = require '/etc/hoaph-saas/config.php';

    // Create a ₱1 validation invoice (wrap in transaction for invoice number generation)
    $pdo->beginTransaction();
    $inv_number = generate_invoice_number($pdo);
    $pdo->prepare(
        'INSERT INTO saas_invoices
         (tenant_id, subscription_id, invoice_number, amount, currency, status,
          description, billing_period_start, billing_period_end, due_date)
         VALUES (?, NULL, ?, ?, ?, ?, ?, CURDATE(), CURDATE(), CURDATE())'
    )->execute([
        $tenant_id, $inv_number, '1.00', 'PHP', 'pending', 'Card validation',
    ]);
    $invoice_id = (int) $pdo->lastInsertId();
    $pdo->commit();

    // ₱1 = 100 centavos
    $amount_centavos = 100;

    $checkout_payload = [
        'data' => [
            'attributes' => [
                'send_email_receipt' => false,
                'show_description'   => true,
                'show_line_items'    => true,
                'description'        => 'HOA PH — Card Validation (₱1.00)',
                'line_items'         => [[
                    'currency'    => 'PHP',
                    'amount'      => $amount_centavos,
                    'description' => 'Card validation — this ₱1.00 charge confirms your payment method.',
                    'name'        => 'Payment Method Validation',
                    'quantity'    => 1,
                ]],
                'payment_method_types' => ['card', 'gcash', 'grab_pay', 'paymaya', 'qrph'],
                'success_url' => rtrim($cfg['app_url'], '/') . '/#billing?payment=card_validated',
                'cancel_url'  => rtrim($cfg['app_url'], '/') . '/#billing?payment=cancelled',
                'metadata'    => [
                    'tenant_id'       => $tenant_id,
                    'invoice_id'      => $invoice_id,
                    'type'            => 'card_validation',
                    'plan'            => $plan,
                    'billing_cycle'   => $cycle,
                ],
            ],
        ],
    ];

    // Call PayMongo Checkout Sessions API
    $ch = curl_init('https://api.paymongo.com/v1/checkout_sessions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($secret_key . ':'),
        ],
        CURLOPT_POSTFIELDS => json_encode($checkout_payload),
        CURLOPT_TIMEOUT    => 30,
    ]);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error !== '') {
        error_log('PayMongo curl error (validate_card): ' . $curl_error);
        http_response_code(502);
        return ['status' => 'error', 'message' => 'Payment gateway unavailable. Try again later.'];
    }

    $result = json_decode($response, true);
    if ($http_code < 200 || $http_code >= 300 || !isset($result['data']['attributes']['checkout_url'])) {
        error_log('PayMongo validate_card error: HTTP ' . $http_code . ' — ' . $response);
        http_response_code(502);
        return ['status' => 'error', 'message' => 'Could not create checkout session. Try again later.'];
    }

    $checkout_url = $result['data']['attributes']['checkout_url'];
    $session_id   = $result['data']['id'] ?? '';

    // Store the gateway reference on the invoice
    $pdo->prepare('UPDATE saas_invoices SET gateway_invoice_id = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$session_id, $invoice_id]);

    return [
        'status' => 'success',
        'data'   => [
            'checkout_url' => $checkout_url,
            'session_id'   => $session_id,
            'invoice_id'   => $invoice_id,
        ],
    ];
}

/**
 * Redeem the one-time migration promo code (SWITCH2HOAPH). Grants the tenant
 * SAAS_MIGRATION_CREDIT_MONTHS months of free Community-plan base fee, applied
 * to the next invoice generated via handle_saas_create_checkout.
 *
 * Eligibility:
 *   - Tenant must not have already redeemed the credit (one-time per tenant).
 *   - Tenant must have at least SAAS_MIGRATION_CREDIT_MIN_PROPERTIES properties.
 *   - Code must match SAAS_MIGRATION_CODE (case-insensitive).
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data  {code: string, csrf_token: string}
 * @return array{status: string, data?: array, message?: string}
 */
function handle_saas_apply_migration_credit(PDO $pdo, int $tenant_id, array $data): array {
    $code = strtoupper(trim((string) ($data['code'] ?? '')));
    if ($code === '' || !hash_equals(SAAS_MIGRATION_CODE, $code)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid promo code.'];
    }

    $property_count = get_actual_property_count($pdo, $tenant_id);
    if ($property_count < SAAS_MIGRATION_CREDIT_MIN_PROPERTIES) {
        http_response_code(403);
        return [
            'status'  => 'error',
            'message' => 'Migration credit requires at least '
                       . SAAS_MIGRATION_CREDIT_MIN_PROPERTIES
                       . ' properties. You currently have ' . $property_count . '.',
        ];
    }

    // Atomic conditional redemption: stamp `migration_credit_used_at` immediately
    // so a second concurrent call cannot pass eligibility. Two competing requests
    // race on the same row; only one rowCount() === 1 succeeds.
    $upd = $pdo->prepare(
        'UPDATE saas_tenants
         SET migration_credit_months  = ?,
             migration_credit_used_at = NOW(),
             updated_at               = NOW()
         WHERE id = ?
           AND migration_credit_months = 0
           AND migration_credit_used_at IS NULL'
    );
    $upd->execute([SAAS_MIGRATION_CREDIT_MONTHS, $tenant_id]);
    if ($upd->rowCount() === 0) {
        // Either the tenant doesn't exist, or the credit was already redeemed
        // (possibly by a concurrent request that won the race).
        $check = $pdo->prepare('SELECT id FROM saas_tenants WHERE id = ? LIMIT 1');
        $check->execute([$tenant_id]);
        if (!$check->fetch()) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Tenant not found.'];
        }
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Migration credit has already been redeemed for this account.'];
    }

    return [
        'status' => 'success',
        'data'   => [
            'credit_months'    => SAAS_MIGRATION_CREDIT_MONTHS,
            'monthly_estimate' => compute_monthly_base_amount($property_count),
            'message'          => SAAS_MIGRATION_CREDIT_MONTHS
                                . ' months of Community plan credit applied. It will be deducted from your next invoice.',
        ],
    ];
}

/**
 * Create a PayMongo checkout session for paying an invoice or activating subscription.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {invoice_id?: int, payment_method?: string, csrf_token: string}
 * @return array{status: string, data?: array, message?: string}
 */
function handle_saas_create_checkout(PDO $pdo, int $tenant_id, array $data): array {
    $pm = get_paymongo_keys();
    $secret_key = $pm['secret_key'];

    if ($secret_key === '') {
        http_response_code(503);
        return [
            'status'  => 'error',
            'message' => 'Payment processing is not yet configured. Please contact support.',
        ];
    }

    // Rate limit: max 5 pending checkouts per tenant per hour
    $rate_stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM saas_invoices
         WHERE tenant_id = ? AND status = 'pending' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
    );
    $rate_stmt->execute([$tenant_id]);
    if ((int) $rate_stmt->fetchColumn() >= 5) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many checkout attempts. Please try again later.'];
    }

    // Determine what we're paying for
    $invoice_id = (int) ($data['invoice_id'] ?? 0);
    // QR Ph only until DTI/BIR documents are approved for card/ewallet payments
    $payment_types = ['qrph'];

    // Get the subscription
    // Load config for app_url
    $cfg = require '/etc/hoaph-saas/config.php';

    $stmt = $pdo->prepare(
        'SELECT id, plan, billing_cycle, amount, status, trial_ends_at, current_period_end, property_count
         FROM saas_subscriptions WHERE tenant_id = ? ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$tenant_id]);
    $sub = $stmt->fetch();

    // If no subscription exists, create one from the requested plan + cycle
    if (!$sub) {
        $new_plan  = normalize_plan_key($data['plan'] ?? 'community');
        $new_cycle = $data['billing_cycle'] ?? 'monthly';

        $allowed_cycles = ['monthly', 'quarterly', 'annual'];
        if (!in_array($new_cycle, $allowed_cycles, true)) {
            $new_cycle = 'monthly';
        }

        // Get actual property count from tenant database
        $property_count = get_actual_property_count($pdo, $tenant_id);
        if ($property_count === 0) {
            $property_count = 1; // Minimum for calculation
        }

        // Create subscription — stays trialing until payment is confirmed via webhook
        $now = date('Y-m-d H:i:s');
        $period_end_str = calculate_period_end($now, $new_cycle);
        $billing_amount = calculate_billing_amount($new_plan, $property_count, $new_cycle);

        $pdo->prepare(
            'INSERT INTO saas_subscriptions
             (tenant_id, plan, billing_cycle, status, amount, currency,
              current_period_start, current_period_end, property_count)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenant_id, $new_plan, $new_cycle, 'trialing', $billing_amount, 'PHP',
            $now, $period_end_str, $property_count,
        ]);

        // Update tenant plan to match
        $pdo->prepare('UPDATE saas_tenants SET plan = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$new_plan, $tenant_id]);

        // Populate $sub so the checkout code below can reference it
        $sub = [
            'id'              => (int) $pdo->lastInsertId(),
            'plan'            => $new_plan,
            'billing_cycle'   => $new_cycle,
            'status'          => 'trialing',
            'amount'          => $billing_amount,
            'property_count'  => $property_count,
            'current_period_end' => $period_end_str,
        ];

        // Fall through to create invoice and redirect to PayMongo checkout.
        // Subscription only activates after successful payment (webhook).
    }

    // Get or create invoice
    if ($invoice_id > 0) {
        $stmt = $pdo->prepare(
            'SELECT id, amount, status, invoice_number
             FROM saas_invoices WHERE id = ? AND tenant_id = ? LIMIT 1'
        );
        $stmt->execute([$invoice_id, $tenant_id]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Invoice not found.'];
        }
        if ($invoice['status'] === 'paid') {
            http_response_code(409);
            return ['status' => 'error', 'message' => 'Invoice is already paid.'];
        }
        $amount = $invoice['amount'];
        $description = 'HOA PH — Invoice ' . $invoice['invoice_number'];
    } else {
        // Create an invoice for the current subscription period
        // If subscription was in trial, transition it to active and recalculate based on current property count
        $property_count = $sub['property_count'] ?? get_actual_property_count($pdo, $tenant_id);
        if ($property_count === 0) {
            $property_count = 1;
        }

        $amount = calculate_billing_amount($sub['plan'], $property_count, $sub['billing_cycle']);

        // ── Migration credit (transactional, race-safe) ────────────────
        // Wrap the credit read + decrement + invoice insert in a single
        // transaction. We SELECT … FOR UPDATE the tenant row so two concurrent
        // checkout attempts cannot both consume the same credit balance, and
        // we use a conditional UPDATE (WHERE migration_credit_months >= ?) as
        // a defense-in-depth gate even if the lock is bypassed by an engine
        // mismatch (e.g., MyISAM table accidentally migrated).
        $pdo->beginTransaction();
        $credit_committed = false;

        try {
            $credit_stmt = $pdo->prepare(
                'SELECT migration_credit_months, migration_credit_used_at
                 FROM saas_tenants WHERE id = ? FOR UPDATE'
            );
            $credit_stmt->execute([$tenant_id]);
            $credit_row    = $credit_stmt->fetch() ?: ['migration_credit_months' => 0, 'migration_credit_used_at' => null];
            $credit_months = (int) ($credit_row['migration_credit_months'] ?? 0);
            $credit_used   = 0;
            $credit_amount = '0.00';

            if ($credit_months > 0) {
                $cycle_months  = match ($sub['billing_cycle']) {
                    'quarterly' => 3,
                    'annual'    => 12,
                    default     => 1,
                };
                $credit_used   = min($credit_months, $cycle_months);
                $monthly_base  = compute_monthly_base_amount((int) $property_count);
                $credit_amount = bcmul((string) $credit_used, $monthly_base, 2);
                if (bccomp($credit_amount, $amount, 2) > 0) {
                    $credit_amount = $amount;
                }
                $amount = bcsub($amount, $credit_amount, 2);
                if (bccomp($amount, '0', 2) < 0) {
                    $amount = '0.00';
                }

                // Atomic decrement gated on the still-available balance.
                $first_use_sql = $credit_row['migration_credit_used_at'] === null
                    ? ', migration_credit_used_at = NOW()'
                    : '';
                $dec = $pdo->prepare(
                    "UPDATE saas_tenants
                     SET migration_credit_months = migration_credit_months - ?{$first_use_sql},
                         updated_at = NOW()
                     WHERE id = ? AND migration_credit_months >= ?"
                );
                $dec->execute([$credit_used, $tenant_id, $credit_used]);
                if ($dec->rowCount() === 0) {
                    // Lost the race or concurrent decrement happened. Recompute
                    // amount without credit and proceed without applying any.
                    $pdo->rollBack();
                    $pdo->beginTransaction();
                    $credit_used   = 0;
                    $credit_amount = '0.00';
                    $amount = calculate_billing_amount($sub['plan'], $property_count, $sub['billing_cycle']);
                }
            }

            $now = date('Y-m-d H:i:s');
            $period_start = $now;
            $period_end_str = calculate_period_end($now, $sub['billing_cycle']);
            $period_end = date('Y-m-d', strtotime($period_end_str));
            $due_date = date('Y-m-d', strtotime('+7 days'));
            $inv_number = generate_invoice_number($pdo);

            // Transition subscription from trialing → active if needed
            if ($sub['status'] === 'trialing') {
                $pdo->prepare(
                    'UPDATE saas_subscriptions 
                     SET status = ?, amount = ?, property_count = ?, current_period_start = ?, current_period_end = ?, updated_at = NOW()
                     WHERE id = ? AND tenant_id = ?'
                )->execute([
                    'active', $amount, $property_count, $period_start, $period_end_str, $sub['id'], $tenant_id
                ]);
            }

            $description_label = ucfirst($sub['plan']) . ' plan — ' . ucfirst($sub['billing_cycle']);
            if ($credit_used > 0) {
                $description_label .= ' (migration credit ' . $credit_used . ' mo applied: −₱' . $credit_amount . ')';
            }

            $invoice_status = bccomp($amount, '0', 2) === 0 ? 'paid' : 'pending';

            $pdo->prepare(
                'INSERT INTO saas_invoices
                 (tenant_id, subscription_id, invoice_number, amount, currency, status,
                  description, billing_period_start, billing_period_end, due_date, paid_at, property_count)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $tenant_id, $sub['id'], $inv_number, $amount, 'PHP', $invoice_status,
                $description_label,
                date('Y-m-d', strtotime($period_start)), $period_end, $due_date,
                $invoice_status === 'paid' ? $now : null,
                $property_count,
            ]);
            $invoice_id = (int) $pdo->lastInsertId();
            $description = 'HOA PH — Invoice ' . $inv_number;

            // If credit covered the entire invoice, record a synthetic payment
            // (audit-trail integrity), activate subscription, and skip PayMongo.
            if ($invoice_status === 'paid') {
                $pdo->prepare(
                    'INSERT INTO saas_payments
                     (tenant_id, invoice_id, amount, currency, payment_method, status,
                      gateway_payment_id, paid_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
                )->execute([
                    $tenant_id, $invoice_id, $credit_amount, 'PHP',
                    'migration_credit', 'paid', 'CREDIT-' . $inv_number,
                ]);

                $pdo->prepare(
                    "UPDATE saas_subscriptions
                     SET status = 'active', current_period_start = ?, current_period_end = ?, updated_at = NOW()
                     WHERE id = ? AND tenant_id = ?"
                )->execute([$period_start, $period_end_str, $sub['id'], $tenant_id]);

                $pdo->prepare("UPDATE saas_tenants SET status = 'active', updated_at = NOW() WHERE id = ?")
                    ->execute([$tenant_id]);

                $pdo->commit();
                $credit_committed = true;

                error_log(sprintf(
                    'SaaS migration credit fully covered invoice: tenant=%d invoice=%d months=%d amount=%s',
                    $tenant_id,
                    $invoice_id,
                    $credit_used,
                    $credit_amount
                ));

                return [
                    'status' => 'success',
                    'data'   => [
                        'checkout_url'    => null,
                        'invoice_id'      => $invoice_id,
                        'paid_by_credit'  => true,
                        'credit_applied'  => $credit_amount,
                        'months_credited' => $credit_used,
                        'message'         => 'Invoice fully paid by migration credit. Subscription activated.',
                    ],
                ];
            }

            $pdo->commit();
            $credit_committed = true;
        } finally {
            if (!$credit_committed && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    // Amount in centavos (PayMongo uses smallest currency unit)
    $amount_centavos = (int) bcmul($amount, '100', 0);

    // Get tenant info for checkout metadata
    $stmt = $pdo->prepare('SELECT hoa_name, slug FROM saas_tenants WHERE id = ? LIMIT 1');
    $stmt->execute([$tenant_id]);
    $tenant = $stmt->fetch();

    $checkout_payload = [
        'data' => [
            'attributes' => [
                'send_email_receipt' => true,
                'show_description'   => true,
                'show_line_items'    => true,
                'description'        => $description,
                'line_items'         => [[
                    'currency'    => 'PHP',
                    'amount'      => $amount_centavos,
                    'description' => $description,
                    'name'        => ucfirst($sub['plan']) . ' Plan — ' . ucfirst($sub['billing_cycle']),
                    'quantity'    => 1,
                ]],
                'payment_method_types' => $payment_types,
                'success_url' => rtrim($cfg['app_url'], '/') . '/#billing?payment=success',
                'cancel_url'  => rtrim($cfg['app_url'], '/') . '/#billing?payment=cancelled',
                'metadata'    => [
                    'tenant_id'  => $tenant_id,
                    'invoice_id' => $invoice_id,
                    'plan'       => $sub['plan'],
                ],
            ],
        ],
    ];

    // Call PayMongo Checkout Sessions API
    $ch = curl_init('https://api.paymongo.com/v1/checkout_sessions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($secret_key . ':'),
        ],
        CURLOPT_POSTFIELDS => json_encode($checkout_payload),
        CURLOPT_TIMEOUT    => 30,
    ]);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error !== '') {
        error_log('PayMongo curl error: ' . $curl_error);
        http_response_code(502);
        return ['status' => 'error', 'message' => 'Payment gateway unavailable. Try again later.'];
    }

    $result = json_decode($response, true);
    if ($http_code < 200 || $http_code >= 300 || !isset($result['data']['attributes']['checkout_url'])) {
        error_log('PayMongo checkout error: HTTP ' . $http_code . ' — ' . $response);
        http_response_code(502);
        return ['status' => 'error', 'message' => 'Could not create checkout session. Try again later.'];
    }

    $checkout_url = $result['data']['attributes']['checkout_url'];
    $session_id   = $result['data']['id'] ?? '';

    // Store the gateway reference on the invoice
    $pdo->prepare('UPDATE saas_invoices SET gateway_invoice_id = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$session_id, $invoice_id]);

    return [
        'status' => 'success',
        'data'   => [
            'checkout_url' => $checkout_url,
            'session_id'   => $session_id,
            'invoice_id'   => $invoice_id,
        ],
    ];
}

/**
 * Cancel a pending checkout — void unpaid invoices and remove subscriptions
 * that were auto-created during checkout but never paid.
 * Called when the user returns from PayMongo with payment=cancelled.
 *
 * @param PDO $pdo
 * @param int $tenant_id
 * @return array{status: string, message: string}
 */
function handle_saas_cancel_pending_checkout(PDO $pdo, int $tenant_id): array {
    $voided = 0;

    // Void all pending invoices that have no payments
    $stmt = $pdo->prepare(
        "SELECT i.id FROM saas_invoices i
         LEFT JOIN saas_payments p ON p.invoice_id = i.id AND p.status = 'paid'
         WHERE i.tenant_id = ? AND i.status = 'pending' AND p.id IS NULL"
    );
    $stmt->execute([$tenant_id]);
    $pending_ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);

    if (!empty($pending_ids)) {
        $placeholders = implode(',', array_fill(0, count($pending_ids), '?'));
        $pdo->prepare(
            "UPDATE saas_invoices SET status = 'void', updated_at = NOW()
             WHERE id IN ({$placeholders}) AND tenant_id = ?"
        )->execute([...$pending_ids, $tenant_id]);
        $voided = count($pending_ids);
    }

    // If subscription is 'trialing' with no trial_ends_at (auto-created during checkout)
    // and has zero paid invoices, remove it so the user sees the plan picker again
    $sub_stmt = $pdo->prepare(
        'SELECT s.id FROM saas_subscriptions s
         WHERE s.tenant_id = ? AND s.status = ? AND s.trial_ends_at IS NULL
         ORDER BY s.id DESC LIMIT 1'
    );
    $sub_stmt->execute([$tenant_id, 'trialing']);
    $orphan_sub = $sub_stmt->fetchColumn();

    $sub_removed = false;
    if ($orphan_sub) {
        // Only remove if this tenant has never had a successful payment
        $pay_check = $pdo->prepare(
            "SELECT COUNT(*) FROM saas_payments WHERE tenant_id = ? AND status = 'paid'"
        );
        $pay_check->execute([$tenant_id]);
        if ((int) $pay_check->fetchColumn() === 0) {
            $pdo->prepare('DELETE FROM saas_subscriptions WHERE id = ? AND tenant_id = ?')
                ->execute([$orphan_sub, $tenant_id]);
            $sub_removed = true;
        }
    }

    return [
        'status'  => 'success',
        'message' => "Checkout cancelled. {$voided} pending invoice(s) voided."
                   . ($sub_removed ? ' Subscription removed.' : ''),
    ];
}

/**
 * Handle PayMongo webhook events (payment.paid, payment.failed, etc.).
 * This handler is called from an unauthenticated route — verifies webhook signature.
 *
 * @param PDO   $pdo
 * @param array $data  Raw webhook payload (parsed JSON)
 * @return array{status: string}
 */
function handle_saas_webhook(PDO $pdo, array $data, string $raw_body = ''): array {
    $pm = get_paymongo_keys();
    $webhook_secret = $pm['webhook_secret'];

    // Fail-closed: reject all webhooks if secret is not configured
    if ($webhook_secret === '') {
        error_log('CRITICAL: PayMongo webhook secret not configured — rejecting all webhooks');
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Webhook processing unavailable.'];
    }

    $signature_header = $_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '';
        if ($signature_header === '') {
            http_response_code(401);
            return ['status' => 'error', 'message' => 'Missing signature.'];
        }

        // PayMongo sends: t=<timestamp>,te=<test_signature>,li=<live_signature>
        $parts = [];
        foreach (explode(',', $signature_header) as $segment) {
            [$key, $value] = explode('=', $segment, 2) + [1 => ''];
            $parts[$key] = $value;
        }

        $timestamp = $parts['t'] ?? '';

        // Reject webhooks older than 5 minutes to prevent replay attacks
        if ($timestamp === '' || abs(time() - (int) $timestamp) > 300) {
            error_log('PayMongo webhook: timestamp too old or missing: ' . $timestamp);
            http_response_code(401);
            return ['status' => 'error', 'message' => 'Stale webhook.'];
        }

        // Use raw body passed from api.php; fallback to php://input if empty
        if ($raw_body === '') {
            $raw_body = file_get_contents('php://input');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $raw_body, $webhook_secret);

        // Check both test and live signatures
        $test_sig = $parts['te'] ?? '';
        $live_sig = $parts['li'] ?? '';
        if (!hash_equals($expected, $test_sig) && !hash_equals($expected, $live_sig)) {
            error_log('PayMongo webhook signature mismatch');
            http_response_code(401);
            return ['status' => 'error', 'message' => 'Invalid signature.'];
        }

    $event_type = $data['data']['attributes']['type'] ?? '';
    $event_id   = $data['data']['id'] ?? '';
    $resource   = $data['data']['attributes']['data'] ?? [];

    if ($event_id === '' || $event_type === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid webhook payload.'];
    }

    // Atomic idempotency — INSERT IGNORE with UNIQUE KEY on event_id prevents duplicates
    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO saas_webhook_events (event_id, event_type, payload) VALUES (?, ?, ?)'
    );
    $stmt->execute([$event_id, $event_type, json_encode($data)]);
    if ($stmt->rowCount() === 0) {
        return ['status' => 'success', 'message' => 'Already processed.'];
    }

    // Process based on event type
    switch ($event_type) {
        case 'checkout_session.payment.paid':
            return process_payment_success($pdo, $resource);

        case 'payment.failed':
            return process_payment_failed($pdo, $resource);

        default:
            // Log but don't fail on unknown events
            return ['status' => 'success', 'message' => 'Event type not handled.'];
    }
}

/**
 * Process a successful payment from PayMongo webhook.
 *
 * @param PDO   $pdo
 * @param array $resource  The checkout session or payment resource
 * @return array{status: string}
 */
function process_payment_success(PDO $pdo, array $resource): array {
    $metadata   = $resource['attributes']['metadata'] ?? [];
    $tenant_id  = (int) ($metadata['tenant_id'] ?? 0);
    $invoice_id = (int) ($metadata['invoice_id'] ?? 0);

    if ($tenant_id <= 0 || $invoice_id <= 0) {
        error_log('PayMongo webhook: missing metadata tenant_id/invoice_id');
        return ['status' => 'success', 'message' => 'Missing metadata — logged.'];
    }

    // ── Card validation flow — save card + create subscription ────────────
    if (($metadata['type'] ?? '') === 'card_validation') {
        return process_card_validation($pdo, $resource, $metadata);
    }

    $payment_id     = $resource['id'] ?? '';
    $payment_intent = $resource['attributes']['payment_intent']['id'] ?? '';
    $payment_method = $resource['attributes']['payment_method_used'] ?? 'card';

    // Resolve the actual pay_xxx ID (needed for refunds).
    // Checkout sessions nest it in attributes.payments[]; direct payment events use the resource id.
    $gateway_pay_id = '';

    // Checkout session events nest payment data inside attributes.payments[]
    // Direct payment events have amount at attributes.amount
    $amount_centavos = (int) ($resource['attributes']['amount'] ?? 0);
    if ($amount_centavos === 0 && !empty($resource['attributes']['payments'])) {
        $first_payment = $resource['attributes']['payments'][0] ?? [];
        $amount_centavos = (int) ($first_payment['attributes']['amount'] ?? 0);
        if ($payment_intent === '' && !empty($first_payment['attributes']['payment_intent_id'])) {
            $payment_intent = $first_payment['attributes']['payment_intent_id'];
        }
        // Capture the pay_xxx ID from the first payment object
        if (!empty($first_payment['id']) && str_starts_with($first_payment['id'], 'pay_')) {
            $gateway_pay_id = $first_payment['id'];
        }
    }
    // For direct payment.paid events, the resource itself is the pay_xxx
    if ($gateway_pay_id === '' && str_starts_with($payment_id, 'pay_')) {
        $gateway_pay_id = $payment_id;
    }
    // Fallback to payment_intent ID if we still don't have it
    if ($gateway_pay_id === '') {
        $gateway_pay_id = $payment_intent;
    }
    // Fallback: try payment_intent.attributes.amount
    if ($amount_centavos === 0 && !empty($resource['attributes']['payment_intent']['attributes']['amount'])) {
        $amount_centavos = (int) $resource['attributes']['payment_intent']['attributes']['amount'];
    }
    $amount = bcdiv((string) $amount_centavos, '100', 2);

    // Map PayMongo method types to our enum
    $method_map = [
        'card'     => 'card',
        'gcash'    => 'gcash',
        'grab_pay' => 'grab_pay',
        'paymaya'  => 'maya',
        'qrph'     => 'qrph',
    ];
    $method = $method_map[$payment_method] ?? $payment_method;

    // Verify payment amount matches invoice (financial integrity)
    $inv_stmt = $pdo->prepare('SELECT amount FROM saas_invoices WHERE id = ? AND tenant_id = ?');
    $inv_stmt->execute([$invoice_id, $tenant_id]);
    $expected_amount = $inv_stmt->fetchColumn();

    if ($expected_amount === false) {
        error_log("PayMongo webhook: invoice {$invoice_id} not found for tenant {$tenant_id}");
        return ['status' => 'success', 'message' => 'Invoice not found — logged.'];
    }

    $is_underpayment = bccomp($amount, $expected_amount, 2) < 0;

    try {
        $pdo->beginTransaction();

        // Record payment
        $pdo->prepare(
            'INSERT INTO saas_payments
             (tenant_id, invoice_id, amount, currency, payment_method, status,
              gateway_payment_id, paid_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([
            $tenant_id, $invoice_id, $amount, 'PHP', $method, 'paid', $gateway_pay_id,
        ]);

        if ($is_underpayment) {
            error_log("PayMongo webhook: underpayment for invoice {$invoice_id}. "
                     . "Expected {$expected_amount}, got {$amount}");
            $pdo->commit();
            return ['status' => 'success', 'message' => 'Partial payment recorded.'];
        }

        // Mark invoice as paid (only if full payment received)
        $pdo->prepare(
            'UPDATE saas_invoices SET status = ?, paid_at = NOW(), updated_at = NOW() WHERE id = ? AND tenant_id = ?'
        )->execute(['paid', $invoice_id, $tenant_id]);

        // Activate subscription if trialing or past_due
        $stmt = $pdo->prepare(
            'SELECT id, status, plan, billing_cycle
             FROM saas_subscriptions WHERE tenant_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$tenant_id]);
        $sub = $stmt->fetch();

        if ($sub && in_array($sub['status'], ['trialing', 'past_due'], true)) {
            $now = date('Y-m-d H:i:s');
            $period_end = calculate_period_end($now, $sub['billing_cycle']);
            $pdo->prepare(
                'UPDATE saas_subscriptions
                 SET status = ?, current_period_start = ?, current_period_end = ?,
                     trial_ends_at = NULL, updated_at = NOW()
                 WHERE id = ?'
            )->execute(['active', $now, $period_end, $sub['id']]);
        }

        // ── Save card details from checkout session ──────────────────────
        if ($method === 'card') {
            $payments_arr = $resource['attributes']['payments'] ?? [];
            $first_pay    = $payments_arr[0] ?? [];
            $source       = $first_pay['attributes']['source'] ?? [];

            $card_last4 = $source['last4'] ?? null;
            $card_brand = $source['brand'] ?? null;
            $card_exp_m = isset($source['exp_month']) ? (int) $source['exp_month'] : null;
            $card_exp_y = isset($source['exp_year'])  ? (int) $source['exp_year']  : null;

            // PayMongo may nest card details inside a 'details' key
            if ($card_last4 === null && isset($source['details'])) {
                $details    = $source['details'];
                $card_last4 = $details['last4'] ?? null;
                $card_brand = $details['brand'] ?? $card_brand;
                $card_exp_m = isset($details['exp_month']) ? (int) $details['exp_month'] : $card_exp_m;
                $card_exp_y = isset($details['exp_year'])  ? (int) $details['exp_year']  : $card_exp_y;
            }

            if ($card_last4 !== null) {
                // Check for duplicate card (webhook retries / multiple events for same payment)
                $dup_stmt = $pdo->prepare(
                    'SELECT id FROM saas_payment_methods
                     WHERE tenant_id = ? AND last4 = ? AND brand <=> ? AND type = ?
                     LIMIT 1'
                );
                $dup_stmt->execute([$tenant_id, $card_last4, $card_brand, 'card']);
                $existing = $dup_stmt->fetch();

                if ($existing) {
                    // Card already saved — ensure it's default + locked
                    $pm_id = (int) $existing['id'];
                    $pdo->prepare('UPDATE saas_payment_methods SET is_default = 0 WHERE tenant_id = ?')
                        ->execute([$tenant_id]);
                    $pdo->prepare(
                        'UPDATE saas_payment_methods SET is_default = 1, is_locked = 1, updated_at = NOW() WHERE id = ?'
                    )->execute([$pm_id]);
                } else {
                    // Clear existing default
                    $pdo->prepare('UPDATE saas_payment_methods SET is_default = 0 WHERE tenant_id = ?')
                        ->execute([$tenant_id]);

                    $label = ucfirst($card_brand ?? 'Card') . ' ending ' . $card_last4;
                    $gateway_method_ref = $source['id'] ?? ($first_pay['id'] ?? null);

                    $pdo->prepare(
                        'INSERT INTO saas_payment_methods
                         (tenant_id, type, label, last4, brand, exp_month, exp_year,
                          is_default, is_locked, gateway_method_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1, ?)'
                    )->execute([
                        $tenant_id, 'card', $label, $card_last4, $card_brand,
                        $card_exp_m, $card_exp_y, $gateway_method_ref,
                    ]);

                    $pm_id = (int) $pdo->lastInsertId();
                }

                // Link payment method to subscription
                if ($sub) {
                    $pdo->prepare(
                        'UPDATE saas_subscriptions SET payment_method_id = ?, updated_at = NOW() WHERE id = ?'
                    )->execute([$pm_id, $sub['id']]);
                }
            }
        }

        // Ensure tenant is active
        $pdo->prepare("UPDATE saas_tenants SET status = 'active', updated_at = NOW() WHERE id = ?")
            ->execute([$tenant_id]);

        // Extend trial by +15 days on first payment (subscription was trialing → active)
        if ($sub && $sub['status'] === 'trialing') {
            $pdo->prepare(
                'UPDATE saas_tenants
                 SET trial_ends_at = DATE_ADD(GREATEST(COALESCE(trial_ends_at, NOW()), NOW()), INTERVAL 15 DAY),
                     updated_at = NOW()
                 WHERE id = ?'
            )->execute([$tenant_id]);

            // Clear subscription cache so tenant resolver picks up new state
            $slug_stmt = $pdo->prepare('SELECT slug FROM saas_tenants WHERE id = ? LIMIT 1');
            $slug_stmt->execute([$tenant_id]);
            $slug = $slug_stmt->fetchColumn();
            if ($slug) {
                $db_slug = str_replace('-', '_', $slug);
                @unlink('/tmp/hoaph_sub_' . $db_slug . '.json');
            }
        }

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('PayMongo payment processing failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Payment processing error.'];
    }

    return ['status' => 'success', 'message' => 'Payment recorded.'];
}

/**
 * Process a failed payment from PayMongo webhook.
 *
 * @param PDO   $pdo
 * @param array $resource  The payment resource
 * @return array{status: string}
 */
function process_payment_failed(PDO $pdo, array $resource): array {
    $metadata   = $resource['attributes']['metadata'] ?? [];
    $tenant_id  = (int) ($metadata['tenant_id'] ?? 0);
    $invoice_id = (int) ($metadata['invoice_id'] ?? 0);

    if ($tenant_id <= 0) {
        return ['status' => 'success', 'message' => 'Missing metadata — logged.'];
    }

    $failure_reason = $resource['attributes']['last_payment_error']['message'] ?? 'Payment failed';
    $payment_id     = $resource['id'] ?? '';

    // Record the failed payment
    $pdo->prepare(
        'INSERT INTO saas_payments
         (tenant_id, invoice_id, amount, currency, payment_method, status,
          gateway_payment_id, failure_reason)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $tenant_id,
        $invoice_id ?: null,
        bcdiv((string) ($resource['attributes']['amount'] ?? 0), '100', 2),
        'PHP',
        $resource['attributes']['payment_method_used'] ?? 'card',
        'failed',
        $payment_id,
        substr($failure_reason, 0, 500),
    ]);

    // Mark subscription as past_due if it was active
    $pdo->prepare(
        "UPDATE saas_subscriptions SET status = 'past_due', updated_at = NOW()
         WHERE tenant_id = ? AND status = 'active'"
    )->execute([$tenant_id]);

    return ['status' => 'success', 'message' => 'Failure recorded.'];
}

/**
 * Process a successful card validation payment (₱1 charge).
 * Saves card details, creates a trialing subscription, and locks the card.
 *
 * @param PDO   $pdo
 * @param array $resource  The checkout session resource
 * @param array $metadata  Webhook metadata with plan, billing_cycle, tenant_id, invoice_id
 * @return array{status: string, message: string}
 */
function process_card_validation(PDO $pdo, array $resource, array $metadata): array {
    $tenant_id  = (int) ($metadata['tenant_id'] ?? 0);
    $invoice_id = (int) ($metadata['invoice_id'] ?? 0);
    $plan       = normalize_plan_key($metadata['plan'] ?? 'community');
    $cycle      = $metadata['billing_cycle'] ?? 'monthly';

    // Validate cycle
    $allowed_cycles = ['monthly', 'quarterly', 'annual'];
    if (!in_array($cycle, $allowed_cycles, true)) {
        $cycle = 'monthly';
    }

    // Extract payment details
    $payments_arr = $resource['attributes']['payments'] ?? [];
    $first_pay    = $payments_arr[0] ?? [];
    $gateway_pay_id = '';
    if (!empty($first_pay['id']) && str_starts_with($first_pay['id'], 'pay_')) {
        $gateway_pay_id = $first_pay['id'];
    }
    if ($gateway_pay_id === '') {
        $gateway_pay_id = $resource['id'] ?? '';
    }

    try {
        $pdo->beginTransaction();

        // Race condition guard: check if subscription already exists (concurrent webhook retries)
        $existing_sub = $pdo->prepare(
            "SELECT id FROM saas_subscriptions WHERE tenant_id = ? AND status NOT IN ('cancelled','expired') LIMIT 1 FOR UPDATE"
        );
        $existing_sub->execute([$tenant_id]);
        if ($existing_sub->fetch()) {
            $pdo->commit();
            return ['status' => 'success', 'message' => 'Subscription already exists.'];
        }

        // Record the ₱1 payment
        $pdo->prepare(
            'INSERT INTO saas_payments
             (tenant_id, invoice_id, amount, currency, payment_method, status,
              gateway_payment_id, paid_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([$tenant_id, $invoice_id, '1.00', 'PHP', 'card', 'paid', $gateway_pay_id]);

        // Mark validation invoice as paid
        $pdo->prepare(
            "UPDATE saas_invoices SET status = 'paid', paid_at = NOW(), updated_at = NOW() WHERE id = ? AND tenant_id = ?"
        )->execute([$invoice_id, $tenant_id]);

        // ── Save card details ────────────────────────────────────────────
        $source     = $first_pay['attributes']['source'] ?? [];
        $card_last4 = $source['last4'] ?? null;
        $card_brand = $source['brand'] ?? null;
        $card_exp_m = isset($source['exp_month']) ? (int) $source['exp_month'] : null;
        $card_exp_y = isset($source['exp_year'])  ? (int) $source['exp_year']  : null;

        // PayMongo may nest card details inside a 'details' key
        if ($card_last4 === null && isset($source['details'])) {
            $details    = $source['details'];
            $card_last4 = $details['last4'] ?? null;
            $card_brand = $details['brand'] ?? $card_brand;
            $card_exp_m = isset($details['exp_month']) ? (int) $details['exp_month'] : $card_exp_m;
            $card_exp_y = isset($details['exp_year'])  ? (int) $details['exp_year']  : $card_exp_y;
        }

        $pm_id = null;
        if ($card_last4 !== null) {
            // Check for duplicate card
            $dup_stmt = $pdo->prepare(
                'SELECT id FROM saas_payment_methods
                 WHERE tenant_id = ? AND last4 = ? AND brand <=> ? AND type = ?
                 LIMIT 1'
            );
            $dup_stmt->execute([$tenant_id, $card_last4, $card_brand, 'card']);
            $existing = $dup_stmt->fetch();

            if ($existing) {
                $pm_id = (int) $existing['id'];
                $pdo->prepare('UPDATE saas_payment_methods SET is_default = 0 WHERE tenant_id = ?')
                    ->execute([$tenant_id]);
                $pdo->prepare(
                    'UPDATE saas_payment_methods SET is_default = 1, is_locked = 1, updated_at = NOW() WHERE id = ?'
                )->execute([$pm_id]);
            } else {
                $pdo->prepare('UPDATE saas_payment_methods SET is_default = 0 WHERE tenant_id = ?')
                    ->execute([$tenant_id]);

                $label = ucfirst($card_brand ?? 'Card') . ' ending ' . $card_last4;
                $gateway_method_ref = $source['id'] ?? ($first_pay['id'] ?? null);

                $pdo->prepare(
                    'INSERT INTO saas_payment_methods
                     (tenant_id, type, label, last4, brand, exp_month, exp_year,
                      is_default, is_locked, gateway_method_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1, ?)'
                )->execute([
                    $tenant_id, 'card', $label, $card_last4, $card_brand,
                    $card_exp_m, $card_exp_y, $gateway_method_ref,
                ]);
                $pm_id = (int) $pdo->lastInsertId();
            }
        }

        // ── Create trialing subscription with the selected plan ──────────
        $tenant_stmt = $pdo->prepare('SELECT trial_ends_at FROM saas_tenants WHERE id = ? LIMIT 1');
        $tenant_stmt->execute([$tenant_id]);
        $tenant_row = $tenant_stmt->fetch();

        $trial_end = $tenant_row['trial_ends_at'] ?? date('Y-m-d H:i:s', strtotime('+14 days'));
        $setup_end = date('Y-m-d H:i:s', strtotime($trial_end . ' +' . SAAS_SETUP_GRACE_DAYS . ' days'));

        $sub_stmt = $pdo->prepare(
            'INSERT INTO saas_subscriptions
             (tenant_id, plan, billing_cycle, status, amount, currency, trial_ends_at,
              current_period_start, current_period_end, property_count, payment_method_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $sub_stmt->execute([
            $tenant_id, $plan, $cycle, 'trialing', $billing_amount, 'PHP',
            $trial_end, $trial_end, $setup_end, $property_count, $pm_id,
        ]);

        // Update tenant plan
        $pdo->prepare('UPDATE saas_tenants SET plan = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$plan, $tenant_id]);

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('Card validation processing failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Card validation processing error.'];
    }

    return ['status' => 'success', 'message' => 'Card validated and subscription created.'];
}

// ─────────────────────────────────────────────────────────────────────────────
// Refund handlers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Money-back guarantee window in days after payment.
 * Payments within this window get a 100% refund (our advertised 30-day
 * money-back guarantee); after it, refunds are prorated for the unused
 * portion of the billing period.
 */
define('SAAS_MONEY_BACK_GUARANTEE_DAYS', 30);

/**
 * Calculate the prorated refund amount for a paid invoice.
 *
 * Rules:
 *   - <= 30 days since payment → full refund (100%, money-back guarantee)
 *   - > 30 days → prorated: original - (daily_rate * days_used)
 *   - Minimum refund ₱1.00 (PayMongo minimum is 100 centavos)
 *   - Cannot refund already-refunded or non-paid invoices
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {invoice_id: int}
 * @return array{status: string, data?: array, message?: string}
 */
function handle_saas_get_refund_estimate(PDO $pdo, int $tenant_id, array $data): array {
    $invoice_id = (int) ($data['invoice_id'] ?? 0);
    if ($invoice_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invoice ID is required.'];
    }

    // Fetch invoice
    $stmt = $pdo->prepare(
        'SELECT id, amount, status, billing_period_start, billing_period_end, paid_at
         FROM saas_invoices WHERE id = ? AND tenant_id = ? LIMIT 1'
    );
    $stmt->execute([$invoice_id, $tenant_id]);
    $invoice = $stmt->fetch();

    if (!$invoice) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invoice not found.'];
    }
    if ($invoice['status'] !== 'paid') {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'Only paid invoices can be refunded.'];
    }

    // Check for existing refund (pending/processing/succeeded)
    $ref_stmt = $pdo->prepare(
        "SELECT id, status FROM saas_refunds
         WHERE invoice_id = ? AND tenant_id = ? AND status IN ('pending','processing','succeeded')
         LIMIT 1"
    );
    $ref_stmt->execute([$invoice_id, $tenant_id]);
    $existing = $ref_stmt->fetch();
    if ($existing) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'A refund has already been requested for this invoice.'];
    }

    // Find the successful payment for this invoice
    $pay_stmt = $pdo->prepare(
        "SELECT id, amount, gateway_payment_id, paid_at
         FROM saas_payments
         WHERE invoice_id = ? AND tenant_id = ? AND status = 'paid'
         ORDER BY id DESC LIMIT 1"
    );
    $pay_stmt->execute([$invoice_id, $tenant_id]);
    $payment = $pay_stmt->fetch();

    if (!$payment) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'No successful payment found for this invoice.'];
    }
    if (empty($payment['gateway_payment_id'])) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This payment cannot be refunded (no gateway reference).'];
    }

    $original_amount = $payment['amount'];
    $paid_at = new \DateTime($payment['paid_at']);
    $now = new \DateTime();
    $hours_since = max(0, (int) (($now->getTimestamp() - $paid_at->getTimestamp()) / 3600));

    $period_start = new \DateTime($invoice['billing_period_start']);
    $period_end   = new \DateTime($invoice['billing_period_end']);
    $total_days   = max(1, (int) $period_start->diff($period_end)->days);
    $days_used    = max(0, min($total_days, (int) $period_start->diff($now)->days));

    $guarantee_hours = SAAS_MONEY_BACK_GUARANTEE_DAYS * 24;
    if ($hours_since < $guarantee_hours) {
        // Full refund within the 30-day money-back guarantee window
        $refund_amount = $original_amount;
        $days_used     = 0;
        $refund_type   = 'full';
    } else {
        // Prorated refund: deduct daily rate * days used
        $daily_rate    = bcdiv($original_amount, (string) $total_days, 4);
        $used_cost     = bcmul($daily_rate, (string) $days_used, 2);
        $refund_amount = bcsub($original_amount, $used_cost, 2);
        $refund_type   = 'prorated';

        // Floor at minimum ₱1.00 (PayMongo minimum)
        if (bccomp($refund_amount, '1.00', 2) < 0) {
            http_response_code(409);
            return [
                'status'  => 'error',
                'message' => 'The remaining refundable amount is less than ₱1.00. No refund can be processed.',
            ];
        }
    }

    return [
        'status' => 'success',
        'data'   => [
            'invoice_id'      => (int) $invoice['id'],
            'payment_id'      => (int) $payment['id'],
            'original_amount' => $original_amount,
            'refund_amount'   => $refund_amount,
            'refund_type'     => $refund_type,
            'days_used'       => $days_used,
            'total_days'      => $total_days,
            'hours_since_payment' => $hours_since,
            'billing_period'  => [
                'start' => $invoice['billing_period_start'],
                'end'   => $invoice['billing_period_end'],
            ],
        ],
    ];
}

/**
 * Process a refund request from the tenant.
 *
 * 1. Re-validates the estimate (amount is server-controlled, not editable)
 * 2. Calls PayMongo Refund API
 * 3. Records refund in saas_refunds
 * 4. Marks payment + invoice as refunded
 * 5. Cancels subscription
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {invoice_id: int, reason?: string, notes?: string}
 * @return array{status: string, message?: string, data?: array}
 */
function handle_saas_request_refund(PDO $pdo, int $tenant_id, array $data): array {
    $invoice_id = (int) ($data['invoice_id'] ?? 0);
    if ($invoice_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invoice ID is required.'];
    }

    $reason = trim($data['reason'] ?? 'requested_by_customer');
    $allowed_reasons = ['requested_by_customer', 'duplicate', 'others'];
    if (!in_array($reason, $allowed_reasons, true)) {
        $reason = 'requested_by_customer';
    }

    $notes = trim($data['notes'] ?? '');
    if (strlen($notes) > 255) {
        $notes = substr($notes, 0, 255);
    }

    // Lock to prevent double-refund race condition (TOCTOU)
    $pdo->beginTransaction();
    $lock_stmt = $pdo->prepare(
        "SELECT id FROM saas_refunds
         WHERE invoice_id = ? AND tenant_id = ? AND status IN ('pending','processing','succeeded')
         LIMIT 1 FOR UPDATE"
    );
    $lock_stmt->execute([$invoice_id, $tenant_id]);
    if ($lock_stmt->fetch()) {
        $pdo->rollBack();
        http_response_code(409);
        return ['status' => 'error', 'message' => 'A refund has already been requested for this invoice.'];
    }

    // Re-compute the refund estimate (server-authoritative)
    $estimate = handle_saas_get_refund_estimate($pdo, $tenant_id, ['invoice_id' => $invoice_id]);
    if ($estimate['status'] !== 'success') {
        $pdo->rollBack();
        return $estimate; // Forward the error
    }

    $est            = $estimate['data'];
    $refund_amount  = $est['refund_amount'];
    $payment_id     = $est['payment_id'];
    $original_amount = $est['original_amount'];
    $days_used      = $est['days_used'];
    $total_days     = $est['total_days'];

    // Fetch the gateway payment ID for PayMongo refund API
    $pay_stmt = $pdo->prepare(
        'SELECT gateway_payment_id FROM saas_payments WHERE id = ? AND tenant_id = ? LIMIT 1'
    );
    $pay_stmt->execute([$payment_id, $tenant_id]);
    $gateway_payment_id = $pay_stmt->fetchColumn();

    if (!$gateway_payment_id) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Cannot process refund: missing gateway reference.'];
    }

    // Call PayMongo Refund API
    $pm = get_paymongo_keys();
    $secret_key = $pm['secret_key'];

    // PayMongo refund API requires the pay_xxx ID, not pi_xxx.
    // Legacy records may have stored the payment_intent ID — resolve it.
    if (str_starts_with($gateway_payment_id, 'pi_')) {
        $resolve_ch = curl_init("https://api.paymongo.com/v1/payment_intents/{$gateway_payment_id}");
        curl_setopt_array($resolve_ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Basic ' . base64_encode($secret_key . ':'),
            ],
        ]);
        $resolve_resp = curl_exec($resolve_ch);
        $resolve_code = curl_getinfo($resolve_ch, CURLINFO_HTTP_CODE);
        curl_close($resolve_ch);
        if ($resolve_code === 200) {
            $pi_data = json_decode($resolve_resp, true);
            $payments_list = $pi_data['data']['attributes']['payments'] ?? [];
            if (!empty($payments_list[0]['id']) && str_starts_with($payments_list[0]['id'], 'pay_')) {
                $gateway_payment_id = $payments_list[0]['id'];
            }
        }
    }
    if ($secret_key === '') {
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Payment processing is not configured.'];
    }

    $amount_centavos = (int) bcmul($refund_amount, '100', 0);

    $refund_payload = [
        'data' => [
            'attributes' => [
                'amount'     => $amount_centavos,
                'payment_id' => $gateway_payment_id,
                'reason'     => $reason,
                'notes'      => $notes ?: ('Refund for tenant #' . $tenant_id),
                'metadata'   => [
                    'tenant_id'  => $tenant_id,
                    'invoice_id' => $invoice_id,
                    'payment_id' => $payment_id,
                ],
            ],
        ],
    ];

    $ch = curl_init('https://api.paymongo.com/refunds');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($secret_key . ':'),
        ],
        CURLOPT_POSTFIELDS => json_encode($refund_payload),
        CURLOPT_TIMEOUT    => 30,
    ]);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error !== '') {
        error_log('PayMongo refund curl error: ' . $curl_error);
        $pdo->rollBack();
        http_response_code(502);
        return ['status' => 'error', 'message' => 'Payment gateway unavailable. Try again later.'];
    }

    $result = json_decode($response, true);
    if ($http_code < 200 || $http_code >= 300) {
        $error_msg = $result['errors'][0]['detail'] ?? ('HTTP ' . $http_code);
        error_log('PayMongo refund error: ' . $error_msg . ' — ' . $response);
        $pdo->rollBack();
        http_response_code(502);
        return ['status' => 'error', 'message' => 'Refund could not be processed. Please try again or contact support.'];
    }

    $gateway_refund_id = $result['data']['id'] ?? '';
    $gateway_status    = $result['data']['attributes']['status'] ?? 'pending';

    // Map PayMongo status to our enum
    $local_status = match ($gateway_status) {
        'succeeded'  => 'succeeded',
        'failed'     => 'failed',
        'processing' => 'processing',
        default      => 'pending',
    };

    try {
        // Insert refund record (already in transaction from lock above)
        $pdo->prepare(
            'INSERT INTO saas_refunds
             (tenant_id, payment_id, invoice_id, amount, original_amount, days_used,
              total_days, currency, reason, notes, status, gateway_refund_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenant_id, $payment_id, $invoice_id, $refund_amount, $original_amount,
            $days_used, $total_days, 'PHP', $reason, $notes ?: null,
            $local_status, $gateway_refund_id,
        ]);
        $refund_id = (int) $pdo->lastInsertId();

        // Mark payment + invoice as refunded
        if (in_array($local_status, ['succeeded', 'pending', 'processing'], true)) {
            $pdo->prepare("UPDATE saas_payments SET status = 'refunded', updated_at = NOW() WHERE id = ? AND tenant_id = ?")
                ->execute([$payment_id, $tenant_id]);
            $pdo->prepare("UPDATE saas_invoices SET status = 'refunded', updated_at = NOW() WHERE id = ? AND tenant_id = ?")
                ->execute([$invoice_id, $tenant_id]);

            // Cancel the subscription
            $pdo->prepare(
                "UPDATE saas_subscriptions
                 SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = ?, updated_at = NOW()
                 WHERE tenant_id = ? AND status IN ('active', 'trialing')"
            )->execute(['Refund processed — ' . $reason, $tenant_id]);
        }

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('SaaS refund DB error: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'An error occurred processing your refund. Please contact support.'];
    }

    return [
        'status'  => 'success',
        'message' => 'Refund of ₱' . number_format((float) $refund_amount, 2)
                     . ' has been processed. Your subscription has been cancelled.',
        'data'    => [
            'refund_id'         => $refund_id,
            'amount'            => $refund_amount,
            'status'            => $local_status,
            'gateway_refund_id' => $gateway_refund_id,
        ],
    ];
}
