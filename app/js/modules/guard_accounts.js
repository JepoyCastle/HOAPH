// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Guard Accounts page.
 */
App.renderGuardAccountsPage = async function (container) {
                if (!this.isModuleEnabled('guard_accounts')) return this.renderModuleDisabled(container, 'guard_accounts');
                if (!this.hasAccess('guard_accounts')) return this.renderAccessDenied(container);
                const res = await this.api('get_guard_accounts', {}, 'GET');
                if (!res) return;
                const accounts = res.data || [];
                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0"><i class="bi bi-shield-lock me-2"></i>Guard Accounts</h1>
                        ${this.hasAccess('guard_accounts_edit') ? '<button class="btn btn-primary btn-sm" id="add-guard-btn"><i class="bi bi-plus-circle me-1"></i>Add Guard</button>' : ''}
                    </div>
                    <ul class="nav nav-tabs mb-3">
                        <li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#guard-acct-tab">Accounts</a></li>
                        <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#guard-vehicle-tab">Vehicle Log</a></li>
                        <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#guard-visitor-tab">Visitors</a></li>
                        <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#guard-incident-tab">Incidents</a></li>
                    </ul>
                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="guard-acct-tab">
                            <div class="card"><div class="card-body p-0">
                                <table class="table table-hover mb-0">
                                    <thead class="table-light"><tr>
                                        <th>Username</th><th>Full Name</th><th>Status</th><th>Last Active</th>
                                        ${this.hasAccess('guard_accounts_edit') ? '<th>Actions</th>' : ''}
                                    </tr></thead>
                                    <tbody>
                                        ${accounts.length === 0 ? '<tr><td colspan="5" class="text-center text-muted py-4">No guard accounts found.</td></tr>' :
                                        accounts.map(g => `<tr>
                                            <td>${this.sanitizeHTML(g.username)}</td>
                                            <td>${this.sanitizeHTML(g.full_name||g.username)}</td>
                                            <td><span class="badge bg-${g.is_online?'success':'secondary'}">${g.is_online?'Online':'Offline'}</span></td>
                                            <td>${g.last_active ? g.last_active.substring(0,16).replace('T',' ') : 'Never'}</td>
                                            ${this.hasAccess('guard_accounts_edit') ? `<td>
                                                <button class="btn btn-sm btn-outline-warning reset-guard-btn" data-id="${g.uuid}" title="Reset Password"><i class="bi bi-key"></i></button>
                                                ${this.hasAccess('guard_accounts_delete') ? `<button class="btn btn-sm btn-outline-danger ms-1 del-guard-btn" aria-label="Delete guard account" title="Delete guard account" data-id="${g.uuid}"><i class="bi bi-trash"></i></button>` : ''}
                                            </td>` : ''}
                                        </tr>`).join('')}
                                    </tbody>
                                </table>
                            </div></div>
                        </div>
                        <div class="tab-pane fade" id="guard-vehicle-tab"><div id="guard-vehicle-content" class="py-4 text-center text-muted"><i class="bi bi-hourglass-split me-1"></i>Click tab to load…</div></div>
                        <div class="tab-pane fade" id="guard-visitor-tab"><div id="guard-visitor-content" class="py-4 text-center text-muted"><i class="bi bi-hourglass-split me-1"></i>Click tab to load…</div></div>
                        <div class="tab-pane fade" id="guard-incident-tab"><div id="guard-incident-content" class="py-4 text-center text-muted"><i class="bi bi-hourglass-split me-1"></i>Click tab to load…</div></div>
                    </div>
                    <div id="modal-container"></div>`;

                document.getElementById('add-guard-btn')?.addEventListener('click', () => {
                    document.getElementById('modal-container').innerHTML = `
                        <div class="modal fade" id="guard-modal" tabindex="-1"><div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header"><h5 class="modal-title">Add Guard Account</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                                <form id="guard-form">
                                    <div class="modal-body">
                                        <div class="mb-3"><label class="form-label">Username</label><input type="text" class="form-control" name="username" required autocomplete="off"></div>
                                        <div class="mb-3"><label class="form-label">Full Name</label><input type="text" class="form-control" name="full_name" required></div>
                                        <div class="mb-3"><label class="form-label">Password</label><input type="password" class="form-control" name="password" required minlength="6" autocomplete="new-password"></div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-primary">Create Guard</button>
                                    </div>
                                </form>
                            </div>
                        </div></div>`;
                    new bootstrap.Modal(document.getElementById('guard-modal')).show();
                    document.getElementById('guard-form').addEventListener('submit', async e => {
                        e.preventDefault();
                        const payload = Object.fromEntries(new FormData(e.target).entries());
                        const result = await this.api('save_guard_account', payload, 'POST');
                        if (result) { this.hideModalAndRefresh('guard-modal', result.message, null); this.renderGuardAccountsPage(container); }
                    });
                });

                container.querySelectorAll('.reset-guard-btn').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const id = btn.dataset.id;
                        document.getElementById('modal-container').innerHTML = `
                            <div class="modal fade" id="guard-pw-modal" tabindex="-1"><div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header"><h5 class="modal-title">Reset Guard Password</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                                    <form id="guard-pw-form">
                                        <input type="hidden" name="uuid" value="${id}">
                                        <input type="hidden" name="_reset_only" value="1">
                                        <div class="modal-body">
                                            <div class="mb-3"><label class="form-label">New Password</label><input type="password" class="form-control" name="password" required minlength="6" autocomplete="new-password"></div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-warning">Reset</button>
                                        </div>
                                    </form>
                                </div>
                            </div></div>`;
                        new bootstrap.Modal(document.getElementById('guard-pw-modal')).show();
                        document.getElementById('guard-pw-form').addEventListener('submit', async e => {
                            e.preventDefault();
                            const payload = Object.fromEntries(new FormData(e.target).entries());
                            const result = await this.api('save_guard_account', payload, 'POST');
                            if (result) { this.hideModalAndRefresh('guard-pw-modal', result.message, null); }
                        });
                    });
                });

                container.querySelectorAll('.del-guard-btn').forEach(btn => {
                    btn.addEventListener('click', async () => {
                        if (!confirm('Delete this guard account? This cannot be undone.')) return;
                        const result = await this.api('delete_guard_account', { id: btn.dataset.id }, 'POST');
                        if (result) { this.showAlert(result.message || 'Guard deleted.', 'success'); this.renderGuardAccountsPage(container); }
                    });
                });

                const _loadGateLog = async (logType, contentId) => {
                    const el = document.getElementById(contentId);
                    if (!el || el.dataset.loaded) return;
                    el.dataset.loaded = '1';
                    el.innerHTML = '<div class="text-center py-3"><div class="spinner-border spinner-border-sm"></div></div>';
                    const r = await this.api('get_gate_log', { log_type: logType }, 'GET');
                    if (!r || !r.data || r.data.length === 0) { el.innerHTML = '<p class="text-center text-muted py-3">No records found.</p>'; return; }
                    const cols = Object.keys(r.data[0]).filter(k => !['id','property_id'].includes(k)).slice(0, 7);
                    el.innerHTML = `<div class="table-responsive"><table class="table table-sm table-hover mb-0">
                        <thead class="table-light"><tr>${cols.map(k=>`<th>${k.replace(/_/g,' ')}</th>`).join('')}</tr></thead>
                        <tbody>${r.data.slice(0,200).map(row=>`<tr>${cols.map(k=>`<td>${this.sanitizeHTML(String(row[k]??''))}</td>`).join('')}</tr>`).join('')}</tbody>
                    </table></div>`;
                };
                document.querySelector('[href="#guard-vehicle-tab"]')?.addEventListener('shown.bs.tab', () => _loadGateLog('vehicles', 'guard-vehicle-content'));
                document.querySelector('[href="#guard-visitor-tab"]')?.addEventListener('shown.bs.tab', () => _loadGateLog('visitors', 'guard-visitor-content'));
                document.querySelector('[href="#guard-incident-tab"]')?.addEventListener('shown.bs.tab', () => _loadGateLog('incidents', 'guard-incident-content'));
};
