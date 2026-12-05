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

try {
    // Core modules (TCPDF / PHPMailer are loaded on demand via ensure_tcpdf / ensure_phpmailer)
    require_once __DIR__ . '/modules/billing_catalog.php';
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/modules/helpers.php';
    require_once __DIR__ . '/modules/email.php';
    require_once __DIR__ . '/modules/portal_notifier.php';
    require_once __DIR__ . '/modules/calculations.php';
    require_once __DIR__ . '/modules/pdf_generators.php';
    // Event bus (H1) — must load BEFORE handlers so emit() is callable.
    // subscribers.php registers all listeners at boot; no DB I/O occurs there.
    require_once __DIR__ . '/event_bus.php';
    require_once __DIR__ . '/subscribers.php';
    // Audit hash chain (H3) — must load before any log_action() call.
    require_once __DIR__ . '/audit_chain.php';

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

    if ($action === 'officer_forgot_password') {
        require __DIR__ . '/modules/officer_password.php';
        echo json_encode(handle_officer_forgot_password($pdo, $input_data));
        exit;
    }

    if ($action === 'officer_forgot_password_reset') {
        require __DIR__ . '/modules/officer_password.php';
        echo json_encode(handle_officer_forgot_password_reset($pdo, $input_data));
        exit;
    }

    if ($action === 'get_settings') {
        $all_settings = redact_settings_for_client(get_all_settings($pdo));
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
    // FORCE-LOGOUT ENFORCEMENT (session epoch)
    // ═══════════════════════════════════════════════════════════════════════
    // A superadmin "force logout" bumps the user's DB session_epoch. If this
    // session was stamped (at login) with an older epoch, end it now. Fail open
    // on any error so a bug can never lock out a legitimate user.
    try {
        if (isset($_SESSION['session_epoch']) && function_exists('get_user_session_epoch')) {
            $db_epoch = get_user_session_epoch($pdo, $user_id);
            if ($db_epoch > (int)$_SESSION['session_epoch']) {
                session_destroy();
                http_response_code(403);
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Your session was ended by an administrator. Please sign in again.',
                ]);
                exit;
            }
        }
    } catch (\Throwable $e) {
        // fail open — never lock out on an unexpected error
    }

    // Community is the only sold plan and includes every officer feature.
    // Feature access is permission/role based, not a leftover Starter/Pro/Enterprise matrix.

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
                'properties', 'properties_edit', 'properties_delete', 'property',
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
                'product_variants',
                'property_services', 'property_services_edit',
                'chart_of_accounts', 'chart_of_accounts_edit', 'chart_of_accounts_delete',
                'journal_entries', 'journal_entries_edit', 'journal_entries_delete',
                'fund_transfers', 'fund_transfers_edit',
                'transaction_history', 'financial_reports',
                'module_management', 'backup_export', 'portal_editor', 'feature_roadmap',
                'audit_center', 'neighborhood_map',
                'gate_log', 'gate_pass_edit',
                'dhsud_filing',
                'construction_permits', 'construction_permits_edit', 'construction_permits_delete',
                // G4/G5/G7/G9 globals
                'tenant_health', 'approval_inbox', 'impersonate_homeowner',
                // Bank Reconciliation
                'bank_reconciliation', 'bank_reconciliation_edit',
                'workflow_engine', 'workflow_engine_edit',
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
                'dhsud_filing',
                'construction_permits', 'construction_permits_edit',
                // G4/G7/G9 globals (admin gets approval inbox + tenant health + impersonation)
                'tenant_health', 'approval_inbox', 'impersonate_homeowner',
                // Bank Reconciliation
                'bank_reconciliation', 'bank_reconciliation_edit',
                'workflow_engine', 'workflow_engine_edit',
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
        // Global Search (G8) — any authenticated user with dashboard access
        'search_global'                           => 'dashboard',
        // Lookup values — needed by POS and most forms
        'get_lookup_values'                       => 'dashboard',
        'get_all_lookup_values'                   => 'dashboard',
        'get_reference_data_summary'              => 'settings',
        'save_lookup_value'                       => 'lookup_manager',
        'delete_lookup_value'                     => 'lookup_manager',
        'reorder_lookup_values'                   => 'lookup_manager',
        'seed_lookup_category'                    => 'lookup_manager',
        // Tenant Health (G9) — admin-equivalent operators
        'get_tenant_health'                       => 'tenant_health',
        // Approval Inbox (G7) — cross-module pending queue
        'get_approval_inbox'                      => 'approval_inbox',
        // Bulk Dues Console (G5)
        'get_bulk_dues_status'                    => 'property-arrears_edit',
        'bulk_generate_dues'                      => 'property-arrears_edit',
        // Impersonation (G4) — read-only homeowner shadow
        'start_homeowner_impersonation'           => 'impersonate_homeowner',
        'end_homeowner_impersonation'             => 'impersonate_homeowner',
        'list_active_impersonations'              => 'impersonate_homeowner',
        'list_impersonation_targets'              => 'impersonate_homeowner',
        // Bank Reconciliation
        'upload_bank_csv'                         => 'bank_reconciliation_edit',
        'list_bank_imports'                       => 'bank_reconciliation',
        'get_bank_import'                         => 'bank_reconciliation',
        'confirm_bank_match'                      => 'bank_reconciliation_edit',
        'ignore_bank_line'                        => 'bank_reconciliation_edit',
        'reverse_bank_match'                      => 'bank_reconciliation_edit',
        'delete_bank_import'                      => 'bank_reconciliation_edit',
        // Dashboard Designer
        'list_dashboard_widgets'                  => 'dashboard',
        'get_dashboard_layout'                    => 'dashboard',
        'save_dashboard_layout'                   => 'dashboard',
        'reset_dashboard_layout'                  => 'dashboard',
        // Workflow Engine (opt-in)
        'list_workflows'                          => 'workflow_engine',
        'get_workflow'                            => 'workflow_engine',
        'save_workflow'                           => 'workflow_engine_edit',
        'delete_workflow'                         => 'workflow_engine_edit',
        'start_workflow'                          => 'workflow_engine_edit',
        'advance_workflow'                        => 'workflow_engine_edit',
        'reject_workflow'                         => 'workflow_engine_edit',
        'list_workflow_instances'                 => 'workflow_engine',
        // Owners
        'get_owners'                              => ['owners', 'pos'],
        'save_owner'                              => 'owners_edit',
        'delete_owner'                            => 'owners_delete',
        // Payments
        'get_payments'                            => 'payments',
        'save_payment'                            => 'payments_edit',
        'process_payment'                         => ['payments_edit', 'pos'],
        'process_service_payment'                 => ['payments_edit', 'pos'],
        'delete_payment'                          => 'payments_delete',
        'reconcile_payments'                      => 'payments_edit',
        'bulk_update_payments'                    => 'payments_edit',
        // Expenses
        'get_expenses'                            => 'expenses',
        'save_expense'                            => 'expenses_edit',
        'void_expense'                            => 'expenses_delete',
        // Budget
        'get_budgets'                             => 'budget',
        'save_budget'                             => 'budget_edit',
        'delete_budget'                           => 'budget_delete',
        // Inventory
        'get_inventory'                           => 'inventory',
        'save_inventory'                          => 'inventory_edit',
        'delete_inventory'                        => 'inventory_delete',
        'bulk_update_inventory'                   => 'inventory_edit',
        'rent_equipment'                          => 'inventory_edit',
        'return_equipment'                        => 'inventory_edit',
        // Properties
        'get_properties'                          => ['properties', 'pos'],
        'get_property'                            => ['properties', 'property', 'pos'],
        'add_property'                            => 'properties_edit',
        'save_property'                           => 'properties_edit',
        'delete_property'                         => 'properties_delete',   // superadmin only; the handler enforces it too
        'bulk_update_properties'                  => 'properties_edit',
        'preview_property_arrears'                => 'properties_edit',
        'import_properties_csv'                   => 'properties_edit',
        // Announcements
        'get_announcements'                       => 'announcements',
        'save_announcement'                       => 'announcements_edit',
        'delete_announcement'                     => 'announcements_delete',
        'recall_announcement'                     => 'announcements_edit',
        // Events
        'get_events'                              => 'events',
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
        'get_delinquents_list'                    => 'reports',
        'generate_bulk_delinquent_pdf'            => 'reports',
        'generate_bulk_delinquent_letters_pdf'    => 'reports',
        'get_delinquent_recipients'               => 'reports',
        'send_delinquent_letter_email'            => 'reports',
        'generate_delinquent_letter_pdf'          => 'reports',
        'get_reports'                             => 'reports',
        'generate_report'                         => 'reports',
        'budget_vs_actual'                        => 'reports',
        // Audit / Event Log — gated through audit_log permission
        'get_audit_log'                           => 'audit_log',
        'get_event_log'                           => 'audit_log',
        'get_event_log_detail'                    => 'audit_log',
        // Violations
        'get_violations'                          => 'violations',
        'save_violation'                          => 'violations_edit',
        'delete_violation'                        => 'violations_delete',
        'bulk_update_violations'                  => 'violations_edit',
        // Documents
        // authz fix: gate the read path so low-privilege roles (e.g. auditor)
        // cannot list private (is_public=0) documents or their file paths.
        'get_documents'                           => 'documents',
        'save_document'                           => 'documents_edit',
        'delete_document'                         => 'documents_delete',
        // Stickers
        'get_stickers'                            => 'stickers',
        'save_sticker'                            => 'stickers_edit',
        'delete_sticker'                          => 'stickers_edit',
        // Users
        'get_users'                               => 'users',
        'save_user'                               => 'users_edit',
        'delete_user'                             => 'users_delete',
        'toggle_user_otp'                         => 'users_edit',
        'unlock_user'                             => 'users_edit',
        'reset_user_password'                     => 'users_edit',
        'bulk_update_users'                       => 'users_edit',
        'change_password'                         => 'profile',
        'update_profile'                          => 'profile',
        'upload_avatar'                           => 'profile',
        // Bookings
        'get_bookings'                            => 'bookings',
        'save_booking'                            => 'bookings_edit',
        'delete_booking'                          => 'bookings_delete',
        'cancel_booking'                          => 'bookings_edit',
        // Maintenance
        'get_maintenance_list'                    => 'maintenance',
        'create_maintenance_request'              => 'maintenance_edit',
        'update_maintenance_request'              => 'maintenance_edit',
        // Fines
        'get_fines_data'                          => 'fines',
        'create_fine'                             => 'fines_edit',
        'update_fine_status'                      => 'fines_edit',
        'delete_fine'                             => 'fines_delete',
        // Collection tracking
        'get_collection_logs'                     => 'collection-tracking',
        'log_collection_attempt'                  => 'collection-tracking_edit',
        'delete_collection_log'                   => 'collection-tracking_delete',
        // Tenants
        'add_tenant_record'                       => 'tenant-management_edit',
        'delete_tenant_record'                    => 'tenant-management_delete',
        'get_tenants'                             => 'tenants',
        'save_tenant'                             => 'tenants_edit',
        'delete_tenant'                           => 'tenants_delete',
        // Arrears
        'get_arrears'                             => 'property-arrears',
        'get_billing_period_default'              => 'property-arrears',
        'save_arrear'                             => 'property-arrears_edit',
        'delete_arrear'                           => 'property-arrears_delete',
        'void_arrear'                             => 'property-arrears_edit',
        'mark_arrear_paid'                        => 'property-arrears_edit',
        'mark_arrear_unpaid'                      => 'property-arrears_edit',
        'generate_arrears_for_properties'         => 'property-arrears_edit',
        'apply_late_fees_for_properties'          => 'property-arrears_edit',
        'backfill_arrears_for_property'           => 'property-arrears_edit',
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
        // Integrations / API keys (handlers additionally enforce superadmin)
        'get_integrations'                        => 'settings',
        'save_integration'                        => 'settings_edit',
        'test_integration'                        => 'settings_edit',
        // Admin console — sessions & activity (handlers enforce superadmin)
        'get_active_sessions'                     => 'settings',
        'get_admin_activity'                      => 'audit_log',
        'force_logout_user'                       => 'users_edit',
        // SOA Templates
        'get_soa_templates'                       => 'settings',
        'save_soa_template'                       => 'settings_edit',
        'delete_soa_template'                     => 'settings_edit',
        'preview_soa_template'                    => 'settings',
        // Backup & Export
        'create_backup'                           => 'settings_edit',
        'list_backups'                            => 'settings_edit',
        'delete_backup'                           => 'settings_edit',
        'download_backup'                         => 'settings_edit',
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
        'get_gate_vehicle_logs'                   => 'guard_accounts',
        'get_gate_visitors'                       => 'guard_accounts',
        'get_gate_incidents'                      => 'guard_accounts',
        'get_gate_warnings'                       => 'guard_accounts',
        'get_gate_shift_notes'                    => 'guard_accounts',
        'get_gate_watchlist'                      => 'guard_accounts',
        'get_gate_messages'                       => 'guard_accounts',
        // Guard-account writes: gate the create/reset (edit) and delete paths so
        // low-privilege roles cannot mint or remove gate credentials (authz fix).
        'save_guard_account'                      => 'guard_accounts_edit',
        'delete_guard_account'                    => 'guard_accounts_delete',
        'get_guard_accounts'                      => 'guard_accounts',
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
        'get_product_usage'                       => ['settings', 'pos', 'payments_edit'],
        'get_discounts_for_product'               => ['settings', 'pos', 'payments_edit'],
        // Product Variants
        'get_product_variants'                    => ['settings', 'pos', 'payments_edit'],
        'save_product_variant'                    => 'settings_edit',
        'delete_product_variant'                  => 'settings_delete',
        'toggle_product_variant_status'           => 'settings_edit',
        // Discount Rules
        'get_discount_rules'                      => ['settings', 'pos', 'payments_edit'],
        'save_discount_rule'                      => 'settings_edit',
        'delete_discount_rule'                    => 'settings_delete',
        'toggle_discount_rule_status'             => 'settings_edit',
        'get_discount_applications'               => ['payments', 'reports'],
        'get_eligible_discounts_for_payment'      => ['payments_edit', 'pos'],
        'apply_discount_to_payment'               => ['payments_edit', 'pos'],
        'approve_discount_application'            => ['payments_edit'],
        'reject_discount_application'             => ['payments_edit'],
        'reverse_discount_application'            => ['payments_edit'],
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
        'backfill_invoices_for_open_arrears'      => 'invoices_edit',
        'get_invoice_history_preference'          => 'invoices',
        'save_invoice_history_preference'         => 'invoices_edit',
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
        'get_dashboard_data'                      => 'dashboard',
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
        'submit_permit'                           => 'construction_permits_edit',
        'verify_permit_docs'                      => 'construction_permits_edit',
        'confirm_permit_payment'                  => 'construction_approve',
        'complete_permit'                         => 'construction_permits_edit',
        'release_permit_bond'                     => 'construction_approve',
        'scan_worker_permit'                      => 'construction_permits_edit',
        'save_damage_ticket'                      => 'construction_permits_edit',
        'delete_damage_ticket'                    => 'construction_permits_delete',
        'get_document_requirements'               => 'construction_permits',
        'update_neighbor_consent'                 => 'construction_permits_edit',
        'generate_workers_permit_pdf'             => 'construction_permits',
        'get_permit_workflow'                     => 'construction_permits',
        'save_permit_workflow_step'               => 'settings_edit',
        'delete_permit_workflow_step'             => 'settings_delete',
        'reorder_permit_workflow'                 => 'settings_edit',
        'reset_permit_workflow'                   => 'settings_delete',
        'validate_permit_workflow'                => 'settings_edit',
        // HOA Officers / Board
        'get_hoa_officers'                        => 'settings',
        'save_hoa_officer'                        => 'settings_edit',
        'delete_hoa_officer'                      => 'settings_delete',
        'reorder_hoa_officers'                    => 'settings_edit',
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
        // Sample data (HOAPH-16): look around with fake records, remove them in one click
        'get_sample_data_status'                  => 'settings',
        'load_sample_data'                        => 'settings_edit',
        'remove_sample_data'                      => 'settings_edit',
        'get_dashboard_widgets'                   => 'dashboard',
        // Properties additions
        'get_property_history'                    => 'property',
        'get_payment_behavior'                    => 'properties',
        'get_payment_terms'                       => 'property',
        'save_payment_term'                       => 'properties_edit',
        'delete_payment_term'                     => 'properties_edit',
        'check_payment_term_reminders'            => 'properties_edit',
        'get_payment_term_reminders'              => 'property',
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
        'generate_bulk_letters'                   => 'letter_templates',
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
        // DHSUD Secretary Filing
        'dhsud_preview_packet'                    => 'dhsud_filing',
        'dhsud_save_settings'                     => 'dhsud_filing',
        'dhsud_list_filings'                      => 'dhsud_filing',
        'dhsud_download_file'                     => 'dhsud_filing',
        'dhsud_compliance'                        => 'dhsud_filing',
        'dhsud_sign_packet'                       => 'dhsud_filing',
        'dhsud_save_email_draft'                  => 'dhsud_filing',
        'dhsud_send_packet'                       => 'dhsud_filing',
        'dhsud_print_report'                      => 'dhsud_filing',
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
        } else {
            // SECURITY (C1): A NULL custom_permissions means "use role defaults",
            // NOT "allow everything". hasServerPermission() short-circuits to true
            // on a null array, so we pass [] to force the check to fall through to
            // the role template. This gate now runs for ALL non-superadmin users;
            // previously null-perm users (the default state) bypassed it entirely
            // and reached handlers with $granted=false, which several state-changing
            // handlers ignored — enabling privilege escalation and unauthorized writes.
            if (!hasPermissionWithRoleFallback($action_permission_map[$action], $custom_perms ?? [], $role)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'You do not have permission to perform this action.']);
                exit;
            }
            $custom_perm_grants_access = true;
        }
    } elseif (isset(get_module_routes()[$action])) {
        // Fail closed: every routed action must be in the permission map.
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'You do not have permission to perform this action.']);
        exit;
    }

    $request_method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($request_method === 'GET') {
        session_write_close();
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

    // ═══════════════════════════════════════════════════════════════════════
    // L7: MODULE-DISABLED MIDDLEWARE
    // Maps each action to a tenant module_*_enabled flag.
    // Returns 423 Locked if the setting exists and is explicitly '0'.
    // Core actions (auth, dashboard, properties, etc.) are NOT in the map
    // and are therefore never blocked.
    // ═══════════════════════════════════════════════════════════════════════

    $action_module_map = get_action_module_map();
    if (isset($action_module_map[$action])) {
        $mod_flag = $action_module_map[$action];
        // Only read settings if we haven't already (plan gate may have loaded them)
        if (!isset($all_settings)) {
            $all_settings = get_all_settings($pdo);
        }
        // Block only when the flag is explicitly set to '0'
        if (($all_settings[$mod_flag] ?? '1') === '0') {
            http_response_code(423);
            echo json_encode([
                'status'  => 'error',
                'message' => 'This module is currently disabled. Contact your HOA administrator.',
                'module'  => $mod_flag,
            ]);
            exit;
        }
    }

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

        // ── Global Search (G8) ───────────────────────────────────────
        'search_global'               => ['global_search.php', 'handle_global_search'],

        // ── Tenant Health (G9) ───────────────────────────────────────
        'get_tenant_health'           => ['tenant_health.php', 'handle_get_tenant_health'],

        // ── Approval Inbox (G7) ──────────────────────────────────────
        'get_approval_inbox'          => ['approval_inbox.php', 'handle_get_approval_inbox'],

        // ── Bulk Dues Console (G5) ───────────────────────────────────
        'get_bulk_dues_status'        => ['bulk_dues.php', 'handle_get_bulk_dues_status'],
        'bulk_generate_dues'          => ['bulk_dues.php', 'handle_bulk_generate_dues'],

        // ── Homeowner Impersonation (G4) ─────────────────────────────
        'start_homeowner_impersonation' => ['impersonation.php', 'handle_start_homeowner_impersonation'],
        'end_homeowner_impersonation'   => ['impersonation.php', 'handle_end_homeowner_impersonation'],
        'list_active_impersonations'    => ['impersonation.php', 'handle_list_active_impersonations'],
        'list_impersonation_targets'    => ['impersonation.php', 'handle_list_impersonation_targets'],

        // ── Bank Reconciliation ──────────────────────────────────────
        'upload_bank_csv'             => ['bank_imports.php', 'handle_upload_bank_csv'],
        'list_bank_imports'           => ['bank_imports.php', 'handle_list_bank_imports'],
        'get_bank_import'             => ['bank_imports.php', 'handle_get_bank_import'],
        'confirm_bank_match'          => ['bank_imports.php', 'handle_confirm_bank_match'],
        'ignore_bank_line'            => ['bank_imports.php', 'handle_ignore_bank_line'],
        'reverse_bank_match'          => ['bank_imports.php', 'handle_reverse_bank_match'],
        'delete_bank_import'          => ['bank_imports.php', 'handle_delete_bank_import'],

        // ── Dashboard Designer ────────────────────────────────────────
        'list_dashboard_widgets'      => ['dashboard_widgets.php', 'handle_list_dashboard_widgets'],
        'get_dashboard_layout'        => ['dashboard_widgets.php', 'handle_get_dashboard_layout'],
        'save_dashboard_layout'       => ['dashboard_widgets.php', 'handle_save_dashboard_layout'],
        'reset_dashboard_layout'      => ['dashboard_widgets.php', 'handle_reset_dashboard_layout'],

        // ── Workflow Engine ───────────────────────────────────────────
        'list_workflows'              => ['workflows.php', 'handle_list_workflows'],
        'get_workflow'                => ['workflows.php', 'handle_get_workflow'],
        'save_workflow'               => ['workflows.php', 'handle_save_workflow'],
        'delete_workflow'             => ['workflows.php', 'handle_delete_workflow'],
        'start_workflow'              => ['workflows.php', 'handle_start_workflow'],
        'advance_workflow'            => ['workflows.php', 'handle_advance_workflow'],
        'reject_workflow'             => ['workflows.php', 'handle_reject_workflow'],
        'list_workflow_instances'     => ['workflows.php', 'handle_list_workflow_instances'],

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
        'delete_property'             => ['properties.php', 'handle_delete_property'],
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
        'void_arrear'                 => ['arrears.php', 'handle_void_arrear'],
        'mark_arrear_paid'            => ['arrears.php', 'handle_mark_arrear_paid'],
        'mark_arrear_unpaid'          => ['arrears.php', 'handle_mark_arrear_unpaid'],
        'generate_arrears_for_properties' => ['arrears.php', 'handle_generate_arrears_for_properties'],
        'apply_late_fees_for_properties'  => ['arrears.php', 'handle_apply_late_fees_for_properties'],
        'backfill_arrears_for_property'   => ['arrears.php', 'handle_backfill_arrears_for_property'],
        'get_billing_period_default'  => ['arrears.php', 'handle_get_billing_period_default'],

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

        // ── Integrations / API keys ──────────────────────────────────
        'get_integrations'            => ['integrations.php', 'handle_get_integrations'],
        'save_integration'            => ['integrations.php', 'handle_save_integration'],
        'test_integration'            => ['integrations.php', 'handle_test_integration'],

        // ── Admin console (sessions & activity) ───────────────────────
        'get_active_sessions'         => ['admin_console.php', 'handle_get_active_sessions'],
        'get_admin_activity'          => ['admin_console.php', 'handle_get_admin_activity'],
        'force_logout_user'           => ['admin_console.php', 'handle_force_logout_user'],

        // ── SOA Templates ────────────────────────────────────────────
        'get_soa_templates'           => ['soa_templates.php', 'handle_get_soa_templates'],
        'save_soa_template'           => ['soa_templates.php', 'handle_save_soa_template'],
        'delete_soa_template'         => ['soa_templates.php', 'handle_delete_soa_template'],
        'preview_soa_template'        => ['soa_templates.php', 'handle_preview_soa_template'],

        // ── Backup & Export ──────────────────────────────────────────
        'create_backup'               => ['backup.php', 'handle_create_backup'],
        'list_backups'                => ['backup.php', 'handle_list_backups'],
        'delete_backup'               => ['backup.php', 'handle_delete_backup'],
        'download_backup'             => ['backup.php', 'handle_download_backup'],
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
        'get_product_usage'               => ['products_services.php', 'handle_get_product_usage'],
        'get_discounts_for_product'       => ['products_services.php', 'handle_get_discounts_for_product'],

        // ── Product Variants ─────────────────────────────────────────
        'get_product_variants'            => ['product_variants.php', 'handle_get_product_variants'],
        'save_product_variant'            => ['product_variants.php', 'handle_save_product_variant'],
        'delete_product_variant'          => ['product_variants.php', 'handle_delete_product_variant'],
        'toggle_product_variant_status'   => ['product_variants.php', 'handle_toggle_product_variant_status'],

        // ── Discount Rules ───────────────────────────────────────────
        'get_discount_rules'              => ['discount_rules.php', 'handle_get_discount_rules'],
        'save_discount_rule'              => ['discount_rules.php', 'handle_save_discount_rule'],
        'delete_discount_rule'            => ['discount_rules.php', 'handle_delete_discount_rule'],
        'toggle_discount_rule_status'     => ['discount_rules.php', 'handle_toggle_discount_rule_status'],
        'get_discount_applications'       => ['discount_rules.php', 'handle_get_discount_applications'],
        'get_eligible_discounts_for_payment' => ['discount_rules.php', 'handle_get_eligible_discounts_for_payment'],
        'apply_discount_to_payment'       => ['discount_rules.php', 'handle_apply_discount_to_payment'],
        'approve_discount_application'    => ['discount_rules.php', 'handle_approve_discount_application'],
        'reject_discount_application'     => ['discount_rules.php', 'handle_reject_discount_application'],
        'reverse_discount_application'    => ['discount_rules.php', 'handle_reverse_discount_application'],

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
        'backfill_invoices_for_open_arrears' => ['invoices.php', 'handle_backfill_invoices_for_open_arrears'],
        'get_invoice_history_preference'  => ['invoices.php', 'handle_get_invoice_history_preference'],
        'save_invoice_history_preference' => ['invoices.php', 'handle_save_invoice_history_preference'],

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
        'generate_report'             => ['reports.php', 'handle_get_reports'],
        'budget_vs_actual'            => ['reports.php', 'handle_budget_vs_actual'],
        'get_audit_log'               => ['reports.php', 'handle_get_audit_log'],

        // ── Event Log (H1) ───────────────────────────────────────────
        'get_event_log'               => ['event_log.php', 'handle_get_event_log'],
        'get_event_log_detail'        => ['event_log.php', 'handle_get_event_log_detail'],

        // ── Guard Accounts ───────────────────────────────────────────
        'get_guard_accounts'          => ['guard_accounts.php', 'handle_get_guard_accounts'],
        'save_guard_account'          => ['guard_accounts.php', 'handle_save_guard_account'],
        'delete_guard_account'        => ['guard_accounts.php', 'handle_delete_guard_account'],
        'get_gate_log'                => ['guard_accounts.php', 'handle_get_gate_log'],
        'get_gate_vehicle_logs'       => ['guard_accounts.php', 'handle_get_gate_vehicle_logs'],
        'get_gate_visitors'           => ['guard_accounts.php', 'handle_get_gate_visitors'],
        'get_gate_incidents'          => ['guard_accounts.php', 'handle_get_gate_incidents'],
        'get_gate_warnings'           => ['guard_accounts.php', 'handle_get_gate_warnings'],
        'get_gate_shift_notes'        => ['guard_accounts.php', 'handle_get_gate_shift_notes'],
        'get_gate_watchlist'          => ['guard_accounts.php', 'handle_get_gate_watchlist'],
        'get_gate_messages'           => ['guard_accounts.php', 'handle_get_gate_messages'],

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
        'submit_permit'               => ['construction_permits.php', 'handle_submit_permit'],
        'verify_permit_docs'          => ['construction_permits.php', 'handle_verify_permit_docs'],
        'confirm_permit_payment'      => ['construction_permits.php', 'handle_confirm_permit_payment'],
        'complete_permit'             => ['construction_permits.php', 'handle_complete_permit'],
        'release_permit_bond'         => ['construction_permits.php', 'handle_release_permit_bond'],
        'scan_worker_permit'          => ['construction_permits.php', 'handle_scan_worker_permit'],
        'save_damage_ticket'          => ['construction_permits.php', 'handle_save_damage_ticket'],
        'delete_damage_ticket'        => ['construction_permits.php', 'handle_delete_damage_ticket'],
        'get_document_requirements'   => ['construction_permits.php', 'handle_get_document_requirements'],
        'update_neighbor_consent'     => ['construction_permits.php', 'handle_update_neighbor_consent'],
        'generate_workers_permit_pdf' => ['construction_permits.php', 'handle_generate_workers_permit_pdf'],
        'get_permit_workflow'         => ['construction_permits.php', 'handle_get_permit_workflow'],
        'save_permit_workflow_step'   => ['construction_permits.php', 'handle_save_permit_workflow_step'],
        'delete_permit_workflow_step' => ['construction_permits.php', 'handle_delete_permit_workflow_step'],
        'reorder_permit_workflow'     => ['construction_permits.php', 'handle_reorder_permit_workflow'],
        'reset_permit_workflow'       => ['construction_permits.php', 'handle_reset_permit_workflow'],
        'validate_permit_workflow'    => ['construction_permits.php', 'handle_validate_permit_workflow'],

        // ── HOA Officers / Board ─────────────────────────────────────
        'get_hoa_officers'            => ['hoa_officers.php', 'handle_get_hoa_officers'],
        'save_hoa_officer'            => ['hoa_officers.php', 'handle_save_hoa_officer'],
        'delete_hoa_officer'          => ['hoa_officers.php', 'handle_delete_hoa_officer'],
        'reorder_hoa_officers'        => ['hoa_officers.php', 'handle_reorder_hoa_officers'],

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
        'get_sample_data_status'      => ['sample_data.php', 'handle_get_sample_data_status'],
        'load_sample_data'            => ['sample_data.php', 'handle_load_sample_data'],
        'remove_sample_data'          => ['sample_data.php', 'handle_remove_sample_data'],
        'get_dashboard_widgets'       => ['dashboard.php', 'handle_get_dashboard_widgets'],

        // ── Properties additions ──────────────────────────────────────
        'get_property_history'        => ['properties.php', 'handle_get_property_history'],
        'get_payment_behavior'        => ['properties.php', 'handle_get_payment_behavior'],
        'get_payment_terms'           => ['properties.php', 'handle_get_payment_terms'],
        'save_payment_term'           => ['properties.php', 'handle_save_payment_term'],
        'delete_payment_term'         => ['properties.php', 'handle_delete_payment_term'],
        'check_payment_term_reminders' => ['properties.php', 'handle_check_payment_term_reminders'],
        'get_payment_term_reminders'  => ['properties.php', 'handle_get_payment_term_reminders'],
        'get_property_tenant'         => ['properties.php', 'handle_get_property_tenant'],
        'import_properties_csv'      => ['properties.php', 'handle_import_properties_csv'],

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
        'generate_bulk_letters'             => ['letter_templates.php', 'handle_generate_bulk_letters'],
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
        // DHSUD Secretary Filing
        'dhsud_preview_packet'        => ['dhsud_filing.php', 'handle_dhsud_preview_packet'],
        'dhsud_save_settings'         => ['dhsud_filing.php', 'handle_dhsud_save_settings'],
        'dhsud_list_filings'          => ['dhsud_filing.php', 'handle_dhsud_list_filings'],
        'dhsud_download_file'         => ['dhsud_filing.php', 'handle_dhsud_download_file'],
        'dhsud_save_email_draft'      => ['dhsud_filing.php', 'handle_dhsud_save_email_draft'],
        'dhsud_compliance'            => ['dhsud_compliance.php', 'handle_dhsud_compliance'],
        'dhsud_sign_packet'           => ['dhsud_compliance.php', 'handle_dhsud_sign_packet'],
        'dhsud_send_packet'           => ['dhsud_compliance.php', 'handle_dhsud_send_packet'],
        'dhsud_print_report'          => ['dhsud_packet_docs.php', 'handle_dhsud_print_report'],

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

// ═══════════════════════════════════════════════════════════════════════════
// L7: ACTION → MODULE FLAG MAP
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Returns a map of API action → tenant module_*_enabled setting key.
 * Only non-core, disable-able modules are listed here.
 * Core modules (properties, payments, owners, settings, dashboard, auth)
 * are omitted — they must always remain callable.
 *
 * @return array<string, string>
 */
function get_action_module_map(): array {
    return [
        // Announcements
        'get_announcements'           => 'module_announcements_enabled',
        'save_announcement'           => 'module_announcements_enabled',
        'delete_announcement'         => 'module_announcements_enabled',
        'recall_announcement'         => 'module_announcements_enabled',
        'get_recipients_for_announcement'         => 'module_announcements_enabled',
        'send_single_announcement_email'          => 'module_announcements_enabled',
        // Events
        'get_events'                  => 'module_events_enabled',
        'save_event'                  => 'module_events_enabled',
        'delete_event'                => 'module_events_enabled',
        'get_event_rsvps'             => 'module_events_enabled',
        'print_attendance_sheet'      => 'module_events_enabled',
        // Bookings / Facilities
        'get_bookings'                => 'module_bookings_enabled',
        'save_booking'                => 'module_bookings_enabled',
        'delete_booking'              => 'module_bookings_enabled',
        'cancel_booking'              => 'module_bookings_enabled',
        'get_booking_statistics'      => 'module_bookings_enabled',
        'get_facilities'              => 'module_facilities_enabled',
        'manage_facility'             => 'module_facilities_enabled',
        'block_facility_dates'        => 'module_facilities_enabled',
        'check_booking_availability'  => 'module_bookings_enabled',
        'get_calendar_events'         => 'module_bookings_enabled',
        'get_all_bookings'            => 'module_bookings_enabled',
        // Maintenance
        'get_maintenance_list'        => 'module_maintenance_enabled',
        'create_maintenance_request'  => 'module_maintenance_enabled',
        'update_maintenance_request'  => 'module_maintenance_enabled',
        'get_maintenance_board'       => 'module_maintenance_enabled',
        'get_maintenance_stats'       => 'module_maintenance_enabled',
        'assign_maintenance'          => 'module_maintenance_enabled',
        'update_maintenance_status'   => 'module_maintenance_enabled',
        'add_maintenance_activity'    => 'module_maintenance_enabled',
        'rate_maintenance'            => 'module_maintenance_enabled',
        'get_maintenance_timeline'    => 'module_maintenance_enabled',
        'escalate_maintenance'        => 'module_maintenance_enabled',
        'get_maintenance_sla_report'  => 'module_maintenance_enabled',
        // Violations
        'get_violations'              => 'module_violations_enabled',
        'save_violation'              => 'module_violations_enabled',
        'delete_violation'            => 'module_violations_enabled',
        'bulk_update_violations'      => 'module_violations_enabled',
        // Concerns
        'get_concerns'                => 'module_concerns_enabled',
        'get_concern_detail'          => 'module_concerns_enabled',
        'get_concern_summary'         => 'module_concerns_enabled',
        'save_concern'                => 'module_concerns_enabled',
        'update_concern_status'       => 'module_concerns_enabled',
        'assign_concern'              => 'module_concerns_enabled',
        'add_concern_comment'         => 'module_concerns_enabled',
        'delete_concern'              => 'module_concerns_enabled',
        // Expenses
        'get_expenses'                => 'module_expenses_enabled',
        'save_expense'                => 'module_expenses_enabled',
        'void_expense'                => 'module_expenses_enabled',
        // Budget
        'get_budgets'                 => 'module_budget_enabled',
        'save_budget'                 => 'module_budget_enabled',
        'delete_budget'               => 'module_budget_enabled',
        // Refunds
        'get_all_refunds'             => 'module_refunds_enabled',
        'get_refund_data'             => 'module_refunds_enabled',
        'process_refund'              => 'module_refunds_enabled',
        'update_refund'               => 'module_refunds_enabled',
        // Inventory
        'get_inventory'               => 'module_inventory_enabled',
        'save_inventory'              => 'module_inventory_enabled',
        'delete_inventory'            => 'module_inventory_enabled',
        'bulk_update_inventory'       => 'module_inventory_enabled',
        'rent_equipment'              => 'module_inventory_enabled',
        'return_equipment'            => 'module_inventory_enabled',
        'get_rental_data'             => 'module_rentals_enabled',
        // Stickers
        'get_stickers'                => 'module_stickers_enabled',
        'save_sticker'                => 'module_stickers_enabled',
        'delete_sticker'              => 'module_stickers_enabled',
        // Fines
        'get_fines_data'              => 'module_fines_enabled',
        'create_fine'                 => 'module_fines_enabled',
        'update_fine_status'          => 'module_fines_enabled',
        'delete_fine'                 => 'module_fines_enabled',
        // Collection Tracking
        'get_collection_logs'         => 'module_payments_enabled',
        'log_collection_attempt'      => 'module_payments_enabled',
        'delete_collection_log'       => 'module_payments_enabled',
        // Tenants
        'get_tenant_records'          => 'module_tenants_enabled',
        'add_tenant_record'           => 'module_tenants_enabled',
        'delete_tenant_record'        => 'module_tenants_enabled',
        'get_tenants'                 => 'module_tenants_enabled',
        'save_tenant'                 => 'module_tenants_enabled',
        'delete_tenant'               => 'module_tenants_enabled',
        // Invoices
        'get_invoices'                => 'module_invoices_enabled',
        'get_invoice_detail'          => 'module_invoices_enabled',
        'get_invoice_summary'         => 'module_invoices_enabled',
        'save_invoice'                => 'module_invoices_enabled',
        'delete_invoice'              => 'module_invoices_enabled',
        'update_invoice_status'       => 'module_invoices_enabled',
        'apply_payment_to_invoice'    => 'module_invoices_enabled',
        'remove_payment_from_invoice' => 'module_invoices_enabled',
        'backfill_invoices_for_open_arrears' => 'module_invoices_enabled',
        'get_invoice_history_preference'  => 'module_invoices_enabled',
        'save_invoice_history_preference' => 'module_invoices_enabled',
        // Chart of Accounts
        'get_chart_of_accounts'       => 'module_chart_of_accounts_enabled',
        'save_account'                => 'module_chart_of_accounts_enabled',
        'delete_account'              => 'module_chart_of_accounts_enabled',
        // Journal Entries
        'get_journal_entries'         => 'module_journal_entries_enabled',
        'get_journal_entry_detail'    => 'module_journal_entries_enabled',
        'save_journal_entry'          => 'module_journal_entries_enabled',
        'post_journal_entry'          => 'module_journal_entries_enabled',
        'reverse_journal_entry'       => 'module_journal_entries_enabled',
        'delete_journal_entry'        => 'module_journal_entries_enabled',
        // Fund Transfers
        'get_fund_transfers'          => 'module_fund_transfers_enabled',
        'save_fund_transfer'          => 'module_fund_transfers_enabled',
        // Transaction History
        'get_transaction_history'     => 'module_transaction_history_enabled',
        'get_account_ledger'          => 'module_transaction_history_enabled',
        'get_trial_balance'           => 'module_transaction_history_enabled',
        // Financial Reports
        'get_profit_loss'             => 'module_financial_reports_enabled',
        'get_balance_sheet'           => 'module_financial_reports_enabled',
        'get_cash_flow'               => 'module_financial_reports_enabled',
        'get_aging_report'            => 'module_financial_reports_enabled',
        'get_daily_expenses'          => 'module_financial_reports_enabled',
        'budget_vs_actual'            => 'module_financial_reports_enabled',
        'generate_dhsud_report'       => 'module_dhsud_reports_enabled',
        'get_dhsud_reports'           => 'module_dhsud_reports_enabled',
        'get_dhsud_report_detail'     => 'module_dhsud_reports_enabled',
        'review_dhsud_report'         => 'module_dhsud_reports_enabled',
        'submit_dhsud_report'         => 'module_dhsud_reports_enabled',
        'download_dhsud_report'       => 'module_dhsud_reports_enabled',
        'get_dhsud_coa_mapping'       => 'module_dhsud_reports_enabled',
        'update_dhsud_coa_mapping'    => 'module_dhsud_reports_enabled',
        'dhsud_preview_packet'        => 'module_dhsud_filing_enabled',
        'dhsud_save_settings'         => 'module_dhsud_filing_enabled',
        'dhsud_list_filings'          => 'module_dhsud_filing_enabled',
        'dhsud_download_file'         => 'module_dhsud_filing_enabled',
        'dhsud_save_email_draft'      => 'module_dhsud_filing_enabled',
        'dhsud_compliance'            => 'module_dhsud_filing_enabled',
        'dhsud_sign_packet'           => 'module_dhsud_filing_enabled',
        'dhsud_send_packet'           => 'module_dhsud_filing_enabled',
        'dhsud_print_report'          => 'module_dhsud_filing_enabled',
        // Construction Permits
        'get_construction_permits'    => 'module_construction_permits_enabled',
        'get_construction_permit'     => 'module_construction_permits_enabled',
        'save_construction_permit'    => 'module_construction_permits_enabled',
        'delete_construction_permit'  => 'module_construction_permits_enabled',
        'update_permit_status'        => 'module_construction_permits_enabled',
        'approve_permit'              => 'module_construction_permits_enabled',
        'reject_permit'               => 'module_construction_permits_enabled',
        'request_permit_revision'     => 'module_construction_permits_enabled',
        'upload_construction_doc'     => 'module_construction_permits_enabled',
        'delete_construction_doc'     => 'module_construction_permits_enabled',
        'add_permit_comment'          => 'module_construction_permits_enabled',
        'save_construction_worker'    => 'module_construction_permits_enabled',
        'delete_construction_worker'  => 'module_construction_permits_enabled',
        'assign_permit'               => 'module_construction_permits_enabled',
        'submit_permit'               => 'module_construction_permits_enabled',
        'verify_permit_docs'          => 'module_construction_permits_enabled',
        'confirm_permit_payment'      => 'module_construction_permits_enabled',
        'complete_permit'             => 'module_construction_permits_enabled',
        'release_permit_bond'         => 'module_construction_permits_enabled',
        'scan_worker_permit'          => 'module_construction_permits_enabled',
        'save_damage_ticket'          => 'module_construction_permits_enabled',
        'delete_damage_ticket'        => 'module_construction_permits_enabled',
        'get_document_requirements'   => 'module_construction_permits_enabled',
        'update_neighbor_consent'     => 'module_construction_permits_enabled',
        'generate_workers_permit_pdf' => 'module_construction_permits_enabled',
        // Bonds
        'list_bond_types'             => 'module_bonds_enabled',
        'get_bond_receipt'            => 'module_bonds_enabled',
        'save_bond_type'              => 'module_bonds_enabled',
        'delete_bond_type'            => 'module_bonds_enabled',
        'toggle_bond_type_status'     => 'module_bonds_enabled',
        'forfeit_bond'                => 'module_bonds_enabled',
        // Gate Passes
        'create_gate_pass'            => 'module_gate_passes_enabled',
        'get_gate_passes'             => 'module_gate_passes_enabled',
        'get_gate_pass_detail'        => 'module_gate_passes_enabled',
        'approve_gate_pass'           => 'module_gate_passes_enabled',
        'revoke_gate_pass'            => 'module_gate_passes_enabled',
        'scan_gate_pass'              => 'module_gate_passes_enabled',
        'get_gate_pass_log'           => 'module_gate_passes_enabled',
        'get_gate_pass_qr'            => 'module_gate_passes_enabled',
        // Guard Accounts
        'get_guard_accounts'          => 'module_guard_accounts_enabled',
        'save_guard_account'          => 'module_guard_accounts_enabled',
        'delete_guard_account'        => 'module_guard_accounts_enabled',
        'get_gate_log'                => 'module_guard_accounts_enabled',
        'get_gate_vehicle_logs'       => 'module_guard_accounts_enabled',
        'get_gate_visitors'           => 'module_guard_accounts_enabled',
        'get_gate_incidents'          => 'module_guard_accounts_enabled',
        'get_gate_warnings'           => 'module_guard_accounts_enabled',
        'get_gate_shift_notes'        => 'module_guard_accounts_enabled',
        'get_gate_watchlist'          => 'module_guard_accounts_enabled',
        'get_gate_messages'           => 'module_guard_accounts_enabled',
        // Communications
        'get_communications'          => 'module_communications_enabled',
        'sync_communications'         => 'module_communications_enabled',
        'reply_communication'         => 'module_communications_enabled',
        'delete_communication_thread' => 'module_communications_enabled',
        'mark_communication_read'     => 'module_communications_enabled',
        'mark_all_communications_read'=> 'module_communications_enabled',
        // Products & Services / Discount Rules
        'get_products_services'       => 'module_products_services_enabled',
        'save_product_service'        => 'module_products_services_enabled',
        'delete_product_service'      => 'module_products_services_enabled',
        'toggle_product_service_status' => 'module_products_services_enabled',
        'get_product_usage'           => 'module_products_services_enabled',
        'get_discount_rules'          => 'module_discount_rules_enabled',
        'save_discount_rule'          => 'module_discount_rules_enabled',
        'delete_discount_rule'        => 'module_discount_rules_enabled',
        'toggle_discount_rule_status' => 'module_discount_rules_enabled',
        'get_discount_applications'   => 'module_discount_rules_enabled',
        'apply_discount_to_payment'   => 'module_discount_rules_enabled',
        'approve_discount_application'=> 'module_discount_rules_enabled',
        'reject_discount_application' => 'module_discount_rules_enabled',
        'reverse_discount_application'=> 'module_discount_rules_enabled',
        'get_eligible_discounts_for_payment' => 'module_discount_rules_enabled',
        // Dues Matrix
        'get_dues_matrix'             => 'module_dues_matrix_enabled',
        // Letter Templates
        'get_letter_templates'        => 'module_letter_templates_enabled',
        'save_letter_template'        => 'module_letter_templates_enabled',
        'delete_letter_template'      => 'module_letter_templates_enabled',
        'get_letter_homeowners'       => 'module_letter_templates_enabled',
        'send_single_letter_email'    => 'module_letter_templates_enabled',
        'generate_bulk_letters'       => 'module_letter_templates_enabled',
        // Neighborhood Map
        'get_neighborhood_map'        => 'module_neighborhood_map_enabled',
        // Payment Proofs
        'get_payment_proofs'          => 'module_payment_proofs_enabled',
        'update_payment_proof'        => 'module_payment_proofs_enabled',
        'delete_payment_proof'        => 'module_payment_proofs_enabled',
        // Property Transfers
        'transfer_property'           => 'module_property_transfer_enabled',
        'get_transfers'               => 'module_property_transfer_enabled',
        'delete_transfer'             => 'module_property_transfer_enabled',
        // Property Services
        'get_property_services'       => 'module_products_services_enabled',
        'assign_property_service'     => 'module_products_services_enabled',
        'update_property_service'     => 'module_products_services_enabled',
        'remove_property_service'     => 'module_products_services_enabled',
    ];
}
