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
 * @param array $data {search?: string, status?: string, plan?: string}
 * @return array{status: string, data: array}
 */
function handle_get_tenants(PDO $pdo, array $data): array
{
    $search = trim($data['search'] ?? '');
    $status = trim($data['status'] ?? '');
    $plan   = trim($data['plan'] ?? '');

    $where  = [];
    $params = [];

    if ($search !== '') {
        $where[]  = '(t.hoa_name LIKE ? OR t.slug LIKE ? OR t.db_name LIKE ?)';
        $escaped  = str_replace(['%', '_'], ['\\%', '\\_'], $search);
        $like     = '%' . $escaped . '%';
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

    $where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $sql = "SELECT t.id, t.hoa_name, t.slug, t.plan, t.status,
                   t.instance_url, t.created_at, t.updated_at,
                   s.billing_cycle, s.status AS sub_status, s.trial_ends_at,
                   s.current_period_end, s.amount AS sub_amount,
                   u.full_name AS owner_name, u.email AS owner_email
            FROM saas_tenants t
            LEFT JOIN saas_subscriptions s ON s.tenant_id = t.id
                AND s.id = (SELECT MAX(s2.id) FROM saas_subscriptions s2 WHERE s2.tenant_id = t.id)
            LEFT JOIN saas_users u ON u.tenant_id = t.id AND u.role = 'owner'
            {$where_sql}
            ORDER BY t.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $tenants = $stmt->fetchAll();

    return ['status' => 'success', 'data' => $tenants];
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
                t.instance_url, t.created_at, t.updated_at,
                u.full_name AS owner_name, u.email AS owner_email, u.last_login_at AS owner_last_login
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

    // Subscription history
    $stmt = $pdo->prepare(
        'SELECT id, plan, billing_cycle, status, amount, trial_ends_at,
                current_period_start, current_period_end, cancelled_at, cancel_reason, created_at
         FROM saas_subscriptions WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 10'
    );
    $stmt->execute([$tenant_id]);
    $tenant['subscriptions'] = $stmt->fetchAll();

    // Recent invoices
    $stmt = $pdo->prepare(
        'SELECT id, invoice_number, amount, status, due_date, paid_at, created_at
         FROM saas_invoices WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 10'
    );
    $stmt->execute([$tenant_id]);
    $tenant['invoices'] = $stmt->fetchAll();

    // All saas_users for this tenant
    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, role, is_email_verified, last_login_at, created_at
         FROM saas_users WHERE tenant_id = ? ORDER BY role, full_name'
    );
    $stmt->execute([$tenant_id]);
    $tenant['users'] = $stmt->fetchAll();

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

    // Property count from tenant's own DB
    $tenant['property_count'] = get_tenant_property_count($internal_creds);

    return ['status' => 'success', 'data' => $tenant];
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

    if (empty($updates)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Nothing to update.'];
    }

    $params[] = $tenant_id;
    $sql = 'UPDATE saas_tenants SET ' . implode(', ', $updates) . ', updated_at = NOW() WHERE id = ?';
    $pdo->prepare($sql)->execute($params);

    // If plan changed, also update max_properties in the tenant's own DB
    if (isset($data['plan'])) {
        // Single Community plan grants the platform-wide max; trial keeps a small cap.
        $plan_limits = [
            'trial'     => 50,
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
 * Connect to a tenant DB and get property count.
 *
 * @param array|null $creds {db_host, db_name, db_user, db_pass}
 * @return int
 */
function get_tenant_property_count(?array $creds): int
{
    if (!$creds || empty($creds['db_name'])) {
        return 0;
    }
    try {
        $tpdo = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $creds['db_host'], $creds['db_name']),
            $creds['db_user'],
            $creds['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
        );
        return (int) $tpdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
    } catch (\Throwable $e) {
        error_log('Platform: property count failed for ' . $creds['db_name'] . ': ' . $e->getMessage());
        return 0;
    }
}

/**
 * Get counts from a tenant DB.
 *
 * @param array $cfg Tenant DB config
 * @return array{property_count: int, owner_count: int, user_count: int}
 */
function get_tenant_counts(array $cfg): array
{
    try {
        $tpdo = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'], $cfg['db_name']),
            $cfg['db_user'],
            $cfg['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
        );
        $props  = (int) $tpdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
        $owners = (int) $tpdo->query('SELECT COUNT(*) FROM owners')->fetchColumn();
        $users  = (int) $tpdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        return ['property_count' => $props, 'owner_count' => $owners, 'user_count' => $users];
    } catch (\Throwable $e) {
        error_log('Platform: tenant counts failed for ' . ($cfg['db_name'] ?? '?') . ': ' . $e->getMessage());
        return ['property_count' => 0, 'owner_count' => 0, 'user_count' => 0, 'error' => 'db_error'];
    }
}
