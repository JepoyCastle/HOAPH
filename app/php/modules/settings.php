<?php
declare(strict_types=1);

/**
 * Settings module.
 *
 * System settings, module config, portal settings, arrears event, and data import.
 */

/**
 * Save system settings (superadmin only).
 *
 * Handles checkbox fields, logo upload, and MySQL event rebuild on cutoff change.
 *
 * @return array{status: string, message: string}
 */
function handle_save_settings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    // Support both FormData ($_POST) and JSON sources
    $settingsData = !empty($data) ? $data : $_POST;

    // SECURITY: Allowlist of setting keys that may be written via this endpoint.
    // Keys not in this list are silently rejected to prevent mass-assignment / key injection.
    $allowedKeys = [
        // HOA Identity
        'company_name', 'hoa_name', 'hoa_address', 'hoa_contact_email', 'hoa_contact_phone',
        'tin_id', 'website_title', 'logo', 'logo_url', 'logo_path',
        'dhsud_registration_number',
        // Billing configuration (pricing keys managed via Products & Services catalog)
        'prorate_first_month', 'esoa_generation_mode',
        'soa_cutoff_day', 'soa_cutoff_time',
        'hoa_billing_start_month', 'hoa_billing_start_year',
        'delinquency_unpaid_months_threshold', 'membership_fee_affects_standing',
        'reserve_fund_percentage',
        // Membership (fee amount managed via Products & Services catalog)
        'enable_membership_fee', 'reset_membership_on_owner_change',
        // Penalties
        'penalty_enabled', 'penalty_type', 'penalty_rate', 'penalty_grace_days',
        'penalty_cap_pct', 'penalty_trigger_day', 'penalty_compounding',
        'auto_calculate_late_fees', 'late_fee_percentage', 'late_fee_cap_days',
        // Payment terms
        'payment_terms_good_standing',
        // SMTP / Email
        'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass',
        // Automation / Cron
        'cron_billing_enabled', 'overdue_reminder_enabled', 'overdue_reminder_day',
        'overdue_reminder_frequency', 'enable_collection_tracking',
        'auto_recalculate_arrears', 'auto_normalize_arrears', 'auto_gap_fill',
        'recurring_invoices_enabled', 'recurring_invoice_day', 'recurring_invoice_status',
        'invoice_history_mode', 'invoice_history_backfill_at',
        // Legal templates
        'legal_soa_disclaimer', 'legal_delinquency_notice',
        'legal_email_confidentiality', 'legal_dpa_notice',
        // Onboarding
        'onboarding_dismissed', 'setup_wizard_completed',
        // Module-level settings (mod_*)
        'mod_announcements_default_priority', 'mod_announcements_auto_expire_days',
        'mod_announcements_require_category',
        'mod_events_allow_recurring', 'mod_events_default_category',
        'mod_events_require_end_date', 'mod_events_max_rsvp_default',
        'mod_bookings_advance_days', 'mod_bookings_allow_same_day',
        'mod_bookings_auto_approve', 'mod_bookings_max_duration_hours',
        'mod_bookings_min_advance_hours', 'mod_bookings_cancellation_hours',
        'mod_bookings_quiet_hours_start', 'mod_bookings_quiet_hours_end',
        'mod_inventory_low_stock_threshold', 'mod_inventory_track_depreciation',
        'mod_expenses_require_receipt', 'mod_expenses_budget_warning_pct',
        'mod_maintenance_sla_urgent', 'mod_maintenance_sla_high',
        'mod_maintenance_sla_medium', 'mod_maintenance_sla_low',
        'mod_stickers_validity_months', 'mod_stickers_max_per_property',
        'mod_comms_auto_archive_days',
        'mod_reports_auto_generate', 'mod_reports_generate_day',
        // Payments behavior
        'mod_payments_default_method', 'mod_payments_require_reference',
        'mod_payments_allow_backdate', 'mod_payments_max_backdate_days',
        'mod_payments_or_prefix', 'mod_payments_or_pad_width',
        // Event bus (H1) — feature flag for staged rollout
        'mod_event_bus_enabled',
        // Violations behavior
        'mod_violations_require_photo', 'mod_violations_default_fine',
        'mod_violations_auto_escalate_days', 'mod_violations_grace_period_days',
        // Gate passes behavior
        'mod_gatepass_validity_hours', 'mod_gatepass_require_homeowner_approval',
        'mod_gatepass_max_per_day',
        // PH-specific arrears / invoice schedule
        'mod_arrears_grace_period_days', 'mod_arrears_late_fee_mode',
        'mod_arrears_late_fee_pct', 'mod_arrears_late_fee_flat',
        'mod_arrears_compounding', 'mod_invoices_due_day',
        'mod_invoices_auto_generate_day',
        'mod_billing_period_offset',
        // PH-specific construction permits / bonds
        'mod_permits_max_duration_days', 'mod_permits_require_neighbor_consent',
        'mod_permits_working_hours_start', 'mod_permits_working_hours_end',
        'mod_bonds_refund_after_days', 'mod_bonds_inspection_required',
        // Portal / good-standing
        'mod_portal_show_balance', 'mod_portal_allow_online_payment',
        'mod_good_standing_max_arrears_months',
        // Module enable/disable flags (post-wizard editing)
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
        'module_gate_passes_enabled', 'module_dhsud_reports_enabled', 'module_dhsud_filing_enabled',
        'module_products_services_enabled', 'module_discount_rules_enabled',
        'module_dues_matrix_enabled', 'module_bonds_enabled',
        'module_fines_enabled', 'module_letter_templates_enabled',
        'module_portal_users_enabled', 'module_guard_accounts_enabled',
        // ---- Display & Regional preferences (UI-only persistence) ----
        'default_theme', 'default_page_size', 'sidebar_collapse_default',
        'currency_symbol', 'decimal_places', 'date_format', 'week_start_day',
        'business_hours_start', 'business_hours_end',
        // ---- Security & Access policy ----
        'password_min_length', 'password_expiry_days', 'password_require_complexity',
        'require_2fa_admins', 'audit_log_retention_days',
        'max_login_attempts', 'lockout_duration_minutes',
        // ---- Notification preferences ----
        'notify_payment_received', 'notify_new_homeowner', 'notify_construction_permit',
        'notify_gate_pass', 'admin_notification_emails', 'quiet_hours_start', 'quiet_hours_end',
        // ---- Setup Wizard v2 (#98) — structured address, fiscal year, timezone ----
        'hoa_address_street', 'hoa_address_barangay', 'hoa_address_city',
        'hoa_address_province', 'hoa_address_zip',
        'hoa_fiscal_year_start_month', 'hoa_timezone',
        'dues_due_day_offset', 'penalty_effective_date',
        'smtp_from_name', 'smtp_reply_to', 'reminder_language',
        'dpa_consent_accepted_at', 'dpa_consent_accepted_by',
        'terms_accepted_at', 'terms_accepted_by', 'terms_version',
    ];

    $checkboxKeys = ['enable_membership_fee', 'reset_membership_on_owner_change', 'payment_terms_good_standing'];

    // The billing-month rule has exactly three answers; anything else would silently fall back to "prior".
    // Checked before any write so a bad value saves nothing at all.
    if (array_key_exists('mod_billing_period_offset', $settingsData)
        && !in_array($settingsData['mod_billing_period_offset'], ['prior', 'current', 'advance'], true)) {
        http_response_code(422);
        return ['status' => 'error', 'message' => "Choose when each month's dues are billed: the month after, the same month, or the month before."];
    }

    foreach ($settingsData as $key => $value) {
        if ($key === 'logo' || $key === 'action') {
            continue;
        }
        if (!in_array($key, $allowedKeys, true)) {
            error_log('[settings] Rejected unknown setting key: ' . $key);
            continue;
        }
        // Checkbox fields: if present, force '1'
        if (in_array($key, $checkboxKeys, true)) {
            $value = '1';
        }
        if ($key === 'smtp_pass') {
            $value = (string)$value;
            if ($value === '' || str_starts_with($value, '•') || $value === '********') {
                continue;
            }
        }
        $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = ?"
        )->execute([$key, $value, $value]);
    }

    // Unset checkbox keys if not submitted (means unchecked)
    foreach ($checkboxKeys as $ck) {
        if (!isset($settingsData[$ck])) {
            $pdo->prepare("UPDATE settings SET setting_value = '0' WHERE setting_key = ?")->execute([$ck]);
        }
    }

    // Logo upload
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $upload = validate_and_upload_file('logo', allowed_image_mimes(), '', 'logo_');
        if ($upload['status'] !== 'success') {
            http_response_code(400);
            return $upload;
        }
        $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'logo'")->execute([$upload['path']]);

        // Auto-set logo_url to the full public URL (used in emails)
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $public_url = $scheme . '://' . $host . '/' . ltrim($upload['path'], '/');
        $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'logo_url'")->execute([$public_url]);
    }

    log_action($pdo, $user_id, 'SETTINGS_UPDATE', 'System settings were updated.');

    // Rebuild MySQL event if SOA cutoff or the billing-month rule changed
    if (isset($settingsData['soa_cutoff_day']) || isset($settingsData['soa_cutoff_time']) || isset($settingsData['mod_billing_period_offset'])) {
        if (function_exists('apply_arrears_event')) {
            apply_arrears_event($pdo);
        }
    }

    return ['status' => 'success', 'message' => 'Settings saved.'];
}

/**
 * Save module configuration (enable/disable modules).
 *
 * Only allows keys matching `module_*_enabled` pattern.
 *
 * @return array{status: string, message: string}
 */
function handle_save_module_config(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    // Core modules cannot be disabled
    $coreModules = [
        'module_dashboard_enabled', 'module_properties_enabled', 'module_owners_enabled',
        'module_payments_enabled', 'module_products_services_enabled', 'module_dues_matrix_enabled',
        'module_module_management_enabled',
    ];

    $updated = 0;
    foreach ($data as $key => $value) {
        if ($key === 'action') {
            continue;
        }
        // Only allow module_*_enabled keys
        if (!preg_match('/^module_[a-z_]+_enabled$/', $key)) {
            continue;
        }
        // Reject attempts to disable core modules
        if (in_array($key, $coreModules, true)) {
            continue;
        }
        $val = $value ? '1' : '0';
        $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = ?"
        )->execute([$key, $val, $val]);
        $updated++;
    }

    log_action($pdo, $user_id, 'MODULE_CONFIG_UPDATE', "Updated {$updated} module config settings.");
    return ['status' => 'success', 'message' => 'Module configuration saved.'];
}

/**
 * Save portal settings (whitelisted keys, color validation).
 *
 * @return array{status: string, message: string}
 */
function handle_save_portal_settings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $allowed = [
        'portal_enabled', 'portal_primary_color', 'portal_accent_color',
        'portal_welcome_title', 'portal_welcome_message', 'portal_announcements_enabled',
        'portal_concerns_enabled', 'portal_payments_enabled', 'portal_documents_enabled',
        'portal_events_enabled', 'portal_soa_enabled', 'portal_logo',
    ];

    $updated = 0;
    foreach ($data as $key => $value) {
        if ($key === 'action' || !in_array($key, $allowed, true)) {
            continue;
        }

        // Validate color values
        if (str_contains($key, '_color') && !preg_match('/^#[0-9a-fA-F]{6}$/', $value)) {
            continue; // Skip invalid colors
        }

        $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = ?"
        )->execute([$key, $value, $value]);
        $updated++;
    }

    log_action($pdo, $user_id, 'PORTAL_SETTINGS_UPDATE', "Updated {$updated} portal settings.");
    return ['status' => 'success', 'message' => 'Portal settings saved.'];
}

/**
 * Apply arrears event (rebuild MySQL scheduled event).
 *
 * @return array{status: string, message: string}
 */
function handle_apply_arrears_event(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!function_exists('apply_arrears_event')) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'apply_arrears_event function not available.'];
    }

    apply_arrears_event($pdo);
    log_action($pdo, $user_id, 'ARREARS_EVENT_APPLY', 'Arrears billing event applied.');
    return ['status' => 'success', 'message' => 'Arrears event applied.'];
}

/**
 * Get import template CSV headers for a given type.
 *
 * @return array{status: string, headers: list<string>}|void
 */
function handle_get_import_template(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $type = $_GET['type'] ?? $data['type'] ?? '';

    $templates = [
        'owners'       => ['first_name', 'last_name', 'email', 'phone'],
        'properties'   => ['block', 'lot', 'lot_area', 'model', 'owner_id', 'buyers_acceptance_date', 'move_in_date', 'status', 'is_pasalo'],
        'payments'     => ['block', 'lot', 'payment_type', 'amount', 'or_number', 'payment_date', 'cashier_id', 'processed_by_user_id'],
        'expenses'     => ['expense_date', 'category', 'amount', 'description', 'vendor', 'receipt_number', 'created_by_user_id'],
        'car_stickers' => ['block', 'lot', 'sticker_number', 'plate_number', 'vehicle_make_model', 'year_issued'],
    ];

    if (!isset($templates[$type])) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Unknown import type: ' . $type];
    }

    // Stream CSV template
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="import_template_' . $type . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $templates[$type]);
    fclose($out);
    exit;
}

/**
 * Import data from CSV/XLSX file.
 *
 * Supports: owners, properties, payments, expenses, car_stickers.
 *
 * @return array{status: string, message: string, imported?: int, skipped?: int, errors?: list<string>}
 */
function handle_import_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'File upload failed.'];
    }

    $importType = $_POST['import_type'] ?? '';
    $ext = strtolower(pathinfo($_FILES['import_file']['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'xlsx'], true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Only CSV and XLSX files are supported.'];
    }

    // Parse rows
    $rows = [];
    $headers = [];
    $filePath = $_FILES['import_file']['tmp_name'];

    if ($ext === 'csv') {
        $rows = _import_parse_csv($filePath, $headers);
    } else {
        $rows = _import_parse_xlsx($filePath, $headers);
    }

    if (empty($rows)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No data rows found in file.'];
    }

    // Helper closures
    $resolvePropertyId = function (array $row) use ($pdo): ?int {
        if (!empty($row['property_id'])) {
            return (int)$row['property_id'];
        }
        if (!empty($row['block']) && !empty($row['lot'])) {
            $st = $pdo->prepare("SELECT id FROM properties WHERE block = ? AND lot = ? LIMIT 1");
            $st->execute([$row['block'], $row['lot']]);
            $r = $st->fetchColumn();
            return $r ? (int)$r : null;
        }
        return null;
    };

    $resolveUserId = function ($val) use ($pdo): ?int {
        if (empty($val)) {
            return null;
        }
        if (is_numeric($val)) {
            return (int)$val;
        }
        $st = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $st->execute([$val]);
        $r = $st->fetchColumn();
        return $r ? (int)$r : null;
    };

    $asDate = function ($val): ?string {
        if (empty($val)) {
            return null;
        }
        $ts = strtotime($val);
        return $ts ? date('Y-m-d', $ts) : null;
    };

    $imported = 0;
    $skipped  = 0;
    $errors   = [];
    $touchedProperties = [];

    // ── Property limit enforcement (SaaS plan) ──────────────────────────────
    if ($importType === 'properties') {
        $existingProperties = (int) $pdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
        if ($existingProperties === 0) {
            $hoaStartMonth = (int) (get_setting($pdo, 'hoa_billing_start_month') ?: 0);
            $hoaStartYear = (int) (get_setting($pdo, 'hoa_billing_start_year') ?: 0);
            $delinqThreshold = (int) (get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 0);

            if ($hoaStartMonth < 1 || $hoaStartMonth > 12 || $hoaStartYear < 2000 || $hoaStartYear > 2100 || $delinqThreshold < 1) {
                http_response_code(409);
                return [
                    'status' => 'error',
                    'message' => 'Please complete setup first: set HOA billing start month/year and delinquency threshold before importing your first properties.',
                ];
            }
        }

        $maxStmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'max_properties' LIMIT 1");
        $maxStmt->execute();
        $maxProp = (int) ($maxStmt->fetchColumn() ?: 0);
        if ($maxProp > 0) {
            $currentCount = (int) $pdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
            // Count only genuinely new rows (those without a block+lot match)
            $newInserts = 0;
            foreach ($rows as $row) {
                $blk = trim($row['block'] ?? '');
                $lt  = trim($row['lot'] ?? '');
                if ($blk === '' || $lt === '') {
                    continue;
                }
                $chk = $pdo->prepare('SELECT 1 FROM properties WHERE block = ? AND lot = ? LIMIT 1');
                $chk->execute([$blk, $lt]);
                if (!$chk->fetchColumn()) {
                    $newInserts++;
                }
            }
            if (($currentCount + $newInserts) > $maxProp) {
                $remaining = max(0, $maxProp - $currentCount);
                http_response_code(409);
                return [
                    'status'  => 'error',
                    'message' => "Property limit reached. Your plan allows {$maxProp} properties "
                        . "(currently {$currentCount}). This import would add {$newInserts} new properties "
                        . "but only {$remaining} slots remain. Please contact support or reduce the import file.",
                ];
            }
        }
    }

    $pdo->beginTransaction();
    try {
        foreach ($rows as $idx => $row) {
            $rowNum = $idx + 2; // Account for header row
            try {
                switch ($importType) {
                    case 'owners':
                        $fn = mb_strtoupper(trim($row['first_name'] ?? ''), 'UTF-8');
                        $ln = mb_strtoupper(trim($row['last_name'] ?? ''), 'UTF-8');
                        if (empty($fn) || empty($ln)) {
                            $errors[] = "Row {$rowNum}: first_name and last_name required.";
                            $skipped++;
                            continue 2;
                        }
                        $pdo->prepare(
                            "INSERT INTO owners (first_name, last_name, email, phone)
                             VALUES (?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE email = COALESCE(VALUES(email), email), phone = COALESCE(VALUES(phone), phone)"
                        )->execute([$fn, $ln, $row['email'] ?? null, $row['phone'] ?? null]);
                        $imported++;
                        break;

                    case 'properties':
                        $block = trim($row['block'] ?? '');
                        $lot   = trim($row['lot'] ?? '');
                        if (empty($block) || empty($lot)) {
                            $errors[] = "Row {$rowNum}: block and lot required.";
                            $skipped++;
                            continue 2;
                        }
                        $pdo->prepare(
                            "INSERT INTO properties (block, lot, lot_area, model, owner_id, buyers_acceptance_date, move_in_date, status, is_pasalo)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE lot_area = VALUES(lot_area), model = VALUES(model),
                             owner_id = VALUES(owner_id), buyers_acceptance_date = VALUES(buyers_acceptance_date),
                             move_in_date = VALUES(move_in_date), status = VALUES(status), is_pasalo = VALUES(is_pasalo)"
                        )->execute([
                            $block, $lot,
                            $row['lot_area'] ?? null,
                            $row['model'] ?? null,
                            !empty($row['owner_id']) ? (int)$row['owner_id'] : null,
                            $asDate($row['buyers_acceptance_date'] ?? null),
                            $asDate($row['move_in_date'] ?? null),
                            $row['status'] ?? 'active',
                            !empty($row['is_pasalo']) ? 1 : 0,
                        ]);
                        $imported++;
                        break;

                    case 'payments':
                        $propId = $resolvePropertyId($row);
                        if (!$propId) {
                            $errors[] = "Row {$rowNum}: property not found.";
                            $skipped++;
                            continue 2;
                        }
                        $pdo->prepare(
                            "INSERT INTO payments (property_id, payment_type, amount, or_number, payment_date, cashier_id, processed_by_user_id)
                             VALUES (?, ?, ?, ?, ?, ?, ?)"
                        )->execute([
                            $propId,
                            $row['payment_type'] ?? 'monthly_dues',
                            $row['amount'] ?? '0.00',
                            $row['or_number'] ?? null,
                            $asDate($row['payment_date'] ?? null) ?? date('Y-m-d'),
                            $resolveUserId($row['cashier_id'] ?? null),
                            $resolveUserId($row['processed_by_user_id'] ?? null) ?? $user_id,
                        ]);
                        $touchedProperties[$propId] = true;
                        $imported++;
                        break;

                    case 'expenses':
                        $pdo->prepare(
                            "INSERT INTO expenses (expense_date, category, amount, description, vendor, receipt_number, created_by_user_id)
                             VALUES (?, ?, ?, ?, ?, ?, ?)"
                        )->execute([
                            $asDate($row['expense_date'] ?? null) ?? date('Y-m-d'),
                            $row['category'] ?? 'general',
                            $row['amount'] ?? '0.00',
                            $row['description'] ?? '',
                            $row['vendor'] ?? null,
                            $row['receipt_number'] ?? null,
                            $resolveUserId($row['created_by_user_id'] ?? null) ?? $user_id,
                        ]);
                        $imported++;
                        break;

                    case 'car_stickers':
                        $propId = $resolvePropertyId($row);
                        if (!$propId) {
                            $errors[] = "Row {$rowNum}: property not found.";
                            $skipped++;
                            continue 2;
                        }
                        $stickerNum = $row['sticker_number'] ?? '';
                        if (empty($stickerNum)) {
                            $errors[] = "Row {$rowNum}: sticker_number required.";
                            $skipped++;
                            continue 2;
                        }
                        $pdo->prepare(
                            "INSERT INTO car_stickers (property_id, sticker_number, plate_number, vehicle_make_model, year_issued)
                             VALUES (?, ?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE plate_number = VALUES(plate_number),
                             vehicle_make_model = VALUES(vehicle_make_model), year_issued = VALUES(year_issued)"
                        )->execute([
                            $propId,
                            $stickerNum,
                            $row['plate_number'] ?? '',
                            $row['vehicle_make_model'] ?? '',
                            $row['year_issued'] ?? date('Y'),
                        ]);
                        $imported++;
                        break;

                    default:
                        $pdo->rollBack();
                        http_response_code(400);
                        return ['status' => 'error', 'message' => 'Unknown import type: ' . $importType];
                }
            } catch (\PDOException $e) {
                $errors[] = "Row {$rowNum}: " . $e->getMessage();
                $skipped++;
            }
        }

        $pdo->commit();

        // Post-import: sync arrear statuses for touched properties
        if ($importType === 'payments' && function_exists('sync_arrear_statuses')) {
            foreach (array_keys($touchedProperties) as $pid) {
                try {
                    sync_arrear_statuses($pdo, $pid);
                } catch (\Exception $e) {
                    $errors[] = "Arrear sync for property #{$pid}: " . $e->getMessage();
                }
            }
        }

        log_action($pdo, $user_id, 'DATA_IMPORT', "Imported {$imported} {$importType} rows, skipped {$skipped}.");

        return [
            'status'   => 'success',
            'message'  => "Import complete: {$imported} imported, {$skipped} skipped.",
            'imported' => $imported,
            'skipped'  => $skipped,
            'errors'   => $errors,
        ];
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log("Import error: " . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Import failed. Please check the file and try again.'];
    }
}

// ──────────────────────────────────────────────────────────────────────
// Internal helpers for CSV / XLSX parsing
// ──────────────────────────────────────────────────────────────────────

/**
 * Parse a CSV file into associative rows.
 *
 * @return list<array<string,string>>
 */
function _import_parse_csv(string $filePath, array &$headers): array
{
    $rows = [];
    $handle = fopen($filePath, 'r');
    if (!$handle) {
        return [];
    }

    // Detect encoding and convert if needed
    $bom = fread($handle, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($handle);
    }

    $headerLine = fgetcsv($handle);
    if (!$headerLine) {
        fclose($handle);
        return [];
    }
    $headers = array_map(function ($h) {
        return strtolower(trim(preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $h)));
    }, $headerLine);

    while (($line = fgetcsv($handle)) !== false) {
        if (count($line) !== count($headers)) {
            continue;
        }
        $row = array_combine($headers, $line);
        if ($row !== false) {
            $rows[] = $row;
        }
    }
    fclose($handle);
    return $rows;
}

/**
 * Parse an XLSX file using ZipArchive (no external library required).
 *
 * @return list<array<string,string>>
 */
function _import_parse_xlsx(string $filePath, array &$headers): array
{
    $rows = [];
    $zip = new \ZipArchive();
    if ($zip->open($filePath) !== true) {
        return [];
    }

    // Read shared strings
    $sharedStrings = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml) {
        $ssDoc = new \SimpleXMLElement($ssXml);
        $ssDoc->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        foreach ($ssDoc->xpath('//s:si') as $si) {
            $text = '';
            foreach ($si->xpath('.//s:t') as $t) {
                $text .= (string)$t;
            }
            $sharedStrings[] = $text;
        }
    }

    // Read first sheet
    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if (!$sheetXml) {
        $zip->close();
        return [];
    }

    $sheet = new \SimpleXMLElement($sheetXml);
    $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $sheetRows = $sheet->xpath('//s:sheetData/s:row');

    $headerRow = null;
    foreach ($sheetRows as $ri => $row) {
        $cells = [];
        foreach ($row->xpath('s:c') as $cell) {
            $val = (string)($cell->v ?? '');
            $t = (string)($cell->attributes()['t'] ?? '');
            if ($t === 's' && isset($sharedStrings[(int)$val])) {
                $val = $sharedStrings[(int)$val];
            }
            $cells[] = $val;
        }

        if ($ri === 0) {
            $headerRow = array_map(function ($h) {
                return strtolower(trim(preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $h)));
            }, $cells);
            $headers = $headerRow;
            continue;
        }

        if ($headerRow && count($cells) === count($headerRow)) {
            $rows[] = array_combine($headerRow, $cells);
        }
    }

    $zip->close();
    return $rows;
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_save_billing_settings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $allowed = ['overdue_reminder_day','overdue_reminder_enabled','cron_billing_enabled','penalty_enabled','penalty_type','penalty_rate','penalty_grace_days','penalty_cap_pct','recurring_invoices_enabled','recurring_invoice_day','recurring_invoice_status','payment_term_reminder_days'];
    $saved = 0;
    foreach ($allowed as $key) {
        if (!array_key_exists($key, $data)) { continue; }
        $val = $data[$key];
        $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?")->execute([$key, $val, $val]);
        $saved++;
    }
    log_action($pdo, $user_id, 'BILLING_SETTINGS_SAVE', "Saved {$saved} billing settings.");
    return ['status' => 'success', 'message' => 'Billing settings saved.'];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_auto_check_arrears(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $mode = get_setting($pdo, 'esoa_generation_mode') ?: 'auto';
    if ($mode === 'manual') {
        return ['status' => 'success', 'message' => 'Skipped: manual mode is active.', 'generated' => 0];
    }
    try {
        $result = auto_generate_arrears_if_needed($pdo, $user_id);
    } catch (\RuntimeException $e) {
        return ['status' => 'success', 'message' => 'Skipped: arrears could not be generated.', 'generated' => 0];
    }
    return ['status' => 'success', 'message' => 'Arrears check complete.', 'generated' => $result['generated'] ?? 0];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_run_overdue_flagging(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $threshold = (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
    $s = $pdo->query("SELECT p.id, p.block, p.lot, COALESCE(SUM(CASE WHEN a.status='unpaid' THEN 1 ELSE 0 END),0) as unpaid_months, COALESCE(SUM(CASE WHEN a.status='unpaid' THEN a.amount ELSE 0 END),0) as balance FROM properties p LEFT JOIN arrears a ON a.property_id=p.id AND a.status!='voided' WHERE p.owner_id IS NOT NULL AND p.owner_id!=1 AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL GROUP BY p.id");
    $props = $s->fetchAll(PDO::FETCH_ASSOC);

    $flagged = 0; $cleared = 0;
    foreach ($props as $prop) {
        $pid    = (int)$prop['id'];
        $months = (int)$prop['unpaid_months'];
        $bal    = (float)$prop['balance'];

        if ($months >= $threshold && $bal > 0.01) {
            $pdo->prepare("INSERT INTO overdue_flags (property_id, flagged_at, unpaid_months, balance) VALUES (?,NOW(),?,?) ON DUPLICATE KEY UPDATE unpaid_months=VALUES(unpaid_months), balance=VALUES(balance), flagged_at=VALUES(flagged_at), cleared_at=NULL")->execute([$pid, $months, $bal]);
            $flagged++;
        } else {
            $pdo->prepare("UPDATE overdue_flags SET cleared_at=NOW() WHERE property_id=? AND cleared_at IS NULL")->execute([$pid]);
            $cleared++;
        }
    }
    log_action($pdo, $user_id, 'OVERDUE_FLAGGING', "Ran overdue flagging: {$flagged} flagged, {$cleared} cleared.");
    return ['status' => 'success', 'message' => "Flagging complete: {$flagged} flagged, {$cleared} cleared.", 'flagged' => $flagged, 'cleared' => $cleared];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_send_bulk_reminders(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host'])) {
        return ['status' => 'error', 'message' => 'SMTP not configured.'];
    }
    $threshold = (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
    $s = $pdo->query("SELECT p.id, p.block, p.lot, CONCAT(o.first_name,' ',o.last_name) as owner_name, o.email, COUNT(a.id) as unpaid_months FROM properties p JOIN owners o ON p.owner_id=o.id LEFT JOIN arrears a ON a.property_id=p.id AND a.status='unpaid' WHERE o.email IS NOT NULL AND o.email!='' AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL GROUP BY p.id HAVING unpaid_months >= {$threshold}");
    $delinquents = $s->fetchAll(PDO::FETCH_ASSOC);

    $sent = 0; $skipped = 0; $errors = [];
    $cur_month = date('Y-m');
    foreach ($delinquents as $prop) {
        $pid = (int)$prop['id'];
        $chk = $pdo->prepare("SELECT id FROM overdue_reminders WHERE property_id=? AND DATE_FORMAT(sent_at,'%Y-%m')=?");
        $chk->execute([$pid, $cur_month]);
        if ($chk->fetchColumn()) { $skipped++; continue; }

        $soa = get_soa_data_for_property($pdo, $pid);
        if (!$soa) { $errors[] = "No SOA for property #{$pid}"; continue; }
        $pdf_path = generate_soa_pdf($soa, $settings);

        try {
            if (!ensure_phpmailer()) {
                $errors[] = "Email library unavailable for property #{$pid}";
                continue;
            }
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? 'HOA');
            $mail->addAddress($prop['email'], $prop['owner_name']);
            $mail->isHTML(true);
            $mail->Subject = "Overdue Balance Notice – Blk {$prop['block']} Lot {$prop['lot']}";
            $body = "Dear {$prop['owner_name']},<br><br>Please see your attached SOA. Kindly settle your balance at the earliest opportunity.<br><br>Thank you.";
            $mail->Body = function_exists('get_email_template') ? get_email_template($mail->Subject, $body, $settings) : $body;
            if ($pdf_path && file_exists($pdf_path)) {
                $mail->addAttachment($pdf_path, "SOA_Blk{$prop['block']}_Lot{$prop['lot']}.pdf");
            }
            send_mail_with_fallback($mail, $settings);
            $pdo->prepare("INSERT INTO overdue_reminders (property_id, sent_by, sent_at) VALUES (?,?,NOW())")->execute([$pid, $user_id]);
            $sent++;
        } catch (\Throwable $e) {
            $errors[] = "Failed for {$prop['email']}: " . $e->getMessage();
        }
        if ($pdf_path && file_exists($pdf_path)) { @unlink($pdf_path); }
    }
    log_action($pdo, $user_id, 'BULK_REMINDERS_SENT', "Sent: {$sent}, Skipped: {$skipped}");
    return ['status' => 'success', 'message' => "Sent: {$sent}, Skipped: {$skipped}", 'sent' => $sent, 'skipped' => $skipped, 'errors' => $errors];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_send_individual_reminder(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }
    $pid = (int)($data['property_id'] ?? 0);
    if (!$pid) { return ['status' => 'error', 'message' => 'Property ID required.']; }
    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host'])) {
        return ['status' => 'error', 'message' => 'SMTP not configured.'];
    }

    $s = $pdo->prepare("SELECT p.*, CONCAT(o.first_name,' ',o.last_name) as owner_name, o.email FROM properties p JOIN owners o ON p.owner_id=o.id WHERE p.id=?");
    $s->execute([$pid]);
    $prop = $s->fetch(PDO::FETCH_ASSOC);
    if (!$prop || empty($prop['email'])) {
        return ['status' => 'error', 'message' => 'Property or email not found.'];
    }

    $soa = get_soa_data_for_property($pdo, $pid);
    if (!$soa) { return ['status' => 'error', 'message' => 'Could not generate SOA data.']; }
    $pdf_path = generate_soa_pdf($soa, $settings);

    try {
        if (!ensure_phpmailer()) {
            return ['status' => 'error', 'message' => 'Email library is not available on this server.'];
        }
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? 'HOA');
        $mail->addAddress($prop['email'], $prop['owner_name']);
        $mail->isHTML(true);
        $mail->Subject = "Overdue Balance Notice – Blk {$prop['block']} Lot {$prop['lot']}";
        $body = "Dear {$prop['owner_name']},<br><br>Please see your attached SOA. Kindly settle your balance at the earliest opportunity.<br><br>Thank you.";
        $mail->Body = function_exists('get_email_template') ? get_email_template($mail->Subject, $body, $settings) : $body;
        if ($pdf_path && file_exists($pdf_path)) {
            $mail->addAttachment($pdf_path, "SOA_Blk{$prop['block']}_Lot{$prop['lot']}.pdf");
        }
        send_mail_with_fallback($mail, $settings);
        $pdo->prepare("INSERT INTO overdue_reminders (property_id, sent_by, sent_at) VALUES (?,?,NOW())")->execute([$pid, $user_id]);
        log_action($pdo, $user_id, 'INDIVIDUAL_REMINDER_SENT', "Sent SOA reminder to {$prop['email']} (property #{$pid})");
    } catch (\Throwable $e) {
        error_log('individual reminder failed: ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Could not send the reminder email. Please try again.'];
    }
    if ($pdf_path && file_exists($pdf_path)) { @unlink($pdf_path); }
    return ['status' => 'success', 'message' => "Reminder sent to {$prop['email']}."];
}
