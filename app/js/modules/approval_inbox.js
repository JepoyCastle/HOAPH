/**
 * Approval Inbox Module — G7 (cross-module)
 *
 * Unified queue of pending officer actions across modules. Approve/reject
 * still happens in each module's existing detail page — this view is the
 * router that surfaces what needs attention and deep-links there.
 *
 * Backend: handle_get_approval_inbox (action 'get_approval_inbox').
 * Permission gate: 'approval_inbox'.
 */

App.approvalInboxState = {
    rows    : [],
    counts  : { discount: 0, gate_pass: 0, permit: 0 },
    filter  : 'all',
    loading : false,
    error   : null
};

App._approvalInboxInjectStyle = function () {
    if (document.getElementById('approval-inbox-inline-style')) return;
    const s = document.createElement('style');
    s.id = 'approval-inbox-inline-style';
    s.textContent = `
        .ai-shell { padding-bottom: 2rem; }
        .ai-tabs { display:flex; gap:.4rem; flex-wrap:wrap; margin-bottom:1rem; }
        .ai-tab { padding:.45rem .8rem; border:1px solid var(--bs-border-color,#dee2e6); background:#fff; border-radius:.5rem; cursor:pointer; font-size:.88rem; }
        .ai-tab.active { background:var(--bs-primary, #0d6efd); color:#fff; border-color:transparent; }
        .ai-tab .ai-count { background:rgba(0,0,0,.08); padding:.05rem .4rem; border-radius:1rem; margin-left:.4rem; font-size:.75rem; }
        .ai-tab.active .ai-count { background:rgba(255,255,255,.25); }
        .ai-row { display:grid; grid-template-columns: 110px 1fr 220px 110px; gap:.75rem; align-items:center; padding:.6rem .75rem; border:1px solid #f0f0f0; border-radius:.4rem; margin-bottom:.4rem; background:#fff; }
        .ai-row.sev-high { border-left:4px solid #dc3545; }
        .ai-type { font-size:.7rem; padding:.15rem .5rem; border-radius:1rem; text-transform:uppercase; letter-spacing:.04em; }
        .ai-type-discount  { background:#fef3c7; color:#92400e; }
        .ai-type-gate_pass { background:#dbeafe; color:#1e40af; }
        .ai-type-permit    { background:#fee2e2; color:#991b1b; }
        .ai-summary { font-size:.92rem; }
        .ai-meta { color:#6c757d; font-size:.8rem; }
        .ai-empty { padding:3rem 1rem; text-align:center; color:#6c757d; }
        @media (max-width: 768px) {
            .ai-row { grid-template-columns: 1fr; }
        }
    `;
    document.head.appendChild(s);
};

App.renderApprovalInboxPage = async function (container) {
    if (!this.hasAccess('approval_inbox')) {
        return this.renderAccessDenied(container);
    }
    App._approvalInboxInjectStyle();

    container.innerHTML = `
        <div class="ai-shell">
            <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                <div>
                    <h1 class="h3 mb-0"><i class="bi bi-inbox-fill me-2"></i>Approval Inbox</h1>
                    <small class="text-muted">Pending discounts, gate passes, and construction permits.</small>
                </div>
                <button class="btn btn-sm btn-outline-secondary" id="ai-refresh"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
            </div>
            <div class="ai-tabs" id="ai-tabs"></div>
            <div id="ai-list" class="ai-list">
                <div class="text-center text-muted py-5"><div class="spinner-border" role="status"></div></div>
            </div>
        </div>`;

    document.getElementById('ai-refresh').addEventListener('click', () => App._approvalInboxLoad());
    document.getElementById('ai-tabs').addEventListener('click', (e) => {
        const tab = e.target.closest('.ai-tab');
        if (!tab) return;
        App.approvalInboxState.filter = tab.dataset.type || 'all';
        App._approvalInboxRender();
    });

    await App._approvalInboxLoad();
};

App._approvalInboxLoad = async function () {
    App.approvalInboxState.loading = true;
    try {
        const res = await App.api('get_approval_inbox', {}, 'GET', false);
        if (!res || res.status !== 'success') {
            document.getElementById('ai-list').innerHTML =
                `<div class="alert alert-warning">${App.sanitizeHTML(res?.message || 'Failed to load.')}</div>`;
            return;
        }
        App.approvalInboxState.rows   = res.data || [];
        App.approvalInboxState.counts = res.meta?.counts || { discount: 0, gate_pass: 0, permit: 0 };
        App._approvalInboxRender();
    } catch (e) {
        document.getElementById('ai-list').innerHTML =
            `<div class="alert alert-danger">Error: ${App.sanitizeHTML(e.message || String(e))}</div>`;
    } finally {
        App.approvalInboxState.loading = false;
    }
};

App._approvalInboxRender = function () {
    const { rows, counts, filter } = App.approvalInboxState;
    const total = (counts.discount || 0) + (counts.gate_pass || 0) + (counts.permit || 0);

    const tabs = [
        { key: 'all',       label: 'All',           count: total },
        { key: 'discount',  label: 'Discounts',     count: counts.discount  || 0 },
        { key: 'gate_pass', label: 'Gate Passes',   count: counts.gate_pass || 0 },
        { key: 'permit',    label: 'Permits',       count: counts.permit    || 0 },
    ];
    document.getElementById('ai-tabs').innerHTML = tabs.map(t => `
        <div class="ai-tab ${filter === t.key ? 'active' : ''}" data-type="${App.sanitizeHTML(t.key)}">
            ${App.sanitizeHTML(t.label)}<span class="ai-count">${t.count}</span>
        </div>`).join('');

    const filtered = filter === 'all' ? rows : rows.filter(r => r.type === filter);
    const list = document.getElementById('ai-list');
    if (!filtered.length) {
        list.innerHTML = `<div class="ai-empty"><i class="bi bi-check2-circle" style="font-size:2.5rem;color:#10b981"></i><p class="mt-2 mb-0">Nothing pending. Inbox is clear.</p></div>`;
        return;
    }

    list.innerHTML = filtered.map(r => {
        const sev   = r.severity === 'high' ? 'sev-high' : '';
        const link  = r.route ? `#/${encodeURIComponent(r.route)}${r.route_id ? '/' + r.route_id : ''}` : '#';
        const amt   = r.amount ? `<div class="ai-meta">PHP ${App.sanitizeHTML(r.amount)}</div>` : '';
        return `
        <div class="ai-row ${sev}">
            <div><span class="ai-type ai-type-${App.sanitizeHTML(r.type)}">${App.sanitizeHTML(r.type)}</span></div>
            <div>
                <div class="ai-summary">${App.sanitizeHTML(r.summary || '(no summary)')}</div>
                <div class="ai-meta">${App.sanitizeHTML(r.requestor || 'system')} · ${App.sanitizeHTML(r.requested_at || '')}</div>
            </div>
            <div>${amt}</div>
            <div><a class="btn btn-sm btn-primary" href="${link}"><i class="bi bi-arrow-up-right"></i> Open</a></div>
        </div>`;
    }).join('');
};
