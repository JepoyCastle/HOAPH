/**
 * QR Gate Pass Module
 *
 * Lifecycle: create → approve → active → used/expired/revoked
 * QR rendering uses a lightweight client-side library (qrcode.js or built-in canvas).
 */

// ── State ──────────────────────────────────────────────────────────────────
App.gatePassState = {
    allData: [],
    currentPage: 1,
    rowsPerPage: 20,
    filterStatus: '',
    filterType: '',
    filterDate: '',
    scanLog: [],
    activeTab: 'passes' // 'passes' | 'log'
};

// ── Constants ──────────────────────────────────────────────────────────────
const GATE_PASS_TYPES = {
    visitor:    { label: 'Visitor',     icon: 'bi-person',        color: 'primary' },
    delivery:   { label: 'Delivery',    icon: 'bi-box-seam',      color: 'info' },
    contractor: { label: 'Contractor',  icon: 'bi-wrench',        color: 'warning' },
    move_in:    { label: 'Move In',     icon: 'bi-truck',         color: 'success' },
    move_out:   { label: 'Move Out',    icon: 'bi-box-arrow-right', color: 'danger' },
    other:      { label: 'Other',       icon: 'bi-three-dots',    color: 'secondary' }
};

const GATE_STATUS_BADGES = {
    pending:  'bg-warning text-dark',
    active:   'bg-success',
    used:     'bg-info',
    expired:  'bg-secondary',
    revoked:  'bg-danger'
};

// ── Main Render ────────────────────────────────────────────────────────────
App.renderGatePassPage = async function(container) {
    if (!this.hasAccess('gate_log')) return this.renderAccessDenied(container);
    if (!this.isModuleEnabled('gate_passes')) return this.renderModuleDisabled(container, 'gate_passes');

    const st = this.gatePassState;
    const canEdit = this.hasAccess('gate_pass_edit');
    const canCreate = this.hasAccess('gate_log');

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-qr-code me-2"></i>Gate Pass Management</h1>
                <small class="text-muted">QR-based visitor and service access control</small>
            </div>
            <div class="d-flex gap-2">
                ${canCreate ? `<button class="btn btn-primary btn-sm" id="gp-create-btn"><i class="bi bi-plus-circle me-1"></i>New Pass</button>` : ''}
                ${canEdit ? `<button class="btn btn-outline-info btn-sm" id="gp-scan-btn"><i class="bi bi-upc-scan me-1"></i>Scan Pass</button>` : ''}
            </div>
        </div>

        <!-- Tab Toggle -->
        <ul class="nav nav-tabs mb-3" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link ${st.activeTab === 'passes' ? 'active' : ''}" id="gp-tab-passes" type="button" role="tab" aria-selected="${st.activeTab === 'passes'}">
                    <i class="bi bi-card-list me-1"></i>Gate Passes
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link ${st.activeTab === 'log' ? 'active' : ''}" id="gp-tab-log" type="button" role="tab" aria-selected="${st.activeTab === 'log'}">
                    <i class="bi bi-clock-history me-1"></i>Scan Log
                </button>
            </li>
        </ul>

        <!-- Filters -->
        <div class="card shadow-sm border-0 mb-3" id="gp-filters-card">
            <div class="card-body py-2">
                <div class="row g-2 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label form-label-sm mb-1" for="gp-filter-type">Type</label>
                        <select id="gp-filter-type" class="form-select form-select-sm" aria-label="Filter by pass type">
                            <option value="">All Types</option>
                            ${Object.entries(GATE_PASS_TYPES).map(([k, v]) => `<option value="${k}" ${st.filterType === k ? 'selected' : ''}>${v.label}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label form-label-sm mb-1" for="gp-filter-status">Status</label>
                        <select id="gp-filter-status" class="form-select form-select-sm" aria-label="Filter by status">
                            <option value="">All Statuses</option>
                            ${Object.keys(GATE_STATUS_BADGES).map(s => `<option value="${s}" ${st.filterStatus === s ? 'selected' : ''}>${s.charAt(0).toUpperCase() + s.slice(1)}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label form-label-sm mb-1" for="gp-filter-date">Date</label>
                        <input type="date" id="gp-filter-date" class="form-control form-control-sm" value="${st.filterDate}" aria-label="Filter by date">
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button class="btn btn-sm btn-outline-primary flex-fill" id="gp-apply-filter"><i class="bi bi-funnel"></i> Filter</button>
                        <button class="btn btn-sm btn-outline-secondary flex-fill" id="gp-reset-filter"><i class="bi bi-x-circle"></i> Reset</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Content -->
        <div id="gp-content" role="region" aria-label="Gate pass content">
            <div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading...</span></div></div>
        </div>`;

    // Wire tabs
    container.querySelector('#gp-tab-passes').addEventListener('click', () => {
        st.activeTab = 'passes';
        this.renderGatePassPage(container);
    });
    container.querySelector('#gp-tab-log').addEventListener('click', () => {
        st.activeTab = 'log';
        this.renderGatePassPage(container);
    });

    // Wire filters
    container.querySelector('#gp-apply-filter')?.addEventListener('click', () => {
        st.filterType = container.querySelector('#gp-filter-type').value;
        st.filterStatus = container.querySelector('#gp-filter-status').value;
        st.filterDate = container.querySelector('#gp-filter-date').value;
        st.currentPage = 1;
        if (st.activeTab === 'passes') this._gpLoadPasses(container);
        else this._gpLoadScanLog(container);
    });
    container.querySelector('#gp-reset-filter')?.addEventListener('click', () => {
        st.filterType = ''; st.filterStatus = ''; st.filterDate = ''; st.currentPage = 1;
        container.querySelector('#gp-filter-type').value = '';
        container.querySelector('#gp-filter-status').value = '';
        container.querySelector('#gp-filter-date').value = '';
        if (st.activeTab === 'passes') this._gpLoadPasses(container);
        else this._gpLoadScanLog(container);
    });

    // Wire buttons
    container.querySelector('#gp-create-btn')?.addEventListener('click', () => this._gpShowCreateModal());
    container.querySelector('#gp-scan-btn')?.addEventListener('click', () => this._gpShowScanModal());

    // Load content
    if (st.activeTab === 'passes') await this._gpLoadPasses(container);
    else await this._gpLoadScanLog(container);
};

// ── Load Passes ────────────────────────────────────────────────────────────
App._gpLoadPasses = async function(container) {
    const st = this.gatePassState;
    const contentEl = container.querySelector('#gp-content');
    if (!contentEl) return;

    contentEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading...</span></div></div>`;

    const params = {};
    if (st.filterType) params.pass_type = st.filterType;
    if (st.filterStatus) params.status = st.filterStatus;
    if (st.filterDate) params.date = st.filterDate;

    const result = await this.api('get_gate_passes', params, 'GET');
    if (!result) {
        contentEl.innerHTML = `<div class="text-center py-5 text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load gate passes.</div>`;
        return;
    }

    const data = result.data || [];
    if (data.length === 0) {
        contentEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-qr-code fs-1 d-block mb-2"></i><p class="mb-1">No gate passes found.</p><small>Create a new pass to get started.</small></div>`;
        return;
    }

    const canEdit = this.hasAccess('gate_pass_edit');
    const start = (st.currentPage - 1) * st.rowsPerPage;
    const page = data.slice(start, start + st.rowsPerPage);
    const totalPages = Math.ceil(data.length / st.rowsPerPage);

    contentEl.innerHTML = `
        <div class="row g-3">
            ${page.map(p => {
                const typeInfo = GATE_PASS_TYPES[p.pass_type] || GATE_PASS_TYPES.other;
                const isExpired = p.valid_until && new Date(p.valid_until) < new Date();
                const statusClass = GATE_STATUS_BADGES[p.status] || 'bg-secondary';
                return `
                <div class="col-md-6 col-lg-4">
                    <div class="card shadow-sm border-0 h-100 gp-pass-card" data-id="${p.id}" role="button" tabindex="0" aria-label="View gate pass for ${this.sanitizeHTML(p.visitor_name)}">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <div>
                                    <span class="badge bg-${typeInfo.color} bg-opacity-75 me-1"><i class="bi ${typeInfo.icon} me-1"></i>${typeInfo.label}</span>
                                    <span class="badge ${statusClass}">${this.sanitizeHTML(p.status)}</span>
                                </div>
                                <small class="text-muted">#${p.id}</small>
                            </div>
                            <h6 class="card-title mb-1"><i class="bi bi-person me-1"></i>${this.sanitizeHTML(p.visitor_name)}</h6>
                            <p class="text-muted small mb-2">Blk ${this.sanitizeHTML(String(p.block || ''))} Lot ${this.sanitizeHTML(String(p.lot || ''))} ${typeof App.renderStandingPill === 'function' ? App.renderStandingPill(p, { size: 'sm' }) : ''} &mdash; ${this.sanitizeHTML(p.owner_name || '')}</p>
                            <div class="d-flex justify-content-between align-items-center small">
                                <span ${isExpired ? 'class="text-danger"' : ''}><i class="bi bi-calendar3 me-1"></i>${this.sanitizeHTML(p.valid_from || '')} — ${this.sanitizeHTML(p.valid_until || '')}</span>
                                <span><i class="bi bi-door-open me-1"></i>${p.entry_count || 0}/${p.max_entries || 1}</span>
                            </div>
                        </div>
                        <div class="card-footer bg-transparent d-flex justify-content-end gap-1 py-1">
                            <button class="btn btn-sm btn-outline-primary gp-qr-btn" data-id="${p.id}" title="Show QR Code" aria-label="Show QR Code"><i class="bi bi-qr-code"></i></button>
                            ${canEdit && p.status === 'pending' ? `<button class="btn btn-sm btn-outline-success gp-approve-btn" data-id="${p.id}" title="Approve" aria-label="Approve"><i class="bi bi-check-lg"></i></button>` : ''}
                            ${canEdit && ['pending','active'].includes(p.status) ? `<button class="btn btn-sm btn-outline-danger gp-revoke-btn" data-id="${p.id}" title="Revoke" aria-label="Revoke"><i class="bi bi-x-lg"></i></button>` : ''}
                        </div>
                    </div>
                </div>`;
            }).join('')}
        </div>
        ${totalPages > 1 ? this._gpPagination(st.currentPage, totalPages) : ''}`;

    // Wire card clicks
    contentEl.querySelectorAll('.gp-pass-card').forEach(card => {
        card.addEventListener('click', (e) => {
            if (e.target.closest('button')) return;
            this._gpShowDetailModal(Number.parseInt(card.dataset.id, 10));
        });
        card.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); card.click(); }
        });
    });

    contentEl.querySelectorAll('.gp-qr-btn').forEach(btn => {
        btn.addEventListener('click', (e) => { e.stopPropagation(); this._gpShowQrModal(Number.parseInt(btn.dataset.id, 10)); });
    });
    contentEl.querySelectorAll('.gp-approve-btn').forEach(btn => {
        btn.addEventListener('click', async (e) => {
            e.stopPropagation();
            if (!confirm('Approve this gate pass?')) return;
            const res = await this.api('approve_gate_pass', { id: Number.parseInt(btn.dataset.id, 10) });
            if (res) { this.showToast(res.message, 'success'); this._gpLoadPasses(container); }
        });
    });
    contentEl.querySelectorAll('.gp-revoke-btn').forEach(btn => {
        btn.addEventListener('click', async (e) => {
            e.stopPropagation();
            const reason = prompt('Reason for revoking (optional):');
            if (reason === null) return;
            const res = await this.api('revoke_gate_pass', { id: Number.parseInt(btn.dataset.id, 10), reason });
            if (res) { this.showToast(res.message, 'success'); this._gpLoadPasses(container); }
        });
    });

    // Pagination
    contentEl.querySelectorAll('.gp-page-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            st.currentPage = Number.parseInt(btn.dataset.page, 10);
            this._gpLoadPasses(container);
        });
    });
};

// ── Load Scan Log ──────────────────────────────────────────────────────────
App._gpLoadScanLog = async function(container) {
    const contentEl = container.querySelector('#gp-content');
    if (!contentEl) return;

    contentEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading...</span></div></div>`;

    const params = {};
    if (this.gatePassState.filterDate) params.date = this.gatePassState.filterDate;

    const result = await this.api('get_gate_pass_log', params, 'GET');
    if (!result) {
        contentEl.innerHTML = `<div class="text-center py-5 text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load scan log.</div>`;
        return;
    }

    const data = result.data || [];
    if (data.length === 0) {
        contentEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-clock-history fs-1 d-block mb-2"></i><p class="mb-0">No scan records found.</p></div>`;
        return;
    }

    contentEl.innerHTML = `
        <div class="table-responsive">
            <table class="table table-hover table-sm" aria-label="Gate pass scan log">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Time</th>
                        <th scope="col">Visitor</th>
                        <th scope="col">Type</th>
                        <th scope="col">Property</th>
                        <th scope="col">Scan Type</th>
                        <th scope="col">Method</th>
                        <th scope="col">Guard</th>
                    </tr>
                </thead>
                <tbody>
                    ${data.map(s => `
                        <tr>
                            <td><small>${new Date(s.scanned_at).toLocaleString()}</small></td>
                            <td>${this.sanitizeHTML(s.visitor_name)}</td>
                            <td><span class="badge bg-${(GATE_PASS_TYPES[s.pass_type]?.color) || 'secondary'} bg-opacity-75">${this.sanitizeHTML(GATE_PASS_TYPES[s.pass_type]?.label || s.pass_type)}</span></td>
                            <td>Blk ${this.sanitizeHTML(String(s.block || ''))} Lot ${this.sanitizeHTML(String(s.lot || ''))} ${typeof App.renderStandingPill === 'function' ? App.renderStandingPill(s, { size: 'sm' }) : ''}</td>
                            <td><span class="badge ${s.scan_type === 'entry' ? 'bg-success' : 'bg-warning text-dark'}">${this.sanitizeHTML(s.scan_type)}</span></td>
                            <td>${this.sanitizeHTML(s.scan_method || '-')}</td>
                            <td>${this.sanitizeHTML(s.guard_name || '-')}</td>
                        </tr>
                    `).join('')}
                </tbody>
            </table>
        </div>`;
};

// ── Pagination ─────────────────────────────────────────────────────────────
App._gpPagination = function(current, total) {
    let html = '<nav aria-label="Gate pass pagination"><ul class="pagination pagination-sm justify-content-center mt-3 mb-2">';
    html += `<li class="page-item ${current <= 1 ? 'disabled' : ''}"><a class="page-link gp-page-btn" href="#" data-page="${current - 1}" aria-label="Previous">&laquo;</a></li>`;
    for (let i = 1; i <= total; i++) {
        if (total > 7 && Math.abs(i - current) > 2 && i !== 1 && i !== total) {
            if (i === 2 || i === total - 1) html += '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            continue;
        }
        html += `<li class="page-item ${i === current ? 'active' : ''}"><a class="page-link gp-page-btn" href="#" data-page="${i}">${i}</a></li>`;
    }
    html += `<li class="page-item ${current >= total ? 'disabled' : ''}"><a class="page-link gp-page-btn" href="#" data-page="${current + 1}" aria-label="Next">&raquo;</a></li>`;
    html += '</ul></nav>';
    return html;
};

// ── Create Modal ───────────────────────────────────────────────────────────
App._gpShowCreateModal = async function() {
    const propertiesData = await this.api('get_data', { type: 'properties_for_forms' }, 'GET');
    if (!propertiesData) return;

    const propertyOptions = propertiesData.data.map(p => {
        const ownerName = [p.first_name, p.last_name].filter(Boolean).join(' ').trim() || 'No owner';
        return `<option value="${p.id}">Block ${p.block} Lot ${p.lot} — ${ownerName}</option>`;
    }).join('');

    const now = new Date();
    const defaultFrom = now.toISOString().slice(0, 16);
    const tomorrow = new Date(now.getTime() + 24 * 60 * 60 * 1000);
    const defaultUntil = tomorrow.toISOString().slice(0, 16);

    const modalHtml = `
        <div class="modal fade" id="gp-create-modal" tabindex="-1" aria-labelledby="gp-create-title" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="gp-create-title"><i class="bi bi-plus-circle me-2"></i>New Gate Pass</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="gp-create-form">
                        <div class="modal-body">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="gp-property" class="form-label">Property <span class="text-danger" aria-hidden="true">*</span></label>
                                    <select id="gp-property" name="property_id" class="form-select" required aria-required="true">${propertyOptions}</select>
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-type" class="form-label">Pass Type <span class="text-danger" aria-hidden="true">*</span></label>
                                    <select id="gp-type" name="pass_type" class="form-select" required aria-required="true">
                                        ${Object.entries(GATE_PASS_TYPES).map(([k, v]) => `<option value="${k}">${v.label}</option>`).join('')}
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-visitor" class="form-label">Visitor Name <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="text" id="gp-visitor" name="visitor_name" class="form-control" required aria-required="true" maxlength="120">
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-entries" class="form-label">Max Entries</label>
                                    <input type="number" id="gp-entries" name="max_entries" class="form-control" value="1" min="1" max="100">
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-from" class="form-label">Valid From <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="datetime-local" id="gp-from" name="valid_from" class="form-control" value="${defaultFrom}" required aria-required="true">
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-until" class="form-label">Valid Until <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="datetime-local" id="gp-until" name="valid_until" class="form-control" value="${defaultUntil}" required aria-required="true">
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-id-type" class="form-label">ID Type <small class="text-muted">(optional)</small></label>
                                    <input type="text" id="gp-id-type" name="visitor_id_type" class="form-control" placeholder="e.g., Driver's License" maxlength="50">
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-id-ref" class="form-label">ID Reference <small class="text-muted">(optional)</small></label>
                                    <input type="text" id="gp-id-ref" name="visitor_id_ref" class="form-control" maxlength="50">
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-vehicle" class="form-label">Vehicle Plate <small class="text-muted">(optional)</small></label>
                                    <input type="text" id="gp-vehicle" name="vehicle_plate" class="form-control" maxlength="20">
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-purpose" class="form-label">Purpose <small class="text-muted">(optional)</small></label>
                                    <input type="text" id="gp-purpose" name="purpose" class="form-control" maxlength="200">
                                </div>
                                <div class="col-12">
                                    <label for="gp-notes" class="form-label">Notes <small class="text-muted">(optional)</small></label>
                                    <textarea id="gp-notes" name="notes" class="form-control" rows="2" maxlength="500"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary"><i class="bi bi-qr-code me-1"></i>Create Pass</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>`;

    const existing = document.getElementById('gp-create-modal');
    if (existing) existing.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('gp-create-modal'));
    modal.show();

    document.getElementById('gp-create-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const payload = Object.fromEntries(new FormData(e.target));
        const res = await this.api('create_gate_pass', payload);
        if (res) {
            modal.hide();
            this.showToast(res.message || 'Gate pass created.', 'success');
            this.gatePassState.allData = [];
            this.router();
        }
    });
};

// ── Detail Modal ───────────────────────────────────────────────────────────
App._gpShowDetailModal = async function(id) {
    const result = await this.api('get_gate_pass_detail', { id }, 'GET');
    if (!result) return;
    const p = result.data;
    const typeInfo = GATE_PASS_TYPES[p.pass_type] || GATE_PASS_TYPES.other;

    let scansHtml = '';
    if (p.scans && p.scans.length) {
        scansHtml = `
            <hr><h6>Scan History</h6>
            <div class="table-responsive">
                <table class="table table-sm" aria-label="Scan history for pass #${p.id}">
                    <thead class="table-light"><tr><th scope="col">Time</th><th scope="col">Type</th><th scope="col">Method</th><th scope="col">Location</th><th scope="col">Guard</th></tr></thead>
                    <tbody>
                        ${p.scans.map(s => `
                            <tr>
                                <td><small>${new Date(s.scanned_at).toLocaleString()}</small></td>
                                <td><span class="badge ${s.scan_type === 'entry' ? 'bg-success' : 'bg-warning text-dark'}">${this.sanitizeHTML(s.scan_type)}</span></td>
                                <td>${this.sanitizeHTML(s.scan_method || '-')}</td>
                                <td>${this.sanitizeHTML(s.scan_location || '-')}</td>
                                <td>${this.sanitizeHTML(s.guard_name || '-')}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            </div>`;
    }

    const modalHtml = `
        <div class="modal fade" id="gp-detail-modal" tabindex="-1" aria-labelledby="gp-detail-title" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="gp-detail-title"><i class="bi ${typeInfo.icon} me-2"></i>Gate Pass #${p.id}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3 mb-3">
                            <div class="col-sm-6"><strong>Visitor:</strong> ${this.sanitizeHTML(p.visitor_name)}</div>
                            <div class="col-sm-6"><strong>Type:</strong> <span class="badge bg-${typeInfo.color} bg-opacity-75">${typeInfo.label}</span></div>
                            <div class="col-sm-6"><strong>Property:</strong> Blk ${this.sanitizeHTML(String(p.block || ''))} Lot ${this.sanitizeHTML(String(p.lot || ''))} ${typeof App.renderStandingPill === 'function' ? App.renderStandingPill(p, { size: 'sm' }) : ''}</div>
                            <div class="col-sm-6"><strong>Owner:</strong> ${this.sanitizeHTML(p.owner_name || '-')}</div>
                            <div class="col-sm-6"><strong>Status:</strong> <span class="badge ${GATE_STATUS_BADGES[p.status] || 'bg-secondary'}">${this.sanitizeHTML(p.status)}</span></div>
                            <div class="col-sm-6"><strong>Entries:</strong> ${p.entry_count || 0} / ${p.max_entries || 1}</div>
                            <div class="col-sm-6"><strong>Valid From:</strong> ${this.sanitizeHTML(p.valid_from || '-')}</div>
                            <div class="col-sm-6"><strong>Valid Until:</strong> ${this.sanitizeHTML(p.valid_until || '-')}</div>
                            <div class="col-sm-6"><strong>Requested By:</strong> ${this.sanitizeHTML(p.requested_by_name || '-')}</div>
                            <div class="col-sm-6"><strong>Approved By:</strong> ${this.sanitizeHTML(p.approved_by_name || '-')}</div>
                        </div>
                        ${scansHtml}
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-primary" id="gp-detail-qr-btn"><i class="bi bi-qr-code me-1"></i>Show QR</button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    const existing = document.getElementById('gp-detail-modal');
    if (existing) existing.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    new bootstrap.Modal(document.getElementById('gp-detail-modal')).show();

    document.getElementById('gp-detail-qr-btn')?.addEventListener('click', () => this._gpShowQrModal(p.id));
};

// ── QR Modal ───────────────────────────────────────────────────────────────
App._gpShowQrModal = async function(id) {
    const result = await this.api('get_gate_pass_qr', { id }, 'GET');
    if (!result) return;
    const p = result.data;

    const modalHtml = `
        <div class="modal fade" id="gp-qr-modal" tabindex="-1" aria-labelledby="gp-qr-title" aria-hidden="true">
            <div class="modal-dialog modal-sm">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="gp-qr-title">Gate Pass QR Code</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body text-center">
                        <div id="gp-qr-canvas" class="mb-3" aria-label="QR code for gate pass"></div>
                        <p class="fw-semibold mb-1">${this.sanitizeHTML(p.visitor_name)}</p>
                        <p class="text-muted small mb-1">${this.sanitizeHTML(GATE_PASS_TYPES[p.pass_type]?.label || p.pass_type)}</p>
                        <p class="text-muted small mb-1">Blk ${this.sanitizeHTML(String(p.block || ''))} Lot ${this.sanitizeHTML(String(p.lot || ''))} ${typeof App.renderStandingPill === 'function' ? App.renderStandingPill(p, { size: 'sm' }) : ''}</p>
                        <p class="text-muted small">Valid: ${this.sanitizeHTML(p.valid_from || '')} — ${this.sanitizeHTML(p.valid_until || '')}</p>
                        <span class="badge ${GATE_STATUS_BADGES[p.status] || 'bg-secondary'}">${this.sanitizeHTML(p.status)}</span>
                    </div>
                    <div class="modal-footer justify-content-center">
                        <button type="button" class="btn btn-outline-primary btn-sm" id="gp-qr-print"><i class="bi bi-printer me-1"></i>Print</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    const existing = document.getElementById('gp-qr-modal');
    if (existing) existing.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    new bootstrap.Modal(document.getElementById('gp-qr-modal')).show();

    // Render QR using canvas
    this._gpRenderQrCanvas(document.getElementById('gp-qr-canvas'), p.pass_code);

    document.getElementById('gp-qr-print')?.addEventListener('click', () => {
        const qrEl = document.getElementById('gp-qr-canvas');
        const w = window.open('', '_blank', 'width=400,height=600');
        w.document.write(`<html><head><title>Gate Pass QR</title></head><body style="text-align:center;padding:40px;font-family:sans-serif"><h2>Gate Pass</h2><p>${this.sanitizeHTML(p.visitor_name)}</p>${qrEl.innerHTML}<p style="font-size:12px;color:#666">${this.sanitizeHTML(p.pass_type)} — Valid: ${this.sanitizeHTML(p.valid_from || '')} to ${this.sanitizeHTML(p.valid_until || '')}</p></body></html>`);
        w.document.close();
        w.print();
    });
};

// ── QR Canvas Renderer (lightweight SVG-based) ────────────────────────────
App._gpRenderQrCanvas = function(container, data) {
    // Use a simple text-based representation if no QR library is loaded
    // In production, integrate with qrcode.js or similar
    if (typeof QRCode !== 'undefined') {
        new QRCode(container, { text: data, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M });
    } else {
        // Fallback: show pass code as a styled code block
        container.innerHTML = `
            <div style="padding:20px;border:2px dashed var(--border-default);border-radius:8px">
                <i class="bi bi-qr-code" style="font-size:4rem;color:var(--brand-primary)"></i>
                <p class="mt-2 mb-1 small text-muted">Pass Code:</p>
                <code class="small user-select-all" style="word-break:break-all">${this.sanitizeHTML(data)}</code>
            </div>`;
    }
};

// ── Scan Modal ─────────────────────────────────────────────────────────────
App._gpShowScanModal = function() {
    const modalHtml = `
        <div class="modal fade" id="gp-scan-modal" tabindex="-1" aria-labelledby="gp-scan-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="gp-scan-title"><i class="bi bi-upc-scan me-2"></i>Scan Gate Pass</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="gp-scan-form">
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="gp-scan-code" class="form-label">Pass Code <span class="text-danger" aria-hidden="true">*</span></label>
                                <input type="text" id="gp-scan-code" name="pass_code" class="form-control" required aria-required="true" placeholder="Paste or scan the 64-character code" maxlength="64" pattern="[0-9a-f]{64}">
                                <div class="form-text">Scan the QR code or paste the pass code manually.</div>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="gp-scan-type" class="form-label">Scan Type <span class="text-danger" aria-hidden="true">*</span></label>
                                    <select id="gp-scan-type" name="scan_type" class="form-select" required aria-required="true">
                                        <option value="entry">Entry</option>
                                        <option value="exit">Exit</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="gp-scan-method" class="form-label">Method</label>
                                    <select id="gp-scan-method" name="scan_method" class="form-select">
                                        <option value="qr_scan">QR Scan</option>
                                        <option value="manual">Manual Entry</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label for="gp-scan-location" class="form-label">Location <small class="text-muted">(optional)</small></label>
                                    <input type="text" id="gp-scan-location" name="scan_location" class="form-control" placeholder="e.g., Main Gate" maxlength="100">
                                </div>
                            </div>
                            <div id="gp-scan-result" class="mt-3"></div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                            <button type="submit" class="btn btn-success"><i class="bi bi-check-circle me-1"></i>Record Scan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>`;

    const existing = document.getElementById('gp-scan-modal');
    if (existing) existing.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('gp-scan-modal'));
    modal.show();

    document.getElementById('gp-scan-code')?.focus();

    document.getElementById('gp-scan-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const payload = Object.fromEntries(new FormData(e.target));
        const resultEl = document.getElementById('gp-scan-result');

        const res = await this.api('scan_gate_pass', payload);
        if (res) {
            const pass = res.pass || {};
            resultEl.innerHTML = `
                <div class="alert alert-success">
                    <i class="bi bi-check-circle-fill me-2"></i><strong>${this.sanitizeHTML(res.message)}</strong>
                    <hr class="my-2">
                    <div class="small">
                        <div><strong>Visitor:</strong> ${this.sanitizeHTML(pass.visitor_name || '')}</div>
                        <div><strong>Property:</strong> ${this.sanitizeHTML(pass.property || '')}</div>
                        <div><strong>Entries:</strong> ${pass.entry_count || 0}/${pass.max_entries || 1}</div>
                        <div><strong>Status:</strong> <span class="badge ${GATE_STATUS_BADGES[pass.new_status] || 'bg-info'}">${this.sanitizeHTML(pass.new_status || '')}</span></div>
                    </div>
                </div>`;
            e.target.reset();
        }
    });
};
