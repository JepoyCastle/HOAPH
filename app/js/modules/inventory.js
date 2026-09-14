// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Inventory CRUD, overview modal, and equipment rentals.
 */
App.renderInventoryPage = async function (container) {
                if (!this.isModuleEnabled('inventory')) return this.renderModuleDisabled(container, 'inventory');
    if (!this.hasAccess('inventory')) return this.renderAccessDenied(container);
    container.innerHTML = this.createPageHeader('Inventory Management', [
        { label: 'Add New Equipment', icon: 'plus-circle', class: 'add-btn' }
    ]) + `<div id="generic-crud-container"></div>`;
    
    await this.loadStateData('inventory', 'inventory');
    const columnConfig = {
        equipment_name: { header: 'Name', tooltip: 'Equipment or item name', defaultVisible: true },
        serial_number: { header: 'Serial #', tooltip: 'Serial or control number', defaultVisible: true, formatter: (val) => val || '<span class="text-muted">\u2014</span>' },
        quantity: { header: 'Qty', tooltip: 'Total quantity (available / rented out)', defaultVisible: true, formatter: (val, item) => {
            const qty = parseInt(val) || 1;
            const rented = parseInt(item.rented_out) || 0;
            const avail = qty - rented;
            if (qty <= 1) return `<span class="badge bg-secondary">${qty}</span>`;
            return `<span class="badge bg-primary">${qty}</span> <small class="text-muted">(${avail} avail${rented > 0 ? `, ${rented} out` : ''})</small>`;
        }},
        location: { header: 'Location', tooltip: 'Storage or usage location', defaultVisible: true },
        assigned_to: { header: 'Assigned To', tooltip: 'Person or department assigned', defaultVisible: true },
        is_rentable: { header: 'Rentable?', tooltip: 'Whether item can be rented out', defaultVisible: true, formatter: (val) => Number(val) === 1 ? '<i class="bi bi-check-circle text-success"></i>' : '<i class="bi bi-x-circle text-muted"></i>' },
        status: { header: 'Status', tooltip: 'Current equipment status', defaultVisible: true, formatter: (val) => `<span class="badge bg-${App.getLookupBadgeColor('inventory_status', val)}">${val}</span>` },
        purchase_price: { header: 'Price', tooltip: 'Purchase price', defaultVisible: false, formatter: (val) => val ? `\u20B1${parseFloat(val).toLocaleString('en-PH', {minimumFractionDigits: 2})}` : '\u2014' },
    };
    // @ts-ignore
    const actionColumnRenderer = (item) => { let buttons = ''; if (this.hasAccess('inventory_edit')) { buttons += `<button class="btn btn-sm btn-outline-primary edit-btn me-1" title="Edit"><i class="bi bi-pencil"></i></button>`; } if (this.hasAccess('inventory_delete')) { buttons += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>`; } return buttons || '<span class="text-muted small">View only</span>'; };
    await this.renderGenericCRUD(container.querySelector('#generic-crud-container'), { type: 'inventory', state: this.inventoryState, title: '', addButton: false, columnConfig: columnConfig,enableBulkEdit: true, enableBulkDelete: true, overviewHandler: (id) => this.showInventoryOverviewModal(id), exportConfig: { filename: 'inventory_export.csv', columns: [
        { key: 'serial_number', header: 'Serial #' }, { key: 'equipment_name', header: 'Name' }, { key: 'quantity', header: 'Qty' }, { key: 'location', header: 'Location' },
        { key: 'assigned_to', header: 'Assigned To' }, { key: 'status', header: 'Status' }, { key: 'purchase_price', header: 'Price' }
    // @ts-ignore
    ]}, actionColumnRenderer: actionColumnRenderer, modalRenderer: async () => { document.getElementById('modal-container').innerHTML += `<div class="modal fade" id="inventory-modal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="inventory-modal-title">Equipment Details</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><form id="inventory-form"><div class="modal-body"><input type="hidden" name="id"><div class="row g-3"><div class="col-md-6"><label class="form-label">Equipment Name</label><input type="text" class="form-control" name="equipment_name" required></div><div class="col-md-3"><label class="form-label">Serial / Control #</label><input type="text" class="form-control" name="serial_number" placeholder="Optional"></div><div class="col-md-3"><label class="form-label">Quantity</label><input type="number" class="form-control" name="quantity" min="1" value="1" required></div><div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description"></textarea></div><div class="col-md-6"><label class="form-label">Acquisition Date</label><input type="date" class="form-control" name="acquisition_date"></div><div class="col-md-6"><label class="form-label">Purchase Price (Total)</label><input type="text" class="form-control format-number" name="purchase_price"></div><div class="col-md-6"><label class="form-label">Vendor</label><input type="text" class="form-control" name="vendor"></div><div class="col-md-6"><label class="form-label">Location</label><input type="text" class="form-control" name="location"></div><div class="col-md-6"><label class="form-label">Permanently Assigned To</label><input type="text" class="form-control" name="assigned_to"></div><div class="col-md-6"><label class="form-label">Warranty Expiration</label><input type="date" class="form-control" name="warranty_expiration_date"></div><div class="col-md-6"><label class="form-label">Status</label><select class="form-select" name="status">${App.buildLookupOptionsHTML('inventory_status')}</select></div><div class="col-md-6 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_rentable" id="is_rentable"><label class="form-check-label" for="is_rentable">This item can be rented</label></div></div><div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="notes"></textarea></div></div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Save</button></div></form></div></div></div>`; }, formSubmitHandler: this.handleSaveInventory.bind(this), summaryRenderer: (data) => window.HOAInsights?.inventory(data) || '' });
    // @ts-ignore
    container.querySelector('.add-btn').addEventListener('click', () => { const form = document.getElementById('inventory-form'); if (form) { form.reset(); form.querySelector('input[name="id"]').value = ''; form.querySelector('input[name="quantity"]').value = '1'; document.getElementById('inventory-modal-title').textContent = 'Add Equipment'; new bootstrap.Modal(document.getElementById('inventory-modal')).show(); } });
};

App.handleSaveInventory = async function (e) { return this.handleGenericFormSubmit(e, 'save_inventory', 'inventory-modal', 'inventory'); };

App.renderRentalsPage = async function (container) {
                if (!this.isModuleEnabled('rentals')) return this.renderModuleDisabled(container, 'rentals');
                if (!this.hasAccess('rentals')) return this.renderAccessDenied(container);
                const rentalData = await this.api('get_rental_data', {}, 'GET');
                if (!rentalData) return;
                const { available_items, owners, active_rentals, rental_history } = rentalData.data;

                // Build item options showing available qty
                const itemOptions = available_items
                    .filter(i => parseInt(i.available_qty) > 0)
                    .map(i => {
                        const serial = i.serial_number ? ` (${i.serial_number})` : '';
                        return `<option value="${i.id}" data-available="${i.available_qty}">${i.equipment_name}${serial} \u2014 ${i.available_qty} avail</option>`;
                    }).join('');

                const ownerOptions = owners.map(o => `<option value="${o.id}">${o.last_name}, ${o.first_name}</option>`).join('');

                // KPI strip
                const totalItems = available_items.reduce((s, i) => s + parseInt(i.quantity || 0), 0);
                const totalAvail = available_items.reduce((s, i) => s + parseInt(i.available_qty || 0), 0);
                const totalOut = totalItems - totalAvail;

                // Active rental rows with quantity
                const activeRentalRows = active_rentals.map(r => {
                    const serial = r.serial_number ? ` (${r.serial_number})` : '';
                    const qtyBadge = parseInt(r.rent_qty) > 1 ? `<span class="badge bg-info ms-1">${r.rent_qty} pcs</span>` : '';
                    return `<tr>
                        <td>${r.rent_date}</td>
                        <td>${r.equipment_name}${serial}${qtyBadge}</td>
                        <td>${r.first_name} ${r.last_name}</td>
                        <td><button class="btn btn-sm btn-outline-success return-btn" data-rental-id="${r.rental_id}" title="Mark as Returned"><i class="bi bi-box-arrow-in-down"></i> Return</button></td>
                    </tr>`;
                }).join('') || '<tr><td colspan="4" class="text-center text-muted py-3">No equipment currently rented.</td></tr>';

                // History rows with quantity
                const historyRows = rental_history.map(r => {
                    const serial = r.serial_number ? ` (${r.serial_number})` : '';
                    const qtyBadge = parseInt(r.rent_qty) > 1 ? `<span class="badge bg-secondary ms-1">${r.rent_qty} pcs</span>` : '';
                    return `<tr>
                        <td>${r.rent_date}</td>
                        <td>${r.return_date}</td>
                        <td>${r.equipment_name}${serial}${qtyBadge}</td>
                        <td>${r.first_name} ${r.last_name}</td>
                    </tr>`;
                }).join('') || '<tr><td colspan="4" class="text-center text-muted py-3">No rental history found.</td></tr>';

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h3 class="mb-0">Equipment Rentals</h3>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4"><div class="card shadow-sm border-0 text-center p-3"><div class="text-muted small text-uppercase">Total Units</div><div class="fs-4 fw-bold">${totalItems}</div></div></div>
                        <div class="col-md-4"><div class="card shadow-sm border-0 text-center p-3"><div class="text-muted small text-uppercase">Available</div><div class="fs-4 fw-bold text-success">${totalAvail}</div></div></div>
                        <div class="col-md-4"><div class="card shadow-sm border-0 text-center p-3"><div class="text-muted small text-uppercase">Rented Out</div><div class="fs-4 fw-bold text-warning">${totalOut}</div></div></div>
                    </div>
                    <div id="rentals-ai-panel"></div>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <div class="card shadow-sm border-0 mb-3">
                                <div class="card-header bg-primary text-white py-2"><strong><i class="bi bi-box-arrow-up me-1"></i>Rent Equipment</strong></div>
                                <form id="rent-form" class="card-body">
                                    <div class="mb-3">
                                        <label class="form-label form-label-sm">Equipment</label>
                                        <select class="form-select form-select-sm" name="inventory_id" id="rental-item-select" required>
                                            <option value="">-- Select Item --</option>${itemOptions}
                                        </select>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label form-label-sm">Quantity</label>
                                        <input type="number" class="form-control form-control-sm" name="quantity" id="rental-qty-input" value="1" min="1" max="1" required>
                                        <div class="form-text" id="rental-qty-help"></div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label form-label-sm">Rented To</label>
                                        <select class="form-select form-select-sm" name="owner_id" required>
                                            <option value="">-- Select Owner --</option>${ownerOptions}
                                        </select>
                                    </div>
                                    <div class="d-grid"><button type="submit" class="btn btn-primary btn-sm">Process Rental</button></div>
                                </form>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <div class="card shadow-sm border-0">
                                <div class="card-header py-2"><strong><i class="bi bi-box-seam me-1"></i>Currently Rented</strong>
                                    <span class="badge bg-warning ms-2">${active_rentals.length}</span>
                                </div>
                                <div class="table-responsive" style="max-height:350px;overflow-y:auto;">
                                    <table class="table table-sm table-hover mb-0">
                                        <thead class="table-light sticky-top"><tr><th scope="col">Date</th><th scope="col">Equipment</th><th scope="col">Rented By</th><th scope="col">Action</th></tr></thead>
                                        <tbody>${activeRentalRows}</tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card shadow-sm border-0 mt-3">
                        <div class="card-header py-2"><strong><i class="bi bi-clock-history me-1"></i>Rental History</strong></div>
                        <div class="table-responsive" style="max-height:400px;overflow-y:auto;">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light sticky-top"><tr><th scope="col">Rent Date</th><th scope="col">Return Date</th><th scope="col">Equipment</th><th scope="col">Rented By</th></tr></thead>
                                <tbody>${historyRows}</tbody>
                            </table>
                        </div>
                    </div>`;

                // Dynamic quantity max based on selected item
                // AI Analysis panel for Rentals
                // @ts-ignore
                try { const _rn = document.getElementById('rentals-ai-panel'); if (_rn && window.HOAInsights) _rn.innerHTML = HOAInsights.rentals(active_rentals, rental_history) || ''; } catch(e) { console.warn('AI Rentals:', e); }
                const itemSelect = document.getElementById('rental-item-select');
                const qtyInput = document.getElementById('rental-qty-input');
                const qtyHelp = document.getElementById('rental-qty-help');
                if (itemSelect && qtyInput) {
                    itemSelect.addEventListener('change', () => {
                        // @ts-ignore
                        const sel = itemSelect.selectedOptions[0];
                        if (sel && sel.value) {
                            const avail = parseInt(sel.dataset.available) || 1;
                            // @ts-ignore
                            qtyInput.max = avail;
                            // @ts-ignore
                            qtyInput.value = 1;
                            qtyHelp.textContent = `Max: ${avail}`;
                        } else {
                            // @ts-ignore
                            qtyInput.max = 1; qtyInput.value = 1; qtyHelp.textContent = '';
                        }
                    });
                }
            };

App.showInventoryOverviewModal = function (itemId) {
				const it = this.inventoryState.allData.find(x => String(x.id) === String(itemId));
				if (!it) return;
				const qty = parseInt(it.quantity) || 1;
				const rented = parseInt(it.rented_out) || 0;
				const avail = qty - rented;
				const canEdit = this.hasAccess('inventory_edit');

				document.getElementById('inventory-overview-modal')?.remove();
				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="inventory-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered">
						<div class="modal-content">
							<div class="modal-header bg-info bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-box-seam me-2"></i>${this.sanitizeHTML(it.equipment_name)}</h5>
									<small class="text-muted">${it.serial_number || 'No serial #'}</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<div class="row g-2 mb-3">
									<div class="col-4 text-center">
										<div class="text-muted small">Quantity</div>
										<div class="fs-5 fw-bold">${qty}</div>
									</div>
									<div class="col-4 text-center">
										<div class="text-muted small">Available</div>
										<div class="fs-5 fw-bold text-success">${avail}</div>
									</div>
									<div class="col-4 text-center">
										<div class="text-muted small">Status</div>
										<span class="badge bg-${App.getLookupBadgeColor('inventory_status', it.status)}">${it.status}</span>
									</div>
								</div>
								<table class="table table-sm table-borderless mb-0">
									<tbody>
										<tr><td class="text-muted" style="width:40%">Location</td><td>${this.sanitizeHTML(it.location || 'N/A')}</td></tr>
										<tr><td class="text-muted">Assigned To</td><td>${this.sanitizeHTML(it.assigned_to || 'N/A')}</td></tr>
										<tr><td class="text-muted">Rentable</td><td>${Number(it.is_rentable) === 1 ? '<i class="bi bi-check-circle text-success"></i> Yes' : '<i class="bi bi-x-circle text-muted"></i> No'}</td></tr>
										${it.purchase_price ? `<tr><td class="text-muted">Purchase Price</td><td>${this.formatCurrency(it.purchase_price)}</td></tr>` : ''}
										${it.vendor ? `<tr><td class="text-muted">Vendor</td><td>${this.sanitizeHTML(it.vendor)}</td></tr>` : ''}
										${it.acquisition_date ? `<tr><td class="text-muted">Acquired</td><td>${it.acquisition_date}</td></tr>` : ''}
										${it.warranty_expiration_date ? `<tr><td class="text-muted">Warranty Until</td><td>${it.warranty_expiration_date}</td></tr>` : ''}
										${it.description ? `<tr><td class="text-muted">Description</td><td class="small">${this.sanitizeHTML(it.description)}</td></tr>` : ''}
										${it.notes ? `<tr><td class="text-muted">Notes</td><td class="small">${this.sanitizeHTML(it.notes)}</td></tr>` : ''}
									</tbody>
								</table>
							</div>
							<div class="modal-footer border-0">
								${canEdit ? `<button class="btn btn-primary btn-sm" id="iov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
								<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('inventory-overview-modal'));
				document.getElementById('iov-edit-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleEditAction('inventory', it.id); });
				document.getElementById('inventory-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('inventory-overview-modal')?.remove(); });
				bsModal.show();
			};
