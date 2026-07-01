/**
 * Maintenance Dashboard Module
 *
 * Kanban board, stats overview, timeline, and SLA reporting.
 * Extends the existing maintenance system with enhanced views.
 */

// ── State ──────────────────────────────────────────────────────────────────
App.maintenanceState = App.maintenanceState || {};
Object.assign(App.maintenanceState, {
    boardData: null,
    statsData: null,
    activeView: 'board', // 'board' | 'stats' | 'timeline' | 'sla'
    filterPriority: '',
    filterCategory: '',
    selectedTicket: null
});

// ── Constants ──────────────────────────────────────────────────────────────
const MAINT_STATUS_META = {
    open:        { label: 'Open',        color: 'danger',    icon: 'bi-exclamation-circle' },
    in_progress: { label: 'In Progress', color: 'primary',   icon: 'bi-arrow-repeat' },
    on_hold:     { label: 'On Hold',     color: 'warning',   icon: 'bi-pause-circle' },
    resolved:    { label: 'Resolved',    color: 'success',   icon: 'bi-check-circle' },
    closed:      { label: 'Closed',      color: 'secondary', icon: 'bi-lock' }
};

const MAINT_PRIORITY_META = {
    low:      { label: 'Low',      color: 'info' },
    medium:   { label: 'Medium',   color: 'warning' },
    high:     { label: 'High',     color: 'danger' },
    critical: { label: 'Critical', color: 'dark' }
};

// ── Main Render ────────────────────────────────────────────────────────────
App.renderMaintenancePage = async function(container) {
    if (!this.hasAccess('maintenance')) return this.renderAccessDenied(container);
    if (!this.isModuleEnabled('maintenance')) return this.renderModuleDisabled(container, 'maintenance');

    const st = this.maintenanceState;
    const canEdit = this.hasAccess('maintenance');

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-tools me-2"></i>Maintenance Dashboard</h1>
                <small class="text-muted">Track, assign, and resolve maintenance requests</small>
            </div>
            <div class="d-flex gap-2">
                ${canEdit ? `<button class="btn btn-primary btn-sm" id="maint-create-btn"><i class="bi bi-plus-circle me-1"></i>New Request</button>` : ''}
            </div>
        </div>

        <!-- View Tabs -->
        <ul class="nav nav-pills nav-fill mb-3" role="tablist">
            ${[
                { key: 'board', icon: 'bi-kanban', label: 'Board' },
                { key: 'stats', icon: 'bi-bar-chart', label: 'Stats' },
                { key: 'timeline', icon: 'bi-clock-history', label: 'Timeline' },
                { key: 'sla', icon: 'bi-speedometer', label: 'SLA Report' }
            ].map(t => `
                <li class="nav-item" role="presentation">
                    <button class="nav-link ${st.activeView === t.key ? 'active' : ''} maint-view-tab" data-view="${t.key}" type="button" role="tab" aria-selected="${st.activeView === t.key}">
                        <i class="bi ${t.icon} me-1"></i>${t.label}
                    </button>
                </li>
            `).join('')}
        </ul>

        <!-- Filters (board/timeline) -->
        <div class="card shadow-sm border-0 mb-3 ${['board', 'timeline'].includes(st.activeView) ? '' : 'd-none'}" id="maint-filters">
            <div class="card-body py-2">
                <div class="row g-2 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label form-label-sm mb-1" for="maint-filter-priority">Priority</label>
                        <select id="maint-filter-priority" class="form-select form-select-sm" aria-label="Filter by priority">
                            <option value="">All Priorities</option>
                            ${Object.entries(MAINT_PRIORITY_META).map(([k, v]) => `<option value="${k}" ${st.filterPriority === k ? 'selected' : ''}>${v.label}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label form-label-sm mb-1" for="maint-filter-category">Category</label>
                        <select id="maint-filter-category" class="form-select form-select-sm" aria-label="Filter by category">
                            <option value="">All Categories</option>
                        </select>
                    </div>
                    <div class="col-md-4 d-flex gap-2">
                        <button class="btn btn-sm btn-outline-primary flex-fill" id="maint-apply-filter"><i class="bi bi-funnel"></i> Filter</button>
                        <button class="btn btn-sm btn-outline-secondary flex-fill" id="maint-reset-filter"><i class="bi bi-x-circle"></i> Reset</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Content -->
        <div id="maint-content" role="region" aria-label="Maintenance content">
            <div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading...</span></div></div>
        </div>`;

    // Wire tabs
    container.querySelectorAll('.maint-view-tab').forEach(tab => {
        tab.addEventListener('click', () => {
            st.activeView = tab.dataset.view;
            this.renderMaintenancePage(container);
        });
    });

    // Wire filters
    container.querySelector('#maint-apply-filter')?.addEventListener('click', () => {
        st.filterPriority = container.querySelector('#maint-filter-priority').value;
        st.filterCategory = container.querySelector('#maint-filter-category').value;
        this._maintLoadView(container);
    });
    container.querySelector('#maint-reset-filter')?.addEventListener('click', () => {
        st.filterPriority = ''; st.filterCategory = '';
        container.querySelector('#maint-filter-priority').value = '';
        container.querySelector('#maint-filter-category').value = '';
        this._maintLoadView(container);
    });

    // Wire create
    container.querySelector('#maint-create-btn')?.addEventListener('click', () => this._maintShowCreateModal(container));

    // Load view
    await this._maintLoadView(container);
};

// ── View Router ────────────────────────────────────────────────────────────
App._maintLoadView = async function(container) {
    const view = this.maintenanceState.activeView;
    switch (view) {
        case 'board': return this._maintLoadBoard(container);
        case 'stats': return this._maintLoadStats(container);
        case 'timeline': return this._maintLoadTimeline(container);
        case 'sla': return this._maintLoadSla(container);
    }
};

// ── Board View (Kanban) ────────────────────────────────────────────────────
App._maintLoadBoard = async function(container) {
    const contentEl = container.querySelector('#maint-content');
    if (!contentEl) return;
    contentEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading board...</span></div></div>`;

    const params = {};
    if (this.maintenanceState.filterPriority) params.priority = this.maintenanceState.filterPriority;
    if (this.maintenanceState.filterCategory) params.category = this.maintenanceState.filterCategory;

    const result = await this.api('get_maintenance_board', params, 'GET');
    if (!result) {
        contentEl.innerHTML = `<div class="text-center py-5 text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load maintenance board.</div>`;
        return;
    }

    const board = result.data || {};
    const columns = ['open', 'in_progress', 'on_hold', 'resolved'];
    const hasAny = columns.some(col => board[col] && board[col].length > 0);

    if (!hasAny) {
        contentEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-tools fs-1 d-block mb-2"></i><p class="mb-1">No maintenance requests found.</p><small>Create a new request to get started.</small></div>`;
        return;
    }

    // Populate category filter from board data
    const categories = new Set();
    columns.forEach(col => (board[col] || []).forEach(t => { if (t.category) categories.add(t.category); }));
    const catSelect = container.querySelector('#maint-filter-category');
    if (catSelect && catSelect.options.length <= 1) {
        [...categories].sort().forEach(c => {
            catSelect.add(new Option(c, c, false, c === this.maintenanceState.filterCategory));
        });
    }

    contentEl.innerHTML = `
        <div class="row g-3">
            ${columns.map(col => {
                const meta = MAINT_STATUS_META[col];
                const items = board[col] || [];
                return `
                <div class="col-md-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-${meta.color} bg-opacity-10 border-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <span><i class="bi ${meta.icon} text-${meta.color} me-1"></i><strong>${meta.label}</strong></span>
                                <span class="badge bg-${meta.color} rounded-pill">${items.length}</span>
                            </div>
                        </div>
                        <div class="card-body p-2" style="max-height:60vh;overflow-y:auto">
                            ${items.length === 0
                                ? '<p class="text-muted text-center small py-3">No tickets</p>'
                                : items.map(t => this._maintRenderCard(t)).join('')}
                        </div>
                    </div>
                </div>`;
            }).join('')}
        </div>`;

    // Wire card clicks
    contentEl.querySelectorAll('.maint-ticket-card').forEach(card => {
        card.addEventListener('click', () => this._maintShowDetailModal(Number.parseInt(card.dataset.id), container));
        card.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); card.click(); }
        });
    });
};

// ── Ticket Card ────────────────────────────────────────────────────────────
App._maintRenderCard = function(t) {
    const priority = MAINT_PRIORITY_META[t.priority] || MAINT_PRIORITY_META.medium;
    const isOverdue = t.sla_due_at && new Date(t.sla_due_at) < new Date() && !['resolved', 'closed'].includes(t.status);
    return `
        <div class="card mb-2 border-start border-3 border-${priority.color} maint-ticket-card" data-id="${t.id}" role="button" tabindex="0" aria-label="Ticket #${t.id}: ${this.sanitizeHTML(t.subject || '')}">
            <div class="card-body p-2">
                <div class="d-flex justify-content-between align-items-start">
                    <small class="text-muted">#${t.id}</small>
                    <span class="badge bg-${priority.color} bg-opacity-75" style="font-size:.65rem">${priority.label}</span>
                </div>
                <p class="mb-1 small fw-semibold">${this.sanitizeHTML(t.subject || t.title || '')}</p>
                <p class="text-muted mb-1" style="font-size:.75rem">${this.sanitizeHTML(t.category || '')}</p>
                <div class="d-flex justify-content-between align-items-center" style="font-size:.7rem">
                    <span>${this.sanitizeHTML(t.reporter_name || '')}</span>
                    ${isOverdue ? '<span class="text-danger fw-bold"><i class="bi bi-alarm me-1"></i>SLA</span>' : ''}
                </div>
                ${t.assigned_to_name ? `<div class="mt-1" style="font-size:.7rem"><i class="bi bi-person-gear me-1"></i>${this.sanitizeHTML(t.assigned_to_name)}</div>` : ''}
            </div>
        </div>`;
};

// ── Stats View ─────────────────────────────────────────────────────────────
App._maintLoadStats = async function(container) {
    const contentEl = container.querySelector('#maint-content');
    if (!contentEl) return;
    contentEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading stats...</span></div></div>`;

    const result = await this.api('get_maintenance_stats', {}, 'GET');
    if (!result) {
        contentEl.innerHTML = `<div class="text-center py-5 text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load stats.</div>`;
        return;
    }

    const s = result.data || {};

    contentEl.innerHTML = `
        <!-- KPI Cards -->
        <div class="row g-3 mb-4">
            ${[
                { label: 'Total Requests', value: s.total || 0, icon: 'bi-inbox', color: 'primary' },
                { label: 'Open', value: s.open || 0, icon: 'bi-exclamation-circle', color: 'danger' },
                { label: 'In Progress', value: s.in_progress || 0, icon: 'bi-arrow-repeat', color: 'warning' },
                { label: 'Resolved', value: s.resolved || 0, icon: 'bi-check-circle', color: 'success' },
                { label: 'Avg Resolution', value: (s.avg_resolution_hours ? s.avg_resolution_hours.toFixed(1) + 'h' : 'N/A'), icon: 'bi-stopwatch', color: 'info' },
                { label: 'Avg Satisfaction', value: (s.avg_satisfaction ? (s.avg_satisfaction).toFixed(1) + '/5' : 'N/A'), icon: 'bi-star', color: 'warning' },
                { label: 'SLA Breaches', value: s.sla_breaches || 0, icon: 'bi-alarm', color: 'danger' },
                { label: 'On Hold', value: s.on_hold || 0, icon: 'bi-pause-circle', color: 'secondary' }
            ].map(k => `
                <div class="col-6 col-md-3">
                    <div class="card shadow-sm border-0 text-center">
                        <div class="card-body py-3">
                            <i class="bi ${k.icon} text-${k.color} fs-4 d-block mb-1"></i>
                            <h4 class="mb-0">${k.value}</h4>
                            <small class="text-muted">${k.label}</small>
                        </div>
                    </div>
                </div>
            `).join('')}
        </div>

        <!-- Charts -->
        <div class="row g-3">
            <div class="col-md-6">
                <div class="card shadow-sm border-0">
                    <div class="card-header border-0 bg-transparent fw-semibold">By Category</div>
                    <div class="card-body"><canvas id="maint-chart-category" height="250"></canvas></div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card shadow-sm border-0">
                    <div class="card-header border-0 bg-transparent fw-semibold">By Priority</div>
                    <div class="card-body"><canvas id="maint-chart-priority" height="250"></canvas></div>
                </div>
            </div>
        </div>`;

    // Render charts
    this._maintRenderCharts(s);
};

App._maintRenderCharts = function(stats) {
    const chartText = this.theme === 'dark' ? '#d1fae5' : '#14532d';

    // Category chart
    const catCtx = document.getElementById('maint-chart-category');
    if (catCtx && stats.by_category && stats.by_category.length) {
        new Chart(catCtx, {
            type: 'doughnut',
            data: {
                labels: stats.by_category.map(c => c.category || 'Uncategorized'),
                datasets: [{ data: stats.by_category.map(c => Number.parseInt(c.count)), backgroundColor: ['#10b981', '#f59e0b', '#3b82f6', '#ef4444', '#8b5cf6', '#06b6d4', '#f97316', '#6b7280'] }]
            },
            options: { responsive: true, plugins: { legend: { position: 'bottom', labels: { color: chartText } } } }
        });
    }

    // Priority chart
    const priCtx = document.getElementById('maint-chart-priority');
    if (priCtx && stats.by_priority && stats.by_priority.length) {
        new Chart(priCtx, {
            type: 'bar',
            data: {
                labels: stats.by_priority.map(p => (MAINT_PRIORITY_META[p.priority]?.label || p.priority)),
                datasets: [{ label: 'Tickets', data: stats.by_priority.map(p => Number.parseInt(p.count)), backgroundColor: stats.by_priority.map(p => {
                    const colors = { low: '#06b6d4', medium: '#f59e0b', high: '#ef4444', critical: '#111827' };
                    return colors[p.priority] || '#6b7280';
                }) }]
            },
            options: { responsive: true, scales: { y: { beginAtZero: true, ticks: { color: chartText } }, x: { ticks: { color: chartText } } }, plugins: { legend: { display: false } } }
        });
    }
};

// ── Timeline View ──────────────────────────────────────────────────────────
App._maintLoadTimeline = async function(container) {
    const contentEl = container.querySelector('#maint-content');
    if (!contentEl) return;
    contentEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading timeline...</span></div></div>`;

    const params = {};
    if (this.maintenanceState.filterPriority) params.priority = this.maintenanceState.filterPriority;

    const result = await this.api('get_maintenance_timeline', params, 'GET');
    if (!result) {
        contentEl.innerHTML = `<div class="text-center py-5 text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load timeline.</div>`;
        return;
    }

    const events = result.data || [];
    if (events.length === 0) {
        contentEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-clock-history fs-1 d-block mb-2"></i><p class="mb-0">No activity recorded yet.</p></div>`;
        return;
    }

    contentEl.innerHTML = `
        <div class="position-relative ps-4" style="border-left:2px solid var(--border-default)">
            ${events.map(ev => {
                const typeIcons = {
                    created: 'bi-plus-circle text-success',
                    status_changed: 'bi-arrow-repeat text-primary',
                    assigned: 'bi-person-gear text-info',
                    comment: 'bi-chat-dots text-secondary',
                    escalated: 'bi-arrow-up-circle text-danger',
                    rated: 'bi-star text-warning'
                };
                const icon = typeIcons[ev.activity_type] || 'bi-circle text-muted';
                return `
                <div class="mb-3 position-relative">
                    <div class="position-absolute" style="left:-1.55rem;top:2px"><i class="bi ${icon} bg-white" style="font-size:1rem"></i></div>
                    <div class="card shadow-sm border-0 ms-2">
                        <div class="card-body py-2 px-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong class="small">Ticket #${ev.ticket_id}</strong>
                                <small class="text-muted">${new Date(ev.created_at).toLocaleString()}</small>
                            </div>
                            <p class="mb-0 small">${this.sanitizeHTML(ev.description || ev.activity_type)}</p>
                            ${ev.actor_name ? `<small class="text-muted"><i class="bi bi-person me-1"></i>${this.sanitizeHTML(ev.actor_name)}</small>` : ''}
                        </div>
                    </div>
                </div>`;
            }).join('')}
        </div>`;
};

// ── SLA Report View ────────────────────────────────────────────────────────
App._maintLoadSla = async function(container) {
    const contentEl = container.querySelector('#maint-content');
    if (!contentEl) return;
    contentEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading SLA report...</span></div></div>`;

    const result = await this.api('get_maintenance_sla_report', {}, 'GET');
    if (!result) {
        contentEl.innerHTML = `<div class="text-center py-5 text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load SLA report.</div>`;
        return;
    }

    const data = result.data || {};
    const byPriority = data.by_priority || [];
    const byCategory = data.by_category || [];
    const overdue = data.overdue_tickets || [];

    contentEl.innerHTML = `
        <!-- SLA by Priority -->
        <div class="card shadow-sm border-0 mb-3">
            <div class="card-header border-0 bg-transparent fw-semibold"><i class="bi bi-speedometer me-2"></i>SLA Performance by Priority</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0" aria-label="SLA by priority">
                        <thead class="table-light">
                            <tr><th scope="col">Priority</th><th scope="col">Total</th><th scope="col">Within SLA</th><th scope="col">Breached</th><th scope="col">Compliance</th></tr>
                        </thead>
                        <tbody>
                            ${byPriority.length === 0 ? '<tr><td colspan="5" class="text-center text-muted py-3">No data available.</td></tr>' :
                            byPriority.map(p => {
                                const total = Number.parseInt(p.total) || 0;
                                const breached = Number.parseInt(p.breached) || 0;
                                const compliance = total > 0 ? (((total - breached) / total) * 100).toFixed(1) : '100.0';
                                const compClass = compliance >= 90 ? 'text-success' : compliance >= 70 ? 'text-warning' : 'text-danger';
                                return `<tr>
                                    <td><span class="badge bg-${(MAINT_PRIORITY_META[p.priority]?.color) || 'secondary'}">${this.sanitizeHTML(MAINT_PRIORITY_META[p.priority]?.label || p.priority)}</span></td>
                                    <td>${total}</td><td>${total - breached}</td><td>${breached}</td>
                                    <td class="${compClass} fw-bold">${compliance}%</td>
                                </tr>`;
                            }).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- SLA by Category -->
        <div class="card shadow-sm border-0 mb-3">
            <div class="card-header border-0 bg-transparent fw-semibold"><i class="bi bi-tags me-2"></i>SLA by Category</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0" aria-label="SLA by category">
                        <thead class="table-light">
                            <tr><th scope="col">Category</th><th scope="col">Total</th><th scope="col">Avg Resolution (h)</th><th scope="col">Breached</th></tr>
                        </thead>
                        <tbody>
                            ${byCategory.length === 0 ? '<tr><td colspan="4" class="text-center text-muted py-3">No data available.</td></tr>' :
                            byCategory.map(c => `<tr>
                                <td>${this.sanitizeHTML(c.category || 'Uncategorized')}</td>
                                <td>${c.total || 0}</td>
                                <td>${c.avg_resolution_hours ? Number.parseFloat(c.avg_resolution_hours).toFixed(1) : 'N/A'}</td>
                                <td>${c.breached || 0}</td>
                            </tr>`).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Overdue Tickets -->
        <div class="card shadow-sm border-0">
            <div class="card-header border-0 bg-transparent fw-semibold text-danger"><i class="bi bi-alarm me-2"></i>Overdue Tickets (${overdue.length})</div>
            <div class="card-body p-0">
                ${overdue.length === 0
                    ? '<p class="text-center text-muted py-3 mb-0">No overdue tickets. Great job!</p>'
                    : `<div class="table-responsive">
                        <table class="table table-sm table-hover mb-0" aria-label="Overdue maintenance tickets">
                            <thead class="table-light">
                                <tr><th scope="col">#</th><th scope="col">Subject</th><th scope="col">Priority</th><th scope="col">Assigned To</th><th scope="col">SLA Due</th><th scope="col">Overdue By</th></tr>
                            </thead>
                            <tbody>
                                ${overdue.map(t => {
                                    const overdueSince = t.sla_due_at ? Math.round((Date.now() - new Date(t.sla_due_at).getTime()) / 3600000) : 0;
                                    return `<tr class="table-danger table-active">
                                        <td>${t.id}</td>
                                        <td><a href="#" class="maint-overdue-link text-decoration-none" data-id="${t.id}">${this.sanitizeHTML(t.subject || '')}</a></td>
                                        <td><span class="badge bg-${(MAINT_PRIORITY_META[t.priority]?.color) || 'secondary'}">${this.sanitizeHTML(MAINT_PRIORITY_META[t.priority]?.label || t.priority || '')}</span></td>
                                        <td>${this.sanitizeHTML(t.assigned_to_name || 'Unassigned')}</td>
                                        <td><small>${t.sla_due_at ? new Date(t.sla_due_at).toLocaleString() : '-'}</small></td>
                                        <td class="text-danger fw-bold">${overdueSince}h</td>
                                    </tr>`;
                                }).join('')}
                            </tbody>
                        </table>
                    </div>`}
            </div>
        </div>`;

    contentEl.querySelectorAll('.maint-overdue-link').forEach(link => {
        link.addEventListener('click', (e) => {
            e.preventDefault();
            this._maintShowDetailModal(Number.parseInt(link.dataset.id), container);
        });
    });
};

// ── Ticket Detail Modal ────────────────────────────────────────────────────
App._maintShowDetailModal = async function(id, container) {
    const result = await this.api('get_data', { type: 'maintenance', id }, 'GET');
    if (!result) return;

    const t = Array.isArray(result.data) ? result.data.find(r => String(r.id) === String(id)) : result.data;
    if (!t) { this.showToast('Ticket not found.', 'danger'); return; }

    const canEdit = this.hasAccess('maintenance');
    const statusMeta = MAINT_STATUS_META[t.status] || MAINT_STATUS_META.open;
    const priorityMeta = MAINT_PRIORITY_META[t.priority] || MAINT_PRIORITY_META.medium;

    const modalHtml = `
        <div class="modal fade" id="maint-detail-modal" tabindex="-1" aria-labelledby="maint-detail-title" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="maint-detail-title"><i class="bi ${statusMeta.icon} text-${statusMeta.color} me-2"></i>Ticket #${t.id}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3 mb-3">
                            <div class="col-sm-8"><h5 class="mb-1">${this.sanitizeHTML(t.subject || t.title || '')}</h5></div>
                            <div class="col-sm-4 text-end">
                                <span class="badge bg-${statusMeta.color} me-1">${statusMeta.label}</span>
                                <span class="badge bg-${priorityMeta.color}">${priorityMeta.label}</span>
                            </div>
                        </div>
                        <p>${this.sanitizeHTML(t.description || '')}</p>
                        <div class="row g-2 small mb-3">
                            <div class="col-sm-6"><strong>Property:</strong> Blk ${this.sanitizeHTML(String(t.block || ''))} Lot ${this.sanitizeHTML(String(t.lot || ''))}</div>
                            <div class="col-sm-6"><strong>Category:</strong> ${this.sanitizeHTML(t.category || '-')}</div>
                            <div class="col-sm-6"><strong>Reported By:</strong> ${this.sanitizeHTML(t.reporter_name || t.first_name || '-')}</div>
                            <div class="col-sm-6"><strong>Assigned To:</strong> ${this.sanitizeHTML(t.assigned_to_name || 'Unassigned')}</div>
                            <div class="col-sm-6"><strong>Created:</strong> ${t.created_at ? new Date(t.created_at).toLocaleString() : '-'}</div>
                            <div class="col-sm-6"><strong>SLA Due:</strong> ${t.sla_due_at ? new Date(t.sla_due_at).toLocaleString() : '-'}</div>
                        </div>

                        ${canEdit ? `
                        <hr>
                        <h6>Quick Actions</h6>
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            ${t.status !== 'resolved' && t.status !== 'closed' ? `
                                <div class="input-group input-group-sm" style="max-width:300px">
                                    <select id="maint-new-status" class="form-select form-select-sm" aria-label="Change status">
                                        ${Object.entries(MAINT_STATUS_META).map(([k, v]) => `<option value="${k}" ${k === t.status ? 'selected' : ''}>${v.label}</option>`).join('')}
                                    </select>
                                    <button class="btn btn-primary" id="maint-update-status-btn">Update</button>
                                </div>
                                <button class="btn btn-sm btn-outline-warning" id="maint-escalate-btn"><i class="bi bi-arrow-up-circle me-1"></i>Escalate</button>
                            ` : ''}
                            <button class="btn btn-sm btn-outline-info" id="maint-add-activity-btn"><i class="bi bi-chat-dots me-1"></i>Add Note</button>
                            ${t.status === 'resolved' ? `<button class="btn btn-sm btn-outline-success" id="maint-rate-btn"><i class="bi bi-star me-1"></i>Rate</button>` : ''}
                        </div>` : ''}
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    const el = document.getElementById('maint-detail-modal');
    if (el) el.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('maint-detail-modal'));
    modal.show();

    // Wire actions
    document.getElementById('maint-update-status-btn')?.addEventListener('click', async () => {
        const newStatus = document.getElementById('maint-new-status').value;
        const res = await this.api('update_maintenance_status', { id: t.id, status: newStatus });
        if (res) { modal.hide(); this.showToast(res.message || 'Status updated.', 'success'); this._maintLoadView(container); }
    });

    document.getElementById('maint-escalate-btn')?.addEventListener('click', async () => {
        const reason = prompt('Escalation reason:');
        if (!reason) return;
        const res = await this.api('escalate_maintenance', { id: t.id, reason });
        if (res) { modal.hide(); this.showToast(res.message || 'Ticket escalated.', 'success'); this._maintLoadView(container); }
    });

    document.getElementById('maint-add-activity-btn')?.addEventListener('click', async () => {
        const note = prompt('Add a note:');
        if (!note) return;
        const res = await this.api('add_maintenance_activity', { ticket_id: t.id, description: note, activity_type: 'comment' });
        if (res) this.showToast(res.message || 'Note added.', 'success');
    });

    document.getElementById('maint-rate-btn')?.addEventListener('click', async () => {
        const rating = prompt('Rate satisfaction (1-5):');
        if (!rating || Number.isNaN(Number(rating)) || Number(rating) < 1 || Number(rating) > 5) { this.showToast('Please enter a rating between 1 and 5.', 'warning'); return; }
        const feedback = prompt('Feedback (optional):') || '';
        const res = await this.api('rate_maintenance', { id: t.id, satisfaction_rating: Number.parseInt(rating), resolution_feedback: feedback });
        if (res) { modal.hide(); this.showToast(res.message || 'Rating submitted.', 'success'); }
    });
};

// ── Create Request Modal ───────────────────────────────────────────────────
App._maintShowCreateModal = async function(container) {
    const propertiesData = await this.api('get_data', { type: 'properties_for_forms' }, 'GET');
    if (!propertiesData) return;

    const propertyOptions = propertiesData.data.map(p => {
        const ownerName = [p.first_name, p.last_name].filter(Boolean).join(' ').trim() || 'No owner';
        return `<option value="${p.id}">Block ${p.block} Lot ${p.lot} — ${ownerName}</option>`;
    }).join('');

    const modalHtml = `
        <div class="modal fade" id="maint-create-modal" tabindex="-1" aria-labelledby="maint-create-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="maint-create-title"><i class="bi bi-plus-circle me-2"></i>New Maintenance Request</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="maint-create-form">
                        <div class="modal-body">
                            <div class="row g-3">
                                <div class="col-12">
                                    <label for="maint-subject" class="form-label">Subject <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="text" id="maint-subject" name="title" class="form-control" required aria-required="true" maxlength="150">
                                </div>
                                <div class="col-md-6">
                                    <label for="maint-property" class="form-label">Property <span class="text-danger" aria-hidden="true">*</span></label>
                                    <select id="maint-property" name="property_id" class="form-select" required aria-required="true">${propertyOptions}</select>
                                </div>
                                <div class="col-md-6">
                                    <label for="maint-category" class="form-label">Category</label>
                                    <select id="maint-category" name="category" class="form-select">
                                        <option value="plumbing">Plumbing</option>
                                        <option value="electrical">Electrical</option>
                                        <option value="structural">Structural</option>
                                        <option value="landscaping">Landscaping</option>
                                        <option value="pest_control">Pest Control</option>
                                        <option value="general">General</option>
                                        <option value="other">Other</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="maint-priority" class="form-label">Priority</label>
                                    <select id="maint-priority" name="priority" class="form-select">
                                        ${Object.entries(MAINT_PRIORITY_META).map(([k, v]) => `<option value="${k}" ${k === 'medium' ? 'selected' : ''}>${v.label}</option>`).join('')}
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label for="maint-description" class="form-label">Description <span class="text-danger" aria-hidden="true">*</span></label>
                                    <textarea id="maint-description" name="description" class="form-control" rows="3" required aria-required="true" maxlength="2000"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i>Submit</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>`;

    const el = document.getElementById('maint-create-modal');
    if (el) el.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('maint-create-modal'));
    modal.show();

    document.getElementById('maint-create-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const payload = Object.fromEntries(new FormData(e.target));
        const res = await this.api('create_maintenance_request', payload);
        if (res) {
            modal.hide();
            this.showToast(res.message || 'Request submitted.', 'success');
            this._maintLoadView(container);
        }
    });
};
