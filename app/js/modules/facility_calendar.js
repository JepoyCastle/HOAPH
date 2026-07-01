/**
 * Facility Calendar Module
 *
 * Extends the existing bookings page with:
 *  - Facility management (CRUD for venues)
 *  - Blocked dates management
 *  - Availability checker
 *  - Enhanced calendar with facility colors
 */

// ── State ──────────────────────────────────────────────────────────────────
App.facilityState = {
    allFacilities: [],
    loaded: false,
    selectedFacility: ''
};

// ── Load Facilities ────────────────────────────────────────────────────────
App._facilityLoadAll = async function(force) {
    if (this.facilityState.loaded && !force) return this.facilityState.allFacilities;
    const result = await this.api('get_facilities', { include_inactive: '1' }, 'GET', false);
    if (result) {
        this.facilityState.allFacilities = result.data || [];
        this.facilityState.loaded = true;
    }
    return this.facilityState.allFacilities;
};

// ── Render Facility Management Page ────────────────────────────────────────
App.renderFacilityManagementPage = async function(container) {
    if (!this.hasAccess('bookings')) return this.renderAccessDenied(container);
    if (!this.isModuleEnabled('bookings')) return this.renderModuleDisabled(container, 'bookings');

    const canManage = this.hasAccess('settings_edit');

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <div>
                <h1 class="h3 mb-0"><i class="bi bi-buildings me-2"></i>Facility Management</h1>
                <small class="text-muted">Configure venues, rates, and blocked dates</small>
            </div>
            <div class="d-flex gap-2">
                ${canManage ? `<button class="btn btn-primary btn-sm" id="fac-add-btn"><i class="bi bi-plus-circle me-1"></i>Add Facility</button>` : ''}
                <button class="btn btn-outline-secondary btn-sm" id="fac-check-avail-btn"><i class="bi bi-calendar-check me-1"></i>Check Availability</button>
            </div>
        </div>

        <div id="fac-content" role="region" aria-label="Facility list">
            <div class="text-center py-5"><div class="spinner-border text-success" role="status"><span class="visually-hidden">Loading facilities...</span></div></div>
        </div>`;

    const facilities = await this._facilityLoadAll(true);
    this._facilityRenderList(container, facilities);

    container.querySelector('#fac-add-btn')?.addEventListener('click', () => this._facilityShowFormModal());
    container.querySelector('#fac-check-avail-btn')?.addEventListener('click', () => this._facilityShowAvailabilityModal());
};

// ── Render Facility Cards ──────────────────────────────────────────────────
App._facilityRenderList = function(container, facilities) {
    const contentEl = container.querySelector('#fac-content');
    if (!contentEl) return;
    const canManage = this.hasAccess('settings_edit');

    if (!facilities || facilities.length === 0) {
        contentEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-buildings fs-1 d-block mb-2"></i><p class="mb-1">No facilities configured yet.</p><small>Add a facility to get started with bookings.</small></div>`;
        return;
    }

    contentEl.innerHTML = `
        <div class="row g-3">
            ${facilities.map(f => `
                <div class="col-md-6 col-lg-4">
                    <div class="card shadow-sm border-0 h-100" style="border-left: 4px solid ${this.sanitizeHTML(f.color || '#10b981')} !important">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <h6 class="card-title mb-0">${this.sanitizeHTML(f.name)}</h6>
                                <span class="badge ${Number(f.is_active) === 1 ? 'bg-success' : 'bg-secondary'}">${Number(f.is_active) === 1 ? 'Active' : 'Inactive'}</span>
                            </div>
                            ${f.description ? `<p class="text-muted small mb-2">${this.sanitizeHTML(f.description)}</p>` : ''}
                            <div class="row g-1 mb-2 small">
                                <div class="col-6"><i class="bi bi-people me-1"></i>Capacity: ${f.capacity || '-'}</div>
                                <div class="col-6"><i class="bi bi-clock me-1"></i>${this.sanitizeHTML(f.operating_hours_from || '08:00')} – ${this.sanitizeHTML(f.operating_hours_to || '18:00')}</div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 small mb-2">
                                ${f.hourly_rate > 0 ? `<span class="badge bg-light text-dark border">Hourly: ${this.formatCurrency(f.hourly_rate)}</span>` : ''}
                                ${f.half_day_rate > 0 ? `<span class="badge bg-light text-dark border">Half-day: ${this.formatCurrency(f.half_day_rate)}</span>` : ''}
                                ${f.full_day_rate > 0 ? `<span class="badge bg-light text-dark border">Full-day: ${this.formatCurrency(f.full_day_rate)}</span>` : ''}
                                ${f.deposit_amount > 0 ? `<span class="badge bg-warning bg-opacity-25 text-dark border border-warning">Deposit: ${this.formatCurrency(f.deposit_amount)}</span>` : ''}
                            </div>
                        </div>
                        ${canManage ? `
                        <div class="card-footer bg-transparent d-flex justify-content-end gap-1 py-1">
                            <button class="btn btn-sm btn-outline-primary fac-edit-btn" data-id="${f.id}" title="Edit Facility" aria-label="Edit Facility"><i class="bi bi-pencil"></i></button>
                            <button class="btn btn-sm btn-outline-warning fac-block-btn" data-id="${f.id}" data-name="${this.sanitizeHTML(f.name)}" title="Manage Blocked Dates" aria-label="Manage Blocked Dates"><i class="bi bi-calendar-x"></i></button>
                        </div>` : ''}
                    </div>
                </div>
            `).join('')}
        </div>`;

    contentEl.querySelectorAll('.fac-edit-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const fac = facilities.find(f => String(f.id) === String(btn.dataset.id));
            if (fac) this._facilityShowFormModal(fac);
        });
    });

    contentEl.querySelectorAll('.fac-block-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            this._facilityShowBlockedDatesModal(Number.parseInt(btn.dataset.id), btn.dataset.name);
        });
    });
};

// ── Facility Form Modal (Create/Edit) ──────────────────────────────────────
App._facilityShowFormModal = function(existing) {
    const isEdit = !!existing;
    const f = existing || {};

    const modalHtml = `
        <div class="modal fade" id="fac-form-modal" tabindex="-1" aria-labelledby="fac-form-title" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="fac-form-title"><i class="bi bi-buildings me-2"></i>${isEdit ? 'Edit' : 'Add'} Facility</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="fac-form">
                        <div class="modal-body">
                            ${isEdit ? `<input type="hidden" name="id" value="${f.id}">` : ''}
                            <div class="row g-3">
                                <div class="col-md-8">
                                    <label for="fac-name" class="form-label">Facility Name <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="text" id="fac-name" name="name" class="form-control" value="${this.sanitizeHTML(f.name || '')}" required aria-required="true" maxlength="100">
                                </div>
                                <div class="col-md-4">
                                    <label for="fac-capacity" class="form-label">Capacity <span class="text-danger" aria-hidden="true">*</span></label>
                                    <input type="number" id="fac-capacity" name="capacity" class="form-control" value="${f.capacity || ''}" min="1" required aria-required="true">
                                </div>
                                <div class="col-12">
                                    <label for="fac-desc" class="form-label">Description <small class="text-muted">(optional)</small></label>
                                    <textarea id="fac-desc" name="description" class="form-control" rows="2" maxlength="500">${this.sanitizeHTML(f.description || '')}</textarea>
                                </div>
                                <div class="col-md-3">
                                    <label for="fac-hourly" class="form-label">Hourly Rate</label>
                                    <input type="number" id="fac-hourly" name="hourly_rate" class="form-control" value="${f.hourly_rate || '0.00'}" min="0" step="0.01">
                                </div>
                                <div class="col-md-3">
                                    <label for="fac-halfday" class="form-label">Half-Day Rate</label>
                                    <input type="number" id="fac-halfday" name="half_day_rate" class="form-control" value="${f.half_day_rate || '0.00'}" min="0" step="0.01">
                                </div>
                                <div class="col-md-3">
                                    <label for="fac-fullday" class="form-label">Full-Day Rate</label>
                                    <input type="number" id="fac-fullday" name="full_day_rate" class="form-control" value="${f.full_day_rate || '0.00'}" min="0" step="0.01">
                                </div>
                                <div class="col-md-3">
                                    <label for="fac-deposit" class="form-label">Deposit</label>
                                    <input type="number" id="fac-deposit" name="deposit_amount" class="form-control" value="${f.deposit_amount || '0.00'}" min="0" step="0.01">
                                </div>
                                <div class="col-md-4">
                                    <label for="fac-advance" class="form-label">Min Advance Hours</label>
                                    <input type="number" id="fac-advance" name="min_advance_hours" class="form-control" value="${f.min_advance_hours || 24}" min="0">
                                </div>
                                <div class="col-md-4">
                                    <label for="fac-hours-from" class="form-label">Operating From</label>
                                    <input type="time" id="fac-hours-from" name="operating_hours_from" class="form-control" value="${this.sanitizeHTML(f.operating_hours_from || '08:00')}">
                                </div>
                                <div class="col-md-4">
                                    <label for="fac-hours-to" class="form-label">Operating To</label>
                                    <input type="time" id="fac-hours-to" name="operating_hours_to" class="form-control" value="${this.sanitizeHTML(f.operating_hours_to || '18:00')}">
                                </div>
                                <div class="col-md-4">
                                    <label for="fac-color" class="form-label">Calendar Color</label>
                                    <input type="color" id="fac-color" name="color" class="form-control form-control-color" value="${f.color || '#10b981'}">
                                </div>
                                <div class="col-md-4">
                                    <label for="fac-active" class="form-label">Status</label>
                                    <select id="fac-active" name="is_active" class="form-select">
                                        <option value="1" ${f.is_active != 0 ? 'selected' : ''}>Active</option>
                                        <option value="0" ${Number(f.is_active) === 0 ? 'selected' : ''}>Inactive</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label for="fac-rules" class="form-label">Rules & Guidelines <small class="text-muted">(optional)</small></label>
                                    <textarea id="fac-rules" name="rules" class="form-control" rows="3" maxlength="2000">${this.sanitizeHTML(f.rules || '')}</textarea>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>${isEdit ? 'Update' : 'Create'}</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>`;

    const el = document.getElementById('fac-form-modal');
    if (el) el.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('fac-form-modal'));
    modal.show();

    document.getElementById('fac-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const payload = Object.fromEntries(new FormData(e.target));
        const res = await this.api('manage_facility', payload);
        if (res) {
            modal.hide();
            this.showToast(res.message || 'Facility saved.', 'success');
            this.facilityState.loaded = false;
            this.router();
        }
    });
};

// ── Blocked Dates Modal ────────────────────────────────────────────────────
App._facilityShowBlockedDatesModal = async function(facilityId, facilityName) {
    // Fetch availability info to get existing blocked dates
    const today = new Date().toISOString().slice(0, 10);
    const future = new Date(Date.now() + 365 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
    const result = await this.api('check_booking_availability', {
        facility_id: facilityId,
        start_time: today + ' 00:00:00',
        end_time: future + ' 23:59:59'
    }, 'GET', false);

    const blockedDates = result?.blocked_dates || [];

    const modalHtml = `
        <div class="modal fade" id="fac-blocked-modal" tabindex="-1" aria-labelledby="fac-blocked-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="fac-blocked-title"><i class="bi bi-calendar-x me-2"></i>Blocked Dates: ${this.sanitizeHTML(facilityName)}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="fac-block-date" class="form-label">Add Blocked Date</label>
                            <div class="input-group">
                                <input type="date" id="fac-block-date" class="form-control" min="${today}">
                                <label for="fac-block-reason" class="visually-hidden">Reason (optional)</label>
                                <input type="text" id="fac-block-reason" class="form-control" placeholder="Reason (optional)" maxlength="200">
                                <button class="btn btn-primary" id="fac-add-blocked" type="button" aria-label="Add blocked date"><i class="bi bi-plus"></i></button>
                            </div>
                        </div>
                        <h6 class="mb-2">Currently Blocked</h6>
                        <div id="fac-blocked-list">
                            ${blockedDates.length === 0
                                ? '<p class="text-muted small">No blocked dates.</p>'
                                : `<div class="list-group list-group-flush">${blockedDates.map(d => `
                                    <div class="list-group-item d-flex justify-content-between align-items-center py-2">
                                        <span><i class="bi bi-calendar-x me-1 text-danger"></i>${this.sanitizeHTML(d)}</span>
                                        <button class="btn btn-sm btn-outline-danger fac-unblock-btn" data-date="${this.sanitizeHTML(d)}" title="Remove" aria-label="Remove blocked date"><i class="bi bi-x"></i></button>
                                    </div>
                                `).join('')}</div>`}
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    const el = document.getElementById('fac-blocked-modal');
    if (el) el.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('fac-blocked-modal'));
    modal.show();

    // Add blocked date
    document.getElementById('fac-add-blocked')?.addEventListener('click', async () => {
        const date = document.getElementById('fac-block-date').value;
        const reason = document.getElementById('fac-block-reason').value.trim();
        if (!date) return this.showToast('Please select a date.', 'warning');

        const res = await this.api('block_facility_dates', {
            facility_id: facilityId, blocked_date: date, reason, action: 'add'
        });
        if (res) {
            this.showToast(res.message || 'Date blocked.', 'success');
            modal.hide();
            this._facilityShowBlockedDatesModal(facilityId, facilityName);
        }
    });

    // Remove blocked date
    document.querySelectorAll('.fac-unblock-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const res = await this.api('block_facility_dates', {
                facility_id: facilityId, blocked_date: btn.dataset.date, action: 'remove'
            });
            if (res) {
                this.showToast(res.message || 'Date unblocked.', 'success');
                modal.hide();
                this._facilityShowBlockedDatesModal(facilityId, facilityName);
            }
        });
    });
};

// ── Availability Checker Modal ─────────────────────────────────────────────
App._facilityShowAvailabilityModal = async function() {
    const facilities = await this._facilityLoadAll();

    const modalHtml = `
        <div class="modal fade" id="fac-avail-modal" tabindex="-1" aria-labelledby="fac-avail-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="fac-avail-title"><i class="bi bi-calendar-check me-2"></i>Check Availability</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3 mb-3">
                            <div class="col-12">
                                <label for="fac-avail-id" class="form-label">Facility</label>
                                <select id="fac-avail-id" class="form-select" aria-label="Select facility">
                                    <option value="">All Facilities</option>
                                    ${facilities.filter(f => Number(f.is_active) === 1).map(f => `<option value="${f.id}">${this.sanitizeHTML(f.name)}</option>`).join('')}
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="fac-avail-start" class="form-label">Start <span class="text-danger" aria-hidden="true">*</span></label>
                                <input type="datetime-local" id="fac-avail-start" class="form-control" required aria-required="true">
                            </div>
                            <div class="col-md-6">
                                <label for="fac-avail-end" class="form-label">End <span class="text-danger" aria-hidden="true">*</span></label>
                                <input type="datetime-local" id="fac-avail-end" class="form-control" required aria-required="true">
                            </div>
                        </div>
                        <button class="btn btn-primary w-100 mb-3" id="fac-avail-check"><i class="bi bi-search me-1"></i>Check</button>
                        <div id="fac-avail-result"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>`;

    const el = document.getElementById('fac-avail-modal');
    if (el) el.remove();
    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
    new bootstrap.Modal(document.getElementById('fac-avail-modal')).show();

    document.getElementById('fac-avail-check')?.addEventListener('click', async () => {
        const startTime = document.getElementById('fac-avail-start').value;
        const endTime = document.getElementById('fac-avail-end').value;
        const facilityId = document.getElementById('fac-avail-id').value;
        const resultEl = document.getElementById('fac-avail-result');

        if (!startTime || !endTime) {
            resultEl.innerHTML = '<div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-1"></i>Please select both start and end times.</div>';
            return;
        }

        const params = { start_time: startTime.replace('T', ' '), end_time: endTime.replace('T', ' ') };
        if (facilityId) params.facility_id = facilityId;

        const res = await this.api('check_booking_availability', params, 'GET');
        if (!res) return;

        if (res.available) {
            resultEl.innerHTML = '<div class="alert alert-success"><i class="bi bi-check-circle-fill me-2"></i>The selected time slot is <strong>available</strong>!</div>';
        } else {
            let conflictHtml = '';
            if (res.conflicts && res.conflicts.length) {
                conflictHtml = `<h6 class="mt-2 mb-1">Conflicts:</h6><ul class="list-unstyled small">${res.conflicts.map(c =>
                    `<li class="mb-1"><i class="bi bi-x-circle text-danger me-1"></i>${this.sanitizeHTML(c.title || '')} (${this.sanitizeHTML(c.start_time)} — ${this.sanitizeHTML(c.end_time)})</li>`
                ).join('')}</ul>`;
            }
            resultEl.innerHTML = `<div class="alert alert-danger"><i class="bi bi-x-circle-fill me-2"></i>The selected time slot is <strong>not available</strong>.${conflictHtml}</div>`;
        }
    });
};
