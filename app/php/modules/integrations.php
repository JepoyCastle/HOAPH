<?php
declare(strict_types=1);

/**
 * Integrations / API-Keys module.
 *
 * Provides a secure, superadmin-only store for third-party credentials
 * (PayMongo, SMTP, and any future provider). Secrets are encrypted at rest
 * with libsodium and are NEVER returned to the browser or exposed via
 * get_settings — the frontend only ever receives a masked status.
 *
 * Storage backends:
 *   - 'credentials' : dedicated integration_credentials table (encrypted).
 *   - 'settings'    : legacy settings key/value table (used by SMTP so that
 *                     email.php keeps reading the same keys it always has).
 */

// ═══════════════════════════════════════════════════════════════════════════
// ENCRYPTION HELPERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Absolute path to the encryption key file (outside version control).
 */
function integration_key_path(): string
{
    return __DIR__ . '/../.integration.key';
}

/**
 * Load (or lazily create) the 32-byte secretbox key.
 *
 * @throws RuntimeException if libsodium is unavailable or the key cannot be
 *         created/read.
 */
function integration_key(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }

    if (!function_exists('sodium_crypto_secretbox')) {
        throw new \RuntimeException('libsodium extension is required for integration encryption.');
    }

    $path = integration_key_path();
    if (is_file($path)) {
        $raw = file_get_contents($path);
        if ($raw !== false && strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $key = $raw;
        }
        // A corrupt/short key file is unrecoverable — refuse rather than
        // silently minting a new key that would orphan existing ciphertext.
        throw new \RuntimeException('Integration key file is invalid. Restore it from backup.');
    }

    $new = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    if (file_put_contents($path, $new, LOCK_EX) === false) {
        throw new \RuntimeException('Could not write integration key file.');
    }
    @chmod($path, 0600);
    return $key = $new;
}

/**
 * Encrypt a plaintext string. Returns base64(nonce . ciphertext).
 */
function integration_encrypt(string $plain): string
{
    $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($plain, $nonce, integration_key());
    return base64_encode($nonce . $cipher);
}

/**
 * Decrypt a base64(nonce . ciphertext) blob. Returns null on any failure
 * (fail closed — never throws to the caller).
 */
function integration_decrypt(string $blob): ?string
{
    try {
        $decoded = base64_decode($blob, true);
        if ($decoded === false || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce  = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain  = sodium_crypto_secretbox_open($cipher, $nonce, integration_key());
        return $plain === false ? null : $plain;
    } catch (\Throwable $e) {
        return null;
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// SCHEMA
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Ensure the integration_credentials table exists (migration 042 — no runtime DDL).
 */
function ensure_integration_credentials_table(PDO $pdo): bool
{
    static $ok = null;
    if ($ok === true) {
        return true;
    }
    try {
        $pdo->query('SELECT 1 FROM integration_credentials LIMIT 1');
        $ok = true;
    } catch (\PDOException $e) {
        $ok = false;
        error_log('ensure_integration_credentials_table: missing, apply migrations/042_runtime_ddl_tables.sql');
    }
    return $ok === true;
}

// ═══════════════════════════════════════════════════════════════════════════
// PROVIDER REGISTRY  (single source of truth for validation + UI)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * @return array<string, array<string, mixed>>
 */
function integration_registry(): array
{
    return [
        'paymongo' => [
            'label'       => 'PayMongo',
            'description' => 'Philippine payment gateway. Stores the keys used to accept online dues payments.',
            'icon'        => 'credit-card-2-front',
            'docs_url'    => 'https://developers.paymongo.com/docs/api-keys',
            'store'       => 'credentials',
            'has_mode'    => true,
            'testable'    => true,
            'fields'      => [
                'public_key'     => ['label' => 'Public Key',              'secret' => false, 'placeholder' => 'pk_test_...', 'required' => true],
                'secret_key'     => ['label' => 'Secret Key',              'secret' => true,  'placeholder' => 'sk_test_...', 'required' => true],
                'webhook_secret' => ['label' => 'Webhook Signing Secret',  'secret' => true,  'placeholder' => 'whsk_...', 'optional' => true],
            ],
        ],
        'smtp' => [
            'label'       => 'Email (SMTP)',
            'description' => 'Outgoing mail server used for SOA, reminders and notifications.',
            'icon'        => 'envelope-at',
            'docs_url'    => '',
            'store'       => 'settings',
            'has_mode'    => false,
            'testable'    => true,
            'fields'      => [
                'smtp_host'   => ['label' => 'SMTP Host', 'secret' => false, 'placeholder' => 'smtp.gmail.com'],
                'smtp_port'   => ['label' => 'Port',      'secret' => false, 'placeholder' => '587'],
                'smtp_secure' => ['label' => 'Encryption', 'secret' => false, 'type' => 'select', 'options' => ['tls', 'ssl', 'none']],
                'smtp_user'   => ['label' => 'Username',  'secret' => false, 'placeholder' => 'you@example.com'],
                'smtp_pass'   => ['label' => 'Password',  'secret' => true],
            ],
        ],
    ];
}

// ═══════════════════════════════════════════════════════════════════════════
// LOW-LEVEL STORE HELPERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Upsert a single credential value into integration_credentials.
 */
function integration_store_value(PDO $pdo, string $provider, string $key, string $env, string $value, bool $secret, int $user_id): void
{
    $stored  = $secret ? integration_encrypt($value) : $value;
    $last4   = $secret ? substr($value, -4) : null;
    $pdo->prepare(
        "INSERT INTO integration_credentials (provider, key_name, environment, value_encrypted, is_encrypted, last4, updated_by, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE value_encrypted = VALUES(value_encrypted), is_encrypted = VALUES(is_encrypted),
                                 last4 = VALUES(last4), updated_by = VALUES(updated_by), updated_at = NOW()"
    )->execute([$provider, $key, $env, $stored, $secret ? 1 : 0, $last4, $user_id]);
}

/**
 * Read and (if needed) decrypt a stored credential value. Null if absent.
 */
function integration_read_value(PDO $pdo, string $provider, string $key, string $env): ?string
{
    try {
    $stmt = $pdo->prepare(
        "SELECT value_encrypted, is_encrypted FROM integration_credentials
         WHERE provider = ? AND key_name = ? AND environment = ? LIMIT 1"
    );
    $stmt->execute([$provider, $key, $env]);
    } catch (\PDOException $e) {
        if (str_contains($e->getMessage(), 'integration_credentials')) {
            return null;
        }
        throw $e;
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['value_encrypted'] === null) {
        return null;
    }
    if ((int)$row['is_encrypted'] === 1) {
        return integration_decrypt((string)$row['value_encrypted']);
    }
    return (string)$row['value_encrypted'];
}

/**
 * Metadata for a stored credential (never the value).
 *
 * @return array{is_set: bool, last4: ?string, updated_at: ?string}
 */
function integration_value_meta(PDO $pdo, string $provider, string $key, string $env): array
{
    try {
    $stmt = $pdo->prepare(
        "SELECT value_encrypted, last4, updated_at FROM integration_credentials
         WHERE provider = ? AND key_name = ? AND environment = ? LIMIT 1"
    );
    $stmt->execute([$provider, $key, $env]);
    } catch (\PDOException $e) {
        if (str_contains($e->getMessage(), 'integration_credentials')) {
            return ['is_set' => false, 'last4' => null, 'updated_at' => null];
        }
        throw $e;
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['value_encrypted'] === null || $row['value_encrypted'] === '') {
        return ['is_set' => false, 'last4' => null, 'updated_at' => null];
    }
    return ['is_set' => true, 'last4' => $row['last4'] ?? null, 'updated_at' => $row['updated_at'] ?? null];
}

/** Read the active mode (test/live) for a provider. */
function integration_get_mode(PDO $pdo, string $provider): string
{
    $mode = integration_read_value($pdo, $provider, '__mode', '');
    return in_array($mode, ['test', 'live'], true) ? $mode : 'test';
}

/** Read the last test result JSON for a provider+env. */
function integration_get_test_status(PDO $pdo, string $provider, string $env): array
{
    $raw = integration_read_value($pdo, $provider, '__test', $env);
    if (!$raw) {
        return ['ok' => null, 'at' => null, 'message' => null];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded)
        ? ['ok' => $decoded['ok'] ?? null, 'at' => $decoded['at'] ?? null, 'message' => $decoded['message'] ?? null]
        : ['ok' => null, 'at' => null, 'message' => null];
}

/** Persist the last test result. */
function integration_set_test_status(PDO $pdo, string $provider, string $env, bool $ok, string $message, int $user_id): void
{
    $payload = json_encode(['ok' => $ok, 'at' => date('Y-m-d H:i:s'), 'message' => mb_substr($message, 0, 200)]);
    integration_store_value($pdo, $provider, '__test', $env, (string)$payload, false, $user_id);
}

/** Detect the masked placeholder the UI sends back for untouched secrets. */
function integration_is_masked(string $value): bool
{
    return $value === '' || str_starts_with($value, '••') || str_starts_with($value, "\u{2022}\u{2022}");
}

// ═══════════════════════════════════════════════════════════════════════════
// HANDLERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Return the provider registry with masked per-field status. No secrets.
 *
 * @return array{status: string, providers: list<array<string,mixed>>}
 */
function handle_get_integrations(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }
    ensure_integration_credentials_table($pdo);

    $settings  = get_all_settings($pdo);
    $providers = [];

    foreach (integration_registry() as $pkey => $def) {
        $mode = $def['has_mode'] ? integration_get_mode($pdo, $pkey) : '';
        $env  = $def['has_mode'] ? $mode : '';

        $fields = [];
        foreach ($def['fields'] as $fname => $fdef) {
            $secret = (bool)($fdef['secret'] ?? false);
            $entry  = [
                'name'        => $fname,
                'label'       => $fdef['label'] ?? $fname,
                'secret'      => $secret,
                'optional'    => (bool)($fdef['optional'] ?? false),
                'required'    => (bool)($fdef['required'] ?? false),
                'placeholder' => $fdef['placeholder'] ?? '',
                'type'        => $fdef['type'] ?? 'text',
                'options'     => $fdef['options'] ?? null,
            ];

            if (($def['store'] ?? 'credentials') === 'settings') {
                // Legacy settings-backed field (SMTP). Non-secret values are safe
                // to echo so the form can pre-fill them; the password is not.
                $val = $settings[$fname] ?? '';
                if ($secret) {
                    $entry['is_set'] = ($val !== '' && $val !== null);
                    $entry['last4'] = null;
                    $entry['value'] = '';
                } else {
                    $entry['is_set'] = ($val !== '' && $val !== null);
                    $entry['value'] = (string)$val;
                }
            } else {
                $meta = integration_value_meta($pdo, $pkey, $fname, $env);
                $entry['is_set'] = $meta['is_set'];
                $entry['last4']  = $meta['last4'];
                $entry['updated_at'] = $meta['updated_at'];
                // Non-secret credential values (e.g. public_key) can be shown.
                $entry['value'] = $secret ? '' : (integration_read_value($pdo, $pkey, $fname, $env) ?? '');
            }
            $fields[] = $entry;
        }

        $providers[] = [
            'key'         => $pkey,
            'label'       => $def['label'],
            'description' => $def['description'],
            'icon'        => $def['icon'] ?? 'plug',
            'docs_url'    => $def['docs_url'] ?? '',
            'has_mode'    => (bool)$def['has_mode'],
            'mode'        => $mode,
            'testable'    => (bool)($def['testable'] ?? false),
            'fields'      => $fields,
            'test'        => integration_get_test_status($pdo, $pkey, $env),
        ];
    }

    return ['status' => 'success', 'providers' => $providers];
}

/**
 * Save credentials for one provider. Validates against the registry, encrypts
 * secrets, skips masked/blank secret fields, and audit-logs field names only.
 *
 * @return array{status: string, message: string}
 */
function handle_save_integration(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }
    if (!ensure_integration_credentials_table($pdo)) {
        return ['status' => 'error', 'message' => 'Integrations storage is not available yet.'];
    }

    $provider = (string)($data['provider'] ?? '');
    $registry = integration_registry();
    if (!isset($registry[$provider])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Unknown integration provider.'];
    }

    $def    = $registry[$provider];
    $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
    $legacy = ($def['store'] ?? 'credentials') === 'settings';

    // Resolve environment (test/live) for mode-aware providers. The mode is only
    // written once we know the request is not an empty save (see below).
    $env          = '';
    $mode         = '';
    $mode_changed = false;
    if ($def['has_mode']) {
        $previous_mode = integration_get_mode($pdo, $provider);
        $mode = (string)($data['mode'] ?? $previous_mode);
        if (!in_array($mode, ['test', 'live'], true)) {
            $mode = 'test';
        }
        $mode_changed = ($mode !== $previous_mode);
        $env = $mode;
    }

    // Which required fields still have no value once this request is applied?
    $is_stored = static function (string $fname) use ($pdo, $provider, $env, $legacy): bool {
        if ($legacy) {
            $st = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
            $st->execute([$fname]);
            $v = $st->fetchColumn();
            return $v !== false && $v !== null && $v !== '';
        }
        return integration_value_meta($pdo, $provider, $fname, $env)['is_set'];
    };
    $supplied = static function (string $fname) use ($fields): bool {
        $v = $fields[$fname] ?? '';
        return is_string($v) && !integration_is_masked(trim($v));
    };
    $missing = [];
    foreach ($def['fields'] as $fname => $fdef) {
        if (!empty($fdef['required']) && !$supplied($fname) && !$is_stored($fname)) {
            $missing[$fname] = (string)($fdef['label'] ?? $fname);
        }
    }
    $nothing_typed = true;
    foreach ($fields as $fname => $value) {
        if (isset($def['fields'][$fname]) && is_string($value) && !integration_is_masked(trim($value))) {
            $nothing_typed = false;
            break;
        }
    }
    // SMTP-style (settings) providers may blank a field on purpose; credential providers may not.
    if ($nothing_typed && !$mode_changed && !($legacy && $fields)) {
        http_response_code(400);
        $label = $def['label'];
        if ($missing) {
            $env_note = $env !== '' ? " ({$env} mode)" : '';
            return [
                'status'  => 'error',
                'message' => 'Nothing was saved. Enter the ' . implode(' and the ', array_values($missing)) . " for {$label}{$env_note} first.",
                'missing' => array_keys($missing),
            ];
        }
        return ['status' => 'error', 'message' => "Nothing was saved: no new {$label} values were entered. Leave a field blank to keep what is stored.", 'missing' => []];
    }

    if ($def['has_mode']) {
        integration_store_value($pdo, $provider, '__mode', '', $mode, false, $user_id);
    }

    $changed = [];
    foreach ($fields as $fname => $value) {
        if (!isset($def['fields'][$fname])) {
            continue; // reject unknown field names (allowlist)
        }
        $value  = is_string($value) ? trim($value) : '';
        $secret = (bool)($def['fields'][$fname]['secret'] ?? false);

        // Never overwrite a stored secret with the masked placeholder / blank.
        if ($secret && integration_is_masked($value)) {
            continue;
        }
        // A blank credential (for example the public key box) means "leave as is", not "erase".
        if (!$legacy && $value === '') {
            continue;
        }

        if ($legacy) {
            // For non-secret settings fields an empty value is allowed (clears
            // the setting); secret+masked already skipped above.
            $pdo->prepare(
                "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            )->execute([$fname, $value]);
        } else {
            integration_store_value($pdo, $provider, $fname, $env, $value, $secret, $user_id);
        }
        $changed[] = $fname;
    }

    log_action(
        $pdo,
        $user_id,
        'INTEGRATION_UPDATE',
        "Updated {$provider} integration" . ($env ? " ({$env})" : '') . '; fields: ' . (implode(', ', $changed) ?: 'mode only')
    );

    $message = $def['label'] . ' settings saved.';
    if ($missing) {
        $message .= ' Still needed: ' . implode(', ', array_values($missing)) . '.';
    }
    return ['status' => 'success', 'message' => $message, 'missing' => array_keys($missing)];
}

/**
 * Test a provider's stored credentials. Rate-limited, superadmin only.
 *
 * @return array{status: string, message: string, ok?: bool}
 */
function handle_test_integration(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }
    if (!ensure_integration_credentials_table($pdo)) {
        return ['status' => 'error', 'message' => 'Integrations storage is not available yet.'];
    }

    // Rate limit: max 5 tests / 15 min (mirrors handle_test_wizard_smtp).
    $rl = $pdo->prepare(
        "SELECT COUNT(*) FROM audit_log
         WHERE user_id = ? AND action = 'INTEGRATION_TEST'
         AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $rl->execute([$user_id]);
    if ((int)$rl->fetchColumn() >= 5) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many connection tests. Please wait 15 minutes.'];
    }

    $provider = (string)($data['provider'] ?? '');
    $registry = integration_registry();
    if (!isset($registry[$provider]) || empty($registry[$provider]['testable'])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'This integration cannot be tested.'];
    }

    log_action($pdo, $user_id, 'INTEGRATION_TEST', "Tested {$provider} connection.");

    $result = match ($provider) {
        'paymongo' => integration_test_paymongo($pdo, $user_id),
        'smtp'     => integration_test_smtp($pdo, $user_id, (string)($data['test_email'] ?? '')),
        default    => ['ok' => false, 'message' => 'No test available for this provider.'],
    };

    // A failed connection is an expected outcome, not a server error — return
    // HTTP 200 with an `ok` flag so the client shows it inline rather than as
    // an error modal.
    return ['status' => 'success', 'message' => $result['message'], 'ok' => (bool)$result['ok']];
}

// ─────────────────────────────────────────────────────────────────────────────
// Provider-specific verification
// ─────────────────────────────────────────────────────────────────────────────

/**
 * @return array{ok: bool, message: string}
 */
function integration_test_paymongo(PDO $pdo, int $user_id): array
{
    $mode      = integration_get_mode($pdo, 'paymongo');
    $secretKey = integration_read_value($pdo, 'paymongo', 'secret_key', $mode);
    if (!$secretKey) {
        $msg = "No {$mode} secret key stored. Save your PayMongo secret key first.";
        integration_set_test_status($pdo, 'paymongo', $mode, false, $msg, $user_id);
        return ['ok' => false, 'message' => $msg];
    }

    // Fixed host — no user-controlled URL, so no SSRF surface.
    $url  = 'https://api.paymongo.com/v1/webhooks';
    $auth = 'Basic ' . base64_encode($secretKey . ':');

    $httpCode = 0;
    $errText  = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $auth, 'Accept: application/json'],
        ]);
        curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errText  = curl_error($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method'        => 'GET',
            'header'        => "Authorization: {$auth}\r\nAccept: application/json\r\n",
            'timeout'       => 10,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp !== false && isset($http_response_header[0])
            && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
            $httpCode = (int)$m[1];
        }
    }

    if ($httpCode === 200) {
        $msg = "PayMongo {$mode} secret key is valid.";
        integration_set_test_status($pdo, 'paymongo', $mode, true, $msg, $user_id);
        return ['ok' => true, 'message' => $msg];
    }
    if ($httpCode === 401) {
        $msg = "PayMongo rejected the {$mode} secret key (401 Unauthorized). Check the key.";
        integration_set_test_status($pdo, 'paymongo', $mode, false, $msg, $user_id);
        return ['ok' => false, 'message' => $msg];
    }
    $msg = $httpCode > 0
        ? "PayMongo returned HTTP {$httpCode}."
        : ('Could not reach PayMongo' . ($errText ? ": {$errText}" : '. Check the server internet connection.'));
    integration_set_test_status($pdo, 'paymongo', $mode, false, $msg, $user_id);
    return ['ok' => false, 'message' => $msg];
}

/**
 * @return array{ok: bool, message: string}
 */
function integration_test_smtp(PDO $pdo, int $user_id, string $testEmail): array
{
    $settings = get_all_settings($pdo);
    $host     = trim($settings['smtp_host'] ?? '');
    $port     = (int)($settings['smtp_port'] ?? 587);
    $secure   = $settings['smtp_secure'] ?? 'tls';
    $user     = trim($settings['smtp_user'] ?? '');
    $pass     = $settings['smtp_pass'] ?? '';

    if ($host === '' || $user === '' || $pass === '') {
        return ['ok' => false, 'message' => 'SMTP host, username and password must be saved first.'];
    }

    // SSRF protection — block private/reserved IP ranges (same as the wizard).
    $resolved = gethostbyname($host);
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($resolved, FILTER_VALIDATE_IP) && !filter_var($resolved, FILTER_VALIDATE_IP, $flags)) {
        return ['ok' => false, 'message' => 'SMTP host must not resolve to a private or reserved IP address.'];
    }

    if ($testEmail !== '' && !filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message' => 'Invalid test email address.'];
    }

    if (!ensure_phpmailer()) {
        return ['ok' => false, 'message' => 'Email library (PHPMailer) is not available on this server.'];
    }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $user;
        $mail->Password   = $pass;
        $mail->SMTPSecure = $secure === 'none' ? '' : $secure;
        $mail->Port       = $port;
        $mail->Timeout    = 10;

        if ($testEmail !== '') {
            $mail->setFrom($user, $settings['company_name'] ?? 'HOA');
            $mail->addAddress($testEmail);
            $mail->Subject = 'HOA SMTP test email';
            $mail->Body    = 'This is a test message confirming your SMTP settings are working.';
            $mail->send();
            $msg = "Test email sent to {$testEmail}.";
        } else {
            if (!$mail->smtpConnect()) {
                return ['ok' => false, 'message' => 'Could not connect to the SMTP server.'];
            }
            $mail->smtpClose();
            $msg = 'Connected to the SMTP server successfully.';
        }
        integration_set_test_status($pdo, 'smtp', '', true, $msg, $user_id);
        return ['ok' => true, 'message' => $msg];
    } catch (\Throwable $e) {
        $msg = 'SMTP error: ' . $e->getMessage();
        integration_set_test_status($pdo, 'smtp', '', false, $msg, $user_id);
        return ['ok' => false, 'message' => $msg];
    }
}
