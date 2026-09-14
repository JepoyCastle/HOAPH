// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Car Stickers CRUD.
 */
App.renderStickersPage = async function (container) {
    if (!this.isModuleEnabled('stickers')) return this.renderModuleDisabled(container, 'stickers');
    if (!this.hasAccess('stickers')) return this.renderAccessDenied(container);
    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <h1 class="h3 mb-0">Car Sticker Registration</h1>
            <button class="btn btn-primary btn-sm add-btn"><i class="bi bi-plus-circle me-1"></i>Add Sticker</button>
        </div>
        <div id="stickers-ai-panel"></div>
        <div id="generic-crud-container"></div>`;

    if (this.stickersState.allData.length === 0) { const data = await this.api('get_data', { type: 'stickers' }, 'GET'); if (!data) return; this.stickersState.allData = data.data.map(item => ({ ...item, property_info: `Block ${item.block || '?'} Lot ${item.lot || '?'}`, _property_sort: `${String(item.block||0).padStart(5,'0')}-${String(item.lot||0).padStart(5,'0')}` })); }
    // @ts-ignore
    const columnConfig = { sticker_number: { header: 'Sticker #', tooltip: 'Assigned sticker number', defaultVisible: true }, property_info: { header: 'Property', tooltip: 'Associated property', defaultVisible: true, sortKey: '_property_sort', formatter: (val, item) => item.property_id ? `<a href="#/property/${item.property_id}">${this.formatBlockLot(item.block, item.lot)}</a>` : this.formatBlockLot(item.block, item.lot) }, plate_number: { header: 'Plate #', tooltip: 'Vehicle plate number', defaultVisible: true }, vehicle_make_model: { header: 'Vehicle', tooltip: 'Vehicle make and model', defaultVisible: true }, vehicle_color: { header: 'Color', tooltip: 'Vehicle color', defaultVisible: true }, year_issued: { header: 'Year Issued', tooltip: 'Year the sticker was issued', defaultVisible: true } };
    await this.renderGenericCRUD(container.querySelector('#generic-crud-container'), {
        type: 'stickers', state: this.stickersState, enableBulkEdit: true, enableBulkDelete: true,  title: '', addButton: false, columnConfig,
        overviewHandler: (id) => this.showStickerOverviewModal(id),
        exportConfig: { filename: 'stickers_export.csv', columns: [
            { key: 'sticker_number', header: 'Sticker #' }, { key: 'plate_number', header: 'Plate #' },
            { key: 'vehicle_make_model', header: 'Vehicle' }, { key: 'year_issued', header: 'Year Issued' }
        ]},
        // @ts-ignore
        actionColumnRenderer: item => { if (this.hasAccess('stickers_edit')) return `<button class="btn btn-sm btn-outline-primary edit-btn" title="Edit"><i class="bi bi-pencil"></i></button>`; return '<span class="text-muted small">View only</span>'; },
        modalRenderer: async () => {
            const propertiesData = await this.api('get_data', { type: 'properties_for_forms' }, 'GET'); if (!propertiesData) return;
            const propertyOptions = this.buildPropertyOptions(propertiesData.data);
            document.getElementById('modal-container').innerHTML += `<div class="modal fade" id="stickers-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="stickers-modal-title">Register Sticker</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><form id="stickers-form"><div class="modal-body"><input type="hidden" name="id"><div class="row g-3"><div class="col-12"><label class="form-label">Property</label><select class="form-select" name="property_id" required>${propertyOptions}</select></div><div class="col-md-6"><label class="form-label">Sticker Number</label><input type="text" class="form-control" name="sticker_number" required></div><div class="col-md-6"><label class="form-label">Plate Number</label><input type="text" class="form-control" name="plate_number" placeholder="Leave blank if N/A"></div><div class="col-md-6"><label class="form-label">Vehicle Make & Model</label><input type="text" class="form-control" name="vehicle_make_model" placeholder="e.g., Toyota Vios"></div><div class="col-md-6"><label class="form-label">Vehicle Color</label><input type="text" class="form-control" name="vehicle_color" placeholder="e.g., White"></div><div class="col-md-6"><label class="form-label">Year Issued</label><input type="number" class="form-control" name="year_issued" value="${new Date().getFullYear()}" required></div></div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Save</button></div></form></div></div></div>`;
        },
        formSubmitHandler: this.handleSaveSticker.bind(this)
    });
    // AI Insights
    // @ts-ignore
    try { const _se = document.getElementById('stickers-ai-panel'); if (_se && window.HOAInsights) _se.innerHTML = HOAInsights.stickers(this.stickersState.allData) || ''; } catch(e) { console.warn('AI Stickers:', e); }

    // @ts-ignore
    container.querySelector('.add-btn').addEventListener('click', () => { const form = document.getElementById('stickers-form'); if (form) { form.reset(); form.querySelector('input[name="id"]').value = ''; document.getElementById('stickers-modal-title').textContent = 'Add Sticker'; new bootstrap.Modal(document.getElementById('stickers-modal')).show(); } });
};

App.handleSaveSticker = async function (e) {
                e.preventDefault(); const payload = Object.fromEntries(new FormData(e.target).entries());
                const result = await this.api('save_sticker', payload, 'POST'); if (result) { this.hideModalAndRefresh('stickers-modal', result.message, 'stickers'); }
};

App.showStickerOverviewModal = function (stickerId) {
				const s = this.stickersState.allData.find(x => String(x.id) === String(stickerId));
				if (!s) return;
				const blockLot = this.formatBlockLot(s.block, s.lot);
				const owner = `${this.sanitizeHTML(s.first_name || '')} ${this.sanitizeHTML(s.last_name || '')}`.trim() || 'N/A';
				const canEdit = this.hasAccess('stickers_edit');

				document.getElementById('sticker-overview-modal')?.remove();
				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="sticker-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered modal-sm">
						<div class="modal-content">
							<div class="modal-header bg-success bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-car-front me-2"></i>Sticker #${this.sanitizeHTML(String(s.sticker_number || ''))}</h5>
									<small class="text-muted">${App.sanitizeHTML(s.plate_number || 'No plate')}</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<table class="table table-sm table-borderless mb-0">
									<tbody>
										<tr><td class="text-muted" style="width:40%">Property</td><td class="fw-semibold">${blockLot}</td></tr>
										<tr><td class="text-muted">Owner</td><td>${owner}</td></tr>
										<tr><td class="text-muted">Plate #</td><td>${this.sanitizeHTML(s.plate_number || 'N/A')}</td></tr>
										<tr><td class="text-muted">Vehicle</td><td>${this.sanitizeHTML(s.vehicle_make_model || 'N/A')}</td></tr>
										<tr><td class="text-muted">Color</td><td>${this.sanitizeHTML(s.vehicle_color || 'N/A')}</td></tr>
										<tr><td class="text-muted">Year Issued</td><td>${s.year_issued || 'N/A'}</td></tr>
									</tbody>
								</table>
							</div>
							<div class="modal-footer border-0 justify-content-between">
								${s.property_id ? `<button class="btn btn-outline-info btn-sm" id="sov-view-prop-btn"><i class="bi bi-house-door me-1"></i>View Property</button>` : '<div></div>'}
								<div>
									${canEdit ? `<button class="btn btn-primary btn-sm" id="sov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
									<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
								</div>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('sticker-overview-modal'));
				document.getElementById('sov-view-prop-btn')?.addEventListener('click', () => { bsModal.hide(); window.location.hash = `#/property/${s.property_id}`; });
				document.getElementById('sov-edit-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleEditAction('stickers', s.id); });
				document.getElementById('sticker-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('sticker-overview-modal')?.remove(); });
				bsModal.show();
			};
