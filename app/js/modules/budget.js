// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Annual budget vs actual, setup modal, charts.
 */
App.renderBudgetPage = async function (container) {
                if (!this.isModuleEnabled('budget')) return this.renderModuleDisabled(container, 'budget');
    if (!this.hasAccess('budget')) return this.renderAccessDenied(container);

    const currentYear = this.budgetState.currentYear;
    const canEdit = this.hasAccess('budget_edit');
    const canDelete = this.hasAccess('budget_delete');

    const [data, reportResult] = await Promise.all([
        this.api('get_data', { type: 'budget', year: currentYear }, 'GET'),
        this.api('budget_vs_actual', { year: currentYear }, 'GET').catch(() => null)
    ]);
    if (!data) return;

    this.budgetState.allData = data.data;
    const budgetAnalysis = reportResult?.data || [];

    // Category icon map
    const CAT_ICONS = {
        'Utilities': 'lightning-charge', 'Maintenance': 'tools', 'Security': 'shield-lock',
        'Administrative': 'briefcase', 'Capital': 'building', 'Miscellaneous': 'three-dots',
        'Garbage Collection': 'trash3', 'SOA Distribution': 'envelope', 'Grasscutting / Grounds': 'flower1',
        'Guards Overtime': 'person-badge', 'Security Equipment': 'camera-video', 'CCTV / Safety Projects': 'camera',
        'Supplies': 'box-seam', 'Bills & Subscriptions': 'credit-card2-front'
    };
    const CAT_COLORS = ['#0d6efd','#6f42c1','#dc3545','#fd7e14','#198754','#20c997','#0dcaf0','#6c757d','#d63384','#ffc107','#0dcaf0','#28a745','#17a2b8','#6610f2'];

    // All standard categories for setup
    const ALL_CATEGORIES = Object.keys(CAT_ICONS);

    // Build lookup from analysis
    const categoryStats = {};
    let totalBudgeted = 0, totalActual = 0;
    this.budgetState.allData.forEach(item => { totalBudgeted += parseFloat(item.budgeted_amount || 0); });
    budgetAnalysis.forEach(item => {
        totalActual += parseFloat(item.actual_amount || 0);
        categoryStats[item.category] = {
            budgeted: parseFloat(item.budgeted_amount || 0),
            actual: parseFloat(item.actual_amount || 0),
            count: parseInt(item.transaction_count || 0)
        };
    });

    const variance = totalBudgeted - totalActual;
    const utilizationPercent = totalBudgeted > 0 ? ((totalActual / totalBudgeted) * 100).toFixed(1) : 0;
    const overBudgetCount = this.budgetState.allData.filter(item => {
        const s = categoryStats[item.category];
        return s && s.actual > s.budgeted;
    }).length;

    // Build category rows
    const buildBudgetRows = (filter = '') => {
        const q = filter.toLowerCase();
        const rows = this.budgetState.allData
            .filter(item => !q || item.category.toLowerCase().includes(q))
            .map(item => {
                const stats = categoryStats[item.category] || { budgeted: parseFloat(item.budgeted_amount), actual: 0, count: 0 };
                const v = stats.budgeted - stats.actual;
                const util = stats.budgeted > 0 ? ((stats.actual / stats.budgeted) * 100) : 0;
                const utilFmt = util.toFixed(1);
                const isOver = util > 100;
                const isRisk = util > 80 && !isOver;
                const barColor = isOver ? 'bg-danger' : isRisk ? 'bg-warning' : 'bg-success';
                const statusBadge = isOver
                    ? `<span class="badge bg-danger bg-opacity-15 text-danger border border-danger border-opacity-25 ms-1" style="font-size:0.68rem">Over</span>`
                    : isRisk
                    ? `<span class="badge bg-warning bg-opacity-15 text-warning border border-warning border-opacity-25 ms-1" style="font-size:0.68rem">At Risk</span>`
                    : '';
                const icon = CAT_ICONS[item.category] || 'tag';
                const catIndex = ALL_CATEGORIES.indexOf(item.category);
                const dotColor = catIndex >= 0 ? CAT_COLORS[catIndex % CAT_COLORS.length] : '#6c757d';
                return `<tr>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <div class="rounded-2 d-flex align-items-center justify-content-center flex-shrink-0" style="width:28px;height:28px;background:${dotColor}18;color:${dotColor}">
                                <i class="bi bi-${icon}" style="font-size:0.8rem"></i>
                            </div>
                            <span class="fw-semibold">${this.sanitizeHTML(item.category)}</span>${statusBadge}
                        </div>
                    </td>
                    <td class="text-end">${this.formatCurrency(stats.budgeted)}</td>
                    <td class="text-end">${this.formatCurrency(stats.actual)}</td>
                    <td class="text-end ${v >= 0 ? 'text-success' : 'text-danger fw-semibold'}">${v < 0 ? '<i class="bi bi-exclamation-triangle-fill me-1"></i>' : ''}${this.formatCurrency(Math.abs(v))}</td>
                    <td style="min-width:150px">
                        <div class="d-flex align-items-center gap-2">
                            <div class="progress flex-grow-1" style="height:7px;min-width:70px;border-radius:4px">
                                <div class="progress-bar ${barColor}" style="width:${Math.min(util, 100)}%;border-radius:4px;transition:width 0.5s ease"></div>
                            </div>
                            <span class="small fw-semibold" style="min-width:38px;color:${isOver ? 'var(--danger-color)' : isRisk ? '#d97706' : 'var(--text-muted)'}">${utilFmt}%</span>
                        </div>
                    </td>
                    <td class="text-center"><span class="badge bg-secondary bg-opacity-15 text-secondary">${stats.count}</span></td>
                    <td class="text-end">
                        ${canEdit ? `<button class="btn btn-sm py-0 px-2 btn-outline-primary me-1 budget-edit-btn" data-id="${item.id}" title="Edit Amount"><i class="bi bi-pencil"></i></button>` : ''}
                        ${canDelete ? `<button class="btn btn-sm py-0 px-2 btn-outline-danger budget-delete-btn" data-id="${item.id}" title="Remove"><i class="bi bi-trash3"></i></button>` : ''}
                    </td>
                </tr>`;
            }).join('');
        return rows || `<tr><td colspan="7" class="text-center py-5 text-muted">
            <i class="bi bi-clipboard-x fs-3 d-block mb-2 opacity-40"></i>
            <div class="fw-semibold mb-1">No budget set for ${currentYear}</div>
            <div class="small mb-3">Use "Setup Budget" to generate all categories at once.</div>
            ${canEdit ? `<button class="btn btn-sm btn-primary budget-setup-empty-btn"><i class="bi bi-magic me-1"></i>Setup Budget for ${currentYear}</button>` : ''}
        </td></tr>`;
    };

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-start pt-3 pb-2 mb-3 flex-wrap gap-2">
            <div>
                <h1 class="h3 mb-0 d-flex align-items-center gap-2">
                    <i class="bi bi-clipboard-data text-primary" style="font-size:1.2rem"></i>Budget for ${currentYear}
                    ${overBudgetCount > 0 ? `<span class="badge bg-danger fs-6" style="font-size:0.7rem !important;vertical-align:middle">${overBudgetCount} over</span>` : ''}
                </h1>
                <small class="text-muted">${this.budgetState.allData.length} categories &mdash; ${this.formatCurrency(totalBudgeted)} total budget</small>
            </div>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <a href="resources/expenses-guide.html#budget" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                <div class="btn-group btn-group-sm">
                    <button class="btn btn-outline-secondary" id="prev-year-btn" title="Previous year"><i class="bi bi-chevron-left"></i></button>
                    <span class="btn btn-outline-secondary disabled fw-bold px-3">${currentYear}</span>
                    <button class="btn btn-outline-secondary" id="next-year-btn" title="Next year"><i class="bi bi-chevron-right"></i></button>
                </div>
                <button class="btn btn-sm btn-outline-secondary analytics-toggle-btn ${localStorage.getItem('budget_charts_hidden') === '1' ? 'collapsed' : ''}" id="budget-charts-toggle" type="button">
                    <i class="bi bi-chevron-up toggle-chevron"></i>
                    <span class="toggle-label">${localStorage.getItem('budget_charts_hidden') === '1' ? 'Show Charts' : 'Hide Charts'}</span>
                </button>
                ${canEdit ? `<button class="btn btn-sm btn-primary" id="setup-budget-btn"><i class="bi bi-magic me-1"></i>Setup Budget</button>` : ''}
                <button class="btn btn-sm btn-outline-secondary" id="export-budget-btn"><i class="bi bi-download me-1"></i>Export</button>
            </div>
        </div>

        <div class="analytics-panel ${localStorage.getItem('budget_charts_hidden') === '1' ? 'collapsed' : ''}" id="budget-analytics-panel">
            <!-- KPI Strip -->
            <div class="row g-2 mb-3">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100" style="border-left:3px solid #0d6efd !important">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted small mb-1"><i class="bi bi-wallet2 me-1"></i>Total Budget</div>
                            <div class="fw-bold fs-6">${this.formatCurrency(totalBudgeted)}</div>
                            <div class="small text-muted">${this.budgetState.allData.length} categories</div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100" style="border-left:3px solid #20c997 !important">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted small mb-1"><i class="bi bi-receipt me-1"></i>Actual Spending</div>
                            <div class="fw-bold fs-6">${this.formatCurrency(totalActual)}</div>
                            <div class="small text-muted">&nbsp;</div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100" style="border-left:3px solid ${variance >= 0 ? '#198754' : '#dc3545'} !important">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted small mb-1"><i class="bi bi-arrow-left-right me-1"></i>Remaining Budget</div>
                            <div class="fw-bold fs-6 ${variance >= 0 ? 'text-success' : 'text-danger'}">${variance < 0 ? '-' : ''}${this.formatCurrency(Math.abs(variance))}</div>
                            <div class="small ${variance >= 0 ? 'text-success' : 'text-danger'}">${variance >= 0 ? 'Under budget' : 'Over budget'}</div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100" style="border-left:3px solid ${
// @ts-ignore
                    utilizationPercent > 90 ? '#dc3545' : utilizationPercent > 75 ? '#ffc107' : '#0d6efd'} !important">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted small mb-1"><i class="bi bi-speedometer2 me-1"></i>Utilization</div>
                            <div class="fw-bold fs-6">${utilizationPercent}%</div>
                            <div class="progress mt-1" style="height:5px;border-radius:3px"><div class="progress-bar ${
// @ts-ignore
                            utilizationPercent > 90 ? 'bg-danger' : utilizationPercent > 75 ? 'bg-warning' : 'bg-primary'}" style="width:${Math.min(utilizationPercent,100)}%"></div></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- AI Budget Analysis -->
            <div id="budget-ai-panel"></div>

            <!-- Charts Row -->
            <div class="row g-2 mb-3">
                <div class="col-lg-7">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-2 px-3">
                            <h6 class="card-title mb-2 small fw-bold text-muted text-uppercase"><i class="bi bi-bar-chart me-1"></i>Budget vs Actual</h6>
                            <canvas id="budget-chart" height="45"></canvas>
                        </div>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-2 px-3">
                            <h6 class="card-title mb-2 small fw-bold text-muted text-uppercase"><i class="bi bi-pie-chart me-1"></i>Allocation</h6>
                            <div style="max-height:165px;display:flex;align-items:center;justify-content:center"><canvas id="allocation-chart"></canvas></div>
                        </div>
                    </div>
                </div>
            </div>
        </div><!-- /analytics-panel -->

        <!-- Budget Items Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2 flex-wrap gap-2">
                <div class="d-flex align-items-center gap-2">
                    <h6 class="mb-0"><i class="bi bi-list-ul me-1"></i>Budget Items <span class="badge bg-secondary">${this.budgetState.allData.length}</span></h6>
                    ${overBudgetCount > 0 ? `<span class="badge bg-danger bg-opacity-15 text-danger border border-danger border-opacity-25" style="font-size:0.72rem">${overBudgetCount} over budget</span>` : ''}
                </div>
                <input type="text" class="form-control form-control-sm" style="max-width:200px" placeholder="Search categories..." id="budget-search-input">
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top" style="font-size:0.78rem">
                            <tr>
                                <th scope="col" class="ps-3">Category</th>
                                <th scope="col" class="text-end">Budgeted</th>
                                <th scope="col" class="text-end">Actual</th>
                                <th scope="col" class="text-end">Remaining</th>
                                <th scope="col" style="min-width:150px">Utilization</th>
                                <th scope="col" class="text-center">Txns</th>
                                <th scope="col" class="text-end pe-3" style="width:90px">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="budget-items-tbody">${buildBudgetRows()}</tbody>
                        <tfoot class="table-light" style="font-size:0.85rem;font-weight:600">
                            <tr>
                                <td class="ps-3">TOTALS</td>
                                <td class="text-end">${this.formatCurrency(totalBudgeted)}</td>
                                <td class="text-end">${this.formatCurrency(totalActual)}</td>
                                <td class="text-end ${variance >= 0 ? 'text-success' : 'text-danger'}">${variance < 0 ? '-' : ''}${this.formatCurrency(Math.abs(variance))}</td>
                                <td colspan="3"><div class="progress" style="height:7px;border-radius:4px"><div class="progress-bar ${
// @ts-ignore
                                utilizationPercent > 90 ? 'bg-danger' : utilizationPercent > 75 ? 'bg-warning' : 'bg-success'}" style="width:${Math.min(utilizationPercent,100)}%"></div></div></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>`;

    // ── Modals ─────────────────────────────────────────────────────────────────
    // Setup budget modal (bulk)
    if (!document.getElementById('budget-setup-modal')) {
        document.getElementById('modal-container').innerHTML += `
            <div class="modal fade" id="budget-setup-modal" tabindex="-1">
                <div class="modal-dialog modal-lg modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header py-2 border-bottom">
                            <h6 class="modal-title fw-bold"><i class="bi bi-magic me-2 text-primary"></i>Setup Budget — <span id="setup-modal-year"></span></h6>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body p-3">
                            <div class="alert alert-info border-0 py-2 px-3 mb-3 d-flex align-items-start gap-2" style="font-size:0.82rem">
                                <i class="bi bi-info-circle mt-1 flex-shrink-0"></i>
                                <div>Enter the budgeted amount for each category. Leave blank or 0 to skip. Existing entries will be updated.</div>
                            </div>
                            <div id="setup-copy-bar" class="mb-3 d-flex align-items-center gap-2 flex-wrap">
                                <button class="btn btn-sm btn-outline-secondary" id="setup-copy-prev-btn"><i class="bi bi-copy me-1"></i>Copy from <span id="setup-prev-year"></span></button>
                                <span class="text-muted small">or enter amounts manually below</span>
                            </div>
                            <div class="row g-2" id="setup-categories-grid"></div>
                        </div>
                        <div class="modal-footer py-2 border-top d-flex justify-content-between align-items-center">
                            <small class="text-muted" id="setup-filled-count">0 of 0 filled</small>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="button" class="btn btn-sm btn-primary" id="setup-save-btn"><i class="bi bi-check-lg me-1"></i>Save All Budgets</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>`;
    }

    // Edit single item modal
    if (!document.getElementById('budget-modal')) {
        document.getElementById('modal-container').innerHTML += `
            <div class="modal fade" id="budget-modal" tabindex="-1">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <div class="modal-header py-2">
                            <h6 class="modal-title fw-bold" id="budget-modal-title"><i class="bi bi-pencil me-2"></i>Edit Budget Item</h6>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <form id="budget-form">
                            <div class="modal-body p-3">
                                <input type="hidden" name="id">
                                <input type="hidden" name="year">
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Category</label>
                                    <input type="text" class="form-control form-control-sm" name="category" readonly style="background:var(--card-bg)">
                                </div>
                                <div class="mb-1">
                                    <label class="form-label small fw-semibold">Budgeted Amount</label>
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text">₱</span>
                                        <input type="text" class="form-control format-number" name="budgeted_amount" required inputmode="decimal" placeholder="0.00" autocomplete="off">
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer py-2">
                                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-check-lg me-1"></i>Save</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>`;
    }

    // ── Form listener (stacking-safe) ─────────────────────────────────────────
    const budgetForm = document.getElementById('budget-form');
    if (budgetForm) {
        const freshForm = budgetForm.cloneNode(true);
        budgetForm.parentNode.replaceChild(freshForm, budgetForm);
        freshForm.addEventListener('submit', (e) => this.handleSaveBudget(e));
    }

    // ── AI Insights ───────────────────────────────────────────────────────────
    // @ts-ignore
    try { const _bg = document.getElementById('budget-ai-panel'); if (_bg && window.HOAInsights) _bg.innerHTML = HOAInsights.budget(totalBudgeted, totalActual, utilizationPercent, categoryStats) || ''; } catch(e) {}

    // ── Analytics toggle ──────────────────────────────────────────────────────
    const budToggle = document.getElementById('budget-charts-toggle');
    const budPanel = document.getElementById('budget-analytics-panel');
    if (budToggle && budPanel) {
        budToggle.addEventListener('click', () => {
            const hidden = !budPanel.classList.contains('collapsed');
            budPanel.classList.toggle('collapsed', hidden);
            budToggle.classList.toggle('collapsed', hidden);
            budToggle.querySelector('.toggle-label').textContent = hidden ? 'Show Charts' : 'Hide Charts';
            localStorage.setItem('budget_charts_hidden', hidden ? '1' : '0');
        });
    }

    // ── Year navigation ───────────────────────────────────────────────────────
    container.querySelector('#prev-year-btn').addEventListener('click', () => { this.budgetState.currentYear--; this.renderBudgetPage(container); });
    container.querySelector('#next-year-btn').addEventListener('click', () => { this.budgetState.currentYear++; this.renderBudgetPage(container); });

    // ── Search ────────────────────────────────────────────────────────────────
    container.querySelector('#budget-search-input')?.addEventListener('input', (e) => {
        document.getElementById('budget-items-tbody').innerHTML = buildBudgetRows(e.target.value);
        this._attachBudgetRowEvents(container, categoryStats, ALL_CATEGORIES);
    });

    // ── Export ────────────────────────────────────────────────────────────────
    container.querySelector('#export-budget-btn').addEventListener('click', () => {
        let csv = 'Category,Budgeted Amount,Actual Spending,Remaining,Utilization %\n';
        this.budgetState.allData.forEach(item => {
            const s = categoryStats[item.category] || { budgeted: parseFloat(item.budgeted_amount), actual: 0 };
            const v = s.budgeted - s.actual;
            const u = s.budgeted > 0 ? ((s.actual / s.budgeted) * 100).toFixed(2) : 0;
            csv += `"${item.category}",${s.budgeted},${s.actual},${v},${u}%\n`;
        });
        csv += `\nTotal,${totalBudgeted},${totalActual},${variance},${utilizationPercent}%`;
        const blob = new Blob([csv], { type: 'text/csv' });
        const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = `budget_${currentYear}.csv`; a.click();
        URL.revokeObjectURL(a.href);
    });

    // ── Setup Budget button ───────────────────────────────────────────────────
    const openSetupModal = () => this._openBudgetSetupModal(currentYear, this.budgetState.allData, ALL_CATEGORIES, CAT_ICONS, container);
    container.querySelector('#setup-budget-btn')?.addEventListener('click', openSetupModal);

    // ── Empty-state setup button ──────────────────────────────────────────────
    container.querySelector('.budget-setup-empty-btn')?.addEventListener('click', openSetupModal);

    // ── Row edit/delete events ────────────────────────────────────────────────
    this._attachBudgetRowEvents(container, categoryStats, ALL_CATEGORIES);

    // ── Charts ────────────────────────────────────────────────────────────────
    setTimeout(() => this.renderBudgetCharts(budgetAnalysis, totalBudgeted), 100);
};

App._openBudgetSetupModal = async function (year, existingItems, allCategories, catIcons, container) {
    const modal = document.getElementById('budget-setup-modal');
    if (!modal) return;
    const existingMap = {};
    existingItems.forEach(i => { existingMap[i.category] = parseFloat(i.budgeted_amount || 0); });

    document.getElementById('setup-modal-year').textContent = year;
    // @ts-ignore
    document.getElementById('setup-prev-year').textContent = year - 1;

    // Build grid
    const grid = document.getElementById('setup-categories-grid');
    const CAT_COLORS = ['#0d6efd','#6f42c1','#dc3545','#fd7e14','#198754','#20c997','#0dcaf0','#6c757d','#d63384','#ffc107','#0dcaf0','#28a745','#17a2b8','#6610f2'];
    grid.innerHTML = allCategories.map((cat, idx) => {
        const existing = existingMap[cat] || '';
        const icon = catIcons[cat] || 'tag';
        const color = CAT_COLORS[idx % CAT_COLORS.length];
        return `<div class="col-sm-6">
            <div class="d-flex align-items-center gap-2 p-2 rounded border" style="border-color:var(--border-color) !important">
                <div class="rounded-2 d-flex align-items-center justify-content-center flex-shrink-0" style="width:30px;height:30px;background:${color}18;color:${color}">
                    <i class="bi bi-${icon}" style="font-size:0.85rem"></i>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <div class="small fw-semibold text-truncate">${this.sanitizeHTML(cat)}</div>
                    <div class="input-group input-group-sm mt-1">
                        <span class="input-group-text px-2" style="font-size:0.75rem">₱</span>
                        <input type="number" class="form-control form-control-sm setup-cat-input"
                            data-category="${this.sanitizeHTML(cat)}"
                            value="${existing || ''}"
                            min="0" step="0.01" placeholder="0.00"
                            style="font-size:0.82rem">
                    </div>
                </div>
            </div>
        </div>`;
    }).join('');

    // Filled count updater
    const updateCount = () => {
        const filled = modal.querySelectorAll('.setup-cat-input');
        // @ts-ignore
        const count = Array.from(filled).filter(i => parseFloat(i.value) > 0).length;
        document.getElementById('setup-filled-count').textContent = `${count} of ${filled.length} filled`;
    };
    modal.querySelectorAll('.setup-cat-input').forEach(inp => inp.addEventListener('input', updateCount));
    updateCount();

    // Copy from previous year
    const copyBtn = document.getElementById('setup-copy-prev-btn');
    if (copyBtn) {
        const freshCopy = copyBtn.cloneNode(true);
        copyBtn.parentNode.replaceChild(freshCopy, copyBtn);
        freshCopy.addEventListener('click', async () => {
            // @ts-ignore
            freshCopy.disabled = true;
            // @ts-ignore
            freshCopy.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading...';
            const prev = await this.api('get_data', { type: 'budget', year: year - 1 }, 'GET');
            // @ts-ignore
            freshCopy.disabled = false;
            // @ts-ignore
            freshCopy.innerHTML = `<i class="bi bi-copy me-1"></i>Copy from ${year - 1}`;
            if (!prev?.data?.length) { this.showNotification(`No budget found for ${year - 1}`, 'warning'); return; }
            const prevMap = {};
            prev.data.forEach(i => { prevMap[i.category] = i.budgeted_amount; });
            modal.querySelectorAll('.setup-cat-input').forEach(inp => {
                // @ts-ignore
                const cat = inp.dataset.category;
                // @ts-ignore
                if (prevMap[cat]) inp.value = parseFloat(prevMap[cat]).toFixed(2);
            });
            updateCount();
            this.showNotification(`Copied ${prev.data.length} categories from ${year - 1}`, 'success');
        });
    }

    // Save all
    const saveBtn = document.getElementById('setup-save-btn');
    if (saveBtn) {
        const freshSave = saveBtn.cloneNode(true);
        saveBtn.parentNode.replaceChild(freshSave, saveBtn);
        freshSave.addEventListener('click', async () => {
            const inputs = modal.querySelectorAll('.setup-cat-input');
            const toSave = Array.from(inputs)
                // @ts-ignore
                .filter(i => parseFloat(i.value) > 0)
                // @ts-ignore
                .map(i => ({ year: String(year), category: i.dataset.category, budgeted_amount: String(parseFloat(i.value)) }));
            if (!toSave.length) { this.showNotification('Enter at least one amount.', 'warning'); return; }
            // @ts-ignore
            freshSave.disabled = true;
            // @ts-ignore
            freshSave.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
            let saved = 0, errors = 0;
            for (const payload of toSave) {
                const r = await this.api('save_budget', payload, 'POST');
                if (r?.status === 'success') saved++; else errors++;
            }
            // @ts-ignore
            freshSave.disabled = false;
            // @ts-ignore
            freshSave.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save All Budgets';
            bootstrap.Modal.getInstance(modal)?.hide();
            if (errors === 0) {
                this.showNotification(`Budget saved — ${saved} categories updated.`, 'success');
            } else {
                this.showNotification(`Saved ${saved}, ${errors} failed.`, 'warning');
            }
            this.renderBudgetPage(container);
        });
    }

    new bootstrap.Modal(modal).show();
};

App._attachBudgetRowEvents = function (container, categoryStats, allCategories) {
    container.querySelectorAll('.budget-edit-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            const item = this.budgetState.allData.find(i => String(i.id) === id);
            if (!item) return;
            const form = document.getElementById('budget-form');
            if (!form) return;
            // @ts-ignore
            form.reset();
            // @ts-ignore
            form.querySelector('input[name="id"]').value = item.id;
            // @ts-ignore
            form.querySelector('input[name="year"]').value = item.year;
            // @ts-ignore
            form.querySelector('input[name="category"]').value = item.category;
            // @ts-ignore
            form.querySelector('input[name="budgeted_amount"]').value = parseFloat(item.budgeted_amount).toFixed(2);
            new bootstrap.Modal(document.getElementById('budget-modal')).show();
        });
    });
    container.querySelectorAll('.budget-delete-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const id = btn.dataset.id;
            const item = this.budgetState.allData.find(i => String(i.id) === id);
            if (!await App.notify.confirm(`Remove "${item?.category}" from the budget?`)) return;
            const result = await this.api('delete_budget', { id }, 'POST');
            if (result) {
                this.showNotification(result.message || 'Deleted.', 'success');
                this.renderBudgetPage(container);
            }
        });
    });
};

App.renderBudgetCharts = function (budgetAnalysis, totalBudgeted) {
                const ctx = document.getElementById('budget-chart');
                if (!ctx) return;

                const chartText = this.theme === 'dark' ? '#d1fae5' : '#14532d';
                const chartGrid = this.theme === 'dark' ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.08)';

                const categories = budgetAnalysis.map(item => this.formatStatus(item.category));
                const budgetedData = budgetAnalysis.map(item => parseFloat(item.budgeted_amount || 0));
                const actualData = budgetAnalysis.map(item => parseFloat(item.actual_amount || 0));

                // @ts-ignore
                new Chart(ctx, {
                    type: 'bar',
                    data: {
                        labels: categories,
                        datasets: [
                            { label: 'Budgeted', data: budgetedData, backgroundColor: 'rgba(13,110,253,0.7)', borderColor: '#0d6efd', borderWidth: 1, borderRadius: 4 },
                            { label: 'Actual', data: actualData, backgroundColor: 'rgba(25,135,84,0.7)', borderColor: '#198754', borderWidth: 1, borderRadius: 4 }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: true,
                        plugins: {
                            legend: { display: true, position: 'top', labels: { color: chartText, usePointStyle: true, pointStyle: 'rectRounded', font: { size: 11 } } }
                        },
                        scales: {
                            y: { beginAtZero: true, ticks: { color: chartText, callback: (v) => '\u20B1' + v.toLocaleString(), font: { size: 10 } }, grid: { color: chartGrid } },
                            x: { ticks: { color: chartText, font: { size: 10 }, maxRotation: 45, minRotation: 0 }, grid: { display: false } }
                        }
                    }
                });

                const allocationCtx = document.getElementById('allocation-chart');
                if (allocationCtx) {
                    // @ts-ignore
                    new Chart(allocationCtx, {
                        type: 'doughnut',
                        data: {
                            labels: categories,
                            datasets: [{
                                data: budgetedData,
                                backgroundColor: [
                                    '#0d6efd', '#6f42c1', '#198754', '#fd7e14', 
                                    '#dc3545', '#20c997', '#6c757d', '#0dcaf0'
                                ],
                                borderColor: this.theme === 'dark' ? '#1a2520' : '#fff',
                                borderWidth: 2
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            cutout: '55%',
                            plugins: {
                                legend: { position: 'right', labels: { color: chartText, usePointStyle: true, pointStyle: 'circle', font: { size: 9 }, padding: 6, boxWidth: 8 } },
                                tooltip: {
                                    callbacks: {
                                        label: (context) => {
                                            const percent = ((context.parsed / totalBudgeted) * 100).toFixed(1);
                                            return `${context.label}: ?${context.parsed.toLocaleString()} (${percent}%)`;
                                        }
                                    }
                                }
                            }
                        }
                    });
                }
            };

App.handleSaveBudget = async function (e) {
                e.preventDefault();
                const form = e.target;
                const formData = new FormData(form);
                const payload = Object.fromEntries(formData.entries());

                // @ts-ignore
                if(payload.budgeted_amount) payload.budgeted_amount = payload.budgeted_amount.replace(/,/g, '');

                // FIX: Add frontend validation for the amount
                // @ts-ignore
                if (isNaN(payload.budgeted_amount) || parseFloat(payload.budgeted_amount) <= 0) {
                    return this.showErrorModal('Budgeted amount must be a positive number.');
                }

                const result = await this.api('save_budget', payload, 'POST');
                if (result) {
                    this.hideModalAndRefresh('budget-modal', result.message, 'budget');
                }
            };
