<?php
declare(strict_types=1);

/**
 * HOA Management System — API Router
 *
 * Single entry point for all backend requests. Responsibilities:
 *   1. Security headers & session hardening
 *   2. Authentication (login/OTP/remember-me/session check/officer token)
 *   3. CSRF enforcement on non-GET requests
 *   4. Permission gate via action_permission_map
 *   5. Action dispatch to module handlers
 *
 * Module files live in php/modules/ and are loaded on demand.
 */

// ═══════════════════════════════════════════════════════════════════════════
// BOOTSTRAP
// ═══════════════════════════════════════════════════════════════════════════

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/middleware/security_headers.php';
require_once __DIR__ . '/middleware/session_hardening.php';
require_once __DIR__ . '/middleware/auth_gate.php';
require_once __DIR__ . '/middleware/csrf_guard.php';

apply_security_headers();

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

try {
    // External libraries
    if (file_exists(__DIR__ . '/../tcpdf/config/tcpdf_config.php')) {
        require_once __DIR__ . '/../tcpdf/config/tcpdf_config.php';
    }
    if (file_exists(__DIR__ . '/../tcpdf/tcpdf.php')) {
        require_once __DIR__ . '/../tcpdf/tcpdf.php';
    }
    if (file_exists(__DIR__ . '/../PHPMailer/Exception.php')) {
        require __DIR__ . '/../PHPMailer/Exception.php';
        require __DIR__ . '/../PHPMailer/PHPMailer.php';
        require __DIR__ . '/../PHPMailer/SMTP.php';
    }

    // Core modules
    require_once __DIR__ . '/modules/billing_catalog.php';
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/modules/helpers.php';
    require_once __DIR__ . '/modules/email.php';
    require_once __DIR__ . '/modules/calculations.php';
    require_once __DIR__ . '/modules/pdf_generators.php';

    start_hardened_session();

    $pdo = get_db_connection();

    // ═══════════════════════════════════════════════════════════════════════
    // REQUEST PARSING
    // ═══════════════════════════════════════════════════════════════════════

    $action     = $_REQUEST['action'] ?? '';
    $input_data = json_decode(file_get_contents('php://input'), true) ?? [];

    // ═══════════════════════════════════════════════════════════════════════
    // PRE-AUTH ACTIONS (no session required)
    // ═══════════════════════════════════════════════════════════════════════

    if ($action === 'login') {
        require __DIR__ . '/modules/auth.php';
        handle_login($pdo, $input_data);
        exit;
    }

    if ($action === 'verify_otp') {
        require __DIR__ . '/modules/auth.php';
        handle_verify_otp($pdo, $input_data);
        exit;
    }

    if ($action === 'logout') {
        session_destroy();
        echo json_encode(['status' => 'success']);
        exit;
    }

    if ($action === 'check_officer_session') {
        require __DIR__ . '/modules/auth.php';
        handle_check_officer_session($pdo);
        exit;
    }

    if ($action === 'restore_officer_remember') {
        require __DIR__ . '/modules/auth.php';
        handle_restore_officer_remember($pdo, $input_data);
        exit;
    }

    if ($action === 'get_settings') {
        $all_settings = get_all_settings($pdo);
        if (!isset($_SESSION['user_id'])) {
            $safe_keys = [
                'hoa_name', 'hoa_address', 'hoa_phone', 'session_timeout_minutes',
                'dark_mode_enabled', 'primary_color', 'date_format',
                'website_title', 'logo', 'company_name',
            ];
            echo json_encode([
                'status'   => 'success',
                'settings' => array_intersect_key($all_settings, array_flip($safe_keys)),
            ]);
        } else {
            echo json_encode(['status' => 'success', 'settings' => $all_settings]);
        }
        exit;
    }

    // Officer Portal token-based auth
    if (in_array($action, ['officer_login', 'officer_heartbeat', 'officer_logout', 'officer_change_password'], true)) {
        require __DIR__ . '/modules/auth.php';
        match ($action) {
            'officer_login'           => handle_officer_login($pdo, $input_data),
            'officer_heartbeat'       => handle_officer_heartbeat($pdo, $input_data),
            'officer_logout'          => handle_officer_logout($pdo, $input_data),
            'officer_change_password' => handle_officer_change_password($pdo, $input_data),
        };
        exit;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // SESSION GATE — everything below requires an authenticated session
    // ═══════════════════════════════════════════════════════════════════════

    enforce_auth_gate();
    enforce_csrf_guard();

    $role         = $_SESSION['role'];
    $user_id      = (int)$_SESSION['user_id'];
    $custom_perms = $_SESSION['custom_permissions'] ?? null;
    $response     = ['status' => 'error', 'message' => 'You do not have permission to perform this action.'];

    // ═══════════════════════════════════════════════════════════════════════
    // PERMISSION SYSTEM
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Check a permission key against custom_permissions.
     *
     * If custom_permissions is null (not customized), returns true — the
     * caller must perform its own role check. Supports array of keys (any-of).
     */
    function hasServerPermission(string|array $key, ?array $perms): bool {
        if ($perms === null) {
            return true;
        }
        if (is_array($key)) {
            foreach ($key as $k) {
                if (in_array($k, $perms, true)) {
                    return true;
                }
            }
            return false;
        }
        return in_array($key, $perms, true);
    }

    /**
     * Role template — mirrors getRoleTemplate() in the frontend.
     *
     * @return list<string>
     */
    function getServerRoleTemplate(string $role): array {
        $templates = [
            'superadmin' => [
                'dashboard', 'profile',
                'properties', 'properties_edit', 'property',
                'owners', 'owners_edit', 'owners_delete',
                'pos', 'payments', 'payments_edit', 'payments_delete',
                'payment_proofs', 'payment_proofs_edit',
                'expenses', 'expenses_edit', 'expenses_delete',
                'budget', 'budget_edit', 'budget_delete',
                'inventory', 'inventory_edit', 'inventory_delete',
                'rentals', 'refunds', 'refunds_edit',
                'bookings', 'bookings_edit', 'bookings_delete',
                'maintenance', 'maintenance_edit', 'maintenance_delete',
                'announcements', 'announcements_edit', 'announcements_delete',
                'events', 'events_edit', 'events_delete',
                'communications',
                'violations', 'violations_edit', 'violations_delete',
                'documents', 'documents_edit', 'documents_delete',
                'stickers', 'stickers_edit',
                'users', 'users_edit', 'users_delete',
                'settings', 'settings_edit', 'lookup_manager', 'reports', 'audit_log',
                'property-arrears', 'property-arrears_edit', 'property-arrears_delete',
                'fines', 'fines_edit', 'fines_delete',
                'collection-tracking', 'collection-tracking_edit', 'collection-tracking_delete',
                'tenant-management', 'tenant-management_edit', 'tenant-management_delete',
                'tenants', 'tenants_edit', 'tenants_delete',
                'guard_accounts', 'guard_accounts_edit', 'guard_accounts_delete',
                'letter_templates', 'weekly_reports', 'portal_users',
                'property_transfer', 'property_transfer_edit',
                'invoices', 'invoices_edit', 'invoices_delete',
                'concerns', 'concerns_edit', 'concerns_delete',
                'products_services', 'discount_rules', 'dues_matrix',
                'property_services', 'property_services_edit',
                'chart_of_accounts', 'chart_of_accounts_edit', 'chart_of_accounts_delete',
                'journal_entries', 'journal_entries_edit', 'journal_entries_delete',
                'fund_transfers', 'fund_transfers_edit',
                'transaction_history', 'financial_reports',
                'module_management', 'backup_export', 'portal_editor', 'feature_roadmap',
                'audit_center', 'neighborhood_map',
                'gate_log', 'gate_pass_edit',
            ],
            'admin' => [
                'dashboard', 'profile',
                'properties', 'properties_edit', 'property',
                'owners', 'owners_edit', 'owners_delete',
                'tenants', 'tenants_edit', 'tenants_delete',
                'pos', 'payments', 'payments_edit', 'payments_delete',
                'payment_proofs', 'payment_proofs_edit',
                'expenses', 'expenses_edit', 'expenses_delete',
                'budget', 'budget_edit', 'budget_delete',
                'inventory', 'inventory_edit', 'inventory_delete',
                'rentals', 'refunds', 'refunds_edit',
                'bookings', 'bookings_edit', 'bookings_delete',
                'maintenance', 'maintenance_edit', 'maintenance_delete',
                'announcements', 'announcements_edit', 'announcements_delete',
                'events', 'events_edit', 'events_delete',
                'communications',
                'violations', 'violations_edit', 'violations_delete',
                'documents', 'documents_edit', 'documents_delete',
                'stickers', 'stickers_edit',
                'users', 'users_edit',
                'reports',
                'property-arrears', 'property-arrears_edit', 'property-arrears_delete',
                'fines', 'fines_edit', 'fines_delete',
                'collection-tracking', 'collection-tracking_edit', 'collection-tracking_delete',
                'tenant-management', 'tenant-management_edit', 'tenant-management_delete',
                'guard_accounts', 'guard_accounts_edit', 'guard_accounts_delete',
                'letter_templates', 'weekly_reports', 'portal_users',
                'property_transfer', 'property_transfer_edit',
                'invoices', 'invoices_edit', 'invoices_delete',
                'concerns', 'concerns_edit', 'concerns_delete',
                'property_services', 'property_services_edit',
                'chart_of_accounts', 'chart_of_accounts_edit',
                'journal_entries', 'journal_entries_edit',
                'fund_transfers', 'fund_transfers_edit',
                'transaction_history', 'financial_reports',
                'dues_matrix', 'audit_center', 'neighborhood_map',
                'gate_log', 'gate_pass_edit',
            ],
            'auditor' => [
                'dashboard', 'profile', 'reports', 'audit_log', 'audit_center',
                'budget', 'payments', 'expenses', 'maintenance',
                'collection-tracking', 'weekly_reports', 'dues_matrix',
                'invoices', 'chart_of_accounts', 'journal_entries',
                'fund_transfers', 'transaction_history', 'financial_reports',
            ],
            'cashier' => [
                'dashboard', 'pos', 'profile', 'stickers',
                'payments', 'payment_proofs', 'collection-tracking',
            ],
            'inventory' => [
                'dashboard', 'inventory', 'inventory_edit', 'rentals', 'profile',
                'bookings', 'bookings_edit', 'maintenance', 'maintenance_edit',
            ],
            'staff' => [
                'dashboard', 'properties', 'property', 'owners', 'tenants', 'profile',
                'stickers', 'bookings', 'pos', 'maintenance',
                'collection-tracking', 'tenant-management',
            ],
        ];
        return $templates[$role] ?? ['dashboard', 'profile'];
    }

    /**
     * Check permission with role template fallback.
     *
     * First checks custom_permissions, then falls back to the role template.
     * This prevents permission drift when new modules are deployed.
     */
    function hasPermissionWithRoleFallback(string|array $key, ?array $perms, string $role): bool {
        if (hasServerPermission($key, $perms)) {
            return true;
        }
        $role_perms = getServerRoleTemplate($role);
        if (is_array($key)) {
            foreach ($key as $k) {
                if (in_array($k, $role_perms, true)) {
                    return true;
                }
            }
            return false;
        }
        return in_array($key, $role_perms, true);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // CENTRALIZED PERMISSION MAP
    // ═══════════════════════════════════════════════════════════════════════

    $action_permission_map = [
        // Owners
        'save_owner'                              => 'owners_edit',
        'delete_owner'                            => 'owners_delete',
        // Payments
        'save_payment'                            => 'payments_edit',
        'process_payment'                         => ['payments_edit', 'pos'],
        'process_service_payment'                 => ['payments_edit', 'pos'],
        'delete_payment'                          => 'payments_delete',
        'reconcile_payments'                      => 'payments_edit',
        'bulk_update_payments'                    => 'payments_edit',
        // Expenses
        'save_expense'                            => 'expenses_edit',
        'void_expense'                            => 'expenses_delete',
        // Budget
        'save_budget'                             => 'budget_edit',
        'delete_budget'                           => 'budget_delete',
        // Inventory
        'save_inventory'                          => 'inventory_edit',
        'delete_inventory'                        => 'inventory_delete',
        'bulk_update_inventory'                   => 'inventory_edit',
        'rent_equipment'                          => 'inventory_edit',
        'return_equipment'                        => 'inventory_edit',
        // Properties
        'add_property'                            => 'properties_edit',
        'save_property'                           => 'properties_edit',
        'bulk_update_properties'                  => 'properties_edit',
        'preview_property_arrears'                => 'properties_edit',
        // Announcements
        'save_announcement'                       => 'announcements_edit',
        'delete_announcement'                     => 'announcements_delete',
        'recall_announcement'                     => 'announcements_edit',
        // Events
        'save_event'                              => 'events_edit',
        'delete_event'                            => 'events_delete',
        'get_event_rsvps'                         => 'events',
        'print_attendance_sheet'                  => 'events',
        // Delinquency / Reports
        'get_delinquency_snapshot_dates'          => 'reports',
        'get_delinquency_snapshot'                => 'reports',
        'generate_delinquency_snapshot'           => 'reports',
        'get_property_standing_history'           => 'reports',
        'get_standing_trend'                      => 'reports',
        'print_delinquency_snapshot_pdf'          => 'reports',
        // Violations
        'save_violation'                          => 'violations_edit',
        'delete_violation'                        => 'violations_delete',
        'bulk_update_violations'                  => 'violations_edit',
        // Documents
        'save_document'                           => 'documents_edit',
        'delete_document'                         => 'documents_delete',
        // Stickers
        'save_sticker'                            => 'stickers_edit',
        'delete_sticker'                          => 'stickers_edit',
        // Users
        'save_user'                               => 'users_edit',
        'delete_user'                             => 'users_delete',
        'toggle_user_otp'                         => 'users_edit',
        'unlock_user'                             => 'users_edit',
        'reset_user_password'                     => 'users_edit',
        'bulk_update_users'                       => 'users_edit',
        // Bookings
        'save_booking'                            => 'bookings_edit',
        'delete_booking'                          => 'bookings_delete',
        'cancel_booking'                          => 'bookings_edit',
        // Maintenance
        'create_maintenance_request'              => 'maintenance_edit',
        'update_maintenance_request'              => 'maintenance_edit',
        // Fines
        'create_fine'                             => 'fines_edit',
        'update_fine_status'                      => 'fines_edit',
        'delete_fine'                             => 'fines_delete',
        // Collection tracking
        'log_collection_attempt'                  => 'collection-tracking_edit',
        'delete_collection_log'                   => 'collection-tracking_delete',
        // Tenants
        'add_tenant_record'                       => 'tenant-management_edit',
        'delete_tenant_record'                    => 'tenant-management_delete',
        'save_tenant'                             => 'tenants_edit',
        'delete_tenant'                           => 'tenants_delete',
        // Arrears
        'save_arrear'                             => 'property-arrears_edit',
        'delete_arrear'                           => 'property-arrears_delete',
        'mark_arrear_paid'                        => 'property-arrears_edit',
        'mark_arrear_unpaid'                      => 'property-arrears_edit',
        'generate_arrears_for_properties'         => 'property-arrears_edit',
        // Refunds
        'get_refund_data'                         => 'refunds',
        'process_refund'                          => 'refunds_edit',
        'update_refund'                           => 'refunds_edit',
        // Bonds
        'list_bond_types'                         => ['pos', 'payments_edit'],
        'get_bond_receipt'                        => ['pos', 'payments_edit'],
        'get_payment_receipt'                     => ['pos', 'payments_edit'],
        'generate_soa_pdf'                        => ['pos', 'payments_edit', 'refunds'],
        'save_bond_type'                          => 'settings_edit',
        'delete_bond_type'                        => 'settings_delete',
        'toggle_bond_type_status'                 => 'settings_edit',
        'forfeit_bond'                            => ['payments_edit', 'refunds_edit'],
        // Settings
        'save_settings'                           => 'settings_edit',
        'apply_arrears_event'                     => 'settings_edit',
        'import_data'                             => 'settings_edit',
        'save_module_config'                      => 'settings_edit',
        // SOA Templates
        'get_soa_templates'                       => 'settings',
        'save_soa_template'                       => 'settings_edit',
        'delete_soa_template'                     => 'settings_edit',
        'preview_soa_template'                    => 'settings',
        // Backup & Export
        'create_backup'                           => 'settings_edit',
        'list_backups'                            => 'settings_edit',
        'delete_backup'                           => 'settings_edit',
        'export_table_csv'                        => 'settings_edit',
        // Portal Editor
        'save_portal_settings'                    => 'settings_edit',
        // Property Transfers
        'transfer_property'                       => 'properties_edit',
        'get_transfers'                           => 'properties',
        'delete_transfer'                         => 'properties_edit',
        'get_owner_properties'                    => 'owners',
        'get_owner_vehicles'                      => 'owners',
        'get_property_vehicles'                   => 'properties',
        // Bulk SOA
        'generate_bulk_soa_pdf_filtered'          => ['pos', 'payments_edit'],
        'get_recipients_for_bulk_soa'             => ['pos', 'payments_edit'],
        'get_recipients_for_bulk_soa_by_month'    => ['pos', 'payments_edit'],
        'send_soa_email'                          => ['pos', 'payments_edit'],
        // Bulk delinquent notices
        'generate_bulk_delinquent_pdf'            => 'reports',
        'generate_bulk_delinquent_letters_pdf'    => 'reports',
        'get_delinquent_recipients'               => 'reports',
        'send_delinquent_letter_email'            => 'reports',
        // Read-only page loads
        'get_all_refunds'                         => 'refunds',
        'get_rental_data'                         => 'rentals',
        'get_delinquents_list'                    => 'reports',
        'get_booking_statistics'                  => 'bookings',
        'get_gate_log'                            => 'gate_log',
        'get_maintenance_list'                    => 'maintenance',
        'get_tenant_records'                      => 'tenant-management',
        'get_fines_data'                          => 'fines',
        'get_collection_logs'                     => 'collection-tracking',
        'get_payment_reconciliation_status'       => 'payments',
        // Communications
        'sync_communications'                     => 'communications',
        'reply_communication'                     => 'communications',
        'delete_communication_thread'             => 'communications',
        // Payment proofs
        'get_payment_proofs'                      => 'payment_proofs',
        'update_payment_proof'                    => 'payment_proofs_edit',
        'delete_payment_proof'                    => 'payment_proofs_edit',
        // Products & Services
        'get_products_services'                   => ['settings', 'pos', 'payments_edit'],
        'save_product_service'                    => 'settings_edit',
        'delete_product_service'                  => 'settings_delete',
        'toggle_product_service_status'           => 'settings_edit',
        // Discount Rules
        'get_discount_rules'                      => ['settings', 'pos', 'payments_edit'],
        'save_discount_rule'                      => 'settings_edit',
        'delete_discount_rule'                    => 'settings_delete',
        'toggle_discount_rule_status'             => 'settings_edit',
        'get_discount_applications'               => ['payments', 'reports'],
        // Dues Matrix
        'get_dues_matrix'                         => ['payments', 'reports', 'collection-tracking', 'dues_matrix'],
        // Invoices
        'get_invoices'                            => 'invoices',
        'get_invoice_detail'                      => 'invoices',
        'get_invoice_summary'                     => 'invoices',
        'save_invoice'                            => 'invoices_edit',
        'delete_invoice'                          => 'invoices_delete',
        'update_invoice_status'                   => 'invoices_edit',
        'apply_payment_to_invoice'                => 'invoices_edit',
        'remove_payment_from_invoice'             => 'invoices_edit',
        // Property Services
        'get_property_services'                   => 'property_services',
        'assign_property_service'                 => 'property_services_edit',
        'update_property_service'                 => 'property_services_edit',
        'remove_property_service'                 => 'property_services_edit',
        // Concerns
        'get_concerns'                            => 'concerns',
        'get_concern_detail'                      => 'concerns',
        'get_concern_summary'                     => 'concerns',
        'save_concern'                            => 'concerns_edit',
        'update_concern_status'                   => 'concerns_edit',
        'assign_concern'                          => 'concerns_edit',
        'add_concern_comment'                     => 'concerns_edit',
        'delete_concern'                          => 'concerns_delete',
        // Chart of Accounts
        'get_chart_of_accounts'                   => ['chart_of_accounts', 'fund_transfers', 'journal_entries', 'transaction_history', 'financial_reports'],
        'save_account'                            => 'chart_of_accounts_edit',
        'delete_account'                          => 'chart_of_accounts_delete',
        // Journal Entries
        'get_journal_entries'                     => 'journal_entries',
        'get_journal_entry_detail'                => 'journal_entries',
        'save_journal_entry'                      => 'journal_entries_edit',
        'post_journal_entry'                      => 'journal_entries_edit',
        'reverse_journal_entry'                   => 'journal_entries_edit',
        'delete_journal_entry'                    => 'journal_entries_delete',
        // Fund Transfers
        'get_fund_transfers'                      => 'fund_transfers',
        'save_fund_transfer'                      => 'fund_transfers_edit',
        // Transaction History / General Ledger
        'get_transaction_history'                 => 'transaction_history',
        'get_account_ledger'                      => 'transaction_history',
        'get_trial_balance'                       => 'transaction_history',
        // Financial Reports
        'get_profit_loss'                         => 'financial_reports',
        'get_balance_sheet'                       => 'financial_reports',
        'get_cash_flow'                           => 'financial_reports',
        'get_aging_report'                        => 'financial_reports',
        'get_daily_expenses'                      => 'financial_reports',
        // Dashboard
        'get_notifications'                       => 'dashboard',
        'get_overdue_summary'                     => 'dashboard',
        'get_billing_cron_status'                 => 'dashboard',
        'get_reminder_history'                    => 'dashboard',
        // Construction Permits
        'get_construction_permits'                => 'construction_permits',
        'get_construction_permit'                 => 'construction_permits',
        'save_construction_permit'                => 'construction_permits_edit',
        'delete_construction_permit'              => 'construction_permits_delete',
        'update_permit_status'                    => 'construction_permits_edit',
        'approve_permit'                          => 'construction_approve',
        'reject_permit'                           => 'construction_approve',
        'request_permit_revision'                 => 'construction_permits_edit',
        'upload_construction_doc'                 => 'construction_permits_edit',
        'delete_construction_doc'                 => 'construction_permits_edit',
        'add_permit_comment'                      => 'construction_permits_edit',
        'save_construction_worker'                => 'construction_permits_edit',
        'delete_construction_worker'              => 'construction_permits_edit',
        'assign_permit'                           => 'construction_permits_edit',
        'get_permit_workflow'                     => 'construction_permits',
        'save_permit_workflow_step'               => 'settings_edit',
        'delete_permit_workflow_step'             => 'settings_delete',
        'reorder_permit_workflow'                 => 'settings_edit',
        'reset_permit_workflow'                   => 'settings_delete',
        'validate_permit_workflow'                => 'settings_edit',
        // Setup Wizard
        'get_setup_wizard'                        => 'settings',
        'save_setup_wizard'                       => 'settings_edit',
        'complete_setup_wizard'                   => 'settings_edit',
        'skip_setup_wizard'                       => 'settings_edit',
        'test_wizard_smtp'                        => 'settings_edit',
        // Generic Data
        'get_data'                                => 'dashboard',
        'get_property_details'                    => 'property',
        'get_pos_data'                            => 'pos',
        'global_search'                           => 'dashboard',
        'get_distinct_blocks'                     => 'properties',
        'get_users_list'                          => 'users',
        'bulk_delete'                             => 'settings',
        'get_all_bond_types'                      => 'properties',
        'get_all_bookings'                        => 'bookings',
        'get_payment_years'                       => 'payments',
        'get_data_health_report'                  => 'settings',
        'get_system_overview'                     => 'settings',
        // Dashboard additions
        'get_onboarding_progress'                 => 'dashboard',
        'dismiss_onboarding'                      => 'dashboard',
        'get_dashboard_widgets'                   => 'dashboard',
        // Properties additions
        'get_property_history'                    => 'property',
        'get_payment_behavior'                    => 'properties',
        'get_payment_terms'                       => 'property',
        'save_payment_term'                       => 'properties_edit',
        'delete_payment_term'                     => 'properties_edit',
        'get_property_tenant'                     => 'property',
        // Users additions
        'remove_avatar'                           => 'profile',
        'force_change_password'                   => 'profile',
        // Communications additions
        'get_communications'                      => 'communications',
        'mark_communication_read'                 => 'communications',
        'mark_all_communications_read'            => 'communications',
        'get_notification_prefs'                  => 'dashboard',
        'save_notification_prefs'                 => 'dashboard',
        // Settings additions
        'get_import_template'                     => 'settings_edit',
        'save_billing_settings'                   => 'settings_edit',
        'auto_check_arrears'                      => 'settings',
        'run_overdue_flagging'                    => 'settings',
        'send_bulk_reminders'                     => 'settings',
        'send_individual_reminder'                => 'settings',
        // Letter Templates
        'get_letter_templates'                    => 'letter_templates',
        'save_letter_template'                    => 'letter_templates',
        'delete_letter_template'                  => 'letter_templates',
        'get_letter_homeowners'                   => 'letter_templates',
        'send_single_letter_email'                => 'letter_templates',
        'get_recipients_for_announcement'         => 'announcements',
        'send_single_announcement_email'          => 'announcements_edit',
        'get_portal_migration_recipients'         => 'portal_users',
        'send_single_portal_migration_email'      => 'portal_users',
        // Audit Center
        'audit_dashboard_data'                    => 'audit_center',
        'audit_collections_detail'                => 'audit_center',
        'audit_expenses_detail'                   => 'audit_center',
        'audit_budget_variance'                   => 'audit_center',
        'audit_reconciliation_history'            => 'audit_center',
        'audit_bond_refunds_detail'               => 'audit_center',
        'audit_delinquency_analysis'              => 'audit_center',
        'audit_save_report'                       => 'audit_center',
        'audit_get_reports'                       => 'audit_center',
        'audit_get_report_detail'                 => 'audit_center',
        'audit_delete_report'                     => 'audit_center',
        // DHSUD Financial Reports (#62)
        'generate_dhsud_report'                   => 'financial_reports',
        'get_dhsud_reports'                       => 'financial_reports',
        'get_dhsud_report_detail'                 => 'financial_reports',
        'review_dhsud_report'                     => 'audit_center',
        'submit_dhsud_report'                     => 'financial_reports',
        'download_dhsud_report'                   => 'financial_reports',
        'get_dhsud_coa_mapping'                   => ['financial_reports', 'chart_of_accounts'],
        'update_dhsud_coa_mapping'                => 'chart_of_accounts_edit',
        // QR Gate Pass (#63)
        'create_gate_pass'                        => 'gate_log',
        'get_gate_passes'                         => 'gate_log',
        'get_gate_pass_detail'                    => 'gate_log',
        'approve_gate_pass'                       => 'gate_pass_edit',
        'revoke_gate_pass'                        => 'gate_pass_edit',
        'scan_gate_pass'                          => 'gate_log',
        'get_gate_pass_log'                       => 'gate_log',
        'get_gate_pass_qr'                        => 'gate_log',
        // Facility Calendar (#64)
        'get_facilities'                          => 'bookings',
        'manage_facility'                         => 'settings_edit',
        'block_facility_dates'                    => 'settings_edit',
        'check_booking_availability'              => 'bookings',
        'get_calendar_events'                     => 'bookings',
        // Maintenance Dashboard (#65)
        'get_maintenance_board'                   => 'maintenance',
        'get_maintenance_stats'                   => 'maintenance',
        'assign_maintenance'                      => 'maintenance_edit',
        'update_maintenance_status'               => 'maintenance_edit',
        'add_maintenance_activity'                => 'maintenance_edit',
        'rate_maintenance'                        => 'maintenance',
        'get_maintenance_timeline'                => 'maintenance',
        'escalate_maintenance'                    => 'maintenance_edit',
        'get_maintenance_sla_report'              => 'maintenance',
    ];

    // ═══════════════════════════════════════════════════════════════════════
    // PERMISSION ENFORCEMENT
    // ═══════════════════════════════════════════════════════════════════════

    $custom_perm_grants_access = false;

    if (isset($action_permission_map[$action])) {
        if ($role === 'superadmin') {
            $custom_perm_grants_access = true;
        } elseif ($custom_perms !== null
            && !hasPermissionWithRoleFallback($action_permission_map[$action], $custom_perms, $role)
        ) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'You do not have permission to perform this action.']);
            exit;
        } elseif ($custom_perms !== null) {
            $custom_perm_grants_access = true;
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACTION DISPATCH
    //
    // Each module file defines handle_* functions that accept:
    //   (PDO $pdo, array $data, int $user_id, string $role, bool $granted)
    // and return an array ['status' => ..., ...] or echo + exit.
    // ═══════════════════════════════════════════════════════════════════════

    // Module routing map: action => [module_file, handler_function]
    $module_routes = get_module_routes();

    if (isset($module_routes[$action])) {
        [$module_file, $handler] = $module_routes[$action];
        $module_path = __DIR__ . '/modules/' . $module_file;

        if (!file_exists($module_path)) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Module not found.']);
            exit;
        }

        require_once $module_path;

        if (!function_exists($handler)) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Handler not found.']);
            exit;
        }

        $result = $handler($pdo, $input_data, $user_id, $role, $custom_perm_grants_access);

        if (is_array($result)) {
            echo json_encode($result);
        }
        exit;
    }

    // No matching route
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Unknown action: ' . $action]);

} catch (\Throwable $e) {
    error_log('API Error [' . ($action ?? 'unknown') . ']: ' . $e->getMessage()
              . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'An internal server error occurred.']);
}

// ═══════════════════════════════════════════════════════════════════════════
// MODULE ROUTE TABLE
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Returns the full action => [module_file, handler_function] mapping.
 *
 * Organized by domain. Each module file lives in php/modules/.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function get_module_routes(): array {
    return [
        // ── Lookup Values ────────────────────────────────────────────
        'get_lookup_values'           => ['lookup.php', 'handle_get_lookup_values'],
        'get_all_lookup_values'       => ['lookup.php', 'handle_get_all_lookup_values'],
        'save_lookup_value'           => ['lookup.php', 'handle_save_lookup_value'],
        'delete_lookup_value'         => ['lookup.php', 'handle_delete_lookup_value'],
        'reorder_lookup_values'       => ['lookup.php', 'handle_reorder_lookup_values'],
        'get_reference_data_summary'  => ['lookup.php', 'handle_get_reference_data_summary'],
        'seed_lookup_category'        => ['lookup.php', 'handle_seed_lookup_category'],

        // ── Dashboard ────────────────────────────────────────────────
        'get_dashboard_data'          => ['dashboard.php', 'handle_get_dashboard_data'],
        'get_notifications'           => ['dashboard.php', 'handle_get_notifications'],
        'get_overdue_summary'         => ['dashboard.php', 'handle_get_overdue_summary'],
        'get_billing_cron_status'     => ['dashboard.php', 'handle_get_billing_cron_status'],
        'get_reminder_history'        => ['dashboard.php', 'handle_get_reminder_history'],

        // ── Properties ───────────────────────────────────────────────
        'get_properties'              => ['properties.php', 'handle_get_properties'],
        'get_property'                => ['properties.php', 'handle_get_property'],
        'add_property'                => ['properties.php', 'handle_add_property'],
        'save_property'               => ['properties.php', 'handle_save_property'],
        'bulk_update_properties'      => ['properties.php', 'handle_bulk_update_properties'],
        'get_property_vehicles'       => ['properties.php', 'handle_get_property_vehicles'],
        'preview_property_arrears'    => ['properties.php', 'handle_preview_property_arrears'],

        // ── Owners ───────────────────────────────────────────────────
        'get_owners'                  => ['owners.php', 'handle_get_owners'],
        'save_owner'                  => ['owners.php', 'handle_save_owner'],
        'delete_owner'                => ['owners.php', 'handle_delete_owner'],
        'get_owner_properties'        => ['owners.php', 'handle_get_owner_properties'],
        'get_owner_vehicles'          => ['owners.php', 'handle_get_owner_vehicles'],

        // ── Payments ─────────────────────────────────────────────────
        'get_payments'                => ['payments.php', 'handle_get_payments'],
        'save_payment'                => ['payments.php', 'handle_save_payment'],
        'process_payment'             => ['payments.php', 'handle_process_payment'],
        'process_service_payment'     => ['payments.php', 'handle_process_service_payment'],
        'delete_payment'              => ['payments.php', 'handle_delete_payment'],
        'reconcile_payments'          => ['payments.php', 'handle_reconcile_payments'],
        'bulk_update_payments'        => ['payments.php', 'handle_bulk_update_payments'],
        'get_payment_reconciliation_status' => ['payments.php', 'handle_get_payment_reconciliation_status'],
        'get_payment_receipt'         => ['payments.php', 'handle_get_payment_receipt'],

        // ── Payment Proofs ───────────────────────────────────────────
        'get_payment_proofs'          => ['payment_proofs.php', 'handle_get_payment_proofs'],
        'update_payment_proof'        => ['payment_proofs.php', 'handle_update_payment_proof'],
        'delete_payment_proof'        => ['payment_proofs.php', 'handle_delete_payment_proof'],

        // ── Arrears ──────────────────────────────────────────────────
        'get_arrears'                 => ['arrears.php', 'handle_get_arrears'],
        'save_arrear'                 => ['arrears.php', 'handle_save_arrear'],
        'delete_arrear'               => ['arrears.php', 'handle_delete_arrear'],
        'mark_arrear_paid'            => ['arrears.php', 'handle_mark_arrear_paid'],
        'mark_arrear_unpaid'          => ['arrears.php', 'handle_mark_arrear_unpaid'],
        'generate_arrears_for_properties' => ['arrears.php', 'handle_generate_arrears_for_properties'],

        // ── Expenses ─────────────────────────────────────────────────
        'get_expenses'                => ['expenses.php', 'handle_get_expenses'],
        'save_expense'                => ['expenses.php', 'handle_save_expense'],
        'void_expense'                => ['expenses.php', 'handle_void_expense'],

        // ── Budget ───────────────────────────────────────────────────
        'get_budgets'                 => ['budget.php', 'handle_get_budgets'],
        'save_budget'                 => ['budget.php', 'handle_save_budget'],
        'delete_budget'               => ['budget.php', 'handle_delete_budget'],

        // ── Inventory ────────────────────────────────────────────────
        'get_inventory'               => ['inventory.php', 'handle_get_inventory'],
        'save_inventory'              => ['inventory.php', 'handle_save_inventory'],
        'delete_inventory'            => ['inventory.php', 'handle_delete_inventory'],
        'bulk_update_inventory'       => ['inventory.php', 'handle_bulk_update_inventory'],
        'rent_equipment'              => ['inventory.php', 'handle_rent_equipment'],
        'return_equipment'            => ['inventory.php', 'handle_return_equipment'],
        'get_rental_data'             => ['inventory.php', 'handle_get_rental_data'],

        // ── Bookings ─────────────────────────────────────────────────
        'get_bookings'                => ['bookings.php', 'handle_get_bookings'],
        'save_booking'                => ['bookings.php', 'handle_save_booking'],
        'delete_booking'              => ['bookings.php', 'handle_delete_booking'],
        'cancel_booking'              => ['bookings.php', 'handle_cancel_booking'],
        'get_booking_statistics'      => ['bookings.php', 'handle_get_booking_statistics'],

        // ── Maintenance ──────────────────────────────────────────────
        'get_maintenance_list'        => ['maintenance.php', 'handle_get_maintenance_list'],
        'create_maintenance_request'  => ['maintenance.php', 'handle_create_maintenance_request'],
        'update_maintenance_request'  => ['maintenance.php', 'handle_update_maintenance_request'],

        // ── Announcements ────────────────────────────────────────────
        'get_announcements'           => ['announcements.php', 'handle_get_announcements'],
        'save_announcement'           => ['announcements.php', 'handle_save_announcement'],
        'delete_announcement'         => ['announcements.php', 'handle_delete_announcement'],
        'recall_announcement'         => ['announcements.php', 'handle_recall_announcement'],

        // ── Events ───────────────────────────────────────────────────
        'get_events'                  => ['events.php', 'handle_get_events'],
        'save_event'                  => ['events.php', 'handle_save_event'],
        'delete_event'                => ['events.php', 'handle_delete_event'],
        'get_event_rsvps'             => ['events.php', 'handle_get_event_rsvps'],
        'print_attendance_sheet'      => ['events.php', 'handle_print_attendance_sheet'],

        // ── Violations ───────────────────────────────────────────────
        'get_violations'              => ['violations.php', 'handle_get_violations'],
        'save_violation'              => ['violations.php', 'handle_save_violation'],
        'delete_violation'            => ['violations.php', 'handle_delete_violation'],
        'bulk_update_violations'      => ['violations.php', 'handle_bulk_update_violations'],

        // ── Documents ────────────────────────────────────────────────
        'get_documents'               => ['documents.php', 'handle_get_documents'],
        'save_document'               => ['documents.php', 'handle_save_document'],
        'delete_document'             => ['documents.php', 'handle_delete_document'],

        // ── Stickers ─────────────────────────────────────────────────
        'get_stickers'                => ['stickers.php', 'handle_get_stickers'],
        'save_sticker'                => ['stickers.php', 'handle_save_sticker'],
        'delete_sticker'              => ['stickers.php', 'handle_delete_sticker'],

        // ── Users ────────────────────────────────────────────────────
        'get_users'                   => ['users.php', 'handle_get_users'],
        'save_user'                   => ['users.php', 'handle_save_user'],
        'delete_user'                 => ['users.php', 'handle_delete_user'],
        'toggle_user_otp'             => ['users.php', 'handle_toggle_user_otp'],
        'unlock_user'                 => ['users.php', 'handle_unlock_user'],
        'reset_user_password'         => ['users.php', 'handle_reset_user_password'],
        'bulk_update_users'           => ['users.php', 'handle_bulk_update_users'],
        'change_password'             => ['users.php', 'handle_change_password'],
        'update_profile'              => ['users.php', 'handle_update_profile'],
        'upload_avatar'               => ['users.php', 'handle_upload_avatar'],

        // ── Fines ────────────────────────────────────────────────────
        'get_fines_data'              => ['fines.php', 'handle_get_fines_data'],
        'create_fine'                 => ['fines.php', 'handle_create_fine'],
        'update_fine_status'          => ['fines.php', 'handle_update_fine_status'],
        'delete_fine'                 => ['fines.php', 'handle_delete_fine'],

        // ── Collection Tracking ──────────────────────────────────────
        'get_collection_logs'         => ['collection.php', 'handle_get_collection_logs'],
        'log_collection_attempt'      => ['collection.php', 'handle_log_collection_attempt'],
        'delete_collection_log'       => ['collection.php', 'handle_delete_collection_log'],

        // ── Tenant Management ────────────────────────────────────────
        'get_tenant_records'          => ['tenant_management.php', 'handle_get_tenant_records'],
        'add_tenant_record'           => ['tenant_management.php', 'handle_add_tenant_record'],
        'delete_tenant_record'        => ['tenant_management.php', 'handle_delete_tenant_record'],

        // ── Tenants (Occupant) ───────────────────────────────────────
        'get_tenants'                 => ['tenants.php', 'handle_get_tenants'],
        'save_tenant'                 => ['tenants.php', 'handle_save_tenant'],
        'delete_tenant'               => ['tenants.php', 'handle_delete_tenant'],

        // ── Refunds ──────────────────────────────────────────────────
        'get_all_refunds'             => ['refunds.php', 'handle_get_all_refunds'],
        'get_refund_data'             => ['refunds.php', 'handle_get_refund_data'],
        'process_refund'              => ['refunds.php', 'handle_process_refund'],
        'update_refund'               => ['refunds.php', 'handle_update_refund'],

        // ── Bonds ────────────────────────────────────────────────────
        'list_bond_types'             => ['bonds.php', 'handle_list_bond_types'],
        'save_bond_type'              => ['bonds.php', 'handle_save_bond_type'],
        'delete_bond_type'            => ['bonds.php', 'handle_delete_bond_type'],
        'toggle_bond_type_status'     => ['bonds.php', 'handle_toggle_bond_type_status'],
        'get_bond_receipt'            => ['bonds.php', 'handle_get_bond_receipt'],
        'forfeit_bond'                => ['bonds.php', 'handle_forfeit_bond'],

        // ── SOA / PDF ────────────────────────────────────────────────
        'generate_soa_pdf'                        => ['soa.php', 'handle_generate_soa_pdf'],
        'generate_bulk_soa_pdf_filtered'          => ['soa.php', 'handle_generate_bulk_soa_pdf_filtered'],
        'get_recipients_for_bulk_soa'             => ['soa.php', 'handle_get_recipients_for_bulk_soa'],
        'get_recipients_for_bulk_soa_by_month'    => ['soa.php', 'handle_get_recipients_for_bulk_soa_by_month'],
        'send_soa_email'                          => ['soa.php', 'handle_send_soa_email'],

        // ── Delinquency ──────────────────────────────────────────────
        'get_delinquents_list'                    => ['delinquency.php', 'handle_get_delinquents_list'],
        'get_delinquency_snapshot_dates'          => ['delinquency.php', 'handle_get_delinquency_snapshot_dates'],
        'get_delinquency_snapshot'                => ['delinquency.php', 'handle_get_delinquency_snapshot'],
        'generate_delinquency_snapshot'           => ['delinquency.php', 'handle_generate_delinquency_snapshot'],
        'get_property_standing_history'           => ['delinquency.php', 'handle_get_property_standing_history'],
        'get_standing_trend'                      => ['delinquency.php', 'handle_get_standing_trend'],
        'print_delinquency_snapshot_pdf'          => ['delinquency.php', 'handle_print_delinquency_snapshot_pdf'],
        'generate_bulk_delinquent_pdf'            => ['delinquency.php', 'handle_generate_bulk_delinquent_pdf'],
        'generate_bulk_delinquent_letters_pdf'    => ['delinquency.php', 'handle_generate_bulk_delinquent_letters_pdf'],
        'get_delinquent_recipients'               => ['delinquency.php', 'handle_get_delinquent_recipients'],
        'send_delinquent_letter_email'            => ['delinquency.php', 'handle_send_delinquent_letter_email'],
        'generate_delinquent_letter_pdf'          => ['delinquency.php', 'handle_generate_delinquent_letter_pdf'],

        // ── Settings ─────────────────────────────────────────────────
        'save_settings'               => ['settings.php', 'handle_save_settings'],
        'apply_arrears_event'         => ['settings.php', 'handle_apply_arrears_event'],
        'import_data'                 => ['settings.php', 'handle_import_data'],
        'save_module_config'          => ['settings.php', 'handle_save_module_config'],

        // ── SOA Templates ────────────────────────────────────────────
        'get_soa_templates'           => ['soa_templates.php', 'handle_get_soa_templates'],
        'save_soa_template'           => ['soa_templates.php', 'handle_save_soa_template'],
        'delete_soa_template'         => ['soa_templates.php', 'handle_delete_soa_template'],
        'preview_soa_template'        => ['soa_templates.php', 'handle_preview_soa_template'],

        // ── Backup & Export ──────────────────────────────────────────
        'create_backup'               => ['backup.php', 'handle_create_backup'],
        'list_backups'                => ['backup.php', 'handle_list_backups'],
        'delete_backup'               => ['backup.php', 'handle_delete_backup'],
        'export_table_csv'            => ['backup.php', 'handle_export_table_csv'],

        // ── Portal Editor ────────────────────────────────────────────
        'save_portal_settings'        => ['settings.php', 'handle_save_portal_settings'],

        // ── Property Transfers ───────────────────────────────────────
        'transfer_property'           => ['transfers.php', 'handle_transfer_property'],
        'get_transfers'               => ['transfers.php', 'handle_get_transfers'],
        'delete_transfer'             => ['transfers.php', 'handle_delete_transfer'],

        // ── Communications ───────────────────────────────────────────
        'sync_communications'         => ['communications.php', 'handle_sync_communications'],
        'reply_communication'         => ['communications.php', 'handle_reply_communication'],
        'delete_communication_thread' => ['communications.php', 'handle_delete_communication_thread'],

        // ── Products & Services ──────────────────────────────────────
        'get_products_services'           => ['products_services.php', 'handle_get_products_services'],
        'save_product_service'            => ['products_services.php', 'handle_save_product_service'],
        'delete_product_service'          => ['products_services.php', 'handle_delete_product_service'],
        'toggle_product_service_status'   => ['products_services.php', 'handle_toggle_product_service_status'],

        // ── Discount Rules ───────────────────────────────────────────
        'get_discount_rules'              => ['discount_rules.php', 'handle_get_discount_rules'],
        'save_discount_rule'              => ['discount_rules.php', 'handle_save_discount_rule'],
        'delete_discount_rule'            => ['discount_rules.php', 'handle_delete_discount_rule'],
        'toggle_discount_rule_status'     => ['discount_rules.php', 'handle_toggle_discount_rule_status'],
        'get_discount_applications'       => ['discount_rules.php', 'handle_get_discount_applications'],

        // ── Dues Matrix ──────────────────────────────────────────────
        'get_dues_matrix'             => ['dues_matrix.php', 'handle_get_dues_matrix'],

        // ── Invoices ─────────────────────────────────────────────────
        'get_invoices'                => ['invoices.php', 'handle_get_invoices'],
        'get_invoice_detail'          => ['invoices.php', 'handle_get_invoice_detail'],
        'get_invoice_summary'         => ['invoices.php', 'handle_get_invoice_summary'],
        'save_invoice'                => ['invoices.php', 'handle_save_invoice'],
        'delete_invoice'              => ['invoices.php', 'handle_delete_invoice'],
        'update_invoice_status'       => ['invoices.php', 'handle_update_invoice_status'],
        'apply_payment_to_invoice'    => ['invoices.php', 'handle_apply_payment_to_invoice'],
        'remove_payment_from_invoice' => ['invoices.php', 'handle_remove_payment_from_invoice'],

        // ── Property Services ────────────────────────────────────────
        'get_property_services'       => ['property_services.php', 'handle_get_property_services'],
        'assign_property_service'     => ['property_services.php', 'handle_assign_property_service'],
        'update_property_service'     => ['property_services.php', 'handle_update_property_service'],
        'remove_property_service'     => ['property_services.php', 'handle_remove_property_service'],

        // ── Concerns ─────────────────────────────────────────────────
        'get_concerns'                => ['concerns.php', 'handle_get_concerns'],
        'get_concern_detail'          => ['concerns.php', 'handle_get_concern_detail'],
        'get_concern_summary'         => ['concerns.php', 'handle_get_concern_summary'],
        'save_concern'                => ['concerns.php', 'handle_save_concern'],
        'update_concern_status'       => ['concerns.php', 'handle_update_concern_status'],
        'assign_concern'              => ['concerns.php', 'handle_assign_concern'],
        'add_concern_comment'         => ['concerns.php', 'handle_add_concern_comment'],
        'delete_concern'              => ['concerns.php', 'handle_delete_concern'],

        // ── Accounting: Chart of Accounts ────────────────────────────
        'get_chart_of_accounts'       => ['accounting/chart_of_accounts.php', 'handle_get_chart_of_accounts'],
        'save_account'                => ['accounting/chart_of_accounts.php', 'handle_save_account'],
        'delete_account'              => ['accounting/chart_of_accounts.php', 'handle_delete_account'],

        // ── Accounting: Journal Entries ──────────────────────────────
        'get_journal_entries'         => ['accounting/journal_entries.php', 'handle_get_journal_entries'],
        'get_journal_entry_detail'    => ['accounting/journal_entries.php', 'handle_get_journal_entry_detail'],
        'save_journal_entry'          => ['accounting/journal_entries.php', 'handle_save_journal_entry'],
        'post_journal_entry'          => ['accounting/journal_entries.php', 'handle_post_journal_entry'],
        'reverse_journal_entry'       => ['accounting/journal_entries.php', 'handle_reverse_journal_entry'],
        'delete_journal_entry'        => ['accounting/journal_entries.php', 'handle_delete_journal_entry'],

        // ── Accounting: Fund Transfers ───────────────────────────────
        'get_fund_transfers'          => ['accounting/fund_transfers.php', 'handle_get_fund_transfers'],
        'save_fund_transfer'          => ['accounting/fund_transfers.php', 'handle_save_fund_transfer'],

        // ── Accounting: Transaction History ──────────────────────────
        'get_transaction_history'     => ['accounting/transactions.php', 'handle_get_transaction_history'],
        'get_account_ledger'          => ['accounting/transactions.php', 'handle_get_account_ledger'],
        'get_trial_balance'           => ['accounting/transactions.php', 'handle_get_trial_balance'],

        // ── Accounting: Financial Reports ────────────────────────────
        'get_profit_loss'             => ['accounting/financial_reports.php', 'handle_get_profit_loss'],
        'get_balance_sheet'           => ['accounting/financial_reports.php', 'handle_get_balance_sheet'],
        'get_cash_flow'               => ['accounting/financial_reports.php', 'handle_get_cash_flow'],
        'get_aging_report'            => ['accounting/financial_reports.php', 'handle_get_aging_report'],
        'get_daily_expenses'          => ['accounting/financial_reports.php', 'handle_get_daily_expenses'],

        // ── Reports ──────────────────────────────────────────────────
        'get_reports'                 => ['reports.php', 'handle_get_reports'],
        'get_audit_log'               => ['reports.php', 'handle_get_audit_log'],

        // ── Guard Accounts ───────────────────────────────────────────
        'get_guard_accounts'          => ['guard_accounts.php', 'handle_get_guard_accounts'],
        'save_guard_account'          => ['guard_accounts.php', 'handle_save_guard_account'],
        'delete_guard_account'        => ['guard_accounts.php', 'handle_delete_guard_account'],
        'get_gate_log'                => ['guard_accounts.php', 'handle_get_gate_log'],

        // ── Construction Permits ─────────────────────────────────────
        'get_construction_permits'    => ['construction_permits.php', 'handle_get_construction_permits'],
        'get_construction_permit'     => ['construction_permits.php', 'handle_get_construction_permit'],
        'save_construction_permit'    => ['construction_permits.php', 'handle_save_construction_permit'],
        'delete_construction_permit'  => ['construction_permits.php', 'handle_delete_construction_permit'],
        'update_permit_status'        => ['construction_permits.php', 'handle_update_permit_status'],
        'approve_permit'              => ['construction_permits.php', 'handle_approve_permit'],
        'reject_permit'               => ['construction_permits.php', 'handle_reject_permit'],
        'request_permit_revision'     => ['construction_permits.php', 'handle_request_permit_revision'],
        'upload_construction_doc'     => ['construction_permits.php', 'handle_upload_construction_doc'],
        'delete_construction_doc'     => ['construction_permits.php', 'handle_delete_construction_doc'],
        'add_permit_comment'          => ['construction_permits.php', 'handle_add_permit_comment'],
        'save_construction_worker'    => ['construction_permits.php', 'handle_save_construction_worker'],
        'delete_construction_worker'  => ['construction_permits.php', 'handle_delete_construction_worker'],
        'assign_permit'               => ['construction_permits.php', 'handle_assign_permit'],
        'get_permit_workflow'         => ['construction_permits.php', 'handle_get_permit_workflow'],
        'save_permit_workflow_step'   => ['construction_permits.php', 'handle_save_permit_workflow_step'],
        'delete_permit_workflow_step' => ['construction_permits.php', 'handle_delete_permit_workflow_step'],
        'reorder_permit_workflow'     => ['construction_permits.php', 'handle_reorder_permit_workflow'],
        'reset_permit_workflow'       => ['construction_permits.php', 'handle_reset_permit_workflow'],
        'validate_permit_workflow'    => ['construction_permits.php', 'handle_validate_permit_workflow'],

        // ── Setup Wizard ─────────────────────────────────────────────
        'get_setup_wizard'            => ['setup_wizard.php', 'handle_get_setup_wizard'],
        'save_setup_wizard'           => ['setup_wizard.php', 'handle_save_setup_wizard'],
        'complete_setup_wizard'       => ['setup_wizard.php', 'handle_complete_setup_wizard'],
        'skip_setup_wizard'           => ['setup_wizard.php', 'handle_skip_setup_wizard'],
        'test_wizard_smtp'            => ['setup_wizard.php', 'handle_test_wizard_smtp'],

        // ── Generic Data ─────────────────────────────────────────────
        'get_data'                    => ['generic_data.php', 'handle_get_data'],
        'get_property_details'        => ['generic_data.php', 'handle_get_property_details'],
        'get_pos_data'                => ['generic_data.php', 'handle_get_pos_data'],
        'global_search'               => ['generic_data.php', 'handle_global_search'],
        'get_distinct_blocks'         => ['generic_data.php', 'handle_get_distinct_blocks'],
        'get_users_list'              => ['generic_data.php', 'handle_get_users_list'],
        'bulk_delete'                 => ['generic_data.php', 'handle_bulk_delete'],
        'get_all_bond_types'          => ['generic_data.php', 'handle_get_all_bond_types'],
        'get_all_bookings'            => ['generic_data.php', 'handle_get_all_bookings'],
        'get_payment_years'           => ['generic_data.php', 'handle_get_payment_years'],
        'get_data_health_report'      => ['generic_data.php', 'handle_get_data_health_report'],
        'get_system_overview'         => ['generic_data.php', 'handle_get_system_overview'],

        // ── Dashboard additions ───────────────────────────────────────
        'get_onboarding_progress'     => ['dashboard.php', 'handle_get_onboarding_progress'],
        'dismiss_onboarding'          => ['dashboard.php', 'handle_dismiss_onboarding'],
        'get_dashboard_widgets'       => ['dashboard.php', 'handle_get_dashboard_widgets'],

        // ── Properties additions ──────────────────────────────────────
        'get_property_history'        => ['properties.php', 'handle_get_property_history'],
        'get_payment_behavior'        => ['properties.php', 'handle_get_payment_behavior'],
        'get_payment_terms'           => ['properties.php', 'handle_get_payment_terms'],
        'save_payment_term'           => ['properties.php', 'handle_save_payment_term'],
        'delete_payment_term'         => ['properties.php', 'handle_delete_payment_term'],
        'get_property_tenant'         => ['properties.php', 'handle_get_property_tenant'],

        // ── Users additions ───────────────────────────────────────────
        'remove_avatar'               => ['users.php', 'handle_remove_avatar'],
        'force_change_password'       => ['users.php', 'handle_force_change_password'],

        // ── Communications additions ──────────────────────────────────
        'get_communications'          => ['communications.php', 'handle_get_communications'],
        'mark_communication_read'     => ['communications.php', 'handle_mark_communication_read'],
        'mark_all_communications_read'=> ['communications.php', 'handle_mark_all_communications_read'],
        'get_notification_prefs'      => ['communications.php', 'handle_get_notification_prefs'],
        'save_notification_prefs'     => ['communications.php', 'handle_save_notification_prefs'],

        // ── Settings additions ────────────────────────────────────────
        'get_import_template'         => ['settings.php', 'handle_get_import_template'],
        'save_billing_settings'       => ['settings.php', 'handle_save_billing_settings'],
        'auto_check_arrears'          => ['settings.php', 'handle_auto_check_arrears'],
        'run_overdue_flagging'        => ['settings.php', 'handle_run_overdue_flagging'],
        'send_bulk_reminders'         => ['settings.php', 'handle_send_bulk_reminders'],
        'send_individual_reminder'    => ['settings.php', 'handle_send_individual_reminder'],

        // ── Letter Templates ──────────────────────────────────────────
        'get_letter_templates'              => ['letter_templates.php', 'handle_get_letter_templates'],
        'save_letter_template'              => ['letter_templates.php', 'handle_save_letter_template'],
        'delete_letter_template'            => ['letter_templates.php', 'handle_delete_letter_template'],
        'get_letter_homeowners'             => ['letter_templates.php', 'handle_get_letter_homeowners'],
        'send_single_letter_email'          => ['letter_templates.php', 'handle_send_single_letter_email'],
        'get_recipients_for_announcement'   => ['letter_templates.php', 'handle_get_recipients_for_announcement'],
        'send_single_announcement_email'    => ['letter_templates.php', 'handle_send_single_announcement_email'],
        'get_portal_migration_recipients'   => ['letter_templates.php', 'handle_get_portal_migration_recipients'],
        'send_single_portal_migration_email'=> ['letter_templates.php', 'handle_send_single_portal_migration_email'],

        // ── Audit Center ──────────────────────────────────────────────
        'audit_dashboard_data'        => ['audit_center.php', 'handle_audit_dashboard_data'],
        'audit_collections_detail'    => ['audit_center.php', 'handle_audit_collections_detail'],
        'audit_expenses_detail'       => ['audit_center.php', 'handle_audit_expenses_detail'],
        'audit_budget_variance'       => ['audit_center.php', 'handle_audit_budget_variance'],
        'audit_reconciliation_history'=> ['audit_center.php', 'handle_audit_reconciliation_history'],
        'audit_bond_refunds_detail'   => ['audit_center.php', 'handle_audit_bond_refunds_detail'],
        'audit_delinquency_analysis'  => ['audit_center.php', 'handle_audit_delinquency_analysis'],
        'audit_save_report'           => ['audit_center.php', 'handle_audit_save_report'],
        'audit_get_reports'           => ['audit_center.php', 'handle_audit_get_reports'],
        'audit_get_report_detail'     => ['audit_center.php', 'handle_audit_get_report_detail'],
        'audit_delete_report'         => ['audit_center.php', 'handle_audit_delete_report'],

        // ── DHSUD Financial Reports (#62) ─────────────────────────────
        'generate_dhsud_report'       => ['dhsud_reports.php', 'handle_generate_dhsud_report'],
        'get_dhsud_reports'           => ['dhsud_reports.php', 'handle_get_dhsud_reports'],
        'get_dhsud_report_detail'     => ['dhsud_reports.php', 'handle_get_dhsud_report_detail'],
        'review_dhsud_report'         => ['dhsud_reports.php', 'handle_review_dhsud_report'],
        'submit_dhsud_report'         => ['dhsud_reports.php', 'handle_submit_dhsud_report'],
        'download_dhsud_report'       => ['dhsud_reports.php', 'handle_download_dhsud_report'],
        'get_dhsud_coa_mapping'       => ['dhsud_reports.php', 'handle_get_dhsud_coa_mapping'],
        'update_dhsud_coa_mapping'    => ['dhsud_reports.php', 'handle_update_dhsud_coa_mapping'],

        // ── QR Gate Pass (#63) ────────────────────────────────────────
        'create_gate_pass'            => ['gate_passes.php', 'handle_create_gate_pass'],
        'get_gate_passes'             => ['gate_passes.php', 'handle_get_gate_passes'],
        'get_gate_pass_detail'        => ['gate_passes.php', 'handle_get_gate_pass_detail'],
        'approve_gate_pass'           => ['gate_passes.php', 'handle_approve_gate_pass'],
        'revoke_gate_pass'            => ['gate_passes.php', 'handle_revoke_gate_pass'],
        'scan_gate_pass'              => ['gate_passes.php', 'handle_scan_gate_pass'],
        'get_gate_pass_log'           => ['gate_passes.php', 'handle_get_gate_pass_log'],
        'get_gate_pass_qr'            => ['gate_passes.php', 'handle_get_gate_pass_qr'],

        // ── Facility Calendar (#64) ───────────────────────────────────
        'get_facilities'              => ['bookings.php', 'handle_get_facilities'],
        'manage_facility'             => ['bookings.php', 'handle_manage_facility'],
        'block_facility_dates'        => ['bookings.php', 'handle_block_facility_dates'],
        'check_booking_availability'  => ['bookings.php', 'handle_check_booking_availability'],
        'get_calendar_events'         => ['bookings.php', 'handle_get_calendar_events'],

        // ── Maintenance Dashboard (#65) ───────────────────────────────
        'get_maintenance_board'       => ['maintenance.php', 'handle_get_maintenance_board'],
        'get_maintenance_stats'       => ['maintenance.php', 'handle_get_maintenance_stats'],
        'assign_maintenance'          => ['maintenance.php', 'handle_assign_maintenance'],
        'update_maintenance_status'   => ['maintenance.php', 'handle_update_maintenance_status'],
        'add_maintenance_activity'    => ['maintenance.php', 'handle_add_maintenance_activity'],
        'rate_maintenance'            => ['maintenance.php', 'handle_rate_maintenance'],
        'get_maintenance_timeline'    => ['maintenance.php', 'handle_get_maintenance_timeline'],
        'escalate_maintenance'        => ['maintenance.php', 'handle_escalate_maintenance'],
        'get_maintenance_sla_report'  => ['maintenance.php', 'handle_get_maintenance_sla_report'],
    ];
}
