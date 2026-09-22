<?php
declare(strict_types=1);

/**
 * Portal Notifier — homeowner email notification dispatcher.
 *
 * Delivers transactional email to homeowner portal accounts that have not
 * opted out of the matching notification category. Failures are swallowed
 * so callers are never blocked.
 *
 * Usage:
 *   notify_homeowner($pdo, $property_id, 'notify_payments',
 *       'Payment Received',
 *       '<p>We have recorded your payment...</p>');
 *
 *   notify_all_homeowners($pdo, 'notify_announcements', $subject, $bodyHtml);
 */

if (!function_exists('notify_homeowner')) {

    /**
     * Allowed notification preference keys (homeowner_accounts columns).
     *
     * @return list<string>
     */
    function _notify_allowed_keys(): array
    {
        return [
            'notify_login',
            'notify_announcements',
            'notify_events',
            'notify_payments',
            'notify_bookings',
            'notify_stickers',
            'notify_concerns',
            'notify_invoices',
            'notify_construction',
            'notify_bond_refunds',
            'notify_discounts',
            'notify_property_transfer',
        ];
    }

    /**
     * Load tenant settings for SMTP / branding.
     *
     * @return array<string, string>
     */
    function _notify_load_settings(PDO $pdo): array
    {
        if (function_exists('get_all_settings')) {
            return get_all_settings($pdo);
        }
        try {
            $rows = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
            return is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Wrap a notification body in the standard HOA email template.
     */
    function _notify_wrap(PDO $pdo, string $subject, string $bodyHtml, array $settings): string
    {
        if (function_exists('get_email_template')) {
            return get_email_template($subject, $bodyHtml, $settings);
        }
        $hoaName = htmlspecialchars((string)($settings['company_name'] ?? 'HOA'), ENT_QUOTES);
        $portal  = function_exists('tenant_portal_url')
            ? htmlspecialchars(rtrim(tenant_portal_url($pdo), '/') . '/', ENT_QUOTES)
            : '#';
        return "<div style='font-family:system-ui,sans-serif;max-width:560px;margin:0 auto;padding:1rem;'>"
             . "<h2 style='color:#0d6efd;margin:0 0 1rem;'>{$hoaName}</h2>"
             . $bodyHtml
             . "<hr style='border:none;border-top:1px solid #e2e8f0;margin:1.5rem 0;'>"
             . "<p style='font-size:.7rem;color:#94a3b8;'>You received this email because of your notification preferences. "
             . "Manage them anytime in your <a href='{$portal}' style='color:#0d6efd;'>Homeowner Portal → Settings → Notifications</a>.</p>"
             . '</div>';
    }

    /**
     * Log a notification attempt (best-effort; swallow errors).
     */
    function _notify_log(
        PDO $pdo,
        ?int $accountId,
        ?int $propertyId,
        string $prefKey,
        string $email,
        string $subject,
        string $status,
        ?string $errorText = null
    ): void {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO notification_log
                (account_id, property_id, pref_key, email, subject, status, error_text)
                VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $accountId,
                $propertyId,
                $prefKey,
                $email,
                mb_substr($subject, 0, 250),
                $status,
                $errorText !== null ? mb_substr($errorText, 0, 490) : null,
            ]);
        } catch (\Throwable $e) {
            error_log('notification_log insert failed: ' . $e->getMessage());
        }
    }

    /**
     * Send a transactional email to active portal accounts for a property.
     *
     * @return int Count of emails actually dispatched
     */
    function notify_homeowner(
        PDO $pdo,
        int $propertyId,
        string $prefKey,
        string $subject,
        string $bodyHtml
    ): int {
        if (!in_array($prefKey, _notify_allowed_keys(), true)) {
            error_log("notify_homeowner: invalid pref_key '{$prefKey}'");
            return 0;
        }
        if ($propertyId <= 0) {
            return 0;
        }

        $sent = 0;

        try {
            // Resolve consolidated lots: notify the primary lot's accounts
            try {
                $consol = $pdo->prepare('SELECT consolidated_with_id FROM properties WHERE id = ?');
                $consol->execute([$propertyId]);
                $primaryId = (int)($consol->fetchColumn() ?: 0);
                if ($primaryId > 0) {
                    $propertyId = $primaryId;
                }
            } catch (\Throwable $e) {
                // Column may be missing on older schemas; ignore
            }

            $stmt = $pdo->prepare(
                "SELECT id, username, email, display_name, account_type, {$prefKey} AS pref_value
                 FROM homeowner_accounts
                 WHERE property_id = ? AND status = 'active'"
            );
            $stmt->execute([$propertyId]);
            $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $settings  = _notify_load_settings($pdo);
            $smtpReady = !empty($settings['smtp_host'])
                && !empty($settings['smtp_user'])
                && !empty($settings['smtp_pass']);

            $deliveredEmails = [];

            foreach ($accounts as $acct) {
                $email = trim((string)($acct['email'] ?? ''));
                $name  = (string)($acct['display_name'] ?: $acct['username'] ?: 'Homeowner');

                if ((int)$acct['pref_value'] === 0) {
                    _notify_log($pdo, (int)$acct['id'], $propertyId, $prefKey, $email ?: '(none)', $subject, 'skipped_optout');
                    continue;
                }
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    _notify_log($pdo, (int)$acct['id'], $propertyId, $prefKey, '(none)', $subject, 'no_email');
                    continue;
                }
                $emailKey = strtolower($email);
                if (isset($deliveredEmails[$emailKey])) {
                    continue;
                }

                if (!$smtpReady) {
                    _notify_log($pdo, (int)$acct['id'], $propertyId, $prefKey, $email, $subject, 'smtp_failed', 'SMTP not configured');
                    continue;
                }

                $ok = _notify_send_one($pdo, $email, $name, $subject, $bodyHtml, $settings);
                $deliveredEmails[$emailKey] = true;
                _notify_log(
                    $pdo,
                    (int)$acct['id'],
                    $propertyId,
                    $prefKey,
                    $email,
                    $subject,
                    $ok === true ? 'sent' : 'smtp_failed',
                    is_string($ok) ? $ok : null
                );
                if ($ok === true) {
                    $sent++;
                }
            }

            // Fallback: owner record email if no portal account was delivered
            if (empty($accounts) || ($sent === 0 && empty($deliveredEmails))) {
                $ownerStmt = $pdo->prepare(
                    'SELECT o.email, o.first_name, o.last_name
                     FROM properties p JOIN owners o ON p.owner_id = o.id
                     WHERE p.id = ? LIMIT 1'
                );
                $ownerStmt->execute([$propertyId]);
                $owner = $ownerStmt->fetch(PDO::FETCH_ASSOC);
                if ($owner && !empty($owner['email']) && filter_var($owner['email'], FILTER_VALIDATE_EMAIL)) {
                    $email = (string)$owner['email'];
                    $emailKey = strtolower($email);
                    if (!isset($deliveredEmails[$emailKey])) {
                        $name = trim(($owner['first_name'] ?? '') . ' ' . ($owner['last_name'] ?? '')) ?: 'Homeowner';
                        if ($smtpReady) {
                            $ok = _notify_send_one($pdo, $email, $name, $subject, $bodyHtml, $settings);
                            _notify_log(
                                $pdo,
                                null,
                                $propertyId,
                                $prefKey,
                                $email,
                                $subject,
                                $ok === true ? 'sent' : 'smtp_failed',
                                is_string($ok) ? $ok : null
                            );
                            if ($ok === true) {
                                $sent++;
                            }
                        } else {
                            _notify_log($pdo, null, $propertyId, $prefKey, $email, $subject, 'smtp_failed', 'SMTP not configured');
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('notify_homeowner failed for property ' . $propertyId . ': ' . $e->getMessage());
            _notify_log($pdo, null, $propertyId, $prefKey, '(error)', $subject, 'error', $e->getMessage());
        }

        return $sent;
    }

    /**
     * Broadcast to all active portal accounts that have not opted out.
     *
     * @return int Count of emails actually dispatched
     */
    function notify_all_homeowners(PDO $pdo, string $prefKey, string $subject, string $bodyHtml): int
    {
        if (!in_array($prefKey, _notify_allowed_keys(), true)) {
            error_log("notify_all_homeowners: invalid pref_key '{$prefKey}'");
            return 0;
        }

        $sent = 0;
        try {
            $settings  = _notify_load_settings($pdo);
            $smtpReady = !empty($settings['smtp_host'])
                && !empty($settings['smtp_user'])
                && !empty($settings['smtp_pass']);
            if (!$smtpReady) {
                error_log("notify_all_homeowners: SMTP not configured, skipping {$prefKey}");
                return 0;
            }

            $stmt = $pdo->prepare(
                "SELECT id, property_id, username, email, display_name
                 FROM homeowner_accounts
                 WHERE status = 'active' AND {$prefKey} = 1 AND email IS NOT NULL AND email != ''"
            );
            $stmt->execute();

            $deliveredEmails = [];
            while ($acct = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $email = trim((string)$acct['email']);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $emailKey = strtolower($email);
                if (isset($deliveredEmails[$emailKey])) {
                    continue;
                }
                $deliveredEmails[$emailKey] = true;

                $name = (string)($acct['display_name'] ?: $acct['username'] ?: 'Homeowner');
                $ok = _notify_send_one($pdo, $email, $name, $subject, $bodyHtml, $settings);
                _notify_log(
                    $pdo,
                    (int)$acct['id'],
                    (int)$acct['property_id'],
                    $prefKey,
                    $email,
                    $subject,
                    $ok === true ? 'sent' : 'smtp_failed',
                    is_string($ok) ? $ok : null
                );
                if ($ok === true) {
                    $sent++;
                }
            }
        } catch (\Throwable $e) {
            error_log('notify_all_homeowners failed: ' . $e->getMessage());
        }

        return $sent;
    }

    /**
     * Send one email via PHPMailer with fallback chain.
     *
     * @return true|string True on success, error string on failure
     */
    function _notify_send_one(
        PDO $pdo,
        string $toEmail,
        string $toName,
        string $subject,
        string $bodyHtml,
        array $settings
    ) {
        if (function_exists('ensure_phpmailer') && !ensure_phpmailer()) {
            return 'PHPMailer library not loaded';
        }
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            return 'PHPMailer library not loaded';
        }
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->setFrom(
                (string)($settings['smtp_user'] ?? ''),
                (string)($settings['company_name'] ?? 'HOA')
            );
            $mail->addAddress($toEmail, $toName);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = _notify_wrap($pdo, $subject, $bodyHtml, $settings);
            if (function_exists('send_mail_with_fallback')) {
                send_mail_with_fallback($mail, $settings);
            } else {
                $mail->isSMTP();
                $mail->Host       = (string)($settings['smtp_host'] ?? '');
                $mail->SMTPAuth   = true;
                $mail->Username   = (string)($settings['smtp_user'] ?? '');
                $mail->Password   = (string)($settings['smtp_pass'] ?? '');
                $mail->SMTPSecure = (string)($settings['smtp_secure'] ?? 'tls');
                $mail->Port       = (int)($settings['smtp_port'] ?? 587);
                $mail->send();
            }
            return true;
        } catch (\Throwable $e) {
            error_log("_notify_send_one to {$toEmail} failed: " . $e->getMessage());
            return $e->getMessage();
        }
    }
}
