// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Concerns / tickets inbox.
 */
App.renderConcernsPage = async function (container) {
                if (!this.isModuleEnabled('concerns')) return this.renderModuleDisabled(container, 'concerns');
                if (!this.hasAccess('concerns')) return this.renderAccessDenied(container);
                const [data, summary] = await Promise.all([
                    this.api('get_concerns', {}, 'GET'),
                    this.api('get_concern_summary', {}, 'GET')
                ]);
                if (!data) return;
                const items = data.data || [];
                const s = summary?.data || {};
                const open = s.open || 0, inprog = s.in_progress || 0, resolved = s.resolved || 0;
                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0"><i class="bi bi-chat-dots me-2"></i>Concerns &amp; Tickets</h1>
                        ${this.hasAccess('concerns_edit') ? '<button class="btn btn-primary btn-sm" id="add-concern-btn"><i class="bi bi-plus-circle me-1"></i>New Concern</button>' : ''}
                    </div>
                    <div class="d-flex gap-2 mb-3">
                        <span class="badge bg-danger fs-6">Open: ${open}</span>
                        <span class="badge bg-warning text-dark fs-6">In Progress: ${inprog}</span>
                        <span class="badge bg-success fs-6">Resolved: ${resolved}</span>
                    </div>
                    <div class="card">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead class="table-light"><tr>
                                        <th>Ticket</th><th>Date</th><th>Property</th><th>Title</th>
                                        <th>Status</th><th>Priority</th><th>Comments</th><th></th>
                                    </tr></thead>
                                    <tbody>
                                        ${items.length === 0 ? '<tr><td colspan="8" class="text-center text-muted py-4">No concerns on record.</td></tr>' :
                                        items.map(c => `<tr>
                                            <td><code>${this.sanitizeHTML(c.ticket_number || '#'+c.id)}</code></td>
                                            <td>${(c.created_at || '').substring(0,10)}</td>
                                            <td>${this.sanitizeHTML(c.block ? 'Blk '+c.block+' Lot '+c.lot : '—')}</td>
                                            <td>${this.sanitizeHTML(c.title || c.subject || '—')}</td>
                                            <td><span class="badge bg-${c.status==='resolved'||c.status==='closed'?'success':c.status==='in_progress'?'warning text-dark':'danger'}">${this.sanitizeHTML(c.status||'open')}</span></td>
                                            <td>${this.sanitizeHTML(c.priority||'normal')}</td>
                                            <td>${c.comment_count||0}</td>
                                            <td>
                                                <button class="btn btn-sm btn-outline-info concern-view-btn" data-id="${c.id}" title="View"><i class="bi bi-eye"></i></button>
                                                ${this.hasAccess('concerns_edit') ? `<button class="btn btn-sm btn-outline-secondary concern-edit-btn ms-1" data-id="${c.id}" data-title="${this.sanitizeHTML(c.title||'')}" data-desc="${this.sanitizeHTML(c.description||'')}" data-status="${c.status||'open'}" data-priority="${c.priority||'normal'}" data-cat="${c.category||'general'}" title="Edit"><i class="bi bi-pencil"></i></button>` : ''}
                                            </td>
                                        </tr>`).join('')}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div id="modal-container"></div>`;

                const _openConcernModal = (title, id='', defaults={}) => {
                    document.getElementById('modal-container').innerHTML = `
                        <div class="modal fade" id="concern-modal" tabindex="-1"><div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header"><h5 class="modal-title">${title}</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                                <form id="concern-form">
                                    <div class="modal-body">
                                        <input type="hidden" name="id" value="${id}">
                                        <div class="mb-3"><label class="form-label">Title</label><input type="text" class="form-control" name="title" required value="${this.sanitizeHTML(defaults.title||'')}"></div>
                                        <div class="row g-3 mb-3">
                                            <div class="col-md-4"><label class="form-label">Category</label><select class="form-select" name="category"><option value="general" ${defaults.category==='general'?'selected':''}>General</option><option value="billing" ${defaults.category==='billing'?'selected':''}>Billing</option><option value="maintenance" ${defaults.category==='maintenance'?'selected':''}>Maintenance</option><option value="security" ${defaults.category==='security'?'selected':''}>Security</option><option value="noise" ${defaults.category==='noise'?'selected':''}>Noise</option><option value="other" ${defaults.category==='other'?'selected':''}>Other</option></select></div>
                                            <div class="col-md-4"><label class="form-label">Priority</label><select class="form-select" name="priority"><option value="low" ${defaults.priority==='low'?'selected':''}>Low</option><option value="normal" ${!defaults.priority||defaults.priority==='normal'?'selected':''}>Normal</option><option value="high" ${defaults.priority==='high'?'selected':''}>High</option><option value="urgent" ${defaults.priority==='urgent'?'selected':''}>Urgent</option></select></div>
                                            <div class="col-md-4"><label class="form-label">Status</label><select class="form-select" name="status"><option value="open" ${!defaults.status||defaults.status==='open'?'selected':''}>Open</option><option value="in_progress" ${defaults.status==='in_progress'?'selected':''}>In Progress</option><option value="resolved" ${defaults.status==='resolved'?'selected':''}>Resolved</option><option value="closed" ${defaults.status==='closed'?'selected':''}>Closed</option></select></div>
                                        </div>
                                        <div class="mb-3"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="4">${this.sanitizeHTML(defaults.description||'')}</textarea></div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-primary">Save</button>
                                    </div>
                                </form>
                            </div>
                        </div></div>`;
                    new bootstrap.Modal(document.getElementById('concern-modal')).show();
                    document.getElementById('concern-form').addEventListener('submit', async e => {
                        e.preventDefault();
                        const payload = Object.fromEntries(new FormData(e.target).entries());
                        const result = await this.api('save_concern', payload, 'POST');
                        if (result) { this.hideModalAndRefresh('concern-modal', result.message, null); this.renderConcernsPage(container); }
                    });
                };

                document.getElementById('add-concern-btn')?.addEventListener('click', () => _openConcernModal('New Concern'));
                container.querySelectorAll('.concern-edit-btn').forEach(btn => {
                    btn.addEventListener('click', () => _openConcernModal('Edit Concern', btn.dataset.id, { title: btn.dataset.title, description: btn.dataset.desc, status: btn.dataset.status, priority: btn.dataset.priority, category: btn.dataset.cat }));
                });
                container.querySelectorAll('.concern-view-btn').forEach(btn => {
                    btn.addEventListener('click', async () => {
                        const res = await this.api('get_concern_detail', { id: btn.dataset.id }, 'GET');
                        if (!res) return;
                        const c = res.concern;
                        const comments = (res.comments || []).map(cm => `<div class="border-bottom py-2"><small class="text-muted">${cm.created_at} — ${this.sanitizeHTML(cm.user_name||'System')}</small><p class="mb-1">${this.sanitizeHTML(cm.comment)}</p></div>`).join('');
                        this.renderModal({ id: 'concern-detail-modal', title: this.sanitizeHTML(c.title||c.subject||'Concern'), size: 'lg',
                            body: `<p class="text-muted small mb-1">Status: <strong>${c.status}</strong> | Priority: <strong>${c.priority||'normal'}</strong> | Category: <strong>${c.category||'general'}</strong></p><hr><p>${this.sanitizeHTML(c.description||'No description.')}</p><h6 class="mt-3">Comments</h6>${comments||'<p class="text-muted small">No comments yet.</p>'}`,
                            footer: '<button class="btn btn-secondary" data-bs-dismiss="modal">Close</button>'
                        });
                    });
                });
            };
