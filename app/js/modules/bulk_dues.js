/**
 * Bulk Dues Generation Console — G5
 *
 * Officer-facing UI to inspect per-month dues coverage for the year and
 * one-click backfill missing periods (with dry-run preview).
 *
 * Backend:
 *   - get_bulk_dues_status (year)  → per-month grid
 *   - bulk_generate_dues (month, year, dry_run)
 *
 * Permission gate: 'property-arrears_edit' (server-enforced; superadmin only
 * for the live run by policy).
 */

App.bulkDuesState = {
    year   : (new Date()).getFullYear(),
    months : [],
    loading: false
};

App._bulkDuesInjectStyle = function () {
    if (document.getElementById('bulk-dues-inline-style')) return;
    const s = document.createElement('style');
    s.id = 'bulk-dues-inline-style';
    s.textContent = `
        .bd-shell { padding-bottom: 2rem; }
        .bd-grid { display:grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap:.75rem; }
        .bd-month { border:1px solid var(--bs-border-color,#dee2e6); border-radius:.5rem; padding:.75rem; background:#fff; }
        .bd-month .bd-h { display:flex; justify-content:space-between; align-items:center; margin-bottom:.4rem; }
        .bd-month .bd-h h3 { font-size:.95rem; margin:0; }
        .bd-status { font-size:.7rem; padding:.15rem .5rem; border-radius:1rem; text-transform:uppercase; letter-spacing:.04em; }
        .bd-status-complete { background:#d1f7d6; color:#0f5132; }
        .bd-status-partial  { background:#fff3cd; color:#664d03; }
        .bd-status-pending  { background:#f8d7da; color:#842029; }
        .bd-status-future   { background:#e9ecef; color:#495057; }
        .bd-bar  { height:.4rem; background:#f1f3f5; border-radius:.25rem; overflow:hidden; }
        .bd-bar > div { height:100%; background:linear-gradient(90deg,#10b981,#34d399); }
        .bd-row { display:flex; justify-content:space-between; font-size:.85rem; margin:.2rem 0; color:#374151; }
        .bd-row .v { font-variant-numeric:tabular-nums; }
        .bd-actions { margin-top:.6rem; display:flex; gap:.4rem; }
        .bd-actions button { font-size:.8rem; }
    `;
    document.head.appendChild(s);
};

App.renderBulkDuesPage = async function (container) {
    if (!this.hasAccess('property-arrears_edit')) {
        return this.renderAccessDenied(container);
    }
    App._bulkDuesInjectStyle();

    const yr = App.bulkDuesState.year;
    container.innerHTML = `
        <div class="bd-shell">
            <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                <div>
                    <h1 class="h3 mb-0"><i class="bi bi-calendar2-range me-2"></i>Bulk Dues Generation</h1>
                    <small class="text-muted">Inspect monthly billing coverage and backfill missing periods.</small>
                </div>
                <div class="d-flex gap-2 align-items-center">
                    <label class="small text-muted mb-0">Year</label>
                    <input type="number" class="form-control form-control-sm" id="bd-year" value="${yr}" min="2000" max="2100" style="width:100px">
                    <button class="btn btn-sm btn-outline-secondary" id="bd-refresh" aria-label="Refresh" title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
                </div>
            </div>
            <div id="bd-body">
                <div class="text-center text-muted py-5"><div class="spinner-border" role="status"></div></div>
            </div>
        </div>`;

    document.getElementById('bd-refresh').addEventListener('click', () => {
        const yi = document.getElementById('bd-year');
        const newYear = Math.min(2100, Math.max(2000, parseInt(yi.value, 10) || App.bulkDuesState.year));
        App.bulkDuesState.year = newYear;
        App._bulkDuesLoad();
    });
    document.getElementById('bd-year').addEventListener('change', () => {
        document.getElementById('bd-refresh').click();
    });

    await App._bulkDuesLoad();
};

App._bulkDuesLoad = async function () {
    const body = document.getElementById('bd-body');
    if (!body) return;
    App.bulkDuesState.loading = true;
    try {
        const res = await App.api('get_bulk_dues_status', { year: App.bulkDuesState.year }, 'GET', false);
        if (!res || res.status !== 'success') {
            body.innerHTML = `<div class="alert alert-warning">${App.sanitizeHTML(res?.message || 'Failed to load.')}</div>`;
            return;
        }
        App.bulkDuesState.months = res.data || [];
        App._bulkDuesRender();
    } catch (e) {
        body.innerHTML = `<div class="alert alert-danger">Error: ${App.sanitizeHTML(e.message || String(e))}</div>`;
    } finally {
        App.bulkDuesState.loading = false;
    }
};

App._bulkDuesRender = function () {
    const body = document.getElementById('bd-body');
    if (!body) return;
    const months = App.bulkDuesState.months;
    if (!months.length) {
        body.innerHTML = `<div class="text-muted text-center py-4">No data.</div>`;
        return;
    }
    body.innerHTML = `<div class="bd-grid">${months.map(m => {
        const pct = m.eligible > 0 ? Math.round((m.generated / m.eligible) * 100) : 100;
        const isFuture = m.status === 'future';
        const isComplete = m.status === 'complete';
        return `
        <div class="bd-month">
            <div class="bd-h">
                <h3>${App.sanitizeHTML(m.label)} ${App.bulkDuesState.year}</h3>
                <span class="bd-status bd-status-${App.sanitizeHTML(m.status)}">${App.sanitizeHTML(m.status)}</span>
            </div>
            <div class="bd-bar"><div style="width:${pct}%"></div></div>
            <div class="bd-row"><span>Eligible</span><span class="v">${m.eligible}</span></div>
            <div class="bd-row"><span>Generated</span><span class="v">${m.generated}</span></div>
            <div class="bd-row"><span>Missing</span><span class="v">${m.missing}</span></div>
            <div class="bd-actions">
                <button class="btn btn-sm btn-outline-primary" data-action="dry-run" data-month="${m.month}"
                    ${isFuture ? 'disabled' : ''}><i class="bi bi-eye"></i> Dry-run</button>
                <button class="btn btn-sm btn-primary" data-action="run" data-month="${m.month}"
                    ${(isFuture || isComplete) ? 'disabled' : ''}><i class="bi bi-lightning-charge"></i> Generate</button>
            </div>
        </div>`;
    }).join('')}</div>`;

    body.querySelectorAll('button[data-action]').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const a = btn.dataset.action;
            const m = parseInt(btn.dataset.month, 10);
            if (a === 'dry-run') return App._bulkDuesRunMonth(m, true);
            if (a === 'run')     return App._bulkDuesRunMonth(m, false);
        });
    });
};

App._bulkDuesRunMonth = async function (month, dryRun) {
    const year = App.bulkDuesState.year;
    if (!dryRun) {
        const ok = await App.notify.confirm(
            `Generate dues for ${month}/${year}?\n\nThis is irreversible — arrears records will be created for every eligible property without one.`,
            { title: 'Bulk Dues Generation' }
        );
        if (!ok) return;
    }
    try {
        const res = await App.api('bulk_generate_dues', { month, year, dry_run: !!dryRun }, 'POST', false);
        if (!res || res.status !== 'success') {
            App.notify.error(res?.message || 'Generation failed.');
            return;
        }
        const d = res.data || {};
        const verb = dryRun ? 'Dry-run' : 'Generated';
        App.notify.success(
            `${verb} ${month}/${year}: eligible=${d.eligible}, already=${d.already_generated}, ` +
            (dryRun ? `would generate ${d.will_generate}.` : (d.message || 'done.'))
        );
        if (!dryRun) await App._bulkDuesLoad();
    } catch (e) {
        App.notify.error('Error: ' + (e.message || String(e)));
    }
};
