<?php
declare(strict_types=1);
/**
 * saas_provision_queue.php — background provisioning of new HOAs (HOAPH-23).
 *
 * Creating an HOA (database, schema import, config, TLS certificate name) takes
 * several seconds and used to run inside the verify_email request. It now runs in a
 * worker (php/cron_provision.php). verify_email only marks the tenant
 * pending_provisioning, "kicks" the worker without waiting for it, and returns.
 * A systemd timer starts the same worker every minute as a safety net, so a tenant
 * is never stranded if the kick is lost (Apache restart, crash, full disk).
 *
 * Bookkeeping lives in saas_tenants.provision_* (migration 046). All time math is
 * done in SQL (NOW(), DATE_ADD) so it cannot disagree with the PHP time zone.
 *
 * Nothing in this file prints, logs or returns a credential. Error text that is
 * stored or sent goes through saas_provision_redact() first.
 */

/** Retrying cannot help (name clash, unusable address, missing schema): stop and alert. */
class SaasProvisionPermanentException extends \RuntimeException
{
}

/** The tenant is no longer waiting for provisioning (deleted, activated, suspended). Not a failure. */
class SaasProvisionAbortedException extends \RuntimeException
{
}

/** Another process holds this tenant's provisioning lock. */
class SaasProvisionBusyException extends \RuntimeException
{
}

/** A tenant is parked (not retried) after this many started runs. */
const SAAS_PROVISION_MAX_ATTEMPTS = 5;

/**
 * While a run is in progress next_attempt_at is pushed this far ahead, so a worker
 * that is killed mid-run is retried later instead of immediately, and two workers
 * never take the same tenant. Longer than a worst-case run (certificate helper
 * waits up to 180 s, then certbot).
 */
const SAAS_PROVISION_LEASE_MINUTES = 10;

/**
 * Minutes to wait before the next try after the Nth failed run.
 * Keeps certificate attempts for one host to 4 or fewer per hour (Let's Encrypt
 * allows 5 failed validations per hostname per hour).
 */
function saas_provision_backoff_minutes(int $attempts): int
{
    $map = [1 => 2, 2 => 10, 3 => 30, 4 => 60];
    return $map[$attempts] ?? 120;
}

/**
 * Remove anything that could be a secret from an error message before it is stored,
 * logged or emailed: SQL "IDENTIFIED BY '...'" passwords, password='...' pairs and
 * bare 32-hex strings (the generated tenant database passwords).
 */
function saas_provision_redact(string $s): string
{
    $s = preg_replace("/IDENTIFIED\\s+(?:WITH\\s+\\w+\\s+)?BY\\s+'[^']*'/i", "IDENTIFIED BY '***'", $s) ?? $s;
    $s = preg_replace("/(password|passwd|pwd)\\s*[=:]\\s*'[^']*'/i", "\$1='***'", $s) ?? $s;
    $s = preg_replace('/\b[a-f0-9]{32}\b/i', '***', $s) ?? $s;
    return $s;
}

/**
 * Record the current stage so the dashboard can show progress. Best effort: a
 * failure to write a progress label must never fail provisioning itself.
 */
function saas_provision_mark_stage(PDO $pdo, int $tenant_id, string $stage): void
{
    try {
        $pdo->prepare('UPDATE saas_tenants SET provision_stage = ? WHERE id = ?')->execute([$stage, $tenant_id]);
    } catch (\Throwable $e) {
        error_log('saas_provision: could not record stage for tenant ' . $tenant_id . ': ' . saas_provision_redact($e->getMessage()));
    }
}

/**
 * Count a run as started and take the lease. Call this only AFTER the per-tenant
 * lock is held, so a busy tenant does not burn an attempt.
 *
 * @return bool false when the tenant is no longer pending_provisioning
 */
function saas_provision_mark_started(PDO $pdo, int $tenant_id): bool
{
    $st = $pdo->prepare(
        "UPDATE saas_tenants
            SET provision_attempts = LEAST(provision_attempts + 1, 255),
                provision_started_at = NOW(),
                provision_stage = 'starting',
                provision_next_attempt_at = DATE_ADD(NOW(), INTERVAL " . (int) SAAS_PROVISION_LEASE_MINUTES . " MINUTE)
          WHERE id = ? AND status = 'pending_provisioning'"
    );
    $st->execute([$tenant_id]);
    return $st->rowCount() === 1;
}

function saas_provision_mark_success(PDO $pdo, int $tenant_id): void
{
    $pdo->prepare(
        "UPDATE saas_tenants
            SET provision_stage = 'done', provision_next_attempt_at = NULL, provision_last_error = NULL,
                provisioned_at = COALESCE(provisioned_at, NOW())
          WHERE id = ?"
    )->execute([$tenant_id]);
}

/** The tenant changed state under the worker (deleted, activated, suspended): not a failure. */
function saas_provision_mark_aborted(PDO $pdo, int $tenant_id): void
{
    $pdo->prepare("UPDATE saas_tenants SET provision_stage = 'aborted', provision_next_attempt_at = NULL WHERE id = ?")
        ->execute([$tenant_id]);
}

/**
 * Record a failed run and schedule the next try.
 *
 * @return array{attempts:int,permanent:bool} attempts after this failure; permanent = parked
 */
function saas_provision_mark_failure(PDO $pdo, int $tenant_id, \Throwable $e, bool $permanent): array
{
    $msg = substr(saas_provision_redact($e->getMessage()), 0, 500);

    $cur = $pdo->prepare('SELECT provision_attempts FROM saas_tenants WHERE id = ?');
    $cur->execute([$tenant_id]);
    $attempts = (int) $cur->fetchColumn();
    if ($permanent) {
        $attempts = SAAS_PROVISION_MAX_ATTEMPTS;
    }

    $pdo->prepare(
        "UPDATE saas_tenants
            SET provision_last_error = ?, provision_stage = 'failed', provision_attempts = ?,
                provision_next_attempt_at = DATE_ADD(NOW(), INTERVAL ? MINUTE)
          WHERE id = ?"
    )->execute([$msg, $attempts, saas_provision_backoff_minutes($attempts), $tenant_id]);

    return ['attempts' => $attempts, 'permanent' => $permanent || $attempts >= SAAS_PROVISION_MAX_ATTEMPTS];
}

/**
 * The next tenant the worker should provision, or null.
 *
 * Fresh tenants (never tried) come before retries. Child HOAs are excluded: they are
 * provisioned by hand. A tenant needs a verified owner to be provisioned at all.
 *
 * @return array{id:int,slug:string,owner_id:int}|null
 */
function saas_provision_claim_next(PDO $pdo, ?int $only_tenant = null): ?array
{
    $sql = "SELECT t.id, t.slug,
                   (SELECT MIN(u.id) FROM saas_users u
                     WHERE u.tenant_id = t.id AND u.role = 'owner' AND u.is_email_verified = 1) AS owner_id
              FROM saas_tenants t
             WHERE t.status = 'pending_provisioning'
               AND COALESCE(t.is_child_hoa, 0) = 0
               AND t.provision_attempts < " . (int) SAAS_PROVISION_MAX_ATTEMPTS . "
               AND (t.provision_next_attempt_at IS NULL OR t.provision_next_attempt_at <= NOW())"
        . ($only_tenant !== null ? ' AND t.id = ' . (int) $only_tenant : '')
        . " HAVING owner_id IS NOT NULL
          ORDER BY (t.provision_attempts = 0) DESC, t.created_at ASC, t.id ASC
             LIMIT 1";
    $row = $pdo->query($sql)->fetch();
    if (!$row) {
        return null;
    }
    return ['id' => (int) $row['id'], 'slug' => (string) $row['slug'], 'owner_id' => (int) $row['owner_id']];
}

/**
 * What the browser may be told about provisioning. No error text, no hostnames.
 *
 * state: ready | working | retrying | failed | idle
 *
 * @param array<string,mixed> $row Needs tenant_status (or status), provision_attempts,
 *                                 provision_stage and provision_has_error (or provision_last_error)
 * @return array{state:string,stage:string,attempts:int}
 */
function saas_provision_status_payload(array $row): array
{
    $status   = (string) ($row['tenant_status'] ?? $row['status'] ?? '');
    $attempts = (int) ($row['provision_attempts'] ?? 0);
    $stage    = (string) ($row['provision_stage'] ?? '');
    $has_err  = !empty($row['provision_has_error']) || (string) ($row['provision_last_error'] ?? '') !== '';

    if ($status === 'active') {
        $state = 'ready';
    } elseif ($status !== 'pending_provisioning') {
        $state = 'idle';
    } elseif ($attempts >= SAAS_PROVISION_MAX_ATTEMPTS) {
        $state = 'failed';
    } elseif ($attempts >= 1 && $has_err && $stage === 'failed') {
        $state = 'retrying';
    } else {
        $state = 'working';
    }

    return ['state' => $state, 'stage' => $stage !== '' ? $stage : 'queued', 'attempts' => $attempts];
}

/**
 * Tell the platform team a tenant needs attention. Sent on the 3rd failure and once
 * more when the tenant is parked. Never contains a secret.
 */
function saas_provision_alert(int $tenant_id, string $slug, int $attempts, string $stage, string $error, bool $permanent): bool
{
    if (!function_exists('saas_send_mail') || !function_exists('saas_mail_config')) {
        return false;
    }
    $conf = saas_mail_config();
    if ($conf['admin_email'] === '') {
        error_log('saas_provision: no admin_email / support address configured; alert not sent for tenant ' . $tenant_id);
        return false;
    }
    $msg = saas_mail_tpl_notice(
        'HOA PH provisioning ' . ($permanent ? 'stopped' : 'is failing') . ' for tenant ' . $tenant_id,
        'Provisioning needs attention',
        [
            'Tenant ID: ' . $tenant_id,
            'Address: ' . $slug . '.hoaph.site',
            'Attempts: ' . $attempts . ' of ' . SAAS_PROVISION_MAX_ATTEMPTS,
            'Last stage: ' . $stage,
            'Error: ' . saas_provision_redact($error),
            $permanent
                ? 'It will not retry on its own. Fix the cause, then set provision_attempts to 0 for this tenant and provision_next_attempt_at to NULL.'
                : 'The worker retries automatically.',
        ],
        $conf
    );
    return saas_send_mail($conf['admin_email'], 'HOA PH team', $msg, ['conf' => $conf]);
}

/**
 * Start the worker for one tenant WITHOUT waiting for it, so the request that calls
 * this (verify_email) returns at once. The command is built only from an integer
 * and fixed paths.
 *
 * Disabled by env HOAPH_PROVISION_SPAWN=0 (tests) and on Windows. If it cannot start
 * the worker it returns false; the minute timer will pick the tenant up anyway.
 */
function saas_provision_kick(int $tenant_id): bool
{
    if (getenv('HOAPH_PROVISION_SPAWN') === '0' || DIRECTORY_SEPARATOR === '\\') {
        return false;
    }
    $worker = realpath(__DIR__ . '/../cron_provision.php');
    $php    = '/usr/bin/php';
    $setsid = '/usr/bin/setsid';
    $nohup  = '/usr/bin/nohup';
    if ($worker === false || !is_executable($php) || !is_executable($setsid) || !is_executable($nohup)) {
        error_log('saas_provision_kick: worker or a required binary is missing; the timer will provision tenant ' . $tenant_id);
        return false;
    }

    $log_dir = '/var/log/hoaph-saas';
    $log     = (is_dir($log_dir) && is_writable($log_dir)) ? $log_dir . '/provision.log' : '/dev/null';

    // PHP holds the session file lock for the whole request. Release it so the
    // long-running worker cannot inherit it and block every later request of this browser.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    // setsid: own session, survives the request. 3>&- ... 9>&-: close inherited descriptors
    // (session file, database socket). The trailing & returns immediately.
    $cmd = $setsid . ' ' . $nohup . ' ' . escapeshellarg($php) . ' ' . escapeshellarg($worker)
        . ' --tenant=' . (int) $tenant_id . ' --wait-lock'
        . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&- &';

    $t0 = microtime(true);
    exec($cmd);
    error_log(sprintf('saas_provision_kick: tenant %d handed to the worker in %d ms', $tenant_id, (int) ((microtime(true) - $t0) * 1000)));
    return true;
}
