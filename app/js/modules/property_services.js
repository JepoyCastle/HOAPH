/**
 * Property Services Module
 *
 * Standalone page for managing per-property service subscriptions.
 * Also provides helpers consumed by Property Details and POS.
 */

// ── State ──────────────────────────────────────────────────────────────────
App.propertyServicesState = {
    allData: [],
    catalog: [],
    properties: [],
    currentPage: 1,
    rowsPerPage: 20,
    filterStatus: '',
    filterProperty: '',
    filterProduct: ''
};

// ── Status Badges ──────────────────────────────────────────────────────────
const PS_STATUS_BADGES = {
    active:    { cls: 'bg-success',   label: 'Active' },
    paused:    { cls: 'bg-warning text-dark', label: 'Paused' },
    cancelled: { cls: 'bg-secondary', label: 'Cancelled' }
};

// ── Main Page ──────────────────────────────────────────────────────────────
App.renderPropertyServicesPage = async function(container) {
    if (!this.hasAccess('property_services')) return this.renderAccessDenied(container);

    const canEdit = this.hasAccess('property_services_edit');
    const st = this.propertyServicesState;

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-link-45deg me-2"></i>Property Services</h1>
                <small class="text-muted">Manage service subscriptions per property</small>
            </div>
            <div class="d-flex gap-2">
                ${canEdit ? '<button class="btn btn-primary btn-sm" id="ps-assign-btn"><i class="bi bi-plus-circle me-1"></i>Assign Service</button>' : ''}
            </div>
        </div>

        <!-- Filters -->
        <div class="card shadow-sm border-0 mb-3">
            <div class="card-body py-2">
                <div class="row g-2 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label form-label-sm mb-1" for="ps-filter-property">Property</label>
                        <select id="ps-filter-property" class="form-select form-select-sm" aria-label="Filter by property">
                            <option value="">All Properties</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label form-label-sm mb-1" for="ps-filter-product">Service</label>
                        <select id="ps-filter-product" class="form-select form-select-sm" aria-label="Filter by service">
                            <option value="">All Services</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label form-label-sm mb-1" for="ps-filter-status">Status</label>
                        <select id="ps-filter-status" class="form-select form-select-sm" aria-label="Filter by status">
                            <option value="">All Statuses</option>
                            ${Object.entries(PS_STATUS_BADGES).map(([k, v]) => `<option value="${k}" ${st.filterStatus === k ? 'selected' : ''}>${v.label}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-2 d-flex gap-2">
                        <button class="btn btn-sm btn-outline-primary flex-fill" id="ps-apply-filter"><i class="bi bi-funnel"></i> Filter</button>
                        <button class="btn btn-sm btn-outline-secondary flex-fill" id="ps-reset-filter"><i class="bi bi-x-circle"></i> Reset</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Content -->
        <div id="ps-content" role="region" aria-label="Property services list" aria-live="polite">
            <div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading property services…</span></div></div>
        </div>`;

    // Load reference data for filters
    await this._psLoadReferenceData(container);

    // Wire filters
    container.querySelector('#ps-apply-filter')?.addEventListener('click', () => {
        st.filterProperty = container.querySelector('#ps-filter-property').value;
        st.filterProduct = container.querySelector('#ps-filter-product').value;
        st.filterStatus = container.querySelector('#ps-filter-status').value;
        st.currentPage = 1;
        this._psRenderTable(container);
    });
    container.querySelector('#ps-reset-filter')?.addEventListener('click', () => {
        st.filterProperty = ''; st.filterProduct = ''; st.filterStatus = ''; st.currentPage = 1;
        container.querySelector('#ps-filter-property').value = '';
        container.querySelector('#ps-filter-product').value = '';
        container.querySelector('#ps-filter-status').value = '';
        this._psRenderTable(container);
    });

    // Wire create button
    container.querySelector('#ps-assign-btn')?.addEventListener('click', () => this._psShowAssignModal());

    // Load all assignments
    await this._psLoadAllAssignments(container);
};

// ── Load Reference Data (properties + catalog) ────────────────────────────
App._psLoadReferenceData = async function(container) {
    const st = this.propertyServicesState;

    const [propsRes, catalogRes] = await Promise.all([
        this.api('get_properties', {}, 'GET'),
        this.api('get_products_services', {}, 'GET')
    ]);

    st.properties = propsRes?.data || propsRes?.properties || [];
    st.catalog = (catalogRes?.data || []).filter(p => p.status === 'active');

    // Populate property dropdown
    const propSelect = container.querySelector('#ps-filter-property');
    if (propSelect) {
        st.properties.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = `Blk ${p.block} Lot ${p.lot}`;
            if (st.filterProperty === String(p.id)) opt.selected = true;
            propSelect.appendChild(opt);
        });
    }

    // Populate service dropdown
    const prodSelect = container.querySelector('#ps-filter-product');
    if (prodSelect) {
        st.catalog.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.name;
            if (st.filterProduct === String(p.id)) opt.selected = true;
            prodSelect.appendChild(opt);
        });
    }
};

// ── Load All Assignments (across all properties) ──────────────────────────
App._psLoadAllAssignments = async function(container) {
    const st = this.propertyServicesState;
    const contentEl = container.querySelector('#ps-content');
    if (!contentEl) return;

    contentEl.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading…</span></div></div>`;

    // Fetch per-property if filter is set, otherwise fetch for all properties
    let all = [];
    const targetProps = st.filterProperty
        ? [{ id: st.filterProperty }]
        : st.properties;

    if (targetProps.length === 0) {
        contentEl.innerHTML = `<div class="text-center py-5 text-muted">
            <i class="bi bi-building fs-1 d-block mb-2"></i>
            <p class="mb-1">No properties found.</p>
            <small>Add properties first before assigning services.</small>
        </div>`;
        return;
    }

    // Batch fetch — limit to selected property or all
    const fetchBatch = async (props) => {
        const results = await Promise.all(
            props.map(p => this.api('get_property_services', { property_id: p.id }, 'GET'))
        );
        results.forEach((res, idx) => {
            if (res?.status === 'success' && res.data) {
                // Attach property label
                const prop = st.properties.find(pr => String(pr.id) === String(props[idx].id));
                res.data.forEach(item => {
                    item._property_label = prop ? `Blk ${prop.block} Lot ${prop.lot}` : `Property #${props[idx].id}`;
                });
                all = all.concat(res.data);
            }
        });
    };

    // For performance, batch in chunks of 10
    for (let i = 0; i < targetProps.length; i += 10) {
        await fetchBatch(targetProps.slice(i, i + 10));
    }

    st.allData = all;
    this._psRenderTable(container);
};

// ── Render Table ──────────────────────────────────────────────────────────
App._psRenderTable = function(container) {
    const st = this.propertyServicesState;
    const contentEl = container.querySelector('#ps-content');
    if (!contentEl) return;

    const canEdit = this.hasAccess('property_services_edit');

    // Apply client-side filters
    let filtered = st.allData;
    if (st.filterProduct) {
        filtered = filtered.filter(d => String(d.product_id) === st.filterProduct);
    }
    if (st.filterStatus) {
        filtered = filtered.filter(d => d.status === st.filterStatus);
    }

    if (filtered.length === 0) {
        contentEl.innerHTML = `<div class="text-center py-5 text-muted">
            <i class="bi bi-link-45deg fs-1 d-block mb-2"></i>
            <p class="mb-1">No service assignments found.</p>
            <small>Use "Assign Service" to link a service to a property.</small>
        </div>`;
        return;
    }

    // Pagination
    const totalPages = Math.ceil(filtered.length / st.rowsPerPage);
    const start = (st.currentPage - 1) * st.rowsPerPage;
    const page = filtered.slice(start, start + st.rowsPerPage);

    const rows = page.map(d => {
        const badge = PS_STATUS_BADGES[d.status] || PS_STATUS_BADGES.active;
        const price = d.override_amount !== null && d.override_amount !== undefined
            ? `₱${App._fmtNum(d.override_amount)} <small class="text-muted">(override)</small>`
            : `₱${App._fmtNum(d.catalog_price)}`;
        return `
            <tr>
                <td>${this.sanitizeHTML(d._property_label || '')}</td>
                <td>
                    <span class="fw-semibold">${this.sanitizeHTML(d.product_name || '')}</span>
                    <br><small class="text-muted">${this.sanitizeHTML(d.product_code || '')}</small>
                </td>
                <td>${price}</td>
                <td><span class="badge ${badge.cls}">${badge.label}</span></td>
                <td>${d.started_at || '—'}</td>
                <td>${d.ended_at || '—'}</td>
                <td>
                    ${canEdit ? `
                        <button class="btn btn-sm btn-outline-primary me-1 ps-edit-btn" data-id="${d.id}" data-property="${d.property_id}" title="Edit assignment" aria-label="Edit assignment for ${this.sanitizeHTML(d.product_name)}"><i class="bi bi-pencil"></i></button>
                        <button class="btn btn-sm btn-outline-danger ps-remove-btn" data-id="${d.id}" data-name="${this.sanitizeHTML(d.product_name)}" title="Remove assignment" aria-label="Remove ${this.sanitizeHTML(d.product_name)}"><i class="bi bi-trash"></i></button>
                    ` : ''}
                </td>
            </tr>`;
    }).join('');

    contentEl.innerHTML = `
        <div class="card shadow-sm border-0">
            <div class="table-responsive">
                <table class="table table-hover table-sm mb-0" id="ps-table">
                    <thead>
                        <tr>
                            <th scope="col">Property</th>
                            <th scope="col">Service</th>
                            <th scope="col">Price</th>
                            <th scope="col">Status</th>
                            <th scope="col">Started</th>
                            <th scope="col">Ended</th>
                            <th scope="col" style="width:100px">Actions</th>
                        </tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
            </div>
        </div>
        ${totalPages > 1 ? this._psPagination(totalPages, st.currentPage) : ''}
        <div class="text-muted small mt-2">${filtered.length} assignment${filtered.length !== 1 ? 's' : ''} total</div>`;

    // Wire action buttons
    contentEl.querySelectorAll('.ps-edit-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = Number.parseInt(btn.dataset.id, 10);
            const propId = Number.parseInt(btn.dataset.property, 10);
            this._psShowEditModal(id, propId);
        });
    });
    contentEl.querySelectorAll('.ps-remove-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = Number.parseInt(btn.dataset.id, 10);
            const name = btn.dataset.name;
            this._psConfirmRemove(id, name, container);
        });
    });

    // Wire pagination
    contentEl.querySelectorAll('.ps-page-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            st.currentPage = Number.parseInt(btn.dataset.page, 10);
            this._psRenderTable(container);
        });
    });
};

// ── Pagination Helper ─────────────────────────────────────────────────────
App._psPagination = function(totalPages, currentPage) {
    let pages = '';
    for (let i = 1; i <= totalPages; i++) {
        pages += `<li class="page-item ${i === currentPage ? 'active' : ''}">
            <button class="page-link ps-page-btn" data-page="${i}" aria-label="Page ${i}">${i}</button>
        </li>`;
    }
    return `<nav aria-label="Property services pagination" class="mt-3">
        <ul class="pagination pagination-sm justify-content-center mb-0">${pages}</ul>
    </nav>`;
};

// ── Assign Modal ──────────────────────────────────────────────────────────
App._psShowAssignModal = async function(prefillPropertyId) {
    const st = this.propertyServicesState;

    // Build property options
    const propOptions = st.properties.map(p =>
        `<option value="${p.id}" ${prefillPropertyId && String(prefillPropertyId) === String(p.id) ? 'selected' : ''}>Blk ${p.block} Lot ${p.lot}</option>`
    ).join('');

    // Build catalog options (only active, non-dues services)
    const catalogOptions = st.catalog.map(c =>
        `<option value="${c.id}" data-price="${c.unit_amount}">${this.sanitizeHTML(c.name)} — ₱${App._fmtNum(c.unit_amount)}</option>`
    ).join('');

    const html = `
        <div class="modal fade" id="ps-assign-modal" tabindex="-1" aria-labelledby="ps-assign-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="ps-assign-title"><i class="bi bi-plus-circle me-2"></i>Assign Service to Property</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="ps-assign-form" novalidate>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="ps-assign-property" class="form-label">Property <span class="text-danger" aria-hidden="true">*</span></label>
                                <select id="ps-assign-property" class="form-select" name="property_id" required aria-required="true">
                                    <option value="">— Select Property —</option>
                                    ${propOptions}
                                </select>
                                <div class="invalid-feedback">Please select a property.</div>
                            </div>
                            <div class="mb-3">
                                <label for="ps-assign-product" class="form-label">Service / Product <span class="text-danger" aria-hidden="true">*</span></label>
                                <select id="ps-assign-product" class="form-select" name="product_id" required aria-required="true">
                                    <option value="">— Select Service —</option>
                                    ${catalogOptions}
                                </select>
                                <div class="invalid-feedback">Please select a service.</div>
                            </div>
                            <div class="mb-3">
                                <label for="ps-assign-start" class="form-label">Start Date <span class="text-danger" aria-hidden="true">*</span></label>
                                <input type="date" id="ps-assign-start" class="form-control" name="started_at" value="${new Date().toISOString().slice(0, 10)}" required aria-required="true">
                                <div class="invalid-feedback">Please enter a valid start date.</div>
                            </div>
                            <div class="mb-3">
                                <label for="ps-assign-override" class="form-label">Price Override (₱)</label>
                                <input type="number" id="ps-assign-override" class="form-control" name="override_amount" step="0.01" min="0" placeholder="Leave blank to use catalog price">
                                <small class="text-muted">Optional — overrides the catalog price for this property only.</small>
                            </div>
                            <div class="mb-3">
                                <label for="ps-assign-notes" class="form-label">Notes</label>
                                <textarea id="ps-assign-notes" class="form-control" name="notes" rows="2" maxlength="500"></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary" id="ps-assign-submit"><i class="bi bi-check-lg me-1"></i>Assign</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>`;

    document.getElementById('modal-container').innerHTML = html;
    const modal = new bootstrap.Modal(document.getElementById('ps-assign-modal'));

    document.getElementById('ps-assign-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.target;
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }

        const submitBtn = form.querySelector('#ps-assign-submit');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving…';

        const payload = {
            property_id: Number.parseInt(form.property_id.value, 10),
            product_id: Number.parseInt(form.product_id.value, 10),
            started_at: form.started_at.value,
            override_amount: form.override_amount.value || '',
            notes: form.notes.value
        };

        const result = await this.api('assign_property_service', payload, 'POST');
        if (result?.status === 'success') {
            modal.hide();
            this.showToast('Service assigned successfully.', 'success');
            await this._psRefreshCurrentView();
        } else {
            this.showToast(result?.message || 'Failed to assign service.', 'danger');
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Assign';
        }
    });

    modal.show();
};

// ── Edit Modal ────────────────────────────────────────────────────────────
App._psShowEditModal = async function(assignmentId, propertyId) {
    // Fetch current data
    const result = await this.api('get_property_services', { property_id: propertyId }, 'GET');
    if (result?.status !== 'success') {
        this.showToast('Failed to load assignment details.', 'danger');
        return;
    }

    const item = (result.data || []).find(d => d.id === assignmentId);
    if (!item) {
        this.showToast('Assignment not found.', 'danger');
        return;
    }

    const html = `
        <div class="modal fade" id="ps-edit-modal" tabindex="-1" aria-labelledby="ps-edit-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="ps-edit-title"><i class="bi bi-pencil me-2"></i>Edit Assignment: ${this.sanitizeHTML(item.product_name)}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="ps-edit-form" novalidate>
                        <input type="hidden" name="id" value="${item.id}">
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label fw-semibold">Service</label>
                                <p class="form-control-plaintext">${this.sanitizeHTML(item.product_name)} <small class="text-muted">(${this.sanitizeHTML(item.product_code)})</small></p>
                            </div>
                            <div class="mb-3">
                                <label for="ps-edit-status" class="form-label">Status <span class="text-danger" aria-hidden="true">*</span></label>
                                <select id="ps-edit-status" class="form-select" name="status" required aria-required="true">
                                    ${Object.entries(PS_STATUS_BADGES).map(([k, v]) =>
                                        `<option value="${k}" ${item.status === k ? 'selected' : ''}>${v.label}</option>`
                                    ).join('')}
                                </select>
                            </div>
                            <div class="mb-3">
                                <label for="ps-edit-override" class="form-label">Price Override (₱)</label>
                                <input type="number" id="ps-edit-override" class="form-control" name="override_amount" step="0.01" min="0" value="${item.override_amount ?? ''}" placeholder="Catalog: ₱${App._fmtNum(item.catalog_price)}">
                                <small class="text-muted">Leave blank to use catalog price (₱${App._fmtNum(item.catalog_price)}).</small>
                            </div>
                            <div class="mb-3">
                                <label for="ps-edit-notes" class="form-label">Notes</label>
                                <textarea id="ps-edit-notes" class="form-control" name="notes" rows="2" maxlength="500">${this.sanitizeHTML(item.notes || '')}</textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary" id="ps-edit-submit"><i class="bi bi-check-lg me-1"></i>Update</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>`;

    document.getElementById('modal-container').innerHTML = html;
    const modal = new bootstrap.Modal(document.getElementById('ps-edit-modal'));

    document.getElementById('ps-edit-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.target;

        const submitBtn = form.querySelector('#ps-edit-submit');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving…';

        const payload = {
            id: Number.parseInt(form.id.value, 10),
            status: form.status.value,
            override_amount: form.override_amount.value || '',
            notes: form.notes.value
        };

        const result = await this.api('update_property_service', payload, 'POST');
        if (result?.status === 'success') {
            modal.hide();
            this.showToast('Assignment updated.', 'success');
            await this._psRefreshCurrentView();
        } else {
            this.showToast(result?.message || 'Failed to update assignment.', 'danger');
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Update';
        }
    });

    modal.show();
};

// ── Remove Confirmation ───────────────────────────────────────────────────
App._psConfirmRemove = function(assignmentId, serviceName, container) {
    const html = `
        <div class="modal fade" id="ps-remove-modal" tabindex="-1" aria-labelledby="ps-remove-title" aria-hidden="true">
            <div class="modal-dialog modal-sm">
                <div class="modal-content">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title" id="ps-remove-title"><i class="bi bi-trash me-2"></i>Remove Assignment</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>Are you sure you want to remove <strong>${this.sanitizeHTML(serviceName)}</strong>?</p>
                        <p class="text-muted small mb-0">This cannot be undone. If the service has been invoiced, you must cancel it instead.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="ps-remove-confirm"><i class="bi bi-trash me-1"></i>Remove</button>
                    </div>
                </div>
            </div>
        </div>`;

    document.getElementById('modal-container').innerHTML = html;
    const modal = new bootstrap.Modal(document.getElementById('ps-remove-modal'));

    document.getElementById('ps-remove-confirm').addEventListener('click', async () => {
        const btn = document.getElementById('ps-remove-confirm');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Removing…';

        const result = await this.api('remove_property_service', { id: assignmentId }, 'POST');
        if (result?.status === 'success') {
            modal.hide();
            this.showToast('Assignment removed.', 'success');
            await this._psRefreshCurrentView();
        } else {
            this.showToast(result?.message || 'Failed to remove assignment.', 'danger');
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-trash me-1"></i>Remove';
        }
    });

    modal.show();
};

// ── Refresh helper — re-renders current view after mutations ──────────────
App._psRefreshCurrentView = async function() {
    const mainContent = document.getElementById('main-content');
    if (mainContent && window.location.hash.includes('property_services')) {
        await this.renderPropertyServicesPage(mainContent);
    }
};

// ── Property Details: Services Card ───────────────────────────────────────
/**
 * Renders a "Services" card for the property details page.
 * Call as: App._psRenderPropertyCard(propertyId)
 * Returns HTML string.
 */
App._psRenderPropertyCard = async function(propertyId) {
    const canEdit = this.hasAccess('property_services_edit');

    const result = await this.api('get_property_services', { property_id: propertyId }, 'GET');
    const services = result?.status === 'success' ? (result.data || []) : [];

    let body = '';
    if (services.length === 0) {
        body = `<div class="text-center text-muted py-3">
            <i class="bi bi-link-45deg d-block mb-1" style="font-size:1.5rem"></i>
            <small>No services assigned.</small>
        </div>`;
    } else {
        body = `<div class="list-group list-group-flush">
            ${services.map(s => {
                const badge = PS_STATUS_BADGES[s.status] || PS_STATUS_BADGES.active;
                const price = s.override_amount != null
                    ? `₱${App._fmtNum(s.override_amount)}`
                    : `₱${App._fmtNum(s.catalog_price)}`;
                return `<div class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <div>
                        <span class="fw-semibold">${App.sanitizeHTML(s.product_name)}</span>
                        <br><small class="text-muted">${price} · ${s.is_recurring === '1' || s.is_recurring === 1 ? s.recurrence_interval || 'recurring' : 'one-time'}</small>
                    </div>
                    <span class="badge ${badge.cls}">${badge.label}</span>
                </div>`;
            }).join('')}
        </div>`;
    }

    return `<div class="card shadow-sm h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong><i class="bi bi-link-45deg me-2"></i>Services</strong>
            ${canEdit ? `<button class="btn btn-sm btn-outline-primary ps-prop-assign-btn" data-property="${propertyId}" title="Assign new service" aria-label="Assign a service to this property"><i class="bi bi-plus-lg"></i></button>` : ''}
        </div>
        <div class="card-body p-0">${body}</div>
    </div>`;
};

// ── POS: Other Services Section ───────────────────────────────────────────
/**
 * Builds the "Other Services" button HTML for POS Step 2.
 * Returns HTML string of buttons for non-core services in the catalog.
 */
App._psBuildPosServiceButtons = function() {
    const st = this.propertyServicesState;
    const coreCategories = ['dues', 'bond'];
    const excludedCodes = ['MEMBERSHIP_FEE', 'BOND_NR_INTERIOR', 'BOND_NR_EXTERIOR', 'CAR_STICKER'];
    const services = st.catalog.filter(c =>
        !coreCategories.includes(c.category) && c.status === 'active' && !excludedCodes.includes(c.code) && String(c.has_variants) !== '1'
    );

    // Car sticker button — always available if CAR_STICKER product exists and is active
    const csProduct = st.catalog.find(c => c.code === 'CAR_STICKER' && c.status === 'active');
    const carStickerBtn = csProduct ? `<button type="button" class="btn btn-outline-secondary btn-sm w-100 text-start mb-1 pos-tx-btn" data-type="car_sticker">
        <i class="bi bi-car-front-fill me-2"></i><strong>${App.sanitizeHTML(csProduct.name)}</strong>
        <span class="badge ms-1" style="background:var(--brand-primary);color:var(--brand-on-primary);font-size:0.6rem">OR</span>
        <br><small class="text-muted">${App.sanitizeHTML(csProduct.description || 'Vehicle sticker fee')}</small>
    </button>` : '';

    const catalogBtns = services.map(s => `<button type="button" class="btn btn-outline-secondary btn-sm w-100 text-start mb-1 pos-tx-btn pos-service-btn" data-type="service" data-product-id="${s.id}" data-product-name="${App.sanitizeHTML(s.name)}" data-product-price="${s.unit_amount}">
        <i class="bi bi-tag me-2"></i><strong>${App.sanitizeHTML(s.name)}</strong>
        <span class="badge ms-1" style="background:var(--brand-primary);color:var(--brand-on-primary);font-size:0.6rem">OR</span>
        <br><small class="text-muted">₱${App._fmtNum(s.unit_amount)}</small>
    </button>`).join('');

    return `<div class="border-top mt-2 pt-2">
        <small class="text-muted fw-semibold d-block mb-1"><i class="bi bi-tags me-1"></i>Other Services</small>
        ${carStickerBtn}
        ${catalogBtns}
    </div>`;
};
