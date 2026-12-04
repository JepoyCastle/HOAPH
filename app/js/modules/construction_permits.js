/**
 * Construction Permits Module — Admin Panel UI
 * Full CRUD + workflow editor + approval + signature + documents + comments + workers
 */

// ── State ──────────────────────────────────────────────────────────────────
App.constructionPermitsState = {
    allData: [],
    workflow: [],
    counts: {},
    loaded: false,
    currentPage: 1,
    rowsPerPage: 20,
    filterStatus: '',
    filterPermitType: '',
    filterSearch: '',
    detailId: null,
    docRequirements: {}
};

// ── Inline QR Code generator script (injected into print windows) ──────────
App._qrCodeGeneratorScript = function() {
    // Returns a self-contained JS string that provides generateQR(canvas, text, size)
    return `
function generateQR(canvas, text, size) {
    // Simple QR Code generator using canvas — Version M2, Error Correction L
    // Uses a CDN-loaded library for reliability
    var s = document.createElement('script');
    s.src = 'https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js';
    s.onload = function() {
        var qr = qrcode(0, 'M');
        qr.addData(text);
        qr.make();
        var ctx = canvas.getContext('2d');
        var modules = qr.getModuleCount();
        var cellSize = Math.floor(size / modules);
        var totalSize = cellSize * modules;
        canvas.width = totalSize;
        canvas.height = totalSize;
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, totalSize, totalSize);
        ctx.fillStyle = '#000000';
        for (var r = 0; r < modules; r++) {
            for (var c = 0; c < modules; c++) {
                if (qr.isDark(r, c)) {
                    ctx.fillRect(c * cellSize, r * cellSize, cellSize, cellSize);
                }
            }
        }
    };
    s.onerror = function() {
        // Fallback: draw placeholder
        canvas.width = size; canvas.height = size;
        var ctx = canvas.getContext('2d');
        ctx.fillStyle = '#f0f0f0'; ctx.fillRect(0, 0, size, size);
        ctx.fillStyle = '#999'; ctx.font = '10px sans-serif'; ctx.textAlign = 'center';
        ctx.fillText('QR Code', size/2, size/2);
    };
    document.head.appendChild(s);
}`;
};

// ── Helpers ────────────────────────────────────────────────────────────────
function cpStatusBadge(status, workflow) {
    const step = (workflow || App.constructionPermitsState.workflow).find(s => s.step_key === status);
    if (!step) return `<span class="badge bg-secondary">${App.sanitizeHTML(status)}</span>`;
    return `<span class="badge" style="background:${step.color};color:#fff"><i class="bi ${step.icon} me-1"></i>${App.sanitizeHTML(step.label)}</span>`;
}

function cpFormatDate(d) {
    if (!d) return '—';
    return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
}

function cpFormatDateTime(d) {
    if (!d) return '—';
    return new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function cpPermitTypeBadge(type) {
    const map = {
        minor_renovation: { label: 'Minor Renovation', cls: 'bg-info text-dark', icon: 'bi-brush' },
        major_renovation: { label: 'Major Renovation', cls: 'bg-warning text-dark', icon: 'bi-tools' },
        new_construction: { label: 'New Construction', cls: 'bg-danger', icon: 'bi-building' }
    };
    const t = map[type] || { label: type || '—', cls: 'bg-secondary', icon: 'bi-question-circle' };
    return `<span class="badge ${t.cls}"><i class="bi ${t.icon} me-1"></i>${t.label}</span>`;
}

function cpPermitTypeLabel(type) {
    const map = { minor_renovation: 'Minor Renovation', major_renovation: 'Major Renovation', new_construction: 'New Construction' };
    return map[type] || type || '—';
}

function cpCurrency(amount) {
    return '₱' + Number(amount || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function cpDamageStatusBadge(status) {
    const map = {
        open: 'bg-danger', assessed: 'bg-warning text-dark',
        deducted: 'bg-info text-dark', resolved: 'bg-success', disputed: 'bg-dark'
    };
    return `<span class="badge ${map[status] || 'bg-secondary'}">${App.sanitizeHTML(status)}</span>`;
}

function cpWorkerStatusBadge(status) {
    const map = { active: 'bg-success', revoked: 'bg-danger', expired: 'bg-secondary' };
    return `<span class="badge ${map[status] || 'bg-secondary'}">${App.sanitizeHTML(status || 'pending')}</span>`;
}

// ── Main Page ──────────────────────────────────────────────────────────────
App.renderConstructionPermitsPage = async function(container) {
    if (!this.hasAccess('construction_permits')) { this.renderAccessDenied(container); return; }

    // Check if navigating to detail view
    const hash = window.location.hash;
    const detailMatch = hash.match(/\/construction_permits\/(\d+)/);
    if (detailMatch) {
        return await this.renderPermitDetailPage(container, Number.parseInt(detailMatch[1], 10));
    }

    // Load data
    const [permitsRes, workflowRes] = await Promise.all([
        this.api('get_construction_permits', {}, 'GET', true),
        this.api('get_permit_workflow', {}, 'GET', false)
    ]);

    if (permitsRes?.status !== 'success') { container.innerHTML = '<div class="alert alert-danger m-4">Failed to load permits.</div>'; return; }

    this.constructionPermitsState.allData = permitsRes.data || [];
    this.constructionPermitsState.counts = permitsRes.counts || {};
    if (workflowRes?.status === 'success') this.constructionPermitsState.workflow = workflowRes.data || [];
    this.constructionPermitsState.loaded = true;

    const data = this.constructionPermitsState.allData;
    const counts = this.constructionPermitsState.counts;
    const workflow = this.constructionPermitsState.workflow;
    const canEdit = this.hasAccess('construction_permits_edit');

    // Build status pills from workflow
    const enabledSteps = workflow.filter(s => s.is_enabled && !s.is_branch);
    const statusPillsHtml = enabledSteps.map(step => {
        const cnt = counts[step.step_key] || 0;
        return `<button class="btn btn-sm cp-status-pill me-1 mb-1" data-status="${step.step_key}" style="border-color:${step.color};color:${step.color}" onclick="App.cpFilterByStatus('${step.step_key}')">
            <i class="bi ${step.icon} me-1"></i>${App.sanitizeHTML(step.label)} <span class="badge bg-secondary ms-1">${cnt}</span>
        </button>`;
    }).join('');

    const totalPermits = data.length;

    container.innerHTML = `
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
        <h1 class="h3 mb-0"><i class="bi bi-hammer me-2"></i>Construction Permits</h1>
        ${canEdit ? `<button class="btn btn-sm btn-primary" onclick="App.openPermitModal()"><i class="bi bi-plus-lg me-1"></i>New Application</button>` : ''}
    </div>

    <!-- Status Pills -->
    <div class="mb-3 d-flex flex-wrap align-items-center">
        <button class="btn btn-sm cp-status-pill me-1 mb-1 active" data-status="" style="border-color:var(--primary-color);color:var(--primary-color)" onclick="App.cpFilterByStatus('')">
            <i class="bi bi-grid me-1"></i>All <span class="badge bg-secondary ms-1">${totalPermits}</span>
        </button>
        ${statusPillsHtml}
    </div>

    <!-- Filters -->
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <strong><i class="bi bi-list-ul me-1"></i>Permit Applications</strong>
            <div class="d-flex gap-2 flex-wrap">
                <select id="cpFilterPermitType" class="form-select form-select-sm" style="width:auto" onchange="App.cpApplyFilters()" aria-label="Filter by permit type">
                    <option value="">All Types</option>
                    <option value="minor_renovation">Minor Renovation</option>
                    <option value="major_renovation">Major Renovation</option>
                    <option value="new_construction">New Construction</option>
                </select>
                <input type="text" id="cpFilterSearch" class="form-control form-control-sm" placeholder="Search..." style="width:180px" oninput="App.cpApplyFilters()" aria-label="Search permits">
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-sm mb-0 align-middle" role="grid" aria-label="Construction permits list">
                    <thead class="table-light">
                        <tr>
                            <th scope="col" style="width:100px">Permit #</th>
                            <th scope="col">Property</th>
                            <th scope="col">Permit Type</th>
                            <th scope="col">Project</th>
                            <th scope="col">Status</th>
                            <th scope="col">Filed</th>
                            <th scope="col">Assigned</th>
                            <th scope="col" style="width:80px">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="cpTableBody"></tbody>
                </table>
            </div>
            <div id="cpPagination" class="d-flex justify-content-between align-items-center p-2 border-top"></div>
        </div>
    </div>`;

    this.cpApplyFilters();
};

// ── Filter & Render Table ──────────────────────────────────────────────────
App.cpFilterByStatus = function(status) {
    this.constructionPermitsState.filterStatus = status;
    this.constructionPermitsState.currentPage = 1;
    document.querySelectorAll('.cp-status-pill').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.status === status);
        if (btn.dataset.status === status) {
            btn.style.background = btn.style.borderColor;
            btn.style.color = '#fff';
        } else {
            btn.style.background = 'transparent';
            btn.style.color = btn.style.borderColor;
        }
    });
    this.cpApplyFilters();
};

App.cpApplyFilters = function() {
    const st = this.constructionPermitsState;
    st.filterPermitType = document.getElementById('cpFilterPermitType')?.value || '';
    st.filterSearch = (document.getElementById('cpFilterSearch')?.value || '').toLowerCase();

    let filtered = st.allData;
    if (st.filterStatus) filtered = filtered.filter(p => p.status === st.filterStatus);
    if (st.filterPermitType) filtered = filtered.filter(p => p.permit_type === st.filterPermitType);
    if (st.filterSearch) {
        filtered = filtered.filter(p =>
            (p.permit_number || '').toLowerCase().includes(st.filterSearch) ||
            (p.property_label || '').toLowerCase().includes(st.filterSearch) ||
            (p.project_description || '').toLowerCase().includes(st.filterSearch) ||
            (p.contractor_name || '').toLowerCase().includes(st.filterSearch)
        );
    }

    this.cpRenderTable(filtered);
};

App.cpRenderTable = function(data) {
    const st = this.constructionPermitsState;
    const tbody = document.getElementById('cpTableBody');
    const pagDiv = document.getElementById('cpPagination');
    if (!tbody) return;

    const totalPages = Math.ceil(data.length / st.rowsPerPage) || 1;
    if (st.currentPage > totalPages) st.currentPage = totalPages;
    const start = (st.currentPage - 1) * st.rowsPerPage;
    const page = data.slice(start, start + st.rowsPerPage);
    const canDelete = this.hasAccess('construction_permits_delete');

    if (page.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No permits found.</td></tr>';
    } else {
        tbody.innerHTML = page.map(p => `
        <tr style="cursor:pointer" onclick="window.location.hash='#/construction_permits/${p.id}'" role="row" tabindex="0" onkeydown="if(event.key==='Enter')window.location.hash='#/construction_permits/${p.id}'">
            <td><code class="small">${this.sanitizeHTML(p.permit_number)}</code></td>
            <td>${this.sanitizeHTML(p.property_label || '—')} ${typeof App.renderStandingPill === 'function' ? App.renderStandingPill(p, { size: 'sm' }) : ''}</td>
            <td>${cpPermitTypeBadge(p.permit_type)}</td>
            <td class="text-truncate" style="max-width:200px" title="${this.sanitizeHTML(p.project_description)}">${this.sanitizeHTML(p.project_description)}</td>
            <td>${cpStatusBadge(p.status, st.workflow)}</td>
            <td class="small">${cpFormatDate(p.created_at)}</td>
            <td class="small">${this.sanitizeHTML(p.assigned_to_name || '—')}</td>
            <td onclick="event.stopPropagation()">
                <button class="btn btn-sm btn-outline-primary" onclick="window.location.hash='#/construction_permits/${p.id}'" title="View" aria-label="View permit ${this.sanitizeHTML(p.permit_number)}"><i class="bi bi-eye"></i></button>
                ${canDelete ? `<button class="btn btn-sm btn-outline-danger ms-1" onclick="App.cpDeletePermit(${p.id})" title="Delete" aria-label="Delete permit ${this.sanitizeHTML(p.permit_number)}"><i class="bi bi-trash"></i></button>` : ''}
            </td>
        </tr>`).join('');
    }

    // Pagination
    if (pagDiv) {
        pagDiv.innerHTML = `
        <small class="text-muted">Showing ${start + 1}–${Math.min(start + st.rowsPerPage, data.length)} of ${data.length}</small>
        <nav><ul class="pagination pagination-sm mb-0">
            <li class="page-item ${st.currentPage <= 1 ? 'disabled' : ''}"><a class="page-link" href="#" onclick="App.cpGoPage(${st.currentPage - 1});return false">‹</a></li>
            ${Array.from({length: Math.min(totalPages, 5)}, (_, i) => {
                const pg = st.currentPage <= 3 ? i + 1 : Math.min(st.currentPage - 2 + i, totalPages);
                return `<li class="page-item ${pg === st.currentPage ? 'active' : ''}"><a class="page-link" href="#" onclick="App.cpGoPage(${pg});return false">${pg}</a></li>`;
            }).join('')}
            <li class="page-item ${st.currentPage >= totalPages ? 'disabled' : ''}"><a class="page-link" href="#" onclick="App.cpGoPage(${st.currentPage + 1});return false">›</a></li>
        </ul></nav>`;
    }
};

App.cpGoPage = function(pg) {
    this.constructionPermitsState.currentPage = pg;
    this.cpApplyFilters();
};

// ── Delete Permit ──────────────────────────────────────────────────────────
App.cpDeletePermit = async function(id) {
    if (!confirm('Are you sure you want to delete this permit? This cannot be undone.')) return;
    const res = await this.api('delete_construction_permit', { id });
    if (res?.status === 'success') {
        this.showToast('Permit deleted.', 'success');
        this.constructionPermitsState.allData = this.constructionPermitsState.allData.filter(p => p.id != id);
        this.cpApplyFilters();
    }
};

// ── New / Edit Permit Modal ────────────────────────────────────────────────
App.openPermitModal = async function(existing = null) {
    // Load properties and bond types in parallel
    const [propRes, bondRes] = await Promise.all([
        this.api('get_properties', {}, 'GET', false),
        this.api('list_bond_types', {}, 'GET', false)
    ]);
    const properties = propRes?.status === 'success' ? (propRes.data || []) : [];
    const bondTypes = bondRes?.status === 'success' ? (bondRes.data || []) : [];

    const isEdit = !!existing;
    const title = isEdit ? `Edit ${existing.permit_number}` : 'New Construction Permit Application';

    const body = `
    ${!isEdit ? `<div class="alert alert-info border-0 small mb-3" role="alert" style="border-left: 4px solid var(--bs-info) !important">
        <div class="d-flex align-items-start gap-2">
            <i class="bi bi-info-circle fs-5 mt-1 flex-shrink-0"></i>
            <div>
                <h6 class="alert-heading mb-1">How the Permit Process Works</h6>
                <p class="mb-1">Fill out this form to start your construction permit application. After submitting, your application will go through these steps:</p>
                <ol class="mb-1 ps-3">
                    <li><strong>Delinquency Check</strong> — Your account is automatically verified for any outstanding dues.</li>
                    <li><strong>Document Verification</strong> — Upload required documents (site plan, contractor license, etc.) for HOA staff review.</li>
                    <li><strong>Technical Review</strong> — HOA technical team assesses your construction plans.</li>
                    <li><strong>Bond Payment</strong> — Pay the required construction bond at the HOA office.</li>
                    <li><strong>Final Approval</strong> — An HOA officer reviews and digitally signs the permit.</li>
                    <li><strong>Construction</strong> — Work begins! Gate passes are issued for your workers.</li>
                    <li><strong>Completion & Bond Release</strong> — After inspection, your bond is returned (minus any deductions).</li>
                </ol>
                <p class="mb-0 text-muted"><i class="bi bi-lightbulb me-1"></i>Fields marked with <span class="text-danger">*</span> are required. You can save as draft and submit later.</p>
            </div>
        </div>
    </div>` : ''}
    <form id="permitForm" onsubmit="App.cpSavePermit(event)">
        ${existing?.id ? `<input type="hidden" name="id" value="${existing.id}">` : ''}
        <div class="row g-3">
            <div class="col-md-6">
                <label for="cpProperty" class="form-label">Property <span class="text-danger">*</span></label>
                <select name="property_id" id="cpProperty" class="form-select" required aria-required="true">
                    <option value="">Select property...</option>
                    ${properties.map(p => `<option value="${p.id}" ${existing?.property_id == p.id ? 'selected' : ''}>Blk ${this.sanitizeHTML(p.block)} Lot ${this.sanitizeHTML(p.lot)} — ${this.sanitizeHTML(((p.first_name || '') + ' ' + (p.last_name || '')).trim() || 'No owner')}</option>`).join('')}
                </select>
            </div>
            <div class="col-md-6">
                <label for="cpPermitType" class="form-label">Permit Type <span class="text-danger">*</span></label>
                <select name="permit_type" id="cpPermitType" class="form-select" required aria-required="true">
                    <option value="">Select type...</option>
                    <option value="minor_renovation" ${existing?.permit_type === 'minor_renovation' ? 'selected' : ''}>Minor Renovation</option>
                    <option value="major_renovation" ${existing?.permit_type === 'major_renovation' ? 'selected' : ''}>Major Renovation</option>
                    <option value="new_construction" ${existing?.permit_type === 'new_construction' ? 'selected' : ''}>New Construction</option>
                </select>
            </div>
            <div class="col-md-6">
                <label for="cpBondType" class="form-label">Bond Type <span class="text-danger">*</span></label>
                <select name="bond_type_code" id="cpBondType" class="form-select" required aria-required="true">
                    <option value="">Select bond...</option>
                    ${bondTypes.length > 0 ? bondTypes.map(bt => `<option value="${bt.code}" ${existing?.bond_type_code === bt.code ? 'selected' : ''}>${this.sanitizeHTML(bt.display_name)} (₱${parseFloat(bt.total_amount).toLocaleString('en-PH', {minimumFractionDigits: 0})})</option>`).join('') : `<option value="interior" ${existing?.bond_type_code === 'interior' ? 'selected' : ''}>Interior (₱10,000)</option><option value="exterior" ${existing?.bond_type_code === 'exterior' ? 'selected' : ''}>Exterior (₱25,000)</option>`}
                </select>
            </div>
            <div class="col-md-6">
                <label for="cpEstCost" class="form-label">Estimated Cost</label>
                <div class="input-group">
                    <span class="input-group-text">₱</span>
                    <input type="number" name="estimated_cost" id="cpEstCost" class="form-control" min="0" step="0.01" value="${existing?.estimated_cost || ''}" placeholder="0.00">
                </div>
            </div>
            <div class="col-12">
                <label for="cpProjectDesc" class="form-label">Project Description <span class="text-danger">*</span></label>
                <textarea name="project_description" id="cpProjectDesc" class="form-control" rows="3" required aria-required="true" placeholder="e.g. Kitchen renovation, new tiles, cabinets">${this.sanitizeHTML(existing?.project_description || '')}</textarea>
            </div>
            <div class="col-md-6">
                <label for="cpContractorName" class="form-label">Contractor Name</label>
                <input type="text" name="contractor_name" id="cpContractorName" class="form-control" value="${this.sanitizeHTML(existing?.contractor_name || '')}">
            </div>
            <div class="col-md-6">
                <label for="cpContractorContact" class="form-label">Contractor Contact</label>
                <input type="text" name="contractor_contact" id="cpContractorContact" class="form-control" value="${this.sanitizeHTML(existing?.contractor_contact || '')}">
            </div>
            <div class="col-md-6">
                <label for="cpStartDate" class="form-label">Estimated Start Date</label>
                <input type="date" name="estimated_start_date" id="cpStartDate" class="form-control" value="${existing?.estimated_start_date || ''}">
            </div>
            <div class="col-md-6">
                <label for="cpEndDate" class="form-label">Estimated End Date</label>
                <input type="date" name="estimated_end_date" id="cpEndDate" class="form-control" value="${existing?.estimated_end_date || ''}">
            </div>
            ${(this.settings?.mod_permits_require_neighbor_consent === '1' && !isEdit) ? `
            <div class="col-12">
                <div class="alert alert-warning d-flex align-items-start gap-2 mb-0" role="alert">
                    <i class="bi bi-exclamation-triangle-fill mt-1"></i>
                    <div class="flex-grow-1">
                        <strong>Neighbor consent required.</strong>
                        Upload signed consent letter(s) from adjacent neighbors as part of this permit's documents after creation, then confirm below.
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" id="cpNeighborConsent" name="neighbor_consent_attached" value="1" required aria-required="true">
                            <label class="form-check-label" for="cpNeighborConsent">
                                I confirm signed neighbor consent letters have been collected and will be uploaded with this permit.
                            </label>
                        </div>
                    </div>
                </div>
            </div>` : ''}
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" form="permitForm" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>${isEdit ? 'Update' : 'Submit Application'}</button>`;

    this.renderModal({ id: 'permitModal', title, body, footer, size: 'lg' });
};

App.cpSavePermit = async function(e) {
    e.preventDefault();
    const form = document.getElementById('permitForm');
    const fd = new FormData(form);
    const data = Object.fromEntries(fd);
    const res = await this.api('save_construction_permit', data);
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('permitModal'))?.hide();
        this.showToast(res.message, 'success');
        window.location.hash = '#/construction_permits';
        await this.renderConstructionPermitsPage(document.getElementById('main-content'));
    }
};

// ══════════════════════════════════════════════════════════════════════════
// ── PERMIT DETAIL PAGE ──────────────────────────────────────────────────
// ══════════════════════════════════════════════════════════════════════════
App.renderPermitDetailPage = async function(container, id) {
    container.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading permit...</span></div><p class="text-muted mt-2">Loading permit details...</p></div>`;

    const res = await this.api('get_construction_permit', { id }, 'GET');
    if (res?.status !== 'success') {
        container.innerHTML = `<div class="alert alert-danger m-4" role="alert"><i class="bi bi-exclamation-triangle me-2"></i>Failed to load permit. <a href="#/construction_permits" class="alert-link">Back to list</a></div>`;
        return;
    }

    const p = res.data;
    const workflow = p.workflow_steps || [];
    this.constructionPermitsState.workflow = workflow;
    const currentStep = workflow.find(s => s.step_key === p.status);
    const canEdit = this.hasAccess('construction_permits_edit');
    const canApprove = this.hasAccess('construction_approve');
    const canDelete = this.hasAccess('construction_permits_delete');

    // ── Approval Timeline ──
    const mainSteps = workflow.filter(s => s.is_enabled && !s.is_branch && (!s.is_terminal || s.step_key === p.status));
    const currentIdx = mainSteps.findIndex(s => s.step_key === p.status);
    const systemComments = (p.comments || []).filter(c => c.is_system == 1);
    const stepHistory = {};
    systemComments.forEach(c => {
        const matchedStep = workflow.find(s => c.comment.includes(s.label)) ||
            (c.comment.match(/submitted/i) ? workflow.find(s => s.step_key === 'submitted') : null) ||
            (c.comment.match(/Approved/i) ? workflow.find(s => s.step_key === 'approved') : null) ||
            (c.comment.match(/Rejected/i) ? workflow.find(s => s.step_key === 'rejected') : null);
        if (matchedStep) {
            stepHistory[matchedStep.step_key] = { comment: c.comment, date: c.created_at, author: c.author_name };
        }
    });
    if (!stepHistory['submitted']) {
        stepHistory['submitted'] = { comment: 'Permit application submitted.', date: p.created_at, author: p.created_by_name || 'System' };
    }

    // ── Stage clearances mapping ──
    const clearances = p.stage_clearances || [];
    const clearanceMap = {};
    clearances.forEach(sc => { clearanceMap[sc.stage_key] = sc; });

    const timelineHtml = mainSteps.map((s, i) => {
        const isDone = i < currentIdx;
        const isCurrent = i === currentIdx;
        const isFuture = i > currentIdx;
        const hist = stepHistory[s.step_key];
        const cl = clearanceMap[s.step_key];
        const dotColor = isDone ? '#198754' : isCurrent ? (s.color ?? '#0d6efd') : '#dee2e6';
        const lineColor = isDone ? '#198754' : '#dee2e6';
        const isLast = i === mainSteps.length - 1;
        const dotSize = isCurrent ? '28px' : '22px';
        const dotIcon = isDone
            ? '<i class="bi bi-check text-white" style="font-size:0.75rem"></i>'
            : isCurrent ? `<i class="bi ${s.icon} text-white" style="font-size:0.7rem"></i>` : '';
        const dotLabel = isDone ? 'Completed' : isCurrent ? 'Current step' : 'Upcoming';
        const stepClass = isCurrent ? 'fw-bold' : isDone ? 'fw-semibold' : '';
        const stepColor = s.color ?? '#0d6efd';
        return `<div class="d-flex" style="min-height:${isLast ? '40px' : '60px'}">
            <div class="d-flex flex-column align-items-center" style="width:32px;flex-shrink:0">
                <div style="width:${dotSize};height:${dotSize};border-radius:50%;background:${dotColor};display:flex;align-items:center;justify-content:center;flex-shrink:0;${isCurrent ? 'box-shadow:0 0 0 4px ' + dotColor + '33;' : ''}" role="img" aria-label="${dotLabel}">
                    ${dotIcon}
                </div>
                ${!isLast ? `<div style="width:2px;flex-grow:1;background:${lineColor};margin:4px 0"></div>` : ''}
            </div>
            <div class="ms-2 ${isFuture ? 'opacity-50' : ''}" style="padding-bottom:${isLast ? '0' : '8px'}">
                <div class="d-flex align-items-center gap-2">
                    <span class="${stepClass} small" ${isCurrent ? `style="color:${stepColor}"` : ''}>${App.sanitizeHTML(s.label)}</span>
                    ${isCurrent ? `<span class="badge" style="background:${s.color || '#0d6efd'};color:#fff;font-size:0.65rem">Current</span>` : ''}
                    ${cl ? `<span class="badge bg-success" style="font-size:0.6rem" title="Cleared by ${App.sanitizeHTML(cl.cleared_by_name)}"><i class="bi bi-check-circle me-1"></i>Cleared</span>` : ''}
                </div>
                ${hist ? `<div class="d-flex align-items-center gap-1 mt-1" style="font-size:0.75rem">
                    <i class="bi bi-person-fill text-muted"></i>
                    <span class="text-muted">${App.sanitizeHTML(hist.author)}</span>
                    <span class="text-muted mx-1">&middot;</span>
                    <span class="text-muted">${cpFormatDateTime(hist.date)}</span>
                </div>
                <div class="text-muted mt-1" style="font-size:0.75rem"><i class="bi bi-chat-left-text me-1"></i>${App.sanitizeHTML(hist.comment)}</div>` : ''}
            </div>
        </div>`;
    }).join('');

    // ── Required Documents Check ──
    const _docReqs = p.document_requirements || [];
    const _uploadedDocs = p.documents || [];
    const requiredDocs = _docReqs.filter(r => r.is_active && r.is_required == 1);
    const missingRequiredDocs = requiredDocs.filter(r => !_uploadedDocs.find(d => d.document_type === r.document_type));
    const allRequiredDocsUploaded = missingRequiredDocs.length === 0;

    // ── Pipeline Action Buttons ──
    let actionButtons = '';
    const status = p.status;
    if (canEdit || canApprove) {
        if (status === 'draft' && canEdit) {
            if (allRequiredDocsUploaded) {
                actionButtons += `<button class="btn btn-sm btn-primary me-1 mb-1" onclick="App.cpSubmitPermit(${p.id}, event)"><i class="bi bi-send me-1"></i>Submit for Review</button>`;
            } else {
                actionButtons += `<button class="btn btn-sm btn-primary me-1 mb-1 disabled" disabled title="Upload all required documents before submitting"><i class="bi bi-send me-1"></i>Submit for Review</button>`;
            }
        }
        if (status === 'awaiting_docs' && canEdit) {
            actionButtons += `<button class="btn btn-sm btn-success me-1 mb-1" onclick="App.cpVerifyDocs(${p.id}, event)"><i class="bi bi-check2-all me-1"></i>Verify Documents</button>`;
        }
        if (status === 'awaiting_payment' && canApprove) {
            const bps = p.bond_payment_status || {};
            if (bps.found && !bps.upgrade_needed) {
                actionButtons += `<button class="btn btn-sm btn-success me-1 mb-1" onclick="App.cpConfirmPayment(${p.id}, event)"><i class="bi bi-credit-card me-1"></i>Confirm Payment</button>`;
            } else {
                actionButtons += `<button class="btn btn-sm btn-success me-1 mb-1 disabled" disabled title="${this.sanitizeHTML(bps.message || 'No bond payment found')}"><i class="bi bi-credit-card me-1"></i>Confirm Payment</button>`;
            }
        }
        if (status === 'final_approval' && canApprove) {
            actionButtons += `<button class="btn btn-sm btn-success me-1 mb-1" onclick="App.cpOpenApproveModal(${p.id})"><i class="bi bi-patch-check me-1"></i>Approve & Sign</button>`;
        }
        if (status === 'active' && canEdit) {
            actionButtons += `<button class="btn btn-sm btn-info me-1 mb-1" onclick="App.cpCompletePermit(${p.id}, event)"><i class="bi bi-flag-fill me-1"></i>Mark Completed</button>`;
        }
        if (status === 'completed' && canApprove) {
            actionButtons += `<button class="btn btn-sm btn-success me-1 mb-1" onclick="App.cpOpenReleaseBondModal(${p.id})"><i class="bi bi-cash-stack me-1"></i>Release Bond</button>`;
        }
        // Rejection from review stages
        if (['awaiting_docs', 'technical_review', 'final_approval'].includes(status) && canApprove) {
            actionButtons += `<button class="btn btn-sm btn-danger me-1 mb-1" onclick="App.cpOpenRejectModal(${p.id})"><i class="bi bi-x-circle me-1"></i>Reject</button>`;
        }
        // Revision from review stages
        if (['awaiting_docs', 'technical_review'].includes(status) && canEdit) {
            actionButtons += `<button class="btn btn-sm btn-warning me-1 mb-1" onclick="App.cpOpenRevisionModal(${p.id})"><i class="bi bi-exclamation-triangle me-1"></i>Request Revision</button>`;
        }
        // Cancel from non-terminal stages
        if (!['cancelled', 'rejected', 'bond_released', 'completed'].includes(status) && canEdit) {
            actionButtons += `<button class="btn btn-sm btn-outline-secondary me-1 mb-1" onclick="App.cpCancelPermit(${p.id})"><i class="bi bi-dash-circle me-1"></i>Cancel</button>`;
        }
        // Also allow generic status changes if workflow defines them
        if (currentStep && !currentStep.is_terminal && canEdit) {
            (currentStep.allowed_next_steps || []).forEach(nextKey => {
                const next = workflow.find(s => s.step_key === nextKey && s.is_enabled);
                if (!next) return;
                // Skip steps already handled above
                if (['pre_clearance', 'awaiting_docs', 'technical_review', 'awaiting_payment', 'final_approval', 'active', 'completed', 'bond_released', 'rejected', 'cancelled', 'revision_requested'].includes(nextKey)) return;
                actionButtons += `<button class="btn btn-sm me-1 mb-1" style="background:${next.color};color:#fff;border:none" onclick="App.cpChangeStatus(${p.id},'${next.step_key}')"><i class="bi ${next.icon} me-1"></i>${this.sanitizeHTML(next.label)}</button>`;
            });
        }
    }

    // ── Status Guide ──
    const statusGuide = {
        draft: {
            icon: 'bi-pencil-square', color: allRequiredDocsUploaded ? 'primary' : 'warning',
            title: allRequiredDocsUploaded ? 'Draft — Ready to Submit' : 'Draft — Required Documents Missing',
            desc: allRequiredDocsUploaded
                ? 'All required documents have been uploaded. Please make sure all details are correct, then click <strong>"Submit for Review"</strong> to begin the approval process.'
                : `You must upload <strong>${missingRequiredDocs.length} required document${missingRequiredDocs.length > 1 ? 's' : ''}</strong> before submitting: <strong>${missingRequiredDocs.map(d => App.sanitizeHTML(d.label)).join('</strong>, <strong>')}</strong>. Scroll down to the <em>Document Requirements</em> section to upload them.`,
            next: 'Once submitted, the system will automatically check if the property has any outstanding dues (delinquency check). If clear, it moves to Document Verification.',
        },
        pre_clearance: {
            icon: 'bi-shield-check', color: 'info',
            title: 'Pre-Clearance — Delinquency Check',
            desc: 'The system is verifying that the property owner has no outstanding dues or delinquent balances. This is an automatic check.',
            next: 'If the property is in good standing, the permit will automatically advance to <strong>Document & Consent Verification</strong>. If delinquent, it will be auto-rejected.',
        },
        awaiting_docs: {
            icon: 'bi-file-earmark-check', color: 'warning',
            title: 'Document & Consent Verification',
            desc: 'An HOA staff member is reviewing the submitted documents (site plan, contractor\'s license, undertaking letter, etc.) and verifying neighbor consent if required.',
            next: 'Once all required documents are verified, click <strong>"Verify Documents"</strong> to advance to Technical Review. If documents are incomplete, use <strong>"Request Revision"</strong> to ask the homeowner for corrections.',
        },
        technical_review: {
            icon: 'bi-gear', color: 'secondary',
            title: 'Technical Review — Project Assessment',
            desc: 'The HOA technical team is reviewing the construction plans for compliance with community rules, structural standards, and zoning regulations.',
            next: 'After technical approval, the permit advances to <strong>Financial Clearance</strong> for bond payment. If revisions are needed, use <strong>"Request Revision"</strong>.',
        },
        revision_requested: {
            icon: 'bi-exclamation-triangle', color: 'warning',
            title: 'Revision Requested — Action Needed',
            desc: 'The reviewing officer has requested changes or additional documents from the homeowner. The applicant must address the feedback and resubmit.',
            next: 'Once the homeowner submits the corrections, the permit will return to <strong>Document & Consent Verification</strong> for re-review.',
        },
        awaiting_payment: (() => {
            const bps = p.bond_payment_status || {};
            if (bps.found && !bps.upgrade_needed) {
                return {
                    icon: 'bi-check-circle', color: 'success',
                    title: 'Financial Clearance — Bond Payment Found',
                    desc: `<i class="bi bi-check-circle-fill text-success me-1"></i>${App.sanitizeHTML(bps.message)} <br>Click <strong>"Confirm Payment"</strong> to verify and advance to Final Board Approval.`,
                    next: 'After confirmation, the permit moves to <strong>Final Board Approval</strong> for digital signature.',
                };
            } else if (bps.found && bps.upgrade_needed) {
                return {
                    icon: 'bi-exclamation-triangle', color: 'warning',
                    title: 'Financial Clearance — Bond Upgrade Needed',
                    desc: `<i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>${App.sanitizeHTML(bps.message)}`,
                    next: 'The homeowner must pay the difference for the exterior bond upgrade at the HOA office. Then click <strong>"Confirm Payment"</strong>.',
                };
            }
            return {
                icon: 'bi-credit-card', color: 'danger',
                title: 'Financial Clearance — Bond Payment Required',
                desc: '<i class="bi bi-x-circle-fill text-danger me-1"></i>No construction bond payment has been recorded for this property. The homeowner must pay the required bond at the <strong>Payments</strong> module first.',
                next: 'Once the bond payment is recorded in the system, this page will automatically detect it and enable the <strong>"Confirm Payment"</strong> button.',
            };
        })(),
        final_approval: {
            icon: 'bi-patch-check', color: 'success',
            title: 'Final Board Approval — Awaiting Signature',
            desc: 'All checks and payments are complete. An authorized HOA officer (President or Board Secretary) must digitally sign the permit to grant final approval.',
            next: 'Click <strong>"Approve & Sign"</strong> to open the signature pad. Once signed, the permit becomes <strong>Active</strong> and worker gate passes are automatically generated.',
        },
        active: {
            icon: 'bi-hammer', color: 'info',
            title: 'Active — Construction in Progress',
            desc: 'The permit has been fully approved. Construction work is officially underway. Workers have been issued gate passes for entry.',
            next: 'When construction is finished and passes final inspection, click <strong>"Mark Completed"</strong> to close the construction phase.',
        },
        completed: {
            icon: 'bi-check-circle', color: 'success',
            title: 'Completed — Ready for Bond Release',
            desc: 'Construction has been completed and inspected. The homeowner\'s construction bond is now eligible for release (refund or forfeiture if there were violations).',
            next: 'Click <strong>"Release Bond"</strong> to process the bond refund. Any deductions for damages can be specified during release.',
        },
        bond_released: {
            icon: 'bi-unlock', color: 'secondary',
            title: 'Bond Released — Permit Closed',
            desc: 'The construction bond has been processed (refunded or forfeited). This permit is now fully closed. No further action is required.',
            next: null,
        },
        rejected: {
            icon: 'bi-x-circle', color: 'danger',
            title: 'Rejected — Application Denied',
            desc: 'This permit application was denied. The rejection reason is noted in the comments below. The homeowner may file a new application after addressing the issues.',
            next: null,
        },
        cancelled: {
            icon: 'bi-dash-circle', color: 'secondary',
            title: 'Cancelled — Application Withdrawn',
            desc: 'This permit application was cancelled by the homeowner or an administrator. No further action is needed.',
            next: null,
        },
    };
    const guide = statusGuide[status];
    const guideNextHtml = guide?.next ? `<p class="mb-0 small"><i class="bi bi-arrow-right me-1"></i><strong>Next:</strong> ${guide.next}</p>` : '';
    const statusInfoHtml = guide ? `
        <div class="alert alert-${guide.color} border-0 shadow-sm mb-3" role="alert" style="border-left: 4px solid var(--bs-${guide.color}) !important">
            <div class="d-flex align-items-start gap-2">
                <i class="bi ${guide.icon} fs-5 mt-1 flex-shrink-0"></i>
                <div>
                    <h6 class="alert-heading mb-1">${guide.title}</h6>
                    <p class="mb-1 small">${guide.desc}</p>
                    ${guideNextHtml}
                </div>
            </div>
        </div>` : '';

    // ── Print Buttons ──
    let printButtons = '';
    if (['active', 'completed', 'bond_released'].includes(status)) {
        printButtons += `<button class="btn btn-sm btn-outline-dark me-1 mb-1" onclick="App.cpPrintBuildingPermit(${p.id})" title="Print Building Permit (A4)"><i class="bi bi-printer me-1"></i>Building Permit</button>`;
        printButtons += `<button class="btn btn-sm btn-outline-dark me-1 mb-1" onclick="App.cpPrintGatePass(${p.id})" title="Print Gate Pass (Half A4)"><i class="bi bi-qr-code me-1"></i>Gate Pass</button>`;
        printButtons += `<button class="btn btn-sm btn-outline-primary me-1 mb-1" onclick="App.cpDownloadWorkersPermit(${p.id})" title="Download Workers Permit PDF"><i class="bi bi-file-earmark-pdf me-1"></i>Workers Permit PDF</button>`;
    }

    // ── Document Requirements Checklist ──
    const docReqs = p.document_requirements || [];
    const uploadedDocs = p.documents || [];
    const docsChecklistHtml = docReqs.length ? docReqs.filter(r => r.is_active).map(req => {
        const uploaded = uploadedDocs.find(d => d.document_type === req.document_type);
        const isRequired = req.is_required == 1;
        const iconCls = uploaded ? 'bi-check-circle-fill text-success' : isRequired ? 'bi-circle text-danger' : 'bi-circle text-muted';
        const labelCls = uploaded ? '' : isRequired ? 'text-danger' : 'text-muted';
        const badgeHtml = isRequired ? '<span class="badge bg-danger" style="font-size:0.6rem">Required</span>' : '<span class="badge bg-light text-muted" style="font-size:0.6rem">Optional</span>';
        let actionHtml = '';
        if (uploaded) {
            actionHtml = `<a href="${App.sanitizeHTML(uploaded.file_path)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-success" title="View uploaded file"><i class="bi bi-eye"></i></a>`;
        } else if (canEdit) {
            actionHtml = `<button class="btn btn-sm btn-outline-primary" onclick="App.cpOpenUploadModal(${p.id}, '${req.document_type}')" title="Upload ${App.sanitizeHTML(req.label)}"><i class="bi bi-upload"></i></button>`;
        }
        return `<div class="d-flex align-items-center justify-content-between py-1 border-bottom">
            <div class="d-flex align-items-center gap-2">
                <i class="bi ${iconCls}" aria-hidden="true"></i>
                <span class="small ${labelCls}">${App.sanitizeHTML(req.label)}</span>
                ${badgeHtml}
            </div>
            <div>${actionHtml}</div>
        </div>`;
    }).join('') : '<p class="text-muted mb-0 small py-2">No requirements defined for this permit type.</p>';

    // ── Neighbor Consent ──
    const needsNeighborConsent = p.neighbor_consent_required == 1 || p.permit_type === 'major_renovation' || p.permit_type === 'new_construction';
    const consentReceived = p.neighbor_consent_received == 1;
    const consentIconCls = consentReceived ? 'bi-check-circle-fill text-success' : 'bi-circle text-warning';
    let consentActionHtml;
    if (canEdit) {
        consentActionHtml = `<div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="cpNeighborConsent" ${consentReceived ? 'checked' : ''} onchange="App.cpToggleNeighborConsent(${p.id}, this.checked)" aria-label="Toggle neighbor consent">
            </div>`;
    } else {
        const consentBadgeCls = consentReceived ? 'bg-success' : 'bg-warning text-dark';
        consentActionHtml = `<span class="badge ${consentBadgeCls}">${consentReceived ? 'Received' : 'Pending'}</span>`;
    }
    const neighborConsentHtml = needsNeighborConsent ?
        `<div class="d-flex align-items-center justify-content-between py-2 border-bottom">
            <div class="d-flex align-items-center gap-2">
                <i class="bi ${consentIconCls}" aria-hidden="true"></i>
                <span class="small">Neighbor Consent</span>
            </div>
            ${consentActionHtml}
        </div>` : '';

    // ── Documents section ──
    const docs = uploadedDocs;
    const docsHtml = docs.length ? docs.map(d => `
        <div class="d-flex justify-content-between align-items-center border-bottom py-2">
            <div>
                <i class="bi ${d.mime_type?.includes('pdf') ? 'bi-file-earmark-pdf text-danger' : 'bi-file-earmark-image text-primary'} me-2" aria-hidden="true"></i>
                <a href="${this.sanitizeHTML(d.file_path)}" target="_blank" rel="noopener" class="text-decoration-none">${this.sanitizeHTML(d.original_filename)}</a>
                <span class="badge bg-light text-dark ms-1">${this.sanitizeHTML(d.document_type)}</span>
                <small class="text-muted ms-2">${d.file_size ? (d.file_size / 1024).toFixed(0) + ' KB' : ''}</small>
            </div>
            <div>
                <a href="${this.sanitizeHTML(d.file_path)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary me-1" title="View" aria-label="View document"><i class="bi bi-eye"></i></a>
                ${canEdit ? `<button class="btn btn-sm btn-outline-danger" onclick="App.cpDeleteDoc(${d.id})" title="Delete" aria-label="Delete document"><i class="bi bi-trash"></i></button>` : ''}
            </div>
        </div>`).join('') : '<p class="text-muted mb-0 py-2">No documents uploaded yet.</p>';

    // ── Workers section (enhanced with permits) ──
    const workers = p.workers || [];
    const workersHtml = workers.length ? `
        <div class="table-responsive">
        <table class="table table-sm table-hover mb-0" aria-label="Registered workers">
            <thead><tr>
                <th scope="col">Name</th><th scope="col">Role</th><th scope="col">ID #</th>
                <th scope="col">Card #</th><th scope="col">Valid</th><th scope="col">Status</th>
                ${canEdit ? '<th scope="col"></th>' : ''}
            </tr></thead>
            <tbody>${workers.map(w => `
                <tr>
                    <td>${this.sanitizeHTML(w.worker_name)}</td>
                    <td>${this.sanitizeHTML(w.role || '—')}</td>
                    <td><code class="small">${this.sanitizeHTML(w.id_number || '—')}</code></td>
                    <td>${w.permit_card_number ? `<code class="small">${this.sanitizeHTML(w.permit_card_number)}</code>` : '<span class="text-muted small">—</span>'}</td>
                    <td class="small">${w.valid_from ? `${cpFormatDate(w.valid_from)} – ${cpFormatDate(w.valid_until)}` : '—'}</td>
                    <td>${cpWorkerStatusBadge(w.status)}</td>
                    ${canEdit ? `<td class="text-end">
                        ${w.pass_code ? `<button class="btn btn-sm btn-outline-dark me-1" onclick="App.cpPrintWorkerCard(${p.id}, ${w.id})" title="Print Worker ID Card" aria-label="Print card for ${this.sanitizeHTML(w.worker_name)}"><i class="bi bi-person-badge"></i></button>` : ''}
                        <button class="btn btn-sm btn-outline-primary me-1" onclick="App.cpOpenWorkerModal(${p.id}, ${JSON.stringify(w).replace(/"/g, '&quot;')})" title="Edit" aria-label="Edit ${this.sanitizeHTML(w.worker_name)}"><i class="bi bi-pencil"></i></button>
                        <button class="btn btn-sm btn-outline-danger" onclick="App.cpDeleteWorker(${w.id})" title="Remove" aria-label="Remove ${this.sanitizeHTML(w.worker_name)}"><i class="bi bi-trash"></i></button>
                    </td>` : ''}
                </tr>`).join('')}</tbody>
        </table></div>` : '<p class="text-muted mb-0 py-2">No workers registered yet.</p>';

    // ── Damage Tickets section ──
    const tickets = p.damage_tickets || [];
    const ticketsHtml = tickets.length ? `
        <div class="table-responsive">
        <table class="table table-sm table-hover mb-0" aria-label="Damage tickets">
            <thead><tr>
                <th scope="col">Description</th><th scope="col">Est. Cost</th>
                <th scope="col">Status</th><th scope="col">Reported</th>
                ${canEdit ? '<th scope="col"></th>' : ''}
            </tr></thead>
            <tbody>${tickets.map(t => `
                <tr>
                    <td>${this.sanitizeHTML(t.description)}</td>
                    <td>${cpCurrency(t.estimated_cost)}</td>
                    <td>${cpDamageStatusBadge(t.status)}</td>
                    <td class="small">${this.sanitizeHTML(t.reported_by_name || '—')}<br>${cpFormatDate(t.created_at)}</td>
                    ${canEdit ? `<td class="text-end">
                        <button class="btn btn-sm btn-outline-primary" onclick="App.cpOpenDamageTicketModal(${p.id}, ${JSON.stringify(t).replace(/"/g, '&quot;')})" title="Edit" aria-label="Edit damage ticket"><i class="bi bi-pencil"></i></button>
                        ${canDelete ? `<button class="btn btn-sm btn-outline-danger ms-1" onclick="App.cpDeleteDamageTicket(${t.id})" title="Delete" aria-label="Delete damage ticket"><i class="bi bi-trash"></i></button>` : ''}
                    </td>` : ''}
                </tr>`).join('')}</tbody>
        </table></div>` : '<p class="text-muted mb-0 py-2">No damage tickets reported.</p>';
    const totalDamageCost = tickets.reduce((sum, t) => sum + Number(t.estimated_cost || 0), 0);

    // ── Comments section (non-system only) ──
    const comments = p.comments || [];
    const userComments = comments.filter(c => c.is_system != 1);

    // ── Users for assignment ──
    const usersRes = await this.api('get_users', {}, 'GET', false);
    const users = usersRes?.status === 'success' ? (usersRes.data || []) : [];

    // ── Delinquency Status ──
    const delinquencyBadge = p.delinquency_clear == 1
        ? '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Clear</span>'
        : '<span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Delinquent</span>';
    const delinquencyHtml = p.delinquency_checked_at ? `
        <div class="col-sm-6">
            <small class="text-muted d-block">Pre-Clearance</small>
            ${delinquencyBadge}
            <small class="text-muted d-block">${cpFormatDateTime(p.delinquency_checked_at)}</small>
        </div>` : '';

    container.innerHTML = `
    <div class="pt-3 pb-2 mb-3">
        <a href="#/construction_permits" class="text-decoration-none small"><i class="bi bi-arrow-left me-1"></i>Back to Permits</a>
        <div class="d-flex justify-content-between align-items-start mt-2 flex-wrap gap-2">
            <div>
                <h1 class="h4 mb-1"><code>${this.sanitizeHTML(p.permit_number)}</code> — ${this.sanitizeHTML(p.property_label || '')} ${typeof App.renderStandingPill === 'function' ? App.renderStandingPill(p, { size: 'sm' }) : ''}</h1>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    ${cpStatusBadge(p.status, workflow)}
                    ${cpPermitTypeBadge(p.permit_type)}
                    <span class="text-muted small">Filed ${cpFormatDate(p.created_at)}</span>
                </div>
            </div>
            <div class="d-flex gap-1 flex-wrap">
                ${printButtons}
                ${canEdit && status === 'draft' ? `<button class="btn btn-sm btn-outline-primary" onclick="App.openPermitModal(${JSON.stringify(p).replace(/"/g, '&quot;')})"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
            </div>
        </div>
    </div>

    <!-- Action Buttons -->
    ${actionButtons ? `<div class="mb-3" role="toolbar" aria-label="Permit actions">${actionButtons}</div>` : ''}

    <!-- Status Guide -->
    ${statusInfoHtml}

    <div class="row g-3">
        <!-- Left Column: Timeline + Assignment + Stage Clearances + Comments -->
        <div class="col-lg-5">
            <!-- Approval Timeline -->
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2"><strong><i class="bi bi-clock-history me-1"></i>Pipeline Progress</strong></div>
                <div class="card-body p-3">${timelineHtml}</div>
            </div>

            <!-- Assignment -->
            ${canEdit ? `
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2"><strong><i class="bi bi-person-check me-1"></i>Assignment</strong></div>
                <div class="card-body p-3">
                    <label for="cpAssignee" class="visually-hidden">Assign to</label>
                    <select id="cpAssignee" class="form-select form-select-sm" onchange="App.cpAssign(${p.id})" aria-label="Assign permit to user">
                        <option value="">Unassigned</option>
                        ${users.map(u => `<option value="${u.id}" ${p.assigned_to == u.id ? 'selected' : ''}>${this.sanitizeHTML(u.username)} (${u.role})</option>`).join('')}
                    </select>
                </div>
            </div>` : ''}

            <!-- Comment Thread -->
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2"><strong><i class="bi bi-chat-dots me-1"></i>Comments (${userComments.length})</strong></div>
                <div class="card-body p-3" style="max-height:400px;overflow-y:auto" id="cpCommentsContainer">
                    ${userComments.length ? userComments.map(c => `<div class="d-flex mb-2">
                        <div class="flex-grow-1">
                            <div class="d-flex justify-content-between">
                                <strong class="small">${this.sanitizeHTML(c.author_name)} <span class="badge bg-light text-dark">${c.author_type}</span></strong>
                                <small class="text-muted">${cpFormatDateTime(c.created_at)}</small>
                            </div>
                            <div class="small mt-1">${this.sanitizeHTML(c.comment)}</div>
                        </div>
                    </div>`).join('') : '<p class="text-muted mb-0">No comments yet.</p>'}
                </div>
                ${canEdit ? `
                <div class="card-footer p-2">
                    <div class="input-group input-group-sm">
                        <label for="cpCommentInput" class="visually-hidden">Add comment</label>
                        <input type="text" id="cpCommentInput" class="form-control" placeholder="Add a comment..." onkeydown="if(event.key==='Enter')App.cpAddComment(${p.id})" aria-label="Comment text">
                        <button class="btn btn-primary" onclick="App.cpAddComment(${p.id})" aria-label="Send comment"><i class="bi bi-send"></i></button>
                    </div>
                </div>` : ''}
            </div>
        </div>

        <!-- Right Column: Details + Docs + Workers + Damage -->
        <div class="col-lg-7">
            <!-- Application Info -->
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2"><strong><i class="bi bi-info-circle me-1"></i>Application Details</strong></div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <div class="col-sm-6"><small class="text-muted d-block">Permit Type</small>${cpPermitTypeBadge(p.permit_type)}</div>
                        <div class="col-sm-6"><small class="text-muted d-block">Bond</small><strong>${this.sanitizeHTML(p.bond_type_name || p.bond_type_code)}</strong> (${cpCurrency(p.bond_amount || p.bond_type_amount)})</div>
                        ${p.estimated_cost ? `<div class="col-sm-6"><small class="text-muted d-block">Estimated Cost</small>${cpCurrency(p.estimated_cost)}</div>` : ''}
                        <div class="col-sm-6"><small class="text-muted d-block">Contractor</small>${this.sanitizeHTML(p.contractor_name || '—')} ${p.contractor_contact ? `<br><small>${this.sanitizeHTML(p.contractor_contact)}</small>` : ''}</div>
                        <div class="col-12"><small class="text-muted d-block">Project Description</small>${this.sanitizeHTML(p.project_description)}</div>
                        <div class="col-sm-6"><small class="text-muted d-block">Est. Start</small>${cpFormatDate(p.estimated_start_date)}</div>
                        <div class="col-sm-6"><small class="text-muted d-block">Est. End</small>${cpFormatDate(p.estimated_end_date)}</div>
                        ${p.working_hours_start ? `<div class="col-sm-6"><small class="text-muted d-block">Working Hours</small>${this.sanitizeHTML(p.working_hours_start)} – ${this.sanitizeHTML(p.working_hours_end)}</div>` : ''}
                        ${delinquencyHtml}
                        ${p.assigned_to_name ? `<div class="col-sm-6"><small class="text-muted d-block">Assigned To</small>${this.sanitizeHTML(p.assigned_to_name)}</div>` : ''}
                        ${p.approved_by_name ? `<div class="col-sm-6"><small class="text-muted d-block">Approved By</small>${this.sanitizeHTML(p.approved_by_name)} (${this.sanitizeHTML(p.signer_title || '')}) — ${cpFormatDateTime(p.approved_at)}</div>` : ''}
                        ${p.rejection_reason ? `<div class="col-12"><small class="text-muted d-block">Rejection Reason</small><span class="text-danger">${this.sanitizeHTML(p.rejection_reason)}</span></div>` : ''}
                        ${p.gate_passes_generated == 1 ? `<div class="col-sm-6"><small class="text-muted d-block">Gate Passes</small><span class="badge bg-success"><i class="bi bi-qr-code me-1"></i>Generated</span></div>` : ''}
                        ${p.completion_inspected == 1 ? `<div class="col-sm-6"><small class="text-muted d-block">Completion Inspection</small><span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Passed</span> ${cpFormatDateTime(p.completion_inspected_at)}</div>` : ''}
                    </div>
                </div>
            </div>

            <!-- Signature Display -->
            ${p.signature_data ? `
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2"><strong><i class="bi bi-patch-check me-1"></i>Digital Signature</strong></div>
                <div class="card-body p-3 text-center">
                    <img src="${p.signature_data}" alt="Digital signature by ${this.sanitizeHTML(p.approved_by_name || '')}" class="img-fluid" style="max-height:120px;border:1px dashed var(--border-color);border-radius:8px;padding:8px">
                    <div class="small text-muted mt-1">${this.sanitizeHTML(p.approved_by_name || '')} — ${this.sanitizeHTML(p.signer_title || '')}</div>
                </div>
            </div>` : ''}

            <!-- Document Requirements Checklist -->
            ${docReqs.length ? `
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2"><strong><i class="bi bi-list-check me-1"></i>Document Requirements</strong></div>
                <div class="card-body p-3">${docsChecklistHtml}${neighborConsentHtml}</div>
            </div>` : ''}

            <!-- Uploaded Documents -->
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <strong><i class="bi bi-paperclip me-1"></i>Documents (${docs.length})</strong>
                    ${canEdit ? `<button class="btn btn-sm btn-outline-primary" onclick="App.cpOpenUploadModal(${p.id})" aria-label="Upload document"><i class="bi bi-upload me-1"></i>Upload</button>` : ''}
                </div>
                <div class="card-body p-3">${docsHtml}</div>
            </div>

            <!-- Workers -->
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <strong><i class="bi bi-people me-1"></i>Workers (${workers.length})</strong>
                    ${canEdit ? `<button class="btn btn-sm btn-outline-primary" onclick="App.cpOpenWorkerModal(${p.id})" aria-label="Add worker"><i class="bi bi-plus-lg me-1"></i>Add Worker</button>` : ''}
                </div>
                <div class="card-body p-0">${workersHtml}</div>
            </div>

            <!-- Damage Tickets -->
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <strong><i class="bi bi-exclamation-diamond me-1"></i>Damage Tickets (${tickets.length})${totalDamageCost > 0 ? ` — Total: ${cpCurrency(totalDamageCost)}` : ''}</strong>
                    ${canEdit && ['active', 'completed'].includes(status) ? `<button class="btn btn-sm btn-outline-warning" onclick="App.cpOpenDamageTicketModal(${p.id})" aria-label="Report damage"><i class="bi bi-plus-lg me-1"></i>Report Damage</button>` : ''}
                </div>
                <div class="card-body p-0">${ticketsHtml}</div>
            </div>
        </div>
    </div>`;
};

// ── Status Change Actions ──────────────────────────────────────────────────
App.cpChangeStatus = async function(id, newStatus) {
    const step = this.constructionPermitsState.workflow.find(s => s.step_key === newStatus);
    const label = step ? step.label : newStatus;
    if (!confirm(`Move this permit to "${label}"?`)) return;
    const res = await this.api('update_permit_status', { id, status: newStatus });
    if (res?.status === 'success') {
        this.showToast(res.message, 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    }
};

App.cpCancelPermit = async function(id) {
    if (!confirm('Cancel this permit application? This action is final.')) return;
    const res = await this.api('update_permit_status', { id, status: 'cancelled' });
    if (res?.status === 'success') {
        this.showToast('Permit cancelled.', 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    }
};

// ── Approve Modal (with Signature Pad) ─────────────────────────────────────
App.cpOpenApproveModal = function(id) {
    const body = `
    <form id="approveForm">
        <div class="mb-3">
            <label class="form-label">Signer Title <span class="text-danger">*</span></label>
            <select id="cpSignerTitle" class="form-select" required>
                <option value="">Select title...</option>
                <option value="HOA President">HOA President</option>
                <option value="Vice President">Vice President</option>
                <option value="Board Secretary">Board Secretary</option>
                <option value="Board Member">Board Member</option>
                <option value="Acting President">Acting President</option>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label">Digital Signature <span class="text-danger">*</span></label>
            <div style="border:2px solid var(--border-color);border-radius:8px;overflow:hidden;background:#fff">
                <canvas id="cpSignatureCanvas" width="460" height="180" style="width:100%;display:block;cursor:crosshair"></canvas>
            </div>
            <div class="mt-1 d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="App._cpSigPad?.clear()"><i class="bi bi-eraser me-1"></i>Clear</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="App._cpSigPad?.undo()"><i class="bi bi-arrow-counterclockwise me-1"></i>Undo</button>
            </div>
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-success" onclick="App.cpSubmitApproval(${id})"><i class="bi bi-patch-check me-1"></i>Approve & Sign</button>`;

    this.renderModal({ id: 'approveModal', title: 'Approve Construction Permit', body, footer, size: 'md' });

    // Initialize signature pad after modal renders
    setTimeout(() => {
        const canvas = document.getElementById('cpSignatureCanvas');
        if (canvas && typeof SignaturePad !== 'undefined') {
            App._cpSigPad = new SignaturePad(canvas, {
                backgroundColor: 'rgb(255, 255, 255)',
                penColor: 'rgb(0, 0, 0)'
            });
        } else if (canvas) {
            // Fallback: simple canvas drawing
            App._cpSigPad = App._createSimpleSignaturePad(canvas);
        }
    }, 300);
};

// Simple signature pad fallback if SignaturePad library not loaded
App._createSimpleSignaturePad = function(canvas) {
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.strokeStyle = '#000';
    ctx.lineWidth = 2;
    ctx.lineCap = 'round';
    let drawing = false;
    const history = [];

    function getPos(e) {
        const rect = canvas.getBoundingClientRect();
        const scaleX = canvas.width / rect.width;
        const scaleY = canvas.height / rect.height;
        const clientX = e.touches ? e.touches[0].clientX : e.clientX;
        const clientY = e.touches ? e.touches[0].clientY : e.clientY;
        return { x: (clientX - rect.left) * scaleX, y: (clientY - rect.top) * scaleY };
    }

    function start(e) {
        e.preventDefault();
        drawing = true;
        const p = getPos(e);
        ctx.beginPath();
        ctx.moveTo(p.x, p.y);
    }
    function move(e) {
        e.preventDefault();
        if (!drawing) { return; }
        const p = getPos(e);
        ctx.lineTo(p.x, p.y);
        ctx.stroke();
    }
    function end(e) {
        e.preventDefault();
        drawing = false;
        history.push(canvas.toDataURL());
    }

    canvas.addEventListener('mousedown', start);
    canvas.addEventListener('mousemove', move);
    canvas.addEventListener('mouseup', end);
    canvas.addEventListener('mouseleave', end);
    canvas.addEventListener('touchstart', start, { passive: false });
    canvas.addEventListener('touchmove', move, { passive: false });
    canvas.addEventListener('touchend', end);

    return {
        isEmpty: () => history.length === 0,
        clear: () => { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height); ctx.strokeStyle = '#000'; history.length = 0; },
        undo: () => {
            history.pop();
            if (history.length) {
                const img = new Image();
                img.onload = () => { ctx.clearRect(0, 0, canvas.width, canvas.height); ctx.drawImage(img, 0, 0); };
                img.src = history.at(-1);
            } else {
                ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height); ctx.strokeStyle = '#000';
            }
        },
        toDataURL: (type) => canvas.toDataURL(type ?? 'image/png')
    };
};

App.cpSubmitApproval = async function(id) {
    const title = document.getElementById('cpSignerTitle')?.value;
    if (!title) { this.showToast('Please select a signer title.', 'warning'); return; }

    if (!App._cpSigPad || App._cpSigPad.isEmpty()) {
        this.showToast('Please provide your digital signature.', 'warning');
        return;
    }

    const signatureData = App._cpSigPad.toDataURL('image/png');

    const res = await this.api('approve_permit', {
        id, signature_data: signatureData, signer_title: title
    });

    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('approveModal'))?.hide();
        this.showToast('Permit approved and signed!', 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    }
};

// ── Reject Modal ───────────────────────────────────────────────────────────
App.cpOpenRejectModal = function(id) {
    const body = `
    <form id="rejectForm">
        <div class="mb-3">
            <label class="form-label">Rejection Reason <span class="text-danger">*</span></label>
            <textarea id="cpRejectReason" class="form-control" rows="4" required placeholder="Explain why this application is being rejected..."></textarea>
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-danger" onclick="App.cpSubmitRejection(${id})"><i class="bi bi-x-circle me-1"></i>Reject Permit</button>`;

    this.renderModal({ id: 'rejectModal', title: 'Reject Construction Permit', body, footer, size: 'md' });
};

App.cpSubmitRejection = async function(id) {
    const reason = document.getElementById('cpRejectReason')?.value?.trim();
    if (!reason) { this.showToast('Rejection reason is required.', 'warning'); return; }

    const res = await this.api('reject_permit', { id, reason });
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('rejectModal'))?.hide();
        this.showToast('Permit rejected.', 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    }
};

// ── Revision Request Modal ─────────────────────────────────────────────────
App.cpOpenRevisionModal = function(id) {
    const body = `
    <form id="revisionForm">
        <div class="mb-3">
            <label class="form-label">What needs to be revised? <span class="text-danger">*</span></label>
            <textarea id="cpRevisionComment" class="form-control" rows="4" required placeholder="e.g. Building permit is expired. Please upload a current permit dated 2026."></textarea>
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-warning" onclick="App.cpSubmitRevision(${id})"><i class="bi bi-exclamation-triangle me-1"></i>Request Revision</button>`;

    this.renderModal({ id: 'revisionModal', title: 'Request Revision', body, footer, size: 'md' });
};

App.cpSubmitRevision = async function(id) {
    const comment = document.getElementById('cpRevisionComment')?.value?.trim();
    if (!comment) { this.showToast('Please specify what needs to be revised.', 'warning'); return; }

    const res = await this.api('request_permit_revision', { id, comment });
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('revisionModal'))?.hide();
        this.showToast('Revision requested.', 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    }
};

// ── Document Upload Modal ──────────────────────────────────────────────────
App.cpOpenUploadModal = function(permitId, presetType) {
    const docTypes = [
        { value: 'valid_id', label: 'Valid Government ID' },
        { value: 'worker_list', label: 'Worker List' },
        { value: 'scope_of_work', label: 'Scope of Work' },
        { value: 'floor_plan_sketch', label: 'Floor Plan / Sketch' },
        { value: 'architectural_plans', label: 'Architectural Plans' },
        { value: 'bill_of_materials', label: 'Bill of Materials' },
        { value: 'proof_of_ownership', label: 'Proof of Ownership' },
        { value: 'neighbor_consent', label: 'Neighbor Consent Form' },
        { value: 'lgu_building_permit', label: 'LGU Building Permit' },
        { value: 'building_permit', label: 'Building Permit' },
        { value: 'site_plan', label: 'Site Plan / Floor Plan' },
        { value: 'contractors_license', label: "Contractor's License / ID" },
        { value: 'undertaking', label: "Homeowner's Signed Undertaking" },
        { value: 'photo', label: 'Progress Photo' },
        { value: 'completion_photo', label: 'Completion Photo' },
        { value: 'additional', label: 'Additional Document' }
    ];
    const body = `
    <form id="docUploadForm" enctype="multipart/form-data">
        <div class="mb-3">
            <label for="cpDocType" class="form-label">Document Type</label>
            <select id="cpDocType" class="form-select" aria-label="Document type">
                ${docTypes.map(dt => `<option value="${dt.value}" ${presetType === dt.value ? 'selected' : ''}>${dt.label}</option>`).join('')}
            </select>
        </div>
        <div class="mb-3">
            <label for="cpDocLabel" class="form-label">Label (optional)</label>
            <input type="text" id="cpDocLabel" class="form-control" placeholder="e.g. Updated building permit">
        </div>
        <div class="mb-3">
            <label for="cpDocFile" class="form-label">File <span class="text-danger">*</span></label>
            <input type="file" id="cpDocFile" class="form-control" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf" required aria-required="true">
            <div class="form-text">Accepted: JPG, PNG, GIF, WEBP, PDF. Max 10MB.</div>
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" onclick="App.cpUploadDoc(${permitId})"><i class="bi bi-upload me-1"></i>Upload</button>`;

    this.renderModal({ id: 'docUploadModal', title: 'Upload Document', body, footer, size: 'md' });
};

App.cpUploadDoc = async function(permitId) {
    const fileInput = document.getElementById('cpDocFile');
    if (!fileInput?.files?.length) { this.showToast('Please select a file.', 'warning'); return; }

    const fd = new FormData();
    fd.append('file', fileInput.files[0]);
    fd.append('permit_id', permitId);
    fd.append('document_type', document.getElementById('cpDocType').value);
    fd.append('label', document.getElementById('cpDocLabel')?.value || '');

    const res = await this.api('upload_construction_doc', fd);
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('docUploadModal'))?.hide();
        this.showToast('Document uploaded.', 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), permitId);
    }
};

App.cpDeleteDoc = async function(docId) {
    if (!confirm('Delete this document?')) return;
    const res = await this.api('delete_construction_doc', { id: docId });
    if (res?.status === 'success') {
        this.showToast('Document deleted.', 'success');
        // Refresh detail page
        const hash = window.location.hash;
        const match = hash.match(/\/construction_permits\/(\d+)/);
        if (match) await this.renderPermitDetailPage(document.getElementById('main-content'), Number.parseInt(match[1], 10));
    }
};

// ── Workers ────────────────────────────────────────────────────────────────
App.cpOpenWorkerModal = function(permitId, existing = null) {
    const isEdit = !!existing;
    const body = `
    <form id="workerForm">
        ${existing?.id ? `<input type="hidden" name="id" value="${existing.id}">` : ''}
        <input type="hidden" name="permit_id" value="${permitId}">
        <div class="mb-3">
            <label class="form-label">Worker Name <span class="text-danger">*</span></label>
            <input type="text" name="worker_name" class="form-control" value="${App.sanitizeHTML(existing?.worker_name || '')}" required>
        </div>
        <div class="mb-3">
            <label class="form-label">Role</label>
            <input type="text" name="role" class="form-control" value="${App.sanitizeHTML(existing?.role || '')}" placeholder="e.g. Foreman, Electrician, Laborer">
        </div>
        <div class="mb-3">
            <label class="form-label">ID Number</label>
            <input type="text" name="id_number" class="form-control" value="${App.sanitizeHTML(existing?.id_number || '')}" placeholder="Gov't ID or company ID">
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" onclick="App.cpSaveWorker()"><i class="bi bi-check-lg me-1"></i>${isEdit ? 'Update' : 'Add Worker'}</button>`;

    this.renderModal({ id: 'workerModal', title: isEdit ? 'Edit Worker' : 'Add Worker', body, footer, size: 'md' });
};

App.cpSaveWorker = async function() {
    const form = document.getElementById('workerForm');
    const fd = new FormData(form);
    const data = Object.fromEntries(fd);
    if (!data.worker_name?.trim()) { this.showToast('Worker name is required.', 'warning'); return; }

    const res = await this.api('save_construction_worker', data);
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('workerModal'))?.hide();
        this.showToast(res.message, 'success');
        const hash = window.location.hash;
        const match = hash.match(/\/construction_permits\/(\d+)/);
        if (match) await this.renderPermitDetailPage(document.getElementById('main-content'), Number.parseInt(match[1], 10));
    }
};

App.cpDeleteWorker = async function(workerId) {
    if (!confirm('Remove this worker?')) return;
    const res = await this.api('delete_construction_worker', { id: workerId });
    if (res?.status === 'success') {
        this.showToast('Worker removed.', 'success');
        const hash = window.location.hash;
        const match = hash.match(/\/construction_permits\/(\d+)/);
        if (match) await this.renderPermitDetailPage(document.getElementById('main-content'), Number.parseInt(match[1], 10));
    }
};

// ── Assignment ─────────────────────────────────────────────────────────────
App.cpAssign = async function(permitId) {
    const assignedTo = document.getElementById('cpAssignee')?.value || 0;
    const res = await this.api('assign_permit', { id: permitId, assigned_to: Number.parseInt(assignedTo, 10) });
    if (res?.status === 'success') {
        this.showToast(res.message, 'success');
    }
};

// ── Comments ───────────────────────────────────────────────────────────────
App.cpAddComment = async function(permitId) {
    const input = document.getElementById('cpCommentInput');
    const comment = input?.value?.trim();
    if (!comment) return;

    const res = await this.api('add_permit_comment', { permit_id: permitId, comment });
    if (res?.status === 'success') {
        input.value = '';
        await this.renderPermitDetailPage(document.getElementById('main-content'), permitId);
    }
};

// ══════════════════════════════════════════════════════════════════════════
// ── PIPELINE ACTIONS ────────────────────────────────────────────────────
// ══════════════════════════════════════════════════════════════════════════

// Submit draft → pre_clearance (auto delinquency check)
App.cpSubmitPermit = async function(id, e) {
    if (!confirm('Submit this permit for review? A delinquency check will be run on the property.')) return;
    const btn = e?.target?.closest('button');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Submitting...'; }
    const res = await this.api('submit_permit', { id });
    if (res?.status === 'success') {
        if (res.cleared === false) {
            this.showToast(res.message, 'danger');
        } else {
            this.showToast(res.message, 'success');
        }
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    } else {
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-send me-1"></i>Submit for Review'; }
    }
};

// Verify documents → technical_review or awaiting_payment
App.cpVerifyDocs = async function(id, e) {
    if (!confirm('Verify all required documents are complete?')) return;
    const btn = e?.target?.closest('button');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Verifying...'; }
    const res = await this.api('verify_permit_docs', { id });
    if (res?.status === 'success') {
        this.showToast(res.message, 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    } else if (res?.missing) {
        const missing = res.missing.map(m => `• ${m}`).join('\n');
        this.showToast(`Missing documents:\n${missing}`, 'warning');
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check2-all me-1"></i>Verify Documents'; }
    } else {
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check2-all me-1"></i>Verify Documents'; }
    }
};

// Confirm payment → final_approval
App.cpConfirmPayment = async function(id, e) {
    if (!confirm('Verify and confirm the construction bond payment? The system will check the Payments records to validate.')) return;
    const btn = e?.target?.closest('button');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Verifying payment...'; }
    const res = await this.api('confirm_permit_payment', { id });
    if (res?.status === 'success') {
        this.showToast(res.message, 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    } else {
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-credit-card me-1"></i>Confirm Payment'; }
    }
};

// Mark construction completed
App.cpCompletePermit = async function(id, e) {
    if (!confirm('Mark this construction as completed? Worker permits and gate passes will be expired.')) return;
    const btn = e?.target?.closest('button');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Completing...'; }
    const res = await this.api('complete_permit', { id });
    if (res?.status === 'success') {
        this.showToast(res.message, 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    } else {
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-flag-fill me-1"></i>Mark Completed'; }
    }
};

// Release bond modal
App.cpOpenReleaseBondModal = function(id) {
    const body = `
    <form id="releaseBondForm">
        <div class="mb-3">
            <label for="cpDeductionAmount" class="form-label">Deduction Amount</label>
            <div class="input-group">
                <span class="input-group-text">₱</span>
                <input type="number" id="cpDeductionAmount" class="form-control" min="0" step="0.01" value="0.00" placeholder="0.00" aria-label="Deduction amount in pesos">
            </div>
            <div class="form-text">Deduct from the bond for property damage or violations. Leave at 0 for full refund.</div>
        </div>
        <div class="mb-3">
            <label for="cpDeductionReason" class="form-label">Deduction Reason</label>
            <textarea id="cpDeductionReason" class="form-control" rows="3" placeholder="Describe the reason for deduction (if any)..." aria-label="Reason for deduction"></textarea>
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-success" onclick="App.cpReleaseBond(${id})"><i class="bi bi-cash-stack me-1"></i>Release Bond</button>`;

    this.renderModal({ id: 'releaseBondModal', title: 'Release Construction Bond', body, footer, size: 'md' });
};

App.cpReleaseBond = async function(id) {
    const deductionAmount = document.getElementById('cpDeductionAmount')?.value || '0';
    const deductionReason = document.getElementById('cpDeductionReason')?.value?.trim() || '';

    if (Number(deductionAmount) > 0 && !deductionReason) {
        this.showToast('Please provide a reason for the deduction.', 'warning');
        return;
    }

    if (!confirm(`Release bond with ₱${Number(deductionAmount).toLocaleString('en-PH', { minimumFractionDigits: 2 })} deduction?`)) return;

    const res = await this.api('release_permit_bond', {
        id,
        deduction_amount: deductionAmount,
        deduction_reason: deductionReason
    });

    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('releaseBondModal'))?.hide();
        this.showToast(res.message, 'success');
        await this.renderPermitDetailPage(document.getElementById('main-content'), id);
    }
};

// ══════════════════════════════════════════════════════════════════════════
// ── NEIGHBOR CONSENT ────────────────────────────────────────────────────
// ══════════════════════════════════════════════════════════════════════════
App.cpToggleNeighborConsent = async function(id, received) {
    const res = await this.api('update_neighbor_consent', { id, received: received ? 1 : 0 });
    if (res?.status === 'success') {
        this.showToast(res.message, 'success');
    }
};

// ══════════════════════════════════════════════════════════════════════════
// ── DAMAGE TICKETS ──────────────────────────────────────────────────────
// ══════════════════════════════════════════════════════════════════════════
App.cpOpenDamageTicketModal = function(permitId, existing) {
    const isEdit = !!existing?.id;
    const body = `
    <form id="damageTicketForm">
        ${isEdit ? `<input type="hidden" name="id" value="${existing.id}">` : ''}
        <input type="hidden" name="permit_id" value="${permitId}">
        <div class="mb-3">
            <label for="cpDamageDesc" class="form-label">Description <span class="text-danger">*</span></label>
            <textarea id="cpDamageDesc" name="description" class="form-control" rows="3" required aria-required="true" placeholder="Describe the damage...">${App.sanitizeHTML(existing?.description || '')}</textarea>
        </div>
        <div class="mb-3">
            <label for="cpDamageCost" class="form-label">Estimated Repair Cost</label>
            <div class="input-group">
                <span class="input-group-text">₱</span>
                <input type="number" id="cpDamageCost" name="estimated_cost" class="form-control" min="0" step="0.01" value="${existing?.estimated_cost || '0.00'}" aria-label="Estimated cost">
            </div>
        </div>
        ${isEdit ? `
        <div class="mb-3">
            <label for="cpDamageStatus" class="form-label">Status</label>
            <select id="cpDamageStatus" name="ticket_status" class="form-select" aria-label="Ticket status">
                ${['open', 'assessed', 'deducted', 'resolved', 'disputed'].map(s => `<option value="${s}" ${existing?.status === s ? 'selected' : ''}>${s.charAt(0).toUpperCase() + s.slice(1)}</option>`).join('')}
            </select>
        </div>` : ''}
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-warning" onclick="App.cpSaveDamageTicket()"><i class="bi bi-check-lg me-1"></i>${isEdit ? 'Update' : 'Report Damage'}</button>`;

    this.renderModal({ id: 'damageTicketModal', title: isEdit ? 'Edit Damage Ticket' : 'Report Property Damage', body, footer, size: 'md' });
};

App.cpSaveDamageTicket = async function() {
    const form = document.getElementById('damageTicketForm');
    const fd = new FormData(form);
    const data = Object.fromEntries(fd);
    if (!data.description?.trim()) { this.showToast('Description is required.', 'warning'); return; }

    const res = await this.api('save_damage_ticket', data);
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('damageTicketModal'))?.hide();
        this.showToast(res.message, 'success');
        const hash = window.location.hash;
        const match = hash.match(/\/construction_permits\/(\d+)/);
        if (match) await this.renderPermitDetailPage(document.getElementById('main-content'), Number.parseInt(match[1], 10));
    }
};

App.cpDeleteDamageTicket = async function(ticketId) {
    if (!confirm('Delete this damage ticket?')) return;
    const res = await this.api('delete_damage_ticket', { id: ticketId });
    if (res?.status === 'success') {
        this.showToast('Damage ticket deleted.', 'success');
        const hash = window.location.hash;
        const match = hash.match(/\/construction_permits\/(\d+)/);
        if (match) await this.renderPermitDetailPage(document.getElementById('main-content'), Number.parseInt(match[1], 10));
    }
};

// ══════════════════════════════════════════════════════════════════════════
// ── PRINT FUNCTIONS ─────────────────────────────────────────────────────
// ══════════════════════════════════════════════════════════════════════════

App.cpDownloadWorkersPermit = function(permitId) {
    const base = (this.apiBaseUrl || 'php/api.php').replace(/\?.*$/, '');
    window.open(`${base}?action=generate_workers_permit_pdf&id=${encodeURIComponent(permitId)}`, '_blank');
};

App.cpPrintBuildingPermit = async function(id) {
    const res = await this.api('get_construction_permit', { id }, 'GET');
    if (res?.status !== 'success') { this.showToast('Failed to load permit data.', 'danger'); return; }
    const p = res.data;
    const workers = p.workers || [];
    const isCompleted = ['completed', 'bond_released'].includes(p.status);
    const watermarkLabel = p.status === 'bond_released' ? 'CLOSED' : 'COMPLETED';

    const printHtml = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Building Permit - ${this.sanitizeHTML(p.permit_number)}</title>
<style>
    @page { size: A4 portrait; margin: 15mm; }
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 11pt; color: #333; line-height: 1.5; position: relative; }
    ${isCompleted ? `.watermark { position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%) rotate(-35deg); font-size: 100pt; font-weight: bold; color: rgba(220, 53, 69, 0.12); text-transform: uppercase; letter-spacing: 12px; pointer-events: none; z-index: 9999; white-space: nowrap; }
    .status-stamp { text-align: center; margin: 12px 0; padding: 8px 24px; border: 3px solid #dc3545; color: #dc3545; display: inline-block; font-size: 14pt; font-weight: bold; letter-spacing: 3px; text-transform: uppercase; border-radius: 6px; }` : ''}
    .header { text-align: center; border-bottom: 3px double #333; padding-bottom: 12px; margin-bottom: 16px; }
    .header h1 { font-size: 16pt; text-transform: uppercase; letter-spacing: 2px; }
    .header h2 { font-size: 12pt; font-weight: normal; color: #555; margin-top: 4px; }
    .permit-number { font-size: 14pt; font-weight: bold; color: #0d6efd; margin: 8px 0; }
    .section { margin-bottom: 16px; }
    .section-title { font-size: 11pt; font-weight: bold; text-transform: uppercase; border-bottom: 1px solid #ccc; padding-bottom: 4px; margin-bottom: 8px; }
    .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 24px; }
    .info-item label { font-size: 9pt; color: #777; text-transform: uppercase; display: block; }
    .info-item span { font-weight: 600; }
    table { width: 100%; border-collapse: collapse; font-size: 10pt; }
    th, td { border: 1px solid #ccc; padding: 5px 8px; text-align: left; }
    th { background: #f5f5f5; font-size: 9pt; text-transform: uppercase; }
    .conditions { font-size: 9pt; padding: 8px; background: #f9f9f9; border: 1px solid #ddd; border-radius: 4px; }
    .conditions li { margin-bottom: 4px; }
    .signature-block { margin-top: 32px; display: flex; justify-content: space-between; }
    .sig-box { width: 45%; text-align: center; }
    .sig-box img { max-height: 80px; display: block; margin: 0 auto 4px; }
    .sig-line { border-top: 1px solid #333; padding-top: 4px; font-size: 10pt; }
    .qr-block { text-align: center; margin-top: 24px; }
    .footer { text-align: center; font-size: 8pt; color: #999; margin-top: 24px; border-top: 1px solid #ddd; padding-top: 8px; }
    @media print { body { print-color-adjust: exact; -webkit-print-color-adjust: exact; } }
</style>
</head>
<body>
${isCompleted ? `<div class="watermark">${watermarkLabel}</div>` : ''}
<div class="header">
    <h1>${this.sanitizeHTML((this.settings && (this.settings.hoa_name || this.settings.company_name)) || 'HOA')}</h1>
    <h2>Construction Permit</h2>
    <div class="permit-number">${this.sanitizeHTML(p.permit_number)}</div>
    <div style="font-size:10pt;color:#555">${cpPermitTypeLabel(p.permit_type)}</div>
    ${isCompleted ? `<div class="status-stamp">${watermarkLabel}</div>` : ''}
</div>

<div class="section">
    <div class="section-title">Property & Applicant</div>
    <div class="info-grid">
        <div class="info-item"><label>Property</label><span>${this.sanitizeHTML(p.property_label || '')} ${typeof App.renderStandingPill === 'function' ? App.renderStandingPill(p, { size: 'sm' }) : ''}</span></div>
        <div class="info-item"><label>Permit Type</label><span>${cpPermitTypeLabel(p.permit_type)}</span></div>
        <div class="info-item"><label>Bond</label><span>${this.sanitizeHTML(p.bond_type_name || p.bond_type_code)} (${cpCurrency(p.bond_amount || p.bond_type_amount)})</span></div>
        <div class="info-item"><label>Estimated Cost</label><span>${p.estimated_cost ? cpCurrency(p.estimated_cost) : '—'}</span></div>
    </div>
</div>

<div class="section">
    <div class="section-title">Project Details</div>
    <div class="info-grid">
        <div class="info-item"><label>Description</label><span>${this.sanitizeHTML(p.project_description)}</span></div>
        <div class="info-item"><label>Contractor</label><span>${this.sanitizeHTML(p.contractor_name || '—')}${p.contractor_contact ? ' / ' + this.sanitizeHTML(p.contractor_contact) : ''}</span></div>
        <div class="info-item"><label>Start Date</label><span>${cpFormatDate(p.estimated_start_date)}</span></div>
        <div class="info-item"><label>End Date</label><span>${cpFormatDate(p.estimated_end_date)}</span></div>
        ${p.working_hours_start ? `<div class="info-item"><label>Working Hours</label><span>${this.sanitizeHTML(p.working_hours_start)} – ${this.sanitizeHTML(p.working_hours_end)}</span></div>` : ''}
    </div>
</div>

${workers.length ? `
<div class="section">
    <div class="section-title">Registered Workers (${workers.length})</div>
    <table>
        <thead><tr><th>#</th><th>Name</th><th>Role</th><th>ID Number</th><th>Card #</th></tr></thead>
        <tbody>${workers.map((w, i) => `<tr>
            <td>${i + 1}</td>
            <td>${this.sanitizeHTML(w.worker_name)}</td>
            <td>${this.sanitizeHTML(w.role || '—')}</td>
            <td>${this.sanitizeHTML(w.id_number || '—')}</td>
            <td>${this.sanitizeHTML(w.permit_card_number || '—')}</td>
        </tr>`).join('')}</tbody>
    </table>
</div>` : ''}

<div class="section">
    <div class="section-title">Conditions & Restrictions</div>
    <div class="conditions">
        <ol>
            <li>Construction work is limited to the approved scope described above.</li>
            <li>All workers must carry valid Worker Permit Cards at all times within the subdivision.</li>
            <li>Workers are restricted to the assigned property only — no roaming.</li>
            <li>Working hours: ${p.working_hours_start || '08:00'} – ${p.working_hours_end || '17:00'} only. No work on Sundays and holidays.</li>
            <li>The construction bond will be refunded upon completion inspection, less any assessed damages.</li>
            <li>Violations may result in immediate revocation of this permit.</li>
        </ol>
    </div>
</div>

<div class="signature-block">
    <div class="sig-box">
        ${p.signature_data ? `<img src="${p.signature_data}" alt="Signature">` : '<div style="height:80px"></div>'}
        <div class="sig-line">${this.sanitizeHTML(p.approved_by_name || '________________')}</div>
        <div style="font-size:9pt;color:#777">${this.sanitizeHTML(p.signer_title || 'Authorized Signatory')}</div>
    </div>
    <div class="sig-box">
        <div style="height:80px"></div>
        <div class="sig-line">Homeowner / Applicant</div>
        <div style="font-size:9pt;color:#777">Conforme</div>
    </div>
</div>

<div class="footer">
    Printed on ${new Date().toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })} &bull;
    This document is system-generated and valid only with proper digital signature.
</div>
</body></html>`;
    const printBlob = new Blob([printHtml], { type: 'text/html' });
    const printBlobUrl = URL.createObjectURL(printBlob);
    const printWindow = window.open(printBlobUrl, '_blank', 'width=800,height=1100');
    if (!printWindow) { URL.revokeObjectURL(printBlobUrl); this.showToast('Pop-up blocked. Please allow pop-ups for this site.', 'warning'); return; }
    printWindow.onload = () => { URL.revokeObjectURL(printBlobUrl); printWindow.print(); };
};

App.cpPrintGatePass = async function(id) {
    const res = await this.api('get_construction_permit', { id }, 'GET');
    if (res?.status !== 'success') { this.showToast('Failed to load permit data.', 'danger'); return; }
    const p = res.data;
    const isCompleted = ['completed', 'bond_released'].includes(p.status);

    // Build QR data URL: scan endpoint with pass_code of first worker
    const workers = p.workers || [];
    const firstPassCode = workers.find(w => w.pass_code)?.pass_code || p.permit_number;
    const qrPayload = `${window.location.origin}/guardportal/?verify=${firstPassCode}`;

    const gateHtml = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Gate Pass - ${this.sanitizeHTML(p.permit_number)}</title>
<style>
    @page { size: A4 portrait; margin: 10mm; }
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 10pt; }
    .pass { width: 100%; max-width: 190mm; margin: 0 auto; border: 2px solid #333; border-radius: 8px; padding: 20px; max-height: 140mm; }
    .pass-header { text-align: center; border-bottom: 2px solid #333; padding-bottom: 10px; margin-bottom: 12px; }
    .pass-header h1 { font-size: 14pt; }
    .pass-header h2 { font-size: 18pt; color: #dc3545; letter-spacing: 3px; }
    .pass-content { display: flex; gap: 20px; align-items: flex-start; }
    .pass-details { flex: 1; }
    .pass-body { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 24px; }
    .pass-item label { font-size: 8pt; color: #777; text-transform: uppercase; display: block; }
    .pass-item span { font-weight: 600; font-size: 11pt; }
    .pass-qr { flex-shrink: 0; text-align: center; }
    .pass-qr canvas { border: 1px solid #ddd; border-radius: 4px; }
    .pass-qr .scan-label { font-size: 7pt; color: #777; margin-top: 4px; text-transform: uppercase; letter-spacing: 1px; }
    .pass-workers { margin-top: 12px; }
    .pass-workers h3 { font-size: 9pt; color: #333; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 4px; border-bottom: 1px solid #ddd; padding-bottom: 2px; }
    .pass-workers table { width: 100%; font-size: 8pt; border-collapse: collapse; }
    .pass-workers th { text-align: left; color: #777; font-weight: 600; padding: 2px 4px; border-bottom: 1px solid #ddd; }
    .pass-workers td { padding: 2px 4px; border-bottom: 1px solid #f0f0f0; }
    .pass-restriction { background: #fff3cd; border: 1px solid #ffc107; padding: 8px; border-radius: 4px; margin-top: 12px; text-align: center; font-weight: bold; font-size: 9pt; }
    .pass-footer { text-align: center; margin-top: 10px; font-size: 8pt; color: #999; }
    ${isCompleted ? `.watermark { position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%) rotate(-35deg); font-size: 72pt; font-weight: bold; color: rgba(220, 53, 69, 0.15); text-transform: uppercase; letter-spacing: 10px; pointer-events: none; z-index: 9999; white-space: nowrap; }
    .expired-banner { background: #dc3545; color: #fff; text-align: center; font-size: 14pt; font-weight: bold; letter-spacing: 3px; padding: 6px; border-radius: 4px; margin-bottom: 10px; }` : ''}
    @media print { body { print-color-adjust: exact; -webkit-print-color-adjust: exact; } }
</style>
<script>
// Minimal QR Code generator (QR Code Model 2, alphanumeric/byte)
${App._qrCodeGeneratorScript()}
</script>
</head>
<body>
${isCompleted ? `<div class="watermark">EXPIRED</div>` : ''}
<div class="pass">
    ${isCompleted ? `<div class="expired-banner">⛔ EXPIRED — FOR RECORDS ONLY</div>` : ''}
    <div class="pass-header">
        <h1>${this.sanitizeHTML(this.settings?.hoa_name || 'HOA')}${this.settings?.subdivision_name ? ' — ' + this.sanitizeHTML(this.settings.subdivision_name) : ''}</h1>
        <h2>CONSTRUCTION GATE PASS</h2>
    </div>
    <div class="pass-content">
        <div class="pass-details">
            <div class="pass-body">
                <div class="pass-item"><label>Permit Number</label><span>${this.sanitizeHTML(p.permit_number)}</span></div>
                <div class="pass-item"><label>Permit Type</label><span>${cpPermitTypeLabel(p.permit_type)}</span></div>
                <div class="pass-item"><label>Property</label><span>${this.sanitizeHTML(p.property_label || '')}</span></div>
                <div class="pass-item"><label>Contractor</label><span>${this.sanitizeHTML(p.contractor_name || '—')}</span></div>
                <div class="pass-item"><label>Valid From</label><span>${cpFormatDate(p.estimated_start_date)}</span></div>
                <div class="pass-item"><label>Valid Until</label><span>${cpFormatDate(p.estimated_end_date)}</span></div>
                <div class="pass-item"><label>Working Hours</label><span>${p.working_hours_start || '08:00'} – ${p.working_hours_end || '17:00'}</span></div>
                <div class="pass-item"><label>Workers</label><span>${workers.length} registered</span></div>
            </div>
            ${workers.length ? `
            <div class="pass-workers">
                <h3>Authorized Workers</h3>
                <table>
                    <thead><tr><th>Name</th><th>Role</th><th>Card #</th><th>Status</th></tr></thead>
                    <tbody>
                        ${workers.map(w => `<tr>
                            <td>${App.sanitizeHTML(w.worker_name)}</td>
                            <td>${App.sanitizeHTML(w.role || '—')}</td>
                            <td>${App.sanitizeHTML(w.permit_card_number || '—')}</td>
                            <td>${w.status || '—'}</td>
                        </tr>`).join('')}
                    </tbody>
                </table>
            </div>` : ''}
        </div>
        <div class="pass-qr">
            <canvas id="qrCanvas"></canvas>
            <div class="scan-label">Scan to verify</div>
        </div>
    </div>
    <div class="pass-restriction">
        ⚠ CONSTRUCTION VEHICLES AND WORKERS ARE RESTRICTED TO THE ASSIGNED PROPERTY ONLY.<br>
        ALL WORKERS MUST PRESENT VALID WORKER PERMIT CARDS AT THE GATE.
    </div>
    <div class="pass-footer">
        Approved: ${cpFormatDate(p.approved_at)} by ${this.sanitizeHTML(p.approved_by_name || '—')} &bull;
        This pass is valid only for the duration and scope stated above.
    </div>
</div>
<script>
    try {
        generateQR(document.getElementById('qrCanvas'), ${JSON.stringify(qrPayload)}, 120);
    } catch(e) { console.warn('QR generation failed:', e); }
</script>
</body></html>`;
    const gateBlob = new Blob([gateHtml], { type: 'text/html' });
    const gateBlobUrl = URL.createObjectURL(gateBlob);
    const printWindow = window.open(gateBlobUrl, '_blank', 'width=800,height=600');
    if (!printWindow) { URL.revokeObjectURL(gateBlobUrl); this.showToast('Pop-up blocked. Please allow pop-ups for this site.', 'warning'); return; }
    printWindow.onload = () => { URL.revokeObjectURL(gateBlobUrl); printWindow.print(); };
};

App.cpPrintWorkerCard = async function(permitId, workerId) {
    const res = await this.api('get_construction_permit', { id: permitId }, 'GET');
    if (res?.status !== 'success') { this.showToast('Failed to load permit data.', 'danger'); return; }
    const p = res.data;
    const w = (p.workers || []).find(x => x.id == workerId);
    if (!w) { this.showToast('Worker not found.', 'danger'); return; }
    const isExpired = w.status === 'expired' || ['completed', 'bond_released'].includes(p.status);

    const cardHtml = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Worker Card - ${this.sanitizeHTML(w.worker_name)}</title>
<style>
    @page { size: 85.6mm 54mm; margin: 0; }
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; }
    .card { width: 85.6mm; height: 54mm; border: 1px solid #333; border-radius: 4px; overflow: hidden; page-break-after: always; }
    .card-front { height: 100%; padding: 6px 8px; display: flex; flex-direction: column; }
    .card-header-bar { background: #0d6efd; color: #fff; margin: -6px -8px 6px; padding: 4px 8px; font-size: 7pt; text-transform: uppercase; letter-spacing: 1px; text-align: center; font-weight: bold; }
    .card-body-content { flex: 1; display: flex; gap: 8px; }
    .card-photo { width: 28mm; height: 32mm; background: #f0f0f0; border: 1px solid #ddd; display: flex; align-items: center; justify-content: center; font-size: 7pt; color: #999; border-radius: 2px; }
    .card-info { flex: 1; }
    .card-info .name { font-size: 10pt; font-weight: bold; margin-bottom: 2px; }
    .card-info .detail { font-size: 7pt; color: #555; margin-bottom: 1px; }
    .card-info .detail label { color: #999; }
    .card-info .card-num { font-size: 9pt; font-weight: bold; color: #0d6efd; margin-top: 4px; }
    .card-footer-bar { font-size: 6pt; color: #777; text-align: center; padding-top: 2px; border-top: 1px solid #eee; }
    .card-back { height: 100%; padding: 6px 8px; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; }
    .card-back .hoa-name { font-size: 8pt; font-weight: bold; margin-bottom: 4px; }
    .card-back .dates { font-size: 7pt; color: #555; margin: 4px 0; }
    .card-back .restriction { font-size: 6.5pt; color: #dc3545; font-weight: bold; border: 1px solid #dc3545; padding: 3px 6px; border-radius: 2px; margin-top: 4px; }
    ${isExpired ? `.card-expired-overlay { position: absolute; top: 0; left: 0; right: 0; bottom: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; }
    .card-expired-overlay span { font-size: 24pt; font-weight: bold; color: rgba(220, 53, 69, 0.25); transform: rotate(-25deg); letter-spacing: 6px; text-transform: uppercase; }
    .card { position: relative; }
    .card-header-bar { background: #6c757d !important; }` : ''}
    @media print { body { print-color-adjust: exact; -webkit-print-color-adjust: exact; } }
</style>
</head>
<body>
<!-- Front -->
<div class="card">
    ${isExpired ? '<div class="card-expired-overlay"><span>EXPIRED</span></div>' : ''}
    <div class="card-front">
        <div class="card-header-bar">Worker Permit Card</div>
        <div class="card-body-content">
            <div class="card-photo">PHOTO</div>
            <div class="card-info">
                <div class="name">${this.sanitizeHTML(w.worker_name)}</div>
                <div class="detail"><label>Role: </label>${this.sanitizeHTML(w.role || '—')}</div>
                <div class="detail"><label>ID #: </label>${this.sanitizeHTML(w.id_number || '—')}</div>
                <div class="detail"><label>Property: </label>${this.sanitizeHTML(p.property_label || '')}</div>
                <div class="detail"><label>Permit: </label>${this.sanitizeHTML(p.permit_number)}</div>
                <div class="card-num">${this.sanitizeHTML(w.permit_card_number || '—')}</div>
            </div>
        </div>
        <div class="card-footer-bar">Valid: ${cpFormatDate(w.valid_from)} – ${cpFormatDate(w.valid_until)}</div>
    </div>
</div>
<!-- Back -->
<div class="card">
    <div class="card-back">
        <div class="hoa-name">${this.escapeHtml(this.settings?.hoa_name || this.settings?.company_name || 'HOA')}</div>
        <div class="dates">
            Valid: ${cpFormatDate(w.valid_from)} – ${cpFormatDate(w.valid_until)}<br>
            Hours: ${p.working_hours_start || '08:00'} – ${p.working_hours_end || '17:00'}
        </div>
        <div class="restriction">RESTRICTED TO CONSTRUCTION SITE ONLY</div>
    </div>
</div>
</body></html>`;
    const cardBlob = new Blob([cardHtml], { type: 'text/html' });
    const cardBlobUrl = URL.createObjectURL(cardBlob);
    const printWindow = window.open(cardBlobUrl, '_blank', 'width=500,height=400');
    if (!printWindow) { URL.revokeObjectURL(cardBlobUrl); this.showToast('Pop-up blocked. Please allow pop-ups for this site.', 'warning'); return; }
    printWindow.onload = () => { URL.revokeObjectURL(cardBlobUrl); printWindow.print(); };
};

// ══════════════════════════════════════════════════════════════════════════
// ── WORKFLOW EDITOR (Settings Tab) ──────────────────────────────────────
// ══════════════════════════════════════════════════════════════════════════
App.renderWorkflowEditor = async function(container) {
    const res = await this.api('get_permit_workflow', {}, 'GET');
    if (res?.status !== 'success') { container.innerHTML = '<div class="alert alert-danger">Failed to load workflow.</div>'; return; }

    const steps = res.data || [];
    this.constructionPermitsState.workflow = steps;

    // Validate workflow
    const valRes = await this.api('validate_permit_workflow', {}, 'GET', false);
    const validation = valRes?.data || { valid: true, errors: [], warnings: [] };

    const validationHtml = (!validation.valid || validation.warnings?.length) ? `
        <div class="alert ${validation.valid ? 'alert-warning' : 'alert-danger'} py-2 mb-3">
            ${validation.errors?.map(e => `<div><i class="bi bi-x-circle me-1"></i>${App.sanitizeHTML(e)}</div>`).join('') || ''}
            ${validation.warnings?.map(w => `<div><i class="bi bi-exclamation-triangle me-1"></i>${App.sanitizeHTML(w)}</div>`).join('') || ''}
        </div>` : `<div class="alert alert-success py-2 mb-3"><i class="bi bi-check-circle me-1"></i>Workflow is valid. ${validation.step_count} steps enabled.</div>`;

    // Pipeline preview
    const mainLine = steps.filter(s => s.is_enabled && !s.is_branch && !s.is_terminal);
    const terminals = steps.filter(s => s.is_enabled && s.is_terminal);

    const pipelineHtml = mainLine.map((s, i) =>
        `<span class="badge py-2 px-3" style="background:${s.color};font-size:.8rem">${App.sanitizeHTML(s.label)}</span>` +
        (i < mainLine.length - 1 ? ' <i class="bi bi-arrow-right text-muted"></i> ' : '')
    ).join('') +
    (terminals.length ? ' <span class="text-muted mx-2">|</span> ' + terminals.map(s => `<span class="badge py-2 px-3" style="background:${s.color};font-size:.8rem">${App.sanitizeHTML(s.label)}</span>`).join(' ') : '');

    const stepsHtml = steps.map((s, idx) => {
        const flags = [];
        if (s.is_start) flags.push('<span class="badge bg-primary">Start</span>');
        if (s.is_terminal) flags.push('<span class="badge bg-dark">Terminal</span>');
        if (s.is_branch) flags.push('<span class="badge bg-info">Branch</span>');
        if (s.requires_signature) flags.push('<span class="badge bg-warning text-dark">✍ Signature</span>');
        if (s.triggers_pdf) flags.push('<span class="badge bg-success">📄 PDF</span>');
        if (s.step_type === 'payment') flags.push('<span class="badge bg-purple" style="background:#6f42c1">💳 Payment</span>');

        return `
        <div class="d-flex align-items-center border-bottom py-2 px-3 wf-step-row" data-id="${s.id}">
            <span class="me-2 text-muted" style="cursor:grab"><i class="bi bi-grip-vertical"></i></span>
            <span class="badge me-2" style="background:${s.color};width:24px;height:24px;display:flex;align-items:center;justify-content:center"><i class="bi ${s.icon}"></i></span>
            <div class="flex-grow-1">
                <strong class="small">${App.sanitizeHTML(s.label)}</strong>
                <code class="small text-muted ms-1">${App.sanitizeHTML(s.step_key)}</code>
                <span class="small text-muted ms-2">[${App.sanitizeHTML(s.actor)}]</span>
                ${flags.join(' ')}
            </div>
            <div class="d-flex align-items-center gap-1">
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" ${s.is_enabled ? 'checked' : ''} ${s.is_system && (s.is_start || s.is_terminal || s.step_type === 'payment') ? 'disabled' : ''} onchange="App.cpToggleStep(${s.id}, this.checked)">
                </div>
                <button class="btn btn-sm btn-outline-primary" onclick="App.cpEditStep(${s.id})" aria-label="Edit step" title="Edit step"><i class="bi bi-pencil"></i></button>
                ${s.is_system
                    ? '<span class="text-muted small ms-1" title="System-protected"><i class="bi bi-lock"></i></span>'
                    : `<button class="btn btn-sm btn-outline-danger" onclick="App.cpDeleteStep(${s.id})" aria-label="Delete step" title="Delete step"><i class="bi bi-trash"></i></button>`}
            </div>
        </div>`;
    }).join('');

    container.innerHTML = `
    <h5 class="mb-3"><i class="bi bi-diagram-3 me-1"></i>Construction Permit Workflow</h5>

    ${validationHtml}

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header py-2"><strong>Pipeline Preview</strong></div>
        <div class="card-body py-2 d-flex flex-wrap align-items-center gap-1">${pipelineHtml}</div>
    </div>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <strong>Workflow Steps (${steps.length})</strong>
            <div class="d-flex gap-2">
                <button class="btn btn-sm btn-outline-primary" onclick="App.cpAddCustomStep()"><i class="bi bi-plus-lg me-1"></i>Add Step</button>
                <button class="btn btn-sm btn-outline-danger" onclick="App.cpResetWorkflow()"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset to Defaults</button>
            </div>
        </div>
        <div class="card-body p-0" id="wfStepsList">${stepsHtml}</div>
    </div>`;
};

// ── Workflow Step Toggle ───────────────────────────────────────────────────
App.cpToggleStep = async function(stepId, enabled) {
    const step = this.constructionPermitsState.workflow.find(s => s.id == stepId);
    if (!step) return;

    const res = await this.api('save_permit_workflow_step', {
        id: stepId,
        label: step.label,
        description: step.description,
        actor: step.actor,
        step_type: step.step_type,
        sort_order: step.sort_order,
        color: step.color,
        icon: step.icon,
        is_branch: step.is_branch ? 1 : 0,
        requires_signature: step.requires_signature ? 1 : 0,
        triggers_pdf: step.triggers_pdf ? 1 : 0,
        notify_homeowner: step.notify_homeowner ? 1 : 0,
        notify_admin: step.notify_admin ? 1 : 0,
        allowed_next_steps: step.allowed_next_steps || [],
        is_enabled: enabled ? 1 : 0
    });

    if (res?.status === 'success') {
        this.showToast(`Step ${enabled ? 'enabled' : 'disabled'}.`, 'success');
    }
};

// ── Edit Step Modal ────────────────────────────────────────────────────────
App.cpEditStep = function(stepId) {
    const s = this.constructionPermitsState.workflow.find(x => x.id == stepId);
    if (!s) return;
    const allSteps = this.constructionPermitsState.workflow;
    const allowed = s.allowed_next_steps || [];

    const body = `
    <form id="editStepForm">
        <input type="hidden" name="id" value="${s.id}">
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Label</label>
                <input type="text" name="label" class="form-control" value="${App.sanitizeHTML(s.label)}" required>
            </div>
            <div class="col-md-6">
                <label class="form-label">Actor</label>
                <select name="actor" class="form-select">
                    ${['homeowner','staff','officer','cashier','system','any'].map(a => `<option value="${a}" ${s.actor === a ? 'selected' : ''}>${a}</option>`).join('')}
                </select>
            </div>
            <div class="col-12">
                <label class="form-label">Description</label>
                <input type="text" name="description" class="form-control" value="${App.sanitizeHTML(s.description || '')}">
            </div>
            <div class="col-md-4">
                <label class="form-label">Color</label>
                <input type="color" name="color" class="form-control form-control-color" value="${s.color || '#6c757d'}">
            </div>
            <div class="col-md-4">
                <label class="form-label">Icon</label>
                <input type="text" name="icon" class="form-control" value="${App.sanitizeHTML(s.icon || 'bi-circle')}" placeholder="bi-circle">
            </div>
            <div class="col-md-4">
                <label class="form-label">Sort Order</label>
                <input type="number" name="sort_order" class="form-control" value="${s.sort_order || 0}">
            </div>
            <div class="col-12">
                <label class="form-label">Flags</label>
                <div class="d-flex flex-wrap gap-3">
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="requires_signature" value="1" ${s.requires_signature ? 'checked' : ''}><label class="form-check-label small">Requires Signature</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="triggers_pdf" value="1" ${s.triggers_pdf ? 'checked' : ''}><label class="form-check-label small">Triggers PDF</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="notify_homeowner" value="1" ${s.notify_homeowner ? 'checked' : ''}><label class="form-check-label small">Notify Homeowner</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="notify_admin" value="1" ${s.notify_admin ? 'checked' : ''}><label class="form-check-label small">Notify Admin</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="is_branch" value="1" ${s.is_branch ? 'checked' : ''}><label class="form-check-label small">Branch Step</label></div>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label">Allowed Next Steps</label>
                <div class="d-flex flex-wrap gap-2">
                    ${allSteps.filter(x => x.id != s.id).map(x => `
                        <div class="form-check">
                            <input class="form-check-input cp-next-step" type="checkbox" value="${x.step_key}" ${allowed.includes(x.step_key) ? 'checked' : ''}>
                            <label class="form-check-label small">${App.sanitizeHTML(x.label)}</label>
                        </div>
                    `).join('')}
                </div>
            </div>
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" onclick="App.cpSaveStep()"><i class="bi bi-check-lg me-1"></i>Save Changes</button>`;

    this.renderModal({ id: 'editStepModal', title: `Edit Step: ${s.label}`, body, footer, size: 'lg' });
};

App.cpSaveStep = async function() {
    const form = document.getElementById('editStepForm');
    const fd = new FormData(form);
    const data = Object.fromEntries(fd);

    // Collect allowed_next_steps checkboxes
    const nextSteps = [];
    document.querySelectorAll('.cp-next-step:checked').forEach(cb => nextSteps.push(cb.value));
    data.allowed_next_steps = nextSteps;

    // Checkboxes: unchecked = not in FormData
    data.requires_signature = data.requires_signature ? 1 : 0;
    data.triggers_pdf = data.triggers_pdf ? 1 : 0;
    data.notify_homeowner = data.notify_homeowner ? 1 : 0;
    data.notify_admin = data.notify_admin ? 1 : 0;
    data.is_branch = data.is_branch ? 1 : 0;
    data.is_enabled = 1;

    const res = await this.api('save_permit_workflow_step', data);
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('editStepModal'))?.hide();
        this.showToast('Step updated.', 'success');
        // Re-render workflow editor
        const wfContainer = document.querySelector('.settings-workflow-container');
        if (wfContainer) await this.renderWorkflowEditor(wfContainer);
    }
};

// ── Add Custom Step ────────────────────────────────────────────────────────
App.cpAddCustomStep = function() {
    const body = `
    <form id="addStepForm">
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Step Key <span class="text-danger">*</span></label>
                <input type="text" name="step_key" class="form-control" required pattern="[a-z0-9_]+" placeholder="e.g. board_vote">
                <div class="form-text">Lowercase, underscores, no spaces</div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Label <span class="text-danger">*</span></label>
                <input type="text" name="label" class="form-control" required placeholder="e.g. Board Vote">
            </div>
            <div class="col-12">
                <label class="form-label">Description</label>
                <input type="text" name="description" class="form-control" placeholder="Short description">
            </div>
            <div class="col-md-4">
                <label class="form-label">Actor</label>
                <select name="actor" class="form-select">
                    <option value="staff">Staff</option>
                    <option value="officer">Officer</option>
                    <option value="homeowner">Homeowner</option>
                    <option value="cashier">Cashier</option>
                    <option value="system">System</option>
                    <option value="any">Any</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Type</label>
                <select name="step_type" class="form-select">
                    <option value="manual">Manual</option>
                    <option value="approval">Approval</option>
                    <option value="terminal">Terminal</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Color</label>
                <input type="color" name="color" class="form-control form-control-color" value="#6c757d">
            </div>
            <div class="col-md-6">
                <label class="form-label">Icon</label>
                <input type="text" name="icon" class="form-control" value="bi-circle" placeholder="bi-circle">
            </div>
            <div class="col-md-6">
                <label class="form-label">Sort Order</label>
                <input type="number" name="sort_order" class="form-control" value="45" placeholder="10, 20, 30...">
            </div>
            <div class="col-12">
                <label class="form-label">Flags</label>
                <div class="d-flex flex-wrap gap-3">
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="requires_signature" value="1"><label class="form-check-label small">Requires Signature</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="triggers_pdf" value="1"><label class="form-check-label small">Triggers PDF</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="notify_homeowner" value="1" checked><label class="form-check-label small">Notify Homeowner</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="is_terminal" value="1"><label class="form-check-label small">Terminal Step</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="is_branch" value="1"><label class="form-check-label small">Branch Step</label></div>
                </div>
            </div>
        </div>
    </form>`;

    const footer = `
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" onclick="App.cpSaveNewStep()"><i class="bi bi-plus-lg me-1"></i>Add Step</button>`;

    this.renderModal({ id: 'addStepModal', title: 'Add New Workflow Step', body, footer, size: 'lg' });
};

App.cpSaveNewStep = async function() {
    const form = document.getElementById('addStepForm');
    const fd = new FormData(form);
    const data = Object.fromEntries(fd);

    data.requires_signature = data.requires_signature ? 1 : 0;
    data.triggers_pdf = data.triggers_pdf ? 1 : 0;
    data.notify_homeowner = data.notify_homeowner ? 1 : 0;
    data.is_terminal = data.is_terminal ? 1 : 0;
    data.is_branch = data.is_branch ? 1 : 0;
    data.allowed_next_steps = [];

    const res = await this.api('save_permit_workflow_step', data);
    if (res?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('addStepModal'))?.hide();
        this.showToast('Step created!', 'success');
        const wfContainer = document.querySelector('.settings-workflow-container');
        if (wfContainer) await this.renderWorkflowEditor(wfContainer);
    }
};

// ── Delete Step ────────────────────────────────────────────────────────────
App.cpDeleteStep = async function(stepId) {
    if (!confirm('Delete this workflow step? This cannot be undone.')) return;
    const res = await this.api('delete_permit_workflow_step', { id: stepId });
    if (res?.status === 'success') {
        this.showToast('Step deleted.', 'success');
        const wfContainer = document.querySelector('.settings-workflow-container');
        if (wfContainer) await this.renderWorkflowEditor(wfContainer);
    }
};

// ── Reset Workflow ─────────────────────────────────────────────────────────
App.cpResetWorkflow = async function() {
    if (!confirm('Reset the workflow to factory defaults? All custom steps will be removed.')) return;
    if (!confirm('This will delete custom steps. Are you absolutely sure?')) return;
    const res = await this.api('reset_permit_workflow', {});
    if (res?.status === 'success') {
        this.showToast('Workflow reset to defaults.', 'success');
        const wfContainer = document.querySelector('.settings-workflow-container');
        if (wfContainer) await this.renderWorkflowEditor(wfContainer);
    }
};
