// Extracted from app.js on 2026-09-14. Do not re-merge.
/**
 * Officer Users admin: list, modal, permissions, detail, bulk stub.
 */
App.renderUsersPage = async function (container) {
                if (!this.isModuleEnabled('users')) return this.renderModuleDisabled(container, 'users');
                if (!this.hasAccess('users')) return this.renderAccessDenied(container);
                await this.loadStateData('users', 'users');

                // Parse custom_permissions from JSON string if needed
                if (this.usersState?.allData) {
                    this.usersState.allData.forEach(u => {
                        if (typeof u.custom_permissions === 'string') {
                            try { u.custom_permissions = JSON.parse(u.custom_permissions); } catch(e) { u.custom_permissions = null; }
                        }
                    });
                }
                
                const moduleGroups = [
                    { group: 'General', modules: [
                        { key: 'dashboard', label: 'Dashboard', icon: 'house-door', actions: ['view'] },
                        { key: 'profile', label: 'My Profile', icon: 'person-badge', actions: ['view'] },
                    ]},
                    { group: 'Properties & Community', modules: [
                        { key: 'properties', label: 'Properties', icon: 'building', actions: ['view', 'edit'] },
                        { key: 'property', label: 'Property Details', icon: 'building-check', actions: ['view'] },
                        { key: 'owners', label: 'Homeowners', icon: 'people', actions: ['view', 'edit', 'delete'] },
                        { key: 'tenants', label: 'Tenants', icon: 'person-vcard', actions: ['view', 'edit', 'delete'] },
                        { key: 'tenant-management', label: 'Tenant Records', icon: 'person-lines-fill', actions: ['view', 'edit', 'delete'] },
                        { key: 'stickers', label: 'Car Stickers', icon: 'car-front-fill', actions: ['view', 'edit'] },
                        { key: 'concerns', label: 'Concerns', icon: 'chat-left-text', actions: ['view', 'edit', 'delete'] },
                        { key: 'violations', label: 'Violations', icon: 'exclamation-octagon', actions: ['view', 'edit', 'delete'] },
                        { key: 'documents', label: 'Documents', icon: 'folder-fill', actions: ['view', 'edit', 'delete'] },
                        { key: 'construction_permits', label: 'Construction Permits', icon: 'hammer', actions: ['view', 'edit', 'delete'] },
                    ]},
                    { group: 'Financials', modules: [
                        { key: 'pos', label: 'New Payment (POS)', icon: 'credit-card', actions: ['view'] },
                        { key: 'payments', label: 'Payments', icon: 'receipt-cutoff', actions: ['view', 'edit', 'delete'] },
                        { key: 'payment_proofs', label: 'Payment Proofs', icon: 'camera', actions: ['view', 'edit'] },
                        { key: 'expenses', label: 'Expenses', icon: 'wallet2', actions: ['view', 'edit', 'delete'] },
                        { key: 'budget', label: 'Budget', icon: 'clipboard-data', actions: ['view', 'edit', 'delete'] },
                        { key: 'refunds', label: 'Bond Refunds', icon: 'arrow-return-left', actions: ['view', 'edit'] },
                        { key: 'invoices', label: 'Invoices', icon: 'receipt', actions: ['view', 'edit', 'delete'] },
                        { key: 'fines', label: 'Fines', icon: 'cash-coin', actions: ['view', 'edit', 'delete'] },
                        { key: 'property-arrears', label: 'Property Arrears', icon: 'exclamation-diamond', actions: ['view', 'edit', 'delete'] },
                        { key: 'collection-tracking', label: 'Collection Tracking', icon: 'graph-up', actions: ['view', 'edit', 'delete'] },
                        { key: 'products_services', label: 'Products & Services', icon: 'tags', actions: ['view'] },
                        { key: 'discount_rules', label: 'Discounts', icon: 'percent', actions: ['view'] },
                        { key: 'dues_matrix', label: 'Dues Matrix', icon: 'grid-3x3', actions: ['view'] },
                    ]},
                    { group: 'Accounting', modules: [
                        { key: 'chart_of_accounts', label: 'Chart of Accounts', icon: 'journal-bookmark', actions: ['view', 'edit', 'delete'] },
                        { key: 'journal_entries', label: 'Journal Entries', icon: 'pencil-square', actions: ['view', 'edit', 'delete'] },
                        { key: 'fund_transfers', label: 'Fund Transfers', icon: 'arrow-left-right', actions: ['view', 'edit'] },
                        { key: 'transaction_history', label: 'General Ledger', icon: 'clock-history', actions: ['view'] },
                        { key: 'financial_reports', label: 'Financial Reports', icon: 'graph-up', actions: ['view'] },
                    ]},
                    { group: 'Communications', modules: [
                        { key: 'communications', label: 'Messages', icon: 'chat-dots-fill', actions: ['view'] },
                        { key: 'announcements', label: 'Announcements', icon: 'megaphone', actions: ['view', 'edit', 'delete'] },
                        { key: 'events', label: 'Events', icon: 'calendar-event', actions: ['view', 'edit', 'delete'] },
                        { key: 'letter_templates', label: 'Letter Templates', icon: 'envelope-paper', actions: ['view'] },
                        { key: 'weekly_reports', label: 'Weekly Reports', icon: 'journal-check', actions: ['view'] },
                    ]},
                    { group: 'Assets & Facilities', modules: [
                        { key: 'inventory', label: 'Inventory', icon: 'box-seam', actions: ['view', 'edit', 'delete'] },
                        { key: 'rentals', label: 'Rentals', icon: 'cart-check', actions: ['view'] },
                        { key: 'bookings', label: 'Facility Booking', icon: 'calendar-check', actions: ['view', 'edit', 'delete'] },
                        { key: 'maintenance', label: 'Maintenance', icon: 'tools', actions: ['view', 'edit', 'delete'] },
                    ]},
                    { group: 'Audit & Compliance', modules: [
                        { key: 'reports', label: 'Report Center', icon: 'file-earmark-text', actions: ['view'] },
                        { key: 'audit_log', label: 'Audit Trail', icon: 'clipboard2-data-fill', actions: ['view'] },
                        { key: 'audit_center', label: 'Audit Center', icon: 'shield-check', actions: ['view'] },
                    ]},
                    { group: 'Administration', modules: [
                        { key: 'users', label: 'User Management', icon: 'person-gear', actions: ['view', 'edit', 'delete'] },
                        { key: 'settings', label: 'System Settings', icon: 'gear-fill', actions: ['view', 'edit'] },
                        { key: 'guard_accounts', label: 'Guard Portal', icon: 'shield-lock', actions: ['view', 'edit', 'delete'] },
                        { key: 'portal_users', label: 'Portal Users', icon: 'people', actions: ['view'] },
                        { key: 'module_management', label: 'Module Management', icon: 'toggles', actions: ['view'] },
                        { key: 'backup_export', label: 'Backup & Export', icon: 'cloud-download', actions: ['view'] },
                        { key: 'portal_editor', label: 'Portal Editor', icon: 'palette', actions: ['view'] },
                        { key: 'tenant_health', label: 'Tenant Health', icon: 'activity', actions: ['view'] },
                        { key: 'approval_inbox', label: 'Approval Inbox', icon: 'inbox-fill', actions: ['view'] },
                        { key: 'impersonate_homeowner', label: 'Impersonate Homeowner', icon: 'person-badge', actions: ['view'] },
                        { key: 'bank_reconciliation', label: 'Bank Reconciliation', icon: 'bank2', actions: ['view', 'edit'] },
                    ]},
                ];
                this._moduleGroups = moduleGroups;
                // Flat list for backward compat
                const allModules = moduleGroups.flatMap(g => g.modules);
                this._allModules = allModules;

                // @ts-ignore
                const roleDefaults = this.getRoleTemplate('superadmin'); // get full list

                const columnConfig = { 
                    // @ts-ignore
                    avatar: { header: '', defaultVisible: true, formatter: (val, row) => {
                        if (row.avatar) return `<img src="${row.avatar}" class="rounded-circle" width="32" height="32" style="object-fit:cover;">`;
                        return `<div class="user-avatar-sm">${(row.first_name?.[0] || '').toUpperCase()}${(row.last_name?.[0] || '').toUpperCase()}</div>`;
                    }},
                    username: { header: 'Username', tooltip: 'Login username', defaultVisible: true },
                    first_name: { header: 'First Name', tooltip: 'User first name', defaultVisible: true },
                    last_name: { header: 'Last Name', tooltip: 'User last name', defaultVisible: true },
                    email: { header: 'Email', tooltip: 'User email address', defaultVisible: true, formatter: (val) => val || '<span class="text-muted">\u2014</span>' },
                    role: { header: 'Role', tooltip: 'Assigned system role', defaultVisible: true, formatter: (val) => `<span class="badge bg-${this.getUserRoleBadgeColor(val)}">${this.formatStatus(val)}</span>` },
                    otp_enabled: { header: 'OTP', tooltip: 'Two-factor authentication status', defaultVisible: true, formatter: (val) => Number(val) === 1 ? '<i class="bi bi-shield-check text-success"></i>' : '<i class="bi bi-shield-x text-muted"></i>' },
                    last_login_at: { header: 'Last Login', tooltip: 'Last login date and time', defaultVisible: true, formatter: (val) => val ? `<small>${new Date(val).toLocaleString()}</small>` : '<span class="text-muted">Never</span>' },
                    login_count: { header: 'Logins', tooltip: 'Total number of logins', defaultVisible: false },
                    status: { header: 'Status', tooltip: 'Account status (active/inactive)', defaultVisible: true, formatter: (val) => `<span class="badge bg-${App.getLookupBadgeColor('user_status', val)}">${App.getLookupLabel('user_status', val)}</span>` },
                    created_at: { header: 'Created', tooltip: 'Account creation date', defaultVisible: false, formatter: (val) => val ? new Date(val).toLocaleDateString() : '-' },
                };

                const summaryRenderer = (data) => {
                    const roles = data.reduce((acc, u) => { acc[u.role] = (acc[u.role] || 0) + 1; return acc; }, {});
                    const activeCount = data.filter(u => u.status === 'active').length;
                    const otpCount = data.filter(u => Number(u.otp_enabled) === 1).length;
                    const roleSummary = Object.entries(roles).map(([r, c]) => `<span class="badge bg-${this.getUserRoleBadgeColor(r)} me-1">${this.formatStatus(r)}: ${c}</span>`).join('');
                    return `<div class="d-flex flex-wrap align-items-center gap-3">
                        <strong>Total: ${data.length}</strong>
                        <span class="text-success"><i class="bi bi-check-circle me-1"></i>Active: ${activeCount}</span>
                        <span class="text-info"><i class="bi bi-shield-check me-1"></i>OTP: ${otpCount}</span>
                        <span class="ms-auto">${roleSummary}</span>
                    </div>`;
                };

                const actionColumnRenderer = u => {
                    let buttons = `<button class="btn btn-sm btn-outline-info view-user-detail-btn me-1" data-user-id="${u.id}" title="Details"><i class="bi bi-eye"></i></button>`;
                    if (this.hasAccess('users_edit')) {
                        buttons += `<button class="btn btn-sm btn-outline-primary edit-btn me-1" title="Edit"><i class="bi bi-pencil"></i></button>`;
                    }
                    if (this.hasAccess('users_delete') && u.id !== this.user.id) {
                        buttons += `<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>`;
                    }
                    return buttons;
                };

                container.innerHTML = this.createPageHeader('User Management', [
                    { label: 'Add New User', icon: 'plus-circle', class: 'add-btn' }
                ]) + `<div id="generic-crud-container"></div>`;

                container.querySelector('.add-btn').addEventListener('click', () => {
                    this.showUserModal(null);
                });
                
                await this.renderGenericCRUD(document.getElementById('generic-crud-container'), { 
                    type: 'users', 
                    state: this.usersState, 
                    title: '', 
                    addButton: false,
                    columnConfig: columnConfig, enableBulkEdit: true, enableBulkDelete: true, 
                    overviewHandler: (id) => this.showUserOverviewModal(id),
                    exportConfig: { filename: 'users_export.csv', columns: [
                        { key: 'username', header: 'Username' }, { key: 'first_name', header: 'First Name' },
                        { key: 'last_name', header: 'Last Name' }, { key: 'role', header: 'Role' },
                        { key: 'email', header: 'Email' }, { key: 'last_login_at', header: 'Last Login' }
                    ]},
                    summaryRenderer: summaryRenderer,
                    actionColumnRenderer: actionColumnRenderer, 
                    modalRenderer: async () => {
                        // Modal is created dynamically by showUserModal
                    },
                    formSubmitHandler: (e) => this.handleSaveUserEnhanced(e)
                });

                // Wire view-detail buttons via delegation
                container.addEventListener('click', (e) => {
                    const detailBtn = e.target.closest('.view-user-detail-btn');
                    if (detailBtn) {
                        this.showUserDetailModal(detailBtn.dataset.userId);
                    }
                });
            };

App.getUserRoleBadgeColor = function (role) {
                return this.getLookupBadgeColor('user_role', role);
            };

App.showUserModal = function (userData = null) {
                const isEdit = userData != null;
                const moduleGroups = this._moduleGroups || [];
                // @ts-ignore
                const allModules = this._allModules || [];
                const roleOptions = this.buildLookupOptionsHTML('user_role', isEdit ? userData.role : '');

                // Get permissions for this user
                const roleTemplate = this.getRoleTemplate(isEdit ? userData.role : 'staff');
                let customPerms = null;
                if (isEdit && userData.custom_permissions) {
                    customPerms = typeof userData.custom_permissions === 'string' ? JSON.parse(userData.custom_permissions) : userData.custom_permissions;
                }
                // For edit: use stored permissions; for new: use role template as starting point
                const activePerms = customPerms || roleTemplate;

                // Build hierarchical permissions table
                let permTableRows = '';
                moduleGroups.forEach(group => {
                    permTableRows += `<tr class="perm-group-header"><td colspan="4"><strong><i class="bi bi-folder2-open me-1"></i>${group.group}</strong></td></tr>`;
                    group.modules.forEach(m => {
                        const hasView = activePerms.includes(m.key);
                        const hasEdit = m.actions.includes('edit') && activePerms.includes(m.key + '_edit');
                        const hasDelete = m.actions.includes('delete') && activePerms.includes(m.key + '_delete');
                        permTableRows += `<tr class="perm-module-row" data-module="${m.key}">
                            <td class="ps-4"><i class="bi bi-${m.icon} me-2 text-muted"></i>${m.label}</td>
                            <td class="text-center"><input class="form-check-input user-perm-check perm-view" type="checkbox" value="${m.key}" ${hasView ? 'checked' : ''}></td>
                            <td class="text-center">${m.actions.includes('edit') ? `<input class="form-check-input user-perm-check perm-edit" type="checkbox" value="${m.key}_edit" ${hasEdit ? 'checked' : ''} ${!hasView ? 'disabled' : ''}>` : ''}</td>
                            <td class="text-center">${m.actions.includes('delete') ? `<input class="form-check-input user-perm-check perm-delete" type="checkbox" value="${m.key}_delete" ${hasDelete ? 'checked' : ''} ${!hasView ? 'disabled' : ''}>` : ''}</td>
                        </tr>`;
                    });
                });

                const permissionsHtml = `
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div>
                            <strong>Module Access Control</strong>
                            <p class="text-muted small mb-0">Check modules this user can access. Changing role resets to defaults.</p>
                        </div>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-success" id="perm-check-all"><i class="bi bi-check-all me-1"></i>All</button>
                            <button type="button" class="btn btn-outline-danger" id="perm-uncheck-all"><i class="bi bi-x-lg me-1"></i>None</button>
                            <button type="button" class="btn btn-outline-primary" id="perm-reset-defaults"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset</button>
                        </div>
                    </div>
                    <div class="table-responsive" style="max-height: 380px; overflow-y: auto;">
                        <table class="table table-sm table-hover perm-table mb-0">
                            <thead class="sticky-top">
                                <tr>
                                    <th scope="col" style="width:52%">Module</th>
                                    <th scope="col" class="text-center" style="width:16%">Access</th>
                                    <th scope="col" class="text-center" style="width:16%">Edit</th>
                                    <th scope="col" class="text-center" style="width:16%">Delete</th>
                                </tr>
                            </thead>
                            <tbody>${permTableRows}</tbody>
                        </table>
                    </div>
                    ${customPerms ? '' : '<div class="mt-2"><span class="badge bg-warning"><i class="bi bi-exclamation-triangle me-1"></i>No permissions set \u2014 using role template as starting point</span></div>'}
                `;

                const avatarPreview = isEdit && userData.avatar 
                    ? `<img src="${userData.avatar}" class="rounded-circle mb-2" width="80" height="80" style="object-fit:cover;" id="avatar-preview">`
                    : `<div class="user-avatar-lg mb-2" id="avatar-preview">${isEdit ? (userData.first_name?.[0] || '').toUpperCase() + (userData.last_name?.[0] || '').toUpperCase() : '<i class="bi bi-person-plus"></i>'}</div>`;

                const body = `
                    <form id="users-form">
                        <input type="hidden" name="id" value="${isEdit ? userData.id : ''}">
                        
                        <!-- Tabs inside modal -->
                        <ul class="nav nav-pills nav-fill mb-3 flex-nowrap overflow-auto" id="userModalTabs">
                            <li class="nav-item"><button class="nav-link active text-nowrap" data-bs-toggle="pill" data-bs-target="#um-basic" type="button"><i class="bi bi-person me-1"></i>Basic</button></li>
                            <li class="nav-item"><button class="nav-link text-nowrap" data-bs-toggle="pill" data-bs-target="#um-security" type="button"><i class="bi bi-shield-lock me-1"></i>Security</button></li>
                            <li class="nav-item"><button class="nav-link text-nowrap" data-bs-toggle="pill" data-bs-target="#um-permissions" type="button"><i class="bi bi-key me-1"></i>Permissions</button></li>
                        </ul>

                        <div class="tab-content">
                            <!-- BASIC TAB -->
                            <div class="tab-pane fade show active" id="um-basic">
                                <div class="text-center mb-3">
                                    ${avatarPreview}
                                    <div>
                                        <label class="btn btn-sm btn-outline-primary" for="avatar-upload-input">
                                            <i class="bi bi-camera me-1"></i>Upload Photo
                                        </label>
                                        <input type="file" id="avatar-upload-input" accept="image/*" class="d-none">
                                        ${isEdit && userData.avatar ? `<button type="button" class="btn btn-sm btn-outline-danger ms-1" id="remove-avatar-btn"><i class="bi bi-trash me-1"></i>Remove</button>` : ''}
                                    </div>
                                </div>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label">Username <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" name="username" value="${isEdit ? this.sanitizeHTML(userData.username) : ''}" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Role <span class="text-danger">*</span></label>
                                        <select class="form-select" name="role" id="user-role-select">${roleOptions}</select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">First Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" name="first_name" value="${isEdit ? this.sanitizeHTML(userData.first_name) : ''}" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Last Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" name="last_name" value="${isEdit ? this.sanitizeHTML(userData.last_name) : ''}" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Email</label>
                                        <input type="email" class="form-control" name="email" value="${isEdit ? this.sanitizeHTML(userData.email || '') : ''}" placeholder="user@example.com">
                                        <small class="text-muted">Used for OTP, login alerts, and password resets</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Phone</label>
                                        <input type="text" class="form-control" name="phone" value="${isEdit ? this.sanitizeHTML(userData.phone || '') : ''}" placeholder="09XX-XXX-XXXX">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Status</label>
                                        <select class="form-select" name="status">
                                            ${this.buildLookupOptionsHTML('user_status', isEdit ? userData.status : 'active')}
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <!-- SECURITY TAB -->
                            <div class="tab-pane fade" id="um-security">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label">${isEdit ? 'New Password' : 'Password'} ${!isEdit ? '<span class="text-danger">*</span>' : ''}</label>
                                        <div class="input-group">
                                            <input type="password" class="form-control" name="password" id="user-password-input" placeholder="${isEdit ? 'Leave blank to keep unchanged' : 'Min. 8 characters'}" minlength="8">
                                            <button class="btn btn-outline-secondary" type="button" id="toggle-pw-visibility" aria-label="Show or hide password" title="Show or hide password"><i class="bi bi-eye"></i></button>
                                        </div>
                                        <div class="mt-1">
                                            <div class="progress" style="height:4px;">
                                                <div class="progress-bar" id="pw-strength-bar" style="width:0%"></div>
                                            </div>
                                            <small class="text-muted" id="pw-strength-text"></small>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Confirm Password</label>
                                        <input type="password" class="form-control" name="confirm_password" id="user-confirm-pw" placeholder="Re-enter password">
                                    </div>
                                    <div class="col-12"><hr></div>
                                    <div class="col-md-6">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" name="otp_enabled" id="user-otp-toggle" ${isEdit && Number(userData.otp_enabled) === 1 ? 'checked' : ''}>
                                            <label class="form-check-label" for="user-otp-toggle">
                                                <i class="bi bi-shield-check me-1"></i>Enable OTP (Email Verification)
                                            </label>
                                        </div>
                                        <small class="text-muted d-block mt-1">Requires a valid email address. A 6-digit code will be sent on each login.</small>
                                    </div>
                                    ${this.user.role === 'superadmin' ? `<div class="col-md-6">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" name="force_password_change" id="user-force-pw" ${isEdit && Number(userData.must_change_password) === 1 ? 'checked' : ''}>
                                            <label class="form-check-label" for="user-force-pw">
                                                <i class="bi bi-key me-1"></i>Force Password Change on Next Login
                                            </label>
                                        </div>
                                    </div>` : ''}
                                    ${isEdit ? `
                                    <div class="col-12 mt-3">
                                        <div class="alert alert-secondary small mb-0">
                                            <div class="row">
                                                <div class="col-md-4"><strong>Last Login:</strong> ${userData.last_login_at ? new Date(userData.last_login_at).toLocaleString() : 'Never'}</div>
                                                <div class="col-md-4"><strong>Total Logins:</strong> ${userData.login_count || 0}</div>
                                                <div class="col-md-4"><strong>Created:</strong> ${userData.created_at ? new Date(userData.created_at).toLocaleDateString() : '-'}</div>
                                            </div>
                                        </div>
                                    </div>
                                    ` : ''}
                                </div>
                            </div>

                            <!-- PERMISSIONS TAB -->
                            <div class="tab-pane fade" id="um-permissions">
                                ${permissionsHtml}
                            </div>
                        </div>
                    </form>
                `;

                this.renderModal({
                    id: 'users-modal',
                    title: isEdit ? `Edit User: ${userData.first_name} ${userData.last_name}` : 'Create New User',
                    body,
                    footer: `
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" form="users-form" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>${isEdit ? 'Update' : 'Create'} User</button>
                    `,
                    size: 'lg'
                });

                // Wire modal interactions
                this.wireUserModalEvents(isEdit, userData);
            };

App.wireUserModalEvents = function (isEdit, userData) {
                const form = document.getElementById('users-form');
                const roleSelect = document.getElementById('user-role-select');
                const pwInput = document.getElementById('user-password-input');
                const confirmPw = document.getElementById('user-confirm-pw');
                const togglePw = document.getElementById('toggle-pw-visibility');
                const strengthBar = document.getElementById('pw-strength-bar');
                const strengthText = document.getElementById('pw-strength-text');

                // Password visibility toggle
                if (togglePw && pwInput) {
                    togglePw.addEventListener('click', () => {
                        // @ts-ignore
                        const type = pwInput.type === 'password' ? 'text' : 'password';
                        // @ts-ignore
                        pwInput.type = type;
                        // @ts-ignore
                        if (confirmPw) confirmPw.type = type;
                        togglePw.innerHTML = `<i class="bi bi-${type === 'password' ? 'eye' : 'eye-slash'}"></i>`;
                    });
                }

                // Password strength meter
                if (pwInput && strengthBar) {
                    pwInput.addEventListener('input', () => {
                        // @ts-ignore
                        const pw = pwInput.value;
                        let score = 0;
                        if (pw.length >= 8) score++;
                        if (pw.length >= 12) score++;
                        if (/[A-Z]/.test(pw)) score++;
                        if (/[0-9]/.test(pw)) score++;
                        if (/[^A-Za-z0-9]/.test(pw)) score++;
                        const pct = (score / 5) * 100;
                        const colors = ['bg-danger', 'bg-danger', 'bg-warning', 'bg-info', 'bg-success', 'bg-success'];
                        const labels = ['', 'Weak', 'Fair', 'Good', 'Strong', 'Very Strong'];
                        strengthBar.style.width = pct + '%';
                        strengthBar.className = 'progress-bar ' + colors[score];
                        if (strengthText) strengthText.textContent = pw ? labels[score] : '';
                    });
                }

                // Role change ? reset permissions to defaults
                if (roleSelect) {
                    roleSelect.addEventListener('change', () => {
                        // @ts-ignore
                        const defaults = this.getRoleTemplate(roleSelect.value);
                        document.querySelectorAll('.user-perm-check').forEach(cb => {
                            // @ts-ignore
                            cb.checked = defaults.includes(cb.value);
                            // @ts-ignore
                            cb.disabled = false;
                        });
                        // Re-apply view?edit/delete dependency
                        document.querySelectorAll('.perm-view').forEach(viewCb => {
                            const row = viewCb.closest('tr');
                            // @ts-ignore
                            if (!viewCb.checked) {
                                // @ts-ignore
                                row.querySelectorAll('.perm-edit, .perm-delete').forEach(cb => { cb.checked = false; cb.disabled = true; });
                            }
                        });
                    });
                }

                // View checkbox ? enable/disable edit & delete in same row
                document.querySelectorAll('.perm-view').forEach(viewCb => {
                    viewCb.addEventListener('change', () => {
                        const row = viewCb.closest('tr');
                        const editCb = row.querySelector('.perm-edit');
                        const deleteCb = row.querySelector('.perm-delete');
                        // @ts-ignore
                        if (!viewCb.checked) {
                            // @ts-ignore
                            if (editCb) { editCb.checked = false; editCb.disabled = true; }
                            // @ts-ignore
                            if (deleteCb) { deleteCb.checked = false; deleteCb.disabled = true; }
                        } else {
                            // @ts-ignore
                            if (editCb) editCb.disabled = false;
                            // @ts-ignore
                            if (deleteCb) deleteCb.disabled = false;
                        }
                    });
                });

                // Permission helpers
                document.getElementById('perm-check-all')?.addEventListener('click', () => {
                    // @ts-ignore
                    document.querySelectorAll('.user-perm-check').forEach(cb => { cb.checked = true; cb.disabled = false; });
                });
                document.getElementById('perm-uncheck-all')?.addEventListener('click', () => {
                    // @ts-ignore
                    document.querySelectorAll('.user-perm-check').forEach(cb => { cb.checked = false; });
                    // @ts-ignore
                    document.querySelectorAll('.perm-edit, .perm-delete').forEach(cb => { cb.disabled = true; });
                });
                document.getElementById('perm-reset-defaults')?.addEventListener('click', () => {
                    // @ts-ignore
                    const defaults = this.getRoleTemplate(roleSelect?.value || 'staff');
                    document.querySelectorAll('.user-perm-check').forEach(cb => {
                        // @ts-ignore
                        cb.checked = defaults.includes(cb.value);
                        // @ts-ignore
                        cb.disabled = false;
                    });
                    document.querySelectorAll('.perm-view').forEach(viewCb => {
                        // @ts-ignore
                        if (!viewCb.checked) {
                            const row = viewCb.closest('tr');
                            // @ts-ignore
                            row.querySelectorAll('.perm-edit, .perm-delete').forEach(cb => { cb.checked = false; cb.disabled = true; });
                        }
                    });
                });

                // Avatar upload
                const avatarInput = document.getElementById('avatar-upload-input');
                if (avatarInput) {
                    avatarInput.addEventListener('change', async (e) => {
                        // @ts-ignore
                        const file = e.target.files[0];
                        if (!file) return;
                        if (file.size > 2 * 1024 * 1024) { App.notify.warning('File too large. Maximum 2MB.'); return; }
                        if (isEdit && userData.id) {
                            const formData = new FormData();
                            formData.append('avatar', file);
                            formData.append('user_id', userData.id);
                            const result = await this.api('upload_avatar', formData, 'POST');
                            if (result && result.avatar) {
                                const preview = document.getElementById('avatar-preview');
                                if (preview) {
                                    const img = document.createElement('img');
                                    img.src = result.avatar + '?t=' + Date.now();
                                    img.className = 'rounded-circle mb-2';
                                    img.width = 80; img.height = 80;
                                    img.style.objectFit = 'cover';
                                    img.id = 'avatar-preview';
                                    preview.replaceWith(img);
                                }
                                this.showNotification('Avatar uploaded.', 'success');
                            }
                        } else {
                            // Preview for new user \u2014 actual upload happens after save
                            const reader = new FileReader();
                            reader.onload = (ev) => {
                                const preview = document.getElementById('avatar-preview');
                                if (preview) {
                                    const img = document.createElement('img');
                                    // @ts-ignore
                                    img.src = ev.target.result;
                                    img.className = 'rounded-circle mb-2';
                                    img.width = 80; img.height = 80;
                                    img.style.objectFit = 'cover';
                                    img.id = 'avatar-preview';
                                    preview.replaceWith(img);
                                }
                            };
                            reader.readAsDataURL(file);
                        }
                    });
                }

                // Remove avatar
                document.getElementById('remove-avatar-btn')?.addEventListener('click', async () => {
                    if (!await App.notify.confirm('Remove profile picture?')) return;
                    const result = await this.api('remove_avatar', { user_id: userData.id }, 'POST');
                    if (result) {
                        const preview = document.getElementById('avatar-preview');
                        if (preview) {
                            const div = document.createElement('div');
                            div.className = 'user-avatar-lg mb-2';
                            div.id = 'avatar-preview';
                            div.textContent = (userData.first_name?.[0] || '').toUpperCase() + (userData.last_name?.[0] || '').toUpperCase();
                            preview.replaceWith(div);
                        }
                        this.showNotification('Avatar removed.', 'success');
                    }
                });

                // Form submit
                if (form) {
                    form.addEventListener('submit', (e) => this.handleSaveUserEnhanced(e));
                }
            };

App.handleSaveUserEnhanced = async function (e) {
                e.preventDefault();
                const form = e.target.closest('form') || e.target;
                const formData = new FormData(form);
                const payload = Object.fromEntries(formData.entries());

                // New user requires password — switch to Security tab if missing
                const isNewUser = !payload.id;
                if (isNewUser && !payload.password) {
                    const secTab = document.querySelector('[data-bs-target="#um-security"]');
                    if (secTab) new bootstrap.Tab(secTab).show();
                    const pwInput = document.getElementById('user-password-input');
                    if (pwInput) { pwInput.classList.add('is-invalid'); pwInput.focus(); }
                    this.showToast('Password is required for new users.', 'warning');
                    return;
                }

                // Password confirmation check
                if (payload.password && payload.confirm_password && payload.password !== payload.confirm_password) {
                    App.notify.warning('Passwords do not match.');
                    return;
                }
                // @ts-ignore
                if (payload.password && payload.password.length < 8) {
                    App.notify.warning('Password must be at least 8 characters.');
                    return;
                }
                delete payload.confirm_password;

                // Collect custom permissions (view + edit + delete keys)
                const permChecks = document.querySelectorAll('.user-perm-check');
                if (permChecks.length > 0) {
                    // @ts-ignore
                    const perms = Array.from(permChecks).filter(cb => cb.checked && !cb.disabled).map(cb => cb.value);
                    // Always ensure dashboard & profile are included
                    if (!perms.includes('dashboard')) perms.unshift('dashboard');
                    if (!perms.includes('profile')) perms.push('profile');
                    // @ts-ignore
                    payload.custom_permissions = perms;
                }

                // Handle checkboxes
                // @ts-ignore
                payload.otp_enabled = document.getElementById('user-otp-toggle')?.checked ? true : false;
                // @ts-ignore
                payload.force_password_change = document.getElementById('user-force-pw')?.checked ? true : false;

                const result = await this.api('save_user', payload, 'POST');
                if (result) {
                    this.hideModalAndRefresh('users-modal', result.message, 'users');
                }
            };

App.showUserDetailModal = async function (userId) {
                const result = await this.api(`get_user_details&id=${userId}`, {}, 'GET');
                if (!result || !result.data) return;
                const u = result.data;

                const loginHistoryRows = (u.login_history || []).map(h => `
                    <tr>
                        <td><small>${new Date(h.login_at).toLocaleString()}</small></td>
                        <td><code class="small">${h.ip_address || '-'}</code></td>
                        <td><span class="badge bg-${h.status === 'success' ? 'success' : h.status === 'failed' ? 'danger' : h.status === 'otp_pending' ? 'warning' : 'secondary'}">${h.status}</span></td>
                    </tr>
                `).join('') || '<tr><td colspan="3" class="text-center text-muted">No login history</td></tr>';

                const perms = u.custom_permissions || ['dashboard', 'profile'];
                const moduleGroups = this._moduleGroups || [];
                let permBadgesHtml = '';
                moduleGroups.forEach(group => {
                    const groupModules = group.modules.filter(m => perms.includes(m.key));
                    if (groupModules.length === 0) return;
                    permBadgesHtml += `<div class="mb-2"><small class="text-muted fw-bold">${group.group}</small><div>`;
                    groupModules.forEach(m => {
                        // @ts-ignore
                        let label = m.label;
                        const parts = [];
                        if (perms.includes(m.key)) parts.push('View');
                        if (perms.includes(m.key + '_edit')) parts.push('Edit');
                        if (perms.includes(m.key + '_delete')) parts.push('Delete');
                        permBadgesHtml += `<span class="badge bg-success me-1 mb-1"><i class="bi bi-${m.icon} me-1"></i>${m.label} <small>(${parts.join(', ')})</small></span>`;
                    });
                    permBadgesHtml += `</div></div>`;
                });

                const avatarHtml = u.avatar 
                    ? `<img src="${u.avatar}" class="rounded-circle" width="80" height="80" style="object-fit:cover;">`
                    : `<div class="user-avatar-lg">${(u.first_name?.[0] || '').toUpperCase()}${(u.last_name?.[0] || '').toUpperCase()}</div>`;

                const body = `
                    <div class="text-center mb-3">
                        ${avatarHtml}
                        <h5 class="mt-2 mb-0">${this.sanitizeHTML(u.first_name)} ${this.sanitizeHTML(u.last_name)}</h5>
                        <span class="badge bg-${this.getUserRoleBadgeColor(u.role)}">${this.formatStatus(u.role)}</span>
                        <span class="badge bg-${this.getLookupBadgeColor('user_status', u.status)} ms-1">${this.getLookupLabel('user_status', u.status)}</span>
                        ${Number(u.otp_enabled) === 1 ? '<span class="badge bg-info ms-1"><i class="bi bi-shield-check me-1"></i>OTP</span>' : ''}
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <table class="table table-sm mb-0">
                                <tr><td class="fw-bold">Username</td><td>${this.sanitizeHTML(u.username)}</td></tr>
                                <tr><td class="fw-bold">Email</td><td>${u.email || '<span class="text-muted">Not set</span>'}</td></tr>
                                <tr><td class="fw-bold">Phone</td><td>${u.phone || '<span class="text-muted">Not set</span>'}</td></tr>
                                <tr><td class="fw-bold">Created</td><td>${u.created_at ? new Date(u.created_at).toLocaleDateString() : '-'}</td></tr>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <table class="table table-sm mb-0">
                                <tr><td class="fw-bold">Last Login</td><td>${u.last_login_at ? new Date(u.last_login_at).toLocaleString() : 'Never'}</td></tr>
                                <tr><td class="fw-bold">Total Logins</td><td>${u.login_count || 0}</td></tr>
                                <tr><td class="fw-bold">Password Age</td><td>${u.password_changed_at ? Math.floor((Date.now() - new Date(u.password_changed_at).getTime()) / 86400000) + ' days' : 'Unknown'}</td></tr>
                                <tr><td class="fw-bold">Must Change PW</td><td>${Number(u.must_change_password) === 1 ? '<span class="text-danger">Yes</span>' : 'No'}</td></tr>
                            </table>
                        </div>
                    </div>
                    <hr>
                    <h6><i class="bi bi-key me-1"></i>Module Access</h6>
                    <div class="mb-3">${permBadgesHtml}</div>
                    ${u.custom_permissions ? '<span class="badge bg-info small"><i class="bi bi-info-circle me-1"></i>Custom permissions</span>' : '<span class="badge bg-secondary small">Using role defaults</span>'}
                    <hr>
                    <h6><i class="bi bi-clock-history me-1"></i>Recent Login History</h6>
                    <div class="table-responsive" style="max-height:200px; overflow-y:auto;">
                        <table class="table table-sm table-hover mb-0">
                            <thead><tr><th scope="col">Time</th><th scope="col">IP</th><th scope="col">Status</th></tr></thead>
                            <tbody>${loginHistoryRows}</tbody>
                        </table>
                    </div>
                `;

                let footerBtns = `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>`;
                if (this.user.role === 'superadmin') {
                    footerBtns += `<button type="button" class="btn btn-warning" id="detail-reset-pw-btn" data-user-id="${u.id}"><i class="bi bi-key me-1"></i>Reset Password</button>`;
                    footerBtns += `<button type="button" class="btn btn-outline-danger" id="detail-unlock-btn" data-user-id="${u.id}"><i class="bi bi-unlock me-1"></i>Unlock Account</button>`;
                }

                this.renderModal({ id: 'user-detail-modal', title: 'User Details', body, footer: footerBtns, size: 'lg' });

                // Wire action buttons
                document.getElementById('detail-reset-pw-btn')?.addEventListener('click', async () => {
                    const newPw = prompt('Enter new password (min. 8 characters):');
                    if (!newPw || newPw.length < 8) { App.notify.warning('Password must be at least 8 characters.'); return; }
                    const result = await this.api('reset_user_password', { user_id: userId, new_password: newPw }, 'POST');
                    if (result) this.showNotification(result.message, 'success');
                });
                document.getElementById('detail-unlock-btn')?.addEventListener('click', async () => {
                    const result = await this.api('unlock_user', { user_id: userId }, 'POST');
                    if (result) this.showNotification(result.message, 'success');
                });
            };

App.handleSaveUser = async function (e) { return this.handleSaveUserEnhanced(e); };

App.showUserOverviewModal = function (userId) {
				// Delegate to the existing detailed user modal
				this.showUserDetailModal(userId);
			};

App.handleBulkEditActionUsers = async function (ids) {
                // @ts-ignore
                const modalId = 'bulk-edit-users-modal';
                // @ts-ignore
                const statusOptions = this.buildLookupOptionsHTML('user_status');
                // @ts-ignore
                const roleOptions = this.buildLookupOptionsHTML('user_role');

                // @ts-ignore
                const modalHTML = `...`; // Similar modal structure as above
                // Logic to call a 'bulk_update_users' API endpoint
            };
