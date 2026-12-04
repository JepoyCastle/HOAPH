/**
 * Admin Tools Module â€” Module Management, Backup & Export, Portal Editor
 */
(function() {

// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// #53  MODULE MANAGEMENT
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•

const MODULES = [
    // Core modules â€” always visible, toggle disabled
    { key: 'dashboard', label: 'Dashboard', group: 'Core', core: true },
    { key: 'properties', label: 'Properties', group: 'Core', core: true },
    { key: 'owners', label: 'Homeowners', group: 'Core', core: true },
    { key: 'payments', label: 'Payments', group: 'Core', core: true },
    { key: 'products_services', label: 'Products & Services', group: 'Core', core: true },
    { key: 'dues_matrix', label: 'Dues Matrix', group: 'Core', core: true },
    { key: 'module_management', label: 'Module Management', group: 'Core', core: true },
    // Toggleable modules
    { key: 'payment_proofs', label: 'Payment Proofs', group: 'Financials' },
    { key: 'expenses', label: 'Expenses', group: 'Financials' },
    { key: 'budget', label: 'Budget', group: 'Financials' },
    { key: 'refunds', label: 'Bond Refunds', group: 'Financials' },
    { key: 'invoices', label: 'Invoices', group: 'Financials' },
    { key: 'discount_rules', label: 'Discounts', group: 'Financials' },
    { key: 'chart_of_accounts', label: 'Chart of Accounts', group: 'Accounting' },
    { key: 'journal_entries', label: 'Journal Entries', group: 'Accounting', requires: 'chart_of_accounts' },
    { key: 'fund_transfers', label: 'Fund Transfers', group: 'Accounting', requires: 'chart_of_accounts' },
    { key: 'transaction_history', label: 'General Ledger', group: 'Accounting', requires: 'chart_of_accounts' },
    { key: 'financial_reports', label: 'Financial Reports', group: 'Accounting', requires: 'chart_of_accounts' },
    { key: 'tenants', label: 'Tenants', group: 'Community' },
    { key: 'communications', label: 'Messages', group: 'Community' },
    { key: 'announcements', label: 'Announcements', group: 'Community' },
    { key: 'events', label: 'Events', group: 'Community' },
    { key: 'violations', label: 'Violations', group: 'Community' },
    { key: 'stickers', label: 'Car Stickers', group: 'Community' },
    { key: 'concerns', label: 'Concerns', group: 'Community' },
    { key: 'neighborhood_map', label: 'Neighborhood Map', group: 'Community' },
    { key: 'construction_permits', label: 'Construction Permits', group: 'Community' },
    { key: 'weekly_reports', label: 'Weekly Reports', group: 'Communications' },
    { key: 'inventory', label: 'Inventory', group: 'Assets' },
    { key: 'rentals', label: 'Rentals', group: 'Assets' },
    { key: 'bookings', label: 'Facility Booking', group: 'Assets' },
    { key: 'facilities', label: 'Facility Management', group: 'Assets' },
    { key: 'maintenance', label: 'Maintenance Requests', group: 'Assets' },
    { key: 'gate_passes', label: 'Gate Passes', group: 'Assets' },
    { key: 'delinquency_history', label: 'Delinquency History', group: 'Compliance' },
    { key: 'dhsud_reports', label: 'DHSUD Reports', group: 'Compliance' },
    { key: 'guard_accounts', label: 'Guard Portal', group: 'Administration' },
    { key: 'portal_users', label: 'Portal Users', group: 'Administration' },
    { key: 'letter_templates', label: 'Letter Templates', group: 'Administration' },
    { key: 'backup_export', label: 'Backup & Export', group: 'Administration' },
    { key: 'portal_editor', label: 'Portal Editor', group: 'Administration' },
    { key: 'feature_roadmap', label: 'Feature Roadmap', group: 'Administration' },
];

App.renderModuleManagementPage = async function(container) {
    if (!this.hasAccess('module_management')) return this.renderAccessDenied(container);

    container.innerHTML = `
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
        <h1 class="h3 mb-0"><i class="bi bi-toggles me-2"></i>Module Management</h1>
    </div>
    <div class="alert alert-info mb-3">
        <i class="bi bi-info-circle me-1"></i>
        Enable or disable sidebar modules. Disabled modules are hidden from all users but no data is deleted.
        Core pages (Dashboard, Properties, Payments, Dues Matrix) cannot be disabled.
    </div>
    <div id="module-list" class="row g-3"></div>`;

    // Group modules
    const groups = {};
    MODULES.forEach(m => { (groups[m.group] = groups[m.group] || []).push(m); });

    const listEl = document.getElementById('module-list');
    for (const [group, mods] of Object.entries(groups)) {
        const col = document.createElement('div');
        col.className = 'col-md-6 col-lg-4';
        const items = mods.map(m => {
            const settingKey = 'module_' + m.key + '_enabled';
            const isCore = !!m.core;
            const parentKey = m.requires ? 'module_' + m.requires + '_enabled' : null;
            const parentDisabled = parentKey && this.settings?.[parentKey] !== '1';
            const isOn = isCore || (!parentDisabled && this.settings?.[settingKey] === '1');
            const isDisabled = isCore || parentDisabled;
            const depNote = parentDisabled ? `<div class="text-warning small" style="font-size:0.7rem"><i class="bi bi-lock me-1"></i>Requires ${MODULES.find(x => x.key === m.requires)?.label || m.requires}</div>` : '';
            return `
            <div class="d-flex justify-content-between align-items-center py-2 border-bottom" data-module-key="${m.key}">
                <div>
                    <strong>${m.label}</strong>
                    <div class="text-muted small">${m.key}</div>
                    ${depNote}
                </div>
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input ${isCore ? '' : 'module-toggle'}" type="checkbox" data-key="${settingKey}" ${m.requires ? `data-requires="${m.requires}"` : ''} ${isOn ? 'checked' : ''} ${isDisabled ? 'disabled' : ''} style="width:3em;height:1.5em;cursor:${isDisabled ? 'not-allowed' : 'pointer'}" ${isCore ? 'title="Core module â€” cannot be disabled"' : ''}>
                </div>
            </div>`;
        }).join('');

        col.innerHTML = `
        <div class="card h-100">
            <div class="card-header fw-bold"><i class="bi bi-folder me-1"></i>${group}</div>
            <div class="card-body p-3">${items}</div>
        </div>`;
        listEl.appendChild(col);
    }

    // Attach toggle handlers
    listEl.querySelectorAll('.module-toggle').forEach(sw => {
        sw.addEventListener('change', async () => {
            const key = sw.dataset.key;
            const val = sw.checked ? '1' : '0';
            sw.disabled = true;

            // Build payload â€” cascade dependents: disable all when parent off,
            // reset to off when parent is first enabled (prevent auto-show)
            const payload = { [key]: val };
            const moduleKey = key.replace('module_', '').replace('_enabled', '');
            const dependents = MODULES.filter(m => m.requires === moduleKey);
            if (dependents.length > 0) {
                dependents.forEach(d => { payload['module_' + d.key + '_enabled'] = '0'; });
            }

            try {
                const res = await this.api('save_module_config', payload, 'POST');
                if (res?.status === 'success') {
                    // Update local settings for all changed keys
                    for (const [k, v] of Object.entries(payload)) {
                        this.settings[k] = v;
                    }
                    // Update dependent toggles in the UI
                    dependents.forEach(d => {
                        const depSwitch = listEl.querySelector(`input[data-key="module_${d.key}_enabled"]`);
                        if (depSwitch) {
                            const depRow = depSwitch.closest('[data-module-key]');
                            const depNoteEl = depRow?.querySelector('.text-warning');
                            // Always uncheck dependents (they were set to '0')
                            depSwitch.checked = false;
                            if (val === '0') {
                                depSwitch.disabled = true;
                                if (!depNoteEl) {
                                    const labelDiv = depRow?.querySelector('div > div');
                                    if (labelDiv) {
                                        const note = document.createElement('div');
                                        note.className = 'text-warning small';
                                        note.style.fontSize = '0.7rem';
                                        note.innerHTML = `<i class="bi bi-lock me-1"></i>Requires ${MODULES.find(x => x.key === moduleKey)?.label || moduleKey}`;
                                        labelDiv.appendChild(note);
                                    }
                                }
                            } else {
                                depSwitch.disabled = false;
                                if (depNoteEl) depNoteEl.remove();
                            }
                        }
                    });
                    this.showToast(sw.checked ? 'Module enabled' : 'Module disabled', 'success');
                    // Refresh sidebar
                    const sidebar = document.getElementById('app-sidebar');
                    if (sidebar) {
                        const freshHtml = await this.buildSidebarLinks();
                        if (freshHtml) sidebar.innerHTML = freshHtml;
                        this.updateActiveNav();
                    }
                } else {
                    sw.checked = !sw.checked;
                    this.showToast(res?.message || 'Failed to save', 'danger');
                }
            } catch(e) {
                sw.checked = !sw.checked;
                this.showToast('Error saving module config', 'danger');
            }
            sw.disabled = false;
        });
    });
};


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// #52  BACKUP & EXPORT
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•

const EXPORTABLE_TABLES = [
    'properties', 'owners', 'payments', 'expenses', 'budget_items',
    'arrears', 'violations', 'announcements', 'events', 'inventory',
    'bookings', 'maintenance_requests', 'bond_payments',
    'car_stickers', 'homeowner_accounts'
];

App.renderBackupExportPage = async function(container) {
    if (!this.hasAccess('backup_export')) return this.renderAccessDenied(container);

    container.innerHTML = `
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
        <h1 class="h3 mb-0"><i class="bi bi-cloud-download me-2"></i>Backup & Export</h1>
    </div>

    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-backup">
            <i class="bi bi-database me-1"></i>Database Backups</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-csv">
            <i class="bi bi-filetype-csv me-1"></i>CSV Export</button></li>
    </ul>

    <div class="tab-content">
        <!-- Backup Tab -->
        <div class="tab-pane fade show active" id="tab-backup" role="tabpanel">
            <div class="card mb-3">
                <div class="card-body">
                    <p class="mb-2">Create a full MySQL database backup. Backups are stored securely on the server.</p>
                    <button class="btn btn-primary" id="btn-create-backup">
                        <i class="bi bi-download me-1"></i>Create Backup Now
                    </button>
                    <span id="backup-spinner" class="d-none ms-2"><span class="spinner-border spinner-border-sm"></span> Creating...</span>
                </div>
            </div>
            <div class="card">
                <div class="card-header fw-bold"><i class="bi bi-clock-history me-1"></i>Backup History</div>
                <div class="card-body p-0">
                    <div id="backup-list" class="text-center py-4"><span class="spinner-border spinner-border-sm"></span> Loading...</div>
                </div>
            </div>
        </div>

        <!-- CSV Tab -->
        <div class="tab-pane fade" id="tab-csv" role="tabpanel">
            <div class="card">
                <div class="card-body">
                    <p class="mb-3">Export any table as a CSV file for use in spreadsheets.</p>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-5">
                            <label class="form-label fw-bold">Select Table</label>
                            <select id="csv-table-select" class="form-select">
                                ${EXPORTABLE_TABLES.map(t => `<option value="${t}">${t.replace(/_/g,' ').replace(/\b\w/g,c=>c.toUpperCase())}</option>`).join('')}
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-success" id="btn-export-csv">
                                <i class="bi bi-filetype-csv me-1"></i>Export CSV
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>`;

    // Load backup list
    const loadBackups = async () => {
        const res = await this.api('list_backups', {}, 'GET').catch(() => null);
        const el = document.getElementById('backup-list');
        if (!res || res.status !== 'success' || !res.backups?.length) {
            el.innerHTML = '<div class="text-muted text-center py-4">No backups found.</div>';
            return;
        }
        el.innerHTML = `<table class="table table-hover mb-0">
            <thead><tr><th>Filename</th><th>Size</th><th>Created</th><th class="text-end">Actions</th></tr></thead>
            <tbody>${res.backups.map(b => `<tr>
                <td><i class="bi bi-file-earmark-zip me-1"></i>${this.sanitizeHTML(b.name)}</td>
                <td>${b.size_human}</td>
                <td>${b.created}</td>
                <td class="text-end">
                    <a href="php/api.php?action=download_backup&file=${encodeURIComponent(b.name)}" class="btn btn-sm btn-outline-primary me-1" title="Download"><i class="bi bi-download"></i></a>
                    <button class="btn btn-sm btn-outline-danger btn-delete-backup" data-file="${this.sanitizeHTML(b.name)}" title="Delete"><i class="bi bi-trash"></i></button>
                </td>
            </tr>`).join('')}</tbody></table>`;

        el.querySelectorAll('.btn-delete-backup').forEach(btn => {
            btn.addEventListener('click', async () => {
                if (!confirm('Delete this backup permanently?')) return;
                const file = btn.dataset.file;
                const r = await this.api('delete_backup', { file }, 'POST').catch(() => null);
                if (r?.status === 'success') { this.showToast('Backup deleted', 'success'); loadBackups(); }
                else this.showToast(r?.message || 'Delete failed', 'danger');
            });
        });
    };
    loadBackups();

    // Create backup
    document.getElementById('btn-create-backup').addEventListener('click', async () => {
        const btn = document.getElementById('btn-create-backup');
        const spinner = document.getElementById('backup-spinner');
        btn.disabled = true; spinner.classList.remove('d-none');
        try {
            const res = await this.api('create_backup', {}, 'POST');
            if (res?.status === 'success') {
                this.showToast('Backup created: ' + (res.file || ''), 'success');
                loadBackups();
            } else {
                this.showToast(res?.message || 'Backup failed', 'danger');
            }
        } catch(e) { this.showToast('Backup failed', 'danger'); }
        btn.disabled = false; spinner.classList.add('d-none');
    });

    // CSV Export
    document.getElementById('btn-export-csv').addEventListener('click', async () => {
        const table = document.getElementById('csv-table-select').value;
        const btn = document.getElementById('btn-export-csv');
        btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Exporting...';
        try {
            const res = await fetch('php/api.php?action=export_table_csv&table=' + encodeURIComponent(table), { credentials: 'include' });
            if (!res.ok) throw new Error('Export failed');
            const blob = await res.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a'); a.href = url; a.download = table + '_export.csv'; a.click();
            URL.revokeObjectURL(url);
            this.showToast('CSV exported: ' + table, 'success');
        } catch(e) { this.showToast('Export failed', 'danger'); }
        btn.disabled = false; btn.innerHTML = '<i class="bi bi-filetype-csv me-1"></i>Export CSV';
    });
};


// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// #51  WEB PORTAL EDITOR
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•

const PORTAL_SETTINGS_KEYS = [
    'portal_primary_color', 'portal_accent_color',
    'portal_gradient_start', 'portal_gradient_end',
    'portal_banner_text', 'portal_welcome_message',
    'portal_footer_text',
    'portal_sidebar_bg', 'portal_sidebar_text',
    'portal_body_bg', 'portal_card_bg', 'portal_text_color',
    'portal_login_title', 'portal_btn_radius', 'portal_font',
    'portal_feature_cards'
];

// Feature catalog â€” maps feature keys to defaults and module dependencies
const FEATURE_CATALOG = {
    billing:     { icon:'ðŸ’°', title:'Billing & SOA',      desc:'View your statement of account and payment history anytime',              module:null },
    documents:   { icon:'ðŸ“‹', title:'Document Requests',   desc:'Request clearances, certifications, and official HOA documents',          module:null },
    booking:     { icon:'ðŸ—³ï¸', title:'Facility Booking',    desc:'Reserve the clubhouse and community amenities online',                    module:'module_bookings_enabled' },
    events:      { icon:'ðŸ“£', title:'Events & Notices',     desc:'Stay updated with community events and important announcements',          module:'module_events_enabled' },
    messaging:   { icon:'ðŸ’¬', title:'Direct Messaging',     desc:'Communicate with the HOA office and gate security',                       module:'module_communications_enabled' },
    vehicles:    { icon:'ðŸš—', title:'Vehicle & Visitors',   desc:'Manage car stickers and pre-register visitors',                           module:'module_stickers_enabled' },
    violations:  { icon:'âš ï¸', title:'Violations',           desc:'Track HOA rule violations and penalties for your property',                module:'module_violations_enabled' },
    announcements:{icon:'ðŸ“¢', title:'Announcements',        desc:'Read community announcements and important notices',                       module:'module_announcements_enabled' },
    payments:    { icon:'ðŸ’³', title:'Payment Proofs',       desc:'Upload payment proof receipts for verification',                           module:null },
    calculator:  { icon:'ðŸ§®', title:'Dues Calculator',      desc:'Calculate monthly dues and estimate future payments',                      module:null },
    community:   { icon:'ðŸ‘¥', title:'Community Stats',       desc:'View community information and homeowner statistics',                      module:null },
    visitors:    { icon:'ðŸ ', title:'My Visitors',           desc:'Pre-register visitors for faster gate entry',                              module:null },
    settings:    { icon:'âš™ï¸', title:'Account Settings',     desc:'Manage your portal account, password, and preferences',                    module:null },
    custom:      { icon:'ðŸ’¡', title:'Custom',                desc:'',                                                                         module:null }
};

const DEFAULT_FEATURE_CARDS = [
    { feature:'billing',   icon:'ðŸ’°', title:'Billing & SOA',      desc:'View your statement of account and payment history anytime',        visible:true },
    { feature:'documents', icon:'ðŸ“‹', title:'Document Requests',   desc:'Request clearances, certifications, and official HOA documents',    visible:true },
    { feature:'booking',   icon:'ðŸ—³ï¸', title:'Facility Booking',    desc:'Reserve the clubhouse and community amenities online',              visible:true },
    { feature:'events',    icon:'ðŸ“£', title:'Events & Notices',     desc:'Stay updated with community events and important announcements',    visible:true },
    { feature:'messaging', icon:'ðŸ’¬', title:'Direct Messaging',     desc:'Communicate with the HOA office and gate security',                 visible:true },
    { feature:'vehicles',  icon:'ðŸš—', title:'Vehicle & Visitors',   desc:'Manage car stickers and pre-register visitors',                     visible:true }
];

// Preset themes for Portal Editor
const PORTAL_PRESETS = {
    'Default Indigo': { portal_primary_color:'#4f46e5', portal_accent_color:'#6366f1', portal_gradient_start:'#0f172a', portal_gradient_end:'#312e81' },
    'Ocean Blue':     { portal_primary_color:'#0369a1', portal_accent_color:'#0ea5e9', portal_gradient_start:'#0c4a6e', portal_gradient_end:'#164e63' },
    'Forest Green':   { portal_primary_color:'#15803d', portal_accent_color:'#22c55e', portal_gradient_start:'#14532d', portal_gradient_end:'#1a2e05' },
    'Sunset Orange':  { portal_primary_color:'#c2410c', portal_accent_color:'#f97316', portal_gradient_start:'#431407', portal_gradient_end:'#451a03' },
    'Royal Purple':   { portal_primary_color:'#7c3aed', portal_accent_color:'#a78bfa', portal_gradient_start:'#1e1b4b', portal_gradient_end:'#3b0764' },
    'Slate Gray':     { portal_primary_color:'#475569', portal_accent_color:'#64748b', portal_gradient_start:'#0f172a', portal_gradient_end:'#1e293b' },
    'Rose Pink':      { portal_primary_color:'#be123c', portal_accent_color:'#fb7185', portal_gradient_start:'#1c1917', portal_gradient_end:'#4c0519' },
    'Teal':           { portal_primary_color:'#0f766e', portal_accent_color:'#14b8a6', portal_gradient_start:'#042f2e', portal_gradient_end:'#134e4a' }
};

// Color helpers for auto-derivation
function _peHexToHSL(hex) {
    let r = parseInt(hex.slice(1,3),16)/255, g = parseInt(hex.slice(3,5),16)/255, b = parseInt(hex.slice(5,7),16)/255;
    let mx = Math.max(r,g,b), mn = Math.min(r,g,b), h, s, l = (mx+mn)/2;
    if (mx===mn) { h=s=0; } else {
        let d=mx-mn; s=l>.5?d/(2-mx-mn):d/(mx+mn);
        if(mx===r) h=((g-b)/d+(g<b?6:0))/6; else if(mx===g) h=((b-r)/d+2)/6; else h=((r-g)/d+4)/6;
    }
    return [Math.round(h*360), Math.round(s*100), Math.round(l*100)];
}
function _peHslToHex(h,s,l) {
    s/=100; l/=100;
    const a=s*Math.min(l,1-l);
    const f=n=>{ const k=(n+h/30)%12; return l-a*Math.max(Math.min(k-3,9-k,1),-1); };
    return '#'+[f(0),f(8),f(4)].map(x=>Math.round(x*255).toString(16).padStart(2,'0')).join('');
}

App.renderPortalEditorPage = async function(container) {
    if (!this.hasAccess('portal_editor')) return this.renderAccessDenied(container);

    const s = this.settings || {};
    const prim = s.portal_primary_color || '#4f46e5';
    const accent = s.portal_accent_color || '#6366f1';
    const gradStart = s.portal_gradient_start || '#0f172a';
    const gradEnd = s.portal_gradient_end || '#312e81';
    const banner = s.portal_banner_text || '';
    const welcome = s.portal_welcome_message || '';
    const footer = s.portal_footer_text || '';
    let featureCards;
    try { featureCards = JSON.parse(s.portal_feature_cards || ''); } catch(e) { featureCards = null; }
    if (!Array.isArray(featureCards) || !featureCards.length) featureCards = DEFAULT_FEATURE_CARDS;

    container.innerHTML = `
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
        <h1 class="h3 mb-0"><i class="bi bi-palette me-2"></i>Portal Editor</h1>
    </div>
    <div class="alert alert-info mb-3">
        <i class="bi bi-info-circle me-1"></i>
        Customize the Homeowner Portal appearance. Changes apply to all homeowners immediately.
        <strong>Primary Color</strong> auto-derives sidebar, button, and accent shades across the entire portal.
    </div>

    <div class="row g-4">
        <!-- Left: Editor Form -->
        <div class="col-lg-7">
            <form id="portal-editor-form">
                <!-- Quick Themes -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-stars me-1"></i>Quick Themes</div>
                    <div class="card-body">
                        <div class="d-flex flex-wrap gap-2" id="pe-presets"></div>
                    </div>
                </div>

                <!-- Theme Colors -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-palette me-1"></i>Theme Colors</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Primary Color</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-primary" value="${this.sanitizeHTML(prim)}">
                                    <input type="text" class="form-control" id="pe-primary-hex" value="${this.sanitizeHTML(prim)}" maxlength="7">
                                </div>
                                <div class="form-text">Buttons, sidebar active, toggles, badges &mdash; all derived automatically.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Accent Color</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-accent" value="${this.sanitizeHTML(accent)}">
                                    <input type="text" class="form-control" id="pe-accent-hex" value="${this.sanitizeHTML(accent)}" maxlength="7">
                                </div>
                                <div class="form-text">Brand label, button gradients, focus rings.</div>
                            </div>
                        </div>
                        <div id="pe-derived-preview" class="mt-3"></div>
                    </div>
                </div>

                <!-- Login Page -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-box-arrow-in-right me-1"></i>Login Page</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Gradient Start</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-grad-start" value="${this.sanitizeHTML(gradStart)}">
                                    <input type="text" class="form-control" id="pe-grad-start-hex" value="${this.sanitizeHTML(gradStart)}" maxlength="7">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Gradient End</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-grad-end" value="${this.sanitizeHTML(gradEnd)}">
                                    <input type="text" class="form-control" id="pe-grad-end-hex" value="${this.sanitizeHTML(gradEnd)}" maxlength="7">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Feature Cards Editor -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-grid-3x2-gap me-1"></i>Login Feature Cards</div>
                    <div class="card-body">
                        <div class="form-text mb-3">These cards appear on the login page left panel. Drag to reorder, toggle visibility, or edit content. Max 8 cards.</div>
                        <div id="pe-feature-cards"></div>
                        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="pe-add-card">
                            <i class="bi bi-plus-lg me-1"></i>Add Card
                        </button>
                    </div>
                </div>

                <!-- Module Toggles -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-toggles me-1"></i>Portal Modules</div>
                    <div class="card-body">
                        <div class="form-text mb-3">Enable or disable sidebar modules for homeowners. Disabled modules are hidden from the portal navigation.</div>
                        <div id="pe-module-toggles"></div>
                    </div>
                </div>

                <!-- Text & Content -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-type me-1"></i>Text & Content</div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label fw-bold">Banner Text</label>
                            <input type="text" class="form-control" id="pe-banner" value="${this.sanitizeHTML(banner)}" placeholder="e.g. Welcome to Our Community Portal" maxlength="200">
                            <div class="form-text">Hero heading on the portal login page.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Welcome Message</label>
                            <textarea class="form-control" id="pe-welcome" rows="3" placeholder="e.g. Stay connected with your community..." maxlength="500">${this.sanitizeHTML(welcome)}</textarea>
                            <div class="form-text">Subtitle below the banner text.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Footer Text</label>
                            <input type="text" class="form-control" id="pe-footer" value="${this.sanitizeHTML(footer)}" placeholder="e.g. Â© 2026 La Belle HOA" maxlength="200">
                        </div>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-lg">
                    <i class="bi bi-check-lg me-1"></i>Save Portal Settings
                </button>
            </form>
        </div>

        <!-- Right: Live Preview -->
        <div class="col-lg-5">
            <div class="card position-sticky" style="top:1rem">
                <div class="card-header fw-bold"><i class="bi bi-eye me-1"></i>Live Preview</div>
                <div class="card-body p-0">
                    <div id="portal-preview" style="border-radius:0 0 .375rem .375rem;overflow:hidden;min-height:350px">
                    </div>
                </div>
            </div>
        </div>
    </div>`;

    // Render preset theme buttons
    const presetWrap = document.getElementById('pe-presets');
    Object.entries(PORTAL_PRESETS).forEach(([name, colors]) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm btn-outline-secondary d-flex align-items-center gap-2';
        btn.innerHTML = `<span style="display:inline-flex;gap:2px">
            <span style="width:14px;height:14px;border-radius:50%;background:${colors.portal_primary_color}"></span>
            <span style="width:14px;height:14px;border-radius:50%;background:${colors.portal_accent_color}"></span>
            <span style="width:14px;height:14px;border-radius:50%;background:linear-gradient(135deg,${colors.portal_gradient_start},${colors.portal_gradient_end})"></span>
        </span> ${name}`;
        btn.addEventListener('click', () => {
            document.getElementById('pe-primary').value = colors.portal_primary_color;
            document.getElementById('pe-primary-hex').value = colors.portal_primary_color;
            document.getElementById('pe-accent').value = colors.portal_accent_color;
            document.getElementById('pe-accent-hex').value = colors.portal_accent_color;
            document.getElementById('pe-grad-start').value = colors.portal_gradient_start;
            document.getElementById('pe-grad-start-hex').value = colors.portal_gradient_start;
            document.getElementById('pe-grad-end').value = colors.portal_gradient_end;
            document.getElementById('pe-grad-end-hex').value = colors.portal_gradient_end;
            updatePreview();
            updateDerivedPreview();
        });
        presetWrap.appendChild(btn);
    });

    // â”€â”€ Feature Cards Editor â”€â”€
    let fcCards = JSON.parse(JSON.stringify(featureCards)); // deep clone
    // Backfill feature key for legacy cards that don't have one
    fcCards.forEach(c => { if (!c.feature) { const match = Object.entries(FEATURE_CATALOG).find(([,v]) => v.title === c.title); c.feature = match ? match[0] : 'custom'; } });

    const renderFCEditor = () => {
        const wrap = document.getElementById('pe-feature-cards');
        const usedFeatures = fcCards.map(c => c.feature);

        wrap.innerHTML = fcCards.map((c, i) => {
            const cat = FEATURE_CATALOG[c.feature] || FEATURE_CATALOG.custom;
            const moduleLabel = cat.module ? `<span class="badge bg-info-subtle text-info ms-1" style="font-size:.6rem">Module: ${cat.module.replace('module_','').replace('_enabled','')}</span>` : '';
            // Feature dropdown options
            const featureOpts = Object.entries(FEATURE_CATALOG).map(([key, f]) => {
                const inUse = key !== 'custom' && key !== c.feature && usedFeatures.includes(key);
                return `<option value="${key}" ${key === c.feature ? 'selected' : ''} ${inUse ? 'disabled' : ''}>${f.icon} ${f.title}${inUse ? ' (in use)' : ''}</option>`;
            }).join('');

            return `<div class="d-flex align-items-start gap-2 mb-2 p-2 border rounded${c.visible === false ? ' opacity-50' : ''}">
                <div class="d-flex flex-column gap-1" style="min-width:28px">
                    <button type="button" class="btn btn-sm btn-outline-secondary px-1 py-0 fc-move-up" data-i="${i}" ${i===0?'disabled':''}><i class="bi bi-chevron-up"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary px-1 py-0 fc-move-down" data-i="${i}" ${i===fcCards.length-1?'disabled':''}><i class="bi bi-chevron-down"></i></button>
                </div>
                <div class="flex-grow-1">
                    <select class="form-select form-select-sm mb-1 fc-feature" data-i="${i}">${featureOpts}</select>
                    <div class="d-flex gap-1 align-items-center mb-1">
                        <span style="font-size:1.2rem;min-width:28px;text-align:center">${c.icon}</span>
                        <input type="text" class="form-control form-control-sm fc-title" data-i="${i}" value="${this.sanitizeHTML(c.title)}" placeholder="Card title" maxlength="50">
                    </div>
                    <input type="text" class="form-control form-control-sm fc-desc" data-i="${i}" value="${this.sanitizeHTML(c.desc)}" placeholder="Short description" maxlength="120">
                    ${moduleLabel}
                </div>
                <div class="d-flex flex-column gap-1 align-items-center" style="min-width:32px">
                    <div class="form-check form-switch mb-0"><input class="form-check-input fc-vis" type="checkbox" data-i="${i}" ${c.visible !== false ? 'checked' : ''} title="Visible"></div>
                    <button type="button" class="btn btn-sm btn-outline-danger px-1 py-0 fc-delete" data-i="${i}" title="Remove"><i class="bi bi-trash"></i></button>
                </div>
            </div>`;
        }).join('');

        // Events
        wrap.querySelectorAll('.fc-move-up').forEach(b => b.onclick = () => { const i=+b.dataset.i; if(i>0){[fcCards[i-1],fcCards[i]]=[fcCards[i],fcCards[i-1]]; renderFCEditor();} });
        wrap.querySelectorAll('.fc-move-down').forEach(b => b.onclick = () => { const i=+b.dataset.i; if(i<fcCards.length-1){[fcCards[i],fcCards[i+1]]=[fcCards[i+1],fcCards[i]]; renderFCEditor();} });
        wrap.querySelectorAll('.fc-feature').forEach(sel => sel.onchange = () => {
            const i = +sel.dataset.i;
            const key = sel.value;
            const cat = FEATURE_CATALOG[key] || FEATURE_CATALOG.custom;
            fcCards[i].feature = key;
            fcCards[i].icon = cat.icon;
            fcCards[i].title = cat.title;
            fcCards[i].desc = cat.desc;
            renderFCEditor();
        });
        wrap.querySelectorAll('.fc-title').forEach(inp => inp.oninput = () => { fcCards[+inp.dataset.i].title = inp.value; });
        wrap.querySelectorAll('.fc-desc').forEach(inp => inp.oninput = () => { fcCards[+inp.dataset.i].desc = inp.value; });
        wrap.querySelectorAll('.fc-vis').forEach(cb => cb.onchange = () => { fcCards[+cb.dataset.i].visible = cb.checked; renderFCEditor(); });
        wrap.querySelectorAll('.fc-delete').forEach(b => b.onclick = () => { fcCards.splice(+b.dataset.i, 1); renderFCEditor(); });
    };
    renderFCEditor();

    document.getElementById('pe-add-card').addEventListener('click', () => {
        if (fcCards.length >= 8) { this.showToast('Maximum 8 feature cards allowed.', 'warning'); return; }
        // Find first unused feature
        const used = fcCards.map(c => c.feature);
        const available = Object.entries(FEATURE_CATALOG).filter(([k]) => k !== 'custom' && !used.includes(k));
        const [key, cat] = available.length ? available[0] : ['custom', FEATURE_CATALOG.custom];
        fcCards.push({ feature: key, icon: cat.icon, title: cat.title, desc: cat.desc, visible: true });
        renderFCEditor();
    });

    // â”€â”€ Module Toggles â”€â”€
    const MODULE_DEFS = [
        { key: 'module_violations_enabled', label: 'Violations', icon: 'bi-exclamation-triangle', desc: 'HOA rule violations tracking' },
        { key: 'module_stickers_enabled', label: 'Car Stickers', icon: 'bi-car-front', desc: 'Vehicle sticker management' },
        { key: 'module_events_enabled', label: 'Events', icon: 'bi-calendar-event', desc: 'Community events and RSVP' },
        { key: 'module_bookings_enabled', label: 'Facility Booking', icon: 'bi-building', desc: 'Amenity reservations' },
        { key: 'module_communications_enabled', label: 'Messages', icon: 'bi-chat-dots', desc: 'HOA office & guard messaging' },
        { key: 'module_announcements_enabled', label: 'Announcements', icon: 'bi-megaphone', desc: 'Community announcements' }
    ];
    const modTogglesWrap = document.getElementById('pe-module-toggles');
    modTogglesWrap.innerHTML = MODULE_DEFS.map(m => {
        const on = s[m.key] !== '0';
        return `<div class="d-flex align-items-center justify-content-between py-2 border-bottom">
            <div class="d-flex align-items-center gap-2">
                <i class="bi ${m.icon} text-muted" style="font-size:1.1rem;width:24px;text-align:center"></i>
                <div><div class="fw-bold" style="font-size:.9rem">${m.label}</div><div class="text-muted" style="font-size:.75rem">${m.desc}</div></div>
            </div>
            <div class="form-check form-switch"><input class="form-check-input mod-toggle" type="checkbox" data-key="${m.key}" ${on?'checked':''}></div>
        </div>`;
    }).join('');

    // Derived color preview
    const updateDerivedPreview = () => {
        const pHex = document.getElementById('pe-primary').value;
        const aHex = document.getElementById('pe-accent').value;
        const [h,s,l] = _peHexToHSL(pHex);
        const hover = _peHslToHex(h, s, Math.max(l-10, 5));
        const light = _peHslToHex(h, Math.min(s,40), 95);
        const lighter = _peHslToHex(h, Math.min(s,50), 90);
        const [ah,as,al] = _peHexToHSL(aHex);
        const aLight = _peHslToHex(ah, Math.min(as+10,100), Math.min(al+20,85));
        document.getElementById('pe-derived-preview').innerHTML = `
            <div class="small text-muted mb-1"><i class="bi bi-magic me-1"></i>Auto-derived shades (from Primary &amp; Accent):</div>
            <div class="d-flex flex-wrap gap-2">
                <span class="badge" style="background:${pHex};color:#fff;font-size:.7rem">Primary ${pHex}</span>
                <span class="badge" style="background:${hover};color:#fff;font-size:.7rem">Hover ${hover}</span>
                <span class="badge" style="background:${light};color:${hover};border:1px solid ${lighter};font-size:.7rem">Light ${light}</span>
                <span class="badge" style="background:${lighter};color:${hover};font-size:.7rem">Lighter ${lighter}</span>
                <span class="badge" style="background:${aHex};color:#fff;font-size:.7rem">Accent ${aHex}</span>
                <span class="badge" style="background:${aLight};color:#1e293b;border:1px solid ${aHex};font-size:.7rem">Accent-Light ${aLight}</span>
            </div>`;
    };

    // Sync color pickers with text inputs
    const syncPair = (colorId, hexId) => {
        const c = document.getElementById(colorId), h = document.getElementById(hexId);
        c.addEventListener('input', () => { h.value = c.value; updatePreview(); updateDerivedPreview(); });
        h.addEventListener('input', () => { if (/^#[0-9a-f]{6}$/i.test(h.value)) { c.value = h.value; updatePreview(); updateDerivedPreview(); } });
    };
    syncPair('pe-primary', 'pe-primary-hex');
    syncPair('pe-accent', 'pe-accent-hex');
    syncPair('pe-grad-start', 'pe-grad-start-hex');
    syncPair('pe-grad-end', 'pe-grad-end-hex');

    // Live preview updater â€” full dashboard mockup showing all themed elements
    const updatePreview = () => {
        const primC = document.getElementById('pe-primary').value;
        const accentC = document.getElementById('pe-accent').value;
        const gStart = document.getElementById('pe-grad-start').value;
        const gEnd = document.getElementById('pe-grad-end').value;
        const [ph,ps2,pl] = _peHexToHSL(primC);
        const pLight = _peHslToHex(ph, Math.min(ps2,40), 95);
        const pLighter = _peHslToHex(ph, Math.min(ps2,50), 90);
        const pHover = _peHslToHex(ph, ps2, Math.max(pl-10, 5));
        const [ah,as,al] = _peHexToHSL(accentC);
        const aLight = _peHslToHex(ah, Math.min(as+10,100), Math.min(al+20,85));
        const btnR = document.getElementById('pe-btn-radius')?.value || '.75rem';

        const navItems = [
            {n:'Dashboard',icon:'bi-grid-fill',active:true},
            {n:'Announcements',icon:'bi-megaphone-fill'},
            {n:'Messages',icon:'bi-chat-dots-fill',badge:'2'},
            {n:'Account & SOA',icon:'bi-file-text-fill'},
            {n:'Payment Proofs',icon:'bi-receipt'},
            {n:'Events',icon:'bi-calendar-event-fill'},
            {n:'Settings',icon:'bi-gear-fill'}
        ];
        const navHTML = navItems.map(item => {
            if (item.active) return `<div style="padding:.22rem .4rem;margin-bottom:1px;border-radius:.25rem;font-size:.48rem;font-weight:600;display:flex;align-items:center;gap:.3rem;background:linear-gradient(135deg,${primC},${accentC});color:#fff"><i class="${item.icon}" style="font-size:.42rem"></i>${item.n}</div>`;
            return `<div style="padding:.22rem .4rem;margin-bottom:1px;border-radius:.25rem;font-size:.48rem;display:flex;align-items:center;gap:.3rem;color:#64748b">`
                + `<i class="${item.icon}" style="font-size:.42rem;color:#94a3b8"></i>${item.n}`
                + (item.badge ? `<span style="margin-left:auto;background:${accentC};color:#fff;font-size:.35rem;padding:0 .2rem;border-radius:.5rem;font-weight:700">${item.badge}</span>` : '')
                + `</div>`;
        }).join('');

        document.getElementById('portal-preview').innerHTML = `
            <div style="display:flex;min-height:410px;font-family:system-ui,sans-serif;background:#f8fafc;border-radius:0 0 .375rem .375rem;overflow:hidden">
                <!-- Sidebar -->
                <div style="width:108px;min-width:108px;background:#fff;border-right:1px solid #e2e8f0;padding:.5rem .35rem;display:flex;flex-direction:column;gap:0">
                    <div style="display:flex;align-items:center;gap:.25rem;margin-bottom:.4rem;padding-bottom:.35rem;border-bottom:1px solid #f1f5f9">
                        <div style="width:20px;height:20px;border-radius:50%;background:linear-gradient(135deg,${primC},${accentC});display:flex;align-items:center;justify-content:center;color:#fff;font-size:.45rem;font-weight:700">JC</div>
                        <div style="font-size:.45rem;font-weight:600;color:#1e293b;line-height:1.1">HOA Portal<br><span style="font-weight:400;color:#94a3b8;font-size:.35rem">Blk 5 Lot 8</span></div>
                    </div>
                    <div style="font-size:.35rem;font-weight:700;letter-spacing:.8px;color:#94a3b8;margin-bottom:.15rem;padding-left:.2rem">MAIN</div>
                    ${navHTML}
                    <div style="padding:.22rem .4rem;margin-top:.1rem;border-radius:.25rem;font-size:.48rem;display:flex;align-items:center;gap:.3rem;background:${pLight};color:${pHover}"><i class="bi bi-house-fill" style="font-size:.42rem"></i><em style="font-style:normal;font-size:.35rem">(hover)</em></div>
                    <div style="margin-top:auto;padding-top:.3rem;border-top:1px solid #f1f5f9;display:flex;align-items:center;gap:.25rem">
                        <div style="width:16px;height:16px;border-radius:50%;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-person-fill" style="font-size:.4rem;color:${accentC}"></i></div>
                        <span style="font-size:.38rem;color:#64748b">jcruz</span>
                        <i class="bi bi-box-arrow-right" style="font-size:.35rem;color:${accentC};margin-left:auto"></i>
                    </div>
                </div>
                <!-- Main Content -->
                <div style="flex:1;padding:.5rem;overflow:hidden">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem">
                        <div style="font-size:.55rem;font-weight:700;color:#1e293b">Dashboard</div>
                        <div style="font-size:.35rem;color:#94a3b8">Mon, Apr 6 â€¢ 10:30 AM</div>
                    </div>
                    <!-- Property Card -->
                    <div style="background:linear-gradient(135deg,${gStart} 0%,${gEnd} 100%);color:#fff;border-radius:.4rem;padding:.45rem .55rem;margin-bottom:.4rem;position:relative">
                        <div style="font-size:.6rem;font-weight:800">Block 5 AÂ· Lot 8</div>
                        <div style="font-size:.4rem;opacity:.85;margin-top:.05rem">JUAN DELA CRUZ</div>
                        <div style="font-size:.32rem;opacity:.55;margin-top:.15rem;display:flex;gap:.5rem"><span>ðŸ“ 100 sqm</span><span>âœ‰ juan@email.com</span></div>
                        <div style="position:absolute;right:.5rem;top:.4rem;background:rgba(255,255,255,.2);backdrop-filter:blur(4px);border-radius:.25rem;padding:.12rem .35rem;font-size:.35rem;font-weight:600">Good Standing</div>
                    </div>
                    <!-- Stat Cards with Icon Circles -->
                    <div style="display:flex;gap:.3rem;margin-bottom:.4rem">
                        <div style="flex:1;background:#fff;border-radius:.3rem;padding:.3rem;display:flex;align-items:center;gap:.25rem;border:1px solid #e2e8f0">
                            <div style="width:20px;height:20px;border-radius:.25rem;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-wallet2" style="font-size:.45rem;color:${accentC}"></i></div>
                            <div><div style="font-size:.3rem;font-weight:700;color:#94a3b8;letter-spacing:.3px">OUTSTANDING</div><div style="font-size:.5rem;font-weight:800;color:#ef4444">â‚±2,400</div></div>
                        </div>
                        <div style="flex:1;background:#fff;border-radius:.3rem;padding:.3rem;display:flex;align-items:center;gap:.25rem;border:1px solid #e2e8f0">
                            <div style="width:20px;height:20px;border-radius:.25rem;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-check-circle-fill" style="font-size:.45rem;color:${accentC}"></i></div>
                            <div><div style="font-size:.3rem;font-weight:700;color:#94a3b8;letter-spacing:.3px">TOTAL PAID</div><div style="font-size:.5rem;font-weight:800;color:#16a34a">â‚±24,000</div></div>
                        </div>
                        <div style="flex:1;background:#fff;border-radius:.3rem;padding:.3rem;display:flex;align-items:center;gap:.25rem;border:1px solid #e2e8f0">
                            <div style="width:20px;height:20px;border-radius:.25rem;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-calendar-fill" style="font-size:.45rem;color:${accentC}"></i></div>
                            <div><div style="font-size:.3rem;font-weight:700;color:#94a3b8;letter-spacing:.3px">UNPAID</div><div style="font-size:.5rem;font-weight:800;color:#ef4444">3 mos</div></div>
                        </div>
                    </div>
                    <!-- Info Banner -->
                    <div style="background:${pLight};border:1px solid ${pLighter};border-radius:.3rem;padding:.25rem .4rem;margin-bottom:.4rem;font-size:.35rem;color:${pHover};display:flex;align-items:center;gap:.25rem">
                        <i class="bi bi-info-circle-fill" style="color:${accentC};font-size:.4rem"></i>
                        <span>Next dues of <b>â‚±800</b> due on <b style="color:${accentC}">Apr 30</b></span>
                    </div>
                    <!-- Recent Payments with accent headers & badges -->
                    <div style="background:#fff;border-radius:.3rem;padding:.3rem .35rem;border:1px solid #e2e8f0;margin-bottom:.35rem">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.2rem">
                            <div style="font-size:.42rem;font-weight:700;color:#1e293b;display:flex;align-items:center;gap:.2rem"><i class="bi bi-receipt" style="color:${accentC}"></i> Recent Payments</div>
                            <div style="font-size:.32rem;color:${accentC};font-weight:600">â†’ Full Statement</div>
                        </div>
                        <table style="width:100%;font-size:.34rem;border-collapse:collapse">
                            <tr style="color:${accentC};font-weight:700;border-bottom:1px solid #f1f5f9"><td>DATE</td><td>TYPE</td><td style="text-align:right">AMOUNT</td></tr>
                            <tr style="border-bottom:1px solid #f8fafc"><td style="color:#64748b">Mar 17</td><td style="color:#64748b">Monthly Dues</td><td style="text-align:right;font-weight:600">â‚±800</td></tr>
                            <tr><td style="color:#64748b">Nov 13</td><td style="color:#64748b">Monthly Dues</td><td style="text-align:right;font-weight:600">â‚±2,400</td></tr>
                        </table>
                    </div>
                    <!-- Arrears with status badges -->
                    <div style="background:#fff;border-radius:.3rem;padding:.3rem .35rem;border:1px solid #e2e8f0;margin-bottom:.35rem">
                        <div style="font-size:.42rem;font-weight:700;color:#1e293b;display:flex;align-items:center;gap:.2rem;margin-bottom:.2rem"><i class="bi bi-exclamation-circle" style="color:${accentC}"></i> Unpaid Arrears</div>
                        <table style="width:100%;font-size:.34rem;border-collapse:collapse">
                            <tr style="color:${accentC};font-weight:700;border-bottom:1px solid #f1f5f9"><td>PERIOD</td><td>AMOUNT</td><td>STATUS</td></tr>
                            <tr style="border-bottom:1px solid #f8fafc"><td style="color:#64748b">Feb 2026</td><td style="font-weight:600">â‚±800</td><td><span style="background:#fef2f2;color:#dc2626;padding:.05rem .25rem;border-radius:.3rem;font-size:.3rem;font-weight:600">Unpaid</span></td></tr>
                            <tr><td style="color:#64748b">Jan 2026</td><td style="font-weight:600">â‚±800</td><td><span style="background:#f0fdf4;color:#16a34a;padding:.05rem .25rem;border-radius:.3rem;font-size:.3rem;font-weight:600">Paid</span></td></tr>
                        </table>
                    </div>
                    <!-- Themed UI elements row -->
                    <div style="display:flex;gap:.3rem;align-items:center;flex-wrap:wrap">
                        <div style="background:linear-gradient(135deg,${primC},${accentC});color:#fff;padding:.18rem .5rem;border-radius:${btnR};font-size:.38rem;font-weight:600;display:inline-flex;align-items:center;gap:.15rem"><i class="bi bi-send-fill" style="font-size:.32rem"></i> Button</div>
                        <div style="border:1px solid ${primC};color:${primC};padding:.16rem .4rem;border-radius:${btnR};font-size:.36rem;font-weight:600">Outline</div>
                        <div style="color:${accentC};font-size:.36rem;font-weight:600;text-decoration:underline">Link</div>
                        <div style="display:flex;align-items:center;gap:.15rem;margin-left:auto">
                            <span style="font-size:.32rem;color:#64748b">Toggle</span>
                            <div style="width:22px;height:12px;background:${primC};border-radius:12px;position:relative"><div style="width:9px;height:9px;background:#fff;border-radius:50%;position:absolute;right:1.5px;top:1.5px;box-shadow:0 1px 2px rgba(0,0,0,.15)"></div></div>
                        </div>
                    </div>
                </div>
            </div>`;
    };
    updatePreview();
    updateDerivedPreview();

    // Also update preview on text changes
    ['pe-banner', 'pe-welcome', 'pe-footer'].forEach(id => {
        document.getElementById(id).addEventListener('input', updatePreview);
    });

    // Save handler
    document.getElementById('portal-editor-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const payload = {
            portal_primary_color: document.getElementById('pe-primary').value,
            portal_accent_color: document.getElementById('pe-accent').value,
            portal_gradient_start: document.getElementById('pe-grad-start').value,
            portal_gradient_end: document.getElementById('pe-grad-end').value,
            portal_banner_text: document.getElementById('pe-banner').value,
            portal_welcome_message: document.getElementById('pe-welcome').value,
            portal_footer_text: document.getElementById('pe-footer').value,
            portal_feature_cards: JSON.stringify(fcCards),
        };

        // Module toggles
        document.querySelectorAll('.mod-toggle').forEach(cb => {
            payload[cb.dataset.key] = cb.checked ? '1' : '0';
        });

        const btn = e.target.querySelector('button[type=submit]');
        btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
        try {
            const res = await this.api('save_portal_settings', payload, 'POST');
            if (res?.status === 'success') {
                // Update local settings cache
                PORTAL_SETTINGS_KEYS.forEach(k => {
                    this.settings[k] = payload[k] || '';
                });
                // Also cache module toggles
                document.querySelectorAll('.mod-toggle').forEach(cb => {
                    this.settings[cb.dataset.key] = cb.checked ? '1' : '0';
                });
                this.showToast('Portal settings saved!', 'success');
            } else {
                this.showToast(res?.message || 'Save failed', 'danger');
            }
        } catch(e) { this.showToast('Error saving portal settings', 'danger'); }
        btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Portal Settings';
    });
};

// Helper: build sidebar links HTML (for module toggle refresh)
App.buildSidebarLinks = async function() {
    // IMPORTANT: Keep this navGroups in sync with the canonical sidebar in app.js render()
    const navGroups = {
        'Main': [ { path: 'dashboard', icon: 'house-door', text: 'Dashboard' } ],
        'Properties & Community': [
            { path: 'properties', icon: 'building', text: 'Properties'},
            { path: 'owners', icon: 'people', text: 'Homeowners'},
            { path: 'tenants', icon: 'person-lines-fill', text: 'Tenants'},
            { path: 'stickers', icon: 'car-front-fill', text: 'Car Stickers' },
            { path: 'concerns', icon: 'chat-left-text', text: 'Concerns' },
            { path: 'violations', icon: 'exclamation-octagon', text: 'Violations' },
            { path: 'construction_permits', icon: 'hammer', text: 'Construction Permits' },
        ],
        'Financials': [
            { path: 'payments', icon: 'receipt-cutoff', text: 'Payments' },
            { path: 'payment_proofs', icon: 'camera-fill', text: 'Payment Proofs' },
            { path: 'expenses', icon: 'wallet2', text: 'Expenses' },
            { path: 'budget', icon: 'clipboard-data', text: 'Budget' },
            { path: 'refunds', icon: 'arrow-return-left', text: 'Bond Refunds' },
            { path: 'invoices', icon: 'receipt', text: 'Invoices' },
            { path: 'products_services', icon: 'tags', text: 'Products & Services' },
            { path: 'discount_rules', icon: 'percent', text: 'Discounts' },
            { path: 'dues_matrix', icon: 'grid-3x3', text: 'Dues Matrix' },
            { path: 'bulk_dues', icon: 'calendar2-range', text: 'Bulk Dues' }
        ],
        'Accounting': [
            { path: 'chart_of_accounts', icon: 'journal-bookmark', text: 'Chart of Accounts' },
            { path: 'journal_entries', icon: 'pencil-square', text: 'Journal Entries' },
            { path: 'fund_transfers', icon: 'arrow-left-right', text: 'Fund Transfers' },
            { path: 'transaction_history', icon: 'clock-history', text: 'General Ledger' },
            { path: 'financial_reports', icon: 'graph-up', text: 'Financial Reports' }
        ],
        'Communications': [
            { path: 'communications', icon: 'envelope-fill', text: 'Messages' },
            { path: 'announcements', icon: 'megaphone', text: 'Announcements' },
            { path: 'events', icon: 'calendar-event', text: 'Events' },
            { path: 'weekly_reports', icon: 'journal-check', text: 'Weekly Reports'},
        ],
        'Assets & Facilities': [
            { path: 'inventory', icon: 'box-seam', text: 'Inventory'},
            { path: 'rentals', icon: 'cart-check', text: 'Rentals'},
            { path: 'bookings', icon: 'calendar-check', text: 'Facility Booking' },
            { path: 'facilities', icon: 'buildings', text: 'Facility Management' },
            { path: 'maintenance', icon: 'tools', text: 'Maintenance Requests' },
            { path: 'gate_passes', icon: 'qr-code', text: 'Gate Passes' }
        ],
        'Audit & Compliance': [
            { path: 'delinquency_history', icon: 'clock-history', text: 'Delinquency History' },
            { path: 'dhsud_reports', icon: 'file-earmark-bar-graph', text: 'DHSUD Reports' }
        ],
        'Administration': [
            { path: 'guard_accounts', icon: 'shield-lock', text: 'Guard Portal' },
            { path: 'portal_users', icon: 'people', text: 'Portal Users' },
            { path: 'letter_templates', icon: 'envelope-paper', text: 'Letter Templates' },
            { path: 'module_management', icon: 'toggles', text: 'Module Management' },
            { path: 'backup_export', icon: 'cloud-download', text: 'Backup & Export' },
            { path: 'portal_editor', icon: 'palette', text: 'Portal Editor' },
            { path: 'approval_inbox', icon: 'inbox-fill', text: 'Approval Inbox' },
            { path: 'tenant_health', icon: 'activity', text: 'Tenant Health' },
            { path: 'impersonation', icon: 'person-badge', text: 'Impersonation' },
            { path: 'bank_reconciliation', icon: 'bank2', text: 'Bank Reconciliation' },
            { path: 'dashboard_designer', icon: 'grid-3x3-gap-fill', text: 'Dashboard Designer' },
            { path: 'workflow_builder', icon: 'diagram-3', text: 'Workflow Builder' },
            { path: 'feature_roadmap', icon: 'map', text: 'Feature Roadmap' }
        ]
    };
    const alwaysVisible = ['dashboard','properties','owners','payments','products_services','dues_matrix','settings','users','audit_log','module_management','profile','reports','documents'];

    const professionalOnlyModules = [
        'guard_accounts', 'concerns', 'expenses',
        'violations', 'stickers', 'letter_templates',
        'delinquency_history', 'audit_log',
        'gate_passes', 'financial_reports',
        'portal_users', 'portal_editor', 'fines',
        'collection-tracking',
    ];
    const enterpriseOnlyModules = [
        'chart_of_accounts', 'journal_entries', 'fund_transfers',
        'transaction_history', 'budget_variance',
        'reconciliation', 'audit_reports', 'budget',
        'construction_permits', 'refunds', 'bonds',
        'inventory', 'rentals', 'bookings', 'maintenance',
        'facilities', 'dhsud_reports',
        'audit_center',
    ];
    const currentPlan = this.settings?.saas_plan || 'community';
    const planOrder = { standard: 2, professional: 2, enterprise: 2, trial: 2, community: 2 };
    const currentPlanLevel = planOrder[currentPlan] ?? 2;

    // Module dependency map â€” child modules require their parent to be enabled
    const moduleDependencies = {
        journal_entries: 'chart_of_accounts',
        fund_transfers: 'chart_of_accounts',
        transaction_history: 'chart_of_accounts',
        financial_reports: 'chart_of_accounts',
    };

    let html = '';
    for (const groupName in navGroups) {
        const links = navGroups[groupName]
            .filter(link => {
                if (!alwaysVisible.includes(link.path)) {
                    const flag = this.settings?.['module_' + link.path + '_enabled'];
                    if (flag !== '1') return false;
                    // Check parent dependency
                    const parentKey = moduleDependencies[link.path];
                    if (parentKey && this.settings?.['module_' + parentKey + '_enabled'] !== '1') return false;
                }
                if (!this.hasRoleAccess(link.path)) return false;
                return true;
            })
            .map(link => {
                const badge = link.path === 'communications' ? '<span class="badge bg-danger rounded-pill ms-auto comms-sidebar-badge d-none">0</span>' : '';
                const isProLocked = currentPlanLevel < 1 && (professionalOnlyModules.includes(link.path) || enterpriseOnlyModules.includes(link.path));
                const isEntLocked = currentPlanLevel < 2 && enterpriseOnlyModules.includes(link.path);
                if (isProLocked) {
                    return `<li class="nav-item"><a class="nav-link d-flex align-items-center plan-locked-link" href="#/${link.path}" data-locked="true" title="Upgrade to Professional plan to unlock" style="color:var(--sidebar-text);opacity:0.4"><i class="bi bi-${link.icon}"></i> ${link.text}<span class="badge bg-warning text-dark ms-auto" style="font-size:0.6rem">PRO</span></a></li>`;
                }
                if (isEntLocked) {
                    return `<li class="nav-item"><a class="nav-link d-flex align-items-center plan-locked-link" href="#/${link.path}" data-locked="true" title="Upgrade to Enterprise plan to unlock" style="color:var(--sidebar-text);opacity:0.4"><i class="bi bi-${link.icon}"></i> ${link.text}<span class="badge bg-dark ms-auto" style="font-size:0.6rem">ENT</span></a></li>`;
                }
                return `<li class="nav-item"><a class="nav-link d-flex align-items-center" href="#/${link.path}"><i class="bi bi-${link.icon}"></i> ${link.text}${badge}</a></li>`;
            }).join('');
        if (links) {
            if (groupName === 'Main') {
                html += `<ul class="nav flex-column">${links}</ul>`;
            } else {
                const groupId = groupName.toLowerCase().replace(/[^a-z0-9]/g, '_');
                const currentPath = window.location.hash.replace('#/', '').split('/')[0] || 'dashboard';
                const hasActivePage = navGroups[groupName].some(l => l.path === currentPath);
                const savedGroupState = JSON.parse(localStorage.getItem('sidebarGroupState') || '{}');
                const isCollapsed = hasActivePage ? false : (savedGroupState[groupId] === false);
                html += `<h6 class="sidebar-heading sidebar-group-toggle${isCollapsed ? ' collapsed' : ''}" data-group="${groupId}"><span>${groupName}</span><i class="bi bi-chevron-down sidebar-chevron"></i></h6><ul class="nav flex-column sidebar-group-items${isCollapsed ? ' collapsed' : ''}" data-group="${groupId}">${links}</ul>`;
            }
        }
    }
    return html;
};

// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// FEATURE ROADMAP â€” Comprehensive development tracker with detailed specs
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•

const ROADMAP_DATA = [
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // PROPERTY & RESIDENT MANAGEMENT
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 1, cat: 'Property & Resident Management', icon: 'houses', status: 'done', effort: '-',
        name: 'Properties (Block/Lot, Types, Area)',
        desc: 'Full CRUD for property records with block, lot, house model, lot area, consolidated lot linking, and advanced filtering.',
        capabilities: ['Add/edit/delete property records', 'Block & lot number tracking', 'House model & lot area (sqm)', 'Consolidated lot linking (primary â†” secondary)', 'Standing auto-calculation', 'Advanced filters (standing, status, pasalo, developer, etc.)', 'Bulk update & CSV export', 'Column visibility toggle'],
        impactedModules: [],
        niceToHave: ['Lot map visualization (interactive SVG/image map)', 'QR code per property for easy lookup'],
        dep: ''
    },
    {
        id: 2, cat: 'Property & Resident Management', icon: 'people-fill', status: 'done', effort: '-',
        name: 'Homeowners (Contacts, Payment Status)',
        desc: 'Owner management with contact info, linked/unlinked status, and relationship to properties.',
        capabilities: ['Full CRUD for owner records', 'Link/unlink owners to properties', 'Contact info (email, phone)', 'Bulk edit & delete', 'CSV export', 'AI insights panel'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 3, cat: 'Property & Resident Management', icon: 'person-vcard', status: 'done', effort: '-',
        name: 'Renters / Tenant Tracking',
        desc: 'Track tenants occupying properties including contact info, lease period, and relationship to owner.',
        capabilities: ['Add/edit/delete tenant records per property', 'Tenant name, contact, lease dates', 'Viewable from property details tabs', 'Sortable & filterable tenant list page'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 4, cat: 'Property & Resident Management', icon: 'car-front', status: 'done', effort: '-',
        name: 'Vehicle / Car Sticker Registry',
        desc: 'Register vehicles to properties with sticker numbers, plate numbers, and vehicle details for gate security.',
        capabilities: ['Full CRUD for stickers', 'Link to property (block/lot)', 'Sticker number & plate number', 'Vehicle type, color, model', 'Guard lookup integration', 'Portal visibility for homeowners'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 5, cat: 'Property & Resident Management', icon: 'arrow-left-right', status: 'done', effort: '-',
        name: 'Property Transfer (Ownership Change)',
        desc: 'Transfer ownership of a property from one owner to another, maintaining full transfer history.',
        capabilities: ['Transfer property to new owner', 'Auto-link new owner, unlink old', 'Full transfer history log', 'Delete/reverse transfer'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 6, cat: 'Property & Resident Management', icon: 'phone', status: 'done', effort: '-',
        name: 'HOA Homeowner Portal',
        desc: 'Self-service web portal for homeowners to view their account, submit payments, message admin, manage visitors, and more.',
        capabilities: ['Registration with email OTP verification', 'Login with 2FA OTP + remember-me', 'Forgot Password & Forgot Username recovery', 'Dashboard with property overview', 'SOA view & email request', 'Payment proof upload', 'Dues calculator', 'Announcements feed', 'Two-way admin messaging', 'Violation viewer', 'Car sticker viewer', 'Events & RSVP', 'Community stats', 'Visitor pre-registration', 'Facility booking requests', 'Document library', 'Settings (password, email, avatar, notification prefs)', 'Dark mode support'],
        impactedModules: [],
        dep: ''
    },
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // BILLING & INVOICING
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 7, cat: 'Billing & Invoicing', icon: 'calendar-check', status: 'done', effort: '-',
        name: 'Monthly Dues Auto-Generator',
        desc: 'Automated billing engine that generates monthly dues arrears on a configurable cutoff day via cron job. Also auto-generates recurring invoices for products marked as recurring.',
        capabilities: ['Daily cron job at 8 AM', 'Auto-generates arrears on configurable cutoff day', 'Rate = pesos_per_sqm Ã— lot_area', 'Skips consolidated secondary lots', 'Skips already-generated months', 'Dashboard billing status panel', 'Recurring invoice auto-generation (Step 5 in cron)', 'Configurable generation day, invoice status', 'Supports monthly/quarterly/semi-annual/annual intervals', 'Idempotent â€” safe to run multiple times'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 8, cat: 'Billing & Invoicing', icon: 'receipt', status: 'done', effort: 'Large',
        name: 'Invoice Management System',
        complexity: 'High',
        desc: 'Formal invoice generation with line items, tax computation, discounts, due dates, and status tracking. Replaces informal arrears-only billing with structured invoices.',
        capabilities: ['Create invoices with multiple line items', 'Auto-populate from arrears + fines + amenity fees', 'Tax computation (VAT/withholding if applicable)', 'Discount application (early pay, senior, etc.)', 'Invoice numbering (auto-increment, configurable prefix)', 'Status tracking: Draft â†’ Sent â†’ Partial â†’ Paid â†’ Overdue â†’ Void', 'PDF generation per invoice', 'Email invoice to homeowner', 'Batch invoice generation (monthly run)'],
        howTo: 'Create `invoices` table (id, property_id, invoice_no, issue_date, due_date, subtotal, discount, tax, total, status, notes) + `invoice_items` table (id, invoice_id, description, quantity, unit_price, amount, item_type). Add API endpoints for CRUD. Build UI page with invoice list + create/edit modal. Integrate with arrears to auto-pull unpaid dues as line items.',
        niceToHave: ['Recurring invoice templates', 'Payment gateway integration (GCash/Maya QR)', 'Invoice aging dashboard widget', 'Partial payment allocation per line item'],
        impactedModules: ['Payments', 'Arrears', 'Property Details', 'SOA', 'Portal SOA page'],
        businessRules: [
            'Invoice number format: INV-{YYYY}-{5-digit sequence}',
            'Invoices auto-transition to Overdue if unpaid past due_date',
            'Voided invoices must have a void reason and cannot be un-voided',
            'Only Draft invoices can be edited; Sent+ are immutable',
            'Payments linked to invoice reduce its balance; full payment sets status to Paid'
        ],
        acceptanceCriteria: [
            'User can create an invoice with 1+ line items and save as Draft',
            'User can send invoice via email with attached PDF',
            'Invoice status auto-updates when payments are recorded against it',
            'Invoice PDF matches the SOA template branding (logo, HOA name, address)',
            'Batch generation creates invoices for all properties with unpaid arrears'
        ],
        mockup: `â”Œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚  INVOICES                          [+ New Invoice]  â”‚
â”œâ”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ INV# â”‚ Property â”‚ Issued   â”‚ Due Date â”‚Totalâ”‚Status â”‚
â”œâ”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ 0042 â”‚ B3-L12   â”‚ Apr 01   â”‚ Apr 30   â”‚â‚±2.4kâ”‚ Sent â”‚
â”‚ 0041 â”‚ B1-L05   â”‚ Apr 01   â”‚ Apr 30   â”‚â‚±1.8kâ”‚ Paid â”‚
â”‚ 0040 â”‚ B5-L22   â”‚ Mar 01   â”‚ Mar 31   â”‚â‚±3.2kâ”‚âš Over â”‚
â””â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”˜
  â”Œâ”€â”€ Invoice #0042 â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
  â”‚ To: Juan Dela Cruz (B3 L12)     Date: Apr 1, 2026 â”‚
  â”‚ Due: Apr 30, 2026               Status: Sent       â”‚
  â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ â”‚
  â”‚ Description              Qty   Rate     Amount      â”‚
  â”‚ Monthly Dues (Apr 2026)   1    â‚±1,200   â‚±1,200     â”‚
  â”‚ Monthly Dues (Mar 2026)   1    â‚±1,200   â‚±1,200     â”‚
  â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ â”‚
  â”‚                          Subtotal:       â‚±2,400     â”‚
  â”‚                          Discount:          â‚±0      â”‚
  â”‚                          TOTAL:          â‚±2,400     â”‚
  â”‚                                                     â”‚
  â”‚ [ðŸ“§ Email]  [ðŸ“„ PDF]  [ðŸ’³ Record Payment]  [âœ– Void] â”‚
  â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'New invoices + invoice_items tables'
    },
    {
        id: 9, cat: 'Billing & Invoicing', icon: 'table', status: 'done', effort: '-',
        name: 'Monthly Dues Matrix View',
        desc: 'Spreadsheet-style pivot table showing all properties (rows) Ã— all months (columns) with payment status color coding.',
        capabilities: ['Pivot grid: properties as rows, months as columns', 'Color-coded cells: green=paid, yellow=partial, red=unpaid, gray=not yet due', 'Filter by block, standing, year', 'Summary cards (paid/partial/unpaid counts)', 'CSV export', 'Sticky first column (block/lot) & frozen header'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 10, cat: 'Billing & Invoicing', icon: 'cash-stack', status: 'done', effort: '-',
        name: 'Payment Recording (POS)',
        desc: 'Point-of-sale payment recording supporting multiple payment methods with OR number tracking.',
        capabilities: ['Cash, check, GCash, bank transfer, online methods', 'OR/receipt number tracking', 'Payment type categorization (monthly_dues, membership_fee, penalty, etc.)', 'Reconciliation support', 'FIFO application to arrears', 'Analytics panel with doughnut chart + type breakdown', 'CSV export'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 11, cat: 'Billing & Invoicing', icon: 'piggy-bank', status: 'todo', effort: 'Medium',
        name: 'Advance Deposit Ledger',
        complexity: 'Medium',
        desc: 'Track advance payments/deposits from homeowners that can be automatically applied to future monthly dues as they become due.',
        capabilities: ['Record advance deposits with amount and date', 'Auto-apply deposits to new arrears when generated', 'Deposit balance tracking per property', 'Deposit history (applied to which period)', 'Deposit refund processing', 'Dashboard widget showing total deposits held'],
        howTo: 'Create `advance_deposits` table (id, property_id, amount, applied_amount, remaining, source_payment_id, created_at). When cron generates new arrears, check if property has remaining deposit balance â†’ auto-create payment record against the new arrear. Add UI section in property details showing deposit ledger.',
        niceToHave: ['Homeowner portal visibility of deposit balance', 'Email notification when deposit is applied', 'Configurable auto-apply toggle per property'],
        impactedModules: ['Payments', 'Property Details', 'Monthly Dues Generator', 'Portal SOA'],
        businessRules: [
            'Deposits are recorded as payment_type="advance_deposit" in payments table',
            'When new arrear is generated, system checks remaining deposit balance and auto-applies oldest deposit first (FIFO)',
            'Auto-applied payments get a system-generated OR number: DEP-{YYYY}-{seq}',
            'Deposit refunds require superadmin approval',
            'Deposit balance cannot go negative'
        ],
        acceptanceCriteria: [
            'Recording a â‚±5,000 deposit for a property shows â‚±5,000 remaining balance',
            'When monthly dues of â‚±1,200 are generated, deposit auto-applies leaving â‚±3,800',
            'Property details shows deposit ledger with each application record',
            'Refund reduces deposit balance and creates a refund record',
            'SOA reflects deposits as credits'
        ],
        mockup: `â”Œâ”€â”€ Advance Deposits: B3 L12 â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ Total Deposited: â‚±5,000  Applied: â‚±2,400           â”‚
â”‚ Remaining Balance: â‚±2,600                           â”‚
â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ â”‚
â”‚ Date       â”‚ Description           â”‚ Amount â”‚Balance â”‚
â”‚ Jan 15, 26 â”‚ Advance payment       â”‚+â‚±5,000 â”‚â‚±5,000 â”‚
â”‚ Feb 01, 26 â”‚ Applied: Feb 2026 duesâ”‚-â‚±1,200 â”‚â‚±3,800 â”‚
â”‚ Mar 01, 26 â”‚ Applied: Mar 2026 duesâ”‚-â‚±1,200 â”‚â‚±2,600 â”‚
â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'New advance_deposits table; modify cron billing to check deposits'
    },
    {
        id: 12, cat: 'Billing & Invoicing', icon: 'file-earmark-pdf', status: 'done', effort: '-',
        name: 'SOA & PDF Generation',
        desc: 'Statement of Account generation with PDF output, individual and bulk email delivery.',
        capabilities: ['Individual SOA per property', 'Bulk SOA for all delinquent', 'PDF download', 'Email SOA with PDF attachment', 'OR/AR receipt PDF', 'Delinquent notice letter PDF', 'Bulk letter generation with templates', 'Bond refund PDF'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 13, cat: 'Billing & Invoicing', icon: 'basket', status: 'done', effort: '-',
        name: 'Products & Services Catalog',
        desc: 'Maintain a catalog of billable products and services (e.g., sticker fees, ID replacement, amenity fees).',
        capabilities: ['Full CRUD for products/services', 'Name, description, unit price, category', 'Active/inactive toggle', 'Sortable & searchable table'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 14, cat: 'Billing & Invoicing', icon: 'alarm', status: 'done', effort: '-',
        name: 'Automatic Late Penalties',
        desc: 'Configurable penalty engine that automatically adds surcharges to overdue accounts via cron. Supports percentage-based and fixed-amount penalties with grace periods, monthly cap, and admin waiver.',
        capabilities: ['Penalty rules engine with 5 configurable settings', 'Percentage-based or fixed-amount penalties', 'Configurable grace period (days after due date)', 'Auto-run in daily cron after dues generation', 'Penalty cap (max % of total unpaid dues)', 'Admin waive_penalty endpoint with audit log', 'Penalty rows shown distinctly in arrears ledger & SOA', 'Dedup: one penalty row per property per month'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 15, cat: 'Billing & Invoicing', icon: 'percent', status: 'done', effort: '-',
        name: 'Discounts (Early Pay, Special)',
        desc: 'Configurable discount rules (early pay, special/board-approved) applied to payments with full audit trail.',
        capabilities: ['Discount rule CRUD (name, type, value, conditions)', 'Percentage or fixed amount', 'Active/inactive toggle', 'Discount application history', 'Shows in SOA as credit line'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 16, cat: 'Billing & Invoicing', icon: 'envelope-at', status: 'done', effort: '-',
        name: 'Email Reminders (Bulk & Individual)',
        desc: 'Email reminder system for overdue accounts with configurable schedule and SOA attachment.',
        capabilities: ['Individual email with SOA PDF', 'Bulk email to all delinquent (4+ months)', 'Once-per-month per-property dedup', 'Configurable reminder day', 'Background email queue (batched)', 'Email delivery tracking'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 17, cat: 'Billing & Invoicing', icon: 'phone-vibrate', status: 'todo', effort: 'Medium',
        name: 'SMS Reminders',
        complexity: 'Medium',
        desc: 'Send SMS payment reminders to homeowners via 3rd party SMS gateway. Complement email reminders for homeowners without reliable email access.',
        capabilities: ['Individual SMS per property', 'Bulk SMS to delinquent properties', 'Configurable message templates with placeholders', 'Delivery status tracking', 'Monthly de-duplication (like email)', 'SMS credit balance display', 'Opt-out management'],
        howTo: 'Integrate with Semaphore API (PH local, â‚±0.35/SMS) or Twilio. Create `sms_logs` table (id, property_id, phone, message, status, provider_ref, sent_at). Add SMS settings in system settings (API key, sender name). Build send functions with rate limiting. Add SMS button next to existing email buttons.',
        niceToHave: ['Two-way SMS (homeowner can reply)', 'SMS + email combined campaign builder', 'Auto-SMS on payment confirmation', 'WhatsApp/Viber alternative channel'],
        impactedModules: ['Overdue Management', 'Settings', 'Property Details', 'Dashboard'],
        businessRules: [
            'SMS follows same dedup rules as email: max 1 per property per month',
            'Message max length: 160 chars (1 SMS credit); longer messages split and cost more',
            'Phone number must be valid PH mobile format (+639XXXXXXXXX)',
            'Opt-out flag on owner record respected; never send to opted-out numbers',
            'SMS credits tracked; warning when balance < 100 credits'
        ],
        acceptanceCriteria: [
            'Admin can send test SMS to own number from settings',
            'Bulk SMS sends to all delinquent properties with valid phone numbers',
            'SMS log shows delivery status from provider',
            'Homeowner with opt-out flag is skipped during bulk send',
            'Low credit warning appears on dashboard'
        ],
        dep: '3rd Party: Semaphore (â‚±0.35/SMS) or Twilio (~$0.04/SMS)'
    },
    {
        id: 18, cat: 'Billing & Invoicing', icon: 'camera', status: 'done', effort: '-',
        name: 'Payment Proof Approval',
        desc: 'Homeowners upload payment proof images from portal; admin reviews and approves/rejects with one-click payment recording.',
        capabilities: ['Portal: drag-drop image upload (5MB max)', 'Portal: submission history with status badges', 'Admin: review queue with image preview', 'Admin: verify/reject with notes', 'Admin: one-click "Record Payment" from verified proof (auto-fills amount, method, ref)', 'Rate limiting (5 submissions/day)', 'Dark mode support on both ends'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 19, cat: 'Billing & Invoicing', icon: 'flag', status: 'done', effort: '-',
        name: 'Overdue Management (Auto-Flag)',
        desc: 'Automatic delinquency flagging based on 4+ unpaid months rule, with dashboard urgency panel and collection tracking.',
        capabilities: ['Auto-flag properties with 4+ unpaid months', 'Dashboard overdue panel sorted by urgency', 'Bulk delinquent letter generation', 'Email reminder integration', 'Collection history tracking', 'Payment behavior analysis (Excellent/Good/At Risk/Habitual/Chronic)', '24-month payment timeline visualization'],
        impactedModules: [],
        dep: ''
    },
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // FINANCIAL ACCOUNTING
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 20, cat: 'Financial Accounting', icon: 'journal-bookmark', status: 'done', effort: 'Large',
        name: 'Chart of Accounts',
        complexity: 'High',
        desc: 'Foundation of a double-entry accounting system. Define asset, liability, equity, revenue, and expense accounts in a hierarchical structure. This is the prerequisite for all formal financial reports.',
        capabilities: ['Hierarchical account tree (parent â†’ child)', 'Account types: Asset, Liability, Equity, Revenue, Expense', 'Account codes (e.g., 1000-Assets, 2000-Liabilities)', 'Normal balance designation (debit/credit)', 'Active/inactive toggle', 'Opening balance entry', 'Account search and filter'],
        howTo: 'Create `chart_of_accounts` table (id, code, name, type, parent_id, normal_balance, is_active, opening_balance, description). Pre-seed with standard HOA accounts: Operating Fund, Reserve Fund, Dues Receivable, Accounts Payable, Homeowner Equity, Dues Revenue, Expense categories. Build tree view UI with expand/collapse. All existing payments map to "Dues Revenue" (CR) + "Cash/Bank" (DR); expenses map to respective expense account (DR) + "Cash/Bank" (CR).',
        niceToHave: ['Import standard COA template from Philippine condo/HOA standards', 'Account consolidation rules', 'Budget allocation per account'],
        impactedModules: ['All financial modules (Payments, Expenses, Budget, Reports)'],
        businessRules: [
            'Account codes must be unique and follow pattern: 1XXX=Assets, 2XXX=Liabilities, 3XXX=Equity, 4XXX=Revenue, 5XXX=Expenses',
            'Accounts with transactions cannot be deleted, only deactivated',
            'Parent accounts cannot hold direct transactions (only leaf accounts)',
            'Every transaction must balance: total debits = total credits',
            'Opening balances entered during initial setup create balancing entries to Equity'
        ],
        acceptanceCriteria: [
            'System pre-seeds 15-20 standard HOA accounts on first setup',
            'User can add new accounts under any parent category',
            'Account tree displays hierarchy with expand/collapse',
            'Deactivated accounts are hidden from transaction dropdowns',
            'Existing payments/expenses are mappable to chart accounts'
        ],
        mockup: `â”Œâ”€â”€ Chart of Accounts â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ [+ Add Account]  [Import Template]  ðŸ” Search        â”‚
â”œâ”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ Code â”‚ Account Name               â”‚ Type   â”‚ Balance  â”‚
â”œâ”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ 1000 â”‚ â–¼ Assets                   â”‚        â”‚          â”‚
â”‚ 1100 â”‚   â”œ Cash on Hand           â”‚ Asset  â”‚ â‚±45,200  â”‚
â”‚ 1200 â”‚   â”œ Bank - BDO             â”‚ Asset  â”‚ â‚±892,500 â”‚
â”‚ 1300 â”‚   â”” Dues Receivable        â”‚ Asset  â”‚ â‚±234,100 â”‚
â”‚ 2000 â”‚ â–¶ Liabilities              â”‚        â”‚ â‚±12,000  â”‚
â”‚ 3000 â”‚ â–¶ Equity                   â”‚        â”‚ â‚±xxx,xxx â”‚
â”‚ 4000 â”‚ â–¼ Revenue                  â”‚        â”‚          â”‚
â”‚ 4100 â”‚   â”œ HOA Dues Revenue       â”‚Revenue â”‚ â‚±180,000 â”‚
â”‚ 4200 â”‚   â”œ Penalty Revenue        â”‚Revenue â”‚ â‚±3,200   â”‚
â”‚ 4300 â”‚   â”” Facility Rental Income â”‚Revenue â”‚ â‚±8,500   â”‚
â”‚ 5000 â”‚ â–¶ Expenses                 â”‚        â”‚ â‚±95,600  â”‚
â””â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'New chart_of_accounts + journal_entries tables'
    },
    {
        id: 21, cat: 'Financial Accounting', icon: 'arrow-left-right', status: 'done', effort: 'Medium',
        name: 'Fund Transfers',
        complexity: 'Medium',
        desc: 'Transfer funds between accounts (e.g., Operating Fund to Reserve Fund). Creates proper journal entries maintaining double-entry integrity.',
        capabilities: ['Transfer between any two accounts', 'Amount, date, reference, notes', 'Auto-creates journal entry (DR target + CR source)', 'Transfer history log', 'Approval workflow for large amounts'],
        howTo: 'UI modal: select source account, target account, amount, notes. On submit, create a journal entry with two lines. Validate that source has sufficient balance. Add transfer history page.',
        niceToHave: ['Recurring transfers (auto-monthly to reserve fund)', 'Transfer templates for common movements'],
        impactedModules: ['Chart of Accounts (#20)', 'Journal Entries (#22)', 'Transaction History (#23)'],
        businessRules: [
            'Source account must have sufficient balance',
            'Transfers over â‚±50,000 require superadmin approval',
            'Both debit and credit entries created atomically (single transaction)',
            'Transfer creates audit trail with initiator and approver'
        ],
        acceptanceCriteria: [
            'User can transfer â‚±10,000 from Operating Fund to Reserve Fund',
            'Both account balances update correctly after transfer',
            'Journal entry shows matching debit and credit lines',
            'Transfer appears in transaction history for both accounts'
        ],
        dep: 'Requires Chart of Accounts (#20)'
    },
    {
        id: 22, cat: 'Financial Accounting', icon: 'pencil-square', status: 'done', effort: 'Medium',
        name: 'Journal Entries / Adjustments',
        complexity: 'Medium',
        desc: 'Manual journal entries for accounting adjustments, corrections, and non-standard transactions. Maintains the double-entry ledger.',
        capabilities: ['Multi-line journal entries (N debits + N credits)', 'Auto-balance validation (debits must equal credits)', 'Reference number and description', 'Reversing entries', 'Post/unpost workflow', 'Adjusting entries for period-end'],
        howTo: 'Create `journal_entries` table (id, entry_no, date, description, reference, status, created_by) + `journal_lines` table (id, entry_id, account_id, debit, credit, description). Build entry form with dynamic add/remove lines. Validate total debits = total credits before save.',
        niceToHave: ['Template journal entries for recurring adjustments', 'Auto-reversing entries for accruals', 'Batch import from CSV'],
        impactedModules: ['Chart of Accounts (#20)', 'All financial reports'],
        businessRules: [
            'Entry must balance: SUM(debits) = SUM(credits) exactly',
            'Posted entries cannot be edited; only reversed via new entry',
            'Entry numbers auto-increment: JE-{YYYY}-{seq}',
            'Only accounts with is_active=true can be used in entries',
            'Period-end adjustments tagged with is_adjusting=true for report filtering'
        ],
        acceptanceCriteria: [
            'User can create a journal entry with 2+ lines that balances',
            'System refuses to save if debits â‰  credits',
            'Posted entries are immutable; edit creates a reversal',
            'Journal entries update account balances in chart of accounts'
        ],
        dep: 'Requires Chart of Accounts (#20)'
    },
    {
        id: '22b', cat: 'Financial Accounting', icon: 'link-45deg', status: 'done', effort: 'Medium',
        name: 'Auto-Journal Bridge',
        complexity: 'Medium',
        desc: 'Automatically creates journal entries when payments or expenses are saved, edited, deleted, or voided. The critical integration layer connecting existing modules to the double-entry accounting system.',
        capabilities: ['Auto-JE on payment creation (process_payment)', 'Auto-JE on payment edit (save_payment) with old JE reversal', 'Reversing JE on payment deletion', 'Auto-JE on expense creation/edit', 'Reversing JE on expense void', 'Payment method â†’ cash account mapping (cashâ†’1100, bankâ†’1200)', 'Payment type â†’ revenue account mapping', 'Expense category â†’ COA account mapping with fallback'],
        howTo: 'Helper functions in calculations.php: create_auto_journal_entry(), create_reversing_auto_journal_entry(), create_payment_journal_entry(), create_expense_journal_entry(), plus lookup helpers. Hooks added in api.php after each payment/expense save/edit/delete/void.',
        niceToHave: ['Dashboard showing auto-JE creation stats', 'Bulk re-generation for historical data'],
        impactedModules: ['Payments', 'Expenses', 'Journal Entries (#22)', 'Chart of Accounts (#20)'],
        businessRules: [
            'Auto-entries post immediately (status=posted)',
            'entry_type=auto, source_type=payment/expense',
            'Cash method â†’ 1100 Cash on Hand; all others â†’ 1200 Cash in Bank',
            'monthly_duesâ†’4100, membership_feeâ†’4300, penaltyâ†’4200, bondsâ†’2200, otherâ†’4500',
            'Expense category mapped via expense_categories.account_id FK, fallback to 5900',
            'Deletes/voids create reversing entries (swap debitâ†”credit), never hard-delete JEs',
            'JE creation is non-critical â€” failures logged but do not block the original operation'
        ],
        acceptanceCriteria: [
            'Processing a payment auto-creates a balanced JE with correct accounts',
            'Editing a payment reverses old JE and creates new one',
            'Deleting a payment creates a reversing JE',
            'Creating an expense auto-creates a balanced JE',
            'Voiding an expense creates a reversing JE',
            'All auto-JEs have entry_type=auto and status=posted'
        ],
        dep: 'Requires Journal Entries (#22) and Chart of Accounts (#20)'
    },
    {
        id: 23, cat: 'Financial Accounting', icon: 'clock-history', status: 'done', effort: 'Medium',
        name: 'Transaction History (Unified Ledger)',
        complexity: 'Medium',
        desc: 'Unified view of all financial transactions across the system â€” payments received, expenses paid, journal entries, transfers â€” all in one searchable, filterable timeline.',
        capabilities: ['Unified timeline of all transactions', 'Filter by account, date range, type, amount', 'Running balance per account', 'Drill-down to source document (payment, expense, journal)', 'Export to CSV/PDF', 'Period summary totals'],
        howTo: 'Query journal_lines joined with journal_entries, ordered by date. Each payment/expense creates automatic journal entries. Display as ledger table with running balance. Add account selector dropdown to filter to specific account.',
        niceToHave: ['General ledger PDF export for auditors', 'Trial balance auto-generation', 'Year-end closing entries wizard'],
        impactedModules: ['Chart of Accounts (#20)', 'Journal Entries (#22)', 'Payments', 'Expenses'],
        businessRules: [
            'Every payment recorded auto-creates a journal entry: DR Cash, CR Dues Revenue',
            'Every expense recorded auto-creates a journal entry: DR Expense Account, CR Cash',
            'Running balance calculated chronologically per account',
            'Date range defaults to current fiscal year'
        ],
        acceptanceCriteria: [
            'Selecting "Cash on Hand" account shows all debits/credits with running balance',
            'Clicking a transaction row opens the source document (payment receipt, expense, etc.)',
            'Date range filter correctly limits results',
            'Export produces accurate CSV matching on-screen data'
        ],
        dep: 'Requires Chart of Accounts (#20) + Journal Entries (#22)'
    },
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // FINANCIAL REPORTS
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 24, cat: 'Financial Reports', icon: 'graph-up', status: 'done', effort: 'Medium',
        name: 'Profit & Loss Statement',
        complexity: 'Medium',
        desc: 'Income statement showing revenue vs expenses for a selected period. Essential for board meetings and annual audits.',
        capabilities: ['Revenue breakdown (dues, penalties, facility income, etc.)', 'Expense breakdown by category', 'Net income/loss calculation', 'Period comparison (this month vs last month, YTD vs prior YTD)', 'PDF export for board presentations', 'Drill-down to transaction details'],
        howTo: 'If Chart of Accounts exists: aggregate journal lines for Revenue (type=4XXX) and Expense (type=5XXX) accounts by period. Without COA: query payments table for revenue, expenses table for costs. Calculate net = revenue - expenses. Display in standard P&L format.',
        niceToHave: ['Budget vs actual column', 'Percentage of revenue column', 'Multi-period trend chart'],
        impactedModules: ['Chart of Accounts (#20)', 'Payments', 'Expenses', 'Budget'],
        businessRules: [
            'Revenue = all payment amounts within period (excluding refunds)',
            'Expenses = all non-voided expense amounts within period',
            'Net Income = Revenue - Expenses',
            'Period options: Monthly, Quarterly, Annual, Custom range',
            'Comparison period auto-calculates (same period prior year)'
        ],
        acceptanceCriteria: [
            'Report shows accurate revenue total matching payment records',
            'Expenses match expense tracking module totals',
            'Net income formula is correct (Revenue - Expenses)',
            'PDF export is formatted for A4/Letter with HOA branding',
            'Comparison columns show delta and percentage change'
        ],
        mockup: `â”Œâ”€â”€ Profit & Loss: Januaryâ€“March 2026 â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚                          This Period   Prior Period   â”‚
â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€  â”‚
â”‚ REVENUE                                              â”‚
â”‚   HOA Dues Collected      â‚±540,000     â‚±510,000      â”‚
â”‚   Penalty Income            â‚±8,400       â‚±6,200      â”‚
â”‚   Facility Rental          â‚±12,000       â‚±9,500      â”‚
â”‚   Other Income              â‚±2,100       â‚±1,800      â”‚
â”‚ Total Revenue             â‚±562,500     â‚±527,500      â”‚
â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€  â”‚
â”‚ EXPENSES                                             â”‚
â”‚   Security Services       â‚±120,000     â‚±120,000      â”‚
â”‚   Utilities                â‚±45,000      â‚±42,000      â”‚
â”‚   Maintenance              â‚±38,000      â‚±35,000      â”‚
â”‚   Admin & Office           â‚±15,000      â‚±14,500      â”‚
â”‚   Other Expenses            â‚±8,000       â‚±7,200      â”‚
â”‚ Total Expenses            â‚±226,000     â‚±218,700      â”‚
â”‚ â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•  â”‚
â”‚ NET INCOME                â‚±336,500     â‚±308,800      â”‚
â”‚                          (+â‚±27,700 / +8.97%)         â”‚
â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'Best with Chart of Accounts (#20); can work without'
    },
    {
        id: 25, cat: 'Financial Reports', icon: 'clipboard-data', status: 'done', effort: 'Medium',
        name: 'Balance Sheet',
        complexity: 'Medium',
        desc: 'Point-in-time snapshot of HOA\'s financial position: what it owns (assets), owes (liabilities), and homeowner equity.',
        capabilities: ['Assets: cash, bank balances, dues receivable', 'Liabilities: accounts payable, deposits held', 'Equity: accumulated surplus/deficit', 'As-of-date selector', 'PDF export', 'Compare two dates side-by-side'],
        howTo: 'Aggregate chart_of_accounts balances by type (Assets, Liabilities, Equity) as of selected date. Verify Assets = Liabilities + Equity. Display in standard balance sheet format.',
        niceToHave: ['Automated reconciliation check (A = L + E)', 'Trend chart of net position over time'],
        impactedModules: ['Chart of Accounts (#20)'],
        businessRules: [
            'Assets = Liabilities + Equity (must always balance)',
            'Dues Receivable = total outstanding arrears across all properties',
            'Cash/Bank = opening balance + all DR entries - all CR entries to cash accounts',
            'Equity = opening equity + current year net income'
        ],
        acceptanceCriteria: [
            'Balance sheet balances (Assets = Liabilities + Equity)',
            'Dues Receivable matches sum of unpaid arrears',
            'PDF export formatted for auditor presentation',
            'Date comparison shows changes between two dates'
        ],
        dep: 'Requires Chart of Accounts (#20)'
    },
    {
        id: 26, cat: 'Financial Reports', icon: 'water', status: 'done', effort: 'Medium',
        name: 'Cash Flow Statement',
        complexity: 'Medium',
        desc: 'Track cash inflows and outflows categorized by operating, investing, and financing activities.',
        capabilities: ['Operating activities: dues collected, expenses paid', 'Investing activities: equipment purchases', 'Financing activities: deposits, refunds', 'Period selector', 'Net cash flow calculation', 'PDF export'],
        howTo: 'Classify all cash transactions (payments in, expenses out) into three categories. Calculate net flow per category and overall. Display in standard cash flow format.',
        niceToHave: ['Monthly cash flow trend chart', 'Cash flow projection (next 3 months)'],
        impactedModules: ['Chart of Accounts (#20)', 'Payments', 'Expenses'],
        businessRules: [
            'Operating: dues collected (+), operating expenses (-)',
            'Investing: capital equipment purchases (-)',
            'Financing: deposits received (+), refunds paid (-)',
            'Net change in cash should reconcile with bank balance movement'
        ],
        acceptanceCriteria: [
            'Cash flow categories correctly classify all transactions',
            'Net cash change matches actual bank balance movement',
            'PDF export follows standard cash flow statement format'
        ],
        dep: 'Requires Chart of Accounts (#20)'
    },
    {
        id: 27, cat: 'Financial Reports', icon: 'hourglass-split', status: 'done', effort: 'Medium',
        name: 'Aging Report (30/60/90/120+ Day)',
        complexity: 'Medium',
        desc: 'Accounts receivable aging report showing overdue amounts bucketed by age. Critical for collections prioritization and board reporting.',
        capabilities: ['Age buckets: Current, 30 days, 60 days, 90 days, 120+ days', 'Per-property breakdown', 'Summary totals per bucket', 'Sort by total due or oldest unpaid', 'Export to PDF/Excel', 'Drill-down to property details'],
        howTo: 'Query arrears table, calculate days since each arrear\'s billing period end date. Bucket unpaid amounts into age groups. Group by property. Display as table with columns per age bucket.',
        niceToHave: ['Pie chart of aging distribution', 'Aging trend over last 6 months', 'Auto-email aging report to board on schedule'],
        impactedModules: ['Arrears', 'Properties', 'Overdue Management'],
        businessRules: [
            'Aging calculated from arrear billing_period end date to today',
            'Current = 0-30 days, 30-day = 31-60 days, etc.',
            'Only unpaid and partial arrears included',
            'Voided/waived/cancelled arrears excluded',
            'Properties with zero balance excluded from report'
        ],
        acceptanceCriteria: [
            'Report shows correct age bucket for each unpaid arrear',
            'Total per column matches sum of individual amounts',
            'Clicking a property row navigates to property details',
            'PDF export is formatted for board presentation (landscape)',
            'Export to Excel preserves column structure'
        ],
        mockup: `â”Œâ”€â”€ Accounts Receivable Aging â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ As of: April 6, 2026                    [Export PDF] [Excel]     â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ Property â”‚ Current â”‚ 30 Days â”‚ 60 Days â”‚ 90 Days â”‚ 120+ Days     â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ B2 L05   â”‚    -    â”‚    -    â”‚    -    â”‚  â‚±1,200 â”‚ â‚±3,600        â”‚
â”‚ B3 L08   â”‚    -    â”‚  â‚±1,200â”‚    -    â”‚    -    â”‚ â‚±2,400        â”‚
â”‚ B5 L22   â”‚  â‚±1,200â”‚    -    â”‚  â‚±1,200â”‚    -    â”‚    -          â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ TOTAL    â”‚  â‚±1,200â”‚  â‚±1,200â”‚  â‚±1,200â”‚  â‚±1,200â”‚ â‚±6,000        â”‚
â”‚ % of AR  â”‚   11%  â”‚   11%  â”‚   11%  â”‚   11%  â”‚   56%         â”‚
â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜
  âš  56% of receivables are 120+ days â€” collections action needed`,
        dep: 'Queries existing arrears + payments tables'
    },
    {
        id: 28, cat: 'Financial Reports', icon: 'file-earmark-text', status: 'done', effort: '-',
        name: 'Statement of Account (SOA)',
        desc: 'Per-property statement showing previous balance, current charges, payments received, and total due.',
        capabilities: ['Individual SOA per property', 'Bulk SOA generation for all delinquent', 'PDF download', 'Email with PDF attachment', 'Configurable billing period logic (1stâ€“17th / 18thâ€“31st)', 'Payment window tracking'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 29, cat: 'Financial Reports', icon: 'bar-chart-line', status: 'done', effort: 'Small',
        name: 'Monthly Income Report',
        complexity: 'Low',
        desc: 'Month-by-month revenue summary with chart visualization. Shows collections trend and target vs actual comparison.',
        capabilities: ['Revenue by month (bar/line chart)', 'Payment type breakdown per month', 'Year-over-year comparison', 'Target vs actual line', 'Export to PDF'],
        howTo: 'Query: SELECT MONTH(payment_date), SUM(amount) FROM payments WHERE YEAR=? GROUP BY MONTH. Display as Chart.js bar chart + summary table. Add year selector.',
        niceToHave: ['Forecast line based on historical trend', 'Email monthly report to board automatically'],
        impactedModules: ['Payments', 'Dashboard'],
        businessRules: [
            'Only non-voided, non-refunded payments included',
            'Month boundaries: 1st to last day of calendar month',
            'Payment types shown as stacked bars (monthly_dues, membership, penalty, etc.)'
        ],
        acceptanceCriteria: [
            'Chart shows 12 months for selected year',
            'Each bar total matches SUM(payments) for that month',
            'Year selector correctly switches data',
            'PDF export includes chart image and data table'
        ],
        dep: 'Queries existing payments table'
    },
    {
        id: 30, cat: 'Financial Reports', icon: 'calendar-day', status: 'done', effort: 'Small',
        name: 'Daily Collections Report',
        complexity: 'Low',
        desc: 'Day-by-day collection report showing who paid, how much, and payment method. Used by cashiers for daily reconciliation.',
        capabilities: ['Date picker (default: today)', 'Table: payee, property, amount, method, OR#, cashier', 'Summary: total by payment method', 'Print-optimized layout', 'Date range option for multi-day view'],
        howTo: 'Query payments WHERE payment_date = selected_date. Group by payment_method for summary. Display as printable table.',
        niceToHave: ['Calendar heat map showing daily collection amounts', 'Cashier shift breakdown'],
        impactedModules: ['Payments'],
        businessRules: [
            'Report includes all payment types recorded on the selected date',
            'Voided payments shown separately (strikethrough)',
            'Summary section breaks down by payment method (cash, check, GCash, etc.)'
        ],
        acceptanceCriteria: [
            'Selecting today shows all payments recorded today',
            'Total matches SUM of all listed payments',
            'Payment method summary is accurate',
            'Print layout fits on A4 page with proper formatting'
        ],
        dep: 'Queries existing payments table'
    },
    {
        id: 31, cat: 'Financial Reports', icon: 'wallet2', status: 'done', effort: 'Small',
        name: 'Daily Expenses Report',
        complexity: 'Low',
        desc: 'Daily expense summary for tracking outflows, receipts, and vendor payments.',
        capabilities: ['Date-based expense listing', 'Category breakdown', 'Receipt image viewing', 'Voided expense highlighting', 'Print-optimized layout'],
        howTo: 'Query expenses WHERE expense_date = selected_date. Group by category for summary. Show receipt thumbnails.',
        niceToHave: ['Expense approval workflow before recording', 'Vendor-wise expense summary'],
        impactedModules: ['Expenses'],
        businessRules: [
            'Voided expenses shown but excluded from totals',
            'Categories match active lookup values for expense types',
            'Date range defaults to current day'
        ],
        acceptanceCriteria: [
            'Report shows all expenses for selected date',
            'Category totals are accurate',
            'Print layout is clean and fits A4 page'
        ],
        dep: 'Queries existing expenses table'
    },
    {
        id: 32, cat: 'Financial Reports', icon: 'person-lines-fill', status: 'done', effort: '-',
        name: 'User Activities Audit',
        desc: 'Comprehensive audit trail with 7-tab audit center: dashboard, collections, expenses, budget variance, reconciliation, delinquency analysis, and saved reports.',
        capabilities: ['Audit dashboard with KPIs & charts', 'Collections audit', 'Expenses audit', 'Budget variance analysis', 'Payment reconciliation', 'Delinquency analysis', 'Saved reports with report builder', 'Full system audit log viewer'],
        impactedModules: [],
        dep: ''
    },
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // EXPENSE MANAGEMENT
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 33, cat: 'Expense Management', icon: 'receipt-cutoff', status: 'done', effort: '-',
        name: 'Expense Tracking',
        desc: 'Full expense recording with receipt uploads, categorization, void support, and AI insights.',
        capabilities: ['Full CRUD', 'Category, vendor, amount, date', 'Receipt image upload', 'Void with reason', 'Month/year/category filters', 'CSV export', 'AI insights panel'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 34, cat: 'Expense Management', icon: 'tags', status: 'done', effort: '-',
        name: 'Expense Categories (Lookup Manager)',
        desc: 'Centralized category management for expenses and other dropdowns via the lookup manager.',
        capabilities: ['Add/edit/delete categories', 'Reorder categories', 'Seed default categories', 'Used across expenses, payments, fines, violations'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 35, cat: 'Expense Management', icon: 'building-gear', status: 'todo', effort: 'Medium',
        name: 'Supplier / Vendor Management',
        complexity: 'Medium',
        desc: 'Maintain a registry of suppliers and vendors, link them to expenses, and track spending per vendor.',
        capabilities: ['Supplier CRUD (name, contact, TIN, address, category)', 'Link suppliers to expense records', 'Vendor spending summary & history', 'Active/inactive toggle', 'Searchable directory'],
        howTo: 'Create `suppliers` table (id, name, contact_person, phone, email, address, tin, category, is_active, notes, created_at). Add supplier_id foreign key to expenses table. Build supplier list page + link dropdown in expense form.',
        niceToHave: ['Vendor rating system', 'Purchase order generation', 'Contract tracking with expiry alerts', 'Vendor payment terms (NET 30, etc.)'],
        impactedModules: ['Expenses', 'Budget'],
        businessRules: [
            'Suppliers with linked expenses cannot be deleted; only deactivated',
            'TIN format validation: XXX-XXX-XXX-XXX',
            'Supplier categories match expense categories where applicable',
            'Deactivated suppliers hidden from expense dropdowns'
        ],
        acceptanceCriteria: [
            'User can add a new supplier with all contact details',
            'Expense form shows supplier dropdown (active suppliers only)',
            'Supplier detail page shows spending history and total amount',
            'Deactivated supplier is hidden from new expense form',
            'Report shows top vendors by spending amount'
        ],
        mockup: `â”Œâ”€â”€ Supplier Directory â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ [+ Add Supplier]  ðŸ” Search...                       â”‚
â”œâ”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ #   â”‚ Supplier Name      â”‚ Category   â”‚ Total Spent  â”‚
â”œâ”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚  1  â”‚ ABC Security Svcs  â”‚ Security   â”‚ â‚±360,000     â”‚
â”‚  2  â”‚ Manila Water Co.   â”‚ Utilities  â”‚ â‚±135,000     â”‚
â”‚  3  â”‚ Green Thumb Lands. â”‚ Maintenanceâ”‚ â‚±78,000      â”‚
â”‚  4  â”‚ Office Depot PH    â”‚ Supplies   â”‚ â‚±12,500      â”‚
â””â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'New suppliers table; add supplier_id to expenses'
    },
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // COMMUNITY & SECURITY
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 36, cat: 'Community & Security', icon: 'megaphone', status: 'done', effort: '-',
        name: 'Announcements',
        desc: 'Rich text announcements with TinyMCE editor, email distribution, pin/recall functionality.',
        capabilities: ['Rich text editor (TinyMCE)', 'Email to all homeowners', 'Pin important announcements', 'Recall/archive', 'Import from officer portal', 'Portal + officer portal visibility', 'Firestore real-time sync to portal'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 37, cat: 'Community & Security', icon: 'chat-left-text', status: 'done', effort: 'Medium',
        name: 'Concerns / Help Desk (Ticketing System)',
        complexity: 'Medium',
        desc: 'Homeowner concern/complaint management with ticket tracking, priority levels, assignment, SLA tracking, and resolution workflow.',
        capabilities: ['Submit concerns from portal or admin', 'Ticket number auto-generation', 'Categories: billing, maintenance, security, noise, parking, other', 'Priority: low, medium, high, urgent', 'Assign to staff member', 'Status workflow: New â†’ In Progress â†’ Resolved â†’ Closed', 'Internal notes (staff only)', 'Timeline / activity log per ticket', 'Photo attachments', 'Email notifications on status change'],
        howTo: 'Create `concerns` table (id, ticket_no, property_id, category, subject, description, priority, status, assigned_to, resolved_at, created_at) + `concern_notes` table (id, concern_id, user_id, note, is_internal, created_at). Build admin page with kanban-style or table view. Add portal submission form. Create email notification triggers.',
        niceToHave: ['Kanban board view (drag tickets between status columns)', 'SLA timer with escalation alerts', 'Customer satisfaction rating after resolution', 'FAQ/knowledge base linked to common concerns', 'Automated response for common categories'],
        impactedModules: ['Portal', 'Communications', 'Dashboard (concern count widget)'],
        businessRules: [
            'Ticket format: TKT-{YYYY}-{4-digit sequence}',
            'Urgent tickets trigger immediate email to assigned staff + admin',
            'SLA targets: Urgent=4hrs, High=24hrs, Medium=72hrs, Low=7days',
            'Only admin/superadmin can change priority after creation',
            'Homeowner sees status + public notes only; internal notes are staff-visible',
            'Auto-close tickets after 7 days of "Resolved" with no homeowner response'
        ],
        acceptanceCriteria: [
            'Homeowner can submit a concern from portal with category and description',
            'Admin sees concern in queue and can assign to staff',
            'Staff can update status and add notes',
            'Homeowner receives email when status changes',
            'Ticket history shows complete timeline of actions',
            'Dashboard shows open concern count'
        ],
        mockup: `â”Œâ”€â”€ Concerns Management â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ [+ New Concern]  Filter: [All â–¼] [All Priority â–¼]   â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ Ticket#    â”‚ Subject  â”‚Priorityâ”‚ Status â”‚ Assigned   â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ TKT-2026-  â”‚ Street   â”‚ ðŸ”´ Highâ”‚ In     â”‚ Juan       â”‚
â”‚  0045      â”‚ light outâ”‚        â”‚Progressâ”‚ (Maint.)   â”‚
â”‚ TKT-2026-  â”‚ Noisy    â”‚ ðŸŸ¡ Med â”‚ New    â”‚ Unassigned â”‚
â”‚  0044      â”‚ neighbor â”‚        â”‚        â”‚            â”‚
â”‚ TKT-2026-  â”‚ Billing  â”‚ ðŸŸ¢ Low â”‚Resolvedâ”‚ Maria      â”‚
â”‚  0043      â”‚ question â”‚        â”‚        â”‚ (Admin)    â”‚
â”œâ”€â”€ Ticket Detail â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ TKT-2026-0045: Street light out on Block 3           â”‚
â”‚ Submitted by: B3 L12 â€” Apr 3, 2026                  â”‚
â”‚ Priority: High  Assigned: Juan (Maintenance)         â”‚
â”‚ Status: In Progress â± SLA: 18h remaining             â”‚
â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ â”‚
â”‚ Timeline:                                            â”‚
â”‚ Apr 3 09:00 â€” Created by homeowner                   â”‚
â”‚ Apr 3 09:15 â€” Assigned to Juan by Admin              â”‚
â”‚ Apr 3 10:30 â€” (Internal) Checked; bulb needs replace â”‚
â”‚ Apr 3 14:00 â€” Status â†’ In Progress                   â”‚
â”‚                                                      â”‚
â”‚ [Add Note]  [Change Status â–¼]  [Reassign]            â”‚
â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'New concerns + concern_notes tables'
    },
    {
        id: 38, cat: 'Community & Security', icon: 'mic', status: 'todo', effort: 'Large',
        name: 'HOA Meeting Minutes (AI Transcription)',
        complexity: 'High',
        desc: 'Upload audio recordings of HOA meetings; AI transcribes and summarizes them. Replaces manual minute-taking.',
        capabilities: ['Audio file upload (MP3/WAV/M4A)', 'AI speech-to-text transcription', 'Auto-generated meeting summary (key points, decisions, action items)', 'Editable transcript', 'Attendee tracking', 'Searchable archive of all meetings', 'PDF export of minutes'],
        howTo: 'Create `meetings` table (id, title, date, attendees_json, audio_path, transcript, summary, action_items_json, status, created_at). Use OpenAI Whisper API (or AssemblyAI) for transcription. After transcript, use GPT to extract summary + action items. Build meeting list page + detail view with editor.',
        niceToHave: ['Speaker diarization (who said what)', 'Action item assignment and tracking', 'Auto-email minutes to all homeowners', 'Calendar integration for scheduled meetings', 'Live transcription during meeting'],
        impactedModules: ['Documents (meeting minutes stored as documents)'],
        businessRules: [
            'Audio files max 500MB (2-hour meeting â‰ˆ 60MB MP3)',
            'Transcription typically takes 1-2 minutes per hour of audio',
            'Cost estimate: â‚±0.30/minute of audio (OpenAI Whisper)',
            'Transcript must be reviewed and approved before publishing',
            'Only admin/superadmin can upload and approve transcripts'
        ],
        acceptanceCriteria: [
            'Admin can upload an MP3/WAV file and receive transcript within 5 minutes',
            'Auto-generated summary correctly identifies key decisions and action items',
            'Transcript is editable for corrections',
            'Meeting minutes exportable as formatted PDF with attendee list',
            'Searchable by keyword across all past meeting transcripts'
        ],
        dep: '3rd Party: OpenAI Whisper ($0.006/min â‰ˆ â‚±0.35/min) or AssemblyAI'
    },
    {
        id: 39, cat: 'Community & Security', icon: 'qr-code', status: 'done', effort: '-',
        name: 'Gate Pass System (QR Codes)',
        complexity: 'High',
        desc: 'Live QR gate pass flow for visitors, service providers, and delivery personnel with guard-side scan validation and audit logging.',
        capabilities: ['QR code generation per visitor', 'Homeowner generates pass from portal', 'Admin generates pass for events/workers', 'QR encodes: visitor name, property, valid dates, pass type', 'Pass types: visitor, delivery, contractor, event', 'Expiration enforcement (date/time range)', 'Revocable (homeowner can cancel)', 'Printable gate pass with QR code', 'Guard scanner validates QR at gate'],
        howTo: 'Create `gate_passes` table (id, property_id, visitor_name, pass_type, valid_from, valid_until, qr_token, scanned_at, status, created_by). Generate unique QR token per pass. Encode token in QR image (use qrcode.js library â€” free). Guard app gets scanner page using HTML5 camera + ZXing.js decoder. On scan: validate token against DB, check expiry & status, return result.',
        niceToHave: ['Bulk pass generation for events (e.g., 50 passes for AGM)', 'Pass usage limit (e.g., single-entry vs multi-entry)', 'SMS/email pass to visitor directly', 'Repeat visitor shortlist', 'Vehicle plate pre-registration on pass'],
        impactedModules: ['Portal (visitors page)', 'Guard App', 'Guard Admin'],
        businessRules: [
            'QR token: UUID v4 (32 hex chars) â€” not guessable',
            'Pass valid only within valid_from to valid_until range',
            'Status flow: active â†’ scanned â†’ expired | cancelled',
            'Maximum 5 active passes per property at a time (configurable)',
            'Guard scan shows: visitor name, property, pass validity, homeowner phone',
            'Expired passes auto-flagged; periodic cleanup after 30 days'
        ],
        acceptanceCriteria: [
            'Homeowner creates a pass for "Juan Visitor" valid Apr 10 â†’ Apr 10',
            'QR code is generated and shown; printable as A5 card',
            'Guard scans QR at gate â†’ sees "VALID: Juan Visitor for B3 L12"',
            'Scanning an expired pass shows "EXPIRED" with red warning',
            'Cancelled pass shows "CANCELLED" on scan',
            'Portal shows list of active/past passes with status'
        ],
        mockup: `â”Œâ”€â”€ Gate Pass â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”    â”Œâ”€â”€ Guard Scanner â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ La Belle HOA Gate Pass   â”‚    â”‚                           â”‚
â”‚ â”Œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”              â”‚    â”‚   â”Œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”   â”‚
â”‚ â”‚ â–“â–“â–“â–“â–“â–“â–“ â”‚ Visitor Pass â”‚    â”‚   â”‚                   â”‚   â”‚
â”‚ â”‚ â–“ QR  â–“ â”‚              â”‚    â”‚   â”‚   ðŸ“· Camera Feed   â”‚   â”‚
â”‚ â”‚ â–“â–“â–“â–“â–“â–“â–“ â”‚              â”‚    â”‚   â”‚   [scanning...]    â”‚   â”‚
â”‚ â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜              â”‚    â”‚   â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜   â”‚
â”‚ Name: Juan Visitor       â”‚    â”‚                           â”‚
â”‚ Visiting: B3 L12         â”‚    â”‚   âœ… VALID PASS           â”‚
â”‚ Host: Maria Santos       â”‚    â”‚   Name: Juan Visitor      â”‚
â”‚ Valid: Apr 10, 2026      â”‚    â”‚   Property: B3 L12        â”‚
â”‚ Type: Visitor             â”‚    â”‚   Host: Maria Santos     â”‚
â”‚ Pass#: GP-2026-0089      â”‚    â”‚   Valid until: 11:59 PM   â”‚
â”‚                          â”‚    â”‚   [âœ“ Allow Entry]         â”‚
â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜    â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'QR generation (qrcode.js â€” free), scanner (ZXing.js â€” free)'
    },
    {
        id: 40, cat: 'Community & Security', icon: 'hammer', status: 'done', effort: '-',
        name: 'Construction Bond Approval Process',
        complexity: 'High',
        desc: 'Live end-to-end construction permit workflow with document review, neighbor consent, payment checkpoints, worker permits, QR gate passes, inspections, and bond release tracking.',
        capabilities: [
            'Permit application form (type, description, contractor, start/end date, worker list)',
            'Document upload: construction plans, contractor license, insurance, bonds',
            'Approval workflow: Submitted â†’ Under Review â†’ President Approved / Rejected â†’ Bond Collected â†’ In Progress â†’ Inspection â†’ Completed',
            'President-only approval gate (permission-based, not hardcoded)',
            'Construction bond/deposit collection and refund tracking',
            'Auto-generate individual Workers Permits (PDF) upon approval â€” one per listed worker',
            'Auto-generate Construction Gate Passes (QR-coded) for each worker',
            'Gate pass validation endpoint for guard portal scanner',
            'Pass expiration tied to permit end date',
            'Inspection scheduling and sign-off',
            'Email notifications to homeowner on every status change',
            'Admin dashboard: active permits, pending approvals, expiring soon',
            'Portal: homeowner can submit application, upload docs, track status, view permits'
        ],
        howTo: 'Create `construction_permits` table (id, property_id, type, description, contractor_name, contractor_license, start_date, end_date, bond_amount, bond_status, status, submitted_by, reviewed_by, approved_at, notes, created_at). Create `construction_workers` table (id, permit_id, worker_name, id_number, role, permit_pdf_path, gate_pass_code, gate_pass_expires). Create `construction_documents` table (id, permit_id, doc_type, file_path, uploaded_by, uploaded_at). Add portal submission form with multi-file upload. President approval endpoint checks permission. On approval â†’ loop workers list â†’ generate PDF permit per worker + QR gate pass code. Guard portal validates gate pass QR via API.',
        niceToHave: ['Photo progress documentation per inspection', 'Auto-generate violation if work extends past end_date', 'Contractor blacklist/rating system', 'Neighbor notification of upcoming construction', 'Worker attendance tracking via gate pass scans', 'Auto-revoke passes on permit cancellation'],
        impactedModules: ['Portal', 'Guard Portal', 'Bond Refunds', 'Violations', 'Documents', 'Gate Pass System (#39)'],
        businessRules: [
            'Permit types: renovation, new_construction, painting, landscaping, demolition, other',
            'Required uploads: construction plan, contractor business permit, at minimum',
            'Bond/deposit required before work can begin (amount set by admin per type)',
            'Only users with construction_approve permission can approve (typically President)',
            'Workers permit PDF includes: worker name, ID, role, permit #, valid dates, property address, QR code',
            'Gate pass QR contains unique code validated by guard scanner endpoint',
            'Gate passes expire automatically on permit end_date',
            'Maximum construction period: 90 days (extendable with re-approval)',
            'Construction hours: 8 AM â€“ 5 PM weekdays only (configurable in settings)',
            'Bond refunded after final inspection sign-off and clean-up verification',
            'Only one active construction permit per property at a time',
            'Cancelled permit revokes all associated gate passes immediately'
        ],
        acceptanceCriteria: [
            'Homeowner submits application from portal with required documents',
            'President receives notification and can approve/reject with notes',
            'Approved permit auto-generates Workers Permit PDFs for each worker',
            'Each worker gets a unique QR-coded gate pass',
            'Guard scans QR â†’ sees worker name, property, valid dates, and permit status',
            'Expired or cancelled passes show DENIED on scan',
            'Bond collection and refund tracked end-to-end',
            'Status changes trigger email to homeowner',
            'Admin dashboard shows pending/active/completed permits'
        ],
        mockup: `â”Œâ”€â”€ Construction Bond Approval â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ PENDING APPROVAL (3)  ACTIVE (5)  COMPLETED (12)    â”‚
â”œâ”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ ID   â”‚ Property â”‚ Type     â”‚ Contractor â”‚ Status    â”‚
â”‚ CP-01â”‚ B3-L12   â”‚ Renov.   â”‚ JD Buildersâ”‚ â³Review  â”‚
â”‚ CP-02â”‚ B1-L05   â”‚ Paint    â”‚ ColorPro   â”‚ âœ…Active  â”‚
â””â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜
  â”Œâ”€â”€ Permit CP-01 â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
  â”‚ Property: B3 L12 (Juan Dela Cruz)                  â”‚
  â”‚ Type: Renovation  â”‚ Bond: â‚±10,000 (Pending)        â”‚
  â”‚ Period: Apr 15 â€“ Jul 13, 2026                      â”‚
  â”‚ Contractor: JD Builders (Lic# 12345)               â”‚
  â”‚ Documents: âœ…Plan.pdf  âœ…License.pdf  âœ…Insurance   â”‚
  â”‚ Workers (3):                                       â”‚
  â”‚   Pedro Santos â€” Foreman   [ðŸ“„Permit] [ðŸŽ«Pass]    â”‚
  â”‚   Maria Garcia â€” Mason     [ðŸ“„Permit] [ðŸŽ«Pass]    â”‚
  â”‚   Jose Reyes  â€” Electrician[ðŸ“„Permit] [ðŸŽ«Pass]    â”‚
  â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€  â”‚
  â”‚ [âœ… Approve (President)]  [âŒ Reject]  [ðŸ“§ Email]  â”‚
  â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'New construction_permits + construction_workers + construction_documents tables; TCPDF for permit/pass generation'
    },
    {
        id: 41, cat: 'Community & Security', icon: 'folder', status: 'done', effort: '-',
        name: 'Document Management',
        desc: 'File upload, storage, and sharing system for HOA documents.',
        capabilities: ['File upload with categories', 'Download/preview', 'Portal visibility for homeowners', 'Admin CRUD'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 42, cat: 'Community & Security', icon: 'shield-lock', status: 'done', effort: '-',
        name: 'Guard Portal & Admin',
        desc: '8-tab guard management center: guard accounts, vehicle logs, visitors, incidents, warnings, shift notes, watchlist, and messaging.',
        capabilities: ['Guard account CRUD with OTP', 'Vehicle entry/exit logging', 'Visitor registration & check-in/out', 'Incident reporting (low/med/high severity)', '3-level delinquent warning system', 'Shift notes handover', 'Watchlist (banned persons)', 'Guard-to-guard messaging', 'Guard-homeowner messaging via HOAPORTAL', 'Sticker/plate lookup with standing check'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 43, cat: 'Community & Security', icon: 'upc-scan', status: 'todo', effort: 'Medium',
        name: 'Mobile Gate Scanner App',
        complexity: 'Medium',
        desc: 'Mobile-first web scanner for guards to scan QR gate passes and car sticker QR codes using phone camera.',
        capabilities: ['HTML5 camera access', 'QR code scanning (ZXing.js)', 'Instant validation response (valid/invalid/expired)', 'Vehicle plate recognition (QR on sticker)', 'Offline fallback with sync-when-online', 'Scan history log'],
        howTo: 'Build dedicated mobile-optimized page in guard portal. Use navigator.mediaDevices.getUserMedia for camera. Decode QR via ZXing-js library. On decode â†’ API call to validate_gate_pass endpoint. Display result with large green/red indicator. Log scan to gate_pass_scans table.',
        niceToHave: ['NFC tag support for stickers', 'Auto-log vehicle entry on successful scan', 'Scan analytics dashboard (peak hours, rejection rate)'],
        impactedModules: ['Guard Portal', 'Gate Pass System (#39)'],
        businessRules: [
            'Scanner must work on mobile browsers (Chrome/Safari)',
            'HTTPS required for camera access',
            'Scan validation timeout: 3 seconds max',
            'Failed scans logged for security review',
            'Flash/torch control for night scanning'
        ],
        acceptanceCriteria: [
            'Guard opens scanner on mobile phone',
            'Camera activates and detects QR code within 2 seconds',
            'Valid pass shows green "ALLOW ENTRY" with visitor details',
            'Invalid/expired pass shows red "DENY ENTRY" with reason',
            'Scan is logged with timestamp and guard identity'
        ],
        dep: 'HTML5 Camera API + ZXing.js (free); requires Gate Pass System (#39)'
    },
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // AMENITIES & UTILITIES
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 44, cat: 'Amenities & Utilities', icon: 'trophy', status: 'done', effort: '-',
        name: 'Facility/Amenity Management',
        desc: 'Manage facilities, equipment inventory, and rental tracking.',
        capabilities: ['Facility booking with calendar view', 'Booking statistics (facility chart, trend chart)', 'Equipment inventory CRUD', 'Serial tracking & rentable flag', 'Rental management (checkout/return)', 'Rental KPIs and history', 'Portal booking requests', 'CSV export'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 45, cat: 'Amenities & Utilities', icon: 'calendar2-check', status: 'partial', effort: 'Medium',
        name: 'Enhanced Amenity Booking Engine',
        complexity: 'Medium',
        desc: 'Existing booking workflows already support conflict checks, deposits, recurring reservations, and facility-specific availability, with remaining policy coverage still being expanded.',
        capabilities: ['Time slot management (hourly/half-day/full-day)', 'Conflict detection (no double-booking)', 'Deposit collection and refund', 'Cancellation policy with refund rules', 'Waitlist for popular time slots', 'Recurring bookings (e.g., weekly pool reservation)', 'Amenity-specific rules (capacity, hours, requirements)'],
        howTo: 'Extend existing bookings module: add time_slot, deposit_amount, deposit_status columns. Add conflict check in booking creation API. Build amenity rules settings per facility. Add waitlist table.',
        niceToHave: ['Online payment for booking deposits', 'Photo gallery per amenity', 'Usage analytics (popular times, frequent bookers)', 'Auto-reminder email day before booking'],
        impactedModules: ['Bookings (existing)', 'Portal Bookings', 'Bond Refunds'],
        businessRules: [
            'Booking window: 1 day to 30 days in advance (configurable per amenity)',
            'Cancellation: full refund if 48+ hours before; 50% if 24-48 hours; no refund under 24 hours',
            'Maximum 2 active bookings per property at a time',
            'Delinquent properties (4+ months unpaid) cannot book amenities',
            'Deposit forfeited if property not arranged after use'
        ],
        acceptanceCriteria: [
            'Booking a clubhouse at 2-4 PM succeeds; second booking for same time is rejected',
            'Deposit is collected and tracked with booking',
            'Cancellation refund follows the policy based on hours until event',
            'Delinquent property gets blocked from making bookings',
            'Calendar shows all bookings with availability color coding'
        ],
        dep: 'Extends existing bookings system'
    },
    {
        id: 46, cat: 'Amenities & Utilities', icon: 'calendar3', status: 'done', effort: '-',
        name: 'Booking Calendar Integration',
        desc: 'FullCalendar-based visual calendar for managing facility bookings.',
        capabilities: ['Calendar view of all bookings', 'Click-to-book on empty slots', 'Drag-and-drop rescheduling', 'Color-coded by facility', 'Month/week/day views'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 47, cat: 'Amenities & Utilities', icon: 'droplet', status: 'todo', effort: 'Large',
        name: 'Water Metering (Tiered Billing)',
        complexity: 'High',
        desc: 'Sub-metered water billing system with meter reading entry, tiered rate calculation, and integration into monthly invoicing.',
        capabilities: ['Water meter registry (meter ID per property)', 'Monthly reading entry (previous + current)', 'Consumption calculation (current - previous)', 'Tiered rate structure (first 10mÂ³ = rate A, next 20mÂ³ = rate B, etc.)', 'Auto-generate water charge in arrears/invoicing', 'Reading history per property', 'Consumption analytics and charts', 'Bulk reading entry (all meters at once)', 'Abnormal consumption alerts'],
        howTo: 'Create `water_meters` table (id, property_id, meter_number, install_date, is_active) + `water_readings` table (id, meter_id, period, previous_reading, current_reading, consumption, amount, read_by, read_date). Create `water_rates` settings (tier brackets and rates). Build reading entry page + consumption report. Integrate with billing to auto-add water charges.',
        niceToHave: ['Photo of meter reading for verification', 'QR code on meters for quick entry', 'Leak detection (consumption spike alert)', 'Water usage comparison between similar properties', 'Homeowner portal view of water consumption'],
        impactedModules: ['Billing/Invoicing', 'Property Details', 'Portal SOA', 'Reports'],
        businessRules: [
            'Tiered rate example: 0-10mÂ³ = â‚±15/mÂ³, 11-30mÂ³ = â‚±25/mÂ³, 31+ mÂ³ = â‚±40/mÂ³',
            'Minimum charge: â‚±150 (even if consumption is 0)',
            'Reading must be >= previous reading (negative consumption not allowed)',
            'Abnormal consumption alert if current > 3Ã— average of last 6 months',
            'Water charge is a separate line item from HOA dues',
            'Missing reading for a month: estimated based on 6-month average'
        ],
        acceptanceCriteria: [
            'Admin enters reading of 150 (prev: 130) â†’ consumption = 20mÂ³',
            'Charge calculated: 10Ã—â‚±15 + 10Ã—â‚±25 = â‚±400',
            'Charge appears as separate arrear/invoice line for the property',
            'Bulk entry page allows entering readings for all meters in one screen',
            'Abnormal consumption triggers a warning badge',
            'History chart shows 12-month consumption trend per property'
        ],
        mockup: `â”Œâ”€â”€ Water Reading Entry: March 2026 â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ [Bulk Entry Mode]  [Single Property Mode]            â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”¬â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ Property â”‚ Meter# â”‚ Prev â”‚ Curr â”‚ mÂ³   â”‚ Amount      â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”¼â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ B1 L01   â”‚ WM-001 â”‚  130 â”‚[150] â”‚  20  â”‚ â‚±400.00     â”‚
â”‚ B1 L02   â”‚ WM-002 â”‚  245 â”‚[260] â”‚  15  â”‚ â‚±275.00     â”‚
â”‚ B2 L05   â”‚ WM-005 â”‚   80 â”‚[180] â”‚ 100  â”‚âš â‚±3,150.00  â”‚
â”‚ B3 L12   â”‚ WM-012 â”‚  520 â”‚[___] â”‚  --  â”‚ --          â”‚
â”œâ”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”´â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”¤
â”‚ âš  B2 L05: Consumption 100mÂ³ is 5Ã— the 6-month avg   â”‚
â”‚ Rate Tiers: 0-10mÂ³=â‚±15 â”‚ 11-30mÂ³=â‚±25 â”‚ 31+mÂ³=â‚±40   â”‚
â”‚                                     [Save All Readings]â”‚
â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: 'New water_meters + water_readings + water_rates tables'
    },
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    // ADMINISTRATION & AI
    // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
    {
        id: 48, cat: 'Administration & AI', icon: 'person-gear', status: 'done', effort: '-',
        name: 'Staff Account Management',
        desc: 'Full user management with 6 roles, granular permissions, OTP, and login security.',
        capabilities: ['6 roles: superadmin, admin, auditor, cashier, inventory, staff', 'Granular module-level permissions (view/edit/delete)', 'OTP two-factor authentication', 'Password strength enforcement', 'Login history tracking', 'Account lockout protection', 'Avatar upload', 'Force password change on next login'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 49, cat: 'Administration & AI', icon: 'key', status: 'done', effort: '-',
        name: 'Roles & Permissions',
        desc: 'Granular role-based access control with action-level permissions and module management.',
        capabilities: ['Role templates with default permissions', 'Custom per-user permission overrides', 'Module-level access (view/edit/delete)', 'Sidebar visibility based on permissions', 'Module on/off toggle (Module Management)'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 50, cat: 'Administration & AI', icon: 'gear', status: 'done', effort: '-',
        name: 'System Settings',
        desc: 'Centralized configuration for HOA name, branding, email, billing rates, and payment terms.',
        capabilities: ['Company info (name, address, phone)', 'Logo upload', 'Email configuration (SMTP)', 'Billing settings (pesos_per_sqm, cutoff day)', 'Payment terms configuration', 'Portal customization'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 51, cat: 'Administration & AI', icon: 'palette', status: 'done', effort: '-',
        name: 'Portal Editor & Customization',
        desc: 'Customize the homeowner portal appearance and settings.',
        capabilities: ['Portal settings management', 'QR code for portal access', 'Portal user management'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 52, cat: 'Administration & AI', icon: 'cloud-download', status: 'done', effort: '-',
        name: 'Backup & Export',
        desc: 'Database backup creation and multi-table CSV export.',
        capabilities: ['MySQL database backup (create/list/download/delete)', 'CSV export of 14 tables', 'CSV import (owners, properties, payments, expenses, car_stickers)', 'Bulk operations support'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 53, cat: 'Administration & AI', icon: 'toggles', status: 'done', effort: '-',
        name: 'Module Management',
        desc: 'Enable/disable sidebar modules across 3 module groups (17 toggleable modules).',
        capabilities: ['Toggle modules on/off', 'Immediate sidebar visibility update', 'Persists across sessions', 'Grouped by category'],
        impactedModules: [],
        dep: ''
    },
    {
        id: 54, cat: 'Administration & AI', icon: 'soundwave', status: 'todo', effort: 'Large',
        name: 'AI Meeting Transcription',
        complexity: 'High',
        desc: 'Upload audio â†’ get AI-generated transcript + summary + action items. Same backend as Meeting Minutes (#38) but with enhanced AI analysis.',
        capabilities: ['Speech-to-text transcription', 'AI-generated meeting summary', 'Action item extraction with assignees', 'Decision tracking', 'Keyword search across all meetings', 'Integration with Meeting Minutes storage'],
        howTo: 'Use OpenAI Whisper API for transcription, GPT-4 for summarization. Upload audio â†’ store in /uploads/meetings/ â†’ send to Whisper â†’ receive transcript â†’ send transcript to GPT with prompt to extract summary, decisions, action items â†’ store results.',
        niceToHave: ['Speaker identification', 'Sentiment analysis per topic', 'Auto-assign action items to staff accounts', 'Follow-up tracking for action items'],
        impactedModules: ['Meeting Minutes (#38)', 'Documents'],
        businessRules: [
            'Audio format: MP3, WAV, M4A, OGG supported',
            'Max file size: 500MB',
            'Estimated cost: â‚±0.35/minute of audio',
            'Transcript review required before publishing',
            'Action items must have assignee and due date'
        ],
        acceptanceCriteria: [
            'Upload a 30-minute MP3 â†’ receive transcript within 3 minutes',
            'Summary contains 3-5 key points accurately reflected from audio',
            'At least 80% of action items correctly identified',
            'Transcript searchable by keyword'
        ],
        dep: '3rd Party: OpenAI Whisper ($0.006/min â‰ˆ â‚±0.35/min) + GPT-4 for summarization'
    },
    {
        id: 55, cat: 'Administration & AI', icon: 'robot', status: 'todo', effort: 'Large',
        name: 'AI Assistant (Chatbot)',
        complexity: 'High',
        desc: 'Context-aware AI chatbot that can answer questions about HOA data, generate reports on demand, and assist with common administrative tasks.',
        capabilities: ['Natural language queries ("How many delinquent properties?", "Show me B3 L12\'s balance")', 'Report generation on demand ("Generate aging report")', 'HOA rules Q&A (trained on HOA bylaws/rules)', 'Billing inquiries ("Why was B3 L12 flagged delinquent?")', 'Suggested actions ("Which accounts need follow-up?")', 'Chat-style interface with message history'],
        howTo: 'Use OpenAI GPT-4 API with function calling. Define functions the AI can call (get_property_details, get_delinquent_list, get_collection_stats, etc.). Build chat interface in admin panel. Send user query + available functions to GPT â†’ GPT decides which function(s) to call â†’ execute â†’ return results to GPT â†’ GPT formats human-readable response.',
        niceToHave: ['Voice input (speech-to-text â†’ query â†’ text-to-speech response)', 'Homeowner-facing chatbot on portal (limited scope)', 'Train on HOA bylaws PDF for rules Q&A', 'Proactive insights ("You have 5 accounts that may become delinquent next month")'],
        impactedModules: ['All modules (read access)', 'Dashboard'],
        businessRules: [
            'AI has read-only access to data; cannot modify records',
            'Responses must cite source data (e.g., "Based on 3 unpaid months...")',
            'Cost: ~â‚±0.50-1.50 per query depending on complexity',
            'Rate limit: 50 queries per user per day',
            'Conversation history retained for context (last 10 messages)',
            'Sensitive data (passwords, full payment amounts) redacted from responses'
        ],
        acceptanceCriteria: [
            '"How many properties are delinquent?" returns accurate count',
            '"Show me B3 L12\'s balance" returns correct outstanding balance',
            '"Generate a summary of March collections" produces accurate report',
            'Chatbot does not reveal sensitive data (passwords, other accounts)',
            'Response time under 5 seconds for typical queries'
        ],
        mockup: `â”Œâ”€â”€ AI Assistant â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”
â”‚ ðŸ¤– HOA Assistant                         [Clear Chat]â”‚
â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ â”‚
â”‚ ðŸ‘¤ How many properties are delinquent?               â”‚
â”‚                                                      â”‚
â”‚ ðŸ¤– There are currently 12 delinquent properties      â”‚
â”‚    (4+ months unpaid). The total outstanding          â”‚
â”‚    balance is â‚±234,100.                              â”‚
â”‚    Top 3 by balance:                                 â”‚
â”‚    1. B2 L05 â€” â‚±48,000 (8 months)                   â”‚
â”‚    2. B5 L22 â€” â‚±36,000 (6 months)                   â”‚
â”‚    3. B3 L08 â€” â‚±28,800 (5 months)                   â”‚
â”‚    ðŸ’¡ Suggestion: Send reminder letters to the       â”‚
â”‚       top 5 accounts this week.                      â”‚
â”‚                                                      â”‚
â”‚ ðŸ‘¤ What were our total collections last month?        â”‚
â”‚                                                      â”‚
â”‚ ðŸ¤– March 2026 collections: â‚±187,400                  â”‚
â”‚    â€¢ Monthly Dues: â‚±168,000 (89.6%)                  â”‚
â”‚    â€¢ Membership Fees: â‚±12,000 (6.4%)                 â”‚
â”‚    â€¢ Penalties: â‚±4,200 (2.2%)                        â”‚
â”‚    â€¢ Other: â‚±3,200 (1.7%)                            â”‚
â”‚    ðŸ“ˆ Up 4.2% from February (â‚±179,800).              â”‚
â”‚ â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ â”‚
â”‚ [Ask anything about your HOA data...        ] [Send] â”‚
â””â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”˜`,
        dep: '3rd Party: OpenAI GPT-4 (~â‚±0.50-1.50/query)'
    },
    {
        id: 56, cat: 'Administration & AI', icon: 'book', status: 'partial', effort: 'Large',
        name: 'Module Tutorials & Guides (per module)',
        complexity: 'Medium',
        desc: 'Create a dedicated HTML tutorial/guide page for every module with step-by-step instructions, visual mockups showing what the UI looks like, and real-world examples with sample data.',
        capabilities: ['Dedicated HTML guide per module (standalone, no framework dependency)', 'CSS-rendered visual mockups of actual UI screens with sample data', 'Step-by-step workflows with numbered instructions', 'Annotated examples (journal entries, payments, invoices, reports)', 'In-app help bars on each page linking to the relevant guide section', 'Print-friendly layout for offline reference', 'Account code / field reference tables', 'FAQ & troubleshooting per module'],
        howTo: 'Create resources/{module}-guide.html for each module. Use the accounting-guide.html as the template â€” same CSS framework, mockup components, and layout patterns. Add inline help alert bars to each module page linking to the guide. Each guide should cover: overview, key concepts, page walkthrough with visual mockups, step-by-step workflows, common scenarios, and FAQ.',
        niceToHave: ['Video walkthroughs embedded (YouTube/Loom)', 'Interactive tutorials (guided click-through)', 'Search across all guides', 'Multi-language support (Filipino / English)', 'Context-sensitive help (click ? icon â†’ opens guide at relevant section)'],
        impactedModules: ['All modules'],
        businessRules: [
            'Accounting guide already done (resources/accounting-guide.html) â€” use as template',
            'Properties & Homeowners guide done (resources/properties-guide.html)',
            'Billing & Payments guide done (resources/billing-payments-guide.html)',
            'Expenses & Budget guide done (resources/expenses-guide.html)',
            'Concerns & Announcements guide done (resources/concerns-guide.html)',
            'Guard Portal guide done (resources/guard-portal-guide.html)',
            'HOA Portal guide done (resources/hoa-portal-guide.html)',
            'Each guide must include visual mockups, not just text',
            'Guides must work in both light and dark mode',
            'All examples must use realistic HOA data in Philippine Pesos',
            'Guides are standalone HTML â€” no backend dependency'
        ],
        acceptanceCriteria: [
            'Every module has a dedicated guide HTML file in resources/',
            'Each module page has an inline help bar linking to its guide',
            'Guides include at least 3 visual mockups per module',
            'All guides are responsive (mobile-friendly) and print-friendly',
            'Step-by-step instructions cover all CRUD operations for the module'
        ],
        mockup: `Modules needing guides:
â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
âœ… Financial Accounting (done)
âœ… Properties & Homeowners (done)
âœ… Billing & Payments (done)
âœ… Expenses & Budget (done)
âœ… Concerns & Announcements (done)
âœ… Guard Portal (done)
âŒ Homeowner Portal
âŒ User Management & Permissions
âŒ Settings & Module Management
âŒ Documents & File Manager
âŒ Vehicle Stickers & Tenants`,
        dep: 'None â€” pure HTML/CSS'
    },
    {
        id: 57, cat: 'Administration & AI', icon: 'magic', status: 'done', effort: '-',
        name: 'First-Login Setup Wizard',
        desc: '7-step guided wizard that walks new tenants through initial HOA configuration on first login.',
        capabilities: ['7-step progressive wizard', 'HOA info, billing, modules, properties, users, review, finish', 'Progress persistence across sessions', 'Module-aware Getting Started checklist'],
        impactedModules: ['Dashboard', 'Settings'],
        dep: ''
    },
    {
        id: 58, cat: 'Administration & AI', icon: 'globe', status: 'done', effort: '-',
        name: 'Tenant Subdomains',
        desc: 'Each HOA is served at {slug}.hoaph.site. The public demo hostname has been removed.',
        capabilities: ['Tenant subdomains only', 'Reserved slugs cannot be provisioned'],
        impactedModules: ['Landing Page', 'Tenant Resolver'],
        dep: ''
    },
    {
        id: 59, cat: 'Billing & Invoicing', icon: 'credit-card', status: 'done', effort: '-',
        name: 'CC-on-File Subscription Flow',
        desc: 'Require credit card payment at subscription time via PayMongo. Card is saved and locked to the subscription. Payment methods management with set-default and remove.',
        capabilities: ['PayMongo checkout redirect on subscribe', 'Card auto-saved from webhook payment data', 'Locked card prevents removal during active subscription', 'Payment methods card on billing page', 'Set default / remove payment method actions'],
        impactedModules: ['SaaS Billing', 'SaaS API'],
        dep: 'PayMongo API'
    },
    {
        id: 60, cat: 'Administration & AI', icon: 'gear-wide-connected', status: 'done', effort: '-',
        name: 'SaaS Setup Wizard',
        desc: 'Moved the 7-step HOA setup wizard from the tenant app to the SaaS dashboard. Wizard must be completed before accessing the HOA instance. Settings are saved remotely to the tenant DB via the SaaS API.',
        capabilities: ['7-step guided wizard on SaaS dashboard (#wizard route)', 'Saves settings to tenant DB via saas_wizard.php', 'Wizard completion gates HOA instance access', 'Step validation with save-per-step', 'SMTP presets, module toggles with dependency cascade', 'Review & Launch final step'],
        impactedModules: ['SaaS Dashboard', 'SaaS API', 'Tenant Resolver'],
        dep: ''
    },
    {
        id: 61, cat: 'Administration & AI', icon: 'clock-history', status: 'done', effort: '-',
        name: '14-Day Free Trial System',
        desc: 'Every new tenant gets a 14-day free trial automatically on registration, regardless of subscription, then a 15-day grace period to subscribe. Trial status shown on dashboard with countdown. HOA access pauses when the grace period ends and there is no active subscription.',
        capabilities: ['14-day trial auto-created on tenant provisioning', '+15 day extension on first payment', 'Trial days countdown on dashboard stat card', 'Trial/expired status pills and alert banners', 'Tenant resolver gate: wizard + (trial OR subscription)', 'Subscription cache with wizard_done flag'],
        impactedModules: ['SaaS Auth', 'SaaS Billing', 'SaaS Dashboard', 'Tenant Resolver'],
        dep: ''
    },
    {
        id: 62, cat: 'Financial Reports', icon: 'file-earmark-bar-graph', status: 'done', effort: '-',
        name: 'DHSUD-Compliant Financial Transparency Reports',
        desc: 'Live DHSUD reporting workflow for receipts, disbursements, account mapping, and export-ready compliance summaries.',
        capabilities: ['Receipts and disbursements report builder', 'DHSUD account mapping support', 'Period-based report generation', 'Officer-ready export/download flow', 'Compliance-oriented financial summaries'],
        impactedModules: ['Financial Reports', 'Dashboard'],
        dep: ''
    },
    {
        id: 63, cat: 'Community & Security', icon: 'qr-code-scan', status: 'done', effort: '-',
        name: 'QR Code Gate Pass System',
        desc: 'Live QR pass issuance and validation for guard operations, including pass lifecycle tracking and scan logs.',
        capabilities: ['Unique QR pass codes', 'Printable pass view', 'Guard-side scan validation', 'Approval, revocation, and expiry handling', 'Scan audit trail'],
        impactedModules: ['Gate Passes', 'Guard Portal', 'Portal'],
        dep: ''
    },
    {
        id: 64, cat: 'Amenities & Utilities', icon: 'calendar3-week', status: 'done', effort: '-',
        name: 'Visual Calendar Module for Facility Bookings',
        desc: 'Live visual booking calendar with availability checks, blocked dates, deposits, and recurring booking support.',
        capabilities: ['Calendar-based booking management', 'Facility blocked dates', 'Availability checker', 'Recurring reservations', 'Deposit-aware facility settings'],
        impactedModules: ['Bookings', 'Facilities', 'Portal Bookings'],
        dep: ''
    },
    {
        id: 65, cat: 'Amenities & Utilities', icon: 'kanban', status: 'done', effort: '-',
        name: 'Real-Time Maintenance Ticketing Dashboard',
        desc: 'Live maintenance operations dashboard with board, stats, timeline, SLA reporting, and escalation actions.',
        capabilities: ['Kanban-style maintenance board', 'Request stats overview', 'Timeline view', 'SLA reporting', 'Escalation workflow'],
        impactedModules: ['Maintenance', 'Dashboard'],
        dep: ''
    },
    {
        id: 66, cat: 'Billing & Payments', icon: 'diagram-3', status: 'done', effort: '-',
        name: 'Product Variants System',
        desc: 'Sub-items with different prices per product/service. Catalog-driven car sticker pricing replaces hardcoded values.',
        capabilities: ['Product variant CRUD', 'Code-prefixed variant codes', 'Dynamic POS variant selection', 'Fallback to legacy pricing', 'Variant status toggle'],
        impactedModules: ['Products & Services', 'POS', 'Payments'],
        dep: ''
    },
    {
        id: 67, cat: 'Administration & AI', icon: 'palette', status: 'partial', effort: 'Large',
        name: 'UI/UX Refresh â€” App Shell & Module Overlay',
        desc: 'Adopt reference design tokens (rounded cards, hover lift, soft shadows, Figtree typography), collapsible sidebar with flyout submenus, dark mode, and sidebar search. Visual overlay only â€” backend untouched. Rolling out one module at a time.',
        capabilities: ['Design token system extension', 'Shell-agnostic dashboard module (done)', 'Sidebar collapse + flyout submenus', 'Dark mode toggle', 'Sidebar nav search', 'Per-module overlay rollout'],
        impactedModules: ['All admin modules'],
        dep: ''
    },
    {
        id: 68, cat: 'Administration & AI', icon: 'bell', status: 'todo', effort: 'Medium',
        name: 'Notifications Center (Header Bell)',
        desc: 'Global header notification bell with dot-badge and categorized dropdown for payment-proof submissions, approval-pending items, and concern replies. Polled every 60s with deep-link routing into source modules.',
        capabilities: ['Bell badge with count cap (9+)', 'Categorized notification dropdown', 'Payment proof / approval / concern reply categories', 'Deep-link via sessionStorage', 'Polled refresh (60s)', 'Mark-as-read state'],
        impactedModules: ['App Shell', 'Payments', 'Concerns', 'Construction Permits'],
        dep: ''
    },
    {
        id: 69, cat: 'Administration & AI', icon: 'chat-square-text', status: 'todo', effort: 'Small',
        name: 'Reusable Notification Modal',
        desc: 'Single confirm/alert/error/success surface to replace ad-hoc bootstrap modal markup scattered across modules. Centered modal with icon slot + message slot + action buttons; backdrop blur for depth.',
        capabilities: ['One modal for all transient confirms', 'Icon + message + actions slots', 'Backdrop blur', 'Promise-based API', 'Replaces module-specific modals'],
        impactedModules: ['All admin modules'],
        dep: ''
    },
    {
        id: 70, cat: 'Administration & AI', icon: 'list-check', status: 'partial', effort: 'Small',
        name: 'Per-Module Setup Guides',
        desc: 'Reusable, dismissible onboarding card mounted at the top of any module page. Tracks completion of module-specific setup steps using in-memory data heuristics (no backend calls). Renders a progress bar, numbered steps with check/active/pending states, and a single "Go" CTA on the active step. First applied to the Payments module.',
        capabilities: ['Reusable .module-guide CSS component', 'Heuristic step completion (no backend)', 'Per-user dismissal via localStorage', 'Numbered active step + Go CTA', 'Strikethrough on completed steps', 'Auto-collapses to acknowledgment when all done', 'Drop-in via App.renderModuleGuide(key, container)'],
        impactedModules: ['Payments (live)', 'All admin modules (planned)'],
        dep: ''
    },
    {
        id: 71, cat: 'Administration & AI', icon: 'credit-card-2-front', status: 'done', effort: 'Small',
        name: 'UI/UX Refresh â€” Payments Module',
        desc: 'Visual overlay for the Payments page introducing scoped .pay-shell wrapper, polished header card with brand-green CTA, KPI strip with hover-lift, sunken table card with sticky uppercase thead, brand-tinted reconciliation badges, and softened empty/loading states. Backend untouched.',
        capabilities: ['Scoped .pay-shell wrapper', 'Brand-green New Payment pill CTA', 'Hover-lift KPI cards', 'Sticky uppercase table headers', 'Brand-green Grand Total in tfoot', 'Softened empty/loading states', 'Reduced-motion + print-aware'],
        impactedModules: ['Payments'],
        dep: ''
    },
    {
        id: 72, cat: 'Administration & AI', icon: 'receipt', status: 'done', effort: 'Small',
        name: 'UI/UX Refresh â€” Invoices Module',
        desc: 'Visual overlay for the Invoice Management page introducing scoped .inv-shell wrapper, brand-green Create CTA, hover-lift status summary strip, polished filter bar, and sunken sticky table card with brand-green invoice links. Mounts the per-module setup guide. Backend untouched.',
        capabilities: ['Scoped .inv-shell wrapper', 'Brand-green Create Invoice CTA', 'Hover-lift status summary cards', 'Polished filter bar', 'Sunken sticky table headers', 'Brand-green invoice links', 'Mobile card view styling', 'Mounts MODULE_GUIDES.invoices guide'],
        impactedModules: ['Invoices'],
        dep: ''
    },
    {
        id: 73, cat: 'Administration & AI', icon: 'credit-card', status: 'done', effort: 'Small',
        name: 'UI/UX Refresh â€” Point of Sale Module',
        desc: 'Visual overlay for the POS page introducing scoped .pos-shell wrapper, polished step cards (Step 1 collapsible with brand-tinted summary), brand-green primary submit, and consistent form-control treatments across Step 2/Step 3 transaction selection and pos-form. Mounts the per-module setup guide. Backend untouched.',
        capabilities: ['Scoped .pos-shell wrapper', 'Polished collapsible Step 1 card', 'Brand-tinted selected-property summary', 'Pill-shaped Change button', 'Brand-green primary submit', 'Consistent form-control focus rings', 'Mounts MODULE_GUIDES.pos guide'],
        impactedModules: ['POS', 'Payments'],
        dep: ''
    },
    {
        id: 74, cat: 'Property & Resident Management', icon: 'buildings', status: 'done', effort: 'Small',
        name: 'UI/UX Refresh â€” Properties Module',
        desc: 'Visual overlay for the Property Management page introducing scoped .prop-shell wrapper, brand-green Add Property CTA pill, polished filter panel, hover-lift summary strip, and sunken sticky uppercase table headers. Mounts the per-module setup guide with heuristic-based onboarding steps (add first property, register owners, set status & membership, review payment standing). Backend untouched.',
        capabilities: ['Scoped .prop-shell wrapper', 'Brand-green Add Property pill', 'List/Map view toggle styling', 'Polished filter & grouping panel', 'Hover-lift summary strip', 'Sunken sticky table headers', 'Brand-tinted active pagination', 'Mounts MODULE_GUIDES.properties guide'],
        impactedModules: ['Properties'],
        dep: ''
    },
    {
        id: 75, cat: 'Property & Resident Management', icon: 'people', status: 'done', effort: 'Small',
        name: 'UI/UX Refresh â€” Homeowners Module',
        desc: 'Visual overlay for the Homeowner Management page introducing scoped .own-shell wrapper, brand-green Add New CTA pill, sunken sticky uppercase table headers, brand-tinted linked-property pill badges, and polished owner edit modal. Mounts the per-module setup guide with heuristic-based onboarding steps (add first owner, link to property, capture contacts, review unlinked). Backend untouched.',
        capabilities: ['Scoped .own-shell wrapper', 'Brand-green Add New pill', 'Sunken sticky table headers', 'Brand-tinted property pill badges', 'Polished owner modal with rounded inputs', 'Brand-tinted active pagination', 'Mounts MODULE_GUIDES.owners guide'],
        impactedModules: ['Homeowners'],
        dep: ''
    },
    {
        id: 76, cat: 'Administration & AI', icon: 'sliders', status: 'done', effort: 'Small',
        name: 'UI/UX Refresh â€” Generic Data Toolbar (Search & Filters)',
        desc: 'Shared, token-driven redesign of the search/sort/filter/column-toggle strip rendered by App.renderGenericCRUD(). Wraps the toolbar card in .data-toolbar, pagination row in .data-pagebar, and any module-supplied custom-header sub-row in .data-toolbar-custom. Pill-shaped search with brand-green focus ring, soft pill selects, brand-outline Filters pill with brand-green badge, dashed-divider advanced filters and bulk-action panels, and brand-tinted active pagination. One change cascades to every module using the generic CRUD list (Owners, Tenants, Properties, Users, Inventory, Payments, Invoices, Bookings, Concerns, Bonds, etc.). Backend untouched.',
        capabilities: ['Shared .data-toolbar wrapper', 'Pill search input with brand-green focus', 'Pill-shaped sort + filter selects', 'Brand-outline Filters pill with brand badge', 'Polished column-toggle dropdown', '.data-toolbar-custom inline secondary filters', 'Dashed-divider advanced filters & bulk panels', 'Brand-tinted .data-pagebar pagination'],
        impactedModules: ['All list modules (via renderGenericCRUD)', 'Owners', 'Tenants', 'Properties', 'Users', 'Inventory', 'Payments', 'Invoices', 'Bookings', 'Concerns', 'Bonds'],
        dep: ''
    },
    {
        id: 77, cat: 'Administration & AI', icon: 'house-door', status: 'done', effort: 'Small',
        name: 'UI/UX Refresh â€” Tenants Module',
        desc: 'Scoped overlay for the Tenant / Renter Management page. Wraps the page in .tnt-shell, adds a brand-green pill Add New CTA inside a dashed-divider page header, sunken sticky uppercase table headers, brand-tinted property pill badges with hover-invert, polished status pills, polished tenants modal with rounded inputs and brand-green pill submit. Mounts MODULE_GUIDES.tenants (Add First Tenant -> Assign Property -> Capture Contacts -> Review Expired Leases). Inherits the shared .data-toolbar styling for search/sort/filter. Backend untouched.',
        capabilities: ['Scoped .tnt-shell wrapper', 'Brand-green Add New pill', 'Sunken sticky uppercase table headers', 'Brand-tinted property pill badges', 'Polished tenants modal', 'Mounts MODULE_GUIDES.tenants', 'Inherits .data-toolbar redesign'],
        impactedModules: ['Tenants'],
        dep: ''
    },
    {
        id: 78, cat: 'Community & Security', icon: 'chat-square-text', status: 'done', effort: 'Medium',
        name: 'Concerns / Tickets Module â€” first frontend',
        desc: 'Backend already shipped; this is the first complete admin UI. Scoped .cnc-shell overlay with brand-green pill CTA, dashed-divider header, clickable per-status summary chips, search + status filter, sunken sticky table. Cross-module deep-link pills connect each ticket back to its Property (#/property/{id}), Reporter (Owners), and Assignee (User). Polished form modal for create/edit and a detail modal with status-update controls, conversation thread, comment composer, and RBAC-gated edit/delete. Mounts MODULE_GUIDES.concerns (Log First -> Link Property -> Assign Owner -> Clear Backlog).',
        capabilities: ['Scoped .cnc-shell wrapper', 'Brand-green New Concern pill', 'Per-status summary chips (clickable filter)', 'Sunken sticky table', 'Cross-module deep-links: Property / Reporter / Assignee', 'Form modal (title/priority/property/category/description/status)', 'Detail modal with status update + conversation', 'Comment composer + RBAC delete', 'Mounts MODULE_GUIDES.concerns'],
        impactedModules: ['Concerns', 'Owners', 'Properties', 'Users'],
        dep: ''
    },
    {
        id: 79, cat: 'Billing & Invoicing', icon: 'tag-fill', status: 'done', effort: 'Large',
        name: 'Products & Services + Discount Rules cross-module wiring',
        desc: 'Adapts the Products & Services and Discount Rules pages to the brand-green pill overlay pattern AND wires discounts into Payments. P&S table now exposes a Discounts column (count of active rules targeting each product, click-through to detail) and a Usage column (invoice/line-item/billed/payment counts). Discount Rules table renders Applies To as a clickable product pill that opens the same product-discounts modal. New green tag button on every payment row opens an Apply Discount picker that calls the server-validated apply_discount_to_payment endpoint and inserts a discount_applications row WITHOUT mutating payment.amount (preserves accounting trail). Rules with requires_approval auto-route to pending_approval status.',
        capabilities: ['Scoped .psv-shell + .dsr-shell overlays', 'Brand-green Add pills', 'Sunken sticky uppercase table headers', 'Discounts pill + count per product (click-through)', 'Product Usage modal (invoice/line-item/billed/payment stats)', 'Applies-To product pill cross-link', 'Pre-fillable Discount Rule modal from a product', 'Apply Discount button on every payment row', 'Eligible-discounts modal with preview amounts', 'Server-validated apply_discount_to_payment endpoint', 'discount_applications insert (no payment mutation)', 'requires_approval -> pending_approval status', 'MODULE_GUIDES for products_services & discount_rules'],
        impactedModules: ['Products & Services', 'Discount Rules', 'Payments'],
        dep: ''
    },
    {
        id: 80, cat: 'Billing & Invoicing', icon: 'shield-lock-fill', status: 'done', effort: 'Medium',
        name: 'System-protected Products & Services + grid UX polish + new module guides',
        desc: 'Adds an `is_system` flag (migration 017) to products_services so the seven seeded items (MONTHLY_DUES, MEMBERSHIP_FEE, BOND_INTERIOR, BOND_EXTERIOR, BOND_NR_INTERIOR, BOND_NR_EXTERIOR, CAR_STICKER) are immutably tagged as System on every new HOA instance via both setup_wizard.php and saas_wizard.php seed paths. Backend delete + toggle-status guards now key off the column (with a fallback to the legacy PROTECTED_PRODUCT_CODES constant). UI replaces the bare â˜… glyph with an explicit shield "System" pill, adds a brand-green info banner above the table explaining the protection rule, and tightens tooltips. New MODULE_GUIDES entries seeded for Bonds, Bookings, and Maintenance ready for incremental wiring.',
        capabilities: ['Migration 017 is_system column + idx_ps_is_system', 'Backfilled 7 system codes across all tenant DBs', 'Wizard seeds set is_system=1 on every new HOA', 'Backend delete/toggle guard uses is_system flag', 'Shield "System" pill replaces â˜… in P&S grid', 'Info banner explaining system-item protection', 'New MODULE_GUIDES: bonds, bookings, maintenance'],
        impactedModules: ['Products & Services', 'Setup Wizard', 'SaaS Wizard', 'Bonds', 'Bookings', 'Maintenance'],
        dep: '#79'
    },
    {
        id: 81, cat: 'Administration & AI', icon: 'toggles', status: 'done', effort: 'Large',
        name: 'Real Module On/Off + 5 Pilot Behavior Wirings',
        desc: 'Turns Module Management from a vapor settings page into a real control panel. The sidebar filter and isModuleEnabled() router gate already consumed module_<path>_enabled flags end-to-end â€” only missing pieces were a save-settings whitelist and a UI to toggle them. Module Management now has tabs: an Enable Modules grid (33 modules across 5 groups, with locked Core badges) and Behavior & Defaults cards where every setting is tagged Wired (server-enforced) or UI-only. Five backend handlers now actually consume their settings: payments enforces require_reference for electronic methods + allow_backdate + max_backdate_days; bookings enforces advance_days + allow_same_day + min_advance_hours + max_duration_hours and writes status=pending when auto_approve is off; violations enforces require_photo on new entries; gate passes enforces validity_hours cap. Settings whitelist extended with all 33 module enables + every new behavior key. 52-assertion test suite (tests/test_module_settings.php) plus regression on payments/bookings/violations/gate_passes/settings â€” all green. Migration 018 seeds defaults across all 4 tenant DBs.',
        capabilities: ['Module Management tabbed UI', 'Enable/Disable grid (33 modules, 5 groups, Core lock)', 'Wired vs UI-only badges on every setting', 'Auto-reload on enable-flag change', 'Payments: require_reference + backdate window enforced', 'Bookings: advance window + duration + same-day + auto_approve enforced', 'Violations: require_photo enforced', 'Gate passes: validity_hours cap enforced', 'Settings whitelist covers all module_*_enabled + mod_* keys', '52-assertion test suite, no regressions'],
        impactedModules: ['Module Management', 'Settings', 'Payments', 'Bookings', 'Violations', 'Gate Passes'],
        dep: '#80'
    },
    {
        id: 82, cat: 'Administration & AI', icon: 'sliders', status: 'done', effort: 'Medium',
        name: 'PH-Specific HOA Behavior Settings (UI-only foundation)',
        desc: 'Adds Philippine-HOA-specific configurability to Module Management: Arrears & Billing (grace period, late-fee mode flat/percentage/none, late-fee amount, monthly compounding, invoice due day, auto-generation day); Construction Permits & Bonds (max permit duration with 180-day default per typical PH HOA, neighbor consent requirement, allowed working hours for quiet-hours enforcement, bond refund eligibility window, final-inspection requirement); Homeowner Portal & Standing (show balance toggle, online payment toggle, max arrears months for good standing); plus extended Bookings (cancellation window, quiet hours) and Payments OR-numbering (prefix + zero-pad width). All defaults seeded via migration 018; settings whitelist accepts them. Currently UI-only â€” backend enforcement targets identified for Phase 2 wiring (arrears engine, invoice generator, portal renderer, permits handler).',
        capabilities: ['Arrears: grace period + late-fee mode/amount + compounding', 'Invoices: due day + auto-generate day', 'Permits: max duration + neighbor consent + working hours', 'Bonds: refund-eligible window + inspection requirement', 'Portal: show balance + online payment + good-standing threshold', 'Bookings: cancellation window + quiet hours', 'Payments: OR prefix + pad width', 'All keys seeded via migration 018'],
        impactedModules: ['Module Management', 'Settings', 'Arrears', 'Invoices', 'Construction Permits', 'Bonds', 'Homeowner Portal'],
        dep: '#81'
    },
    {
        id: 83, cat: 'Billing & Invoicing', icon: 'calendar-range', status: 'done', effort: 'Medium',
        name: 'Billing Period Offset (PH bill-in-arrears support)',
        desc: 'Configures whether the HOA bills the previous month\u2019s dues this month (\u201cbill in arrears\u201d, the most common PH practice \u2014 e.g. February SOA generated and sent in March), the same month\u2019s dues, or next month\u2019s dues in advance. New mod_billing_period_offset setting (prior|current|advance, default prior). The SOA Coverage Report and Generate Arrears pickers now pre-select the correct coverage month based on the chosen mode and show an explainer banner so admins understand why. When the mode is changed, a transition advisory modal appears showing the last 3 months of arrears already generated and the next un-generated coverage month, preventing accidental gap months or double-billing during the switch.',
        capabilities: ['mod_billing_period_offset setting (prior|current|advance)', 'Helper get_default_billing_period(PDO, ?today_iso) with month/year/label/description', 'handle_get_billing_period_default endpoint returns default + 6-month history + next-missing month', 'SOA Coverage Report + Bulk-Send-by-Month pickers auto-default per mode', 'Inline explainer banner (\u201cDefaulted to FEB 2026 because you bill in arrears\u201d)', 'Transition advisory modal on mode change (history + suggested next month)', 'Migration 019 seeds prior default via INSERT IGNORE', 'Settings whitelist updated', '19/19 unit tests covering all modes incl. Jan/Dec wrap'],
        impactedModules: ['Module Management', 'Settings', 'Arrears', 'SOA Coverage Report'],
        dep: '#82'
    },
    {
        id: 84, cat: 'Administration & AI', icon: 'map', status: 'done', effort: 'Small',
        name: 'In-App Roadmap + What\u2019s New Center',
        desc: 'Brings the public roadmap inside the app, posts a release-notes notification in the bell, and auto-shows a friendly summary modal once per release version. The new Feature Roadmap page (Administration \u2192 Feature Roadmap, accessible to all logged-in users) renders curated ROADMAP_DATA with category filter, status filter (Shipped / In progress / Planned), and free-text search; new items in the latest release get a cyan accent. A scoped .fr-shell stylesheet keeps it visually consistent with the other module overlays. The notification bell automatically gets a synthetic \u201CWhat\u2019s new\u201D entry until the user acknowledges the current release; clicking it opens the modal, and dismissing the modal stores the version key in localStorage (hoaph_whats_new_seen_<userId>) so it never reappears for that release. Pure client-side \u2014 no server endpoints or DB changes required.',
        capabilities: ['CURRENT_RELEASE_VERSION + RELEASE_NOTES + ROADMAP_DATA constants in app.js', 'Full Feature Roadmap page with category/status/search filters and accordion release history', 'showWhatsNewModal() with gradient header + icon-prefixed highlights + roadmap link', 'maybeAutoShowWhatsNew() auto-fires after shell renders, gated by localStorage', '_injectWhatsNewNotification() prepends a synthetic entry to the bell + de-dups any server copy', 'Click on synthetic entry opens the modal instead of navigating', 'Bell badge auto-warmed on login so users see new updates without clicking', 'hasAccess() whitelist for feature_roadmap (informational, all logged-in users)', '36/36 frontend unit tests covering symbols, injection, dedup, version-bump re-show, cache-buster sync'],
        impactedModules: ['App shell', 'Notifications bell', 'Feature Roadmap page'],
        dep: '#83'
    },
    {
        id: 85, cat: 'Administration & AI', icon: 'shield-lock', status: 'done', effort: 'Medium',
        name: 'SaaS Module Restored + Remember Me + Cookie Consent',
        desc: 'Restored the full PayMongo-wired SaaS tenant module after it had silently reverted to a stripped-down build. Promoted /saas/php/modules/{saas_billing.php, saas_account.php} into /php/modules/ and replaced /php/api.php with the full router (subscription, invoices, payments, payment methods, plan/cycle changes, linked HOAs, checkout, refunds, webhook, account, portal). Frontend swapped /js/saas_app.js (40KB) for the rich version (158KB) covering the dashboard with stat cards (trial countdown, properties used, per-property rate, sub status), HOA System Access credentials card, and full #billing + #account routes. Added "Remember me for 30 days" with selector+validator cookie pattern (saas_remember_tokens table via migration 020); cookie issuance gated on explicit cookie-consent acceptance. New site-wide cookie consent banner (hoaph_cookie_consent_v1 in localStorage) with Accept / Essential-only choice, links to Cookie Policy. Validator rotates on every successful auto-login; theft detection wipes the user\u2019s entire token family. Logout clears the remember row and the cookie. Deploy script updated to drop the obsolete /var/www/hoaph/saas mirror.',
        capabilities: [
            'Full PayMongo subscription, checkout, refund, webhook flow restored',
            'Billing & Account routes (#billing, #account) with payment methods, plan changes, refund estimates, linked HOAs',
            'Setup-wizard gating + dashboard stat cards (trial, properties, rate, status)',
            'Remember-me selector+validator with SHA-256 hashed validator at rest',
            'Auto-login on api.php session start when the cookie is valid',
            'Validator rotation on every use; family-wide invalidation on hash mismatch',
            'Cookie consent banner site-wide; remember-me opt-in requires consent',
            'Migration 020_saas_remember_tokens.sql + rollback applied to hoaph_saas_db'
        ],
        impactedModules: ['SaaS API', 'SaaS Auth', 'SaaS Billing', 'SaaS Account', 'SaaS Frontend (saas_app.js)', 'index.html (cookie banner CSS)'],
        dep: '#57, #58, #59 (SaaS)'
    },
    {
        id: 86, cat: 'Billing & Invoicing', icon: 'percent', status: 'done', effort: 'Medium',
        name: 'Arrears Late-Fee Engine + Due-Day Wiring',
        desc: 'Promoted six PH-specific arrears settings from "UI only" to fully enforced. New helpers in app/php/modules/arrears.php: compute_late_fee_amount($principal, $mode, $pct, $flat) computes 2-decimal late fees across percentage|flat|none modes (clamped non-negative); resolve_arrears_due_date($month, $year, $due_day) returns a YYYY-MM-DD due date with safe day-clamping for short months (Feb 31 \u2192 28/29); apply_late_fees_for_property(PDO, $property_id, ?$today_iso) sweeps unpaid type=dues arrears, computes expected penalty count (1 for non-compounding, months_overdue for compounding), and inserts the missing penalty rows each with a distinct accrual (month, year) so the production UNIQUE KEY uq_penalty_source_month is satisfied. handle_apply_late_fees_for_properties endpoint (superadmin-gated, permission: property-arrears_edit) supports targeted property_ids or empty list = sweep all; logs APPLY_LATE_FEES audit action. Auto-wired into handle_generate_arrears_for_properties so every arrears generation run also sweeps late fees and reports the total in the success message. mod_invoices_due_day is now read by resolve_arrears_due_date so the configured due day actually drives the due-date stamp (was previously hardcoded). Tests: tests/test_arrears_late_fees.php (38/38) covering helpers, all 3 modes, grace boundaries, idempotency, compounding monthly accrual, distinct accrual months satisfying UNIQUE KEY, multi-dues independence, paid-dues skip, API surface, RBAC.',
        capabilities: [
            'compute_late_fee_amount() helper (percentage/flat/none modes, clamped)',
            'resolve_arrears_due_date() with short-month day-clamping (Feb 31 \u2192 28/29)',
            'apply_late_fees_for_property() idempotent sweeper',
            'handle_apply_late_fees_for_properties API endpoint (superadmin only)',
            'Auto-trigger on bulk arrears generation',
            'Compounding mode stamps distinct accrual months per row',
            'mod_invoices_due_day drives arrears due-date computation',
            'Module Mgmt badges flipped from "UI only" to "Wired" for 6 settings',
            '38/38 unit tests'
        ],
        impactedModules: ['Arrears', 'Invoices', 'Module Management', 'API permissions'],
        dep: '#82, #83'
    },
    {
        id: 87, cat: 'Homeowner Portal', icon: 'person-check', status: 'done', effort: 'Small',
        name: 'Portal Good-Standing Threshold + Balance Visibility Wiring',
        desc: 'Promoted two Module-Management settings from "UI only" to fully enforced on the homeowner portal. **mod_good_standing_max_arrears_months**: get_billing_policy_settings() in app/php/database.php now reads this first and falls back to the legacy delinquency_unpaid_months_threshold (default 4); same precedence applied in portal_api.php community-map renderer (delinquency check now uses the configured threshold instead of a hardcoded 4). **mod_portal_show_balance**: when set to "0", the homeowner dashboard endpoint returns balance=null instead of the actual amount (preserves the rest of the payload \u2014 arrears, payments, violations, stickers \u2014 unchanged). Frontend continues to read balance defensively. Tests: tests/test_portal_standing_wiring.php (9/9) covering override precedence, legacy fallback, default, range-clamping, and source-grep validation that production code reads the new keys.',
        capabilities: [
            'get_billing_policy_settings() reads mod_good_standing_max_arrears_months with legacy fallback',
            'portal_api.php community-map uses configurable threshold (no more hardcoded 4)',
            'Homeowner dashboard hides balance when mod_portal_show_balance = 0',
            'Range-clamping safety (1\u201324 months)',
            '9/9 unit + source-grep tests'
        ],
        impactedModules: ['Homeowner Portal', 'Community Map', 'Module Management', 'database.php policy resolver'],
        dep: '#82'
    },
    {
        id: 88, cat: 'Administration', icon: 'bell', status: 'done', effort: 'Small',
        name: 'Notification UX + Portal QR + Roadmap Discoverability',
        desc: 'Bundle of UX fixes that close usability gaps reported after #84\u2013#87 shipped. **Notification History**: a third tab on the bell panel persists dismissed and bulk-cleared alerts (cap 50, JSON in localStorage `hoaph_notif_history_<userId>`) so nothing is lost; each entry keeps its deep-link and shows when it was dismissed; "Clear history" button purges the store. **Portal QR**: header `#header-portal-qr-btn` now actually works \u2014 lazy-loads `qrcode-generator@1.4.4` from CDN, draws a QR for `settings.portal_url || origin + "/portal/"` onto a canvas, with Copy URL / Print / Done actions. **Discoverability**: `feature_roadmap` added to both `alwaysVisible` arrays so the sidebar entry shows for everyone; user dropdown gained "What\u2019s New" (re-opens the latest release modal) and a quick "Feature Roadmap" link. **Accuracy**: dashboard.php notification deep-links updated \u2014 "Unpaid Dues" and "Generate SOA" now point at #/dues_matrix, "Delinquent properties" filters #/properties?standing=delinquent.',
        capabilities: [
            'Notification History tab with restore-via-deep-link and clear',
            'Bell panel: Alerts / History / Settings tabs with dedicated action toolbars',
            'Lazy-loaded printable Portal QR modal (Copy URL + Print)',
            'Feature Roadmap visible in sidebar for all roles',
            'What\u2019s New entry in user dropdown (re-opens release tour any time)',
            'Accurate notification URLs (no more #/reports placeholder)'
        ],
        impactedModules: ['Notifications', 'Header', 'User dropdown', 'Sidebar', 'dashboard.php notification builder'],
        dep: '#84, #87'
    },
    {
        id: 89, cat: 'Accounting & Finance', icon: 'check2-square', status: 'done', effort: 'Medium',
        name: 'Multi-Level Approval Workflows',
        desc: 'Configurable 1\u20133 level approval chains for high-value financial and operational records. Per-record-type configuration covers **Expenses** (Created \u2192 Payment/Paid), **Transfers** (Created \u2192 Executed), **Purchase Orders** (Created \u2192 Receive/Pay), and **Construction Permits** (Created \u2192 Deposit Bond/Start). Each workflow defines: required approval levels (1, 2, or 3), an amount threshold (records below the threshold auto-skip approval; set to 0 to require approval for all), and a multi-select list of approver users at each level. Pending Approvals tab surfaces every record awaiting action across all configured workflows.',
        capabilities: [
            '1\u20133 level approval chains per record type',
            'Per-workflow amount threshold (skip approval for small records)',
            'Multi-approver per level (any-of approves)',
            'Visual approval-flow diagram on configuration screen',
            'Unified Pending Approvals queue',
            'Coverage: Expenses, Transfers, Purchase Orders, Construction Permits'
        ],
        impactedModules: ['Expenses', 'Transfers', 'Purchase Orders', 'Construction Permits', 'Settings \u203a Approval Workflows'],
        dep: '#48'
    },
    {
        id: 90, cat: 'Administration', icon: 'window-stack', status: 'done', effort: 'Large',
        name: 'Web Portal Page Editor (Drag-and-Drop)',
        desc: 'Build the public-facing HOA portal homepage from reusable sections without touching code. Section library: **Hero Banner** (gradient or image background, headline, sub-headline, CTA button with portal/page/custom URL targeting, configurable margin/padding), **About** (community description), **Announcements** (auto-synced from the announcements module), **Board of Officers** (auto-synced from staff records), **Contact Info** (address, email, phone, social). Multi-page support via the "+ Page" tab, drag-to-reorder, per-section edit/delete, theme & colors, **Desktop / Tablet / Mobile** preview modes, and a **Save Draft / Full Preview / Publish** workflow with last-published timestamp.',
        capabilities: [
            'Section-based page composer with 5+ section types',
            'Auto-synced sections (announcements, board) \u2014 no manual updates',
            'Per-section style controls (background, margin, padding, CTA targeting)',
            'Desktop/Tablet/Mobile responsive preview',
            'Draft + Publish workflow with timestamps',
            'Multi-page support via tabs'
        ],
        impactedModules: ['Website \u203a Page Editor', 'Portal homepage renderer', 'Announcements', 'Board of Officers'],
        dep: ''
    },
    {
        id: 91, cat: 'Administration', icon: 'palette', status: 'done', effort: 'Medium',
        name: 'Portal Header / Footer / Navigation Customizer',
        desc: 'Three sibling editors for the portal chrome. **Header Layout**: 4 templates (Classic = logo left, tabs center, button right; Centered = logo top, tabs below; Minimal = logo + button only; Colored = primary background), with toggles for Show Logo / Show Name, logo height slider, link font size, login button text & color, and sticky-header behavior. **Footer Layout**: 4 templates (Standard, Minimal, Rich, Banner) with copyright text (supports `{{year}}` and `{{hoa_name}}` tokens), background and text color pickers. **Navigation**: separate Header Menu and Footer Menu sets with add-page or add-custom-link actions, plus rename/delete menu controls. All three share a common Save Draft + Publish flow.',
        capabilities: [
            '4 header templates + 4 footer templates',
            'Token-aware copyright (`{{year}}`, `{{hoa_name}}`)',
            'Per-menu navigation editor (header + footer menu sets)',
            'Add page or add custom-link to any menu',
            'Sticky header toggle, logo height slider, link font size',
            'Live in-editor preview, draft + publish workflow'
        ],
        impactedModules: ['Website \u203a Header Layout', 'Website \u203a Footer Layout', 'Website \u203a Navigation', 'Portal renderer'],
        dep: '#90'
    },
    {
        id: 92, cat: 'Administration', icon: 'images', status: 'done', effort: 'Small',
        name: 'Web Files Manager (Portal Media Library)',
        desc: 'Centralized image library for the homeowner portal. Upload images once, then reference them from any Page Editor section (e.g. Hero Banner background) without re-uploading. Search bar, image counter, and an empty-state nudge to guide first-time use.',
        capabilities: [
            'Upload images via "+ Upload Image" button',
            'Search across uploaded media',
            'Reusable across all Page Editor sections',
            'Per-tenant isolation (tenant-scoped storage)'
        ],
        impactedModules: ['Website \u203a Web Files', 'Portal homepage renderer', 'Hero Banner section'],
        dep: '#90'
    },
    {
        id: 93, cat: 'Administration', icon: 'globe2', status: 'done', effort: 'Medium',
        name: 'Custom Domain Connection (Netlify SSL)',
        desc: 'Bring-your-own-domain support so HOAs can replace the default `hoas.ph/<slug>` URL with their own (e.g. `hoamsph.site`). Guided 4-step flow: **(1) Submit your domain** (enter the domain you want to use), **(2) Verify ownership** (add the generated TXT record `_hoas-verify.<domain>` and click Verify TXT Record), **(3) Point your domain** (Option A: ALIAS/ANAME to `apex-loadbalancer.netlify.com` for apex domains; Option B fallback: A record to `75.2.60.5`; CNAME for subdomains), **(4) Activation** (we activate with automatic SSL via Netlify). Apex-domain warning is shown because CNAME is invalid at the apex. Status indicator + Change/Remove action once configured.',
        capabilities: [
            'TXT-record ownership verification (DNS-based, no code upload)',
            'ALIAS / ANAME / A-record DNS guidance with copy-to-clipboard',
            'Apex-vs-subdomain detection (CNAME warning for apex)',
            'Automatic SSL provisioning via Netlify',
            'Step-by-step activation status (Pending \u2192 Verified \u2192 Live)',
            'Change / Remove flow once configured',
            '"Register a new domain" option (coming soon \u2014 we\u2019ll help you buy + set up)'
        ],
        impactedModules: ['Website \u203a Domain Name', 'Netlify integration', 'Portal renderer (custom-host detection)'],
        dep: '#90'
    },
    {
        id: 94, cat: 'Administration', icon: 'palette', status: 'partial', effort: 'Large',
        name: 'UI/UX Adaptation Continuation (Priority #1)',
        desc: '**PRIORITY #1.** Direct continuation of #67 (UI/UX Refresh \u2014 App Shell & Module Overlay). Finish rolling the design-token overlay (rounded cards, hover-lift, soft shadows, Figtree typography, brand-green CTAs, sunken sticky tables, polished modals, .data-toolbar inheritance) across every module that has not yet been refreshed. **Already done**: App shell, Dashboard, Payments, Invoices, POS, Properties, Homeowners, Tenants, Concerns, Generic Data Toolbar. **Remaining targets**: Reports, Accounting (chart of accounts, journal entries, fund transfers, transactions), Budgeting, Loan Programs, Maintenance Dashboard, Facility Bookings + Calendar, Construction Permits + Bonds + Inspections, DHSUD Reports, Letter Templates, SOA Templates, Discount Rules, Fines, Violations, Inventory, Products & Services, Construction Permit Pipeline screens, Settings sub-pages (General, Email, Billing & SOA, Module Management, Approval Workflows, Backup), SaaS portal screens. Per Project Rules: pure visual overlay, **backend is a black box** (no API/payload/DB changes), **validation is additive only**, **auth/RBAC preserved exactly**, backend refactor flagged for approval before generating code.',
        capabilities: [
            'Per-module .xxx-shell scoped overlay',
            'Brand-green CTA pill conventions',
            'Sunken sticky uppercase tables across all list modules',
            'Polished modals with rounded inputs + brand focus rings',
            'Mounts MODULE_GUIDES where applicable',
            'Inherits .data-toolbar redesign automatically',
            'Mobile card view styling on list modules',
            'Reduced-motion + print-aware variants'
        ],
        impactedModules: ['Reports', 'Accounting', 'Budgeting', 'Loan Programs', 'Maintenance Dashboard', 'Facility Bookings', 'Construction Permits', 'DHSUD Reports', 'Letter Templates', 'SOA Templates', 'Settings sub-pages', 'SaaS portal screens'],
        dep: '#67'
    },
    {
        id: 95, cat: 'Administration', icon: 'diagram-3', status: 'planned', effort: 'Medium',
        name: 'Module Consolidation Audit (Merge / Remove Redundant)',
        desc: 'Systematic inventory of every module in the admin sidebar to surface overlaps, dead/stub modules, and duplicate functionality so we can simplify the navigation tree before adding more features. **Phase 1 \u2014 Inventory**: enumerate every sidebar entry + its router case + its renderXxxPage method + the PHP handlers it calls. Flag stubs (`_renderComingSoonPage` placeholders), modules with zero recent traffic, and modules that share PHP handlers. **Phase 2 \u2014 Overlap analysis**: cluster modules by data domain (e.g. Reports vs DHSUD Reports vs Financial Reports; Generic Data settings vs Module Management; Letter Templates vs SOA Templates) and propose merges. **Phase 3 \u2014 Deprecation plan**: produce a list with migration notes (URL redirects, permission-key remaps, data-handler aliases) so nothing breaks for existing tenants. **Output**: dependency map (Mermaid), deprecation list, and a target navigation tree shipped as a Module Management view. **Constraint**: No removals execute until every flagged module has a documented replacement and a migration path.',
        capabilities: [
            'Sidebar entry \u2192 router case \u2192 renderXxxPage \u2192 PHP handler dependency map',
            'Stub / dead-module detection',
            'Overlap clustering by data domain',
            'Per-module deprecation plan with migration notes',
            'URL redirect + permission-key remap shims',
            'Target navigation tree proposal',
            'Tenant-impact assessment (which tenants use which deprecated modules)'
        ],
        impactedModules: ['All admin modules', 'Sidebar', 'Router', 'Module Management', 'API permissions map'],
        dep: ''
    },
    {
        id: 96, cat: 'Administration', icon: 'shield-check', status: 'planned', effort: 'Large',
        name: 'Full Regression + Smoke Test Coverage',
        desc: 'Repeatable test pass that exercises every module end-to-end so each release ships with confidence. **Layer 1 \u2014 PHP unit tests** (extend `tests/test_*.php` pattern): per-module handler coverage for happy path, validation errors, RBAC denial, and edge cases (empty/large datasets, soft-deleted records, cross-tenant isolation). **Layer 2 \u2014 Browser smoke flows**: scripted user journeys (e.g. "log in \u2192 generate arrears \u2192 record payment \u2192 reconcile \u2192 export PDF"; "create homeowner \u2192 link property \u2192 issue gate pass \u2192 portal login \u2192 view balance") covering all roles (superadmin, admin, treasurer, secretary, homeowner, guard). **Layer 3 \u2014 Per-release smoke checklist**: a Markdown checklist in `tests/SMOKE_CHECKLIST.md` covering CRUD round-trips, RBAC matrix, deep-link integrity, exports (CSV/PDF/XLSX), modal open/close, search & filter, mobile view, dark mode, and printable views. **Layer 4 \u2014 CI integration**: hook into PHPStan + ESLint already configured. **Output**: green-check dashboard surfaced in admin (Reports \u203a System Health). **Depends on #95** (we want to test the consolidated module list, not the pre-audit one).',
        capabilities: [
            'Per-module PHP handler tests (happy + error + RBAC + edge cases)',
            'Cross-tenant isolation tests',
            'Browser-driven smoke flows for all roles',
            'Per-release smoke checklist (Markdown + in-app)',
            'CSV / PDF / XLSX export integrity tests',
            'CI pipeline integration with PHPStan + ESLint',
            'In-app System Health dashboard with last-run results',
            'Failing-test-blocks-deploy gate for tenant-app scope'
        ],
        impactedModules: ['All admin modules', 'tests/ folder', 'CI pipeline', 'Reports \u203a System Health (new)'],
        dep: '#95'
    },
    {
        id: 97, cat: 'Administration', icon: 'gear-fill', status: 'partial', effort: 'Small',
        name: 'Settings Revamp + Sidebar Pinning',
        desc: 'The Settings module was rebuilt with a vertical-rail layout (left nav, right panes) inside a scoped `.set-shell` overlay so it doesn\u2019t interfere with the rest of the app. **Sidebar restructure**: the sidebar is now a flex column \u2014 the existing nav scrolls in the upper region, and a new pinned footer at the bottom hosts My Profile, Settings, and Sign-out (always visible regardless of scroll position). Settings was removed from the header user-dropdown to avoid duplication. **New tabs**: (1) **Display & Regional** \u2014 default theme (light/dark/auto), default page size, sidebar default state, currency symbol, decimal places, date format, week-start day, office-hours window. (2) **Security & Access** \u2014 password min length, expiry days, complexity toggle, require-2FA-for-admins switch, audit-log retention days, max login attempts, lockout duration. (3) **Notifications** \u2014 per-event admin email toggles (payment, new homeowner, construction permit, gate pass), recipient list, and quiet-hours window. **Backend**: settings.php allowlist additively expanded (no schema migration \u2014 keys persist into the existing `settings` key/value table). New keys are persist-only for now; honoring them at runtime (e.g. theme at login, page size in paginators) ships in a follow-up.',
        capabilities: [
            'Vertical-rail Settings layout with sticky left nav and section headers (Organization / Workspace / Data / Superadmin)',
            'Sidebar converted to flex-column with pinned footer (Profile + Settings + Sign-out)',
            'New tab: Display & Regional (theme, page size, currency, decimals, date format, week start, office hours)',
            'New tab: Security & Access (password policy, 2FA toggle, audit retention, lockout)',
            'New tab: Notifications (per-event admin emails, recipient list, quiet hours)',
            'Brand-green save buttons + scoped .set-shell styling (no global CSS drift)',
            'Backward-compatible tab IDs preserved so deep-link routing (`#/settings/billing`) still works',
            'Settings allowlist additively expanded (no destructive schema changes)'
        ],
        impactedModules: ['Sidebar', 'Settings page', 'app/css/style.css (.sidebar-footer)', 'app/php/modules/settings.php (allowlist)'],
        dep: '#94'
    }
];

const CAT_COLORS = {
    'Property & Resident Management': { bg:'#e3f2fd', border:'#1565c0', icon:'houses',          accent:'#1565c0' },
    'Billing & Invoicing':            { bg:'#fff3e0', border:'#e65100', icon:'receipt-cutoff',   accent:'#e65100' },
    'Financial Accounting':           { bg:'#f3e5f5', border:'#7b1fa2', icon:'journal-bookmark', accent:'#7b1fa2' },
    'Financial Reports':              { bg:'#e8f5e9', border:'#2e7d32', icon:'graph-up-arrow',   accent:'#2e7d32' },
    'Expense Management':             { bg:'#fce4ec', border:'#c62828', icon:'wallet2',          accent:'#c62828' },
    'Community & Security':           { bg:'#e0f2f1', border:'#00695c', icon:'shield-check',     accent:'#00695c' },
    'Amenities & Utilities':          { bg:'#fff8e1', border:'#f9a825', icon:'water',            accent:'#f9a825' },
    'Administration & AI':            { bg:'#ede7f6', border:'#4527a0', icon:'cpu',              accent:'#4527a0' }
};

const STATUS_CFG = {
    done:    { label:'Completed',    badge:'success',  icon:'check-circle-fill' },
    partial: { label:'In Progress',  badge:'warning',  icon:'hourglass-split' },
    todo:    { label:'Planned',      badge:'secondary', icon:'circle' }
};

const EFFORT_CFG = {
    'Small':  { color:'#28a745', label:'S', tip:'1â€“2 days' },
    'Medium': { color:'#fd7e14', label:'M', tip:'3â€“5 days' },
    'Large':  { color:'#dc3545', label:'L', tip:'1â€“2 weeks' },
    '-':      { color:'#6c757d', label:'â€”', tip:'Already built' }
};

const COMPLEXITY_COLORS = { 'Low':'#28a745', 'Medium':'#fd7e14', 'High':'#dc3545' };

// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
// Render Feature Roadmap Page â€” Detailed view with expandable cards
// â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
App.renderFeatureRoadmapPage = async function(container) {
    if (!this.hasAccess('feature_roadmap')) return this.renderAccessDenied(container);

    const total  = ROADMAP_DATA.length;
    const done   = ROADMAP_DATA.filter(f => f.status === 'done').length;
    const partial= ROADMAP_DATA.filter(f => f.status === 'partial').length;
    const todo   = ROADMAP_DATA.filter(f => f.status === 'todo').length;
    const pctDone = Math.round(((done + partial * 0.5) / total) * 100);
    const cats   = [...new Set(ROADMAP_DATA.map(f => f.cat))];
    const thirdParty = ROADMAP_DATA.filter(f => (f.dep || '').toLowerCase().includes('3rd party')).length;
    const sanitize = (s) => this.sanitizeHTML(s || '');

    container.innerHTML = `
    <style>
        .rm-progress-ring{position:relative;width:110px;height:110px}
        .rm-progress-ring svg{transform:rotate(-90deg)}
        .rm-progress-ring .pct{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:1.5rem;font-weight:800}
        .rm-stat-card{border-radius:.75rem;padding:1.25rem;text-align:center;transition:transform .15s}
        .rm-stat-card:hover{transform:translateY(-2px)}
        .rm-stat-num{font-size:2rem;font-weight:800;line-height:1}
        .rm-stat-label{font-size:.7rem;font-weight:600;text-transform:uppercase;letter-spacing:1px;opacity:.7;margin-top:.25rem}
        .rm-cat-header{border-radius:.5rem;padding:.65rem 1rem;display:flex;align-items:center;gap:.5rem;font-weight:700;font-size:.95rem;margin-bottom:.75rem;cursor:pointer;user-select:none;transition:opacity .15s}
        .rm-cat-header:hover{opacity:.85}
        .rm-cat-header .cat-stats{margin-left:auto;font-weight:400;font-size:.75rem;opacity:.7}
        .rm-feat-card{border-radius:.5rem;border:1px solid rgba(0,0,0,.08);margin-bottom:.5rem;background:#fff;transition:box-shadow .15s;overflow:hidden}
        .rm-feat-card:hover{box-shadow:0 2px 12px rgba(0,0,0,.08)}
        .rm-feat-header{display:flex;align-items:center;gap:.75rem;padding:.6rem .85rem;cursor:pointer;user-select:none}
        .rm-feat-id{width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.7rem;font-weight:700;color:#fff;flex-shrink:0}
        .rm-feat-name{font-weight:600;font-size:.88rem;flex:1}
        .rm-feat-dep{font-size:.72rem;color:#6c757d;margin-top:.15rem}
        .rm-effort-pill{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.65rem;font-weight:800;color:#fff;flex-shrink:0}
        .rm-feat-detail{display:none;border-top:1px solid rgba(0,0,0,.06);padding:1rem 1.15rem;background:#fafbfc;font-size:.85rem}
        .rm-feat-detail.open{display:block}
        .rm-feat-detail h6{font-size:.78rem;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#64748b;margin:1rem 0 .4rem;padding-bottom:.25rem;border-bottom:1px solid #e2e8f0}
        .rm-feat-detail h6:first-child{margin-top:0}
        .rm-feat-detail ul{margin:0 0 .5rem;padding-left:1.25rem;font-size:.82rem;line-height:1.65}
        .rm-feat-detail ul li{margin-bottom:.15rem}
        .rm-feat-detail .rm-mockup{background:#1e293b;color:#94a3b8;border-radius:.5rem;padding:.75rem 1rem;font-family:'Cascadia Code','Fira Code',monospace;font-size:.72rem;line-height:1.5;white-space:pre;overflow-x:auto;margin:.5rem 0}
        .rm-feat-detail .rm-tag{display:inline-block;padding:.1rem .45rem;border-radius:2rem;font-size:.68rem;font-weight:600;margin:.1rem .15rem .1rem 0}
        .rm-feat-detail .rm-rule{padding:.35rem .6rem;background:#fff7ed;border-left:3px solid #f59e0b;margin-bottom:.3rem;border-radius:0 .25rem .25rem 0;font-size:.79rem}
        .rm-feat-detail .rm-ac{padding:.35rem .6rem;background:#f0fdf4;border-left:3px solid #22c55e;margin-bottom:.3rem;border-radius:0 .25rem .25rem 0;font-size:.79rem}
        .rm-filter-btn{border-radius:2rem;font-size:.78rem;padding:.3rem .85rem;border:1.5px solid;font-weight:600;cursor:pointer;transition:all .15s;background:transparent}
        .rm-filter-btn.active{color:#fff !important}
        .rm-filter-btn:hover:not(.active){opacity:.8}
        .rm-expand-all{font-size:.78rem;cursor:pointer;color:#6366f1;font-weight:600;border:none;background:transparent;padding:.25rem .5rem;border-radius:.25rem;transition:background .15s}
        .rm-expand-all:hover{background:#eef2ff}
        [data-theme="dark"] .rm-feat-card{background:var(--card-bg);border-color:var(--border-color)}
        [data-theme="dark"] .rm-feat-detail{background:var(--neutral-bg)}
        [data-theme="dark"] .rm-feat-detail h6{color:#94a3b8;border-bottom-color:var(--border-color)}
        [data-theme="dark"] .rm-feat-detail .rm-mockup{background:#0f172a;color:#cbd5e1}
        [data-theme="dark"] .rm-feat-detail .rm-rule{background:rgba(245,158,11,.1);border-left-color:#f59e0b}
        [data-theme="dark"] .rm-feat-detail .rm-ac{background:rgba(34,197,94,.1);border-left-color:#22c55e}
        @media(max-width:767px){.rm-stats-grid{flex-wrap:wrap}.rm-stat-card{flex:1 1 45%!important}}
    </style>

    <div class="d-flex flex-wrap justify-content-between align-items-center pt-3 pb-2 mb-3 gap-2">
        <div>
            <h1 class="h3 mb-1"><i class="bi bi-map me-2"></i>Feature Roadmap</h1>
            <p class="text-muted mb-0" style="font-size:.85rem">Development progress tracker â€” ${total} features across ${cats.length} categories</p>
        </div>
        <span class="badge bg-primary-subtle text-primary fs-6"><i class="bi bi-calendar3 me-1"></i>Updated April 2026</span>
    </div>

    <!-- Stats Row -->
    <div class="d-flex gap-3 mb-4 rm-stats-grid">
        <div class="rm-stat-card flex-fill" style="background:linear-gradient(135deg,#e8f5e9,#c8e6c9);border:1px solid #a5d6a7">
            <div class="rm-stat-num" style="color:#2e7d32">${done}</div>
            <div class="rm-stat-label" style="color:#2e7d32">Completed</div>
        </div>
        <div class="rm-stat-card flex-fill" style="background:linear-gradient(135deg,#fff8e1,#ffecb3);border:1px solid #ffe082">
            <div class="rm-stat-num" style="color:#f57f17">${partial}</div>
            <div class="rm-stat-label" style="color:#f57f17">In Progress</div>
        </div>
        <div class="rm-stat-card flex-fill" style="background:linear-gradient(135deg,#f5f5f5,#e0e0e0);border:1px solid #bdbdbd">
            <div class="rm-stat-num" style="color:#616161">${todo}</div>
            <div class="rm-stat-label" style="color:#616161">Planned</div>
        </div>
        <div class="rm-stat-card flex-fill" style="background:linear-gradient(135deg,#e3f2fd,#bbdefb);border:1px solid #90caf9">
            <div class="rm-stat-num" style="color:#1565c0">${thirdParty}</div>
            <div class="rm-stat-label" style="color:#1565c0">Need 3rd Party</div>
        </div>
        <div class="rm-stat-card flex-fill d-flex align-items-center justify-content-center" style="background:linear-gradient(135deg,#ede7f6,#d1c4e9);border:1px solid #b39ddb">
            <div class="rm-progress-ring">
                <svg width="110" height="110" viewBox="0 0 110 110">
                    <circle cx="55" cy="55" r="48" stroke="#e0e0e0" stroke-width="9" fill="none"/>
                    <circle cx="55" cy="55" r="48" stroke="#4527a0" stroke-width="9" fill="none"
                        stroke-dasharray="${2 * Math.PI * 48}" stroke-dashoffset="${2 * Math.PI * 48 * (1 - pctDone/100)}"
                        stroke-linecap="round" style="transition:stroke-dashoffset .8s ease"/>
                </svg>
                <div class="pct" style="color:#4527a0">${pctDone}%</div>
            </div>
        </div>
    </div>

    <!-- Filters -->
    <div class="d-flex flex-wrap gap-2 mb-4 align-items-center">
        <span class="fw-bold me-1" style="font-size:.85rem"><i class="bi bi-funnel me-1"></i>Filter:</span>
        <button class="rm-filter-btn active" data-filter="all" style="border-color:#4527a0;color:#4527a0;background:#4527a0;color:#fff">All (${total})</button>
        <button class="rm-filter-btn" data-filter="done" style="border-color:#2e7d32;color:#2e7d32">Completed (${done})</button>
        <button class="rm-filter-btn" data-filter="partial" style="border-color:#f57f17;color:#f57f17">In Progress (${partial})</button>
        <button class="rm-filter-btn" data-filter="todo" style="border-color:#616161;color:#616161">Planned (${todo})</button>
        <button class="rm-filter-btn" data-filter="3rdparty" style="border-color:#d32f2f;color:#d32f2f">3rd Party (${thirdParty})</button>
        <div class="ms-auto d-flex gap-2 align-items-center">
            <button class="rm-expand-all" id="rm-toggle-all"><i class="bi bi-arrows-expand me-1"></i>Expand All Planned</button>
            <input type="text" class="form-control form-control-sm" id="rm-search" placeholder="Search features..." style="width:220px;border-radius:2rem">
        </div>
    </div>

    <!-- Category Sections -->
    <div id="rm-body"></div>

    <!-- Effort & Complexity Legend -->
    <div class="card mt-4 mb-3">
        <div class="card-body py-2 px-3" style="font-size:.78rem">
            <div class="d-flex flex-wrap gap-4 align-items-center mb-1">
                <span class="fw-bold">Effort Scale:</span>
                <span><span class="rm-effort-pill d-inline-flex" style="background:#28a745;width:20px;height:20px;font-size:.6rem">S</span> Small (1â€“2 days)</span>
                <span><span class="rm-effort-pill d-inline-flex" style="background:#fd7e14;width:20px;height:20px;font-size:.6rem">M</span> Medium (3â€“5 days)</span>
                <span><span class="rm-effort-pill d-inline-flex" style="background:#dc3545;width:20px;height:20px;font-size:.6rem">L</span> Large (1â€“2 weeks)</span>
            </div>
            <div class="d-flex flex-wrap gap-4 align-items-center">
                <span class="fw-bold">Complexity:</span>
                <span><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#28a745;margin-right:3px"></span>Low</span>
                <span><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#fd7e14;margin-right:3px"></span>Medium</span>
                <span><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#dc3545;margin-right:3px"></span>High</span>
                <span class="ms-3"><i class="bi bi-box-arrow-up-right me-1 text-danger"></i>= Requires 3rd party service</span>
                <span class="ms-2"><i class="bi bi-chevron-down me-1"></i>Click any planned feature to expand details</span>
            </div>
        </div>
    </div>`;

    // â”€â”€ Render categories â”€â”€
    const bodyEl = document.getElementById('rm-body');

    cats.forEach(cat => {
        const cc = CAT_COLORS[cat] || { bg:'#f5f5f5', border:'#999', icon:'folder', accent:'#333' };
        const features = ROADMAP_DATA.filter(f => f.cat === cat);
        const catDone = features.filter(f => f.status === 'done').length;

        const section = document.createElement('div');
        section.className = 'rm-cat-section mb-3';
        section.dataset.cat = cat;

        const featureCardsHTML = features.map(f => {
            const sc = STATUS_CFG[f.status];
            const ec = EFFORT_CFG[f.effort] || EFFORT_CFG['-'];
            const has3rd = (f.dep || '').toLowerCase().includes('3rd party');
            const isPlanned = f.status === 'todo' || f.status === 'partial';
            const complexityHTML = f.complexity ? `<span class="rm-tag" style="background:${COMPLEXITY_COLORS[f.complexity]}22;color:${COMPLEXITY_COLORS[f.complexity]};border:1px solid ${COMPLEXITY_COLORS[f.complexity]}44">${f.complexity} Complexity</span>` : '';

            let detailHTML = '';
            if (isPlanned && (f.capabilities || f.howTo || f.businessRules || f.acceptanceCriteria || f.mockup || f.niceToHave || f.impactedModules?.length)) {
                detailHTML = `<div class="rm-feat-detail" data-detail="${f.id}">`;
                // Description
                if (f.desc) detailHTML += `<p style="margin:0 0 .75rem;color:#475569">${sanitize(f.desc)}</p>`;
                // Complexity
                if (f.complexity) detailHTML += `<div class="mb-2">${complexityHTML}</div>`;
                // Capabilities
                if (f.capabilities?.length) {
                    detailHTML += `<h6><i class="bi bi-check2-all me-1"></i>Capabilities</h6><ul>${f.capabilities.map(c => `<li>${sanitize(c)}</li>`).join('')}</ul>`;
                }
                // How to implement
                if (f.howTo) {
                    detailHTML += `<h6><i class="bi bi-wrench me-1"></i>Implementation Approach</h6><p style="margin:0 0 .5rem;line-height:1.6">${sanitize(f.howTo)}</p>`;
                }
                // Impacted modules
                if (f.impactedModules?.length) {
                    detailHTML += `<h6><i class="bi bi-diagram-3 me-1"></i>Impacted Modules</h6><div class="mb-2">${f.impactedModules.map(m => `<span class="rm-tag" style="background:#e0e7ff;color:#3730a3;border:1px solid #c7d2fe">${sanitize(m)}</span>`).join('')}</div>`;
                }
                // Business Rules
                if (f.businessRules?.length) {
                    detailHTML += `<h6><i class="bi bi-journal-text me-1"></i>Business Rules</h6>${f.businessRules.map((r,i) => `<div class="rm-rule"><strong>BR-${f.id}.${i+1}:</strong> ${sanitize(r)}</div>`).join('')}`;
                }
                // Acceptance Criteria
                if (f.acceptanceCriteria?.length) {
                    detailHTML += `<h6><i class="bi bi-check-circle me-1"></i>Acceptance Criteria</h6>${f.acceptanceCriteria.map((a,i) => `<div class="rm-ac"><strong>AC-${f.id}.${i+1}:</strong> ${sanitize(a)}</div>`).join('')}`;
                }
                // Nice to Have
                if (f.niceToHave?.length) {
                    detailHTML += `<h6><i class="bi bi-stars me-1"></i>Nice to Have</h6><ul style="color:#6b7280">${f.niceToHave.map(n => `<li>${sanitize(n)}</li>`).join('')}</ul>`;
                }
                // Mockup
                if (f.mockup) {
                    detailHTML += `<h6><i class="bi bi-window me-1"></i>UI Mockup</h6><div class="rm-mockup">${sanitize(f.mockup)}</div>`;
                }
                detailHTML += '</div>';
            } else if (f.status === 'done' && f.capabilities?.length) {
                // Completed features: show capabilities in expandable detail
                detailHTML = `<div class="rm-feat-detail" data-detail="${f.id}">`;
                if (f.desc) detailHTML += `<p style="margin:0 0 .75rem;color:#475569">${sanitize(f.desc)}</p>`;
                detailHTML += `<h6><i class="bi bi-check2-all me-1"></i>Current Capabilities</h6><ul>${f.capabilities.map(c => `<li>${sanitize(c)}</li>`).join('')}</ul>`;
                if (f.niceToHave?.length) {
                    detailHTML += `<h6><i class="bi bi-stars me-1"></i>Future Enhancements</h6><ul style="color:#6b7280">${f.niceToHave.map(n => `<li>${sanitize(n)}</li>`).join('')}</ul>`;
                }
                detailHTML += '</div>';
            }

            return `<div class="rm-feat-card" data-status="${f.status}" data-third="${has3rd ? '1' : '0'}" data-name="${f.name.toLowerCase()}" data-fid="${f.id}">
                <div class="rm-feat-header">
                    <div class="rm-feat-id" style="background:${cc.accent}">${f.id}</div>
                    <i class="bi bi-${f.icon}" style="font-size:1rem;color:${cc.accent};flex-shrink:0"></i>
                    <div style="flex:1;min-width:0">
                        <div class="rm-feat-name">${sanitize(f.name)}</div>
                        ${f.dep ? `<div class="rm-feat-dep">${has3rd ? '<i class="bi bi-box-arrow-up-right text-danger me-1"></i>' : '<i class="bi bi-info-circle me-1"></i>'}${sanitize(f.dep)}</div>` : ''}
                    </div>
                    ${complexityHTML}
                    <span class="badge bg-${sc.badge}" style="font-size:.7rem" title="${sc.label}"><i class="bi bi-${sc.icon} me-1"></i>${sc.label}</span>
                    <div class="rm-effort-pill" style="background:${ec.color}" title="Effort: ${ec.tip}">${ec.label}</div>
                    ${detailHTML ? '<i class="bi bi-chevron-down" style="font-size:.75rem;color:#94a3b8;transition:transform .2s;flex-shrink:0"></i>' : ''}
                </div>
                ${detailHTML}
            </div>`;
        }).join('');

        section.innerHTML = `
            <div class="rm-cat-header" style="background:${cc.bg};border:1.5px solid ${cc.border};color:${cc.accent}" data-toggle-cat>
                <i class="bi bi-${cc.icon}" style="font-size:1.1rem"></i>
                ${cat}
                <span class="cat-stats">${catDone}/${features.length} done</span>
                <i class="bi bi-chevron-down ms-1" style="font-size:.75rem;transition:transform .2s"></i>
            </div>
            <div class="rm-cat-features">${featureCardsHTML}</div>`;
        bodyEl.appendChild(section);
    });

    // â”€â”€ Feature detail expand/collapse â”€â”€
    bodyEl.querySelectorAll('.rm-feat-header').forEach(hdr => {
        const detail = hdr.nextElementSibling;
        if (!detail || !detail.classList.contains('rm-feat-detail')) return;
        hdr.style.cursor = 'pointer';
        hdr.addEventListener('click', () => {
            const isOpen = detail.classList.toggle('open');
            const chevron = hdr.querySelector('.bi-chevron-down, .bi-chevron-up');
            if (isOpen) {
                chevron?.classList.replace('bi-chevron-down', 'bi-chevron-up');
            } else {
                chevron?.classList.replace('bi-chevron-up', 'bi-chevron-down');
            }
        });
    });

    // â”€â”€ Category collapse toggles â”€â”€
    bodyEl.querySelectorAll('[data-toggle-cat]').forEach(hdr => {
        hdr.addEventListener('click', () => {
            const features = hdr.nextElementSibling;
            const chevron = hdr.querySelector('.bi-chevron-down, .bi-chevron-up');
            if (features.style.display === 'none') {
                features.style.display = '';
                chevron?.classList.replace('bi-chevron-up', 'bi-chevron-down');
            } else {
                features.style.display = 'none';
                chevron?.classList.replace('bi-chevron-down', 'bi-chevron-up');
            }
        });
    });

    // â”€â”€ Expand All Planned toggle â”€â”€
    let allExpanded = false;
    document.getElementById('rm-toggle-all')?.addEventListener('click', function() {
        allExpanded = !allExpanded;
        bodyEl.querySelectorAll('.rm-feat-detail').forEach(d => {
            const card = d.closest('.rm-feat-card');
            if (card?.dataset.status === 'todo' || card?.dataset.status === 'partial') {
                d.classList.toggle('open', allExpanded);
                const chevron = d.previousElementSibling?.querySelector('.bi-chevron-down, .bi-chevron-up');
                if (allExpanded) chevron?.classList.replace('bi-chevron-down', 'bi-chevron-up');
                else chevron?.classList.replace('bi-chevron-up', 'bi-chevron-down');
            }
        });
        this.innerHTML = allExpanded
            ? '<i class="bi bi-arrows-collapse me-1"></i>Collapse All'
            : '<i class="bi bi-arrows-expand me-1"></i>Expand All Planned';
    });

    // â”€â”€ Filter buttons â”€â”€
    const filterBtns = container.querySelectorAll('.rm-filter-btn');
    const applyFilter = () => {
        const active = container.querySelector('.rm-filter-btn.active');
        const f = active?.dataset.filter || 'all';
        const q = (document.getElementById('rm-search')?.value || '').toLowerCase();
        bodyEl.querySelectorAll('.rm-feat-card').forEach(card => {
            let show = true;
            if (f === 'done')     show = card.dataset.status === 'done';
            if (f === 'partial')  show = card.dataset.status === 'partial';
            if (f === 'todo')     show = card.dataset.status === 'todo';
            if (f === '3rdparty') show = card.dataset.third === '1';
            if (q && show)        show = card.dataset.name.includes(q);
            card.style.display = show ? '' : 'none';
        });
        bodyEl.querySelectorAll('.rm-cat-section').forEach(sec => {
            const visible = sec.querySelectorAll('.rm-feat-card:not([style*="display: none"])').length;
            sec.style.display = visible ? '' : 'none';
        });
    };

    filterBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            filterBtns.forEach(b => {
                b.classList.remove('active');
                b.style.background = 'transparent';
                b.style.color = b.style.borderColor;
            });
            btn.classList.add('active');
            btn.style.background = btn.style.borderColor;
            btn.style.color = '#fff';
            applyFilter();
        });
    });

    document.getElementById('rm-search')?.addEventListener('input', applyFilter);
};

})();
