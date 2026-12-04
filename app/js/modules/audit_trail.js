/**
 * Audit Trail Module — G1
 *
 * Reports → Audit Trail viewer with module/user/date filters and deep-links.
 *
 * Permission gate: `audit_log` (Pro tier; gated server-side via $action_permission_map
 * and re-checked in handle_get_audit_log via $granted).
 *
 * Replaces the legacy renderAuditLogPage() in app.js (which used the generic
 * `get_data` route with no filters and ad-hoc generic-CRUD rendering).
 *
 * Server contract (handle_get_audit_log):
 *   request:  { q?, user_id?, action?, date_from?, date_to?, limit?, offset? }
 *   response: { status, data: [{ id, user_id, username, action, details, created_at }],
 *               meta: { total, limit, offset, filters } }
 */

App.auditTrailState = {
    rows: [],
    pagination: { page: 1, limit: 50, total: 0 },
    summary: { actions: {}, users: {} }, // derived client-side from current page
    filters: { q: '', user_id: '', action: '', date_from: '', date_to: '' },
    loading: false,
    error: null
};

// ── Action → module-route deep-link map ──────────────────────────────────
// Keys are action prefixes from log_action() callsites; values are SPA routes.
const AUDIT_ACTION_ROUTES = [
    { prefix: 'PAYMENT',         route: 'payments',             icon: 'cash-coin',          color: 'success' },
    { prefix: 'REFUND',          route: 'payments',             icon: 'arrow-counterclockwise', color: 'warning' },
    { prefix: 'ARREAR',          route: 'arrears',              icon: 'exclamation-octagon', color: 'danger' },
    { prefix: 'PENALTY',         route: 'arrears',              icon: 'percent',            color: 'warning' },
    { prefix: 'PROPERTY',        route: 'properties',           icon: 'house-door',         color: 'primary' },
    { prefix: 'OWNER',           route: 'owners',               icon: 'person',             color: 'primary' },
    { prefix: 'USER',            route: 'users',                icon: 'people',             color: 'secondary' },
    { prefix: 'BOOKING',         route: 'bookings',             icon: 'calendar-check',     color: 'info' },
    { prefix: 'FACILITY',        route: 'facilities',           icon: 'building',           color: 'info' },
    { prefix: 'PERMIT',          route: 'construction_permits', icon: 'tools',              color: 'warning' },
    { prefix: 'GATE_PASS',       route: 'gate_passes',          icon: 'qr-code',            color: 'dark' },
    { prefix: 'CONCERN',         route: 'concerns',             icon: 'chat-dots',          color: 'info' },
    { prefix: 'VIOLATION',       route: 'violations',           icon: 'exclamation-diamond', color: 'danger' },
    { prefix: 'STICKER',         route: 'stickers',             icon: 'patch-check',        color: 'success' },
    { prefix: 'INVENTORY',       route: 'inventory',            icon: 'box-seam',           color: 'secondary' },
    { prefix: 'ANNOUNCEMENT',    route: 'announcements',        icon: 'megaphone',          color: 'primary' },
    { prefix: 'JOURNAL',         route: 'journal_entries',      icon: 'journal-text',       color: 'dark' },
    { prefix: 'ACCOUNT',         route: 'chart_of_accounts',    icon: 'diagram-3',          color: 'dark' },
    { prefix: 'BACKUP',          route: 'backup_export',        icon: 'cloud-arrow-down',   color: 'secondary' },
    { prefix: 'CSV_EXPORT',      route: 'backup_export',        icon: 'file-earmark-spreadsheet', color: 'secondary' },
    { prefix: 'SETTINGS',        route: 'settings',             icon: 'gear',               color: 'secondary' },
    { prefix: 'AUDIT_REPORT',    route: 'audit_center',         icon: 'shield-check',       color: 'dark' }
];

function _auditMatchActionRoute(action) {
    if (!action) return null;
    const a = String(action).toUpperCase();
    for (const m of AUDIT_ACTION_ROUTES) {
        if (a.startsWith(m.prefix + '_') || a === m.prefix) return m;
    }
    return null;
}

// Extract a numeric ID from `details` text using common log_action vocabulary:
//   "Updated payment ID: 123."
//   "Deleted permit ID 456"
//   "ID 789"
function _auditExtractId(details) {
    if (!details) return null;
    const m = String(details).match(/\bID[:\s#]*([0-9]+)\b/i);
    return m ? m[1] : null;
}

// ── Style injection (idempotent) ─────────────────────────────────────────
App._auditInjectStyle = function () {
    if (document.getElementById('audit-trail-inline-style')) return;
    const s = document.createElement('style');
    s.id = 'audit-trail-inline-style';
    s.textContent = `
        .audit-shell { padding-bottom: 2rem; }
        .audit-shell .audit-filters { background: var(--bs-light, #f8f9fa); border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .5rem; padding: .75rem; margin-bottom: 1rem; }
        .audit-shell .audit-table tbody tr { vertical-align: middle; }
        .audit-shell .audit-action-pill { font-family: var(--bs-font-monospace, monospace); font-size: .78rem; }
        .audit-shell .audit-details { color: var(--bs-secondary-color, #6c757d); font-size: .88rem; max-width: 480px; }
        .audit-shell .audit-time { white-space: nowrap; font-variant-numeric: tabular-nums; }
        .audit-shell .audit-deeplink { text-decoration: none; }
        .audit-shell .audit-empty { padding: 3rem 1rem; text-align: center; color: var(--bs-secondary-color, #6c757d); }
        .audit-shell .audit-pager { display: flex; justify-content: space-between; align-items: center; gap: .5rem; flex-wrap: wrap; margin-top: .75rem; }
    `;
    document.head.appendChild(s);
};

// ── Render entry point (replaces legacy renderAuditLogPage) ──────────────
App.renderAuditTrailPage = async function (container) {
    if (!this.hasAccess('audit_log')) {
        return this.renderAccessDenied(container);
    }
    App._auditInjectStyle();

    const state = this.auditTrailState;
    const filters = state.filters;

    container.innerHTML = `
        <div class="audit-shell">
            <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-2">
                <div>
                    <h1 class="h3 mb-0"><i class="bi bi-clipboard-data me-2"></i>Audit Trail</h1>
                    <small class="text-muted">Filterable history of every recorded action.</small>
                </div>
                <div class="d-flex gap-2">
                    <button class="btn btn-sm btn-outline-secondary" id="audit-refresh"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
                    <button class="btn btn-sm btn-outline-primary" id="audit-export"><i class="bi bi-download me-1"></i>Export CSV</button>
                </div>
            </div>

            <div class="audit-filters">
                <div class="row g-2">
                    <div class="col-md-4">
                        <label class="form-label small mb-1">Search (action / details / user)</label>
                        <input type="search" class="form-control form-control-sm" id="audit-q"
                               value="${App.sanitizeHTML(filters.q)}" maxlength="100" placeholder="e.g. PAYMENT, OR-1234, jdoe">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Module</label>
                        <select class="form-select form-select-sm" id="audit-action">
                            <option value="">All modules</option>
                            ${AUDIT_ACTION_ROUTES.map(m => `
                                <option value="${m.prefix}" ${filters.action === m.prefix ? 'selected' : ''}>
                                    ${m.prefix.replace(/_/g, ' ').toLowerCase().replace(/\b\w/g, c => c.toUpperCase())}
                                </option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">User</label>
                        <select class="form-select form-select-sm" id="audit-user">
                            <option value="">All users</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">From</label>
                        <input type="date" class="form-control form-control-sm" id="audit-from" value="${App.sanitizeHTML(filters.date_from)}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">To</label>
                        <input type="date" class="form-control form-control-sm" id="audit-to" value="${App.sanitizeHTML(filters.date_to)}">
                    </div>
                </div>
                <div class="d-flex gap-2 mt-2">
                    <button class="btn btn-primary btn-sm" id="audit-apply"><i class="bi bi-funnel me-1"></i>Apply</button>
                    <button class="btn btn-outline-secondary btn-sm" id="audit-clear">Clear</button>
                    <span class="text-muted small ms-auto align-self-center" id="audit-count"></span>
                </div>
            </div>

            <div id="audit-body">
                <div class="text-center py-5"><div class="spinner-border spinner-border-sm me-2"></div>Loading audit trail…</div>
            </div>
        </div>`;

    // Wire controls
    const q$ = container.querySelector('#audit-q');
    const action$ = container.querySelector('#audit-action');
    const user$ = container.querySelector('#audit-user');
    const from$ = container.querySelector('#audit-from');
    const to$ = container.querySelector('#audit-to');
    const apply = () => {
        state.filters = {
            q: q$.value.trim().slice(0, 100),
            user_id: user$.value,
            action: action$.value,
            date_from: from$.value,
            date_to: to$.value
        };
        state.pagination.page = 1;
        App._auditLoad(container);
    };
    container.querySelector('#audit-apply').addEventListener('click', apply);
    container.querySelector('#audit-clear').addEventListener('click', () => {
        q$.value = ''; action$.value = ''; user$.value = '';
        from$.value = ''; to$.value = '';
        apply();
    });
    container.querySelector('#audit-refresh').addEventListener('click', () => App._auditLoad(container));
    container.querySelector('#audit-export').addEventListener('click', () => App._auditExportCsv());
    [q$, action$, from$, to$].forEach(el => el.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') apply();
    }));

    // Populate user dropdown (cached via App.usersList if available, else lazy fetch)
    await App._auditPopulateUsers(user$);
    // Initial load
    App._auditLoad(container);
};

// Re-point the legacy method name so existing router cases work without a code change.
App.renderAuditLogPage = App.renderAuditTrailPage;

App._auditPopulateUsers = async function (selectEl) {
    try {
        const res = await this.api('get_data', { type: 'users' }, 'GET');
        const users = (res && res.data) ? res.data : [];
        const current = this.auditTrailState.filters.user_id;
        const opts = users
            .map(u => `<option value="${App.sanitizeHTML(String(u.id))}" ${String(current) === String(u.id) ? 'selected' : ''}>${App.sanitizeHTML(u.username || ('User #' + u.id))}</option>`)
            .join('');
        selectEl.insertAdjacentHTML('beforeend', opts);
    } catch (e) {
        // silent — filter still works without a populated list
    }
};

App._auditLoad = async function (container) {
    const state = this.auditTrailState;
    const body = container.querySelector('#audit-body');
    const countEl = container.querySelector('#audit-count');
    state.loading = true;
    body.innerHTML = '<div class="text-center py-5"><div class="spinner-border spinner-border-sm me-2"></div>Loading…</div>';

    const payload = {
        q: state.filters.q,
        user_id: state.filters.user_id,
        filter_action: state.filters.action,
        date_from: state.filters.date_from,
        date_to: state.filters.date_to,
        limit: state.pagination.limit,
        offset: (state.pagination.page - 1) * state.pagination.limit
    };

    try {
        const res = await this.api('get_audit_log', payload, 'GET');
        if (!res || res.status !== 'success') {
            state.error = (res && res.message) || 'Failed to load audit trail.';
            body.innerHTML = `<div class="alert alert-danger">${App.sanitizeHTML(state.error)}</div>`;
            return;
        }
        state.rows = res.data || [];
        state.pagination.total = (res.meta && res.meta.total) || state.rows.length;
        state.error = null;
        const start = payload.offset + 1;
        const end = payload.offset + state.rows.length;
        countEl.textContent = state.pagination.total === 0
            ? '0 results'
            : `${start.toLocaleString()}\u2013${end.toLocaleString()} of ${state.pagination.total.toLocaleString()}`;
        App._auditRenderTable(body, container);
    } catch (e) {
        body.innerHTML = `<div class="alert alert-danger">${App.sanitizeHTML(e.message || 'Network error.')}</div>`;
    } finally {
        state.loading = false;
    }
};

App._auditRenderTable = function (body, container) {
    const state = this.auditTrailState;
    if (!state.rows.length) {
        body.innerHTML = '<div class="audit-empty"><i class="bi bi-inbox display-5 d-block mb-2 opacity-50"></i>No audit log entries match these filters.</div>';
        return;
    }

    const rowsHtml = state.rows.map(r => {
        const route = _auditMatchActionRoute(r.action);
        const id = _auditExtractId(r.details);
        const when = r.created_at ? new Date(r.created_at.replace(' ', 'T') + 'Z').toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'medium' }) : '\u2014';
        const user = App.sanitizeHTML(r.username || ('User #' + (r.user_id || '?')));
        const action = App.sanitizeHTML(r.action || '');
        const details = App.sanitizeHTML(r.details || '');
        const iconHtml = route
            ? `<i class="bi bi-${route.icon} text-${route.color} me-1" title="${App.sanitizeHTML(route.route)}"></i>`
            : '<i class="bi bi-dot text-muted me-1"></i>';
        const deepLink = (route && id)
            ? `<a class="audit-deeplink ms-2" href="#/${route.route}/${id}" title="Open #${id} in ${route.route}"><i class="bi bi-box-arrow-up-right"></i></a>`
            : (route
                ? `<a class="audit-deeplink ms-2" href="#/${route.route}" title="Open ${route.route}"><i class="bi bi-box-arrow-up-right opacity-50"></i></a>`
                : '');

        return `<tr>
            <td class="audit-time small text-muted">${App.sanitizeHTML(when)}</td>
            <td>${user}</td>
            <td><span class="audit-action-pill badge bg-light text-dark border">${iconHtml}${action}</span></td>
            <td class="audit-details">${details}${deepLink}</td>
        </tr>`;
    }).join('');

    const totalPages = Math.max(1, Math.ceil(state.pagination.total / state.pagination.limit));
    const page = state.pagination.page;

    body.innerHTML = `
        <div class="table-responsive">
            <table class="table table-sm table-hover audit-table">
                <thead class="table-light">
                    <tr>
                        <th scope="col" style="width: 170px">When</th>
                        <th scope="col" style="width: 140px">User</th>
                        <th scope="col" style="width: 220px">Action</th>
                        <th scope="col">Details</th>
                    </tr>
                </thead>
                <tbody>${rowsHtml}</tbody>
            </table>
        </div>
        <div class="audit-pager">
            <div>
                <select class="form-select form-select-sm d-inline-block" id="audit-page-size" style="width: auto;">
                    ${[25, 50, 100, 200].map(n => `<option value="${n}" ${state.pagination.limit === n ? 'selected' : ''}>${n} / page</option>`).join('')}
                </select>
            </div>
            <div class="d-flex gap-1 align-items-center">
                <button class="btn btn-sm btn-outline-secondary" id="audit-prev" aria-label="Previous page" title="Previous page" ${page <= 1 ? 'disabled' : ''}><i class="bi bi-chevron-left"></i></button>
                <span class="small text-muted px-2">Page ${page.toLocaleString()} of ${totalPages.toLocaleString()}</span>
                <button class="btn btn-sm btn-outline-secondary" id="audit-next" aria-label="Next page" title="Next page" ${page >= totalPages ? 'disabled' : ''}><i class="bi bi-chevron-right"></i></button>
            </div>
        </div>`;

    body.querySelector('#audit-prev')?.addEventListener('click', () => {
        if (state.pagination.page > 1) { state.pagination.page--; App._auditLoad(container); }
    });
    body.querySelector('#audit-next')?.addEventListener('click', () => {
        if (state.pagination.page < totalPages) { state.pagination.page++; App._auditLoad(container); }
    });
    body.querySelector('#audit-page-size')?.addEventListener('change', (e) => {
        state.pagination.limit = parseInt(e.target.value, 10) || 50;
        state.pagination.page = 1;
        App._auditLoad(container);
    });
};

App._auditExportCsv = function () {
    const rows = this.auditTrailState.rows || [];
    if (!rows.length) {
        if (App.notify) App.notify.warning('Nothing to export at the current filter.');
        return;
    }
    const header = ['Timestamp', 'User', 'Action', 'Details'];
    const escape = (v) => {
        const s = (v === null || v === undefined) ? '' : String(v);
        return '"' + s.replace(/"/g, '""') + '"';
    };
    const lines = [header.map(escape).join(',')];
    for (const r of rows) {
        lines.push([r.created_at, r.username || ('User #' + r.user_id), r.action, r.details].map(escape).join(','));
    }
    const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'audit_trail_' + new Date().toISOString().slice(0, 10) + '.csv';
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { try { a.remove(); URL.revokeObjectURL(url); } catch (e) { /* noop */ } }, 0);
};
