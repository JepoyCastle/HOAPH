<?php
declare(strict_types=1);

/**
 * tenant_resolver.php — Multi-tenant configuration resolver.
 *
 * Detects the current tenant from the HTTP_HOST subdomain, loads the
 * tenant-specific config from /etc/hoaph-saas/tenants/, and defines
 * tenant-scoped constants (TENANT_SLUG, TENANT_UPLOADS_DIR).
 *
 * Usage (replaces direct config.php loading):
 *   $cfg = require __DIR__ . '/tenant_resolver.php';
 *   // $cfg keys: db_host, db_name, db_user, db_pass, db_charset
 *
 * Caching: Uses define() constants to prevent double-resolution within
 * the same request. Multiple requires return the same result.
 */

require_once __DIR__ . '/reserved_slugs.php';

// ─── Maintenance mode gate ────────────────────────────────────────────────
// When deploy_vps.ps1 is running it creates /var/www/hoaph-app/maintenance.flag.
// Any request that arrives while the flag exists gets a friendly holding page
// instead of a 500.  The flag is removed at the end of every deployment.
(function (): void {
    $flagFile = __DIR__ . '/../maintenance.flag';
    if (!file_exists($flagFile)) {
        return;
    }
    // Allow direct IP access (e.g. from the deploy script itself) to pass through.
    $remoteIp = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($remoteIp === '127.0.0.1' || $remoteIp === '::1') {
        return;
    }
    http_response_code(503);
    header('Retry-After: 120');
    header('Content-Type: text/html; charset=utf-8');
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>System Update in Progress</title>
  <style>
    *{box-sizing:border-box;margin:0;padding:0}
    body{min-height:100vh;display:flex;align-items:center;justify-content:center;
         background:#0f172a;font-family:system-ui,sans-serif;color:#e2e8f0}
    .card{text-align:center;padding:2.5rem 2rem;max-width:420px;width:90%}
    .icon{font-size:3rem;margin-bottom:1.25rem;animation:spin 3s linear infinite;
          display:inline-block}
    @keyframes spin{to{transform:rotate(360deg)}}
    h1{font-size:1.4rem;font-weight:700;color:#f8fafc;margin-bottom:.75rem}
    p{font-size:.95rem;color:#94a3b8;line-height:1.6}
    .badge{display:inline-block;margin-top:1.5rem;padding:.35rem .9rem;
           background:#1e293b;border:1px solid #334155;border-radius:9999px;
           font-size:.75rem;color:#64748b;letter-spacing:.05em}
  </style>
</head>
<body>
  <div class="card">
    <div class="icon">⚙️</div>
    <h1>System Update in Progress</h1>
    <p>We're rolling out an update right now. The app will be back online in just a moment — please refresh the page in a minute.</p>
    <div class="badge">HOA Management Platform</div>
  </div>
</body>
</html>
HTML;
    exit;
})();

// ─── Phase 1: Detect and validate tenant slug ──────────────────────────────
(function (): void {
    if (defined('TENANT_SLUG')) {
        return;
    }

    $host   = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '';
    $host   = strtolower(preg_replace('/:\d+$/', '', $host)); // strip port
    $slug   = '';
    $suffix = '.hoaph.site';

    // Extract slug from subdomain: {slug}.hoaph.site
    if (str_ends_with($host, $suffix)
        && $host !== 'hoaph.site'
        && $host !== 'www.hoaph.site'
    ) {
        $slug = substr($host, 0, -strlen($suffix));

        // Validate: slug must be lowercase alphanumeric + hyphens, 1-60 chars
        if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,58}[a-z0-9])?$/', $slug)) {
            $slug = '';
        }
        if ($slug !== '' && hoaph_is_reserved_tenant_slug($slug)) {
            header('Location: https://hoaph.site', true, 302);
            exit;
        }
    }

    if ($slug !== '') {
        // Tenant mode — config file uses underscores (slug uses hyphens)
        $db_slug     = str_replace('-', '_', $slug);
        $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';

        if (file_exists($config_file)) {
            define('TENANT_SLUG', $slug);
            define('TENANT_UPLOADS_DIR', '/var/www/hoaph-data/' . $slug . '/uploads');

            // ── Access gate ──────────────────────────────────────────────────────
            // The tenant is open only while the setup wizard is done AND the account is active AND
            // one of these holds:
            //   - the 14-day free trial, plus the 15-day grace after it, has not run out; or
            //   - a subscription is active or past_due and its paid period, plus 15 days of grace,
            //     has not run out.
            // Anything else is locked until the HOA subscribes (an account status of "active" on its
            // own no longer opens the door: that is what let expired trials in for free). A subscription
            // row that is merely "trialing" grants nothing; the trial dates decide. All dates are the
            // Philippine times the platform stores. Only positive access is cached.
            $sub_cache_file = '/tmp/hoaph_sub_' . $db_slug . '.json';
            $access_ok = false;
            $wizard_done = false;
            $lock_reason = 'trial_ended';

            // Check cache first (5-minute TTL). Only positive access is cached so a
            // billing/wizard denial cannot stick after a tenant is reactivated.
            if (file_exists($sub_cache_file)) {
                $cached = json_decode((string) file_get_contents($sub_cache_file), true);
                if (is_array($cached)
                    && ($cached['ts'] ?? 0) > time() - 300
                    && !empty($cached['active'])
                    && !empty($cached['wizard_done'])
                ) {
                    $access_ok   = true;
                    $wizard_done = true;
                } else {
                    @unlink($sub_cache_file);
                }
            }

            if (!$access_ok) {
                // Query SaaS DB for tenant status + subscription
                try {
                    $saas_cfg  = require '/etc/hoaph-saas/config.php';
                    $saas_dsn  = 'mysql:host=' . ($saas_cfg['db_host'] ?? 'localhost')
                               . ';dbname=' . ($saas_cfg['db_name'] ?? 'hoaph_saas_db')
                               . ';charset=utf8mb4';
                    $saas_pdo  = new \PDO($saas_dsn, $saas_cfg['db_user'] ?? 'root', $saas_cfg['db_pass'] ?? '', [
                        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                        \PDO::ATTR_TIMEOUT => 2,
                    ]);

                    // Wizard + trial from saas_tenants; the newest subscription row, if any
                    $stmt = $saas_pdo->prepare(
                        'SELECT t.wizard_completed, t.trial_ends_at, t.status AS tenant_status,
                                s.status AS sub_status, s.current_period_end AS sub_period_end
                         FROM saas_tenants t
                         LEFT JOIN saas_subscriptions s
                                ON s.id = (SELECT MAX(s2.id) FROM saas_subscriptions s2 WHERE s2.tenant_id = t.id)
                         WHERE t.slug = :slug LIMIT 1'
                    );
                    $stmt->execute(['slug' => $slug]);
                    $row = $stmt->fetch(\PDO::FETCH_ASSOC);

                    $wizard_done   = !empty($row) && (int) ($row['wizard_completed'] ?? 0) === 1;
                    $tenant_active = (($row['tenant_status'] ?? '') === 'active');

                    $manila = new \DateTimeZone('Asia/Manila');
                    $now    = new \DateTimeImmutable('now', $manila);
                    // True while $end plus the 15-day grace has not passed. An empty or unreadable date is never "ok".
                    $within_grace = static function (?string $end) use ($now, $manila): bool {
                        if ($end === null || $end === '' || str_starts_with($end, '0000')) {
                            return false;
                        }
                        try {
                            return $now <= (new \DateTimeImmutable($end, $manila))->modify('+15 days');
                        } catch (\Throwable $e) {
                            return false;
                        }
                    };
                    $trial_ok = $within_grace($row['trial_ends_at'] ?? null);
                    $sub_ok   = in_array((string) ($row['sub_status'] ?? ''), ['active', 'past_due'], true)
                                && $within_grace($row['sub_period_end'] ?? null);

                    $access_ok = $wizard_done && $tenant_active && ($trial_ok || $sub_ok);
                    if ($wizard_done && !$tenant_active) {
                        $lock_reason = 'suspended';
                    }
                    $saas_pdo = null;
                } catch (\Throwable $e) {
                    // SECURITY (H1): fail CLOSED. A SaaS-registry outage must not grant
                    // access to expired/unprovisioned tenants. Return a transient 503 so
                    // valid tenants simply retry once the registry recovers (no access
                    // decision is cached on error).
                    error_log('tenant_resolver: SaaS registry check failed for "' . $slug . '": ' . $e->getMessage());
                    $is_api = (
                        (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
                        || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
                    );
                    http_response_code(503);
                    header('Retry-After: 30');
                    if ($is_api) {
                        header('Content-Type: application/json; charset=utf-8');
                        echo json_encode([
                            'status'  => 'error',
                            'message' => 'Service temporarily unavailable. Please try again in a moment.',
                        ]);
                    } else {
                        header('Content-Type: text/html; charset=utf-8');
                        echo '<!doctype html><meta charset="utf-8"><title>Temporarily unavailable</title>'
                           . '<p>Service temporarily unavailable. Please try again in a moment.</p>';
                    }
                    exit;
                }

                if ($access_ok && $wizard_done) {
                    @file_put_contents($sub_cache_file, json_encode([
                        'active'      => true,
                        'wizard_done' => true,
                        'ts'          => time(),
                    ]), LOCK_EX);
                }
            }

            if (!$wizard_done) {
                $is_api = (
                    (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
                    || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
                );
                if ($is_api) {
                    http_response_code(403);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'status'  => 'error',
                        'message' => 'Please complete the setup wizard first.',
                        'redirect_to' => 'https://hoaph.site/#wizard',
                    ]);
                    exit;
                }
                header('Location: https://hoaph.site/#wizard', true, 302);
                exit;
            }

            if (!$access_ok) {
                // Who is asking decides what they are told: the officer app is told to subscribe; homeowners
                // (portal) and guards cannot subscribe, so they are told the service is paused and to contact
                // their HOA office. Nothing is deleted by a lock.
                $script   = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
                $audience = 'officer';
                if (str_contains($script, '/guardportal/') || str_ends_with($script, 'guard_api.php')) {
                    $audience = 'guard';
                } elseif (str_contains($script, '/portal/') || str_ends_with($script, 'portal_api.php')) {
                    $audience = 'portal';
                }
                $is_api = (
                    (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
                    || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
                );
                $billing_url = 'https://hoaph.site/#billing';

                if ($audience === 'officer' && $lock_reason === 'trial_ended') {
                    $status  = 402;
                    $code    = 'subscription_required';
                    $title   = 'Your HOA PH trial has ended';
                    $message = 'Your HOA PH free trial has ended. Subscribe at hoaph.site to keep using your HOA system. Nothing has been deleted.';
                    $link    = $billing_url;
                    $link_text = 'Go to billing at hoaph.site';
                } elseif ($audience === 'officer') {
                    $status  = 403;
                    $code    = 'account_suspended';
                    $title   = 'This HOA PH account is suspended';
                    $message = 'This HOA PH account is suspended. Please contact HOA PH support.';
                    $link    = null;
                    $link_text = '';
                } else {
                    $status  = 403;
                    $code    = $lock_reason === 'suspended' ? 'account_suspended' : 'service_paused';
                    $title   = 'Service paused';
                    $message = 'This service is paused. Please contact your HOA office.';
                    $link    = null;
                    $link_text = '';
                }

                http_response_code($status);
                header('Cache-Control: no-store');
                if ($is_api) {
                    header('Content-Type: application/json; charset=utf-8');
                    $body = ['status' => 'error', 'code' => $code, 'message' => $message];
                    if ($link !== null) {
                        $body['redirect_to'] = $link;
                    }
                    echo json_encode($body);
                    exit;
                }
                header('Content-Type: text/html; charset=utf-8');
                $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
                echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
                   . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                   . '<meta name="robots" content="noindex"><title>' . $h($title) . '</title>'
                   . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
                   . 'background:#0f172a;color:#e2e8f0;font-family:system-ui,sans-serif}'
                   . '.c{max-width:440px;width:90%;text-align:center;padding:2rem}h1{font-size:1.4rem;color:#f8fafc;margin:0 0 .75rem}'
                   . 'p{color:#94a3b8;line-height:1.6;margin:0 0 1.25rem}'
                   . 'a{display:inline-block;background:#059669;color:#fff;text-decoration:none;font-weight:600;padding:.7rem 1.2rem;border-radius:.5rem}'
                   . '</style></head><body><div class="c"><h1>' . $h($title) . '</h1><p>' . $h($message) . '</p>'
                   . ($link !== null ? '<a href="' . $h($link) . '">' . $h($link_text) . '</a>' : '')
                   . '</div></body></html>';
                exit;
            }
        } else {
            // Config file not found — tenant deleted or not provisioned yet.
            // For API/AJAX requests (fetch with JSON Accept or CSRF header), a cross-origin
            // 302 redirect is blocked by CORS and surfaces as "Failed to fetch".
            // Return a machine-readable JSON response instead; the JS api() method
            // will perform a client-side redirect to the marketing site.
            $is_api_request = (
                (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
                || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
            );
            if ($is_api_request) {
                http_response_code(410);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'status'      => 'error',
                    'message'     => 'This account no longer exists.',
                    'redirect_to' => 'https://hoaph.site',
                ]);
                exit;
            }
            header('Location: https://hoaph.site', true, 302);
            exit;
        }
    } else {
        // Non-tenant access (main site, localhost, or direct IP)
        define('TENANT_SLUG', '');
        define('TENANT_UPLOADS_DIR', __DIR__ . '/../uploads');
    }
})();

// ─── Phase 2: Return the config array ──────────────────────────────────────
return (function (): array {
    if (TENANT_SLUG !== '') {
        $db_slug     = str_replace('-', '_', TENANT_SLUG);
        $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';
        return require $config_file;
    }

    // Fallback chain: config.local.php → config.php → dev defaults
    $local = __DIR__ . '/config.local.php';
    if (file_exists($local)) {
        return require $local;
    }

    $default = __DIR__ . '/config.php';
    if (file_exists($default)) {
        return require $default;
    }

    // Last resort — local development
    return [
        'db_host'    => 'localhost',
        'db_name'    => 'hoaph_demo_db',
        'db_user'    => 'root',
        'db_pass'    => '',
        'db_charset' => 'utf8mb4',
    ];
})();
