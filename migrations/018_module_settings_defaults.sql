-- Migration 018: Module enable flags + behavior settings + PH-specific HOA settings
-- Seeds sane defaults for module on/off toggles and per-module behavior keys
-- so the new Module Management page has values to display on first render.
--
-- All keys are idempotent (INSERT IGNORE) so reapplying does not overwrite admin choices.

-- ─── Module enable flags (default ON for everything already in setup wizard) ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('module_invoices_enabled',                '1'),
    ('module_payment_proofs_enabled',          '1'),
    ('module_expenses_enabled',                '1'),
    ('module_budget_enabled',                  '1'),
    ('module_refunds_enabled',                 '0'),
    ('module_bookings_enabled',                '1'),
    ('module_violations_enabled',              '1'),
    ('module_concerns_enabled',                '1'),
    ('module_construction_permits_enabled',    '1'),
    ('module_chart_of_accounts_enabled',       '0'),
    ('module_journal_entries_enabled',         '0'),
    ('module_fund_transfers_enabled',          '0'),
    ('module_transaction_history_enabled',     '0'),
    ('module_financial_reports_enabled',       '1'),
    ('module_announcements_enabled',           '1'),
    ('module_communications_enabled',          '1'),
    ('module_events_enabled',                  '1'),
    ('module_stickers_enabled',                '1'),
    ('module_maintenance_enabled',             '1'),
    ('module_rentals_enabled',                 '0'),
    ('module_inventory_enabled',               '1'),
    ('module_property_transfer_enabled',       '0'),
    ('module_neighborhood_map_enabled',        '1'),
    ('module_facilities_enabled',              '1'),
    ('module_gate_passes_enabled',             '1'),
    ('module_dhsud_reports_enabled',           '1'),
    ('module_discount_rules_enabled',          '1'),
    ('module_tenants_enabled',                 '1'),
    ('module_bonds_enabled',                   '1'),
    ('module_fines_enabled',                   '1'),
    ('module_letter_templates_enabled',        '1'),
    ('module_portal_users_enabled',            '1'),
    ('module_guard_accounts_enabled',          '1');

-- ─── Behavior defaults: payments ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_payments_default_method',     'Cash'),
    ('mod_payments_require_reference',  '1'),
    ('mod_payments_allow_backdate',     '1'),
    ('mod_payments_max_backdate_days',  '90'),
    ('mod_payments_or_prefix',          'OR-'),
    ('mod_payments_or_pad_width',       '6');

-- ─── Behavior defaults: bookings ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_bookings_advance_days',          '60'),
    ('mod_bookings_allow_same_day',        '1'),
    ('mod_bookings_auto_approve',          '1'),
    ('mod_bookings_max_duration_hours',    '8'),
    ('mod_bookings_min_advance_hours',     '24'),
    ('mod_bookings_cancellation_hours',    '48'),
    ('mod_bookings_quiet_hours_start',     '22:00'),
    ('mod_bookings_quiet_hours_end',       '07:00');

-- ─── Behavior defaults: violations ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_violations_require_photo',         '0'),
    ('mod_violations_default_fine',          '500'),
    ('mod_violations_auto_escalate_days',    '0'),
    ('mod_violations_grace_period_days',     '7');

-- ─── Behavior defaults: maintenance / SLA (hours) ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_maintenance_sla_urgent', '4'),
    ('mod_maintenance_sla_high',   '24'),
    ('mod_maintenance_sla_medium', '72'),
    ('mod_maintenance_sla_low',    '168');

-- ─── Behavior defaults: gate passes ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_gatepass_validity_hours',           '24'),
    ('mod_gatepass_require_homeowner_approval','0'),
    ('mod_gatepass_max_per_day',              '0');

-- ─── Behavior defaults: stickers ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_stickers_validity_months',     '12'),
    ('mod_stickers_max_per_property',    '3');

-- ─── Behavior defaults: announcements / events / inventory / expenses / comms / reports ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_announcements_default_priority',   'normal'),
    ('mod_announcements_auto_expire_days',   '0'),
    ('mod_announcements_require_category',   '0'),
    ('mod_events_allow_recurring',           '1'),
    ('mod_events_default_category',          'general'),
    ('mod_events_require_end_date',          '0'),
    ('mod_events_max_rsvp_default',          '0'),
    ('mod_inventory_low_stock_threshold',    '5'),
    ('mod_inventory_track_depreciation',     '0'),
    ('mod_expenses_require_receipt',         '0'),
    ('mod_expenses_budget_warning_pct',      '80'),
    ('mod_comms_auto_archive_days',          '0'),
    ('mod_reports_auto_generate',            '0'),
    ('mod_reports_generate_day',             '1');

-- ─── PH-specific arrears, late-fee, invoice schedule ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_arrears_grace_period_days',  '5'),
    ('mod_arrears_late_fee_mode',      'percentage'),
    ('mod_arrears_late_fee_pct',       '2.00'),
    ('mod_arrears_late_fee_flat',      '0.00'),
    ('mod_arrears_compounding',        '0'),
    ('mod_invoices_due_day',           '15'),
    ('mod_invoices_auto_generate_day', '1');

-- ─── PH-specific construction permits / bonds ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_permits_max_duration_days',          '180'),
    ('mod_permits_require_neighbor_consent',   '0'),
    ('mod_permits_working_hours_start',        '07:00'),
    ('mod_permits_working_hours_end',          '17:00'),
    ('mod_bonds_refund_after_days',            '30'),
    ('mod_bonds_inspection_required',          '1');

-- ─── PH-specific portal & good-standing ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_portal_show_balance',          '1'),
    ('mod_portal_allow_online_payment',  '0'),
    ('mod_good_standing_max_arrears_months', '3');
