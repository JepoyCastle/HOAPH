<?php
declare(strict_types=1);
/**
 * cron_backfill_email_normalized.php — fill saas_users.email_normalized (HOAPH-17). CLI ONLY.
 *
 * Gives every account that has no normalized mailbox yet the value saas_normalize_email()
 * produces, so the one-trial-per-mailbox rule also covers accounts created before the
 * column existed. Idempotent: rows that already have a value are never touched, and
 * platform admins are skipped on purpose (they are matched by exact address only).
 *
 *   sudo -u www-data php cron_backfill_email_normalized.php             # do it
 *   sudo -u www-data php cron_backfill_email_normalized.php --dry-run   # report only
 *
 * Prints counts and tenant ids only, never an email address.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$dry_run = in_array('--dry-run', $argv ?? [], true);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/modules/saas_auth.php';

try {
    $pdo = get_saas_db_connection();
} catch (\Throwable $e) {
    fwrite(STDERR, "cannot connect to the platform database\n");
    exit(1);
}

$rows = $pdo->query(
    'SELECT id, tenant_id, email FROM saas_users WHERE email_normalized IS NULL AND is_platform_admin = 0'
)->fetchAll();

$update  = $pdo->prepare('UPDATE saas_users SET email_normalized = ? WHERE id = ? AND email_normalized IS NULL');
$changed = 0;
foreach ($rows as $row) {
    if (!$dry_run) {
        $update->execute([saas_normalize_email((string) $row['email']), (int) $row['id']]);
        $changed += $update->rowCount();
    }
}

echo ($dry_run ? '[dry run] ' : '') . 'accounts without a normalized mailbox: ' . count($rows)
    . ($dry_run ? '' : ', filled: ' . $changed) . "\n";

// Mailboxes that more than one account already shares (reported by tenant id only).
$shared = $pdo->query(
    'SELECT email_normalized, GROUP_CONCAT(tenant_id ORDER BY tenant_id) AS tenants, COUNT(*) AS n
       FROM saas_users
      WHERE email_normalized IS NOT NULL AND is_platform_admin = 0
      GROUP BY email_normalized HAVING n > 1'
)->fetchAll();
echo 'mailboxes shared by more than one account: ' . count($shared) . "\n";
foreach ($shared as $i => $row) {
    echo '  shared mailbox #' . ($i + 1) . ': tenant ids ' . $row['tenants'] . "\n";
}
