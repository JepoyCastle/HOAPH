// Extracted from js/admin_tools.js — Backup & Export page.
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
