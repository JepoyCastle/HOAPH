/**
 * DHSUD Financial Reports Module
 *
 * Government-mandated transparency reports:
 *   - Receipts & Disbursements
 *   - Balance Sheet
 *   - Aging Receivables
 *   - Budget vs Actuals
 *   - Annual Audit / Quarterly Summary
 */
/* global XLSX */

// ── State ──────────────────────────────────────────────────────────────────
App.dhsudReportsState = {
    allData: [],
    currentPage: 1,
    rowsPerPage: 20,
    filterType: '',
    filterStatus: '',
    filterYear: '',
    detailData: null,
    coaMapping: null
};

// ── Constants ──────────────────────────────────────────────────────────────
const DHSUD_REPORT_TYPES = {
    receipts_disbursements: { label: 'Receipts & Disbursements', icon: 'bi-cash-stack' },
    balance_sheet:          { label: 'Balance Sheet',            icon: 'bi-journal-bookmark-fill' },
    aging_receivables:      { label: 'Aging Receivables',        icon: 'bi-clock-history' },
    budget_vs_actuals:      { label: 'Budget vs Actuals',        icon: 'bi-bar-chart-line' },
    annual_audit:           { label: 'Annual Audit',             icon: 'bi-file-earmark-check' },
    quarterly_summary:      { label: 'Quarterly Summary',        icon: 'bi-calendar3' }
};

const DHSUD_STATUS_BADGES = {
    draft:     'bg-secondary',
    generated: 'bg-info',
    reviewed:  'bg-primary',
    submitted: 'bg-success',
    archived:  'bg-dark'
};

// ── Main Render ────────────────────────────────────────────────────────────
App.renderDhsudReportsPage = async function(container) {
    if (!this.hasAccess('dhsud_reports')) return this.renderAccessDenied(container);
    if (!this.isModuleEnabled('dhsud_reports')) return this.renderModuleDisabled(container, 'dhsud_reports');

    const st = this.dhsudReportsState;
    const canGenerate = this.hasAccess('financial_reports');

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-bank me-2"></i>DHSUD Reports</h1>
                <small class="text-muted">Department of Human Settlements and Urban Development</small>
            </div>
            <div class="d-flex gap-2">
                ${canGenerate ? `<button class="btn btn-primary btn-sm" id="dhsud-generate-btn"><i class="bi bi-plus-circle me-1"></i>Generate Report</button>` : ''}
                <button class="btn btn-outline-secondary btn-sm" id="dhsud-coa-btn" title="COA Mapping"><i class="bi bi-diagram-3 me-1"></i>COA Mapping</button>
            </div>
        </div>

        <!-- Filters -->
        <div class="card shadow-sm border-0 mb-3">
            <div class="card-body py-2">
                <div class="row g-2 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label form-label-sm mb-1" for="dhsud-filter-type">Report Type</label>
                        <select id="dhsud-filter-type" class="form-select form-select-sm" aria-label="Filter by report type">
                            <option value="">All Types</option>
                            ${Object.entries(DHSUD_REPORT_TYPES).map(([k, v]) => `<option value="${k}" ${st.filterType === k ? 'selected' : ''}>${v.label}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label form-label-sm mb-1" for="dhsud-filter-status">Status</label>
                        <select id="dhsud-filter-status" class="form-select form-select-sm" aria-label="Filter by status">
                            <option value="">All Statuses</option>
                            ${['draft','generated','reviewed','submitted','archived'].map(s => `<option value="${s}" ${st.filterStatus === s ? 'selected' : ''}>${s.charAt(0).toUpperCase() + s.slice(1)}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label form-label-sm mb-1" for="dhsud-filter-year">Fiscal Year</label>
                        <select id="dhsud-filter-year" class="form-select form-select-sm" aria-label="Filter by fiscal year">
                            <option value="">All Years</option>
                            ${Array.from({length: 5}, (_, i) => new Date().getFullYear() - i).map(y => `<option value="${y}" ${st.filterYear === String(y) ? 'selected' : ''}>${y}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-sm btn-outline-primary w-100" id="dhsud-apply-filter"><i class="bi bi-funnel me-1"></i>Filter</button>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-sm btn-outline-secondary w-100" id="dhsud-reset-filter"><i class="bi bi-x-circle me-1"></i>Reset</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Report List -->
        <div class="card shadow-sm border-0">
            <div class="card-body p-0">
                <div id="dhsud-reports-table" role="region" aria-label="DHSUD reports table">
                    <div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading reports...</span></div></div>
                </div>
            </div>
        </div>`;

    // Load data
    await this._dhsudLoadReports(container);

    // Event listeners
    container.querySelector('#dhsud-apply-filter')?.addEventListener('click', () => {
        st.filterType = /** @type {HTMLSelectElement} */ (container.querySelector('#dhsud-filter-type')).value;
        st.filterStatus = /** @type {HTMLSelectElement} */ (container.querySelector('#dhsud-filter-status')).value;
        st.filterYear = /** @type {HTMLSelectElement} */ (container.querySelector('#dhsud-filter-year')).value;
        st.currentPage = 1;
        this._dhsudLoadReports(container);
    });

    container.querySelector('#dhsud-reset-filter')?.addEventListener('click', () => {
        st.filterType = ''; st.filterStatus = ''; st.filterYear = ''; st.currentPage = 1;
        /** @type {HTMLSelectElement} */ (container.querySelector('#dhsud-filter-type')).value = '';
        /** @type {HTMLSelectElement} */ (container.querySelector('#dhsud-filter-status')).value = '';
        /** @type {HTMLSelectElement} */ (container.querySelector('#dhsud-filter-year')).value = '';
        this._dhsudLoadReports(container);
    });

    container.querySelector('#dhsud-generate-btn')?.addEventListener('click', () => this._dhsudShowGenerateModal());
    container.querySelector('#dhsud-coa-btn')?.addEventListener('click', () => this._dhsudShowCoaMappingModal());
};

// ── Load & Render Table ────────────────────────────────────────────────────
App._dhsudLoadReports = async function(container) {
    const st = this.dhsudReportsState;
    const tableEl = container.querySelector('#dhsud-reports-table');
    if (!tableEl) return;

    tableEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading...</span></div></div>`;

    const params = {};
    if (st.filterType) params.report_type = st.filterType;
    if (st.filterStatus) params.status = st.filterStatus;
    if (st.filterYear) params.fiscal_year = st.filterYear;

    const result = await this.api('get_dhsud_reports', params, 'GET');
    if (!result) {
        tableEl.innerHTML = `<div class="text-center py-5 text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load reports. Please try again.</div>`;
        return;
    }

    st.allData = result.data || [];

    if (st.allData.length === 0) {
        tableEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-inbox fs-1 d-block mb-2"></i><p class="mb-1">No reports found.</p><small>Generate a new report to get started.</small></div>`;
        return;
    }

    const canReview = this.hasAccess('audit_center');
    const start = (st.currentPage - 1) * st.rowsPerPage;
    const page = st.allData.slice(start, start + st.rowsPerPage);
    const totalPages = Math.ceil(st.allData.length / st.rowsPerPage);

    tableEl.innerHTML = `
        <div class="table-responsive">
            <table class="table table-hover mb-0" aria-label="DHSUD Reports">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Report Type</th>
                        <th scope="col">Period</th>
                        <th scope="col">Fiscal Year</th>
                        <th scope="col">Status</th>
                        <th scope="col">Generated By</th>
                        <th scope="col">Created</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    ${page.map(r => `
                        <tr>
                            <td><i class="bi ${(DHSUD_REPORT_TYPES[r.report_type]?.icon) || 'bi-file-text'} me-1"></i>${this.sanitizeHTML(DHSUD_REPORT_TYPES[r.report_type]?.label || r.report_type)}</td>
                            <td>${this.sanitizeHTML(r.period_start)} &mdash; ${this.sanitizeHTML(r.period_end)}</td>
                            <td>${this.sanitizeHTML(String(r.fiscal_year))}${r.fiscal_quarter ? ' Q' + this.sanitizeHTML(String(r.fiscal_quarter)) : ''}</td>
                            <td><span class="badge ${DHSUD_STATUS_BADGES[r.status] || 'bg-secondary'}">${this.sanitizeHTML(r.status)}</span></td>
                            <td>${this.sanitizeHTML(r.generated_by_name || '-')}</td>
                            <td><small>${new Date(r.created_at).toLocaleDateString()}</small></td>
                            <td>
                                <div class="btn-group btn-group-sm">
                                    <button class="btn btn-outline-primary dhsud-view-btn" data-id="${r.id}" title="View Details" aria-label="View Details"><i class="bi bi-eye"></i></button>
                                    ${canReview && r.status === 'generated' ? `<button class="btn btn-outline-success dhsud-review-btn" data-id="${r.id}" title="Mark as Reviewed" aria-label="Mark as Reviewed"><i class="bi bi-check-lg"></i></button>` : ''}
                                    ${canReview && r.status === 'reviewed' ? `<button class="btn btn-outline-info dhsud-submit-btn" data-id="${r.id}" title="Submit to DHSUD" aria-label="Submit to DHSUD"><i class="bi bi-send"></i></button>` : ''}
                                </div>
                            </td>
                        </tr>
                    `).join('')}
                </tbody>
            </table>
        </div>
        ${totalPages > 1 ? this._dhsudPagination(st.currentPage, totalPages) : ''}`;

    // Wire table events
    tableEl.querySelectorAll('.dhsud-view-btn').forEach(btn => {
        btn.addEventListener('click', () => this._dhsudShowDetailModal(Number.parseInt(btn.dataset.id)));
    });
    tableEl.querySelectorAll('.dhsud-review-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            if (!confirm('Mark this report as reviewed?')) return;
            const res = await this.api('review_dhsud_report', { id: Number.parseInt(btn.dataset.id) });
            if (res) { this.showToast(res.message, 'success'); this._dhsudLoadReports(container); }
        });
    });
    tableEl.querySelectorAll('.dhsud-submit-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            if (!confirm('Submit this report to DHSUD? This action cannot be undone.')) return;
            const res = await this.api('submit_dhsud_report', { id: Number.parseInt(btn.dataset.id) });
            if (res) { this.showToast(res.message, 'success'); this._dhsudLoadReports(container); }
        });
    });

    // Pagination
    tableEl.querySelectorAll('.dhsud-page-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            st.currentPage = Number.parseInt(btn.dataset.page);
            this._dhsudLoadReports(container);
        });
    });
};

// ── Pagination Helper ──────────────────────────────────────────────────────
App._dhsudPagination = function(current, total) {
    let html = '<nav aria-label="Report pagination"><ul class="pagination pagination-sm justify-content-center mt-3 mb-2">';
    html += `<li class="page-item ${current <= 1 ? 'disabled' : ''}"><a class="page-link dhsud-page-btn" href="#" data-page="${current - 1}" aria-label="Previous">&laquo;</a></li>`;
    for (let i = 1; i <= total; i++) {
        if (total > 7 && Math.abs(i - current) > 2 && i !== 1 && i !== total) {
            if (i === 2 || i === total - 1) html += '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            continue;
        }
        html += `<li class="page-item ${i === current ? 'active' : ''}"><a class="page-link dhsud-page-btn" href="#" data-page="${i}">${i}</a></li>`;
    }
    html += `<li class="page-item ${current >= total ? 'disabled' : ''}"><a class="page-link dhsud-page-btn" href="#" data-page="${current + 1}" aria-label="Next">&raquo;</a></li>`;
    html += '</ul></nav>';
    return html;
};

// ── Generate Modal ─────────────────────────────────────────────────────────
App._dhsudShowGenerateModal = function() {
    const currentYear = new Date().getFullYear();
    const modalHtml = `
        <div class="modal fade" id="dhsud-generate-modal" tabindex="-1" aria-labelledby="dhsud-generate-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dhsud-generate-title"><i class="bi bi-plus-circle me-2"></i>Generate DHSUD Report</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="dhsud-generate-form">
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="dhsud-gen-type" class="form-label">Report Type <span class="text-danger" aria-hidden="true">*</span></label>
                                <select id="dhsud-gen-type" name="report_type" class="form-select" required aria-required="true">
                                    <option value="">Select type...</option>
                                    ${Object.entries(DHSUD_REPORT_TYPES).map(([k, v]) => `<option value="${k}">${v.label}</option>`).join('')}
                                </select>
                            </div>
                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="dhsud-gen-start" class="form-label">Period Start <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="date" id="dhsud-gen-start" name="period_start" class="form-control" required aria-required="true">
                                </div>
                                <div class="col-md-6">
                                    <label for="dhsud-gen-end" class="form-label">Period End <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="date" id="dhsud-gen-end" name="period_end" class="form-control" required aria-required="true">
                                </div>
                            </div>
                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="dhsud-gen-year" class="form-label">Fiscal Year <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="number" id="dhsud-gen-year" name="fiscal_year" class="form-control" value="${currentYear}" min="2020" max="2030" required aria-required="true">
                                </div>
                                <div class="col-md-6">
                                    <label for="dhsud-gen-quarter" class="form-label">Quarter <small class="text-muted">(optional)</small></label>
                                    <select id="dhsud-gen-quarter" name="fiscal_quarter" class="form-select">
                                        <option value="">N/A</option>
                                        <option value="1">Q1 (Jan–Mar)</option>
                                        <option value="2">Q2 (Apr–Jun)</option>
                                        <option value="3">Q3 (Jul–Sep)</option>
                                        <option value="4">Q4 (Oct–Dec)</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="dhsud-gen-notes" class="form-label">Notes <small class="text-muted">(optional)</small></label>
                                <textarea id="dhsud-gen-notes" name="notes" class="form-control" rows="2"></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary"><i class="bi bi-cpu me-1"></i>Generate</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>`;

    const existing = document.getElementById('dhsud-generate-modal');
    if (existing) existing.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);

    const modal = new bootstrap.Modal(document.getElementById('dhsud-generate-modal'));
    modal.show();

    // Auto-fill period dates when quarter or year changes
    const quarterEl = /** @type {HTMLSelectElement} */ (document.getElementById('dhsud-gen-quarter'));
    const yearEl = /** @type {HTMLInputElement} */ (document.getElementById('dhsud-gen-year'));
    const startEl = /** @type {HTMLInputElement} */ (document.getElementById('dhsud-gen-start'));
    const endEl = /** @type {HTMLInputElement} */ (document.getElementById('dhsud-gen-end'));
    const updatePeriodDates = () => {
        const q = Number.parseInt(quarterEl.value);
        const y = Number.parseInt(yearEl.value);
        if (!q || !y) return;
        const startMonth = (q - 1) * 3 + 1;
        const endMonth = q * 3;
        const lastDay = new Date(y, endMonth, 0).getDate();
        startEl.value = `${y}-${String(startMonth).padStart(2, '0')}-01`;
        endEl.value = `${y}-${String(endMonth).padStart(2, '0')}-${String(lastDay).padStart(2, '0')}`;
    };
    quarterEl.addEventListener('change', updatePeriodDates);
    yearEl.addEventListener('change', updatePeriodDates);

    document.getElementById('dhsud-generate-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const payload = Object.fromEntries(new FormData(/** @type {HTMLFormElement} */ (e.target)));
        const res = await this.api('generate_dhsud_report', payload);
        if (res) {
            modal.hide();
            this.showToast(res.message || 'Report generated successfully.', 'success');
            this.dhsudReportsState.allData = [];
            this.router();
        }
    });
};

// ── Detail Modal ───────────────────────────────────────────────────────────
App._dhsudShowDetailModal = async function(id) { // NOSONAR
    const result = await this.api('get_dhsud_report_detail', { id }, 'GET');
    if (!result) return;
    const r = result.data;
    const reportData = r.report_data || {};

    let bodyHtml = `
        <div class="row g-3 mb-3">
            <div class="col-sm-6"><strong>Type:</strong> ${this.sanitizeHTML(DHSUD_REPORT_TYPES[r.report_type]?.label || r.report_type)}</div>
            <div class="col-sm-6"><strong>Status:</strong> <span class="badge ${DHSUD_STATUS_BADGES[r.status] || 'bg-secondary'}">${this.sanitizeHTML(r.status)}</span></div>
            <div class="col-sm-6"><strong>Period:</strong> ${this.sanitizeHTML(r.period_start)} &mdash; ${this.sanitizeHTML(r.period_end)}</div>
            <div class="col-sm-6"><strong>Fiscal Year:</strong> ${this.sanitizeHTML(String(r.fiscal_year))}${r.fiscal_quarter ? ' Q' + this.sanitizeHTML(String(r.fiscal_quarter)) : ''}</div>
            <div class="col-sm-6"><strong>Generated By:</strong> ${this.sanitizeHTML(r.generated_by_name || '-')}</div>
            <div class="col-sm-6"><strong>Reviewed By:</strong> ${this.sanitizeHTML(r.reviewed_by_name || '-')}</div>
        </div>`;

    // Render report data summary
    if (Object.keys(reportData).length) {
        bodyHtml += `<hr><h6>Report Data</h6><div class="table-responsive"><table class="table table-sm table-bordered" aria-label="Report data summary"><tbody>`;
        for (const [key, val] of Object.entries(reportData)) {
            if (typeof val === 'object' && val !== null) continue;
            const label = key.replaceAll('_', ' ').replaceAll(/\b\w/g, c => c.toUpperCase());
            const display = typeof val === 'number' ? this.formatCurrency(val) : this.sanitizeHTML(String(val ?? '-'));
            bodyHtml += `<tr><td class="fw-semibold text-muted" style="width:40%">${this.sanitizeHTML(label)}</td><td>${display}</td></tr>`;
        }
        bodyHtml += `</tbody></table></div>`;
    }

    // Aging snapshots
    if (r.aging_snapshots?.length) {
        bodyHtml += `<hr><h6>Aging Receivables Breakdown</h6><div class="table-responsive"><table class="table table-sm table-bordered" aria-label="Aging receivables"><thead class="table-light"><tr><th scope="col">Property</th><th scope="col">Current</th><th scope="col">31–60</th><th scope="col">61–90</th><th scope="col">91–120</th><th scope="col">120+</th><th scope="col">Total</th></tr></thead><tbody>`;
        r.aging_snapshots.forEach(s => {
            bodyHtml += `<tr>
                <td>Blk ${this.sanitizeHTML(String(s.block))} Lot ${this.sanitizeHTML(String(s.lot))}<br><small class="text-muted">${this.sanitizeHTML(s.owner_name || '')}</small></td>
                <td>${this.formatCurrency(s.current_amount)}</td>
                <td>${this.formatCurrency(s.days_31_60)}</td>
                <td>${this.formatCurrency(s.days_61_90)}</td>
                <td>${this.formatCurrency(s.days_91_120)}</td>
                <td>${this.formatCurrency(s.days_120_plus)}</td>
                <td class="fw-bold">${this.formatCurrency(s.total)}</td>
            </tr>`;
        });
        bodyHtml += `</tbody></table></div>`;
    }

    if (r.notes) {
        bodyHtml += `<hr><h6>Notes</h6><p class="text-muted">${this.sanitizeHTML(r.notes)}</p>`;
    }

    const modalHtml = `
        <div class="modal fade" id="dhsud-detail-modal" tabindex="-1" aria-labelledby="dhsud-detail-title" aria-hidden="true">
            <div class="modal-dialog modal-xl">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dhsud-detail-title"><i class="bi bi-file-earmark-text me-2"></i>Report #${r.id}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">${bodyHtml}</div>
                    <div class="modal-footer">
                        ${['reviewed','submitted'].includes(r.status) ? `<button type="button" class="btn btn-outline-primary" id="dhsud-download-btn" data-id="${r.id}"><i class="bi bi-download me-1"></i>Download</button>` : ''}
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    const existing = document.getElementById('dhsud-detail-modal');
    if (existing) existing.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    new bootstrap.Modal(document.getElementById('dhsud-detail-modal')).show();

    document.getElementById('dhsud-download-btn')?.addEventListener('click', async () => { // NOSONAR
        const dl = await this.api('download_dhsud_report', { id: r.id }, 'GET');
        if (!dl?.data) return;
        if (typeof XLSX === 'undefined') return alert('Excel library not loaded. Please refresh the page.');

        const d = dl.data;
        const rd = d.report_data || {};
        const typeLabel = DHSUD_REPORT_TYPES[d.report_type]?.label || d.report_type;
        const periodLabel = `${d.period_start} to ${d.period_end}`;
        const fyLabel = `${d.fiscal_year}${d.fiscal_quarter ? ' Q' + d.fiscal_quarter : ''}`;
        const cur = v => { const n = Number.parseFloat(v) || 0; return n; };
        const titleCase = s => (s || '').replaceAll('_', ' ').replaceAll(/\b\w/g, c => c.toUpperCase());

        const wb = XLSX.utils.book_new();

        // ── Header rows (common to all report types) ──
        const header = [
            ['DHSUD Financial Report'],
            ['Report Type', typeLabel],
            ['Period', periodLabel],
            ['Fiscal Year', fyLabel],
            ['Status', (d.status || '').toUpperCase()],
            ['Generated', new Date().toLocaleDateString()],
            []
        ];

        if (d.report_type === 'receipts_disbursements' || d.report_type === 'annual_audit' || d.report_type === 'quarterly_summary') {
            // ── Receipts & Disbursements ──
            const rows = [...header,
                ['RECEIPTS'],
                ['Payment Type', 'Amount (PHP)']
            ];
            (rd.receipts || []).forEach(r => rows.push([titleCase(r.payment_type), cur(r.total)]));
            rows.push(
                ['Total Receipts', cur(rd.total_receipts)],
                [],
                ['DISBURSEMENTS'],
                ['Category', 'Amount (PHP)']
            );
            (rd.disbursements || []).forEach(e => rows.push([titleCase(e.category), cur(e.total)]));
            rows.push(
                ['Total Disbursements', cur(rd.total_disbursements)],
                [],
                ['NET (Receipts - Disbursements)', cur(rd.net)],
                ['Outstanding Receivables', cur(rd.outstanding_receivables)]
            );

            const ws = XLSX.utils.aoa_to_sheet(rows);
            ws['!cols'] = [{ wch: 35 }, { wch: 18 }];
            // Format currency columns
            for (let i = header.length + 2; i < rows.length; i++) {
                const cell = XLSX.utils.encode_cell({ r: i, c: 1 });
                if (ws[cell] && typeof ws[cell].v === 'number') ws[cell].z = '#,##0.00';
            }
            XLSX.utils.book_append_sheet(wb, ws, 'Receipts & Disbursements');

        } else if (d.report_type === 'balance_sheet') {
            const rows = [...header,
                ['BALANCE SHEET', `As of ${rd.as_of_date || d.period_end}`],
                [],
                ['Item', 'Amount (PHP)'],
                ['Total Collections', cur(rd.total_collections)],
                ['Total Expenses', cur(rd.total_expenses)],
                ['Net Assets', cur(rd.net_assets)],
                ['Accounts Receivable', cur(rd.receivables)],
                [],
                ['COA SUMMARY BY DHSUD CATEGORY'],
                ['Category', 'Account Type', 'Total Debits', 'Total Credits']
            ];
            (rd.coa_summary || []).forEach(c => rows.push([
                titleCase(c.dhsud_category), c.account_type, cur(c.total_debits), cur(c.total_credits)
            ]));

            const ws = XLSX.utils.aoa_to_sheet(rows);
            ws['!cols'] = [{ wch: 30 }, { wch: 18 }, { wch: 16 }, { wch: 16 }];
            XLSX.utils.book_append_sheet(wb, ws, 'Balance Sheet');

        } else if (d.report_type === 'aging_receivables') {
            const rows = [...header,
                ['AGING RECEIVABLES', `As of ${rd.as_of_date || new Date().toISOString().slice(0,10)}`],
                [],
                ['Block', 'Lot', 'Owner', 'Current (0-30)', '31-60 Days', '61-90 Days', '91-120 Days', '120+ Days', 'Total']
            ];
            (rd.aging_rows || []).forEach(a => rows.push([
                a.block, a.lot, a.owner_name,
                cur(a.current_amount), cur(a.days_31_60), cur(a.days_61_90),
                cur(a.days_91_120), cur(a.days_120_plus), cur(a.total)
            ]));
            const gt = rd.grand_total || {};
            rows.push(['', '', 'GRAND TOTAL',
                cur(gt.current_amount), cur(gt.days_31_60), cur(gt.days_61_90),
                cur(gt.days_91_120), cur(gt.days_120_plus), cur(gt.total)
            ]);

            const ws = XLSX.utils.aoa_to_sheet(rows);
            ws['!cols'] = [{ wch: 8 }, { wch: 6 }, { wch: 25 }, { wch: 14 }, { wch: 14 }, { wch: 14 }, { wch: 14 }, { wch: 14 }, { wch: 14 }];
            // Format currency cells
            for (let i = header.length + 3; i < rows.length; i++) {
                for (let c = 3; c <= 8; c++) {
                    const cell = XLSX.utils.encode_cell({ r: i, c });
                    if (ws[cell] && typeof ws[cell].v === 'number') ws[cell].z = '#,##0.00';
                }
            }
            XLSX.utils.book_append_sheet(wb, ws, 'Aging Receivables');

        } else if (d.report_type === 'budget_vs_actuals') {
            const rows = [...header,
                ['BUDGET VS ACTUALS', `FY ${rd.fiscal_year || d.fiscal_year}`],
                [],
                ['EXPENSE BUDGET'],
                ['Category', 'Budgeted (PHP)', 'Actual (PHP)', 'Variance', 'Utilization %']
            ];
            (rd.budget_rows || []).forEach(b => rows.push([
                titleCase(b.category), cur(b.budgeted_amount), cur(b.actual_amount),
                cur(b.variance), Number.parseFloat(b.utilization_pct) || 0
            ]));
            rows.push(
                ['TOTALS', cur(rd.total_budget), cur(rd.total_actual),
                    cur(Number.parseFloat(rd.total_budget || 0) - Number.parseFloat(rd.total_actual || 0)), ''],
                [],
                ['INCOME SUMMARY'],
                ['Payment Type', 'Amount (PHP)']
            );
            (rd.income_rows || []).forEach(i => rows.push([titleCase(i.payment_type), cur(i.total)]));
            rows.push(['Total Income', cur(rd.total_income)]);

            const ws = XLSX.utils.aoa_to_sheet(rows);
            ws['!cols'] = [{ wch: 28 }, { wch: 16 }, { wch: 16 }, { wch: 16 }, { wch: 14 }];
            XLSX.utils.book_append_sheet(wb, ws, 'Budget vs Actuals');

        } else {
            // Generic fallback
            const rows = [...header];
            Object.entries(rd).forEach(([k, v]) => { // NOSONAR
                if (Array.isArray(v) && v.length && typeof v[0] === 'object') {
                    rows.push([titleCase(k)]);
                    const keys = Object.keys(v[0]);
                    rows.push(keys.map(titleCase));
                    v.forEach(item => rows.push(keys.map(kk => item[kk] ?? ''))); // NOSONAR
                    rows.push([]);
                } else {
                    rows.push([titleCase(k), v ?? '']);
                }
            });
            const ws = XLSX.utils.aoa_to_sheet(rows);
            ws['!cols'] = [{ wch: 30 }, { wch: 18 }];
            XLSX.utils.book_append_sheet(wb, ws, 'Report');
        }

        const filename = `DHSUD_${typeLabel.replaceAll(/\s+/g, '_')}_${d.fiscal_year}${d.fiscal_quarter ? '_Q' + d.fiscal_quarter : ''}.xlsx`;
        XLSX.writeFile(wb, filename);
    });
};

// ── COA Mapping Modal ──────────────────────────────────────────────────────
App._dhsudShowCoaMappingModal = async function() {
    const result = await this.api('get_dhsud_coa_mapping', {}, 'GET');
    if (!result) return;
    const accounts = result.data || [];

    // DHSUD standard categories grouped by account nature
    const categoryGroups = [
        { label: 'Revenue', options: [
            { value: 'association_dues',     text: 'Association Dues' },
            { value: 'penalties_interest',   text: 'Penalties & Interest' },
            { value: 'facility_income',      text: 'Facility Income' },
            { value: 'other_income',         text: 'Other Income' },
        ]},
        { label: 'Expense', options: [
            { value: 'salaries_wages',       text: 'Salaries & Wages' },
            { value: 'utilities',            text: 'Utilities' },
            { value: 'maintenance_repairs',  text: 'Maintenance & Repairs' },
            { value: 'security',             text: 'Security' },
            { value: 'insurance',            text: 'Insurance' },
            { value: 'administrative',       text: 'Administrative' },
            { value: 'depreciation',         text: 'Depreciation' },
            { value: 'other_expenses',       text: 'Other Expenses' },
            { value: 'capital_expenditure',  text: 'Capital Expenditure' },
        ]},
        { label: 'Assets', options: [
            { value: 'cash_and_equivalents', text: 'Cash & Equivalents' },
            { value: 'receivables',          text: 'Receivables' },
            { value: 'other_assets',         text: 'Other Assets' },
        ]},
        { label: 'Liabilities', options: [
            { value: 'current_liabilities',  text: 'Current Liabilities' },
            { value: 'long_term_liabilities', text: 'Long-Term Liabilities' },
        ]},
        { label: 'Equity', options: [
            { value: 'members_equity',       text: "Members' Equity" },
            { value: 'reserves',             text: 'Reserves' },
        ]},
    ];

    const buildSelect = (acct) => {
        let html = `<select class="form-select form-select-sm dhsud-coa-cat" data-id="${acct.id}" aria-label="DHSUD category for ${this.sanitizeHTML(acct.name)}">`;
        html += `<option value="">— None —</option>`;
        for (const g of categoryGroups) {
            html += `<optgroup label="${g.label}">`;
            for (const o of g.options) {
                html += `<option value="${o.value}" ${acct.dhsud_category === o.value ? 'selected' : ''}>${o.text}</option>`;
            }
            html += `</optgroup>`;
        }
        html += `</select>`;
        return html;
    };

    // Auto-mapping rules: code prefix / name pattern → DHSUD category
    const autoMapRules = [
        // Assets
        { test: a => /^1[0-2]\d{2}$/.test(a.code) || /cash/i.test(a.name) || /bank/i.test(a.name), cat: 'cash_and_equivalents' },
        { test: a => /^13\d{2}$/.test(a.code) || /dues receiv/i.test(a.name), cat: 'receivables' },
        { test: a => /^14\d{2}$/.test(a.code) || /other receiv/i.test(a.name), cat: 'receivables' },
        { test: a => a.account_type === 'asset' && /^1[5-9]\d{2}$/.test(a.code), cat: 'other_assets' },
        // Liabilities
        { test: a => /^2[0-3]\d{2}$/.test(a.code) || /payable|accrued|unearned/i.test(a.name), cat: 'current_liabilities' },
        { test: a => /^2[4-9]\d{2}$/.test(a.code) && a.account_type === 'liability', cat: 'long_term_liabilities' },
        // Equity
        { test: a => /^3[0-2]\d{2}$/.test(a.code) || /fund balance|member/i.test(a.name), cat: 'members_equity' },
        { test: a => /^3[3-9]\d{2}$/.test(a.code) || /reserve|retained|surplus/i.test(a.name), cat: 'reserves' },
        // Revenue
        { test: a => /dues rev|hoa dues/i.test(a.name) || /^41\d{2}$/.test(a.code), cat: 'association_dues' },
        { test: a => /penalty|interest rev/i.test(a.name) || /^42\d{2}$/.test(a.code), cat: 'penalties_interest' },
        { test: a => /facility|amenity/i.test(a.name) || /^44\d{2}$/.test(a.code), cat: 'facility_income' },
        { test: a => /membership fee/i.test(a.name) || /^43\d{2}$/.test(a.code), cat: 'other_income' },
        { test: a => a.account_type === 'revenue' && /^4[5-9]\d{2}$/.test(a.code), cat: 'other_income' },
        // Expenses
        { test: a => /salari|wage/i.test(a.name) || /^51\d{2}$/.test(a.code), cat: 'salaries_wages' },
        { test: a => /utilit/i.test(a.name) || /^52\d{2}$/.test(a.code), cat: 'utilities' },
        { test: a => /security/i.test(a.name) || /^53\d{2}$/.test(a.code), cat: 'security' },
        { test: a => /repair|maintenance/i.test(a.name) || /^54\d{2}$/.test(a.code), cat: 'maintenance_repairs' },
        { test: a => /supplies|office/i.test(a.name) || /^55\d{2}$/.test(a.code), cat: 'other_expenses' },
        { test: a => /insurance/i.test(a.name) || /^56\d{2}$/.test(a.code), cat: 'insurance' },
        { test: a => /professional|legal/i.test(a.name) || /^57\d{2}$/.test(a.code), cat: 'administrative' },
        { test: a => /depreciat/i.test(a.name) || /^58\d{2}$/.test(a.code), cat: 'depreciation' },
        { test: a => a.account_type === 'expense' && /^59\d{2}$/.test(a.code), cat: 'other_expenses' },
        // Parent / header accounts (1000, 2000, etc.) → skip
    ];

    const rows = accounts.map(a => `
        <tr>
            <td><code>${this.sanitizeHTML(a.code)}</code></td>
            <td>${this.sanitizeHTML(a.name)}</td>
            <td>${this.sanitizeHTML(a.account_type)}</td>
            <td>${buildSelect(a)}</td>
            <td>
                <input type="text" class="form-control form-control-sm dhsud-coa-line" data-id="${a.id}" value="${this.sanitizeHTML(a.dhsud_line_item || '')}" maxlength="120" aria-label="DHSUD line item for ${this.sanitizeHTML(a.name)}">
            </td>
        </tr>
    `).join('');

    const modalHtml = `
        <div class="modal fade" id="dhsud-coa-modal" tabindex="-1" aria-labelledby="dhsud-coa-title" aria-hidden="true">
            <div class="modal-dialog modal-xl">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dhsud-coa-title"><i class="bi bi-diagram-3 me-2"></i>DHSUD Chart of Accounts Mapping</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-muted small mb-3">Map your Chart of Accounts to DHSUD categories for accurate report generation.
                            <button type="button" class="btn btn-outline-info btn-sm ms-2" id="dhsud-coa-automap"><i class="bi bi-magic me-1"></i>Auto-Map Defaults</button>
                        </p>
                        ${accounts.length === 0
                            ? '<div class="text-center text-muted py-4"><i class="bi bi-inbox fs-3 d-block mb-2"></i>No chart of accounts found. Set up your COA first.</div>'
                            : `<div class="table-responsive" style="max-height:60vh;overflow-y:auto">
                                <table class="table table-sm table-hover mb-0" aria-label="COA Mapping">
                                    <thead class="table-light sticky-top">
                                        <tr><th scope="col">Code</th><th scope="col">Account Name</th><th scope="col">Type</th><th scope="col">DHSUD Category</th><th scope="col">DHSUD Line Item</th></tr>
                                    </thead>
                                    <tbody>${rows}</tbody>
                                </table>
                            </div>`}
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        ${accounts.length > 0 && this.hasAccess('chart_of_accounts_edit') ? `<button type="button" class="btn btn-primary" id="dhsud-coa-save"><i class="bi bi-save me-1"></i>Save Mapping</button>` : ''}
                    </div>
                </div>
            </div>
        </div>`;

    const existing = document.getElementById('dhsud-coa-modal');
    if (existing) existing.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('dhsud-coa-modal'));
    modal.show();

    // Auto-map button: apply rules to unmapped accounts only
    document.getElementById('dhsud-coa-automap')?.addEventListener('click', () => {
        let mapped = 0;
        accounts.forEach(acct => {
            const sel = /** @type {HTMLSelectElement | null} */ (document.querySelector(`.dhsud-coa-cat[data-id="${acct.id}"]`));
            if (!sel || sel.value) return; // skip already-mapped
            // Skip header accounts (round thousands like 1000, 2000, etc.)
            if (/^\d000$/.test(acct.code)) return;
            for (const rule of autoMapRules) {
                if (rule.test(acct)) {
                    sel.value = rule.cat;
                    sel.classList.add('border-info');
                    mapped++;
                    break;
                }
            }
        });
        this.showToast(`Auto-mapped ${mapped} account(s). Review and click Save.`, mapped ? 'info' : 'warning');
    });

    document.getElementById('dhsud-coa-save')?.addEventListener('click', async () => {
        const mappings = [];
        document.querySelectorAll('.dhsud-coa-cat').forEach(el => {
            const sel = /** @type {HTMLSelectElement} */ (el);
            const id = Number.parseInt(sel.dataset.id);
            const lineInput = /** @type {HTMLInputElement | null} */ (document.querySelector(`.dhsud-coa-line[data-id="${id}"]`));
            mappings.push({
                id,
                dhsud_category: sel.value,
                dhsud_line_item: lineInput ? lineInput.value.trim() : ''
            });
        });
        const res = await this.api('update_dhsud_coa_mapping', { mappings });
        if (res) {
            modal.hide();
            this.showToast(res.message || 'Mapping saved.', 'success');
        }
    });
};
