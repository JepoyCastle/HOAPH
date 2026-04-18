/**
 * HOA PH — Platform Admin SPA
 * Single-page admin panel for managing SaaS tenants.
 */
const PlatformAdmin = {
    user: null,
    csrfToken: '',
    currentPage: 'dashboard',
    tenantsCache: null,
    statsCache: null,

    // ── Bootstrap ────────────────────────────────────────────────────────────
    async init() {
        // Check existing session
        try {
            const res = await this.api('get_session');
            if (res?.status === 'success') {
                this.user = res.user;
                this.csrfToken = res.csrf_token || '';
            }
        } catch { /* not logged in */ }

        this.render();
        globalThis.addEventListener('hashchange', () => this.navigate());
        this.navigate();
    },

    // ── API helper ───────────────────────────────────────────────────────────
    async api(action, data = {}, method = 'GET') {
        const url = `php/api.php?action=${encodeURIComponent(action)}`;
        const opts = { credentials: /** @type {RequestCredentials} */ ('same-origin') };

        if (method === 'POST') {
            opts.method = 'POST';
            opts.headers = {
                'Content-Type': 'application/json',
                'X-CSRF-Token': this.csrfToken,
            };
            opts.body = JSON.stringify({ ...data, csrf_token: this.csrfToken });
        } else {
            opts.method = 'GET';
        }

        const finalUrl = method === 'GET' && Object.keys(data).length
            ? `${url}&${new URLSearchParams(data)}`
            : url;

        const res = await fetch(finalUrl, opts);
        if (res.status === 401) {
            this.user = null;
            this.render();
            return null;
        }
        return res.json();
    },

    // ── Router ───────────────────────────────────────────────────────────────
    navigate() {
        const hash = (location.hash || '#dashboard').replace('#', '');
        const [page, ...rest] = hash.split('/');
        this.currentPage = page;

        // Public pre-auth routes
        if (page === 'reset-password') {
            this.renderResetPassword(rest[0] || '');
            return;
        }

        if (!this.user) {
            if (page === 'forgot-password') {
                this.renderForgotPassword();
            } else {
                this.renderLogin();
            }
            return;
        }

        const content = document.getElementById('main-content');
        if (!content) return;

        // Update active sidebar link
        document.querySelectorAll('.sidebar .nav-link').forEach(el => {
            el.classList.toggle('active', /** @type {HTMLElement} */ (el).dataset.page === page);
        });

        switch (page) {
            case 'dashboard':        this.renderDashboard(content); break;
            case 'tenants':          this.renderTenants(content); break;
            case 'tenant':           this.renderTenantDetail(content, rest[0]); break;
            case 'files':            this.renderFileBrowser(content); break;
            case 'phpmyadmin':       this.renderPhpMyAdmin(content); break;
            case 'change-password':  this.renderChangePassword(content); break;
            default:                 this.renderDashboard(content); break;
        }
    },

    // ── Layout ───────────────────────────────────────────────────────────────
    render() {
        const app = document.getElementById('app');
        if (!this.user) {
            this.renderLogin();
            return;
        }
        app.innerHTML = `
            <nav class="sidebar" id="sidebar" aria-label="Admin navigation">
                <div class="brand">
                    <i class="bi bi-buildings me-2"></i>HOA PH Admin
                </div>
                <div class="p-2">
                    <a class="nav-link active" href="#dashboard" data-page="dashboard">
                        <i class="bi bi-speedometer2"></i>Dashboard
                    </a>
                    <a class="nav-link" href="#tenants" data-page="tenants">
                        <i class="bi bi-building"></i>Tenants
                    </a>
                    <a class="nav-link" href="#files" data-page="files">
                        <i class="bi bi-folder2-open"></i>File Browser
                    </a>
                    <a class="nav-link" href="#phpmyadmin" data-page="phpmyadmin">
                        <i class="bi bi-database"></i>phpMyAdmin
                    </a>
                    <hr class="border-secondary my-2">
                    <a class="nav-link" href="#change-password" data-page="change-password">
                        <i class="bi bi-key"></i>Change Password
                    </a>
                    <a class="nav-link text-danger" href="#" id="logout-link">
                        <i class="bi bi-box-arrow-right"></i>Logout
                    </a>
                </div>
            </nav>
            <div class="main-content" id="main-content">
                <div class="text-center p-5"><div class="spinner-border"></div></div>
            </div>
        `;

        document.getElementById('logout-link')?.addEventListener('click', async (e) => {
            e.preventDefault();
            await this.api('logout', {}, 'POST');
            this.user = null;
            this.csrfToken = '';
            this.render();
        });
    },

    // ── Login ────────────────────────────────────────────────────────────────
    renderLogin() {
        document.getElementById('app').innerHTML = `
            <div id="login-page">
                <div class="card bg-dark border-secondary">
                    <div class="card-body p-4">
                        <div class="text-center mb-4">
                            <i class="bi bi-buildings fs-1 text-primary"></i>
                            <h4 class="mt-2">Platform Admin</h4>
                            <small class="text-muted">HOA PH SaaS Management</small>
                        </div>
                        <form id="login-form">
                            <div class="mb-3">
                                <label class="form-label">Username</label>
                                <input type="text" class="form-control" id="login-username" required autofocus autocomplete="username">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Password</label>
                                <input type="password" class="form-control" id="login-password" required autocomplete="current-password">
                            </div>
                            <div id="login-error" class="alert alert-danger small d-none"></div>
                            <button type="submit" class="btn btn-primary w-100" id="login-btn">
                                <i class="bi bi-shield-lock me-1"></i>Sign In
                            </button>
                            <div class="text-center mt-3">
                                <a href="#forgot-password" class="text-muted small">Forgot password?</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.getElementById('login-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = /** @type {HTMLButtonElement} */ (document.getElementById('login-btn'));
            const err = document.getElementById('login-error');
            err.classList.add('d-none');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Signing in...';

            try {
                const res = await this.api('login', {
                    username: /** @type {HTMLInputElement} */ (document.getElementById('login-username')).value.trim(),
                    password: /** @type {HTMLInputElement} */ (document.getElementById('login-password')).value,
                }, 'POST');

                if (res?.status === 'success') {
                    this.user = res.user;
                    this.csrfToken = res.csrf_token || '';
                    this.render();
                    this.navigate();
                } else {
                    err.textContent = res?.message || 'Login failed.';
                    err.classList.remove('d-none');
                }
            } catch {
                err.textContent = 'Connection error.';
                err.classList.remove('d-none');
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-shield-lock me-1"></i>Sign In';
            }
        });
    },

    // ── Forgot Password ──────────────────────────────────────────────────────
    renderForgotPassword() {
        document.getElementById('app').innerHTML = `
            <div id="login-page">
                <div class="card bg-dark border-secondary">
                    <div class="card-body p-4">
                        <div class="text-center mb-4">
                            <i class="bi bi-buildings fs-1 text-primary"></i>
                            <h4 class="mt-2">Reset Password</h4>
                            <small class="text-muted">Platform Admin — HOA PH</small>
                        </div>
                        <form id="forgot-form">
                            <div class="mb-3">
                                <label class="form-label">Email address</label>
                                <input type="email" class="form-control" id="forgot-email" required autofocus>
                            </div>
                            <div id="forgot-msg" class="alert small d-none"></div>
                            <button type="submit" class="btn btn-primary w-100" id="forgot-btn">
                                <i class="bi bi-envelope me-1"></i>Send Reset Link
                            </button>
                            <div class="text-center mt-3">
                                <a href="#" class="text-muted small" id="back-to-login">Back to login</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.getElementById('back-to-login').addEventListener('click', (e) => {
            e.preventDefault();
            location.hash = '#dashboard';
            this.renderLogin();
        });

        document.getElementById('forgot-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = /** @type {HTMLButtonElement} */ (document.getElementById('forgot-btn'));
            const msg = document.getElementById('forgot-msg');
            msg.classList.add('d-none');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sending...';

            try {
                const res = await this.api('forgot_password', {
                    email: /** @type {HTMLInputElement} */ (document.getElementById('forgot-email')).value.trim(),
                }, 'POST');

                msg.textContent = res?.message || 'Request submitted.';
                msg.className = 'alert small alert-' + (res?.status === 'success' ? 'success' : 'danger');
                msg.classList.remove('d-none');
                if (res?.status === 'success') {
                    btn.disabled = true;
                    btn.innerHTML = '<i class="bi bi-check me-1"></i>Link Sent';
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-envelope me-1"></i>Send Reset Link';
                }
            } catch {
                msg.textContent = 'Connection error.';
                msg.className = 'alert small alert-danger';
                msg.classList.remove('d-none');
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-envelope me-1"></i>Send Reset Link';
            }
        });
    },

    // ── Reset Password (from email link) ─────────────────────────────────────
    renderResetPassword(token) {
        document.getElementById('app').innerHTML = `
            <div id="login-page">
                <div class="card bg-dark border-secondary">
                    <div class="card-body p-4">
                        <div class="text-center mb-4">
                            <i class="bi bi-buildings fs-1 text-primary"></i>
                            <h4 class="mt-2">Choose New Password</h4>
                            <small class="text-muted">Platform Admin — HOA PH</small>
                        </div>
                        <div id="reset-checking" class="text-center py-3">
                            <div class="spinner-border spinner-border-sm me-2"></div>Validating link...
                        </div>
                        <form id="reset-form" class="d-none">
                            <div class="mb-3">
                                <label class="form-label">New Password</label>
                                <input type="password" class="form-control" id="reset-pw" minlength="8" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Confirm Password</label>
                                <input type="password" class="form-control" id="reset-pw2" minlength="8" required>
                            </div>
                            <div id="reset-msg" class="alert small d-none"></div>
                            <button type="submit" class="btn btn-primary w-100" id="reset-btn">
                                <i class="bi bi-lock me-1"></i>Set New Password
                            </button>
                        </form>
                        <div id="reset-invalid" class="d-none">
                            <div class="alert alert-danger small" id="reset-invalid-msg"></div>
                            <a href="#forgot-password" class="btn btn-outline-secondary w-100 btn-sm">Request a new link</a>
                        </div>
                    </div>
                </div>
            </div>
        `;

        // Validate token first
        (async () => {
            try {
                const res = await this.api('validate_reset_token', { token }, 'POST');
                document.getElementById('reset-checking').classList.add('d-none');
                if (res?.status === 'success') {
                    document.getElementById('reset-form').classList.remove('d-none');
                } else {
                    document.getElementById('reset-invalid-msg').textContent = res?.message || 'Invalid reset link.';
                    document.getElementById('reset-invalid').classList.remove('d-none');
                }
            } catch {
                document.getElementById('reset-checking').textContent = 'Connection error. Please try again.';
            }
        })();

        document.getElementById('reset-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = /** @type {HTMLButtonElement} */ (document.getElementById('reset-btn'));
            const msg = document.getElementById('reset-msg');
            msg.classList.add('d-none');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';

            try {
                const res = await this.api('reset_password', {
                    token,
                    password:         /** @type {HTMLInputElement} */ (document.getElementById('reset-pw')).value,
                    confirm_password: /** @type {HTMLInputElement} */ (document.getElementById('reset-pw2')).value,
                }, 'POST');

                msg.textContent = res?.message || 'Done.';
                msg.className = 'alert small alert-' + (res?.status === 'success' ? 'success' : 'danger');
                msg.classList.remove('d-none');

                if (res?.status === 'success') {
                    btn.innerHTML = '<i class="bi bi-check me-1"></i>Password Updated';
                    setTimeout(() => {
                        location.hash = '';
                        this.renderLogin();
                    }, 2000);
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-lock me-1"></i>Set New Password';
                }
            } catch {
                msg.textContent = 'Connection error.';
                msg.className = 'alert small alert-danger';
                msg.classList.remove('d-none');
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-lock me-1"></i>Set New Password';
            }
        });
    },

    // ── Change Password (authenticated) ──────────────────────────────────────
    renderChangePassword(container) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-key me-2"></i>Change Password</h4>
            </div>
            <div class="row justify-content-center">
                <div class="col-md-5">
                    <div class="card" style="background:#161b22;border:1px solid #30363d">
                        <div class="card-body p-4">
                            <form id="change-pw-form">
                                <div class="mb-3">
                                    <label class="form-label">Current Password</label>
                                    <input type="password" class="form-control" id="cpw-current" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">New Password</label>
                                    <input type="password" class="form-control" id="cpw-new" minlength="8" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Confirm New Password</label>
                                    <input type="password" class="form-control" id="cpw-confirm" minlength="8" required>
                                </div>
                                <div id="cpw-msg" class="alert small d-none"></div>
                                <button type="submit" class="btn btn-primary w-100" id="cpw-btn">
                                    <i class="bi bi-lock me-1"></i>Update Password
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        `;

        document.getElementById('change-pw-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = /** @type {HTMLButtonElement} */ (document.getElementById('cpw-btn'));
            const msg = document.getElementById('cpw-msg');
            msg.classList.add('d-none');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Updating...';

            try {
                const res = await this.api('change_password', {
                    current_password: /** @type {HTMLInputElement} */ (document.getElementById('cpw-current')).value,
                    new_password:     /** @type {HTMLInputElement} */ (document.getElementById('cpw-new')).value,
                    confirm_password: /** @type {HTMLInputElement} */ (document.getElementById('cpw-confirm')).value,
                }, 'POST');

                msg.textContent = res?.message || 'Done.';
                msg.className = 'alert small alert-' + (res?.status === 'success' ? 'success' : 'danger');
                msg.classList.remove('d-none');

                if (res?.status === 'success') {
                    btn.innerHTML = '<i class="bi bi-check me-1"></i>Password Updated';
                    /** @type {HTMLFormElement} */ (document.getElementById('change-pw-form')).reset();
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-lock me-1"></i>Update Password';
                }
            } catch {
                msg.textContent = 'Connection error.';
                msg.className = 'alert small alert-danger';
                msg.classList.remove('d-none');
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-lock me-1"></i>Update Password';
            }
        });
    },

    // ── Dashboard ────────────────────────────────────────────────────────────
    async renderDashboard(container) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-speedometer2 me-2"></i>Dashboard</h4>
                <span class="text-muted small">Welcome, ${this.esc(this.user.full_name)}</span>
            </div>
            <div class="text-center p-5"><div class="spinner-border"></div></div>
        `;

        const res = await this.api('get_platform_stats');
        if (res?.status !== 'success') {
            container.innerHTML += '<div class="alert alert-danger">Failed to load stats.</div>';
            return;
        }

        const s = res.data;
        const byStatus = Object.fromEntries((s.tenants_by_status || []).map(r => [r.status, Number.parseInt(r.cnt)]));
        const byPlan = Object.fromEntries((s.tenants_by_plan || []).map(r => [r.plan, Number.parseInt(r.cnt)]));

        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-speedometer2 me-2"></i>Dashboard</h4>
                <span class="text-muted small">Welcome, ${this.esc(this.user.full_name)}</span>
            </div>

            <!-- Stat Cards -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-primary">${s.total_tenants || 0}</div>
                        <div class="stat-label">Total Tenants</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-success">${byStatus['active'] || 0}</div>
                        <div class="stat-label">Active</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-warning">${s.new_tenants_30d || 0}</div>
                        <div class="stat-label">New (30 days)</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-info">₱${this.formatMoney(s.revenue_this_month || 0)}</div>
                        <div class="stat-label">Revenue This Month</div>
                    </div>
                </div>
            </div>

            <!-- By Plan -->
            <div class="row g-3 mb-4">
                <div class="col-lg-6">
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Tenants by Plan</strong></div>
                        <div class="card-body">
                            ${['trial', 'standard', 'professional', 'enterprise'].map(p => `
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span><span class="badge badge-plan-${p} me-2">${p}</span></span>
                                    <strong>${byPlan[p] || 0}</strong>
                                </div>
                            `).join('')}
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Tenants by Status</strong></div>
                        <div class="card-body">
                            ${(s.tenants_by_status || []).map(r => `
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span><span class="badge badge-status-${r.status}">${r.status}</span></span>
                                    <strong>${r.cnt}</strong>
                                </div>
                            `).join('') || '<span class="text-muted">No tenants yet.</span>'}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Trials Expiring Soon -->
            ${(s.trials_expiring_soon || []).length ? `
            <div class="card bg-dark border-warning mb-4">
                <div class="card-header text-warning"><i class="bi bi-exclamation-triangle me-1"></i><strong>Trials Expiring in 7 Days</strong></div>
                <div class="card-body p-0">
                    <table class="table table-dark-custom table-sm mb-0">
                        <thead><tr><th scope="col">HOA Name</th><th scope="col">Slug</th><th scope="col">Expires</th></tr></thead>
                        <tbody>
                            ${s.trials_expiring_soon.map(t => `
                                <tr>
                                    <td><a href="#tenant/${t.id}" class="text-info">${this.esc(t.hoa_name)}</a></td>
                                    <td class="text-muted">${this.esc(t.slug)}</td>
                                    <td>${new Date(t.trial_ends_at).toLocaleDateString()}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
            ` : ''}

            <!-- Monthly Revenue -->
            ${(s.monthly_revenue || []).length ? `
            <div class="card bg-dark border-secondary">
                <div class="card-header"><strong>Monthly Revenue (Last 12 Months)</strong></div>
                <div class="card-body p-0">
                    <table class="table table-dark-custom table-sm mb-0">
                        <thead><tr><th scope="col">Month</th><th scope="col" class="text-end">Amount</th></tr></thead>
                        <tbody>
                            ${s.monthly_revenue.map(r => `
                                <tr><td>${r.month}</td><td class="text-end">₱${this.formatMoney(r.total)}</td></tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
            ` : ''}
        `;
    },

    // ── Tenants List ─────────────────────────────────────────────────────────
    async renderTenants(container) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-building me-2"></i>Tenants</h4>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-4">
                    <input type="text" class="form-control form-control-sm" id="tenant-search" placeholder="Search by name, slug, or DB...">
                </div>
                <div class="col-md-3">
                    <select class="form-select form-select-sm" id="tenant-status-filter">
                        <option value="">All Statuses</option>
                        <option value="active">Active</option>
                        <option value="pending_verification">Pending Verification</option>
                        <option value="pending_provisioning">Pending Provisioning</option>
                        <option value="suspended">Suspended</option>
                        <option value="cancelled">Cancelled</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <select class="form-select form-select-sm" id="tenant-plan-filter">
                        <option value="">All Plans</option>
                        <option value="trial">Trial</option>
                        <option value="standard">Standard</option>
                        <option value="professional">Professional</option>
                        <option value="enterprise">Enterprise</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-sm btn-outline-primary w-100" id="tenant-refresh-btn">
                        <i class="bi bi-arrow-clockwise me-1"></i>Refresh
                    </button>
                </div>
            </div>
            <div id="tenants-table-container">
                <div class="text-center p-4"><div class="spinner-border"></div></div>
            </div>
        `;

        const loadTenants = async () => {
            const search = /** @type {HTMLInputElement} */ (document.getElementById('tenant-search'))?.value || '';
            const status = /** @type {HTMLInputElement} */ (document.getElementById('tenant-status-filter'))?.value || '';
            const plan   = /** @type {HTMLInputElement} */ (document.getElementById('tenant-plan-filter'))?.value || '';

            const tbl = document.getElementById('tenants-table-container');
            tbl.innerHTML = '<div class="text-center p-4"><div class="spinner-border"></div></div>';

            const res = await this.api('get_tenants', { search, status, plan });
            if (res?.status !== 'success') {
                tbl.innerHTML = '<div class="alert alert-danger">Failed to load tenants.</div>';
                return;
            }

            const tenants = res.data || [];
            this.tenantsCache = tenants;

            if (!tenants.length) {
                tbl.innerHTML = '<div class="text-center text-muted p-4">No tenants found.</div>';
                return;
            }

            tbl.innerHTML = `
                <div class="table-responsive">
                    <table class="table table-dark-custom table-hover table-sm align-middle">
                        <thead>
                            <tr>
                                <th scope="col">HOA Name</th>
                                <th scope="col">Slug</th>
                                <th scope="col">Plan</th>
                                <th scope="col">Status</th>
                                <th scope="col">Subscription</th>
                                <th scope="col">Owner</th>
                                <th scope="col">Created</th>
                                <th scope="col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${tenants.map(t => `
                                <tr>
                                    <td><a href="#tenant/${t.id}" class="text-info fw-semibold">${this.esc(t.hoa_name)}</a></td>
                                    <td class="text-muted small">${this.esc(t.slug)}</td>
                                    <td><span class="badge badge-plan-${t.plan}">${t.plan}</span></td>
                                    <td><span class="badge badge-status-${t.status}">${t.status}</span></td>
                                    <td>
                                        ${t.sub_status ? `<span class="badge badge-status-${t.sub_status}">${t.sub_status}</span>` : '<span class="text-muted">—</span>'}
                                        ${t.sub_amount ? `<br><small class="text-muted">₱${this.formatMoney(t.sub_amount)}/${t.billing_cycle || 'mo'}</small>` : ''}
                                    </td>
                                    <td class="small">${this.esc(t.owner_name || '—')}<br><span class="text-muted">${this.esc(t.owner_email || '')}</span></td>
                                    <td class="small text-muted">${new Date(t.created_at).toLocaleDateString()}</td>
                                    <td>
                                        <a href="#tenant/${t.id}" class="btn btn-sm btn-outline-info" title="View Details"><i class="bi bi-eye"></i></a>
                                        ${t.instance_url ? `<a href="${this.esc(t.instance_url)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="Open Instance"><i class="bi bi-box-arrow-up-right"></i></a>` : ''}
                                    </td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
                <div class="text-muted small">Showing ${tenants.length} tenant${tenants.length === 1 ? '' : 's'}</div>
            `;
        };

        await loadTenants();

        // Wire filters
        let debounce;
        document.getElementById('tenant-search')?.addEventListener('input', () => {
            clearTimeout(debounce);
            debounce = setTimeout(loadTenants, 400);
        });
        document.getElementById('tenant-status-filter')?.addEventListener('change', loadTenants);
        document.getElementById('tenant-plan-filter')?.addEventListener('change', loadTenants);
        document.getElementById('tenant-refresh-btn')?.addEventListener('click', loadTenants);
    },

    // ── Tenant Detail ────────────────────────────────────────────────────────
    async renderTenantDetail(container, tenantId) {
        if (!tenantId) { location.hash = '#tenants'; return; }

        container.innerHTML = '<div class="text-center p-5"><div class="spinner-border"></div></div>';

        const res = await this.api('get_tenant_detail', { tenant_id: tenantId });
        if (res?.status !== 'success') {
            container.innerHTML = `<div class="alert alert-danger">${this.esc(res?.message || 'Failed to load tenant.')}</div>`;
            return;
        }

        const t = res.data;
        const creds = t.db_credentials;

        container.innerHTML = `
            <div class="topbar">
                <div>
                    <a href="#tenants" class="text-muted small"><i class="bi bi-arrow-left me-1"></i>Back to Tenants</a>
                    <h4 class="mb-0 mt-1">${this.esc(t.hoa_name)}</h4>
                </div>
                <div>
                    ${t.instance_url ? `<a href="${this.esc(t.instance_url)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info"><i class="bi bi-box-arrow-up-right me-1"></i>Open Instance</a>` : ''}
                </div>
            </div>

            <div class="row g-3">
                <!-- Info Card -->
                <div class="col-lg-8">
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header d-flex justify-content-between">
                            <strong>Tenant Info</strong>
                            <div>
                                <span class="badge badge-plan-${t.plan} me-1">${t.plan}</span>
                                <span class="badge badge-status-${t.status}">${t.status}</span>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="row g-2">
                                <div class="col-md-6"><small class="text-muted">Slug</small><div>${this.esc(t.slug)}</div></div>
                                <div class="col-md-6"><small class="text-muted">Instance URL</small><div>${t.instance_url ? `<a href="${this.esc(t.instance_url)}" target="_blank" rel="noopener">${this.esc(t.instance_url)}</a>` : '—'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Owner</small><div>${this.esc(t.owner_name || '—')} <span class="text-muted small">(${this.esc(t.owner_email || '')})</span></div></div>
                                <div class="col-md-6"><small class="text-muted">Owner Last Login</small><div>${t.owner_last_login ? new Date(t.owner_last_login).toLocaleString() : 'Never'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Created</small><div>${new Date(t.created_at).toLocaleString()}</div></div>
                                <div class="col-md-6"><small class="text-muted">Properties</small><div class="fw-bold">${t.property_count ?? '—'}</div></div>
                            </div>
                        </div>
                    </div>

                    <!-- Quick Actions -->
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong>Quick Actions</strong></div>
                        <div class="card-body">
                            <div class="row g-2 align-items-end">
                                <div class="col-md-4">
                                    <label class="form-label small">Change Plan</label>
                                    <select class="form-select form-select-sm" id="edit-plan">
                                        ${['trial', 'standard', 'professional', 'enterprise'].map(p =>
                                            `<option value="${p}" ${p === t.plan ? 'selected' : ''}>${p}</option>`
                                        ).join('')}
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small">Change Status</label>
                                    <select class="form-select form-select-sm" id="edit-status">
                                        ${['active', 'pending_verification', 'pending_provisioning', 'suspended', 'cancelled'].map(s =>
                                            `<option value="${s}" ${s === t.status ? 'selected' : ''}>${s}</option>`
                                        ).join('')}
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <button class="btn btn-sm btn-warning w-100" id="save-tenant-btn">
                                        <i class="bi bi-check-lg me-1"></i>Save Changes
                                    </button>
                                </div>
                            </div>
                            <div id="tenant-save-status" class="small mt-2"></div>
                        </div>
                    </div>

                    <!-- Subscription History -->
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong>Subscription History</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">Plan</th><th scope="col">Cycle</th><th scope="col">Status</th><th scope="col">Amount</th><th scope="col">Period</th><th scope="col">Created</th></tr></thead>
                                <tbody>
                                    ${(t.subscriptions || []).map(s => `
                                        <tr>
                                            <td><span class="badge badge-plan-${s.plan}">${s.plan}</span></td>
                                            <td>${s.billing_cycle || '—'}</td>
                                            <td><span class="badge badge-status-${s.status}">${s.status}</span></td>
                                            <td>₱${this.formatMoney(s.amount || 0)}</td>
                                            <td class="small">${s.current_period_start ? new Date(s.current_period_start).toLocaleDateString() : '—'} → ${s.current_period_end ? new Date(s.current_period_end).toLocaleDateString() : '—'}</td>
                                            <td class="small">${new Date(s.created_at).toLocaleDateString()}</td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="6" class="text-center text-muted">No subscriptions.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Sidebar: DB Creds + Users -->
                <div class="col-lg-4">
                    <!-- DB Credentials -->
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong><i class="bi bi-database me-1"></i>Database Credentials</strong></div>
                        <div class="card-body">
                            ${creds ? `
                                <div class="mb-2"><small class="text-muted">Host</small><div class="cred-cell">${this.esc(creds.db_host)}</div></div>
                                <div class="mb-2"><small class="text-muted">Database</small><div class="cred-cell d-flex justify-content-between">${this.esc(creds.db_name)} <i class="bi bi-clipboard copy-btn" data-copy="${this.esc(creds.db_name)}" title="Copy"></i></div></div>
                                <div class="mb-2"><small class="text-muted">User</small><div class="cred-cell d-flex justify-content-between">${this.esc(creds.db_user)} <i class="bi bi-clipboard copy-btn" data-copy="${this.esc(creds.db_user)}" title="Copy"></i></div></div>
                                <div class="mb-2"><small class="text-muted">Password</small><div class="cred-cell">${this.esc(creds.db_pass_masked || '••••••••')}</div></div>
                                <a href="#phpmyadmin" class="btn btn-sm btn-outline-info w-100 mt-2"><i class="bi bi-database me-1"></i>Open phpMyAdmin</a>
                            ` : '<span class="text-muted">No credentials available.</span>'}
                        </div>
                    </div>

                    <!-- Users -->
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong><i class="bi bi-people me-1"></i>Users (${(t.users || []).length})</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <tbody>
                                    ${(t.users || []).map(u => `
                                        <tr>
                                            <td>
                                                <div class="fw-semibold small">${this.esc(u.full_name)}</div>
                                                <div class="text-muted" style="font-size:.75rem">${this.esc(u.email)}</div>
                                            </td>
                                            <td class="text-end"><span class="badge bg-secondary">${u.role}</span></td>
                                        </tr>
                                    `).join('') || '<tr><td class="text-center text-muted p-3">No users.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Invoices -->
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong><i class="bi bi-receipt me-1"></i>Recent Invoices</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">Invoice</th><th scope="col">Amount</th><th scope="col">Status</th></tr></thead>
                                <tbody>
                                    ${(t.invoices || []).map(inv => `
                                        <tr>
                                            <td class="small">${this.esc(inv.invoice_number)}</td>
                                            <td>₱${this.formatMoney(inv.amount)}</td>
                                            <td><span class="badge bg-${{paid: 'success', overdue: 'danger'}[inv.status] || 'warning'}">${inv.status}</span></td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="3" class="text-center text-muted p-3">No invoices.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        `;

        // Wire save
        document.getElementById('save-tenant-btn')?.addEventListener('click', async () => {
            const btn = /** @type {HTMLButtonElement} */ (document.getElementById('save-tenant-btn'));
            const status = document.getElementById('tenant-save-status');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';

            const res = await this.api('update_tenant', {
                tenant_id: Number.parseInt(tenantId),
                plan: /** @type {HTMLInputElement} */ (document.getElementById('edit-plan')).value,
                status: /** @type {HTMLInputElement} */ (document.getElementById('edit-status')).value,
            }, 'POST');

            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Changes';

            if (res?.status === 'success') {
                status.innerHTML = '<span class="text-success">✔ Saved</span>';
                setTimeout(() => { status.textContent = ''; }, 3000);
            } else {
                status.innerHTML = `<span class="text-danger">✖ ${this.esc(res?.message || 'Failed')}</span>`;
            }
        });

        // Wire copy buttons
        container.querySelectorAll('.copy-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                navigator.clipboard.writeText(/** @type {HTMLElement} */ (btn).dataset.copy);
                btn.className = 'bi bi-clipboard-check copy-btn text-success';
                setTimeout(() => { btn.className = 'bi bi-clipboard copy-btn'; }, 2000);
            });
        });
    },

    // ── File Browser ─────────────────────────────────────────────────────────
    fileBrowserPath: '',

    async renderFileBrowser(container) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-folder2-open me-2"></i>File Browser</h4>
            </div>
            <div class="row g-3">
                <div class="col-lg-5">
                    <div class="card bg-dark border-secondary">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <strong id="fb-current-path">/</strong>
                            <button class="btn btn-sm btn-outline-secondary" id="fb-up-btn" title="Go up"><i class="bi bi-arrow-up"></i></button>
                        </div>
                        <div class="card-body p-0 file-tree" id="fb-tree" style="max-height:70vh; overflow-y:auto;">
                            <div class="text-center p-3"><div class="spinner-border spinner-border-sm"></div></div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-7">
                    <div class="card bg-dark border-secondary">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <strong id="fv-filename">Select a file</strong>
                            <span class="text-muted small" id="fv-meta"></span>
                        </div>
                        <div class="file-viewer" id="fv-content">
                            <pre class="text-muted text-center p-4">← Select a file to view its contents</pre>
                        </div>
                    </div>
                </div>
            </div>
        `;

        const loadDir = async (path) => {
            this.fileBrowserPath = path;
            const tree = document.getElementById('fb-tree');
            tree.innerHTML = '<div class="text-center p-3"><div class="spinner-border spinner-border-sm"></div></div>';

            const res = await this.api('browse_files', { path });
            if (res?.status !== 'success') {
                tree.innerHTML = `<div class="p-3 text-danger small">${this.esc(res?.message || 'Failed')}</div>`;
                return;
            }

            // Track root-level paths so the up button knows when to go back to root listing
            if (!path) {
                this.fileBrowserRoots = new Set((res.data.items || []).map(i => i.path));
            }

            document.getElementById('fb-current-path').textContent = res.data.path || '/';

            tree.innerHTML = (res.data.items || []).map(item => {
                const icon = item.type === 'dir' ? 'bi-folder-fill text-warning' : this.fileIcon(item.ext || '');
                const size = item.type === 'file' ? `<span class="text-muted ms-auto" style="font-size:.75rem">${this.formatSize(item.size)}</span>` : '';
                return `<div class="item" data-path="${this.esc(item.path)}" data-type="${item.type}">
                    <i class="bi ${icon}"></i>
                    <span>${this.esc(item.name)}</span>
                    ${size}
                </div>`;
            }).join('') || '<div class="p-3 text-muted small">Empty directory</div>';

            // Wire clicks
            tree.querySelectorAll('.item').forEach(el => {
                el.addEventListener('click', () => {
                    if (/** @type {HTMLElement} */ (el).dataset.type === 'dir') {
                        loadDir(/** @type {HTMLElement} */ (el).dataset.path);
                    } else {
                        loadFile(/** @type {HTMLElement} */ (el).dataset.path);
                    }
                });
            });
        };

        const loadFile = async (path) => {
            const viewer = document.getElementById('fv-content');
            const nameEl = document.getElementById('fv-filename');
            const metaEl = document.getElementById('fv-meta');

            viewer.innerHTML = '<pre class="text-center p-4"><span class="spinner-border spinner-border-sm"></span></pre>';
            nameEl.textContent = 'Loading...';

            const res = await this.api('read_file', { path });
            if (res?.status !== 'success') {
                viewer.innerHTML = `<pre class="text-danger p-3">${this.esc(res?.message || 'Failed to read file')}</pre>`;
                nameEl.textContent = path.split('/').pop() || 'Error';
                return;
            }

            nameEl.textContent = res.data.name;
            metaEl.textContent = `${this.formatSize(res.data.size)} · ${res.data.modified}`;
            viewer.innerHTML = `<pre>${this.esc(res.data.content)}</pre>`;
        };

        document.getElementById('fb-up-btn')?.addEventListener('click', () => {
            if (!this.fileBrowserPath) return; // already at root listing
            // If current path is one of the whitelisted roots, go back to root listing
            if (this.fileBrowserRoots?.has(this.fileBrowserPath)) {
                loadDir('');
                return;
            }
            const parent = this.fileBrowserPath.replace(/\/[^/]+\/?$/, '');
            // If stripping gave us the same path or empty, go to root listing
            loadDir((parent && parent !== this.fileBrowserPath) ? parent : '');
        });

        await loadDir('');
    },

    // ── phpMyAdmin ───────────────────────────────────────────────────────────
    async renderPhpMyAdmin(container) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-database me-2"></i>phpMyAdmin Access</h4>
            </div>
            <div class="card bg-dark border-secondary mb-3">
                <div class="card-body">
                    <p>Access the shared phpMyAdmin installation. Each tenant has its own database — log in with the tenant's DB credentials.</p>
                    <a href="https://159.198.41.23/phpmyadmin" target="_blank" rel="noopener" class="btn btn-primary">
                        <i class="bi bi-box-arrow-up-right me-1"></i>Open phpMyAdmin
                    </a>
                </div>
            </div>
            <div class="card bg-dark border-secondary">
                <div class="card-header"><strong>Tenant Database Credentials</strong></div>
                <div class="card-body p-0">
                    <div id="pma-tenants-loading" class="text-center p-4"><div class="spinner-border"></div></div>
                    <div id="pma-tenants-table"></div>
                </div>
            </div>
        `;

        // Load tenant list to show DB names
        const res = await this.api('get_tenant_stats');
        document.getElementById('pma-tenants-loading').style.display = 'none';

        if (res?.status !== 'success') {
            document.getElementById('pma-tenants-table').innerHTML = '<div class="p-3 text-danger">Failed to load.</div>';
            return;
        }

        const tenants = res.data || [];
        document.getElementById('pma-tenants-table').innerHTML = `
            <div class="table-responsive">
                <table class="table table-dark-custom table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">HOA Name</th>
                            <th scope="col">Slug</th>
                            <th scope="col">Plan</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="text-end">Properties</th>
                            <th scope="col" class="text-end">Owners</th>
                            <th scope="col" class="text-end">Users</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${tenants.map(t => `
                            <tr>
                                <td><a href="#tenant/${t.id}" class="text-info">${this.esc(t.hoa_name)}</a></td>
                                <td class="text-muted small">${this.esc(t.slug)}</td>
                                <td><span class="badge badge-plan-${t.plan}">${t.plan}</span></td>
                                <td><span class="badge badge-status-${t.status}">${t.status}</span></td>
                                <td class="text-end fw-bold">${t.property_count ?? '—'}</td>
                                <td class="text-end">${t.owner_count ?? '—'}</td>
                                <td class="text-end">${t.user_count ?? '—'}</td>
                            </tr>
                        `).join('') || '<tr><td colspan="7" class="text-center text-muted p-3">No tenants.</td></tr>'}
                    </tbody>
                </table>
            </div>
        `;
    },

    // ── Helpers ───────────────────────────────────────────────────────────────
    esc(str) {
        if (str == null) return '';
        const div = document.createElement('div');
        div.textContent = String(str);
        return div.innerHTML;
    },

    formatMoney(val) {
        return Number.parseFloat(val || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },

    formatSize(bytes) {
        if (!bytes) return '0 B';
        const units = ['B', 'KB', 'MB', 'GB'];
        let i = 0;
        let size = bytes;
        while (size >= 1024 && i < units.length - 1) { size /= 1024; i++; }
        return size.toFixed(i > 0 ? 1 : 0) + ' ' + units[i];
    },

    fileIcon(ext) {
        const map = {
            js: 'bi-filetype-js text-warning',
            php: 'bi-filetype-php text-info',
            html: 'bi-filetype-html text-danger',
            htm: 'bi-filetype-html text-danger',
            css: 'bi-filetype-css text-primary',
            json: 'bi-filetype-json text-success',
            sql: 'bi-filetype-sql text-info',
            md: 'bi-filetype-md text-light',
            txt: 'bi-file-text text-light',
            csv: 'bi-filetype-csv text-success',
            xml: 'bi-filetype-xml text-warning',
            sh: 'bi-terminal text-success',
            bash: 'bi-terminal text-success',
            yml: 'bi-filetype-yml text-warning',
            yaml: 'bi-filetype-yml text-warning',
            png: 'bi-file-image text-info',
            jpg: 'bi-file-image text-info',
            jpeg: 'bi-file-image text-info',
            gif: 'bi-file-image text-info',
            svg: 'bi-file-image text-info',
            pdf: 'bi-filetype-pdf text-danger',
        };
        return map[ext] || 'bi-file-earmark text-secondary';
    },
};

// Boot
document.addEventListener('DOMContentLoaded', () => PlatformAdmin.init());
