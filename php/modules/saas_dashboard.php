<?php
declare(strict_types=1);

require_once __DIR__ . '/saas_provision_queue.php';
/**
 * saas_dashboard.php — Returns current user and tenant info for the SaaS dashboard.
 */

/**
 * Fetch the authenticated user's profile, tenant details, subscription summary,
 * recent invoices, and property count for the SaaS dashboard.
 *
 * @param PDO $pdo
 * @param int $user_id   From $_SESSION['saas_user_id']
 * @param int $tenant_id From $_SESSION['saas_tenant_id']
 * @return array{ status: string, data?: array, message?: string }
 */
function handle_saas_get_dashboard(PDO $pdo, int $user_id, int $tenant_id): array
{
    $stmt = $pdo->prepare(
        'SELECT u.id, u.full_name, u.email, u.role, u.last_login_at,
                t.id           AS tenant_id,
                t.hoa_name,
                t.slug,
                t.plan,
                t.status       AS tenant_status,
                t.instance_url,
                t.created_at   AS tenant_created_at,
                t.wizard_completed,
                t.trial_ends_at,
                t.provision_attempts,
                t.provision_stage,
                (COALESCE(LENGTH(t.provision_last_error), 0) > 0) AS provision_has_error
         FROM saas_users u
         JOIN saas_tenants t ON t.id = u.tenant_id
         WHERE u.id = ? AND u.tenant_id = ?
         LIMIT 1'
    );
    $stmt->execute([$user_id, $tenant_id]);
    $row = $stmt->fetch();

    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'User not found.'];
    }

    // Provisioning of a new HOA runs in the background worker (cron_provision.php);
    // the dashboard never provisions inline. A pending tenant just reports progress.

    // CSRF is refreshed at the end of this function. api.php closes the
    // session before GET handlers, so a write here would stay in memory
    // and never reach the session file. The browser would then send a
    // token save_wizard and launch_hoa reject.

    // ── Subscription summary ───────────────────────────────────────
    $sub_summary = null;
    $sub_stmt = $pdo->prepare(
        'SELECT plan, billing_cycle, status, amount, currency,
                trial_ends_at, current_period_start, current_period_end, cancelled_at
         FROM saas_subscriptions
         WHERE tenant_id = ?
         ORDER BY id DESC LIMIT 1'
    );
    $sub_stmt->execute([$tenant_id]);
    $sub_row = $sub_stmt->fetch();

    if ($sub_row) {
        $now = new \DateTime();
        $period_end = new \DateTime($sub_row['current_period_end']);
        $days_remaining = max(0, (int) $now->diff($period_end)->days);

        $is_trial = $sub_row['status'] === 'trialing';
        $trial_days_left = 0;
        if ($is_trial && $sub_row['trial_ends_at']) {
            $trial_end = new \DateTime($sub_row['trial_ends_at']);
            $trial_days_left = max(0, (int) $now->diff($trial_end)->days);
        }

        $sub_summary = [
            'plan'                 => $sub_row['plan'],
            'billing_cycle'        => $sub_row['billing_cycle'],
            'status'               => $sub_row['status'],
            'amount'               => $sub_row['amount'],
            'currency'             => $sub_row['currency'],
            'current_period_end'   => $sub_row['current_period_end'],
            'days_remaining'       => $days_remaining,
            'is_trial'             => $is_trial,
            'trial_days_left'      => $trial_days_left,
        ];
    }

    // ── Recent invoices (last 3) ───────────────────────────────────
    $inv_stmt = $pdo->prepare(
        'SELECT invoice_number, amount, status, due_date, paid_at
         FROM saas_invoices
         WHERE tenant_id = ?
         ORDER BY created_at DESC
         LIMIT 3'
    );
    $inv_stmt->execute([$tenant_id]);
    $recent_invoices = $inv_stmt->fetchAll();

    // ── Recent payments (last 5) — primary billing record for the tenant ──
    $rp_stmt = $pdo->prepare(
        'SELECT p.id, p.amount, p.currency, p.payment_method, p.status,
                p.gateway_payment_id, p.paid_at, p.created_at,
                i.invoice_number, i.property_count
         FROM saas_payments p
         LEFT JOIN saas_invoices i ON i.id = p.invoice_id
         WHERE p.tenant_id = ?
         ORDER BY p.created_at DESC
         LIMIT 5'
    );
    $rp_stmt->execute([$tenant_id]);
    $recent_payments = $rp_stmt->fetchAll();
    foreach ($recent_payments as &$rp) {
        $ref = $rp['gateway_payment_id'] ?? '';
        $rp['reference_no'] = $ref !== '' ? $ref : ('PAY-' . str_pad((string) $rp['id'], 6, '0', STR_PAD_LEFT));
    }
    unset($rp);

    // ── Payment totals ─────────────────────────────────────────────
    $pay_stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(amount), 0) AS total_paid,
                COUNT(*) AS payment_count
         FROM saas_payments
         WHERE tenant_id = ? AND status = ?'
    );
    $pay_stmt->execute([$tenant_id, 'paid']);
    $pay_row = $pay_stmt->fetch();

    // ── Property count from tenant DB ──────────────────────────────
    // The same live counter the bill uses (own registry plus linked HOAs); null if it cannot be read.
    // There is no property cap, so no limit is reported.
    $property_count = function_exists('get_actual_property_count') ? get_actual_property_count($pdo, $tenant_id) : null;

    $slug = $row['slug'];
    $safe_slug = preg_replace('/[^a-z0-9_-]/', '', $slug);
    $tenant_db = 'hoaph_' . preg_replace('/[^a-z0-9]/', '_', $safe_slug);
    $tenant_config_path = '/etc/hoaph-saas/tenants/' . $tenant_db . '.php';
    $real_config = realpath($tenant_config_path);
    if ($real_config !== false && str_starts_with($real_config, '/etc/hoaph-saas/tenants/')) {
        try {
            $t_cfg = require $real_config;
            $t_pdo = new \PDO(
                "mysql:host={$t_cfg['db_host']};dbname={$t_cfg['db_name']};charset=utf8mb4",
                $t_cfg['db_user'],
                $t_cfg['db_pass'],
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Exception $e) {
            // Silently fail — property count stays 0
        }
    }

    // ── Portal enabled status from tenant DB ───────────────────────
    $portal_enabled = true; // default on
    if (isset($t_pdo)) {
        try {
            $pe_stmt = $t_pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'portal_enabled' LIMIT 1");
            $pe_stmt->execute();
            $pe_row = $pe_stmt->fetch();
            if ($pe_row) {
                $portal_enabled = ($pe_row['setting_value'] === '1');
            }
        } catch (\Exception $e) {
            // Silently fail — portal_enabled stays true
        }
    }

    // Wizard completed flag — read from saas_tenants (authoritative)
    $wizard_completed = (int) ($row['wizard_completed'] ?? 0) === 1;

    // Trial end date
    $trial_ends_at = $row['trial_ends_at'] ?? null;
    $trial_days_left = 0;
    if ($trial_ends_at) {
        $now_dt = new \DateTime();
        $trial_dt = new \DateTime($trial_ends_at);
        $trial_days_left = max(0, (int) $now_dt->diff($trial_dt)->format('%r%a'));
    }

    // The 15-day grace after the trial: the HOA system stays open while the HOA subscribes.
    $setup_grace_days_left = 0;
    if ($trial_ends_at) {
        $grace_dt = (clone $trial_dt)->modify('+' . (defined('SAAS_SETUP_GRACE_DAYS') ? SAAS_SETUP_GRACE_DAYS : 15) . ' days');
        if ($now_dt >= $trial_dt && $now_dt < $grace_dt) {
            $setup_grace_days_left = max(0, (int) $now_dt->diff($grace_dt)->days);
        }
    }

    return [
        'status' => 'success',
        'data'   => [
            'user'       => [
                'id'            => (int) $row['id'],
                'full_name'     => $row['full_name'],
                'email'         => $row['email'],
                'role'          => $row['role'],
                'last_login_at' => $row['last_login_at'],
            ],
            'tenant'     => [
                'id'           => (int) $row['tenant_id'],
                'hoa_name'     => $row['hoa_name'],
                'slug'         => $row['slug'],
                'plan'         => $row['plan'],
                'status'       => $row['tenant_status'],
                'instance_url' => $row['instance_url'],
                'created_at'   => $row['tenant_created_at'],
                'admin_login'  => $row['email'],
            ],
            'subscription_summary' => $sub_summary,
            'recent_invoices'      => $recent_invoices ?: [],
            'recent_payments'      => $recent_payments ?: [],
            'stats'                => [
                'property_count'  => $property_count,
                'total_paid'      => $pay_row['total_paid'] ?? '0.00',
                'payment_count'   => (int) ($pay_row['payment_count'] ?? 0),
            ],
            'portal_enabled' => $portal_enabled,
            'wizard_completed' => $wizard_completed,
            'trial_ends_at' => $trial_ends_at,
            'trial_days_left' => $trial_days_left,
            'setup_grace_days_left' => $setup_grace_days_left,
            'provisioning' => saas_provision_status_payload($row),
            // The very first sign-in says "Welcome", later ones "Welcome back".
            'first_visit' => !empty($_SESSION['saas_first_visit']),
            'billing' => function_exists('saas_billing_summary') ? saas_billing_summary($property_count) : null,
            'csrf_token' => saas_dashboard_refresh_csrf_token(),
        ],
    ];
}

/**
 * Return the session's CSRF token, creating and persisting one only if it has none.
 *
 * GET requests close the session before the handler runs, so assigning
 * $_SESSION['csrf_token'] earlier in this function never hits disk. Reopen
 * the session, store the token, and close it again before returning so the
 * next POST (wizard save, launch, logout) sees the same value the client got.
 */
function saas_dashboard_refresh_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    // Keep the token the session already has. Minting a new one on every dashboard
    // load made any other open tab (Log out, wizard save) fail with a 403 as soon as
    // one tab refreshed. A token is only minted when the session has none.
    if (!empty($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])) {
        $existing = $_SESSION['csrf_token'];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        return $existing;
    }
    $token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $token;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    return $token;
}

/**
 * Provisioning progress for the signed-in owner's HOA.
 *
 * Polled by the dashboard while a new HOA is being set up. One indexed SELECT: it
 * opens no tenant database and does not touch the CSRF token, so polling every few
 * seconds cannot race a logout or a wizard save in another tab.
 *
 * @return array{status:string,data?:array<string,mixed>,message?:string}
 */
function handle_saas_get_provision_status(PDO $pdo, int $user_id, int $tenant_id): array
{
    $stmt = $pdo->prepare(
        'SELECT t.status AS tenant_status, t.instance_url, t.provision_attempts, t.provision_stage,
                (COALESCE(LENGTH(t.provision_last_error), 0) > 0) AS provision_has_error
           FROM saas_users u
           JOIN saas_tenants t ON t.id = u.tenant_id
          WHERE u.id = ? AND u.tenant_id = ?
          LIMIT 1'
    );
    $stmt->execute([$user_id, $tenant_id]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'User not found.'];
    }

    return [
        'status' => 'success',
        'data'   => [
            'tenant_status' => $row['tenant_status'],
            'instance_url'  => $row['tenant_status'] === 'active' ? $row['instance_url'] : null,
            'provisioning'  => saas_provision_status_payload($row),
        ],
    ];
}
