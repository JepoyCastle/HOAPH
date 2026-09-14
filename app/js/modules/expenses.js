// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Expenses ledger, charts, overview modal.
 */
App.showExpenseOverviewModal = function (expId) {
				const exp = this.expensesState.allData.find(x => String(x.id) === String(expId));
				if (!exp) return;
				const isVoid = exp.status === 'void';
				const canEdit = this.hasAccess('expenses_edit') && !isVoid;
				const canVoid = this.hasAccess('expenses_delete') && !isVoid;

				document.getElementById('expense-overview-modal')?.remove();
				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="expense-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered">
						<div class="modal-content">
							<div class="modal-header bg-danger bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-cash-stack me-2"></i>Expense Details</h5>
									<small class="text-muted">${exp.expense_date}</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<div class="row g-3 mb-3">
									<div class="col-6">
										<div class="text-muted small">Amount</div>
										<div class="fs-4 fw-bold text-danger">${isVoid ? '<del>' : ''}${this.formatCurrency(exp.amount)}${isVoid ? '</del>' : ''}</div>
									</div>
									<div class="col-6 text-end">
										<div class="text-muted small">Status</div>
										${isVoid ? '<span class="badge bg-danger">Voided</span>' : '<span class="badge bg-success">Active</span>'}
									</div>
								</div>
								<table class="table table-sm table-borderless mb-0">
									<tbody>
										<tr><td class="text-muted" style="width:35%">Category</td><td><span class="badge bg-secondary bg-opacity-25 text-dark">${this.formatStatus(exp.category)}</span></td></tr>
										<tr><td class="text-muted">Description</td><td>${this.sanitizeHTML(exp.description || 'N/A')}</td></tr>
										<tr><td class="text-muted">Vendor</td><td>${this.sanitizeHTML(exp.vendor || 'N/A')}</td></tr>
										<tr><td class="text-muted">Receipt #</td><td>${this.sanitizeHTML(exp.receipt_number || 'N/A')}</td></tr>
										${exp.notes ? `<tr><td class="text-muted">Notes</td><td class="small">${this.sanitizeHTML(exp.notes)}</td></tr>` : ''}
									</tbody>
								</table>
							</div>
							<div class="modal-footer border-0">
								${canEdit ? `<button class="btn btn-primary btn-sm" id="eov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
								${canVoid ? `<button class="btn btn-outline-danger btn-sm" id="eov-void-btn"><i class="bi bi-x-circle me-1"></i>Void</button>` : ''}
								<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('expense-overview-modal'));
				document.getElementById('eov-edit-btn')?.addEventListener('click', () => {
					bsModal.hide();
					const form = document.getElementById('expenses-form');
					if (form) {
						// @ts-ignore
						form.reset();
						// @ts-ignore
						form.querySelector('input[name="id"]').value = exp.id;
						// @ts-ignore
						form.querySelector('input[name="expense_date"]').value = exp.expense_date;
						// @ts-ignore
						form.querySelector('input[name="amount"]').value = parseFloat(exp.amount).toLocaleString('en', { minimumFractionDigits: 2 });
						// @ts-ignore
						form.querySelector('select[name="category"]').value = exp.category;
						// @ts-ignore
						form.querySelector('input[name="vendor"]').value = exp.vendor || '';
						// @ts-ignore
						form.querySelector('textarea[name="description"]').value = exp.description || '';
						// @ts-ignore
						form.querySelector('input[name="receipt_number"]').value = exp.receipt_number || '';
						document.getElementById('expenses-modal-title').textContent = 'Edit Expense';
						new bootstrap.Modal(document.getElementById('expenses-modal')).show();
					}
				});
				document.getElementById('eov-void-btn')?.addEventListener('click', async () => {
					const reason = prompt(`Reason for voiding expense:\n"${exp.description}"`);
					if (reason && await App.notify.confirm('Are you sure you want to void this expense? This cannot be undone.')) {
						bsModal.hide();
						const result = await this.api('void_expense', { id: exp.id, reason }, 'POST');
						if (result) { this.showNotification(result.message || 'Expense voided.', 'success'); this.expensesState.allData = []; this.router(); }
					}
				});
				document.getElementById('expense-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('expense-overview-modal')?.remove(); });
				bsModal.show();
			};

App.renderExpensesPage = async function (container) {
                if (!this.isModuleEnabled('expenses')) return this.renderModuleDisabled(container, 'expenses');
    if (!this.hasAccess('expenses')) return this.renderAccessDenied(container);

    const { filterMonth, filterYear } = this.expensesState;
    const data = await this.api('get_data', { type: 'expenses', month: filterMonth, year: filterYear }, 'GET');
    if (!data) return;
    this.expensesState.allData = data.data;

    const activeExpenses = this.expensesState.allData.filter(exp => exp.status !== 'void');
    const voidedExpenses = this.expensesState.allData.filter(exp => exp.status === 'void');
    const totalExpenses = activeExpenses.reduce((sum, exp) => sum + parseFloat(exp.amount), 0);

    // Category analytics
    const categoryTotals = {};
    const categoryCount = {};
    activeExpenses.forEach(exp => {
        const key = (exp.category || 'Uncategorized').trim();
        categoryTotals[key] = (categoryTotals[key] || 0) + parseFloat(exp.amount || 0);
        categoryCount[key] = (categoryCount[key] || 0) + 1;
    });
    const sortedCategories = Object.entries(categoryTotals).sort((a, b) => b[1] - a[1]);
    const uniqueVendors = new Set(activeExpenses.map(e => (e.vendor || '').trim()).filter(Boolean)).size;
    const avgExpense = activeExpenses.length > 0 ? totalExpenses / activeExpenses.length : 0;
    const maxExpense = activeExpenses.length > 0 ? Math.max(...activeExpenses.map(e => parseFloat(e.amount || 0))) : 0;

    // Daily trend for chart
    const dailyTrend = {};
    activeExpenses.forEach(exp => { dailyTrend[exp.expense_date] = (dailyTrend[exp.expense_date] || 0) + parseFloat(exp.amount || 0); });
    const trendDates = Object.keys(dailyTrend).sort();

    // Budget comparison
    let budgetComparison = [];
    try {
        const budgetResp = await this.api('budget_vs_actual', { year: filterYear }, 'GET');
        if (budgetResp?.data) budgetComparison = budgetResp.data;
    } catch (e) { console.warn('Budget data unavailable:', e); }

    const budgetLookup = {};
    budgetComparison.forEach(b => { budgetLookup[b.category] = { budgeted: parseFloat(b.budgeted_amount || 0), actual: parseFloat(b.actual_amount || 0) }; });

    // Month-over-Month comparison (fetch previous period)
    let prevTotal = 0;
    try {
        let prevMonth = filterMonth, prevYear = filterYear;
        // @ts-ignore
        if (filterMonth === 'all') { prevYear = filterYear - 1; } else { prevMonth = filterMonth - 1; if (prevMonth < 1) { prevMonth = 12; prevYear = filterYear - 1; } }
        const prevData = await this.api('get_data', { type: 'expenses', month: prevMonth, year: prevYear }, 'GET');
        if (prevData?.data) { prevTotal = prevData.data.filter(e => e.status !== 'void').reduce((s, e) => s + parseFloat(e.amount || 0), 0); }
    } catch (e) { /* ignore */ }
    const momChange = prevTotal > 0 ? ((totalExpenses - prevTotal) / prevTotal * 100) : null;
    const momBadge = momChange !== null ? `<small class="${momChange > 0 ? 'text-danger' : 'text-success'}"><i class="bi bi-${momChange > 0 ? 'arrow-up' : 'arrow-down'}"></i> ${Math.abs(momChange).toFixed(1)}%</small>` : '<small class="text-muted">N/A</small>';

    // Vendor analytics
    const vendorTotals = {};
    const vendorCount = {};
    activeExpenses.forEach(exp => {
        const v = (exp.vendor || '').trim();
        if (!v) return;
        vendorTotals[v] = (vendorTotals[v] || 0) + parseFloat(exp.amount || 0);
        vendorCount[v] = (vendorCount[v] || 0) + 1;
    });
    const sortedVendors = Object.entries(vendorTotals).sort((a, b) => b[1] - a[1]);

    // Recurring expense detection (same vendor+category appears 2+ times)
    const recurringKey = {};
    activeExpenses.forEach(exp => {
        const key = `${(exp.vendor || '').trim()}|${(exp.category || '').trim()}`;
        if (!recurringKey[key]) recurringKey[key] = { vendor: exp.vendor, category: exp.category, count: 0, total: 0, amounts: [] };
        recurringKey[key].count++;
        recurringKey[key].total += parseFloat(exp.amount || 0);
        recurringKey[key].amounts.push(parseFloat(exp.amount || 0));
    });
    const recurringExpenses = Object.values(recurringKey).filter(r => r.count >= 2 && r.vendor).sort((a, b) => b.total - a.total);

    // Unique categories for filter
    const uniqueCategories = [...new Set(this.expensesState.allData.map(e => (e.category || '').trim()).filter(Boolean))].sort();

    // Period label
    // @ts-ignore
    const monthName = filterMonth === 'all' ? 'All Months' : new Date(2026, filterMonth - 1).toLocaleString('en-US', { month: 'long' });
    const periodLabel = `${monthName} ${filterYear}`;

    const currentYearVal = new Date().getFullYear();
    // @ts-ignore
    const monthOptions = [`<option value="all" ${filterMonth === 'all' ? 'selected' : ''}>All Months</option>`]
        .concat(Array.from({length: 12}, (_, i) => `<option value="${i+1}" ${i+1 === filterMonth ? 'selected' : ''}>${new Date(0, i).toLocaleString('en-US', {month: 'long'})}</option>`))
        .join('');
    const yearOptions = Array.from({length: 10}, (_, i) => `<option value="${currentYearVal - i}" ${currentYearVal - i === filterYear ? 'selected' : ''}>${currentYearVal - i}</option>`).join('');

    // Category bar HTML for top categories
    const catBars = sortedCategories.slice(0, 8).map(([name, val]) => {
        const pct = totalExpenses > 0 ? ((val / totalExpenses) * 100).toFixed(1) : 0;
        const cnt = categoryCount[name] || 0;
        const budget = budgetLookup[name];
        const budgetBadge = budget ? (val > budget.budgeted ? '<span class="badge bg-danger ms-1">Over</span>' : '<span class="badge bg-success ms-1">OK</span>') : '<span class="badge bg-secondary ms-1">No budget</span>';
        return `<div class="d-flex align-items-center mb-2">
            <span class="small" style="min-width:110px">${this.formatStatus(name)}</span>
            <div class="progress flex-grow-1 mx-2" style="height:8px"><div class="progress-bar bg-danger bg-opacity-75" style="width:${pct}%"></div></div>
            <span class="small fw-bold text-nowrap">${this.formatCurrency(val)} <span class="text-muted">(${cnt})</span></span>
            ${budgetBadge}
        </div>`;
    }).join('') || '<div class="text-muted text-center py-3">No expenses this period</div>';

    // Budget vs Actual cards for categories that have budgets
    const budgetCards = sortedCategories.filter(([name]) => budgetLookup[name]).slice(0, 6).map(([name, actual]) => {
        const b = budgetLookup[name];
        const remaining = b.budgeted - actual;
        const util = b.budgeted > 0 ? ((actual / b.budgeted) * 100).toFixed(1) : 0;
        // @ts-ignore
        const barColor = util > 100 ? 'bg-danger' : util > 80 ? 'bg-warning' : 'bg-success';
        return `<div class="col-md-4 col-6">
            <div class="border rounded p-2 h-100">
                <div class="d-flex justify-content-between align-items-start">
                    <small class="fw-semibold text-truncate">${this.formatStatus(name)}</small>
                    <span class="badge ${
// @ts-ignore
                    util > 100 ? 'bg-danger' : util > 80 ? 'bg-warning' : 'bg-success'}">${util}%</span>
                </div>
                <div class="progress my-1" style="height:4px"><div class="progress-bar ${barColor}" style="width:${Math.min(
// @ts-ignore
                util, 100)}%"></div></div>
                <div class="d-flex justify-content-between">
                    <small class="text-muted">Spent: ${this.formatCurrency(actual)}</small>
                    <small class="${remaining < 0 ? 'text-danger' : 'text-success'}">${remaining < 0 ? 'Over: ' : 'Left: '}${this.formatCurrency(Math.abs(remaining))}</small>
                </div>
            </div>
        </div>`;
    }).join('');

    // Sort state
    if (!this.expensesState._sortCol) this.expensesState._sortCol = 'expense_date';
    if (!this.expensesState._sortDir) this.expensesState._sortDir = 'desc';

    // Expense rows builder
    const buildExpenseRows = (filter = '', showVoided = false, catFilter = 'all') => {
        const q = filter.toLowerCase();
        const source = showVoided ? this.expensesState.allData : activeExpenses;
        const col = this.expensesState._sortCol;
        const dir = this.expensesState._sortDir === 'asc' ? 1 : -1;
        const sorted = [...source].sort((a, b) => {
            if (col === 'amount') return (parseFloat(a.amount || 0) - parseFloat(b.amount || 0)) * dir;
            // @ts-ignore
            if (col === 'expense_date') return (new Date(a.expense_date) - new Date(b.expense_date)) * dir;
            return String(a[col] || '').localeCompare(String(b[col] || '')) * dir;
        });
        return sorted
            .filter(exp => catFilter === 'all' || (exp.category || '').trim() === catFilter)
            .filter(exp => !q || exp.category?.toLowerCase().includes(q) || exp.description?.toLowerCase().includes(q) || exp.vendor?.toLowerCase().includes(q) || String(exp.amount).includes(q) || exp.receipt_number?.toLowerCase().includes(q))
            .map(exp => {
                const isVoid = exp.status === 'void';
                const canEdit = this.hasAccess('expenses_edit') && !isVoid;
                const canVoid = this.hasAccess('expenses_delete') && !isVoid;
                return `<tr class="${isVoid ? 'table-secondary text-decoration-line-through opacity-50' : ''}" data-exp-id="${exp.id}" style="cursor:pointer">
                    <td>${exp.expense_date}</td>
                    <td><span class="badge bg-secondary bg-opacity-25 text-dark">${this.formatStatus(exp.category)}</span></td>
                    <td class="small text-truncate" style="max-width:200px" title="${this.sanitizeHTML(exp.description || '')}">${this.sanitizeHTML(exp.description || '')}</td>
                    <td class="small">${this.sanitizeHTML(exp.vendor || '\u2014')}</td>
                    <td class="small">${this.sanitizeHTML(exp.receipt_number || '\u2014')}</td>
                    <td class="text-end fw-semibold">${isVoid ? '<del>' : ''}${this.formatCurrency(exp.amount)}${isVoid ? '</del>' : ''}</td>
                    <td class="text-end">
                        ${isVoid ? '<span class="badge bg-danger">Voided</span>' : ''}
                        ${canEdit ? `<button class="btn btn-sm btn-outline-primary me-1 expense-edit-btn" data-id="${exp.id}" title="Edit"><i class="bi bi-pencil"></i></button>` : ''}
                        ${canVoid ? `<button class="btn btn-sm btn-outline-danger expense-void-btn" data-id="${exp.id}" data-description="${this.sanitizeHTML(exp.description)}" title="Void"><i class="bi bi-x-circle"></i></button>` : ''}
                    </td>
                </tr>`;
            }).join('') || '<tr><td colspan="7" class="text-center text-muted py-4"><i class="bi bi-inbox fs-3 d-block mb-2"></i>No expenses found</td></tr>';
    };

    container.innerHTML = `
        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <div>
                <h1 class="h3 mb-0">Expense Tracking</h1>
                <small class="text-muted">${periodLabel} \u2014 ${activeExpenses.length} transactions</small>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <a href="resources/expenses-guide.html#expenses" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                <select id="expense-month-filter" class="form-select form-select-sm" style="width:auto">${monthOptions}</select>
                <select id="expense-year-filter" class="form-select form-select-sm" style="width:auto">${yearOptions}</select>
                <button class="btn btn-sm analytics-toggle-btn ${localStorage.getItem('expenses_charts_hidden') === '1' ? 'collapsed btn-outline-primary' : 'btn-primary'}" id="expenses-charts-toggle" type="button" title="Toggle Charts & Analytics">
								<i class="bi bi-bar-chart-line me-1"></i>
								<span class="toggle-label">${localStorage.getItem('expenses_charts_hidden') === '1' ? 'Show Charts' : 'Hide Charts'}</span>
								<i class="bi bi-chevron-up toggle-chevron ms-1"></i>
							</button>
                <button class="btn btn-outline-secondary btn-sm" id="export-expenses-btn"><i class="bi bi-download me-1"></i>Export</button>
                <button class="btn btn-primary btn-sm" id="add-expense-btn"><i class="bi bi-plus-circle me-1"></i>Add Expense</button>
            </div>
        </div>

        <div class="analytics-panel ${localStorage.getItem('expenses_charts_hidden') === '1' ? 'collapsed' : ''}" id="expenses-analytics-panel">
        <!-- KPI Strip -->
        <div class="row g-2 mb-3">
            <div class="col-6 col-lg">
                <div class="card border-0 bg-danger bg-opacity-10 h-100">
                    <div class="card-body py-2 px-3">
                        <div class="d-flex align-items-center gap-2">
                            <div class="rounded-circle bg-danger bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-cash-stack text-danger"></i></div>
                            <div><div class="text-muted small">Total Expenses ${momBadge}</div><div class="fw-bold">${this.formatCurrency(totalExpenses)}</div></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg">
                <div class="card border-0 bg-info bg-opacity-10 h-100">
                    <div class="card-body py-2 px-3">
                        <div class="d-flex align-items-center gap-2">
                            <div class="rounded-circle bg-info bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-receipt text-info"></i></div>
                            <div><div class="text-muted small">Transactions</div><div class="fw-bold">${activeExpenses.length} <small class="text-muted fw-normal">${voidedExpenses.length > 0 ? `(+${voidedExpenses.length} void)` : ''}</small></div></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg">
                <div class="card border-0 bg-warning bg-opacity-10 h-100">
                    <div class="card-body py-2 px-3">
                        <div class="d-flex align-items-center gap-2">
                            <div class="rounded-circle bg-warning bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-calculator text-warning"></i></div>
                            <div><div class="text-muted small">Average</div><div class="fw-bold">${this.formatCurrency(avgExpense)}</div></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg">
                <div class="card border-0 bg-primary bg-opacity-10 h-100">
                    <div class="card-body py-2 px-3">
                        <div class="d-flex align-items-center gap-2">
                            <div class="rounded-circle bg-primary bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-people text-primary"></i></div>
                            <div><div class="text-muted small">Vendors</div><div class="fw-bold">${uniqueVendors}</div></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg">
                <div class="card border-0 bg-success bg-opacity-10 h-100">
                    <div class="card-body py-2 px-3">
                        <div class="d-flex align-items-center gap-2">
                            <div class="rounded-circle bg-success bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-arrow-up-circle text-success"></i></div>
                            <div><div class="text-muted small">Largest</div><div class="fw-bold">${this.formatCurrency(maxExpense)}</div></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Charts + Categories Row -->
        <div class="row g-2 mb-3">
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <h6 class="small fw-bold text-muted mb-2"><i class="bi bi-graph-up me-1"></i>SPENDING TREND</h6>
                        <canvas id="expense-trend-chart" height="100"></canvas>
                    </div>
                </div>
            </div>
            <div class="col-lg-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <h6 class="small fw-bold text-muted mb-2"><i class="bi bi-pie-chart me-1"></i>BY CATEGORY</h6>
                        <canvas id="expense-cat-chart" height="110"></canvas>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <h6 class="small fw-bold text-muted mb-2"><i class="bi bi-bar-chart me-1"></i>TOP CATEGORIES</h6>
                        ${catBars}
                    </div>
                </div>
            </div>
        </div>

        <!-- Vendor Spending & Recurring Expenses -->
        <div class="row g-2 mb-3">
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <h6 class="small fw-bold text-muted mb-2"><i class="bi bi-building me-1"></i>TOP VENDORS</h6>
                        ${sortedVendors.length > 0 ? sortedVendors.slice(0, 6).map(([name, val]) => {
                            const pct = totalExpenses > 0 ? ((val / totalExpenses) * 100).toFixed(1) : 0;
                            const cnt = vendorCount[name] || 0;
                            return `<div class="d-flex align-items-center mb-1">
                                <span class="small text-truncate" style="min-width:120px;max-width:120px" title="${this.sanitizeHTML(name)}">${this.sanitizeHTML(name)}</span>
                                <div class="progress flex-grow-1 mx-2" style="height:6px"><div class="progress-bar bg-primary bg-opacity-75" style="width:${pct}%"></div></div>
                                <span class="small fw-bold text-nowrap">${this.formatCurrency(val)} <span class="text-muted">(${cnt}x)</span></span>
                            </div>`;
                        }).join('') : '<div class="text-muted text-center py-3 small">No vendor data</div>'}
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <h6 class="small fw-bold text-muted mb-2"><i class="bi bi-arrow-repeat me-1"></i>RECURRING EXPENSES <span class="badge bg-info">${recurringExpenses.length}</span></h6>
                        ${recurringExpenses.length > 0 ? `<div class="table-responsive" style="max-height:150px;overflow:auto"><table class="table table-sm table-borderless mb-0"><tbody>
                        ${recurringExpenses.slice(0, 6).map(r => {
                            const avg = r.total / r.count;
                            return `<tr>
                                <td class="small text-truncate" style="max-width:100px" title="${this.sanitizeHTML(r.vendor)}">${this.sanitizeHTML(r.vendor)}</td>
                                <td><span class="badge bg-secondary bg-opacity-25 text-dark small">${this.formatStatus(r.category)}</span></td>
                                <td class="small text-muted">${r.count}x</td>
                                <td class="small text-end fw-semibold">${this.formatCurrency(avg)}/ea</td>
                                <td class="small text-end text-danger fw-bold">${this.formatCurrency(r.total)}</td>
                            </tr>`;
                        }).join('')}
                        </tbody></table></div>` : '<div class="text-muted text-center py-3 small">No recurring patterns detected</div>'}
                    </div>
                </div>
            </div>
        </div>

        <!-- Budget vs Actual Section (only if budget data exists) -->
        ${budgetCards ? `<div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-transparent py-2"><h6 class="mb-0 small fw-bold text-muted"><i class="bi bi-clipboard-data me-1"></i>BUDGET VS ACTUAL (${filterYear})</h6></div>
            <div class="card-body py-2"><div class="row g-2">${budgetCards}</div></div>
        </div>` : ''}

        </div><!-- /analytics-panel -->

        <!-- AI Expense Analysis -->
        <div id="expenses-ai-panel"></div>

        <!-- Expense Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">
                <h6 class="mb-0"><i class="bi bi-table me-1"></i>Expense Records <span class="badge bg-secondary">${this.expensesState.allData.length}</span></h6>
                <div class="d-flex gap-2 align-items-center">
                    <select class="form-select form-select-sm" style="width:auto;max-width:150px" id="expense-cat-filter">
                        <option value="all">All Categories</option>
                        ${uniqueCategories.map(c => `<option value="${c}">${this.formatStatus(c)}</option>`).join('')}
                    </select>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="show-voided-toggle">
                        <label class="form-check-label small" for="show-voided-toggle">Show voided</label>
                    </div>
                    <input type="text" class="form-control form-control-sm" style="max-width:200px" placeholder="Search..." id="expense-search-input">
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height:500px;overflow:auto">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th scope="col" style="cursor:pointer" id="exp-sort-date" title="Expense date">Date <i class="bi bi-arrow-down-up small"></i></th>
                                <th scope="col" title="Expense category">Category</th>
                                <th scope="col" title="Brief description of the expense">Description</th>
                                <th scope="col" title="Vendor or supplier name">Vendor</th>
                                <th scope="col" title="Receipt or reference number">Receipt #</th>
                                <th scope="col" class="text-end" style="cursor:pointer" id="exp-sort-amount" title="Expense amount">Amount <i class="bi bi-arrow-down-up small"></i></th>
                                <th scope="col" class="text-end" style="width:120px">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="expense-items-tbody">${buildExpenseRows()}</tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td colspan="5" class="text-end">Grand Total:</td>
                                <td class="text-end text-danger">${this.formatCurrency(totalExpenses)}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>`;

    // AI Insights
    // @ts-ignore
    try { const _ex = document.getElementById('expenses-ai-panel'); if (_ex && window.HOAInsights) _ex.innerHTML = HOAInsights.expenses(activeExpenses, budgetLookup) || ''; } catch(e) { console.warn('AI Expenses:', e); }

    // Build the modal if it doesn't exist yet
    if (!document.getElementById('expenses-modal')) {
        const expenseCategories = this.getLookupOptions('expense_category').map(o => o.label);
        const vendorOptions = Array.from(new Set(this.expensesState.allData.map(e => (e.vendor || '').trim()).filter(Boolean))).map(v => `<option value="${this.sanitizeHTML(v)}">`).join('');
        const today = new Date().toISOString().split('T')[0];

        document.getElementById('modal-container').innerHTML += `
        <div class="modal fade" id="expenses-modal" tabindex="-1">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header"><h5 class="modal-title" id="expenses-modal-title">Log Expense</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <form id="expenses-form">
                        <div class="modal-body">
                            <input type="hidden" name="id">
                            <div id="budget-info-alert" class="alert alert-info mb-3" style="display: none;">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div><strong>Budget Status:</strong> <span id="budget-status-text"></span></div>
                                    <div class="text-end"><small id="budget-details"></small></div>
                                </div>
                                <div class="progress mt-2" style="height: 20px;"><div id="budget-progress-bar" class="progress-bar" style="width: 0%"></div></div>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6"><label class="form-label">Expense Date</label><input type="date" class="form-control" name="expense_date" required max="${today}"></div>
                                <div class="col-md-6"><label class="form-label">Amount</label><div class="input-group"><span class="input-group-text">&#8369;</span><input type="text" class="form-control format-number" name="amount" required placeholder="0.00" id="expense-amount-input"></div></div>
                                <div class="col-md-6"><label class="form-label">Category</label><select class="form-select" name="category" required id="expense-category-select">${expenseCategories.map(c => `<option value="${c}">${c}</option>`).join('')}</select></div>
                                <div class="col-md-6"><label class="form-label">Payee / Vendor</label><input type="text" class="form-control" name="vendor" list="vendor-list" placeholder="Who was paid?"></div>
                                <div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description" required></textarea></div>
                                <div class="col-md-6"><label class="form-label">Receipt/Invoice #</label><input type="text" class="form-control" name="receipt_number"></div>
                            </div>
                            <datalist id="vendor-list">${vendorOptions}</datalist>
                        </div>
                        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary" id="save-expense-btn">Save Expense</button></div>
                    </form>
                </div>
            </div>
        </div>`;

        // Attach budget-aware form logic
        this._initExpenseBudgetChecker(budgetLookup);
    }

    // Attach form handler
    const budgetForm = document.getElementById('expenses-form');
    // @ts-ignore
    if (budgetForm && !budgetForm._handlerAttached) {
        budgetForm.addEventListener('submit', (e) => this.handleSaveExpense(e));
        // @ts-ignore
        budgetForm._handlerAttached = true;
    }

    // Store budget data for save handler
    this.expenseBudgetData = budgetLookup;

    // --- Analytics Toggle ---
    const expToggle = document.getElementById('expenses-charts-toggle');
    const expPanel = document.getElementById('expenses-analytics-panel');
    if (expToggle && expPanel) {
        expToggle.addEventListener('click', () => {
            const hidden = !expPanel.classList.contains('collapsed');
            expPanel.classList.toggle('collapsed', hidden);
            expToggle.classList.toggle('collapsed', hidden);
            expToggle.classList.toggle('btn-primary', !hidden);
            expToggle.classList.toggle('btn-outline-primary', hidden);
            expToggle.querySelector('.toggle-label').textContent = hidden ? 'Show Charts' : 'Hide Charts';
            localStorage.setItem('expenses_charts_hidden', hidden ? '1' : '0');
        });
    }

    // --- Event Listeners ---
    // @ts-ignore
    container.querySelector('#expense-month-filter').addEventListener('change', (e) => { const val = e.target.value; this.expensesState.filterMonth = (val === 'all') ? 'all' : parseInt(val, 10); this.router(); });
    container.querySelector('#expense-year-filter').addEventListener('change', (e) => { this.expensesState.filterYear = parseInt(e.target.value, 10); this.router(); });

    // Search
    container.querySelector('#expense-search-input')?.addEventListener('input', (e) => {
        // @ts-ignore
        const showVoided = document.getElementById('show-voided-toggle')?.checked || false;
        // @ts-ignore
        const catFilter = document.getElementById('expense-cat-filter')?.value || 'all';
        document.getElementById('expense-items-tbody').innerHTML = buildExpenseRows(e.target.value, showVoided, catFilter);
        this._attachExpenseRowEvents(container);
    });

    // Show voided toggle
    container.querySelector('#show-voided-toggle')?.addEventListener('change', (e) => {
        // @ts-ignore
        const q = document.getElementById('expense-search-input')?.value || '';
        // @ts-ignore
        const catFilter = document.getElementById('expense-cat-filter')?.value || 'all';
        document.getElementById('expense-items-tbody').innerHTML = buildExpenseRows(q, e.target.checked, catFilter);
        this._attachExpenseRowEvents(container);
    });

    // Add expense
    container.querySelector('#add-expense-btn').addEventListener('click', () => {
        const form = document.getElementById('expenses-form');
        if (form) {
            // @ts-ignore
            form.reset();
            // @ts-ignore
            form.querySelector('input[name="id"]').value = '';
            document.getElementById('expenses-modal-title').textContent = 'Add Expense';
            const saveBtn = document.getElementById('save-expense-btn');
            if (saveBtn) { saveBtn.className = 'btn btn-primary'; saveBtn.textContent = 'Save Expense'; }
            new bootstrap.Modal(document.getElementById('expenses-modal')).show();
        }
    });

    // Export
    container.querySelector('#export-expenses-btn').addEventListener('click', () => {
        const rows = this.expensesState.allData;
        const headers = ['Date', 'Category', 'Description', 'Vendor', 'Receipt #', 'Amount', 'Status'];
        const csv = [headers.join(',')].concat(rows.map(r => [
            r.expense_date, `"${(r.category || '').replace(/"/g, '""')}"`, `"${(r.description || '').replace(/"/g, '""')}"`,
            `"${(r.vendor || '').replace(/"/g, '""')}"`, r.receipt_number || '', r.amount, r.status || 'active'
        ].join(','))).join('\n');
        const blob = new Blob([csv], { type: 'text/csv' });
        const url = URL.createObjectURL(blob);
        // @ts-ignore
        const a = document.createElement('a'); a.href = url; a.download = `expenses_${filterYear}_${filterMonth === 'all' ? 'all' : filterMonth}.csv`; a.click();
        URL.revokeObjectURL(url);
    });

    // Category filter
    container.querySelector('#expense-cat-filter')?.addEventListener('change', () => {
        // @ts-ignore
        const q = document.getElementById('expense-search-input')?.value || '';
        // @ts-ignore
        const showVoided = document.getElementById('show-voided-toggle')?.checked || false;
        // @ts-ignore
        const catFilter = document.getElementById('expense-cat-filter')?.value || 'all';
        document.getElementById('expense-items-tbody').innerHTML = buildExpenseRows(q, showVoided, catFilter);
        this._attachExpenseRowEvents(container);
    });

    // Sort by date column
    const refreshTable = () => {
        // @ts-ignore
        const q = document.getElementById('expense-search-input')?.value || '';
        // @ts-ignore
        const showVoided = document.getElementById('show-voided-toggle')?.checked || false;
        // @ts-ignore
        const catFilter = document.getElementById('expense-cat-filter')?.value || 'all';
        document.getElementById('expense-items-tbody').innerHTML = buildExpenseRows(q, showVoided, catFilter);
        this._attachExpenseRowEvents(container);
    };
    container.querySelector('#exp-sort-date')?.addEventListener('click', () => {
        if (this.expensesState._sortCol === 'expense_date') this.expensesState._sortDir = this.expensesState._sortDir === 'asc' ? 'desc' : 'asc';
        else { this.expensesState._sortCol = 'expense_date'; this.expensesState._sortDir = 'desc'; }
        refreshTable();
    });
    container.querySelector('#exp-sort-amount')?.addEventListener('click', () => {
        if (this.expensesState._sortCol === 'amount') this.expensesState._sortDir = this.expensesState._sortDir === 'asc' ? 'desc' : 'asc';
        else { this.expensesState._sortCol = 'amount'; this.expensesState._sortDir = 'desc'; }
        refreshTable();
    });

    // Row events (edit / void)
    this._attachExpenseRowEvents(container);

    // Charts
    setTimeout(() => this._renderExpenseCharts(trendDates, dailyTrend, sortedCategories, totalExpenses), 100);
};

App._initExpenseBudgetChecker = function (budgetLookup) {
    setTimeout(() => {
        const categorySelect = document.getElementById('expense-category-select');
        const amountInput = document.getElementById('expense-amount-input');
        if (!categorySelect || !amountInput) return;

        const updateBudgetInfo = () => {
            // @ts-ignore
            const category = categorySelect.value;
            // @ts-ignore
            const amount = parseFloat(amountInput.value.replace(/,/g, '')) || 0;
            const alert = document.getElementById('budget-info-alert');
            const statusText = document.getElementById('budget-status-text');
            const detailsText = document.getElementById('budget-details');
            const progressBar = document.getElementById('budget-progress-bar');
            const saveBtn = document.getElementById('save-expense-btn');
            if (!alert) return;

            if (budgetLookup[category]) {
                const b = budgetLookup[category];
                // Fix: when editing an existing expense, b.actual (category aggregate)
                // already includes this expense's current amount, so subtract its
                // original amount before adding the new one to avoid double-counting.
                // Only applies when the edited expense's original category matches the
                // category currently selected in the modal.
                const editId = (document.getElementById('expenses-form')?.querySelector('input[name="id"]'))?.value;
                let priorAmount = 0;
                if (editId) {
                    const orig = this.expensesState.allData.find(i => String(i.id) === String(editId));
                    if (orig && orig.category === category) priorAmount = parseFloat(orig.amount) || 0;
                }
                const newActual = (b.actual - priorAmount) + amount;
                const remaining = b.budgeted - newActual;
                const util = b.budgeted > 0 ? (newActual / b.budgeted * 100) : 0;

                alert.style.display = 'block';
                progressBar.style.width = Math.min(util, 100) + '%';
                progressBar.textContent = util.toFixed(1) + '%';

                if (util > 100) { alert.className = 'alert alert-danger mb-3'; progressBar.className = 'progress-bar bg-danger'; statusText.textContent = 'Over Budget!'; if(saveBtn){ saveBtn.className = 'btn btn-danger'; saveBtn.innerHTML = '<i class="bi bi-exclamation-triangle"></i> Save (Over Budget)'; } }
                else if (util > 90) { alert.className = 'alert alert-warning mb-3'; progressBar.className = 'progress-bar bg-warning'; statusText.textContent = 'Near Limit'; if(saveBtn) saveBtn.className = 'btn btn-warning'; }
                else { alert.className = 'alert alert-success mb-3'; progressBar.className = 'progress-bar bg-success'; statusText.textContent = 'Within Budget'; if(saveBtn){ saveBtn.className = 'btn btn-primary'; saveBtn.textContent = 'Save Expense'; } }

                if (detailsText) detailsText.innerHTML = `Budget: <strong>${this.formatCurrency(b.budgeted)}</strong> | Spent: <strong>${this.formatCurrency(b.actual)}</strong> | After: <strong>${this.formatCurrency(newActual)}</strong> | <span class="${remaining < 0 ? 'text-danger' : 'text-success'}">Left: <strong>${this.formatCurrency(remaining)}</strong></span>`;
            } else {
                alert.style.display = 'block';
                alert.className = 'alert alert-secondary mb-3';
                statusText.textContent = 'No budget set for this category';
                if(detailsText) detailsText.textContent = 'Consider creating a budget entry.';
                progressBar.style.width = '0%';
                if(saveBtn){ saveBtn.className = 'btn btn-primary'; saveBtn.textContent = 'Save Expense'; }
            }
        };

        categorySelect.addEventListener('change', updateBudgetInfo);
        amountInput.addEventListener('input', updateBudgetInfo);
        updateBudgetInfo();
    }, 100);
};

App._attachExpenseRowEvents = function (container) {
    container.querySelectorAll('.expense-edit-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            const item = this.expensesState.allData.find(i => String(i.id) === id);
            if (!item) return;
            const form = document.getElementById('expenses-form');
            // @ts-ignore
            form.reset();
            // @ts-ignore
            form.querySelector('input[name="id"]').value = item.id;
            // @ts-ignore
            form.querySelector('input[name="expense_date"]').value = item.expense_date;
            // @ts-ignore
            form.querySelector('input[name="amount"]').value = parseFloat(item.amount).toLocaleString('en', { minimumFractionDigits: 2 });
            // @ts-ignore
            form.querySelector('select[name="category"]').value = item.category;
            // @ts-ignore
            form.querySelector('input[name="vendor"]').value = item.vendor || '';
            // @ts-ignore
            form.querySelector('textarea[name="description"]').value = item.description || '';
            // @ts-ignore
            form.querySelector('input[name="receipt_number"]').value = item.receipt_number || '';
            document.getElementById('expenses-modal-title').textContent = 'Edit Expense';
            new bootstrap.Modal(document.getElementById('expenses-modal')).show();
        });
    });
    container.querySelectorAll('.expense-void-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const id = btn.dataset.id;
            const desc = btn.dataset.description;
            const reason = prompt(`Reason for voiding expense:\n"${desc}"`);
            if (reason && await App.notify.confirm('Are you sure you want to void this expense? This cannot be undone.')) {
                const result = await this.api('void_expense', { id, reason }, 'POST');
                if (result) { this.showNotification(result.message || 'Expense voided.', 'success'); this.expensesState.allData = []; this.router(); }
            }
        });
    });
    // Row-click ? expense overview modal
    container.querySelectorAll('#expense-items-tbody tr[data-exp-id]').forEach(tr => {
        tr.addEventListener('click', (e) => {
            if (e.target.closest('button, a, input')) return;
            this.showExpenseOverviewModal(tr.dataset.expId);
        });
    });
};

App._renderExpenseCharts = async function (trendDates, dailyTrend, sortedCategories, totalExpenses) {
    const chartText = this.theme === 'dark' ? '#d1fae5' : '#333';
    const chartGrid = this.theme === 'dark' ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';

    // Trend line chart
    const trendCtx = document.getElementById('expense-trend-chart');
    if (trendCtx && trendDates.length > 0) {
        // @ts-ignore
        new Chart(trendCtx, {
            type: 'line',
            data: {
                labels: trendDates.map(d => { const dt = new Date(d); return `${dt.getMonth()+1}/${dt.getDate()}`; }),
                datasets: [{ label: 'Daily Spending', data: trendDates.map(d => dailyTrend[d]), borderColor: '#dc3545', backgroundColor: 'rgba(220,53,69,0.08)', fill: true, tension: 0.3, pointRadius: 2, borderWidth: 2 }]
            },
            options: {
                responsive: true, maintainAspectRatio: true,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => '\u20B1' + ctx.parsed.y.toLocaleString('en', { minimumFractionDigits: 2 }) } } },
                scales: { y: { beginAtZero: true, ticks: { color: chartText, callback: v => '\u20B1' + v.toLocaleString(), font: { size: 9 } }, grid: { color: chartGrid } }, x: { ticks: { color: chartText, font: { size: 9 }, maxRotation: 0 }, grid: { display: false } } }
            }
        });
    }

    // Category doughnut
    const catCtx = document.getElementById('expense-cat-chart');
    if (catCtx && sortedCategories.length > 0) {
        const colors = ['#dc3545','#fd7e14','#ffc107','#198754','#0d6efd','#6f42c1','#d63384','#20c997','#0dcaf0','#6c757d'];
        // @ts-ignore
        new Chart(catCtx, {
            type: 'doughnut',
            data: {
                labels: sortedCategories.slice(0, 8).map(([n]) => this.formatStatus(n)),
                datasets: [{ data: sortedCategories.slice(0, 8).map(([, v]) => v), backgroundColor: colors.slice(0, 8), borderWidth: 2, borderColor: this.theme === 'dark' ? '#1a2520' : '#fff' }]
            },
            options: {
                responsive: true, cutout: '60%',
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: ctx => { const pct = ((ctx.parsed / totalExpenses) * 100).toFixed(1); return `${ctx.label}: ?${ctx.parsed.toLocaleString()} (${pct}%)`; } } }
                }
            }
        });
    }
};

App.handleSaveExpense = async function (e) { 
                e.preventDefault();
                const form = e.target;
                const formData = new FormData(form);
                const payload = Object.fromEntries(formData.entries());

                // @ts-ignore
                if(payload.amount) payload.amount = payload.amount.replace(/,/g, '');

                // @ts-ignore
                if (parseFloat(payload.amount) <= 0) {
                    return this.showErrorModal('Expense amount must be greater than zero.');
                }

                // Check budget before saving
                const category = payload.category;
                // @ts-ignore
                const amount = parseFloat(payload.amount);
                
                // @ts-ignore
                if (this.expenseBudgetData && this.expenseBudgetData[category]) {
                    // @ts-ignore
                    const budget = this.expenseBudgetData[category];
                    const newActual = budget.actual + amount;
                    const utilization = budget.budgeted > 0 ? (newActual / budget.budgeted * 100) : 0;
                    
                    if (utilization > 100) {
                        const overAmount = newActual - budget.budgeted;
                        const confirmMsg = `WARNING: This expense will put "${category}" over budget by ${this.formatCurrency(overAmount)}.\\n\\nBudget: ${this.formatCurrency(budget.budgeted)}\\nCurrent: ${this.formatCurrency(budget.actual)}\\nAfter: ${this.formatCurrency(newActual)}\\n\\nDo you want to proceed anyway?`;
                        
                        if (!await App.notify.confirm(confirmMsg)) {
                            return; // User cancelled
                        }
                    }
                }

                const result = await this.api('save_expense', payload, 'POST'); 
                if (result) { 
                    // Clear cached budget data
                    delete this.expenseBudgetData;
                    this.hideModalAndRefresh('expenses-modal', result.message, 'expenses'); 
                } 
            };
