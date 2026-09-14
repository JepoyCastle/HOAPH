// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Documents CRUD.
 */
App.renderDocumentsPage = async function (container) {
                if (!this.hasAccess('documents')) return this.renderAccessDenied(container);
                if (this.documentsState.allData.length === 0) { const data = await this.api('get_data', { type: 'documents' }, 'GET'); if (!data) return; this.documentsState.allData = data.data; }
                const columnConfig = {
                    title: { header: 'Title', tooltip: 'Document title', defaultVisible: true },
                    category: { header: 'Category', tooltip: 'Document category (e.g. Bylaws, Forms)', defaultVisible: true },
                    is_public: { header: 'Visibility', tooltip: 'Who can see this document', defaultVisible: true, formatter: val => Number(val) === 1 ? '<span class="badge bg-success bg-opacity-10 text-success"><i class="bi bi-globe2 me-1"></i>Public</span>' : '<span class="badge bg-warning bg-opacity-10 text-warning"><i class="bi bi-shield-lock me-1"></i>Officers Only</span>' },
                    uploaded_at: { header: 'Upload Date', tooltip: 'Date the document was uploaded', defaultVisible: true, formatter: val => new Date(val).toLocaleDateString() }
                };

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0">Document Management</h1>
                        <div class="d-flex gap-2">
                            <button class="btn btn-primary btn-sm" id="doc-import-btn"><i class="bi bi-upload me-1"></i>Import File</button>
                        </div>
                    </div>
                    <div id="docs-ai-panel"></div>
                    <div id="generic-crud-container"></div>`;

                await this.renderGenericCRUD(container.querySelector('#generic-crud-container'), {
                    type: 'documents', state: this.documentsState, enableBulkEdit: true, enableBulkDelete: true, title: '', addButton: false, columnConfig,
                    // @ts-ignore
                    summaryRenderer: (data) => { try { return HOAInsights?.documents(data) || ''; } catch(e) { return ''; } },
                    overviewHandler: (id) => this.showDocumentOverviewModal(id),
                    actionColumnRenderer: item => { let b = `<a href="${item.file_path}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary me-1" title="Preview"><i class="bi bi-eye"></i></a>`; if (this.hasAccess('documents_delete')) b += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>`; return b; },
                    modalRenderer: async () => {
                        document.getElementById('modal-container').innerHTML += `<div class="modal fade" id="documents-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="documents-modal-title">Import Document</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><form id="documents-form" enctype="multipart/form-data"><div class="modal-body"><input type="hidden" name="id"><div class="mb-3"><label class="form-label">Title</label><input type="text" class="form-control" name="title" required></div><div class="mb-3"><label class="form-label">Category</label><select class="form-select" name="category" required><option value="">Select category...</option><option value="Bylaws">Bylaws</option><option value="Resolution">Resolution</option><option value="Financial">Financial Report</option><option value="Meeting Minutes">Meeting Minutes</option><option value="Notice">Notice</option><option value="Forms">Forms</option><option value="General">General</option></select></div><div class="mb-3"><label class="form-label">Description <small class="text-muted">(optional)</small></label><textarea class="form-control" name="description" rows="2" placeholder="Brief description of the document"></textarea></div><div class="mb-3"><label class="form-label">File</label><div class="input-group"><input type="file" class="form-control" name="document_file" required accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,.jpg,.jpeg,.png"><button type="button" class="btn btn-outline-primary" id="doc-scan-btn" title="Scan document"><i class="bi bi-upc-scan"></i> Scan</button></div></div><div class="mb-3"><label class="form-label">Visibility</label><select class="form-select" name="is_public"><option value="1">Public \u2014 Visible to homeowners in the Portal</option><option value="0">Officers Only \u2014 Not visible to homeowners</option></select></div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary"><i class="bi bi-upload me-1"></i>Import</button></div></form></div></div></div>`;
                    },
                    formSubmitHandler: this.handleSaveDocument.bind(this)
                });

                container.querySelector('#doc-import-btn').addEventListener('click', () => {
                    const form = document.getElementById('documents-form');
                    // @ts-ignore
                    if (form) { form.reset(); form.querySelector('input[name="id"]').value = ''; document.getElementById('documents-modal-title').textContent = 'Import Document'; new bootstrap.Modal(document.getElementById('documents-modal')).show(); }
                });
                // Wire scan button for document upload
                document.addEventListener('click', (e) => {
                    // @ts-ignore
                    if (e.target.closest('#doc-scan-btn')) {
                        const fileInput = document.querySelector('#documents-form input[name="document_file"]');
                        if (fileInput) this.openScanner(fileInput, { accept: '.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,.jpg,.jpeg,.png,image/*' });
                    }
                }, { once: false });
                // @ts-ignore
                try { const _dp = container.querySelector('#docs-ai-panel'); if (_dp && window.HOAInsights) _dp.innerHTML = HOAInsights.documents(this.documentsState.allData) || ''; } catch(e) {}
};

App.handleSaveDocument = async function (e) {
                e.preventDefault(); const form = e.target; const formData = new FormData(form);
                const result = await this.api('save_document', formData, 'POST'); if (result) { this.hideModalAndRefresh('documents-modal', result.message, 'documents'); }
};

App.showDocumentOverviewModal = function (docId) {
				const d = this.documentsState.allData.find(x => String(x.id) === String(docId));
				if (!d) return;
				const canDelete = this.hasAccess('documents_delete');
				const visibilityBadge = Number(d.is_public) === 1
					? '<span class="badge bg-success bg-opacity-10 text-success"><i class="bi bi-globe2 me-1"></i>Public</span>'
					: '<span class="badge bg-warning bg-opacity-10 text-warning"><i class="bi bi-shield-lock me-1"></i>Officers Only</span>';

				document.getElementById('document-overview-modal')?.remove();
				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="document-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered modal-sm">
						<div class="modal-content">
							<div class="modal-header bg-secondary bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-file-earmark-text me-2"></i>Document</h5>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<table class="table table-sm table-borderless mb-0">
									<tbody>
										<tr><td class="text-muted" style="width:35%">Title</td><td class="fw-semibold">${this.sanitizeHTML(d.title)}</td></tr>
										<tr><td class="text-muted">Category</td><td>${this.sanitizeHTML(d.category || 'N/A')}</td></tr>
										${d.description ? `<tr><td class="text-muted">Description</td><td>${this.sanitizeHTML(d.description)}</td></tr>` : ''}
										<tr><td class="text-muted">Visibility</td><td>${visibilityBadge}</td></tr>
										<tr><td class="text-muted">Uploaded</td><td>${d.uploaded_at ? new Date(d.uploaded_at).toLocaleDateString() : 'N/A'}</td></tr>
									</tbody>
								</table>
							</div>
							<div class="modal-footer border-0 justify-content-between">
								<a href="${d.file_path}" target="_blank" rel="noopener" class="btn btn-primary btn-sm"><i class="bi bi-box-arrow-up-right me-1"></i>Open File</a>
								<div>
									${canDelete ? `<button class="btn btn-outline-danger btn-sm" id="dov-delete-btn"><i class="bi bi-trash me-1"></i>Delete</button>` : ''}
									<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
								</div>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('document-overview-modal'));
				document.getElementById('dov-delete-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleDeleteItem('documents', d.id, d.title); });
				document.getElementById('document-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('document-overview-modal')?.remove(); });
				bsModal.show();
			};
