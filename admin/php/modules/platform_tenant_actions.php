<?php
declare(strict_types=1);
/**
 * Platform Admin — Tenant Quick Actions
 *
 * Backs the "Quick Actions" panel on the tenant detail view (admin_app.js →
 * runTenantAction → action=tenant_action). One dispatcher, one helper per op:
 *
 *   activate / suspend / cancel / reactivate  → saas_tenants.status (+ subscription)
 *   extend_trial                              → saas_subscriptions.trial_ends_at
 *   mark_email_verified                       → owner saas_users.is_email_verified
 *   resend_verification                       → owner verification email (24h token)
 *   send_password_reset                       → owner reset link (1h token) + email
 *   set_temp_password                         → owner password (SaaS + tenant DB)
 *   refresh_db_health                         → probe tenant DB, report status
 *
 * Auth (platform_admin_id) and CSRF are enforced by api.php before we get here.
 * Every mutation is recorded via pa_audit() (defined in platform_admins.php).
 * Token tables (saas_email_verifications, saas_password_resets) are the same
 * ones the tenant-facing SaaS app validates, so emailed links work end-to-end.
 */

// PHPMailer is loaded on demand via platform_ensure_phpmailer() in pt_send_owner_email().

/**
 * Dispatch a tenant quick action.
 *
 * @param PDO   $pdo  SaaS DB connection
 * @param array $data {tenant_id: int, op: string, days?: int, reason?: string}
 * @return array{status: string, message?: string, temp_password?: string, reset_url?: string, data?: array}
 */
function handle_tenant_action(PDO $pdo, array $data): array
{
    $tenant_id = (int) ($data['tenant_id'] ?? 0);
    $op        = trim((string) ($data['op'] ?? ''));

    if ($tenant_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid tenant ID.'];
    }

    $allowed_ops = [
        'activate', 'suspend', 'cancel', 'reactivate', 'extend_trial',
        'mark_email_verified', 'resend_verification', 'send_password_reset',
        'set_temp_password', 'refresh_db_health',
    ];
    if (!in_array($op, $allowed_ops, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Unknown tenant action.'];
    }

    // Load the tenant plus its owner account in one shot.
    $stmt = $pdo->prepare(
        "SELECT t.id, t.hoa_name, t.slug, t.status, t.db_name,
                u.id AS owner_id, u.full_name AS owner_name,
                u.email AS owner_email, u.is_email_verified AS owner_verified
         FROM saas_tenants t
         LEFT JOIN saas_users u ON u.tenant_id = t.id AND u.role = 'owner'
         WHERE t.id = ?
         LIMIT 1"
    );
    $stmt->execute([$tenant_id]);
    $tenant = $stmt->fetch();

    if (!$tenant) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Tenant not found.'];
    }

    switch ($op) {
        case 'activate':
        case 'suspend':
        case 'cancel':
        case 'reactivate':
            return pt_set_status($pdo, $tenant, $op, (string) ($data['reason'] ?? ''));
        case 'extend_trial':
            return pt_extend_trial($pdo, $tenant, (int) ($data['days'] ?? 0));
        case 'mark_email_verified':
            return pt_mark_email_verified($pdo, $tenant);
        case 'resend_verification':
            return pt_resend_verification($pdo, $tenant);
        case 'send_password_reset':
            return pt_send_password_reset($pdo, $tenant);
        case 'set_temp_password':
            return pt_set_temp_password($pdo, $tenant);
        case 'refresh_db_health':
            return pt_refresh_db_health($tenant);
    }

    // Unreachable — $op is validated above.
    http_response_code(400);
    return ['status' => 'error', 'message' => 'Unknown tenant action.'];
}

// ─────────────────────────────────────────────────────────────────────────────
// Status transitions
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Set tenant status and mirror the change onto its latest subscription.
 *
 * @param array<string,mixed> $tenant
 * @return array{status: string, message: string}
 */
function pt_set_status(PDO $pdo, array $tenant, string $op, string $reason): array
{
    $status_map = [
        'activate'   => 'active',
        'suspend'    => 'suspended',
        'cancel'     => 'cancelled',
        'reactivate' => 'active',
    ];
    $new_status = $status_map[$op];
    $reason     = mb_substr(trim($reason), 0, 500);
    $tenant_id  = (int) $tenant['id'];

    $pdo->prepare('UPDATE saas_tenants SET status = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$new_status, $tenant_id]);

    // Reflect the transition on the most recent subscription, if any.
    $latest_sub_id = pt_latest_subscription_id($pdo, $tenant_id);
    if ($latest_sub_id > 0) {
        if ($op === 'cancel') {
            $pdo->prepare(
                "UPDATE saas_subscriptions
                 SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = ?
                 WHERE id = ?"
            )->execute([$reason !== '' ? $reason : null, $latest_sub_id]);
        } elseif ($op === 'reactivate' || $op === 'activate') {
            $pdo->prepare(
                "UPDATE saas_subscriptions
                 SET status = 'active', cancelled_at = NULL, cancel_reason = NULL
                 WHERE id = ? AND status = 'cancelled'"
            )->execute([$latest_sub_id]);
        }
    }

    $verb = ['activate' => 'activated', 'suspend' => 'suspended', 'cancel' => 'cancelled', 'reactivate' => 'reactivated'][$op];
    pa_audit(
        $pdo,
        $op,
        $tenant_id,
        "Tenant {$verb}: {$tenant['hoa_name']}" . ($reason !== '' ? " (reason: {$reason})" : ''),
        $reason !== '' ? ['reason' => $reason] : [],
        'tenant',
        $tenant_id
    );

    return ['status' => 'success', 'message' => "Tenant {$verb}."];
}

// ─────────────────────────────────────────────────────────────────────────────
// Trial
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Extend the tenant's trial by N days on its latest subscription.
 *
 * @param array<string,mixed> $tenant
 * @return array{status: string, message: string}
 */
function pt_extend_trial(PDO $pdo, array $tenant, int $days): array
{
    if ($days < 1 || $days > 365) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Days must be between 1 and 365.'];
    }

    $tenant_id     = (int) $tenant['id'];
    $latest_sub_id = pt_latest_subscription_id($pdo, $tenant_id);

    if ($latest_sub_id <= 0) {
        $trial_end = date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
        $now       = date('Y-m-d H:i:s');
        $pdo->prepare(
            'INSERT INTO saas_subscriptions
             (tenant_id, plan, billing_cycle, status, amount, currency, trial_ends_at,
              current_period_start, current_period_end, property_count)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenant_id,
            'trial',
            'monthly',
            'trialing',
            '0.00',
            'PHP',
            $trial_end,
            $now,
            $trial_end,
            0,
        ]);
        $latest_sub_id = (int) $pdo->lastInsertId();
        if ($latest_sub_id <= 0) {
            http_response_code(500);
            return ['status' => 'error', 'message' => 'Could not create a trial subscription.'];
        }
    } else {
        $pdo->prepare(
            "UPDATE saas_subscriptions
             SET trial_ends_at = DATE_ADD(GREATEST(COALESCE(trial_ends_at, NOW()), NOW()), INTERVAL {$days} DAY),
                 status = CASE WHEN status IN ('expired', 'cancelled') THEN 'trialing' ELSE status END
             WHERE id = ?"
        )->execute([$latest_sub_id]);
    }

    $stmt = $pdo->prepare('SELECT trial_ends_at FROM saas_subscriptions WHERE id = ?');
    $stmt->execute([$latest_sub_id]);
    $new_end = (string) $stmt->fetchColumn();

    $pdo->prepare('UPDATE saas_tenants SET trial_ends_at = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$new_end !== '' ? $new_end : null, $tenant_id]);

    pa_audit(
        $pdo,
        'extend_trial',
        $tenant_id,
        "Extended trial by {$days} day(s) for {$tenant['hoa_name']} (new end: {$new_end})",
        ['days' => $days, 'trial_ends_at' => $new_end],
        'tenant',
        $tenant_id
    );

    $when = $new_end !== '' ? ' New trial end: ' . substr($new_end, 0, 10) . '.' : '';
    return ['status' => 'success', 'message' => "Trial extended by {$days} day(s)." . $when];
}

// ─────────────────────────────────────────────────────────────────────────────
// Owner email / password
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Manually mark the owner's email as verified.
 *
 * @param array<string,mixed> $tenant
 * @return array{status: string, message: string}
 */
function pt_mark_email_verified(PDO $pdo, array $tenant): array
{
    if (empty($tenant['owner_id'])) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This tenant has no owner account.'];
    }
    if ((int) $tenant['owner_verified'] === 1) {
        return ['status' => 'success', 'message' => 'Owner email is already verified.'];
    }

    $pdo->prepare('UPDATE saas_users SET is_email_verified = 1, email_verified_at = NOW() WHERE id = ?')
        ->execute([(int) $tenant['owner_id']]);

    pa_audit(
        $pdo,
        'mark_email_verified',
        (int) $tenant['id'],
        "Marked owner email verified: {$tenant['owner_email']}",
        [],
        'user',
        (int) $tenant['owner_id']
    );

    return ['status' => 'success', 'message' => "Marked {$tenant['owner_email']} as verified."];
}

/**
 * Resend the owner's email-verification link (24h token).
 *
 * @param array<string,mixed> $tenant
 * @return array{status: string, message: string}
 */
function pt_resend_verification(PDO $pdo, array $tenant): array
{
    if (empty($tenant['owner_id'])) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This tenant has no owner account.'];
    }
    if ((int) $tenant['owner_verified'] === 1) {
        return ['status' => 'success', 'message' => 'Owner email is already verified.'];
    }

    $owner_id = (int) $tenant['owner_id'];

    // Invalidate outstanding verification tokens, then issue a fresh one.
    $pdo->prepare('UPDATE saas_email_verifications SET is_used = 1 WHERE user_id = ? AND is_used = 0')
        ->execute([$owner_id]);

    $token      = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $token);
    $expires_at = date('Y-m-d H:i:s', time() + 86400); // 24h
    $pdo->prepare('INSERT INTO saas_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$owner_id, $token_hash, $expires_at]);

    $cfg       = pt_load_config();
    $verify_url = pt_app_url($cfg) . '/#verify?token=' . urlencode($token);
    $sent       = pt_send_owner_email(
        $cfg,
        (string) $tenant['owner_email'],
        (string) $tenant['owner_name'],
        'Verify your HOA PH account',
        'Verify Email &amp; Activate',
        $verify_url,
        'Click the button below to verify your email and activate your HOA instance:',
        'This link expires in 24 hours.'
    );

    pa_audit(
        $pdo,
        'resend_verification',
        (int) $tenant['id'],
        "Resent verification email to {$tenant['owner_email']}",
        ['email_sent' => $sent],
        'user',
        $owner_id
    );

    return [
        'status'  => 'success',
        'message' => $sent
            ? "Verification email resent to {$tenant['owner_email']}."
            : 'Verification token generated, but the email could not be sent.',
    ];
}

/**
 * Issue an owner password-reset link (1h token) and email it.
 *
 * @param array<string,mixed> $tenant
 * @return array{status: string, message: string, reset_url: string, expires_at: string}
 */
function pt_send_password_reset(PDO $pdo, array $tenant): array
{
    if (empty($tenant['owner_id'])) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This tenant has no owner account.'];
    }

    $owner_id = (int) $tenant['owner_id'];

    $pdo->prepare('UPDATE saas_password_resets SET is_used = 1 WHERE user_id = ? AND is_used = 0')
        ->execute([$owner_id]);

    $token      = bin2hex(random_bytes(32));
    $token_hash = hash('sha256', $token);
    $expires_at = date('Y-m-d H:i:s', time() + 3600); // 1h
    $pdo->prepare('INSERT INTO saas_password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$owner_id, $token_hash, $expires_at]);

    $cfg       = pt_load_config();
    $reset_url = pt_app_url($cfg) . '/#reset-password?token=' . urlencode($token);
    $sent      = pt_send_owner_email(
        $cfg,
        (string) $tenant['owner_email'],
        (string) $tenant['owner_name'],
        'Reset your HOA PH password',
        'Reset Password',
        $reset_url,
        'A password reset was requested for your HOA PH account. Click the button below to choose a new password:',
        'This link expires in 1 hour.'
    );

    pa_audit(
        $pdo,
        'send_password_reset',
        (int) $tenant['id'],
        "Sent password reset link to {$tenant['owner_email']}",
        ['email_sent' => $sent],
        'user',
        $owner_id
    );

    return [
        'status'     => 'success',
        'message'    => $sent
            ? "Password reset link sent to {$tenant['owner_email']}."
            : 'Reset link generated (email could not be sent — copy it below).',
        'reset_url'  => $reset_url,
        'expires_at' => $expires_at,
    ];
}

/**
 * Generate a temporary password for the owner, apply it to the SaaS account and
 * (best-effort) the tenant's own HOA database, and return it once for display.
 *
 * @param array<string,mixed> $tenant
 * @return array{status: string, message: string, temp_password: string}
 */
function pt_set_temp_password(PDO $pdo, array $tenant): array
{
    if (empty($tenant['owner_id'])) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'This tenant has no owner account.'];
    }

    $owner_id  = (int) $tenant['owner_id'];
    $temp_pass = pt_generate_temp_password();
    $hash      = password_hash($temp_pass, PASSWORD_BCRYPT);

    $pdo->prepare('UPDATE saas_users SET password_hash = ? WHERE id = ?')
        ->execute([$hash, $owner_id]);

    // Invalidate any outstanding reset tokens so the temp password is the only path in.
    $pdo->prepare('UPDATE saas_password_resets SET is_used = 1 WHERE user_id = ? AND is_used = 0')
        ->execute([$owner_id]);

    // Best-effort: mirror the credential into the tenant's own HOA DB.
    $synced = pt_sync_tenant_password($tenant, (string) $tenant['owner_email'], $hash);

    // NOTE: never log the plaintext password.
    pa_audit(
        $pdo,
        'set_temp_password',
        (int) $tenant['id'],
        "Set temporary password for {$tenant['owner_email']}",
        ['tenant_db_synced' => $synced],
        'user',
        $owner_id
    );

    return [
        'status'        => 'success',
        'message'       => "Temporary password set for {$tenant['owner_email']}.",
        'temp_password' => $temp_pass,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// DB health
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Probe the tenant's own database and report a health summary.
 *
 * @param array<string,mixed> $tenant
 * @return array{status: string, message: string, data: array{status: string, message: string}}
 */
function pt_refresh_db_health(array $tenant): array
{
    $health = ['status' => 'unknown', 'message' => 'No database configured for this tenant.'];

    $db_name = (string) ($tenant['db_name'] ?? '');
    if ($db_name !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $db_name)) {
        $cfg_path = '/etc/hoaph-saas/tenants/' . $db_name . '.php';
        if (!file_exists($cfg_path)) {
            $health = ['status' => 'error', 'message' => 'Tenant DB config not found on server.'];
        } else {
            $cfg = require $cfg_path;
            try {
                $tpdo = new PDO(
                    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'] ?? 'localhost', $cfg['db_name'] ?? $db_name),
                    $cfg['db_user'] ?? '',
                    $cfg['db_pass'] ?? '',
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
                );
                $props  = (int) $tpdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
                $health = ['status' => 'ok', 'message' => "Reachable — {$props} properties."];
            } catch (\Throwable $e) {
                error_log('Platform: db_health probe failed for ' . $db_name . ': ' . $e->getMessage());
                $health = ['status' => 'error', 'message' => 'Connection failed.'];
            }
        }
    }

    return ['status' => 'success', 'message' => 'DB health refreshed.', 'data' => $health];
}

// ─────────────────────────────────────────────────────────────────────────────
// Internal helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Return the id of the tenant's most recent subscription, or 0 if none.
 */
function pt_latest_subscription_id(PDO $pdo, int $tenant_id): int
{
    $stmt = $pdo->prepare('SELECT MAX(id) FROM saas_subscriptions WHERE tenant_id = ?');
    $stmt->execute([$tenant_id]);
    return (int) $stmt->fetchColumn();
}

/**
 * Generate a copy-friendly temporary password (14 chars, no ambiguous glyphs).
 */
function pt_generate_temp_password(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $max      = strlen($alphabet) - 1;
    $out      = '';
    for ($i = 0; $i < 14; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/**
 * Load the SaaS platform config (SMTP + URLs); returns [] if unavailable.
 *
 * @return array<string,mixed>
 */
function pt_load_config(): array
{
    $cfg = @include '/etc/hoaph-saas/config.php';
    return is_array($cfg) ? $cfg : [];
}

/**
 * Resolve the tenant-facing app base URL from config.
 *
 * @param array<string,mixed> $cfg
 */
function pt_app_url(array $cfg): string
{
    return rtrim((string) ($cfg['app_url'] ?? 'https://hoaph.site'), '/');
}

/**
 * Mirror a new bcrypt hash into the tenant's own HOA database (users.password).
 * Best-effort: returns false on any failure without throwing.
 *
 * @param array<string,mixed> $tenant
 */
function pt_sync_tenant_password(array $tenant, string $email, string $password_hash): bool
{
    $db_name = (string) ($tenant['db_name'] ?? '');
    if ($db_name === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $db_name)) {
        return false;
    }
    $cfg_path = '/etc/hoaph-saas/tenants/' . $db_name . '.php';
    if (!file_exists($cfg_path)) {
        return false;
    }
    try {
        $cfg  = require $cfg_path;
        $tpdo = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'] ?? 'localhost', $cfg['db_name'] ?? $db_name),
            $cfg['db_user'] ?? '',
            $cfg['db_pass'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
        );
        $tpdo->prepare('UPDATE users SET password = ? WHERE email = ? OR username = ?')
             ->execute([$password_hash, $email, $email]);
        return true;
    } catch (\Throwable $e) {
        error_log('Platform: temp-password sync failed for ' . $db_name . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Send a branded action email to a tenant owner via PHPMailer.
 * Returns false (and logs) if PHPMailer or SMTP config is unavailable.
 *
 * @param array<string,mixed> $cfg
 */
function pt_send_owner_email(
    array $cfg,
    string $to_email,
    string $to_name,
    string $subject,
    string $button_label,
    string $action_url,
    string $intro,
    string $footer
): bool {
    if (function_exists('platform_ensure_phpmailer')) {
        platform_ensure_phpmailer();
    }
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false) || empty($cfg)) {
        error_log('Platform: owner email skipped (no mailer/config) for ' . $to_email);
        return false;
    }

    $safe_name = htmlspecialchars($to_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe_url  = htmlspecialchars($action_url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe_intro = htmlspecialchars($intro, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe_footer = htmlspecialchars($footer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html_body = <<<HTML
    <div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto">
        <h2 style="color:#0d6efd">HOA PH</h2>
        <p>Hi {$safe_name},</p>
        <p>{$safe_intro}</p>
        <p style="text-align:center;margin:30px 0">
            <a href="{$safe_url}"
               style="background:#0d6efd;color:#fff;padding:12px 28px;border-radius:6px;
                      text-decoration:none;font-size:16px">
                {$button_label}
            </a>
        </p>
        <p style="color:#666;font-size:13px">{$safe_footer}</p>
        <p style="color:#666;font-size:12px">Or copy: {$safe_url}</p>
    </div>
    HTML;

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $cfg['smtp_host']   ?? 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $cfg['smtp_user']   ?? '';
        $mail->Password   = $cfg['smtp_pass']   ?? '';
        $mail->SMTPSecure = $cfg['smtp_secure'] ?? 'tls';
        $mail->Port       = (int) ($cfg['smtp_port'] ?? 587);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ];
        $mail->setFrom($cfg['mail_from'] ?? '', $cfg['mail_from_name'] ?? 'HOA PH');
        $mail->addAddress($to_email, $to_name);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body    = $html_body;
        $mail->AltBody = "{$intro}\n\n{$action_url}\n\n{$footer}";
        $mail->send();
        return true;
    } catch (\Throwable $e) {
        error_log('Platform: owner email failed for ' . $to_email . ': ' . $e->getMessage());
        return false;
    }
}
