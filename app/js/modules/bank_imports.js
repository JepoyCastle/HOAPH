/**
 * Bank Reconciliation — 3-pane reconcile UI.
 * Left: imports list. Center: lines for selected import. Right: candidates / actions.
 *
 * Permission gate: 'bank_reconciliation' (server-enforced too).
 */

App.bankImportsState = {
    imports        : [],
    selectedImport : null,
    detail         : null,
    selectedLineId : null,
    statusFilter   : 'all',
    loading        : false,
};

App._bankImportsInjectStyle = function () {
    if (document.getElementById('bank-imports-style')) return;
    const s = document.createElement('style');
    s.id = 'bank-imports-style';
    s.textContent = `
        .bk-shell { display:grid; grid-template-columns: 280px 1fr 320px; gap:.6rem; height:calc(100vh - 160px); }
        .bk-pane { background:#fff; border:1px solid var(--bs-border-color,#dee2e6); border-radius:.5rem; overflow:auto; padding:.5rem; }
        .bk-pane h3 { font-size:.85rem; text-transform:uppercase; color:#6c757d; margin:.25rem .25rem .5rem; letter-spacing:.05em; }
        .bk-import-row, .bk-line-row { padding:.5rem .6rem; border-bottom:1px solid #f0f0f0; cursor:pointer; }
        .bk-import-row:hover, .bk-line-row:hover { background:#f8f9fa; }
        .bk-import-row.active, .bk-line-row.active { background:#e7f1ff; border-left:3px solid #0d6efd; }
        .bk-tag { font-size:.65rem; padding:.1rem .4rem; border-radius:1rem; text-transform:uppercase; letter-spacing:.04em; }
        .bk-tag-unmatched { background:#f8d7da; color:#842029; }
        .bk-tag-suggested { background:#fff3cd; color:#664d03; }
        .bk-tag-ambiguous { background:#cfe2ff; color:#084298; }
        .bk-tag-matched   { background:#d1f7d6; color:#0f5132; }
        .bk-tag-ignored   { background:#e9ecef; color:#495057; }
        .bk-tag-reversed  { background:#f8d7da; color:#842029; }
        .bk-amount { font-variant-numeric:tabular-nums; font-weight:600; }
        .bk-empty { padding:2rem .5rem; text-align:center; color:#6c757d; }
        .bk-filter { display:flex; gap:.25rem; flex-wrap:wrap; margin-bottom:.5rem; }
        .bk-filter button { font-size:.7rem; padding:.15rem .5rem; }
        @media (max-width:1100px) { .bk-shell { grid-template-columns: 1fr; height:auto; } }
    `;
    document.head.appendChild(s);
};

App.renderBankImportsPage = async function (container) {
    if (!this.hasAccess('bank_reconciliation')) {
        return this.renderAccessDenied(container);
    }
    App._bankImportsInjectStyle();
    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-2">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-bank2 me-2"></i>Bank Reconciliation</h1>
                <small class="text-muted">Upload bank CSVs and reconcile against payments.</small>
            </div>
            <div class="d-flex gap-2">
                <input type="file" id="bk-file" accept=".csv" class="form-control form-control-sm" style="max-width:240px">
                <input type="text" id="bk-label" class="form-control form-control-sm" placeholder="Bank label (e.g. BPI Main)" style="max-width:200px">
                <button class="btn btn-sm btn-primary" id="bk-upload"><i class="bi bi-cloud-upload"></i> Upload</button>
                <button class="btn btn-sm btn-outline-secondary" id="bk-refresh" aria-label="Refresh" title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
        </div>
        <div class="bk-shell">
            <div class="bk-pane" id="bk-imports"><h3>Imports</h3><div id="bk-imports-list" class="bk-empty">Loading…</div></div>
            <div class="bk-pane" id="bk-lines"><h3>Lines</h3><div id="bk-lines-body" class="bk-empty">Select an import.</div></div>
            <div class="bk-pane" id="bk-detail"><h3>Match</h3><div id="bk-detail-body" class="bk-empty">Select a line.</div></div>
        </div>`;

    document.getElementById('bk-refresh').addEventListener('click', () => App._bankImportsLoad());
    document.getElementById('bk-upload').addEventListener('click', () => App._bankImportsUpload());

    await App._bankImportsLoad();
};

App._bankImportsUpload = async function () {
    const fileEl  = document.getElementById('bk-file');
    const labelEl = document.getElementById('bk-label');
    const file = fileEl.files && fileEl.files[0];
    const label = labelEl.value.trim();
    if (!file)  { App.notify.error('Pick a CSV file first.');  return; }
    if (!label) { App.notify.error('Enter a bank label.');     return; }

    const fd = new FormData();
    fd.append('file', file);
    fd.append('bank_label', label);

    try {
        const res = await fetch(this.apiBaseUrl + '?action=upload_bank_csv', {
            method: 'POST',
            credentials: 'include',
            headers: { 'X-CSRF-Token': this.csrfToken || '' },
            body: fd,
        });
        const json = await res.json();
        if (json.status !== 'success') {
            App.notify.error(json.message || 'Upload failed.');
            return;
        }
        App.notify.success(json.message);
        fileEl.value = ''; labelEl.value = '';
        await App._bankImportsLoad();
        if (json.data && json.data.id) {
            await App._bankImportsSelect(json.data.id);
        }
    } catch (e) {
        App.notify.error('Upload error: ' + (e.message || e));
    }
};

App._bankImportsLoad = async function () {
    const list = document.getElementById('bk-imports-list');
    if (!list) return;
    try {
        const res = await App.api('list_bank_imports', {}, 'GET', false);
        if (res.status !== 'success') {
            list.innerHTML = `<div class="text-danger">${App.sanitizeHTML(res.message || 'Failed.')}</div>`;
            return;
        }
        App.bankImportsState.imports = res.data || [];
        if (!App.bankImportsState.imports.length) {
            list.innerHTML = '<div class="bk-empty">No imports yet.</div>';
            return;
        }
        list.innerHTML = App.bankImportsState.imports.map(i => `
            <div class="bk-import-row" data-id="${i.id}">
                <div class="d-flex justify-content-between">
                    <strong>${App.sanitizeHTML(i.bank_label)}</strong>
                    <small class="text-muted">${App.sanitizeHTML(i.uploaded_at || '')}</small>
                </div>
                <div class="small text-muted">${App.sanitizeHTML(i.file_name)}</div>
                <div class="small">
                    <span class="bk-tag bk-tag-${i.matched_count >= i.line_count ? 'matched' : 'suggested'}">
                        ${i.matched_count}/${i.line_count} matched
                    </span>
                    <span class="text-muted ms-1">PHP ${App.sanitizeHTML(i.total_credit || '0.00')}</span>
                </div>
            </div>`).join('');
        list.querySelectorAll('.bk-import-row').forEach(row => {
            row.addEventListener('click', () => App._bankImportsSelect(parseInt(row.dataset.id, 10)));
        });
    } catch (e) {
        list.innerHTML = `<div class="text-danger">Error: ${App.sanitizeHTML(e.message || e)}</div>`;
    }
};

App._bankImportsSelect = async function (importId) {
    App.bankImportsState.selectedImport = importId;
    App.bankImportsState.selectedLineId = null;
    document.querySelectorAll('.bk-import-row').forEach(r => {
        r.classList.toggle('active', parseInt(r.dataset.id, 10) === importId);
    });
    const body = document.getElementById('bk-lines-body');
    body.innerHTML = '<div class="bk-empty"><div class="spinner-border spinner-border-sm"></div></div>';
    try {
        const res = await App.api('get_bank_import', { id: importId }, 'GET', false);
        if (res.status !== 'success') {
            body.innerHTML = `<div class="text-danger">${App.sanitizeHTML(res.message)}</div>`;
            return;
        }
        App.bankImportsState.detail = res.data;
        App._bankImportsRenderLines();
    } catch (e) {
        body.innerHTML = `<div class="text-danger">${App.sanitizeHTML(e.message || e)}</div>`;
    }
};

App._bankImportsRenderLines = function () {
    const d = App.bankImportsState.detail;
    if (!d) return;
    const body = document.getElementById('bk-lines-body');
    const filter = App.bankImportsState.statusFilter;
    const lines = (d.lines || []).filter(l => filter === 'all' || l.match_status === filter);
    const counts = { all: d.lines.length };
    d.lines.forEach(l => { counts[l.match_status] = (counts[l.match_status] || 0) + 1; });

    const filterBtns = ['all', 'unmatched', 'suggested', 'ambiguous', 'matched', 'ignored'].map(s => `
        <button class="btn btn-sm ${filter === s ? 'btn-primary' : 'btn-outline-secondary'}" data-filter="${s}">
            ${s} (${counts[s] || 0})
        </button>`).join('');

    body.innerHTML = `
        <div class="bk-filter">${filterBtns}</div>
        ${lines.length ? lines.map(l => `
            <div class="bk-line-row ${App.bankImportsState.selectedLineId === l.id ? 'active' : ''}" data-id="${l.id}">
                <div class="d-flex justify-content-between">
                    <span><span class="bk-tag bk-tag-${App.sanitizeHTML(l.match_status)}">${App.sanitizeHTML(l.match_status)}</span>
                        <span class="ms-1 small">${App.sanitizeHTML(l.txn_date)}</span></span>
                    <span class="bk-amount">${l.direction === 'credit' ? '+' : '-'}${App.sanitizeHTML(l.amount)}</span>
                </div>
                <div class="small text-muted text-truncate">${App.sanitizeHTML(l.description)}</div>
            </div>`).join('') : '<div class="bk-empty">No lines for this filter.</div>'}`;

    body.querySelectorAll('button[data-filter]').forEach(b => {
        b.addEventListener('click', () => {
            App.bankImportsState.statusFilter = b.dataset.filter;
            App._bankImportsRenderLines();
        });
    });
    body.querySelectorAll('.bk-line-row').forEach(row => {
        row.addEventListener('click', () => App._bankImportsSelectLine(parseInt(row.dataset.id, 10)));
    });
};

App._bankImportsSelectLine = function (lineId) {
    App.bankImportsState.selectedLineId = lineId;
    App._bankImportsRenderLines();

    const d = App.bankImportsState.detail;
    const line = d.lines.find(l => l.id === lineId);
    const detailBody = document.getElementById('bk-detail-body');
    if (!line) { detailBody.innerHTML = '<div class="bk-empty">Line not found.</div>'; return; }

    const candIds = line.candidate_ids ? (JSON.parse(line.candidate_ids) || []) : [];
    const cands   = candIds.map(id => d.candidates[id]).filter(Boolean);
    const isMatched = line.match_status === 'matched';

    detailBody.innerHTML = `
        <div class="mb-2"><strong>${App.sanitizeHTML(line.txn_date)}</strong> · ${line.direction === 'credit' ? '+' : '-'}${App.sanitizeHTML(line.amount)}</div>
        <div class="small text-muted mb-3">${App.sanitizeHTML(line.description)}</div>
        ${isMatched ? `
            <div class="alert alert-success small">
                Matched to payment #${line.matched_payment_id} (OR ${App.sanitizeHTML(line.or_number || '')})
            </div>
            <button class="btn btn-sm btn-outline-danger w-100" data-act="reverse"><i class="bi bi-arrow-counterclockwise"></i> Reverse Match</button>
        ` : `
            <div class="small text-muted mb-1">Candidates (${cands.length}):</div>
            ${cands.length ? cands.map(c => `
                <div class="border rounded p-2 mb-2 small">
                    <div class="d-flex justify-content-between">
                        <strong>OR #${App.sanitizeHTML(c.or_number || c.id)}</strong>
                        <span class="bk-amount">${App.sanitizeHTML(c.amount)}</span>
                    </div>
                    <div class="text-muted">${App.sanitizeHTML(c.payment_date)} · ${App.sanitizeHTML(c.payer_name || '')}</div>
                    <button class="btn btn-sm btn-success w-100 mt-1" data-act="confirm" data-pid="${c.id}">
                        <i class="bi bi-check-circle"></i> Confirm Match
                    </button>
                </div>`).join('') : '<div class="bk-empty">No candidates within ±3 days.</div>'}
            <button class="btn btn-sm btn-outline-secondary w-100 mt-2" data-act="ignore"><i class="bi bi-eye-slash"></i> Mark as Ignored</button>
        `}`;

    detailBody.querySelectorAll('button[data-act]').forEach(b => {
        b.addEventListener('click', () => App._bankImportsAction(line.id, b.dataset.act, parseInt(b.dataset.pid || '0', 10)));
    });
};

App._bankImportsAction = async function (lineId, act, paymentId) {
    let action = '';
    let payload = { line_id: lineId };
    if (act === 'confirm') { action = 'confirm_bank_match'; payload.payment_id = paymentId; }
    else if (act === 'ignore') {
        const note = await App.notify.prompt('Reason for ignoring (optional):', { title: 'Ignore Line' });
        if (note === null) return;
        action = 'ignore_bank_line'; payload.note = note;
    }
    else if (act === 'reverse') {
        const ok = await App.notify.confirm('Reverse this match?');
        if (!ok) return;
        action = 'reverse_bank_match';
    } else { return; }

    try {
        const res = await App.api(action, payload, 'POST', false);
        if (res.status !== 'success') { App.notify.error(res.message || 'Failed.'); return; }
        App.notify.success(res.message || 'Done.');
        await App._bankImportsSelect(App.bankImportsState.selectedImport);
    } catch (e) { App.notify.error('Error: ' + (e.message || e)); }
};
