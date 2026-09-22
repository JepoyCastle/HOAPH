// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Module Management toggles.
 */
App.renderModuleManagementPage = async function (container) {
                if (!this.hasAccess('module_management')) return this.renderAccessDenied(container);
                const moduleList = [
                    { key: 'module_violations_enabled', label: 'Violations', icon: 'exclamation-triangle', group: 'Operations' },
                    { key: 'module_concerns_enabled', label: 'Concerns & Tickets', icon: 'chat-dots', group: 'Operations' },
                    { key: 'module_construction_permits_enabled', label: 'Construction Permits', icon: 'building-gear', group: 'Operations' },
                    { key: 'module_maintenance_enabled', label: 'Maintenance', icon: 'tools', group: 'Operations' },
                    { key: 'module_bookings_enabled', label: 'Facility Bookings', icon: 'calendar-check', group: 'Operations' },
                    { key: 'module_gate_passes_enabled', label: 'Gate Passes', icon: 'door-open', group: 'Operations' },
                    { key: 'module_guard_accounts_enabled', label: 'Guard Accounts', icon: 'shield-lock', group: 'Operations' },
                    { key: 'module_stickers_enabled', label: 'Car Stickers', icon: 'car-front', group: 'Operations' },
                    { key: 'module_announcements_enabled', label: 'Announcements', icon: 'megaphone', group: 'Communication' },
                    { key: 'module_communications_enabled', label: 'Communications', icon: 'chat-square-text', group: 'Communication' },
                    { key: 'module_events_enabled', label: 'Events', icon: 'calendar-event', group: 'Communication' },
                    { key: 'module_portal_users_enabled', label: 'Portal Users', icon: 'person-badge', group: 'Communication' },
                    { key: 'module_expenses_enabled', label: 'Expenses', icon: 'cash-stack', group: 'Finance' },
                    { key: 'module_budget_enabled', label: 'Budget', icon: 'bar-chart', group: 'Finance' },
                    { key: 'module_bonds_enabled', label: 'Bonds', icon: 'currency-dollar', group: 'Finance' },
                    { key: 'module_refunds_enabled', label: 'Refunds', icon: 'arrow-counterclockwise', group: 'Finance' },
                    { key: 'module_financial_reports_enabled', label: 'Financial Reports', icon: 'file-earmark-bar-graph', group: 'Finance' },
                    { key: 'module_invoices_enabled', label: 'Invoices', icon: 'receipt', group: 'Finance' },
                    { key: 'module_chart_of_accounts_enabled', label: 'Chart of Accounts', icon: 'journals', group: 'Finance' },
                    { key: 'module_journal_entries_enabled', label: 'Journal Entries', icon: 'journal-text', group: 'Finance' },
                    { key: 'module_inventory_enabled', label: 'Inventory', icon: 'boxes', group: 'Assets' },
                    { key: 'module_rentals_enabled', label: 'Rentals', icon: 'house-door', group: 'Assets' },
                    { key: 'module_dhsud_reports_enabled', label: 'DHSUD Reports', icon: 'file-earmark-text', group: 'Reports' },
                    { key: 'module_dhsud_filing_enabled', label: 'DHSUD Filing', icon: 'building-check', group: 'Reports' },
                    { key: 'module_letter_templates_enabled', label: 'Letter Templates', icon: 'envelope-paper', group: 'Reports' },
                ];
                const groups = [...new Set(moduleList.map(m => m.group))];
                const settings = this.settings || {};
                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0"><i class="bi bi-grid-3x3-gap me-2"></i>Module Management</h1>
                        <button class="btn btn-primary" id="save-modules-btn"><i class="bi bi-check-lg me-1"></i>Save Changes</button>
                    </div>
                    <p class="text-muted mb-3">Enable or disable optional modules. Core modules (Dashboard, Properties, Payments) cannot be disabled.</p>
                    ${groups.map(group => `
                    <div class="card mb-3">
                        <div class="card-header fw-semibold">${group}</div>
                        <div class="card-body">
                            <div class="row g-3">
                                ${moduleList.filter(m => m.group === group).map(m => `
                                <div class="col-md-4 col-sm-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input module-toggle" type="checkbox" id="mod-${m.key}" name="${m.key}" ${settings[m.key] !== '0' ? 'checked' : ''}>
                                        <label class="form-check-label" for="mod-${m.key}"><i class="bi bi-${m.icon} me-1"></i>${m.label}</label>
                                    </div>
                                </div>`).join('')}
                            </div>
                        </div>
                    </div>`).join('')}`;

                document.getElementById('save-modules-btn').addEventListener('click', async () => {
                    const payload = {};
                    container.querySelectorAll('.module-toggle').forEach(cb => { payload[cb.name] = cb.checked ? '1' : '0'; });
                    const result = await this.api('save_module_config', payload, 'POST');
                    if (result) this.showAlert(result.message || 'Module settings saved.', 'success');
                });
};
