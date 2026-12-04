<?php
declare(strict_types=1);
/**
 * saas_mail.php — platform email for hoaph.site (HOAPH-11).
 *
 * This is ACCOUNT mail sent by the platform: email verification, password reset,
 * email change, the contact form and internal notices. It is NOT tenant mail
 * (an HOA writing to its homeowners), which lives in app/php/modules/email.php.
 *
 * One config reader, one sender, one branded layout and one set of templates, so
 * every platform email looks the same and is configured in one place.
 *
 * Settings come from /etc/hoaph-saas/config.php (keys listed in
 * saas_mail_config). Nothing in this file reads, logs or returns a credential
 * except saas_mail_config(), whose result is only ever used to open the SMTP
 * connection.
 */

use PHPMailer\PHPMailer\PHPMailer;

// Token lifetimes. The stored expires_at and the "expires in ..." text in the
// email both come from these, so they cannot drift apart.
if (!defined('SAAS_VERIFY_TTL_HOURS')) {
    define('SAAS_VERIFY_TTL_HOURS', 24);
}
if (!defined('SAAS_EMAIL_CHANGE_TTL_HOURS')) {
    define('SAAS_EMAIL_CHANGE_TTL_HOURS', 24);
}
if (!defined('SAAS_RESET_TTL_MINUTES')) {
    define('SAAS_RESET_TTL_MINUTES', 60);
}

/**
 * Load PHPMailer from the local tree first, then known VPS paths.
 */
function saas_ensure_phpmailer(): bool
{
    if (class_exists(PHPMailer::class, false)) {
        return true;
    }
    $root = dirname(__DIR__, 2);
    foreach ([
        $root . '/vendor/autoload.php',
        '/var/www/hoaph/vendor/autoload.php',
    ] as $autoload) {
        if (!is_file($autoload)) {
            continue;
        }
        require_once $autoload;
        if (class_exists(PHPMailer::class)) {
            return true;
        }
    }
    $candidates = [
        $root . '/vendor/phpmailer/phpmailer/src/',
        $root . '/app/php/PHPMailer/',
        $root . '/app/PHPMailer/',
        $root . '/PHPMailer/',
        '/var/www/hoaph-app/php/PHPMailer/',
        '/var/www/hoaph-app/PHPMailer/',
        '/var/www/hoaph/PHPMailer/',
    ];
    foreach ($candidates as $pm) {
        if (is_file($pm . 'PHPMailer.php') && is_file($pm . 'Exception.php') && is_file($pm . 'SMTP.php')) {
            require_once $pm . 'Exception.php';
            require_once $pm . 'PHPMailer.php';
            require_once $pm . 'SMTP.php';
            return class_exists(PHPMailer::class, false);
        }
    }
    return false;
}

/**
 * Resolve every mail setting in one place.
 *
 * Config keys read (all optional except the SMTP login):
 *   smtp_host, smtp_port, smtp_secure, smtp_user, smtp_pass (or smtp_password)
 *   smtp_from_email   visible From address        (falls back to mail_from, then smtp_user)
 *   smtp_from_name    visible From name           (falls back to mail_from_name, then "HOA PH")
 *   support_email     Reply-To / "write to us"    (falls back to mail_from, then smtp_user)
 *   contact_form_to   where the contact form goes (falls back to support_email, mail_from, smtp_user)
 *   admin_email       internal notices            (falls back to support_email, mail_from, smtp_user)
 *   For these three, no-reply style addresses (noreply@, do-not-reply@ ...) are skipped
 *   in the fallback chain: they may be the visible From but must never receive replies.
 *   smtp_timeout      seconds, 3-60, default 15
 *   mail_transport    "smtp" (default) or "log"
 *   app_url           default https://hoaph.site
 *   mail_footer_company, mail_footer_address   shown in the email footer only when set
 *
 * With none of the new keys set, the visible From address is exactly what it was
 * before this module existed, so deploying it changes nothing a recipient can
 * see apart from the new design.
 *
 * NOTE for provider cutover: a relay's SMTP login is often not a mailbox (Resend
 * uses "resend") or looks like one that is not yours (Brevo). Always set
 * smtp_from_email explicitly when the SMTP login changes.
 *
 * @param array<string,mixed>|null $cfg Config array; null loads /etc/hoaph-saas/config.php
 * @return array{from_email:string,from_name:string,reply_to:string,host:string,port:int,secure:string,user:string,pass:string,timeout:int,transport:string,app_url:string,contact_to:string,admin_email:string,footer_company:string,footer_address:string}
 */
function saas_mail_config(?array $cfg = null): array
{
    if ($cfg === null) {
        $path   = '/etc/hoaph-saas/config.php';
        $loaded = is_file($path) ? require $path : [];
        $cfg    = is_array($loaded) ? $loaded : [];
    }

    // First value among $keys that is a syntactically valid email address.
    // With $real_inbox, no-reply style addresses are skipped: they are fine to send
    // FROM, but nobody reads them, so they must never be where replies or the
    // contact form land. (The live config has mail_from = noreply@hoaph.site.)
    $addr = static function (array $keys, bool $real_inbox = false) use ($cfg): string {
        foreach ($keys as $k) {
            $v = isset($cfg[$k]) && is_string($cfg[$k]) ? trim($cfg[$k]) : '';
            if ($v === '' || filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            if ($real_inbox && preg_match('/^(?:no[-_.]?reply|do[-_.]?not[-_.]?reply|mailer-daemon|postmaster)@/i', $v) === 1) {
                continue;
            }
            return $v;
        }
        return '';
    };

    $from  = $addr(['smtp_from_email', 'mail_from', 'smtp_user']);
    $reply = $addr(['support_email', 'mail_from', 'smtp_user'], true);   // may be '' (no Reply-To is then sent)

    $name = '';
    foreach (['smtp_from_name', 'mail_from_name'] as $k) {
        if (isset($cfg[$k]) && is_string($cfg[$k]) && trim($cfg[$k]) !== '') {
            $name = trim($cfg[$k]);
            break;
        }
    }
    if ($name === '') {
        $name = 'HOA PH';
    }

    $transport = strtolower((string) (getenv('HOAPH_MAIL_TRANSPORT') ?: ($cfg['mail_transport'] ?? 'smtp')));
    if (!in_array($transport, ['smtp', 'log'], true)) {
        $transport = 'smtp';
    }

    $timeout = (int) ($cfg['smtp_timeout'] ?? 15);
    if ($timeout < 3 || $timeout > 60) {
        $timeout = 15;
    }

    $app_url = rtrim((string) ($cfg['app_url'] ?? ''), '/');
    if ($app_url === '') {
        $app_url = 'https://hoaph.site';
    }

    return [
        'from_email'     => $from,
        'from_name'      => $name,
        'reply_to'       => $reply,
        'host'           => (string) ($cfg['smtp_host'] ?? 'smtp.gmail.com'),
        'port'           => (int) ($cfg['smtp_port'] ?? 587),
        'secure'         => strtolower((string) ($cfg['smtp_secure'] ?? 'tls')),
        'user'           => (string) ($cfg['smtp_user'] ?? ''),
        'pass'           => (string) ($cfg['smtp_pass'] ?? $cfg['smtp_password'] ?? ''),
        'timeout'        => $timeout,
        'transport'      => $transport,
        'app_url'        => $app_url,
        'contact_to'     => $addr(['contact_form_to', 'support_email', 'mail_from', 'smtp_user'], true),
        'admin_email'    => $addr(['admin_email', 'support_email', 'mail_from', 'smtp_user'], true),
        'footer_company' => trim((string) ($cfg['mail_footer_company'] ?? '')),
        'footer_address' => trim((string) ($cfg['mail_footer_address'] ?? '')),
    ];
}

/**
 * "jane@example.com" -> "j***@example.com" (for logs; never log a full address).
 */
function saas_mail_mask_email(string $email): string
{
    $at = strrpos($email, '@');
    if ($at === false) {
        return '***';
    }
    $local = substr($email, 0, $at);
    return ($local === '' ? '' : $local[0]) . '***' . substr($email, $at);
}

/**
 * Make a user-supplied string safe to show in an email we send to SOMEONE ELSE
 * (or in a subject line): strip control characters, collapse spaces, cap the
 * length, and drop anything that looks like a link, an address or a domain so a
 * sign-up form cannot be used to relay a message or a phishing URL.
 * Returns '' when the value is not safe to show; callers then use a generic
 * greeting such as "Hi there".
 */
function saas_mail_safe_display(string $s, int $max = 60): string
{
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    if ($s === '') {
        return '';
    }
    $looks_like_link = preg_match(
        '~://|www\.|@|\b[a-z0-9-]+\.(?:com|net|org|ph|site|io|co|info|xyz|top|link|click|online|biz|ru|cn|tk)\b~i',
        $s
    );
    if ($looks_like_link === 1) {
        return '';
    }
    if (function_exists('mb_strlen') && mb_strlen($s, 'UTF-8') > $max) {
        $s = rtrim(mb_substr($s, 0, $max, 'UTF-8')) . '…';
    } elseif (!function_exists('mb_strlen') && strlen($s) > $max) {
        $s = rtrim(substr($s, 0, $max)) . '...';
    }
    return $s;
}

/**
 * A recipient display name: control characters removed, nothing else judged
 * (it only ever appears in the To header of the person it names).
 */
function saas_mail_clean_name(string $s): string
{
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim($s);
    return function_exists('mb_substr') ? mb_substr($s, 0, 100, 'UTF-8') : substr($s, 0, 100);
}

/**
 * "Dec 5, 2026 at 3:45 PM Philippine time" for a Unix timestamp.
 */
function saas_mail_format_expiry(int $ts): string
{
    $dt = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('Asia/Manila'));
    return $dt->format('M j, Y \a\t g:i A') . ' Philippine time';
}

/** Free-trial length for email copy (saas_billing.php owns the real value). */
function saas_mail_trial_days(): int
{
    return defined('SAAS_TRIAL_DAYS') ? (int) SAAS_TRIAL_DAYS : 14;
}

/**
 * Build the shared branded layout: a 600px table layout with inline CSS (works
 * in Gmail, Outlook and phone clients), no remote images and no tracking pixel,
 * plus the matching plain-text part.
 *
 * @param array{
 *   preheader?: string,
 *   heading: string,
 *   greeting?: string,
 *   paragraphs?: list<string>,
 *   button?: array{label:string,url:string},
 *   extra_links?: list<array{label:string,url:string}>,
 *   expiry?: string,
 *   notes?: list<string>
 * } $p  All strings are plain text; they are escaped here.
 * @param array<string,mixed>|null $conf Result of saas_mail_config(); null loads it
 * @return array{html:string,text:string}
 */
function saas_mail_layout(array $p, ?array $conf = null): array
{
    $conf = $conf ?? saas_mail_config();
    $h    = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $heading    = (string) ($p['heading'] ?? '');
    $greeting   = (string) ($p['greeting'] ?? '');
    $paragraphs = array_values(array_filter((array) ($p['paragraphs'] ?? []), 'is_string'));
    $notes      = array_values(array_filter((array) ($p['notes'] ?? []), 'is_string'));
    $expiry     = (string) ($p['expiry'] ?? '');
    $button     = $p['button'] ?? null;
    $extra      = (array) ($p['extra_links'] ?? []);
    $preheader  = (string) ($p['preheader'] ?? $heading);

    $site      = $conf['app_url'];
    $from      = $conf['from_email'];
    $reply     = $conf['reply_to'];
    $sender    = 'Sent by HOA PH (hoaph.site)' . ($from !== '' ? ' from ' . $from : '') . '.';
    $questions = $reply !== '' ? 'Questions? Reply to this email or write to ' . $reply . '.' : 'Questions? Reply to this email.';

    // ── HTML ────────────────────────────────────────────────────────────────
    $font = "font-family:Arial,Helvetica,sans-serif;";
    $body = '';
    if ($greeting !== '') {
        $body .= '<p style="margin:0 0 14px;">' . $h($greeting) . '</p>';
    }
    foreach ($paragraphs as $para) {
        $body .= '<p style="margin:0 0 14px;">' . $h($para) . '</p>';
    }
    if (is_array($button) && !empty($button['url']) && !empty($button['label'])) {
        $url   = $h((string) $button['url']);
        $label = $h((string) $button['label']);
        $body .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0;"><tr>'
            . '<td style="background:#065f46;border-radius:8px;">'
            . '<a href="' . $url . '" style="display:inline-block;padding:14px 28px;' . $font . 'font-size:16px;font-weight:700;color:#ffffff;text-decoration:none;">'
            . $label . '</a></td></tr></table>'
            . '<p style="margin:0 0 6px;font-size:14px;color:#475569;">Button not working? Copy and paste this link into your browser:</p>'
            . '<p style="margin:0 0 18px;padding:10px 12px;background:#f1f5f9;border-radius:6px;font-family:Consolas,Menlo,monospace;font-size:13px;line-height:1.45;word-break:break-all;">'
            . '<a href="' . $url . '" style="color:#065f46;">' . $url . '</a></p>';
    }
    foreach ($extra as $link) {
        if (is_array($link) && !empty($link['url']) && !empty($link['label'])) {
            $body .= '<p style="margin:0 0 10px;font-size:15px;">' . $h((string) $link['label']) . ' '
                . '<a href="' . $h((string) $link['url']) . '" style="color:#065f46;">' . $h((string) $link['url']) . '</a></p>';
        }
    }
    if ($expiry !== '') {
        $body .= '<p style="margin:0 0 14px;font-size:14px;color:#334155;"><strong>' . $h($expiry) . '</strong></p>';
    }
    foreach ($notes as $note) {
        $body .= '<p style="margin:0 0 10px;font-size:14px;color:#475569;">' . $h($note) . '</p>';
    }

    $footer_extra = '';
    if ($conf['footer_company'] !== '') {
        $footer_extra .= '<br>' . $h($conf['footer_company']);
    }
    if ($conf['footer_address'] !== '') {
        $footer_extra .= '<br>' . $h($conf['footer_address']);
    }

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="light"><title>' . $h($heading) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f1f5f9;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . $h($preheader) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f1f5f9;padding:24px 12px;"><tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;">'
        . '<tr><td style="background:#022c22;padding:20px 28px;' . $font . '">'
        . '<span style="font-size:20px;font-weight:700;letter-spacing:.5px;color:#ffffff;">HOA PH</span>'
        . '<span style="font-size:13px;color:#a7f3d0;">&nbsp;&nbsp;hoaph.site</span></td></tr>'
        . '<tr><td style="padding:28px;' . $font . 'font-size:16px;line-height:1.55;color:#1e293b;">'
        . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:#022c22;">' . $h($heading) . '</h1>'
        . $body
        . '</td></tr>'
        . '<tr><td style="padding:18px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;' . $font . 'font-size:12px;line-height:1.55;color:#64748b;">'
        . $h($sender) . ' ' . $h($questions) . '<br>'
        . '<a href="' . $h($site) . '/privacy.html" style="color:#065f46;">Privacy</a> &middot; '
        . '<a href="' . $h($site) . '/terms.html" style="color:#065f46;">Terms</a>'
        . $footer_extra
        . '</td></tr></table></td></tr></table></body></html>';

    // ── Plain text ──────────────────────────────────────────────────────────
    $t   = [];
    $t[] = 'HOA PH - ' . $heading;
    $t[] = '';
    if ($greeting !== '') {
        $t[] = $greeting;
        $t[] = '';
    }
    foreach ($paragraphs as $para) {
        $t[] = $para;
        $t[] = '';
    }
    if (is_array($button) && !empty($button['url']) && !empty($button['label'])) {
        $t[] = $button['label'] . ':';
        $t[] = (string) $button['url'];
        $t[] = '';
    }
    foreach ($extra as $link) {
        if (is_array($link) && !empty($link['url']) && !empty($link['label'])) {
            $t[] = $link['label'] . ' ' . $link['url'];
        }
    }
    if ($extra !== []) {
        $t[] = '';
    }
    if ($expiry !== '') {
        $t[] = $expiry;
        $t[] = '';
    }
    foreach ($notes as $note) {
        $t[] = $note;
    }
    if ($notes !== []) {
        $t[] = '';
    }
    $t[] = '--';
    $t[] = $sender . ' ' . $questions;
    $t[] = 'Privacy: ' . $site . '/privacy.html | Terms: ' . $site . '/terms.html';
    if ($conf['footer_company'] !== '') {
        $t[] = $conf['footer_company'];
    }
    if ($conf['footer_address'] !== '') {
        $t[] = $conf['footer_address'];
    }

    return ['html' => $html, 'text' => implode("\n", $t) . "\n"];
}

/** "Hi Maria," or "Hi there," when the name is not safe to print. */
function saas_mail_greeting(string $name): string
{
    $n = saas_mail_safe_display($name, 60);
    return $n !== '' ? 'Hi ' . $n . ',' : 'Hi there,';
}

/**
 * Email verification (sent after registration, on resend and from the admin console).
 *
 * @param string $name       Registrant's full name
 * @param string $hoa_name   The HOA being registered (shown only when safe)
 * @param string $url        Full verification link
 * @param int    $expires_ts Unix timestamp the token stops working
 * @return array{subject:string,html:string,text:string}
 */
function saas_mail_tpl_verification(string $name, string $hoa_name, string $url, int $expires_ts, ?array $conf = null): array
{
    $hoa     = saas_mail_safe_display($hoa_name, 60);
    $days    = saas_mail_trial_days();
    $subject = $hoa !== ''
        ? 'Confirm your email to activate ' . $hoa . ' on HOA PH'
        : 'Confirm your email to activate your HOA PH account';

    $paragraphs = [
        'Confirm this is your email address to activate your HOA workspace and start your ' . $days . '-day free trial. No credit card is needed.',
    ];
    if ($hoa !== '') {
        $paragraphs[] = 'HOA: ' . $hoa;
    }

    $parts = saas_mail_layout([
        'preheader'  => 'Confirm your email to start your ' . $days . '-day free trial.',
        'heading'    => 'Confirm your email',
        'greeting'   => saas_mail_greeting($name),
        'paragraphs' => $paragraphs,
        'button'     => ['label' => 'Confirm email address', 'url' => $url],
        'expiry'     => 'This link expires in ' . SAAS_VERIFY_TTL_HOURS . ' hours (' . saas_mail_format_expiry($expires_ts) . ') and works once.',
        'notes'      => [
            'Did not sign up? Ignore this email. Nothing is activated unless the link is used.',
            'HOA PH will never ask for your password by email.',
        ],
    ], $conf);

    return ['subject' => $subject] + $parts;
}

/**
 * Confirm a new sign-in email address.
 *
 * @return array{subject:string,html:string,text:string}
 */
function saas_mail_tpl_email_change(string $name, string $url, int $expires_ts, ?array $conf = null): array
{
    $parts = saas_mail_layout([
        'preheader'  => 'Confirm this address to change your HOA PH sign-in email.',
        'heading'    => 'Confirm your new email',
        'greeting'   => saas_mail_greeting($name),
        'paragraphs' => [
            'We received a request to change the sign-in email on your HOA PH account to this address. Your sign-in email only changes after you confirm.',
        ],
        'button'     => ['label' => 'Confirm new email', 'url' => $url],
        'expiry'     => 'This link expires in ' . SAAS_EMAIL_CHANGE_TTL_HOURS . ' hours (' . saas_mail_format_expiry($expires_ts) . ') and works once.',
        'notes'      => [
            'Did not request this? Ignore this email. Your sign-in email stays the same.',
        ],
    ], $conf);

    return ['subject' => 'Confirm your new HOA PH email'] + $parts;
}

/**
 * Password reset.
 *
 * @param string $audience 'owner' (an HOA's account) or 'platform_admin' (the admin console)
 * @return array{subject:string,html:string,text:string}
 */
function saas_mail_tpl_password_reset(string $name, string $url, int $expires_ts, string $audience = 'owner', ?array $conf = null): array
{
    $admin   = $audience === 'platform_admin';
    $minutes = (int) SAAS_RESET_TTL_MINUTES;
    $window  = $minutes % 60 === 0 ? ($minutes / 60) . ($minutes === 60 ? ' hour' : ' hours') : $minutes . ' minutes';

    $parts = saas_mail_layout([
        'preheader'  => 'Choose a new password for your HOA PH ' . ($admin ? 'admin ' : '') . 'account.',
        'heading'    => $admin ? 'Reset your admin password' : 'Reset your password',
        'greeting'   => saas_mail_greeting($name),
        'paragraphs' => [
            $admin
                ? 'We received a password reset request for the HOA PH platform admin console.'
                : 'We received a request to reset the password for your HOA PH account.',
        ],
        'button'     => ['label' => 'Choose a new password', 'url' => $url],
        'expiry'     => 'This link expires in ' . $window . ' (' . saas_mail_format_expiry($expires_ts) . ') and works once.',
        'notes'      => [
            $admin
                ? 'Did not request this? Someone may be trying to access an admin account. Ignore this email and tell the other platform admins.'
                : 'Did not ask for this? Ignore this email. Your password stays the same.',
            'HOA PH will never ask for your password by email.',
        ],
    ], $conf);

    return ['subject' => ($admin ? '[HOA PH Admin] ' : '') . 'Reset your HOA PH password'] + $parts;
}

/**
 * Sent instead of a second sign-up when the address already has an account
 * (used by HOAPH-17 so a duplicate sign-up never reveals whether an account exists).
 *
 * @return array{subject:string,html:string,text:string}
 */
function saas_mail_tpl_duplicate_signup(string $name, string $login_url, string $reset_url, ?array $conf = null): array
{
    $parts = saas_mail_layout([
        'preheader'  => 'You already have an HOA PH account.',
        'heading'    => 'You already have an account',
        'greeting'   => saas_mail_greeting($name),
        'paragraphs' => [
            'Someone, possibly you, tried to start a new HOA PH sign-up with this email address. You already have an account, so no new one was created.',
        ],
        'button'      => ['label' => 'Log in to HOA PH', 'url' => $login_url],
        'extra_links' => [['label' => 'Forgot your password? Reset it here:', 'url' => $reset_url]],
        'notes'       => [
            'Was this not you? You can ignore this email. Your account has not changed.',
        ],
    ], $conf);

    return ['subject' => 'Your HOA PH account'] + $parts;
}

/**
 * A plain internal notice (no button), e.g. "new linked HOA request".
 *
 * @param list<string> $lines One fact per line; shown as paragraphs
 * @return array{subject:string,html:string,text:string}
 */
function saas_mail_tpl_notice(string $subject, string $heading, array $lines, ?array $conf = null): array
{
    $clean = [];
    foreach ($lines as $line) {
        $line = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', (string) $line) ?? '';
        $line = trim($line);
        if ($line !== '') {
            $clean[] = $line;
        }
    }
    $parts = saas_mail_layout([
        'preheader'  => $heading,
        'heading'    => $heading,
        'paragraphs' => $clean,
    ], $conf);

    $subject = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $subject) ?? '';
    return ['subject' => trim($subject)] + $parts;
}

/** Messages captured by the "log" transport (tests only; never filled in production). */
function saas_mail_outbox(): array
{
    return $GLOBALS['saas_mail_outbox'] ?? [];
}

function saas_mail_outbox_clear(): void
{
    $GLOBALS['saas_mail_outbox'] = [];
}

/**
 * Send one email.
 *
 * Transport "smtp" (default) sends through the configured server. Transport
 * "log" (env HOAPH_MAIL_TRANSPORT=log, or mail_transport in the config) builds
 * and validates the full MIME message but sends nothing; tests read it back with
 * saas_mail_outbox(). Only the subject and a masked recipient are ever logged.
 *
 * @param array{subject:string,html:string,text:string} $msg
 * @param array{from_name?:string,reply_to?:array{0:string,1?:string},auto_submitted?:bool,conf?:array<string,mixed>} $opts
 */
function saas_send_mail(string $to_email, string $to_name, array $msg, array $opts = []): bool
{
    $conf     = $opts['conf'] ?? saas_mail_config();
    $to_email = trim($to_email);
    $masked   = saas_mail_mask_email($to_email);

    if (filter_var($to_email, FILTER_VALIDATE_EMAIL) === false) {
        error_log('saas_mail: skipped, invalid recipient ' . $masked);
        return false;
    }
    if ($conf['from_email'] === '') {
        error_log('saas_mail: skipped, no valid From address in the platform config');
        return false;
    }
    if (!saas_ensure_phpmailer()) {
        error_log('saas_mail: skipped, PHPMailer is not available');
        return false;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->CharSet  = 'UTF-8';
        $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $mail->Timeout  = (int) $conf['timeout'];   // default is 300 s, which can pin an Apache worker
        $mail->XMailer  = ' ';                      // whitespace = send no X-Mailer header
        $at = strrchr($conf['from_email'], '@');
        if ($at !== false && strlen($at) > 1) {
            $mail->Hostname = substr($at, 1);       // Message-ID (and EHLO name) use the sending domain
        }

        if ($conf['transport'] === 'smtp') {
            $mail->isSMTP();
            $mail->Host       = $conf['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $conf['user'];
            $mail->Password   = $conf['pass'];
            $mail->SMTPSecure = $conf['secure'] === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $conf['port'] > 0 ? $conf['port'] : ($conf['secure'] === 'ssl' ? 465 : 587);
            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => true,
                    'verify_peer_name'  => true,
                    'allow_self_signed' => false,
                ],
            ];
        }

        $mail->setFrom($conf['from_email'], saas_mail_clean_name((string) ($opts['from_name'] ?? $conf['from_name'])));
        $mail->addAddress($to_email, saas_mail_clean_name($to_name));

        $reply = $opts['reply_to'] ?? null;
        if (is_array($reply) && isset($reply[0]) && filter_var((string) $reply[0], FILTER_VALIDATE_EMAIL) !== false) {
            $mail->addReplyTo((string) $reply[0], saas_mail_clean_name((string) ($reply[1] ?? '')));
        } elseif ($conf['reply_to'] !== '') {
            $mail->addReplyTo($conf['reply_to'], $conf['from_name']);
        }

        if (($opts['auto_submitted'] ?? true) === true) {
            $mail->addCustomHeader('Auto-Submitted', 'auto-generated');
        }

        $mail->Subject = (string) $msg['subject'];
        $mail->isHTML(true);
        $mail->Body    = (string) $msg['html'];
        $mail->AltBody = (string) $msg['text'];

        if ($conf['transport'] === 'log') {
            $mail->preSend();
            $GLOBALS['saas_mail_outbox'][] = [
                'to'       => $to_email,
                'subject'  => (string) $msg['subject'],
                'mime'     => $mail->getSentMIMEMessage(),
                'from'     => $mail->From,
                'reply_to' => array_keys($mail->getReplyToAddresses()),
                'timeout'  => $mail->Timeout,
                'xmailer'  => $mail->XMailer,
            ];
            error_log('saas_mail[log]: "' . (string) $msg['subject'] . '" -> ' . $masked);
            return true;
        }

        $mail->send();
        return true;
    } catch (\Throwable $e) {
        error_log('saas_mail: send to ' . $masked . ' failed: ' . $e->getMessage());
        return false;
    }
}
