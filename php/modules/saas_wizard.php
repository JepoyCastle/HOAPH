<?php
declare(strict_types=1);

/**
 * saas_wizard.php — SaaS-side setup wizard handlers.
 *
 * Runs the setup wizard from the SaaS dashboard (hoaph.site) rather than
 * inside the tenant app. Connects to the tenant database remotely to
 * read/write settings, then marks wizard_completed on saas_tenants.
 *
 * Handlers:
 *   - handle_saas_get_wizard()          GET  — load wizard settings from tenant DB
 *   - handle_saas_save_wizard()         POST — save wizard step data to tenant DB
 *   - handle_saas_test_wizard_smtp()    POST — test in-progress SMTP settings (Step 5)
 *   - handle_saas_launch_hoa()          POST — validate, seed catalog, invite officers/team,
 *                                                mark complete (the only launch path)
 */

// Re-use the same whitelist and validation from the tenant app wizard.
// Duplicated here because SaaS and tenant app are separate codebases on server.

/** Settings keys that the wizard may write (whitelist for security). */
const SAAS_WIZARD_ALLOWED_KEYS = [
    // Step 1: HOA Identity
    'company_name', 'hoa_address', 'hoa_contact_email', 'hoa_contact_phone',
    'tin_id', 'dhsud_registration_number', 'logo', 'logo_url', 'website_title',
    // Step 2: Billing
    'dues_billing_mode', 'pesos_per_sqm', 'flat_rate_amount',
    'soa_cutoff_day', 'esoa_generation_mode',
    'hoa_billing_start_month', 'hoa_billing_start_year',
    'delinquency_unpaid_months_threshold', 'reserve_fund_percentage',
    // Step 3: Penalties
    'penalty_enabled', 'penalty_type', 'penalty_rate', 'penalty_grace_days',
    'penalty_cap_pct', 'penalty_trigger_day', 'penalty_compounding',
    'auto_calculate_late_fees', 'late_fee_percentage', 'late_fee_cap_days',
    // Step 4: Reminders
    'overdue_reminder_enabled', 'overdue_reminder_day',
    'overdue_reminder_frequency', 'enable_collection_tracking',
    // Step 5: SMTP
    'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass',
    // Step 6: Modules & Features
    'enable_membership_fee', 'membership_fee_per_sqm',
    'enable_maintenance_tracking', 'enable_fine_management',
    'enable_tenant_tracking', 'enable_invoices', 'enable_products_catalog',
    'module_properties_enabled', 'module_payments_enabled',
    'module_payment_proofs_enabled', 'module_expenses_enabled',
    'module_budget_enabled', 'module_refunds_enabled',
    'module_bookings_enabled', 'module_violations_enabled',
    'module_concerns_enabled', 'module_construction_permits_enabled',
    'module_invoices_enabled', 'module_chart_of_accounts_enabled',
    'module_journal_entries_enabled', 'module_fund_transfers_enabled',
    'module_transaction_history_enabled', 'module_financial_reports_enabled',
    'module_announcements_enabled', 'module_communications_enabled',
    'module_events_enabled', 'module_stickers_enabled',
    'module_maintenance_enabled', 'module_rentals_enabled',
    'module_inventory_enabled', 'module_property_transfer_enabled',
    'module_neighborhood_map_enabled',
    // Step 9 (Review): DPA + Terms acceptance evidence (RA 10173 + ToS)
    'dpa_consent_accepted_at', 'dpa_consent_accepted_by',
    'terms_accepted_at', 'terms_accepted_by', 'terms_version',
    // Step 9 (Launch): Completion flag (written by handle_saas_launch_hoa(), not user input)
    'setup_wizard_completed',
];

/** Officer positions accepted by the wizard (mirrors HOA_OFFICER_POSITIONS in tenant app). */
const SAAS_WIZARD_OFFICER_POSITIONS = [
    'president', 'vice_president', 'treasurer', 'secretary',
    'auditor', 'board_member', 'other',
];

/** Default sort order per officer position. */
const SAAS_WIZARD_OFFICER_SORT = [
    'president'      => 10,
    'vice_president' => 20,
    'treasurer'      => 30,
    'secretary'      => 40,
    'auditor'        => 50,
    'board_member'   => 60,
    'other'          => 70,
];

/** Map officer position â†’ tenant user role for invite-on-launch. */
const SAAS_WIZARD_OFFICER_ROLE_MAP = [
    'president'      => 'admin',         // tenant superadmin already exists (registrant)
    'vice_president' => 'admin',
    'treasurer'      => 'treasurer',
    'secretary'      => 'admin',
    'auditor'        => 'auditor',
    'board_member'   => 'admin',
    'other'          => 'admin',
];

/** Current Terms-of-Service version the wizard requires acceptance of. */
const SAAS_WIZARD_TERMS_VERSION = '2026.12';

/** Validation rules for specific keys. */
const SAAS_WIZARD_VALIDATION = [
    'company_name'              => ['max' => 200],
    'hoa_address'               => ['max' => 500],
    'hoa_contact_email'         => ['type' => 'email'],
    'hoa_contact_phone'         => ['max' => 50],
    'tin_id'                    => ['max' => 50],
    'website_title'             => ['max' => 200],
    'dues_billing_mode'         => ['enum' => ['per_sqm', 'flat_rate']],
    'pesos_per_sqm'             => ['type' => 'decimal', 'min' => 0],
    'flat_rate_amount'          => ['type' => 'decimal', 'min' => 0],
    'soa_cutoff_day'            => ['type' => 'int', 'min' => 1, 'max' => 28],
    'esoa_generation_mode'      => ['enum' => ['automatic', 'generate_only', 'manual']],
    'hoa_billing_start_month'   => ['type' => 'int', 'min' => 1, 'max' => 12],
    'hoa_billing_start_year'    => ['type' => 'int', 'min' => 2000, 'max' => 2100],
    'delinquency_unpaid_months_threshold' => ['type' => 'int', 'min' => 1, 'max' => 24],
    'penalty_enabled'           => ['type' => 'bool'],
    'penalty_type'              => ['enum' => ['percentage', 'fixed']],
    'penalty_rate'              => ['type' => 'decimal', 'min' => 0, 'max' => 100],
    'penalty_grace_days'        => ['type' => 'int', 'min' => 0, 'max' => 365],
    'penalty_cap_pct'           => ['type' => 'decimal', 'min' => 0, 'max' => 100],
    'auto_calculate_late_fees'  => ['type' => 'bool'],
    'late_fee_percentage'       => ['type' => 'decimal', 'min' => 0, 'max' => 100],
    'late_fee_cap_days'         => ['type' => 'int', 'min' => 0, 'max' => 365],
    'overdue_reminder_enabled'  => ['type' => 'bool'],
    'overdue_reminder_day'      => ['type' => 'int', 'min' => 1, 'max' => 28],
    'overdue_reminder_frequency' => ['enum' => ['weekly', 'biweekly', 'monthly']],
    'enable_collection_tracking' => ['type' => 'bool'],
    'smtp_port'                 => ['type' => 'int', 'min' => 1, 'max' => 65535],
    'smtp_secure'               => ['enum' => ['tls', 'ssl', 'none']],
    'smtp_host'                 => ['max' => 255],
    'smtp_user'                 => ['max' => 255],
    'smtp_pass'                 => ['max' => 500],
    'logo'                      => ['type' => 'url', 'max' => 2000],
    'logo_url'                  => ['type' => 'url', 'max' => 2000],
    'enable_membership_fee'     => ['type' => 'bool'],
    'membership_fee_per_sqm'    => ['type' => 'decimal', 'min' => 0],
    'enable_maintenance_tracking' => ['type' => 'bool'],
    'enable_fine_management'    => ['type' => 'bool'],
    'enable_tenant_tracking'    => ['type' => 'bool'],
    'enable_invoices'           => ['type' => 'bool'],
    'enable_products_catalog'   => ['type' => 'bool'],
    'module_properties_enabled' => ['type' => 'bool'],
    'module_payments_enabled'   => ['type' => 'bool'],
    'module_payment_proofs_enabled'       => ['type' => 'bool'],
    'module_expenses_enabled'             => ['type' => 'bool'],
    'module_budget_enabled'               => ['type' => 'bool'],
    'module_refunds_enabled'              => ['type' => 'bool'],
    'module_bookings_enabled'             => ['type' => 'bool'],
    'module_violations_enabled'           => ['type' => 'bool'],
    'module_concerns_enabled'             => ['type' => 'bool'],
    'module_construction_permits_enabled' => ['type' => 'bool'],
    'module_invoices_enabled'             => ['type' => 'bool'],
    'module_chart_of_accounts_enabled'    => ['type' => 'bool'],
    'module_journal_entries_enabled'      => ['type' => 'bool'],
    'module_fund_transfers_enabled'       => ['type' => 'bool'],
    'module_transaction_history_enabled'  => ['type' => 'bool'],
    'module_financial_reports_enabled'    => ['type' => 'bool'],
    'module_announcements_enabled'        => ['type' => 'bool'],
    'module_communications_enabled'       => ['type' => 'bool'],
    'module_events_enabled'               => ['type' => 'bool'],
    'module_stickers_enabled'             => ['type' => 'bool'],
    'module_maintenance_enabled'          => ['type' => 'bool'],
    'module_rentals_enabled'              => ['type' => 'bool'],
    'module_inventory_enabled'            => ['type' => 'bool'],
    'module_property_transfer_enabled'    => ['type' => 'bool'],
    'module_neighborhood_map_enabled'     => ['type' => 'bool'],
    'dhsud_registration_number'           => ['max' => 100],
    'reserve_fund_percentage'             => ['type' => 'decimal', 'min' => 0, 'max' => 100],
    'penalty_trigger_day'                 => ['type' => 'int', 'min' => 1, 'max' => 28],
    'penalty_compounding'                 => ['enum' => ['simple', 'compound']],
    'setup_wizard_completed'              => ['type' => 'bool'],
];

// â”€â”€ Helpers â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Open a PDO connection to the tenant's own database.
 *
 * @param PDO $saas_pdo  SaaS DB connection
 * @param int $tenant_id
 * @return PDO
 * @throws \RuntimeException if config file not found or connection fails
 */
function get_tenant_pdo(PDO $saas_pdo, int $tenant_id): PDO
{
    $stmt = $saas_pdo->prepare('SELECT slug, status FROM saas_tenants WHERE id = ? LIMIT 1');
    $stmt->execute([$tenant_id]);
    $tenant_row = $stmt->fetch();

    if (!$tenant_row || !$tenant_row['slug']) {
        throw new \RuntimeException('Tenant not found.');
    }
    // The HOA's own database does not exist until the background worker has finished.
    // Callers turn this message into "still being set up" instead of a generic failure.
    if (in_array((string) $tenant_row['status'], ['pending_verification', 'pending_provisioning'], true)) {
        throw new \RuntimeException('provisioning');
    }
    $slug = $tenant_row['slug'];

    $safe_slug = preg_replace('/[^a-z0-9_-]/', '', (string) $slug);
    $db_slug   = str_replace('-', '_', $safe_slug);
    $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';
    $real_path = realpath($config_file);
    // Compare with forward slashes and without a drive letter, so the same check holds on the Windows dev box.
    $real_norm = $real_path === false ? '' : preg_replace('~^[A-Za-z]:~', '', str_replace('\\', '/', $real_path));

    if ($real_path === false || !str_starts_with((string) $real_norm, '/etc/hoaph-saas/tenants/')) {
        throw new \RuntimeException('Tenant database configuration not found.');
    }

    $cfg = require $real_path;
    return new PDO(
        sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'], $cfg['db_name']),
        $cfg['db_user'],
        $cfg['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

/**
 * Validate a single wizard setting key/value.
 *
 * @return string|null  Error message, or null if valid.
 */
function validate_saas_wizard_setting(string $key, mixed $value): ?string
{
    $rules = SAAS_WIZARD_VALIDATION[$key] ?? null;
    if ($rules === null) {
        return null; // no rules = accept as-is (still must be in whitelist)
    }

    $value = (string) $value;

    if (isset($rules['type'])) {
        switch ($rules['type']) {
            case 'bool':
                if (!in_array($value, ['0', '1', 'true', 'false', ''], true)) {
                    return "{$key}: must be a boolean value.";
                }
                break;
            case 'int':
                if (!ctype_digit(ltrim($value, '-')) && $value !== '') {
                    return "{$key}: must be an integer.";
                }
                $int_val = (int) $value;
                if (isset($rules['min']) && $int_val < $rules['min']) {
                    return "{$key}: minimum value is {$rules['min']}.";
                }
                if (isset($rules['max']) && $int_val > $rules['max']) {
                    return "{$key}: maximum value is {$rules['max']}.";
                }
                break;
            case 'decimal':
                if ($value !== '' && !is_numeric($value)) {
                    return "{$key}: must be a numeric value.";
                }
                $float_val = (float) $value;
                if (isset($rules['min']) && $float_val < $rules['min']) {
                    return "{$key}: minimum value is {$rules['min']}.";
                }
                if (isset($rules['max']) && $float_val > $rules['max']) {
                    return "{$key}: maximum value is {$rules['max']}.";
                }
                break;
            case 'email':
                if ($value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    return "{$key}: must be a valid email address.";
                }
                break;
            case 'url':
                if ($value !== '' && !filter_var($value, FILTER_VALIDATE_URL)) {
                    return "{$key}: must be a valid URL.";
                }
                break;
        }
    }

    if (isset($rules['enum']) && $value !== '' && !in_array($value, $rules['enum'], true)) {
        return "{$key}: invalid value. Allowed: " . implode(', ', $rules['enum']);
    }

    if (isset($rules['max']) && mb_strlen($value) > $rules['max']) {
        return "{$key}: maximum length is {$rules['max']} characters.";
    }

    return null;
}

/**
 * Sanitize a wizard setting value for storage.
 */
function saas_wizard_seed_defaults(): array
{
    return [
        'company_name'       => 'Greenfield Heights Homeowners Association, Inc.',
        'hoa_address'        => 'Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas',
        'hoa_contact_phone'  => '(043) 555-1234',
        'hoa_phone'          => '(043) 555-1234',
        'tin_id'             => '000-000-000-000',
        'hoa_contact_email'  => 'greenfieldhoa@example.com',
        'logo'               => 'uploads/logo.png',
        'logo_url'           => 'https://demo.hoaph.site/uploads/logo.png',
    ];
}

function saas_wizard_without_seed_defaults(array $settings): array
{
    foreach (saas_wizard_seed_defaults() as $key => $dummy) {
        if (isset($settings[$key]) && trim((string) $settings[$key]) === $dummy) {
            $settings[$key] = '';
        }
    }
    if (($settings['hoa_billing_start_month'] ?? '') === '1' && ($settings['hoa_billing_start_year'] ?? '') === '2024') {
        unset($settings['hoa_billing_start_month'], $settings['hoa_billing_start_year']);
    }
    return $settings;
}

function sanitize_saas_wizard_value(string $key, mixed $value): string
{
    $value = (string) $value;
    $rules = SAAS_WIZARD_VALIDATION[$key] ?? [];

    if (($rules['type'] ?? '') === 'bool') {
        return in_array($value, ['1', 'true'], true) ? '1' : '0';
    }
    if (($rules['type'] ?? '') === 'int') {
        return (string) (int) $value;
    }
    if (($rules['type'] ?? '') === 'decimal') {
        return $value === '' ? '0' : number_format((float) $value, 2, '.', '');
    }
    if (($rules['type'] ?? '') === 'url') {
        return filter_var($value, FILTER_SANITIZE_URL) ?: '';
    }

    return strip_tags(trim($value));
}

// â”€â”€ Public handlers â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Load wizard settings from the tenant database.
 *
 * @param PDO $pdo       SaaS DB connection
 * @param int $tenant_id From session
 * @return array
 */
function handle_saas_get_wizard(PDO $pdo, int $tenant_id): array
{
    // Check if wizard is already completed (fast path from saas_tenants)
    $tc = $pdo->prepare('SELECT wizard_completed FROM saas_tenants WHERE id = ? LIMIT 1');
    $tc->execute([$tenant_id]);
    $already_done = (int) $tc->fetchColumn() === 1;

    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        if ($e->getMessage() === 'provisioning') {
            http_response_code(409);
            return [
                'status'  => 'error',
                'code'    => 'provisioning',
                'message' => 'Your HOA system is still being set up. The wizard opens as soon as it is ready.',
            ];
        }
        error_log("SaaS wizard: cannot connect to tenant DB for tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Your HOA system is still being set up. Please try again in a moment.'];
    }

    // Fetch all settings from tenant DB
    $rows = $t_pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $wizard_settings = [];
    foreach (SAAS_WIZARD_ALLOWED_KEYS as $key) {
        if (isset($rows[$key])) {
            $wizard_settings[$key] = $rows[$key];
        }
    }

    $wizard_settings = saas_wizard_without_seed_defaults($wizard_settings);
    $reg = $pdo->prepare(
        "SELECT t.hoa_name, u.email
         FROM saas_tenants t
         JOIN saas_users u ON u.tenant_id = t.id AND u.role = 'owner'
         WHERE t.id = ?
         ORDER BY u.id ASC
         LIMIT 1"
    );
    $reg->execute([$tenant_id]);
    $regRow = $reg->fetch(PDO::FETCH_ASSOC);
    if ($regRow) {
        if (($wizard_settings['company_name'] ?? '') === '') {
            $wizard_settings['company_name'] = (string) $regRow['hoa_name'];
        }
        if (($wizard_settings['hoa_contact_email'] ?? '') === '') {
            $wizard_settings['hoa_contact_email'] = (string) $regRow['email'];
        }
    }

    // Mask SMTP password
    if (isset($wizard_settings['smtp_pass'])
        && $wizard_settings['smtp_pass'] !== ''
        && $wizard_settings['smtp_pass'] !== 'demo_placeholder'
    ) {
        $wizard_settings['smtp_pass'] = '********';
    }

    // Resume where the officer left off: the step after the furthest one they saved (every save records
    // wizard_step_N_completed_at). A wizard nobody has saved a step in opens at step 1, and a launched one
    // is not reopened at all. The step dots still let them jump anywhere.
    $step = 1;
    if (!$already_done) {
        $last_done = 0;
        for ($n = 1; $n <= 9; $n++) {
            if (!empty($rows["wizard_step_{$n}_completed_at"])) {
                $last_done = $n;
            }
        }
        if ($last_done > 0) {
            $step = min(10, $last_done + 1);
        }
    }

    return [
        'status' => 'success',
        'data'   => [
            'completed' => $already_done,
            'settings'  => $wizard_settings,
            'step'      => $step,
            'policy_help' => [
                'hoa_billing_start' => 'Set the HOA billing start month/year before encoding your first property.',
                'delinquency_threshold' => 'Set the unpaid-month threshold to tag a property as delinquent.',
            ],
        ],
    ];
}

/**
 * Save wizard step data to the tenant database.
 *
 * @param PDO   $pdo       SaaS DB connection
 * @param int   $tenant_id From session
 * @param array $data      { settings: { key: value, ... }, step: int }
 * @return array
 */
function handle_saas_save_wizard(PDO $pdo, int $tenant_id, array $data): array
{
    $settings_input = $data['settings'] ?? [];
    $current_step   = (int) ($data['step'] ?? 0);

    if (empty($settings_input) || !is_array($settings_input)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No settings provided.'];
    }

    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard save: cannot connect to tenant DB for tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database. Please try again.'];
    }

    $clean = [];
    $validation_errors = [];

    foreach ($settings_input as $key => $value) {
        $key = (string) $key;

        if (!in_array($key, SAAS_WIZARD_ALLOWED_KEYS, true)) {
            continue;
        }

        // Don't allow setting setup_wizard_completed via save — use complete handler
        if ($key === 'setup_wizard_completed') {
            continue;
        }

        if ($key === 'smtp_pass') {
            $raw_pass = (string) $value;
            if ($raw_pass === '' || $raw_pass === '********' || str_starts_with($raw_pass, '•')) {
                continue;
            }
        }

        $error = validate_saas_wizard_setting($key, $value);
        if ($error !== null) {
            $validation_errors[] = $error;
            continue;
        }

        $clean[$key] = sanitize_saas_wizard_value($key, $value);
    }

    if (!empty($validation_errors)) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Validation errors: ' . implode('; ', $validation_errors),
            'errors'  => $validation_errors,
        ];
    }

    if (empty($clean)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No valid settings to save.'];
    }

    $stmt = $t_pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );

    $t_pdo->beginTransaction();
    try {
        foreach ($clean as $key => $value) {
            $stmt->execute([$key, $value]);
        }

        // Sync aliases
        if (isset($clean['company_name']) && !isset($clean['website_title'])) {
            $stmt->execute(['website_title', $clean['company_name']]);
        }
        if (isset($clean['hoa_contact_phone']) && !isset($clean['hoa_phone'])) {
            $stmt->execute(['hoa_phone', $clean['hoa_contact_phone']]);
        }

        // Also sync company_name back to saas_tenants.hoa_name
        if (isset($clean['company_name'])) {
            $pdo->prepare('UPDATE saas_tenants SET hoa_name = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$clean['company_name'], $tenant_id]);
        }

        $t_pdo->commit();
    } catch (\Throwable $e) {
        $t_pdo->rollBack();
        error_log("SaaS wizard save error for tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save settings. Please try again.'];
    }

    // Sync billing rates to products_services catalog when Step 2 is saved
    if ($current_step === 2) {
        $mode      = $clean['dues_billing_mode'] ?? ($rows['dues_billing_mode'] ?? 'per_sqm');
        $per_sqm   = $clean['pesos_per_sqm'] ?? ($rows['pesos_per_sqm'] ?? '0');
        $flat_rate = $clean['flat_rate_amount'] ?? ($rows['flat_rate_amount'] ?? '0');
        $pt        = ($mode === 'flat_rate') ? 'fixed' : 'per_sqm';
        $ua        = ($pt === 'fixed') ? $flat_rate : $per_sqm;

        if ((float)$ua > 0) {
            $t_pdo->prepare(
                "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, is_recurring, recurrence_interval, status, is_system, sort_order)
                 VALUES ('MONTHLY_DUES', 'Monthly Dues', 'Regular monthly homeowner association dues', 'dues', ?, ?, 1, 'monthly', 'active', 1, 1)
                 ON DUPLICATE KEY UPDATE pricing_type = VALUES(pricing_type), unit_amount = VALUES(unit_amount), is_system = 1"
            )->execute([$pt, $ua]);
        }
    }

    // Remember how far they got, so the wizard can pick up there next time.
    if ($current_step >= 1 && $current_step <= 9) {
        try {
            $t_pdo->prepare(
                "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            )->execute(["wizard_step_{$current_step}_completed_at", date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            error_log("SaaS wizard: could not record step {$current_step} for tenant {$tenant_id}: " . $e->getMessage());
        }
    }

    return [
        'status'  => 'success',
        'message' => 'Settings saved.',
        'data'    => ['next_step' => $current_step + 1],
    ];
}

/**
 * Test the SMTP settings currently in the Step 5 form (not necessarily saved
 * yet), so an admin who fills in their own SMTP gets immediate confirmation
 * it works. SMTP itself is optional — HOAPH falls back to a shared platform
 * mailbox (get_effective_smtp_settings() in app/php/modules/email.php) when a
 * tenant doesn't configure their own, so this is purely a confidence check,
 * not a launch gate. Adapted from the tenant-app wizard's equivalent
 * handle_test_wizard_smtp() (app/php/modules/setup_wizard.php, removed).
 *
 * @return array{status: string, message: string}
 */
function handle_saas_test_wizard_smtp(PDO $pdo, int $tenant_id, array $data): array
{
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }

    // Rate limit: max 5 SMTP tests per 15 minutes.
    $rl = $t_pdo->prepare(
        "SELECT COUNT(*) FROM audit_log
         WHERE action = 'SAAS_WIZARD_SMTP_TEST'
         AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $rl->execute();
    if ((int)$rl->fetchColumn() >= 5) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many SMTP tests. Please wait 15 minutes.'];
    }

    $host       = trim((string)($data['smtp_host'] ?? ''));
    $port       = (int)($data['smtp_port'] ?? 587);
    $secure     = (string)($data['smtp_secure'] ?? 'tls');
    $user       = trim((string)($data['smtp_user'] ?? ''));
    $pass       = (string)($data['smtp_pass'] ?? '');
    $test_email = trim((string)($data['test_email'] ?? ''));
    if ($pass === '********' || str_starts_with($pass, '•')) {
        $pass = '';
    }

    // The Step 5 form only ever shows a masked placeholder for an
    // already-saved password (handle_saas_get_wizard() replaces it with
    // bullets), so an untouched field arrives here empty rather than the
    // real value. Fall back to what's actually stored in the tenant DB
    // instead of failing "password required" every time the admin re-tests
    // without retyping it.
    if ($pass === '') {
        $stmt = $t_pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'smtp_pass' LIMIT 1");
        $stmt->execute();
        $saved_pass = (string)$stmt->fetchColumn();
        if ($saved_pass !== '' && $saved_pass !== 'demo_placeholder') {
            $pass = $saved_pass;
        }
    }

    if ($host === '' || $user === '' || $pass === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'SMTP host, username, and password are required to run a test.'];
    }

    // SSRF protection — block private/reserved IP ranges (mirrors integrations.php).
    $resolved_ip = gethostbyname($host);
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($resolved_ip, FILTER_VALIDATE_IP)
        && !filter_var($resolved_ip, FILTER_VALIDATE_IP, $flags)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'SMTP host must not resolve to a private or reserved IP address.'];
    }

    if ($test_email !== '' && !filter_var($test_email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid test email address.'];
    }

    if (!function_exists('saas_ensure_phpmailer') || !saas_ensure_phpmailer()) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Email library (PHPMailer) not available on this server.'];
    }

    $log = function (string $details) use ($t_pdo): void {
        try {
            $t_pdo->prepare(
                "INSERT INTO audit_log (user_id, action, details, created_at) VALUES (0, 'SAAS_WIZARD_SMTP_TEST', ?, NOW())"
            )->execute([$details]);
        } catch (\Throwable $ignore) {
        }
    };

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

        if ($test_email === '') {
            $mail->smtpConnect();
            $mail->smtpClose();
            $log("SMTP connection test to {$host}:{$port} succeeded.");
            return ['status' => 'success', 'message' => 'SMTP connection successful! Server responded correctly.'];
        }

        $rows     = $t_pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        $hoa_name = $rows['company_name'] ?? 'HOA Admin';

        $mail->setFrom($user, strip_tags($hoa_name));
        $mail->addAddress($test_email);
        $mail->isHTML(true);
        $mail->Subject = '[' . strip_tags($hoa_name) . '] Email Configuration Test';
        $mail->Body = '<div style="font-family:Arial,sans-serif;max-width:500px;margin:0 auto;padding:20px;">'
            . '<h2 style="color:#16a34a;">&#9989; Email is working!</h2>'
            . '<p>This is a test email from <strong>' . htmlspecialchars($hoa_name, ENT_QUOTES, 'UTF-8') . '</strong>\'s setup wizard.</p>'
            . '<p style="color:#64748b;font-size:0.85em;">Sent at: ' . date('F j, Y g:i A') . '</p>'
            . '</div>';
        $mail->send();

        $log("SMTP test email sent to: {$test_email}");
        return ['status' => 'success', 'message' => "Test email sent to {$test_email}. Check your inbox!"];
    } catch (\Throwable $e) {
        $log('SMTP test failed (connection only)');

        $safe_msg = 'SMTP connection failed.';
        $raw = $e->getMessage();
        if (preg_match('/SMTP ERROR:\s*(.+?)(?:\s*\(|$)/i', $raw, $m)) {
            $safe_msg = 'SMTP error: ' . str_replace($pass, '***', $m[1]);
        } elseif (stripos($raw, 'Connection refused') !== false) {
            $safe_msg = 'Connection refused. Check the host and port.';
        } elseif (stripos($raw, 'timed out') !== false || stripos($raw, 'timeout') !== false) {
            $safe_msg = 'Connection timed out. Check the host and port.';
        } elseif (stripos($raw, 'authentication') !== false || stripos($raw, 'credentials') !== false) {
            $safe_msg = 'Authentication failed. Check your username and password.';
        }

        return ['status' => 'error', 'message' => $safe_msg];
    }
}

// â”€â”€ Officers (Step 7) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * List the officers currently staged for this tenant's HOA.
 *
 * Pulled directly from the tenant's `hoa_officers` table because that's
 * the same row the in-app pages (DHSUD reports, SOA signatures) read.
 *
 * @return array{status: string, data?: list<array<string,mixed>>, message?: string}
 */
function handle_saas_get_wizard_officers(PDO $pdo, int $tenant_id): array
{
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard officers GET: tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }

    try {
        $rows = $t_pdo->query(
            "SELECT id, position, position_label, full_name, email, phone, sort_order
             FROM hoa_officers
             ORDER BY sort_order ASC,
                      FIELD(position, 'president','vice_president','treasurer','secretary',
                                       'auditor','board_member','other'),
                      full_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['status' => 'success', 'data' => $rows];
    } catch (\Throwable $e) {
        error_log("SaaS wizard officers GET error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to load officers.'];
    }
}

/**
 * Create or update a single officer record. Signatures are deferred to
 * Settings (added after launch) — this wizard captures only name, position,
 * and contact info.
 *
 * @param array $data { id?: int, position: string, position_label?: string,
 *                      full_name: string, email?: string, phone?: string }
 * @return array{status: string, message: string, id?: int}
 */
function handle_saas_save_wizard_officer(PDO $pdo, int $tenant_id, array $data): array
{
    $id              = (int)($data['id'] ?? 0);
    $position        = strtolower(trim((string)($data['position'] ?? '')));
    $position_label  = trim((string)($data['position_label'] ?? ''));
    $full_name       = trim((string)($data['full_name'] ?? ''));
    $email           = trim((string)($data['email'] ?? ''));
    $phone           = trim((string)($data['phone'] ?? ''));

    if ($full_name === '' || mb_strlen($full_name) > 150) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Officer name is required (max 150 characters).'];
    }
    if (!in_array($position, SAAS_WIZARD_OFFICER_POSITIONS, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid officer position.'];
    }
    if ($position === 'other' && $position_label === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A custom label is required for position "other".'];
    }
    if (mb_strlen($position_label) > 100) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Position label is too long (max 100).'];
    }
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Email address is not valid.'];
    }
    if ($phone !== '' && mb_strlen($phone) > 50) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Phone is too long (max 50).'];
    }

    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard officer save: tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }

    $sort_order = SAAS_WIZARD_OFFICER_SORT[$position] ?? 100;

    $t_pdo->beginTransaction();
    try {
        if ($id > 0) {
            $stmt = $t_pdo->prepare(
                "UPDATE hoa_officers
                 SET position = ?, position_label = ?, full_name = ?, email = ?,
                     phone = ?, is_active = 1, sort_order = ?
                 WHERE id = ?"
            );
            $stmt->execute([
                $position,
                $position_label !== '' ? $position_label : null,
                $full_name,
                $email !== '' ? $email : null,
                $phone !== '' ? $phone : null,
                $sort_order,
                $id,
            ]);
            if ($stmt->rowCount() === 0) {
                $exists = $t_pdo->prepare("SELECT id FROM hoa_officers WHERE id = ?");
                $exists->execute([$id]);
                if (!$exists->fetchColumn()) {
                    $t_pdo->rollBack();
                    http_response_code(404);
                    return ['status' => 'error', 'message' => 'Officer not found.'];
                }
            }
        } else {
            $stmt = $t_pdo->prepare(
                "INSERT INTO hoa_officers
                    (position, position_label, full_name, email, phone,
                     is_active, sort_order, created_by)
                 VALUES (?, ?, ?, ?, ?, 1, ?, NULL)"
            );
            $stmt->execute([
                $position,
                $position_label !== '' ? $position_label : null,
                $full_name,
                $email !== '' ? $email : null,
                $phone !== '' ? $phone : null,
                $sort_order,
            ]);
            $id = (int)$t_pdo->lastInsertId();
        }
        $t_pdo->commit();
        return ['status' => 'success', 'message' => 'Officer saved.', 'id' => $id];
    } catch (\Throwable $e) {
        $t_pdo->rollBack();
        error_log("SaaS wizard officer save error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save officer.'];
    }
}

/**
 * Delete a single officer record from the tenant.
 *
 * @return array{status: string, message: string}
 */
function handle_saas_delete_wizard_officer(PDO $pdo, int $tenant_id, array $data): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Officer ID required.'];
    }
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard officer delete: tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }
    try {
        $del = $t_pdo->prepare("DELETE FROM hoa_officers WHERE id = ?");
        $del->execute([$id]);
        return ['status' => 'success', 'message' => 'Officer removed.'];
    } catch (\Throwable $e) {
        error_log("SaaS wizard officer delete error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to delete officer.'];
    }
}

// â”€â”€ Properties (Step 8) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Bulk-insert parsed property rows from the CSV uploader. Frontend parses
 * the CSV locally (so columns are validated client-side) and POSTs an array
 * of clean row objects.
 *
 * Per-row validation here protects against tampered payloads. Failures are
 * collected into the response so the UI can show "X imported, Y skipped".
 *
 * Hardened against CSV-injection: any `model` field starting with
 * `=`, `+`, `-`, `@` is prefixed with an apostrophe; control & RTL chars
 * are stripped.
 *
 * @param array $data { rows: list<array{block:string,lot:string,model?:string,lot_area?:string|number}> }
 * @return array{status: string, inserted?: int, skipped?: int, errors?: list<string>, message?: string}
 */
function handle_saas_save_wizard_properties(PDO $pdo, int $tenant_id, array $data): array
{
    $rows = $data['rows'] ?? [];
    if (!is_array($rows) || empty($rows)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No rows provided.'];
    }
    if (count($rows) > 2000) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Too many rows (max 2,000 per import).'];
    }
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard properties: tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }

    $inserted = 0;
    $skipped  = 0;
    $errors   = [];
    $seen_keys = [];

    // 'Vacant' matches the canonical property_status lookup seed (Vacant/Occupied/
    // For Sale/etc.) used by the tenant dashboard's status badges and vacancy
    // counters. The previous 'active' value matched no lookup entry, so imported
    // lots rendered with an unrecognized status and never counted as vacant.
    $stmt = $t_pdo->prepare(
        "INSERT INTO properties (block, lot, model, lot_area, status, owner_id, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())"
    );
    $owner_stmt = $t_pdo->prepare(
        "INSERT INTO owners (first_name, last_name, email) VALUES (?, ?, NULL)"
    );

    $t_pdo->beginTransaction();
    try {
        // Pre-load existing (block, lot) pairs to skip duplicates without
        // relying on a unique index (the legacy schema has none).
        $existing = [];
        $exStmt = $t_pdo->query("SELECT block, lot FROM properties");
        if ($exStmt) {
            foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $existing[((string)$r['block']) . '|' . ((string)$r['lot'])] = true;
            }
        }
        foreach ($rows as $idx => $row) {
            if (!is_array($row)) { $skipped++; continue; }
            $block = trim((string)($row['block'] ?? ''));
            $lot   = trim((string)($row['lot']   ?? ''));
            $model = trim((string)($row['model'] ?? ''));
            $area  = (string)($row['lot_area'] ?? '');

            if ($block === '' || $lot === '') {
                $errors[] = "Row " . ($idx + 1) . ": block and lot are required.";
                $skipped++;
                continue;
            }
            if (!ctype_digit($block) || !ctype_digit($lot)) {
                $errors[] = "Row " . ($idx + 1) . ": block and lot must be whole numbers.";
                $skipped++;
                continue;
            }
            if (mb_strlen($block) > 10 || mb_strlen($lot) > 10) {
                $errors[] = "Row " . ($idx + 1) . ": block/lot too long.";
                $skipped++;
                continue;
            }
            $key = $block . '|' . $lot;
            if (isset($seen_keys[$key]) || isset($existing[$key])) {
                $skipped++;
                continue;
            }
            $seen_keys[$key] = true;

            // M-5 fix (2026-04): CSV-injection neutraliser.
            $model = preg_replace(
                '/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}]/u',
                '',
                $model
            ) ?? '';
            if ($model !== '' && in_array($model[0] ?? '', ['=', '+', '-', '@'], true)) {
                $model = "'" . $model;
            }
            if (mb_strlen($model) > 100) $model = mb_substr($model, 0, 100);

            if ($area === '' || !is_numeric($area) || (float) $area <= 0) {
                $errors[] = "Row " . ($idx + 1) . ": lot area must be greater than zero.";
                $skipped++;
                continue;
            }
            $area_clean = number_format((float) $area, 2, '.', '');

            $owner_name = trim((string) ($row['owner_name'] ?? ''));
            $owner_id = null;
            $status = 'Vacant';
            if ($owner_name !== '') {
                $owner_name = preg_replace(
                    '/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}]/u',
                    '',
                    $owner_name
                ) ?? '';
                if ($owner_name !== '' && in_array($owner_name[0] ?? '', ['=', '+', '-', '@'], true)) {
                    $owner_name = "'" . $owner_name;
                }
                $name_parts = preg_split('/\s+/', $owner_name, 2) ?: [];
                $first = mb_substr((string) ($name_parts[0] ?? $owner_name), 0, 50);
                $last = mb_substr((string) ($name_parts[1] ?? $first), 0, 50);
                if ($first !== '') {
                    $owner_stmt->execute([$first, $last]);
                    $owner_id = (int) $t_pdo->lastInsertId();
                    $status = 'Occupied';
                }
            }

            // Tenant `properties.model` is NOT NULL (TEXT); fall back to ''.
            $stmt->execute([(int)$block, (int)$lot, $model, $area_clean, $status, $owner_id]);
            if ($stmt->rowCount() === 1) {
                $inserted++;
            } else {
                $skipped++;
            }
        }
        $t_pdo->commit();
    } catch (\Throwable $e) {
        $t_pdo->rollBack();
        error_log("SaaS wizard properties insert error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to import properties.'];
    }

    return [
        'status'   => 'success',
        'inserted' => $inserted,
        'skipped'  => $skipped,
        'errors'   => $errors,
        'total'    => saas_count_tenant_properties($pdo, $tenant_id),
    ];
}

/**
 * Count the properties that currently exist in the tenant DB. Used by the
 * wizard to show server-truth ("142 registered") instead of trusting the
 * client-side "imported" tally, and to warn before launch when 0 properties
 * exist (you cannot assign homeowners to lots that were never persisted).
 *
 * Returns -1 if the tenant DB is unreachable so the UI can degrade gracefully
 * rather than falsely reporting "0 properties".
 */
function saas_count_tenant_properties(PDO $pdo, int $tenant_id): int
{
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
        return (int) $t_pdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
    } catch (\Throwable $e) {
        error_log("SaaS wizard property count: tenant {$tenant_id}: " . $e->getMessage());
        return -1;
    }
}

/**
 * GET endpoint: real property count for the tenant, so the Review step and
 * the properties step can show what actually landed in the HOA database.
 *
 * @return array{status: string, data: array{count: int}}
 */
function handle_saas_get_wizard_properties_summary(PDO $pdo, int $tenant_id): array
{
    return [
        'status' => 'success',
        'data'   => ['count' => saas_count_tenant_properties($pdo, $tenant_id)],
    ];
}

// â”€â”€ Launch HOA (replaces complete_wizard's invite-and-finalize work) â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Invite officers as tenant users. Idempotent — if a user already exists
 * with the officer's email, the officer's `linked_user_id` is updated
 * but no second account is created (no enumeration oracle).
 *
 * Returns a count of new invitations sent + already-linked.
 *
 * @return array{invited: int, already_linked: int, errors: list<string>}
 */
function _saas_wizard_invite_officers_as_users(PDO $t_pdo, string $registrant_email): array
{
    $invited = 0;
    $already_linked = 0;
    $errors = [];

    try {
        $officers = $t_pdo->query(
            "SELECT id, position, full_name, email FROM hoa_officers
             WHERE is_active = 1 AND email IS NOT NULL AND email != ''"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return ['invited' => 0, 'already_linked' => 0, 'errors' => ['Failed to read officer roster.']];
    }

    foreach ($officers as $officer) {
        $email = (string)$officer['email'];
        // Skip the registrant — they're already the superadmin.
        if (strcasecmp($email, $registrant_email) === 0) {
            continue;
        }
        $position = strtolower((string)$officer['position']);
        $invite_role = SAAS_WIZARD_OFFICER_ROLE_MAP[$position] ?? 'admin';

        // Split full_name into first/last (best-effort).
        $name_parts = preg_split('/\s+/u', trim((string)$officer['full_name']), 2);
        $first_name = mb_strtoupper((string)($name_parts[0] ?? ''), 'UTF-8');
        $last_name  = mb_strtoupper((string)($name_parts[1] ?? ''), 'UTF-8');

        // Check if user already exists.
        $check = $t_pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $check->execute([$email]);
        $existing_id = (int)$check->fetchColumn();

        if ($existing_id > 0) {
            $t_pdo->prepare("UPDATE hoa_officers SET linked_user_id = ? WHERE id = ?")
                  ->execute([$existing_id, (int)$officer['id']]);
            $already_linked++;
            continue;
        }

        // Derive a sane username from the email local-part.
        $username_base = strtolower(preg_replace('/[^a-z0-9]/i', '', explode('@', $email)[0]));
        if ($username_base === '' || !preg_match('/^[a-z0-9]/', $username_base)) {
            $username_base = 'officer' . random_int(1000, 9999);
        }
        $username = $username_base;

        // Suffix collision resolution via a single batched query.
        $check_u = $t_pdo->prepare("SELECT username FROM users WHERE username = ? LIMIT 1");
        $check_u->execute([$username]);
        if ($check_u->fetchColumn()) {
            $candidates = [];
            for ($i = 2; $i <= 99; $i++) $candidates[] = $username_base . $i;
            $placeholders = implode(',', array_fill(0, count($candidates), '?'));
            $bulk = $t_pdo->prepare("SELECT username FROM users WHERE username IN ($placeholders)");
            $bulk->execute($candidates);
            $taken = array_flip($bulk->fetchAll(PDO::FETCH_COLUMN, 0));
            $username = null;
            foreach ($candidates as $c) {
                if (!isset($taken[$c])) { $username = $c; break; }
            }
            if ($username === null) {
                $errors[] = "Could not generate a unique username for {$email}.";
                continue;
            }
        }

        // Generate a strong temp password (officer must change on first login).
        $temp_password = bin2hex(random_bytes(8)); // 16-char hex
        $hash          = password_hash($temp_password, PASSWORD_DEFAULT);

        try {
            $ins = $t_pdo->prepare(
                "INSERT INTO users
                    (username, password, role, first_name, last_name, email, status,
                     must_change_password, password_changed_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 'active', 1, NULL, NOW())"
            );
            $ins->execute([$username, $hash, $invite_role, $first_name, $last_name, $email]);
            $new_user_id = (int)$t_pdo->lastInsertId();

            // Link officer â†” user
            $t_pdo->prepare("UPDATE hoa_officers SET linked_user_id = ? WHERE id = ?")
                  ->execute([$new_user_id, (int)$officer['id']]);

            $invited++;
            // NOTE: actual email send happens out-of-band via the tenant's existing
            // PHPMailer pipeline once SMTP is verified. Temp password is logged to
            // the audit trail; admin can also use Forgot Password from the login
            // page. We deliberately do NOT surface plaintext temp passwords in the
            // wizard response to avoid them landing in browser history / logs.
            if (function_exists('log_action')) {
                @log_action(
                    $t_pdo, 0, 'WIZARD_OFFICER_INVITED',
                    "Officer-user provisioned: username={$username} role={$invite_role}"
                );
            }
        } catch (\Throwable $e) {
            $errors[] = "Failed to create account for {$email}: " . $e->getMessage();
        }
    }

    return ['invited' => $invited, 'already_linked' => $already_linked, 'errors' => $errors];
}

/**
 * Persist DPA and Terms acceptance with full audit metadata (RA 10173 Â§16
 * requires evidence of consent — capture timestamp, user, IP, UA).
 */
function _saas_wizard_persist_consent(PDO $t_pdo, int $registrant_user_id_local): void
{
    $now = date('Y-m-d H:i:s');
    $ip  = preg_replace('/[^0-9a-fA-F:.]/', '', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $ua  = mb_substr(
        preg_replace('/[\x00-\x1F\x7F]/u', ' ',
            (string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ?? '',
        0, 255, 'UTF-8'
    );

    $upsert = $t_pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value)
         VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    $upsert->execute(['dpa_consent_accepted_at',  $now]);
    $upsert->execute(['dpa_consent_accepted_by',  (string)$registrant_user_id_local]);
    $upsert->execute(['terms_accepted_at',        $now]);
    $upsert->execute(['terms_accepted_by',        (string)$registrant_user_id_local]);
    $upsert->execute(['terms_version',            SAAS_WIZARD_TERMS_VERSION]);

    if (function_exists('log_action')) {
        @log_action(
            $t_pdo, $registrant_user_id_local, 'WIZARD_CONSENT_ACCEPTED',
            sprintf('Terms %s + DPA accepted ip=%s ua=%s',
                SAAS_WIZARD_TERMS_VERSION, $ip, $ua)
        );
    }
}

/**
 * Launch endpoint — replaces the bare `complete_wizard` call.
 *
 * Performs (in order, all server-side):
 *   1. Validate required settings + billing rate + DPA/Terms acceptance
 *   2. Seed the starter products_services catalog (dues/membership/bonds)
 *   3. Invite officers + staged team members as tenant users with strong temp passwords
 *   4. Persist consent evidence (RA 10173)
 *   5. Mark `setup_wizard_completed = 1` in the tenant DB
 *   6. Mark `saas_tenants.wizard_completed = 1` (separate SaaS-DB connection)
 *   7. Clear subscription cache so tenant resolver lets the user in
 *
 * Steps 2-5 run inside a single tenant-DB transaction: a mid-phase failure
 * rolls back to "not yet launched" instead of leaving catalog rows/accounts
 * committed with the completion flag never set. Step 6 is on a *separate*
 * PDO connection (the SaaS DB) and can't share that transaction — it's a
 * single idempotent UPDATE instead, safe to retry if it ever fails after
 * step 5 already committed (the tenant resolver re-checks this flag on
 * every request, so a transient failure here just delays access by one
 * retry, it doesn't corrupt anything).
 *
 * @param array $data { accept_terms: bool, accept_dpa: bool }
 * @return array{status: string, message: string, summary?: array}
 */
function handle_saas_launch_hoa(PDO $pdo, int $tenant_id, int $saas_user_id, array $data): array
{
    $accept_terms = !empty($data['accept_terms']);
    $accept_dpa   = !empty($data['accept_dpa']);

    if (!$accept_terms || !$accept_dpa) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'You must accept the Terms of Service and the Data Privacy Act consent to launch your HOA.',
        ];
    }

    // Reuse complete_wizard's hard validation of required wizard fields.
    // We do that by running the validation portion inline (not the marker
    // write — we do that ourselves at the end after the multi-step launch).
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard launch: tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }

    $rows = $t_pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $get  = fn(string $key): string => (string) ($rows[$key] ?? '');

    $required = [
        'company_name'                        => 'HOA / Subdivision Name',
        'hoa_contact_email'                   => 'HOA Contact Email',
        'dues_billing_mode'                   => 'Billing Mode',
        'hoa_billing_start_month'             => 'HOA Billing Start Month',
        'hoa_billing_start_year'              => 'HOA Billing Start Year',
        'delinquency_unpaid_months_threshold' => 'Delinquency Threshold',
    ];
    $missing = [];
    foreach ($required as $key => $label) {
        $value = $get($key);
        if ($value === '' || $value === 'My HOA' || $value === 'greenfieldhoa@example.com') {
            $missing[] = $label;
        }
    }
    if (!empty($missing)) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Please complete: ' . implode(', ', $missing) . '.',
        ];
    }

    // Validate the billing rate itself — dues_billing_mode being *set* isn't
    // enough; handle_saas_complete_wizard() (deleted, folded in here) used to
    // require this too. Without it, a tenant could launch with a billing mode
    // chosen but a zero/blank rate, and — since handle_saas_save_wizard()'s own
    // MONTHLY_DUES upsert is itself guarded by unit_amount > 0 — never get a
    // MONTHLY_DUES product at all.
    $mode = $get('dues_billing_mode');
    if ($mode === 'per_sqm' && (float) $get('pesos_per_sqm') <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please set the per-sqm billing rate in Step 2.'];
    }
    if ($mode === 'flat_rate' && (float) $get('flat_rate_amount') <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please set the flat rate amount in Step 2.'];
    }

    // Everything from here through the tenant-DB completion marker runs in a
    // single transaction: a mid-phase failure (e.g. a dropped connection
    // during officer/team invites) now rolls back cleanly to "not yet
    // launched, safe to retry" instead of leaving catalog rows/accounts
    // committed while the completion flag never gets set. True atomicity
    // with the SaaS-DB-side saas_tenants.wizard_completed update below isn't
    // possible (separate PDO connection) — that step is a single idempotent
    // UPDATE, retried by the tenant resolver's own polling, so the small gap
    // there is far more tolerable than the previous non-transactional version.
    $t_pdo->beginTransaction();
    try {

    // Seed products_services starter catalog. Re-seed MONTHLY_DUES here too
    // (not just relying on Step 2's save side effect) so launch always
    // guarantees a complete starter catalog, plus the membership fee +
    // bond/car-sticker defaults that were only ever seeded by the orphaned
    // handle_saas_complete_wizard() (never called by the frontend).
    $pt = ($mode === 'flat_rate') ? 'fixed' : 'per_sqm';
    $ua = ($pt === 'fixed') ? $get('flat_rate_amount') : $get('pesos_per_sqm');
    $t_pdo->prepare(
        "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, is_recurring, recurrence_interval, status, is_system, sort_order)
         VALUES ('MONTHLY_DUES', 'Monthly Dues', 'Regular monthly homeowner association dues', 'dues', ?, ?, 1, 'monthly', 'active', 1, 1)
         ON DUPLICATE KEY UPDATE pricing_type = VALUES(pricing_type), unit_amount = VALUES(unit_amount), is_system = 1"
    )->execute([$pt, $ua]);

    $mem = $get('membership_fee_per_sqm');
    if ((float)$mem <= 0) {
        $mem = bcmul((string)($ua ?: '8.00'), '3', 2);
    }
    $t_pdo->prepare(
        "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, status, is_system, sort_order)
         VALUES ('MEMBERSHIP_FEE', 'Membership Fee', 'One-time HOA membership fee calculated per square meter', 'fee', 'per_sqm', ?, 'active', 1, 2)
         ON DUPLICATE KEY UPDATE unit_amount = VALUES(unit_amount), is_system = 1"
    )->execute([$mem]);

    $bondDefaults = [
        ['BOND_INTERIOR', 'Construction Bond - Interior', 'Refundable construction bond for interior renovations', 'bond', '10000.00', 3],
        ['BOND_EXTERIOR', 'Construction Bond - Exterior', 'Refundable construction bond for exterior renovations', 'bond', '20000.00', 4],
        ['BOND_NR_INTERIOR', 'Non-Refundable Fee - Interior', 'Non-refundable processing fee for interior construction bond', 'fee', '1000.00', 5],
        ['BOND_NR_EXTERIOR', 'Non-Refundable Fee - Exterior', 'Non-refundable processing fee for exterior construction bond', 'fee', '2000.00', 6],
        ['CAR_STICKER',     'Car Sticker',                   'Vehicle sticker fee',                                            'fee', '500.00',   7],
    ];
    foreach ($bondDefaults as [$bCode, $bName, $bDesc, $bCat, $bAmt, $bSort]) {
        $t_pdo->prepare(
            "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, status, is_system, sort_order)
             VALUES (?, ?, ?, ?, 'fixed', ?, 'active', 1, ?)
             ON DUPLICATE KEY UPDATE unit_amount = IF(unit_amount = 0, VALUES(unit_amount), unit_amount), is_system = 1"
        )->execute([$bCode, $bName, $bDesc, $bCat, $bAmt, $bSort]);
    }

    // Look up the registrant's email so we can skip re-inviting them.
    $reg = $pdo->prepare(
        'SELECT u.email FROM saas_users u WHERE u.id = ? AND u.tenant_id = ? LIMIT 1'
    );
    $reg->execute([$saas_user_id, $tenant_id]);
    $registrant_email = (string)$reg->fetchColumn();

    // Find the registrant's user_id inside the TENANT DB (created during provisioning).
    $reg_local_id = 0;
    if ($registrant_email !== '') {
        $local = $t_pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $local->execute([$registrant_email]);
        $reg_local_id = (int)$local->fetchColumn();
    }

    // â”€â”€ Phase 2: Officer invites â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    $officer_summary = _saas_wizard_invite_officers_as_users($t_pdo, $registrant_email);

    // Team invites (staged in Step 8; previously never applied — the response
    // below already referenced $team_summary before this call existed).
    $team_summary = _saas_wizard_invite_team_as_users($t_pdo, $registrant_email);

    // â”€â”€ Phase 3: Consent evidence â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    _saas_wizard_persist_consent($t_pdo, $reg_local_id);

    // â”€â”€ Phase 4: Mark complete (tenant DB) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    $t_pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('setup_wizard_completed', '1')
         ON DUPLICATE KEY UPDATE setting_value = '1'"
    )->execute();

    $t_pdo->commit();
    } catch (\Throwable $e) {
        $t_pdo->rollBack();
        error_log("SaaS wizard launch: tenant {$tenant_id} rolled back: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Launch failed partway through — nothing was saved. Please try again.'];
    }

    // SaaS-DB-side completion flag — separate connection, can't share the
    // tenant-DB transaction above, but this single idempotent UPDATE is safe
    // to simply retry (the tenant resolver re-checks wizard_completed on
    // every request) if it ever fails after the tenant DB already committed.
    $pdo->prepare('UPDATE saas_tenants SET wizard_completed = 1, updated_at = NOW() WHERE id = ?')
        ->execute([$tenant_id]);

    // Clear cache so tenant_resolver sees the new state on next request.
    $slug_stmt = $pdo->prepare('SELECT slug FROM saas_tenants WHERE id = ? LIMIT 1');
    $slug_stmt->execute([$tenant_id]);
    $slug = (string)$slug_stmt->fetchColumn();
    if ($slug !== '') {
        $db_slug = str_replace('-', '_', $slug);
        @unlink('/tmp/hoaph_sub_' . $db_slug . '.json');
    }

    return [
        'status'  => 'success',
        'message' => 'Your HOA system is live!',
        'summary' => [
            'officers_invited' => $officer_summary['invited'],
            'officers_linked'  => $officer_summary['already_linked'],
            'officer_errors'   => $officer_summary['errors'],
            'team_invited'     => $team_summary['invited'],
            'team_errors'      => $team_summary['errors'],
            'property_count'   => saas_count_tenant_properties($pdo, $tenant_id),
        ],
    ];
}
// =============================================================================
// Step 8 \u2014 Team & Permissions (NEW for 10-step layout)
// =============================================================================
//
// Lets the registrant invite NON-officer admin users (property managers,
// accountants, ops staff) during onboarding. Stored as JSON in the tenant
// settings table under wizard_team_invites_json and turned into real
// users records at Launch.

const SAAS_WIZARD_TEAM_ROLES = ['admin', 'manager', 'treasurer', 'auditor'];
const SAAS_WIZARD_TEAM_MAX   = 25;

function _saas_wizard_load_team_invites(PDO $t_pdo): array
{
    $row = $t_pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'wizard_team_invites_json' LIMIT 1")->fetchColumn();
    if (!$row) return [];
    $decoded = json_decode((string)$row, true);
    return is_array($decoded) ? $decoded : [];
}

function _saas_wizard_save_team_invites(PDO $t_pdo, array $invites): void
{
    $t_pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('wizard_team_invites_json', ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    )->execute([json_encode(array_values($invites), JSON_UNESCAPED_UNICODE)]);
}

function handle_saas_get_wizard_team(PDO $pdo, int $tenant_id): array
{
    try { $t_pdo = get_tenant_pdo($pdo, $tenant_id); }
    catch (\Throwable $e) {
        error_log("SaaS wizard get_wizard_team: tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }
    return ['status' => 'success', 'data' => _saas_wizard_load_team_invites($t_pdo)];
}

function handle_saas_save_wizard_team(PDO $pdo, int $tenant_id, array $data): array
{
    $id        = (int)($data['id'] ?? 0);
    $full_name = trim((string)($data['full_name'] ?? ''));
    $email     = strtolower(trim((string)($data['email'] ?? '')));
    $role      = (string)($data['role'] ?? '');

    if ($full_name === '' || strlen($full_name) > 150) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Full name is required (max 150 chars).'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A valid email address is required.'];
    }
    if (!in_array($role, SAAS_WIZARD_TEAM_ROLES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid role.'];
    }
    try { $t_pdo = get_tenant_pdo($pdo, $tenant_id); }
    catch (\Throwable $e) {
        error_log("SaaS wizard save_wizard_team: tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }

    $invites = _saas_wizard_load_team_invites($t_pdo);

    // Reject if email already exists in tenant users (registrant or pre-existing)
    $existing = $t_pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $existing->execute([$email]);
    if ($existing->fetchColumn()) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'A user with that email already exists in your HOA.'];
    }

    if ($id > 0) {
        $found = false;
        foreach ($invites as &$inv) {
            if ((int)($inv['id'] ?? 0) === $id) {
                $inv = ['id' => $id, 'full_name' => $full_name, 'email' => $email, 'role' => $role];
                $found = true;
                break;
            }
        }
        unset($inv);
        if (!$found) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Invite not found.'];
        }
    } else {
        if (count($invites) >= SAAS_WIZARD_TEAM_MAX) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Maximum ' . SAAS_WIZARD_TEAM_MAX . ' team invites per wizard.'];
        }
        // Reject duplicate email within staged invites
        foreach ($invites as $inv) {
            if (strcasecmp((string)($inv['email'] ?? ''), $email) === 0) {
                http_response_code(409);
                return ['status' => 'error', 'message' => 'That email is already on the invite list.'];
            }
        }
        $next_id = 0;
        foreach ($invites as $inv) { $next_id = max($next_id, (int)($inv['id'] ?? 0)); }
        $invites[] = ['id' => $next_id + 1, 'full_name' => $full_name, 'email' => $email, 'role' => $role];
    }

    _saas_wizard_save_team_invites($t_pdo, $invites);
    return ['status' => 'success', 'message' => 'Team invite saved.', 'data' => $invites];
}

function handle_saas_delete_wizard_team(PDO $pdo, int $tenant_id, array $data): array
{
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invite ID required.'];
    }
    try { $t_pdo = get_tenant_pdo($pdo, $tenant_id); }
    catch (\Throwable $e) {
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database.'];
    }
    $invites = _saas_wizard_load_team_invites($t_pdo);
    $invites = array_values(array_filter($invites, fn($x) => (int)($x['id'] ?? 0) !== $id));
    _saas_wizard_save_team_invites($t_pdo, $invites);
    return ['status' => 'success', 'message' => 'Invite removed.', 'data' => $invites];
}

/**
 * Convert staged team invites into real tenant users at launch time.
 * Mirrors _saas_wizard_invite_officers_as_users() (strong temp password,
 * must_change_password=1, batched username collision handling).
 *
 * Skips any invite whose email matches the registrant (already superadmin)
 * or already exists as a tenant user (defensive \u2014 also blocked at save).
 *
 * @return array{invited:int, errors:list<string>}
 */
function _saas_wizard_invite_team_as_users(PDO $t_pdo, string $registrant_email): array
{
    $summary = ['invited' => 0, 'errors' => []];
    $invites = _saas_wizard_load_team_invites($t_pdo);
    if (empty($invites)) return $summary;

    // Pre-fetch all relevant emails AND existing usernames in two queries
    $emails = array_values(array_unique(array_map(
        fn($i) => strtolower((string)($i['email'] ?? '')),
        $invites
    )));
    $emails = array_filter($emails, fn($e) => $e !== '' && $e !== strtolower($registrant_email));
    if (empty($emails)) return $summary;

    $placeholders = implode(',', array_fill(0, count($emails), '?'));
    $existing = $t_pdo->prepare("SELECT email FROM users WHERE email IN ($placeholders)");
    $existing->execute(array_values($emails));
    $already = array_map('strtolower', (array)$existing->fetchAll(PDO::FETCH_COLUMN));

    // users.role is a strict ENUM (superadmin/admin/cashier/auditor/staff/
    // inventory/treasurer/guard) that does not include 'manager' — map the
    // staged team-invite role vocabulary (SAAS_WIZARD_TEAM_ROLES, used for
    // display/validation) onto a valid enum value at insert time, mirroring
    // SAAS_WIZARD_OFFICER_ROLE_MAP's approach for officers.
    $team_role_map = ['admin' => 'admin', 'manager' => 'staff', 'treasurer' => 'treasurer', 'auditor' => 'auditor'];

    $ins = $t_pdo->prepare(
        "INSERT INTO users (username, password, role, first_name, last_name, email, status, must_change_password, password_changed_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, 'active', 1, NULL, NOW())"
    );

    foreach ($invites as $inv) {
        $email = strtolower((string)($inv['email'] ?? ''));
        if ($email === '' || $email === strtolower($registrant_email)) continue;
        if (in_array($email, $already, true)) continue;

        $team_role = (string)($inv['role'] ?? 'admin');
        if (!in_array($team_role, SAAS_WIZARD_TEAM_ROLES, true)) $team_role = 'admin';
        $role = $team_role_map[$team_role] ?? 'admin';

        // Split full_name into first/last (best-effort) — users.first_name/
        // last_name are NOT NULL and full_name itself is a generated column,
        // so it cannot be inserted into directly (mirrors the officer invite
        // path's name handling).
        $name_parts = preg_split('/\s+/u', trim((string)($inv['full_name'] ?? '')), 2);
        $first_name = (string)($name_parts[0] ?? '') ?: 'Team';
        $last_name  = (string)($name_parts[1] ?? '');

        // Username = local part of email + suffix on collision
        $base_user = preg_replace('/[^a-z0-9._-]/', '', strstr($email, '@', true)) ?: 'user';
        $username  = $base_user;
        $tries = 0;
        $check = $t_pdo->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');
        while ($tries < 8) {
            $check->execute([$username]);
            if (!$check->fetchColumn()) break;
            $username = $base_user . random_int(100, 999);
            $tries++;
        }

        $temp_pw = bin2hex(random_bytes(8));
        $hash    = password_hash($temp_pw, PASSWORD_DEFAULT);

        try {
            $ins->execute([
                $username,
                $hash,
                $role,
                substr($first_name, 0, 50),
                substr($last_name, 0, 50),
                $email,
            ]);
            $summary['invited']++;
        } catch (\Throwable $e) {
            $summary['errors'][] = "Could not invite {$email}: " . $e->getMessage();
            error_log("SaaS wizard team invite error: " . $e->getMessage());
        }
    }
    return $summary;
}
