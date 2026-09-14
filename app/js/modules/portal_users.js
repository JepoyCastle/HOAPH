// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Portal Users invitations.
 */
App.renderPortalUsersPage = async function (container) {
                if (!this.isModuleEnabled('portal_users')) return this.renderModuleDisabled(container, 'portal_users');
                if (!this.hasAccess('portal_users')) return this.renderAccessDenied(container);
                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0"><i class="bi bi-person-badge me-2"></i>Portal Users</h1>
                    </div>
                    <div class="card mb-3">
                        <div class="card-body">
                            <h5 class="card-title">Homeowner Portal Invitations</h5>
                            <p class="text-muted mb-3">Send portal access invitation emails to homeowners so they can activate their accounts.</p>
                            <div class="row g-3 align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label">Mode</label>
                                    <select class="form-select" id="portal-mode-select">
                                        <option value="test">Test (single address)</option>
                                        <option value="all">All homeowners with email</option>
                                    </select>
                                </div>
                                <div class="col-md-4" id="portal-test-group">
                                    <label class="form-label">Test Email Address</label>
                                    <input type="email" class="form-control" id="portal-test-email" placeholder="test@example.com">
                                </div>
                                <div class="col-auto">
                                    <button class="btn btn-primary" id="portal-fetch-btn"><i class="bi bi-search me-1"></i>Preview Recipients</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div id="portal-recipients-panel"></div>`;

                document.getElementById('portal-mode-select').addEventListener('change', function() {
                    document.getElementById('portal-test-group').style.display = this.value === 'test' ? '' : 'none';
                });

                document.getElementById('portal-fetch-btn').addEventListener('click', async () => {
                    const mode = document.getElementById('portal-mode-select').value;
                    const params = { mode };
                    if (mode === 'test') params.test_email = document.getElementById('portal-test-email').value;
                    const res = await this.api('get_portal_migration_recipients', params, 'GET');
                    if (!res) return;
                    const recipients = res.data || [];
                    const panel = document.getElementById('portal-recipients-panel');
                    panel.innerHTML = `
                        <div class="card">
                            <div class="card-header d-flex justify-content-between align-items-center">
                                <span><strong>${recipients.length}</strong> recipient(s) found</span>
                                <button class="btn btn-sm btn-success" id="portal-send-all-btn"><i class="bi bi-envelope me-1"></i>Send All Invitations</button>
                            </div>
                            <div class="card-body p-0">
                                <table class="table table-sm mb-0">
                                    <thead class="table-light"><tr><th>Email</th><th>Name</th><th>Status</th><th>Action</th></tr></thead>
                                    <tbody>${recipients.map((r, i) => `<tr id="portal-row-${i}">
                                        <td>${this.sanitizeHTML(r.email)}</td>
                                        <td>${this.sanitizeHTML(r.display_name)}</td>
                                        <td id="portal-status-${i}"><span class="text-muted">—</span></td>
                                        <td><button class="btn btn-xs btn-sm btn-outline-primary portal-send-one-btn" data-idx="${i}" data-email="${this.sanitizeHTML(r.email)}" data-name="${this.sanitizeHTML(r.display_name)}"><i class="bi bi-send me-1"></i>Send</button></td>
                                    </tr>`).join('')}</tbody>
                                </table>
                            </div>
                        </div>`;

                    const _sendOne = async (email, name, idx) => {
                        const statusEl = document.getElementById(`portal-status-${idx}`);
                        const btn = panel.querySelector(`[data-idx="${idx}"]`);
                        if (btn) btn.disabled = true;
                        if (statusEl) statusEl.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
                        const r2 = await this.api('send_single_portal_migration_email', { email, display_name: name }, 'POST');
                        if (statusEl) statusEl.innerHTML = r2 ? '<span class="text-success"><i class="bi bi-check-circle me-1"></i>Sent</span>' : '<span class="text-danger"><i class="bi bi-x-circle me-1"></i>Failed</span>';
                        if (btn) btn.disabled = false;
                    };

                    panel.querySelectorAll('.portal-send-one-btn').forEach(btn => {
                        btn.addEventListener('click', () => _sendOne(btn.dataset.email, btn.dataset.name, btn.dataset.idx));
                    });
                    document.getElementById('portal-send-all-btn').addEventListener('click', async () => {
                        if (!confirm(`Send portal invitations to all ${recipients.length} recipient(s)?`)) return;
                        for (let i = 0; i < recipients.length; i++) {
                            await _sendOne(recipients[i].email, recipients[i].display_name, i);
                        }
                    });
                });
};
