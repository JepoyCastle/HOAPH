<?php
declare(strict_types=1);
/**
 * cron_provision.php — background provisioning worker (HOAPH-23). CLI ONLY.
 *
 * Provisions every tenant that is waiting (status pending_provisioning, due now):
 * database, schema import, config file, uploads, TLS certificate name, then marks the
 * tenant active. It is started two ways, both safe to overlap (one global lock
 * keeps a single worker running at a time):
 *   - by verify_email, for the one tenant that just verified (--tenant=ID --wait-lock)
 *   - by the systemd timer deploy/systemd/hoaph-provision.timer, every minute
 *
 * Must run as www-data: the tenant config files and uploads it creates have to stay
 * readable by Apache.   sudo -u www-data php cron_provision.php --dry-run
 *
 * Options
 *   --tenant=ID          only this tenant
 *   --wait-lock          wait up to 120 s for another worker to finish instead of exiting
 *   --max-seconds=N      stop taking new tenants after about N seconds (default 540)
 *   --dry-run            list what would be provisioned, change nothing
 *   --simulate-failure   record one failed attempt for a qatest-* tenant, change nothing else
 *   --no-alert           never send the failure alert email
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts        = getopt('', ['tenant:', 'wait-lock', 'max-seconds:', 'dry-run', 'simulate-failure', 'no-alert']);
$only        = isset($opts['tenant']) ? (int) $opts['tenant'] : null;
$dry_run     = array_key_exists('dry-run', $opts);
$simulate    = array_key_exists('simulate-failure', $opts);
$send_alerts = !array_key_exists('no-alert', $opts);
$max_seconds = isset($opts['max-seconds']) ? max(30, (int) $opts['max-seconds']) : 540;
$deadline    = time() + $max_seconds;

function worker_log(string $message): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n");
}

// ── Must run as www-data ─────────────────────────────────────────────────────
$user = '';
if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
    $pw   = posix_getpwuid(posix_geteuid());
    $user = is_array($pw) ? (string) ($pw['name'] ?? '') : '';
} else {
    $user = trim((string) @shell_exec('id -un'));
}
if ($user !== 'www-data' && getenv('HOAPH_PROVISION_ALLOW_ANY_USER') !== '1') {
    fwrite(STDERR, "cron_provision.php must run as www-data (it is running as '{$user}').\n"
        . "  sudo -u www-data php " . __FILE__ . " --dry-run\n");
    exit(2);
}

// A deploy swaps php/ in place; stay out of the way while the flag exists.
if (is_file('/var/www/hoaph/maintenance.flag')) {
    worker_log('maintenance flag present; exiting');
    exit(0);
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/modules/saas_auth.php';              // also loads saas_mail.php and the queue
if (is_file(__DIR__ . '/modules/saas_billing.php')) {
    require_once __DIR__ . '/modules/saas_billing.php';       // SAAS_TRIAL_DAYS
}

try {
    $pdo = get_saas_db_connection();
} catch (\Throwable $e) {
    worker_log('cannot connect to the platform database: ' . saas_provision_redact($e->getMessage()));
    exit(1);
}

// ── One worker at a time (also serialises certbot) ───────────────────────────
$wait = array_key_exists('wait-lock', $opts) ? 120 : 0;
$got  = (int) $pdo->query("SELECT GET_LOCK('hoaph_provision_worker', {$wait})")->fetchColumn();
if ($got !== 1) {
    worker_log('another worker is running; exiting');
    exit(0);
}

$processed = 0;
while (true) {
    $next = saas_provision_claim_next($pdo, $only);
    if ($next === null) {
        worker_log($processed === 0 ? 'nothing to provision' : "done ({$processed} tenant(s))");
        break;
    }
    $id    = $next['id'];
    $slug  = $next['slug'];
    $owner = $next['owner_id'];

    if ($dry_run) {
        worker_log("[dry-run] would provision tenant {$id} ({$slug}), owner user {$owner}");
        break;   // a dry run changes nothing, so the same tenant would be claimed again
    }

    // Allow the first tenant always; a further one only if it can finish before the
    // deadline (the certificate helper alone can wait 180 s).
    if ($processed > 0 && time() + 300 > $deadline) {
        worker_log('not enough time left for another tenant; the next run will take it');
        break;
    }

    $t0 = microtime(true);
    try {
        if ($simulate) {
            if (!str_starts_with($slug, 'qatest-')) {
                worker_log("refusing --simulate-failure for '{$slug}' (QA tenants only)");
                break;
            }
            $pdo->prepare("UPDATE saas_tenants SET provision_attempts = LEAST(provision_attempts + 1, 255), provision_started_at = NOW() WHERE id = ?")->execute([$id]);
            throw new \RuntimeException('simulated failure for testing');
        }
        worker_log("tenant {$id} ({$slug}): starting");
        provision_tenant($pdo, $id, $owner, 0);
        worker_log("tenant {$id} ({$slug}): ready in " . round(microtime(true) - $t0, 1) . ' s');
    } catch (SaasProvisionBusyException $e) {
        worker_log("tenant {$id}: busy, skipped (" . saas_provision_redact($e->getMessage()) . ')');
    } catch (SaasProvisionAbortedException $e) {
        worker_log("tenant {$id}: stopped, no longer waiting (" . saas_provision_redact($e->getMessage()) . ')');
    } catch (\Throwable $e) {
        $permanent = $e instanceof SaasProvisionPermanentException;
        if ($simulate) {
            $info = saas_provision_mark_failure($pdo, $id, $e, false);
        } else {
            // provision_tenant() already recorded the failure; read the result back.
            $cur = $pdo->prepare('SELECT provision_attempts, provision_stage FROM saas_tenants WHERE id = ?');
            $cur->execute([$id]);
            $r    = $cur->fetch() ?: ['provision_attempts' => 0, 'provision_stage' => ''];
            $info = ['attempts' => (int) $r['provision_attempts'], 'permanent' => $permanent || (int) $r['provision_attempts'] >= SAAS_PROVISION_MAX_ATTEMPTS];
        }
        worker_log("tenant {$id} ({$slug}): FAILED attempt {$info['attempts']}/" . SAAS_PROVISION_MAX_ATTEMPTS
            . ($info['permanent'] ? ' (stopped, will not retry)' : '') . ': ' . saas_provision_redact($e->getMessage()));
        error_log('cron_provision: tenant ' . $id . ' failed: ' . saas_provision_redact($e->getMessage()));

        // Alert on the 3rd failure and once more when the tenant is parked.
        if ($send_alerts && !$simulate && ($info['attempts'] === 3 || $info['permanent'])) {
            $stage_now = isset($r['provision_stage']) ? (string) $r['provision_stage'] : '';
            saas_provision_alert($id, $slug, $info['attempts'], $stage_now, $e->getMessage(), $info['permanent']);
        }
    }
    $processed++;

    if ($only !== null || $simulate) {
        break;
    }
}

$pdo->query("SELECT RELEASE_LOCK('hoaph_provision_worker')");
exit(0);
