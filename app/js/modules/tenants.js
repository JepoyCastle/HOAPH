// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Tenants list and CSV export.
 */
App.renderTenantsPage = async function (container) {
                if (!this.isModuleEnabled('tenants')) return this.renderModuleDisabled(container, 'tenants');
                if (!this.hasAccess('tenants')) return this.renderAccessDenied(container);

                const filterStatus = this.tenantsState.filterStatus || 'all';
                const [data, propsData] = await Promise.all([
                    this.api('get_data', { type: 'tenants' }, 'GET'),
                    this.api('get_data', { type: 'properties_for_forms' }, 'GET')
                ]);
                if (!data) return;

                const allTenants = data.data || [];
                let tenantsData = allTenants;
                if (filterStatus !== 'all') {
                    tenantsData = tenantsData.filter(t => t.status === filterStatus);
                }
                this.tenantsState.allData = tenantsData;

                // Lease-expiry helper: whole days until lease_end (null if no/invalid date).
                const daysUntil = (d) => {
                    if (!d) return null;
                    const end = new Date(String(d) + 'T00:00:00');
                    if (isNaN(end.getTime())) return null;
                    const today = new Date(); today.setHours(0, 0, 0, 0);
                    return Math.round((end - today) / 86400000);
                };
                // Summary stats over the full tenant population (ignores the status filter).
                const statTotal    = allTenants.length;
                const statActive   = allTenants.filter(t => (t.status || 'active') === 'active').length;
                const statExpiring = allTenants.filter(t => { const n = daysUntil(t.lease_end); return n !== null && n >= 0 && n <= 30; }).length;
                const statExpired  = allTenants.filter(t => { const n = daysUntil(t.lease_end); return n !== null && n < 0; }).length;

                const propertyOptions = this.buildPropertyOptions(propsData?.data || []);

                const columnConfig = {
                    first_name: { header: 'First Name', tooltip: 'Tenant first name', defaultVisible: true },
                    last_name: { header: 'Last Name', tooltip: 'Tenant last name', defaultVisible: true },
                    email: { header: 'Email', tooltip: 'Email address', defaultVisible: true },
                    phone: { header: 'Phone', tooltip: 'Contact phone number', defaultVisible: true },
                    property_label: {
                        header: 'Property',
                        tooltip: 'Property being rented',
                        defaultVisible: true,
                        formatter: (val, item) => {
                            if (!val) return '<span class="text-muted">Unassigned</span>';
                            return `<a href="#/property/${item.property_id}" class="badge bg-primary bg-opacity-10 text-primary text-decoration-none">${val}</a>`;
                        }
                    },
                    owner_name: {
                        header: 'Owner',
                        tooltip: 'Property owner',
                        defaultVisible: true,
                        // @ts-ignore
                        formatter: (val, item) => {
                            const name = ((item.owner_first_name || '') + ' ' + (item.owner_last_name || '')).trim();
                            return name || '<span class="text-muted">\u2014</span>';
                        }
                    },
                    lease_start: { header: 'Lease Start', tooltip: 'Lease start date', defaultVisible: true },
                    lease_end: {
                        header: 'Lease End',
                        tooltip: 'Lease end date',
                        defaultVisible: true,
                        formatter: (val) => {
                            if (!val) return '<span class="text-muted">—</span>';
                            const n = daysUntil(val);
                            const safe = this.sanitizeHTML(val);
                            if (n === null) return safe;
                            if (n < 0) return `${safe} <span class="badge bg-danger ms-1">Expired</span>`;
                            if (n <= 30) return `${safe} <span class="badge bg-warning text-dark ms-1">${n}d left</span>`;
                            return safe;
                        }
                    },
                    monthly_rent: {
                        header: 'Monthly Rent',
                        tooltip: 'Monthly rent amount',
                        defaultVisible: true,
                        formatter: (val) => val ? this.formatCurrency(val) : '<span class="text-muted">\u2014</span>'
                    },
                    status: {
                        header: 'Status',
                        tooltip: 'Tenant status',
                        defaultVisible: true,
                        formatter: (val) => {
                            const map = { active: 'bg-success', inactive: 'bg-secondary', expired: 'bg-warning' };
                            return `<span class="badge ${map[val] || 'bg-secondary'}">${(val || 'active').charAt(0).toUpperCase() + (val || 'active').slice(1)}</span>`;
                        }
                    }
                };

                const customHeaderHTML = `
                    <div class="col-md-3 ms-auto">
                        <label class="form-label form-label-sm">Filter by Status</label>
                        <select id="tenant-status-filter" class="form-select form-select-sm">
                            <option value="all" ${filterStatus === 'all' ? 'selected' : ''}>All</option>
                            <option value="active" ${filterStatus === 'active' ? 'selected' : ''}>Active</option>
                            <option value="inactive" ${filterStatus === 'inactive' ? 'selected' : ''}>Inactive</option>
                            <option value="expired" ${filterStatus === 'expired' ? 'selected' : ''}>Expired</option>
                        </select>
                    </div>`;

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 flex-wrap gap-2">
                        <h1 class="h3 mb-0">Tenant / Renter Management</h1>
                        <div class="d-flex gap-2">
                            <button class="btn btn-outline-secondary btn-sm" id="tenant-export-csv-btn"><i class="bi bi-download me-1"></i>Export CSV</button>
                            <button class="btn btn-primary btn-sm add-tenant-btn"><i class="bi bi-plus-circle me-1"></i>Add New</button>
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6 col-md-3"><div class="card text-center h-100"><div class="card-body py-2"><div class="fs-4 fw-bold">${statTotal}</div><small class="text-muted">Total Tenants</small></div></div></div>
                        <div class="col-6 col-md-3"><div class="card text-center h-100 border-success"><div class="card-body py-2"><div class="fs-4 fw-bold text-success">${statActive}</div><small class="text-muted">Active</small></div></div></div>
                        <div class="col-6 col-md-3"><div class="card text-center h-100 border-warning"><div class="card-body py-2"><div class="fs-4 fw-bold text-warning">${statExpiring}</div><small class="text-muted">Expiring ≤ 30d</small></div></div></div>
                        <div class="col-6 col-md-3"><div class="card text-center h-100 border-danger"><div class="card-body py-2"><div class="fs-4 fw-bold text-danger">${statExpired}</div><small class="text-muted">Lease Expired</small></div></div></div>
                    </div>
                    <div id="generic-crud-container"></div>`;

                await this.renderGenericCRUD(document.getElementById('generic-crud-container'), {
                    type: 'tenants',
                    state: this.tenantsState,
                    title: '',
                    columnConfig: columnConfig,
                    customHeader: customHeaderHTML,
                    addButton: false,
                    enableBulkDelete: true,
                    // @ts-ignore
                    actionColumnRenderer: t => {
                        let b = '';
                        if (this.hasAccess('tenants_edit')) b += `<button class="btn btn-sm btn-outline-primary edit-btn me-1" title="Edit"><i class="bi bi-pencil"></i></button>`;
                        if (this.hasAccess('tenants_delete')) b += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>`;
                        return b || '<span class="text-muted small">View only</span>';
                    },
                    modalRenderer: async () => {
                        if (document.getElementById('tenants-modal')) return;
                        document.getElementById('modal-container').innerHTML += `
                        <div class="modal fade" id="tenants-modal" tabindex="-1">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title" id="tenants-modal-title">Tenant Details</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <form id="tenants-form">
                                        <div class="modal-body">
                                            <input type="hidden" name="id">
                                            <div class="row">
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">First Name</label>
                                                    <input type="text" class="form-control" name="first_name" required>
                                                </div>
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">Last Name</label>
                                                    <input type="text" class="form-control" name="last_name" required>
                                                </div>
                                            </div>
                                            <div class="row">
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">Email</label>
                                                    <input type="email" class="form-control" name="email">
                                                </div>
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">Phone</label>
                                                    <input type="tel" class="form-control" name="phone">
                                                </div>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label">Property</label>
                                                <select class="form-select" name="property_id">
                                                    <option value="">-- No property assigned --</option>
                                                    ${propertyOptions}
                                                </select>
                                            </div>
                                            <div class="row">
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">Lease Start</label>
                                                    <input type="date" class="form-control" name="lease_start">
                                                </div>
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">Lease End</label>
                                                    <input type="date" class="form-control" name="lease_end">
                                                </div>
                                            </div>
                                            <div class="row">
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">Monthly Rent</label>
                                                    <input type="number" class="form-control" name="monthly_rent" step="0.01" min="0">
                                                </div>
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label">Status</label>
                                                    <select class="form-select" name="status" required>
                                                        <option value="active">Active</option>
                                                        <option value="inactive">Inactive</option>
                                                        <option value="expired">Expired</option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label">Notes</label>
                                                <textarea class="form-control" name="notes" rows="2"></textarea>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                            <button type="submit" class="btn btn-primary">Save</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>`;
                    },
                    formSubmitHandler: this.handleSaveTenant.bind(this)
                });

                container.querySelector('.add-tenant-btn').addEventListener('click', () => {
                    const form = document.getElementById('tenants-form');
                    if (form) {
                        // @ts-ignore
                        form.reset();
                        // @ts-ignore
                        form.querySelector('input[name="id"]').value = '';
                        document.getElementById('tenants-modal-title').textContent = 'Add Tenant';
                        new bootstrap.Modal(document.getElementById('tenants-modal')).show();
                    }
                });

                // Export the currently displayed (status-filtered) tenants to CSV.
                container.querySelector('#tenant-export-csv-btn')?.addEventListener('click', () => {
                    const rows = this.tenantsState.allData || [];
                    if (!rows.length) { this.showNotification('No tenants to export.', 'warning'); return; }
                    const cols   = ['first_name', 'last_name', 'email', 'phone', 'property_label', 'owner_first_name', 'owner_last_name', 'lease_start', 'lease_end', 'monthly_rent', 'status'];
                    const header = ['First Name', 'Last Name', 'Email', 'Phone', 'Property', 'Owner First', 'Owner Last', 'Lease Start', 'Lease End', 'Monthly Rent', 'Status'];
                    const esc = (v) => { const s = (v === null || v === undefined) ? '' : String(v); return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; };
                    const csv = [header.join(',')].concat(rows.map(r => cols.map(c => esc(r[c])).join(','))).join('\r\n');
                    const blob = new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8;' });
                    const url = URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = `tenants_${new Date().toISOString().slice(0, 10)}.csv`;
                    document.body.appendChild(a); a.click(); a.remove();
                    URL.revokeObjectURL(url);
                });
            };

App.handleSaveTenant = async function (e) { return this.handleGenericFormSubmit(e, 'save_tenant', 'tenants-modal', 'tenants'); };
