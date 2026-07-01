<?php
declare(strict_types=1);

/**
 * Setup Wizard Module — First-login configuration for new HOA tenants.
 *
 * Guides the superadmin through essential HOA settings in a step-by-step flow:
 *   1. HOA Identity (name, address, contact, logo)
 *   2. Billing Mode & Cutoff
 *   3. Penalties & Late Fees
 *   4. Payment Reminders & Collections
 *   5. Email / SMTP Setup
 *   6. Module Toggles
 *   7. Review & Launch
 */

// ── Constants ────────────────────────────────────────────────────────────────

/** Settings keys that the wizard may write (whitelist for security). */
const WIZARD_ALLOWED_KEYS = [
    // Step 1: HOA Identity
    'company_name', 'hoa_address', 'hoa_contact_email', 'hoa_contact_phone',
    'tin_id', 'dhsud_registration_number', 'logo', 'logo_url', 'website_title',

    // Step 2: Billing
    'dues_billing_mode', 'pesos_per_sqm', 'flat_rate_amount',
    'soa_cutoff_day', 'esoa_generation_mode',
    'hoa_billing_start_month', 'hoa_billing_start_year',
    'delinquency_unpaid_months_threshold',
    'reserve_fund_percentage',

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
    'module_neighborhood_map_enabled', 'module_owners_enabled',
    'module_tenants_enabled', 'module_facilities_enabled',
    'module_gate_passes_enabled', 'module_dhsud_reports_enabled',
    'module_products_services_enabled', 'module_discount_rules_enabled',
    'module_dues_matrix_enabled',

    // Step 7: Completion flag
    'setup_wizard_completed',

    // ── Wizard v2 (10-step redesign — feature #98) extensions ──
    // Structured address (Step 1)
    'hoa_address_street', 'hoa_address_barangay', 'hoa_address_city',
    'hoa_address_province', 'hoa_address_zip',
    'hoa_fiscal_year_start_month', 'hoa_timezone',
    // Billing extras (Step 4)
    'dues_due_day_offset',
    // Penalty extras (Step 5)
    'penalty_effective_date',
    // Email extras (Step 6)
    'smtp_from_name', 'smtp_reply_to',
    // Reminders extras (Step 7)
    'reminder_language',
    // Per-step completion stamps (Steps 1-10)
    'wizard_step_identity_completed_at', 'wizard_step_officers_completed_at',
    'wizard_step_team_completed_at', 'wizard_step_billing_completed_at',
    'wizard_step_penalties_completed_at', 'wizard_step_email_completed_at',
    'wizard_step_reminders_completed_at', 'wizard_step_modules_completed_at',
    'wizard_step_properties_completed_at', 'wizard_step_review_completed_at',
];

/** Validation rules for specific keys. */
const WIZARD_VALIDATION = [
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
    'enable_products_catalog'              => ['type' => 'bool'],
    'module_properties_enabled'            => ['type' => 'bool'],
    'module_payments_enabled'              => ['type' => 'bool'],
    'module_payment_proofs_enabled'        => ['type' => 'bool'],
    'module_expenses_enabled'              => ['type' => 'bool'],
    'module_budget_enabled'                => ['type' => 'bool'],
    'module_refunds_enabled'               => ['type' => 'bool'],
    'module_bookings_enabled'              => ['type' => 'bool'],
    'module_violations_enabled'            => ['type' => 'bool'],
    'module_concerns_enabled'              => ['type' => 'bool'],
    'module_construction_permits_enabled'  => ['type' => 'bool'],
    'module_invoices_enabled'              => ['type' => 'bool'],
    'module_chart_of_accounts_enabled'     => ['type' => 'bool'],
    'module_journal_entries_enabled'       => ['type' => 'bool'],
    'module_fund_transfers_enabled'        => ['type' => 'bool'],
    'module_transaction_history_enabled'   => ['type' => 'bool'],
    'module_financial_reports_enabled'     => ['type' => 'bool'],
    'module_announcements_enabled'         => ['type' => 'bool'],
    'module_communications_enabled'        => ['type' => 'bool'],
    'module_events_enabled'                => ['type' => 'bool'],
    'module_stickers_enabled'              => ['type' => 'bool'],
    'module_maintenance_enabled'           => ['type' => 'bool'],
    'module_rentals_enabled'               => ['type' => 'bool'],
    'module_inventory_enabled'             => ['type' => 'bool'],
    'module_owners_enabled'                => ['type' => 'bool'],
    'module_property_transfer_enabled'     => ['type' => 'bool'],
    'module_neighborhood_map_enabled'      => ['type' => 'bool'],
    'module_tenants_enabled'               => ['type' => 'bool'],
    'module_facilities_enabled'            => ['type' => 'bool'],
    'module_gate_passes_enabled'           => ['type' => 'bool'],
    'module_dhsud_reports_enabled'         => ['type' => 'bool'],
    'module_products_services_enabled'     => ['type' => 'bool'],
    'module_discount_rules_enabled'        => ['type' => 'bool'],
    'module_dues_matrix_enabled'           => ['type' => 'bool'],
    'dhsud_registration_number'            => ['max' => 100],
    'reserve_fund_percentage'              => ['type' => 'decimal', 'min' => 0, 'max' => 100],
    'penalty_trigger_day'                  => ['type' => 'int', 'min' => 1, 'max' => 28],
    'penalty_compounding'                  => ['enum' => ['simple', 'compound']],
    'setup_wizard_completed'               => ['type' => 'bool'],

    // ── Wizard v2 extensions ──
    'hoa_address_street'                   => ['max' => 200],
    'hoa_address_barangay'                 => ['max' => 100],
    'hoa_address_city'                     => ['max' => 100],
    'hoa_address_province'                 => ['max' => 100],
    'hoa_address_zip'                      => ['max' => 20],
    'hoa_fiscal_year_start_month'          => ['type' => 'int', 'min' => 1, 'max' => 12],
    'hoa_timezone'                         => ['max' => 64],
    'dues_due_day_offset'                  => ['type' => 'int', 'min' => 0, 'max' => 60],
    'penalty_effective_date'               => ['max' => 10],
    'smtp_from_name'                       => ['max' => 100],
    'smtp_reply_to'                        => ['max' => 255],
    'reminder_language'                    => ['enum' => ['en', 'fil']],
    'wizard_step_identity_completed_at'    => ['max' => 25],
    'wizard_step_officers_completed_at'    => ['max' => 25],
    'wizard_step_team_completed_at'        => ['max' => 25],
    'wizard_step_billing_completed_at'     => ['max' => 25],
    'wizard_step_penalties_completed_at'   => ['max' => 25],
    'wizard_step_email_completed_at'       => ['max' => 25],
    'wizard_step_reminders_completed_at'   => ['max' => 25],
    'wizard_step_modules_completed_at'     => ['max' => 25],
    'wizard_step_properties_completed_at'  => ['max' => 25],
    'wizard_step_review_completed_at'      => ['max' => 25],
];

// ── Handlers ─────────────────────────────────────────────────────────────────

function handle_get_setup_wizard(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $all = get_all_settings($pdo);

    $wizard_settings = array_intersect_key($all, array_flip(WIZARD_ALLOWED_KEYS));

    // Mask SMTP password
    if (isset($wizard_settings['smtp_pass'])
        && $wizard_settings['smtp_pass'] !== ''
        && $wizard_settings['smtp_pass'] !== 'demo_placeholder'
    ) {
        $wizard_settings['smtp_pass'] = '••••••••';
    }

    $is_completed = ($all['setup_wizard_completed'] ?? '0') === '1';
    $step = determine_wizard_step($wizard_settings);

    return [
        'status' => 'success',
        'data'   => [
            'completed' => $is_completed,
            'settings'  => $wizard_settings,
            'step'      => $step,
            'policy_help' => [
                'hoa_billing_start' => 'Set the HOA billing start month/year before encoding your first property. Monthly dues will never be generated before this HOA start date.',
                'acceptance_floor' => 'Per-property dues begin at the later date between the homeowner acceptance month and the HOA billing start month.',
                'delinquency_threshold' => 'Set the unpaid-month threshold used to tag a property as delinquent (for example, 4 months).',
                'ra_9904_note' => 'Use these controls to align your collection workflow and notices with your HOA policy standards and RA 9904 governance practices.',
            ],
        ],
    ];
}

function handle_save_setup_wizard(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $settings_input = $data['settings'] ?? [];
    $current_step   = (int)($data['step'] ?? 0);

    if (empty($settings_input) || !is_array($settings_input)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No settings provided.'];
    }

    $clean = [];
    $validation_errors = [];

    foreach ($settings_input as $key => $value) {
        $key = (string)$key;

        if (!in_array($key, WIZARD_ALLOWED_KEYS, true)) {
            continue;
        }

        $error = validate_wizard_setting($key, $value);
        if ($error !== null) {
            $validation_errors[] = $error;
            continue;
        }

        $clean[$key] = sanitize_wizard_value($key, $value);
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

    $stmt = $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );

    $pdo->beginTransaction();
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

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log("Setup wizard save error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save settings. Please try again.'];
    }

    // Rebuild MySQL event if cutoff changed
    if (isset($clean['soa_cutoff_day']) && function_exists('apply_arrears_event')) {
        apply_arrears_event($pdo);
    }

    // Sync billing rates to products_services catalog when Step 2 is saved
    if ($current_step === 2) {
        $mode       = $clean['dues_billing_mode'] ?? get_setting($pdo, 'dues_billing_mode') ?? 'per_sqm';
        $per_sqm    = $clean['pesos_per_sqm'] ?? get_setting($pdo, 'pesos_per_sqm') ?? '0';
        $flat_rate  = $clean['flat_rate_amount'] ?? get_setting($pdo, 'flat_rate_amount') ?? '0';
        $pt         = ($mode === 'flat_rate') ? 'fixed' : 'per_sqm';
        $ua         = ($pt === 'fixed') ? $flat_rate : $per_sqm;

        if ((float)$ua > 0) {
            $pdo->prepare(
                "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, is_recurring, recurrence_interval, status, is_system, sort_order)
                 VALUES ('MONTHLY_DUES', 'Monthly Dues', 'Regular monthly homeowner association dues', 'dues', ?, ?, 1, 'monthly', 'active', 1, 1)
                 ON DUPLICATE KEY UPDATE pricing_type = VALUES(pricing_type), unit_amount = VALUES(unit_amount), is_system = 1"
            )->execute([$pt, $ua]);
        }
    }

    log_action(
        $pdo,
        $user_id,
        'SETUP_WIZARD_SAVE',
        "Setup wizard step {$current_step} saved. Keys: " . implode(', ', array_keys($clean))
    );

    return [
        'status'  => 'success',
        'message' => 'Settings saved.',
        'data'    => ['next_step' => $current_step + 1],
    ];
}

function handle_complete_setup_wizard(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // Mandatory fields that MUST be set before the system can operate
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
        $value = get_setting($pdo, $key);
        if ($value === null || $value === '' || $value === 'My HOA' || $value === 'greenfieldhoa@example.com') {
            $missing[] = $label;
        }
    }

    if (!empty($missing)) {
        http_response_code(400);
        return [
            'status' => 'error',
            'message' => 'Please complete the following required settings before launching: ' . implode(', ', $missing) . '.',
        ];
    }

    // Validate billing rate is set — check catalog first, then settings
    $duesProduct = $pdo->prepare(
        "SELECT unit_amount, pricing_type FROM products_services WHERE code = 'MONTHLY_DUES' AND status = 'active' LIMIT 1"
    );
    $duesProduct->execute();
    $duesRow = $duesProduct->fetch(PDO::FETCH_ASSOC);

    if (!$duesRow || (float)$duesRow['unit_amount'] <= 0) {
        // Try to seed from settings as last resort
        $mode      = get_setting($pdo, 'dues_billing_mode') ?: 'per_sqm';
        $per_sqm   = get_setting($pdo, 'pesos_per_sqm') ?: '0';
        $flat_rate = get_setting($pdo, 'flat_rate_amount') ?: '0';
        $pt = ($mode === 'flat_rate') ? 'fixed' : 'per_sqm';
        $ua = ($pt === 'fixed') ? $flat_rate : $per_sqm;

        if ((float)$ua <= 0) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Please set the billing rate in Step 2 before launching.'];
        }

        $pdo->prepare(
            "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, is_recurring, recurrence_interval, status, is_system, sort_order)
             VALUES ('MONTHLY_DUES', 'Monthly Dues', 'Regular monthly homeowner association dues', 'dues', ?, ?, 1, 'monthly', 'active', 1, 1)
             ON DUPLICATE KEY UPDATE pricing_type = VALUES(pricing_type), unit_amount = VALUES(unit_amount), is_system = 1"
        )->execute([$pt, $ua]);
    }

    // Ensure MEMBERSHIP_FEE exists (derive from dues if not set)
    $memCheck = $pdo->prepare("SELECT id FROM products_services WHERE code = 'MEMBERSHIP_FEE' AND status = 'active' LIMIT 1");
    $memCheck->execute();
    if (!$memCheck->fetch()) {
        $duesRow  = $duesRow ?: ['unit_amount' => $ua ?? '8.00'];
        $memRate  = get_setting($pdo, 'membership_fee_per_sqm') ?: bcmul((string)$duesRow['unit_amount'], '4', 2);
        $pdo->prepare(
            "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, status, is_system, sort_order)
             VALUES ('MEMBERSHIP_FEE', 'Membership Fee', 'One-time HOA membership fee calculated per square meter', 'fee', 'per_sqm', ?, 'active', 1, 2)
             ON DUPLICATE KEY UPDATE unit_amount = CASE WHEN unit_amount <= 0 THEN VALUES(unit_amount) ELSE unit_amount END, is_system = 1"
        )->execute([$memRate]);
    }

    // Ensure bond products exist with defaults
    $bondDefaults = [
        ['BOND_INTERIOR', 'Construction Bond - Interior', 'Refundable construction bond for interior renovations', 'bond', '10000.00', 3],
        ['BOND_EXTERIOR', 'Construction Bond - Exterior', 'Refundable construction bond for exterior renovations', 'bond', '20000.00', 4],
    ];
    foreach ($bondDefaults as [$bCode, $bName, $bDesc, $bCat, $bAmt, $bSort]) {
        $pdo->prepare(
            "INSERT INTO products_services (code, name, description, category, pricing_type, unit_amount, status, is_system, sort_order)
             VALUES (?, ?, ?, ?, 'fixed', ?, 'active', 1, ?)
             ON DUPLICATE KEY UPDATE id = id, is_system = 1"
        )->execute([$bCode, $bName, $bDesc, $bCat, $bAmt, $bSort]);
    }

    $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('setup_wizard_completed', '1')
         ON DUPLICATE KEY UPDATE setting_value = '1'"
    )->execute();

    log_action($pdo, $user_id, 'SETUP_WIZARD_COMPLETE', "HOA setup wizard completed.");

    return [
        'status'  => 'success',
        'message' => 'Setup complete! Your HOA system is ready to use.',
    ];
}

function handle_skip_setup_wizard(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // Even when skipping, the absolute minimum must be set:
    // company_name, billing_start_month/year, delinquency_threshold
    $critical = [
        'company_name'                        => 'HOA / Subdivision Name',
        'hoa_billing_start_month'             => 'HOA Billing Start Month',
        'hoa_billing_start_year'              => 'HOA Billing Start Year',
        'delinquency_unpaid_months_threshold' => 'Delinquency Threshold',
    ];

    $missing = [];
    foreach ($critical as $key => $label) {
        $value = get_setting($pdo, $key);
        if ($value === null || $value === '' || $value === 'My HOA') {
            $missing[] = $label;
        }
    }

    if (!empty($missing)) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Even when skipping, these are required for the system to work: ' . implode(', ', $missing) . '. Please complete at least Steps 1 and 2.',
        ];
    }

    $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('setup_wizard_completed', '1')
         ON DUPLICATE KEY UPDATE setting_value = '1'"
    )->execute();

    log_action($pdo, $user_id, 'SETUP_WIZARD_SKIPPED', "HOA setup wizard was skipped. Defaults applied.");

    return [
        'status'  => 'success',
        'message' => 'Wizard skipped. You can configure settings anytime from the Settings page.',
    ];
}

function handle_test_wizard_smtp(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // Rate limit: max 5 SMTP tests per 15 minutes
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM audit_log
         WHERE user_id = ? AND action = 'SMTP_TEST'
         AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $stmt->execute([$user_id]);
    if ((int)$stmt->fetchColumn() >= 5) {
        http_response_code(429);
        return ['status' => 'error', 'message' => 'Too many SMTP tests. Please wait 15 minutes.'];
    }

    $host       = trim($data['smtp_host'] ?? '');
    $port       = (int)($data['smtp_port'] ?? 587);
    $secure     = $data['smtp_secure'] ?? 'tls';
    $user       = trim($data['smtp_user'] ?? '');
    $pass       = $data['smtp_pass'] ?? '';
    $test_email = trim($data['test_email'] ?? '');

    if (empty($host) || empty($user) || empty($pass)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'SMTP host, username, and password are required.'];
    }

    // SSRF protection: block private/reserved IP ranges
    $resolved_ip = gethostbyname($host);
    if ($resolved_ip !== $host) {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($resolved_ip, FILTER_VALIDATE_IP, $flags)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'SMTP host must not resolve to a private or reserved IP address.'];
        }
    }

    if (!empty($test_email) && !filter_var($test_email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid test email address.'];
    }

    if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Email library (PHPMailer) not available on this server.'];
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

        if (empty($test_email)) {
            $mail->smtpConnect();
            $mail->smtpClose();

            log_action($pdo, $user_id, 'SMTP_TEST', "SMTP connection test to {$host}:{$port} succeeded.");
            return [
                'status'  => 'success',
                'message' => 'SMTP connection successful! Server responded correctly.',
            ];
        }

        // Send actual test email
        $settings = get_all_settings($pdo);
        $hoa_name_raw = $settings['company_name'] ?? 'HOA Admin';
        $hoa_name_safe = htmlspecialchars($hoa_name_raw, ENT_QUOTES, 'UTF-8');

        $mail->setFrom($user, strip_tags($hoa_name_raw));
        $mail->addAddress($test_email);
        $mail->isHTML(true);
        $mail->Subject = "[" . strip_tags($hoa_name_raw) . "] Email Configuration Test";
        $mail->Body = '<div style="font-family:Arial,sans-serif;max-width:500px;margin:0 auto;padding:20px;">'
            . '<h2 style="color:#16a34a;">&#9989; Email is working!</h2>'
            . '<p>This is a test email from <strong>' . $hoa_name_safe . '</strong>\'s setup wizard.</p>'
            . '<p style="color:#64748b;font-size:0.85em;">Sent at: ' . date('F j, Y g:i A') . '</p>'
            . '</div>';
        $mail->AltBody = "Email is working! Test from {$hoa_name_raw} setup wizard. Sent at: " . date('F j, Y g:i A');
        $mail->send();

        log_action($pdo, $user_id, 'SMTP_TEST', "SMTP test email sent to: {$test_email}");
        return [
            'status'  => 'success',
            'message' => "Test email sent to {$test_email}. Check your inbox!",
        ];
    } catch (\Throwable $e) {
        log_action($pdo, $user_id, 'SMTP_TEST', 'SMTP test failed (connection only)');

        // Sanitize error — never expose credentials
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

// ── Helpers ──────────────────────────────────────────────────────────────────

function validate_wizard_setting(string $key, mixed $value): ?string
{
    $rules = WIZARD_VALIDATION[$key] ?? null;
    if ($rules === null) {
        return null;
    }

    $value = (string)$value;

    if (isset($rules['type'])) {
        switch ($rules['type']) {
            case 'email':
                if (!empty($value) && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    return "{$key}: invalid email address.";
                }
                break;

            case 'url':
                if (!empty($value)) {
                    $parsed = parse_url($value);
                    if (!$parsed || !in_array($parsed['scheme'] ?? '', ['http', 'https'], true)) {
                        return "{$key}: must be a valid http or https URL.";
                    }
                }
                break;

            case 'int':
                if (!preg_match('/^-?\d+$/', $value)) {
                    return "{$key}: must be an integer.";
                }
                $int_val = (int)$value;
                if (isset($rules['min']) && $int_val < $rules['min']) {
                    return "{$key}: minimum value is {$rules['min']}.";
                }
                if (isset($rules['max']) && $int_val > $rules['max']) {
                    return "{$key}: maximum value is {$rules['max']}.";
                }
                break;

            case 'decimal':
                if (!is_numeric($value)) {
                    return "{$key}: must be a number.";
                }
                $float_val = (float)$value;
                if (isset($rules['min']) && $float_val < $rules['min']) {
                    return "{$key}: minimum value is {$rules['min']}.";
                }
                if (isset($rules['max']) && $float_val > $rules['max']) {
                    return "{$key}: maximum value is {$rules['max']}.";
                }
                break;

            case 'bool':
                if (!in_array($value, ['0', '1', 'true', 'false', ''], true)) {
                    return "{$key}: must be 0 or 1.";
                }
                break;
        }
    }

    if (isset($rules['enum'])) {
        if (!in_array($value, $rules['enum'], true)) {
            return "{$key}: must be one of " . implode(', ', $rules['enum']) . ".";
        }
    }

    if (isset($rules['max'])) {
        if (mb_strlen($value) > $rules['max']) {
            return "{$key}: maximum length is {$rules['max']} characters.";
        }
    }

    return null;
}

function sanitize_wizard_value(string $key, mixed $value): string
{
    $value = (string)$value;
    $rules = WIZARD_VALIDATION[$key] ?? [];

    if (($rules['type'] ?? '') === 'bool') {
        return in_array($value, ['1', 'true'], true) ? '1' : '0';
    }

    // Don't trim SMTP passwords (may have intentional spaces)
    if (!in_array($key, ['smtp_pass'], true)) {
        $value = trim($value);
    }

    if (($rules['type'] ?? '') === 'decimal') {
        return number_format((float)$value, 2, '.', '');
    }

    return $value;
}

function determine_wizard_step(array $settings): int
{
    // Step 1: HOA Identity — company_name and contact email are mandatory
    if (empty($settings['company_name'])
        || $settings['company_name'] === 'My HOA'
        || empty($settings['hoa_contact_email'])
        || $settings['hoa_contact_email'] === 'greenfieldhoa@example.com'
    ) {
        return 1;
    }

    // Step 2: Billing — mode, start date, delinquency threshold mandatory
    if (empty($settings['dues_billing_mode'])
        || empty($settings['hoa_billing_start_month'])
        || empty($settings['hoa_billing_start_year'])
        || empty($settings['delinquency_unpaid_months_threshold'])
    ) {
        return 2;
    }

    // Steps 3-6 are optional — always land on next unconfigured step,
    // but never block (user can skip these)

    // Step 3: Penalties — check if explicitly configured
    if (!isset($settings['penalty_enabled'])) {
        return 3;
    }

    // Step 4: Reminders
    if (!isset($settings['overdue_reminder_enabled'])) {
        return 4;
    }

    // Step 5: SMTP
    if (empty($settings['smtp_host'])
        || $settings['smtp_host'] === 'smtp.example.com'
        || empty($settings['smtp_user'])
        || $settings['smtp_user'] === 'greenfieldhoa@example.com'
    ) {
        return 5;
    }

    // Step 6: Modules
    if (!isset($settings['module_properties_enabled'])) {
        return 6;
    }

    // All steps configured — go to review
    return 7;
}
