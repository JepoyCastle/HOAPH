// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Violations CRUD.
 */
App.renderViolationsPage = async function (container) {
    if (!this.isModuleEnabled('violations')) return this.renderModuleDisabled(container, 'violations');
    if (!this.hasAccess('violations')) return this.renderAccessDenied(container);
    
    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <h1 class="h3 mb-0">Compliance & Violations</h1>
            <button class="btn btn-primary btn-sm add-btn"><i class="bi bi-plus-circle me-1"></i>Add Violation</button>
        </div>
        <div id="violations-ai-panel"></div>
        <div id="generic-crud-container"></div>`;

    container.querySelector('.add-btn').addEventListener('click', () => {
        const form = document.getElementById('violations-form');
        if (form) {
            // @ts-ignore
            form.reset();
            // @ts-ignore
            form.querySelector('input[name="id"]').value = '';
            document.getElementById('violations-modal-title').textContent = 'Add Violation';
            new bootstrap.Modal(document.getElementById('violations-modal')).show();
        }
    });

    if (this.violationsState.allData.length === 0) { const data = await this.api('get_data', { type: 'violations' }, 'GET'); if (!data) return; this.violationsState.allData = data.data; }
    
    const columnConfig = {
        violation_date: { header: 'Date', tooltip: 'Date the violation was recorded', defaultVisible: true },
        // @ts-ignore
        property_info: { header: 'Property', tooltip: 'Property and owner involved', defaultVisible: true, formatter: (val, item) => {
            const link = item.property_id ? `<a href="#/property/${item.property_id}">${this.formatBlockLot(item.block, item.lot)}</a>` : this.formatBlockLot(item.block, item.lot);
            return `${link} (${item.first_name || ''} ${item.last_name || ''})`;
        } },
        violation_type: { header: 'Type', tooltip: 'Type of violation', defaultVisible: true },
        status: { header: 'Status', tooltip: 'Current violation status', defaultVisible: true, formatter: val => `<span class="badge bg-${App.getLookupBadgeColor('violation_status', val)}">${val}</span>` },
        // @ts-ignore
        evidence: { header: 'Evidence', tooltip: 'Attached photo evidence', defaultVisible: true, formatter: (val, item) => {
            return item.photo_path ? `<a href="${item.photo_path}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info">View Photo</a>` : 'N/A';
        }}
    };

    await this.renderGenericCRUD(container.querySelector('#generic-crud-container'), {
        type: 'violations', state: this.violationsState, title: '', addButton: false, columnConfig,
        overviewHandler: (id) => this.showViolationOverviewModal(id),
        exportConfig: { filename: 'violations_export.csv', columns: [
            // @ts-ignore
            { key: 'violation_date', header: 'Date' }, { key: 'property_info', header: 'Property', formatter: (val, item) => this.formatBlockLot(item.block, item.lot) },
            { key: 'violation_type', header: 'Type' }, { key: 'status', header: 'Status' }, { key: 'description', header: 'Description' }
        ]},
        // @ts-ignore
        actionColumnRenderer: item => { let b = ''; if (this.hasAccess('violations_edit')) b += `<button class="btn btn-sm btn-outline-primary edit-btn me-1" title="Edit"><i class="bi bi-pencil"></i></button>`; if (this.hasAccess('violations_delete')) b += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>`; return b || '<span class="text-muted small">View only</span>'; },
        modalRenderer: async () => {
            const propertiesData = await this.api('get_data', { type: 'properties_for_forms' }, 'GET'); if (!propertiesData) return;
            const propertyOptions = this.buildPropertyOptions(propertiesData.data);
            const statusOptions = this.buildLookupOptionsHTML('violation_status');
            document.getElementById('modal-container').innerHTML += `<div class="modal fade" id="violations-modal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="violations-modal-title">Log Violation</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><form id="violations-form" enctype="multipart/form-data"><div class="modal-body"><input type="hidden" name="id"><div class="row g-3"><div class="col-md-6"><label class="form-label">Property</label><select class="form-select" name="property_id" required>${propertyOptions}</select></div><div class="col-md-6"><label class="form-label">Violation Date</label><input type="date" class="form-control" name="violation_date" required></div><div class="col-md-6"><label class="form-label">Violation Type</label><input type="text" class="form-control" name="violation_type" required placeholder="e.g., Unkempt Lawn, Improper Parking"></div><div class="col-md-6"><label class="form-label">Status</label><select class="form-select" name="status" required>${statusOptions}</select></div><div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="3"></textarea></div><div class="col-12"><label class="form-label">Photo Evidence (Optional)</label><div class="input-group"><input type="file" class="form-control" name="photo" accept="image/*"><button type="button" class="btn btn-outline-primary" id="violation-scan-btn" title="Scan or capture photo"><i class="bi bi-upc-scan"></i> Scan</button></div></div></div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Save Violation</button></div></form></div></div></div>`;
        },
        formSubmitHandler: this.handleSaveViolation.bind(this)
    });

    // AI Insights
    // @ts-ignore
    try { const _ve = document.getElementById('violations-ai-panel'); if (_ve && window.HOAInsights) _ve.innerHTML = HOAInsights.violations(this.violationsState.allData) || ''; } catch(e) { console.warn('AI Violations:', e); }
    // Wire scan button for violation photo
    document.addEventListener('click', (e) => {
        // @ts-ignore
        if (e.target.closest('#violation-scan-btn')) {
            const fileInput = document.querySelector('#violations-form input[name="photo"]');
            if (fileInput) this.openScanner(fileInput, { accept: 'image/*' });
        }
    }, { once: false });
};

App.handleSaveViolation = async function (e) {
                e.preventDefault(); const form = e.target; const formData = new FormData(form);
                const result = await this.api('save_violation', formData, 'POST'); if (result) { this.hideModalAndRefresh('violations-modal', result.message, 'violations'); }
};

App.showViolationOverviewModal = function (violId) {
				const v = this.violationsState.allData.find(x => String(x.id) === String(violId));
				if (!v) return;
				const owner = `${this.sanitizeHTML(v.first_name || '')} ${this.sanitizeHTML(v.last_name || '')}`.trim() || 'N/A';
				const blockLot = this.formatBlockLot(v.block, v.lot);
				const canEdit = this.hasAccess('violations_edit');

				document.getElementById('violation-overview-modal')?.remove();
				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="violation-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered">
						<div class="modal-content">
							<div class="modal-header bg-danger bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-exclamation-triangle me-2"></i>Violation Record</h5>
									<small class="text-muted">${v.violation_date}</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<div class="d-flex gap-2 mb-3">
									<span class="badge bg-${App.getLookupBadgeColor('violation_status', v.status)}">${v.status}</span>
									<span class="badge bg-secondary bg-opacity-25 text-dark">${this.sanitizeHTML(v.violation_type)}</span>
								</div>
								<table class="table table-sm table-borderless mb-0">
									<tbody>
										<tr><td class="text-muted" style="width:35%">Property</td><td class="fw-semibold">${blockLot}</td></tr>
										<tr><td class="text-muted">Owner</td><td>${owner}</td></tr>
										<tr><td class="text-muted">Date</td><td>${v.violation_date}</td></tr>
										<tr><td class="text-muted">Type</td><td>${this.sanitizeHTML(v.violation_type)}</td></tr>
										${v.description ? `<tr><td class="text-muted">Description</td><td class="small">${this.sanitizeHTML(v.description)}</td></tr>` : ''}
									</tbody>
								</table>
								${v.photo_path ? `<div class="mt-3"><a href="${v.photo_path}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info"><i class="bi bi-image me-1"></i>View Photo Evidence</a></div>` : ''}
							</div>
							<div class="modal-footer border-0 justify-content-between">
								${v.property_id ? `<button class="btn btn-outline-info btn-sm" id="vov-view-prop-btn"><i class="bi bi-house-door me-1"></i>View Property</button>` : '<div></div>'}
								<div>
									${canEdit ? `<button class="btn btn-primary btn-sm" id="vov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
									<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
								</div>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('violation-overview-modal'));
				document.getElementById('vov-view-prop-btn')?.addEventListener('click', () => { bsModal.hide(); window.location.hash = `#/property/${v.property_id}`; });
				document.getElementById('vov-edit-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleEditAction('violations', v.id); });
				document.getElementById('violation-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('violation-overview-modal')?.remove(); });
				bsModal.show();
			};
