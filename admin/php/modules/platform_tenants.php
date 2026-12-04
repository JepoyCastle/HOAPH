<?php
declare(strict_types=1);
/**
 * Platform Admin — Tenant Management
 *
 * List, detail, update tenants. Cross-DB property counts.
 */

/**
 * Get all tenants with subscription info and property counts.
 *
 * @param PDO   $pdo  SaaS DB connection
 * @param array $data {search?: string, status?: string, plan?: string, tag?: string}
 * @return array{status: string, data: array}
 */
function handle_get_tenants(PDO $pdo, array $data): array
{
    $search = trim($data['search'] ?? '');
    $status = trim($data['status'] ?? '');
    $plan   = trim($data['plan'] ?? '');
    $tag    = trim($data['tag'] ?? '');

    $where  = [];
    $params = [];

    if ($search !== '') {
        $where[]  = '(t.hoa_name LIKE ? OR t.slug LIKE ? OR t.db_name LIKE ? OR u.email LIKE ? OR u.full_name LIKE ?)';
        $escaped  = str_replace(['%', '_'], ['\\%', '\\_'], $search);
        $like     = '%' . $escaped . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    if ($status !== '') {
        $allowed_statuses = ['pending_verification', 'pending_provisioning', 'active', 'suspended', 'cancelled'];
        if (!in_array($status, $allowed_statuses, true)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid status filter.'];
        }
        $where[]  = 't.status = ?';
        $params[] = $status;
    }
    if ($plan !== '') {
        // Community is the only active plan; legacy values still accepted as filters
        // so historical rows remain queryable from the platform admin UI.
        $allowed_plans = ['community', 'trial', 'standard', 'professional', 'enterprise'];
        if (!in_array($plan, $allowed_plans, true)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid plan filter.'];
        }
        $where[]  = 't.plan = ?';
        $params[] = $plan;
    }
    if ($tag !== '') {
        $escaped  = str_replace(['%', '_'], ['\\%', '\\_'], $tag);
        $where[]  = 't.admin_tags LIKE ?';
        $params[] = '%' . $escaped . '%';
    }

    $where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $sql = "SELECT t.id, t.hoa_name, t.slug, t.plan, t.status, t.admin_tags,
                   t.instance_url, t.created_at, t.updated_at, t.wizard_completed,
                   t.trial_ends_at AS tenant_trial_ends_at,
                   s.billing_cycle, s.status AS sub_status, s.trial_ends_at AS sub_trial_ends_at,
                   s.current_period_end, s.amount AS sub_amount,
                   u.full_name AS owner_name, u.email AS owner_email,
                   u.last_login_at AS owner_last_login,
                   u.is_email_verified AS owner_email_verified,
                   (SELECT COALESCE(SUM(p.amount), 0)
                      FROM saas_payments p
                     WHERE p.tenant_id = t.id AND p.status = 'paid'
                       AND p.paid_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                   ) AS paid_30d
            FROM saas_tenants t
            LEFT JOIN saas_subscriptions s ON s.tenant_id = t.id
                AND s.id = (SELECT MAX(s2.id) FROM saas_subscriptions s2 WHERE s2.tenant_id = t.id)
            LEFT JOIN saas_users u ON u.tenant_id = t.id AND u.role = 'owner'
            {$where_sql}
            ORDER BY t.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $tenants = $stmt->fetchAll();

    foreach ($tenants as &$tenant) {
        $tenant['owner_email_verified'] = (bool) ($tenant['owner_email_verified'] ?? false);
        $tenant['paid_30d'] = (float) ($tenant['paid_30d'] ?? 0);
        $ends = $tenant['sub_trial_ends_at'] ?: ($tenant['tenant_trial_ends_at'] ?? null);
        $tenant['trial_ends_at'] = $ends;
        $tenant['trial_days_remaining'] = platform_trial_days_remaining(
            $ends,
            $tenant['sub_status'] ?? null,
            $tenant['plan'] ?? null
        );
        if (empty($tenant['instance_url']) && !empty($tenant['slug'])) {
            $tenant['instance_url'] = 'https://' . $tenant['slug'] . '.hoaph.site';
        }
    }
    unset($tenant);

    return ['status' => 'success', 'data' => $tenants];
}

/**
 * Days left on a trial (negative = expired). Null when the tenant is not on a trial.
 */
function platform_trial_days_remaining(mixed $trial_ends_at, mixed $sub_status, mixed $plan = null): ?int
{
    $status = (string) ($sub_status ?? '');
    $on_trial = $status === 'trialing'
        || ((string) ($plan ?? '') === 'trial' && !in_array($status, ['active', 'past_due'], true));
    if (!$on_trial || $trial_ends_at === null || $trial_ends_at === '') {
        return null;
    }
    $ts = strtotime((string) $trial_ends_at);
    if ($ts === false) {
        return null;
    }
    return (int) ceil(($ts - time()) / 86400);
}

/**
 * Get detailed info for a single tenant, including DB credentials from config file.
 *
 * @param PDO   $pdo  SaaS DB connection
 * @param array $data {tenant_id: int}
 * @return array{status: string, data?: array, message?: string}
 */
function handle_get_tenant_detail(PDO $pdo, array $data): array
{
    $tenant_id = (int) ($data['tenant_id'] ?? 0);
    if ($tenant_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid tenant ID.'];
    }

    // Tenant info (explicit columns — never SELECT *)
    $stmt = $pdo->prepare(
        'SELECT t.id, t.hoa_name, t.slug, t.plan, t.status, t.db_name,
                t.instance_url, t.created_at, t.updated_at, t.wizard_completed,
                t.admin_notes, t.admin_tags, t.trial_ends_at AS tenant_trial_ends_at,
                u.id AS owner_id, u.full_name AS owner_name, u.email AS owner_email,
                u.last_login_at AS owner_last_login, u.is_email_verified AS owner_email_verified
         FROM saas_tenants t
         LEFT JOIN saas_users u ON u.tenant_id = t.id AND u.role = \'owner\'
         WHERE t.id = ?'
    );
    $stmt->execute([$tenant_id]);
    $tenant = $stmt->fetch();

    if (!$tenant) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Tenant not found.'];
    }
    $tenant['owner_email_verified'] = (bool) $tenant['owner_email_verified'];

    // Subscription history
    $stmt = $pdo->prepare(
        'SELECT id, plan, billing_cycle, status, amount, trial_ends_at,
                current_period_start, current_period_end, cancelled_at, cancel_reason, created_at
         FROM saas_subscriptions WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 10'
    );
    $stmt->execute([$tenant_id]);
    $tenant['subscriptions'] = $stmt->fetchAll();

    // Trial countdown, surfaced from the latest subscription so Extend Trial's
    // effect is actually visible on the page (not just in the toast/audit log).
    // Only while still trialing — trial_ends_at stays set on the row after a
    // tenant converts to paid, and would otherwise show a stale/negative countdown.
    $latest_sub    = $tenant['subscriptions'][0] ?? null;
    $trial_ends_at = null;
    if ($latest_sub && in_array((string) ($latest_sub['status'] ?? ''), ['trialing', 'expired'], true)) {
        $trial_ends_at = $latest_sub['trial_ends_at'] ?? null;
    }
    if ($trial_ends_at === null || $trial_ends_at === '') {
        $trial_ends_at = $tenant['tenant_trial_ends_at'] ?? null;
    }
    $tenant['trial_ends_at']        = $trial_ends_at;
    $tenant['trial_days_remaining'] = platform_trial_days_remaining(
        $trial_ends_at,
        $latest_sub['status'] ?? null,
        $tenant['plan'] ?? null
    );
    if (empty($tenant['instance_url']) && !empty($tenant['slug'])) {
        $tenant['instance_url'] = 'https://' . $tenant['slug'] . '.hoaph.site';
    }

    // Recent invoices
    $stmt = $pdo->prepare(
        'SELECT id, invoice_number, amount, status, due_date, paid_at, created_at
         FROM saas_invoices WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 10'
    );
    $stmt->execute([$tenant_id]);
    $tenant['invoices'] = $stmt->fetchAll();

    // Payments + lifetime paid total
    $stmt = $pdo->prepare(
        'SELECT id, amount, payment_method, status, gateway_payment_id, paid_at, created_at
         FROM saas_payments WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 20'
    );
    $stmt->execute([$tenant_id]);
    $tenant['payments'] = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM saas_payments WHERE tenant_id = ? AND status = 'paid'");
    $stmt->execute([$tenant_id]);
    $tenant['paid_total'] = (float) $stmt->fetchColumn();

    // All saas_users for this tenant
    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, role, is_email_verified, last_login_at, created_at
         FROM saas_users WHERE tenant_id = ? ORDER BY role, full_name'
    );
    $stmt->execute([$tenant_id]);
    $tenant['users'] = $stmt->fetchAll();

    // Owner login attempts (last 30 days)
    $tenant['login_attempts'] = [];
    if (!empty($tenant['owner_email'])) {
        $stmt = $pdo->prepare(
            'SELECT attempted_at, email, ip_address FROM saas_login_attempts
             WHERE email = ? AND attempted_at > (NOW() - INTERVAL 30 DAY)
             ORDER BY attempted_at DESC LIMIT 50'
        );
        $stmt->execute([$tenant['owner_email']]);
        $tenant['login_attempts'] = $stmt->fetchAll();
    }

    // Platform-admin action history for this tenant
    $stmt = $pdo->prepare(
        'SELECT admin_name, action, summary, created_at FROM saas_platform_admin_actions
         WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 50'
    );
    $stmt->execute([$tenant_id]);
    $tenant['audit'] = $stmt->fetchAll();

    // DB credentials from config file (password masked for display)
    $tenant['db_credentials'] = null;
    $internal_creds = null;
    if (!empty($tenant['db_name']) && preg_match('/^[a-zA-Z0-9_-]+$/', $tenant['db_name'])) {
        $cfg_path = '/etc/hoaph-saas/tenants/' . $tenant['db_name'] . '.php';
        if (file_exists($cfg_path)) {
            $cfg = require $cfg_path;
            $internal_creds = [
                'db_host' => $cfg['db_host'] ?? 'localhost',
                'db_name' => $cfg['db_name'] ?? '',
                'db_user' => $cfg['db_user'] ?? '',
                'db_pass' => $cfg['db_pass'] ?? '',
            ];
            // Mask password for frontend (show first 4 + last 4 chars)
            $pass = $cfg['db_pass'] ?? '';
            $masked = strlen($pass) > 8
                ? substr($pass, 0, 4) . str_repeat('•', max(strlen($pass) - 8, 4)) . substr($pass, -4)
                : str_repeat('•', max(strlen($pass), 8));
            $tenant['db_credentials'] = [
                'db_host' => $cfg['db_host'] ?? 'localhost',
                'db_name' => $cfg['db_name'] ?? '',
                'db_user' => $cfg['db_user'] ?? '',
                'db_pass_masked' => $masked,
            ];
        }
    }

    // Counts from tenant's own DB — property/homeowner/staff/officer counts
    // and Chart-of-Accounts-seeded status, used for the onboarding-completeness
    // indicators on the tenant detail view (officer_count/coa_seeded have no
    // equivalent in-app management screen yet — this is read-only visibility
    // for the platform operator, not a "go fix it" action).
    $counts = get_tenant_counts($internal_creds);
    $tenant['property_count']    = $counts['property_count'];
    $tenant['homeowner_count']   = $counts['owner_count'];
    $tenant['officer_count']     = $counts['officer_count'];
    $tenant['coa_seeded']        = $counts['coa_seeded'];
    $tenant['tenant_user_count'] = $counts['user_count'];
    $tenant['db_size_mb']        = $counts['db_size_mb'];
    $tenant['db_health']         = platform_db_health_from_counts($internal_creds, $counts);

    return ['status' => 'success', 'data' => $tenant];
}

/**
 * @param array<string,mixed>|null $cfg
 * @param array<string,mixed>      $counts
 * @return array{status: string, message: string}
 */
function platform_db_health_from_counts(?array $cfg, array $counts): array
{
    if (!$cfg || empty($cfg['db_name'])) {
        return ['status' => 'unknown', 'message' => 'No tenant database credentials on file.'];
    }
    if (!empty($counts['error'])) {
        $msg = $counts['error'] === 'db_error'
            ? 'Could not connect to the tenant database.'
            : (string) $counts['error'];
        return ['status' => 'error', 'message' => $msg];
    }
    $size = $counts['db_size_mb'] !== null ? $counts['db_size_mb'] . ' MB' : 'size unknown';
    return ['status' => 'ok', 'message' => 'Connected — ' . $size . '.'];
}

/**
 * Update a tenant's plan, status, or max_properties.
 *
 * @param PDO   $pdo  SaaS DB connection
 * @param array $data {tenant_id: int, plan?: string, status?: string}
 * @return array{status: string, message?: string}
 */
function handle_update_tenant(PDO $pdo, array $data): array
{
    $tenant_id = (int) ($data['tenant_id'] ?? 0);
    if ($tenant_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid tenant ID.'];
    }

    $updates = [];
    $params  = [];

    // Plan change
    if (isset($data['plan'])) {
        // Single Community plan in production; 'trial' permitted for in-flight
        // tenants. Legacy values silently rewritten to 'community' on save.
        $allowed = ['community', 'trial', 'standard', 'professional', 'enterprise'];
        if (!in_array($data['plan'], $allowed, true)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid plan.'];
        }
        if (in_array($data['plan'], ['standard', 'professional', 'enterprise'], true)) {
            $data['plan'] = 'community';
        }
        $updates[] = 'plan = ?';
        $params[]  = $data['plan'];
    }

    // Status change
    if (isset($data['status'])) {
        $allowed = ['pending_verification', 'pending_provisioning', 'active', 'suspended', 'cancelled'];
        if (!in_array($data['status'], $allowed, true)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid status.'];
        }
        $updates[] = 'status = ?';
        $params[]  = $data['status'];
    }

    // Tags / internal notes
    if (isset($data['admin_tags'])) {
        $tags      = mb_substr(trim((string) $data['admin_tags']), 0, 255);
        $updates[] = 'admin_tags = ?';
        $params[]  = $tags !== '' ? $tags : null;
    }
    if (isset($data['admin_notes'])) {
        $notes     = trim((string) $data['admin_notes']);
        $updates[] = 'admin_notes = ?';
        $params[]  = $notes !== '' ? $notes : null;
    }

    if (empty($updates)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Nothing to update.'];
    }

    $params[] = $tenant_id;
    $sql = 'UPDATE saas_tenants SET ' . implode(', ', $updates) . ', updated_at = NOW() WHERE id = ?';
    $pdo->prepare($sql)->execute($params);

    if (function_exists('pa_audit')) {
        $changed = [];
        if (isset($data['plan'])) {
            $changed[] = 'plan=' . $data['plan'];
        }
        if (isset($data['status'])) {
            $changed[] = 'status=' . $data['status'];
        }
        if (isset($data['admin_tags'])) {
            $changed[] = 'tags';
        }
        if (isset($data['admin_notes'])) {
            $changed[] = 'notes';
        }
        pa_audit(
            $pdo,
            'update_tenant',
            $tenant_id,
            'Updated tenant: ' . implode(', ', $changed),
            ['fields' => $changed],
            'tenant',
            $tenant_id
        );
    }

    // If plan changed, also update max_properties in the tenant's own DB
    if (isset($data['plan'])) {
        // There is no property cap on any plan: 999999 is the "unlimited" marker stored in the tenant's settings.
        // (Trial tenants used to be silently limited to 50 here; that hidden cap is gone.)
        $plan_limits = [
            'trial'     => 999999,
            'community' => 999999,
        ];
        $max = $plan_limits[$data['plan']] ?? 999999;

        $stmt = $pdo->prepare('SELECT db_name FROM saas_tenants WHERE id = ?');
        $stmt->execute([$tenant_id]);
        $row = $stmt->fetch();
        if ($row && $row['db_name']) {
            if (!preg_match('/^[a-zA-Z0-9_-]+$/', $row['db_name'])) {
                error_log('Platform: suspicious db_name for tenant ' . $tenant_id);
            } else {
            $cfg_path = '/etc/hoaph-saas/tenants/' . $row['db_name'] . '.php';
            if (file_exists($cfg_path)) {
                $cfg = require $cfg_path;
                try {
                    $tpdo = new PDO(
                        sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'], $cfg['db_name']),
                        $cfg['db_user'],
                        $cfg['db_pass'],
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                    );
                    $tpdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'max_properties'")
                         ->execute([(string) $max]);
                    $tpdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'saas_plan'")
                         ->execute([$data['plan']]);

                    // Single-plan model: nothing to disable on plan change.
                } catch (\Throwable $e) {
                    error_log('Platform admin: failed to update tenant DB settings for tenant ' . $tenant_id . ': ' . $e->getMessage());
                }
            }
            }
        }
    }

    return ['status' => 'success', 'message' => 'Tenant updated.'];
}

/**
 * Get property counts for all active tenants by connecting to each tenant's DB.
 *
 * @param PDO $pdo SaaS DB connection
 * @return array{status: string, data: array}
 */
function handle_get_tenant_stats(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT id, hoa_name, slug, plan, status, db_name
         FROM saas_tenants
         WHERE status IN ('active', 'pending_provisioning')
         ORDER BY hoa_name"
    );
    $tenants = $stmt->fetchAll();

    $results = [];
    foreach ($tenants as $t) {
        if (empty($t['db_name'])) {
            $results[] = array_merge($t, ['property_count' => 0, 'owner_count' => 0, 'user_count' => 0]);
            continue;
        }

        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $t['db_name'])) {
            $results[] = array_merge($t, ['property_count' => 0, 'owner_count' => 0, 'user_count' => 0, 'error' => 'invalid_db_name']);
            continue;
        }
        $cfg_path = '/etc/hoaph-saas/tenants/' . $t['db_name'] . '.php';
        if (!file_exists($cfg_path)) {
            $results[] = array_merge($t, ['property_count' => 0, 'owner_count' => 0, 'user_count' => 0, 'error' => 'config_missing']);
            continue;
        }

        $cfg = require $cfg_path;
        $counts = get_tenant_counts($cfg);
        $results[] = array_merge($t, $counts);
    }

    return ['status' => 'success', 'data' => $results];
}

/**
 * Get counts from a tenant DB — including onboarding-completeness signals
 * (officer roster + Chart of Accounts) for the platform-admin tenant view.
 *
 * @param array|null $cfg Tenant DB config {db_host, db_name, db_user, db_pass}
 * @return array{property_count: int, owner_count: int, user_count: int, officer_count: int, coa_seeded: bool}
 */
function get_tenant_counts(?array $cfg): array
{
    $empty = [
        'property_count' => 0, 'owner_count' => 0, 'user_count' => 0,
        'officer_count' => 0, 'coa_seeded' => false, 'db_size_mb' => null,
    ];
    if (!$cfg || empty($cfg['db_name'])) {
        return $empty;
    }
    try {
        $tpdo = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'], $cfg['db_name']),
            $cfg['db_user'],
            $cfg['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
        );
        $props    = (int) $tpdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
        $owners   = (int) $tpdo->query('SELECT COUNT(*) FROM owners')->fetchColumn();
        $users    = (int) $tpdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $officers = 0;
        try {
            $officers = (int) $tpdo->query("SELECT COUNT(*) FROM hoa_officers WHERE is_active = 1")->fetchColumn();
        } catch (\Throwable $e) {
            // hoa_officers may not exist on an older/manually-provisioned tenant.
        }
        $coa_count = 0;
        try {
            $coa_count = (int) $tpdo->query('SELECT COUNT(*) FROM chart_of_accounts')->fetchColumn();
        } catch (\Throwable $e) {
            // chart_of_accounts may not exist on an older/manually-provisioned tenant.
        }
        $size_mb = null;
        try {
            $raw = $tpdo->query(
                'SELECT ROUND(SUM(data_length + index_length) / 1048576, 2)
                 FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->fetchColumn();
            $size_mb = $raw !== null ? (float) $raw : null;
        } catch (\Throwable $e) {
            // information_schema unreachable for this connection; leave null.
        }
        return [
            'property_count' => $props,
            'owner_count'     => $owners,
            'user_count'      => $users,
            'officer_count'   => $officers,
            'coa_seeded'      => $coa_count > 0,
            'db_size_mb'      => $size_mb,
        ];
    } catch (\Throwable $e) {
        error_log('Platform: tenant counts failed for ' . ($cfg['db_name'] ?? '?') . ': ' . $e->getMessage());
        return $empty + ['error' => 'db_error'];
    }
}
