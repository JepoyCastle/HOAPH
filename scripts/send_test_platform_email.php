<?php
declare(strict_types=1);
/**
 * Send ONE test platform email to an inbox you own (HOAPH-11).
 *
 * Renders a real template with a dummy token that is never stored anywhere (the
 * link does nothing), and sends it through the same code path real mail uses.
 * Use it to check how an email looks and whether SPF / DKIM / DMARC pass, without
 * registering a tenant or emailing anyone else.
 *
 * CLI only. scripts/ is not deployed to a docroot; to run it on the server copy
 * it to /opt/hoaph-saas/bin/ by hand.
 *
 *   php send_test_platform_email.php --to=you@yourdomain.test --template=verification
 *   php send_test_platform_email.php --to=you@yourdomain.test --template=reset --dry-run
 *
 * Templates: verification | reset | admin_reset | email_change | duplicate | notice
 * --dry-run builds and prints the message (subject, headers, text part) and sends nothing.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts = getopt('', ['to:', 'template::', 'dry-run']);
$to       = isset($opts['to']) ? (string) $opts['to'] : '';
$template = isset($opts['template']) ? (string) $opts['template'] : 'verification';
$dry      = array_key_exists('dry-run', $opts);

if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Usage: php send_test_platform_email.php --to=<your inbox> [--template=verification|reset|admin_reset|email_change|duplicate|notice] [--dry-run]\n");
    exit(2);
}

// Works from the repo (scripts/) and from /opt/hoaph-saas/bin on the server.
$candidates = [
    dirname(__DIR__) . '/php/modules/saas_mail.php',
    '/var/www/hoaph/php/modules/saas_mail.php',
];
$mail_module = null;
foreach ($candidates as $c) {
    if (is_file($c)) {
        $mail_module = $c;
        break;
    }
}
if ($mail_module === null) {
    fwrite(STDERR, "saas_mail.php not found.\n");
    exit(2);
}
if ($dry) {
    putenv('HOAPH_MAIL_TRANSPORT=log');
}
require_once $mail_module;

$conf  = saas_mail_config();
$dummy = str_repeat('0', 64);                 // never stored: the link does nothing
$exp   = time() + 3600;
$base  = $conf['app_url'];

switch ($template) {
    case 'verification':
        $msg = saas_mail_tpl_verification('Test Recipient', 'Test HOA (not a real account)', $base . '/#verify?token=' . $dummy, time() + SAAS_VERIFY_TTL_HOURS * 3600, $conf);
        break;
    case 'reset':
        $msg = saas_mail_tpl_password_reset('Test Recipient', $base . '/#reset-password?token=' . $dummy, $exp, 'owner', $conf);
        break;
    case 'admin_reset':
        $msg = saas_mail_tpl_password_reset('Test Admin', str_replace('://', '://admin.', $base) . '/#reset-password/' . $dummy, $exp, 'platform_admin', $conf);
        break;
    case 'email_change':
        $msg = saas_mail_tpl_email_change('Test Recipient', $base . '/#confirm-email?token=' . $dummy, time() + SAAS_EMAIL_CHANGE_TTL_HOURS * 3600, $conf);
        break;
    case 'duplicate':
        $msg = saas_mail_tpl_duplicate_signup('Test Recipient', $base . '/#login', $base . '/#forgot-password', $conf);
        break;
    case 'notice':
        $msg = saas_mail_tpl_notice('Test notice', 'Test notice', ['This is a test of the platform notice template.', 'Nothing was requested and nothing needs doing.'], $conf);
        break;
    default:
        fwrite(STDERR, "Unknown template '$template'.\n");
        exit(2);
}

// Print what will be sent, never a credential.
echo 'Template : ' . $template . "\n";
echo 'From     : ' . $conf['from_name'] . ' <' . ($conf['from_email'] ?: '(none configured)') . ">\n";
echo 'Reply-To : ' . ($conf['reply_to'] ?: '(none)') . "\n";
echo 'To       : ' . saas_mail_mask_email($to) . "\n";
echo 'Subject  : ' . $msg['subject'] . "\n";
echo 'Transport: ' . $conf['transport'] . ($dry ? ' (dry run, nothing is sent)' : '') . "\n\n";

if ($dry) {
    echo "--- text part ---\n" . $msg['text'];
}

saas_mail_outbox_clear();
$ok = saas_send_mail($to, 'Test Recipient', $msg, ['conf' => $conf]);
echo $ok ? ($dry ? "Built OK.\n" : "Sent. Check the inbox (and spam) of the address you gave.\n") : "FAILED - see the PHP error log.\n";
exit($ok ? 0 : 1);
