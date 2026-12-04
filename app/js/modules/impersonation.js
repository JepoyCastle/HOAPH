/**
 * Homeowner Impersonation Module — G4
 *
 * Lets a privileged officer (superadmin / admin) start a read-only portal
 * preview of a homeowner_account. Two surfaces:
 *
 *   1. Inline button: App.startHomeownerImpersonation(accountId, label)
 *      Designed to be wired into the existing Portal Users / Owners pages.
 *      Opens a modal to capture optional reason, calls the backend, opens the
 *      portal in a new tab via a POST exchange (token never in the query string).
 *
 *   2. Standalone management page: App.renderImpersonationPage(container)
 *      Lists active sessions, lets the officer end them.
 *
 * Permission gate: 'impersonate_homeowner' (server + client).
 *
 * The portal frontend already shows a banner when account.impersonated === true
 * (handled in portal SPA, since portal_api now returns that flag).
 */

App.impersonationState = {
    active : [],
    loading: false
};

App._impersonationPortalBaseUrl = function () {
    // Same origin, /portal/ path. The officer's main app is served from /app/,
    // so we navigate up one level + into /portal/.
    try {
        return new URL('/portal/', window.location.origin).toString();
    } catch (e) {
        return '/portal/';
    }
};

App.startHomeownerImpersonation = async function (accountId, label) {
    if (!this.hasAccess('impersonate_homeowner')) {
        App.notify.error('You do not have permission to impersonate homeowners.');
        return;
    }
    if (!accountId || accountId <= 0) {
        App.notify.error('Missing homeowner account.');
        return;
    }

    const reason = await App.notify.prompt(
        `Start a read-only portal preview as ${label || 'this homeowner'}?\n\nThis is logged for audit. Enter a brief reason (optional):`,
        { title: 'View as Homeowner', placeholder: 'e.g. Helping with payment proof upload' }
    );
    if (reason === null) return; // user cancelled

    try {
        const res = await App.api('start_homeowner_impersonation', {
            homeowner_account_id: accountId,
            reason: reason || ''
        }, 'POST', false);
        if (!res || res.status !== 'success') {
            App.notify.error(res?.message || 'Failed to start impersonation.');
            return;
        }
        const d = res.data || {};
        if (!d.token) {
            App.notify.error('Server did not return an impersonation token.');
            return;
        }
        App.notify.success(
            `Read-only portal session started. Expires in ${d.ttl_minutes} min.`,
            { sticky: false }
        );
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = new URL('/php/claim_impersonation.php', window.location.origin).toString();
        form.target = '_blank';
        form.rel = 'noopener';
        form.style.display = 'none';
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'token';
        input.value = d.token;
        form.appendChild(input);
        document.body.appendChild(form);
        form.submit();
        form.remove();
    } catch (e) {
        App.notify.error('Error: ' + (e.message || String(e)));
    }
};

App.renderImpersonationPage = async function (container) {
    if (!this.hasAccess('impersonate_homeowner')) {
        return this.renderAccessDenied(container);
    }

    container.innerHTML = `
        <div class="pb-2">
            <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                <div>
                    <h1 class="h3 mb-0"><i class="bi bi-person-badge me-2"></i>Homeowner Impersonation</h1>
                    <small class="text-muted">Read-only portal previews. All sessions are logged for audit.</small>
                </div>
                <button class="btn btn-sm btn-outline-secondary" id="imp-refresh"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
            </div>

            <div class="card mb-4">
                <div class="card-header"><strong><i class="bi bi-search me-1"></i>Start a new session</strong></div>
                <div class="card-body">
                    <div class="d-flex gap-2 mb-3">
                        <input type="text" class="form-control" id="imp-search" placeholder="Search by username, name, or block-lot…">
                        <button class="btn btn-outline-primary" id="imp-search-btn" aria-label="Search" title="Search"><i class="bi bi-search"></i></button>
                    </div>
                    <div id="imp-targets" class="text-muted small">Type to search homeowner accounts.</div>
                </div>
            </div>

            <h2 class="h5 mb-2"><i class="bi bi-clock-history me-1"></i>Active Sessions</h2>
            <div id="imp-list">
                <div class="text-center text-muted py-5"><div class="spinner-border" role="status"></div></div>
            </div>
        </div>`;

    document.getElementById('imp-refresh').addEventListener('click', () => App._impersonationLoad());

    const searchBtn   = document.getElementById('imp-search-btn');
    const searchInput = document.getElementById('imp-search');
    const doSearch = () => App._impersonationSearchTargets(searchInput.value.trim());
    searchBtn.addEventListener('click', doSearch);
    searchInput.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); doSearch(); } });

    await App._impersonationSearchTargets('');
    await App._impersonationLoad();
};

App._impersonationSearchTargets = async function (q) {
    const box = document.getElementById('imp-targets');
    if (!box) return;
    box.innerHTML = '<div class="spinner-border spinner-border-sm" role="status"></div>';
    try {
        const res = await App.api('list_impersonation_targets', { q }, 'GET', false);
        if (!res || res.status !== 'success') {
            box.innerHTML = `<div class="text-danger small">${App.sanitizeHTML(res?.message || 'Search failed.')}</div>`;
            return;
        }
        const rows = res.data || [];
        if (!rows.length) {
            box.innerHTML = '<div class="text-muted small">No matching homeowner accounts.</div>';
            return;
        }
        box.innerHTML = `
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Username</th><th>Owner</th><th>Block / Lot</th><th>Type</th><th></th></tr></thead>
                <tbody>
                    ${rows.map(r => {
                        const owner = ((r.first_name || '') + ' ' + (r.last_name || '')).trim() || '—';
                        return `
                        <tr>
                            <td><strong>${App.sanitizeHTML(r.username || '?')}</strong></td>
                            <td>${App.sanitizeHTML(owner)}</td>
                            <td>${App.sanitizeHTML((r.block || '?') + ' / ' + (r.lot || '?'))}</td>
                            <td><span class="badge bg-secondary">${App.sanitizeHTML(r.account_type || 'owner')}</span></td>
                            <td><button class="btn btn-sm btn-primary" data-imp-start="${r.id}" data-imp-label="${App.sanitizeHTML(r.username || '')}">
                                <i class="bi bi-eye"></i> View as
                            </button></td>
                        </tr>`;
                    }).join('')}
                </tbody>
            </table>`;
        box.querySelectorAll('button[data-imp-start]').forEach(btn => {
            btn.addEventListener('click', () => App.startHomeownerImpersonation(
                parseInt(btn.dataset.impStart, 10),
                btn.dataset.impLabel
            ));
        });
    } catch (e) {
        box.innerHTML = `<div class="text-danger small">${App.sanitizeHTML(e.message || String(e))}</div>`;
    }
};

App._impersonationLoad = async function () {
    const list = document.getElementById('imp-list');
    if (!list) return;
    try {
        const res = await App.api('list_active_impersonations', {}, 'GET', false);
        if (!res || res.status !== 'success') {
            list.innerHTML = `<div class="alert alert-warning">${App.sanitizeHTML(res?.message || 'Failed to load.')}</div>`;
            return;
        }
        App.impersonationState.active = res.data || [];
        if (!App.impersonationState.active.length) {
            list.innerHTML = `<div class="text-center text-muted py-4"><i class="bi bi-check2-circle" style="font-size:2rem;color:#10b981"></i><p class="mt-2 mb-0">No active sessions.</p></div>`;
            return;
        }
        list.innerHTML = `
            <table class="table table-sm align-middle">
                <thead><tr>
                    <th>Target</th><th>Started by</th><th>Started at</th><th>Expires</th><th>Reason</th><th></th>
                </tr></thead>
                <tbody>
                    ${App.impersonationState.active.map(r => `
                        <tr>
                            <td><strong>${App.sanitizeHTML(r.target_username || '?')}</strong>
                                <small class="text-muted d-block">Blk ${App.sanitizeHTML(r.block || '?')} Lot ${App.sanitizeHTML(r.lot || '?')}</small></td>
                            <td>${App.sanitizeHTML(r.started_by_username || '?')}</td>
                            <td><span class="text-muted small">${App.sanitizeHTML(r.started_at || '')}</span></td>
                            <td><span class="text-muted small">${App.sanitizeHTML(r.expires_at || '')}</span></td>
                            <td><span class="text-muted small">${App.sanitizeHTML(r.reason || '—')}</span></td>
                            <td><button class="btn btn-sm btn-outline-danger" data-end="${r.id}"><i class="bi bi-x-circle"></i> End</button></td>
                        </tr>`).join('')}
                </tbody>
            </table>`;
        list.querySelectorAll('button[data-end]').forEach(btn => {
            btn.addEventListener('click', () => App._impersonationEnd(parseInt(btn.dataset.end, 10)));
        });
    } catch (e) {
        list.innerHTML = `<div class="alert alert-danger">Error: ${App.sanitizeHTML(e.message || String(e))}</div>`;
    }
};

App._impersonationEnd = async function (sessionId) {
    if (!sessionId) return;
    const ok = await App.notify.confirm('End this impersonation session now?');
    if (!ok) return;
    try {
        const res = await App.api('end_homeowner_impersonation', { session_id: sessionId }, 'POST', false);
        if (!res || res.status !== 'success') {
            App.notify.error(res?.message || 'Failed.');
            return;
        }
        App.notify.success(res.message || 'Session ended.');
        await App._impersonationLoad();
    } catch (e) {
        App.notify.error('Error: ' + (e.message || String(e)));
    }
};
