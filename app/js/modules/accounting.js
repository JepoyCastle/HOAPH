// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Chart of accounts, journals, fund transfers, GL, financial reports.
 */

App.renderChartOfAccountsPage = async function (container) {
                if (!this.isModuleEnabled('chart_of_accounts')) return this.renderModuleDisabled(container, 'chart_of_accounts');
                if (!this.hasAccess('chart_of_accounts')) {
                    container.innerHTML = this.renderAccessDenied();
                    return;
                }

                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const res = await this.api('get_chart_of_accounts');
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger m-3">${this.sanitizeHTML(res?.message || 'Failed to load accounts')}</div>`;
                        return;
                    }
                    this.chartOfAccountsState.allData = res.data.accounts || [];
                    this.chartOfAccountsState.summary = res.data.summary || {};
                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger m-3">Error loading Chart of Accounts.</div>`;
                    return;
                }

                this._renderCOAContent(container);
            };

App._renderCOAContent = function (container) {
                const state = this.chartOfAccountsState;
                const accounts = state.allData;
                const summary = state.summary || {};
                const canEdit = this.hasAccess('chart_of_accounts_edit');
                const canDelete = this.hasAccess('chart_of_accounts_delete');

                // Build tree structure
                const rootAccounts = accounts.filter(a => !a.parent_id);
                const childMap = {};
                accounts.forEach(a => {
                    if (a.parent_id) {
                        if (!childMap[a.parent_id]) childMap[a.parent_id] = [];
                        childMap[a.parent_id].push(a);
                    }
                });

                // Filter
                let filteredRoots = rootAccounts;
                if (state.filterType !== 'all') {
                    filteredRoots = rootAccounts.filter(a => a.account_type === state.filterType);
                }

                const fmt = (v) => {
                    const n = parseFloat(v || 0);
                    return '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                };

                const typeColors = {
                    asset: 'primary', liability: 'danger', equity: 'info', revenue: 'success', expense: 'warning'
                };

                // Summary cards
                // @ts-ignore
                const netIncome = parseFloat(summary.net_income || 0);
                const balanced = summary.is_balanced;

                const summaryHtml = `
                    <div class="row g-2 mb-3">
                        <div class="col"><div class="card border-0 shadow-sm"><div class="card-body p-2 text-center">
                            <div class="text-muted small">Assets</div>
                            <div class="fw-bold text-primary">${fmt(summary.total_assets)}</div>
                        </div></div></div>
                        <div class="col"><div class="card border-0 shadow-sm"><div class="card-body p-2 text-center">
                            <div class="text-muted small">Liabilities</div>
                            <div class="fw-bold text-danger">${fmt(summary.total_liabilities)}</div>
                        </div></div></div>
                        <div class="col"><div class="card border-0 shadow-sm"><div class="card-body p-2 text-center">
                            <div class="text-muted small">Equity</div>
                            <div class="fw-bold text-info">${fmt(summary.total_equity)}</div>
                        </div></div></div>
                        <div class="col"><div class="card border-0 shadow-sm"><div class="card-body p-2 text-center">
                            <div class="text-muted small">Revenue</div>
                            <div class="fw-bold text-success">${fmt(summary.total_revenue)}</div>
                        </div></div></div>
                        <div class="col"><div class="card border-0 shadow-sm"><div class="card-body p-2 text-center">
                            <div class="text-muted small">Expenses</div>
                            <div class="fw-bold text-warning">${fmt(summary.total_expenses)}</div>
                        </div></div></div>
                    </div>`;

                // Build tree rows
                const buildRows = (parentList, depth = 0) => {
                    let html = '';
                    for (const acc of parentList) {
                        const children = childMap[acc.id] || [];
                        const hasChildren = children.length > 0;
                        const isExpanded = state.expandedNodes.has('all') || state.expandedNodes.has(acc.id);
                        const indent = depth * 28;
                        const balance = parseFloat(acc.balance || 0);
                        const balClass = balance < 0 ? 'text-danger' : '';
                        const typeBadge = `<span class="badge bg-${typeColors[acc.account_type] || 'secondary'} bg-opacity-10 text-${typeColors[acc.account_type] || 'secondary'}" style="font-size:0.7rem">${acc.account_type}</span>`;
                        const systemBadge = Number(acc.is_system) === 1 ? '<i class="bi bi-lock-fill text-muted ms-1" title="System account"></i>' : '';
                        const inactiveBadge = Number(acc.is_active) === 0 ? '<span class="badge bg-secondary ms-1" style="font-size:0.65rem">Inactive</span>' : '';

                        // Filter text match
                        if (state.filterText) {
                            const ft = state.filterText.toLowerCase();
                            const matchSelf = acc.code.toLowerCase().includes(ft) || acc.name.toLowerCase().includes(ft);
                            const matchChild = children.some(c => c.code.toLowerCase().includes(ft) || c.name.toLowerCase().includes(ft));
                            if (!matchSelf && !matchChild && !acc.is_header) continue;
                        }

                        const toggleIcon = hasChildren
                            ? `<i class="bi bi-chevron-${isExpanded ? 'down' : 'right'} me-1 text-muted" style="cursor:pointer;font-size:0.75rem" onclick="App._toggleCOANode(${acc.id})"></i>`
                            : `<span style="width:16px;display:inline-block"></span>`;

                        const nameStyle = acc.is_header ? 'fw-bold' : '';
                        const rowOpacity = Number(acc.is_active) === 0 ? 'opacity-50' : '';

                        let actions = '';
                        if (canEdit) {
                            actions += `<button class="btn btn-sm btn-outline-primary py-0 px-1 me-1" onclick="App._editCOAAccount(${acc.id})" title="Edit"><i class="bi bi-pencil" style="font-size:0.75rem"></i></button>`;
                        }
                        if (canDelete && !acc.is_system && !acc.has_transactions && (children.length === 0)) {
                            actions += `<button class="btn btn-sm btn-outline-danger py-0 px-1" onclick="App._deleteCOAAccount(${acc.id}, '${this.sanitizeHTML(acc.code)} - ${this.sanitizeHTML(acc.name)}')" title="Delete"><i class="bi bi-trash" style="font-size:0.75rem"></i></button>`;
                        }

                        html += `<tr class="${rowOpacity}">
                            <td class="py-1" style="padding-left:${indent + 8}px">${toggleIcon}<code class="small">${this.sanitizeHTML(acc.code)}</code></td>
                            <td class="py-1 ${nameStyle}">${this.sanitizeHTML(acc.name)}${systemBadge}${inactiveBadge}</td>
                            <td class="py-1">${typeBadge}</td>
                            <td class="py-1 text-end ${balClass}">${acc.is_header ? '' : fmt(acc.balance)}</td>
                            <td class="py-1 text-center">${actions}</td>
                        </tr>`;

                        if (hasChildren && isExpanded) {
                            html += buildRows(children, depth + 1);
                        }
                    }
                    return html;
                };

                const tableRows = buildRows(filteredRoots);

                const balanceCheck = balanced
                    ? `<span class="text-success"><i class="bi bi-check-circle-fill me-1"></i>Books are balanced</span>`
                    : `<span class="text-danger"><i class="bi bi-exclamation-triangle-fill me-1"></i>Out of balance by ${fmt(summary.difference)}</span>`;

                container.innerHTML = `
                    <div class="container-fluid py-3" style="max-width:1200px">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="mb-0"><i class="bi bi-journal-bookmark me-2"></i>Chart of Accounts</h5>
                            <div>
                                <a href="resources/accounting-guide.html#coa" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info me-1" title="View Guide"><i class="bi bi-question-circle"></i></a>
                                ${canEdit ? `<button class="btn btn-sm btn-primary" onclick="App._editCOAAccount(0)"><i class="bi bi-plus-lg me-1"></i>Add Account</button>` : ''}
                            </div>
                        </div>
                        <div class="alert alert-light border py-2 px-3 mb-3 d-flex align-items-start gap-2" style="font-size:0.82rem">
                            <i class="bi bi-info-circle text-primary mt-1"></i>
                            <div>The <strong>Chart of Accounts</strong> is the master list of all financial accounts. Accounts are organized in a tree hierarchy — <strong>header accounts</strong> group sub-accounts, while <strong>leaf accounts</strong> receive actual transactions. Account codes follow the convention: <code>1XXX</code> Assets, <code>2XXX</code> Liabilities, <code>3XXX</code> Equity, <code>4XXX</code> Revenue, <code>5XXX</code> Expenses.</div>
                        </div>

                        ${summaryHtml}

                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div class="d-flex align-items-center gap-2">
                                    <div class="input-group input-group-sm" style="width:220px">
                                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                                        <input type="text" class="form-control" placeholder="Search accounts..." 
                                            value="${this.sanitizeHTML(state.filterText)}" 
                                            oninput="App.chartOfAccountsState.filterText=this.value;App._renderCOAContent(document.getElementById('main-content'))">
                                    </div>
                                    <select class="form-select form-select-sm" style="width:150px"
                                        onchange="App.chartOfAccountsState.filterType=this.value;App._renderCOAContent(document.getElementById('main-content'))">
                                        <option value="all" ${state.filterType === 'all' ? 'selected' : ''}>All Types</option>
                                        <option value="asset" ${state.filterType === 'asset' ? 'selected' : ''}>Assets</option>
                                        <option value="liability" ${state.filterType === 'liability' ? 'selected' : ''}>Liabilities</option>
                                        <option value="equity" ${state.filterType === 'equity' ? 'selected' : ''}>Equity</option>
                                        <option value="revenue" ${state.filterType === 'revenue' ? 'selected' : ''}>Revenue</option>
                                        <option value="expense" ${state.filterType === 'expense' ? 'selected' : ''}>Expenses</option>
                                    </select>
                                </div>
                                <div class="small">${balanceCheck}</div>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive" style="max-height:600px;overflow-y:auto">
                                    <table class="table table-sm table-hover mb-0">
                                        <thead class="table-light sticky-top">
                                            <tr>
                                                <th scope="col" class="py-1" style="width:140px">Code</th>
                                                <th scope="col" class="py-1">Account Name</th>
                                                <th scope="col" class="py-1" style="width:90px">Type</th>
                                                <th scope="col" class="py-1 text-end" style="width:130px">Balance</th>
                                                <th scope="col" class="py-1 text-center" style="width:80px">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>${tableRows || '<tr><td colspan="5" class="text-center text-muted py-3">No accounts found</td></tr>'}</tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="small text-muted">
                            <i class="bi bi-info-circle me-1"></i>
                            ${accounts.length} accounts · Net Income: ${fmt(summary.net_income)} · 
                            <i class="bi bi-lock-fill"></i> = system account (cannot be deleted)
                        </div>
                    </div>`;
            };

App._toggleCOANode = function (id) {
                const state = this.chartOfAccountsState;
                // If 'all' is in the set, switch to explicit mode
                if (state.expandedNodes.has('all')) {
                    state.expandedNodes.delete('all');
                    // Add all header accounts except the one being toggled
                    this.chartOfAccountsState.allData.forEach(a => {
                        if (a.is_header && a.id !== id) state.expandedNodes.add(a.id);
                    });
                } else if (state.expandedNodes.has(id)) {
                    state.expandedNodes.delete(id);
                } else {
                    state.expandedNodes.add(id);
                }
                this._renderCOAContent(document.getElementById('main-content'));
            };

App._editCOAAccount = function (id) {
                const accounts = this.chartOfAccountsState.allData;
                const acc = id ? accounts.find(a => String(a.id) === String(id)) : null;
                const isNew = !acc;
                const headerAccounts = accounts.filter(a => a.is_header && a.is_active);

                const typeOptions = ['asset', 'liability', 'equity', 'revenue', 'expense']
                    .map(t => `<option value="${t}" ${acc?.account_type === t ? 'selected' : ''}>${t.charAt(0).toUpperCase() + t.slice(1)}</option>`)
                    .join('');

                const parentOptions = headerAccounts
                    .map(h => `<option value="${h.id}" data-type="${h.account_type}" ${String(acc?.parent_id) === String(h.id) ? 'selected' : ''}>${this.sanitizeHTML(h.code)} - ${this.sanitizeHTML(h.name)}</option>`)
                    .join('');

                const isSystem = Number(acc?.is_system) === 1;

                const html = `
                    <div class="modal fade" id="coaModal" tabindex="-1">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header py-2">
                                    <h6 class="modal-title"><i class="bi bi-journal-bookmark me-1"></i>${isNew ? 'Add' : 'Edit'} Account</h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body p-3">
                                    <form id="coaForm">
                                        <input type="hidden" name="id" value="${acc?.id || 0}">
                                        <div class="row g-2 mb-2">
                                            <div class="col-md-5">
                                                <label class="form-label small mb-1">Account Code *</label>
                                                <input type="text" class="form-control form-control-sm" name="code" 
                                                    value="${this.sanitizeHTML(acc?.code || '')}" required maxlength="20"
                                                    ${isSystem ? 'readonly' : ''}>
                                            </div>
                                            <div class="col-md-7">
                                                <label class="form-label small mb-1">Account Type *</label>
                                                <select class="form-select form-select-sm" name="account_type" required 
                                                    id="coa-type-select" onchange="App._coaTypeChanged(this.value)"
                                                    ${isSystem ? 'disabled' : ''}>
                                                    <option value="">Select...</option>
                                                    ${typeOptions}
                                                </select>
                                                ${isSystem ? `<input type="hidden" name="account_type" value="${acc?.account_type || ''}">` : ''}
                                            </div>
                                        </div>
                                        <div class="mb-2">
                                            <label class="form-label small mb-1">Account Name *</label>
                                            <input type="text" class="form-control form-control-sm" name="name" 
                                                value="${this.sanitizeHTML(acc?.name || '')}" required maxlength="100">
                                        </div>
                                        <div class="row g-2 mb-2">
                                            <div class="col-md-7">
                                                <label class="form-label small mb-1">Parent Account</label>
                                                <select class="form-select form-select-sm" name="parent_id" id="coa-parent-select">
                                                    <option value="">None (Top-level)</option>
                                                    ${parentOptions}
                                                </select>
                                            </div>
                                            <div class="col-md-5">
                                                <label class="form-label small mb-1">Normal Balance *</label>
                                                <select class="form-select form-select-sm" name="normal_balance" required id="coa-normal-bal">
                                                    <option value="debit" ${acc?.normal_balance === 'debit' ? 'selected' : ''}>Debit</option>
                                                    <option value="credit" ${acc?.normal_balance === 'credit' ? 'selected' : ''}>Credit</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="row g-2 mb-2">
                                            <div class="col-md-5">
                                                <label class="form-label small mb-1">Opening Balance</label>
                                                <input type="number" class="form-control form-control-sm" name="opening_balance" 
                                                    value="${acc?.opening_balance || '0.00'}" step="0.01" min="0">
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label small mb-1">Sort Order</label>
                                                <input type="number" class="form-control form-control-sm" name="sort_order" 
                                                    value="${acc?.sort_order || 0}" min="0">
                                            </div>
                                            <div class="col-md-3 d-flex align-items-end">
                                                <div class="form-check mb-1">
                                                    <input type="checkbox" class="form-check-input" name="is_header" id="coa-is-header"
                                                        ${Number(acc?.is_header) === 1 ? 'checked' : ''}>
                                                    <label class="form-check-label small" for="coa-is-header">Header</label>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="row g-2 mb-2">
                                            <div class="col-md-9">
                                                <label class="form-label small mb-1">Description</label>
                                                <input type="text" class="form-control form-control-sm" name="description" 
                                                    value="${this.sanitizeHTML(acc?.description || '')}" maxlength="500">
                                            </div>
                                            <div class="col-md-3 d-flex align-items-end">
                                                <div class="form-check mb-1">
                                                    <input type="checkbox" class="form-check-input" name="is_active" id="coa-is-active"
                                                        ${Number(acc?.is_active ?? 1) === 1 ? 'checked' : ''}>
                                                    <label class="form-check-label small" for="coa-is-active">Active</label>
                                                </div>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                                <div class="modal-footer py-2">
                                    <button class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button class="btn btn-sm btn-primary" onclick="App._saveCOAAccount()">
                                        <i class="bi bi-check-lg me-1"></i>Save Account
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>`;

                // Remove old modal if exists
                document.getElementById('coaModal')?.remove();
                document.body.insertAdjacentHTML('beforeend', html);
                const modal = new bootstrap.Modal(document.getElementById('coaModal'));
                document.getElementById('coaModal').addEventListener('hidden.bs.modal', function () { this.remove(); });
                modal.show();
            };

App._coaTypeChanged = async function (type) {
                // Auto-set normal balance based on type
                const normalBal = document.getElementById('coa-normal-bal');
                if (normalBal) {
                    // @ts-ignore
                    if (['asset', 'expense'].includes(type)) normalBal.value = 'debit';
                    // @ts-ignore
                    else normalBal.value = 'credit';
                }
                // Filter parent dropdown to matching type
                const parentSelect = document.getElementById('coa-parent-select');
                if (parentSelect) {
                    // @ts-ignore
                    Array.from(parentSelect.options).forEach(opt => {
                        if (!opt.value) return; // skip "None"
                        opt.style.display = opt.dataset.type === type ? '' : 'none';
                        if (opt.selected && opt.dataset.type !== type) opt.selected = false;
                    });
                }
            };

App._saveCOAAccount = async function () {
                const form = document.getElementById('coaForm');
                // @ts-ignore
                if (!form || !form.checkValidity()) { form?.reportValidity(); return; }

                // @ts-ignore
                const fd = new FormData(form);
                const data = Object.fromEntries(fd.entries());
                // @ts-ignore
                data.is_header = form.querySelector('[name="is_header"]').checked ? 1 : 0;
                // @ts-ignore
                data.is_active = form.querySelector('[name="is_active"]').checked ? 1 : 0;

                try {
                    const res = await this.api('save_account', data, 'POST');
                    if (res?.status === 'success') {
                        bootstrap.Modal.getInstance(document.getElementById('coaModal'))?.hide();
                        this.showToast('Account saved successfully', 'success');
                        await this.renderChartOfAccountsPage(document.getElementById('main-content'));
                    } else {
                        this.showErrorModal(res?.message || 'Failed to save account');
                    }
                } catch (e) {
                    this.showErrorModal('Error saving account: ' + e.message);
                }
            };

App._deleteCOAAccount = async function (id, label) {
                if (!await App.notify.confirm(`Delete account "${label}"?\n\nThis cannot be undone.`)) return;

                try {
                    const res = await this.api('delete_account', { id }, 'POST');
                    if (res?.status === 'success') {
                        this.showToast('Account deleted', 'success');
                        await this.renderChartOfAccountsPage(document.getElementById('main-content'));
                    } else {
                        this.showErrorModal(res?.message || 'Failed to delete account');
                    }
                } catch (e) {
                    this.showErrorModal('Error deleting account: ' + e.message);
                }
            };

App.renderJournalEntriesPage = async function (container) {
                if (!this.isModuleEnabled('journal_entries')) return this.renderModuleDisabled(container, 'journal_entries');
                if (!this.hasAccess('journal_entries')) {
                    container.innerHTML = this.renderAccessDenied();
                    return;
                }

                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const st = this.journalEntriesState;
                    const params = {};
                    if (st.filterStatus !== 'all') params.status = st.filterStatus;
                    if (st.filterType !== 'all') params.type = st.filterType;
                    if (st.filterDateFrom) params.date_from = st.filterDateFrom;
                    if (st.filterDateTo) params.date_to = st.filterDateTo;
                    if (st.filterText) params.search = st.filterText;

                    const res = await this.api('get_journal_entries', params);
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger m-3">${sanitizeHTML(res?.message || 'Failed to load journal entries')}</div>`;
                        return;
                    }

                    st.allData = res.data.entries || [];
                    st.summary = res.data.summary || {};
                    this._renderJournalEntriesContent(container);
                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger m-3">Error loading journal entries: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App._renderJournalEntriesContent = function (container) {
                const st = this.journalEntriesState;
                const s = st.summary;
                const canEdit = this.hasAccess('journal_entries_edit');
                const canDelete = this.hasAccess('journal_entries_delete');

                const statusBadge = (status) => {
                    const map = { draft: 'warning', posted: 'success', reversed: 'secondary' };
                    return `<span class="badge bg-${map[status] || 'light'}">${sanitizeHTML(status)}</span>`;
                };

                const typeBadge = (type) => {
                    const map = { standard: 'primary', adjusting: 'info', closing: 'dark', reversing: 'danger', auto: 'success' };
                    return `<span class="badge bg-${map[type] || 'light'} bg-opacity-75">${sanitizeHTML(type)}</span>`;
                };

                const formatMoney = (v) => {
                    const num = parseFloat(v) || 0;
                    return '₱' + num.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                };

                // Summary cards
                const summaryHtml = `
                    <div class="row g-2 mb-3">
                        <div class="col-6 col-md-3">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-body p-2 text-center">
                                    <div class="text-muted small">Total Entries</div>
                                    <div class="fw-bold fs-5">${parseInt(s.total || 0)}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 shadow-sm h-100 border-start border-warning border-3">
                                <div class="card-body p-2 text-center">
                                    <div class="text-muted small">Drafts</div>
                                    <div class="fw-bold fs-5 text-warning">${parseInt(s.drafts || 0)}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 shadow-sm h-100 border-start border-success border-3">
                                <div class="card-body p-2 text-center">
                                    <div class="text-muted small">Posted</div>
                                    <div class="fw-bold fs-5 text-success">${parseInt(s.posted || 0)}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 shadow-sm h-100 border-start border-secondary border-3">
                                <div class="card-body p-2 text-center">
                                    <div class="text-muted small">Reversed</div>
                                    <div class="fw-bold fs-5 text-secondary">${parseInt(s.reversed || 0)}</div>
                                </div>
                            </div>
                        </div>
                    </div>`;

                // Toolbar
                const _jeMonths = ['','Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
                const _jeMonthOpts = _jeMonths.map((m,i) => `<option value="${i||''}" ${(st.filterMonth===''?'':parseInt(st.filterMonth))===( i||'') ?'selected':''}>${m||'All Months'}</option>`).join('');
                const _curYr = new Date().getFullYear();
                let _jeYearOpts = `<option value="" ${st.filterYear===''?'selected':''}>All Years</option>`;
                // @ts-ignore
                for (let y = _curYr; y >= 2018; y--) _jeYearOpts += `<option value="${y}" ${st.filterYear==y?'selected':''}>${y}</option>`;

                const toolbarHtml = `
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                        ${canEdit ? `<button class="btn btn-sm btn-primary" onclick="App._openJournalEntryModal()"><i class="bi bi-plus-lg me-1"></i>New Entry</button>` : ''}
                        <div class="input-group input-group-sm" style="max-width:220px">
                            <span class="input-group-text"><i class="bi bi-search"></i></span>
                            <input type="text" class="form-control" placeholder="Search..." value="${sanitizeHTML(st.filterText)}" oninput="App.journalEntriesState.filterText=this.value; App.renderJournalEntriesPage(document.getElementById('main-content'))">
                        </div>
                        <select class="form-select form-select-sm" style="max-width:130px" onchange="App.journalEntriesState.filterStatus=this.value; App.renderJournalEntriesPage(document.getElementById('main-content'))">
                            <option value="all" ${st.filterStatus==='all'?'selected':''}>All Status</option>
                            <option value="draft" ${st.filterStatus==='draft'?'selected':''}>Draft</option>
                            <option value="posted" ${st.filterStatus==='posted'?'selected':''}>Posted</option>
                            <option value="reversed" ${st.filterStatus==='reversed'?'selected':''}>Reversed</option>
                        </select>
                        <select class="form-select form-select-sm" style="max-width:130px" onchange="App.journalEntriesState.filterType=this.value; App.renderJournalEntriesPage(document.getElementById('main-content'))">
                            <option value="all" ${st.filterType==='all'?'selected':''}>All Types</option>
                            <option value="standard" ${st.filterType==='standard'?'selected':''}>Standard</option>
                            <option value="adjusting" ${st.filterType==='adjusting'?'selected':''}>Adjusting</option>
                            <option value="auto" ${st.filterType==='auto'?'selected':''}>Auto</option>
                            <option value="reversing" ${st.filterType==='reversing'?'selected':''}>Reversing</option>
                        </select>
                        <select class="form-select form-select-sm" style="max-width:120px" title="Filter by month" onchange="App._jeSetMonthYear(this.value, App.journalEntriesState.filterYear)">${_jeMonthOpts}</select>
                        <select class="form-select form-select-sm" style="max-width:100px" title="Filter by year" onchange="App._jeSetMonthYear(App.journalEntriesState.filterMonth, this.value)">${_jeYearOpts}</select>
                        <input type="date" class="form-control form-control-sm" style="max-width:140px" value="${st.filterDateFrom}" title="From date" onchange="App.journalEntriesState.filterMonth=''; App.journalEntriesState.filterYear=''; App.journalEntriesState.filterDateFrom=this.value; App.renderJournalEntriesPage(document.getElementById('main-content'))">
                        <input type="date" class="form-control form-control-sm" style="max-width:140px" value="${st.filterDateTo}" title="To date" onchange="App.journalEntriesState.filterMonth=''; App.journalEntriesState.filterYear=''; App.journalEntriesState.filterDateTo=this.value; App.renderJournalEntriesPage(document.getElementById('main-content'))">
                    </div>`;

                // Table rows
                let rows = '';
                if (st.allData.length === 0) {
                    rows = `<tr><td colspan="7" class="text-center text-muted py-4">No journal entries found</td></tr>`;
                } else {
                    // Pagination
                    const start = (st.currentPage - 1) * st.rowsPerPage;
                    const pageData = st.allData.slice(start, start + st.rowsPerPage);
                    
                    for (const e of pageData) {
                        const amount = formatMoney(e.total_debit);
                        const actions = [];
                        actions.push(`<button class="btn btn-sm btn-outline-primary py-0 px-1" onclick="App._viewJournalEntry(${e.id})" title="View"><i class="bi bi-eye"></i></button>`);
                        if (canEdit && e.status === 'draft') {
                            actions.push(`<button class="btn btn-sm btn-outline-success py-0 px-1" onclick="App._openJournalEntryModal(${e.id})" title="Edit"><i class="bi bi-pencil"></i></button>`);
                            actions.push(`<button class="btn btn-sm btn-outline-info py-0 px-1" onclick="App._postJournalEntry(${e.id}, '${sanitizeHTML(e.entry_no)}')" title="Post"><i class="bi bi-check2-circle"></i></button>`);
                        } else if (canEdit && this.user?.role === 'superadmin' && e.status === 'posted' && !e.reversed_by_id) {
                            actions.push(`<button class="btn btn-sm btn-outline-secondary py-0 px-1" onclick="App._openJournalEntryModal(${e.id})" title="Edit Description/Notes (Superadmin)"><i class="bi bi-pencil"></i></button>`);
                        }
                        if (canEdit && e.status === 'posted' && !e.reversed_by_id) {
                            actions.push(`<button class="btn btn-sm btn-outline-warning py-0 px-1" onclick="App._reverseJournalEntry(${e.id}, '${sanitizeHTML(e.entry_no)}')" title="Reverse"><i class="bi bi-arrow-counterclockwise"></i></button>`);
                        }
                        if (canDelete && (e.status === 'draft' && e.source_type === 'manual') || (canDelete && this.user?.role === 'superadmin')) {
                            actions.push(`<button class="btn btn-sm btn-outline-danger py-0 px-1" onclick="App._deleteJournalEntry(${e.id}, '${sanitizeHTML(e.entry_no)}')" title="Delete"><i class="bi bi-trash"></i></button>`);
                        }

                        rows += `<tr style="cursor:pointer" ondblclick="App._viewJournalEntry(${e.id})">
                            <td class="small fw-semibold">${sanitizeHTML(e.entry_no)}</td>
                            <td class="small">${sanitizeHTML(e.entry_date)}</td>
                            <td class="small text-truncate" style="max-width:250px" title="${sanitizeHTML(e.description)}">${sanitizeHTML(e.description)}</td>
                            <td class="small">${sanitizeHTML(e.reference || '-')}</td>
                            <td class="small text-end fw-semibold">${amount}</td>
                            <td class="small">${statusBadge(e.status)} ${typeBadge(e.entry_type)}</td>
                            <td class="small text-nowrap">${actions.join(' ')}</td>
                        </tr>`;
                    }
                }

                // Pagination controls
                const totalPages = Math.ceil(st.allData.length / st.rowsPerPage) || 1;
                let paginationHtml = '';
                if (totalPages > 1) {
                    paginationHtml = `<div class="d-flex justify-content-between align-items-center mt-2 px-1">
                        <small class="text-muted">Showing ${((st.currentPage-1)*st.rowsPerPage)+1}-${Math.min(st.currentPage*st.rowsPerPage, st.allData.length)} of ${st.allData.length}</small>
                        <nav><ul class="pagination pagination-sm mb-0">
                            <li class="page-item ${st.currentPage<=1?'disabled':''}"><a class="page-link" href="#" onclick="App.journalEntriesState.currentPage--;App._renderJournalEntriesContent(document.getElementById('main-content'));return false">&laquo;</a></li>
                            <li class="page-item disabled"><span class="page-link">${st.currentPage}/${totalPages}</span></li>
                            <li class="page-item ${st.currentPage>=totalPages?'disabled':''}"><a class="page-link" href="#" onclick="App.journalEntriesState.currentPage++;App._renderJournalEntriesContent(document.getElementById('main-content'));return false">&raquo;</a></li>
                        </ul></nav>
                    </div>`;
                }

                container.innerHTML = `
                    <div class="p-3">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="mb-0"><i class="bi bi-pencil-square me-2"></i>Journal Entries</h5>
                            <a href="resources/accounting-guide.html#journal" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                        </div>
                        <div class="alert alert-light border py-2 px-3 mb-3 d-flex align-items-start gap-2" style="font-size:0.82rem">
                            <i class="bi bi-info-circle text-primary mt-1"></i>
                            <div>Journal entries record financial transactions using <strong>double-entry bookkeeping</strong> — every entry must have equal debits and credits. Entries start as <span class="badge bg-warning text-dark">Draft</span> and become permanent once <span class="badge bg-success">Posted</span>. <strong>Auto</strong> entries are created automatically when payments or expenses are recorded. Posted entries cannot be edited — use <strong>Reverse</strong> to correct mistakes.</div>
                        </div>
                        ${summaryHtml}
                        ${toolbarHtml}
                        <div class="card shadow-sm border-0">
                            <div class="table-responsive" style="max-height:550px;overflow-y:auto">
                                <table class="table table-sm table-hover mb-0">
                                    <thead class="table-light sticky-top">
                                        <tr>
                                            <th scope="col" style="width:110px">Entry #</th>
                                            <th scope="col" style="width:100px">Date</th>
                                            <th scope="col">Description</th>
                                            <th scope="col" style="width:100px">Reference</th>
                                            <th scope="col" style="width:110px" class="text-end">Amount</th>
                                            <th scope="col" style="width:140px">Status</th>
                                            <th scope="col" style="width:130px">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>${rows}</tbody>
                                </table>
                            </div>
                            ${paginationHtml}
                        </div>
                    </div>`;
            };

App._jeSetMonthYear = function (month, year) {
                const st = this.journalEntriesState;
                st.filterMonth = month === '' || month === undefined ? '' : String(month);
                st.filterYear = year === '' || year === undefined ? '' : String(year);
                if (st.filterYear !== '') {
                    const y = parseInt(st.filterYear);
                    if (st.filterMonth !== '') {
                        const m = parseInt(st.filterMonth);
                        st.filterDateFrom = `${y}-${String(m).padStart(2,'0')}-01`;
                        const lastDay = new Date(y, m, 0).getDate();
                        st.filterDateTo = `${y}-${String(m).padStart(2,'0')}-${String(lastDay).padStart(2,'0')}`;
                    } else {
                        st.filterDateFrom = `${y}-01-01`;
                        st.filterDateTo = `${y}-12-31`;
                    }
                } else if (st.filterMonth !== '') {
                    // Month only, no year — use current year
                    const y = new Date().getFullYear();
                    const m = parseInt(st.filterMonth);
                    st.filterDateFrom = `${y}-${String(m).padStart(2,'0')}-01`;
                    const lastDay = new Date(y, m, 0).getDate();
                    st.filterDateTo = `${y}-${String(m).padStart(2,'0')}-${String(lastDay).padStart(2,'0')}`;
                } else {
                    st.filterDateFrom = '';
                    st.filterDateTo = '';
                }
                st.currentPage = 1;
                this.renderJournalEntriesPage(document.getElementById('main-content'));
            };

App._viewJournalEntry = async function (id) {
                try {
                    const res = await this.api('get_journal_entry_detail', { id });
                    if (res?.status !== 'success') {
                        this.showErrorModal(res?.message || 'Failed to load entry');
                        return;
                    }

                    const e = res.data;
                    const formatMoney = (v) => {
                        const num = parseFloat(v) || 0;
                        return '₱' + num.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    };

                    const statusMap = { draft: 'warning', posted: 'success', reversed: 'secondary' };

                    let totalDr = 0, totalCr = 0;
                    let linesHtml = '';
                    for (const l of (e.lines || [])) {
                        const dr = parseFloat(l.debit) || 0;
                        const cr = parseFloat(l.credit) || 0;
                        totalDr += dr;
                        totalCr += cr;
                        linesHtml += `<tr>
                            <td class="small">${sanitizeHTML(l.account_code)} - ${sanitizeHTML(l.account_name)}</td>
                            <td class="small">${sanitizeHTML(l.description || '')}</td>
                            <td class="small text-end ${dr>0?'text-success fw-semibold':''}">${dr > 0 ? formatMoney(dr) : ''}</td>
                            <td class="small text-end ${cr>0?'text-danger fw-semibold':''}">${cr > 0 ? formatMoney(cr) : ''}</td>
                        </tr>`;
                    }

                    const balanced = Math.abs(totalDr - totalCr) < 0.005;

                    const html = `
                        <div class="modal fade" id="jeViewModal" tabindex="-1">
                            <div class="modal-dialog modal-lg">
                                <div class="modal-content">
                                    <div class="modal-header py-2">
                                        <h6 class="modal-title"><i class="bi bi-pencil-square me-1"></i>${sanitizeHTML(e.entry_no)}</h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body p-3">
                                        <div class="row g-2 mb-3">
                                            <div class="col-md-3"><small class="text-muted d-block">Date</small><strong>${sanitizeHTML(e.entry_date)}</strong></div>
                                            <div class="col-md-3"><small class="text-muted d-block">Status</small><span class="badge bg-${statusMap[e.status] || 'light'}">${sanitizeHTML(e.status)}</span></div>
                                            <div class="col-md-3"><small class="text-muted d-block">Type</small>${sanitizeHTML(e.entry_type)}</div>
                                            <div class="col-md-3"><small class="text-muted d-block">Reference</small>${sanitizeHTML(e.reference || '-')}</div>
                                        </div>
                                        <div class="mb-3"><small class="text-muted d-block">Description</small>${sanitizeHTML(e.description)}</div>
                                        ${e.notes ? `<div class="mb-3"><small class="text-muted d-block">Notes</small>${sanitizeHTML(e.notes)}</div>` : ''}
                                        ${e.reversing_entry ? `<div class="mb-3 alert alert-warning py-1 px-2 small">Reversed by <strong>${sanitizeHTML(e.reversing_entry.entry_no)}</strong></div>` : ''}
                                        <table class="table table-sm table-bordered mb-0">
                                            <thead class="table-light">
                                                <tr><th scope="col">Account</th><th scope="col">Memo</th><th scope="col" class="text-end" style="width:120px">Debit</th><th scope="col" class="text-end" style="width:120px">Credit</th></tr>
                                            </thead>
                                            <tbody>
                                                ${linesHtml}
                                            </tbody>
                                            <tfoot class="table-light">
                                                <tr class="fw-bold">
                                                    <td colspan="2" class="text-end">Totals</td>
                                                    <td class="text-end">${formatMoney(totalDr)}</td>
                                                    <td class="text-end">${formatMoney(totalCr)}</td>
                                                </tr>
                                                <tr>
                                                    <td colspan="4" class="text-center small ${balanced ? 'text-success' : 'text-danger'}">${balanced ? '✅ Balanced' : '❌ UNBALANCED — difference: ' + formatMoney(Math.abs(totalDr - totalCr))}</td>
                                                </tr>
                                            </tfoot>
                                        </table>
                                        <div class="d-flex justify-content-between mt-2 small text-muted">
                                            <span>Created by: ${sanitizeHTML(e.created_by_name || 'Unknown')} on ${sanitizeHTML(e.created_at || '')}</span>
                                            ${e.posted_by_name ? `<span>Posted by: ${sanitizeHTML(e.posted_by_name)} on ${sanitizeHTML(e.posted_at || '')}</span>` : ''}
                                        </div>
                                    </div>
                                    <div class="modal-footer py-2">
                                        <button class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
                                    </div>
                                </div>
                            </div>
                        </div>`;

                    // Remove old modal if exists
                    document.getElementById('jeViewModal')?.remove();
                    document.body.insertAdjacentHTML('beforeend', html);
                    const modal = new bootstrap.Modal(document.getElementById('jeViewModal'));
                    modal.show();
                    document.getElementById('jeViewModal').addEventListener('hidden.bs.modal', () => {
                        document.getElementById('jeViewModal')?.remove();
                    });
                } catch (e) {
                    this.showErrorModal('Error loading entry: ' + e.message);
                }
            };

App._openJournalEntryModal = async function (id = null) {
                // Load COA accounts for dropdown
                let accounts = [];
                try {
                    const coaRes = await this.api('get_chart_of_accounts');
                    if (coaRes?.status === 'success') {
                        accounts = (coaRes.data.accounts || []).filter(a => a.is_active && !a.is_header);
                    }
                } catch(e) { /* fallback to empty */ }

                let entry = null;
                if (id) {
                    try {
                        const detRes = await this.api('get_journal_entry_detail', { id });
                        if (detRes?.status === 'success') entry = detRes.data;
                    } catch(e) { /* will create new */ }
                }

                const isEdit = !!entry;
                // Superadmin description-only mode: editing a posted/auto entry
                const isDescOnly = isEdit && entry.status !== 'draft';
                const lines = isEdit && entry.lines?.length ? entry.lines : [
                    { account_id: '', debit: '', credit: '', description: '' },
                    { account_id: '', debit: '', credit: '', description: '' }
                ];

                const accountOptions = accounts.map(a => `<option value="${a.id}">${sanitizeHTML(a.code)} - ${sanitizeHTML(a.name)}</option>`).join('');

                const buildLineRow = (l, idx) => `
                    <tr data-line-idx="${idx}">
                        <td style="width:35%"><select class="form-select form-select-sm je-line-account" name="lines[${idx}][account_id]" required ${isDescOnly ? 'disabled' : ''}>
                            <option value="">Select account...</option>${accountOptions}
                        </select></td>
                        <td><input type="text" class="form-control form-control-sm" name="lines[${idx}][description]" value="${sanitizeHTML(l.description || '')}" placeholder="Memo" ${isDescOnly ? 'disabled' : ''}></td>
                        <td style="width:130px"><input type="number" class="form-control form-control-sm text-end je-line-debit" name="lines[${idx}][debit]" value="${parseFloat(l.debit) || ''}" step="0.01" min="0" placeholder="0.00" oninput="App._jeLineAmountChanged(this, 'debit')" ${isDescOnly ? 'disabled' : ''}></td>
                        <td style="width:130px"><input type="number" class="form-control form-control-sm text-end je-line-credit" name="lines[${idx}][credit]" value="${parseFloat(l.credit) || ''}" step="0.01" min="0" placeholder="0.00" oninput="App._jeLineAmountChanged(this, 'credit')" ${isDescOnly ? 'disabled' : ''}></td>
                        <td style="width:40px">${isDescOnly ? '' : `<button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="App._jeRemoveLine(this)" title="Remove"><i class="bi bi-x"></i></button>`}</td>
                    </tr>`;

                const linesHtml = lines.map((l, i) => buildLineRow(l, i)).join('');

                const html = `
                    <div class="modal fade" id="jeEditModal" tabindex="-1">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header py-2">
                                    <h6 class="modal-title"><i class="bi bi-pencil-square me-1"></i>${isEdit ? 'Edit' : 'New'} Journal Entry ${isEdit ? '— ' + sanitizeHTML(entry.entry_no) : ''}</h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body p-3">
                                    ${isDescOnly ? `<div class="alert alert-warning py-2 px-3 mb-3 small"><i class="bi bi-shield-lock me-1"></i><strong>Superadmin override:</strong> Only description, notes, and reference can be modified for posted entries. Amounts and accounts are locked.</div>` : ''}
                                    <form id="jeForm" novalidate>
                                        <input type="hidden" name="id" value="${isEdit ? entry.id : ''}">
                                        <div class="row g-2 mb-3">
                                            <div class="col-md-4">
                                                <label class="form-label small mb-1">Date <span class="text-danger">*</span></label>
                                                <input type="date" class="form-control form-control-sm" name="entry_date" value="${isEdit ? entry.entry_date : new Date().toISOString().split('T')[0]}" required ${isDescOnly ? 'disabled' : ''}>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label small mb-1">Type</label>
                                                <select class="form-select form-select-sm" name="entry_type" ${isDescOnly ? 'disabled' : ''}>
                                                    <option value="standard" ${(!isEdit || entry.entry_type==='standard')?'selected':''}>Standard</option>
                                                    <option value="adjusting" ${(isEdit && entry.entry_type==='adjusting')?'selected':''}>Adjusting</option>
                                                    <option value="closing" ${(isEdit && entry.entry_type==='closing')?'selected':''}>Closing</option>
                                                </select>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label small mb-1">Reference</label>
                                                <input type="text" class="form-control form-control-sm" name="reference" value="${sanitizeHTML(isEdit ? (entry.reference || '') : '')}" placeholder="OR#, Doc#, etc.">
                                            </div>
                                        </div>
                                        <div class="row g-2 mb-3">
                                            <div class="col-md-6">
                                                <label class="form-label small mb-1">Description <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control form-control-sm" name="description" value="${sanitizeHTML(isEdit ? entry.description : '')}" required placeholder="What is this entry for?">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label small mb-1">Notes</label>
                                                <input type="text" class="form-control form-control-sm" name="notes" value="${sanitizeHTML(isEdit ? (entry.notes || '') : '')}" placeholder="Optional notes">
                                            </div>
                                        </div>

                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <strong class="small">Journal Lines</strong>
                                            ${isDescOnly ? '' : `<button type="button" class="btn btn-sm btn-outline-primary py-0" onclick="App._jeAddLine()"><i class="bi bi-plus me-1"></i>Add Line</button>`}
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-sm table-bordered mb-0" id="jeLinesTable">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th scope="col">Account</th>
                                                        <th scope="col">Memo</th>
                                                        <th scope="col" class="text-end" style="width:130px">Debit</th>
                                                        <th scope="col" class="text-end" style="width:130px">Credit</th>
                                                        <th scope="col" style="width:40px"></th>
                                                    </tr>
                                                </thead>
                                                <tbody id="jeLinesBody">${linesHtml}</tbody>
                                                <tfoot class="table-light">
                                                    <tr class="fw-bold">
                                                        <td colspan="2" class="text-end">Totals</td>
                                                        <td class="text-end" id="jeTotalDebit">₱0.00</td>
                                                        <td class="text-end" id="jeTotalCredit">₱0.00</td>
                                                        <td></td>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="5" class="text-center small" id="jeBalanceStatus">Enter amounts...</td>
                                                    </tr>
                                                </tfoot>
                                            </table>
                                        </div>
                                    </form>
                                </div>
                                <div class="modal-footer py-2">
                                    <button class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    ${isDescOnly
                                        ? `<button class="btn btn-sm btn-primary" onclick="App._saveJournalEntry(false)"><i class="bi bi-save me-1"></i>Save Changes</button>`
                                        : `<button class="btn btn-sm btn-primary" onclick="App._saveJournalEntry(false)"><i class="bi bi-save me-1"></i>Save as Draft</button>
                                           <button class="btn btn-sm btn-success" id="jePostBtn" onclick="App._saveJournalEntry(true)" disabled><i class="bi bi-check2-circle me-1"></i>Save & Post</button>`
                                    }
                                </div>
                            </div>
                        </div>
                    </div>`;

                document.getElementById('jeEditModal')?.remove();
                document.body.insertAdjacentHTML('beforeend', html);

                // Set selected account values
                const modal = document.getElementById('jeEditModal');
                if (isEdit && entry.lines) {
                    entry.lines.forEach((l, i) => {
                        const sel = modal.querySelector(`select[name="lines[${i}][account_id]"]`);
                        // @ts-ignore
                        if (sel) sel.value = l.account_id;
                    });
                }

                const bsModal = new bootstrap.Modal(modal);
                bsModal.show();
                modal.addEventListener('hidden.bs.modal', () => modal.remove());

                // Initial balance calc
                this._jeRecalcBalance();
            };

App._jeLineAmountChanged = function (input, side) {
                // Clear opposite side if this side has a value
                const row = input.closest('tr');
                if (!row) return;
                const val = parseFloat(input.value) || 0;
                if (val > 0) {
                    const opposite = side === 'debit' ? row.querySelector('.je-line-credit') : row.querySelector('.je-line-debit');
                    if (opposite) opposite.value = '';
                }
                this._jeRecalcBalance();
            };

App._jeRecalcBalance = function () {
                const tbody = document.getElementById('jeLinesBody');
                if (!tbody) return;

                let totalDebit = 0, totalCredit = 0;
                tbody.querySelectorAll('tr').forEach(row => {
                    // @ts-ignore
                    totalDebit += parseFloat(row.querySelector('.je-line-debit')?.value) || 0;
                    // @ts-ignore
                    totalCredit += parseFloat(row.querySelector('.je-line-credit')?.value) || 0;
                });

                const fmt = (v) => '₱' + v.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                document.getElementById('jeTotalDebit').textContent = fmt(totalDebit);
                document.getElementById('jeTotalCredit').textContent = fmt(totalCredit);

                const diff = Math.abs(totalDebit - totalCredit);
                const balanced = diff < 0.005 && (totalDebit > 0 || totalCredit > 0);
                const statusEl = document.getElementById('jeBalanceStatus');
                const postBtn = document.getElementById('jePostBtn');

                if (totalDebit === 0 && totalCredit === 0) {
                    statusEl.innerHTML = '<span class="text-muted">Enter amounts...</span>';
                    // @ts-ignore
                    if (postBtn) postBtn.disabled = true;
                } else if (balanced) {
                    statusEl.innerHTML = '<span class="text-success">✅ Balanced</span>';
                    // @ts-ignore
                    if (postBtn) postBtn.disabled = false;
                } else {
                    statusEl.innerHTML = `<span class="text-danger">❌ Difference: ${fmt(diff)}</span>`;
                    // @ts-ignore
                    if (postBtn) postBtn.disabled = true;
                }
            };

App._jeAddLine = function () {
                const tbody = document.getElementById('jeLinesBody');
                if (!tbody) return;
                const idx = tbody.querySelectorAll('tr').length;

                // Build account options from existing first select
                const firstSelect = tbody.querySelector('.je-line-account');
                const optHtml = firstSelect ? firstSelect.innerHTML : '<option value="">Select account...</option>';

                const rowHtml = `
                    <tr data-line-idx="${idx}">
                        <td style="width:35%"><select class="form-select form-select-sm je-line-account" name="lines[${idx}][account_id]" required>${optHtml}</select></td>
                        <td><input type="text" class="form-control form-control-sm" name="lines[${idx}][description]" placeholder="Memo"></td>
                        <td style="width:130px"><input type="number" class="form-control form-control-sm text-end je-line-debit" name="lines[${idx}][debit]" step="0.01" min="0" placeholder="0.00" oninput="App._jeLineAmountChanged(this, 'debit')"></td>
                        <td style="width:130px"><input type="number" class="form-control form-control-sm text-end je-line-credit" name="lines[${idx}][credit]" step="0.01" min="0" placeholder="0.00" oninput="App._jeLineAmountChanged(this, 'credit')"></td>
                        <td style="width:40px"><button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="App._jeRemoveLine(this)" title="Remove"><i class="bi bi-x"></i></button></td>
                    </tr>`;
                tbody.insertAdjacentHTML('beforeend', rowHtml);
            };

App._jeRemoveLine = function (btn) {
                const tbody = document.getElementById('jeLinesBody');
                if (!tbody) return;
                if (tbody.querySelectorAll('tr').length <= 2) {
                    this.showToast('Minimum 2 lines required', 'warning');
                    return;
                }
                btn.closest('tr').remove();
                this._jeRecalcBalance();
            };

App._saveJournalEntry = async function (andPost = false) {
                const form = document.getElementById('jeForm');
                // @ts-ignore
                if (!form || !form.checkValidity()) { form?.reportValidity(); return; }

                // Gather lines from DOM
                const tbody = document.getElementById('jeLinesBody');
                const lines = [];
                let hasError = false;
                // @ts-ignore
                tbody.querySelectorAll('tr').forEach(async (row, i) => {
                    // @ts-ignore
                    const account_id = row.querySelector('.je-line-account')?.value;
                    // @ts-ignore
                    const debit = row.querySelector('.je-line-debit')?.value || '0';
                    // @ts-ignore
                    const credit = row.querySelector('.je-line-credit')?.value || '0';
                    // @ts-ignore
                    const description = row.querySelector('input[placeholder="Memo"]')?.value || '';

                    if (!account_id) {
                        hasError = true;
                        row.querySelector('.je-line-account')?.classList.add('is-invalid');
                    }
                    lines.push({ account_id, debit, credit, description });
                });

                if (hasError) {
                    this.showToast('Please select an account for all lines', 'warning');
                    return;
                }

                // @ts-ignore
                const fd = new FormData(form);
                const data = {
                    id: fd.get('id') || '',
                    entry_date: fd.get('entry_date'),
                    description: fd.get('description'),
                    reference: fd.get('reference'),
                    entry_type: fd.get('entry_type'),
                    notes: fd.get('notes'),
                    lines: lines
                };

                try {
                    const res = await this.api('save_journal_entry', data, 'POST');
                    if (res?.status === 'success') {
                        const entryId = res.data.id;

                        if (andPost && entryId) {
                            const postRes = await this.api('post_journal_entry', { id: entryId }, 'POST');
                            if (postRes?.status === 'success') {
                                this.showToast('Journal entry saved and posted', 'success');
                            } else {
                                this.showToast('Saved as draft. Post failed: ' + (postRes?.message || 'Unknown error'), 'warning');
                            }
                        } else {
                            this.showToast('Journal entry saved as draft', 'success');
                        }

                        bootstrap.Modal.getInstance(document.getElementById('jeEditModal'))?.hide();
                        await this.renderJournalEntriesPage(document.getElementById('main-content'));
                    } else {
                        this.showErrorModal(res?.message || 'Failed to save journal entry');
                    }
                } catch (e) {
                    this.showErrorModal('Error saving journal entry: ' + e.message);
                }
            };

App._postJournalEntry = async function (id, entryNo) {
                if (!await App.notify.confirm(`Post journal entry ${entryNo}?\n\nPosted entries become immutable and affect account balances.`)) return;

                try {
                    const res = await this.api('post_journal_entry', { id }, 'POST');
                    if (res?.status === 'success') {
                        this.showToast('Journal entry posted', 'success');
                        await this.renderJournalEntriesPage(document.getElementById('main-content'));
                    } else {
                        this.showErrorModal(res?.message || 'Failed to post entry');
                    }
                } catch (e) {
                    this.showErrorModal('Error posting entry: ' + e.message);
                }
            };

App._reverseJournalEntry = async function (id, entryNo) {
                if (!await App.notify.confirm(`Reverse journal entry ${entryNo}?\n\nThis will create a new reversing entry that cancels the original.`)) return;

                try {
                    const res = await this.api('reverse_journal_entry', { id, reversal_date: new Date().toISOString().split('T')[0] }, 'POST');
                    if (res?.status === 'success') {
                        this.showToast(`Entry reversed. New entry: ${res.data?.entry_no || ''}`, 'success');
                        await this.renderJournalEntriesPage(document.getElementById('main-content'));
                    } else {
                        this.showErrorModal(res?.message || 'Failed to reverse entry');
                    }
                } catch (e) {
                    this.showErrorModal('Error reversing entry: ' + e.message);
                }
            };

App._deleteJournalEntry = async function (id, entryNo) {
                if (!await App.notify.confirm(`Delete draft entry ${entryNo}?\n\nThis cannot be undone.`)) return;

                try {
                    const res = await this.api('delete_journal_entry', { id }, 'POST');
                    if (res?.status === 'success') {
                        this.showToast('Journal entry deleted', 'success');
                        await this.renderJournalEntriesPage(document.getElementById('main-content'));
                    } else {
                        this.showErrorModal(res?.message || 'Failed to delete entry');
                    }
                } catch (e) {
                    this.showErrorModal('Error deleting entry: ' + e.message);
                }
            };

App.renderFundTransfersPage = async function (container) {
                if (!this.isModuleEnabled('fund_transfers')) return this.renderModuleDisabled(container, 'fund_transfers');
                if (!this.hasAccess('fund_transfers')) {
                    container.innerHTML = this.renderAccessDenied();
                    return;
                }

                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const res = await this.api('get_fund_transfers');
                    const st = this.fundTransfersState;
                    if (res?.status === 'success') {
                        st.allData = res.data || [];
                        st.summary = res.summary || {};
                    }

                    const canEdit = this.hasAccess('fund_transfers_edit');
                    const summary = st.summary || {};
                    const totalCount = summary.total_count || 0;
                    const totalAmt = parseFloat(summary.total_amount || 0);

                    // Filter
                    let filtered = st.allData;
                    if (st.filterText) {
                        const q = st.filterText.toLowerCase();
                        filtered = filtered.filter(r =>
                            (r.entry_no || '').toLowerCase().includes(q) ||
                            (r.description || '').toLowerCase().includes(q) ||
                            (r.from_name || '').toLowerCase().includes(q) ||
                            (r.to_name || '').toLowerCase().includes(q) ||
                            (r.reference || '').toLowerCase().includes(q)
                        );
                    }

                    // Sort
                    const sortKey = st.sortBy;
                    const sortMul = st.sortDir === 'asc' ? 1 : -1;
                    filtered.sort((a, b) => {
                        let va = a[sortKey] ?? '', vb = b[sortKey] ?? '';
                        if (sortKey === 'amount') { va = parseFloat(va) || 0; vb = parseFloat(vb) || 0; }
                        if (va < vb) return -1 * sortMul;
                        if (va > vb) return 1 * sortMul;
                        return 0;
                    });

                    // Paginate
                    const totalPages = Math.ceil(filtered.length / st.rowsPerPage) || 1;
                    if (st.currentPage > totalPages) st.currentPage = totalPages;
                    const start = (st.currentPage - 1) * st.rowsPerPage;
                    const page = filtered.slice(start, start + st.rowsPerPage);

                    const sortIcon = (col) => {
                        if (st.sortBy !== col) return '';
                        return st.sortDir === 'asc' ? ' <i class="bi bi-caret-up-fill small"></i>' : ' <i class="bi bi-caret-down-fill small"></i>';
                    };

                    container.innerHTML = `
                        <div class="alert alert-light border py-2 px-3 mb-3 d-flex align-items-start gap-2" style="font-size:0.82rem">
                            <i class="bi bi-info-circle text-primary mt-1"></i>
                            <div><strong>Fund Transfers</strong> move money between accounts (e.g., Operating → Reserve Fund). Each transfer auto-creates a posted journal entry: <strong>DR</strong> target account / <strong>CR</strong> source account. <a href="resources/accounting-guide.html#transfers" target="_blank" rel="noopener" class="text-decoration-none">View full guide <i class="bi bi-box-arrow-up-right" style="font-size:0.7rem"></i></a></div>
                        </div>
                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <strong><i class="bi bi-arrow-left-right me-1"></i>Fund Transfers</strong>
                                <div class="d-flex gap-2 align-items-center flex-wrap">
                                    <input type="text" class="form-control form-control-sm" placeholder="Search..." value="${sanitizeHTML(st.filterText)}" id="ftFilterText" style="width:200px">
                                    ${canEdit ? '<button class="btn btn-sm btn-success" id="btnNewTransfer"><i class="bi bi-plus-lg me-1"></i>New Transfer</button>' : ''}
                                </div>
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2 mb-3">
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:120px">
                                            <div class="text-muted small">Total Transfers</div>
                                            <div class="fw-bold">${totalCount}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:160px">
                                            <div class="text-muted small">Total Amount</div>
                                            <div class="fw-bold text-success">₱${totalAmt.toLocaleString('en-PH', {minimumFractionDigits: 2})}</div>
                                        </div>
                                    </div>
                                </div>
                                ${filtered.length === 0 ? '<div class="text-muted text-center py-4"><i class="bi bi-inbox fs-1 d-block mb-2"></i>No fund transfers found.</div>' : `
                                <div class="table-responsive" style="max-height:500px;overflow-y:auto">
                                    <table class="table table-sm table-hover mb-0">
                                        <thead class="table-light sticky-top">
                                            <tr>
                                                <th scope="col" role="button" class="ft-sort" data-col="entry_date">Date${sortIcon('entry_date')}</th>
                                                <th scope="col" role="button" class="ft-sort" data-col="entry_no">Entry #${sortIcon('entry_no')}</th>
                                                <th scope="col" role="button" class="ft-sort" data-col="from_name">From${sortIcon('from_name')}</th>
                                                <th scope="col" role="button" class="ft-sort" data-col="to_name">To${sortIcon('to_name')}</th>
                                                <th scope="col" role="button" class="ft-sort text-end" data-col="amount">Amount${sortIcon('amount')}</th>
                                                <th scope="col">Description</th>
                                                <th scope="col">Reference</th>
                                                <th scope="col">Status</th>
                                                <th scope="col">By</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            ${page.map(r => {
                                                const statusBadge = r.status === 'posted' ? '<span class="badge bg-success">Posted</span>'
                                                    : r.status === 'reversed' ? '<span class="badge bg-warning text-dark">Reversed</span>'
                                                    : `<span class="badge bg-secondary">${sanitizeHTML(r.status)}</span>`;
                                                // Truncate long description
                                                const descShort = (r.description || '').length > 60 ? (r.description.substring(0, 57) + '...') : (r.description || '');
                                                return `<tr>
                                                    <td class="text-nowrap">${sanitizeHTML(r.entry_date)}</td>
                                                    <td><code>${sanitizeHTML(r.entry_no)}</code></td>
                                                    <td>${sanitizeHTML(r.from_code || '')} ${sanitizeHTML(r.from_name || '')}</td>
                                                    <td>${sanitizeHTML(r.to_code || '')} ${sanitizeHTML(r.to_name || '')}</td>
                                                    <td class="text-end fw-bold">₱${parseFloat(r.amount || 0).toLocaleString('en-PH', {minimumFractionDigits: 2})}</td>
                                                    <td title="${sanitizeHTML(r.description || '')}">${sanitizeHTML(descShort)}</td>
                                                    <td>${sanitizeHTML(r.reference || '-')}</td>
                                                    <td>${statusBadge}</td>
                                                    <td>${sanitizeHTML(r.created_by_name || '')}</td>
                                                </tr>`;
                                            }).join('')}
                                        </tbody>
                                    </table>
                                </div>
                                ${totalPages > 1 ? `
                                <div class="d-flex justify-content-between align-items-center mt-2">
                                    <small class="text-muted">Showing ${start + 1}–${Math.min(start + st.rowsPerPage, filtered.length)} of ${filtered.length}</small>
                                    <nav><ul class="pagination pagination-sm mb-0">
                                        <li class="page-item ${st.currentPage <= 1 ? 'disabled' : ''}"><a class="page-link ft-page" data-page="${st.currentPage - 1}" href="#">‹</a></li>
                                        ${Array.from({length: Math.min(totalPages, 7)}, (_, i) => {
                                            let p = i + 1;
                                            if (totalPages > 7) {
                                                if (st.currentPage <= 4) p = i + 1;
                                                else if (st.currentPage >= totalPages - 3) p = totalPages - 6 + i;
                                                else p = st.currentPage - 3 + i;
                                            }
                                            return `<li class="page-item ${p === st.currentPage ? 'active' : ''}"><a class="page-link ft-page" data-page="${p}" href="#">${p}</a></li>`;
                                        }).join('')}
                                        <li class="page-item ${st.currentPage >= totalPages ? 'disabled' : ''}"><a class="page-link ft-page" data-page="${st.currentPage + 1}" href="#">›</a></li>
                                    </ul></nav>
                                </div>` : ''}
                                `}
                            </div>
                        </div>
                    `;

                    // Event handlers
                    const ftFilter = document.getElementById('ftFilterText');
                    if (ftFilter) {
                        ftFilter.addEventListener('input', () => {
                            // @ts-ignore
                            st.filterText = ftFilter.value;
                            st.currentPage = 1;
                            this.renderFundTransfersPage(container);
                        });
                    }

                    container.querySelectorAll('.ft-sort').forEach(th => {
                        th.addEventListener('click', () => {
                            const col = th.dataset.col;
                            if (st.sortBy === col) st.sortDir = st.sortDir === 'asc' ? 'desc' : 'asc';
                            else { st.sortBy = col; st.sortDir = 'asc'; }
                            this.renderFundTransfersPage(container);
                        });
                    });

                    container.querySelectorAll('.ft-page').forEach(a => {
                        a.addEventListener('click', (e) => {
                            e.preventDefault();
                            const p = parseInt(a.dataset.page);
                            if (p >= 1 && p <= totalPages) { st.currentPage = p; this.renderFundTransfersPage(container); }
                        });
                    });

                    const btnNew = document.getElementById('btnNewTransfer');
                    if (btnNew) {
                        btnNew.addEventListener('click', () => this.showFundTransferModal());
                    }

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error loading fund transfers: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.showFundTransferModal = async function () {
                // Load accounts for dropdowns
                let accounts = [];
                try {
                    const res = await this.api('get_chart_of_accounts');
                    if (res?.status === 'success') {
                        accounts = (res.data || []).filter(a => !a.is_header && a.is_active);
                    }
                } catch (e) { console.warn('Failed to load chart of accounts:', e); }

                if (!accounts.length) {
                    this.showNotification('No accounts available. Please ensure Chart of Accounts has active entries and you have the required permissions.', 'warning');
                    return;
                }

                const acctOptions = accounts.map(a =>
                    `<option value="${a.id}">${sanitizeHTML(a.code)} - ${sanitizeHTML(a.name)}</option>`
                ).join('');

                const today = new Date().toISOString().split('T')[0];

                const modalHTML = `
                    <div class="modal fade" id="fundTransferModal" tabindex="-1">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header py-2">
                                    <h6 class="modal-title"><i class="bi bi-arrow-left-right me-1"></i>New Fund Transfer</h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body p-3">
                                    <form id="fundTransferForm">
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="form-label fw-semibold">From Account <span class="text-danger">*</span></label>
                                                <select class="form-select form-select-sm" id="ftSourceAccount" required>
                                                    <option value="">— Select source —</option>
                                                    ${acctOptions}
                                                </select>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label fw-semibold">To Account <span class="text-danger">*</span></label>
                                                <select class="form-select form-select-sm" id="ftTargetAccount" required>
                                                    <option value="">— Select target —</option>
                                                    ${acctOptions}
                                                </select>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold">Amount <span class="text-danger">*</span></label>
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text">₱</span>
                                                    <input type="number" class="form-control" id="ftAmount" step="0.01" min="0.01" required>
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold">Date <span class="text-danger">*</span></label>
                                                <input type="date" class="form-control form-control-sm" id="ftDate" value="${today}" required>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold">Reference</label>
                                                <input type="text" class="form-control form-control-sm" id="ftReference" placeholder="Optional">
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label fw-semibold">Description <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control form-control-sm" id="ftDescription" placeholder="e.g., Monthly reserve allocation" required>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                                <div class="modal-footer py-2">
                                    <button class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button class="btn btn-sm btn-success" id="btnSubmitTransfer"><i class="bi bi-check-lg me-1"></i>Transfer Funds</button>
                                </div>
                            </div>
                        </div>
                    </div>
                `;

                // Remove existing modal if any
                const existing = document.getElementById('fundTransferModal');
                if (existing) existing.remove();

                document.body.insertAdjacentHTML('beforeend', modalHTML);
                const modal = new bootstrap.Modal(document.getElementById('fundTransferModal'));
                modal.show();

                // Cleanup on hide
                document.getElementById('fundTransferModal').addEventListener('hidden.bs.modal', function () {
                    this.remove();
                });

                // Submit handler
                document.getElementById('btnSubmitTransfer').addEventListener('click', async () => {
                    // @ts-ignore
                    const sourceId = document.getElementById('ftSourceAccount').value;
                    // @ts-ignore
                    const targetId = document.getElementById('ftTargetAccount').value;
                    // @ts-ignore
                    const amount = document.getElementById('ftAmount').value;
                    // @ts-ignore
                    const date = document.getElementById('ftDate').value;
                    // @ts-ignore
                    const desc = document.getElementById('ftDescription').value.trim();
                    // @ts-ignore
                    const ref = document.getElementById('ftReference').value.trim();

                    if (!sourceId || !targetId || !amount || !date || !desc) {
                        this.showToast('Please fill all required fields.', 'warning');
                        return;
                    }
                    if (sourceId === targetId) {
                        this.showToast('Source and target accounts must be different.', 'warning');
                        return;
                    }
                    if (parseFloat(amount) <= 0) {
                        this.showToast('Amount must be greater than zero.', 'warning');
                        return;
                    }

                    const btn = document.getElementById('btnSubmitTransfer');
                    // @ts-ignore
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Processing...';

                    try {
                        const res = await this.api('save_fund_transfer', {
                            source_account_id: sourceId,
                            target_account_id: targetId,
                            amount: amount,
                            transfer_date: date,
                            description: desc,
                            reference: ref
                        }, 'POST');

                        if (res?.status === 'success') {
                            modal.hide();
                            this.showToast(`Fund transfer completed (${sanitizeHTML(res.data?.entry_no || '')})`, 'success');
                            await this.renderFundTransfersPage(document.getElementById('main-content'));
                        } else {
                            this.showErrorModal(res?.message || 'Transfer failed.');
                            // @ts-ignore
                            btn.disabled = false;
                            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Transfer Funds';
                        }
                    } catch (e) {
                        this.showErrorModal('Error: ' + e.message);
                        // @ts-ignore
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Transfer Funds';
                    }
                });
            };

App.renderTransactionHistoryPage = async function (container) {
                if (!this.isModuleEnabled('transaction_history')) return this.renderModuleDisabled(container, 'transaction_history');
                if (!this.hasAccess('transaction_history')) {
                    container.innerHTML = this.renderAccessDenied();
                    return;
                }

                const st = this.transactionHistoryState;

                if (st.viewMode === 'account_ledger' && st.selectedAccountId) {
                    return this.renderAccountLedgerView(container);
                }
                if (st.viewMode === 'trial_balance') {
                    return this.renderTrialBalanceView(container);
                }

                // Default: All Transactions
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const params = {};
                    if (st.filterAccount) params.account_id = st.filterAccount;
                    if (st.filterDateFrom) params.date_from = st.filterDateFrom;
                    if (st.filterDateTo) params.date_to = st.filterDateTo;
                    if (st.filterSourceType !== 'all') params.source_type = st.filterSourceType;
                    params.limit = st.rowsPerPage;
                    params.offset = (st.currentPage - 1) * st.rowsPerPage;

                    const [txnRes, coaRes] = await Promise.all([
                        this.api('get_transaction_history', params),
                        this.api('get_chart_of_accounts')
                    ]);

                    let transactions = [], totals = {}, pagination = {};
                    if (txnRes?.status === 'success') {
                        transactions = txnRes.data.transactions || [];
                        totals = txnRes.data.totals || {};
                        pagination = txnRes.data.pagination || {};
                    }

                    let accounts = [];
                    if (coaRes?.status === 'success') {
                        accounts = (coaRes.data.accounts || coaRes.data || []).filter(a => !a.is_header && a.is_active);
                    }

                    const acctOptions = accounts.map(a =>
                        `<option value="${a.id}" ${String(st.filterAccount) === String(a.id) ? 'selected' : ''}>${sanitizeHTML(a.code)} - ${sanitizeHTML(a.name)}</option>`
                    ).join('');

                    const totalRecs = pagination.total || 0;
                    const totalPages = Math.ceil(totalRecs / st.rowsPerPage) || 1;
                    const tdr = parseFloat(totals.total_debit || 0);
                    const tcr = parseFloat(totals.total_credit || 0);

                    container.innerHTML = `
                        <div class="alert alert-light border py-2 px-3 mb-3 d-flex align-items-start gap-2" style="font-size:0.82rem">
                            <i class="bi bi-info-circle text-primary mt-1"></i>
                            <div>The <strong>General Ledger</strong> shows every posted transaction. Switch between <strong>All Transactions</strong> (browse everything), <strong>Account Ledger</strong> (single account with running balance), and <strong>Trial Balance</strong> (all accounts summary — debits must equal credits). <a href="resources/accounting-guide.html#ledger" target="_blank" rel="noopener" class="text-decoration-none">View full guide <i class="bi bi-box-arrow-up-right" style="font-size:0.7rem"></i></a></div>
                        </div>
                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <strong><i class="bi bi-clock-history me-1"></i>General Ledger</strong>
                                <div class="btn-group btn-group-sm">
                                    <button class="btn btn-outline-secondary active" id="thViewAll">All Transactions</button>
                                    <button class="btn btn-outline-secondary" id="thViewLedger">Account Ledger</button>
                                    <button class="btn btn-outline-secondary" id="thViewTB">Trial Balance</button>
                                </div>
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2 mb-3 align-items-end">
                                    <div class="col-md-3">
                                        <label class="form-label small mb-1">Account</label>
                                        <select class="form-select form-select-sm" id="thFilterAccount">
                                            <option value="">All Accounts</option>
                                            ${acctOptions}
                                        </select>
                                    </div>
                                    <div class="col-md-auto">
                                        <label class="form-label small mb-1">Month</label>
                                        <select class="form-select form-select-sm" id="thFilterMonth" style="min-width:100px">
                                            <option value="">All</option>
                                            ${['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'].map((m,i) => `<option value="${i+1}">${m}</option>`).join('')}
                                        </select>
                                    </div>
                                    <div class="col-md-auto">
                                        <label class="form-label small mb-1">Year</label>
                                        <select class="form-select form-select-sm" id="thFilterYear" style="min-width:90px">
                                            <option value="">All</option>
                                            ${(()=>{let o='';for(let y=new Date().getFullYear();y>=2018;y--)o+=`<option value="${y}">${y}</option>`;return o;})()}
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">From</label>
                                        <input type="date" class="form-control form-control-sm" id="thDateFrom" value="${sanitizeHTML(st.filterDateFrom)}">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">To</label>
                                        <input type="date" class="form-control form-control-sm" id="thDateTo" value="${sanitizeHTML(st.filterDateTo)}">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">Type</label>
                                        <select class="form-select form-select-sm" id="thSourceType">
                                            <option value="all" ${st.filterSourceType === 'all' ? 'selected' : ''}>All</option>
                                            <option value="payment" ${st.filterSourceType === 'payment' ? 'selected' : ''}>Payment</option>
                                            <option value="expense" ${st.filterSourceType === 'expense' ? 'selected' : ''}>Expense</option>
                                            <option value="transfer" ${st.filterSourceType === 'transfer' ? 'selected' : ''}>Transfer</option>
                                            <option value="manual" ${st.filterSourceType === 'manual' ? 'selected' : ''}>Manual</option>
                                        </select>
                                    </div>
                                    <div class="col-md-1">
                                        <button class="btn btn-sm btn-success w-100" id="thApplyFilter" aria-label="Apply filter" title="Apply filter"><i class="bi bi-funnel"></i></button>
                                    </div>
                                    <div class="col-md-2 text-end">
                                        <button class="btn btn-sm btn-outline-secondary" id="thResetFilter"><i class="bi bi-x-circle me-1"></i>Reset</button>
                                    </div>
                                </div>

                                <div class="row g-2 mb-3">
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:120px">
                                            <div class="text-muted small">Total Lines</div>
                                            <div class="fw-bold">${totalRecs.toLocaleString()}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:140px">
                                            <div class="text-muted small">Total Debits</div>
                                            <div class="fw-bold text-primary">₱${tdr.toLocaleString('en-PH', {minimumFractionDigits: 2})}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:140px">
                                            <div class="text-muted small">Total Credits</div>
                                            <div class="fw-bold text-success">₱${tcr.toLocaleString('en-PH', {minimumFractionDigits: 2})}</div>
                                        </div>
                                    </div>
                                </div>

                                ${transactions.length === 0 ? '<div class="text-muted text-center py-4"><i class="bi bi-inbox fs-1 d-block mb-2"></i>No transactions found.</div>' : `
                                <div class="table-responsive" style="max-height:500px;overflow-y:auto">
                                    <table class="table table-sm table-hover mb-0" style="font-size:0.85rem">
                                        <thead class="table-light sticky-top">
                                            <tr>
                                                <th scope="col">Date</th>
                                                <th scope="col">Entry #</th>
                                                <th scope="col">Account</th>
                                                <th scope="col">Description</th>
                                                <th scope="col">Type</th>
                                                <th scope="col" class="text-end">Debit</th>
                                                <th scope="col" class="text-end">Credit</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            ${transactions.map(r => {
                                                const dr = parseFloat(r.debit || 0);
                                                const cr = parseFloat(r.credit || 0);
                                                const typeBadge = {
                                                    payment: '<span class="badge bg-success">Payment</span>',
                                                    expense: '<span class="badge bg-danger">Expense</span>',
                                                    transfer: '<span class="badge bg-info text-dark">Transfer</span>',
                                                    manual: '<span class="badge bg-secondary">Manual</span>'
                                                }[r.source_type] || `<span class="badge bg-light text-dark">${sanitizeHTML(r.source_type || '')}</span>`;
                                                const desc = r.line_description || r.entry_description || '';
                                                const descShort = desc.length > 50 ? desc.substring(0, 47) + '...' : desc;
                                                return `<tr>
                                                    <td class="text-nowrap">${sanitizeHTML(r.entry_date)}</td>
                                                    <td><code>${sanitizeHTML(r.entry_no)}</code></td>
                                                    <td class="text-nowrap"><small class="text-muted">${sanitizeHTML(r.account_code)}</small> ${sanitizeHTML(r.account_name)}</td>
                                                    <td title="${sanitizeHTML(desc)}">${sanitizeHTML(descShort)}</td>
                                                    <td>${typeBadge}</td>
                                                    <td class="text-end">${dr > 0 ? '₱' + dr.toLocaleString('en-PH', {minimumFractionDigits: 2}) : ''}</td>
                                                    <td class="text-end">${cr > 0 ? '₱' + cr.toLocaleString('en-PH', {minimumFractionDigits: 2}) : ''}</td>
                                                </tr>`;
                                            }).join('')}
                                        </tbody>
                                    </table>
                                </div>
                                ${totalPages > 1 ? `
                                <div class="d-flex justify-content-between align-items-center mt-2">
                                    <small class="text-muted">Page ${st.currentPage} of ${totalPages} (${totalRecs} lines)</small>
                                    <nav><ul class="pagination pagination-sm mb-0">
                                        <li class="page-item ${st.currentPage <= 1 ? 'disabled' : ''}"><a class="page-link th-page" data-page="${st.currentPage - 1}" href="#">‹</a></li>
                                        ${Array.from({length: Math.min(totalPages, 7)}, (_, i) => {
                                            let p = i + 1;
                                            if (totalPages > 7) {
                                                if (st.currentPage <= 4) p = i + 1;
                                                else if (st.currentPage >= totalPages - 3) p = totalPages - 6 + i;
                                                else p = st.currentPage - 3 + i;
                                            }
                                            return `<li class="page-item ${p === st.currentPage ? 'active' : ''}"><a class="page-link th-page" data-page="${p}" href="#">${p}</a></li>`;
                                        }).join('')}
                                        <li class="page-item ${st.currentPage >= totalPages ? 'disabled' : ''}"><a class="page-link th-page" data-page="${st.currentPage + 1}" href="#">›</a></li>
                                    </ul></nav>
                                </div>` : ''}
                                `}
                            </div>
                        </div>
                    `;

                    // View mode toggle
                    document.getElementById('thViewAll')?.addEventListener('click', () => {
                        st.viewMode = 'all'; this.renderTransactionHistoryPage(container);
                    });
                    document.getElementById('thViewLedger')?.addEventListener('click', () => {
                        if (!st.filterAccount) {
                            this.showToast('Select an account first to view its ledger.', 'warning');
                            return;
                        }
                        st.viewMode = 'account_ledger';
                        st.selectedAccountId = st.filterAccount;
                        this.renderTransactionHistoryPage(container);
                    });
                    document.getElementById('thViewTB')?.addEventListener('click', () => {
                        st.viewMode = 'trial_balance'; this.renderTransactionHistoryPage(container);
                    });

                    // Filters
                    document.getElementById('thApplyFilter')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.filterAccount = document.getElementById('thFilterAccount').value;
                        // @ts-ignore
                        const selMonth = document.getElementById('thFilterMonth').value;
                        // @ts-ignore
                        const selYear = document.getElementById('thFilterYear').value;
                        // If month/year selected, auto-compute date range
                        if (selYear) {
                            const y = parseInt(selYear);
                            if (selMonth) {
                                const m = parseInt(selMonth);
                                // @ts-ignore
                                document.getElementById('thDateFrom').value = `${y}-${String(m).padStart(2,'0')}-01`;
                                const lastDay = new Date(y, m, 0).getDate();
                                // @ts-ignore
                                document.getElementById('thDateTo').value = `${y}-${String(m).padStart(2,'0')}-${String(lastDay).padStart(2,'0')}`;
                            } else {
                                // @ts-ignore
                                document.getElementById('thDateFrom').value = `${y}-01-01`;
                                // @ts-ignore
                                document.getElementById('thDateTo').value = `${y}-12-31`;
                            }
                        } else if (selMonth) {
                            const y = new Date().getFullYear();
                            const m = parseInt(selMonth);
                            // @ts-ignore
                            document.getElementById('thDateFrom').value = `${y}-${String(m).padStart(2,'0')}-01`;
                            const lastDay = new Date(y, m, 0).getDate();
                            // @ts-ignore
                            document.getElementById('thDateTo').value = `${y}-${String(m).padStart(2,'0')}-${String(lastDay).padStart(2,'0')}`;
                        }
                        // @ts-ignore
                        st.filterDateFrom = document.getElementById('thDateFrom').value;
                        // @ts-ignore
                        st.filterDateTo = document.getElementById('thDateTo').value;
                        // @ts-ignore
                        st.filterSourceType = document.getElementById('thSourceType').value;
                        st.currentPage = 1;
                        this.renderTransactionHistoryPage(container);
                    });
                    document.getElementById('thResetFilter')?.addEventListener('click', () => {
                        st.filterAccount = '';
                        st.filterDateFrom = '';
                        st.filterDateTo = '';
                        st.filterSourceType = 'all';
                        st.currentPage = 1;
                        this.renderTransactionHistoryPage(container);
                    });

                    // Pagination
                    container.querySelectorAll('.th-page').forEach(a => {
                        a.addEventListener('click', (e) => {
                            e.preventDefault();
                            const p = parseInt(a.dataset.page);
                            if (p >= 1 && p <= totalPages) { st.currentPage = p; this.renderTransactionHistoryPage(container); }
                        });
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error loading transactions: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderAccountLedgerView = async function (container) {
                const st = this.transactionHistoryState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const params = { account_id: st.selectedAccountId };
                    if (st.filterDateFrom) params.date_from = st.filterDateFrom;
                    if (st.filterDateTo) params.date_to = st.filterDateTo;

                    const res = await this.api('get_account_ledger', params);
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger">${sanitizeHTML(res?.message || 'Failed to load account ledger.')}</div>`;
                        return;
                    }

                    const d = res.data;
                    const acct = d.account;
                    const txns = d.transactions || [];
                    const openBal = parseFloat(d.opening_balance || 0);
                    const closeBal = parseFloat(d.closing_balance || 0);

                    container.innerHTML = `
                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <strong><i class="bi bi-journal-text me-1"></i>Account Ledger: ${sanitizeHTML(acct.code)} ${sanitizeHTML(acct.name)}</strong>
                                <div class="btn-group btn-group-sm">
                                    <button class="btn btn-outline-secondary" id="thViewAll">All Transactions</button>
                                    <button class="btn btn-outline-secondary active" id="thViewLedger">Account Ledger</button>
                                    <button class="btn btn-outline-secondary" id="thViewTB">Trial Balance</button>
                                </div>
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2 mb-3 align-items-end">
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">From</label>
                                        <input type="date" class="form-control form-control-sm" id="thDateFrom" value="${sanitizeHTML(st.filterDateFrom)}">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">To</label>
                                        <input type="date" class="form-control form-control-sm" id="thDateTo" value="${sanitizeHTML(st.filterDateTo)}">
                                    </div>
                                    <div class="col-auto">
                                        <button class="btn btn-sm btn-success" id="thApplyFilter"><i class="bi bi-funnel me-1"></i>Apply</button>
                                    </div>
                                    <div class="col-auto">
                                        <button class="btn btn-sm btn-outline-secondary" id="thBackAll"><i class="bi bi-arrow-left me-1"></i>Back</button>
                                    </div>
                                </div>

                                <div class="row g-2 mb-3">
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:140px">
                                            <div class="text-muted small">Opening Balance</div>
                                            <div class="fw-bold">₱${openBal.toLocaleString('en-PH', {minimumFractionDigits: 2})}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:140px">
                                            <div class="text-muted small">Closing Balance</div>
                                            <div class="fw-bold text-success">₱${closeBal.toLocaleString('en-PH', {minimumFractionDigits: 2})}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:120px">
                                            <div class="text-muted small">Transactions</div>
                                            <div class="fw-bold">${txns.length}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:100px">
                                            <div class="text-muted small">Type</div>
                                            <div class="fw-bold">${sanitizeHTML(acct.type)} (${sanitizeHTML(acct.normal_balance)})</div>
                                        </div>
                                    </div>
                                </div>

                                ${txns.length === 0 ? '<div class="text-muted text-center py-4"><i class="bi bi-inbox fs-1 d-block mb-2"></i>No transactions in this period.</div>' : `
                                <div class="table-responsive" style="max-height:500px;overflow-y:auto">
                                    <table class="table table-sm table-hover mb-0" style="font-size:0.85rem">
                                        <thead class="table-light sticky-top">
                                            <tr>
                                                <th scope="col">Date</th>
                                                <th scope="col">Entry #</th>
                                                <th scope="col">Description</th>
                                                <th scope="col">Type</th>
                                                <th scope="col" class="text-end">Debit</th>
                                                <th scope="col" class="text-end">Credit</th>
                                                <th scope="col" class="text-end">Balance</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr class="table-secondary">
                                                <td colspan="6"><em>Opening Balance</em></td>
                                                <td class="text-end fw-bold">₱${openBal.toLocaleString('en-PH', {minimumFractionDigits: 2})}</td>
                                            </tr>
                                            ${txns.map(r => {
                                                const dr = parseFloat(r.debit || 0);
                                                const cr = parseFloat(r.credit || 0);
                                                const bal = parseFloat(r.running_balance || 0);
                                                const typeBadge = {
                                                    payment: '<span class="badge bg-success">PMT</span>',
                                                    expense: '<span class="badge bg-danger">EXP</span>',
                                                    transfer: '<span class="badge bg-info text-dark">TRF</span>',
                                                    manual: '<span class="badge bg-secondary">MAN</span>'
                                                }[r.source_type] || '';
                                                const desc = r.line_description || r.entry_description || '';
                                                const descShort = desc.length > 55 ? desc.substring(0, 52) + '...' : desc;
                                                return `<tr>
                                                    <td class="text-nowrap">${sanitizeHTML(r.entry_date)}</td>
                                                    <td><code>${sanitizeHTML(r.entry_no)}</code></td>
                                                    <td title="${sanitizeHTML(desc)}">${sanitizeHTML(descShort)}</td>
                                                    <td>${typeBadge}</td>
                                                    <td class="text-end">${dr > 0 ? '₱' + dr.toLocaleString('en-PH', {minimumFractionDigits: 2}) : ''}</td>
                                                    <td class="text-end">${cr > 0 ? '₱' + cr.toLocaleString('en-PH', {minimumFractionDigits: 2}) : ''}</td>
                                                    <td class="text-end fw-bold">₱${bal.toLocaleString('en-PH', {minimumFractionDigits: 2})}</td>
                                                </tr>`;
                                            }).join('')}
                                            <tr class="table-secondary">
                                                <td colspan="6"><em>Closing Balance</em></td>
                                                <td class="text-end fw-bold">₱${closeBal.toLocaleString('en-PH', {minimumFractionDigits: 2})}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                `}
                            </div>
                        </div>
                    `;

                    // View mode toggle
                    document.getElementById('thViewAll')?.addEventListener('click', () => {
                        st.viewMode = 'all'; this.renderTransactionHistoryPage(container);
                    });
                    document.getElementById('thViewLedger')?.addEventListener('click', () => {
                        // already on ledger
                    });
                    document.getElementById('thViewTB')?.addEventListener('click', () => {
                        st.viewMode = 'trial_balance'; this.renderTransactionHistoryPage(container);
                    });
                    document.getElementById('thBackAll')?.addEventListener('click', () => {
                        st.viewMode = 'all'; this.renderTransactionHistoryPage(container);
                    });
                    document.getElementById('thApplyFilter')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.filterDateFrom = document.getElementById('thDateFrom').value;
                        // @ts-ignore
                        st.filterDateTo = document.getElementById('thDateTo').value;
                        this.renderTransactionHistoryPage(container);
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error loading account ledger: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderTrialBalanceView = async function (container) {
                const st = this.transactionHistoryState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const as_of = st.filterDateTo || new Date().toISOString().split('T')[0];
                    const res = await this.api('get_trial_balance', { as_of_date: as_of });

                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger">${sanitizeHTML(res?.message || 'Failed to load trial balance.')}</div>`;
                        return;
                    }

                    const d = res.data;
                    const rows = d.accounts || [];
                    const totals = d.totals || {};
                    const tdr = parseFloat(totals.total_debits || 0);
                    const tcr = parseFloat(totals.total_credits || 0);

                    container.innerHTML = `
                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <strong><i class="bi bi-calculator me-1"></i>Trial Balance as of ${sanitizeHTML(d.as_of_date)}</strong>
                                <div class="btn-group btn-group-sm">
                                    <button class="btn btn-outline-secondary" id="thViewAll">All Transactions</button>
                                    <button class="btn btn-outline-secondary" id="thViewLedger">Account Ledger</button>
                                    <button class="btn btn-outline-secondary active" id="thViewTB">Trial Balance</button>
                                </div>
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2 mb-3 align-items-end">
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">As of Date</label>
                                        <input type="date" class="form-control form-control-sm" id="thTBDate" value="${sanitizeHTML(as_of)}">
                                    </div>
                                    <div class="col-auto">
                                        <button class="btn btn-sm btn-success" id="thTBApply"><i class="bi bi-funnel me-1"></i>Apply</button>
                                    </div>
                                </div>

                                <div class="row g-2 mb-3">
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center ${d.is_balanced ? 'border-success' : 'border-danger'}" style="min-width:160px">
                                            <div class="text-muted small">Status</div>
                                            <div class="fw-bold ${d.is_balanced ? 'text-success' : 'text-danger'}">
                                                ${d.is_balanced ? '<i class="bi bi-check-circle me-1"></i>Balanced' : '<i class="bi bi-exclamation-triangle me-1"></i>UNBALANCED'}
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:140px">
                                            <div class="text-muted small">Total Debits</div>
                                            <div class="fw-bold text-primary">₱${tdr.toLocaleString('en-PH', {minimumFractionDigits: 2})}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:140px">
                                            <div class="text-muted small">Total Credits</div>
                                            <div class="fw-bold text-success">₱${tcr.toLocaleString('en-PH', {minimumFractionDigits: 2})}</div>
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="border rounded px-3 py-2 text-center" style="min-width:120px">
                                            <div class="text-muted small">Accounts</div>
                                            <div class="fw-bold">${rows.length}</div>
                                        </div>
                                    </div>
                                </div>

                                ${rows.length === 0 ? '<div class="text-muted text-center py-4">No account balances found.</div>' : `
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover mb-0" style="font-size:0.85rem">
                                        <thead class="table-light">
                                            <tr>
                                                <th scope="col">Code</th>
                                                <th scope="col">Account Name</th>
                                                <th scope="col">Type</th>
                                                <th scope="col" class="text-end">Debit</th>
                                                <th scope="col" class="text-end">Credit</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            ${rows.map(r => {
                                                const dr = parseFloat(r.debit_balance || 0);
                                                const cr = parseFloat(r.credit_balance || 0);
                                                return `<tr class="tb-acct-row" data-code="${sanitizeHTML(r.code)}" role="button">
                                                    <td>${sanitizeHTML(r.code)}</td>
                                                    <td>${sanitizeHTML(r.name)}</td>
                                                    <td><span class="badge bg-light text-dark">${sanitizeHTML(r.type)}</span></td>
                                                    <td class="text-end">${dr > 0 ? '₱' + dr.toLocaleString('en-PH', {minimumFractionDigits: 2}) : ''}</td>
                                                    <td class="text-end">${cr > 0 ? '₱' + cr.toLocaleString('en-PH', {minimumFractionDigits: 2}) : ''}</td>
                                                </tr>`;
                                            }).join('')}
                                        </tbody>
                                        <tfoot class="table-light fw-bold">
                                            <tr>
                                                <td colspan="3">TOTALS</td>
                                                <td class="text-end">₱${tdr.toLocaleString('en-PH', {minimumFractionDigits: 2})}</td>
                                                <td class="text-end">₱${tcr.toLocaleString('en-PH', {minimumFractionDigits: 2})}</td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                                `}
                            </div>
                        </div>
                    `;

                    // View mode toggle
                    document.getElementById('thViewAll')?.addEventListener('click', () => {
                        st.viewMode = 'all'; this.renderTransactionHistoryPage(container);
                    });
                    document.getElementById('thViewLedger')?.addEventListener('click', () => {
                        this.showToast('Select an account from the trial balance to view its ledger.', 'info');
                    });
                    document.getElementById('thViewTB')?.addEventListener('click', () => {
                        // already on TB
                    });

                    document.getElementById('thTBApply')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.filterDateTo = document.getElementById('thTBDate').value;
                        this.renderTransactionHistoryPage(container);
                    });

                    // Click row to drill into account ledger
                    container.querySelectorAll('.tb-acct-row').forEach(row => {
                        row.addEventListener('click', () => {
                            const code = row.dataset.code;
                            // @ts-ignore
                            const acct = accounts?.find(a => a.code === code) || rows.find(r => r.code === code);
                            // Need account ID — fetch from COA
                            this.api('get_chart_of_accounts').then(coaRes => {
                                if (coaRes?.status === 'success') {
                                    const match = (coaRes.data.accounts || coaRes.data || []).find(a => a.code === code);
                                    if (match) {
                                        st.selectedAccountId = match.id;
                                        st.filterAccount = match.id;
                                        st.viewMode = 'account_ledger';
                                        this.renderTransactionHistoryPage(container);
                                    }
                                }
                            });
                        });
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error loading trial balance: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderFinancialReportsPage = async function (container) {
                if (!this.isModuleEnabled('financial_reports')) return this.renderModuleDisabled(container, 'financial_reports');
                if (!this.hasAccess('financial_reports')) {
                    container.innerHTML = this.renderAccessDenied();
                    return;
                }

                const st = this.financialReportsState;
                const rt = st.reportType;

                if (rt === 'balance_sheet') return this.renderBalanceSheetReport(container);
                if (rt === 'cash_flow') return this.renderCashFlowReport(container);
                if (rt === 'aging') return this.renderAgingReport(container);
                if (rt === 'daily_expenses') return this.renderDailyExpensesReport(container);
                if (rt === 'budget_variance') return this.renderBudgetVarianceReport(container);
                if (rt === 'reconciliation') return this.renderReconciliationReport(container);
                if (rt === 'audit_reports') return this.renderAuditReportsTab(container);
                // default: profit_loss
                return this.renderProfitLossReport(container);
            };

App._renderReportNav = function (container, active) {
                return `
                    <div class="btn-group btn-group-sm mb-0 flex-wrap">
                        <button class="btn ${active === 'profit_loss' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="profit_loss">P&L</button>
                        <button class="btn ${active === 'balance_sheet' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="balance_sheet">Balance Sheet</button>
                        <button class="btn ${active === 'cash_flow' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="cash_flow">Cash Flow</button>
                        <button class="btn ${active === 'aging' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="aging">Aging</button>
                        <button class="btn ${active === 'daily_expenses' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="daily_expenses">Expenses</button>
                        <button class="btn ${active === 'budget_variance' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="budget_variance">Budget</button>
                        <button class="btn ${active === 'reconciliation' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="reconciliation">Reconciliation</button>
                        <button class="btn ${active === 'audit_reports' ? 'btn-success' : 'btn-outline-secondary'} fr-nav" data-rt="audit_reports">Audit Reports</button>
                    </div>`;
            };

App._wireReportNav = function (container) {
                const st = this.financialReportsState;
                container.querySelectorAll('.fr-nav').forEach(btn => {
                    btn.addEventListener('click', () => {
                        st.reportType = btn.dataset.rt;
                        st.data = null;
                        this.renderFinancialReportsPage(container);
                    });
                });
            };

App.renderProfitLossReport = async function (container) {
                const st = this.financialReportsState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                const dateFrom = st.dateFrom || new Date().getFullYear() + '-01-01';
                const dateTo = st.dateTo || new Date().toISOString().split('T')[0];

                try {
                    const res = await this.api('get_profit_loss', { date_from: dateFrom, date_to: dateTo });
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger">${sanitizeHTML(res?.message || 'Failed.')}</div>`;
                        return;
                    }
                    const d = res.data;
                    const revLines = d.revenue || [];
                    const expLines = d.expenses || [];
                    const totalRev = parseFloat(d.total_revenue || 0);
                    const totalExp = parseFloat(d.total_expenses || 0);
                    const netIncome = parseFloat(d.net_income || 0);

                    const fmtAmt = (v) => '₱' + Math.abs(v).toLocaleString('en-PH', {minimumFractionDigits: 2});
                    const lineRows = (lines) => lines.map(l => {
                        const amt = parseFloat(l.amount || 0);
                        return `<tr><td class="ps-4">${sanitizeHTML(l.code)}</td><td>${sanitizeHTML(l.name)}</td><td class="text-end">${fmtAmt(amt)}</td></tr>`;
                    }).join('');

                    container.innerHTML = `
                        <div class="alert alert-light border py-2 px-3 mb-3 d-flex align-items-start gap-2" style="font-size:0.82rem">
                            <i class="bi bi-info-circle text-primary mt-1"></i>
                            <div><strong>Financial Reports</strong> provide a comprehensive view of the HOA's financial health. Use the tabs to switch between 8 report types. All data is pulled from <strong>posted journal entries</strong>, ensuring accuracy. <a href="resources/accounting-guide.html#reports" target="_blank" rel="noopener" class="text-decoration-none">View full guide <i class="bi bi-box-arrow-up-right" style="font-size:0.7rem"></i></a></div>
                        </div>
                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <strong><i class="bi bi-graph-up me-1"></i>Financial Reports</strong>
                                ${this._renderReportNav(container, 'profit_loss')}
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2 mb-3 align-items-end">
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">From</label>
                                        <input type="date" class="form-control form-control-sm" id="frDateFrom" value="${dateFrom}">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">To</label>
                                        <input type="date" class="form-control form-control-sm" id="frDateTo" value="${dateTo}">
                                    </div>
                                    <div class="col-auto">
                                        <button class="btn btn-sm btn-success" id="frApply"><i class="bi bi-funnel me-1"></i>Generate</button>
                                    </div>
                                </div>

                                <h6 class="text-center mb-3">Profit & Loss Statement<br><small class="text-muted">${sanitizeHTML(d.date_from)} to ${sanitizeHTML(d.date_to)}</small></h6>

                                <div class="table-responsive">
                                    <table class="table table-sm mb-0" style="font-size:0.85rem;max-width:600px;margin:auto">
                                        <tbody>
                                            <tr class="table-light fw-bold"><td colspan="2">REVENUE</td><td></td></tr>
                                            ${lineRows(revLines)}
                                            <tr class="fw-bold border-top"><td colspan="2">Total Revenue</td><td class="text-end">${fmtAmt(totalRev)}</td></tr>
                                            <tr><td colspan="3">&nbsp;</td></tr>
                                            <tr class="table-light fw-bold"><td colspan="2">EXPENSES</td><td></td></tr>
                                            ${lineRows(expLines)}
                                            <tr class="fw-bold border-top"><td colspan="2">Total Expenses</td><td class="text-end">(${fmtAmt(totalExp)})</td></tr>
                                            <tr><td colspan="3">&nbsp;</td></tr>
                                            <tr class="fw-bold fs-6 ${netIncome >= 0 ? 'table-success' : 'table-danger'}">
                                                <td colspan="2">NET ${netIncome >= 0 ? 'INCOME' : 'LOSS'}</td>
                                                <td class="text-end">${netIncome < 0 ? '(' : ''}${fmtAmt(netIncome)}${netIncome < 0 ? ')' : ''}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    `;

                    this._wireReportNav(container);
                    document.getElementById('frApply')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.dateFrom = document.getElementById('frDateFrom').value;
                        // @ts-ignore
                        st.dateTo = document.getElementById('frDateTo').value;
                        this.renderFinancialReportsPage(container);
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderBalanceSheetReport = async function (container) {
                const st = this.financialReportsState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                const asOf = st.asOfDate || new Date().toISOString().split('T')[0];

                try {
                    const res = await this.api('get_balance_sheet', { as_of_date: asOf });
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger">${sanitizeHTML(res?.message || 'Failed.')}</div>`;
                        return;
                    }
                    const d = res.data;
                    const fmtAmt = (v) => '₱' + Math.abs(parseFloat(v || 0)).toLocaleString('en-PH', {minimumFractionDigits: 2});

                    const sectionRows = (items) => items.map(i =>
                        `<tr><td class="ps-4">${sanitizeHTML(i.code)}</td><td>${sanitizeHTML(i.name)}</td><td class="text-end">${fmtAmt(i.balance)}</td></tr>`
                    ).join('');

                    container.innerHTML = `
                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <strong><i class="bi bi-graph-up me-1"></i>Financial Reports</strong>
                                ${this._renderReportNav(container, 'balance_sheet')}
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2 mb-3 align-items-end">
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">As of Date</label>
                                        <input type="date" class="form-control form-control-sm" id="frAsOf" value="${asOf}">
                                    </div>
                                    <div class="col-auto">
                                        <button class="btn btn-sm btn-success" id="frApply"><i class="bi bi-funnel me-1"></i>Generate</button>
                                    </div>
                                </div>

                                <h6 class="text-center mb-3">Balance Sheet<br><small class="text-muted">As of ${sanitizeHTML(d.as_of_date)}</small></h6>

                                <div class="table-responsive">
                                    <table class="table table-sm mb-0" style="font-size:0.85rem;max-width:600px;margin:auto">
                                        <tbody>
                                            <tr class="table-light fw-bold"><td colspan="2">ASSETS</td><td></td></tr>
                                            ${sectionRows(d.assets || [])}
                                            <tr class="fw-bold border-top"><td colspan="2">Total Assets</td><td class="text-end">${fmtAmt(d.total_assets)}</td></tr>
                                            <tr><td colspan="3">&nbsp;</td></tr>
                                            <tr class="table-light fw-bold"><td colspan="2">LIABILITIES</td><td></td></tr>
                                            ${sectionRows(d.liabilities || [])}
                                            <tr class="fw-bold border-top"><td colspan="2">Total Liabilities</td><td class="text-end">${fmtAmt(d.total_liabilities)}</td></tr>
                                            <tr><td colspan="3">&nbsp;</td></tr>
                                            <tr class="table-light fw-bold"><td colspan="2">EQUITY</td><td></td></tr>
                                            ${sectionRows(d.equity || [])}
                                            <tr class="fw-bold border-top"><td colspan="2">Total Equity</td><td class="text-end">${fmtAmt(d.total_equity)}</td></tr>
                                            <tr><td colspan="3">&nbsp;</td></tr>
                                            <tr class="fw-bold"><td colspan="2">Total Liabilities + Equity</td><td class="text-end">${fmtAmt(d.total_liabilities_equity)}</td></tr>
                                            <tr class="fw-bold fs-6 ${d.is_balanced ? 'table-success' : 'table-danger'}">
                                                <td colspan="2">${d.is_balanced ? '<i class="bi bi-check-circle me-1"></i>Books Balance' : '<i class="bi bi-exclamation-triangle me-1"></i>UNBALANCED'}</td>
                                                <td class="text-end">${!d.is_balanced ? 'Diff: ' + fmtAmt(d.difference) : ''}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    `;

                    this._wireReportNav(container);
                    document.getElementById('frApply')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.asOfDate = document.getElementById('frAsOf').value;
                        this.renderFinancialReportsPage(container);
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderCashFlowReport = async function (container) {
                const st = this.financialReportsState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                const dateFrom = st.dateFrom || new Date().getFullYear() + '-01-01';
                const dateTo = st.dateTo || new Date().toISOString().split('T')[0];

                try {
                    const res = await this.api('get_cash_flow', { date_from: dateFrom, date_to: dateTo });
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger">${sanitizeHTML(res?.message || 'Failed.')}</div>`;
                        return;
                    }
                    const d = res.data;
                    const fmtAmt = (v) => {
                        const val = parseFloat(v || 0);
                        const abs = '₱' + Math.abs(val).toLocaleString('en-PH', {minimumFractionDigits: 2});
                        return val < 0 ? `(${abs})` : abs;
                    };

                    const opIn = parseFloat(d.operating?.inflow || 0);
                    const opOut = parseFloat(d.operating?.outflow || 0);
                    const opNet = parseFloat(d.operating?.net || 0);
                    const invNet = parseFloat(d.investing?.net || 0);
                    const finNet = parseFloat(d.financing?.net || 0);
                    const netChange = parseFloat(d.net_change || 0);
                    const beginCash = parseFloat(d.beginning_cash || 0);
                    const endCash = parseFloat(d.ending_cash || 0);

                    container.innerHTML = `
                        <div class="card shadow-sm border-0 mb-3">
                            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <strong><i class="bi bi-graph-up me-1"></i>Financial Reports</strong>
                                ${this._renderReportNav(container, 'cash_flow')}
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2 mb-3 align-items-end">
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">From</label>
                                        <input type="date" class="form-control form-control-sm" id="frDateFrom" value="${dateFrom}">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1">To</label>
                                        <input type="date" class="form-control form-control-sm" id="frDateTo" value="${dateTo}">
                                    </div>
                                    <div class="col-auto">
                                        <button class="btn btn-sm btn-success" id="frApply"><i class="bi bi-funnel me-1"></i>Generate</button>
                                    </div>
                                </div>

                                <h6 class="text-center mb-3">Cash Flow Statement<br><small class="text-muted">${sanitizeHTML(d.date_from)} to ${sanitizeHTML(d.date_to)}</small></h6>

                                <div class="table-responsive">
                                    <table class="table table-sm mb-0" style="font-size:0.85rem;max-width:600px;margin:auto">
                                        <tbody>
                                            <tr class="table-light fw-bold"><td>OPERATING ACTIVITIES</td><td></td></tr>
                                            <tr><td class="ps-4">Collections received</td><td class="text-end">${fmtAmt(opIn)}</td></tr>
                                            <tr><td class="ps-4">Expenses paid</td><td class="text-end">(₱${opOut.toLocaleString('en-PH', {minimumFractionDigits: 2})})</td></tr>
                                            <tr class="fw-bold border-top"><td>Net cash from operations</td><td class="text-end">${fmtAmt(opNet)}</td></tr>
                                            <tr><td colspan="2">&nbsp;</td></tr>
                                            <tr class="table-light fw-bold"><td>INVESTING ACTIVITIES</td><td></td></tr>
                                            <tr class="fw-bold"><td>Net cash from investing</td><td class="text-end">${fmtAmt(invNet)}</td></tr>
                                            <tr><td colspan="2">&nbsp;</td></tr>
                                            <tr class="table-light fw-bold"><td>FINANCING ACTIVITIES</td><td></td></tr>
                                            <tr><td class="ps-4">Fund transfers (net)</td><td class="text-end">${fmtAmt(finNet)}</td></tr>
                                            <tr class="fw-bold"><td>Net cash from financing</td><td class="text-end">${fmtAmt(finNet)}</td></tr>
                                            <tr><td colspan="2">&nbsp;</td></tr>
                                            <tr class="fw-bold fs-6 ${netChange >= 0 ? 'table-success' : 'table-warning'}">
                                                <td>NET CHANGE IN CASH</td><td class="text-end">${fmtAmt(netChange)}</td>
                                            </tr>
                                            <tr><td colspan="2">&nbsp;</td></tr>
                                            <tr><td>Beginning cash balance</td><td class="text-end">${fmtAmt(beginCash)}</td></tr>
                                            <tr class="fw-bold border-top"><td>Ending cash balance</td><td class="text-end">${fmtAmt(endCash)}</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                                ${d.cash_accounts?.length ? `<div class="text-muted small text-center mt-2">Cash accounts: ${d.cash_accounts.map(a => sanitizeHTML(a.code + ' ' + a.name)).join(', ')}</div>` : ''}
                            </div>
                        </div>
                    `;

                    this._wireReportNav(container);
                    document.getElementById('frApply')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.dateFrom = document.getElementById('frDateFrom').value;
                        // @ts-ignore
                        st.dateTo = document.getElementById('frDateTo').value;
                        this.renderFinancialReportsPage(container);
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderAgingReport = async function (container) {
                const st = this.financialReportsState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                const asOfDate = st.dateTo || new Date().toISOString().split('T')[0];

                try {
                    const res = await this.api('get_aging_report', { as_of_date: asOfDate });
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger">${sanitizeHTML(res?.message || 'Failed.')}</div>`;
                        return;
                    }
                    const d = res.data;
                    const props = d.properties || [];
                    const s = d.summary || {};
                    const fmtAmt = (v) => '₱' + Math.abs(parseFloat(v || 0)).toLocaleString('en-PH', {minimumFractionDigits: 2});

                    const propRows = props.map(p => {
                        const owner = sanitizeHTML((p.first_name + ' ' + p.last_name).trim() || '—');
                        return `<tr>
                            <td>${sanitizeHTML(p.block_lot)}</td>
                            <td>${owner}</td>
                            <td class="text-end">${fmtAmt(p.bucket_current)}</td>
                            <td class="text-end">${fmtAmt(p.bucket_30)}</td>
                            <td class="text-end">${fmtAmt(p.bucket_60)}</td>
                            <td class="text-end">${fmtAmt(p.bucket_90)}</td>
                            <td class="text-end">${fmtAmt(p.bucket_120plus)}</td>
                            <td class="text-end fw-bold">${fmtAmt(p.total_due)}</td>
                        </tr>`;
                    }).join('');

                    container.innerHTML = `
                        <div class="card shadow-sm">
                            <div class="card-header bg-white py-3">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <div>
                                        <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Accounts Receivable Aging</h5>
                                        <small class="text-muted">As of ${sanitizeHTML(d.as_of_date)} &bull; ${d.property_count} properties with outstanding balances</small>
                                    </div>
                                    ${this._renderReportNav(container, 'aging')}
                                </div>
                                <div class="mt-2 d-flex align-items-end gap-2">
                                    <div>
                                        <label class="form-label mb-0 small">As of Date</label>
                                        <input type="date" class="form-control form-control-sm" id="frDateTo" value="${sanitizeHTML(asOfDate)}">
                                    </div>
                                    <button class="btn btn-sm btn-success" id="frApply"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
                                </div>
                            </div>
                            <div class="card-body p-0">
                                <div class="row g-2 p-3">
                                    <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><small class="text-muted">Current</small><div class="fw-bold">${fmtAmt(s.current)}</div></div></div>
                                    <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><small class="text-muted">31-60 Days</small><div class="fw-bold text-warning">${fmtAmt(s.days_30)}</div></div></div>
                                    <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><small class="text-muted">61-90 Days</small><div class="fw-bold text-orange">${fmtAmt(s.days_60)}</div></div></div>
                                    <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><small class="text-muted">91-120 Days</small><div class="fw-bold text-danger">${fmtAmt(s.days_90)}</div></div></div>
                                    <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><small class="text-muted">120+ Days</small><div class="fw-bold text-danger">${fmtAmt(s.days_120plus)}</div></div></div>
                                    <div class="col-6 col-md-2"><div class="border rounded p-2 text-center bg-light"><small class="text-muted">Grand Total</small><div class="fw-bold">${fmtAmt(s.grand_total)}</div></div></div>
                                </div>
                                ${d.receivable_balance !== null ? `<div class="px-3 pb-2"><small class="text-muted"><i class="bi bi-info-circle"></i> COA Dues Receivable (1300) balance: <strong>${fmtAmt(d.receivable_balance)}</strong></small></div>` : ''}
                                <div class="table-responsive">
                                    <table class="table table-sm table-striped table-hover mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th scope="col">Block/Lot</th><th scope="col">Owner</th>
                                                <th scope="col" class="text-end">Current</th><th scope="col" class="text-end">31-60</th>
                                                <th scope="col" class="text-end">61-90</th><th scope="col" class="text-end">91-120</th>
                                                <th scope="col" class="text-end">120+</th><th scope="col" class="text-end">Total</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            ${propRows || '<tr><td colspan="8" class="text-center text-muted py-3">No outstanding receivables.</td></tr>'}
                                            <tr class="table-dark fw-bold">
                                                <td colspan="2">TOTALS</td>
                                                <td class="text-end">${fmtAmt(s.current)}</td>
                                                <td class="text-end">${fmtAmt(s.days_30)}</td>
                                                <td class="text-end">${fmtAmt(s.days_60)}</td>
                                                <td class="text-end">${fmtAmt(s.days_90)}</td>
                                                <td class="text-end">${fmtAmt(s.days_120plus)}</td>
                                                <td class="text-end">${fmtAmt(s.grand_total)}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    `;

                    this._wireReportNav(container);
                    document.getElementById('frApply')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.dateTo = document.getElementById('frDateTo').value;
                        this.renderFinancialReportsPage(container);
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderDailyExpensesReport = async function (container) {
                const st = this.financialReportsState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                const now = new Date();
                const selMonth = st.expMonth || (now.getMonth() + 1);
                const selYear = st.expYear || now.getFullYear();

                try {
                    const res = await this.api('get_daily_expenses', { month: selMonth, year: selYear });
                    if (res?.status !== 'success') {
                        container.innerHTML = `<div class="alert alert-danger">${sanitizeHTML(res?.message || 'Failed.')}</div>`;
                        return;
                    }
                    const d = res.data;
                    const fmtAmt = (v) => '₱' + Math.abs(parseFloat(v || 0)).toLocaleString('en-PH', {minimumFractionDigits: 2});

                    // Daily detail rows grouped by date
                    const details = d.details || [];
                    let lastDate = '';
                    const detailRows = details.map(row => {
                        const showDate = row.expense_date !== lastDate;
                        lastDate = row.expense_date;
                        return `<tr>
                            <td>${showDate ? sanitizeHTML(row.expense_date) : ''}</td>
                            <td>${sanitizeHTML(row.category || 'Uncategorized')}</td>
                            <td class="text-end">${fmtAmt(row.total_amount)}</td>
                            <td class="text-center">${row.expense_count}</td>
                        </tr>`;
                    }).join('');

                    // Daily summary mini chart bars
                    const dailySummary = d.daily_summary || [];
                    const maxDaily = Math.max(...dailySummary.map(ds => parseFloat(ds.total)), 1);
                    const dailyBars = dailySummary.map(ds => {
                        const pct = (parseFloat(ds.total) / maxDaily * 100).toFixed(0);
                        const day = new Date(ds.date + 'T00:00:00').getDate();
                        return `<div class="d-flex align-items-center gap-2 mb-1">
                            <small class="text-muted" style="min-width:25px">${day}</small>
                            <div class="flex-grow-1"><div class="bg-success rounded" style="height:16px;width:${pct}%" title="${fmtAmt(ds.total)}"></div></div>
                            <small class="text-end" style="min-width:90px">${fmtAmt(ds.total)}</small>
                        </div>`;
                    }).join('');

                    // Category summary
                    const catRows = (d.category_summary || []).map(c => {
                        const pct = d.grand_total > 0 ? (parseFloat(c.total) / parseFloat(d.grand_total) * 100).toFixed(1) : 0;
                        return `<tr><td>${sanitizeHTML(c.category)}</td><td class="text-end">${fmtAmt(c.total)}</td><td class="text-end">${pct}%</td></tr>`;
                    }).join('');

                    // Month selector
                    const monthNames = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
                    const monthOpts = monthNames.map((m, i) => `<option value="${i+1}" ${i+1 === selMonth ? 'selected' : ''}>${m}</option>`).join('');
                    const yearOpts = [selYear-1, selYear, selYear+1].map(y => `<option value="${y}" ${y === selYear ? 'selected' : ''}>${y}</option>`).join('');

                    container.innerHTML = `
                        <div class="card shadow-sm">
                            <div class="card-header bg-white py-3">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <div>
                                        <h5 class="mb-0"><i class="bi bi-receipt me-2"></i>Daily Expenses Report</h5>
                                        <small class="text-muted">${sanitizeHTML(monthNames[selMonth - 1])} ${selYear} &bull; ${d.total_transactions} transactions &bull; Total: <strong>${fmtAmt(d.grand_total)}</strong></small>
                                    </div>
                                    ${this._renderReportNav(container, 'daily_expenses')}
                                </div>
                                <div class="mt-2 d-flex align-items-end gap-2">
                                    <div>
                                        <label class="form-label mb-0 small">Month</label>
                                        <select class="form-select form-select-sm" id="frExpMonth">${monthOpts}</select>
                                    </div>
                                    <div>
                                        <label class="form-label mb-0 small">Year</label>
                                        <select class="form-select form-select-sm" id="frExpYear">${yearOpts}</select>
                                    </div>
                                    <button class="btn btn-sm btn-success" id="frApply"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
                                </div>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-8">
                                        <h6 class="text-muted mb-2">Daily Spending</h6>
                                        <div class="border rounded p-2 mb-3" style="max-height:300px;overflow-y:auto">
                                            ${dailyBars || '<p class="text-muted text-center py-3">No expenses this month.</p>'}
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-sm table-striped table-hover mb-0">
                                                <thead class="table-light">
                                                    <tr><th scope="col">Date</th><th scope="col">Category</th><th scope="col" class="text-end">Amount</th><th scope="col" class="text-center">#</th></tr>
                                                </thead>
                                                <tbody>
                                                    ${detailRows || '<tr><td colspan="4" class="text-center text-muted py-3">No expenses found.</td></tr>'}
                                                    <tr class="table-dark fw-bold">
                                                        <td colspan="2">TOTAL</td>
                                                        <td class="text-end">${fmtAmt(d.grand_total)}</td>
                                                        <td class="text-center">${d.total_transactions}</td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <h6 class="text-muted mb-2">By Category</h6>
                                        <div class="table-responsive">
                                            <table class="table table-sm table-bordered mb-0">
                                                <thead class="table-light"><tr><th scope="col">Category</th><th scope="col" class="text-end">Amount</th><th scope="col" class="text-end">%</th></tr></thead>
                                                <tbody>${catRows || '<tr><td colspan="3" class="text-center text-muted">—</td></tr>'}</tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    `;

                    this._wireReportNav(container);
                    document.getElementById('frApply')?.addEventListener('click', () => {
                        // @ts-ignore
                        st.expMonth = parseInt(document.getElementById('frExpMonth').value);
                        // @ts-ignore
                        st.expYear = parseInt(document.getElementById('frExpYear').value);
                        this.renderFinancialReportsPage(container);
                    });

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderBudgetVarianceReport = async function (container) {
                // @ts-ignore
                const st = this.financialReportsState;
                const ast = this.auditState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const result = await this.api('audit_budget_variance', { year: ast.year }, 'POST');
                    if (!result || result.status !== 'success') {
                        container.innerHTML = `<div class="page-section"><div class="page-header d-flex justify-content-between flex-wrap gap-2"><div><h1><i class="bi bi-pie-chart me-2"></i>Budget Variance</h1></div><div>${this._renderReportNav(container, 'budget_variance')}</div></div><div class="alert alert-danger">${sanitizeHTML(result?.message || 'Failed to load budget data.')}</div></div>`;
                        this._wireReportNav(container);
                        return;
                    }

                    const d = result.data;
                    ast._budgetData = d;

                    container.innerHTML = `
                    <div class="page-section">
                        <div class="page-header d-flex justify-content-between flex-wrap gap-2">
                            <div><h1><i class="bi bi-pie-chart me-2"></i>Budget Variance</h1></div>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <div class="input-group input-group-sm" style="width:auto">
                                    <span class="input-group-text">Year</span>
                                    <select class="form-select form-select-sm" id="bvYearSel" style="width:90px">
                                        ${(() => { let h=''; const cy=new Date().getFullYear(); for(let y=cy;y>=cy-5;y--) h+=`<option value="${y}" ${y===ast.year?'selected':''}>${y}</option>`; return h; })()}
                                    </select>
                                </div>
                                ${this._renderReportNav(container, 'budget_variance')}
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-3"><div class="card bg-primary bg-opacity-10 border-0"><div class="card-body text-center"><h6 class="text-muted small">Total Budget</h6><h3 class="fw-bold text-primary">₱${this._formatNum(d.total_budgeted)}</h3></div></div></div>
                            <div class="col-md-3"><div class="card bg-danger bg-opacity-10 border-0"><div class="card-body text-center"><h6 class="text-muted small">Total Actual</h6><h3 class="fw-bold text-danger">₱${this._formatNum(d.total_actual)}</h3></div></div></div>
                            <div class="col-md-3"><div class="card ${d.total_variance > 0 ? 'bg-danger' : 'bg-success'} bg-opacity-10 border-0"><div class="card-body text-center"><h6 class="text-muted small">Total Variance</h6><h3 class="fw-bold ${d.total_variance > 0 ? 'text-danger' : 'text-success'}">₱${this._formatNum(d.total_variance)}</h3><small>${d.total_variance > 0 ? 'Over budget' : 'Under budget'}</small></div></div></div>
                            <div class="col-md-3"><div class="card bg-warning bg-opacity-10 border-0"><div class="card-body text-center"><h6 class="text-muted small">Unbudgeted Expenses</h6><h3 class="fw-bold text-warning">₱${this._formatNum(d.total_unbudgeted)}</h3></div></div></div>
                        </div>

                        <div class="card border-0 shadow-sm mb-3">
                            <div class="card-header bg-transparent d-flex justify-content-between">
                                <h6 class="mb-0">Budget vs Actual by Category (${d.year})</h6>
                                <div>
                                    <button class="btn btn-sm btn-outline-success" onclick="App._exportAuditBudgetCSV()"><i class="bi bi-file-earmark-spreadsheet me-1"></i>CSV</button>
                                    <button class="btn btn-sm btn-outline-danger ms-1" onclick="App._exportAuditBudgetPDF()"><i class="bi bi-file-pdf me-1"></i>PDF</button>
                                    <button class="btn btn-sm btn-outline-primary ms-1" onclick="App._exportAuditBudgetDOCX()"><i class="bi bi-file-word me-1"></i>DOCX</button>
                                </div>
                            </div>
                            <div class="card-body"><canvas id="audit-budget-chart" height="120"></canvas></div>
                        </div>

                        <div class="card border-0 shadow-sm mb-3">
                            <div class="card-header bg-transparent"><h6 class="mb-0">Detailed Variance Analysis</h6></div>
                            <div class="card-body p-0">
                                <table class="table table-sm table-hover mb-0" id="audit-budget-table">
                                    <thead class="table-light"><tr><th scope="col">Category</th><th scope="col" class="text-end">Budget</th><th scope="col" class="text-end">Actual</th><th scope="col" class="text-end">Variance</th><th scope="col" class="text-end">Variance %</th><th scope="col">Txns</th><th scope="col">Status</th></tr></thead>
                                    <tbody>
                                        ${d.budget_items.map(item => {
                                            const va = parseFloat(item.variance_amount);
                                            const vp = parseFloat(item.variance_pct);
                                            const cls = va > 0 ? 'text-danger' : va < 0 ? 'text-success' : '';
                                            const badge = va > 0 ? '<span class="badge bg-danger">Over</span>' : va < 0 ? '<span class="badge bg-success">Under</span>' : '<span class="badge bg-secondary">On Track</span>';
                                            return `<tr><td><strong>${this._beautifyLabel(item.category)}</strong></td><td class="text-end">₱${this._formatNum(item.budgeted_amount)}</td><td class="text-end">₱${this._formatNum(item.actual_amount)}</td><td class="text-end fw-bold ${cls}">₱${this._formatNum(va)}</td><td class="text-end ${cls}">${vp}%</td><td class="text-center">${item.transaction_count}</td><td>${badge}</td></tr>`;
                                        }).join('')}
                                    </tbody>
                                    <tfoot class="table-light fw-bold"><tr><td>TOTALS</td><td class="text-end">₱${this._formatNum(d.total_budgeted)}</td><td class="text-end">₱${this._formatNum(d.total_actual)}</td><td class="text-end ${d.total_variance > 0 ? 'text-danger' : 'text-success'}">₱${this._formatNum(d.total_variance)}</td><td colspan="3"></td></tr></tfoot>
                                </table>
                            </div>
                        </div>

                        ${d.unbudgeted_expenses.length > 0 ? `
                        <div class="card border-0 shadow-sm">
                            <div class="card-header bg-warning bg-opacity-25"><h6 class="mb-0"><i class="bi bi-exclamation-triangle me-2"></i>Unbudgeted Expenses</h6></div>
                            <div class="card-body p-0">
                                <table class="table table-sm mb-0"><thead class="table-light"><tr><th scope="col">Category</th><th scope="col" class="text-end">Total</th><th scope="col" class="text-end">Transactions</th></tr></thead>
                                <tbody>${d.unbudgeted_expenses.map(u => `<tr><td>${this._beautifyLabel(u.category)}</td><td class="text-end text-danger fw-bold">₱${this._formatNum(u.total)}</td><td class="text-end">${u.count}</td></tr>`).join('')}</tbody></table>
                            </div>
                        </div>` : ''}
                    </div>`;

                    this._wireReportNav(container);
                    document.getElementById('bvYearSel')?.addEventListener('change', (e) => {
                        // @ts-ignore
                        ast.year = parseInt(e.target.value);
                        this.renderFinancialReportsPage(container);
                    });

                    // Budget chart
                    const ctx = document.getElementById('audit-budget-chart');
                    if (ctx && d.budget_items.length) {
                        if (ast.charts.budget) ast.charts.budget.destroy();
                        // @ts-ignore
                        ast.charts.budget = new Chart(ctx, {
                            type: 'bar',
                            data: {
                                labels: d.budget_items.map(i => i.category),
                                datasets: [
                                    { label: 'Budget', data: d.budget_items.map(i => parseFloat(i.budgeted_amount)), backgroundColor: 'rgba(13,110,253,0.5)' },
                                    { label: 'Actual', data: d.budget_items.map(i => parseFloat(i.actual_amount)), backgroundColor: 'rgba(220,53,69,0.5)' }
                                ]
                            },
                            options: {
                                responsive: true,
                                plugins: { tooltip: { callbacks: { label: ctx => `${ctx.dataset.label}: ₱${parseFloat(ctx.raw).toLocaleString('en',{minimumFractionDigits:2})}` } } },
                                scales: { y: { beginAtZero: true, ticks: { callback: v => '₱' + (v/1000).toFixed(0) + 'k' } } }
                            }
                        });
                    }
                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error loading budget variance: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderReconciliationReport = async function (container) {
                // @ts-ignore
                const st = this.financialReportsState;
                const ast = this.auditState;
                container.innerHTML = `<div class="d-flex justify-content-center py-5"><div class="spinner-border text-success"></div></div>`;

                try {
                    const result = await this.api('audit_reconciliation_history', {}, 'POST');
                    if (!result || result.status !== 'success') {
                        container.innerHTML = `<div class="page-section"><div class="page-header d-flex justify-content-between flex-wrap gap-2"><div><h1><i class="bi bi-check2-square me-2"></i>Reconciliation</h1></div><div>${this._renderReportNav(container, 'reconciliation')}</div></div><div class="alert alert-danger">${sanitizeHTML(result?.message || 'Failed to load data.')}</div></div>`;
                        this._wireReportNav(container);
                        return;
                    }

                    const d = result.data;
                    ast._reconData = d;

                    container.innerHTML = `
                    <div class="page-section">
                        <div class="page-header d-flex justify-content-between flex-wrap gap-2">
                            <div><h1><i class="bi bi-check2-square me-2"></i>Reconciliation</h1></div>
                            <div>${this._renderReportNav(container, 'reconciliation')}</div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4"><div class="card bg-success bg-opacity-10 border-0"><div class="card-body text-center"><h6 class="text-muted small">Total Reconciliations</h6><h3 class="fw-bold text-success">${d.total_reconciliations}</h3></div></div></div>
                            <div class="col-md-4"><div class="card ${d.total_variance > 0.01 ? 'bg-danger' : 'bg-success'} bg-opacity-10 border-0"><div class="card-body text-center"><h6 class="text-muted small">Total Variance</h6><h3 class="fw-bold ${d.total_variance > 0.01 ? 'text-danger' : 'text-success'}">₱${this._formatNum(d.total_variance)}</h3></div></div></div>
                            <div class="col-md-4"><div class="card bg-primary bg-opacity-10 border-0"><div class="card-body text-center"><h6 class="text-muted small">Average Variance</h6><h3 class="fw-bold text-primary">₱${d.total_reconciliations > 0 ? this._formatNum(d.total_variance / d.total_reconciliations) : '0.00'}</h3></div></div></div>
                        </div>

                        <div class="card border-0 shadow-sm">
                            <div class="card-header bg-transparent d-flex justify-content-between">
                                <h6 class="mb-0">Reconciliation History</h6>
                                <button class="btn btn-sm btn-outline-success" onclick="App._exportAuditReconCSV()"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV</button>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover mb-0">
                                        <thead class="table-light"><tr><th scope="col">Date</th><th scope="col">Reconciled By</th><th scope="col" class="text-end">Recorded Total</th><th scope="col" class="text-end">Physical Count</th><th scope="col" class="text-end">Variance</th><th scope="col" class="text-center">Payments</th><th scope="col">Notes</th></tr></thead>
                                        <tbody>
                                            ${d.reconciliations.length === 0 ? '<tr><td colspan="7" class="text-center text-muted p-4">No reconciliation records found</td></tr>' : ''}
                                            ${d.reconciliations.map(r => {
                                                const v = parseFloat(r.variance);
                                                const vClass = v > 0.01 ? 'text-danger fw-bold' : 'text-success';
                                                return `<tr><td>${r.reconciliation_date?.split(' ')[0] || 'N/A'}</td><td>${sanitizeHTML(r.reconciled_by)}</td><td class="text-end">₱${this._formatNum(r.recorded_total)}</td><td class="text-end">₱${this._formatNum(r.physical_count)}</td><td class="text-end ${vClass}">₱${this._formatNum(v)}</td><td class="text-center">${r.payment_count}</td><td class="small">${sanitizeHTML(r.notes || '')}</td></tr>`;
                                            }).join('')}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        ${d.note ? `<div class="alert alert-info mt-3"><i class="bi bi-info-circle me-2"></i>${d.note}</div>` : ''}
                    </div>`;

                    this._wireReportNav(container);
                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error loading reconciliation: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderAuditReportsTab = async function (container) {
                // @ts-ignore
                const st = this.financialReportsState;
                // @ts-ignore
                const ast = this.auditState;

                try {
                    const result = await this.api('audit_get_reports', {}, 'POST');
                    const reports = result?.data || [];

                    container.innerHTML = `
                    <div class="page-section">
                        <div class="page-header d-flex justify-content-between flex-wrap gap-2">
                            <div><h1><i class="bi bi-journal-text me-2"></i>Audit Reports</h1></div>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <button class="btn btn-primary btn-sm" onclick="App.showAuditReportBuilder()"><i class="bi bi-plus-circle me-1"></i>New Report</button>
                                ${this._renderReportNav(container, 'audit_reports')}
                            </div>
                        </div>

                        <div class="card border-0 shadow-sm">
                            <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
                                <h6 class="mb-0"><i class="bi bi-journal-text me-2"></i>Saved Audit Reports (${reports.length})</h6>
                            </div>
                            <div class="card-body p-0">
                                ${reports.length === 0 ? '<div class="text-center text-muted p-5"><i class="bi bi-journal-x" style="font-size:3rem;opacity:0.3"></i><p class="mt-2">No saved audit reports yet. Create your first one!</p></div>' : ''}
                                <div class="table-responsive">
                                    <table class="table table-hover mb-0 ${reports.length === 0 ? 'd-none' : ''}">
                                        <thead class="table-light"><tr><th scope="col">Title</th><th scope="col">Type</th><th scope="col">Period</th><th scope="col">Status</th><th scope="col">Created By</th><th scope="col">Date</th><th scope="col">Actions</th></tr></thead>
                                        <tbody>
                                            ${reports.map(r => {
                                                const statusBadge = r.status === 'finalized' ? 'success' : r.status === 'draft' ? 'warning' : 'secondary';
                                                return `<tr>
                                                    <td><strong>${sanitizeHTML(r.report_title)}</strong></td>
                                                    <td><span class="badge bg-primary">${App.getLookupLabel('audit_report_type', r.report_type) || r.report_type}</span></td>
                                                    <td class="small">${r.period_start ? r.period_start + ' to ' + r.period_end : r.fiscal_year || 'N/A'}</td>
                                                    <td><span class="badge bg-${statusBadge}">${r.status}</span></td>
                                                    <td class="small">${sanitizeHTML(r.created_by_name)}</td>
                                                    <td class="small">${r.created_at?.split(' ')[0]}</td>
                                                    <td>
                                                        <button class="btn btn-sm btn-outline-primary me-1" onclick="App.viewAuditReport(${r.id})" title="View"><i class="bi bi-eye"></i></button>
                                                        <button class="btn btn-sm btn-outline-danger" onclick="App.deleteAuditReport(${r.id})" title="Delete"><i class="bi bi-trash"></i></button>
                                                    </td>
                                                </tr>`;
                                            }).join('')}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>`;

                    this._wireReportNav(container);
                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error loading audit reports: ${sanitizeHTML(e.message)}</div>`;
                }
            };

App._applyReportTypeSections = function (type) {
                const preset = this._reportTypeSections[type];
                if (!preset) return;
                const allIds = ['ar-sec-summary', 'ar-sec-collections', 'ar-sec-expenses', 'ar-sec-budget', 'ar-sec-delinquency', 'ar-sec-recon', 'ar-sec-bond-refunds'];
                const sectionMap = { 'ar-sec-summary': 'summary', 'ar-sec-collections': 'collections', 'ar-sec-expenses': 'expenses', 'ar-sec-budget': 'budget', 'ar-sec-delinquency': 'delinquency', 'ar-sec-recon': 'reconciliation', 'ar-sec-bond-refunds': 'bond_refunds' };
                allIds.forEach(id => {
                    const cb = document.getElementById(id);
                    // @ts-ignore
                    if (cb) cb.checked = preset.includes(sectionMap[id]);
                });
            };

App.showAuditReportBuilder = function (existingData) {
                const d = existingData || {};
                const ast = this.auditState;
                const existingSections = d.detail_data?.sections || [];
                const reportType = d.report_type || 'comprehensive';
                const sectionPreset = d.id ? existingSections : (this._reportTypeSections[reportType] || this._reportTypeSections.comprehensive);

                const body = `
                <form id="audit-report-form">
                    <div class="row g-3">
                        <div class="col-md-8"><label class="form-label">Report Title</label><input type="text" class="form-control" id="ar-title" value="${sanitizeHTML(d.report_title || 'Audit Report - ' + new Date().toLocaleDateString())}" required></div>
                        <div class="col-md-4"><label class="form-label">Report Type</label><select class="form-select" id="ar-type" onchange="App._onReportTypeChange(this.value)">${App.buildLookupOptionsHTML('audit_report_type', reportType)}</select></div>
                        <div class="col-md-4"><label class="form-label">Fiscal Year</label><input type="number" class="form-control" id="ar-year" value="${d.fiscal_year || ast.year}" min="2020" max="2030"></div>
                        <div class="col-md-4"><label class="form-label">Period Start</label><input type="date" class="form-control" id="ar-start" value="${d.period_start || ast.startDate}"></div>
                        <div class="col-md-4"><label class="form-label">Period End</label><input type="date" class="form-control" id="ar-end" value="${d.period_end || ast.endDate}"></div>
                        <div class="col-12"><hr><h6><i class="bi bi-card-checklist me-2"></i>Sections to Include</h6><p class="text-muted small mb-2">Sections are auto-selected based on report type.</p>
                            <div class="row g-2">
                                <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="ar-sec-summary" ${sectionPreset.includes('summary') ? 'checked' : ''}><label class="form-check-label">Executive Summary</label></div></div>
                                <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="ar-sec-collections" ${sectionPreset.includes('collections') ? 'checked' : ''}><label class="form-check-label">Collections Analysis</label></div></div>
                                <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="ar-sec-expenses" ${sectionPreset.includes('expenses') ? 'checked' : ''}><label class="form-check-label">Expense Analysis</label></div></div>
                                <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="ar-sec-budget" ${sectionPreset.includes('budget') ? 'checked' : ''}><label class="form-check-label">Budget Variance</label></div></div>
                                <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="ar-sec-delinquency" ${sectionPreset.includes('delinquency') ? 'checked' : ''}><label class="form-check-label">Delinquency Analysis</label></div></div>
                                <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="ar-sec-recon" ${sectionPreset.includes('reconciliation') ? 'checked' : ''}><label class="form-check-label">Reconciliation</label></div></div>
                                <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="ar-sec-bond-refunds" ${sectionPreset.includes('bond_refunds') ? 'checked' : ''}><label class="form-check-label">Bond Refunds</label></div></div>
                            </div>
                        </div>
                        <div class="col-12"><label class="form-label">Findings / Observations</label><textarea class="form-control" id="ar-findings" rows="4" placeholder="Enter audit findings and observations...">${sanitizeHTML(d.findings || '')}</textarea></div>
                        <div class="col-12"><label class="form-label">Recommendations</label><textarea class="form-control" id="ar-recommendations" rows="3" placeholder="Enter auditor recommendations...">${sanitizeHTML(d.recommendations || '')}</textarea></div>
                    </div>
                </form>`;

                this.renderModal({
                    id: 'audit-report-builder-modal',
                    title: '<i class="bi bi-journal-plus me-2"></i>' + (d.id ? 'Edit Audit Report' : 'Create Audit Report'),
                    body,
                    footer: `
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-outline-primary" onclick="App.generateAuditReport('draft')"><i class="bi bi-save me-1"></i>Save Draft</button>
                        <button type="button" class="btn btn-success" onclick="App.generateAuditReport('finalized')"><i class="bi bi-check-circle me-1"></i>Finalize & Save</button>`,
                    size: 'lg'
                });

                if (d.id) document.getElementById('audit-report-form').dataset.reportId = d.id;
            };

App._onReportTypeChange = function (type) {
                this._applyReportTypeSections(type);
                const titleInput = document.getElementById('ar-title');
                if (titleInput) {
                    const typeLabel = App.getLookupLabel('audit_report_type', type) || type;
                    // @ts-ignore
                    titleInput.value = `${typeLabel} Report - ${new Date().toLocaleDateString()}`;
                }
            };

App.generateAuditReport = async function (status) {
                const form = document.getElementById('audit-report-form');
                const reportId = form?.dataset.reportId || null;
                // @ts-ignore
                const year = document.getElementById('ar-year').value;
                // @ts-ignore
                const startDate = document.getElementById('ar-start').value;
                // @ts-ignore
                const endDate = document.getElementById('ar-end').value;
                // @ts-ignore
                const reportType = document.getElementById('ar-type').value;

                const sections = [];
                // @ts-ignore
                if (document.getElementById('ar-sec-summary')?.checked) sections.push('summary');
                // @ts-ignore
                if (document.getElementById('ar-sec-collections')?.checked) sections.push('collections');
                // @ts-ignore
                if (document.getElementById('ar-sec-expenses')?.checked) sections.push('expenses');
                // @ts-ignore
                if (document.getElementById('ar-sec-budget')?.checked) sections.push('budget');
                // @ts-ignore
                if (document.getElementById('ar-sec-delinquency')?.checked) sections.push('delinquency');
                // @ts-ignore
                if (document.getElementById('ar-sec-recon')?.checked) sections.push('reconciliation');
                // @ts-ignore
                if (document.getElementById('ar-sec-bond-refunds')?.checked) sections.push('bond_refunds');

                const saveBtn = document.querySelector('#audit-report-builder-modal .btn-success');
                const draftBtn = document.querySelector('#audit-report-builder-modal .btn-outline-primary');
                // @ts-ignore
                if (saveBtn) saveBtn.disabled = true;
                // @ts-ignore
                if (draftBtn) draftBtn.disabled = true;
                this.showNotification('Gathering report data... Please wait.', 'info');

                const summaryData = {};
                const detailData = { sections };

                if (sections.includes('summary')) {
                    const dashResult = await this.api('audit_dashboard_data', { year }, 'POST');
                    if (dashResult?.status === 'success') {
                        const dd = dashResult.data;
                        summaryData.total_collections = dd.total_collections;
                        summaryData.total_expenses = dd.total_expenses;
                        summaryData.net_income = dd.net_income;
                        summaryData.collection_rate = dd.collection_rate + '%';
                        summaryData.total_outstanding = dd.total_outstanding;
                        summaryData.delinquent_count = String(dd.delinquent_count);
                        summaryData.budget_utilization = dd.budget_utilization + '%';
                        summaryData.bonds_held_liability = dd.bonds_held_liability;
                        summaryData.total_bonds_refunded = dd.total_bonds_refunded;
                    }
                }
                if (sections.includes('collections')) {
                    const colResult = await this.api('audit_collections_detail', { start_date: startDate, end_date: endDate, group_by: 'monthly' }, 'POST');
                    if (colResult?.status === 'success') detailData.collections = { grand_total: colResult.data.grand_total, total_transactions: colResult.data.total_transactions, collections: colResult.data.collections, grouped: colResult.data.grouped, payment_types: colResult.data.payment_types };
                }
                if (sections.includes('expenses')) {
                    const expResult = await this.api('audit_expenses_detail', { start_date: startDate, end_date: endDate }, 'POST');
                    if (expResult?.status === 'success') detailData.expenses = { grand_total: expResult.data.grand_total, total_transactions: expResult.data.total_transactions, expenses: expResult.data.expenses, categories: expResult.data.categories, monthly: expResult.data.monthly };
                }
                if (sections.includes('budget')) {
                    const budgetResult = await this.api('audit_budget_variance', { year }, 'POST');
                    if (budgetResult?.status === 'success') detailData.budget = { total_budgeted: budgetResult.data.total_budgeted, total_actual: budgetResult.data.total_actual, total_variance: budgetResult.data.total_variance, total_unbudgeted: budgetResult.data.total_unbudgeted, budget_items: budgetResult.data.budget_items, unbudgeted_expenses: budgetResult.data.unbudgeted_expenses };
                }
                if (sections.includes('delinquency')) {
                    const delResult = await this.api('audit_delinquency_analysis', {}, 'POST');
                    if (delResult?.status === 'success') detailData.delinquency = { total_delinquent_properties: delResult.data.total_delinquent_properties, total_arrears_amount: delResult.data.total_arrears_amount, aging_distribution: delResult.data.aging_distribution, delinquents: delResult.data.delinquents };
                }
                if (sections.includes('reconciliation')) {
                    const reconResult = await this.api('audit_reconciliation_history', {}, 'POST');
                    if (reconResult?.status === 'success') detailData.reconciliation = { total_reconciliations: reconResult.data.total_reconciliations, total_variance: reconResult.data.total_variance, reconciliations: reconResult.data.reconciliations };
                }
                if (sections.includes('bond_refunds')) {
                    const bondResult = await this.api('audit_bond_refunds_detail', { start_date: startDate, end_date: endDate }, 'POST');
                    if (bondResult?.status === 'success') detailData.bond_refunds = { total_refunded: bondResult.data.total_refunded, total_forfeited: bondResult.data.total_forfeited, total_transactions: bondResult.data.total_transactions, bonds_collected_period: bondResult.data.bonds_collected_period, total_bonds_collected: bondResult.data.total_bonds_collected, bonds_held: bondResult.data.bonds_held, refunds: bondResult.data.refunds, type_breakdown: bondResult.data.type_breakdown };
                }

                // @ts-ignore
                const payload = { id: reportId, report_title: document.getElementById('ar-title').value, report_type: reportType, fiscal_year: year, period_start: startDate, period_end: endDate, summary_data: summaryData, detail_data: detailData, findings: document.getElementById('ar-findings').value, recommendations: document.getElementById('ar-recommendations').value, status };

                const result = await this.api('audit_save_report', payload, 'POST');
                // @ts-ignore
                if (saveBtn) saveBtn.disabled = false;
                // @ts-ignore
                if (draftBtn) draftBtn.disabled = false;

                if (result?.status === 'success') {
                    bootstrap.Modal.getInstance(document.getElementById('audit-report-builder-modal'))?.hide();
                    this.showNotification(status === 'finalized' ? 'Audit report finalized and saved!' : 'Audit report draft saved.', 'success');
                    if (this.financialReportsState.reportType === 'audit_reports') {
                        this.renderFinancialReportsPage(document.getElementById('main-content'));
                    }
                } else {
                    this.showNotification(result?.message || 'Failed to save report.', 'danger');
                }
            };

App.viewAuditReport = async function (id) {
                const result = await this.api('audit_get_report_detail', { id }, 'POST');
                if (!result || result.status !== 'success') { this.showNotification('Failed to load report.', 'danger'); return; }

                const r = result.data.report;
                const findings = result.data.findings || [];
                const notes = result.data.notes || [];
                const summary = r.summary_data || {};
                const detail = r.detail_data || {};
                // @ts-ignore
                const sections = detail.sections || [];
                const typeLabel = App.getLookupLabel('audit_report_type', r.report_type) || r.report_type;

                let body = `
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="badge bg-${r.status==='finalized'?'success':r.status==='draft'?'warning':'secondary'} fs-6">${r.status.toUpperCase()}</span>
                        <small class="text-muted">Created: ${r.created_at} by ${sanitizeHTML(r.created_by_name)}</small>
                    </div>
                    <h5>${sanitizeHTML(r.report_title)}</h5>
                    <p class="text-muted">Type: <span class="badge bg-primary">${typeLabel}</span> | Year: ${r.fiscal_year} | Period: ${r.period_start || 'N/A'} to ${r.period_end || 'N/A'}</p>
                </div>`;

                // Executive Summary
                if (Object.keys(summary).length > 0) {
                    body += `<h6><i class="bi bi-bar-chart me-2"></i>Executive Summary</h6><div class="row g-2 mb-3">${Object.entries(summary).map(([k, v]) => `<div class="col-md-4"><div class="card bg-light border-0 p-2"><small class="text-muted">${k.replace(/_/g,' ').replace(/\b\w/g,c=>c.toUpperCase())}</small><br><strong>${this._formatSummaryValue(k, v)}</strong></div></div>`).join('')}</div>`;
                }

                // Collections
                if (detail.collections) {
                    const col = detail.collections;
                    body += `<hr><h6><i class="bi bi-cash-stack me-2 text-success"></i>Collections Analysis</h6>`;
                    body += `<div class="row g-2 mb-2"><div class="col-md-6"><div class="card bg-success bg-opacity-10 border-0 p-2"><small class="text-muted">Total Collections</small><br><strong class="text-success">₱${this._formatNum(col.grand_total)}</strong></div></div><div class="col-md-6"><div class="card bg-primary bg-opacity-10 border-0 p-2"><small class="text-muted">Transactions</small><br><strong class="text-primary">${col.total_transactions}</strong></div></div></div>`;
                    if (col.collections?.length) {
                        const displayRows = col.collections.slice(0, 50);
                        body += `<div class="table-responsive" style="max-height:300px;overflow:auto"><table class="table table-sm table-hover mb-2"><thead class="table-light sticky-top"><tr><th scope="col">Date</th><th scope="col">OR #</th><th scope="col">Property</th><th scope="col">Owner</th><th scope="col">Type</th><th scope="col" class="text-end">Amount</th></tr></thead><tbody>${displayRows.map(c => `<tr><td class="small">${c.payment_date}</td><td class="small"><code>${sanitizeHTML(c.or_number || 'N/A')}</code></td><td class="small">Blk ${c.block} Lot ${c.lot}</td><td class="small">${sanitizeHTML(c.owner_name || 'N/A')}</td><td class="small">${this._beautifyLabel(c.payment_type)}</td><td class="text-end small fw-bold">₱${this._formatNum(c.amount)}</td></tr>`).join('')}</tbody><tfoot class="table-light"><tr><td colspan="5" class="fw-bold text-end">Grand Total:</td><td class="text-end fw-bold text-success">₱${this._formatNum(col.grand_total)}</td></tr></tfoot></table></div>`;
                        if (col.collections.length > 50) body += `<small class="text-muted">Showing 50 of ${col.collections.length} records.</small>`;
                    }
                }

                // Expenses
                if (detail.expenses) {
                    const exp = detail.expenses;
                    body += `<hr><h6><i class="bi bi-receipt me-2 text-danger"></i>Expense Analysis</h6>`;
                    body += `<div class="row g-2 mb-2"><div class="col-md-4"><div class="card bg-danger bg-opacity-10 border-0 p-2"><small class="text-muted">Total Expenses</small><br><strong class="text-danger">₱${this._formatNum(exp.grand_total)}</strong></div></div><div class="col-md-4"><div class="card bg-primary bg-opacity-10 border-0 p-2"><small class="text-muted">Categories</small><br><strong class="text-primary">${exp.categories?.length || 0}</strong></div></div><div class="col-md-4"><div class="card bg-info bg-opacity-10 border-0 p-2"><small class="text-muted">Transactions</small><br><strong class="text-info">${exp.total_transactions}</strong></div></div></div>`;
                    if (exp.categories?.length) {
                        body += `<table class="table table-sm mb-2"><thead class="table-light"><tr><th scope="col">Category</th><th scope="col" class="text-end">Amount</th><th scope="col" class="text-end">Txns</th><th scope="col" class="text-end">% of Total</th></tr></thead><tbody>${exp.categories.map(c => { const pct = exp.grand_total > 0 ? ((parseFloat(c.total) / exp.grand_total) * 100).toFixed(1) : 0; return `<tr><td>${this._beautifyLabel(c.category)}</td><td class="text-end">₱${this._formatNum(c.total)}</td><td class="text-end">${c.count}</td><td class="text-end">${pct}%</td></tr>`; }).join('')}</tbody></table>`;
                    }
                }

                // Budget Variance
                if (detail.budget) {
                    const bud = detail.budget;
                    body += `<hr><h6><i class="bi bi-clipboard-data me-2 text-primary"></i>Budget Variance Analysis</h6>`;
                    body += `<div class="row g-2 mb-2"><div class="col-md-3"><div class="card bg-primary bg-opacity-10 border-0 p-2"><small class="text-muted">Total Budget</small><br><strong class="text-primary">₱${this._formatNum(bud.total_budgeted)}</strong></div></div><div class="col-md-3"><div class="card bg-danger bg-opacity-10 border-0 p-2"><small class="text-muted">Total Actual</small><br><strong class="text-danger">₱${this._formatNum(bud.total_actual)}</strong></div></div><div class="col-md-3"><div class="card ${bud.total_variance > 0 ? 'bg-danger' : 'bg-success'} bg-opacity-10 border-0 p-2"><small class="text-muted">Variance</small><br><strong class="${bud.total_variance > 0 ? 'text-danger' : 'text-success'}">₱${this._formatNum(bud.total_variance)}</strong></div></div><div class="col-md-3"><div class="card bg-warning bg-opacity-10 border-0 p-2"><small class="text-muted">Unbudgeted</small><br><strong class="text-warning">₱${this._formatNum(bud.total_unbudgeted)}</strong></div></div></div>`;
                    if (bud.budget_items?.length) {
                        body += `<table class="table table-sm mb-2"><thead class="table-light"><tr><th scope="col">Category</th><th scope="col" class="text-end">Budget</th><th scope="col" class="text-end">Actual</th><th scope="col" class="text-end">Variance</th><th scope="col">Status</th></tr></thead><tbody>${bud.budget_items.map(i => { const va = parseFloat(i.variance_amount); const badge = va > 0 ? '<span class="badge bg-danger">Over</span>' : va < 0 ? '<span class="badge bg-success">Under</span>' : '<span class="badge bg-secondary">On Track</span>'; return `<tr><td>${this._beautifyLabel(i.category)}</td><td class="text-end">₱${this._formatNum(i.budgeted_amount)}</td><td class="text-end">₱${this._formatNum(i.actual_amount)}</td><td class="text-end fw-bold ${va > 0 ? 'text-danger' : 'text-success'}">₱${this._formatNum(va)}</td><td>${badge}</td></tr>`; }).join('')}</tbody></table>`;
                    }
                }

                // Delinquency
                if (detail.delinquency) {
                    const del = detail.delinquency;
                    body += `<hr><h6><i class="bi bi-exclamation-triangle me-2 text-danger"></i>Delinquency Analysis</h6>`;
                    body += `<div class="row g-2 mb-2"><div class="col-md-4"><div class="card bg-danger bg-opacity-10 border-0 p-2"><small class="text-muted">Delinquent Properties</small><br><strong class="text-danger">${del.total_delinquent_properties}</strong></div></div><div class="col-md-4"><div class="card bg-warning bg-opacity-10 border-0 p-2"><small class="text-muted">Total Arrears</small><br><strong class="text-warning">₱${this._formatNum(del.total_arrears_amount)}</strong></div></div><div class="col-md-4"><div class="card bg-info bg-opacity-10 border-0 p-2"><small class="text-muted">Avg Arrears / Property</small><br><strong class="text-info">₱${del.total_delinquent_properties > 0 ? this._formatNum(del.total_arrears_amount / del.total_delinquent_properties) : '0.00'}</strong></div></div></div>`;
                    if (del.aging_distribution) {
                        body += `<h6 class="mt-2 small fw-bold">Aging Distribution</h6><table class="table table-sm mb-2"><thead class="table-light"><tr><th scope="col">Aging Bucket</th><th scope="col" class="text-end">Properties</th></tr></thead><tbody>${Object.entries(del.aging_distribution).map(([bucket, count]) => { const color = bucket.includes('12+') ? 'danger' : bucket.includes('7-12') ? 'warning' : bucket.includes('4-6') ? 'info' : 'success'; return `<tr><td><span class="badge bg-${color}">${bucket}</span></td><td class="text-end fw-bold">${count}</td></tr>`; }).join('')}</tbody></table>`;
                    }
                    if (del.delinquents?.length) {
                        const displayDel = del.delinquents.slice(0, 30);
                        body += `<div class="table-responsive" style="max-height:250px;overflow:auto"><table class="table table-sm table-hover mb-2"><thead class="table-light sticky-top"><tr><th scope="col">Property</th><th scope="col">Owner</th><th scope="col" class="text-end">Unpaid Months</th><th scope="col" class="text-end">Total Arrears</th><th scope="col">Oldest Unpaid</th></tr></thead><tbody>${displayDel.map(d => `<tr><td class="small">Blk ${d.block} Lot ${d.lot}</td><td class="small">${sanitizeHTML(d.owner_name)}</td><td class="text-end"><span class="badge ${parseInt(d.unpaid_months) >= 6 ? 'bg-danger' : 'bg-warning text-dark'}">${d.unpaid_months}</span></td><td class="text-end small fw-bold text-danger">₱${this._formatNum(d.total_arrears)}</td><td class="small">${d.oldest_unpaid || 'N/A'}</td></tr>`).join('')}</tbody></table></div>`;
                        if (del.delinquents.length > 30) body += `<small class="text-muted">Showing 30 of ${del.delinquents.length} properties.</small>`;
                    }
                }

                // Reconciliation
                if (detail.reconciliation) {
                    const rec = detail.reconciliation;
                    body += `<hr><h6><i class="bi bi-check2-square me-2 text-success"></i>Reconciliation</h6>`;
                    body += `<div class="row g-2 mb-2"><div class="col-md-6"><div class="card bg-success bg-opacity-10 border-0 p-2"><small class="text-muted">Total Reconciliations</small><br><strong class="text-success">${rec.total_reconciliations}</strong></div></div><div class="col-md-6"><div class="card ${rec.total_variance > 0.01 ? 'bg-danger' : 'bg-success'} bg-opacity-10 border-0 p-2"><small class="text-muted">Total Variance</small><br><strong class="${rec.total_variance > 0.01 ? 'text-danger' : 'text-success'}">₱${this._formatNum(rec.total_variance)}</strong></div></div></div>`;
                    if (rec.reconciliations?.length) {
                        body += `<table class="table table-sm mb-2"><thead class="table-light"><tr><th scope="col">Date</th><th scope="col">By</th><th scope="col" class="text-end">Recorded</th><th scope="col" class="text-end">Physical</th><th scope="col" class="text-end">Variance</th></tr></thead><tbody>${rec.reconciliations.map(r => `<tr><td class="small">${r.reconciliation_date?.split(' ')[0] || 'N/A'}</td><td class="small">${sanitizeHTML(r.reconciled_by)}</td><td class="text-end small">₱${this._formatNum(r.recorded_total)}</td><td class="text-end small">₱${this._formatNum(r.physical_count)}</td><td class="text-end small ${parseFloat(r.variance) > 0.01 ? 'text-danger fw-bold' : 'text-success'}">₱${this._formatNum(r.variance)}</td></tr>`).join('')}</tbody></table>`;
                    }
                }

                // Bond Refunds
                if (detail.bond_refunds) {
                    const bond = detail.bond_refunds;
                    body += `<hr><h6><i class="bi bi-shield-check me-2 text-info"></i>Bond Refunds & Forfeitures</h6>`;
                    body += `<div class="row g-2 mb-2"><div class="col-md-3"><div class="card bg-info bg-opacity-10 border-0 p-2"><small class="text-muted">Bonds Collected</small><br><strong class="text-info">₱${this._formatNum(bond.bonds_collected_period)}</strong></div></div><div class="col-md-3"><div class="card bg-warning bg-opacity-10 border-0 p-2"><small class="text-muted">Total Refunded</small><br><strong class="text-warning">₱${this._formatNum(bond.total_refunded)}</strong></div></div><div class="col-md-3"><div class="card bg-danger bg-opacity-10 border-0 p-2"><small class="text-muted">Total Forfeited</small><br><strong class="text-danger">₱${this._formatNum(bond.total_forfeited)}</strong></div></div><div class="col-md-3"><div class="card bg-primary bg-opacity-10 border-0 p-2"><small class="text-muted">Bonds Held</small><br><strong class="text-primary">₱${this._formatNum(bond.bonds_held)}</strong></div></div></div>`;
                    if (bond.type_breakdown?.length) {
                        body += `<h6 class="mt-2 small fw-bold">Breakdown by Bond Type</h6><table class="table table-sm mb-2"><thead class="table-light"><tr><th scope="col">Bond Type</th><th scope="col" class="text-end">Refunded</th><th scope="col" class="text-end">Forfeited</th><th scope="col" class="text-end">Transactions</th></tr></thead><tbody>${bond.type_breakdown.map(t => `<tr><td>${this._beautifyLabel(t.bond_type)}</td><td class="text-end">₱${this._formatNum(t.refunded)}</td><td class="text-end">₱${this._formatNum(t.forfeited)}</td><td class="text-end">${t.transactions}</td></tr>`).join('')}</tbody></table>`;
                    }
                    if (bond.refunds?.length) {
                        const displayRows = bond.refunds.slice(0, 50);
                        body += `<div class="table-responsive" style="max-height:300px;overflow:auto"><table class="table table-sm table-hover mb-2"><thead class="table-light sticky-top"><tr><th scope="col">Date</th><th scope="col">Property</th><th scope="col">Owner</th><th scope="col">Bond Type</th><th scope="col">Bond Paid</th><th scope="col">Disposition</th><th scope="col" class="text-end">Amount</th></tr></thead><tbody>${displayRows.map(r => { const dispBadge = r.disposition === 'forfeiture' ? '<span class="badge bg-danger">Forfeited</span>' : '<span class="badge bg-success">Refunded</span>'; return `<tr><td class="small">${r.refund_date}</td><td class="small">Blk ${r.block} Lot ${r.lot}</td><td class="small">${sanitizeHTML(r.owner_name || 'N/A')}</td><td class="small">${this._beautifyLabel(r.bond_type)}</td><td class="text-end small">₱${this._formatNum(r.bond_paid)}</td><td>${dispBadge}</td><td class="text-end small fw-bold">₱${this._formatNum(r.refund_amount)}</td></tr>`; }).join('')}</tbody><tfoot class="table-light"><tr><td colspan="6" class="fw-bold text-end">Total Outflow:</td><td class="text-end fw-bold text-warning">₱${this._formatNum(bond.total_refunded + bond.total_forfeited)}</td></tr></tfoot></table></div>`;
                        if (bond.refunds.length > 50) body += `<small class="text-muted">Showing 50 of ${bond.refunds.length} records.</small>`;
                    }
                }

                // Legacy fallback
                if (!detail.collections && !detail.expenses && !detail.budget && !detail.delinquency && !detail.reconciliation && !detail.bond_refunds && Object.keys(summary).length === 0) {
                    body += `<div class="alert alert-info"><i class="bi bi-info-circle me-2"></i>This report was created before detail data capture was implemented.</div>`;
                }

                if (r.findings) body += `<hr><h6><i class="bi bi-search me-2"></i>Findings</h6><div class="bg-light p-3 rounded mb-3">${sanitizeHTML(r.findings).replace(/\n/g,'<br>')}</div>`;
                if (r.recommendations) body += `<h6><i class="bi bi-lightbulb me-2"></i>Recommendations</h6><div class="bg-light p-3 rounded mb-3">${sanitizeHTML(r.recommendations).replace(/\n/g,'<br>')}</div>`;

                if (findings.length > 0) {
                    body += `<h6><i class="bi bi-flag me-2"></i>Audit Findings (${findings.length})</h6><table class="table table-sm mb-3"><thead><tr><th scope="col">Severity</th><th scope="col">Title</th><th scope="col">Impact</th><th scope="col">Status</th></tr></thead><tbody>${findings.map(f => { const sColor = App.getLookupBadgeColor('audit_finding_severity', f.severity); return `<tr><td><span class="badge bg-${sColor}">${f.severity}</span></td><td>${sanitizeHTML(f.title)}</td><td>${f.amount_impact ? '₱' + this._formatNum(f.amount_impact) : '-'}</td><td>${f.status}</td></tr>`; }).join('')}</tbody></table>`;
                }
                if (notes.length > 0) {
                    body += `<h6><i class="bi bi-sticky me-2"></i>Notes</h6>${notes.map(n => `<div class="bg-light p-2 rounded mb-1"><small class="text-muted">${n.author_name} - ${n.created_at}</small><br>${sanitizeHTML(n.note_text)}</div>`).join('')}`;
                }

                this._currentViewedReport = r;

                this.renderModal({
                    id: 'audit-report-view-modal',
                    title: '<i class="bi bi-journal-text me-2"></i>Audit Report',
                    body,
                    footer: `
                        <button class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button class="btn btn-outline-primary" onclick="App._exportSavedReportPDF(${r.id})"><i class="bi bi-file-pdf me-1"></i>Export PDF</button>
                        <button class="btn btn-outline-success" onclick="App._exportSavedReportCSV(${r.id})"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV</button>
                        <button class="btn btn-outline-info" onclick="App._exportSavedReportDOCX(${r.id})"><i class="bi bi-file-word me-1"></i>Export DOCX</button>`,
                    size: 'xl'
                });
            };

App.deleteAuditReport = async function (id) {
                if (!await App.notify.confirm('Are you sure you want to delete this audit report?')) return;
                const result = await this.api('audit_delete_report', { id }, 'POST');
                if (result?.status === 'success') {
                    this.showNotification('Report deleted.', 'success');
                    if (this.financialReportsState.reportType === 'audit_reports') {
                        this.renderFinancialReportsPage(document.getElementById('main-content'));
                    }
                } else {
                    this.showNotification(result?.message || 'Failed to delete.', 'danger');
                }
            };

App._exportAuditBudgetCSV = function () {
                const data = this.auditState._budgetData;
                if (!data?.budget_items?.length) { this.showNotification('No data to export.', 'warning'); return; }
                this.exportDataToCSV(data.budget_items, [
                    { header: 'Category', key: 'category' }, { header: 'Budget', key: 'budgeted_amount' },
                    { header: 'Actual', key: 'actual_amount' }, { header: 'Variance', key: 'variance_amount' },
                    { header: 'Variance %', key: 'variance_pct' }, { header: 'Transactions', key: 'transaction_count' }
                ], `Budget_Variance_${data.year}.csv`);
            };

App._exportAuditReconCSV = function () {
                const data = this.auditState._reconData;
                if (!data?.reconciliations?.length) { this.showNotification('No data to export.', 'warning'); return; }
                this.exportDataToCSV(data.reconciliations, [
                    { header: 'Date', key: 'reconciliation_date' }, { header: 'Reconciled By', key: 'reconciled_by' },
                    { header: 'Recorded Total', key: 'recorded_total' }, { header: 'Physical Count', key: 'physical_count' },
                    { header: 'Variance', key: 'variance' }, { header: 'Payments', key: 'payment_count' }, { header: 'Notes', key: 'notes' }
                ], `Reconciliation_History.csv`);
            };

App._exportAuditBudgetPDF = async function () {
                const data = this.auditState._budgetData;
                if (!data?.budget_items?.length) { this.showNotification('No data to export.', 'warning'); return; }
                await this._triggerAuditPDFExport('Budget Variance Report - ' + data.year, {
                    summary: { 'Total Budget': data.total_budgeted, 'Total Actual': data.total_actual, 'Total Variance': data.total_variance, 'Unbudgeted Expenses': data.total_unbudgeted },
                    tables: [{ title: 'Budget vs Actual Analysis', headers: ['Category', 'Budget', 'Actual', 'Variance', 'Variance %'], rows: data.budget_items.map(i => [this._beautifyLabel(i.category), i.budgeted_amount, i.actual_amount, i.variance_amount, i.variance_pct + '%']) }]
                });
            };

App._exportAuditBudgetDOCX = function () { this._generateDOCXFromTab('Budget Variance Report', this.auditState._budgetData, 'budget'); };

App._exportSavedReportCSV = function (id) {
                this.api('audit_get_report_detail', { id }, 'POST').then(result => {
                    if (!result || result.status !== 'success') { this.showNotification('Failed to load report data.', 'warning'); return; }
                    const report = result.data.report;
                    const detail = report.detail_data || {};
                    const summary = report.summary_data || {};

                    if (detail.collections?.collections?.length) {
                        this.exportDataToCSV(detail.collections.collections, [{ header: 'Date', key: 'payment_date' }, { header: 'OR Number', key: 'or_number' }, { header: 'Block', key: 'block' }, { header: 'Lot', key: 'lot' }, { header: 'Owner', key: 'owner_name' }, { header: 'Payment Type', key: 'payment_type' }, { header: 'Amount', key: 'amount' }], `Report_Collections_${id}.csv`);
                    } else if (detail.bond_refunds?.refunds?.length) {
                        this.exportDataToCSV(detail.bond_refunds.refunds, [{ header: 'Refund Date', key: 'refund_date' }, { header: 'Block', key: 'block' }, { header: 'Lot', key: 'lot' }, { header: 'Owner', key: 'owner_name' }, { header: 'Bond Type', key: 'bond_type' }, { header: 'Bond Paid', key: 'bond_paid' }, { header: 'Disposition', key: 'disposition' }, { header: 'Refund Amount', key: 'refund_amount' }], `Report_Bonds_${id}.csv`);
                    } else if (detail.expenses?.expenses?.length) {
                        this.exportDataToCSV(detail.expenses.expenses, [{ header: 'Date', key: 'expense_date' }, { header: 'Category', key: 'category' }, { header: 'Description', key: 'description' }, { header: 'Vendor', key: 'vendor' }, { header: 'Amount', key: 'amount' }], `Report_Expenses_${id}.csv`);
                    } else if (detail.budget?.budget_items?.length) {
                        this.exportDataToCSV(detail.budget.budget_items, [{ header: 'Category', key: 'category' }, { header: 'Budgeted', key: 'budgeted_amount' }, { header: 'Actual', key: 'actual_amount' }, { header: 'Variance', key: 'variance_amount' }, { header: 'Variance %', key: 'variance_pct' }], `Report_Budget_${id}.csv`);
                    } else if (detail.delinquency?.delinquents?.length) {
                        this.exportDataToCSV(detail.delinquency.delinquents, [{ header: 'Block', key: 'block' }, { header: 'Lot', key: 'lot' }, { header: 'Owner', key: 'owner_name' }, { header: 'Unpaid Months', key: 'unpaid_months' }, { header: 'Total Arrears', key: 'total_arrears' }], `Report_Delinquency_${id}.csv`);
                    } else {
                        const rows = Object.entries(summary).map(([k, v]) => ({ label: k.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()), value: v }));
                        this.exportDataToCSV(rows, [{ header: 'Metric', key: 'label' }, { header: 'Value', key: 'value' }], `Report_${id}.csv`);
                    }
                });
            };

App._exportSavedReportPDF = async function (id) {
                const result = await this.api('audit_get_report_detail', { id }, 'POST');
                if (!result || result.status !== 'success') { this.showNotification('Failed to load report.', 'danger'); return; }
                const r = result.data.report;
                const summary = r.summary_data || {};
                const detail = r.detail_data || {};
                const formattedSummary = {};
                for (const [k, v] of Object.entries(summary)) formattedSummary[k.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase())] = v;
                const tables = [];
                if (detail.collections?.collections?.length) tables.push({ title: 'Collections Detail', headers: ['Date', 'OR #', 'Property', 'Owner', 'Type', 'Amount'], rows: detail.collections.collections.map(c => [c.payment_date, c.or_number || 'N/A', `Blk ${c.block} Lot ${c.lot}`, c.owner_name || '', this._beautifyLabel(c.payment_type), c.amount]) });
                if (detail.expenses?.categories?.length) tables.push({ title: 'Expense Category Breakdown', headers: ['Category', 'Amount', 'Transactions'], rows: detail.expenses.categories.map(c => [this._beautifyLabel(c.category), c.total, c.count]) });
                if (detail.budget?.budget_items?.length) tables.push({ title: 'Budget vs Actual', headers: ['Category', 'Budget', 'Actual', 'Variance', 'Variance %'], rows: detail.budget.budget_items.map(i => [this._beautifyLabel(i.category), i.budgeted_amount, i.actual_amount, i.variance_amount, i.variance_pct + '%']) });
                if (detail.delinquency?.delinquents?.length) tables.push({ title: 'Delinquent Properties', headers: ['Property', 'Owner', 'Unpaid Months', 'Total Arrears', 'Oldest Unpaid'], rows: detail.delinquency.delinquents.map(d => [`Blk ${d.block} Lot ${d.lot}`, d.owner_name, d.unpaid_months, d.total_arrears, d.oldest_unpaid || 'N/A']) });
                if (detail.reconciliation?.reconciliations?.length) tables.push({ title: 'Reconciliation History', headers: ['Date', 'By', 'Recorded', 'Physical', 'Variance'], rows: detail.reconciliation.reconciliations.map(r => [r.reconciliation_date?.split(' ')[0] || 'N/A', r.reconciled_by || '', r.recorded_total, r.physical_count, r.variance]) });
                if (detail.bond_refunds?.refunds?.length) tables.push({ title: 'Bond Refunds & Forfeitures', headers: ['Date', 'Property', 'Owner', 'Bond Type', 'Bond Paid', 'Disposition', 'Amount'], rows: detail.bond_refunds.refunds.map(r => [r.refund_date, `Blk ${r.block} Lot ${r.lot}`, r.owner_name || '', this._beautifyLabel(r.bond_type), r.bond_paid, r.disposition === 'forfeiture' ? 'Forfeited' : 'Refunded', r.refund_amount]) });
                await this._triggerAuditPDFExport(r.report_title, { period_start: r.period_start, period_end: r.period_end, summary: formattedSummary, findings: r.findings, recommendations: r.recommendations, tables });
            };

App._exportSavedReportDOCX = function (id) {
                this.api('audit_get_report_detail', { id }, 'POST').then(result => {
                    if (result?.status === 'success') this._generateDOCXFromSavedReport(result.data.report);
                });
            };

App._triggerAuditPDFExport = async function (title, reportData) {
                try {
                    const esc = (v) => this.sanitizeHTML(String(v ?? ''));
                    const data = reportData || {};
                    let html = `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${esc(title)}</title>
<style>body{font-family:Calibri,Arial,sans-serif;font-size:11pt;padding:24px;color:#222}
h1{font-size:18pt;border-bottom:2px solid #065f46;padding-bottom:6px}
h2{font-size:13pt;color:#065f46;margin-top:20px}
table{border-collapse:collapse;width:100%;margin-top:8px}
th,td{border:1px solid #ccc;padding:6px 8px;font-size:10pt}
th{background:#f0f0f0;text-align:left}
.meta{color:#555;margin:8px 0 16px}
@media print{body{padding:0}}</style></head><body>`;
                    html += `<h1>${esc(title)}</h1><p class="meta">Generated ${esc(new Date().toLocaleString())}</p>`;
                    if (data.period_start || data.period_end) {
                        html += `<p class="meta">Period: ${esc(data.period_start || '')} – ${esc(data.period_end || '')}</p>`;
                    }
                    if (data.summary) {
                        html += `<h2>Summary</h2><div>${typeof data.summary === 'string' ? data.summary : esc(JSON.stringify(data.summary))}</div>`;
                    }
                    if (data.findings) {
                        html += `<h2>Findings</h2><div>${typeof data.findings === 'string' ? data.findings : esc(JSON.stringify(data.findings))}</div>`;
                    }
                    if (data.recommendations) {
                        html += `<h2>Recommendations</h2><div>${typeof data.recommendations === 'string' ? data.recommendations : esc(JSON.stringify(data.recommendations))}</div>`;
                    }
                    (data.tables || []).forEach((table) => {
                        html += `<h2>${esc(table.title || 'Table')}</h2><table><thead><tr>${(table.headers || []).map((h) => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>`;
                        (table.rows || []).forEach((row) => {
                            html += `<tr>${(row || []).map((cell) => `<td>${esc(cell)}</td>`).join('')}</tr>`;
                        });
                        html += `</tbody></table>`;
                    });
                    html += `</body></html>`;
                    const w = window.open('', '_blank');
                    if (!w) {
                        this.showNotification('Allow pop-ups to export the PDF.', 'warning');
                        return;
                    }
                    w.document.write(html);
                    w.document.close();
                    w.focus();
                    w.print();
                    this.showNotification('Use Print → Save as PDF to download.', 'success');
                } catch (e) { this.showNotification('PDF export error: ' + e.message, 'danger'); }
            };

App._generateDOCXFromTab = function (title, data, type) {
                if (!data) { this.showNotification('No data to export.', 'warning'); return; }
                let html = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><title>${title}</title><style>body{font-family:Calibri,Arial,sans-serif;font-size:11pt;}h1{font-size:18pt;color:#333;border-bottom:2px solid #0066cc;padding-bottom:5px;}h2{font-size:14pt;color:#0066cc;margin-top:20px;}table{border-collapse:collapse;width:100%;margin-top:10px;}th,td{border:1px solid #ccc;padding:6px 8px;font-size:10pt;}th{background-color:#f0f0f0;font-weight:bold;}.text-right{text-align:right;}.summary-box{background:#f9f9f9;padding:10px;margin:10px 0;border-left:4px solid #0066cc;}</style></head><body>`;
                html += `<h1>${title}</h1><p>Generated: ${new Date().toLocaleString()}</p><p>Fiscal Year: ${this.auditState.year}</p>`;
                if (type === 'budget' && data.budget_items) {
                    html += `<div class="summary-box"><strong>Total Budget:</strong> ₱${this._formatNum(data.total_budgeted)} | <strong>Total Actual:</strong> ₱${this._formatNum(data.total_actual)} | <strong>Variance:</strong> ₱${this._formatNum(data.total_variance)}</div>`;
                    html += `<h2>Budget vs Actual</h2><table><tr><th scope="col">Category</th><th scope="col" class="text-right">Budget</th><th scope="col" class="text-right">Actual</th><th scope="col" class="text-right">Variance</th><th scope="col" class="text-right">Variance %</th></tr>`;
                    data.budget_items.forEach(i => { html += `<tr><td>${this._beautifyLabel(i.category)}</td><td class="text-right">${parseFloat(i.budgeted_amount).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${parseFloat(i.actual_amount).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${parseFloat(i.variance_amount).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${i.variance_pct}%</td></tr>`; });
                    html += `</table>`;
                }
                html += `</body></html>`;
                this._downloadDOCX(html, title);
            };

App._generateDOCXFromSavedReport = function (report) {
                const summary = report.summary_data || {};
                const detail = report.detail_data || {};
                let html = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><title>${report.report_title}</title><style>body{font-family:Calibri,Arial;font-size:11pt;}h1{font-size:18pt;border-bottom:2px solid #0066cc;padding-bottom:5px;}h2{font-size:14pt;color:#0066cc;margin-top:20px;}table{border-collapse:collapse;width:100%;margin-top:10px;}th,td{border:1px solid #ccc;padding:6px 8px;font-size:10pt;}th{background-color:#f0f0f0;font-weight:bold;}.text-right{text-align:right;}.summary-box{background:#f9f9f9;padding:10px;margin:10px 0;border-left:4px solid #0066cc;}</style></head><body>`;
                html += `<h1>${report.report_title}</h1>`;
                html += `<p><strong>Type:</strong> ${App.getLookupLabel('audit_report_type', report.report_type) || report.report_type} | <strong>Year:</strong> ${report.fiscal_year} | <strong>Status:</strong> ${report.status}</p>`;
                html += `<p><strong>Period:</strong> ${report.period_start || 'N/A'} to ${report.period_end || 'N/A'}</p><p><strong>Generated:</strong> ${new Date().toLocaleString()}</p>`;
                if (Object.keys(summary).length > 0) { html += `<h2>Executive Summary</h2><div class="summary-box">`; for (const [k, v] of Object.entries(summary)) { html += `<p><strong>${k.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase())}:</strong> ${this._formatSummaryValue(k, v)}</p>`; } html += `</div>`; }
                if (detail.collections) { const col = detail.collections; html += `<h2>Collections Analysis</h2><div class="summary-box"><strong>Total:</strong> ₱${this._formatNum(col.grand_total)} | <strong>Txns:</strong> ${col.total_transactions}</div>`; if (col.collections?.length) { html += `<table><tr><th scope="col">Date</th><th scope="col">OR #</th><th scope="col">Property</th><th scope="col">Owner</th><th scope="col">Type</th><th scope="col" class="text-right">Amount</th></tr>`; col.collections.forEach(c => { html += `<tr><td>${c.payment_date}</td><td>${c.or_number||'N/A'}</td><td>Blk ${c.block} Lot ${c.lot}</td><td>${c.owner_name||''}</td><td>${this._beautifyLabel(c.payment_type)}</td><td class="text-right">${parseFloat(c.amount).toLocaleString('en',{minimumFractionDigits:2})}</td></tr>`; }); html += `</table>`; } }
                if (detail.expenses) { const exp = detail.expenses; html += `<h2>Expense Analysis</h2><div class="summary-box"><strong>Total:</strong> ₱${this._formatNum(exp.grand_total)}</div>`; if (exp.categories?.length) { html += `<table><tr><th scope="col">Category</th><th scope="col" class="text-right">Total</th><th scope="col" class="text-right">Txns</th></tr>`; exp.categories.forEach(c => { html += `<tr><td>${this._beautifyLabel(c.category)}</td><td class="text-right">${parseFloat(c.total).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${c.count}</td></tr>`; }); html += `</table>`; } }
                if (detail.budget) { const bud = detail.budget; html += `<h2>Budget Variance</h2><div class="summary-box"><strong>Budget:</strong> ₱${this._formatNum(bud.total_budgeted)} | <strong>Actual:</strong> ₱${this._formatNum(bud.total_actual)} | <strong>Variance:</strong> ₱${this._formatNum(bud.total_variance)}</div>`; if (bud.budget_items?.length) { html += `<table><tr><th scope="col">Category</th><th scope="col" class="text-right">Budget</th><th scope="col" class="text-right">Actual</th><th scope="col" class="text-right">Variance</th><th scope="col" class="text-right">%</th></tr>`; bud.budget_items.forEach(i => { html += `<tr><td>${this._beautifyLabel(i.category)}</td><td class="text-right">${parseFloat(i.budgeted_amount).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${parseFloat(i.actual_amount).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${parseFloat(i.variance_amount).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${i.variance_pct}%</td></tr>`; }); html += `</table>`; } }
                if (detail.delinquency) { const del = detail.delinquency; html += `<h2>Delinquency</h2><div class="summary-box"><strong>Properties:</strong> ${del.total_delinquent_properties} | <strong>Arrears:</strong> ₱${this._formatNum(del.total_arrears_amount)}</div>`; if (del.delinquents?.length) { html += `<table><tr><th scope="col">Property</th><th scope="col">Owner</th><th scope="col" class="text-right">Months</th><th scope="col" class="text-right">Arrears</th></tr>`; del.delinquents.forEach(d => { html += `<tr><td>Blk ${d.block} Lot ${d.lot}</td><td>${d.owner_name||''}</td><td class="text-right">${d.unpaid_months}</td><td class="text-right">₱${parseFloat(d.total_arrears).toLocaleString('en',{minimumFractionDigits:2})}</td></tr>`; }); html += `</table>`; } }
                if (detail.reconciliation) { const rec = detail.reconciliation; html += `<h2>Reconciliation</h2><div class="summary-box"><strong>Total:</strong> ${rec.total_reconciliations} | <strong>Variance:</strong> ₱${this._formatNum(rec.total_variance)}</div>`; if (rec.reconciliations?.length) { html += `<table><tr><th scope="col">Date</th><th scope="col">By</th><th scope="col" class="text-right">Recorded</th><th scope="col" class="text-right">Physical</th><th scope="col" class="text-right">Variance</th></tr>`; rec.reconciliations.forEach(r => { html += `<tr><td>${r.reconciliation_date?.split(' ')[0]||'N/A'}</td><td>${r.reconciled_by||''}</td><td class="text-right">${parseFloat(r.recorded_total).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${parseFloat(r.physical_count).toLocaleString('en',{minimumFractionDigits:2})}</td><td class="text-right">${parseFloat(r.variance).toLocaleString('en',{minimumFractionDigits:2})}</td></tr>`; }); html += `</table>`; } }
                if (detail.bond_refunds) { const bond = detail.bond_refunds; html += `<h2>Bond Refunds</h2><div class="summary-box"><strong>Refunded:</strong> ₱${this._formatNum(bond.total_refunded)} | <strong>Forfeited:</strong> ₱${this._formatNum(bond.total_forfeited)}</div>`; if (bond.refunds?.length) { html += `<table><tr><th scope="col">Date</th><th scope="col">Property</th><th scope="col">Owner</th><th scope="col">Type</th><th scope="col" class="text-right">Amount</th><th scope="col">Disposition</th></tr>`; bond.refunds.forEach(r => { html += `<tr><td>${r.refund_date}</td><td>Blk ${r.block} Lot ${r.lot}</td><td>${r.owner_name||''}</td><td>${this._beautifyLabel(r.bond_type)}</td><td class="text-right">${parseFloat(r.refund_amount).toLocaleString('en',{minimumFractionDigits:2})}</td><td>${r.disposition === 'forfeiture' ? 'Forfeited' : 'Refunded'}</td></tr>`; }); html += `</table>`; } }
                if (report.findings) html += `<h2>Findings</h2><p>${report.findings.replace(/\n/g, '<br>')}</p>`;
                if (report.recommendations) html += `<h2>Recommendations</h2><p>${report.recommendations.replace(/\n/g, '<br>')}</p>`;
                html += `<br><br><p>_________________________&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;_________________________</p><p>Prepared by&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Reviewed by</p>`;
                html += `</body></html>`;
                this._downloadDOCX(html, report.report_title);
            };

App._downloadDOCX = function (htmlContent, title) {
                const blob = new Blob(['\ufeff' + htmlContent], { type: 'application/msword' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a'); a.href = url;
                a.download = title.replace(/[^a-zA-Z0-9 ]/g, '').replace(/\s+/g, '_') + '.doc';
                document.body.appendChild(a); a.click(); document.body.removeChild(a);
                URL.revokeObjectURL(url);
                this.showNotification('DOCX exported successfully!', 'success');
            };

App._formatNum = function (val) {
                return parseFloat(val || 0).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            };

App._beautifyLabel = function (str) {
                if (!str) return '';
                return str.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
            };

App._formatSummaryValue = function (key, val) {
                if (typeof val === 'string') return val;
                if (typeof val !== 'number') return val ?? '-';
                const k = key.toLowerCase();
                if (k.includes('rate') || k.includes('utilization')) return val + '%';
                // @ts-ignore
                if (k.includes('count') || k.includes('properties') || k.includes('reconciliation') || k.includes('months') || k.includes('unreconciled')) return parseInt(val).toLocaleString('en');
                return '₱' + this._formatNum(val);
            };
