/**
 * Invoice Management Module
 * Attaches to the App singleton — provides renderInvoicesPage, modal, and CRUD handlers.
 */

App.renderInvoicesPage = async function(container) {
    if (!this.hasAccess('invoices')) return this.renderAccessDenied(container);

    // Load data fresh each time
    this.invoicesState.allData = [];
    const params = {
        status: this.invoicesState.filterStatus || 'all',
        source: this.invoicesState.filterSource || 'all',
        month: this.invoicesState.filterMonth || '',
        year: this.invoicesState.filterYear || '',
        search: this.invoicesState.filterText || ''
    };
    const result = await this.api('get_invoices', params, 'GET');
    if (result?.status === 'success') {
        this.invoicesState.allData = result.data || [];
    }

    // Summary stats
    const summaryResult = await this.api('get_invoice_summary');
    const stats = summaryResult?.status === 'success' ? summaryResult.data : {};

    const canEdit = this.hasAccess('invoices_edit');
    const canDelete = this.hasAccess('invoices_delete');

    container.innerHTML = `
    <style>
        .inv-mobile-row { display: none; }
        .inv-mobile-card { padding: .5rem; border: 1px solid #e2e8f0; border-radius: .5rem; background: var(--card-bg, #fff); }
        [data-theme="dark"] .inv-mobile-card { border-color: #374151; }
        /* Mid-size: hide low-priority columns to prevent horizontal scroll */
        @media (max-width: 1400px) {
            .inv-col-source, .inv-col-paid, .inv-col-issue { display: none !important; }
        }
        @media (max-width: 1200px) {
            .inv-col-owner { display: none !important; }
        }
        /* Small: switch to card layout */
        @media (max-width: 992px) {
            .inv-desktop-row { display: none !important; }
            .inv-mobile-row { display: table-row !important; }
            #invoices-table thead { display: none; }
            #invoices-table .table-responsive { overflow-x: hidden; }
        }
    </style>
    <div class="inv-shell">
        <!-- Module Setup Guide (lazy-mounted below) -->
        <div id="invoices-module-guide"></div>

        <header class="inv-page-header">
            <h1><i class="bi bi-receipt me-2"></i>Invoice Management</h1>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <a href="resources/billing-payments-guide.html#invoices" target="_blank" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                ${canEdit ? '<button class="btn btn-sm btn-outline-secondary" id="btn-backfill-invoices" title="Create invoice docs for open arrears missing invoices"><i class="bi bi-arrow-repeat me-1"></i>Sync from Arrears</button>' : ''}
                ${canEdit ? '<button class="btn btn-sm" id="btn-create-invoice"><i class="bi bi-plus-lg me-1"></i>Create Invoice</button>' : ''}
            </div>
        </header>

    ${canEdit ? `
    <div class="card border-0 shadow-sm mb-3" id="invoice-history-pref-card">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                <div>
                    <h2 class="h6 mb-1"><i class="bi bi-clock-history me-1"></i>Historical payments &amp; invoices</h2>
                    <p class="text-muted small mb-0">Arrears + FIFO stay the billing source of truth. Choose how this HOA treats invoice records for past payments.</p>
                </div>
                <span class="badge text-bg-light border" id="inv-hist-mode-badge">Loading…</span>
            </div>
            <div class="row g-2" id="inv-hist-options">
                <div class="col-md-4">
                    <label class="border rounded p-3 h-100 w-100 d-block" style="cursor:pointer">
                        <input type="radio" name="inv-hist-mode" value="from_now_on" class="form-check-input me-2">
                        <strong>Recommended — from now on</strong>
                        <div class="small text-muted mt-1">New charges/payments create invoice links going forward. Leave past payments on the arrears ledger only.</div>
                    </label>
                </div>
                <div class="col-md-4">
                    <label class="border rounded p-3 h-100 w-100 d-block" style="cursor:pointer">
                        <input type="radio" name="inv-hist-mode" value="leave_as_is" class="form-check-input me-2">
                        <strong>Leave historical as-is</strong>
                        <div class="small text-muted mt-1">Do not map or rewrite past payments onto invoices. Forward dual-write still applies for new activity.</div>
                    </label>
                </div>
                <div class="col-md-4">
                    <label class="border rounded p-3 h-100 w-100 d-block" style="cursor:pointer">
                        <input type="radio" name="inv-hist-mode" value="backfill" class="form-check-input me-2">
                        <strong>Best-effort backfill</strong>
                        <div class="small text-muted mt-1">Create missing invoice docs and estimate how past monthly dues payments map to them (FIFO). Preview before applying.</div>
                    </label>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
                <button type="button" class="btn btn-sm btn-primary" id="btn-save-inv-hist-mode"><i class="bi bi-check-lg me-1"></i>Save preference</button>
                <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="btn-preview-inv-hist-backfill"><i class="bi bi-eye me-1"></i>Preview backfill</button>
                <button type="button" class="btn btn-sm btn-warning d-none" id="btn-apply-inv-hist-backfill"><i class="bi bi-lightning me-1"></i>Apply backfill</button>
                <span class="small text-muted" id="inv-hist-status"></span>
            </div>
            <pre class="small bg-light border rounded p-2 mt-2 mb-0 d-none" id="inv-hist-preview" style="max-height:180px;overflow:auto"></pre>
        </div>
    </div>` : ''}

    <!-- Summary Cards -->
    <div class="d-flex flex-wrap gap-2 mb-3" id="invoice-summary-cards">
        <div class="card shadow-sm border-0 text-center px-3 py-2 flex-fill" style="min-width:100px">
            <div class="small text-muted" style="font-size:.7rem">Draft</div>
            <div class="fw-bold text-secondary">${stats.draft || 0}</div>
        </div>
        <div class="card shadow-sm border-0 text-center px-3 py-2 flex-fill" style="min-width:100px">
            <div class="small text-muted" style="font-size:.7rem">Sent</div>
            <div class="fw-bold" style="color:var(--info-color)">${stats.sent || 0}</div>
        </div>
        <div class="card shadow-sm border-0 text-center px-3 py-2 flex-fill" style="min-width:100px">
            <div class="small text-muted" style="font-size:.7rem">Overdue</div>
            <div class="fw-bold" style="color:var(--danger-color)">${stats.overdue || 0}</div>
        </div>
        <div class="card shadow-sm border-0 text-center px-3 py-2 flex-fill" style="min-width:100px">
            <div class="small text-muted" style="font-size:.7rem">Partial</div>
            <div class="fw-bold" style="color:var(--warning-color)">${stats.partial || 0}</div>
        </div>
        <div class="card shadow-sm border-0 text-center px-3 py-2 flex-fill" style="min-width:100px">
            <div class="small text-muted" style="font-size:.7rem">Paid</div>
            <div class="fw-bold" style="color:var(--success-color)">${stats.paid || 0}</div>
        </div>
        <div class="card shadow-sm border-0 text-center px-3 py-2 flex-fill" style="min-width:120px">
            <div class="small text-muted" style="font-size:.7rem">Outstanding</div>
            <div class="fw-bold" style="color:var(--danger-color)">₱${App._fmtNum(stats.total_outstanding || 0)}</div>
        </div>
    </div>

    <!-- Filters -->
    <div class="card inv-filter-card mb-3">
        <div class="card-body py-2 px-3">
            <div class="row g-2 align-items-end">
                <div class="col-md-3">
                    <input type="text" class="form-control form-control-sm" id="inv-search" placeholder="Search invoice #, name, block..." value="${App.sanitizeHTML(this.invoicesState.filterText)}">
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" id="inv-filter-status">
                        <option value="all">All Statuses</option>
                        <option value="draft" ${this.invoicesState.filterStatus === 'draft' ? 'selected' : ''}>Draft</option>
                        <option value="sent" ${this.invoicesState.filterStatus === 'sent' ? 'selected' : ''}>Sent</option>
                        <option value="viewed" ${this.invoicesState.filterStatus === 'viewed' ? 'selected' : ''}>Viewed</option>
                        <option value="partial" ${this.invoicesState.filterStatus === 'partial' ? 'selected' : ''}>Partial</option>
                        <option value="paid" ${this.invoicesState.filterStatus === 'paid' ? 'selected' : ''}>Paid</option>
                        <option value="overdue" ${this.invoicesState.filterStatus === 'overdue' ? 'selected' : ''}>Overdue</option>
                        <option value="void" ${this.invoicesState.filterStatus === 'void' ? 'selected' : ''}>Void</option>
                        <option value="cancelled" ${this.invoicesState.filterStatus === 'cancelled' ? 'selected' : ''}>Cancelled</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" id="inv-filter-source">
                        <option value="all">All Sources</option>
                        <option value="auto_dues" ${this.invoicesState.filterSource === 'auto_dues' ? 'selected' : ''}>Auto Dues</option>
                        <option value="manual" ${this.invoicesState.filterSource === 'manual' ? 'selected' : ''}>Manual</option>
                        <option value="product_service" ${this.invoicesState.filterSource === 'product_service' ? 'selected' : ''}>Product/Service</option>
                        <option value="auto_recurring" ${this.invoicesState.filterSource === 'auto_recurring' ? 'selected' : ''}>Auto Recurring</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" id="inv-filter-month">
                        <option value="">All Months</option>
                        ${[...Array(12)].map((_, i) => `<option value="${i+1}" ${parseInt(this.invoicesState.filterMonth) === (i+1) ? 'selected' : ''}>${new Date(2000, i).toLocaleString('en', {month:'short'})}</option>`).join('')}
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" id="inv-filter-year">
                        <option value="">All Years</option>
                        ${[...Array(5)].map((_, i) => { const y = new Date().getFullYear() - i; return `<option value="${y}" ${this.invoicesState.filterYear == y ? 'selected' : ''}>${y}</option>`; }).join('')}
                    </select>
                </div>
                <div class="col-md-1">
                    <button class="btn btn-sm btn-outline-secondary w-100" id="inv-clear-filters" title="Clear filters"><i class="bi bi-x-lg"></i></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Invoice Table -->
    <div class="card shadow-sm border-0" id="invoices-table">
        <div class="card-body p-0">
            <div class="table-responsive" style="max-height:560px;overflow-y:auto">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th>Invoice #</th>
                            <th>Property</th>
                            <th class="inv-col-owner">Owner</th>
                            <th class="inv-col-issue">Issue Date</th>
                            <th>Due Date</th>
                            <th class="text-end">Total</th>
                            <th class="text-end inv-col-paid">Paid</th>
                            <th class="text-end">Balance</th>
                            <th>Status</th>
                            <th class="inv-col-source">Source</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="invoices-tbody">
                        ${this._renderInvoiceRows()}
                    </tbody>
                </table>
            </div>
            ${this.invoicesState.allData.length === 0 ? '<div class="text-center text-muted py-4"><i class="bi bi-receipt" style="font-size:2rem"></i><p class="mt-2 mb-0">No invoices found</p></div>' : ''}
        </div>
    </div>
    <div id="modal-container"></div>
    </div>`;

    // Mount the per-module setup guide
    this.renderModuleGuide('invoices', 'invoices-module-guide');

    // Event listeners
    this._bindInvoiceEvents(container, canEdit, canDelete);
};

App._fmtNum = function(val) {
    return parseFloat(val || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};

App._invoiceStatusBadge = function(status) {
    const map = {
        draft: 'secondary', sent: 'info', viewed: 'primary',
        partial: 'warning', paid: 'success', overdue: 'danger',
        void: 'dark', cancelled: 'dark'
    };
    const cls = map[status] || 'secondary';
    return `<span class="badge bg-${cls}">${status.charAt(0).toUpperCase() + status.slice(1)}</span>`;
};

App._invoiceSourceLabel = function(source) {
    const map = { auto_dues: 'Auto Dues', manual: 'Manual', product_service: 'Product/Service', auto_recurring: 'Auto Recurring' };
    return map[source] || source;
};

App._renderInvoiceRows = function() {
    const data = this.invoicesState.allData;
    if (!data || data.length === 0) return '';
    const canEdit = this.hasAccess('invoices_edit');
    const canDelete = this.hasAccess('invoices_delete');

    return data.map(inv => {
        const ownerName = [inv.owner_first_name, inv.owner_last_name].filter(Boolean).join(' ') || '<span class="text-muted">—</span>';
        const actions = `
                <button class="btn btn-sm btn-outline-primary inv-view-btn me-1" data-id="${inv.id}" title="View"><i class="bi bi-eye"></i></button>
                ${canEdit && ['draft','sent','overdue'].includes(inv.status) ? `<button class="btn btn-sm btn-outline-secondary inv-edit-btn me-1" data-id="${inv.id}" title="Edit"><i class="bi bi-pencil"></i></button>` : ''}
                ${canEdit && inv.status === 'draft' ? `<button class="btn btn-sm btn-outline-info inv-send-btn me-1" data-id="${inv.id}" title="Mark as Sent"><i class="bi bi-send"></i></button>` : ''}
                ${canDelete && inv.status === 'draft' ? `<button class="btn btn-sm btn-outline-danger inv-delete-btn" data-id="${inv.id}" title="Delete"><i class="bi bi-trash"></i></button>` : ''}
                ${canEdit && ['sent','overdue','partial','viewed'].includes(inv.status) ? `<button class="btn btn-sm btn-outline-dark inv-void-btn" data-id="${inv.id}" title="Void"><i class="bi bi-x-circle"></i></button>` : ''}`;

        // Desktop table row
        const propLinkDesktop = inv.property_id
            ? `<a href="#/property/${inv.property_id}" class="badge bg-primary bg-opacity-10 text-primary text-decoration-none" title="Open property">${App.sanitizeHTML(inv.property_label || '')}</a>`
            : App.sanitizeHTML(inv.property_label || '');
        const desktopRow = `<tr class="inv-desktop-row" data-id="${inv.id}">
            <td><a href="javascript:void(0)" class="inv-view-link fw-semibold" data-id="${inv.id}">${App.sanitizeHTML(inv.invoice_number)}</a></td>
            <td>${propLinkDesktop}</td>
            <td class="inv-col-owner">${App.sanitizeHTML(ownerName)}</td>
            <td class="inv-col-issue">${inv.issue_date || '—'}</td>
            <td>${inv.due_date || '—'}</td>
            <td class="text-end">₱${App._fmtNum(inv.total_amount)}</td>
            <td class="text-end inv-col-paid">₱${App._fmtNum(inv.amount_paid)}</td>
            <td class="text-end fw-semibold ${parseFloat(inv.balance_due) > 0 ? 'text-danger' : 'text-success'}">₱${App._fmtNum(inv.balance_due)}</td>
            <td>${App._invoiceStatusBadge(inv.status)}</td>
            <td class="inv-col-source"><small>${inv.source === 'auto_recurring' ? '<i class="bi bi-arrow-repeat text-info me-1" title="Auto-generated recurring"></i>' : ''}${App._invoiceSourceLabel(inv.source)}</small></td>
            <td>${actions}</td>
        </tr>`;

        // Mobile card row
        const mobileRow = `<tr class="inv-mobile-row" data-id="${inv.id}">
            <td colspan="11">
                <div class="inv-mobile-card">
                    <div class="d-flex justify-content-between align-items-start mb-1">
                        <div>
                            <a href="javascript:void(0)" class="inv-view-link fw-semibold" data-id="${inv.id}">${App.sanitizeHTML(inv.invoice_number)}</a>
                            <span class="ms-2">${App._invoiceStatusBadge(inv.status)}</span>
                        </div>
                        <div class="text-end fw-semibold ${parseFloat(inv.balance_due) > 0 ? 'text-danger' : 'text-success'}">₱${App._fmtNum(inv.balance_due)}</div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 text-muted small mb-1">
                        <span><i class="bi bi-house-door me-1"></i>${inv.property_id ? `<a href="#/property/${inv.property_id}" class="text-decoration-none">${App.sanitizeHTML(inv.property_label || '')}</a>` : App.sanitizeHTML(inv.property_label || '')}</span>
                        <span><i class="bi bi-person me-1"></i>${App.sanitizeHTML(ownerName)}</span>
                    </div>
                    <div class="d-flex flex-wrap gap-2 text-muted small mb-1">
                        <span>Issued: ${inv.issue_date || '—'}</span>
                        <span>Due: ${inv.due_date || '—'}</span>
                        <span>Total: ₱${App._fmtNum(inv.total_amount)}</span>
                        <span>Paid: ₱${App._fmtNum(inv.amount_paid)}</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center">
                        <small class="text-muted">${inv.source === 'auto_recurring' ? '<i class="bi bi-arrow-repeat text-info me-1"></i>' : ''}${App._invoiceSourceLabel(inv.source)}</small>
                        <div>${actions}</div>
                    </div>
                </div>
            </td>
        </tr>`;

        return desktopRow + mobileRow;
    }).join('');
};

App._bindInvoiceEvents = function(container, canEdit, canDelete) {
    const self = this;
    let filterTimer;
    const reloadWithFilters = () => {
        clearTimeout(filterTimer);
        filterTimer = setTimeout(() => {
            self.invoicesState.filterText = container.querySelector('#inv-search')?.value || '';
            self.invoicesState.filterStatus = container.querySelector('#inv-filter-status')?.value || 'all';
            self.invoicesState.filterSource = container.querySelector('#inv-filter-source')?.value || 'all';
            self.invoicesState.filterMonth = container.querySelector('#inv-filter-month')?.value || '';
            self.invoicesState.filterYear = container.querySelector('#inv-filter-year')?.value || '';
            self.renderInvoicesPage(container);
        }, 300);
    };

    container.querySelector('#inv-search')?.addEventListener('input', reloadWithFilters);
    container.querySelector('#inv-filter-status')?.addEventListener('change', reloadWithFilters);
    container.querySelector('#inv-filter-source')?.addEventListener('change', reloadWithFilters);
    container.querySelector('#inv-filter-month')?.addEventListener('change', reloadWithFilters);
    container.querySelector('#inv-filter-year')?.addEventListener('change', reloadWithFilters);
    container.querySelector('#inv-clear-filters')?.addEventListener('click', () => {
        self.invoicesState.filterText = '';
        self.invoicesState.filterStatus = 'all';
        self.invoicesState.filterSource = 'all';
        self.invoicesState.filterMonth = '';
        self.invoicesState.filterYear = '';
        self.renderInvoicesPage(container);
    });

    if (canEdit) {
        container.querySelector('#btn-create-invoice')?.addEventListener('click', () => self._showInvoiceModal());
        container.querySelector('#btn-backfill-invoices')?.addEventListener('click', async () => {
            const btn = container.querySelector('#btn-backfill-invoices');
            if (btn) btn.disabled = true;
            try {
                const result = await self.api('backfill_invoices_for_open_arrears', {});
                if (result?.status === 'success') {
                    const d = result.data || {};
                    self.showNotification(
                        result.message || `Created ${d.created || 0}, skipped ${d.skipped || 0}, failed ${d.failed || 0}.`,
                        (d.failed || 0) > 0 ? 'warning' : 'success'
                    );
                    self.renderInvoicesPage(container);
                } else {
                    self.showNotification(result?.message || 'Backfill failed.', 'danger');
                }
            } catch (err) {
                self.showNotification(err?.message || 'Backfill failed.', 'danger');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
        self._wireInvoiceHistoryPreference(container);
    }

    container.addEventListener('click', (e) => {
        const viewBtn = e.target.closest('.inv-view-btn, .inv-view-link');
        if (viewBtn) { self._showInvoiceDetailModal(parseInt(viewBtn.dataset.id)); return; }

        const editBtn = e.target.closest('.inv-edit-btn');
        if (editBtn && canEdit) { self._showInvoiceModal(parseInt(editBtn.dataset.id)); return; }

        const sendBtn = e.target.closest('.inv-send-btn');
        if (sendBtn && canEdit) { self._updateInvoiceStatus(parseInt(sendBtn.dataset.id), 'sent', container); return; }

        const deleteBtn = e.target.closest('.inv-delete-btn');
        if (deleteBtn && canDelete) { self._deleteInvoice(parseInt(deleteBtn.dataset.id), container); return; }

        const voidBtn = e.target.closest('.inv-void-btn');
        if (voidBtn && canEdit) { self._voidInvoice(parseInt(voidBtn.dataset.id), container); return; }
    });
};

App._invoiceHistoryModeLabel = function(mode) {
    const map = {
        from_now_on: 'Recommended — from now on',
        leave_as_is: 'Leave historical as-is',
        backfill: 'Best-effort backfill',
    };
    return map[mode] || mode || 'Recommended — from now on';
};

App._wireInvoiceHistoryPreference = async function(container) {
    const self = this;
    const badge = container.querySelector('#inv-hist-mode-badge');
    const statusEl = container.querySelector('#inv-hist-status');
    const previewEl = container.querySelector('#inv-hist-preview');
    const previewBtn = container.querySelector('#btn-preview-inv-hist-backfill');
    const applyBtn = container.querySelector('#btn-apply-inv-hist-backfill');
    const saveBtn = container.querySelector('#btn-save-inv-hist-mode');

    const syncBackfillButtons = () => {
        const mode = container.querySelector('input[name="inv-hist-mode"]:checked')?.value || 'from_now_on';
        const show = mode === 'backfill';
        previewBtn?.classList.toggle('d-none', !show);
        applyBtn?.classList.toggle('d-none', !show);
    };

    const setModeUi = (mode, backfillAt) => {
        const radio = container.querySelector(`input[name="inv-hist-mode"][value="${mode}"]`);
        if (radio) radio.checked = true;
        if (badge) {
            badge.textContent = self._invoiceHistoryModeLabel(mode);
            if (backfillAt) badge.title = 'Last backfill: ' + backfillAt;
        }
        syncBackfillButtons();
    };

    try {
        const pref = await self.api('get_invoice_history_preference', {}, 'GET');
        if (pref?.status === 'success' && pref.data) {
            setModeUi(pref.data.mode || 'from_now_on', pref.data.backfill_at);
        } else {
            setModeUi('from_now_on');
        }
    } catch (err) {
        setModeUi('from_now_on');
        if (statusEl) statusEl.textContent = 'Could not load preference.';
    }

    container.querySelectorAll('input[name="inv-hist-mode"]').forEach((el) => {
        el.addEventListener('change', syncBackfillButtons);
    });

    const selectedMode = () =>
        container.querySelector('input[name="inv-hist-mode"]:checked')?.value || 'from_now_on';

    saveBtn?.addEventListener('click', async () => {
        saveBtn.disabled = true;
        if (statusEl) statusEl.textContent = 'Saving…';
        try {
            const mode = selectedMode();
            const result = await self.api('save_invoice_history_preference', { mode }, 'POST');
            if (result?.status === 'success') {
                setModeUi(mode);
                if (statusEl) statusEl.textContent = 'Saved.';
                self.showNotification(result.message || 'Preference saved.', 'success');
            } else {
                if (statusEl) statusEl.textContent = 'Save failed.';
                self.showNotification(result?.message || 'Save failed.', 'danger');
            }
        } catch (err) {
            if (statusEl) statusEl.textContent = 'Save failed.';
            self.showNotification(err?.message || 'Save failed.', 'danger');
        } finally {
            saveBtn.disabled = false;
        }
    });

    previewBtn?.addEventListener('click', async () => {
        previewBtn.disabled = true;
        if (statusEl) statusEl.textContent = 'Previewing…';
        try {
            const result = await self.api('save_invoice_history_preference', {
                mode: 'backfill',
                dry_run: true,
                apply_backfill: true,
            }, 'POST');
            const bf = result?.data?.backfill;
            if (result?.status === 'success' && bf) {
                if (previewEl) {
                    previewEl.classList.remove('d-none');
                    previewEl.textContent = JSON.stringify({
                        docs_created: bf.docs_created,
                        links_created: bf.links_created,
                        amount_linked: bf.amount_linked,
                        properties: bf.properties,
                        sample: (bf.details || []).slice(0, 10),
                    }, null, 2);
                }
                if (statusEl) {
                    statusEl.textContent = `Preview: ~${bf.docs_created} docs, ~${bf.links_created} links (₱${bf.amount_linked}).`;
                }
                self.showNotification(result.message || 'Preview ready.', 'info');
            } else {
                self.showNotification(result?.message || 'Preview failed.', 'danger');
            }
        } catch (err) {
            self.showNotification(err?.message || 'Preview failed.', 'danger');
        } finally {
            previewBtn.disabled = false;
        }
    });

    applyBtn?.addEventListener('click', async () => {
        if (!confirm('Apply best-effort historical payment links? This does not change arrears balances. Preview first if you have not.')) {
            return;
        }
        applyBtn.disabled = true;
        if (statusEl) statusEl.textContent = 'Applying…';
        try {
            const result = await self.api('save_invoice_history_preference', {
                mode: 'backfill',
                dry_run: false,
                apply_backfill: true,
            }, 'POST');
            const bf = result?.data?.backfill;
            if (result?.status === 'success') {
                setModeUi('backfill', new Date().toISOString().slice(0, 19).replace('T', ' '));
                if (statusEl && bf) {
                    statusEl.textContent = `Applied: ${bf.docs_created} docs, ${bf.links_created} links (₱${bf.amount_linked}).`;
                }
                self.showNotification(result.message || 'Backfill applied.', 'success');
                self.renderInvoicesPage(container);
            } else {
                self.showNotification(result?.message || 'Apply failed.', 'danger');
            }
        } catch (err) {
            self.showNotification(err?.message || 'Apply failed.', 'danger');
        } finally {
            applyBtn.disabled = false;
        }
    });
};

/**
 * Show create/edit invoice modal
 */
App._showInvoiceModal = async function(invoiceId = null) {
    const self = this;
    let invoice = null;
    let items = [{ description: '', item_type: 'dues', quantity: 1, unit_price: 0, product_service_id: '' }];

    if (invoiceId) {
        const res = await this.api('get_invoice_detail', { id: invoiceId }, 'GET');
        if (res?.status !== 'success' || !res.data) { this.showErrorModal('Invoice not found.'); return; }
        invoice = res.data;
        items = invoice.items.length > 0 ? invoice.items : items;
    }

    // Load properties for dropdown
    const propRes = await this.api('get_data', { type: 'properties_for_forms' }, 'GET');
    const properties = propRes?.data || [];

    // Load products/services for dropdown — exclude core billing items already handled by Payments module
    const psRes = await this.api('get_products_services');
    const coreCodes = ['MONTHLY_DUES', 'MEMBERSHIP_FEE', 'BOND_INTERIOR', 'BOND_EXTERIOR', 'BOND_NR_INTERIOR', 'BOND_NR_EXTERIOR'];
    const products = psRes?.status === 'success' ? (psRes.data || []).filter(p => !coreCodes.includes(p.code)) : [];

    const isEdit = !!invoice;
    const title = isEdit ? `Edit Invoice ${App.sanitizeHTML(invoice.invoice_number)}` : 'Create Invoice';

    const propOptions = App.buildPropertyOptions(properties, { selected: invoice?.property_id });

    const activeProducts = products.filter(p => p.status === 'active');
    const productOptions = activeProducts.map(p =>
        `<option value="${p.id}" data-price="${p.unit_amount}" data-type="${p.category}" data-pricing="${p.pricing_type}">${App.sanitizeHTML(p.name)} (₱${App._fmtNum(p.unit_amount)}${p.pricing_type === 'per_sqm' ? '/sqm' : ''})</option>`
    ).join('');

    // If no user-created products, show a prompt instead of the form
    if (!isEdit && activeProducts.length === 0) {
        App.showModal(title, `
            <div class="text-center py-4">
                <i class="bi bi-box-seam" style="font-size:3rem;color:var(--text-muted);opacity:0.5"></i>
                <h5 class="mt-3 mb-2">No Products or Services Found</h5>
                <p class="text-muted mb-3">Create a product or service first in the <strong>Products & Services</strong> page before creating an invoice.</p>
                <a href="#/products_services" class="btn btn-primary" onclick="bootstrap.Modal.getInstance(document.querySelector('.modal'))?.hide()">
                    <i class="bi bi-plus-circle me-1"></i>Go to Products & Services
                </a>
            </div>
        `, 'md');
        return;
    }

    const body = `
    <form id="invoice-form">
        <input type="hidden" name="id" value="${invoice?.id || ''}">
        <div class="row g-2 mb-3">
            <div class="col-md-6">
                <label class="form-label small fw-semibold">Property <span class="text-danger">*</span></label>
                <select class="form-select form-select-sm" name="property_id" required ${isEdit ? 'disabled' : ''}>
                    <option value="">-- Select Property --</option>
                    ${propOptions}
                </select>
                ${isEdit ? `<input type="hidden" name="property_id" value="${invoice.property_id}">` : ''}
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Issue Date <span class="text-danger">*</span></label>
                <input type="date" class="form-control form-control-sm" name="issue_date" value="${invoice?.issue_date || new Date().toISOString().slice(0,10)}" required>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Due Date <span class="text-danger">*</span></label>
                <input type="date" class="form-control form-control-sm" name="due_date" value="${invoice?.due_date || ''}" required>
            </div>
        </div>
        <div class="row g-2 mb-3">
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Period Start</label>
                <input type="date" class="form-control form-control-sm" name="period_start" value="${invoice?.period_start || ''}">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Period End</label>
                <input type="date" class="form-control form-control-sm" name="period_end" value="${invoice?.period_end || ''}">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Source</label>
                <select class="form-select form-select-sm" name="source">
                    <option value="manual" ${invoice?.source === 'manual' ? 'selected' : ''}>Manual</option>
                    <option value="product_service" ${invoice?.source === 'product_service' ? 'selected' : ''}>Product/Service</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Status</label>
                <select class="form-select form-select-sm" name="status">
                    <option value="draft" ${(!invoice || invoice.status === 'draft') ? 'selected' : ''}>Draft</option>
                    <option value="sent" ${invoice?.status === 'sent' ? 'selected' : ''}>Sent</option>
                </select>
            </div>
        </div>

        <!-- Line Items -->
        <div class="mb-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <label class="form-label small fw-semibold mb-0">Line Items <span class="text-danger">*</span></label>
                <button type="button" class="btn btn-sm btn-outline-primary" id="inv-add-item"><i class="bi bi-plus-lg me-1"></i>Add Item</button>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered mb-0" id="inv-items-table">
                    <thead class="table-light">
                        <tr>
                            <th style="width:30%">Description</th>
                            <th style="width:18%">Product/Service</th>
                            <th style="width:12%">Type</th>
                            <th style="width:10%" class="text-end">Qty</th>
                            <th style="width:14%" class="text-end">Unit Price</th>
                            <th style="width:12%" class="text-end">Amount</th>
                            <th style="width:4%"></th>
                        </tr>
                    </thead>
                    <tbody id="inv-items-tbody"></tbody>
                    <tfoot>
                        <tr><td colspan="5" class="text-end fw-semibold">Subtotal</td><td class="text-end fw-semibold" id="inv-subtotal">₱0.00</td><td></td></tr>
                        <tr><td colspan="5" class="text-end">Discount</td><td><input type="number" class="form-control form-control-sm text-end" name="discount_amount" value="${invoice?.discount_amount || 0}" step="0.01" min="0"></td><td></td></tr>
                        <tr><td colspan="5" class="text-end">Penalty</td><td><input type="number" class="form-control form-control-sm text-end" name="penalty_amount" value="${invoice?.penalty_amount || 0}" step="0.01" min="0"></td><td></td></tr>
                        <tr class="table-light"><td colspan="5" class="text-end fw-bold">Total</td><td class="text-end fw-bold" id="inv-total">₱0.00</td><td></td></tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <div class="mb-2">
            <label class="form-label small fw-semibold">Notes</label>
            <textarea class="form-control form-control-sm" name="notes" rows="2">${App.sanitizeHTML(invoice?.notes || '')}</textarea>
        </div>
    </form>`;

    this.renderModal({
        id: 'invoice-modal',
        title: `<i class="bi bi-receipt me-1"></i>${title}`,
        body: body,
        footer: `<button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                 <button type="button" class="btn btn-sm btn-primary" id="inv-save-btn"><i class="bi bi-check-lg me-1"></i>Save Invoice</button>`,
        size: 'xl'
    });

    // Populate items
    const tbody = document.getElementById('inv-items-tbody');
    items.forEach(item => self._addInvoiceItemRow(tbody, item, productOptions));

    // Wire events
    document.getElementById('inv-add-item')?.addEventListener('click', () => {
        self._addInvoiceItemRow(tbody, { description: '', item_type: 'other', quantity: 1, unit_price: 0, product_service_id: '' }, productOptions);
    });

    document.getElementById('inv-save-btn')?.addEventListener('click', () => self._handleSaveInvoice());

    // Recalculate on discount/penalty change
    const form = document.getElementById('invoice-form');
    form.querySelector('[name="discount_amount"]')?.addEventListener('input', () => self._recalcInvoiceTotals());
    form.querySelector('[name="penalty_amount"]')?.addEventListener('input', () => self._recalcInvoiceTotals());

    self._recalcInvoiceTotals();
};

App._addInvoiceItemRow = function(tbody, item, productOptions) {
    const self = this;
    const row = document.createElement('tr');
    row.innerHTML = `
        <td><input type="text" class="form-control form-control-sm inv-item-desc" value="${App.sanitizeHTML(item.description || '')}" placeholder="Description" required></td>
        <td><select class="form-select form-select-sm inv-item-product"><option value="">— None —</option>${productOptions}</select></td>
        <td><select class="form-select form-select-sm inv-item-type">
            <option value="dues" ${item.item_type === 'dues' ? 'selected' : ''}>Dues</option>
            <option value="penalty" ${item.item_type === 'penalty' ? 'selected' : ''}>Penalty</option>
            <option value="fee" ${item.item_type === 'fee' ? 'selected' : ''}>Fee</option>
            <option value="service" ${item.item_type === 'service' ? 'selected' : ''}>Service</option>
            <option value="product" ${item.item_type === 'product' ? 'selected' : ''}>Product</option>
            <option value="bond" ${item.item_type === 'bond' ? 'selected' : ''}>Bond</option>
            <option value="other" ${item.item_type === 'other' ? 'selected' : ''}>Other</option>
        </select></td>
        <td><input type="number" class="form-control form-control-sm text-end inv-item-qty" value="${item.quantity || 1}" min="0.01" step="0.01"></td>
        <td><input type="number" class="form-control form-control-sm text-end inv-item-price" value="${item.unit_price || 0}" min="0" step="0.01"></td>
        <td class="text-end align-middle inv-item-amount">₱${App._fmtNum((item.quantity || 1) * (item.unit_price || 0))}</td>
        <td><button type="button" class="btn btn-sm btn-outline-danger inv-remove-item" title="Remove"><i class="bi bi-x"></i></button></td>`;

    // Set product dropdown if item has product_service_id
    if (item.product_service_id) {
        const sel = row.querySelector('.inv-item-product');
        sel.value = item.product_service_id;
    }

    tbody.appendChild(row);

    // Product select fills description + price (auto-calc for per-sqm)
    row.querySelector('.inv-item-product').addEventListener('change', function() {
        const opt = this.options[this.selectedIndex];
        if (opt.value) {
            const baseName = opt.textContent.split(' (₱')[0];
            const basePrice = parseFloat(opt.dataset.price) || 0;
            const typeMap = { dues: 'dues', fee: 'fee', bond: 'bond', penalty: 'penalty', service: 'service', other: 'other' };
            row.querySelector('.inv-item-type').value = typeMap[opt.dataset.type] || 'other';

            if (opt.dataset.pricing === 'per_sqm') {
                // Per-SQM: bake sqm into the unit price, qty = 1 month
                const propSelect = document.querySelector('[name="property_id"]:not([type="hidden"])');
                const propOpt = propSelect?.options[propSelect.selectedIndex];
                const lotArea = parseFloat(propOpt?.dataset?.lotArea) || 0;
                const computedPrice = Math.round(lotArea * basePrice * 100) / 100;
                row.querySelector('.inv-item-desc').value = lotArea > 0
                    ? `${baseName} (${App._fmtNum(lotArea)} sqm × ₱${App._fmtNum(basePrice)}/sqm)`
                    : baseName;
                row.querySelector('.inv-item-price').value = computedPrice;
                row.querySelector('.inv-item-qty').value = 1;
            } else {
                // Fixed/variable: use price as-is
                row.querySelector('.inv-item-desc').value = baseName;
                row.querySelector('.inv-item-price').value = basePrice;
            }
            self._recalcInvoiceTotals();
        }
    });

    row.querySelector('.inv-item-qty').addEventListener('input', () => self._recalcInvoiceTotals());
    row.querySelector('.inv-item-price').addEventListener('input', () => self._recalcInvoiceTotals());
    row.querySelector('.inv-remove-item').addEventListener('click', () => { row.remove(); self._recalcInvoiceTotals(); });

    self._recalcInvoiceTotals();
};

App._recalcInvoiceTotals = function() {
    let subtotal = 0;
    document.querySelectorAll('#inv-items-tbody tr').forEach(row => {
        const qty = parseFloat(row.querySelector('.inv-item-qty')?.value) || 0;
        const price = parseFloat(row.querySelector('.inv-item-price')?.value) || 0;
        const amt = Math.round(qty * price * 100) / 100;
        row.querySelector('.inv-item-amount').textContent = '₱' + App._fmtNum(amt);
        subtotal += amt;
    });
    const discount = parseFloat(document.querySelector('[name="discount_amount"]')?.value) || 0;
    const penalty = parseFloat(document.querySelector('[name="penalty_amount"]')?.value) || 0;
    const total = subtotal - discount + penalty;

    const subtotalEl = document.getElementById('inv-subtotal');
    const totalEl = document.getElementById('inv-total');
    if (subtotalEl) subtotalEl.textContent = '₱' + App._fmtNum(subtotal);
    if (totalEl) totalEl.textContent = '₱' + App._fmtNum(total);
};

App._handleSaveInvoice = async function() {
    const form = document.getElementById('invoice-form');
    if (!form) return;

    const fd = new FormData(form);
    const payload = Object.fromEntries(fd.entries());

    // Collect items from table
    const items = [];
    document.querySelectorAll('#inv-items-tbody tr').forEach(row => {
        items.push({
            description: row.querySelector('.inv-item-desc')?.value || '',
            product_service_id: row.querySelector('.inv-item-product')?.value || null,
            item_type: row.querySelector('.inv-item-type')?.value || 'other',
            quantity: parseFloat(row.querySelector('.inv-item-qty')?.value) || 1,
            unit_price: parseFloat(row.querySelector('.inv-item-price')?.value) || 0
        });
    });

    if (items.length === 0) { this.showErrorModal('At least one line item is required.'); return; }
    if (!payload.property_id) { this.showErrorModal('Please select a property.'); return; }

    payload.items = items;
    payload.discount_amount = parseFloat(payload.discount_amount) || 0;
    payload.penalty_amount = parseFloat(payload.penalty_amount) || 0;

    const result = await this.api('save_invoice', payload, 'POST');
    if (result?.status === 'success') {
        bootstrap.Modal.getInstance(document.getElementById('invoice-modal'))?.hide();
        this.showToast(result.message || 'Invoice saved.', 'success');
        this.invoicesState.allData = [];
        const mc = document.getElementById('main-content');
        if (mc) this.renderInvoicesPage(mc);
    } else {
        this.showErrorModal(result?.message || 'Failed to save invoice.');
    }
};

App._updateInvoiceStatus = async function(id, status, container) {
    if (!confirm(`Mark this invoice as "${status}"?`)) return;
    const result = await this.api('update_invoice_status', { id, status }, 'POST');
    if (result?.status === 'success') {
        this.showToast(result.message, 'success');
        this.invoicesState.allData = [];
        this.renderInvoicesPage(container);
    } else {
        this.showErrorModal(result?.message || 'Failed to update status.');
    }
};

App._deleteInvoice = async function(id, container) {
    if (!confirm('Delete this draft invoice? This cannot be undone.')) return;
    const result = await this.api('delete_invoice', { id }, 'POST');
    if (result?.status === 'success') {
        this.showToast(result.message, 'success');
        this.invoicesState.allData = [];
        this.renderInvoicesPage(container);
    } else {
        this.showErrorModal(result?.message || 'Failed to delete invoice.');
    }
};

App._voidInvoice = async function(id, container) {
    const reason = prompt('Enter reason for voiding this invoice:');
    if (reason === null) return;
    const result = await this.api('update_invoice_status', { id, status: 'void', reason }, 'POST');
    if (result?.status === 'success') {
        this.showToast(result.message, 'success');
        this.invoicesState.allData = [];
        this.renderInvoicesPage(container);
    } else {
        this.showErrorModal(result?.message || 'Failed to void invoice.');
    }
};

/**
 * Detailed view modal with items, payment links, and apply payment action
 */
App._showInvoiceDetailModal = async function(invoiceId) {
    const self = this;
    const res = await this.api('get_invoice_detail', { id: invoiceId }, 'GET');
    if (res?.status !== 'success' || !res.data) { this.showErrorModal('Invoice not found.'); return; }
    const inv = res.data;
    const canEdit = this.hasAccess('invoices_edit');

    const ownerName = [inv.owner_first_name, inv.owner_last_name].filter(Boolean).join(' ') || '—';
    const itemRows = (inv.items || []).map(it => `
        <tr>
            <td>${App.sanitizeHTML(it.description)}</td>
            <td><span class="badge bg-${App.getLookupBadgeColor('invoice_item_type', it.item_type) || 'secondary'}">${it.item_type}</span></td>
            <td class="text-end">${parseFloat(it.quantity).toLocaleString()}</td>
            <td class="text-end">₱${App._fmtNum(it.unit_price)}</td>
            <td class="text-end fw-semibold">₱${App._fmtNum(it.amount)}</td>
        </tr>`).join('');

    const paymentRows = (inv.payments || []).map(p => `
        <tr>
            <td>${p.or_number || '—'}</td>
            <td>${p.payment_date || '—'}</td>
            <td>${p.payment_type || '—'}</td>
            <td class="text-end fw-semibold">₱${App._fmtNum(p.amount_applied)}</td>
            <td>${p.applied_at ? p.applied_at.slice(0, 10) : '—'}</td>
            ${canEdit && !['paid','void','cancelled'].includes(inv.status) ? `<td><button class="btn btn-sm btn-outline-danger inv-unlink-pay" data-ipid="${p.id}" title="Remove link"><i class="bi bi-x"></i></button></td>` : '<td></td>'}
        </tr>`).join('') || '<tr><td colspan="6" class="text-muted text-center py-2">No payments linked</td></tr>';

    const body = `
    <div class="row g-3">
        <div class="col-md-6">
            <div class="mb-2"><small class="text-muted">Invoice #</small><br><strong class="h5">${App.sanitizeHTML(inv.invoice_number)}</strong></div>
            <div class="mb-2"><small class="text-muted">Property</small><br><strong>${App.sanitizeHTML(inv.property_label)}</strong></div>
            <div class="mb-2"><small class="text-muted">Owner</small><br>${App.sanitizeHTML(ownerName)}</div>
            ${inv.notes ? `<div class="mb-2"><small class="text-muted">Notes</small><br>${App.sanitizeHTML(inv.notes)}</div>` : ''}
        </div>
        <div class="col-md-6">
            <div class="mb-2"><small class="text-muted">Status</small><br>${App._invoiceStatusBadge(inv.status)}</div>
            <div class="mb-2"><small class="text-muted">Source</small><br>${inv.source === 'auto_recurring' ? '<i class="bi bi-arrow-repeat text-info me-1"></i>' : ''}${App._invoiceSourceLabel(inv.source)}</div>
            <div class="mb-2"><small class="text-muted">Issue Date</small><br>${inv.issue_date}</div>
            <div class="mb-2"><small class="text-muted">Due Date</small><br>${inv.due_date}</div>
            ${inv.period_start ? `<div class="mb-2"><small class="text-muted">Period</small><br>${inv.period_start} to ${inv.period_end || '—'}</div>` : ''}
            ${inv.paid_at ? `<div class="mb-2"><small class="text-muted">Paid At</small><br>${inv.paid_at.slice(0, 10)}</div>` : ''}
            ${inv.voided_at ? `<div class="mb-2"><small class="text-muted">Voided</small><br>${inv.voided_at.slice(0, 10)} — ${App.sanitizeHTML(inv.void_reason || '')}</div>` : ''}
        </div>
    </div>

    <hr class="my-2">
    <h6 class="fw-semibold"><i class="bi bi-list-ul me-1"></i>Line Items</h6>
    <div class="table-responsive mb-3">
        <table class="table table-sm table-bordered mb-0">
            <thead class="table-light"><tr><th>Description</th><th>Type</th><th class="text-end">Qty</th><th class="text-end">Unit Price</th><th class="text-end">Amount</th></tr></thead>
            <tbody>${itemRows}</tbody>
            <tfoot>
                <tr><td colspan="4" class="text-end">Subtotal</td><td class="text-end">₱${App._fmtNum(inv.subtotal)}</td></tr>
                ${parseFloat(inv.discount_amount) > 0 ? `<tr><td colspan="4" class="text-end text-success">Discount</td><td class="text-end text-success">-₱${App._fmtNum(inv.discount_amount)}</td></tr>` : ''}
                ${parseFloat(inv.penalty_amount) > 0 ? `<tr><td colspan="4" class="text-end text-danger">Penalty</td><td class="text-end text-danger">+₱${App._fmtNum(inv.penalty_amount)}</td></tr>` : ''}
                <tr class="table-light"><td colspan="4" class="text-end fw-bold">Total</td><td class="text-end fw-bold">₱${App._fmtNum(inv.total_amount)}</td></tr>
                <tr><td colspan="4" class="text-end">Amount Paid</td><td class="text-end text-success">₱${App._fmtNum(inv.amount_paid)}</td></tr>
                <tr class="table-light"><td colspan="4" class="text-end fw-bold ${parseFloat(inv.balance_due) > 0 ? 'text-danger' : 'text-success'}">Balance Due</td><td class="text-end fw-bold ${parseFloat(inv.balance_due) > 0 ? 'text-danger' : 'text-success'}">₱${App._fmtNum(inv.balance_due)}</td></tr>
            </tfoot>
        </table>
    </div>

    <h6 class="fw-semibold"><i class="bi bi-credit-card me-1"></i>Linked Payments</h6>
    <div class="table-responsive mb-2">
        <table class="table table-sm table-bordered mb-0">
            <thead class="table-light"><tr><th>OR/AR #</th><th>Date</th><th>Method</th><th class="text-end">Applied</th><th>Linked On</th><th></th></tr></thead>
            <tbody id="inv-detail-payments">${paymentRows}</tbody>
        </table>
    </div>
    ${canEdit && ['sent','overdue','partial','viewed'].includes(inv.status) ? `
    <div class="border rounded p-2 bg-light" id="inv-apply-payment-section">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-0">Payment ID or OR#</label>
                <input type="text" class="form-control form-control-sm" id="inv-apply-pay-ref" placeholder="Payment ID">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-0">Amount to Apply</label>
                <input type="number" class="form-control form-control-sm" id="inv-apply-pay-amt" value="${App._fmtNum(inv.balance_due).replace(/,/g, '')}" step="0.01" min="0.01">
            </div>
            <div class="col-md-3">
                <button class="btn btn-sm btn-primary w-100" id="inv-apply-pay-btn"><i class="bi bi-link-45deg me-1"></i>Apply Payment</button>
            </div>
        </div>
    </div>` : ''}`;

    this.renderModal({
        id: 'invoice-detail-modal',
        title: `<i class="bi bi-receipt me-1"></i>Invoice ${App.sanitizeHTML(inv.invoice_number)}`,
        body: body,
        size: 'xl'
    });

    // Apply payment handler
    document.getElementById('inv-apply-pay-btn')?.addEventListener('click', async () => {
        const payRef = document.getElementById('inv-apply-pay-ref')?.value?.trim();
        const amt = parseFloat(document.getElementById('inv-apply-pay-amt')?.value) || 0;
        if (!payRef || amt <= 0) { self.showErrorModal('Payment ID and amount are required.'); return; }

        const result = await self.api('apply_payment_to_invoice', {
            invoice_id: inv.id,
            payment_id: parseInt(payRef),
            amount_applied: amt
        }, 'POST');

        if (result?.status === 'success') {
            self.showToast('Payment applied to invoice.', 'success');
            bootstrap.Modal.getInstance(document.getElementById('invoice-detail-modal'))?.hide();
            self.invoicesState.allData = [];
            const mc = document.getElementById('main-content');
            if (mc) self.renderInvoicesPage(mc);
        } else {
            self.showErrorModal(result?.message || 'Failed to apply payment.');
        }
    });

    // Unlink payment handler
    document.getElementById('inv-detail-payments')?.addEventListener('click', async (e) => {
        const btn = e.target.closest('.inv-unlink-pay');
        if (!btn) return;
        if (!confirm('Remove this payment link from the invoice?')) return;
        const ipId = parseInt(btn.dataset.ipid);
        const result = await self.api('remove_payment_from_invoice', { invoice_payment_id: ipId }, 'POST');
        if (result?.status === 'success') {
            self.showToast('Payment link removed.', 'success');
            bootstrap.Modal.getInstance(document.getElementById('invoice-detail-modal'))?.hide();
            self.invoicesState.allData = [];
            const mc = document.getElementById('main-content');
            if (mc) self.renderInvoicesPage(mc);
        } else {
            self.showErrorModal(result?.message || 'Failed to remove payment link.');
        }
    });
};
