/**
 * Tenant Health Module — G9
 *
 * Read-only operational status panel for superadmin / admin.
 * Backend: handle_get_tenant_health (action 'get_tenant_health').
 *
 * Permission gate: 'tenant_health' (server + client).
 */

App.tenantHealthState = {
    loading: false,
    error  : null,
    report : null
};

App._tenantHealthInjectStyle = function () {
    if (document.getElementById('tenant-health-inline-style')) return;
    const s = document.createElement('style');
    s.id = 'tenant-health-inline-style';
    s.textContent = `
        .th-shell { padding-bottom: 2rem; }
        .th-card { border:1px solid var(--bs-border-color,#dee2e6); border-radius:.5rem; padding:1rem; height:100%; background:#fff; }
        .th-card h2 { font-size:.95rem; margin:0 0 .5rem; display:flex; align-items:center; gap:.4rem; }
        .th-card .th-level { font-size:.7rem; padding:.15rem .5rem; border-radius:1rem; text-transform:uppercase; letter-spacing:.04em; }
        .th-level-ok       { background:#d1f7d6; color:#0f5132; }
        .th-level-warn     { background:#fff3cd; color:#664d03; }
        .th-level-critical { background:#f8d7da; color:#842029; }
        .th-overall { font-size:1.1rem; padding:.5rem 1rem; border-radius:.5rem; display:inline-flex; align-items:center; gap:.5rem; }
        .th-kv { display:flex; justify-content:space-between; padding:.2rem 0; border-bottom:1px dashed #f0f0f0; font-size:.88rem; }
        .th-kv:last-child { border-bottom:0; }
        .th-kv .k { color:#6c757d; }
        .th-kv .v { font-variant-numeric: tabular-nums; }
        .th-list-mono { font-family: var(--bs-font-monospace, monospace); font-size:.78rem; color:#374151; max-height:140px; overflow:auto; background:#f8f9fa; padding:.5rem; border-radius:.25rem; }
    `;
    document.head.appendChild(s);
};

function _thLevelBadge(level) {
    const lvl = String(level || 'ok').toLowerCase();
    return `<span class="th-level th-level-${App.sanitizeHTML(lvl)}">${App.sanitizeHTML(lvl)}</span>`;
}

function _thKv(k, v) {
    return `<div class="th-kv"><span class="k">${App.sanitizeHTML(k)}</span><span class="v">${App.sanitizeHTML(v == null ? '—' : String(v))}</span></div>`;
}

App.renderTenantHealthPage = async function (container) {
    if (!this.hasAccess('tenant_health')) {
        return this.renderAccessDenied(container);
    }
    App._tenantHealthInjectStyle();

    container.innerHTML = `
        <div class="th-shell">
            <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                <div>
                    <h1 class="h3 mb-0"><i class="bi bi-activity me-2"></i>Tenant Health</h1>
                    <small class="text-muted">Migration drift, cron freshness, event-bus backlog, audit chain integrity.</small>
                </div>
                <div class="d-flex gap-2">
                    <button class="btn btn-sm btn-outline-secondary" id="th-refresh"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
                </div>
            </div>
            <div id="th-body">
                <div class="text-center text-muted py-5"><div class="spinner-border" role="status"></div><div class="mt-2 small">Gathering metrics…</div></div>
            </div>
        </div>`;

    document.getElementById('th-refresh').addEventListener('click', () => App.renderTenantHealthPage(container));
    await App._tenantHealthLoad();
};

App._tenantHealthLoad = async function () {
    const body = document.getElementById('th-body');
    if (!body) return;
    App.tenantHealthState.loading = true;
    try {
        const res = await App.api('get_tenant_health', {}, 'GET', false);
        if (!res || res.status !== 'success') {
            body.innerHTML = `<div class="alert alert-warning">${App.sanitizeHTML(res?.message || 'Failed to load tenant health.')}</div>`;
            return;
        }
        App.tenantHealthState.report = res.data;
        body.innerHTML = App._tenantHealthRender(res.data);
    } catch (e) {
        body.innerHTML = `<div class="alert alert-danger">Error: ${App.sanitizeHTML(e.message || String(e))}</div>`;
    } finally {
        App.tenantHealthState.loading = false;
    }
};

App._tenantHealthRender = function (report) {
    const s = report.sections || {};
    const overall = report.overall || 'ok';
    const overallClass = `th-overall th-level-${overall}`;

    const migrations = s.migrations || {};
    const cron       = s.cron       || {};
    const evt        = s.event_bus  || {};
    const chain      = s.audit_chain|| {};
    const totals     = s.totals?.counts || {};
    const runtime    = s.runtime    || {};

    const missingHtml = (migrations.missing || []).length
        ? `<div class="th-list-mono">${(migrations.missing || []).map(m => App.sanitizeHTML(m)).join('<br>')}</div>`
        : `<div class="small text-muted">All migrations applied.</div>`;

    const cronJobsHtml = (cron.recent_jobs || []).length
        ? (cron.recent_jobs || []).map(j => `
            <div class="th-kv">
                <span class="k"><i class="bi bi-${j.status === 'failed' ? 'x-circle text-danger' : 'check-circle text-success'}"></i> ${App.sanitizeHTML(j.job_name || '?')}</span>
                <span class="v">${App.sanitizeHTML(j.run_at || '')}</span>
            </div>`).join('')
        : `<div class="small text-muted">No cron entries yet.</div>`;

    return `
        <div class="mb-3">
            <span class="${overallClass}"><i class="bi bi-shield-check"></i> Overall: ${App.sanitizeHTML(overall.toUpperCase())}</span>
            <small class="text-muted ms-2">As of ${App.sanitizeHTML(report.generated_at || '')}</small>
        </div>
        <div class="row g-3">
            <div class="col-md-6 col-lg-4">
                <div class="th-card">
                    <h2><i class="bi bi-database-up"></i> Migrations ${_thLevelBadge(migrations.level)}</h2>
                    ${_thKv('On disk',       migrations.on_disk)}
                    ${_thKv('Applied',       migrations.applied)}
                    ${_thKv('Missing',       migrations.missing_count)}
                    ${_thKv('Extras (DB-only)', migrations.extras_count)}
                    <div class="mt-2">${missingHtml}</div>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="th-card">
                    <h2><i class="bi bi-clock-history"></i> Cron ${_thLevelBadge(cron.level)}</h2>
                    ${_thKv('Last arrears generation', cron.last_arrears_generation)}
                    ${_thKv('Failed jobs (24h)',       cron.failed_24h)}
                    <div class="mt-2 small text-muted">Recent jobs:</div>
                    ${cronJobsHtml}
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="th-card">
                    <h2><i class="bi bi-broadcast"></i> Event Bus ${_thLevelBadge(evt.level)}</h2>
                    ${_thKv('Pending dispatch',     evt.pending)}
                    ${_thKv('Failed dispatch',      evt.failed)}
                    ${_thKv('Partial dispatch',     evt.partial)}
                    ${_thKv('Failed runs (24h)',    evt.failed_runs_24h)}
                    ${_thKv('Last emitted at',      evt.last_emitted_at)}
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="th-card">
                    <h2><i class="bi bi-link-45deg"></i> Audit Chain ${_thLevelBadge(chain.level)}</h2>
                    ${_thKv('Total rows',  chain.total_rows)}
                    ${_thKv('Latest at',   chain.latest_at)}
                    ${_thKv('Verified',    chain.verified === null ? '—' : (chain.verified ? '✓ chain intact' : '✗ chain broken'))}
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="th-card">
                    <h2><i class="bi bi-hdd-stack"></i> Data Totals</h2>
                    ${Object.entries(totals).map(([k, v]) => _thKv(k, v == null ? 'n/a' : v)).join('')}
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="th-card">
                    <h2><i class="bi bi-cpu"></i> Runtime</h2>
                    ${_thKv('PHP',   runtime.php_version)}
                    ${_thKv('MySQL', runtime.mysql)}
                    ${_thKv('TZ',    runtime.tz)}
                    ${_thKv('Now',   runtime.now)}
                </div>
            </div>
        </div>
    `;
};
