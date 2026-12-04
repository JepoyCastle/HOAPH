// Extracted from app.js on 2026-08-25. Do not re-merge.
/**
 * Main role-aware Dashboard: KPI strip, analytics charts, overdue panel,
 * recent payments / collection rate / announcements, activity widgets,
 * onboarding checklist, and the superadmin integrations status card.
 */
App.renderDashboard = async function(container) {
				if (!this.hasAccess('dashboard')) return this.renderAccessDenied(container);
                
                const role = this.user.role;
                const isFinancial = ['superadmin','admin','treasurer','auditor'].includes(role);
                const canManage = ['superadmin','admin'].includes(role);

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <div>
                            <h3 class="mb-0">Dashboard</h3>
                            <small class="text-muted">${Number(this.user.login_count) > 0 ? 'Welcome back' : 'Welcome'}, ${this.sanitizeHTML(this.user.first_name)}
                                <button type="button" class="guide-help-btn" data-guide-title="Dashboard" data-guide="This home screen follows the month picker on the right. Cards, overdue list, and charts all use that month." aria-label="Dashboard help"><i class="bi bi-question-circle"></i></button>
                            </small>
                        </div>
                        <div class="d-flex gap-1 align-items-center">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="prev-month-btn" title="Previous Month"><i class="bi bi-chevron-left"></i></button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="today-month-btn" style="min-width:130px;"><span id="dashboard-month-label" class="fw-semibold"></span></button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="next-month-btn" title="Next Month"><i class="bi bi-chevron-right"></i></button>
                        </div>
                    </div>
                    
                    <!-- KPI Strip -->
                    <div id="dashboard-kpi-strip" class="row g-2 mb-3"></div>

                    <!-- AI Dashboard Insights -->
                    <div id="dashboard-ai-panel"></div>

                    <!-- Getting Started Checklist -->
                    ${canManage ? '<div id="onboarding-checklist"></div><div id="sample-data-card"></div>' : ''}

                    ${isFinancial ? `
                    <!-- Unified Analytics Card -->
                    ${this.isModuleEnabled('payments') || this.isModuleEnabled('expenses') ? `
                    <div class="analytics-panel ${localStorage.getItem('dashboard_charts_hidden') === '1' ? 'collapsed' : ''}" id="dashboard-analytics-panel">
                    <div class="card shadow-sm border-0 mb-3">
                        <div class="card-header py-2 d-flex justify-content-between align-items-center">
                            <strong><i class="bi bi-bar-chart-line me-1"></i>Analytics</strong>
                            <div class="d-flex gap-2 align-items-center">
                                <select id="dashboard-chart-selector" class="form-select form-select-sm" style="width:auto">
                                    ${this.isModuleEnabled('payments') && this.isModuleEnabled('expenses') ? `<option value="trend">Collections vs Expenses</option>` : ''}
                                    ${this.isModuleEnabled('payments') ? `<option value="daily">Daily Collections</option>` : ''}
                                    ${this.isModuleEnabled('payments') ? `<option value="standing">Payment Standing</option>` : ''}
                                    ${this.isModuleEnabled('expenses') ? `<option value="expense">Expense Breakdown</option>` : ''}
                                </select>
                                <button class="btn btn-sm btn-outline-secondary analytics-toggle-btn ${localStorage.getItem('dashboard_charts_hidden') === '1' ? 'collapsed' : ''}" id="dashboard-charts-toggle" type="button" title="Toggle chart visibility">
                                    <i class="bi bi-chevron-up"></i>
                                </button>
                            </div>
                        </div>
                        <div class="card-body p-2" id="dashboard-chart-body">
                            <div style="position:relative;height:260px"><canvas id="dashboardChart"></canvas></div>
                        </div>
                    </div>
                    </div><!-- /analytics-panel -->
                    ` : ''}

                    <!-- Overdue Management Panel -->
                    ${this.isModuleEnabled('payments') ? `<div class="row g-3 mb-3">
                        <div class="col-lg-8">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                                    <strong><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>Overdue Accounts</strong>
                                    <div class="d-flex gap-1">
                                        <button class="btn btn-sm btn-outline-warning" id="btn-run-flagging" title="Re-scan overdue statuses" aria-label="Refresh overdue flags"><i class="bi bi-arrow-repeat me-1"></i>Refresh Flags</button>
                                        <button class="btn btn-sm btn-outline-danger" id="btn-send-bulk-reminders" title="Send email reminders to all overdue accounts" aria-label="Send overdue email reminders"><i class="bi bi-envelope-exclamation me-1"></i>Send Reminders</button>
                                        <button type="button" class="guide-help-btn" data-guide-title="Overdue reminders" data-guide="Refresh Flags re-scans who is late. Send Reminders emails every overdue account. Check the list first." aria-label="Overdue help">?</button>
                                    </div>
                                </div>
                                <div class="table-responsive" style="max-height:300px;overflow-y:auto;">
                                    <table class="table table-sm table-hover mb-0">
                                        <thead class="table-light"><tr><th scope="col" class="ps-3">Property</th><th scope="col">Owner</th><th scope="col" class="text-center">Months</th><th scope="col" class="text-end pe-3">Balance</th></tr></thead>
                                        <tbody id="overdue-table-body"><tr><td colspan="4" class="text-center text-muted py-3"><div class="spinner-border spinner-border-sm"></div> Loading...</td></tr></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-4">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-header py-2"><strong><i class="bi bi-gear me-1"></i>Billing Automation</strong></div>
                                <div class="card-body p-3" id="billing-cron-status"><div class="text-center text-muted py-3"><div class="spinner-border spinner-border-sm"></div> Loading…</div></div>
                            </div>
                        </div>
                    </div>` : ''}
                    ` : ''}

                    <!-- Bottom Row: Recent Payments + Collection Rate + Activity -->
                    <div class="row g-3 mb-3">
                        ${isFinancial && this.isModuleEnabled('payments') ? `
                        <div class="col-lg-5">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                                    <strong><i class="bi bi-clock-history me-1"></i>Recent Payments</strong>
                                    <a href="#/payments" class="text-decoration-none small">View all</a>
                                </div>
                                <div class="table-responsive" style="max-height:320px;overflow-y:auto;">
                                    <table class="table table-sm table-hover mb-0">
                                        <tbody id="recent-payments-tbody"><tr><td class="text-center text-muted py-4">Loading…</td></tr></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-3">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-header py-2"><strong><i class="bi bi-speedometer2 me-1"></i>Collection Rate</strong></div>
                                <div class="card-body text-center text-muted" id="collection-rate-container">Loading…</div>
                            </div>
                        </div>
                        ` : ''}
                        <div class="col-lg-${isFinancial && this.isModuleEnabled('payments') ? '4' : '12'}">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-header py-2"><strong><i class="bi bi-megaphone me-1"></i>Announcements</strong></div>
                                <div class="list-group list-group-flush" id="dashboard-announcements" style="max-height:320px;overflow-y:auto;"></div>
                                <div class="card-footer py-1 text-center"><a href="#/announcements" class="text-decoration-none small">View all</a></div>
                            </div>
                        </div>
                    </div>

                    <!-- Activity widgets (maintenance, violations, etc.) -->
                    <div id="dashboard-widgets-container"></div>

                    ${role === 'superadmin' ? '<div id="dashboard-integrations-card" class="mb-3"></div>' : ''}
                `;

                // Load announcements, dashboard data, and widgets in parallel
                const [annResult] = await Promise.all([
                    this.api('get_data', { type: 'announcements', limit: 5 }, 'GET'),
                    this.updateDashboardData(),
                    this.loadDashboardWidgets(document.getElementById('dashboard-widgets-container')),
                    canManage ? this.loadOnboardingChecklist() : Promise.resolve(),
                    canManage ? this.loadSampleDataCard() : Promise.resolve()
                ]);
                // Integration status card (superadmin only, best-effort)
                if (role === 'superadmin') this.loadDashboardIntegrationStatus();

                const annContainer = document.getElementById('dashboard-announcements');
                if (annResult && annResult.data && annResult.data.length > 0) {
                    annContainer.innerHTML = annResult.data.map(a => `
                        <div class="list-group-item list-group-item-action px-3 py-2">
                            <div class="d-flex justify-content-between">
                                <strong class="small">${this.sanitizeHTML(a.title)}</strong>
                                <small class="text-muted">${new Date(a.created_at).toLocaleDateString()}</small>
                            </div>
                            <p class="mb-0 text-muted small">${this.stripHTML(a.content).substring(0, 100)}...</p>
                        </div>`).join('');
                } else {
                    annContainer.innerHTML = '<div class="list-group-item text-center text-muted small py-3">No recent announcements.</div>';
                }

                // Dashboard charts toggle
                const dashToggle = document.getElementById('dashboard-charts-toggle');
                const dashPanel = document.getElementById('dashboard-analytics-panel');
                if (dashToggle && dashPanel) {
                    dashToggle.addEventListener('click', () => {
                        const hidden = !dashPanel.classList.contains('collapsed');
                        dashPanel.classList.toggle('collapsed', hidden);
                        dashToggle.classList.toggle('collapsed', hidden);
                        localStorage.setItem('dashboard_charts_hidden', hidden ? '1' : '0');
                    });
                }

                // Chart selector
                const chartSelector = document.getElementById('dashboard-chart-selector');
                if (chartSelector) {
                    const saved = localStorage.getItem('dashboard_chart_type');
                    // @ts-ignore
                    if (saved && chartSelector.querySelector(`option[value="${saved}"]`)) chartSelector.value = saved;
                    chartSelector.addEventListener('change', () => this.renderDashboardChart());
                }

                // Month navigation (moved off the shared global-delegated listener —
                // these controls only exist while this page is rendered).
                document.getElementById('prev-month-btn')?.addEventListener('click', () => {
                    this.dashboardState.currentMonth--;
                    if (this.dashboardState.currentMonth < 1) { this.dashboardState.currentMonth = 12; this.dashboardState.currentYear--; }
                    this.updateDashboardData();
                });
                document.getElementById('next-month-btn')?.addEventListener('click', () => {
                    this.dashboardState.currentMonth++;
                    if (this.dashboardState.currentMonth > 12) { this.dashboardState.currentMonth = 1; this.dashboardState.currentYear++; }
                    this.updateDashboardData();
                });
                document.getElementById('today-month-btn')?.addEventListener('click', () => {
                    this.dashboardState.currentMonth = new Date().getMonth() + 1;
                    this.dashboardState.currentYear = new Date().getFullYear();
                    this.updateDashboardData();
                });
            };

App.getRoleDashboardConfig = function() {
                // Kept for backwards compat but no longer used for rendering
                return { dashboardTitle: 'Dashboard', subtitle: '', defaultConfig: {}, showCustomize: false, showCharts: true, showAnnouncements: true, showRecentPayments: true };
            };

App.updateDashboardData = async function() {
                const result = await this.api('get_dashboard_data', { month: this.dashboardState.currentMonth, year: this.dashboardState.currentYear }, 'GET');
                if (!result || !result.data) return;
                const d = result.data;
                const role = this.user.role;
                const isFinancial = ['superadmin','admin','treasurer','auditor'].includes(role);
                const isCurrent = d.is_current_month;

                // Month label in navigation button
                document.getElementById('dashboard-month-label').textContent = d.selected_month;

                // --- Helper: format trend arrow ---
                const trendBadge = (current, previous) => {
                    if (!previous || previous === 0) return '';
                    const pct = ((current - previous) / previous * 100).toFixed(0);
                    // @ts-ignore
                    if (pct > 0) return `<span class="badge bg-success-subtle text-success ms-1"><i class="bi bi-arrow-up-short"></i>${pct}%</span>`;
                    // @ts-ignore
                    if (pct < 0) return `<span class="badge bg-danger-subtle text-danger ms-1"><i class="bi bi-arrow-down-short"></i>${Math.abs(pct)}%</span>`;
                    return `<span class="badge bg-secondary-subtle text-secondary ms-1">0%</span>`;
                };

                // --- KPI Strip ---
                const netIncome = d.net_income;
                const kpiGrid = document.getElementById('dashboard-kpi-strip');
                let kpis = [];

                if (isFinancial) {
                    if (this.isModuleEnabled('payments')) kpis.push({ label: 'Collections', value: this.formatCurrency(d.total_monthly_collection), trend: trendBadge(d.total_monthly_collection, d.prev_monthly_collection), color: 'success', icon: 'bi-cash-coin', sub: `${d.payments_count} transactions` });
                    if (this.isModuleEnabled('expenses')) kpis.push({ label: 'Expenses', value: this.formatCurrency(d.total_monthly_expenses), trend: trendBadge(d.total_monthly_expenses, d.prev_monthly_expenses), color: 'danger', icon: 'bi-receipt', sub: `${d.expenses_count} records` });
                    if (this.isModuleEnabled('payments') && this.isModuleEnabled('expenses')) kpis.push({ label: 'Net Income', value: this.formatCurrency(netIncome), color: netIncome >= 0 ? 'primary' : 'danger', icon: netIncome >= 0 ? 'bi-graph-up-arrow' : 'bi-graph-down-arrow', sub: netIncome >= 0 ? 'Surplus' : 'Deficit' });
                    if (this.isModuleEnabled('payments')) kpis.push({ label: 'Total Delinquency', value: this.formatCurrency(d.total_delinquents), color: 'warning', icon: 'bi-exclamation-triangle', sub: `${d.delinquent_properties_count} properties` });
                    if (isCurrent && this.isModuleEnabled('payments')) {
                        kpis.push({ label: 'Today\'s Collections', value: this.formatCurrency(d.total_today_collection), color: 'info', icon: 'bi-calendar-check', sub: new Date().toLocaleDateString() });
                    }
                    kpis.push({ label: 'Occupied', value: `${d.occupied_properties} / ${d.total_properties}`, color: 'secondary', icon: 'bi-houses', sub: `${d.billable_properties} billable` });
                } else if (role === 'cashier') {
                    if (this.isModuleEnabled('payments')) {
                        if (isCurrent) kpis.push({ label: 'Today\'s Collections', value: this.formatCurrency(d.total_today_collection), color: 'info', icon: 'bi-calendar-check', sub: new Date().toLocaleDateString() });
                        kpis.push({ label: 'Monthly Collections', value: this.formatCurrency(d.total_monthly_collection), color: 'success', icon: 'bi-cash-coin', sub: `${d.payments_count} transactions` });
                    }
                } else {
                    kpis.push({ label: 'Occupied', value: `${d.occupied_properties} / ${d.total_properties}`, color: 'secondary', icon: 'bi-houses', sub: `${d.billable_properties} billable` });
                    if (isCurrent) kpis.push({ label: 'Today\'s Collections', value: this.formatCurrency(d.total_today_collection), color: 'info', icon: 'bi-calendar-check', sub: new Date().toLocaleDateString() });
                }

                const colSize = kpis.length <= 4 ? 3 : (kpis.length === 5 ? '' : 2);
                kpiGrid.innerHTML = kpis.map(k => `
                    <div class="col-md-${colSize} col-6">
                        <div class="card shadow-sm border-0 h-100">
                            <div class="card-body py-2 px-3">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <div class="text-muted small text-uppercase">${k.label}</div>
                                        <div class="fs-5 fw-bold text-${k.color}">${k.value}${k.trend || ''}</div>
                                        <div class="text-muted" style="font-size:0.72rem;">${k.sub}</div>
                                    </div>
                                    <i class="bi ${k.icon} text-${k.color}" style="font-size:1.5rem;opacity:0.35;"></i>
                                </div>
                            </div>
                        </div>
                    </div>`).join('');

                // --- Recent Payments (month-scoped) ---
                const recentTbody = document.getElementById('recent-payments-tbody');
                if (recentTbody) {
                    if (d.recent_payments && d.recent_payments.length > 0) {
                        recentTbody.innerHTML = d.recent_payments.map(p => {
                            const typeLabel = (p.payment_type || '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
                            return `<tr>
                                <td class="ps-3">
                                    <div class="fw-semibold small">${this.sanitizeHTML(p.first_name || '')} ${this.sanitizeHTML(p.last_name || '')}</div>
                                    <div class="text-muted" style="font-size:0.72rem;">Blk ${p.block} Lot ${p.lot} \u2014 ${p.payment_date} \u2014 ${typeLabel}</div>
                                </td>
                                <td class="text-end pe-3 align-middle fw-bold text-success small">${this.formatCurrency(p.amount)}</td>
                            </tr>`;
                        }).join('');
                    } else {
                        recentTbody.innerHTML = '<tr><td colspan="2" class="text-center text-muted py-4"><i class="bi bi-inbox fs-4 d-block mb-1"></i>No payments this month.</td></tr>';
                    }
                }

                // --- Collection Rate ---
                const rateContainer = document.getElementById('collection-rate-container');
                if (rateContainer) {
                    const rate = d.billable_properties > 0 ? Math.round((d.properties_paid_this_month / d.billable_properties) * 100) : 0;
                    const rateColor = rate >= 70 ? 'success' : rate >= 40 ? 'warning' : 'danger';
                    rateContainer.innerHTML = `
                        <div class="position-relative d-inline-block" style="width:130px;height:130px;">
                            <canvas id="rateGauge" width="130" height="130"></canvas>
                            <div class="position-absolute top-50 start-50 translate-middle text-center">
                                <div class="fs-3 fw-bold text-${rateColor}">${rate}%</div>
                            </div>
                        </div>
                        <div class="mt-2 small text-muted">${d.properties_paid_this_month} of ${d.billable_properties} billable</div>
                        <div class="small text-muted">properties paid this month</div>`;
                    // Draw gauge
                    // @ts-ignore
                    const gaugeCtx = document.getElementById('rateGauge')?.getContext('2d');
                    if (gaugeCtx) {
                        const colors = { success: '#10b981', warning: '#f59e0b', danger: '#ef4444' };
                        const angle = (rate / 100) * 2 * Math.PI;
                        gaugeCtx.beginPath(); gaugeCtx.arc(65, 65, 55, 0, 2 * Math.PI); gaugeCtx.strokeStyle = this.theme === 'dark' ? '#333' : '#e5e7eb'; gaugeCtx.lineWidth = 12; gaugeCtx.stroke();
                        if (rate > 0) { gaugeCtx.beginPath(); gaugeCtx.arc(65, 65, 55, -Math.PI / 2, -Math.PI / 2 + angle); gaugeCtx.strokeStyle = colors[rateColor]; gaugeCtx.lineWidth = 12; gaugeCtx.lineCap = 'round'; gaugeCtx.stroke(); }
                    }
                }

                // --- AI Insights Panel ---
                try {
                    const aiPanel = document.getElementById('dashboard-ai-panel');
                    // @ts-ignore
                    if (aiPanel && window.HOAInsights) {
                        const cr = d.billable_properties > 0 ? (d.properties_paid_this_month / d.billable_properties * 100) : 0;
                        // @ts-ignore
                        aiPanel.innerHTML = HOAInsights.dashboard({
                            collection_rate: cr,
                            total_delinquency_amount: d.total_delinquents,
                            delinquent_count: d.delinquent_properties_count,
                            total_properties: d.total_properties,
                            total_collections: d.total_monthly_collection,
                            total_expenses: d.total_monthly_expenses,
                            monthly_trend: d.trend_data
                        }) || '';
                    }
                } catch(e) { console.warn('AI Dashboard:', e); }

                // --- Charts (financial roles only) ---
                if (!isFinancial) return;

                // Store data for chart redrawing on selector change
                this.dashboardState.chartData = d;
                this.renderDashboardChart();

                // --- Overdue Management Panel ---
                this.loadOverduePanel();
            };

App.renderDashboardChart = function() {
                const d = this.dashboardState.chartData;
                if (!d) return;

                if (this.dashboardState.activeChart) {
                    this.dashboardState.activeChart.destroy();
                    this.dashboardState.activeChart = null;
                }

                const selector = document.getElementById('dashboard-chart-selector');
                const chartBody = document.getElementById('dashboard-chart-body');
                if (!selector || !chartBody) return;
                // @ts-ignore
                const type = selector.value;
                localStorage.setItem('dashboard_chart_type', type);

                chartBody.innerHTML = '<div style="position:relative;height:260px"><canvas id="dashboardChart"></canvas></div>';
                // @ts-ignore
                const ctx = document.getElementById('dashboardChart')?.getContext('2d');
                if (!ctx) return;

                const chartText = this.theme === 'dark' ? '#ccc' : '#555';
                const chartGrid = this.theme === 'dark' ? 'rgba(255,255,255,0.06)' : 'rgba(0,0,0,0.06)';
                const currFmt = val => this.formatCurrency(val);

                switch (type) {
                    case 'trend':
                        if (!d.trend_data || !d.trend_data.length) { chartBody.innerHTML = '<div class="text-center text-muted py-5"><i class="bi bi-graph-up fs-2 d-block mb-2"></i>No trend data available.</div>'; return; }
                        // @ts-ignore
                        this.dashboardState.activeChart = new Chart(ctx, {
                            type: 'bar',
                            data: {
                                labels: d.trend_data.map(t => t.label),
                                datasets: [
                                    { label: 'Collections', data: d.trend_data.map(t => t.collections), backgroundColor: 'rgba(16,185,129,0.7)', borderRadius: 4 },
                                    { label: 'Expenses', data: d.trend_data.map(t => t.expenses), backgroundColor: 'rgba(239,68,68,0.7)', borderRadius: 4 }
                                ]
                            },
                            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'top', labels: { color: chartText, usePointStyle: true, pointStyle: 'rectRounded', padding: 15 } }, tooltip: { callbacks: { label: c => ` ${c.dataset.label}: ${this.formatCurrency(c.raw)}` } } }, scales: { y: { beginAtZero: true, ticks: { color: chartText, callback: currFmt }, grid: { color: chartGrid } }, x: { ticks: { color: chartText }, grid: { display: false } } } }
                        });
                        break;

                    case 'daily':
                        if (!d.daily_collections || !d.daily_collections.length) { chartBody.innerHTML = '<div class="text-center text-muted py-5"><i class="bi bi-bar-chart fs-2 d-block mb-2"></i>No daily collections for this month.</div>'; return; }
                        // @ts-ignore
                        this.dashboardState.activeChart = new Chart(ctx, {
                            type: 'bar',
                            data: {
                                labels: d.daily_collections.map(c => c.day),
                                datasets: [{ label: 'Collections', data: d.daily_collections.map(c => parseFloat(c.total)), backgroundColor: 'rgba(59,130,246,0.6)', borderRadius: 3, barPercentage: 0.7 }]
                            },
                            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => ` Day ${c.label}: ${this.formatCurrency(c.raw)}` } } }, scales: { y: { beginAtZero: true, ticks: { color: chartText, callback: currFmt }, grid: { color: chartGrid } }, x: { ticks: { color: chartText }, grid: { display: false } } } }
                        });
                        break;

                    case 'standing':
                        if (!d.property_standing_counts || !d.property_standing_counts.length) { chartBody.innerHTML = '<div class="text-center text-muted py-5"><i class="bi bi-pie-chart fs-2 d-block mb-2"></i>No standing data available.</div>'; return; }
                        const sc = { 'Good Standing': '#10b981', 'Delinquent': '#ef4444', 'N/A': '#9ca3af', 'On Terms': '#3b82f6' };
                        // @ts-ignore
                        this.dashboardState.activeChart = new Chart(ctx, {
                            type: 'doughnut',
                            data: {
                                labels: d.property_standing_counts.map(s => s.standing_status),
                                datasets: [{ data: d.property_standing_counts.map(s => s.count), backgroundColor: d.property_standing_counts.map(s => sc[s.standing_status] || '#6b7280'), borderColor: this.theme === 'dark' ? '#1e1e1e' : '#fff', borderWidth: 2 }]
                            },
                            options: { responsive: true, maintainAspectRatio: false, cutout: '60%', plugins: { legend: { position: 'bottom', labels: { color: chartText, usePointStyle: true, pointStyle: 'circle', padding: 12, font: { size: 11 } } } } }
                        });
                        break;

                    case 'expense':
                        if (!d.expenses_by_category || !d.expenses_by_category.length) { chartBody.innerHTML = '<div class="text-center text-muted py-5"><i class="bi bi-journal-x fs-2 d-block mb-2"></i>No expenses this month.</div>'; return; }
                        const cc = ['#3b82f6','#ef4444','#f59e0b','#10b981','#8b5cf6','#ec4899','#06b6d4','#f97316','#6366f1','#14b8a6'];
                        // @ts-ignore
                        this.dashboardState.activeChart = new Chart(ctx, {
                            type: 'doughnut',
                            data: {
                                labels: d.expenses_by_category.map(e => e.category),
                                datasets: [{ data: d.expenses_by_category.map(e => parseFloat(e.total)), backgroundColor: cc.slice(0, d.expenses_by_category.length), borderColor: this.theme === 'dark' ? '#1e1e1e' : '#fff', borderWidth: 2 }]
                            },
                            options: { responsive: true, maintainAspectRatio: false, cutout: '55%', plugins: { legend: { position: 'bottom', labels: { color: chartText, usePointStyle: true, pointStyle: 'circle', padding: 8, font: { size: 10 } } }, tooltip: { callbacks: { label: c => ` ${c.label}: ${this.formatCurrency(c.raw)}` } } } }
                        });
                        break;
                }
            };

App.loadOverduePanel = async function() {
                // Load overdue flags
                const overdueBody = document.getElementById('overdue-table-body');
                const cronStatus = document.getElementById('billing-cron-status');
                if (!overdueBody && !cronStatus) return;

                try {
                    const [overdueResult, cronResult] = await Promise.all([
                        this.api('get_overdue_summary', {}, 'GET'),
                        this.api('get_billing_cron_status', {}, 'GET')
                    ]);

                    // Overdue Table
                    if (overdueBody && overdueResult?.data) {
                        const flags = overdueResult.data;
                        if (flags.length === 0) {
                            overdueBody.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-4"><i class="bi bi-check-circle text-success fs-4 d-block mb-1"></i>No overdue accounts!</td></tr>';
                        } else {
                            overdueBody.innerHTML = flags.map(f => {
                                const severity = (f.unpaid_months >= 6) ? 'danger' : 'warning';
                                return `<tr>
                                    <td class="ps-3"><span class="badge bg-${severity}-subtle text-${severity} me-1">${f.unpaid_months}mo</span>Blk ${this.sanitizeHTML(f.block)} Lot ${this.sanitizeHTML(f.lot)}</td>
                                    <td class="small">${this.sanitizeHTML((f.first_name || '') + ' ' + (f.last_name || ''))}</td>
                                    <td class="text-center"><span class="badge bg-${severity}">${f.unpaid_months}</span></td>
                                    <td class="text-end pe-3 fw-bold text-${severity}">${this.formatCurrency(f.balance)}</td>
                                </tr>`;
                            }).join('');
                        }
                    }

                    // Cron Status
                    if (cronStatus && cronResult?.data) {
                        const cs = cronResult.data;
                        const lastRun = cs.last_cron_run ? new Date(cs.last_cron_run.started_at).toLocaleString() : 'Never';
                        const lastGen = cs.last_arrears_generation ? new Date(cs.last_arrears_generation).toLocaleString() : 'Never';
                        const reminderDay = cs.settings?.overdue_reminder_day || '1';
                        const reminderEnabled = cs.settings?.overdue_reminder_enabled === '1';
                        const cronEnabled = cs.settings?.cron_billing_enabled === '1';

                        cronStatus.innerHTML = `
                            <div class="small">
                                <div class="d-flex justify-content-between py-1 border-bottom">
                                    <span class="text-muted">Cron Status</span>
                                    <span class="badge bg-${cronEnabled ? 'success' : 'secondary'}">${cronEnabled ? 'Active' : 'Disabled'}</span>
                                </div>
                                <div class="d-flex justify-content-between py-1 border-bottom">
                                    <span class="text-muted">Last Cron Run</span>
                                    <span class="fw-semibold">${lastRun}</span>
                                </div>
                                <div class="d-flex justify-content-between py-1 border-bottom">
                                    <span class="text-muted">Last Dues Generated</span>
                                    <span class="fw-semibold">${lastGen}</span>
                                </div>
                                <div class="d-flex justify-content-between py-1 border-bottom">
                                    <span class="text-muted">Active Overdue Flags</span>
                                    <span class="fw-bold text-warning">${cs.active_overdue_flags}</span>
                                </div>
                                <div class="d-flex justify-content-between py-1 border-bottom">
                                    <span class="text-muted">Reminders This Month</span>
                                    <span class="fw-semibold">${cs.reminders_sent_this_month}</span>
                                </div>
                                <div class="d-flex justify-content-between py-1 border-bottom">
                                    <span class="text-muted">Email Reminders</span>
                                    <span class="badge bg-${reminderEnabled ? 'success' : 'secondary'}">${reminderEnabled ? 'On' : 'Off'} (Day ${reminderDay})</span>
                                </div>
                                <div class="mt-2">
                                    <a href="#/settings" class="btn btn-sm btn-outline-secondary w-100"><i class="bi bi-gear me-1"></i>Configure</a>
                                </div>
                            </div>`;
                    }
                } catch(e) { console.warn('Overdue panel:', e); }

                // Button handlers
                document.getElementById('btn-run-flagging')?.addEventListener('click', async () => {
                    const btn = document.getElementById('btn-run-flagging');
                    // @ts-ignore
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Scanning...';
                    try {
                        const r = await this.api('run_overdue_flagging', {}, 'POST');
                        if (r?.data) {
                            this.showToast(`Flagging complete: ${r.data.newly_flagged} new, ${r.data.cleared} cleared, ${r.data.total_delinquent} total delinquent`, 'success');
                            this.loadOverduePanel();
                        }
                    } catch(e) { this.showToast('Flagging failed: ' + e.message, 'danger'); }
                    // @ts-ignore
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Refresh Flags';
                });

                document.getElementById('btn-send-bulk-reminders')?.addEventListener('click', async () => {
                    if (!await App.notify.confirm('Send email reminders to all delinquent homeowners?\n\nThis will send SOA emails with payment reminders to accounts that are 4+ months overdue.')) return;
                    const btn = document.getElementById('btn-send-bulk-reminders');
                    // @ts-ignore
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sending...';
                    try {
                        const r = await this.api('send_bulk_reminders', {}, 'POST');
                        if (r?.data) {
                            this.showToast(`Reminders: ${r.data.sent} sent, ${r.data.skipped} skipped, ${r.data.failed} failed`, r.data.failed > 0 ? 'warning' : 'success');
                            this.loadOverduePanel();
                        }
                    } catch(e) { this.showToast('Send failed: ' + e.message, 'danger'); }
                    // @ts-ignore
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-envelope-exclamation me-1"></i>Send Reminders';
                });
            };

App.renderDashboardCustomizeModal = function() {
                // No longer used - dashboard is now auto-configured by role
            };

App.loadOnboardingChecklist = async function() {
                const container = document.getElementById('onboarding-checklist');
                if (!container) return;
                try {
                    const result = await this.api('get_onboarding_progress', {}, 'GET');
                    if (!result || !result.data) return;
                    const { steps, completed, total, dismissed, all_done } = result.data;

                    // Don't show if dismissed or all done
                    if (dismissed || all_done) { container.innerHTML = ''; return; }

                    const pct = Math.round((completed / total) * 100);

                    const stepIcons = {
                        wizard: 'magic',
                        billing: 'cash-coin',
                        owners: 'people-fill',
                        properties: 'house-fill',
                        payments: 'credit-card-2-front-fill',
                        email: 'envelope-at-fill',
                        logo: 'image-fill',
                    };

                    container.innerHTML = `
                        <div class="card shadow-sm border-0 mb-3" style="border-left:4px solid var(--bs-primary)!important;">
                            <div class="card-header py-2 px-3 d-flex justify-content-between align-items-center bg-primary bg-opacity-10 border-0">
                                <div class="d-flex align-items-center gap-2">
                                    <i class="bi bi-rocket-takeoff-fill text-primary"></i>
                                    <strong class="text-primary">Getting Started</strong>
                                    <span class="badge bg-primary">${completed}/${total} done</span>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <div class="d-none d-sm-flex align-items-center gap-1">
                                        <div class="progress" style="width:100px;height:6px;">
                                            <div class="progress-bar bg-primary" style="width:${pct}%"></div>
                                        </div>
                                        <small class="text-muted">${pct}%</small>
                                    </div>
                                    <button class="btn btn-sm btn-link text-muted p-0 ms-1" id="dismiss-onboarding" title="Dismiss"><i class="bi bi-x-lg"></i></button>
                                </div>
                            </div>
                            <div class="card-body py-2 px-3">
                                <p class="text-muted small mb-2">Complete these steps to get your HOA system up and running. Click any item to go directly to that section.</p>
                                <div class="row g-2">
                                    ${steps.map((s, i) => {
                                        // @ts-ignore
                                        const icon = stepIcons[s.key] || 'check-circle';
                                        const stepNum = i + 1;
                                        if (s.done) {
                                            return `
                                            <div class="col-md-6 col-xl-4">
                                                <a href="${this.sanitizeHTML(s.url)}" class="text-decoration-none d-flex align-items-center gap-2 p-2 rounded bg-success bg-opacity-10 border border-success border-opacity-25" style="min-height:52px;">
                                                    <div class="flex-shrink-0 rounded-circle bg-success d-flex align-items-center justify-content-center" style="width:28px;height:28px;">
                                                        <i class="bi bi-check-lg text-white" style="font-size:0.75rem;"></i>
                                                    </div>
                                                    <div class="overflow-hidden">
                                                        <div class="small fw-semibold text-decoration-line-through text-muted text-truncate">${s.label}</div>
                                                        <div class="text-success" style="font-size:0.68rem;">${s.hint || 'Complete'}</div>
                                                    </div>
                                                </a>
                                            </div>`;
                                        } else {
                                            return `
                                            <div class="col-md-6 col-xl-4">
                                                <a href="${this.sanitizeHTML(s.url)}" class="text-decoration-none d-flex align-items-center gap-2 p-2 rounded border border-primary border-opacity-25 bg-white onboarding-step-link" style="min-height:52px;">
                                                    <div class="flex-shrink-0 rounded-circle bg-primary bg-opacity-10 d-flex align-items-center justify-content-center text-primary" style="width:28px;height:28px;font-size:0.7rem;font-weight:700;">${stepNum}</div>
                                                    <div class="overflow-hidden">
                                                        <div class="small fw-semibold text-dark text-truncate">${s.label} <i class="bi bi-arrow-right-short text-primary"></i></div>
                                                        <div class="text-muted" style="font-size:0.68rem;">${s.hint || ''}</div>
                                                    </div>
                                                </a>
                                            </div>`;
                                        }
                                    }).join('')}
                                </div>
                            </div>
                        </div>
                    `;

                    document.getElementById('dismiss-onboarding')?.addEventListener('click', async () => {
                        await this.api('dismiss_onboarding', {}, 'POST');
                        container.innerHTML = '';
                    });
                } catch(e) { console.warn('Onboarding checklist:', e); }
            };

// Optional sample HOA (HOAPH-16): an obviously fake dataset to look around in, removable in one click.
// Shown only to managers, only while the HOA is empty (offer to load) or while sample data is loaded (offer to remove).
App.loadSampleDataCard = async function() {
                const container = document.getElementById('sample-data-card');
                if (!container) return;
                try {
                    const res = await this.api('get_sample_data_status', {}, 'GET', false);
                    if (!res || res.status !== 'success' || !res.data) { container.innerHTML = ''; return; }
                    const st = res.data;

                    if (st.loaded) {
                        container.innerHTML = `
                            <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 py-2" role="status">
                                <div class="small">
                                    <i class="bi bi-flask me-1"></i><strong>Sample data is on.</strong>
                                    The homeowners, payments and other records marked <strong>SAMPLE</strong> are fake, so you can look around.
                                    They are not billed. Remove them when you are ready to enter your own.
                                </div>
                                <button type="button" class="btn btn-sm btn-warning" id="remove-sample-data-btn"><i class="bi bi-trash3 me-1"></i>Remove sample data</button>
                            </div>`;
                        document.getElementById('remove-sample-data-btn')?.addEventListener('click', () => this.confirmRemoveSampleData(st));
                        return;
                    }

                    // Not loaded: offer it only to an empty HOA whose officer has not dismissed the checklist.
                    let dismissed = false;
                    try {
                        const ob = await this.api('get_onboarding_progress', {}, 'GET', false);
                        dismissed = !!(ob && ob.data && ob.data.dismissed);
                    } catch (e) { console.debug('Sample data card: onboarding status unavailable', e); }
                    if (!st.can_load || dismissed) { container.innerHTML = ''; return; }

                    container.innerHTML = `
                        <div class="card shadow-sm border-0 mb-3" style="border-left:4px solid var(--bs-warning)!important;">
                            <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                                <div class="small">
                                    <i class="bi bi-flask text-warning me-1"></i><strong>Want to look around first?</strong>
                                    Load a small fake HOA (10 homeowners, dues, payments, an announcement) to see how the system works.
                                    Everything is labelled <strong>SAMPLE</strong>, is not billed, and comes off in one click.
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-warning" id="load-sample-data-btn"><i class="bi bi-box-arrow-in-down me-1"></i>Load sample data</button>
                            </div>
                        </div>`;
                    document.getElementById('load-sample-data-btn')?.addEventListener('click', async (ev) => {
                        const btn = ev.currentTarget;
                        btn.disabled = true;
                        const r = await this.api('load_sample_data', {}, 'POST', false);
                        if (r && r.status === 'success') {
                            this.showNotification(r.message || 'Sample data loaded.', 'success');
                            this.renderDashboard(document.getElementById('main-content'));
                        } else {
                            // api() resolves to null on an error status and keeps the server's message here.
                            btn.disabled = false;
                            this.showNotification(this._lastApiError || 'Could not load the sample data.', 'danger');
                        }
                    });
                } catch (e) { console.warn('Sample data card:', e); }
            };

App.confirmRemoveSampleData = function(st) {
                const rows = (st.summary || []).map(s => `<tr><td>${this.sanitizeHTML(s.label)}</td><td class="text-end">${s.sample}</td><td class="text-end">${s.attached || ''}</td></tr>`).join('');
                const attached = st.attached_total || 0;
                const blockers = (st.blockers || []).map(b => `<div class="alert alert-danger py-2 small mb-2">${this.sanitizeHTML(b)}</div>`).join('');
                this.renderModal({
                    id: 'remove-sample-data-modal',
                    title: '<i class="bi bi-trash3 text-warning me-2"></i>Remove sample data',
                    body: `
                        ${blockers}
                        <p class="small">This deletes the fake records below. <strong>Nothing else</strong> in your HOA is touched.</p>
                        <table class="table table-sm small mb-2">
                            <thead><tr><th>Record type</th><th class="text-end">Sample</th><th class="text-end">Added by you</th></tr></thead>
                            <tbody>${rows || '<tr><td colspan="3" class="text-muted">Nothing left to remove.</td></tr>'}</tbody>
                        </table>
                        ${attached > 0 ? `
                        <div class="form-check small">
                            <input class="form-check-input" type="checkbox" id="remove-sample-attached">
                            <label class="form-check-label" for="remove-sample-attached">
                                Also remove the <strong>${attached}</strong> record(s) I added to sample properties or homeowners while exploring (for example payments I recorded).
                            </label>
                        </div>` : ''}`,
                    footer: `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                             <button type="button" class="btn btn-warning" id="confirm-remove-sample-btn" ${blockers ? 'disabled' : ''}><i class="bi bi-trash3 me-1"></i>Remove sample data</button>`,
                    size: 'md'
                });
                document.getElementById('confirm-remove-sample-btn')?.addEventListener('click', async (ev) => {
                    const ack = !!document.getElementById('remove-sample-attached')?.checked;
                    if (attached > 0 && !ack) {
                        this.showNotification('Tick the box to confirm the records you added will be removed too.', 'warning');
                        return;
                    }
                    ev.currentTarget.disabled = true;
                    const r = await this.api('remove_sample_data', { confirm: true, confirm_attached: ack }, 'POST', false);
                    bootstrap.Modal.getInstance(document.getElementById('remove-sample-data-modal'))?.hide();
                    if (r && r.status === 'success') {
                        this.showNotification(r.message || 'Sample data removed.', 'success');
                        this.renderDashboard(document.getElementById('main-content'));
                    } else {
                        this.showNotification(this._lastApiError || 'Could not remove the sample data.', 'danger');
                    }
                });
            };

// Compact integration-status card on the dashboard (superadmin only).
App.loadDashboardIntegrationStatus = async function() {
                const el = document.getElementById('dashboard-integrations-card');
                if (!el) return;
                const res = await this.api('get_integrations', {}, 'GET', false);
                if (!res || res.status !== 'success' || !(res.providers || []).length) { el.innerHTML = ''; return; }
                const pills = res.providers.map(p => {
                    const test = p.test || {};
                    const configured = this._integrationIsConfigured(p);
                    let cls, label;
                    if (!configured) { cls = 'bg-secondary-subtle text-secondary'; label = 'Not configured'; }
                    else if (test.ok === true) { cls = 'bg-success-subtle text-success'; label = 'Connected'; }
                    else if (test.ok === false) { cls = 'bg-danger-subtle text-danger'; label = 'Test failed'; }
                    else { cls = 'bg-warning-subtle text-warning'; label = 'Configured'; }
                    return `<span class="badge ${cls} border me-2 mb-1"><i class="bi bi-${this.sanitizeHTML(p.icon || 'plug')} me-1"></i>${this.sanitizeHTML(p.label)}: ${label}</span>`;
                }).join('');
                el.innerHTML = `<div class="card">
                    <div class="card-body py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div><i class="bi bi-plug me-1 text-primary"></i><strong class="small">Integrations</strong> ${pills}</div>
                        <a href="#/settings/integrations" class="btn btn-sm btn-outline-secondary"><i class="bi bi-gear me-1"></i>Manage</a>
                    </div>
                </div>`;
            };

// =================================================================
// DASHBOARD WIDGET CARDS
// =================================================================
App.loadDashboardWidgets = async function(container) {
                const result = await this.api('get_dashboard_widgets', {}, 'GET', false);
                if (!result || !result.data) return;
                const w = result.data;
                
                const role = this.user.role;
                let widgets = [];

                // Maintenance widget - for roles that can see maintenance
                if (this.hasAccess('maintenance') && this.isModuleEnabled('maintenance') && (w.maintenance.open > 0 || w.maintenance.in_progress > 0)) {
                    widgets.push(`
                        <div class="col-md-6 col-lg-3">
                            <a href="#/maintenance" class="text-decoration-none">
                                <div class="dashboard-widget-card widget-maintenance">
                                    <div class="widget-icon"><i class="bi bi-tools"></i></div>
                                    <div class="widget-info">
                                        <div class="widget-number">${w.maintenance.open + w.maintenance.in_progress}</div>
                                        <div class="widget-label">Open Maintenance</div>
                                        <div class="widget-detail">${w.maintenance.open} new \u2014 ${w.maintenance.in_progress} in progress</div>
                                    </div>
                                </div>
                            </a>
                        </div>`);
                }

                // Upcoming bookings
                if (this.hasAccess('bookings') && this.isModuleEnabled('bookings') && w.upcoming_bookings > 0) {
                    widgets.push(`
                        <div class="col-md-6 col-lg-3">
                            <a href="#/bookings" class="text-decoration-none">
                                <div class="dashboard-widget-card widget-bookings">
                                    <div class="widget-icon"><i class="bi bi-calendar-check"></i></div>
                                    <div class="widget-info">
                                        <div class="widget-number">${w.upcoming_bookings}</div>
                                        <div class="widget-label">Upcoming Bookings</div>
                                        <div class="widget-detail">Next 7 days</div>
                                    </div>
                                </div>
                            </a>
                        </div>`);
                }

                // Pending fines
                if (this.hasAccess('violations') && this.isModuleEnabled('violations') && w.pending_fines.count > 0) {
                    widgets.push(`
                        <div class="col-md-6 col-lg-3">
                            <a href="#/violations" class="text-decoration-none">
                                <div class="dashboard-widget-card widget-fines">
                                    <div class="widget-icon"><i class="bi bi-exclamation-triangle"></i></div>
                                    <div class="widget-info">
                                        <div class="widget-number">${w.pending_fines.count}</div>
                                        <div class="widget-label">Pending Fines</div>
                                        <div class="widget-detail">${this.formatCurrency(w.pending_fines.total)} total</div>
                                    </div>
                                </div>
                            </a>
                        </div>`);
                }

                // Follow-ups due
                if (w.followups_due > 0 && ['superadmin','admin','treasurer','staff'].includes(role)) {
                    widgets.push(`
                        <div class="col-md-6 col-lg-3">
                            <a href="#/properties" class="text-decoration-none">
                                <div class="dashboard-widget-card widget-followups">
                                    <div class="widget-icon"><i class="bi bi-telephone-outbound"></i></div>
                                    <div class="widget-info">
                                        <div class="widget-number">${w.followups_due}</div>
                                        <div class="widget-label">Follow-ups Due</div>
                                        <div class="widget-detail">Collection tracking</div>
                                    </div>
                                </div>
                            </a>
                        </div>`);
                }

                // Unresolved violations
                if (this.hasAccess('violations') && this.isModuleEnabled('violations') && w.unresolved_violations > 0) {
                    widgets.push(`
                        <div class="col-md-6 col-lg-3">
                            <a href="#/violations" class="text-decoration-none">
                                <div class="dashboard-widget-card widget-violations">
                                    <div class="widget-icon"><i class="bi bi-exclamation-octagon"></i></div>
                                    <div class="widget-info">
                                        <div class="widget-number">${w.unresolved_violations}</div>
                                        <div class="widget-label">Open Violations</div>
                                        <div class="widget-detail">Pending / under review</div>
                                    </div>
                                </div>
                            </a>
                        </div>`);
                }

                // Active tenants
                if (w.active_tenants > 0 && ['superadmin','admin','staff'].includes(role)) {
                    widgets.push(`
                        <div class="col-md-6 col-lg-3">
                            <a href="#/properties" class="text-decoration-none">
                                <div class="dashboard-widget-card widget-tenants">
                                    <div class="widget-icon"><i class="bi bi-person-badge"></i></div>
                                    <div class="widget-info">
                                        <div class="widget-number">${w.active_tenants}</div>
                                        <div class="widget-label">Active Tenants</div>
                                        <div class="widget-detail">Currently renting</div>
                                    </div>
                                </div>
                            </a>
                        </div>`);
                }

                if (widgets.length > 0) {
                    container.innerHTML = `
                        <div class="row mt-4 g-3">
                            <div class="col-12"><h5 class="fw-bold mb-0"><i class="bi bi-activity me-2"></i>Activity Overview</h5></div>
                            ${widgets.join('')}
                        </div>`;
                }
            };
