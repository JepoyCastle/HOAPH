<?php
declare(strict_types=1);

/**
 * Email helper module.
 *
 * Provides email template rendering and SMTP sending with automatic
 * fallback through multiple port/security combinations.
 */

use PHPMailer\PHPMailer\PHPMailer;

// ═══════════════════════════════════════════════════════════════════════════
// EMAIL TEMPLATE
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Wrap email body content in the branded HTML template.
 *
 * @param string $title        Subject / heading text
 * @param string $body_content Inner HTML
 * @param array  $settings     HOA settings array
 * @return string  Complete HTML email
 */
function get_email_template(string $title, string $body_content, array $settings): string {
    $company_name = htmlspecialchars($settings['company_name'] ?? 'HOA Management', ENT_QUOTES);
    $hoa_address  = htmlspecialchars($settings['hoa_address'] ?? '', ENT_QUOTES);
    $smtp_user    = htmlspecialchars($settings['smtp_user'] ?? '', ENT_QUOTES);
    $hoa_phone    = htmlspecialchars($settings['hoa_phone'] ?? '', ENT_QUOTES);

    $logo_html = '';
    $logo_url  = $settings['logo_url'] ?? '';
    if ($logo_url !== '') {
        $logo_html = '<img src="' . htmlspecialchars($logo_url, ENT_QUOTES)
                   . '" alt="' . $company_name
                   . '" style="max-width:220px;height:auto;margin-bottom:15px;" />';
    }

    $phone_line = $hoa_phone !== '' ? ' | Phone: ' . $hoa_phone : '';
    $address_line = $hoa_address !== '' ? ', ' . $hoa_address : '';

    return '<!DOCTYPE html>
<html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:0;background:#f4f4f4;font-family:Arial,Helvetica,sans-serif;line-height:1.6;color:#333;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f4;padding:20px 0;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.08);">
  <tr><td align="center" style="padding:30px 30px 15px;background:#fff;border-bottom:3px solid #2e7d32;">' . $logo_html . '</td></tr>
  <tr><td style="padding:25px 30px 5px;"><h1 style="margin:0;font-size:22px;color:#1a1a1a;border-bottom:1px solid #e0e0e0;padding-bottom:12px;">' . htmlspecialchars($title, ENT_QUOTES) . '</h1></td></tr>
  <tr><td style="padding:15px 30px 30px;font-size:15px;color:#333;line-height:1.7;">' . $body_content . '</td></tr>
  <tr><td style="background:#f8f8f8;padding:20px 30px;border-top:1px solid #e0e0e0;text-align:center;">
    <p style="margin:0 0 5px;font-size:13px;color:#555;font-weight:bold;">Have questions? Contact us:</p>
    <p style="margin:0;font-size:12px;color:#666;">Email: <a href="mailto:' . $smtp_user . '" style="color:#2e7d32;text-decoration:none;">' . $smtp_user . '</a>' . $phone_line . '</p>
    <p style="margin:8px 0 0;font-size:12px;color:#666;">' . $company_name . $address_line . '</p>
  </td></tr>
  <tr><td style="padding:15px 30px;background:#fff3e0;border-top:1px solid #ffe0b2;">
    <p style="margin:0;font-size:10px;color:#8d6e63;line-height:1.5;text-align:center;"><strong>Disclaimer:</strong> This is an automated message from the ' . $company_name . ' Management System. This email and any attachments are intended solely for the use of the individual or entity to whom they are addressed. If you have received this email in error, please notify the sender immediately and delete this message. Unauthorized use, disclosure, or copying is strictly prohibited.</p>
  </td></tr>
</table>
</td></tr>
</table>
</body></html>';
}

// ═══════════════════════════════════════════════════════════════════════════
// SMTP SEND WITH FALLBACK
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Send an email, falling back through multiple port/security combinations.
 *
 * Attempt order:
 *   1. Configured settings (from DB)
 *   2. TLS on port 587
 *   3. SSL on port 465
 *   4. PHP mail() as last resort
 *
 * @throws \Exception with the last error if all attempts fail
 */
function send_mail_with_fallback(PHPMailer $mail, array $settings): bool {
    $host = $settings['smtp_host'] ?? '';
    $user = $settings['smtp_user'] ?? '';
    $pass = $settings['smtp_pass'] ?? '';

    $profiles = [
        [$settings['smtp_secure'] ?? 'tls', (int)($settings['smtp_port'] ?? 587)],
        ['tls', 587],
        ['ssl', 465],
    ];

    // Deduplicate
    $seen = [];
    $profiles = array_filter($profiles, function (array $p) use (&$seen): bool {
        $key = $p[0] . ':' . $p[1];
        if (isset($seen[$key])) {
            return false;
        }
        $seen[$key] = true;
        return true;
    });

    // Save original recipients before retry loop
    $original_to = $mail->getToAddresses();

    $last_error = '';
    foreach ($profiles as [$secure, $port]) {
        try {
            $mail->isSMTP();
            $mail->Host       = $host;
            $mail->SMTPAuth   = true;
            $mail->Username   = $user;
            $mail->Password   = $pass;
            $mail->SMTPSecure = $secure;
            $mail->Port       = $port;
            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true,
                ],
            ];
            $mail->send();
            return true;
        } catch (\Exception $e) {
            $last_error = "[{$secure}:{$port}] " . $e->getMessage();
            error_log("smtp_fallback {$secure}:{$port} failed: " . $e->getMessage());
            $mail->clearAddresses();
            foreach ($original_to as [$addr, $name]) {
                try {
                    $mail->addAddress($addr, $name);
                } catch (\Exception $ignore) {
                }
            }
        }
    }

    // Last resort: PHP mail()
    try {
        $mail->isMail();
        $mail->send();
        error_log('smtp_fallback: sent via PHP mail() after SMTP failure');
        return true;
    } catch (\Exception $e) {
        $last_error .= ' | mail(): ' . $e->getMessage();
    }

    throw new \Exception('All email delivery methods failed. Last error: ' . $last_error);
}

// ═══════════════════════════════════════════════════════════════════════════
// PLATFORM SMTP FALLBACK
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Resolve the SMTP settings a tenant should actually send mail through.
 *
 * If the tenant has configured their own smtp_host/smtp_user/smtp_pass, those
 * are returned unchanged. Otherwise, falls back to the platform's own shared
 * SMTP account (the same one hoaph.site uses for its own transactional mail,
 * read from `/etc/hoaph-saas/config.php` — already proven reachable from
 * tenant-app request context by app/php/tenant_resolver.php's subscription
 * check) so tenant-side email (password resets, reminders, SOA delivery)
 * keeps working instead of silently failing when a tenant skips SMTP setup.
 *
 * Deliberately self-contained (queries `settings` directly rather than calling
 * get_all_settings()/get_setting()) so it can be safely required from entry
 * points that don't load database.php — e.g. portal_api.php and guard_api.php
 * each define their own local get_setting() with a different signature, and
 * requiring database.php there would fatal on redeclaration.
 *
 * The returned array is meant to be merged over the caller's settings array:
 *   $settings = array_merge($settings, get_effective_smtp_settings($pdo));
 *
 * @return array{smtp_host:string, smtp_port:string, smtp_secure:string,
 *               smtp_user:string, smtp_pass:string, using_platform_fallback:bool}
 */
function get_effective_smtp_settings(PDO $pdo): array {
    $stmt = $pdo->prepare(
        "SELECT setting_key, setting_value FROM settings
         WHERE setting_key IN ('smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass')"
    );
    $stmt->execute();
    $own = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $has_own = !empty($own['smtp_host']) && !empty($own['smtp_user']) && !empty($own['smtp_pass'])
        && !hoaph_smtp_is_placeholder($own);
    if ($has_own) {
        return [
            'smtp_host'               => $own['smtp_host'],
            'smtp_port'                => $own['smtp_port'] ?? '587',
            'smtp_secure'              => $own['smtp_secure'] ?? 'tls',
            'smtp_user'                => $own['smtp_user'],
            'smtp_pass'                => $own['smtp_pass'],
            'using_platform_fallback'  => false,
        ];
    }

    $cfg = is_file('/etc/hoaph-saas/config.php') ? include '/etc/hoaph-saas/config.php' : null;
    if (!is_array($cfg) || empty($cfg['smtp_host']) || empty($cfg['smtp_user']) || empty($cfg['smtp_pass'])) {
        // Nothing to fall back to either — return the (still-empty) tenant
        // settings so existing empty() guards at call sites behave as before.
        return [
            'smtp_host'               => $own['smtp_host'] ?? '',
            'smtp_port'                => $own['smtp_port'] ?? '587',
            'smtp_secure'              => $own['smtp_secure'] ?? 'tls',
            'smtp_user'                => $own['smtp_user'] ?? '',
            'smtp_pass'                => $own['smtp_pass'] ?? '',
            'using_platform_fallback'  => false,
        ];
    }

    return [
        'smtp_host'               => $cfg['smtp_host'],
        'smtp_port'                => (string)($cfg['smtp_port'] ?? '587'),
        'smtp_secure'              => $cfg['smtp_secure'] ?? 'tls',
        'smtp_user'                => $cfg['smtp_user'],
        'smtp_pass'                => $cfg['smtp_pass'],
        'using_platform_fallback'  => true,
    ];
}

/**
 * True when the tenant's SMTP settings are the demo seed or other placeholder values, so they are not a real
 * mail server and must never be treated as the tenant's own.
 */
function hoaph_smtp_is_placeholder(array $smtp): bool {
    $host = strtolower(trim((string) ($smtp['smtp_host'] ?? '')));
    $user = strtolower(trim((string) ($smtp['smtp_user'] ?? '')));
    $pass = (string) ($smtp['smtp_pass'] ?? '');
    return (bool) preg_match('/(^|\.)example\.(com|org|net|test)$/', $host)
        || (bool) preg_match('/@example\.(com|org|net|test)$/', $user)
        || $pass === 'demo_placeholder';
}

// ═══════════════════════════════════════════════════════════════════════════
// NOTIFICATION HELPERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Send a notification email to a property owner.
 *
 * @param array $context  Must contain 'property_id' or 'owner_id'
 */
function send_notification_email(PDO $pdo, string $subject, string $message, array $context = []): bool {
    if (!ensure_phpmailer()) {
        return false;
    }

    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host']) || empty($settings['smtp_user']) || empty($settings['smtp_pass'])) {
        return false;
    }

    $email = null;
    $recipient_name = '';

    $direct_email = trim((string)($context['email'] ?? ''));
    if ($direct_email !== '' && filter_var($direct_email, FILTER_VALIDATE_EMAIL)) {
        $email = $direct_email;
        $recipient_name = trim((string)($context['name'] ?? $context['recipient_name'] ?? ''));
    } elseif (!empty($context['property_id'])) {
        $stmt = $pdo->prepare(
            "SELECT o.email, o.first_name, o.last_name
             FROM properties p JOIN owners o ON p.owner_id = o.id
             WHERE p.id = ?"
        );
        $stmt->execute([(int)$context['property_id']]);
        $row = $stmt->fetch();
        if ($row && !empty($row['email'])) {
            $email = $row['email'];
            $recipient_name = trim($row['first_name'] . ' ' . $row['last_name']);
        }
    } elseif (!empty($context['owner_id'])) {
        $stmt = $pdo->prepare("SELECT email, first_name, last_name FROM owners WHERE id = ?");
        $stmt->execute([(int)$context['owner_id']]);
        $row = $stmt->fetch();
        if ($row && !empty($row['email'])) {
            $email = $row['email'];
            $recipient_name = trim($row['first_name'] . ' ' . $row['last_name']);
        }
    }

    if (empty($email)) {
        return false;
    }

    if (!ensure_phpmailer()) {
        return false;
    }

    try {
        $mail = new PHPMailer(true);
        $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? 'HOA Admin');
        $mail->addAddress($email, $recipient_name);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = get_email_template($subject, $message, $settings);
        send_mail_with_fallback($mail, $settings);
        return true;
    } catch (\Exception $e) {
        error_log('send_notification_email failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Send a concern/ticket update email to the homeowner.
 *
 * @param string $event  'status_changed' | 'admin_replied'
 * @param array  $extra  Event data
 */
function notify_concern_update(PDO $pdo, int $concern_id, string $event, array $extra = []): void {
    try {
        if (!ensure_phpmailer()) {
            return;
        }

        $stmt = $pdo->prepare("
            SELECT c.ticket_number, c.title,
                   ha.email AS portal_email, ha.display_name, ha.username,
                   o.email  AS owner_email,  o.first_name,   o.last_name
            FROM concerns c
            LEFT JOIN properties p          ON c.property_id = p.id
            LEFT JOIN owners o              ON p.owner_id     = o.id
            LEFT JOIN homeowner_accounts ha ON ha.property_id = c.property_id
                                           AND ha.status      = 'active'
                                           AND ha.account_type = 'owner'
            WHERE c.id = ?
            LIMIT 1
        ");
        $stmt->execute([$concern_id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $email = $row['portal_email'] ?: ($row['owner_email'] ?? '');
        if ($email === '') {
            return;
        }

        $settings = get_all_settings($pdo);
        $settings = array_merge($settings, get_effective_smtp_settings($pdo));
        if (empty($settings['smtp_host']) || empty($settings['smtp_user']) || empty($settings['smtp_pass'])) {
            return;
        }

        $name = $row['display_name']
             ?: ($row['username']
             ?: trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))
             ?: 'Homeowner');

        $hoa_name     = htmlspecialchars($settings['company_name'] ?? 'HOA', ENT_QUOTES);
        $ticket_num   = htmlspecialchars($row['ticket_number'] ?? '', ENT_QUOTES);
        $ticket_title = htmlspecialchars($row['title'] ?? '', ENT_QUOTES);
        $portal_url   = tenant_portal_url($pdo);

        if ($event === 'status_changed') {
            $status_label = ucwords(str_replace('_', ' ', $extra['status'] ?? ''));
            $notes_html   = !empty($extra['notes'])
                ? '<p style="margin:.5rem 0;"><strong>Admin Notes:</strong> '
                  . nl2br(htmlspecialchars($extra['notes'], ENT_QUOTES)) . '</p>'
                : '';

            $subject = "[{$hoa_name}] Ticket {$ticket_num} — Status Updated: {$status_label}";
            $body = '<p>Dear <strong>' . htmlspecialchars($name, ENT_QUOTES) . '</strong>,</p>'
                  . '<p>Your concern ticket has been updated by the HOA.</p>'
                  . '<table style="border-collapse:collapse;width:100%;max-width:420px;margin:.75rem 0;font-size:.875rem;">'
                  . '<tr><td style="padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;width:35%;">Ticket #</td><td style="padding:.4rem .75rem;border:1px solid #e2e8f0;">' . $ticket_num . '</td></tr>'
                  . '<tr><td style="padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;">Subject</td><td style="padding:.4rem .75rem;border:1px solid #e2e8f0;">' . $ticket_title . '</td></tr>'
                  . '<tr><td style="padding:.4rem .75rem;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;">New Status</td><td style="padding:.4rem .75rem;border:1px solid #e2e8f0;"><strong style="color:#1a7f64;">' . $status_label . '</strong></td></tr>'
                  . '</table>'
                  . $notes_html
                  . '<p>Log in to your <a href="' . $portal_url . '" style="color:#6366f1;font-weight:600;">Homeowner Portal</a> to view the full timeline.</p>';
        } elseif ($event === 'admin_replied') {
            $comment_html = nl2br(htmlspecialchars($extra['comment'] ?? '', ENT_QUOTES));
            $author_name  = htmlspecialchars($extra['author'] ?? 'HOA Staff', ENT_QUOTES);

            $subject = "[{$hoa_name}] New Reply on Ticket {$ticket_num}";
            $body = '<p>Dear <strong>' . htmlspecialchars($name, ENT_QUOTES) . '</strong>,</p>'
                  . '<p>A new reply has been posted on your concern ticket <strong>' . $ticket_num . '</strong>.</p>'
                  . '<div style="border-left:4px solid #6366f1;margin:1rem 0;padding:.75rem 1rem;background:#f8fafc;border-radius:0 .5rem .5rem 0;">'
                  . '<p style="margin:0 0 .25rem;font-size:.8rem;color:#64748b;"><strong>' . $author_name . '</strong> replied:</p>'
                  . '<p style="margin:.25rem 0 0;color:#374151;">' . $comment_html . '</p></div>'
                  . '<p>Log in to your <a href="' . $portal_url . '" style="color:#6366f1;font-weight:600;">Homeowner Portal</a> to reply.</p>';
        } else {
            return;
        }

        $mail = new PHPMailer(true);
        $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? 'HOA Admin');
        $mail->addAddress($email, $name);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = get_email_template($subject, $body, $settings);
        send_mail_with_fallback($mail, $settings);
    } catch (\Exception $e) {
        error_log('notify_concern_update failed: ' . $e->getMessage());
    }
}

/**
 * Google Sheets sync stub — no-op. Kept so call sites don't break.
 */
function gsheets_queue_sync(PDO $pdo, int $user_id, string $table, ?int $id, string $op = 'insert'): void {
}

/**
 * Firestore sync stubs — disabled.
 */
function fs_write(PDO $pdo, string $table, int $id): void {
}

function fs_delete(PDO $pdo, string $collection, string $doc_id): void {
}
