// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Report Center.
 */
App.renderReportsPage = async function (container) {
                if (!this.isModuleEnabled('reports')) return this.renderModuleDisabled(container, 'reports');
                if (!this.hasAccess('reports')) return this.renderAccessDenied(container);

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0">Report Center</h1>
                        <div class="d-flex gap-2 no-print">
                            <button class="btn btn-sm btn-primary" id="print-report-btn" disabled><i class="bi bi-printer"></i> Print Report</button>
                        </div>
                    </div>

                    <div class="card card-body mb-4 no-print">
                        <form id="report-generator-form">
                            <div class="row g-3 align-items-end">
                                <div class="col-md-4">
                                    <label for="report-type" class="form-label">Report Type</label>
                                    <select id="report-type" class="form-select">
                                        <option value="">-- Select a Report --</option>
                                        <option value="collections">Collections Report</option>
                                        <option value="expenses">Expenses Report</option>
                                        <option value="delinquents">Delinquents Report</option>
                                        <option value="good_standing">Good Standing Properties Report</option>
                                        <option value="delinquency_aging">Delinquency Aging Report</option>
                                        <option value="budget_vs_actual">Budget vs. Actual Report</option>
                                        <option value="monthly_income">Monthly Income Report</option>
                                        <option value="daily_income">Daily Income Report</option>
                                    </select>
                                </div>
                                <div class="col-md-3 date-range-fields" style="display: none;">
                                    <label for="start-date" class="form-label">Start Date</label>
                                    <input type="date" id="start-date" class="form-control">
                                </div>
                                <div class="col-md-3 date-range-fields" style="display: none;">
                                    <label for="end-date" class="form-label">End Date</label>
                                    <input type="date" id="end-date" class="form-control">
                                </div>
                                 <div class="col-md-3 year-field" style="display: none;">
                                    <label for="report-year" class="form-label">Year</label>
                                    <input type="number" id="report-year" class="form-control" value="${new Date().getFullYear()}">
                                </div>
                                <div class="col-md-2">
                                    <button type="submit" class="btn btn-success w-100">Generate</button>
                                </div>
                            </div>
                        </form>
                    </div>
                    <div id="report-controls" class="card card-body mb-3 no-print" style="display: none;"></div>
                    <div id="reports-ai-panel"></div>
                    <div id="printable-area">
                        <div id="report-output">
                            <div class="text-center text-muted p-5">
                                <i class="bi bi-search" style="font-size: 4rem;"></i>
                                <p class="lead mt-3">Please select and generate a report to see the results.</p>
                            </div>
                        </div>
                    </div>
                `;
                // AI Analysis panel for Reports
                // @ts-ignore
                try { const _rp = document.getElementById('reports-ai-panel'); if (_rp && window.HOAInsights) _rp.innerHTML = HOAInsights.reportCenter() || ''; } catch(e) { console.warn('AI Reports:', e); }
            };

App.handleGenerateReport = async function (e) {
                e.preventDefault();
                // @ts-ignore
                const reportType = document.getElementById('report-type').value;
                if (!reportType) { App.notify.warning('Please select a report type.'); return; }

                const payload = { report_type: reportType };
                if (reportType === 'collections' || reportType === 'expenses') {
                    // @ts-ignore
                    payload.start_date = document.getElementById('start-date').value;
                    // @ts-ignore
                    payload.end_date = document.getElementById('end-date').value;
                } else if (reportType === 'budget_vs_actual' || reportType === 'monthly_income') {
                    // @ts-ignore
                    payload.year = document.getElementById('report-year').value;
                } else if (reportType === 'daily_income') {
                    // @ts-ignore
                    payload.start_date = document.getElementById('start-date').value || new Date().toISOString().slice(0, 8) + '01';
                    // @ts-ignore
                    payload.end_date = document.getElementById('end-date').value || new Date().toISOString().slice(0, 10);
                }
                
                const result = await this.api('generate_report', payload, 'POST');
                const reportControls = document.getElementById('report-controls');

                if (result && result.data) {
                    // Custom renderers for income reports
                    if (reportType === 'monthly_income' || reportType === 'daily_income') {
                        reportControls.style.display = 'none';
                        this.renderIncomeReport(reportType, result.data, result.summary || {});
                        // @ts-ignore
                        document.getElementById('print-report-btn').disabled = result.data.length === 0;
                    } else {
                        this.reportState.data = result.data;
                        this.reportState.reportType = reportType;
                        this.setupReportConfig(reportType);
                        this.renderReportControls();
                        this.renderReportTable();
                        // @ts-ignore
                        document.getElementById('print-report-btn').disabled = result.data.length === 0;
                        reportControls.style.display = result.data.length > 0 ? 'block' : 'none';
                    }
                } else {
                    document.getElementById('report-output').innerHTML = '<p class="text-center text-danger">Could not generate the report or no data found.</p>';
                    // @ts-ignore
                    document.getElementById('print-report-btn').disabled = true;
                    reportControls.style.display = 'none';
                }
            };

App.setupReportConfig = function (reportType) {
                const reportConfigs = {
                    collections: { title: 'Collections Report', columns: { payment_date: { header: 'Date' }, receipt_display: { header: 'Receipt #', render: item => { const rType = item.receipt_type || (item.payment_type?.includes('bond') ? 'AR' : 'OR'); const cls = rType === 'AR' ? 'bg-info' : 'bg-success'; return `<span class="badge ${cls} me-1" style="font-size:0.6rem">${rType}</span>${item.or_number || '\u2014'}`; } }, property_display: { header: 'Property', render: item => this.formatBlockLot(item.block, item.lot) }, owner_name: { header: 'Owner' }, payment_type: { header: 'Type' }, amount: { header: 'Amount', class: 'text-end' }, processed_by: { header: 'Processed By' } }, defaultSort: 'payment_date' },
                    expenses: { title: 'Expenses Report', columns: { expense_date: { header: 'Date' }, category: { header: 'Category' }, description: { header: 'Description' }, vendor: { header: 'Vendor' }, amount: { header: 'Amount', class: 'text-end' } }, defaultSort: 'expense_date' },
                    delinquents: { title: 'Delinquents Report', columns: { property_display: { header: 'Property', render: item => this.formatBlockLot(item.block, item.lot) }, owner_name: { header: 'Owner' }, unpaid_months: { header: 'Unpaid Months', class: 'text-center' } }, defaultSort: 'unpaid_months' },
                    good_standing: { title: 'Good Standing Properties Report', columns: { property_display: { header: 'Property', render: item => this.formatBlockLot(item.block, item.lot) }, owner_name: { header: 'Owner Name' } }, defaultSort: 'property_display' },
                    delinquency_aging: { title: 'Delinquency Aging Report', columns: { property_display: { header: 'Property', render: item => this.formatBlockLot(item.block, item.lot) }, owner_name: { header: 'Owner' }, '1-30 Days': { header: '1-30 Days', class: 'text-end' }, '31-60 Days': { header: '31-60 Days', class: 'text-end' }, '61-90 Days': { header: '61-90 Days', class: 'text-end' }, '90+ Days': { header: '90+ Days', class: 'text-end' }, total_due: { header: 'Total Due', class: 'text-end' } }, defaultSort: 'total_due' },
                    budget_vs_actual: { title: 'Budget vs. Actual Report', columns: { category: { header: 'Category' }, budgeted_amount: { header: 'Budgeted', class: 'text-end' }, actual_amount: { header: 'Actual', class: 'text-end' }, variance: { header: 'Variance', class: 'text-end' } }, defaultSort: 'category' }
                };
                
                const config = reportConfigs[reportType];
                const renderFunctions = {
                    owner_name: item => `${this.sanitizeHTML(item.first_name || '')} ${this.sanitizeHTML(item.last_name || '')}`.trim(),
                    payment_type: item => this.formatStatus(item.payment_type),
                    amount: item => this.formatCurrency(item.amount),
                    budgeted_amount: item => this.formatCurrency(item.budgeted_amount),
                    actual_amount: item => this.formatCurrency(item.actual_amount),
                    total_due: item => this.formatCurrency(item.total_due),
                    '1-30 Days': item => this.formatCurrency(item['1-30 Days']),
                    '31-60 Days': item => this.formatCurrency(item['31-60 Days']),
                    '61-90 Days': item => this.formatCurrency(item['61-90 Days']),
                    '90+ Days': item => this.formatCurrency(item['90+ Days']),
                    variance: item => {
                        const variance = parseFloat(item.budgeted_amount) - parseFloat(item.actual_amount);
                        const color = variance >= 0 ? 'text-success' : 'text-danger';
                        return `<span class="${color}">${this.formatCurrency(variance)}</span>`;
                    }
                };
                
                this.reportState.allColumns = {};
                for (const key in config.columns) {
                    this.reportState.allColumns[key] = {
                        header: config.columns[key].header,
                        class: config.columns[key].class || '',
                        // FIX: Use the specific render function from renderFunctions if it exists
                        render: renderFunctions[key] || config.columns[key].render || (item => this.sanitizeHTML(item[key]))
                    };
                }
                
                this.reportState.visibleColumns = Object.keys(config.columns);
                this.reportState.sortBy = config.defaultSort;
                this.reportState.sortDir = 'desc';
                this.reportState.filterText = '';
            };

App.renderIncomeReport = function (reportType, data, summary) {
                const outputDiv = document.getElementById('report-output');
                const fmtCurrency = (v) => '₱' + parseFloat(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

                if (reportType === 'monthly_income') {
                    const year = summary.year || new Date().getFullYear();
                    const chartLabels = data.map(d => d.month_name.substring(0, 3));
                    const chartValues = data.map(d => parseFloat(d.total_amount || 0));

                    const rows = data.map(d => {
                        const breakdownBadges = (d.breakdown || []).map(b =>
                            `<span class="badge bg-secondary me-1">${App.sanitizeHTML(b.payment_type)} (${b.count}): ${fmtCurrency(b.amount)}</span>`
                        ).join('');
                        const rowClass = parseFloat(d.total_amount) > 0 ? '' : 'text-muted';
                        return `<tr class="${rowClass}">
                            <td>${App.sanitizeHTML(d.month_name)}</td>
                            <td class="text-center">${d.transaction_count}</td>
                            <td class="text-end fw-semibold">${fmtCurrency(d.total_amount)}</td>
                            <td>${breakdownBadges || '<span class="text-muted">—</span>'}</td>
                        </tr>`;
                    }).join('');

                    outputDiv.innerHTML = `
                        <h5 class="fw-semibold mb-3"><i class="bi bi-graph-up me-2"></i>Monthly Income Report — ${year}</h5>
                        <div class="row g-3 mb-4">
                            <div class="col-md-4"><div class="card card-body text-center border-0 shadow-sm p-3">
                                <div class="small text-muted">Grand Total</div>
                                <div class="h4 mb-0 text-success">${fmtCurrency(summary.grand_total)}</div>
                            </div></div>
                            <div class="col-md-4"><div class="card card-body text-center border-0 shadow-sm p-3">
                                <div class="small text-muted">Average Monthly</div>
                                <div class="h4 mb-0">${fmtCurrency(summary.avg_monthly)}</div>
                            </div></div>
                            <div class="col-md-4"><div class="card card-body text-center border-0 shadow-sm p-3">
                                <div class="small text-muted">Highest Month</div>
                                <div class="h4 mb-0 text-primary">${data.reduce((max, d) => parseFloat(d.total_amount) > parseFloat(max.total_amount) ? d : max, data[0])?.month_name || '—'}</div>
                            </div></div>
                        </div>
                        <div class="card mb-4"><div class="card-body" style="height:300px"><canvas id="monthly-income-chart"></canvas></div></div>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover table-bordered">
                                <thead class="table-light"><tr><th scope="col">Month</th><th scope="col" class="text-center">Transactions</th><th scope="col" class="text-end">Total</th><th scope="col">Breakdown by Type</th></tr></thead>
                                <tbody>${rows}</tbody>
                                <tfoot class="table-light">
                                    <tr class="fw-bold"><td>Total</td><td class="text-center">${data.reduce((s, d) => s + d.transaction_count, 0)}</td><td class="text-end">${fmtCurrency(summary.grand_total)}</td><td></td></tr>
                                </tfoot>
                            </table>
                        </div>`;

                    // Render chart
                    const ctx = document.getElementById('monthly-income-chart');
                    // @ts-ignore
                    if (ctx && window.Chart) {
                        const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
                        const barColor = isDark ? 'rgba(75, 192, 192, 0.7)' : 'rgba(40, 167, 69, 0.7)';
                        const borderColor = isDark ? 'rgba(75, 192, 192, 1)' : 'rgba(40, 167, 69, 1)';
                        // @ts-ignore
                        new Chart(ctx, {
                            type: 'bar',
                            data: {
                                labels: chartLabels,
                                datasets: [{
                                    label: 'Income (₱)',
                                    data: chartValues,
                                    backgroundColor: barColor,
                                    borderColor: borderColor,
                                    borderWidth: 1,
                                    borderRadius: 4
                                }]
                            },
                            options: {
                                responsive: true,
                                maintainAspectRatio: false,
                                plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => '₱' + c.raw.toLocaleString('en-PH', { minimumFractionDigits: 2 }) } } },
                                scales: {
                                    y: { beginAtZero: true, ticks: { callback: (v) => '₱' + (v / 1000).toFixed(0) + 'k', color: isDark ? '#ccc' : '#666' }, grid: { color: isDark ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.1)' } },
                                    x: { ticks: { color: isDark ? '#ccc' : '#666' }, grid: { display: false } }
                                }
                            }
                        });
                    }

                } else if (reportType === 'daily_income') {
                    const rows = data.map(d => {
                        const breakdownBadges = (d.breakdown || []).map(b =>
                            `<span class="badge bg-secondary me-1">${App.sanitizeHTML(b.payment_type)} (${b.count}): ${fmtCurrency(b.amount)}</span>`
                        ).join('');
                        return `<tr>
                            <td>${d.payment_date}</td>
                            <td>${App.sanitizeHTML(d.day_name)}</td>
                            <td class="text-center">${d.transaction_count}</td>
                            <td class="text-end fw-semibold">${fmtCurrency(d.total_amount)}</td>
                            <td>${breakdownBadges || '<span class="text-muted">—</span>'}</td>
                        </tr>`;
                    }).join('');

                    outputDiv.innerHTML = `
                        <h5 class="fw-semibold mb-3"><i class="bi bi-calendar-day me-2"></i>Daily Income Report</h5>
                        <div class="row g-3 mb-4">
                            <div class="col-6 col-md-3"><div class="card card-body text-center border-0 shadow-sm p-3">
                                <div class="small text-muted">Grand Total</div>
                                <div class="h5 mb-0 text-success">${fmtCurrency(summary.grand_total)}</div>
                            </div></div>
                            <div class="col-6 col-md-3"><div class="card card-body text-center border-0 shadow-sm p-3">
                                <div class="small text-muted">Transactions</div>
                                <div class="h5 mb-0">${summary.total_transactions || 0}</div>
                            </div></div>
                            <div class="col-6 col-md-3"><div class="card card-body text-center border-0 shadow-sm p-3">
                                <div class="small text-muted">Days with Income</div>
                                <div class="h5 mb-0">${summary.days_with_income || 0}</div>
                            </div></div>
                            <div class="col-6 col-md-3"><div class="card card-body text-center border-0 shadow-sm p-3">
                                <div class="small text-muted">Average Daily</div>
                                <div class="h5 mb-0">${fmtCurrency(summary.avg_daily)}</div>
                            </div></div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover table-bordered">
                                <thead class="table-light"><tr><th scope="col">Date</th><th scope="col">Day</th><th scope="col" class="text-center">Transactions</th><th scope="col" class="text-end">Total</th><th scope="col">Breakdown by Type</th></tr></thead>
                                <tbody>${rows}</tbody>
                                <tfoot class="table-light">
                                    <tr class="fw-bold"><td colspan="2">Total</td><td class="text-center">${summary.total_transactions || 0}</td><td class="text-end">${fmtCurrency(summary.grand_total)}</td><td></td></tr>
                                </tfoot>
                            </table>
                        </div>`;
                }
            };

App.renderReportControls = function () {
				const controlsDiv = document.getElementById('report-controls');
				const columnCheckboxes = Object.keys(this.reportState.allColumns).map(key => `<div class="form-check form-check-inline"><input class="form-check-input column-toggle" type="checkbox" value="${key}" id="col-toggle-${key}" ${this.reportState.visibleColumns.includes(key) ? 'checked' : ''}><label class="form-check-label" for="col-toggle-${key}">${this.reportState.allColumns[key].header}</label></div>`).join('');
				
				// NEW: Conditionally add the layout selector
				const isListReport = ['good_standing', 'delinquents'].includes(this.reportState.reportType);
				// MODIFIED: Conditionally add layout selector and owner name toggle
				const layoutControlsHtml = isListReport ? `
					<div class="col-lg-2">
						<div class="input-group">
							<span class="input-group-text">Layout</span>
							<select id="report-layout-selector" class="form-select">
								<option value="1" ${this.reportState.columnLayout === 1 ? 'selected' : ''}>1 Column</option>
								<option value="2" ${this.reportState.columnLayout === 2 ? 'selected' : ''}>2 Columns</option>
								<option value="3" ${this.reportState.columnLayout === 3 ? 'selected' : ''}>3 Columns</option>
							</select>
						</div>
					</div>
					<div class="col-auto d-flex align-items-end">
						 <div class="form-check form-switch">
							<input class="form-check-input" type="checkbox" role="switch" id="report-show-owner-toggle" ${this.reportState.showOwnerName ? 'checked' : ''}>
							<label class="form-check-label" for="report-show-owner-toggle">Show Owner Name</label>
						</div>
					</div>
				` : '<div class="col-lg-2"></div><div class="col-auto"></div>'; // Placeholders for alignment

				    controlsDiv.innerHTML = `
					<div class="row g-3 align-items-center">
						<div class="col"><input type="text" id="report-filter-text" class="form-control" placeholder="Search report results..."></div>
						${layoutControlsHtml}
						<div class="col-auto">
							<div class="dropdown">
								<button class="btn btn-outline-secondary dropdown-toggle w-100" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-view-list"></i> Columns</button>
								<div class="dropdown-menu dropdown-menu-end dropdown-menu-columns">${columnCheckboxes}</div>
							</div>
						</div>
					</div>`;
				
				// @ts-ignore
				const debouncedSearch = this.debounce(() => { this.reportState.filterText = document.getElementById('report-filter-text').value; this.renderReportTable(); });
				document.getElementById('report-filter-text').addEventListener('input', debouncedSearch);
				// @ts-ignore
				controlsDiv.querySelectorAll('.column-toggle').forEach(checkbox => { checkbox.addEventListener('change', (e) => { const { value, checked } = e.target; if (checked) { this.reportState.visibleColumns.push(value); } else { this.reportState.visibleColumns = this.reportState.visibleColumns.filter(col => col !== value); } this.renderReportTable(); }); });
};

App.renderReportTable = function () {
				const outputDiv = document.getElementById('report-output');
				const { data, reportType, filterText, sortBy, sortDir, visibleColumns, allColumns, columnLayout, showOwnerName } = this.reportState;
				if (!data) {
					outputDiv.innerHTML = '<div class="text-center text-muted p-5"><p>No data available for this report.</p></div>';
					return;
				}

				const lowercasedFilter = filterText.toLowerCase();
				let filteredData = data.filter(item => {
					return lowercasedFilter === '' || Object.keys(item).some(key => item[key] && item[key].toString().toLowerCase().includes(lowercasedFilter));
				});

				if (sortBy) {
					filteredData.sort((a, b) => {
						if (sortBy === 'property_display') {
							const blockA = parseInt(a.block, 10); const lotA = parseInt(a.lot, 10);
							const blockB = parseInt(b.block, 10); const lotB = parseInt(b.lot, 10);
							if (blockA !== blockB) { return sortDir === 'asc' ? blockA - blockB : blockB - blockA; }
							return sortDir === 'asc' ? lotA - lotB : lotB - lotA;
						}
						const valA = a[sortBy]; const valB = b[sortBy]; let comparison = 0;
						if (valA > valB) comparison = 1; else if (valA < valB) comparison = -1;
						return sortDir === 'desc' ? comparison * -1 : comparison;
					});
				}

				const config = { title: 'Report', columns: allColumns };
                if (reportType === 'collections') config.title = 'Collections Report';
                if (reportType === 'expenses') config.title = 'Expenses Report';
                if (reportType === 'good_standing') config.title = 'Good Standing Properties Report';
				if (reportType === 'delinquents') config.title = 'Delinquents Report';
                if (reportType === 'delinquency_aging') config.title = 'Delinquency Aging Report';
                if (reportType === 'budget_vs_actual') config.title = 'Budget vs. Actual Report';

                // @ts-ignore
                const dateRange = `From: ${document.getElementById('start-date').value || 'Start'} To: ${document.getElementById('end-date').value || 'Today'}`;
				const headerContent = `
					<div class="d-none d-print-block text-center mb-4">
						<img src="${this.settings.logo || ''}" style="max-width: 150px; margin-bottom: 1rem;" alt="Logo">
						<h4>${this.settings.company_name || 'Homeowners Association'}</h4>
						<h5>${config.title}</h5>
						<p>${(reportType !== 'delinquents' && reportType !== 'good_standing') ? dateRange : `As of ${new Date().toLocaleDateString()}`}</p>
						<p class="text-muted">Total Results: ${filteredData.length}</p>
					</div>
					<div class="d-print-none mb-2">
						 <h5 class="mb-0">${config.title}</h5>
						 <span class="badge bg-secondary">Total Results: ${filteredData.length}</span>
					</div>`;

				const isListReport = ['good_standing', 'delinquents'].includes(reportType);
				if (isListReport && columnLayout > 1) {
					const listItems = filteredData.map(item => {
					const propertyDisplay = allColumns['property_display'].render(item);
					const ownerName = showOwnerName ? ` - ${allColumns['owner_name'].render(item)}` : '';
					return `<div class="report-columns-item">${propertyDisplay}${ownerName}</div>`;
				}).join('');
				
				outputDiv.innerHTML = `
					${headerContent}
					<div class="report-column-container report-columns-${columnLayout}">
						${listItems.length > 0 ? listItems : '<p>No results match your search criteria.</p>'}
					</div>`;
				} else {
                
					const orderedVisibleColumns = Object.keys(allColumns).filter(key => visibleColumns.includes(key));

					let headerHtml = orderedVisibleColumns.map(key => {
						const sortIcon = sortBy === key ? (sortDir === 'asc' ? '<i class="bi bi-sort-up-alt ms-1"></i>' : '<i class="bi bi-sort-down ms-1"></i>') : '';
						return `<th scope="col" data-sort-key="${key}">${allColumns[key].header} ${sortIcon}</th>`;
					}).join('');

					let bodyHtml = filteredData.map(item => {
						const cells = orderedVisibleColumns.map(key => {
							const colConfig = allColumns[key];
							return `<td class="${colConfig.class || ''}">${colConfig.render(item)}</td>`;
						}).join('');
						return `<tr>${cells}</tr>`;
					}).join('');
				

                let footerHtml = '';
                if (['collections', 'expenses', 'delinquency_aging', 'budget_vs_actual'].includes(reportType)) {
                    const visibleNumericColumns = orderedVisibleColumns.filter(key => allColumns[key].class && allColumns[key].class.includes('text-end'));
                    const totals = {};
                    visibleNumericColumns.forEach(key => {
                        totals[key] = filteredData.reduce((sum, item) => {
                            let value = 0;
                            if (key === 'variance') {
                                value = parseFloat(item.budgeted_amount) - parseFloat(item.actual_amount);
                            } else {
                                value = parseFloat(item[key]) || 0;
                            }
                            return sum + value;
                        }, 0);
                    });

                    const footerCells = orderedVisibleColumns.map((key, index) => {
                        if (index === 0) {
                            return `<td class="text-end fw-bold" colspan="${orderedVisibleColumns.length - visibleNumericColumns.length}">Total:</td>`;
                        }
                        if (visibleNumericColumns.includes(key)) {
                            const totalValue = totals[key];
                             if (key === 'variance') {
                                const color = totalValue >= 0 ? 'text-success' : 'text-danger';
                                return `<td class="text-end fw-bold"><span class="${color}">${this.formatCurrency(totalValue)}</span></td>`;
                            }
                            return `<td class="text-end fw-bold">${this.formatCurrency(totalValue)}</td>`;
                        }
                        return null; 
                    }).filter(cell => cell !== null);
                    
                    if(visibleNumericColumns.length > 0 && (orderedVisibleColumns.length - visibleNumericColumns.length > 0)) {
                         footerHtml = `<tfoot><tr class="table-light">${footerCells.join('')}</tr></tfoot>`;
                    }
                }

                let visibleColumnCountForNoResults = orderedVisibleColumns.length;

                outputDiv.innerHTML = `
                    <div class="d-none d-print-block text-center mb-4">
                        <img src="${this.settings.logo || ''}" style="max-width: 150px; margin-bottom: 1rem;" alt="Logo">
                        <h4>${this.settings.company_name || 'Homeowners Association'}</h4>
                        <h5>${config.title}</h5>
                        <p>${(reportType !== 'delinquents' && reportType !== 'delinquency_aging' && reportType !== 'good_standing') ? dateRange : `As of ${new Date().toLocaleDateString()}`}</p>
                    </div>
                    <div class="table-responsive card">
                        <table class="table table-striped table-hover mb-0" id="report-table">
                            <thead><tr>${headerHtml}</tr></thead>
                            <tbody>${bodyHtml.length > 0 ? bodyHtml : `<tr><td colspan="${visibleColumnCountForNoResults}" class="text-center p-4">No results match your search criteria.</td></tr>`}</tbody>
                            ${footerHtml}
                        </table>
                    </div>`;
                }
};
