// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Homeowners list, overview modal, save handler.
 */
App.showOwnerOverviewModal = function (ownerId) {
				const o = this.ownersState.allData.find(x => String(x.id) === String(ownerId));
				if (!o) return;
				const fullName = `${this.sanitizeHTML(o.first_name || '')} ${this.sanitizeHTML(o.last_name || '')}`.trim() || 'N/A';
				const linked = (o.property_count || 0) > 0;
				const canEdit = this.hasAccess('owners_edit');

				document.getElementById('owner-overview-modal')?.remove();
				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="owner-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered modal-lg">
						<div class="modal-content">
							<div class="modal-header bg-primary bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-person me-2"></i>${fullName}</h5>
									<small class="text-muted">Homeowner Record</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<div class="row g-2 mb-3">
									<div class="col-4 text-center">
										<div class="text-muted small">Linked Properties</div>
										<div class="fs-4 fw-bold ${linked ? 'text-success' : 'text-muted'}">${o.property_count || 0}</div>
									</div>
									<div class="col-4 text-center">
										<div class="text-muted small">Status</div>
										<span class="badge ${linked ? 'bg-success' : 'bg-secondary'}">${linked ? 'Linked' : 'Unlinked'}</span>
									</div>
									<div class="col-4 text-center">
										<div class="text-muted small">Email</div>
										<small>${o.email ? this.sanitizeHTML(o.email) : '<span class="text-muted">Not set</span>'}</small>
									</div>
								</div>
								<table class="table table-sm table-borderless mb-3">
									<tbody>
										<tr><td class="text-muted" style="width:35%">First Name</td><td>${this.sanitizeHTML(o.first_name || 'N/A')}</td></tr>
										<tr><td class="text-muted">Last Name</td><td>${this.sanitizeHTML(o.last_name || 'N/A')}</td></tr>
										<tr><td class="text-muted">Phone</td><td>${o.phone ? this.sanitizeHTML(o.phone) : '<span class="text-muted">Not set</span>'}</td></tr>
									</tbody>
								</table>

								<!-- Linked Properties & Vehicles Tabs -->
								<ul class="nav nav-tabs nav-fill" role="tablist">
									<li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#oov-tab-properties" role="tab"><i class="bi bi-building me-1"></i>Properties</a></li>
									<li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#oov-tab-vehicles" role="tab"><i class="bi bi-car-front me-1"></i>Vehicles</a></li>
								</ul>
								<div class="tab-content border border-top-0 rounded-bottom">
									<div class="tab-pane fade show active p-2" id="oov-tab-properties" role="tabpanel">
										<div class="text-center py-3" id="oov-properties-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
									</div>
									<div class="tab-pane fade p-2" id="oov-tab-vehicles" role="tabpanel">
										<div class="text-center py-3" id="oov-vehicles-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
									</div>
								</div>
							</div>
							<div class="modal-footer border-0">
								${canEdit ? `<button class="btn btn-primary btn-sm" id="oov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
								<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('owner-overview-modal'));
				document.getElementById('oov-edit-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleEditAction('owners', o.id); });
				document.getElementById('owner-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('owner-overview-modal')?.remove(); });
				bsModal.show();

				// Fetch linked properties & vehicles asynchronously
				Promise.all([
					this.api('get_owner_properties', { owner_id: ownerId }, 'GET', false),
					this.api('get_owner_vehicles', { owner_id: ownerId }, 'GET', false)
				]).then(([propsResult, vehResult]) => {
					if (!document.getElementById('owner-overview-modal')) return;
					const propsPane = document.getElementById('oov-tab-properties');
					if (propsPane && propsResult?.data) {
						const props = propsResult.data;
						propsPane.innerHTML = props.length
							? `<div class="table-responsive"><table class="table table-sm table-hover mb-0"><thead><tr><th scope="col">Block/Lot</th><th scope="col">Status</th><th scope="col">Model</th><th scope="col">Pasalo</th></tr></thead><tbody>${props.map(p => `<tr style="cursor:pointer" onclick="window.location.hash='#/property/${p.id}'"><td><strong>Blk ${p.block} Lot ${p.lot}</strong></td><td><span class="badge bg-${App.getLookupBadgeColor('property_status', p.status)}">${p.status}</span></td><td>${this.sanitizeHTML(p.model || 'N/A')}</td><td>${Number(p.is_pasalo) === 1 ? '<span class="badge bg-warning">Yes</span>' : 'No'}</td></tr>`).join('')}</tbody></table></div>`
							: '<div class="text-center text-muted py-3"><i class="bi bi-building fs-4 d-block mb-1"></i>No linked properties.</div>';
					}
					const vehPane = document.getElementById('oov-tab-vehicles');
					if (vehPane && vehResult?.data) {
						const vehs = vehResult.data;
						vehPane.innerHTML = vehs.length
							? `<div class="table-responsive"><table class="table table-sm table-hover mb-0"><thead><tr><th scope="col">Sticker #</th><th scope="col">Plate</th><th scope="col">Vehicle</th><th scope="col">Property</th></tr></thead><tbody>${vehs.map(v => `<tr><td class="fw-bold">${v.sticker_number}</td><td>${this.sanitizeHTML(v.plate_number || '\u2014')}</td><td>${this.sanitizeHTML(v.vehicle_make_model || '\u2014')}</td><td>Blk ${v.block} Lot ${v.lot}</td></tr>`).join('')}</tbody></table></div>`
							: '<div class="text-center text-muted py-3"><i class="bi bi-car-front fs-4 d-block mb-1"></i>No vehicles registered.</div>';
					}
				});
			};

App.handleSaveOwner = async function (e) {
	e.preventDefault();
	// One save at a time: a second submit while the first is still in flight (double click, Enter then click) would
	// add the owner twice, or with a lot, fail the second one loudly. (app.js also disables the button for 3 s;
	// its page-wide delegate never matches #owners-form, because the hidden name="id" input shadows form.id.)
	if (this._ownerSaving) return;
	const form = e.target;
	const payload = Object.fromEntries(new FormData(form).entries());
	if (!payload.property_id) { delete payload.property_id; delete payload.buyers_acceptance_date; }
	this._ownerSaving = true;
	let result = null;
	try {
		result = await this.api('save_owner', payload, 'POST');
	} finally {
		this._ownerSaving = false;
	}
	if (result) this.hideModalAndRefresh('owners-modal', result.message, 'owners');
};

/** Fill the lot picker on Add Owner with the lots that can still take an owner. */
App._ownerLotLoadChoices = async function () {
	const sel = document.getElementById('owner-lot-select');
	const hint = document.getElementById('owner-lot-hint');
	if (!sel || !hint) return;
	sel.innerHTML = '<option value="">No lot yet</option>';
	hint.textContent = 'Loading lots\u2026';
	const res = await this.api('get_data', { type: 'lots_without_owner' }, 'GET', false);
	if (!res) {
		hint.textContent = 'Could not load the lots. You can still add the owner and assign a lot later from Properties.';
		return;
	}
	const lots = res.data || [];
	sel.innerHTML = '<option value="">No lot yet</option>' + lots.map(l =>
		`<option value="${this.sanitizeHTML(String(l.id))}" data-area="${this.sanitizeHTML(String(l.lot_area || 0))}" data-date="${this.sanitizeHTML(String(l.buyers_acceptance_date || ''))}">Block ${this.sanitizeHTML(String(l.block))} Lot ${this.sanitizeHTML(String(l.lot))}${l.lot_area ? ` \u2014 ${this.sanitizeHTML(String(l.lot_area))} sqm` : ''}</option>`
	).join('');
	hint.textContent = lots.length
		? `${lots.length} lot${lots.length === 1 ? '' : 's'} without an owner.`
		: 'Every lot already has an owner. Add the lot from Properties first, or add this owner without a lot.';
};

/** Say what the chosen acceptance date will bill, before anything is saved. */
App._ownerLotRefreshPreview = async function () {
	const sel = document.getElementById('owner-lot-select');
	const dateEl = document.getElementById('owner-accept-date');
	const out = document.getElementById('owner-dues-preview');
	if (!sel || !dateEl || !out) return;
	out.textContent = '';
	if (!sel.value || !dateEl.value) return;
	const area = parseFloat((sel.selectedOptions[0] && sel.selectedOptions[0].dataset.area) || '0');
	const seq = (this._ownerPreviewSeq = (this._ownerPreviewSeq || 0) + 1);
	out.textContent = 'Calculating the dues\u2026';
	const res = await this.api('preview_property_arrears', { lot_area: area, buyers_acceptance_date: dateEl.value }, 'POST', false);
	if (seq !== this._ownerPreviewSeq) return;   // a newer choice replaced this one
	const d = res && res.status === 'success' ? res.data : null;
	if (!d) { out.textContent = ''; return; }
	if (!d.month_count) {
		// The server says why (it knows the HOA's billing-month rule): "...November 2026 dues are billed in December 2026."
		out.textContent = 'No dues are billed yet.' + (d.message ? ' ' + d.message : '');
	} else {
		const span = d.range_label ? ` (${this.sanitizeHTML(d.range_label)})` : '';
		out.innerHTML = `Saving will generate <strong>${d.month_count} month${d.month_count > 1 ? 's' : ''}</strong> of dues${span}, total <strong>\u20b1${parseFloat(d.total_amount).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong>.`;
	}
};

/** Open the Add Owner dialog fresh, optionally with one lot already chosen. */
App._openAddOwnerModal = async function (preselectLotId) {
	const form = document.getElementById('owners-form');
	if (!form) return;
	// @ts-ignore
	form.reset();
	// @ts-ignore
	form.querySelector('input[name="id"]').value = '';
	document.getElementById('owners-modal-title').textContent = 'Add Owner';
	const dateEl = document.getElementById('owner-accept-date');
	if (dateEl) { dateEl.disabled = true; }
	const prev = document.getElementById('owner-dues-preview');
	if (prev) prev.textContent = '';
	if (this.hasAccess('properties_edit')) {
		await this._ownerLotLoadChoices();
		const sel = document.getElementById('owner-lot-select');
		if (sel && preselectLotId && Array.from(sel.options).some(o => o.value === String(preselectLotId))) {
			// @ts-ignore
			sel.value = String(preselectLotId);
			sel.dispatchEvent(new Event('change'));
		}
	}
	new bootstrap.Modal(document.getElementById('owners-modal')).show();
};

/** The green "register owner" button on an empty row in Properties: open Add Owner with that lot chosen. */
App.showRegisterOwnerWizard = function (propertyId) {
	this._pendingOwnerLot = String(propertyId);
	if (window.location.hash === '#/owners') { this.router(); } else { window.location.hash = '#/owners'; }
};

App.renderOwnersPage = async function (container) {
                if (!this.isModuleEnabled('owners')) return this.renderModuleDisabled(container, 'owners');
                if (!this.hasAccess('owners')) return this.renderAccessDenied(container);

                const filterStatus = this.ownersState.filterStatus || 'all';
                const data = await this.api('get_data', { type: 'owners' }, 'GET');
                if (!data) return;
                
                let ownersData = data.data || [];
                if (filterStatus === 'linked') {
                    ownersData = ownersData.filter(o => o.property_count > 0);
                } else if (filterStatus === 'unlinked') {
                    ownersData = ownersData.filter(o => Number(o.property_count) === 0);
                }
                this.ownersState.allData = ownersData;

                const columnConfig = { 
                    first_name: { header: 'First Name', tooltip: 'Owner first name', defaultVisible: true }, 
                    last_name: { header: 'Last Name', tooltip: 'Owner last name', defaultVisible: true }, 
                    email: { header: 'Email', tooltip: 'Email address', defaultVisible: true }, 
                    phone: { header: 'Phone', tooltip: 'Contact phone number', defaultVisible: true },
                    linked_properties: {
                        header: 'Properties',
                        tooltip: 'Properties linked to this homeowner',
                        defaultVisible: true,
                        formatter: (val, item) => {
                            if (!val) return '<span class="text-muted">None</span>';
                            const ids = (item.linked_property_ids || '').split(',');
                            return val.split(', ').map((p, i) => `<a href="#/property/${ids[i]}" class="badge bg-primary bg-opacity-10 text-primary text-decoration-none me-1">${p}</a>`).join('');
                        }
                    },
                    property_count: { header: '# Props', tooltip: 'Number of linked properties', defaultVisible: false },
                    status: { 
                        header: 'Status', 
                        tooltip: 'Whether this owner is linked to any property',
                        defaultVisible: true, 
                        sortKey: 'property_count',
                        // @ts-ignore
                        formatter: (val, item) => {
                            return item.property_count > 0 ? `<span class="badge bg-success">Linked</span>` : `<span class="badge bg-secondary">Unlinked</span>`;
                        }
                    }
                };
                
                const customHeaderHTML = `
                    <div class="col-md-3 ms-auto">
                        <label class="form-label form-label-sm">Filter by Status</label>
                        <select id="owner-status-filter" class="form-select form-select-sm">
                            <option value="all" ${filterStatus === 'all' ? 'selected' : ''}>All</option>
                            <option value="linked" ${filterStatus === 'linked' ? 'selected' : ''}>Linked</option>
                            <option value="unlinked" ${filterStatus === 'unlinked' ? 'selected' : ''}>Unlinked</option>
                        </select>
                    </div>`;

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0">Homeowner Management</h1>
                        <div class="d-flex gap-1 align-items-center">
                            <a href="resources/properties-guide.html#owners" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                            <button class="btn btn-primary btn-sm add-btn"><i class="bi bi-plus-circle me-1"></i>Add New</button>
                        </div>
                    </div>
                    <div id="generic-crud-container"></div>`;

                await this.renderGenericCRUD(document.getElementById('generic-crud-container'), { 
                    type: 'owners', 
                    state: this.ownersState, 
                    title: '',
                    columnConfig: columnConfig, 
                    customHeader: customHeaderHTML,
                    addButton: false,
					enableBulkDelete: true,
                    overviewHandler: (id) => this.showOwnerOverviewModal(id),
                    // @ts-ignore
                    actionColumnRenderer: o => { let b = ''; if (this.hasAccess('owners_edit')) b += `<button class="btn btn-sm btn-outline-primary edit-btn me-1" title="Edit"><i class="bi bi-pencil"></i></button>`; if (this.hasAccess('owners_delete')) b += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>`; return b || '<span class="text-muted small">View only</span>'; }, 
                    modalRenderer: async () => { 
                        if (document.getElementById('owners-modal')) return;
                        document.getElementById('modal-container').innerHTML += `<div class="modal fade" id="owners-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="owners-modal-title">Owner Details</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><form id="owners-form"><div class="modal-body"><input type="hidden" name="id"><div class="mb-3"><label class="form-label">First Name</label><input type="text" class="form-control" name="first_name" required></div><div class="mb-3"><label class="form-label">Last Name</label><input type="text" class="form-control" name="last_name" required></div><div class="mb-3"><label class="form-label">Email</label><input type="email" class="form-control" name="email"></div><div class="mb-3"><label class="form-label">Phone</label><input type="tel" class="form-control" name="phone"></div><div id="owner-lot-section" class="border-top pt-3 mt-1" hidden><p class="small text-muted mb-2">Optional: assign a lot now.</p><div class="mb-3"><label class="form-label" for="owner-lot-select">Lot</label><select class="form-select" id="owner-lot-select" name="property_id"><option value="">No lot yet</option></select><div class="form-text" id="owner-lot-hint"></div></div><div class="mb-2"><label class="form-label" for="owner-accept-date">Buyer's acceptance date</label><input type="date" class="form-control" id="owner-accept-date" name="buyers_acceptance_date" disabled></div><div id="owner-dues-preview" class="small text-muted" role="status" aria-live="polite"></div></div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Save</button></div></form></div></div></div>`; 
                    }, 
                    formSubmitHandler: this.handleSaveOwner.bind(this) 
                });
                
                container.querySelector('.add-btn').addEventListener('click', () => this._openAddOwnerModal());

                // Lot picker wiring (once: the modal outlives page re-renders).
                const ownersModal = document.getElementById('owners-modal');
                if (ownersModal && !ownersModal.dataset.lotWired) {
                    ownersModal.dataset.lotWired = '1';
                    ownersModal.addEventListener('show.bs.modal', () => {
                        const f = document.getElementById('owners-form');
                        // @ts-ignore
                        const adding = !!f && !f.elements.id.value;
                        const section = document.getElementById('owner-lot-section');
                        // Only when ADDING, and only for someone who may also edit properties (the server checks too).
                        if (section) section.hidden = !(adding && this.hasAccess('properties_edit'));
                    });
                    const sel = document.getElementById('owner-lot-select');
                    const dateEl = document.getElementById('owner-accept-date');
                    let previewTimer = null;
                    const queuePreview = () => { clearTimeout(previewTimer); previewTimer = setTimeout(() => this._ownerLotRefreshPreview(), 300); };
                    if (sel && dateEl) {
                        sel.addEventListener('change', () => {
                            // @ts-ignore
                            dateEl.disabled = !sel.value;
                            // @ts-ignore
                            if (!sel.value) { dateEl.value = ''; } else if (!dateEl.value && sel.selectedOptions[0] && sel.selectedOptions[0].dataset.date) { dateEl.value = sel.selectedOptions[0].dataset.date; }
                            queuePreview();
                        });
                        dateEl.addEventListener('change', queuePreview);
                    }
                }

                if (this._pendingOwnerLot) {
                    const lotId = this._pendingOwnerLot;
                    this._pendingOwnerLot = null;
                    await this._openAddOwnerModal(lotId);
                }
            };
