/**
 * Event Log Module (H1 — Central Event Bus viewer).
 *
 * Read-only audit surface for the EventBus outbox tables.
 * Permission gate: `audit_log` (same as Audit Trail).
 *
 * Behavior parity with established overlay modules (gate_passes, concerns):
 *   - scoped CSS shell (`.evlog-shell`)
 *   - Loading / Error / Empty / Success state handling
 *   - filter pills for event name, status, time window
 *   - paginated table; row click opens detail modal
 *   - all DOM writes via App.sanitizeHTML for user-supplied values
 *   - all API calls through App.api() — never raw fetch()
 *   - zero console output, no debugger statements
 */

App.eventLogState = {
    rows: [],
    pagination: { page: 1, limit: 50, total: 0, total_pages: 0 },
    summary: { pending: 0, dispatched: 0, partial: 0, failed: 0 },
    enabled: false,
    loading: false,
    error: null,
    filters: { event_name: '', status: '', days: 7, search: '' }
};

// ── Static lookup tables (kept outside state) ─────────────────────────────
const EVENT_LOG_KNOWN_EVENTS = [
    { value: 'payment.approved',       label: 'Payment Approved',       icon: 'cash-coin',         color: 'success' },
    { value: 'payment.voided',         label: 'Payment Voided',         icon: 'x-octagon',         color: 'danger'  },
    { value: 'payment.deleted',        label: 'Payment Deleted',        icon: 'trash',             color: 'danger'  },
    { value: 'arrear.created',         label: 'Arrear Created',         icon: 'plus-square',       color: 'info'    },
    { value: 'arrear.status_changed',  label: 'Arrear Status Changed',  icon: 'arrow-left-right',  color: 'warning' },
    { value: 'penalty.generated',      label: 'Penalty Generated',      icon: 'exclamation-circle',color: 'warning' },
    { value: 'journal_entry.reversed', label: 'Journal Entry Reversed', icon: 'arrow-counterclockwise', color: 'secondary' }
];

const EVENT_LOG_STATUS_BADGES = {
    pending:    { label: 'Pending',    css: 'bg-warning text-dark' },
    dispatched: { label: 'Dispatched', css: 'bg-success' },
    partial:    { label: 'Partial',    css: 'bg-warning text-dark' },
    failed:     { label: 'Failed',     css: 'bg-danger' }
};

const EVENT_LOG_DAY_WINDOWS = [
    { value: 1,  label: 'Last 24 hours' },
    { value: 7,  label: 'Last 7 days' },
    { value: 30, label: 'Last 30 days' },
    { value: 90, label: 'Last 90 days' }
];

// Inject scoped stylesheet exactly once.
App._evlogInjectStyle = function () {
    if (document.getElementById('evlog-inline-style')) return;
    const style = document.createElement('style');
    style.id = 'evlog-inline-style';
    style.textContent = `
        .evlog-shell { padding-bottom: 2rem; }
        .evlog-shell .evlog-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: .75rem; margin-bottom: 1rem; }
        .evlog-shell .evlog-stat { background: var(--bs-body-bg, #fff); border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .75rem; padding: .85rem 1rem; }
        .evlog-shell .evlog-stat .num { font-size: 1.5rem; font-weight: 700; line-height: 1; }
        .evlog-shell .evlog-stat .lbl { font-size: .78rem; color: var(--bs-secondary-color, #6c757d); text-transform: uppercase; letter-spacing: .04em; margin-top: .25rem; display: block; }
        .evlog-shell .evlog-stat.is-failed .num { color: var(--bs-danger, #dc3545); }
        .evlog-shell .evlog-stat.is-partial .num { color: var(--bs-warning, #f59e0b); }
        .evlog-shell .evlog-stat.is-pending .num { color: var(--bs-info, #0dcaf0); }
        .evlog-shell .evlog-stat.is-dispatched .num { color: var(--bs-success, #198754); }
        .evlog-shell .evlog-flag { display: inline-flex; align-items: center; gap: .35rem; padding: .15rem .55rem; border-radius: 999px; font-size: .75rem; font-weight: 600; }
        .evlog-shell .evlog-flag.on  { background: rgba(25,135,84,.1); color: #146c43; }
        .evlog-shell .evlog-flag.off { background: rgba(108,117,125,.15); color: #495057; }
        .evlog-shell .evlog-row { cursor: pointer; }
        .evlog-shell .evlog-row:hover { background: rgba(13,110,253,.04); }
        .evlog-shell .evlog-corr { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .78rem; color: var(--bs-secondary-color, #6c757d); }
        .evlog-shell .evlog-empty { padding: 3rem 1rem; text-align: center; color: var(--bs-secondary-color, #6c757d); }
        .evlog-shell .evlog-error { padding: 1.25rem; border: 1px solid rgba(220,53,69,.25); background: rgba(220,53,69,.05); border-radius: .75rem; color: #842029; }
        .evlog-detail-payload { background: var(--bs-tertiary-bg, #f8f9fa); border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .5rem; padding: .75rem; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .8rem; max-height: 320px; overflow: auto; white-space: pre-wrap; word-break: break-word; }
        .evlog-detail-sub { border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .5rem; padding: .65rem .85rem; margin-bottom: .5rem; }
        .evlog-detail-sub.is-failed { border-color: rgba(220,53,69,.4); background: rgba(220,53,69,.03); }
        .evlog-detail-sub.is-skipped { opacity: .75; }
        .evlog-detail-err { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .78rem; color: #842029; white-space: pre-wrap; word-break: break-word; margin-top: .35rem; }
    `;
    document.head.appendChild(style);
};

// ── Helpers ───────────────────────────────────────────────────────────────
App._evlogEventMeta = function (name) {
    return EVENT_LOG_KNOWN_EVENTS.find(e => e.value === name)
        || { value: name, label: name, icon: 'circle', color: 'secondary' };
};

App._evlogFormatDate = function (val) {
    if (!val) return '—';
    const d = new Date(String(val).replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(val);
    return d.toLocaleString('en-PH', {
        year: 'numeric', month: 'short', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
};

App._evlogActorLabel = function (row) {
    const first = row.actor_first_name || '';
    const last  = row.actor_last_name  || '';
    const full  = `${first} ${last}`.trim();
    if (full) return full;
    if (row.actor_username) return row.actor_username;
    if (row.actor_user_id)  return `User #${row.actor_user_id}`;
    return 'System';
};

// ── Main render ───────────────────────────────────────────────────────────
App.renderEventLogPage = async function (container) {
    if (!this.hasAccess('audit_log')) return this.renderAccessDenied(container);

    this._evlogInjectStyle();

    container.innerHTML = `
        <div class="evlog-shell">
            <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 flex-wrap gap-2">
                <div>
                    <h1 class="h3 mb-0"><i class="bi bi-broadcast me-2"></i>Event Log</h1>
                    <small class="text-muted">Cross-module domain events emitted by the central Event Bus.</small>
                </div>
                <div class="d-flex gap-2 align-items-center">
                    <span id="evlog-flag" class="evlog-flag off" aria-live="polite">
                        <i class="bi bi-circle-fill" style="font-size:.55rem"></i>
                        <span id="evlog-flag-text">Bus disabled</span>
                    </span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="evlog-refresh-btn" aria-label="Refresh event log">
                        <i class="bi bi-arrow-clockwise"></i>
                    </button>
                </div>
            </div>

            <div class="evlog-summary" role="region" aria-label="Event status summary">
                <div class="evlog-stat is-dispatched"><div class="num" id="evlog-stat-dispatched">0</div><span class="lbl">Dispatched</span></div>
                <div class="evlog-stat is-partial"><div class="num" id="evlog-stat-partial">0</div><span class="lbl">Partial</span></div>
                <div class="evlog-stat is-failed"><div class="num" id="evlog-stat-failed">0</div><span class="lbl">Failed</span></div>
                <div class="evlog-stat is-pending"><div class="num" id="evlog-stat-pending">0</div><span class="lbl">Pending</span></div>
            </div>

            <div class="card shadow-sm border-0 mb-3">
                <div class="card-body py-2">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label form-label-sm mb-1" for="evlog-filter-event">Event</label>
                            <select id="evlog-filter-event" class="form-select form-select-sm" aria-label="Filter by event name">
                                <option value="">All events</option>
                                ${EVENT_LOG_KNOWN_EVENTS.map(e => `<option value="${e.value}">${this.sanitizeHTML(e.label)}</option>`).join('')}
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label form-label-sm mb-1" for="evlog-filter-status">Status</label>
                            <select id="evlog-filter-status" class="form-select form-select-sm" aria-label="Filter by dispatch status">
                                <option value="">All statuses</option>
                                ${Object.entries(EVENT_LOG_STATUS_BADGES).map(([k, v]) => `<option value="${k}">${this.sanitizeHTML(v.label)}</option>`).join('')}
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label form-label-sm mb-1" for="evlog-filter-days">Window</label>
                            <select id="evlog-filter-days" class="form-select form-select-sm" aria-label="Filter by time window">
                                ${EVENT_LOG_DAY_WINDOWS.map(d => `<option value="${d.value}">${this.sanitizeHTML(d.label)}</option>`).join('')}
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label form-label-sm mb-1" for="evlog-filter-search">Correlation ID</label>
                            <input type="search" id="evlog-filter-search" class="form-control form-control-sm" placeholder="Hex prefix…" maxlength="32" autocomplete="off" inputmode="latin">
                        </div>
                        <div class="col-md-1 d-grid">
                            <button class="btn btn-sm btn-outline-secondary" id="evlog-reset-btn" type="button">Reset</button>
                        </div>
                    </div>
                </div>
            </div>

            <div id="evlog-content" role="region" aria-label="Event log results" aria-busy="false"></div>
        </div>`;

    // ── Wire controls ────────────────────────────────────────────────
    const st = this.eventLogState;
    const $event   = container.querySelector('#evlog-filter-event');
    const $status  = container.querySelector('#evlog-filter-status');
    const $days    = container.querySelector('#evlog-filter-days');
    const $search  = container.querySelector('#evlog-filter-search');
    const $reset   = container.querySelector('#evlog-reset-btn');
    const $refresh = container.querySelector('#evlog-refresh-btn');

    $event.value  = st.filters.event_name;
    $status.value = st.filters.status;
    $days.value   = String(st.filters.days);
    $search.value = st.filters.search;

    const onFilterChange = () => {
        st.filters.event_name = $event.value;
        st.filters.status     = $status.value;
        st.filters.days       = parseInt($days.value, 10) || 7;
        st.pagination.page    = 1;
        this._evlogLoad(container);
    };
    $event.addEventListener('change', onFilterChange);
    $status.addEventListener('change', onFilterChange);
    $days.addEventListener('change', onFilterChange);

    let searchTimer = null;
    $search.addEventListener('input', () => {
        const raw = ($search.value || '').trim();
        // Server validates as hex 4–32 chars; mirror the client gate so we don't fire useless calls.
        const safe = /^[a-f0-9]*$/i.test(raw) ? raw : '';
        if (window.clearTimeout) window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(() => {
            st.filters.search = (safe.length >= 4 || safe.length === 0) ? safe : st.filters.search;
            st.pagination.page = 1;
            this._evlogLoad(container);
        }, 300);
    });

    $reset.addEventListener('click', () => {
        st.filters = { event_name: '', status: '', days: 7, search: '' };
        st.pagination.page = 1;
        $event.value = ''; $status.value = ''; $days.value = '7'; $search.value = '';
        this._evlogLoad(container);
    });

    $refresh.addEventListener('click', () => this._evlogLoad(container));

    // Initial load
    await this._evlogLoad(container);
};

// ── Loader ────────────────────────────────────────────────────────────────
App._evlogLoad = async function (container) {
    const st = this.eventLogState;
    const $content = container.querySelector('#evlog-content');
    if (!$content) return;

    st.loading = true;
    st.error   = null;
    $content.setAttribute('aria-busy', 'true');
    $content.innerHTML = `
        <div class="text-center py-5">
            <div class="spinner-border text-success" role="status" aria-hidden="true"></div>
            <p class="mt-2 mb-0 text-muted small">Loading recent events…</p>
        </div>`;

    const params = {
        page:  st.pagination.page,
        limit: st.pagination.limit,
        days:  st.filters.days
    };
    if (st.filters.event_name) params.event_name = st.filters.event_name;
    if (st.filters.status)     params.status     = st.filters.status;
    if (st.filters.search)     params.search     = st.filters.search;

    let response = null;
    try {
        response = await this.api('get_event_log', params, 'GET');
    } catch (err) {
        st.error = (err && err.message) ? err.message : 'Request failed.';
    }
    st.loading = false;
    $content.setAttribute('aria-busy', 'false');

    if (st.error || !response || response.status !== 'success' || !response.data) {
        $content.innerHTML = `
            <div class="evlog-error" role="alert">
                <i class="bi bi-exclamation-triangle me-2"></i>
                ${this.sanitizeHTML(st.error || (response && response.message) || 'Unable to load event log.')}
            </div>`;
        return;
    }

    const data = response.data;
    st.rows       = Array.isArray(data.rows) ? data.rows : [];
    st.pagination = data.pagination || st.pagination;
    st.summary    = data.summary    || st.summary;
    st.enabled    = !!data.enabled;

    // Update flag pill + summary stats
    const $flag = container.querySelector('#evlog-flag');
    const $flagTxt = container.querySelector('#evlog-flag-text');
    if ($flag && $flagTxt) {
        $flag.classList.toggle('on',  st.enabled);
        $flag.classList.toggle('off', !st.enabled);
        $flagTxt.textContent = st.enabled ? 'Bus enabled' : 'Bus disabled';
    }
    ['dispatched', 'partial', 'failed', 'pending'].forEach(k => {
        const $stat = container.querySelector(`#evlog-stat-${k}`);
        if ($stat) $stat.textContent = String(st.summary[k] || 0);
    });

    // Provisioning gate (table not yet created on this tenant)
    if (data.message && !st.rows.length) {
        $content.innerHTML = `
            <div class="evlog-empty">
                <i class="bi bi-broadcast-pin display-5 d-block mb-2 text-secondary"></i>
                <h5 class="mb-2">Event Bus not yet provisioned</h5>
                <p class="mb-0">${this.sanitizeHTML(data.message)}</p>
            </div>`;
        return;
    }

    if (!st.rows.length) {
        $content.innerHTML = `
            <div class="evlog-empty">
                <i class="bi bi-inbox display-5 d-block mb-2"></i>
                <h5 class="mb-1">No events match the current filters</h5>
                <p class="mb-0 small">${st.enabled
                    ? 'Try widening the time window or clearing filters.'
                    : 'The Event Bus is currently disabled. Enable it under Module Management → Behavior to start emitting events.'}</p>
            </div>`;
        return;
    }

    // Render table + pagination
    const rowsHtml = st.rows.map(r => this._evlogRowHtml(r)).join('');
    const pg = st.pagination;
    const start = ((pg.page - 1) * pg.limit) + 1;
    const end   = Math.min(pg.page * pg.limit, pg.total);

    $content.innerHTML = `
        <div class="card shadow-sm border-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <caption class="visually-hidden">Event log entries</caption>
                    <thead class="table-light">
                        <tr>
                            <th scope="col" style="width:18%">Emitted</th>
                            <th scope="col" style="width:22%">Event</th>
                            <th scope="col" style="width:14%">Source</th>
                            <th scope="col" style="width:14%">Actor</th>
                            <th scope="col" style="width:18%">Correlation</th>
                            <th scope="col" class="text-center" style="width:14%">Status</th>
                        </tr>
                    </thead>
                    <tbody>${rowsHtml}</tbody>
                </table>
            </div>
            <div class="card-footer d-flex justify-content-between align-items-center flex-wrap gap-2">
                <small class="text-muted">Showing ${start}–${end} of ${pg.total}</small>
                <nav aria-label="Event log pagination">
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item ${pg.page <= 1 ? 'disabled' : ''}">
                            <button class="page-link" type="button" id="evlog-prev" ${pg.page <= 1 ? 'aria-disabled="true"' : ''}>Previous</button>
                        </li>
                        <li class="page-item disabled"><span class="page-link">${pg.page} / ${Math.max(1, pg.total_pages)}</span></li>
                        <li class="page-item ${pg.page >= pg.total_pages ? 'disabled' : ''}">
                            <button class="page-link" type="button" id="evlog-next" ${pg.page >= pg.total_pages ? 'aria-disabled="true"' : ''}>Next</button>
                        </li>
                    </ul>
                </nav>
            </div>
        </div>`;

    // Wire row clicks
    $content.querySelectorAll('.evlog-row').forEach($row => {
        $row.addEventListener('click', () => {
            const id = parseInt($row.getAttribute('data-id'), 10);
            if (id > 0) this._evlogShowDetail(id);
        });
        $row.addEventListener('keydown', (ev) => {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                $row.click();
            }
        });
    });

    const $prev = $content.querySelector('#evlog-prev');
    const $next = $content.querySelector('#evlog-next');
    if ($prev) $prev.addEventListener('click', () => { if (pg.page > 1) { pg.page--; this._evlogLoad(container); } });
    if ($next) $next.addEventListener('click', () => { if (pg.page < pg.total_pages) { pg.page++; this._evlogLoad(container); } });
};

// ── Row template ──────────────────────────────────────────────────────────
App._evlogRowHtml = function (r) {
    const meta   = this._evlogEventMeta(r.event_name);
    const status = EVENT_LOG_STATUS_BADGES[r.dispatch_status] || EVENT_LOG_STATUS_BADGES.pending;
    const corr   = String(r.correlation_id || '').slice(0, 12);
    const failed = parseInt(r.failed_count, 10) > 0;

    return `
        <tr class="evlog-row" data-id="${parseInt(r.id, 10)}" tabindex="0" role="button" aria-label="Open event ${this.sanitizeHTML(r.event_name)}">
            <td><small>${this.sanitizeHTML(this._evlogFormatDate(r.emitted_at))}</small></td>
            <td>
                <span class="text-${meta.color}"><i class="bi bi-${meta.icon} me-1"></i></span>
                <strong>${this.sanitizeHTML(meta.label)}</strong>
                ${failed ? '<span class="badge bg-danger ms-2" title="One or more subscribers failed">!</span>' : ''}
            </td>
            <td><small>${this.sanitizeHTML(r.source_module || '—')}${r.source_action ? '<br><span class="text-muted">' + this.sanitizeHTML(r.source_action) + '</span>' : ''}</small></td>
            <td><small>${this.sanitizeHTML(this._evlogActorLabel(r))}</small></td>
            <td><span class="evlog-corr">${this.sanitizeHTML(corr)}…</span></td>
            <td class="text-center"><span class="badge ${status.css}">${this.sanitizeHTML(status.label)}</span></td>
        </tr>`;
};

// ── Detail modal ──────────────────────────────────────────────────────────
App._evlogShowDetail = async function (id) {
    let modalEl = document.getElementById('evlogDetailModal');
    if (!modalEl) {
        modalEl = document.createElement('div');
        modalEl.id = 'evlogDetailModal';
        modalEl.className = 'modal fade';
        modalEl.tabIndex = -1;
        modalEl.setAttribute('aria-hidden', 'true');
        modalEl.setAttribute('aria-labelledby', 'evlogDetailLabel');
        modalEl.innerHTML = `
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="evlogDetailLabel"><i class="bi bi-broadcast me-2"></i>Event Detail</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="evlog-detail-body">
                        <div class="text-center py-4">
                            <div class="spinner-border text-success" role="status" aria-hidden="true"></div>
                            <p class="mt-2 mb-0 small text-muted">Loading event…</p>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>`;
        document.body.appendChild(modalEl);
    }

    const bsModal = window.bootstrap && window.bootstrap.Modal
        ? window.bootstrap.Modal.getOrCreateInstance(modalEl)
        : null;
    const $body = modalEl.querySelector('#evlog-detail-body');
    $body.innerHTML = `
        <div class="text-center py-4">
            <div class="spinner-border text-success" role="status" aria-hidden="true"></div>
            <p class="mt-2 mb-0 small text-muted">Loading event…</p>
        </div>`;
    if (bsModal) bsModal.show();

    let response = null;
    try {
        response = await this.api('get_event_log_detail', { id }, 'GET');
    } catch (err) {
        const msg = (err && err.message) ? err.message : 'Request failed.';
        $body.innerHTML = `<div class="alert alert-danger mb-0">${this.sanitizeHTML(msg)}</div>`;
        return;
    }

    if (!response || response.status !== 'success' || !response.data) {
        $body.innerHTML = `<div class="alert alert-danger mb-0">${this.sanitizeHTML((response && response.message) || 'Unable to load event detail.')}</div>`;
        return;
    }

    const ev = response.data;
    const meta = this._evlogEventMeta(ev.event_name);
    const status = EVENT_LOG_STATUS_BADGES[ev.dispatch_status] || EVENT_LOG_STATUS_BADGES.pending;
    let payloadStr = '';
    try {
        payloadStr = JSON.stringify(ev.payload || {}, null, 2);
    } catch (_e) {
        payloadStr = '(payload could not be displayed)';
    }

    const subs = Array.isArray(ev.subscribers) ? ev.subscribers : [];
    const subsHtml = subs.length === 0
        ? `<div class="evlog-empty py-3"><small>No subscribers ran for this event yet.</small></div>`
        : subs.map(s => {
            const cssClass = s.status === 'failed' ? 'is-failed' : (s.status === 'skipped' ? 'is-skipped' : '');
            const badge = s.status === 'failed'
                ? '<span class="badge bg-danger">Failed</span>'
                : (s.status === 'skipped' ? '<span class="badge bg-secondary">Skipped</span>' : '<span class="badge bg-success">OK</span>');
            return `
                <div class="evlog-detail-sub ${cssClass}">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <strong>${this.sanitizeHTML(s.subscriber_key)}</strong>
                            <div class="small text-muted">${this.sanitizeHTML(this._evlogFormatDate(s.started_at))} · ${parseInt(s.duration_ms, 10) || 0}ms</div>
                        </div>
                        ${badge}
                    </div>
                    ${s.error_message ? `<div class="evlog-detail-err">${this.sanitizeHTML(s.error_message)}</div>` : ''}
                </div>`;
        }).join('');

    $body.innerHTML = `
        <dl class="row mb-3">
            <dt class="col-sm-3">Event</dt>
            <dd class="col-sm-9">
                <span class="text-${meta.color}"><i class="bi bi-${meta.icon} me-1"></i></span>
                <strong>${this.sanitizeHTML(meta.label)}</strong>
                <span class="text-muted small ms-2">${this.sanitizeHTML(ev.event_name)}</span>
            </dd>

            <dt class="col-sm-3">Status</dt>
            <dd class="col-sm-9"><span class="badge ${status.css}">${this.sanitizeHTML(status.label)}</span></dd>

            <dt class="col-sm-3">Source</dt>
            <dd class="col-sm-9">${this.sanitizeHTML(ev.source_module || '—')}${ev.source_action ? ' · ' + this.sanitizeHTML(ev.source_action) : ''}</dd>

            <dt class="col-sm-3">Actor</dt>
            <dd class="col-sm-9">${this.sanitizeHTML(this._evlogActorLabel(ev))}</dd>

            <dt class="col-sm-3">Correlation ID</dt>
            <dd class="col-sm-9"><code class="evlog-corr">${this.sanitizeHTML(ev.correlation_id || '')}</code></dd>

            <dt class="col-sm-3">Emitted</dt>
            <dd class="col-sm-9">${this.sanitizeHTML(this._evlogFormatDate(ev.emitted_at))}</dd>

            <dt class="col-sm-3">Dispatched</dt>
            <dd class="col-sm-9">${ev.dispatched_at ? this.sanitizeHTML(this._evlogFormatDate(ev.dispatched_at)) : '<span class="text-muted">—</span>'}</dd>
        </dl>

        <h6 class="mb-2"><i class="bi bi-braces me-1"></i>Payload</h6>
        <pre class="evlog-detail-payload" aria-label="Event payload JSON">${this.sanitizeHTML(payloadStr)}</pre>

        <h6 class="mt-4 mb-2"><i class="bi bi-diagram-3 me-1"></i>Subscriber Runs</h6>
        ${subsHtml}`;
};
