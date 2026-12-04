/**
 * Workflow Builder — visual list + step editor for the opt-in engine.
 *
 * Scope: admin can define workflows + steps and inspect running instances.
 * Per-module integration of existing approval flows (discount, permit,
 * gate pass) is a follow-up — see the Architectural Debt Flag.
 *
 * Permission: 'workflow_engine' (read), 'workflow_engine_edit' (write).
 */

App.workflowBuilderState = {
    workflows : [],
    selected  : null,
    editing   : null, // {workflow, steps[]}
    instances : [],
    tab       : 'list',
};

App.WORKFLOW_ENTITIES = ['discount_application', 'construction_permit', 'gate_pass', 'expense', 'custom'];
App.WORKFLOW_ACTIONS  = ['approve', 'review', 'sign', 'verify', 'inspect'];
App.WORKFLOW_ROLES    = ['superadmin', 'admin', 'auditor', 'cashier', 'staff'];

App.renderWorkflowBuilderPage = async function (container) {
    if (!this.hasAccess('workflow_engine')) {
        return this.renderAccessDenied(container);
    }
    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-2">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-diagram-3 me-2"></i>Workflow Builder</h1>
                <small class="text-muted">Configure step-based approval flows. Opt-in: existing modules continue using their hardcoded flows until refactored.</small>
            </div>
            <div>
                <button class="btn btn-sm btn-primary" id="wf-new"><i class="bi bi-plus-lg"></i> New Workflow</button>
            </div>
        </div>
        <ul class="nav nav-tabs mb-3">
            <li class="nav-item"><a class="nav-link active" data-tab="list" href="#">Workflows</a></li>
            <li class="nav-item"><a class="nav-link" data-tab="instances" href="#">Running Instances</a></li>
        </ul>
        <div id="wf-body"></div>`;

    document.getElementById('wf-new').addEventListener('click', () => App._wfStartNew());
    container.querySelectorAll('a[data-tab]').forEach(a => {
        a.addEventListener('click', (e) => {
            e.preventDefault();
            container.querySelectorAll('a[data-tab]').forEach(x => x.classList.toggle('active', x === a));
            App.workflowBuilderState.tab = a.dataset.tab;
            App._wfRender();
        });
    });
    await App._wfLoad();
};

App._wfLoad = async function () {
    const [wfRes, inRes] = await Promise.all([
        App.api('list_workflows', {}, 'GET', false),
        App.api('list_workflow_instances', {}, 'GET', false),
    ]);
    App.workflowBuilderState.workflows = (wfRes && wfRes.data) || [];
    App.workflowBuilderState.instances = (inRes && inRes.data) || [];
    App._wfRender();
};

App._wfRender = function () {
    const body = document.getElementById('wf-body');
    if (!body) return;
    if (App.workflowBuilderState.editing) { App._wfRenderEditor(body); return; }
    if (App.workflowBuilderState.tab === 'instances') { App._wfRenderInstances(body); return; }
    App._wfRenderList(body);
};

App._wfRenderList = function (body) {
    const wfs = App.workflowBuilderState.workflows;
    if (!wfs.length) {
        body.innerHTML = '<div class="text-center text-muted py-5">No workflows defined yet.</div>';
        return;
    }
    body.innerHTML = `<table class="table table-hover">
        <thead><tr><th>Name</th><th>Entity</th><th>Steps</th><th>Open</th><th>Active</th><th></th></tr></thead>
        <tbody>${wfs.map(w => `<tr>
            <td><strong>${App.sanitizeHTML(w.name)}</strong></td>
            <td><code>${App.sanitizeHTML(w.entity_type)}</code></td>
            <td>${w.step_count}</td>
            <td>${w.open_instances}</td>
            <td>${w.is_active == 1 ? '<span class="badge bg-success">on</span>' : '<span class="badge bg-secondary">off</span>'}</td>
            <td class="text-end">
                <button class="btn btn-sm btn-outline-primary" data-edit="${w.id}" aria-label="Edit workflow" title="Edit workflow"><i class="bi bi-pencil"></i></button>
                <button class="btn btn-sm btn-outline-danger" data-del="${w.id}" aria-label="Delete workflow" title="Delete workflow"><i class="bi bi-trash"></i></button>
            </td></tr>`).join('')}</tbody></table>`;
    body.querySelectorAll('button[data-edit]').forEach(b => b.addEventListener('click', () => App._wfStartEdit(parseInt(b.dataset.edit, 10))));
    body.querySelectorAll('button[data-del]').forEach(b => b.addEventListener('click', () => App._wfDelete(parseInt(b.dataset.del, 10))));
};

App._wfRenderInstances = function (body) {
    const ins = App.workflowBuilderState.instances;
    if (!ins.length) {
        body.innerHTML = '<div class="text-center text-muted py-5">No running instances.</div>';
        return;
    }
    body.innerHTML = `<table class="table table-sm">
        <thead><tr><th>#</th><th>Workflow</th><th>Entity</th><th>Step</th><th>Status</th><th>Started</th><th></th></tr></thead>
        <tbody>${ins.map(i => `<tr>
            <td>#${i.id}</td>
            <td>${App.sanitizeHTML(i.workflow_name)}</td>
            <td><code>${App.sanitizeHTML(i.entity_type)}/${i.entity_id}</code></td>
            <td>${App.sanitizeHTML(i.current_step_name || '—')}</td>
            <td><span class="badge bg-${i.status === 'approved' ? 'success' : i.status === 'rejected' ? 'danger' : 'primary'}">${App.sanitizeHTML(i.status)}</span></td>
            <td><small>${App.sanitizeHTML(i.started_at)}</small></td>
            <td class="text-end">
                ${['pending','in_progress'].includes(i.status) ? `
                    <button class="btn btn-sm btn-success" data-adv="${i.id}"><i class="bi bi-check-lg"></i> Advance</button>
                    <button class="btn btn-sm btn-outline-danger" data-rej="${i.id}"><i class="bi bi-x-lg"></i> Reject</button>
                ` : ''}
            </td></tr>`).join('')}</tbody></table>`;
    body.querySelectorAll('button[data-adv]').forEach(b => b.addEventListener('click', () => App._wfAct(parseInt(b.dataset.adv, 10), 'advance_workflow')));
    body.querySelectorAll('button[data-rej]').forEach(b => b.addEventListener('click', () => App._wfAct(parseInt(b.dataset.rej, 10), 'reject_workflow')));
};

App._wfStartNew = function () {
    App.workflowBuilderState.editing = {
        workflow: { id: 0, name: '', entity_type: 'discount_application', description: '', is_active: 1 },
        steps: [{ name: 'Initial Review', action_required: 'review', allowed_roles: ['admin'], is_terminal: 0 }],
    };
    App._wfRender();
};

App._wfStartEdit = async function (id) {
    const res = await App.api('get_workflow', { id }, 'GET', false);
    if (!res || res.status !== 'success') { App.notify.error(res?.message || 'Load failed.'); return; }
    App.workflowBuilderState.editing = {
        workflow: res.data.workflow,
        steps: (res.data.steps || []).map(s => ({
            name: s.name,
            action_required: s.action_required,
            allowed_roles: JSON.parse(s.allowed_roles_json || '[]'),
            is_terminal: parseInt(s.is_terminal, 10) || 0,
        })),
    };
    App._wfRender();
};

App._wfRenderEditor = function (body) {
    const e = App.workflowBuilderState.editing;
    body.innerHTML = `
        <div class="card">
            <div class="card-body">
                <div class="row g-2 mb-3">
                    <div class="col-md-6"><label class="form-label">Name</label><input class="form-control" id="wf-name" value="${App.sanitizeHTML(e.workflow.name)}"></div>
                    <div class="col-md-3"><label class="form-label">Entity Type</label><select class="form-select" id="wf-entity">
                        ${App.WORKFLOW_ENTITIES.map(x => `<option value="${x}" ${x === e.workflow.entity_type ? 'selected' : ''}>${x}</option>`).join('')}
                    </select></div>
                    <div class="col-md-3"><label class="form-label">Active</label><select class="form-select" id="wf-active">
                        <option value="1" ${e.workflow.is_active == 1 ? 'selected' : ''}>Active</option>
                        <option value="0" ${e.workflow.is_active == 0 ? 'selected' : ''}>Inactive</option>
                    </select></div>
                    <div class="col-12"><label class="form-label">Description</label><input class="form-control" id="wf-desc" value="${App.sanitizeHTML(e.workflow.description || '')}"></div>
                </div>
                <h5>Steps</h5>
                <div id="wf-steps"></div>
                <button class="btn btn-sm btn-outline-secondary mt-2" id="wf-add-step"><i class="bi bi-plus"></i> Add Step</button>
                <hr>
                <button class="btn btn-secondary" id="wf-cancel">Cancel</button>
                <button class="btn btn-primary" id="wf-save"><i class="bi bi-save"></i> Save Workflow</button>
            </div>
        </div>`;
    App._wfRenderSteps();
    document.getElementById('wf-add-step').addEventListener('click', () => {
        e.steps.push({ name: 'New Step', action_required: 'approve', allowed_roles: ['admin'], is_terminal: 0 });
        App._wfRenderSteps();
    });
    document.getElementById('wf-cancel').addEventListener('click', () => { App.workflowBuilderState.editing = null; App._wfRender(); });
    document.getElementById('wf-save').addEventListener('click', () => App._wfSave());
};

App._wfRenderSteps = function () {
    const e = App.workflowBuilderState.editing;
    const wrap = document.getElementById('wf-steps');
    wrap.innerHTML = e.steps.map((s, i) => `
        <div class="row g-2 mb-2 align-items-end border rounded p-2">
            <div class="col-auto"><strong>${i + 1}.</strong></div>
            <div class="col-md-3"><label class="form-label small">Name</label><input class="form-control form-control-sm" data-step="${i}" data-field="name" value="${App.sanitizeHTML(s.name)}"></div>
            <div class="col-md-2"><label class="form-label small">Action</label><select class="form-select form-select-sm" data-step="${i}" data-field="action_required">
                ${App.WORKFLOW_ACTIONS.map(a => `<option value="${a}" ${a === s.action_required ? 'selected' : ''}>${a}</option>`).join('')}
            </select></div>
            <div class="col-md-4"><label class="form-label small">Allowed Roles</label>
                <div>${App.WORKFLOW_ROLES.map(r => `
                    <label class="me-2 small"><input type="checkbox" data-step="${i}" data-role="${r}" ${s.allowed_roles.includes(r) ? 'checked' : ''}> ${r}</label>
                `).join('')}</div>
            </div>
            <div class="col-md-1 text-end"><button class="btn btn-sm btn-outline-danger" data-rmstep="${i}" aria-label="Remove step" title="Remove step"><i class="bi bi-trash"></i></button></div>
        </div>`).join('');

    wrap.querySelectorAll('input[data-field], select[data-field]').forEach(el => {
        el.addEventListener('input', () => {
            e.steps[parseInt(el.dataset.step, 10)][el.dataset.field] = el.value;
        });
    });
    wrap.querySelectorAll('input[data-role]').forEach(cb => {
        cb.addEventListener('change', () => {
            const i = parseInt(cb.dataset.step, 10);
            const r = cb.dataset.role;
            const set = new Set(e.steps[i].allowed_roles);
            if (cb.checked) set.add(r); else set.delete(r);
            e.steps[i].allowed_roles = Array.from(set);
        });
    });
    wrap.querySelectorAll('button[data-rmstep]').forEach(b => {
        b.addEventListener('click', () => {
            e.steps.splice(parseInt(b.dataset.rmstep, 10), 1);
            App._wfRenderSteps();
        });
    });
};

App._wfSave = async function () {
    const e = App.workflowBuilderState.editing;
    e.workflow.name = document.getElementById('wf-name').value.trim();
    e.workflow.entity_type = document.getElementById('wf-entity').value;
    e.workflow.is_active = parseInt(document.getElementById('wf-active').value, 10);
    e.workflow.description = document.getElementById('wf-desc').value.trim();

    const payload = {
        id: e.workflow.id || 0,
        name: e.workflow.name,
        entity_type: e.workflow.entity_type,
        description: e.workflow.description,
        is_active: e.workflow.is_active,
        steps: e.steps,
    };
    const res = await App.api('save_workflow', payload, 'POST', false);
    if (res && res.status === 'success') {
        App.notify.success('Workflow saved.');
        App.workflowBuilderState.editing = null;
        await App._wfLoad();
    } else if (res) {
        App.notify.error(res.message || 'Save failed.');
    }
};

App._wfDelete = async function (id) {
    const ok = await App.notify.confirm('Delete this workflow? Open instances must be closed first.');
    if (!ok) return;
    const res = await App.api('delete_workflow', { id }, 'POST', false);
    if (res && res.status === 'success') { App.notify.success('Deleted.'); await App._wfLoad(); }
    else if (res) { App.notify.error(res.message || 'Delete failed.'); }
};

App._wfAct = async function (instanceId, action) {
    const notes = await App.notify.prompt('Notes (optional):', { title: action === 'advance_workflow' ? 'Advance' : 'Reject' });
    if (notes === null) return;
    const res = await App.api(action, { instance_id: instanceId, notes }, 'POST', false);
    if (res && res.status === 'success') { App.notify.success(res.message || 'Done.'); await App._wfLoad(); }
    else if (res) { App.notify.error(res.message || 'Action failed.'); }
};
