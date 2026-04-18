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
 *   - handle_saas_get_wizard()        GET  — load wizard settings from tenant DB
 *   - handle_saas_save_wizard()       POST — save wizard step data to tenant DB
 *   - handle_saas_complete_wizard()   POST — validate required fields & mark complete
 *   - handle_saas_skip_wizard()       POST — mark complete with minimal validation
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
    // Step 7: Completion flag (written by complete handler, not user input)
    'setup_wizard_completed',
];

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

// ── Helpers ──────────────────────────────────────────────────────────────────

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
    $stmt = $saas_pdo->prepare('SELECT slug FROM saas_tenants WHERE id = ? LIMIT 1');
    $stmt->execute([$tenant_id]);
    $slug = $stmt->fetchColumn();

    if (!$slug) {
        throw new \RuntimeException('Tenant not found.');
    }

    $safe_slug = preg_replace('/[^a-z0-9_-]/', '', (string) $slug);
    $db_slug   = str_replace('-', '_', $safe_slug);
    $config_file = '/etc/hoaph-saas/tenants/hoaph_' . $db_slug . '.php';
    $real_path = realpath($config_file);

    if ($real_path === false || !str_starts_with($real_path, '/etc/hoaph-saas/tenants/')) {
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

// ── Public handlers ──────────────────────────────────────────────────────────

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

    // Mask SMTP password
    if (isset($wizard_settings['smtp_pass'])
        && $wizard_settings['smtp_pass'] !== ''
        && $wizard_settings['smtp_pass'] !== 'demo_placeholder'
    ) {
        $wizard_settings['smtp_pass'] = '••••••••';
    }

    // Determine which step user should be on
    $step = 1;
    if (!empty($wizard_settings['company_name']) && $wizard_settings['company_name'] !== 'My HOA') {
        $step = 2;
    }
    if (!empty($wizard_settings['dues_billing_mode'])) {
        $step = 3;
    }
    if (isset($wizard_settings['penalty_enabled'])) {
        $step = 4;
    }
    if (isset($wizard_settings['overdue_reminder_enabled'])) {
        $step = 5;
    }
    if (!empty($wizard_settings['smtp_host'])) {
        $step = 6;
    }
    if (isset($wizard_settings['module_properties_enabled'])) {
        $step = 7;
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
                "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, is_recurring, recurrence_interval, status, sort_order)
                 VALUES ('MONTHLY_DUES', 'Monthly Dues', 'Regular monthly homeowner association dues', 'dues', ?, ?, 1, 'monthly', 'active', 1)
                 ON DUPLICATE KEY UPDATE pricing_type = VALUES(pricing_type), unit_amount = VALUES(unit_amount)"
            )->execute([$pt, $ua]);
        }
    }

    return [
        'status'  => 'success',
        'message' => 'Settings saved.',
        'data'    => ['next_step' => $current_step + 1],
    ];
}

/**
 * Validate required fields and mark the wizard as completed.
 * Sets wizard_completed=1 on both the tenant DB and saas_tenants.
 *
 * @param PDO   $pdo       SaaS DB connection
 * @param int   $tenant_id From session
 * @param array $data      (unused)
 * @return array
 */
function handle_saas_complete_wizard(PDO $pdo, int $tenant_id, array $data): array
{
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard complete: cannot connect to tenant DB for tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database. Please try again.'];
    }

    // Read settings from tenant DB to validate
    $rows = $t_pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $get = fn(string $key): string => (string) ($rows[$key] ?? '');

    // Mandatory fields
    $required = [
        'company_name'                        => 'HOA / Subdivision Name',
        'hoa_contact_email'                   => 'HOA Contact Email',
        'dues_billing_mode'                   => 'Billing Mode (per sqm or flat rate)',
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

    // Validate billing rate
    $mode = $get('dues_billing_mode');
    if ($mode === 'per_sqm' && (float) $get('pesos_per_sqm') <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please set the per-sqm billing rate in Step 2.'];
    }
    if ($mode === 'flat_rate' && (float) $get('flat_rate_amount') <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Please set the flat rate amount in Step 2.'];
    }

    // Seed products_services catalog with mandatory products
    $pt = ($mode === 'flat_rate') ? 'fixed' : 'per_sqm';
    $ua = ($pt === 'fixed') ? $get('flat_rate_amount') : $get('pesos_per_sqm');
    if ((float)$ua > 0) {
        $t_pdo->prepare(
            "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, is_recurring, recurrence_interval, status, sort_order)
             VALUES ('MONTHLY_DUES', 'Monthly Dues', 'Regular monthly homeowner association dues', 'dues', ?, ?, 1, 'monthly', 'active', 1)
             ON DUPLICATE KEY UPDATE pricing_type = VALUES(pricing_type), unit_amount = VALUES(unit_amount)"
        )->execute([$pt, $ua]);
    }

    $mem = $get('membership_fee_per_sqm');
    if ((float)$mem <= 0) {
        $mem = bcmul((string)($ua ?: '8.00'), '4', 2);
    }
    $t_pdo->prepare(
        "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, status, sort_order)
         VALUES ('MEMBERSHIP_FEE', 'Membership Fee', 'One-time HOA membership fee calculated per square meter', 'fee', 'per_sqm', ?, 'active', 2)
         ON DUPLICATE KEY UPDATE id = id"
    )->execute([$mem]);

    $bondDefaults = [
        ['BOND_INTERIOR', 'Construction Bond - Interior', 'Refundable construction bond for interior renovations', 'bond', '10000.00', 3],
        ['BOND_EXTERIOR', 'Construction Bond - Exterior', 'Refundable construction bond for exterior renovations', 'bond', '20000.00', 4],
    ];
    foreach ($bondDefaults as [$bCode, $bName, $bDesc, $bCat, $bAmt, $bSort]) {
        $t_pdo->prepare(
            "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, status, sort_order)
             VALUES (?, ?, ?, ?, 'fixed', ?, 'active', ?)
             ON DUPLICATE KEY UPDATE id = id"
        )->execute([$bCode, $bName, $bDesc, $bCat, $bAmt, $bSort]);
    }

    // Mark completed in tenant DB
    $t_pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('setup_wizard_completed', '1')
         ON DUPLICATE KEY UPDATE setting_value = '1'"
    )->execute();

    // Mark completed in saas_tenants (authoritative flag for tenant resolver)
    $pdo->prepare('UPDATE saas_tenants SET wizard_completed = 1, updated_at = NOW() WHERE id = ?')
        ->execute([$tenant_id]);

    // Clear subscription cache so tenant resolver picks up new state
    $slug_stmt = $pdo->prepare('SELECT slug FROM saas_tenants WHERE id = ? LIMIT 1');
    $slug_stmt->execute([$tenant_id]);
    $slug = $slug_stmt->fetchColumn();
    if ($slug) {
        $db_slug = str_replace('-', '_', $slug);
        @unlink('/tmp/hoaph_sub_' . $db_slug . '.json');
    }

    return [
        'status'  => 'success',
        'message' => 'Setup complete! Your HOA system is ready to use.',
    ];
}

/**
 * Skip the wizard with minimal validation (critical fields only).
 *
 * @param PDO   $pdo       SaaS DB connection
 * @param int   $tenant_id From session
 * @param array $data      (unused)
 * @return array
 */
function handle_saas_skip_wizard(PDO $pdo, int $tenant_id, array $data): array
{
    try {
        $t_pdo = get_tenant_pdo($pdo, $tenant_id);
    } catch (\Throwable $e) {
        error_log("SaaS wizard skip: cannot connect to tenant DB for tenant {$tenant_id}: " . $e->getMessage());
        http_response_code(503);
        return ['status' => 'error', 'message' => 'Cannot connect to your HOA database. Please try again.'];
    }

    $rows = $t_pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $get = fn(string $key): string => (string) ($rows[$key] ?? '');

    $critical = [
        'company_name'                        => 'HOA / Subdivision Name',
        'hoa_billing_start_month'             => 'HOA Billing Start Month',
        'hoa_billing_start_year'              => 'HOA Billing Start Year',
        'delinquency_unpaid_months_threshold' => 'Delinquency Threshold',
    ];

    $missing = [];
    foreach ($critical as $key => $label) {
        $value = $get($key);
        if ($value === '' || $value === 'My HOA') {
            $missing[] = $label;
        }
    }

    if (!empty($missing)) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Even when skipping, these are required: ' . implode(', ', $missing) . '.',
        ];
    }

    // Mark completed in both places
    $t_pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('setup_wizard_completed', '1')
         ON DUPLICATE KEY UPDATE setting_value = '1'"
    )->execute();

    $pdo->prepare('UPDATE saas_tenants SET wizard_completed = 1, updated_at = NOW() WHERE id = ?')
        ->execute([$tenant_id]);

    // Clear cache
    $slug_stmt = $pdo->prepare('SELECT slug FROM saas_tenants WHERE id = ? LIMIT 1');
    $slug_stmt->execute([$tenant_id]);
    $slug = $slug_stmt->fetchColumn();
    if ($slug) {
        $db_slug = str_replace('-', '_', $slug);
        @unlink('/tmp/hoaph_sub_' . $db_slug . '.json');
    }

    return [
        'status'  => 'success',
        'message' => 'Setup skipped. You can configure these settings later from within your HOA system.',
    ];
}
