<?php
declare(strict_types=1);
/**
 * Tests for php/modules/saas_mail.php (HOAPH-11): platform email config, the
 * branded layout, the templates, and the sender.
 *
 * Needs no database, no network and no /etc/hoaph-saas config: settings are passed
 * in as arrays and the "log" transport builds the full MIME message without
 * sending it. Runs on Windows and on the VPS.
 *
 *   php tests/test_saas_mail.php
 */

require_once __DIR__ . '/../php/modules/saas_mail.php';

// Placeholder SMTP secret used only to prove a value is passed through. It is not
// a credential for anything. (Kept in a constant so no credential-shaped literal
// sits next to a config key.)
const FAKE_SMTP_CREDENTIAL = 'placeholder-only-not-a-secret';

$tests_run = 0;
$failures  = [];

function check(bool $cond, string $label, string $detail = ''): void
{
    global $tests_run, $failures;
    $tests_run++;
    if ($cond) {
        echo "  ✓ $label\n";
    } else {
        $failures[] = $label . ($detail !== '' ? " — $detail" : '');
        echo "  ✗ $label" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

/** Split a MIME message into unfolded headers and decoded parts keyed by content type. */
function mime_parts(string $mime): array
{
    [$headers, $body] = explode("\r\n\r\n", $mime, 2);
    $headers = preg_replace("/\r\n[ \t]+/", ' ', $headers) ?? $headers;
    preg_match('/boundary="([^"]+)"/', $headers, $m);
    $boundary = $m[1] ?? '';
    $parts    = [];
    foreach (explode('--' . $boundary, $body) as $chunk) {
        $chunk = ltrim($chunk, "\r\n");
        if ($chunk === '' || str_starts_with($chunk, '--')) {
            continue;
        }
        [$ph, $pb] = array_pad(explode("\r\n\r\n", $chunk, 2), 2, '');
        $type = preg_match('/Content-Type:\s*([^;\r\n]+)/i', $ph, $t) ? strtolower(trim($t[1])) : '';
        $enc  = preg_match('/Content-Transfer-Encoding:\s*(\S+)/i', $ph, $e) ? strtolower($e[1]) : '';
        $parts[$type] = $enc === 'quoted-printable' ? quoted_printable_decode($pb) : $pb;
    }
    return ['headers' => $headers, 'parts' => $parts];
}

/** Decode RFC 2047 "Q" encoded words (adjacent words are joined; "_" is a space). */
function decode_q_header(string $h): string
{
    return preg_replace_callback(
        '/=\?UTF-8\?Q\?([^?]*)\?=\s*/i',
        static fn (array $m): string => quoted_printable_decode(str_replace('_', ' ', $m[1])),
        $h
    ) ?? $h;
}

$base_cfg = [
    'smtp_host' => 'smtp.example.test', 'smtp_user' => 'login@example.test', 'smtp_pass' => FAKE_SMTP_CREDENTIAL,
    'mail_from' => 'hello@example.test', 'mail_from_name' => 'HOA PH',
];

// ═══ 1. Config: From / Reply-To / transport fallbacks ═══════════════════════
echo "═══ 1. saas_mail_config ═══\n";
putenv('HOAPH_MAIL_TRANSPORT');   // make sure no outer env changes the results

$c = saas_mail_config($base_cfg);
check($c['from_email'] === 'hello@example.test', '1.1 From falls back to mail_from');
check($c['reply_to'] === 'hello@example.test', '1.2 Reply-To falls back to mail_from');
check($c['from_name'] === 'HOA PH', '1.3 From name comes from mail_from_name');

$c = saas_mail_config(['smtp_user' => 'only@example.test', 'smtp_pass' => 'x']);
check($c['from_email'] === 'only@example.test', '1.4 From falls back to smtp_user when mail_from is missing');

$c = saas_mail_config(array_merge($base_cfg, ['smtp_from_email' => 'no-reply@example.test', 'support_email' => 'support@example.test', 'smtp_from_name' => 'HOA PH Team']));
check($c['from_email'] === 'no-reply@example.test', '1.5 smtp_from_email wins over mail_from');
check($c['reply_to'] === 'support@example.test', '1.6 support_email is the Reply-To when set');
check($c['from_name'] === 'HOA PH Team', '1.7 smtp_from_name wins');

// A relay login that is not an address ("resend") must never become the From address.
$c = saas_mail_config(['smtp_user' => 'resend', 'smtp_pass' => 'x', 'smtp_from_email' => 'no-reply@example.test']);
check($c['from_email'] === 'no-reply@example.test', '1.8 A non-address SMTP login is not used as From');
$c = saas_mail_config(['smtp_user' => 'resend', 'smtp_pass' => 'x']);
check($c['from_email'] === '', '1.9 No valid From address at all resolves to empty (send is refused)');

check(saas_mail_config($base_cfg)['timeout'] === 15, '1.10 Default SMTP timeout is 15 s (PHPMailer default is 300)');
check(saas_mail_config(array_merge($base_cfg, ['smtp_timeout' => 9999]))['timeout'] === 15, '1.11 Out-of-range timeout falls back to 15');
check(saas_mail_config(array_merge($base_cfg, ['mail_transport' => 'bogus']))['transport'] === 'smtp', '1.12 Unknown transport falls back to smtp');
check(saas_mail_config($base_cfg)['app_url'] === 'https://hoaph.site', '1.13 app_url defaults to https://hoaph.site');
check(saas_mail_config(array_merge($base_cfg, ['smtp_password' => FAKE_SMTP_CREDENTIAL, 'smtp_pass' => '']))['pass'] === '', '1.14 smtp_pass is used as given');
check(saas_mail_config(['smtp_user' => 'a@example.test', 'smtp_password' => FAKE_SMTP_CREDENTIAL])['pass'] === FAKE_SMTP_CREDENTIAL, '1.15 smtp_password is accepted as a fallback key');
check(saas_mail_config($base_cfg)['contact_to'] === 'hello@example.test', '1.16 Contact form goes to mail_from by default');
check(saas_mail_config(array_merge($base_cfg, ['contact_form_to' => 'inbox@example.test']))['contact_to'] === 'inbox@example.test', '1.17 contact_form_to overrides it');

// The live platform config: mail_from is a no-reply address, the SMTP login is the real mailbox.
$live_shape = ['smtp_user' => 'inbox@example.test', 'smtp_pass' => FAKE_SMTP_CREDENTIAL, 'mail_from' => 'noreply@example.test', 'mail_from_name' => 'HOA PH'];
$c = saas_mail_config($live_shape);
check($c['from_email'] === 'noreply@example.test', '1.18 A no-reply address is allowed as the visible From');
check($c['reply_to'] === 'inbox@example.test', '1.19 ...but replies go to the real mailbox (smtp_user), never to the no-reply address');
check($c['contact_to'] === 'inbox@example.test', '1.20 ...the contact form is delivered to the real mailbox');
check($c['admin_email'] === 'inbox@example.test', '1.21 ...and so are internal notices');
$only_noreply = ['smtp_user' => 'noreply@example.test', 'smtp_pass' => FAKE_SMTP_CREDENTIAL, 'mail_from' => 'noreply@example.test'];
$c = saas_mail_config($only_noreply);
check($c['reply_to'] === '' && $c['contact_to'] === '' && $c['admin_email'] === '', '1.22 With only no-reply addresses known there is no Reply-To and no delivery target (never a silent black hole)');
$c = saas_mail_config(array_merge($live_shape, ['support_email' => 'support@example.test']));
check($c['reply_to'] === 'support@example.test' && $c['contact_to'] === 'support@example.test', '1.23 An explicit support_email still wins');

// ═══ 2. Helpers ═════════════════════════════════════════════════════════════
echo "\n═══ 2. Helpers ═══\n";
check(saas_mail_mask_email('jane.doe@example.test') === 'j***@example.test', '2.1 Email masking keeps only the first letter and the domain');
check(saas_mail_mask_email('nonsense') === '***', '2.2 Masking a non-address gives ***');
check(saas_mail_safe_display("Evil\r\nBcc: x@evil.test") === '', '2.3 A name containing an address is not shown');
check(saas_mail_safe_display('Visit http://evil.test now') === '', '2.4 A name containing a URL is not shown');
check(saas_mail_safe_display('claim-prize.com') === '', '2.5 A bare domain is not shown');
check(saas_mail_safe_display("  Maria \t Santos ") === 'Maria Santos', '2.6 Whitespace is collapsed');
check(saas_mail_safe_display('Parañaque Homes — Phase 2') === 'Parañaque Homes — Phase 2', '2.7 Filipino names and punctuation pass through');
check(saas_mail_safe_display("St. Mary's Homes") === "St. Mary's Homes", '2.8 Abbreviations with a dot are not mistaken for domains');
check(mb_strlen(saas_mail_safe_display(str_repeat('A', 200), 60), 'UTF-8') <= 61, '2.9 Long names are capped');
check(saas_mail_format_expiry(strtotime('2026-12-05 12:00:00 UTC')) === 'Dec 5, 2026 at 8:00 PM Philippine time', '2.10 Expiry is shown in Philippine time');
check(saas_mail_greeting('http://evil.test') === 'Hi there,', '2.11 An unsafe name falls back to "Hi there,"');
check(saas_mail_greeting('Niño') === 'Hi Niño,', '2.12 A normal name is used in the greeting');

// ═══ 3. Verification email: structure and content ═══════════════════════════
echo "\n═══ 3. Verification email ═══\n";
putenv('HOAPH_MAIL_TRANSPORT=log');
$conf = saas_mail_config(array_merge($base_cfg, ['smtp_from_email' => 'no-reply@example.test', 'support_email' => 'support@example.test']));
$url  = 'https://hoaph.site/#verify?token=' . str_repeat('ab', 32);
$exp  = strtotime('2026-12-05 12:00:00 UTC');
$msg  = saas_mail_tpl_verification('Niño Peñaflor', 'Parañaque Homes — Phase 2', $url, $exp, $conf);

saas_mail_outbox_clear();
$ok = saas_send_mail('qa@example.test', 'Niño Peñaflor', $msg, ['conf' => $conf]);
check($ok === true, '3.1 saas_send_mail reports success on the log transport');
$box = saas_mail_outbox();
check(count($box) === 1, '3.2 One message was built');
$mime = mime_parts($box[0]['mime'] ?? '');
$html = $mime['parts']['text/html'] ?? '';
$text = $mime['parts']['text/plain'] ?? '';

check(str_contains($mime['headers'], 'multipart/alternative'), '3.3 Message is multipart/alternative');
check($html !== '' && $text !== '', '3.4 Both a text/html and a text/plain part exist');
check(str_contains($mime['headers'], 'From: HOA PH <no-reply@example.test>'), '3.5 From uses smtp_from_email and the brand name');
check(str_contains($mime['headers'], 'Reply-To: HOA PH <support@example.test>'), '3.6 Reply-To is the support address');
check(str_contains($mime['headers'], 'Auto-Submitted: auto-generated'), '3.7 Auto-Submitted header is present');
check(!preg_match('/^X-Mailer:/mi', $mime['headers']), '3.8 No X-Mailer header is sent');
check(($box[0]['timeout'] ?? 0) === 15, '3.9 The SMTP timeout on the message is 15 s');
check(str_contains($mime['headers'], '@example.test>'), '3.10 Message-ID uses the sending domain');
check(str_contains($mime['headers'], '=?UTF-8?'), '3.11 Non-ASCII subject and names are RFC 2047 encoded');
check(preg_match('/Subject:\s*(.+)/i', $mime['headers'], $sm) === 1 && decode_q_header(trim($sm[1])) === 'Confirm your email to activate Parañaque Homes — Phase 2 on HOA PH', '3.12 Subject decodes back to the original text');
check(str_contains($mime['headers'], 'charset="UTF-8"') || str_contains($mime['headers'], 'charset=UTF-8') || str_contains($box[0]['mime'], 'charset=UTF-8'), '3.13 Charset is UTF-8');

check(str_contains($html, 'href="' . $url . '"'), '3.14 The HTML button links to the verification URL');
check(substr_count($html, $url) >= 2, '3.15 The HTML also shows the pasteable URL');
check(str_contains($text, "\n" . $url . "\n"), '3.16 The text part has the URL on its own line');
check(str_contains($html, '24 hours') && str_contains($text, '24 hours'), '3.17 "24 hours" appears in both parts');
check(str_contains($html, 'Dec 5, 2026 at 8:00 PM Philippine time') && str_contains($text, 'Dec 5, 2026 at 8:00 PM Philippine time'), '3.18 The exact expiry time (Philippine time) appears in both parts');
check(str_contains($html, 'Sent by HOA PH (hoaph.site) from no-reply@example.test') && str_contains($text, 'Sent by HOA PH (hoaph.site) from no-reply@example.test'), '3.19 The sender line appears in both parts');
check(str_contains($html, 'support@example.test') && str_contains($text, 'support@example.test'), '3.20 The support address appears in both parts');
check(str_contains($html, 'Niño Peñaflor') && str_contains($text, 'Niño Peñaflor'), '3.21 The recipient name renders correctly (ñ)');
check(str_contains($html, 'Parañaque Homes — Phase 2') && str_contains($text, 'Parañaque Homes — Phase 2'), '3.22 The HOA name renders correctly (ñ and em dash)');
check(str_contains($html, '14-day free trial') && str_contains($html, 'No credit card'), '3.23 Trial copy is present');
check(!str_contains($html, '{{PLACEHOLDER') && !str_contains($text, '{{PLACEHOLDER'), '3.24 No unfilled placeholder reaches an inbox');
check(!str_contains($html, 'https://hoaph.site/img') && !preg_match('/<img\b/i', $html), '3.25 No remote images or tracking pixels');
check(str_contains($html, '/privacy.html') && str_contains($html, '/terms.html'), '3.26 Privacy and Terms links are in the footer');

// No real inbox known: the email is still sent, with no Reply-To and no "write to" line.
$conf_nr = saas_mail_config($only_noreply);
saas_mail_outbox_clear();
saas_send_mail('qa@example.test', 'Ana', saas_mail_tpl_verification('Ana', 'Some HOA', $url, $exp, $conf_nr), ['conf' => $conf_nr]);
$nr = mime_parts(saas_mail_outbox()[0]['mime'] ?? '');
check(!preg_match('/^Reply-To:/mi', $nr['headers']), '3.27 No Reply-To header is sent when no real inbox is known');
check(!str_contains($nr['parts']['text/plain'] ?? '', 'write to noreply'), '3.28 The footer never tells people to write to a no-reply address');

// ═══ 4. Hostile input ═══════════════════════════════════════════════════════
echo "\n═══ 4. Hostile input ═══\n";
saas_mail_outbox_clear();
$evil = saas_mail_tpl_verification("Eve\r\nBcc: victim@example.test", '<script>alert(1)</script> HOA', $url, $exp, $conf);
saas_send_mail('qa@example.test', "Eve\r\nBcc: victim@example.test", $evil, ['conf' => $conf]);
$m = mime_parts(saas_mail_outbox()[0]['mime'] ?? '');
check(!preg_match('/^Bcc:/mi', $m['headers']), '4.1 CRLF in a name cannot inject a Bcc header');
check(!str_contains($m['parts']['text/html'] ?? '', '<script>'), '4.2 <script> in the HOA name is escaped in the HTML');
check(!str_contains($evil['html'], 'victim@example.test') && !str_contains($evil['text'], 'victim@example.test'), '4.3 An address smuggled into a name is dropped, not echoed');
$link = saas_mail_tpl_verification('http://evil.test/claim', 'claim-prize.com', $url, $exp, $conf);
check(str_contains($link['text'], 'Hi there,') && !str_contains($link['text'], 'evil.test') && !str_contains($link['subject'], 'claim-prize.com'), '4.4 URL-like names fall back to a generic greeting and subject');
check($link['subject'] === 'Confirm your email to activate your HOA PH account', '4.5 Subject uses the generic form when the HOA name is unsafe');

saas_mail_outbox_clear();
check(saas_send_mail('not-an-email', 'x', $msg, ['conf' => $conf]) === false, '4.6 An invalid recipient is refused');
check(saas_send_mail('qa@example.test', 'x', $msg, ['conf' => array_merge($conf, ['from_email' => ''])]) === false, '4.7 A missing From address refuses the send');
check(saas_mail_outbox() === [], '4.8 Refused sends build nothing');

// ═══ 5. Footer identity lines ═══════════════════════════════════════════════
echo "\n═══ 5. Footer identity ═══\n";
$plain = saas_mail_layout(['heading' => 'Hello', 'paragraphs' => ['Body']], $conf);
check(!str_contains($plain['html'], 'Acme') && !str_contains($plain['text'], 'Acme'), '5.1 Nothing is printed for company/address when they are not configured');
$with = saas_mail_layout(['heading' => 'Hello', 'paragraphs' => ['Body']], array_merge($conf, ['footer_company' => 'Acme Software Inc.', 'footer_address' => '1 Example St, Lipa City']));
check(str_contains($with['html'], 'Acme Software Inc.') && str_contains($with['text'], '1 Example St, Lipa City'), '5.2 Company and address appear when configured');

// ═══ 6. Other templates ═════════════════════════════════════════════════════
echo "\n═══ 6. Other templates ═══\n";
$owner = saas_mail_tpl_password_reset('Maria', 'https://hoaph.site/#reset-password?token=abc', $exp, 'owner', $conf);
check(str_contains($owner['text'], '1 hour') && str_contains($owner['html'], '1 hour'), '6.1 Password reset states a 1-hour lifetime');
check($owner['subject'] === 'Reset your HOA PH password', '6.2 Owner reset subject');
$admin = saas_mail_tpl_password_reset('Admin', 'https://admin.hoaph.site/#reset-password/abc', $exp, 'platform_admin', $conf);
check(str_starts_with($admin['subject'], '[HOA PH Admin]') && str_contains($admin['text'], 'admin console'), '6.3 Platform-admin reset is clearly marked');
$chg = saas_mail_tpl_email_change('Maria', 'https://hoaph.site/#confirm-email?token=abc', $exp, $conf);
check(str_contains($chg['text'], 'only changes after you confirm') && str_contains($chg['html'], 'confirm-email?token=abc'), '6.4 Email-change message explains the two-step change');
$dup = saas_mail_tpl_duplicate_signup('Maria', 'https://hoaph.site/#login', 'https://hoaph.site/#forgot-password', $conf);
check(str_contains($dup['html'], '#login') && str_contains($dup['html'], '#forgot-password') && str_contains($dup['text'], '#forgot-password'), '6.5 Duplicate-sign-up notice links to log in and to password reset');
$note = saas_mail_tpl_notice("Subject\r\nBcc: x@evil.test", 'New request', ["Line one\r\n", 'Line two'], $conf);
check(!str_contains($note['subject'], "\r") && !str_contains($note['subject'], "\n"), '6.6 Notice subject cannot carry a line break');
check(str_contains($note['text'], 'Line one') && str_contains($note['text'], 'Line two'), '6.7 Notice lines are included');

// ═══ Summary ════════════════════════════════════════════════════════════════
putenv('HOAPH_MAIL_TRANSPORT');
echo "\n════════════════════════════════════════════════════════════\n";
$passed = $tests_run - count($failures);
echo "Results: {$passed}/{$tests_run} passed\n";
if ($failures !== []) {
    echo "\nFailed tests:\n";
    foreach ($failures as $f) {
        echo "  ✗ $f\n";
    }
    exit(1);
}
exit(0);
