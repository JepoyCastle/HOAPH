// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Announcements: list, create/edit modal (Save draft / Publish), overview modal.
 *
 * Mail rules (HOAPH announcements):
 *   - A draft is private: officers see it, homeowners never do, and nothing is emailed.
 *   - Publish is the only moment homeowners are emailed, and the SERVER does it, once.
 *   - The old "send via email" checkbox and the per-row "Email Homeowners" button are gone. The checkbox could
 *     email a half-written announcement, and the button posted only an announcement id to a handler that ignores
 *     it, so what went out was an empty mail titled "HOA Announcement".
 */

// Used only if the HOA's lookup lists are empty AND the server fallback did not arrive (old cached state).
App._ANN_FALLBACK_OPTIONS = {
    announcement_priority: [['low', 'Low'], ['normal', 'Normal'], ['high', 'High'], ['urgent', 'Urgent']],
    announcement_category: [['general', 'General'], ['maintenance', 'Maintenance'], ['security', 'Security'], ['events', 'Events'], ['dues', 'Dues & Billing']]
};

App._annIsDraft = function (a) { return !!a && Number(a.is_draft) === 1; };

App._annSelectOptions = function (category, selected) {
    let html = this.buildLookupOptionsHTML(category, selected);
    if (!html) {
        html = (App._ANN_FALLBACK_OPTIONS[category] || [])
            .map(([k, l]) => `<option value="${k}"${k === selected ? ' selected' : ''}>${l}</option>`).join('');
    }
    return html;
};

/** Select `value`, adding it as an option first if the list no longer has it (so editing never silently changes it). */
App._annEnsureOption = function (select, value) {
    if (!select || !value) return;
    const has = Array.from(select.options).some(o => o.value === value);
    if (!has) {
        const o = document.createElement('option');
        o.value = value;
        o.textContent = value.charAt(0).toUpperCase() + value.slice(1);
        select.appendChild(o);
    }
    select.value = value;
};

/** Plain textarea fallback (editor failed to load): keep line breaks, never double-escape pasted HTML. */
App._annPlainToHtml = function (text) {
    const t = String(text || '');
    // Only real markup counts as HTML (an existing announcement opened in the plain box); "<two>" typed as text does not.
    if (/<\/?(p|br|div|span|ul|ol|li|h[1-6]|b|i|u|strong|em|a|table|tr|td|th|img|blockquote)\b[^>]*>/i.test(t)) return t;
    return this.sanitizeHTML(t).replace(/\r?\n/g, '<br>');
};

App.showAnnouncementOverviewModal = function (annId) {
    const a = this.announcementsState.allData.find(x => String(x.id) === String(annId));
    if (!a) return;
    const author = `${this.sanitizeHTML(a.first_name || '')} ${this.sanitizeHTML(a.last_name || '')}`.trim() || 'Unknown';
    const canEdit = this.hasAccess('announcements_edit');
    const isExpired = a.expires_at && new Date(a.expires_at) < new Date();
    const draft = this._annIsDraft(a);

    document.getElementById('announcement-overview-modal')?.remove();
    const modal = document.createElement('div');
    modal.innerHTML = `
    <div class="modal fade" id="announcement-overview-modal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-warning bg-opacity-10 border-0">
                    <div>
                        <h5 class="modal-title mb-0"><i class="bi bi-megaphone me-2"></i>${this.sanitizeHTML(a.title)}</h5>
                        <small class="text-muted">${draft ? 'Draft saved by' : 'By'} ${author} — ${new Date(a.created_at).toLocaleString()}</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    ${draft ? '<div class="alert alert-secondary py-2 small"><i class="bi bi-eye-slash me-1"></i><strong>Draft.</strong> Only officers can see this. Homeowners cannot, and no email has been sent. Edit it and press Publish when it is ready.</div>' : ''}
                    <div class="d-flex gap-2 mb-3">
                        ${draft ? '<span class="badge bg-secondary">Draft</span>' : ''}
                        <span class="badge bg-${App.getLookupBadgeColor('announcement_priority', a.priority || 'normal')}">${App.getLookupLabel('announcement_priority', a.priority || 'normal')}</span>
                        <span class="badge bg-light text-dark">${(a.category || 'general').charAt(0).toUpperCase() + (a.category || 'general').slice(1)}</span>
                        ${a.expires_at ? `<span class="badge ${isExpired ? 'bg-danger' : 'bg-secondary'}">${isExpired ? 'Expired' : 'Expires'}: ${new Date(a.expires_at).toLocaleDateString()}</span>` : ''}
                    </div>
                    <div class="border rounded p-3 bg-light" style="max-height:300px;overflow-y:auto">${a.content ? this.sanitizeRichHTML(a.content) : '<em class="text-muted">No content</em>'}</div>
                </div>
                <div class="modal-footer border-0">
                    ${canEdit ? `<button class="btn btn-primary btn-sm" id="aov-edit-btn"><i class="bi bi-pencil me-1"></i>${draft ? 'Edit / Publish' : 'Edit'}</button>` : ''}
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

/**
 * Bring the (shared) create/edit modal in line with the record it is about to show: title, which buttons exist,
 * the hint under them, and the Priority/Category selects (stored value kept even if the list lost it).
 */
App._syncAnnouncementModal = function () {
    const form = document.getElementById('announcements-form');
    if (!form) return;
    const id = form.elements.id ? form.elements.id.value : '';
    const item = id ? this.announcementsState.allData.find(x => String(x.id) === String(id)) : null;
    const isNew = !item;
    const isDraft = this._annIsDraft(item);
    const unpublished = isNew || isDraft;

    const title = document.getElementById('announcements-modal-title');
    if (title) title.textContent = isNew ? 'Create Announcement' : (isDraft ? 'Edit Draft' : 'Edit Announcement');

    const draftBtn = document.getElementById('announcement-save-draft-btn');
    const publishBtn = document.getElementById('announcement-publish-btn');
    if (draftBtn) { draftBtn.hidden = !unpublished; draftBtn.disabled = !unpublished; }
    if (publishBtn) {
        publishBtn.innerHTML = unpublished
            ? '<i class="bi bi-send me-1"></i>Publish'
            : '<i class="bi bi-check2 me-1"></i>Save changes';
    }
    const hint = document.getElementById('announcement-mail-hint');
    if (hint) {
        hint.textContent = unpublished
            ? 'Publish shows it to homeowners and emails those who opted in to announcement emails (once). Save draft keeps it private: nothing is shown or sent.'
            : 'Homeowners have already seen this. Changes show right away and no new email is sent. To hide it, use Recall.';
    }

    const pri = form.elements.priority, cat = form.elements.category;
    if (item) {
        this._annEnsureOption(pri, item.priority || 'normal');
        this._annEnsureOption(cat, item.category || 'general');
    } else {
        this._annEnsureOption(pri, String((this.settings && this.settings.mod_announcements_default_priority) || 'normal'));
        this._annEnsureOption(cat, 'general');
    }
};

App._initAnnouncementEditor = function () {
    const ta = document.getElementById('announcement-content');
    if (!ta) return;
    // The rich-text editor comes from a CDN. If it is blocked or slow, the plain textarea stays usable.
    // @ts-ignore
    if (typeof tinymce === 'undefined') return;
    try {
        // @ts-ignore
        const started = tinymce.init({
            selector: '#announcement-content', base_url: 'https://cdn.jsdelivr.net/npm/tinymce@5.10.9', suffix: '.min', height: 300, menubar: false,
            plugins: 'lists link image table code help wordcount',
            toolbar: 'undo redo | formatselect | bold italic | alignleft aligncenter alignright | bullist numlist outdent indent | link image | code | help',
            setup: (editor) => {
                editor.on('init', () => {
                    const form = document.getElementById('announcements-form');
                    // @ts-ignore
                    const itemData = form ? this.announcementsState.allData.find(item => String(item.id) === String(form.elements.id.value)) : null;
                    if (itemData) editor.setContent(itemData.content || '');
                });
            }
        });
        if (started && typeof started.catch === 'function') started.catch((err) => console.warn('Announcement editor failed to start; using the plain box.', err));
    } catch (err) {
        console.warn('Announcement editor failed to start; using the plain box.', err);
    }
};

App.renderAnnouncementsPage = async function (container) {
    if (!this.isModuleEnabled('announcements')) return this.renderModuleDisabled(container, 'announcements');
    if (!this.hasAccess('announcements')) return this.renderAccessDenied(container);

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <h1 class="h3 mb-0">Announcements <a href="resources/concerns-guide.html#announcements" target="_blank" rel="noopener" class="text-muted ms-2" style="font-size:.7em" title="Open Announcements Guide" aria-label="Open Announcements Guide"><i class="bi bi-question-circle"></i></a></h1>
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
            new bootstrap.Modal(document.getElementById('announcements-modal')).show();
        }
    });

    if (this.announcementsState.allData.length === 0) {
        // include_drafts: this page is for officers, who must see (and finish) their drafts.
        const data = await this.api('get_data', { type: 'announcements', include_drafts: 1 }, 'GET');
        if (!data) return;
        this.announcementsState.allData = data.data;
    }

    const columnConfig = {
        title: { header: 'Title', tooltip: 'Announcement title', defaultVisible: true, formatter: (val, item) => `${this.sanitizeHTML(val)}${this._annIsDraft(item) ? ' <span class="badge bg-secondary ms-1">Draft</span>' : ''}` },
        priority: { header: 'Priority', tooltip: 'Urgency level (low, normal, high, urgent)', defaultVisible: true, formatter: (val) => `<span class="badge bg-${App.getLookupBadgeColor('announcement_priority', val || 'normal')}">${App.getLookupLabel('announcement_priority', val || 'normal')}</span>` },
        category: { header: 'Category', tooltip: 'Announcement category', defaultVisible: true, formatter: (val) => { const c = (val || 'general'); return `<span class="badge bg-light text-dark">${c.charAt(0).toUpperCase() + c.slice(1)}</span>`; } },
        created_at: { header: 'Date Posted', tooltip: 'Date and time the announcement was posted (drafts show when they were last started)', defaultVisible: true, formatter: (val, item) => this._annIsDraft(item) ? `<span class="text-muted">Not posted — draft from ${new Date(val).toLocaleDateString()}</span>` : new Date(val).toLocaleString() },
        expires_at: { header: 'Expires', tooltip: 'Expiration date (if any)', defaultVisible: true, formatter: (val) => val ? new Date(val).toLocaleDateString() : '<span class="text-muted">Never</span>' },
        // @ts-ignore
        author: { header: 'Posted By', tooltip: 'User who created the announcement', defaultVisible: true, formatter: (val, item) => `${this.sanitizeHTML(item.first_name)} ${this.sanitizeHTML(item.last_name)}`.trim() }
    };

    await this.renderGenericCRUD(container.querySelector('#generic-crud-container'), {
        type: 'announcements', state: this.announcementsState, title: '', addButton: false, columnConfig,
        overviewHandler: (id) => this.showAnnouncementOverviewModal(id),
        actionColumnRenderer: item => {
            let b = '';
            if (this.hasAccess('announcements_edit')) b += `<button class="btn btn-sm btn-outline-primary edit-btn me-1" title="${this._annIsDraft(item) ? 'Edit / Publish' : 'Edit'}" aria-label="${this._annIsDraft(item) ? 'Edit or publish draft' : 'Edit announcement'}"><i class="bi bi-pencil"></i></button>`;
            if (this.hasAccess('announcements_delete')) b += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete" aria-label="Delete announcement"><i class="bi bi-trash"></i></button>`;
            return b || '<span class="text-muted small">View only</span>';
        },
        modalRenderer: async () => {
            document.getElementById('modal-container').innerHTML += `<div class="modal fade" id="announcements-modal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="announcements-modal-title">Announcement</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><form id="announcements-form"><div class="modal-body"><input type="hidden" name="id"><div class="mb-3"><label class="form-label" for="announcement-title">Title</label><input type="text" class="form-control" id="announcement-title" name="title" required></div><div class="row mb-3"><div class="col-md-4"><label class="form-label" for="announcement-priority">Priority</label><select class="form-select" id="announcement-priority" name="priority">${App._annSelectOptions('announcement_priority', 'normal')}</select></div><div class="col-md-4"><label class="form-label" for="announcement-category">Category</label><select class="form-select" id="announcement-category" name="category">${App._annSelectOptions('announcement_category', 'general')}</select></div><div class="col-md-4"><label class="form-label" for="announcement-expires">Expires On</label><input type="date" class="form-control" id="announcement-expires" name="expires_at"></div></div><div class="mb-2"><label class="form-label" for="announcement-content">Content</label><textarea id="announcement-content" name="content" class="form-control" rows="8"></textarea></div><p class="form-text mb-0" id="announcement-mail-hint"></p></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-outline-secondary" id="announcement-save-draft-btn" data-status="draft"><i class="bi bi-file-earmark-text me-1"></i>Save draft</button><button type="submit" class="btn btn-primary" id="announcement-publish-btn" data-status="published"><i class="bi bi-send me-1"></i>Publish</button></div></form></div></div></div>`;
        },
        formSubmitHandler: this.handleSaveAnnouncement.bind(this)
    });

    // AI Insights (published announcements only)
    // @ts-ignore
    try { const _ae = document.getElementById('announcements-ai-panel'); if (_ae && window.HOAInsights) _ae.innerHTML = HOAInsights.announcements(this.announcementsState.allData.filter(a => !this._annIsDraft(a))) || ''; } catch (e) { console.warn('AI Announcements:', e); }

    const announcementsModal = document.getElementById('announcements-modal');
    if (announcementsModal && !announcementsModal.dataset.annWired) {
        announcementsModal.dataset.annWired = '1';
        announcementsModal.addEventListener('show.bs.modal', () => {
            this._syncAnnouncementModal();
            const f = document.getElementById('announcements-form');
            if (f && !f.dataset.noEnterSubmit) {
                f.dataset.noEnterSubmit = '1';
                // Enter inside a text/date box must not submit: the first button in the form is "Save draft", so a
                // stray Enter would otherwise save (or, on a published item, fail) without the officer choosing.
                f.addEventListener('keydown', (ev) => {
                    // @ts-ignore
                    if (ev.key === 'Enter' && ev.target && ev.target.tagName === 'INPUT') ev.preventDefault();
                });
            }
        });
        announcementsModal.addEventListener('shown.bs.modal', () => this._initAnnouncementEditor());
        announcementsModal.addEventListener('hidden.bs.modal', () => {
            // @ts-ignore
            if (typeof tinymce !== 'undefined') tinymce.remove('#announcement-content');
        });
    }
};

App.handleSaveAnnouncement = async function (e) {
    e.preventDefault();
    if (this._annSaving) return;            // double-click guard: one save, one email
    const form = e.target;
    const id = form.querySelector('[name="id"]').value;
    const item = id ? this.announcementsState.allData.find(x => String(x.id) === String(id)) : null;
    // Draft unless the officer explicitly pressed Publish / Save changes on something that is (or becomes) published.
    const fromButton = e.submitter && e.submitter.dataset ? e.submitter.dataset.status : '';
    const status = fromButton === 'published' ? 'published' : (fromButton === 'draft' ? 'draft' : (item && !this._annIsDraft(item) ? 'published' : 'draft'));

    const titleEl = form.querySelector('[name="title"]');
    if (!titleEl.value.trim()) {
        App.notify.warning('Give the announcement a title before saving.');
        titleEl.focus();
        return;
    }
    // @ts-ignore
    const editor = (typeof tinymce !== 'undefined') ? tinymce.get('announcement-content') : null;
    const content = editor ? editor.getContent() : this._annPlainToHtml(form.querySelector('[name="content"]').value);
    const payload = {
        id,
        title: titleEl.value,
        content,
        priority: form.querySelector('[name="priority"]').value || 'normal',
        category: form.querySelector('[name="category"]').value || 'general',
        expires_at: form.querySelector('[name="expires_at"]').value || '',
        status
    };

    const buttons = form.querySelectorAll('button[type="submit"]');
    const wasDisabled = Array.from(buttons).map(b => b.disabled);
    this._annSaving = true;
    buttons.forEach(b => { b.disabled = true; });
    let result = null;
    try {
        result = await this.api('save_announcement', payload, 'POST');
    } finally {
        this._annSaving = false;
        buttons.forEach((b, i) => { b.disabled = wasDisabled[i]; });
    }
    if (!result) return;                    // the reason was shown; the modal stays open so nothing typed is lost

    const modalEl = document.getElementById('announcements-modal');
    const modal = modalEl ? bootstrap.Modal.getInstance(modalEl) : null;
    const done = () => {
        App.notify.success(result.message || (status === 'draft' ? 'Draft saved.' : 'Announcement saved.'));
        this.hideModalAndRefresh(null, null, 'announcements');
    };
    if (modal && modalEl) {
        modalEl.addEventListener('hidden.bs.modal', done, { once: true });
        modal.hide();
    } else {
        done();
    }
};
