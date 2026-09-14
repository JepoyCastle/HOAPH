// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Announcements CRUD, TinyMCE editor, overview modal, email broadcast.
 */
App.showAnnouncementOverviewModal = function (annId) {
				const a = this.announcementsState.allData.find(x => String(x.id) === String(annId));
				if (!a) return;
				const author = `${this.sanitizeHTML(a.first_name || '')} ${this.sanitizeHTML(a.last_name || '')}`.trim() || 'Unknown';
				const canEdit = this.hasAccess('announcements_edit');
				const isExpired = a.expires_at && new Date(a.expires_at) < new Date();

				document.getElementById('announcement-overview-modal')?.remove();
				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="announcement-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered modal-lg">
						<div class="modal-content">
							<div class="modal-header bg-warning bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-megaphone me-2"></i>${this.sanitizeHTML(a.title)}</h5>
									<small class="text-muted">By ${author} \u2014 ${new Date(a.created_at).toLocaleString()}</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<div class="d-flex gap-2 mb-3">
									<span class="badge bg-${App.getLookupBadgeColor('announcement_priority', a.priority || 'normal')}">${App.getLookupLabel('announcement_priority', a.priority || 'normal')}</span>
									<span class="badge bg-light text-dark">${(a.category || 'general').charAt(0).toUpperCase() + (a.category || 'general').slice(1)}</span>
									${a.expires_at ? `<span class="badge ${isExpired ? 'bg-danger' : 'bg-secondary'}">${isExpired ? 'Expired' : 'Expires'}: ${new Date(a.expires_at).toLocaleDateString()}</span>` : ''}
								</div>
								<div class="border rounded p-3 bg-light" style="max-height:300px;overflow-y:auto">${a.content ? this.sanitizeRichHTML(a.content) : '<em class="text-muted">No content</em>'}</div>
							</div>
							<div class="modal-footer border-0">
								${canEdit ? `<button class="btn btn-primary btn-sm" id="aov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
								<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('announcement-overview-modal'));
				document.getElementById('aov-edit-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleEditAction('announcements', a.id); });
				document.getElementById('announcement-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('announcement-overview-modal')?.remove(); });
				bsModal.show();
			};

App.renderAnnouncementsPage = async function (container) {
                if (!this.isModuleEnabled('announcements')) return this.renderModuleDisabled(container, 'announcements');
    if (!this.hasAccess('announcements')) return this.renderAccessDenied(container);
    
    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <h1 class="h3 mb-0">Announcements <a href="resources/concerns-guide.html#announcements" target="_blank" rel="noopener" class="text-muted ms-2" style="font-size:.7em" title="Open Announcements Guide"><i class="bi bi-question-circle"></i></a></h1>
            <div class="d-flex gap-2">
                <button class="btn btn-primary btn-sm add-btn"><i class="bi bi-plus-circle me-1"></i>Create Announcement</button>
            </div>
        </div>
        <div id="announcements-ai-panel"></div>
        <div id="generic-crud-container"></div>`;

    container.querySelector('.add-btn').addEventListener('click', () => {
        const form = document.getElementById('announcements-form');
        if (form) {
            // @ts-ignore
            form.reset();
            // @ts-ignore
            form.querySelector('input[name="id"]').value = '';
            document.getElementById('announcements-modal-title').textContent = 'Create Announcement';
            new bootstrap.Modal(document.getElementById('announcements-modal')).show();
        }
    });
    
    if (this.announcementsState.allData.length === 0) { const data = await this.api('get_data', { type: 'announcements' }, 'GET'); if (!data) return; this.announcementsState.allData = data.data; }
    
    const columnConfig = {
        title: { header: 'Title', tooltip: 'Announcement title', defaultVisible: true, formatter: (val) => this.sanitizeHTML(val) },
        priority: { header: 'Priority', tooltip: 'Urgency level (low, normal, high, urgent)', defaultVisible: true, formatter: (val) => `<span class="badge bg-${App.getLookupBadgeColor('announcement_priority', val || 'normal')}">${App.getLookupLabel('announcement_priority', val || 'normal')}</span>` },
        category: { header: 'Category', tooltip: 'Announcement category', defaultVisible: true, formatter: (val) => { const c=(val||'general'); return `<span class="badge bg-light text-dark">${c.charAt(0).toUpperCase()+c.slice(1)}</span>`; } },
        created_at: { header: 'Date Posted', tooltip: 'Date and time the announcement was posted', defaultVisible: true, formatter: (val) => new Date(val).toLocaleString() },
        expires_at: { header: 'Expires', tooltip: 'Expiration date (if any)', defaultVisible: true, formatter: (val) => val ? new Date(val).toLocaleDateString() : '<span class="text-muted">Never</span>' },
        // @ts-ignore
        author: { header: 'Posted By', tooltip: 'User who created the announcement', defaultVisible: true, formatter: (val, item) => `${this.sanitizeHTML(item.first_name)} ${this.sanitizeHTML(item.last_name)}` }
    };

    await this.renderGenericCRUD(container.querySelector('#generic-crud-container'), {
        type: 'announcements', state: this.announcementsState, title: '', addButton: false, columnConfig,
        overviewHandler: (id) => this.showAnnouncementOverviewModal(id),
        actionColumnRenderer: item => { let b = ''; b += `<button class="btn btn-sm btn-outline-info email-ann-btn me-1" data-id="${item.id}" title="Email Homeowners"><i class="bi bi-envelope"></i></button>`; if (this.hasAccess('announcements_edit')) b += `<button class="btn btn-sm btn-outline-primary edit-btn me-1" title="Edit"><i class="bi bi-pencil"></i></button>`; if (this.hasAccess('announcements_delete')) b += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>`; return b || '<span class="text-muted small">View only</span>'; },
        modalRenderer: async () => {
            document.getElementById('modal-container').innerHTML += `<div class="modal fade" id="announcements-modal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="announcements-modal-title">Announcement</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><form id="announcements-form"><div class="modal-body"><input type="hidden" name="id"><div class="mb-3"><label class="form-label">Title</label><input type="text" class="form-control" name="title" required></div><div class="row mb-3"><div class="col-md-4"><label class="form-label">Priority</label><select class="form-select" name="priority">${App.buildLookupOptionsHTML('announcement_priority', 'normal')}</select></div><div class="col-md-4"><label class="form-label">Category</label><select class="form-select" name="category">${App.buildLookupOptionsHTML('announcement_category', 'general')}</select></div><div class="col-md-4"><label class="form-label">Expires On</label><input type="date" class="form-control" name="expires_at"></div></div><div class="mb-3"><label class="form-label">Content</label><textarea id="announcement-content" name="content"></textarea></div><div class="form-check"><input class="form-check-input" type="checkbox" name="send_email" id="send_email" value="1"><label class="form-check-label" for="send_email">Send this announcement via email to all registered owners</label></div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Save Announcement</button></div></form></div></div></div>`;
        },
        formSubmitHandler: this.handleSaveAnnouncement.bind(this)
    });

    // AI Insights
    // @ts-ignore
    try { const _ae = document.getElementById('announcements-ai-panel'); if (_ae && window.HOAInsights) _ae.innerHTML = HOAInsights.announcements(this.announcementsState.allData) || ''; } catch(e) { console.warn('AI Announcements:', e); }
    
    const announcementsModal = document.getElementById('announcements-modal');
    if (announcementsModal) {
        announcementsModal.addEventListener('shown.bs.modal', () => {
            // @ts-ignore
            tinymce.init({ selector: '#announcement-content', base_url: 'https://cdn.jsdelivr.net/npm/tinymce@5.10.9', suffix: '.min', height: 300, menubar: false, plugins: 'lists link image table code help wordcount', toolbar: 'undo redo | formatselect | bold italic | alignleft aligncenter alignright | bullist numlist outdent indent | link image | code | help',
                setup: (editor) => {
                    editor.on('init', () => {
                        const form = document.getElementById('announcements-form');
                        // @ts-ignore
                        const itemData = this.announcementsState.allData.find(item => String(item.id) === String(form.elements.id.value));
                        if (itemData) editor.setContent(itemData.content);
                    });
                }
            });
        });
        // @ts-ignore
        announcementsModal.addEventListener('hidden.bs.modal', () => tinymce.remove('#announcement-content'));
    }

    // --- Announcement email modal setup ---
    if (!document.getElementById('ann-email-modal')) {
        document.getElementById('modal-container').innerHTML += `
        <div class="modal fade" id="ann-email-modal" tabindex="-1">
          <div class="modal-dialog">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-envelope me-2"></i>Email Announcement</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
              </div>
              <div class="modal-body">
                <input type="hidden" id="ann-email-ann-id">
                <div class="mb-3">
                  <label class="form-label fw-semibold">Send to</label>
                  <select id="ann-email-filter" class="form-select">
                    <option value="all"><i class="bi bi-people"></i> All Homeowners</option>
                    <option value="good_standing">Good Standing Only</option>
                    <option value="delinquent">Delinquent Only</option>
                    <option value="not_na">All Billable (excl. N/A)</option>
                    <option value="by_block">Specific Block(s)...</option>
                  </select>
                </div>
                <div id="ann-email-block-picker" class="mb-3" style="display:none">
                  <label class="form-label fw-semibold">Select Block(s)</label>
                  <div id="ann-email-blocks" class="d-flex flex-wrap gap-2 border rounded p-2" style="max-height:160px;overflow-y:auto">
                    <span class="text-muted small">Loading blocks...</span>
                  </div>
                  <div class="mt-1 d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="ann-blk-all-btn">Select All</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="ann-blk-none-btn">Clear</button>
                  </div>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="ann-email-send-btn"><i class="bi bi-send me-1"></i>Send Emails</button>
              </div>
            </div>
          </div>
        </div>`;

        document.getElementById('ann-email-filter').addEventListener('change', function() {
            // @ts-ignore
            document.getElementById('ann-email-block-picker').style.display = this.value === 'by_block' ? '' : 'none';
        });
        document.getElementById('ann-blk-all-btn').addEventListener('click', () =>
            // @ts-ignore
            document.querySelectorAll('#ann-email-blocks .block-chk').forEach(c => c.checked = true));
        document.getElementById('ann-blk-none-btn').addEventListener('click', () =>
            // @ts-ignore
            document.querySelectorAll('#ann-email-blocks .block-chk').forEach(c => c.checked = false));

        document.getElementById('ann-email-send-btn').addEventListener('click', async () => {
            // @ts-ignore
            const annId  = document.getElementById('ann-email-ann-id').value;
            // @ts-ignore
            const filter = document.getElementById('ann-email-filter').value;
            const blocks = filter === 'by_block'
                // @ts-ignore
                ? [...document.querySelectorAll('#ann-email-blocks .block-chk:checked')].map(c => c.value)
                : [];
            if (filter === 'by_block' && blocks.length === 0) {
                this.showToast('Please select at least one block.', 'warning'); return;
            }
            bootstrap.Modal.getInstance(document.getElementById('ann-email-modal')).hide();
            try {
                const res = await this.api('get_recipients_for_announcement', { filter, blocks }, 'POST');
                if (res && res.data && res.data.length > 0) {
                    const items = res.data.map(r => ({
                        type: 'announcement', email: r.email,
                        label: r.first_name ? `${r.first_name} ${r.last_name}`.trim() : r.email,
                        payload: { announcement_id: annId }
                    }));
                    this.enqueueEmails(items, 'Announcement Email');
                } else {
                    this.showToast('No recipients found for the selected filter.', 'info');
                }
            } catch (err) {
                this.showToast(err.message || 'Failed to get recipients.', 'danger');
            }
        });
    }

    // Email announcement button handler (delegated)
    container.addEventListener('click', async (e) => {
        const btn = e.target.closest('.email-ann-btn');
        if (!btn) return;
        e.preventDefault();
        // Lazy-load block list once
        const blocksEl = document.getElementById('ann-email-blocks');
        if (blocksEl && !blocksEl.dataset.loaded) {
            try {
                const res = await this.api('get_distinct_blocks', {}, 'GET');
                if (res && res.data && res.data.length) {
                    blocksEl.innerHTML = res.data.map(b =>
                        `<div class="form-check me-2"><input class="form-check-input block-chk" type="checkbox" value="${this.sanitizeHTML(b)}" id="annblk-${this.sanitizeHTML(b)}"><label class="form-check-label" for="annblk-${this.sanitizeHTML(b)}">Block ${this.sanitizeHTML(b)}</label></div>`
                    ).join('');
                } else {
                    blocksEl.innerHTML = '<span class="text-muted small">No blocks found.</span>';
                }
                blocksEl.dataset.loaded = '1';
            } catch { blocksEl.innerHTML = '<span class="text-danger small">Failed to load blocks.</span>'; }
        }
        // @ts-ignore
        document.getElementById('ann-email-ann-id').value = btn.dataset.id;
        // Reset filter to 'all' and hide block picker
        // @ts-ignore
        document.getElementById('ann-email-filter').value = 'all';
        document.getElementById('ann-email-block-picker').style.display = 'none';
        new bootstrap.Modal(document.getElementById('ann-email-modal')).show();
    });
};

App.handleSaveAnnouncement = async function (e) {
                e.preventDefault();
                const form = e.target;
                const payload = {
                    id: form.querySelector('[name="id"]').value,
                    title: form.querySelector('[name="title"]').value,
                    // @ts-ignore
                    content: tinymce.get('announcement-content').getContent(),
                    priority: form.querySelector('[name="priority"]').value || 'normal',
                    category: form.querySelector('[name="category"]').value || 'general',
                    expires_at: form.querySelector('[name="expires_at"]').value || '',
                    send_email: form.querySelector('[name="send_email"]').checked
                };

                const result = await this.api('save_announcement', payload, 'POST');

                if (result) {
                    const announcementsModalEl = document.getElementById('announcements-modal');
                    const announcementsModal = bootstrap.Modal.getInstance(announcementsModalEl);

                    if (payload.send_email) {
                        announcementsModalEl.addEventListener('hidden.bs.modal', async () => {
                            const recipientsResponse = await this.api('get_recipients_for_announcement', {}, 'GET', false);
                            if (recipientsResponse && recipientsResponse.data && recipientsResponse.data.length > 0) {
                                const items = recipientsResponse.data.map(r => ({
                                    type: 'announcement',
                                    email: r.email,
                                    block: null,
                                    lot: null,
                                    label: r.first_name ? `${r.first_name} ${r.last_name}`.trim() : r.email,
                                    payload: { announcement_id: result.announcement_id }
                                }));
                                this.enqueueEmails(items, 'Announcement Email', () => this.router());
                            } else {
                                App.notify.warning('Announcement saved, but no recipients found for email broadcast.');
                                this.hideModalAndRefresh(null, null, 'announcements');
                            }
                        }, { once: true });
                        announcementsModal.hide();
                    } else {
                        announcementsModalEl.addEventListener('hidden.bs.modal', () => {
                             App.notify.success(result.message);
                             this.hideModalAndRefresh(null, null, 'announcements');
                        }, { once: true });
                        announcementsModal.hide();
                    }
                }
            };
