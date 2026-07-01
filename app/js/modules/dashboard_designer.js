/**
 * Dashboard Designer — drag-to-reorder widget layout editor.
 *
 * Uses native HTML5 drag-and-drop (no Sortable.js dependency); keeps the
 * footprint zero-deps. Persists per-user via dashboard_widgets handler.
 *
 * Permission: 'dashboard'.
 */

App.dashboardDesignerState = {
    layout    : [],
    catalog   : [],
    sizes     : ['col-12','col-md-6','col-md-4','col-md-3'],
    dragIndex : null,
};

App.WIDGET_LABELS = {
    kpi_collections   : 'KPI · Collections',
    kpi_arrears       : 'KPI · Arrears',
    kpi_occupancy     : 'KPI · Occupancy',
    kpi_open_concerns : 'KPI · Open Concerns',
    recent_payments   : 'Recent Payments',
    recent_expenses   : 'Recent Expenses',
    pending_approvals : 'Pending Approvals',
    maintenance_open  : 'Open Maintenance',
    gate_today        : 'Gate Activity (Today)',
    announcements_pinned : 'Pinned Announcements',
    overdue_summary   : 'Overdue Summary',
    cashflow_chart    : 'Cashflow Chart',
    budget_vs_actual  : 'Budget vs Actual',
};

App.renderDashboardDesignerPage = async function (container) {
    if (!this.hasAccess('dashboard')) {
        return this.renderAccessDenied(container);
    }
    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-2">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-grid-3x3-gap-fill me-2"></i>Dashboard Designer</h1>
                <small class="text-muted">Drag tiles to reorder. Saved per user.</small>
            </div>
            <div>
                <button class="btn btn-sm btn-outline-secondary me-2" id="dd-reset"><i class="bi bi-arrow-counterclockwise"></i> Reset</button>
                <button class="btn btn-sm btn-primary" id="dd-save"><i class="bi bi-save"></i> Save Layout</button>
            </div>
        </div>
        <div class="row">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-header bg-light"><strong>Available Widgets</strong></div>
                    <div class="card-body" id="dd-catalog"><div class="text-muted">Loading…</div></div>
                </div>
            </div>
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header bg-light"><strong>Your Layout</strong> <small class="text-muted ms-2">drag to reorder</small></div>
                    <div class="card-body" id="dd-layout" style="min-height:300px"></div>
                </div>
            </div>
        </div>`;

    document.getElementById('dd-save').addEventListener('click', () => App._ddSaveLayout());
    document.getElementById('dd-reset').addEventListener('click', () => App._ddResetLayout());

    await App._ddLoad();
};

App._ddLoad = async function () {
    const [cat, lay] = await Promise.all([
        App.api('list_dashboard_widgets', {}, 'GET', false),
        App.api('get_dashboard_layout',   {}, 'GET', false),
    ]);
    App.dashboardDesignerState.catalog = (cat && cat.data && cat.data.widgets) || [];
    App.dashboardDesignerState.sizes   = (cat && cat.data && cat.data.sizes) || App.dashboardDesignerState.sizes;
    App.dashboardDesignerState.layout  = (lay && lay.data && lay.data.layout) || [];
    App._ddRenderCatalog();
    App._ddRenderLayout();
};

App._ddRenderCatalog = function () {
    const used = new Set(App.dashboardDesignerState.layout.map(w => w.key));
    const el = document.getElementById('dd-catalog');
    el.innerHTML = App.dashboardDesignerState.catalog.map(k => {
        const label = App.WIDGET_LABELS[k] || k;
        const isUsed = used.has(k);
        return `<div class="d-flex align-items-center mb-1 p-2 border rounded ${isUsed ? 'bg-light text-muted' : ''}">
            <span class="flex-grow-1">${App.sanitizeHTML(label)}</span>
            <button class="btn btn-sm ${isUsed ? 'btn-outline-secondary' : 'btn-outline-primary'}" data-add="${App.sanitizeHTML(k)}" ${isUsed ? 'disabled' : ''}>
                <i class="bi bi-${isUsed ? 'check' : 'plus'}-lg"></i>
            </button>
        </div>`;
    }).join('') || '<div class="text-muted">No widgets available.</div>';
    el.querySelectorAll('button[data-add]').forEach(b => {
        b.addEventListener('click', () => App._ddAddWidget(b.dataset.add));
    });
};

App._ddRenderLayout = function () {
    const el = document.getElementById('dd-layout');
    if (!App.dashboardDesignerState.layout.length) {
        el.innerHTML = '<div class="text-center text-muted py-5">Add widgets from the left panel to begin.</div>';
        return;
    }
    el.innerHTML = '<div class="row g-2">' + App.dashboardDesignerState.layout.map((w, i) => {
        const label = App.WIDGET_LABELS[w.key] || w.key;
        const sizeOpts = App.dashboardDesignerState.sizes.map(s =>
            `<option value="${s}" ${s === w.size ? 'selected' : ''}>${s}</option>`).join('');
        return `<div class="${App.sanitizeHTML(w.size)}" draggable="true" data-idx="${i}">
            <div class="border rounded p-2 bg-white h-100 dd-tile">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <strong class="text-truncate">${App.sanitizeHTML(label)}</strong>
                    <button class="btn btn-sm btn-link text-danger p-0" data-remove="${i}" title="Remove">
                        <i class="bi bi-x-lg"></i>
                    </button>
                </div>
                <select class="form-select form-select-sm" data-resize="${i}">${sizeOpts}</select>
            </div>
        </div>`;
    }).join('') + '</div>';

    el.querySelectorAll('[data-idx]').forEach(tile => {
        tile.addEventListener('dragstart', (e) => {
            App.dashboardDesignerState.dragIndex = parseInt(tile.dataset.idx, 10);
            e.dataTransfer.effectAllowed = 'move';
        });
        tile.addEventListener('dragover', (e) => { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; });
        tile.addEventListener('drop', (e) => {
            e.preventDefault();
            const from = App.dashboardDesignerState.dragIndex;
            const to   = parseInt(tile.dataset.idx, 10);
            if (from === null || from === to) return;
            const arr  = App.dashboardDesignerState.layout;
            const [moved] = arr.splice(from, 1);
            arr.splice(to, 0, moved);
            App.dashboardDesignerState.dragIndex = null;
            App._ddRenderLayout();
        });
    });
    el.querySelectorAll('button[data-remove]').forEach(b => {
        b.addEventListener('click', () => {
            App.dashboardDesignerState.layout.splice(parseInt(b.dataset.remove, 10), 1);
            App._ddRenderLayout();
            App._ddRenderCatalog();
        });
    });
    el.querySelectorAll('select[data-resize]').forEach(sel => {
        sel.addEventListener('change', () => {
            App.dashboardDesignerState.layout[parseInt(sel.dataset.resize, 10)].size = sel.value;
        });
    });
};

App._ddAddWidget = function (key) {
    if (App.dashboardDesignerState.layout.length >= 24) {
        App.notify.error('Layout is full (max 24 widgets).'); return;
    }
    if (App.dashboardDesignerState.layout.some(w => w.key === key)) return;
    App.dashboardDesignerState.layout.push({ key, size: 'col-md-6' });
    App._ddRenderLayout();
    App._ddRenderCatalog();
};

App._ddSaveLayout = async function () {
    const res = await App.api('save_dashboard_layout', { layout: App.dashboardDesignerState.layout }, 'POST', false);
    if (res && res.status === 'success') {
        App.notify.success('Layout saved.');
    } else if (res) {
        App.notify.error(res.message || 'Save failed.');
    }
};

App._ddResetLayout = async function () {
    const ok = await App.notify.confirm('Reset to default layout?');
    if (!ok) return;
    const res = await App.api('reset_dashboard_layout', {}, 'POST', false);
    if (res && res.status === 'success') {
        App.notify.success('Layout reset.');
        App.dashboardDesignerState.layout = [];
        App._ddRenderLayout();
        App._ddRenderCatalog();
    }
};
